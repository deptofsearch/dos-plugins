<?php
/**
 * "Your competition": a weekly look at the other homes for sale in each seller's ZIP.
 *
 * A weekly workflow (outside WordPress) asks fsbo/v1/competition/zips which ZIPs to check: only ZIPs with a seller's
 * home that is live or not yet listed (draft, pending, awaiting payment). It searches each ZIP once and posts the
 * homes for sale to fsbo/v1/competition/rows. WordPress keeps one row per home, notices price cuts, marks homes that
 * are gone, and records a weekly count per ZIP for the 12-week trend.
 *
 * What is kept about a competing home: beds, baths, size, type, price, cuts and dates. No street address, photo or
 * link is stored or shown, and the panel is only for the listing's seller (behind sign-in). Homes gone for 30 days
 * are deleted; weekly counts are kept 26 weeks.
 *
 * The seller's weekly email (new homes like theirs and price cuts) is on by default once the listing is live and off
 * before it is listed; the seller can switch it either way on the dashboard.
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

	public static function hooks() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( Lifecycle::CRON_HOOK, array( __CLASS__, 'purge' ), 50 );
		add_action( self::DIGEST_HOOK, array( __CLASS__, 'send_digests' ) );
	}

	public static function homes_table() {
		global $wpdb;
		return $wpdb->prefix . 'fsbo_zip_listings';
	}

	public static function weeks_table() {
		global $wpdb;
		return $wpdb->prefix . 'fsbo_zip_weeks';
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
	public static function digest_html( $zip, array $fresh, array $cuts, $total, $dashboard, $site, $home, array $prompt = array() ) {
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
		$html .= '<tr><td style="padding:16px 24px 24px;' . $font . 'font-size:12px;line-height:18px;color:' . $muted . ';">You get this weekly email because it is on for your listing. You can <a href="' . $e( $dashboard ) . '" style="color:' . $muted . ';">turn it off on your dashboard</a>.<br>' . $e( $site ) . ' &middot; <a href="' . $e( $home ) . '" style="color:' . $muted . ';">' . $e( preg_replace( '#^https?://|/$#', '', (string) $home ) ) . '</a></td></tr>';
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

	/** Everything the dashboard panel shows for one listing. */
	public static function payload( $post ) {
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
		foreach ( self::active_in( $zip ) as $home ) {
			if ( '' !== $own && $own === (string) $home['zpid'] ) {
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

	public static function route_mine( \WP_REST_Request $request ) {
		return rest_ensure_response( self::payload( Repository::listing( $request['id'] ) ) );
	}

	public static function route_email( \WP_REST_Request $request ) {
		$post = Repository::listing( $request['id'] );
		update_post_meta( $post->ID, self::EMAIL_META, rest_sanitize_boolean( $request['email'] ) ? 'on' : 'off' );
		if ( rest_sanitize_boolean( $request['email'] ) && ! get_post_meta( $post->ID, self::SENT_META, true ) ) {
			// Switching on starts from now, so the first email isn't a backlog.
			update_post_meta( $post->ID, self::SENT_META, time() );
		}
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
			$html = self::digest_html( $zip, $fresh, $cuts, $total, $dashboard, $site, home_url( '/' ), $prompt );
			$text = implode( "\n", $lines ) . "\n\n-- \n" . $site . "\n" . home_url( '/' ) . "\n";
			if ( Mailer::send_html( $to, sprintf( 'Your competition in %s this week', $zip ), $html, $text ) ) {
				update_post_meta( $id, self::SENT_META, $now_ts );
			}
		}
	}

	/** Daily: homes gone for 30 days and weeks older than 26 go. */
	public static function purge() {
		global $wpdb;
		$gone = gmdate( 'Y-m-d H:i:s', time() - self::GONE_KEEP * DAY_IN_SECONDS );
		$week = gmdate( 'Y-m-d', time() - self::WEEKS_KEEP * WEEK_IN_SECONDS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::homes_table() . ' WHERE gone_at IS NOT NULL AND gone_at < %s', $gone ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::weeks_table() . ' WHERE week < %s', $week ) );
	}
}
