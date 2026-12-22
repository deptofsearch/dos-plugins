<?php
/**
 * "Your competition": a weekly look at the other homes for sale in each seller's ZIP.
 *
 * A weekly workflow (outside WordPress) asks fsbo/v1/competition/zips which ZIPs to check: only ZIPs with a seller's
 * home that is live or not yet listed (draft, pending, awaiting payment). It searches each ZIP once and posts the
 * homes for sale to fsbo/v1/competition/rows. WordPress keeps one row per home, notices price cuts, marks homes that
 * are gone, and records a weekly count per ZIP for the 12-week trend.
 *
 * The same workflow posts each ZIP's recent sales to fsbo/v1/competition/sold (0.43.0). Those rows are facts too and
 * are deleted 120 days after the sale. With the weekly check they make the market summary on the 30-day agent card
 * and in the day-30 email.
 *
 * What is kept about a competing home: beds, baths, size, type, price, cuts and dates. No street address, photo or
 * link is stored or shown, and the panel is only for the listing's seller (behind sign-in). Homes gone for 30 days
 * are deleted; weekly counts are kept 26 weeks.
 *
 * The seller's weekly email (new homes like theirs and price cuts) is on by default once the listing is live and off
 * before it is listed; the seller can switch it either way on the dashboard. That switch also covers the day-30 agent
 * email, and both emails carry a signed link that turns it off without signing in (0.43.0).
 *
 * After each weekly run a listing also gets a market event when a home like it came on or off the market, which
 * the dashboard and the email turn into a prompt to talk to an agent (Agent_Requests::market_for).
 *
 * @package FSBO
 */

namespace FSBO;

defined( 'ABSPATH' ) || exit;

final class Competition {

	/** 'on' or 'off' on the listing; unset means the default for its status. */
	const EMAIL_META   = '_fsbo_comp_email';
	/** Unix time of the last weekly email for this listing. */
	const SENT_META    = '_fsbo_comp_sent';
	/** This week's "a home like yours came on or off the market" event for a listing. */
	const MARKET_META  = '_fsbo_market_event';
	const DIGEST_HOOK  = 'fsbo_competition_digest';
	const GONE_KEEP    = 30;
	const WEEKS_KEEP   = 26;
	const TREND_WEEKS  = 12;
	const MAX_ROWS     = 500;
	const MAX_SHOWN    = 10;
	/** Fewer similar homes than this and the panel shows every home for sale in the ZIP instead. */
	const MIN_SIMILAR  = 3;
	/** Sold homes are kept, and accepted, this many days back. */
	const SOLD_KEEP    = 120;
	/** The summary counts sales from this many days back. */
	const SOLD_DAYS    = 30;
	/** A ZIP's sold check, or its for-sale check, older than this is too old for the market summary. */
	const SOLD_FRESH     = 10;
	const FOR_SALE_FRESH = 10;
	/** Option: ZIP => time of its last complete sold check, kept 60 days. */
	const SOLD_OPTION  = 'fsbo_sold_checked';

	public static function hooks() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( Lifecycle::CRON_HOOK, array( __CLASS__, 'purge' ), 50 );
		add_action( self::DIGEST_HOOK, array( __CLASS__, 'send_digests' ) );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_handle_link' ), 0 );
	}

	public static function homes_table() {
		global $wpdb;
		return $wpdb->prefix . 'fsbo_zip_listings';
	}

	public static function weeks_table() {
		global $wpdb;
		return $wpdb->prefix . 'fsbo_zip_weeks';
	}

	public static function sold_table() {
		global $wpdb;
		return $wpdb->prefix . 'fsbo_zip_sold';
	}

	/** The CREATE TABLE statements; Messages::install_tables runs them with the other tables. */
	public static function schema( $charset ) {
		return array(
			'CREATE TABLE ' . self::homes_table() . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				zpid varchar(20) NOT NULL,
				zip varchar(10) NOT NULL,
				ptype varchar(20) NOT NULL DEFAULT '',
				beds tinyint(3) unsigned DEFAULT NULL,
				baths decimal(4,1) DEFAULT NULL,
				sqft int(10) unsigned DEFAULT NULL,
				price bigint(20) unsigned NOT NULL,
				first_price bigint(20) unsigned NOT NULL,
				cuts tinyint(3) unsigned NOT NULL DEFAULT 0,
				last_cut_pct decimal(5,1) DEFAULT NULL,
				last_cut_at datetime DEFAULT NULL,
				by_owner tinyint(1) unsigned NOT NULL DEFAULT 0,
				baseline tinyint(1) unsigned NOT NULL DEFAULT 0,
				listed_at date DEFAULT NULL,
				first_seen datetime NOT NULL,
				last_seen datetime NOT NULL,
				gone_at datetime DEFAULT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY zpid (zpid),
				KEY zip (zip)
			) {$charset};",
			'CREATE TABLE ' . self::weeks_table() . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				week date NOT NULL,
				zip varchar(10) NOT NULL,
				homes int(10) unsigned NOT NULL DEFAULT 0,
				new_homes int(10) unsigned NOT NULL DEFAULT 0,
				cuts int(10) unsigned NOT NULL DEFAULT 0,
				median_price bigint(20) unsigned DEFAULT NULL,
				checked_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY week_zip (week,zip)
			) {$charset};",
			'CREATE TABLE ' . self::sold_table() . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				zpid varchar(20) NOT NULL,
				zip varchar(10) NOT NULL,
				ptype varchar(20) NOT NULL DEFAULT '',
				beds tinyint(3) unsigned DEFAULT NULL,
				baths decimal(4,1) DEFAULT NULL,
				sqft int(10) unsigned DEFAULT NULL,
				price bigint(20) unsigned NOT NULL,
				sold_on date NOT NULL,
				days_on_market smallint(5) unsigned DEFAULT NULL,
				first_seen datetime NOT NULL,
				last_seen datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY zpid (zpid),
				KEY zip (zip)
			) {$charset};",
		);
	}

	/* ---------- Pure helpers (tested in tests/test-fsbo-competition.php) ---------- */

	public static function clean_zip( $zip ) {
		$zip = substr( preg_replace( '/\D/', '', (string) $zip ), 0, 5 );
		return 5 === strlen( $zip ) ? $zip : '';
	}

	/** The Monday (UTC) of the week a time falls in, as Y-m-d. */
	public static function week_of( $ts ) {
		$ts  = (int) $ts;
		$dow = (int) gmdate( 'N', $ts );
		return gmdate( 'Y-m-d', $ts - ( $dow - 1 ) * DAY_IN_SECONDS );
	}

	/** One posted home, cleaned; null when it has no usable zpid or price. Any address, photo or link is dropped. */
	public static function clean_row( $row ) {
		if ( ! is_array( $row ) ) {
			return null;
		}
		$zpid  = isset( $row['zpid'] ) ? preg_replace( '/\D/', '', (string) $row['zpid'] ) : '';
		$price = isset( $row['price'] ) ? (int) round( (float) $row['price'] ) : 0;
		if ( '' === $zpid || strlen( $zpid ) > 20 || $price < 1000 || $price > 1000000000 ) {
			return null;
		}
		$int   = static function ( $key, $max ) use ( $row ) {
			if ( ! isset( $row[ $key ] ) || '' === $row[ $key ] || ! is_numeric( $row[ $key ] ) ) {
				return null;
			}
			$n = (float) $row[ $key ];
			return $n > 0 && $n <= $max ? $n : null;
		};
		$beds  = $int( 'beds', 50 );
		$baths = $int( 'baths', 50 );
		$sqft  = $int( 'sqft', 100000 );
		$type  = isset( $row['ptype'] ) ? strtolower( preg_replace( '/[^A-Za-z_]/', '', (string) $row['ptype'] ) ) : '';
		$date  = isset( $row['listedAt'] ) ? (string) $row['listedAt'] : '';
		return array(
			'zpid'      => $zpid,
			'ptype'     => substr( $type, 0, 20 ),
			'beds'      => null === $beds ? null : (int) $beds,
			'baths'     => null === $baths ? null : round( $baths * 2 ) / 2,
			'sqft'      => null === $sqft ? null : (int) $sqft,
			'price'     => $price,
			'by_owner'  => empty( $row['byOwner'] ) ? 0 : 1,
			'listed_at' => preg_match( '/^\d{4}-\d{2}-\d{2}$/', substr( $date, 0, 10 ) ) ? substr( $date, 0, 10 ) : null,
		);
	}

	/**
	 * One posted sale, cleaned with clean_row's rules; null when it has no usable zpid, price or sold date (starting
	 * Y-m-d, not in the future, within SOLD_KEEP days). Anything else about the home is dropped.
	 */
	public static function clean_sold_row( $row, $now_ts = null ) {
		$clean = self::clean_row( $row );
		if ( ! $clean ) {
			return null;
		}
		$now_ts = null === $now_ts ? time() : (int) $now_ts;
		// The first ten characters, so a date-time is taken too.
		$date   = isset( $row['soldDate'] ) && is_string( $row['soldDate'] ) ? substr( $row['soldDate'], 0, 10 ) : '';
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return null;
		}
		if ( $date > gmdate( 'Y-m-d', $now_ts ) || $date < gmdate( 'Y-m-d', $now_ts - self::SOLD_KEEP * DAY_IN_SECONDS ) ) {
			return null;
		}
		$dom = isset( $row['daysOnMarket'] ) && is_numeric( $row['daysOnMarket'] ) ? (int) $row['daysOnMarket'] : null;
		unset( $clean['by_owner'], $clean['listed_at'] );
		return $clean + array(
			'sold_on'        => $date,
			'days_on_market' => null !== $dom && $dom >= 0 && $dom <= 3650 ? $dom : null,
		);
	}

	/**
	 * The homes sold in the last $days, from one ZIP's sold rows. The ones like the seller's when there are at least
	 * MIN_SIMILAR of them (basis 'similar'), else every sale in the ZIP (basis 'zip').
	 */
	public static function sold_summary( array $rows, array $mine, $own_zpid, $now_ts, $days = self::SOLD_DAYS ) {
		$from    = gmdate( 'Y-m-d', $now_ts - $days * DAY_IN_SECONDS );
		$all     = array();
		$similar = array();
		foreach ( $rows as $home ) {
			if ( $home['sold_on'] < $from || ( '' !== (string) $own_zpid && (string) $own_zpid === (string) $home['zpid'] ) ) {
				continue;
			}
			$all[] = $home;
			if ( self::is_similar( $home, $mine ) ) {
				$similar[] = $home;
			}
		}
		$basis  = count( $similar ) >= self::MIN_SIMILAR ? 'similar' : 'zip';
		$use    = 'similar' === $basis ? $similar : $all;
		$price  = self::median( array_column( $use, 'price' ) );
		$listed = self::median( array_column( $use, 'days_on_market' ) );
		return array(
			'basis'        => $basis,
			'count'        => count( $use ),
			'similarCount' => count( $similar ),
			'zipCount'     => count( $all ),
			'medianPrice'  => null === $price ? null : (int) round( $price ),
			'medianDays'   => null === $listed ? null : (int) round( $listed ),
		);
	}

	/** What "like yours" means for this home, e.g. "a house, 2 to 4 beds, 1,400 to 2,600 sq ft". '' with no facts. */
	public static function similar_text( array $mine ) {
		$words = array(
			'house'        => 'a house',
			'attached'     => 'a condo or townhome',
			'multi'        => 'a multi-family home',
			'land'         => 'a lot or land',
			'manufactured' => 'a manufactured home',
		);
		$parts = array();
		$group = self::type_group( isset( $mine['ptype'] ) ? $mine['ptype'] : '' );
		if ( isset( $words[ $group ] ) ) {
			$parts[] = $words[ $group ];
		}
		if ( ! empty( $mine['beds'] ) ) {
			$beds    = (int) $mine['beds'];
			$parts[] = max( 1, $beds - 1 ) . ' to ' . ( $beds + 1 ) . ' beds';
		}
		if ( ! empty( $mine['sqft'] ) ) {
			$parts[] = number_format( round( $mine['sqft'] * 0.7, -2 ) ) . ' to ' . number_format( round( $mine['sqft'] * 1.3, -2 ) ) . ' sq ft';
		}
		return implode( ', ', $parts );
	}

	/* The wording of a market summary. assets/activity-helpers.js says the same on the dashboard. */

	public static function summary_heading( array $summary ) {
		// With recent sales only, there is nothing "for sale this week" to name.
		if ( ! isset( $summary['total'] ) ) {
			return sprintf( 'The market in %s', $summary['zip'] );
		}
		return sprintf( 'zip' === $summary['basis'] ? 'Homes for sale in %s this week' : 'Homes like yours in %s this week', $summary['zip'] );
	}

	/** Up to four [ value, label ] pairs, only for numbers there are. */
	public static function summary_tiles( array $summary ) {
		$tiles = array();
		if ( isset( $summary['total'] ) ) {
			$label = 'for sale';
			if ( isset( $summary['monthAgo'] ) ) {
				$was    = (int) $summary['monthAgo'];
				$label .= (int) $summary['total'] === $was ? ', same as a month ago' : sprintf( ', %s from %d a month ago', (int) $summary['total'] > $was ? 'up' : 'down', $was );
			}
			$tiles[] = array( (string) (int) $summary['total'], $label );
		}
		if ( isset( $summary['medianPrice'] ) ) {
			$tiles[] = array( '$' . number_format( $summary['medianPrice'] ), 'median asking' . ( ! empty( $summary['price'] ) ? ' · yours $' . number_format( $summary['price'] ) : '' ) );
		}
		if ( isset( $summary['medianDays'] ) ) {
			$tiles[] = array( self::days_text( $summary['medianDays'] ), 'median listed' . ( isset( $summary['daysLive'] ) ? ' · yours ' . (int) $summary['daysLive'] : '' ) );
		}
		if ( ! empty( $summary['cutsThisWeek'] ) ) {
			$tiles[] = array( (string) (int) $summary['cutsThisWeek'], 1 === (int) $summary['cutsThisWeek'] ? 'price cut this week' : 'price cuts this week' );
		}
		return $tiles;
	}

	/**
	 * summary_tiles() in pieces, for the market-check email's layout: label, number, detail, and strong (the figure
	 * that ends the detail, '' with none).
	 */
	public static function summary_tile_parts( array $summary ) {
		$tiles = array();
		$tile  = static function ( $label, $number, $detail = '', $strong = '' ) {
			return compact( 'label', 'number', 'detail', 'strong' );
		};
		if ( isset( $summary['total'] ) ) {
			$detail = '';
			if ( isset( $summary['monthAgo'] ) ) {
				$was    = (int) $summary['monthAgo'];
				$detail = (int) $summary['total'] === $was ? 'same as a month ago' : sprintf( '%s from %d a month ago', (int) $summary['total'] > $was ? 'up' : 'down', $was );
			}
			$tiles[] = $tile( 'For sale', (string) (int) $summary['total'], $detail );
		}
		if ( isset( $summary['medianPrice'] ) ) {
			$mine    = ! empty( $summary['price'] ) ? '$' . number_format( $summary['price'] ) : '';
			$tiles[] = $tile( 'Median asking', '$' . number_format( $summary['medianPrice'] ), '' !== $mine ? 'yours ' : '', $mine );
		}
		if ( isset( $summary['medianDays'] ) ) {
			$mine    = isset( $summary['daysLive'] ) ? (string) (int) $summary['daysLive'] : '';
			$tiles[] = $tile( 'Median days listed', (string) (int) $summary['medianDays'], '' !== $mine ? 'yours ' : '', $mine );
		}
		if ( ! empty( $summary['cutsThisWeek'] ) ) {
			$tiles[] = $tile( 'Price cuts', (string) (int) $summary['cutsThisWeek'], 'this week' );
		}
		return $tiles;
	}

	private static function days_text( $n ) {
		return (int) $n . ( 1 === (int) $n ? ' day' : ' days' );
	}

	/** The sentence about recent sales, or '' with none. */
	public static function sold_line( array $summary ) {
		return implode( '', array_column( self::sold_parts( $summary ), 0 ) );
	}

	/** sold_line() in [ text, is a figure ] pieces, so the market-check email can bold the figures. */
	public static function sold_parts( array $summary ) {
		$sold = isset( $summary['sold'] ) ? $summary['sold'] : null;
		if ( ! $sold || empty( $sold['count'] ) ) {
			return array();
		}
		$parts = array(
			array( (int) $sold['count'] . ( 1 === (int) $sold['count'] ? ' home' : ' homes' ), true ),
			array( ( 'zip' === $sold['basis'] ? '' : ' like yours' ) . ' sold in ' . $summary['zip'] . ' in the last 30 days', false ),
		);
		if ( isset( $sold['medianPrice'] ) ) {
			array_push( $parts, array( ', at a median ', false ), array( '$' . number_format( $sold['medianPrice'] ), true ) );
		}
		if ( isset( $sold['medianDays'] ) ) {
			array_push( $parts, array( ', ', false ), array( self::days_text( $sold['medianDays'] ), true ), array( ' on market', false ) );
		}
		$parts[] = array( '.', false );
		return $parts;
	}

	/** What the numbers cover and when they were checked. */
	public static function summary_note( array $summary ) {
		$parts   = array();
		$similar = 'similar' === $summary['basis'] || ( isset( $summary['sold'] ) && 'similar' === $summary['sold']['basis'] );
		if ( ! empty( $summary['similarText'] ) ) {
			$parts[] = ( $similar ? 'Similar means ' : 'Showing ' ) . $summary['similarText'] . '.';
		}
		if ( ! empty( $summary['checkedAt'] ) ) {
			$parts[] = 'Checked ' . $summary['checkedAt'] . '.';
		}
		if ( '' !== self::sold_line( $summary ) ) {
			$parts[] = 'Recent sales are recorded late, so the last couple of weeks can run low.';
		}
		return implode( ' ', $parts );
	}

	/**
	 * What changes for a home already on file, given what this week's check found.
	 * Returns the columns to update. A lower price is a cut; a higher one just replaces the price.
	 */
	public static function changes( $old, array $new, $now ) {
		$data = array(
			'price'     => $new['price'],
			'ptype'     => $new['ptype'],
			'beds'      => $new['beds'],
			'baths'     => $new['baths'],
			'sqft'      => $new['sqft'],
			'by_owner'  => $new['by_owner'],
			'last_seen' => $now,
			'gone_at'   => null,
		);
		if ( null !== $new['listed_at'] ) {
			$data['listed_at'] = $new['listed_at'];
		}
		$was = (int) $old->price;
		if ( $was > 0 && $new['price'] < $was ) {
			$data['cuts']         = min( 255, (int) $old->cuts + 1 );
			$data['last_cut_pct'] = round( ( $was - $new['price'] ) / $was * 100, 1 );
			$data['last_cut_at']  = $now;
		}
		return $data;
	}

	/** The middle value of a list of numbers, or null. */
	public static function median( array $values ) {
		$values = array_values( array_filter( $values, 'is_numeric' ) );
		$n      = count( $values );
		if ( ! $n ) {
			return null;
		}
		sort( $values );
		$mid = intdiv( $n, 2 );
		return $n % 2 ? $values[ $mid ] : ( $values[ $mid - 1 ] + $values[ $mid ] ) / 2;
	}

	/** Property types that compete with each other. */
	public static function type_group( $type ) {
		$type = strtolower( (string) $type );
		if ( in_array( $type, array( 'condo', 'townhouse', 'townhome', 'apartment', 'coop' ), true ) ) {
			return 'attached';
		}
		if ( in_array( $type, array( 'multi_family', 'multifamily', 'duplex', 'triplex', 'fourplex' ), true ) ) {
			return 'multi';
		}
		if ( in_array( $type, array( 'lot', 'land', 'vacant_land' ), true ) ) {
			return 'land';
		}
		if ( in_array( $type, array( 'manufactured', 'mobile' ), true ) ) {
			return 'manufactured';
		}
		return '' === $type ? '' : 'house';
	}

	/**
	 * True when a competing home is like the seller's: the same kind of home, beds within one, size within 30%.
	 * A fact either side doesn't have isn't held against it.
	 */
	public static function is_similar( $home, array $mine ) {
		$home = (array) $home;
		$a    = self::type_group( isset( $home['ptype'] ) ? $home['ptype'] : '' );
		$b    = self::type_group( isset( $mine['ptype'] ) ? $mine['ptype'] : '' );
		if ( '' !== $a && '' !== $b && $a !== $b ) {
			return false;
		}
		if ( ! empty( $home['beds'] ) && ! empty( $mine['beds'] ) && abs( (int) $home['beds'] - (int) $mine['beds'] ) > 1 ) {
			return false;
		}
		if ( ! empty( $home['sqft'] ) && ! empty( $mine['sqft'] ) ) {
			$ratio = (float) $home['sqft'] / (float) $mine['sqft'];
			if ( $ratio < 0.7 || $ratio > 1.3 ) {
				return false;
			}
		}
		return true;
	}

	/** Facts-only view of one home: no zpid, address, photo or link. */
	public static function home_view( $home, $now_ts ) {
		$home    = (array) $home;
		$listed  = ! empty( $home['listed_at'] ) ? (int) strtotime( $home['listed_at'] . ' 00:00:00 UTC' ) : (int) strtotime( $home['first_seen'] . ' UTC' );
		$new     = empty( $home['baseline'] ) && (int) strtotime( $home['first_seen'] . ' UTC' ) >= $now_ts - 7 * DAY_IN_SECONDS;
		$cut     = ! empty( $home['last_cut_at'] ) && (int) strtotime( $home['last_cut_at'] . ' UTC' ) >= $now_ts - 7 * DAY_IN_SECONDS;
		$sqft    = empty( $home['sqft'] ) ? null : (int) $home['sqft'];
		return array(
			'beds'       => empty( $home['beds'] ) ? null : (int) $home['beds'],
			'baths'      => empty( $home['baths'] ) ? null : (float) $home['baths'],
			'sqft'       => $sqft,
			'price'      => (int) $home['price'],
			'ppsf'       => $sqft ? (int) round( (int) $home['price'] / $sqft ) : null,
			'daysListed' => max( 0, (int) floor( ( $now_ts - $listed ) / DAY_IN_SECONDS ) ),
			'byOwner'    => ! empty( $home['by_owner'] ),
			'isNew'      => $new,
			'cutPct'     => $cut && null !== $home['last_cut_pct'] ? (float) $home['last_cut_pct'] : null,
			'cuts'       => (int) $home['cuts'],
		);
	}

	/** "3 bd, 2 ba, 1,450 sq ft" from whatever facts there are. */
	public static function facts_text( array $view ) {
		$parts = array();
		if ( $view['beds'] ) {
			$parts[] = $view['beds'] . ' bd';
		}
		if ( $view['baths'] ) {
			$parts[] = rtrim( rtrim( number_format( $view['baths'], 1 ), '0' ), '.' ) . ' ba';
		}
		if ( $view['sqft'] ) {
			$parts[] = number_format( $view['sqft'] ) . ' sq ft';
		}
		return $parts ? implode( ', ', $parts ) : 'A home';
	}

	/**
	 * What changed among the homes like the seller's since a time: 'new' (first seen after it, not from the ZIP's
	 * first check), 'gone' (off the market after it) or 'both', with the facts of one example, a new one first.
	 * Null when nothing did. $rows are table rows, gone ones included. Facts only: no zpid, address or link.
	 */
	public static function market_event( array $rows, array $mine, $own, $since ) {
		$new  = null;
		$gone = null;
		foreach ( $rows as $home ) {
			if ( ( '' !== (string) $own && (string) $own === (string) $home['zpid'] ) || ! self::is_similar( $home, $mine ) ) {
				continue;
			}
			if ( ! empty( $home['gone_at'] ) ) {
				if ( (int) strtotime( $home['gone_at'] . ' UTC' ) > $since && ( ! $gone || $home['gone_at'] > $gone['gone_at'] ) ) {
					$gone = $home;
				}
			} elseif ( empty( $home['baseline'] ) && (int) strtotime( $home['first_seen'] . ' UTC' ) > $since && ( ! $new || $home['first_seen'] > $new['first_seen'] ) ) {
				$new = $home;
			}
		}
		if ( ! $new && ! $gone ) {
			return null;
		}
		$example = $new ? $new : $gone;
		return array(
			'type' => $new && $gone ? 'both' : ( $new ? 'new' : 'gone' ),
			'home' => array(
				'beds'  => empty( $example['beds'] ) ? null : (int) $example['beds'],
				'baths' => empty( $example['baths'] ) ? null : (float) $example['baths'],
				'sqft'  => empty( $example['sqft'] ) ? null : (int) $example['sqft'],
				'price' => (int) $example['price'],
			),
		);
	}

	/**
	 * True when the listing says enough to compare homes with it: a type, and beds or size. A missing fact isn't
	 * held against a home (is_similar), so without these every home in the ZIP would count as "like yours".
	 */
	public static function comparable( $post_id ) {
		$mine = self::mine( $post_id );
		return '' !== self::type_group( $mine['ptype'] ) && ( $mine['beds'] > 0 || $mine['sqft'] > 0 );
	}

	/** The line and dashboard link the weekly email adds when there is a market event. */
	public static function market_prompt( $type, $url ) {
		$lines = array(
			'new'  => 'A home like yours just came on the market. Want an agent\'s take on your price?',
			'gone' => 'A home like yours just came off the market. Want an agent\'s take on where that leaves you?',
			'both' => 'A home like yours just came on the market and another came off it. Want an agent\'s take on your price?',
		);
		return array(
			'type' => $type,
			'line' => isset( $lines[ $type ] ) ? $lines[ $type ] : $lines['new'],
			'url'  => $url,
		);
	}

	/** A week when the only news is that a home like the seller's left the market: still worth a short email. */
	private static function gone_only( array $fresh, array $cuts, array $prompt ) {
		return ! $fresh && ! $cuts && isset( $prompt['type'] ) && 'gone' === $prompt['type'];
	}

	private static function gone_sentence( $zip ) {
		return sprintf( 'A home like yours in %s came off the market this week. Want an agent\'s take on where that leaves you?', $zip );
	}

	/**
	 * The seller's weekly email body, or an empty array when there is nothing new to say.
	 * $fresh: views of similar homes first seen since the last email; $cuts: views of similar homes cut since then.
	 */
	public static function digest_lines( $zip, array $fresh, array $cuts, $total, $dashboard, array $prompt = array() ) {
		if ( self::gone_only( $fresh, $cuts, $prompt ) ) {
			return array(
				self::gone_sentence( $zip ),
				'',
				'Talk to an agent: ' . $prompt['url'],
				'',
				'See your dashboard: ' . $dashboard,
				'You can turn these emails off there too.',
			);
		}
		if ( ! $fresh && ! $cuts ) {
			return array();
		}
		$lines = array( sprintf( 'This week in %s there are %d homes for sale like yours.', $zip, (int) $total ), '' );
		if ( $fresh ) {
			$lines[] = 1 === count( $fresh ) ? 'New on the market:' : sprintf( '%d new on the market:', count( $fresh ) );
			foreach ( array_slice( $fresh, 0, self::MAX_SHOWN ) as $view ) {
				$lines[] = '- ' . self::facts_text( $view ) . ' at $' . number_format( $view['price'] ) . ( $view['byOwner'] ? ' (for sale by owner)' : '' );
			}
			$lines[] = '';
		}
		if ( $cuts ) {
			$lines[] = 1 === count( $cuts ) ? 'Price cut:' : sprintf( '%d price cuts:', count( $cuts ) );
			foreach ( array_slice( $cuts, 0, self::MAX_SHOWN ) as $view ) {
				$lines[] = '- ' . self::facts_text( $view ) . ' now $' . number_format( $view['price'] ) . ( null !== $view['cutPct'] ? sprintf( ', down %s%%', rtrim( rtrim( number_format( $view['cutPct'], 1 ), '0' ), '.' ) ) : '' );
			}
			$lines[] = '';
		}
		if ( $prompt ) {
			$lines[] = $prompt['line'];
			$lines[] = 'Talk to an agent: ' . $prompt['url'];
			$lines[] = '';
		}
		$lines[] = 'See them all on your dashboard: ' . $dashboard;
		$lines[] = 'You can turn these emails off there too.';
		return $lines;
	}

	/**
	 * The same email as HTML, in the site's colors: a heading, three counts, the new homes and price
	 * cuts as rows, and a dashboard button. Inline styles and tables only, so mail apps show it as
	 * meant. Facts only, as in the text version: no street, photo or link to another site.
	 * Empty when there is nothing new. Pure: the site name and URLs come in as arguments.
	 */
	public static function digest_html( $zip, array $fresh, array $cuts, $total, $dashboard, $site, $home, array $prompt = array(), $off = '' ) {
		$quiet = self::gone_only( $fresh, $cuts, $prompt );
		if ( ! $fresh && ! $cuts && ! $quiet ) {
			return '';
		}
		$e      = static function ( $v ) {
			return htmlspecialchars( (string) $v, ENT_QUOTES, 'UTF-8' );
		};
		$font   = 'font-family:Arial,Helvetica,sans-serif;';
		$navy   = '#1f3a5f';
		$orange = '#c2541f';
		$ink    = '#1b2433';
		$muted  = '#6b7280';
		$money  = static function ( $n ) {
			return '$' . number_format( (float) $n );
		};
		$title  = sprintf( 'Your competition in %s this week', $zip );

		$html  = '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . $e( $title ) . '</title></head>';
		$html .= '<body style="margin:0;padding:0;background:#eef4fa;">';
		$html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#eef4fa;"><tr><td align="center" style="padding:24px 12px;">';
		$html .= '<table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:600px;background:#ffffff;border-radius:10px;overflow:hidden;">';
		$html .= '<tr><td style="padding:18px 24px;background:' . $navy . ';' . $font . 'font-size:18px;font-weight:bold;"><a href="' . $e( $home ) . '" style="color:#ffffff;text-decoration:none;">' . $e( $site ) . '</a></td></tr>';
		$html .= '<tr><td style="padding:24px 24px 8px;' . $font . 'color:' . $ink . ';"><h1 style="margin:0 0 8px;font-size:22px;line-height:28px;color:' . $navy . ';">' . $e( $title ) . '</h1>';
		$html .= '<p style="margin:0;font-size:15px;line-height:22px;color:#4b5563;">' . $e( $quiet ? self::gone_sentence( $zip ) : 'Here is what changed since your last email among the homes for sale like yours.' ) . '</p></td></tr>';

		// Three counts across.
		$tile  = static function ( $n, $label, $color ) use ( $e, $font ) {
			return '<td width="33%" style="padding:6px;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#f5f7fa;border-radius:8px;"><tr><td align="center" style="padding:14px 6px;' . $font . '"><div style="font-size:26px;line-height:30px;font-weight:bold;color:' . $color . ';">' . $e( $n ) . '</div><div style="font-size:12px;line-height:16px;color:#6b7280;">' . $e( $label ) . '</div></td></tr></table></td>';
		};
		if ( ! $quiet ) {
			$html .= '<tr><td style="padding:12px 18px 4px;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>';
			$html .= $tile( (int) $total, 'homes like yours', $navy ) . $tile( count( $fresh ), 'new this week', $navy ) . $tile( count( $cuts ), 'price cuts', $orange );
			$html .= '</tr></table></td></tr>';
		}

		$section = static function ( $heading, array $views, $is_cut ) use ( $e, $font, $navy, $orange, $ink, $muted, $money ) {
			$out  = '<tr><td style="padding:18px 24px 0;' . $font . '"><h2 style="margin:0 0 8px;font-size:16px;line-height:22px;color:' . $navy . ';">' . $e( $heading ) . '</h2>';
			$out .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border:1px solid #e3e7ec;border-radius:8px;">';
			foreach ( array_values( $views ) as $i => $view ) {
				$border = $i ? 'border-top:1px solid #e3e7ec;' : '';
				$tag    = '';
				if ( $is_cut && null !== $view['cutPct'] ) {
					$tag = '<span style="display:inline-block;margin-left:6px;padding:2px 8px;border-radius:999px;background:#fdf4ec;color:' . $orange . ';font-size:12px;font-weight:bold;">Down ' . $e( rtrim( rtrim( number_format( $view['cutPct'], 1 ), '0' ), '.' ) ) . '%</span>';
				} elseif ( ! $is_cut && ! empty( $view['byOwner'] ) ) {
					$tag = '<span style="display:inline-block;margin-left:6px;padding:2px 8px;border-radius:999px;background:#eef4fa;color:' . $navy . ';font-size:12px;font-weight:bold;">By owner</span>';
				}
				$out .= '<tr><td style="padding:12px 14px;' . $border . $font . 'font-size:15px;line-height:22px;color:' . $ink . ';">' . $e( self::facts_text( $view ) ) . $tag . '</td>';
				$out .= '<td align="right" style="padding:12px 14px;' . $border . $font . 'font-size:15px;line-height:22px;font-weight:bold;color:' . $ink . ';white-space:nowrap;">' . ( $is_cut ? '<span style="font-weight:normal;color:' . $muted . ';">now </span>' : '' ) . $e( $money( $view['price'] ) ) . '</td></tr>';
			}
			return $out . '</table></td></tr>';
		};
		if ( $fresh ) {
			$html .= $section( 1 === count( $fresh ) ? 'New on the market' : sprintf( '%d new on the market', count( $fresh ) ), array_slice( $fresh, 0, self::MAX_SHOWN ), false );
		}
		if ( $cuts ) {
			$html .= $section( 1 === count( $cuts ) ? 'Price cut' : sprintf( '%d price cuts', count( $cuts ) ), array_slice( $cuts, 0, self::MAX_SHOWN ), true );
		}

		if ( $prompt ) {
			$html .= '<tr><td style="padding:24px 24px 0;' . $font . '">' . ( $quiet ? '' : '<p style="margin:0 0 10px;font-size:15px;line-height:22px;color:' . $ink . ';">' . $e( $prompt['line'] ) . '</p>' );
			$html .= '<a href="' . $e( $prompt['url'] ) . '" style="display:inline-block;border:2px solid ' . $navy . ';color:' . $navy . ';font-size:15px;font-weight:bold;text-decoration:none;padding:10px 20px;border-radius:8px;">Talk to an agent</a></td></tr>';
		}
		$html .= '<tr><td style="padding:24px 24px 8px;' . $font . '"><a href="' . $e( $dashboard ) . '" style="display:inline-block;background:' . $orange . ';color:#ffffff;font-size:15px;font-weight:bold;text-decoration:none;padding:12px 22px;border-radius:8px;">' . ( $quiet ? 'See your dashboard' : 'See them all on your dashboard' ) . '</a></td></tr>';
		$html .= '<tr><td style="padding:16px 24px 24px;' . $font . 'font-size:12px;line-height:18px;color:' . $muted . ';">You get this weekly email because it is on for your listing. You can <a href="' . $e( $dashboard ) . '" style="color:' . $muted . ';">turn it off on your dashboard</a>.' . ( '' !== $off ? ' <a href="' . $e( $off ) . '" style="color:' . $muted . ';">Turn off market emails</a>' : '' ) . '<br>' . $e( $site ) . ' &middot; <a href="' . $e( $home ) . '" style="color:' . $muted . ';">' . $e( preg_replace( '#^https?://|/$#', '', (string) $home ) ) . '</a></td></tr>';
		$html .= '</table></td></tr></table></body></html>';
		return $html;
	}

	/* ---------- Which listings and ZIPs ---------- */

	/** Statuses whose seller gets the panel: live, or not listed yet. */
	public static function watched_statuses() {
		return array_merge( Data_Model::live_statuses(), array( 'draft', 'pending', Data_Model::ST_AWAITING ) );
	}

	/** Owner listings (not Zillow imports) that are live or not listed yet, as post ids. */
	public static function watched_listings() {
		return get_posts(
			array(
				'post_type'      => Data_Model::POST_TYPE,
				'post_status'    => self::watched_statuses(),
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_query'     => Zillow::not_zillow_meta_query(), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			)
		);
	}

	public static function is_watched( $post ) {
		return $post && ! Zillow::is_zillow( $post ) && in_array( $post->post_status, self::watched_statuses(), true ) && '' !== self::clean_zip( Repository::get_field( $post->ID, 'zip' ) );
	}

	/** The weekly email setting for a listing: on by default once live, off before. */
	public static function email_on( $post ) {
		$set = (string) get_post_meta( $post->ID, self::EMAIL_META, true );
		if ( 'on' === $set || 'off' === $set ) {
			return 'on' === $set;
		}
		return in_array( $post->post_status, Data_Model::live_statuses(), true );
	}

	/** The dashboard switch and the email link both come through here. */
	public static function set_email( $post_id, $on ) {
		update_post_meta( $post_id, self::EMAIL_META, $on ? 'on' : 'off' );
		if ( $on && ! get_post_meta( $post_id, self::SENT_META, true ) ) {
			// Switching on starts from now, so the first email isn't a backlog.
			update_post_meta( $post_id, self::SENT_META, time() );
		}
	}

	/* ---------- The "turn off market emails" link ---------- */

	/** Signs one listing's turn-off link. Derived from the site salt, so nothing is stored; it doesn't expire. */
	public static function off_token( $post_id ) {
		$key = hash_hmac( 'sha256', 'fsbo-market-off', wp_salt( 'auth' ) );
		return rtrim( strtr( base64_encode( hash_hmac( 'sha256', 'market-off|' . (int) $post_id, $key, true ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/** The listing ID and its token only: never anything about the seller. */
	public static function off_url( $post_id ) {
		return add_query_arg( array( 'fsbo_market' => 'off', 'l' => (int) $post_id, 't' => self::off_token( $post_id ) ), home_url( '/' ) );
	}

	/** The headers that give mail apps their own unsubscribe button (RFC 8058). */
	public static function off_headers( $url ) {
		return array(
			'List-Unsubscribe: <' . $url . '>',
			'List-Unsubscribe-Post: List-Unsubscribe=One-Click',
		);
	}

	/**
	 * A GET only asks, since mail scanners open links. A POST turns the emails off: the page's button, or a mail
	 * app's one-click unsubscribe. Only bad links count toward the limit, as mail apps post from shared addresses.
	 */
	public static function maybe_handle_link() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['fsbo_market'] ) || 'off' !== $_GET['fsbo_market'] ) {
			return;
		}
		$id    = isset( $_GET['l'] ) && is_scalar( $_GET['l'] ) ? (int) $_GET['l'] : 0;
		$token = isset( $_GET['t'] ) && is_string( $_GET['t'] ) ? sanitize_text_field( wp_unslash( $_GET['t'] ) ) : '';
		// phpcs:enable
		nocache_headers();
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		do_action( 'litespeed_control_set_nocache', 'fsbo' );
		header( 'X-Robots-Tag: noindex' );
		header( 'Referrer-Policy: same-origin' );

		$post = $id > 0 && hash_equals( self::off_token( $id ), $token ) ? get_post( $id ) : null;
		if ( ! $post || Data_Model::POST_TYPE !== $post->post_type ) {
			if ( ! Security::hit( 'market_off_bad:' . Security::ip_hash(), 30, HOUR_IN_SECONDS ) ) {
				Alerts::page( 429, __( 'Too many tries', 'dos-fsbo-core' ), '<p>' . esc_html__( 'Please wait a little and try again.', 'dos-fsbo-core' ) . '</p>' );
				return;
			}
			Alerts::page( 403, __( 'Link not valid', 'dos-fsbo-core' ), '<p>' . esc_html__( "This link isn't valid.", 'dos-fsbo-core' ) . '</p>' );
			return;
		}
		if ( 'POST' === ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' ) ) {
			self::set_email( $post->ID, false );
			Alerts::page( 200, __( 'Market emails are off', 'dos-fsbo-core' ), '<p>' . esc_html__( 'Market emails are off for this listing. You can turn them back on from your dashboard.', 'dos-fsbo-core' ) . '</p>' );
			return;
		}
		Alerts::page(
			200,
			/* translators: %s: address. */
			sprintf( __( 'Turn off market emails for %s?', 'dos-fsbo-core' ), html_entity_decode( Mailer::address_line( $post->ID ), ENT_QUOTES ) ),
			'<form method="post" action="' . esc_url( self::off_url( $post->ID ) ) . '"><button type="submit" class="fsbo-button fsbo-button-primary">' . esc_html__( 'Turn off market emails', 'dos-fsbo-core' ) . '</button></form>'
		);
	}

	/** The listing's own Zillow id, when it has a Zillow twin, so the home is never its own competitor. */
	private static function own_zpid( $post_id ) {
		$zpid = (string) Repository::get_field( $post_id, 'zpid' );
		if ( '' === $zpid && preg_match( '/(\d+)_zpid/', (string) get_post_meta( $post_id, Zillow::TWIN_URL, true ), $m ) ) {
			$zpid = $m[1];
		}
		return $zpid;
	}

	/* ---------- REST ---------- */

	public static function register_routes() {
		register_rest_route(
			Rest::NAMESPACE_V1,
			'/competition/zips',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'route_zips' ),
				'permission_callback' => array( Zillow::class, 'can_import' ),
			)
		);
		register_rest_route(
			Rest::NAMESPACE_V1,
			'/competition/rows',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'route_rows' ),
				'permission_callback' => array( Zillow::class, 'can_import' ),
			)
		);
		register_rest_route(
			Rest::NAMESPACE_V1,
			'/competition/sold',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'route_sold' ),
				'permission_callback' => array( Zillow::class, 'can_import' ),
			)
		);
		register_rest_route(
			Rest::NAMESPACE_V1,
			'/competition/done',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'route_done' ),
				'permission_callback' => array( Zillow::class, 'can_import' ),
			)
		);
		register_rest_route(
			Rest::NAMESPACE_V1,
			'/my/listings/(?P<id>\d+)/competition',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'route_mine' ),
					'permission_callback' => array( Rest::class, 'is_owner' ),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'route_email' ),
					'permission_callback' => array( Rest::class, 'is_owner' ),
					'args'                => array(
						'email' => array( 'type' => 'boolean', 'required' => true ),
					),
				),
			)
		);
	}

	/** The ZIPs to check this week, with how many sellers each one serves. ZIPs only: no addresses leave WordPress. */
	public static function route_zips() {
		$zips = array();
		foreach ( self::watched_listings() as $id ) {
			$zip = self::clean_zip( Repository::get_field( $id, 'zip' ) );
			if ( '' !== $zip ) {
				$zips[ $zip ] = isset( $zips[ $zip ] ) ? $zips[ $zip ] + 1 : 1;
			}
		}
		ksort( $zips );
		$out = array();
		foreach ( $zips as $zip => $n ) {
			$out[] = array( 'zip' => (string) $zip, 'listings' => $n );
		}
		return rest_ensure_response( $out );
	}

	/**
	 * One ZIP's homes for sale, all in one request: { zip, complete, rows: [ { zpid, ptype, beds, baths, sqft, price, byOwner, listedAt } ] }.
	 * With complete=true, homes on file for the ZIP that weren't reported are marked gone, and the week's count is saved.
	 */
	public static function route_rows( \WP_REST_Request $request ) {
		global $wpdb;
		$body     = $request->get_json_params();
		$zip      = is_array( $body ) && isset( $body['zip'] ) ? self::clean_zip( $body['zip'] ) : '';
		$rows     = is_array( $body ) && isset( $body['rows'] ) && is_array( $body['rows'] ) ? array_slice( $body['rows'], 0, self::MAX_ROWS ) : array();
		$complete = is_array( $body ) && ! empty( $body['complete'] ) && rest_sanitize_boolean( $body['complete'] );
		// A full batch may have been cut off, so a home missing from it isn't known to be off the market.
		$truncated = is_array( $body ) && isset( $body['rows'] ) && is_array( $body['rows'] ) && count( $body['rows'] ) >= self::MAX_ROWS;
		if ( '' === $zip ) {
			return new \WP_Error( 'fsbo_bad_zip', 'A five-digit zip is required.', array( 'status' => 400 ) );
		}
		$now   = gmdate( 'Y-m-d H:i:s' );
		$table = self::homes_table();
		// The first check of a ZIP sets the baseline: those homes aren't "new this week".
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$first = ! (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::weeks_table() . ' WHERE zip = %s', $zip ) );
		$count = array( 'added' => 0, 'updated' => 0, 'cuts' => 0, 'skipped' => 0, 'gone' => 0 );
		$seen  = array();
		foreach ( $rows as $raw ) {
			$row = self::clean_row( $raw );
			if ( ! $row || isset( $seen[ $row['zpid'] ] ) ) {
				$count['skipped']++;
				continue;
			}
			$seen[ $row['zpid'] ] = true;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$old = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . $table . ' WHERE zpid = %s', $row['zpid'] ) );
			if ( $old ) {
				$data        = self::changes( $old, $row, $now );
				$data['zip'] = $zip;
				if ( isset( $data['last_cut_at'] ) ) {
					$count['cuts']++;
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				$wpdb->update( $table, $data, array( 'id' => (int) $old->id ) );
				$count['updated']++;
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				$wpdb->insert(
					$table,
					$row + array(
						'zip'         => $zip,
						'first_price' => $row['price'],
						'baseline'    => $first ? 1 : 0,
						'first_seen'  => $now,
						'last_seen'   => $now,
					)
				);
				$count['added']++;
			}
		}
		if ( $complete && ! $truncated ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$count['gone'] = (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . $table . ' SET gone_at = %s WHERE zip = %s AND gone_at IS NULL AND last_seen < %s', $now, $zip, $now ) );
		}
		if ( $complete ) {
			self::save_week( $zip, $now );
		}
		return rest_ensure_response( array( 'zip' => $zip, 'first' => $first, 'complete' => $complete ) + $count );
	}

	/**
	 * One ZIP's recent sales: { zip, complete, rows: [ { zpid, ptype, beds, baths, sqft, price, soldDate, daysOnMarket } ] }.
	 * A home already on file is updated. With complete=true the ZIP counts as checked, unless the batch was full
	 * (it may have been cut off) or rows were posted and none could be saved; the response's complete says which.
	 */
	public static function route_sold( \WP_REST_Request $request ) {
		$body     = $request->get_json_params();
		$zip      = is_array( $body ) && isset( $body['zip'] ) ? self::clean_zip( $body['zip'] ) : '';
		$posted   = is_array( $body ) && isset( $body['rows'] ) && is_array( $body['rows'] ) ? count( $body['rows'] ) : 0;
		$rows     = $posted ? array_slice( $body['rows'], 0, self::MAX_ROWS ) : array();
		$complete = is_array( $body ) && ! empty( $body['complete'] ) && rest_sanitize_boolean( $body['complete'] );
		if ( '' === $zip ) {
			return new \WP_Error( 'fsbo_bad_zip', 'A five-digit zip is required.', array( 'status' => 400 ) );
		}
		$now_ts = time();
		$now    = gmdate( 'Y-m-d H:i:s', $now_ts );
		$count  = array( 'added' => 0, 'updated' => 0, 'skipped' => $posted - count( $rows ) );
		$seen   = array();
		foreach ( $rows as $raw ) {
			$row = self::clean_sold_row( $raw, $now_ts );
			if ( ! $row || isset( $seen[ $row['zpid'] ] ) ) {
				$count['skipped']++;
				continue;
			}
			$seen[ $row['zpid'] ] = true;
			$result               = self::upsert_sold( $zip, $row, $now );
			if ( false === $result ) {
				$count['skipped']++;
			} else {
				// MySQL reports 1 row for an insert, 2 for a change and 0 for none.
				$count[ 1 === (int) $result ? 'added' : 'updated' ]++;
			}
		}
		$complete = $complete && $posted < self::MAX_ROWS && ( ! $posted || $count['added'] + $count['updated'] > 0 );
		if ( $complete ) {
			$checked         = (array) get_option( self::SOLD_OPTION, array() );
			$checked[ $zip ] = $now_ts;
			$checked         = array_filter(
				$checked,
				static function ( $ts ) use ( $now_ts ) {
					return (int) $ts >= $now_ts - 60 * DAY_IN_SECONDS;
				}
			);
			update_option( self::SOLD_OPTION, $checked, false );
		}
		return rest_ensure_response( array( 'zip' => $zip, 'complete' => $complete ) + $count );
	}

	/** One statement, so two posts at once can't both insert a home. Returns the affected rows, or false. */
	private static function upsert_sold( $zip, array $row, $now ) {
		global $wpdb;
		// prepare() has no NULL, so a missing fact is written as one here.
		$value = static function ( $format, $v ) use ( $wpdb ) {
			return null === $v ? 'NULL' : $wpdb->prepare( $format, $v ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		};
		$values = array(
			$value( '%s', $row['zpid'] ),
			$value( '%s', $zip ),
			$value( '%s', $row['ptype'] ),
			$value( '%d', $row['beds'] ),
			$value( '%s', null === $row['baths'] ? null : number_format( $row['baths'], 1, '.', '' ) ),
			$value( '%d', $row['sqft'] ),
			$value( '%d', $row['price'] ),
			$value( '%s', $row['sold_on'] ),
			$value( '%d', $row['days_on_market'] ),
			$value( '%s', $now ),
			$value( '%s', $now ),
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared
		return $wpdb->query(
			'INSERT INTO ' . self::sold_table() . ' (zpid, zip, ptype, beds, baths, sqft, price, sold_on, days_on_market, first_seen, last_seen) VALUES (' . implode( ', ', $values ) . ')
			ON DUPLICATE KEY UPDATE zip = VALUES(zip), ptype = VALUES(ptype), beds = VALUES(beds), baths = VALUES(baths), sqft = VALUES(sqft), price = VALUES(price), sold_on = VALUES(sold_on), days_on_market = VALUES(days_on_market), last_seen = VALUES(last_seen)'
		);
	}

	/** The run is over: send the weekly emails a few minutes from now (once, however often this is called). */
	public static function route_done() {
		if ( ! wp_next_scheduled( self::DIGEST_HOOK ) ) {
			wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, self::DIGEST_HOOK );
		}
		return rest_ensure_response( array( 'scheduled' => true ) );
	}

	/** Homes for sale now in a ZIP, as table rows. */
	private static function active_in( $zip ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::homes_table() . ' WHERE zip = %s AND gone_at IS NULL ORDER BY price ASC', $zip ), ARRAY_A );
	}

	/** Every home on file for a ZIP, gone ones included, cheapest first. */
	private static function rows_in( $zip ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::homes_table() . ' WHERE zip = %s ORDER BY price ASC', $zip ), ARRAY_A );
	}

	/** True when a complete check of the ZIP was saved in the week. */
	private static function checked_in( $zip, $week ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::weeks_table() . ' WHERE zip = %s AND week = %s', $zip, $week ) );
	}

	private static function save_week( $zip, $now ) {
		global $wpdb;
		$now_ts = (int) strtotime( $now . ' UTC' );
		$homes  = self::active_in( $zip );
		$new    = 0;
		$cuts   = 0;
		foreach ( $homes as $home ) {
			$view = self::home_view( $home, $now_ts );
			$new += $view['isNew'] ? 1 : 0;
			$cuts += null !== $view['cutPct'] ? 1 : 0;
		}
		$median = self::median( wp_list_pluck( $homes, 'price' ) );
		$week   = self::week_of( $now_ts );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO ' . self::weeks_table() . ' (week, zip, homes, new_homes, cuts, median_price, checked_at) VALUES (%s, %s, %d, %d, %d, %d, %s)
				ON DUPLICATE KEY UPDATE homes = VALUES(homes), new_homes = VALUES(new_homes), cuts = VALUES(cuts), median_price = VALUES(median_price), checked_at = VALUES(checked_at)',
				$week,
				$zip,
				count( $homes ),
				$new,
				$cuts,
				null === $median ? 0 : (int) round( $median ),
				$now
			)
		);
	}

	/** The seller's facts that decide which homes are "like yours". */
	private static function mine( $post_id ) {
		return array(
			'ptype' => (string) Repository::get_field( $post_id, 'property_type' ),
			'beds'  => (int) Repository::get_field( $post_id, 'beds' ),
			'sqft'  => (int) Repository::get_field( $post_id, 'sqft' ),
		);
	}

	/**
	 * Work out a listing's market event after a check and keep it. It covers what changed since the last event, and
	 * never more than the past week. A later run in the same week replaces the event when something else changed,
	 * but only the call that made the week's first event says 'created', so the email prompts once a week. When a
	 * new week's complete check finds nothing, the old event is deleted.
	 *
	 * @param \WP_Post   $post   Listing.
	 * @param int        $now_ts Time of the run.
	 * @param array|null $rows   The ZIP's rows_in(), when the caller already has them.
	 * @return array|null This week's event, with 'created', or null.
	 */
	public static function update_market( $post, $now_ts, $rows = null ) {
		$week = self::week_of( $now_ts );
		$old  = get_post_meta( $post->ID, self::MARKET_META, true );
		$old  = is_array( $old ) ? $old : null;
		$same = $old && $week === $old['week'];
		$zip  = self::clean_zip( Repository::get_field( $post->ID, 'zip' ) );
		if ( '' === $zip || ! self::comparable( $post->ID ) ) {
			return null;
		}
		$since = max( $now_ts - WEEK_IN_SECONDS, $old ? (int) $old['ts'] : 0 );
		$event = self::market_event( null === $rows ? self::rows_in( $zip ) : $rows, self::mine( $post->ID ), self::own_zpid( $post->ID ), $since );
		if ( ! $event ) {
			if ( $same ) {
				return array( 'created' => false ) + $old;
			}
			if ( $old && self::checked_in( $zip, $week ) ) {
				delete_post_meta( $post->ID, self::MARKET_META );
			}
			return null;
		}
		$event += array( 'zip' => $zip, 'week' => $week, 'ts' => $now_ts );
		update_post_meta( $post->ID, self::MARKET_META, $event );
		return array( 'created' => ! $same ) + $event;
	}

	/**
	 * Everything the dashboard panel shows for one listing.
	 *
	 * @param \WP_Post   $post   Listing.
	 * @param array|null $loaded Set to the queried 'rows' (gone homes included) and 'weeks', for market_summary.
	 */
	public static function payload( $post, &$loaded = null ) {
		global $wpdb;
		$zip   = self::clean_zip( Repository::get_field( $post->ID, 'zip' ) );
		$base  = array(
			'zip'     => $zip,
			'watched' => self::is_watched( $post ),
			'email'   => self::email_on( $post ),
			'checked' => false,
		);
		if ( ! $base['watched'] ) {
			return $base;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$weeks = $wpdb->get_results( $wpdb->prepare( 'SELECT week, homes, new_homes, cuts, median_price, checked_at FROM ' . self::weeks_table() . ' WHERE zip = %s ORDER BY week DESC LIMIT %d', $zip, self::TREND_WEEKS ), ARRAY_A );
		if ( ! $weeks ) {
			return $base;
		}
		$now_ts  = time();
		$own     = self::own_zpid( $post->ID );
		$mine    = self::mine( $post->ID );
		$all     = array();
		$similar = array();
		$rows    = self::rows_in( $zip );
		$loaded  = array( 'rows' => $rows, 'weeks' => $weeks );
		foreach ( $rows as $home ) {
			if ( ! empty( $home['gone_at'] ) || ( '' !== $own && $own === (string) $home['zpid'] ) ) {
				continue;
			}
			$view  = self::home_view( $home, $now_ts );
			$all[] = $view;
			if ( self::is_similar( $home, $mine ) ) {
				$similar[] = $view;
			}
		}
		$use   = count( $similar ) >= self::MIN_SIMILAR ? $similar : $all;
		$basis = count( $similar ) >= self::MIN_SIMILAR ? 'similar' : 'zip';
		// Newest and cut homes first, then by price, so the table leads with what changed.
		usort(
			$use,
			static function ( $a, $b ) {
				$ka = ( $a['isNew'] ? 0 : ( null !== $a['cutPct'] ? 1 : 2 ) );
				$kb = ( $b['isNew'] ? 0 : ( null !== $b['cutPct'] ? 1 : 2 ) );
				return $ka === $kb ? $a['price'] - $b['price'] : $ka - $kb;
			}
		);
		$trend = array();
		foreach ( array_reverse( $weeks ) as $week ) {
			$trend[] = array(
				'week'  => wp_date( 'M j', (int) strtotime( $week['week'] . ' 12:00:00 UTC' ) ),
				'homes' => (int) $week['homes'],
				'new'   => (int) $week['new_homes'],
				'cuts'  => (int) $week['cuts'],
			);
		}
		return array_merge(
			$base,
			array(
				'checked'     => true,
				'checkedAt'   => wp_date( 'F j', (int) strtotime( $weeks[0]['checked_at'] . ' UTC' ) ),
				'basis'       => $basis,
				'zipTotal'    => count( $all ),
				'total'       => count( $use ),
				'newThisWeek' => count( array_filter( wp_list_pluck( $use, 'isNew' ) ) ),
				'cutsThisWeek' => count( array_filter( $use, static function ( $v ) { return null !== $v['cutPct']; } ) ),
				'byOwner'     => count( array_filter( wp_list_pluck( $use, 'byOwner' ) ) ),
				'medianPrice' => self::median( wp_list_pluck( $use, 'price' ) ),
				'medianDays'  => self::median( wp_list_pluck( $use, 'daysListed' ) ),
				'trend'       => $trend,
				'homes'       => array_slice( $use, 0, self::MAX_SHOWN ),
			)
		);
	}

	/** Recent sales for a listing, or null when its ZIP has had no complete sold check in the last SOLD_FRESH days. */
	public static function sold_for( $post ) {
		global $wpdb;
		$zip     = self::clean_zip( Repository::get_field( $post->ID, 'zip' ) );
		$checked = (array) get_option( self::SOLD_OPTION, array() );
		$at      = '' !== $zip && isset( $checked[ $zip ] ) ? (int) $checked[ $zip ] : 0;
		if ( $at < time() - self::SOLD_FRESH * DAY_IN_SECONDS ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::sold_table() . ' WHERE zip = %s', $zip ), ARRAY_A );
		return self::sold_summary( $rows, self::mine( $post->ID ), self::own_zpid( $post->ID ), time() ) + array( 'checkedAt' => wp_date( 'F j', $at ) );
	}

	/**
	 * Homes for sale four weeks ago, counted like the current total: the seller's own left out, and for basis
	 * 'similar' only the homes like theirs. Gone homes are kept GONE_KEEP (30) days, longer than these 28, so
	 * none that were for sale then has been purged.
	 */
	public static function month_ago( array $rows, array $mine, $own_zpid, $basis, $now_ts ) {
		$then  = gmdate( 'Y-m-d H:i:s', $now_ts - 28 * DAY_IN_SECONDS );
		$count = 0;
		foreach ( $rows as $home ) {
			if ( $home['first_seen'] > $then || ( ! empty( $home['gone_at'] ) && $home['gone_at'] <= $then ) ) {
				continue;
			}
			if ( '' !== (string) $own_zpid && (string) $own_zpid === (string) $home['zpid'] ) {
				continue;
			}
			if ( 'similar' === $basis && ! self::is_similar( $home, $mine ) ) {
				continue;
			}
			++$count;
		}
		return $count;
	}

	/**
	 * The market summary for the 30-day card and email: the weekly check and recent sales, only what there is.
	 * Null when there is neither. A for-sale check older than FOR_SALE_FRESH days counts as none. monthAgo is given
	 * once the ZIP has been checked for 28 days; before that the first check's homes would look new.
	 */
	public static function market_summary( $post ) {
		$loaded  = null;
		$data    = self::payload( $post, $loaded );
		$sold    = self::sold_for( $post );
		$sold    = $sold && $sold['count'] ? $sold : null;
		$checked = ! empty( $data['checked'] ) && (int) strtotime( $loaded['weeks'][0]['checked_at'] . ' UTC' ) >= time() - self::FOR_SALE_FRESH * DAY_IN_SECONDS;
		if ( ! $checked && ! $sold ) {
			return null;
		}
		$zip   = self::clean_zip( Repository::get_field( $post->ID, 'zip' ) );
		$mine  = self::mine( $post->ID );
		$facts = self::similar_text( $mine );
		// With no facts to compare, every home counts as "like yours": call it the ZIP.
		if ( '' === $facts ) {
			$data['basis'] = 'zip';
			if ( $sold ) {
				$sold['basis'] = 'zip';
			}
		}
		$price = (int) Repository::get_field( $post->ID, 'price' );
		$out   = array(
			'zip'      => $zip,
			'basis'    => $checked ? $data['basis'] : $sold['basis'],
			'price'    => $price > 0 ? $price : null,
			'daysLive' => Agent_Requests::days_live( $post ),
		);
		if ( $checked ) {
			// The weeks are newest first: the last one is the oldest check loaded.
			$oldest = (int) strtotime( $loaded['weeks'][ count( $loaded['weeks'] ) - 1 ]['checked_at'] . ' UTC' );
			$out   += array(
				'total'        => $data['total'],
				'monthAgo'     => $oldest <= time() - 28 * DAY_IN_SECONDS ? self::month_ago( $loaded['rows'], $mine, self::own_zpid( $post->ID ), $data['basis'], time() ) : null,
				'medianPrice'  => null === $data['medianPrice'] ? null : (int) round( $data['medianPrice'] ),
				'medianDays'   => null === $data['medianDays'] ? null : (int) round( $data['medianDays'] ),
				'cutsThisWeek' => $data['cutsThisWeek'],
				'checkedAt'    => $data['checkedAt'],
			);
		}
		if ( $sold ) {
			$out['sold'] = array_intersect_key( $sold, array( 'basis' => 1, 'count' => 1, 'medianPrice' => 1, 'medianDays' => 1 ) );
			$out        += array( 'checkedAt' => $sold['checkedAt'] );
		}
		$similar            = 'similar' === $out['basis'] || ( $sold && 'similar' === $sold['basis'] );
		$out['similarText'] = $similar ? $facts : sprintf( $checked ? 'all homes for sale in %s' : 'all homes sold in %s', $zip );
		return $out;
	}

	public static function route_mine( \WP_REST_Request $request ) {
		return rest_ensure_response( self::payload( Repository::listing( $request['id'] ) ) );
	}

	public static function route_email( \WP_REST_Request $request ) {
		$post = Repository::listing( $request['id'] );
		self::set_email( $post->ID, rest_sanitize_boolean( $request['email'] ) );
		return rest_ensure_response( self::payload( $post ) );
	}

	/* ---------- Weekly email and cleanup ---------- */

	public static function send_digests() {
		$dashboard = Lifecycle::page_url( 'dashboard' );
		$now_ts    = time();
		// Homes by ZIP, so sellers who share one share the query.
		$zips      = array();
		foreach ( self::watched_listings() as $id ) {
			$post = get_post( $id );
			if ( ! $post ) {
				continue;
			}
			$zip = self::clean_zip( Repository::get_field( $id, 'zip' ) );
			if ( '' !== $zip && ! isset( $zips[ $zip ] ) ) {
				$zips[ $zip ] = self::rows_in( $zip );
			}
			$rows = '' !== $zip ? $zips[ $zip ] : array();
			// For every watched listing: the dashboard prompt doesn't depend on the email.
			$event = self::update_market( $post, $now_ts, $rows );
			if ( ! self::email_on( $post ) ) {
				continue;
			}
			$to = Mailer::seller_email( $post );
			if ( '' === $to ) {
				continue;
			}
			$since = (int) get_post_meta( $id, self::SENT_META, true );
			if ( ! $since ) {
				// First time on: nothing is "since the last email" yet. Start the clock.
				update_post_meta( $id, self::SENT_META, $now_ts );
				continue;
			}
			$own   = self::own_zpid( $id );
			$mine  = self::mine( $id );
			$fresh = array();
			$cuts  = array();
			$total = 0;
			foreach ( $rows as $home ) {
				if ( ! empty( $home['gone_at'] ) || ( '' !== $own && $own === (string) $home['zpid'] ) || ! self::is_similar( $home, $mine ) ) {
					continue;
				}
				$total++;
				$view = self::home_view( $home, $now_ts );
				if ( empty( $home['baseline'] ) && (int) strtotime( $home['first_seen'] . ' UTC' ) > $since ) {
					$fresh[] = $view;
				} elseif ( ! empty( $home['last_cut_at'] ) && (int) strtotime( $home['last_cut_at'] . ' UTC' ) > $since ) {
					$view['cutPct'] = (float) $home['last_cut_pct'];
					$cuts[]         = $view;
				}
			}
			$prompt = array();
			$market = $event && $event['created'] ? Agent_Requests::market_for( $post, Activity::summary( $id ) ) : null;
			if ( $market ) {
				$prompt = self::market_prompt( $market['type'], add_query_arg( array( 'fsbo_agent' => $market['trigger'], 'fsbo_for' => (int) $id ), $dashboard ) );
			}
			// With nothing else to say, the prompt never makes a second email in a week.
			if ( ! $fresh && ! $cuts && self::week_of( $since ) === self::week_of( $now_ts ) ) {
				$prompt = array();
			}
			$lines = self::digest_lines( $zip, $fresh, $cuts, $total, $dashboard, $prompt );
			if ( ! $lines ) {
				continue;
			}
			$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
			$off  = self::off_url( $id );
			$html = self::digest_html( $zip, $fresh, $cuts, $total, $dashboard, $site, home_url( '/' ), $prompt, $off );
			$text = implode( "\n", $lines ) . "\nTurn off market emails: " . $off . "\n\n-- \n" . $site . "\n" . home_url( '/' ) . "\n";
			if ( Mailer::send_html( $to, sprintf( 'Your competition in %s this week', $zip ), $html, $text, self::off_headers( $off ) ) ) {
				update_post_meta( $id, self::SENT_META, $now_ts );
			}
		}
	}

	/** Daily: homes gone for 30 days, weeks older than 26 and sales older than 120 days go. */
	public static function purge() {
		global $wpdb;
		$gone = gmdate( 'Y-m-d H:i:s', time() - self::GONE_KEEP * DAY_IN_SECONDS );
		$week = gmdate( 'Y-m-d', time() - self::WEEKS_KEEP * WEEK_IN_SECONDS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::homes_table() . ' WHERE gone_at IS NOT NULL AND gone_at < %s', $gone ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::weeks_table() . ' WHERE week < %s', $week ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::sold_table() . ' WHERE sold_on < %s', gmdate( 'Y-m-d', time() - self::SOLD_KEEP * DAY_IN_SECONDS ) ) );
	}
}
