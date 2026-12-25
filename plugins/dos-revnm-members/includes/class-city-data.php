<?php
/**
 * The machine-readable copy of each city's numbers, written by n8n next to the page:
 *
 *   POST /wp-json/revnm/v1/city-data  (an application password that can edit others' pages)
 *   { "items": [ { "pageId": 104, "snapshot": {…}, "history": […], "sales90": […] } ] }
 *
 * snapshot is the pipeline's own aggregates object (reportDate, mode, capped, coverageStart, listings,
 * summary, zips, beds, prices, sales90Buckets). history merges by month. sales90 replaces the stored rows. Each is optional, so
 * a backfill can send only what it has. The route is separate from the page's public REST fields,
 * so none of this shows up in a public response.
 *
 *   GET /wp-json/revnm/v1/followed-cities  (the same permission)
 *   { "pageIds": [ 9, 104 ] }
 *
 * tells n8n which cities to refresh weekly. It names the cities only: never who follows one, or how many do.
 *
 * @package DOS_REVNM_Members
 */

namespace REVNM_Members;

defined( 'ABSPATH' ) || exit;

final class City_Data {

	const SNAPSHOT  = 'revnm_snapshot';
	const HISTORY   = 'revnm_history';
	const SALES     = 'revnm_sales90';
	const MAX_ITEMS = 50;
	const MAX_ROWS  = 4000;
	const MONTHS    = 24;
	const ZIPS      = 12;
	const PAGE_CAP  = 950; // A list of homes for sale this long may have been cut off by the feed.
	const STATES    = array( 'AL' => 'Alabama', 'AK' => 'Alaska', 'AZ' => 'Arizona', 'AR' => 'Arkansas', 'CA' => 'California', 'CO' => 'Colorado', 'CT' => 'Connecticut', 'DE' => 'Delaware', 'DC' => 'District of Columbia', 'FL' => 'Florida', 'GA' => 'Georgia', 'HI' => 'Hawaii', 'ID' => 'Idaho', 'IL' => 'Illinois', 'IN' => 'Indiana', 'IA' => 'Iowa', 'KS' => 'Kansas', 'KY' => 'Kentucky', 'LA' => 'Louisiana', 'ME' => 'Maine', 'MD' => 'Maryland', 'MA' => 'Massachusetts', 'MI' => 'Michigan', 'MN' => 'Minnesota', 'MS' => 'Mississippi', 'MO' => 'Missouri', 'MT' => 'Montana', 'NE' => 'Nebraska', 'NV' => 'Nevada', 'NH' => 'New Hampshire', 'NJ' => 'New Jersey', 'NM' => 'New Mexico', 'NY' => 'New York', 'NC' => 'North Carolina', 'ND' => 'North Dakota', 'OH' => 'Ohio', 'OK' => 'Oklahoma', 'OR' => 'Oregon', 'PA' => 'Pennsylvania', 'RI' => 'Rhode Island', 'SC' => 'South Carolina', 'SD' => 'South Dakota', 'TN' => 'Tennessee', 'TX' => 'Texas', 'UT' => 'Utah', 'VT' => 'Vermont', 'VA' => 'Virginia', 'WA' => 'Washington', 'WV' => 'West Virginia', 'WI' => 'Wisconsin', 'WY' => 'Wyoming', 'PR' => 'Puerto Rico' );

	public static function hooks() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes() {
		$n8n = static function () {
			return current_user_can( 'edit_others_pages' );
		};
		register_rest_route(
			'revnm/v1',
			'/city-data',
			array(
				'methods'             => 'POST',
				'permission_callback' => $n8n,
				'callback'            => array( __CLASS__, 'receive' ),
			)
		);
		register_rest_route(
			'revnm/v1',
			'/followed-cities',
			array(
				'methods'             => 'GET',
				'permission_callback' => $n8n,
				'callback'            => array( __CLASS__, 'followed' ),
			)
		);
	}

	/** Every city at least one member follows, by page ID. */
	public static function followed() {
		global $wpdb;
		$ids      = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT object_id FROM ' . \DOS_Accounts\Store::saved_table() . ' WHERE item_type=%s ORDER BY object_id', Homes::CITY ) ); // phpcs:ignore WordPress.DB
		$response = rest_ensure_response( array( 'pageIds' => array_map( 'intval', $ids ) ) );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	public static function receive( \WP_REST_Request $req ) {
		$items = $req->get_param( 'items' );
		if ( ! is_array( $items ) || ! $items || count( $items ) > self::MAX_ITEMS ) {
			return new \WP_Error( 'bad_items', sprintf( 'items must be a list of 1 to %d', self::MAX_ITEMS ), array( 'status' => 400 ) );
		}
		$saved  = 0;
		$errors = array();
		foreach ( $items as $item ) {
			$id    = is_array( $item ) && isset( $item['pageId'] ) ? (int) $item['pageId'] : 0;
			$error = self::store( $id, is_array( $item ) ? $item : array() );
			if ( '' === $error ) {
				++$saved;
			} else {
				$errors[] = array(
					'pageId' => $id,
					'error'  => $error,
				);
			}
		}
		return array(
			'saved'  => $saved,
			'errors' => $errors,
		);
	}

	/** @return string '' or what was wrong. */
	private static function store( $id, array $item ) {
		if ( $id < 1 || 'page' !== get_post_type( $id ) ) {
			return 'not a page';
		}
		$snapshot = null;
		if ( isset( $item['snapshot'] ) ) {
			$snapshot = self::clean_snapshot( $item['snapshot'] );
			if ( ! $snapshot ) {
				return 'snapshot needs reportDate and summary.All';
			}
		}
		$old = self::snapshot( $id );
		if ( $snapshot && $old && $snapshot['date'] < $old['date'] ) {
			return 'older than the stored snapshot (' . $old['date'] . ')';
		}
		if ( $snapshot ) {
			// Keep the figures before this refresh, for "up 2% since Nov 14". A re-send of the same
			// date keeps what was there, and a change of mode can't be compared.
			if ( $old && $old['mode'] === $snapshot['mode'] ) {
				$snapshot['prev'] = $old['date'] === $snapshot['date'] ? $old['prev'] : array(
					'date' => $old['date'],
					'All'  => $old['summary']['All'],
				);
			}
			// A re-send without price ranges must not wipe the ones this date already has.
			if ( ! $snapshot['prices'] && $old && $old['date'] === $snapshot['date'] && ! empty( $old['prices'] ) ) {
				$snapshot['prices'] = $old['prices'];
			}
			$snapshot['received'] = $old && $old['date'] === $snapshot['date'] ? $old['received'] : time();
			update_post_meta( $id, self::SNAPSHOT, wp_slash( wp_json_encode( $snapshot ) ) );
			$state = strtoupper( substr( (string) get_post_field( 'post_name', $id ), -2 ) );
			delete_transient( 'revnm_peers_' . $state );
			delete_transient( State_Page::CACHE . $state );
		}
		if ( isset( $item['history'] ) && is_array( $item['history'] ) ) {
			update_post_meta( $id, self::HISTORY, wp_slash( wp_json_encode( self::merge_history( self::history( $id ), self::whole_months( $item['history'], $snapshot, isset( $item['snapshot']['coverageStart'] ) ? self::ymd( $item['snapshot']['coverageStart'] ) : '' ) ) ) ) );
		}
		if ( isset( $item['sales90'] ) && is_array( $item['sales90'] ) ) {
			update_post_meta( $id, self::SALES, wp_slash( wp_json_encode( self::clean_rows( $item['sales90'] ) ) ) );
		}
		return '';
	}

	/* ---------- Cleaning ---------- */

	private static function n( $a, $key ) {
		return is_array( $a ) && isset( $a[ $key ] ) && is_numeric( $a[ $key ] ) && $a[ $key ] > 0 ? (float) $a[ $key ] : 0;
	}

	private static function ymd( $v ) {
		$v = is_string( $v ) ? substr( $v, 0, 10 ) : '';
		return preg_match( '/^(\d{4})-(\d\d)-(\d\d)$/', $v, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? $v : '';
	}

	/** The pipeline's aggregates, cut to what the dashboard shows, under shorter names. */
	public static function clean_snapshot( $in ) {
		if ( ! is_array( $in ) || ! isset( $in['summary']['All'] ) ) {
			return null;
		}
		$date = self::ymd( isset( $in['reportDate'] ) ? $in['reportDate'] : '' );
		if ( '' === $date ) {
			return null;
		}
		$summary = array();
		foreach ( array( 'All', 'singleFamily', 'condoTownhome' ) as $seg ) {
			$s               = isset( $in['summary'][ $seg ] ) ? $in['summary'][ $seg ] : array();
			$summary[ $seg ] = array(
				'count'  => (int) self::n( $s, 'countSold' ),
				'median' => (int) round( self::n( $s, 'medianSalePrice' ) ),
				'ppsf'   => (int) round( self::n( $s, 'medianPricePerSqFt' ) ),
				'sqft'   => (int) round( self::n( $s, 'medianLivingArea' ) ),
				'days'   => (int) round( self::n( $s, 'medianDaysOnMarket' ) ),
				'perDay' => round( self::n( $s, 'soldPerDay' ), 3 ),
				'built'  => (int) round( self::n( $s, 'medianYearBuilt' ) ),
			);
		}
		$buckets = array();
		foreach ( isset( $in['sales90Buckets'] ) && is_array( $in['sales90Buckets'] ) ? array_slice( $in['sales90Buckets'], 0, 3 ) : array() as $b ) {
			$days      = (int) round( self::n( $b, 'medianDays' ) );
			$buckets[] = array(
				'count' => (int) self::n( $b, 'count' ),
				'days'  => $days ? $days : null,
			);
		}
		$mode  = isset( $in['mode'] ) && 'active' === $in['mode'] ? 'active' : 'sold';
		$start = self::ymd( isset( $in['coverageStart'] ) ? $in['coverageStart'] : '' );
		return array(
			'date'     => $date,
			'mode'     => $mode,
			'capped'   => ! empty( $in['capped'] ),
			// The feed stopped before the whole count: the count, pace and days would be wrong, so they aren't shown.
			'partial'  => 'active' === $mode ? self::n( $in, 'listings' ) >= self::PAGE_CAP : '' !== $start && $start > gmdate( 'Y-m-d', strtotime( $date . ' 12:00:00 UTC' ) - 30 * DAY_IN_SECONDS ),
			'zips'     => self::groups( $in, 'zips', 'zip', '/^\d{5}$/', self::ZIPS ),
			'prices'   => self::prices( isset( $in['prices'] ) ? $in['prices'] : null ),
			'beds'     => self::groups( $in, 'beds', 'beds', '/^(1-2|3|4|5\+)$/', 4 ),
			'summary'  => $summary,
			'buckets'  => $buckets,
			'prev'     => null,
			'received' => 0,
		);
	}

	/** Sales by price range: how many days they cover, all prices together, then each range from the lowest. */
	private static function prices( $in ) {
		if ( ! is_array( $in ) || ! isset( $in['all'], $in['ranges'] ) || ! is_array( $in['ranges'] ) || ! self::n( $in['all'], 'count' ) ) {
			return null;
		}
		$clean = static function ( $g ) {
			$buckets = array();
			foreach ( isset( $g['buckets'] ) && is_array( $g['buckets'] ) ? array_slice( $g['buckets'], 0, 3 ) : array() as $b ) {
				$buckets[] = array( (int) self::n( $b, 'count' ), (int) round( self::n( $b, 'medianDays' ) ) );
			}
			return array(
				'lo'      => (int) self::n( $g, 'lo' ),
				'hi'      => (int) self::n( $g, 'hi' ),
				'count'   => (int) self::n( $g, 'count' ),
				'ppsf'    => (int) round( self::n( $g, 'ppsf' ) ),
				'days'    => (int) round( self::n( $g, 'medianDays' ) ),
				'buckets' => $buckets,
			);
		};
		return array(
			'days'   => 30 === (int) self::n( $in, 'days' ) ? 30 : 90,
			'all'    => $clean( $in['all'] ),
			'ranges' => array_map( $clean, array_slice( array_values( array_filter( $in['ranges'], 'is_array' ) ), 0, 12 ) ),
		);
	}

	/** Median price by ZIP or bedrooms. A price far from its own size times price per sq ft is bad data. */
	private static function groups( array $in, $list, $key, $pattern, $max ) {
		$out = array();
		foreach ( isset( $in[ $list ] ) && is_array( $in[ $list ] ) ? $in[ $list ] : array() as $g ) {
			$name   = is_array( $g ) && isset( $g[ $key ] ) && is_scalar( $g[ $key ] ) ? (string) $g[ $key ] : '';
			$price  = self::n( $g, 'medianPrice' );
			$expect = self::n( $g, 'medianSqft' ) * self::n( $g, 'medianPpsf' );
			if ( ! preg_match( $pattern, $name ) || ! $price || self::n( $g, 'count' ) < 5 || ( $expect && ( $price < $expect / 2 || $price > $expect * 2 ) ) ) {
				continue;
			}
			$out[] = array(
				'name'   => $name,
				'count'  => (int) self::n( $g, 'count' ),
				'median' => (int) round( $price ),
				'ppsf'   => (int) round( self::n( $g, 'medianPpsf' ) ),
				'sqft'   => (int) round( self::n( $g, 'medianSqft' ) ),
			);
			if ( count( $out ) === $max ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Leaves out months the feed only partly covered, and a median far from the city's current one,
	 * which comes from transfers recorded at a token price.
	 */
	public static function whole_months( array $rows, $snapshot, $start ) {
		$now = $snapshot ? $snapshot['summary']['All']['median'] : 0;
		return array_filter(
			$rows,
			static function ( $row ) use ( $now, $start, $snapshot ) {
				$median = self::n( $row, 'medianSalePrice' );
				$month  = is_array( $row ) && isset( $row['month'] ) && is_string( $row['month'] ) ? $row['month'] : '';
				// Only this pull's own months can be cut short by where this pull started.
				$cut = $start && $snapshot && 'sold' === $snapshot['mode'] && isset( $row['source'] ) && 'pull' === $row['source'] && $month . '-01' < $start;
				return ! $cut && ( ! $now || ( $median >= $now / 3 && $median <= $now * 3 ) );
			}
		);
	}

	public static function merge_history( array $old, array $new ) {
		$by = array_column( $old, null, 'month' );
		foreach ( $new as $row ) {
			$month = is_array( $row ) && isset( $row['month'] ) && is_string( $row['month'] ) ? $row['month'] : '';
			if ( ! preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $month ) || ! self::n( $row, 'medianSalePrice' ) ) {
				continue;
			}
			$by[ $month ] = array(
				'month'  => $month,
				'median' => (int) round( self::n( $row, 'medianSalePrice' ) ),
				'ppsf'   => (int) round( self::n( $row, 'medianPricePerSqFt' ) ),
				'count'  => (int) self::n( $row, 'countSold' ),
			);
		}
		ksort( $by );
		return array_slice( array_values( $by ), -self::MONTHS );
	}

	/** See Market for what each position holds. */
	public static function clean_rows( array $rows ) {
		$out = array();
		foreach ( array_slice( $rows, 0, self::MAX_ROWS ) as $r ) {
			if ( ! is_array( $r ) || ! isset( $r[ Market::DATE ] ) ) {
				continue;
			}
			$date = self::ymd( $r[ Market::DATE ] );
			if ( '' === $date ) {
				continue;
			}
			$zip   = isset( $r[ Market::ZIP ] ) && preg_match( '/^\d{5}$/', (string) $r[ Market::ZIP ] ) ? (string) $r[ Market::ZIP ] : '';
			$type  = isset( $r[ Market::TYPE ] ) && in_array( $r[ Market::TYPE ], array( 's', 'c' ), true ) ? $r[ Market::TYPE ] : 'o';
			$out[] = array( $zip, $type, (int) self::n( $r, Market::SQFT ), (int) self::n( $r, Market::BEDS ), $date, (int) self::n( $r, Market::DAYS ), (int) self::n( $r, Market::PRICE ), (int) self::n( $r, Market::LIST ) );
		}
		return $out;
	}

	/* ---------- The state's pace ---------- */

	const PEER_DAYS  = 14;  // A peer's numbers must end this close to the city's, or the seasons differ.
	const PEERS      = 5;
	const PEER_SALES = 200;

	/**
	 * How the rest of the state moved over the same weeks: sales in the last 30 days over the 30 before.
	 *
	 * @return array|null name and ratio. Null when too few cities have numbers from around that date.
	 */
	public static function state_pace( $id, $state, $date ) {
		if ( ! isset( self::STATES[ $state ] ) || '' === self::ymd( $date ) ) {
			return null;
		}
		$ratio = self::ratio( self::peers( $state ), $id, $date );
		return $ratio ? array(
			'name'  => self::STATES[ $state ],
			'ratio' => $ratio,
		) : null;
	}

	/** @param array $peers Lists of page ID, date, sales in the 30 days before, sales in the last 30. */
	public static function ratio( array $peers, $id, $date ) {
		$n      = 0;
		$before = 0;
		$now    = 0;
		foreach ( $peers as $p ) {
			if ( (int) $id !== $p[0] && abs( strtotime( $p[1] . ' UTC' ) - strtotime( $date . ' UTC' ) ) <= self::PEER_DAYS * DAY_IN_SECONDS ) {
				++$n;
				$before += $p[2];
				$now    += $p[3];
			}
		}
		return $n >= self::PEERS && $before >= self::PEER_SALES && $now ? $now / $before : null;
	}

	/** Every city in the state with a whole 90 days of sales. Kept an hour. */
	private static function peers( $state ) {
		global $wpdb;
		$key   = 'revnm_peers_' . $state;
		$peers = get_transient( $key );
		if ( is_array( $peers ) ) {
			return $peers;
		}
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT p.ID id, m.meta_value v FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id=p.ID AND m.meta_key=%s WHERE p.post_type='page' AND p.post_parent=0 AND p.post_status IN ('publish','draft') AND p.post_name LIKE %s",
				self::SNAPSHOT,
				'%' . $wpdb->esc_like( '-' . strtolower( $state ) )
			)
		);
		$peers = array();
		foreach ( (array) $rows as $row ) {
			$s = json_decode( $row->v, true );
			if ( is_array( $s ) && 'sold' === $s['mode'] && empty( $s['capped'] ) && empty( $s['partial'] ) && 3 === count( $s['buckets'] ) && $s['buckets'][1]['count'] && $s['buckets'][2]['count'] ) {
				$peers[] = array( (int) $row->id, $s['date'], $s['buckets'][1]['count'], $s['buckets'][2]['count'] );
			}
		}
		set_transient( $key, $peers, HOUR_IN_SECONDS );
		return $peers;
	}

	/* ---------- Reading ---------- */

	private static function read( $id, $key ) {
		$raw  = get_post_meta( $id, $key, true );
		$data = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : null;
		return is_array( $data ) ? $data : null;
	}

	public static function snapshot( $id ) {
		return self::settle( self::read( $id, self::SNAPSHOT ) );
	}

	/**
	 * The price ranges leave out transfers recorded at a token price, and the city's own count does not,
	 * so one line could say 515 and 516. The ranges' count of the last 30 days is the one to show.
	 */
	public static function settle( $s ) {
		if ( $s && 'sold' === $s['mode'] && ! empty( $s['prices']['all']['buckets'] ) && 3 === count( $s['prices']['all']['buckets'] ) ) {
			$sold = $s['prices']['all']['buckets'][2][0];
			if ( $sold > 0 ) {
				$s['summary']['All']['count']  = $sold;
				$s['summary']['All']['perDay'] = round( $sold / 30, 2 );
			}
		}
		return $s;
	}

	public static function history( $id ) {
		return (array) self::read( $id, self::HISTORY );
	}

	public static function rows( $id ) {
		return (array) self::read( $id, self::SALES );
	}

	/**
	 * City and state from a city page's title and slug: "St. Paul MN Home Values: …" at /st-paul-mn/.
	 * Null for any other page, so a page like /about-me/ is never taken for a city in Maine.
	 *
	 * @return array|null city, state.
	 */
	public static function parse( $title, $slug ) {
		$state = strtoupper( substr( $slug, -2 ) );
		if ( '-' !== substr( $slug, -3, 1 ) || ! isset( self::STATES[ $state ] ) ) {
			return null;
		}
		$title = html_entity_decode( wp_strip_all_tags( $title ), ENT_QUOTES, 'UTF-8' );
		if ( ! preg_match( '/^(.+?)[\s,]+' . $state . '(?![A-Za-z])/u', $title, $m ) ) {
			return null;
		}
		return array(
			'city'  => trim( $m[1] ),
			'state' => $state,
		);
	}

	/** A published or drafted city page (a city is drafted while it has no data), or null. */
	public static function city( $id, $published_only = false ) {
		$post = get_post( $id );
		if ( ! $post || 'page' !== $post->post_type || $post->post_parent || ! in_array( $post->post_status, $published_only ? array( 'publish' ) : array( 'publish', 'draft' ), true ) ) {
			return null;
		}
		$name = self::parse( $post->post_title, $post->post_name );
		if ( ! $name ) {
			return null;
		}
		$name['id']   = (int) $post->ID;
		$name['name'] = $name['city'] . ', ' . $name['state'];
		$name['url']  = 'publish' === $post->post_status ? get_permalink( $post ) : '';
		return $name;
	}

	/** Published city pages whose name starts with what was typed, in one state if its two letters are given. Uses the slug index. */
	public static function search( $q, $limit = 8, $state = '' ) {
		global $wpdb;
		$slug = sanitize_title( str_replace( array( "'", '’', '.' ), '', $q ) );
		if ( strlen( $slug ) < 2 ) {
			return array();
		}
		$in   = isset( self::STATES[ strtoupper( $state ) ] ) ? strtolower( $state ) : '[a-z]{2}';
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT ID, post_title, post_name FROM {$wpdb->posts} WHERE post_name LIKE %s AND post_type='page' AND post_status='publish' AND post_parent=0 AND post_name REGEXP %s ORDER BY CHAR_LENGTH(post_name), post_name LIMIT 60",
				$wpdb->esc_like( $slug ) . '%',
				'-' . $in . '$'
			)
		);
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$name = self::parse( $row->post_title, $row->post_name );
			if ( $name ) {
				$out[] = array(
					'id'   => (int) $row->ID,
					'name' => $name['city'] . ', ' . $name['state'],
					'url'  => home_url( '/' . $row->post_name . '/' ),
				);
			}
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}
}
