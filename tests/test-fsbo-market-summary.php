<?php
/**
 * FSBO Core 0.43.0: recent sales and the market summary. Cleaning posted sales (facts only), the sold route and
 * its summary, the wording on the 30-day card and email, who gets the day-30 email and when, what the agent's
 * email adds, and that none of it reaches the lead. 0.43.1: the three steps and the email's layout.
 */

namespace {
	define( 'ABSPATH', __DIR__ );
	define( 'DAY_IN_SECONDS', 86400 );
	define( 'WEEK_IN_SECONDS', 604800 );
	define( 'MINUTE_IN_SECONDS', 60 );
	define( 'ARRAY_A', 'ARRAY_A' );
	define( 'HOUR_IN_SECONDS', 3600 );

	$GLOBALS['pass'] = 0;
	$GLOBALS['fail'] = 0;
	// Held back so the link handler can send its headers.
	ob_start();
	function check( $label, $ok ) {
		echo ( $ok ? '  PASS  ' : '  FAIL  ' ) . $label . "\n";
		$GLOBALS[ $ok ? 'pass' : 'fail' ]++;
	}

	class WP_Error {
		private $code;
		public function __construct( $code = '', $msg = '', $data = null ) { $this->code = $code; }
		public function get_error_code() { return $this->code; }
	}
	class WP_REST_Request implements ArrayAccess {
		private $body;
		public function __construct( array $body ) { $this->body = $body; }
		public function get_json_params() { return $this->body; }
		public function get_body_params() { return array(); }
		public function offsetExists( $o ): bool { return 'id' === $o; }
		#[\ReturnTypeWillChange]
		public function offsetGet( $o ) { return 7; }
		public function offsetSet( $o, $v ): void {}
		public function offsetUnset( $o ): void {}
	}
	class Fake_Db {
		public $prefix = 'wp_';
		private $args  = array();
		public function prepare( $sql, ...$args ) {
			$this->args = $args;
			if ( '%s' === $sql ) {
				return "'" . $args[0] . "'";
			}
			return '%d' === $sql ? (string) (int) $args[0] : $sql;
		}
		public function get_results( $sql ) {
			if ( false !== strpos( $sql, 'fsbo_zip_sold' ) ) {
				return $GLOBALS['sold'];
			}
			return false !== strpos( $sql, 'fsbo_zip_weeks' ) ? $GLOBALS['weeks'] : $GLOBALS['rows'];
		}
		public function query( $sql ) {
			$GLOBALS['queries'][] = array( $sql, $this->args );
			// The affected rows of the sold upsert, one answer per call: 1 insert, 2 update, false error.
			return false !== strpos( $sql, 'INSERT INTO wp_fsbo_zip_sold' ) && $GLOBALS['affected'] ? array_shift( $GLOBALS['affected'] ) : 1;
		}
	}
	// As WordPress does it: the strings "false" and "0" are false.
	function rest_sanitize_boolean( $v ) { return is_string( $v ) ? ! in_array( strtolower( $v ), array( 'false', '0', '' ), true ) : (bool) $v; }
	function rest_ensure_response( $r ) { return $r; }
	function wp_list_pluck( $list, $key ) { return array_column( $list, $key ); }
	function is_wp_error( $t ) { return $t instanceof WP_Error; }
	function __( $s, $d = '' ) { return $s; }
	function get_option( $k, $d = false ) {
		if ( 'fsbo_agent_email' === $k ) {
			return $GLOBALS['recipient'];
		}
		return $GLOBALS['options'][ $k ] ?? $d;
	}
	function update_option( $k, $v ) { $GLOBALS['options'][ $k ] = $v; return true; }
	function sanitize_email( $e ) { return $e; }
	function is_email( $e ) { return (bool) strpos( $e, '@' ); }
	function sanitize_textarea_field( $s ) { return trim( strip_tags( $s ) ); }
	function get_current_user_id() { return $GLOBALS['user']; }
	function get_post( $id ) { return (object) array( 'ID' => $id, 'post_author' => 3, 'post_status' => $GLOBALS['status'], 'post_type' => $GLOBALS['post_type'], 'post_title' => 'Bright bungalow' ); }
	function get_posts( $args = array() ) { $GLOBALS['post_args'] = $args; return array( 7 ); }
	function get_post_meta( $id, $k, $single = false ) { return $GLOBALS['meta'][ $k ] ?? ''; }
	function update_post_meta( $id, $k, $v ) { $GLOBALS['meta'][ $k ] = $v; return true; }
	function delete_post_meta( $id, $k ) { unset( $GLOBALS['meta'][ $k ] ); }
	function add_post_meta( $id, $k, $v, $unique = false ) {
		if ( $unique && ( isset( $GLOBALS['meta'][ $k ] ) || $k === $GLOBALS['claimed'] ) ) {
			return false;
		}
		$GLOBALS['meta'][ $k ] = $v;
		return true;
	}
	function wp_cache_delete() {}
	function get_user_meta() { return ''; }
	function get_post_time() { return time() - (int) ( $GLOBALS['days'] * DAY_IN_SECONDS ) - 60; }
	function get_userdata() { return (object) array( 'display_name' => 'Pat Seller', 'user_email' => $GLOBALS['seller_email'] ); }
	function get_permalink() { return 'https://example.com/homes/one/'; }
	function home_url( $p = '' ) { return 'https://example.com' . $p; }
	function get_bloginfo() { return 'Example <Homes>'; }
	function wp_specialchars_decode( $s ) { return $s; }
	function add_query_arg( $args, $url ) { return $url . '?' . http_build_query( $args ); }
	function number_format_i18n( $n ) { return number_format( $n ); }
	function wp_generate_uuid4() { return '11111111-2222-4333-8444-555555555555'; }
	function wp_schedule_single_event() {}
	function wp_date( $f, $t = null ) { return gmdate( $f, $t ?? time() ); }
	function wp_salt() { return $GLOBALS['salt']; }
	function nocache_headers() {}
	function do_action() {}
	function wp_unslash( $v ) { return $v; }
	function sanitize_text_field( $s ) { return trim( strip_tags( $s ) ); }
	function esc_html__( $s ) { return htmlspecialchars( $s, ENT_QUOTES ); }
	function esc_url( $u ) { return htmlspecialchars( $u, ENT_QUOTES ); }
	function dos_lead( $type, $data ) { $GLOBALS['leads'][] = $data; return $data['event_id']; }

	$GLOBALS['wpdb'] = new Fake_Db();
}

namespace FSBO {
	class Data_Model {
		const POST_TYPE   = 'fsbo_listing';
		const ST_AWAITING = 'fsbo_awaiting_payment';
		const ST_SOLD     = 'fsbo_sold';
		public static function live_statuses() { return array( 'publish', 'fsbo_under_contract' ); }
		public static function statuses() { return array(); }
	}
	class Security {
		public static function ip_hash() { return 'ip'; }
		public static function hit( $key, $limit, $window ) {
			$GLOBALS['hits'][ $key ] = ( $GLOBALS['hits'][ $key ] ?? 0 ) + 1;
			return $GLOBALS['hits'][ $key ] <= $limit;
		}
	}
	class Alerts {
		public static function page( $status, $title, $body ) { $GLOBALS['pages'][] = array( $status, $title, $body ); }
	}
	class Activity {
		const FIRST_LIVE = '_fsbo_first_live_ts';
		public static function summary() { return array( 'showings' => 2, 'groups' => 2, 'open_offer' => $GLOBALS['open_offer'] ); }
		public static function groups_text() { return ''; }
		public static function entries() { return array(); }
	}
	class Messages { public static function count_for_listing() { return 0; } }
	class Repository {
		const VIEWS_TOTAL = '_views';
		public static function address_text() { return '1 Example St'; }
		public static function get_field( $id, $name ) { return $GLOBALS['fields'][ $name ] ?? ''; }
		public static function views_last_days() { return 0; }
		public static function owner_view() { return array(); }
	}
	class Zillow {
		const TWIN_URL = '_twin';
		public static function not_zillow_meta_query() { return array(); }
		public static function is_zillow() { return false; }
	}
	class Lifecycle {
		const CRON_HOOK = 'fsbo_daily';
		public static function page_url() { return 'https://example.com/dashboard/'; }
	}
	class Mailer {
		public static function send( $to, $subject, $lines, $headers ) {
			$GLOBALS['mail'][] = implode( "\n", $lines );
			return true;
		}
		public static function send_html( $to, $subject, $html, $text, array $headers = array() ) {
			$GLOBALS['sent'][] = array( $to, $subject, $html, $text, $headers );
			return $GLOBALS['send_ok'];
		}
		public static function seller_email() { return $GLOBALS['seller_email']; }
		public static function address_line() { return $GLOBALS['street']; }
	}

	require dirname( __DIR__ ) . '/plugins/dos-fsbo-core/includes/class-agent-requests.php';
	require dirname( __DIR__ ) . '/plugins/dos-fsbo-core/includes/class-competition.php';

	function day( $ago ) {
		return gmdate( 'Y-m-d', time() - (int) ( $ago * DAY_IN_SECONDS ) );
	}
	function sale( $zpid, array $over = array() ) {
		return $over + array( 'zpid' => (string) $zpid, 'ptype' => 'single_family', 'beds' => 3, 'baths' => '2.0', 'sqft' => 1800, 'price' => 700000, 'sold_on' => day( 5 ), 'days_on_market' => 20 );
	}
	function for_sale( $zpid, $price, array $over = array() ) {
		return $over + array( 'zpid' => (string) $zpid, 'ptype' => 'single_family', 'beds' => 3, 'baths' => '2.0', 'sqft' => 1900, 'price' => $price, 'by_owner' => 0, 'baseline' => 1, 'cuts' => 0, 'last_cut_pct' => null, 'last_cut_at' => null, 'listed_at' => day( 40 ), 'first_seen' => day( 40 ) . ' 00:00:00', 'gone_at' => null, 'street' => '9 Secret St' );
	}
	function reset_world() {
		$monday                  = Competition::week_of( time() );
		$GLOBALS['status']       = 'publish';
		$GLOBALS['days']         = 30;
		$GLOBALS['meta']         = array( '_views' => 140 );
		$GLOBALS['user']         = 0;
		$GLOBALS['open_offer']   = false;
		$GLOBALS['recipient']    = 'agent@example.com';
		$GLOBALS['seller_email'] = 'pat@example.com';
		$GLOBALS['street']       = '1 <Example> St, Springfield';
		$GLOBALS['fields']       = array( 'price' => 750000, 'zip' => '90012', 'beds' => 3, 'sqft' => 2000, 'property_type' => 'single_family' );
		$GLOBALS['rows']         = array( for_sale( 1, 700000 ), for_sale( 2, 800000 ), for_sale( 3, 900000 ) );
		$GLOBALS['weeks']        = array(
			array( 'week' => $monday, 'homes' => 3, 'new_homes' => 0, 'cuts' => 0, 'median_price' => 800000, 'checked_at' => gmdate( 'Y-m-d H:i:s' ) ),
			array( 'week' => gmdate( 'Y-m-d', strtotime( $monday . ' UTC' ) - 4 * WEEK_IN_SECONDS ), 'homes' => 60, 'new_homes' => 0, 'cuts' => 0, 'median_price' => 1, 'checked_at' => day( 29 ) . ' 00:00:00' ),
		);
		$GLOBALS['sold']         = array( sale( 11, array( 'price' => 600000 ) ), sale( 12 ), sale( 13, array( 'price' => 800000, 'days_on_market' => null ) ) );
		$GLOBALS['options']      = array( 'fsbo_sold_checked' => array( '90012' => time() - DAY_IN_SECONDS ) );
		foreach ( array( 'sent', 'mail', 'leads', 'queries', 'affected', 'post_args', 'pages', 'hits' ) as $key ) {
			$GLOBALS[ $key ] = array();
		}
		$GLOBALS['send_ok'] = true;
		$GLOBALS['claimed']   = '';
		$GLOBALS['salt']      = 'salt';
		$GLOBALS['post_type'] = 'fsbo_listing';
	}

	echo "--- cleaning a posted sale ---\n";
	$now  = strtotime( '2026-12-21 12:00:00 UTC' );
	$good = array( 'zpid' => '123', 'ptype' => 'CONDO', 'beds' => 2, 'baths' => 1.5, 'sqft' => 900, 'price' => 500000, 'soldDate' => '2026-12-01', 'daysOnMarket' => 12, 'street' => '1 Secret St', 'url' => 'https://example.com/x', 'agent' => 'A', 'lat' => 1 );
	$row  = Competition::clean_sold_row( $good, $now );
	check( 'keeps the facts only', array( 'zpid', 'ptype', 'beds', 'baths', 'sqft', 'price', 'sold_on', 'days_on_market' ) === array_keys( $row ) && 'condo' === $row['ptype'] && '2026-12-01' === $row['sold_on'] && 12 === $row['days_on_market'] );
	foreach ( array( 'no date' => '', 'not Y-m-d' => '12/01/2026', 'not a day' => '2026-11-31', 'future' => '2026-12-22', 'over 120 days' => '2026-08-22' ) as $label => $date ) {
		check( $label . ' is refused', null === Competition::clean_sold_row( array( 'soldDate' => $date ) + $good, $now ) );
	}
	foreach ( array( '2026-12-01T00:00:00Z', '2026-12-01 14:30:00' ) as $date ) {
		check( 'a date-time is taken: ' . $date, '2026-12-01' === Competition::clean_sold_row( array( 'soldDate' => $date ) + $good, $now )['sold_on'] );
	}
	check( 'today and 120 days ago are taken', null !== Competition::clean_sold_row( array( 'soldDate' => '2026-12-21' ) + $good, $now ) && null !== Competition::clean_sold_row( array( 'soldDate' => '2026-08-23' ) + $good, $now ) );
	check( 'no price is refused', null === Competition::clean_sold_row( array( 'price' => 0 ) + $good, $now ) );
	check( 'days on market: 0 kept, odd values unknown', 0 === Competition::clean_sold_row( array( 'daysOnMarket' => 0 ) + $good, $now )['days_on_market'] && null === Competition::clean_sold_row( array( 'daysOnMarket' => -1 ) + $good, $now )['days_on_market'] && null === Competition::clean_sold_row( array( 'daysOnMarket' => 3651 ) + $good, $now )['days_on_market'] && null === Competition::clean_sold_row( array( 'daysOnMarket' => null ) + $good, $now )['days_on_market'] );

	echo "--- the sold summary ---\n";
	$mine = array( 'ptype' => 'single_family', 'beds' => 3, 'sqft' => 2000 );
	$rows = array( sale( 1, array( 'price' => 600000, 'days_on_market' => 10 ) ), sale( 2, array( 'days_on_market' => null ) ), sale( 3, array( 'price' => 900000, 'days_on_market' => 30 ) ), sale( 4, array( 'ptype' => 'condo', 'price' => 100000 ) ) );
	$out  = Competition::sold_summary( $rows, $mine, '', time() );
	check( 'three similar: similar, medians from them', 'similar' === $out['basis'] && 3 === $out['count'] && 3 === $out['similarCount'] && 4 === $out['zipCount'] && 700000 === $out['medianPrice'] && 20 === $out['medianDays'] );
	$out = Competition::sold_summary( array_slice( $rows, 1 ), $mine, '', time() );
	check( 'fewer than three similar: the ZIP', 'zip' === $out['basis'] && 3 === $out['count'] && 2 === $out['similarCount'] );
	check( 'sales over 30 days old are left out', 1 === Competition::sold_summary( array( sale( 1, array( 'sold_on' => day( 30 ) ) ), sale( 2, array( 'sold_on' => day( 31 ) ) ) ), $mine, '', time() )['count'] );
	check( 'the own home is left out', 3 === Competition::sold_summary( $rows, $mine, '4', time() )['zipCount'] );
	$out = Competition::sold_summary( array(), $mine, '', time() );
	check( 'nothing sold', 0 === $out['count'] && null === $out['medianPrice'] && null === $out['medianDays'] );
	check( 'no days on file: null', null === Competition::sold_summary( array( sale( 1, array( 'days_on_market' => null ) ) ), $mine, '', time() )['medianDays'] );

	echo "--- what similar means ---\n";
	check( 'type, beds and size', 'a house, 2 to 4 beds, 1,400 to 2,600 sq ft' === Competition::similar_text( $mine ) );
	check( 'missing parts are left out', '1 to 2 beds' === Competition::similar_text( array( 'ptype' => '', 'beds' => 1, 'sqft' => 0 ) ) && 'a condo or townhome' === Competition::similar_text( array( 'ptype' => 'condo' ) ) && '' === Competition::similar_text( array() ) );

	echo "--- the sold route ---\n";
	$post  = array( 'zpid' => '1', 'price' => 500000, 'soldDate' => day( 3 ), 'street' => '1 Secret St' );
	$route = static function ( array $rows, $complete = true, array $affected = array() ) {
		reset_world();
		$GLOBALS['options']  = array( 'fsbo_sold_checked' => array( '10001' => time() - 61 * DAY_IN_SECONDS ) );
		$GLOBALS['affected'] = $affected;
		return Competition::route_sold( new \WP_REST_Request( array( 'zip' => '90012', 'complete' => $complete, 'rows' => $rows ) ) );
	};
	$recorded = static function () {
		return isset( $GLOBALS['options']['fsbo_sold_checked']['90012'] );
	};
	$out = $route( array( $post, array( 'zpid' => '2' ) + $post, $post, array( 'zpid' => '3' ) ), true, array( 1, 2 ) );
	check( 'response', array( 'zip' => '90012', 'complete' => true, 'added' => 1, 'updated' => 1, 'skipped' => 2 ) === $out );
	$sql = $GLOBALS['queries'][0][0];
	check( 'one upsert per home, into the sold table, no street', 2 === count( $GLOBALS['queries'] ) && false !== strpos( $sql, 'ON DUPLICATE KEY UPDATE zip = VALUES(zip)' ) && false !== strpos( $sql, "VALUES ('1', '90012', '', NULL, NULL, NULL, 500000," ) && false === strpos( $sql, 'Secret' ) );
	check( 'the update covers the facts and keeps first seen', false !== strpos( $sql, 'ptype = VALUES(ptype), beds = VALUES(beds), baths = VALUES(baths), sqft = VALUES(sqft)' ) && false === strpos( $sql, 'first_seen = VALUES' ) );
	check( 'the check is recorded and old ZIPs pruned', array( '90012' ) === array_map( 'strval', array_keys( $GLOBALS['options']['fsbo_sold_checked'] ) ) );
	$out = $route( array( $post ), true, array( 0 ) );
	check( 'an unchanged row counts as updated', 1 === $out['updated'] && 0 === $out['added'] );
	foreach ( array( false, 'false', '0' ) as $value ) {
		$out = $route( array( $post ), $value );
		check( 'complete ' . var_export( $value, true ) . ': not recorded', ! $recorded() && false === $out['complete'] );
	}
	$route( array( $post ), 'true' );
	check( 'complete "true": recorded', $recorded() );
	$out = $route( array() );
	check( 'no sales posted is a complete check', $recorded() && true === $out['complete'] );
	$out = $route( array( array( 'zpid' => '1' ), array( 'soldDate' => 'soon' ) + $post ) );
	check( 'rows posted and none accepted: not recorded', ! $recorded() && false === $out['complete'] && 2 === $out['skipped'] );
	$out = $route( array( $post ), true, array( false ) );
	check( 'none saved: not recorded', ! $recorded() && false === $out['complete'] && 1 === $out['skipped'] );
	$many = array();
	for ( $i = 1; $i <= Competition::MAX_ROWS + 3; $i++ ) {
		$many[] = array( 'zpid' => (string) $i ) + $post;
	}
	$out = $route( $many );
	check( 'over the limit: the rest skipped, not recorded', Competition::MAX_ROWS === $out['added'] && 3 === $out['skipped'] && ! $recorded() && false === $out['complete'] );
	$out = $route( array_slice( $many, 0, Competition::MAX_ROWS ) );
	check( 'a full batch is not recorded', ! $recorded() && false === $out['complete'] );
	$route( array_slice( $many, 0, Competition::MAX_ROWS - 1 ) );
	check( 'one under it is', $recorded() );
	$bad = Competition::route_sold( new \WP_REST_Request( array( 'zip' => '9', 'rows' => array() ) ) );
	check( 'a bad ZIP is refused', is_wp_error( $bad ) && 'fsbo_bad_zip' === $bad->get_error_code() );
	$GLOBALS['queries'] = array();
	Competition::purge();
	$last = end( $GLOBALS['queries'] );
	check( 'purge drops sales over 120 days old', false !== strpos( $last[0], 'fsbo_zip_sold WHERE sold_on <' ) && day( 120 ) === $last[1][0] );

	echo "--- loading sales ---\n";
	reset_world();
	check( 'checked recently', 3 === Competition::sold_for( get_post( 7 ) )['count'] && gmdate( 'F j', time() - DAY_IN_SECONDS ) === Competition::sold_for( get_post( 7 ) )['checkedAt'] );
	$GLOBALS['options']['fsbo_sold_checked']['90012'] = time() - 9 * DAY_IN_SECONDS;
	check( 'a 9 day old check counts', null !== Competition::sold_for( get_post( 7 ) ) );
	$GLOBALS['options']['fsbo_sold_checked']['90012'] = time() - 11 * DAY_IN_SECONDS;
	check( 'a check over 10 days old: nothing', null === Competition::sold_for( get_post( 7 ) ) );
	$GLOBALS['options'] = array();
	check( 'never checked: nothing', null === Competition::sold_for( get_post( 7 ) ) );

	echo "--- the market summary ---\n";
	reset_world();
	$market = Competition::market_summary( get_post( 7 ) );
	check( 'both sources', 'similar' === $market['basis'] && 3 === $market['total'] && 800000 === $market['medianPrice'] && 40 === $market['medianDays'] && 3 === $market['sold']['count'] && 750000 === $market['price'] && 30 === $market['daysLive'] && 'a house, 2 to 4 beds, 1,400 to 2,600 sq ft' === $market['similarText'] );
	check( 'month ago counts the same homes', 3 === $market['monthAgo'] );
	$old               = array( 'first_seen' => day( 60 ) . ' 00:00:00' );
	$GLOBALS['rows']   = array(
		for_sale( 1, 700000, $old ),
		for_sale( 2, 800000, $old ),
		for_sale( 3, 900000, $old ),
		for_sale( 4, 900000, array( 'first_seen' => day( 3 ) . ' 00:00:00' ) ),
		for_sale( 5, 900000, $old + array( 'gone_at' => day( 10 ) . ' 00:00:00' ) ),
		for_sale( 6, 900000, $old + array( 'gone_at' => day( 29 ) . ' 00:00:00' ) ),
		for_sale( 7, 900000, $old + array( 'beds' => 7 ) ),
		for_sale( 8, 900000, $old ),
	);
	$GLOBALS['fields']['zpid'] = '8';
	$market                    = Competition::market_summary( get_post( 7 ) );
	check( 'similar: new, long gone, unlike and own homes are left out then', 'similar' === $market['basis'] && 4 === $market['total'] && 4 === $market['monthAgo'] );
	$mine = array( 'ptype' => 'single_family', 'beds' => 3, 'sqft' => 2000 );
	check( 'ZIP basis counts the unlike home too', 5 === Competition::month_ago( $GLOBALS['rows'], $mine, '8', 'zip', time() ) );
	$GLOBALS['weeks'][1]['checked_at'] = day( 20 ) . ' 00:00:00';
	check( 'no count until the ZIP has been checked for 28 days', null === Competition::market_summary( get_post( 7 ) )['monthAgo'] );
	reset_world();
	$GLOBALS['weeks'][0]['checked_at'] = day( 9 ) . ' 00:00:00';
	check( 'a 9 day old for-sale check counts', 3 === Competition::market_summary( get_post( 7 ) )['total'] );
	$GLOBALS['weeks'][0]['checked_at'] = day( 11 ) . ' 00:00:00';
	$market                            = Competition::market_summary( get_post( 7 ) );
	check( 'a stale one is left out, sales stay', ! isset( $market['total'] ) && ! isset( $market['medianPrice'] ) && 3 === $market['sold']['count'] );
	check( 'sales only: neutral heading', 'The market in 90012' === Competition::summary_heading( $market ) && array() === Competition::summary_tiles( $market ) );
	$GLOBALS['options'] = array();
	check( 'stale and no sales: null', null === Competition::market_summary( get_post( 7 ) ) );
	reset_world();
	$GLOBALS['rows'] = array( for_sale( 1, 700000 ) );
	$GLOBALS['sold'] = array();
	$market          = Competition::market_summary( get_post( 7 ) );
	check( 'whole ZIP: month ago, and no empty sold block', 'zip' === $market['basis'] && 1 === $market['monthAgo'] && ! isset( $market['sold'] ) && 'all homes for sale in 90012' === $market['similarText'] );
	$GLOBALS['weeks'] = array();
	check( 'neither: null', null === Competition::market_summary( get_post( 7 ) ) );
	reset_world();
	$GLOBALS['weeks'] = array();
	$market           = Competition::market_summary( get_post( 7 ) );
	check( 'sales only', ! isset( $market['total'] ) && 3 === $market['sold']['count'] && '' !== $market['checkedAt'] );
	reset_world();
	unset( $GLOBALS['fields']['beds'], $GLOBALS['fields']['sqft'], $GLOBALS['fields']['property_type'] );
	$market = Competition::market_summary( get_post( 7 ) );
	check( 'a listing with no facts reads as the ZIP', 'zip' === $market['basis'] && 'zip' === $market['sold']['basis'] && 'all homes for sale in 90012' === $market['similarText'] );

	echo "--- the wording ---\n";
	$s = array( 'zip' => '90012', 'basis' => 'zip', 'total' => 12, 'monthAgo' => 10, 'medianPrice' => 800000, 'price' => 750000, 'medianDays' => 1, 'daysLive' => 31, 'cutsThisWeek' => 1, 'checkedAt' => 'March 1', 'similarText' => 'all homes for sale in 90012', 'sold' => array( 'basis' => 'similar', 'count' => 1, 'medianPrice' => 700000, 'medianDays' => null ) );
	check( 'heading', 'Homes for sale in 90012 this week' === Competition::summary_heading( $s ) && 'Homes like yours in 90012 this week' === Competition::summary_heading( array( 'basis' => 'similar' ) + $s ) );
	check( 'tiles', array( array( '12', 'for sale, up from 10 a month ago' ), array( '$800,000', "median asking \u{00B7} yours $750,000" ), array( '1 day', "median listed \u{00B7} yours 31" ), array( '1', 'price cut this week' ) ) === Competition::summary_tiles( $s ) );
	check( 'no cuts tile at zero; down and same', 3 === count( Competition::summary_tiles( array( 'cutsThisWeek' => 0 ) + $s ) ) && 'for sale, down from 20 a month ago' === Competition::summary_tiles( array( 'monthAgo' => 20 ) + $s )[0][1] && 'for sale, same as a month ago' === Competition::summary_tiles( array( 'monthAgo' => 12 ) + $s )[0][1] );
	check( 'sold line, singular and null parts', '1 home like yours sold in 90012 in the last 30 days, at a median $700,000.' === Competition::sold_line( $s ) );
	check( 'sold line, ZIP and plural', '4 homes sold in 90012 in the last 30 days, 9 days on market.' === Competition::sold_line( array( 'sold' => array( 'basis' => 'zip', 'count' => 4, 'medianPrice' => null, 'medianDays' => 9 ) ) + $s ) );
	check( 'note', 'Similar means all homes for sale in 90012. Checked March 1. Recent sales are recorded late, so the last couple of weeks can run low.' === Competition::summary_note( $s ) );
	unset( $s['sold'] );
	check( 'no sales: no late-sales clause', 'Showing all homes for sale in 90012. Checked March 1.' === Competition::summary_note( $s ) && '' === Competition::sold_line( $s ) );

	echo "--- who gets the day-30 email ---\n";
	$sends = static function ( $setup = null ) {
		reset_world();
		if ( $setup ) {
			$setup();
		}
		Agent_Requests::send_30_day_mails();
		return count( $GLOBALS['sent'] );
	};
	foreach ( array( 29 => 0, 30 => 30, 36 => 30, 37 => 0, 44 => 0, 45 => 45, 51 => 45, 52 => 0, 60 => 60, 66 => 60, 67 => 0 ) as $days => $want ) {
		$count = $sends( static function () use ( $days ) { $GLOBALS['days'] = $days; } );
		$ok    = $want ? 1 === $count && 0 === strpos( $GLOBALS['sent'][0][1], "{$want} days on the market" ) && isset( $GLOBALS['meta'][ 30 === $want ? '_fsbo_agent_30_mail' : "_fsbo_agent_mail_{$want}" ] ) : 0 === $count;
		check( "day {$days}: " . ( $want ? "the {$want}-day email" : 'none' ), $ok );
	}
	check( 'steps', array( 30, 45, 60 ) === Agent_Requests::mail_steps() );
	$step = static function ( $days, array $meta ) use ( $sends ) {
		return $sends( static function () use ( $days, $meta ) { $GLOBALS['days'] = $days; $GLOBALS['meta'] += $meta; } );
	};
	check( 'mailed day 30 by 0.43.0: not again, day 45 still goes', 0 === $step( 33, array( '_fsbo_agent_30_mail' => time() - 2 * DAY_IN_SECONDS ) ) && 1 === $step( 45, array( '_fsbo_agent_30_mail' => time() - 15 * DAY_IN_SECONDS ) ) );
	check( 'a sent step is skipped', 0 === $step( 47, array( '_fsbo_agent_mail_45' => time() - 2 * DAY_IN_SECONDS ) ) && 0 === $step( 62, array( '_fsbo_agent_mail_60' => time() - 2 * DAY_IN_SECONDS ) ) );
	check( '"Not now" on day 30 skips day 45', 0 === $step( 45, array( Agent_Requests::SNOOZE_META => time() + 15 * DAY_IN_SECONDS ) ) );
	check( 'a recent request blocks a later step', 0 === $step( 45, array( Agent_Requests::REQUESTS_META => array( array( 'ts' => time() - 14 * DAY_IN_SECONDS ) ) ) ) );
	check( 'claimed by another run: nothing sent', 0 === $sends( static function () { $GLOBALS['days'] = 45; $GLOBALS['claimed'] = '_fsbo_agent_mail_45'; } ) );
	$step( 45, array() );
	Agent_Requests::send_30_day_mails();
	check( 'one email a day', 1 === count( $GLOBALS['sent'] ) );
	$GLOBALS['options']['fsbo_agent_nudge_days'] = 15;
	$GLOBALS['days']                            = 45;
	Agent_Requests::send_30_day_mails();
	check( 'also when the setting moves the steps', 1 === count( $GLOBALS['sent'] ) );
	$at = static function ( $days ) use ( $sends ) {
		return $sends( static function () use ( $days ) { $GLOBALS['options']['fsbo_agent_nudge_days'] = 40; $GLOBALS['days'] = $days; } );
	};
	check( 'nudge 40 shifts all steps', array( 0, 1, 0, 1, 1, 0 ) === array( $at( 39 ), $at( 40 ), $at( 47 ), $at( 55 ), $at( 76 ), $at( 77 ) ) && array( 40, 55, 70 ) === Agent_Requests::mail_steps() );
	check( 'the triggers follow', array( 'email_30_day', 'email_40_day', 'email_55_day', 'email_70_day' ) === Agent_Requests::email_triggers() );
	reset_world();
	foreach ( array( 45, 60 ) as $at_step ) {
		$sends( static function () use ( $at_step ) { $GLOBALS['days'] = $at_step + 2; } );
		list( , $subject, $html, $text ) = $GLOBALS['sent'][0];
		check( "day {$at_step} email: headline, subject, actual days and link", "{$at_step} days on the market: how homes like yours are doing in 90012" === $subject && false !== strpos( $html, ">Your {$at_step}-day market check</h1>" ) && false !== strpos( $text, 'has been live for ' . ( $at_step + 2 ) . ' days' ) && false !== strpos( $text, "fsbo_agent=email_{$at_step}_day&fsbo_for=7" ) );
	}
	check( 'already mailed', 0 === $sends( static function () { $GLOBALS['meta'][ Agent_Requests::MAIL_30_META ] = 1; } ) );
	check( 'market email off', 0 === $sends( static function () { $GLOBALS['meta'][ Competition::EMAIL_META ] = 'off'; } ) );
	check( 'dismissed', 0 === $sends( static function () { $GLOBALS['meta'][ Agent_Requests::DISMISS_META ] = 1; } ) );
	check( 'snoozed', 0 === $sends( static function () { $GLOBALS['meta'][ Agent_Requests::SNOOZE_META ] = time() + 100; } ) );
	check( 'open offer', 0 === $sends( static function () { $GLOBALS['open_offer'] = true; } ) );
	check( 'recent request', 0 === $sends( static function () { $GLOBALS['meta'][ Agent_Requests::REQUESTS_META ] = array( array( 'ts' => time() - 29 * DAY_IN_SECONDS ) ); } ) );
	check( 'not live', 0 === $sends( static function () { $GLOBALS['status'] = 'fsbo_under_contract'; } ) );
	check( 'no seller email', 0 === $sends( static function () { $GLOBALS['seller_email'] = ''; } ) );
	check( 'agent requests off', 0 === $sends( static function () { $GLOBALS['recipient'] = ''; } ) );
	check( 'no ZIP: not watched, not mailed', 0 === $sends( static function () { $GLOBALS['fields']['zip'] = ''; } ) && 0 === $sends( static function () { $GLOBALS['fields']['zip'] = '900'; } ) );
	check( 'another run claimed it first: nothing sent', 0 === $sends( static function () { $GLOBALS['claimed'] = Agent_Requests::MAIL_30_META; } ) );
	$sends();
	$query = $GLOBALS['post_args'];
	$range = $query['date_query'][0];
	check( 'only live listings in the day range are queried', 'publish' === $query['post_status'] && 'post_date_gmt' === $range['column'] && $range['inclusive'] && abs( strtotime( $range['after'] . ' UTC' ) - ( time() - 67 * DAY_IN_SECONDS ) ) < 5 && abs( strtotime( $range['before'] . ' UTC' ) - ( time() - 30 * DAY_IN_SECONDS ) ) < 5 );
	$at = static function ( $days ) use ( $sends ) {
		return $sends( static function () use ( $days ) { $GLOBALS['options']['fsbo_agent_nudge_days'] = 45; $GLOBALS['days'] = $days; } );
	};
	check( 'nudge 45: days 45 to 51', 0 === $at( 44 ) && 1 === $at( 45 ) && 1 === $at( 51 ) && 0 === $at( 52 ) );
	$at( 45 );
	check( 'nudge 45: subject and range', 0 === strpos( $GLOBALS['sent'][0][1], '45 days on the market' ) && abs( strtotime( $GLOBALS['post_args']['date_query'][0]['after'] . ' UTC' ) - ( time() - 82 * DAY_IN_SECONDS ) ) < 5 );
	check( 'once only', 1 === $sends() );
	Agent_Requests::send_30_day_mails();
	check( 'the second day sends nothing', 1 === count( $GLOBALS['sent'] ) );
	$log = ini_set( 'error_log', '/dev/null' );
	check( 'a failed send is still marked', 1 === $sends( static function () { $GLOBALS['send_ok'] = false; } ) && $GLOBALS['meta'][ Agent_Requests::MAIL_30_META ] > 0 );
	ini_set( 'error_log', (string) $log );

	echo "--- the email ---\n";
	$sends();
	list( $to, $subject, $html, $text ) = $GLOBALS['sent'][0];
	check( 'to the seller, subject', 'pat@example.com' === $to && '30 days on the market: how homes like yours are doing in 90012' === $subject );
	check( 'greeting', false !== strpos( $text, 'Your home at 1 <Example> St, Springfield has been live for 30 days, with 140 views and 2 showings logged.' ) );
	check( 'tiles and sold line', false !== strpos( $html, '>HOMES LIKE YOURS IN 90012 THIS WEEK</td>' ) && false === strpos( $html, 'Homes like yours in 90012 this week' ) && false !== strpos( $html, '$800,000' ) && false !== strpos( $html, '<b>3 homes</b> like yours sold in 90012 in the last 30 days, at a median <b>$700,000</b>' ) && false !== strpos( $text, '3 homes like yours sold in 90012' ) );
	check( 'headline and address', false !== strpos( $html, '>Your 30-day market check</h1>' ) && false !== strpos( $html, '>1 &lt;Example&gt; St, Springfield</div>' ) && false === strpos( $html, 'has been live for 30 days, with' ) );
	$stat = static function ( $html, $label, $n ) {
		return (bool) preg_match( '/>' . preg_quote( $label, '/' ) . '<\/div><div [^>]*>' . preg_quote( $n, '/' ) . '<\/div>/', $html );
	};
	check( 'listing tiles', false !== strpos( $html, 'YOUR LISTING SO FAR' ) && $stat( $html, '30', 'days live' ) && $stat( $html, '140', 'views' ) && $stat( $html, '2', 'showings' ) );
	check( 'market tiles: label, number, detail', $stat( $html, 'For sale', '3' ) && $stat( $html, 'Median asking', '$800,000' ) && false !== strpos( $html, 'yours <b>$750,000</b>' ) && $stat( $html, 'Median days listed', '40' ) && false !== strpos( $html, 'yours <b>30</b>' ) && false !== strpos( $html, 'same as a month ago' ) && false === strpos( $html, 'Price cuts' ) );
	$preheader = static function ( $html ) {
		return preg_match( '/<body[^>]*><div style="display:none;max-height:0;overflow:hidden;mso-hide:all;">(.*?)(?:&zwnj;&nbsp;){40}<\/div>/', $html, $m ) ? $m[1] : null;
	};
	check( 'preheader: similar homes, first in the body and hidden', '3 homes like yours for sale, 3 sold in the last 30 days.' === $preheader( $html ) );
	$link = 'https://example.com/dashboard/?fsbo_agent=email_30_day&fsbo_for=7';
	check( 'links in the HTML, escaped', false !== strpos( $html, 'href="https://example.com/" style' ) && false !== strpos( $html, 'href="https://example.com/dashboard/" style="color:#6b7280;">Open your dashboard</a>' ) && false === strpos( $html, $link ) );
	check( 'button to the form, offer and footer', false !== strpos( $html, 'href="' . htmlspecialchars( $link ) . '"' ) && false !== strpos( $html, '>Talk to an agent</a>' ) && false !== strpos( $text, 'Talk to an agent: ' . $link ) && false !== strpos( $text, 'you can keep selling on your own' ) && false !== strpos( $text, 'market emails are on for this listing' ) );
	check( 'escaped', false !== strpos( $html, '1 &lt;Example&gt; St' ) && false !== strpos( $html, 'Example &lt;Homes&gt;' ) && false === strpos( $html, '<Example' ) && false === strpos( $html, '<Homes' ) );
	check( 'no other home\'s address or link', false === strpos( $html . $text, 'Secret' ) && false === strpos( $html . $text, 'zillow' ) );
	check( 'no mailing address set: none added', false === strpos( $html, 'Example Road' ) );
	$sends( static function () { $GLOBALS['options']['fsbo_mailing_address'] = "1 Example Road\nSpringfield <X>"; } );
	check( 'the mailing address is in the footer, escaped', false !== strpos( $GLOBALS['sent'][0][2], "1 Example Road<br />\nSpringfield &lt;X&gt;" ) && false !== strpos( $GLOBALS['sent'][0][3], "1 Example Road\nSpringfield <X>" ) );
	$sends( static function () { $GLOBALS['weeks'] = array(); $GLOBALS['options'] = array(); } );
	list( , $subject, $html, $text ) = $GLOBALS['sent'][0];
	check( 'with no summary it still goes, without the market section', '30 days on the market: how your listing is doing' === $subject && false !== strpos( $text, '140 views' ) && false !== strpos( $html, '>Talk to an agent</a>' ) && false === strpos( $html, 'for sale' ) && false === strpos( $html, 'THIS WEEK' ) && false === strpos( $html, 'THE MARKET' ) && false === strpos( $html, 'SOLD IN' ) && false === strpos( $html, 'Checked' ) );
	check( 'no market: header, listing tiles and preheader', false !== strpos( $html, '>Your 30-day market check</h1>' ) && $stat( $html, '140', 'views' ) && 'Your listing has been live for 30 days.' === $preheader( $html ) );

	echo "--- the email layout ---\n";
	$data = array( 'zip' => '90012', 'address' => '', 'step' => 45, 'days' => 1, 'views' => 1, 'showings' => 1, 'market' => null, 'link' => 'https://example.com/a?x="y"', 'dashboard' => 'https://example.com/d?x="y"', 'site' => 'Ex "Homes"', 'home' => 'https://example.com/?x="y"', 'mailing' => '<script>alert("x")</script>', 'off' => 'https://example.com/o?x="y"' );
	$html = Agent_Requests::mail_30( $data )['html'];
	check( 'headline uses the step', false !== strpos( $html, '>Your 45-day market check</h1>' ) );
	check( 'singular tile labels', $stat( $html, '1', 'day live' ) && $stat( $html, '1', 'view' ) && $stat( $html, '1', 'showing' ) );
	check( 'no address: no line', false === strpos( $html, '#dbe5f1' ) );
	check( 'script and quotes are escaped everywhere', false === strpos( $html, '<script' ) && false !== strpos( $html, '&lt;script&gt;alert(&quot;x&quot;)' ) && false === strpos( $html, 'x="y"' ) && 4 === substr_count( $html, 'x=&quot;y&quot;' ) && false !== strpos( $html, 'Ex &quot;Homes&quot;' ) );
	$html = Agent_Requests::mail_30( array( 'address' => '"<script>"' ) + $data )['html'];
	check( 'and in the address', false === strpos( $html, '<script' ) && false !== strpos( $html, '&quot;&lt;script&gt;&quot;' ) );
	$market = array( 'zip' => '90012', 'basis' => 'zip', 'total' => 1, 'checkedAt' => 'March 1', 'similarText' => 'all homes for sale in 90012' );
	$with   = static function ( array $market ) use ( $data ) {
		return Agent_Requests::mail_30( array( 'market' => $market ) + $data )['html'];
	};
	$html = $with( $market );
	check( 'no sales: no sold box, one tile and an empty cell', false === strpos( $html, 'SOLD IN THE LAST 30 DAYS' ) && false !== strpos( $html, '</td><td width="50%"></td></tr>' ) );
	check( 'preheader: ZIP basis, for sale only', '1 home for sale in 90012.' === $preheader( $html ) );
	$sold = array( 'sold' => array( 'basis' => 'zip', 'count' => 4, 'medianPrice' => null, 'medianDays' => 9 ) );
	$html = $with( $market + $sold );
	check( 'sold box with sales', false !== strpos( $html, 'SOLD IN THE LAST 30 DAYS' ) && false !== strpos( $html, '<b>4 homes</b> sold in 90012 in the last 30 days, <b>9 days</b> on market.' ) );
	check( 'preheader: ZIP basis, both', '1 home for sale in 90012, 4 sold in the last 30 days.' === $preheader( $html ) );
	$html = $with( array( 'total' => null ) + $market + $sold );
	check( 'preheader: ZIP basis, sales only', '4 homes sold in 90012 in the last 30 days.' === $preheader( $html ) && false !== strpos( $html, '>THE MARKET IN 90012</td>' ) );
	check( 'preheader: differing bases are each named', '1 home like yours for sale, 4 homes sold in 90012 in the last 30 days.' === $preheader( $with( array( 'basis' => 'similar' ) + $market + $sold ) ) );

	echo "--- the turn-off link ---\n";
	$sends();
	$off = Competition::off_url( 7 );
	list( , , $html, $text, $headers ) = $GLOBALS['sent'][0];
	check( 'day-30 email: headers', array( 'List-Unsubscribe: <' . $off . '>', 'List-Unsubscribe-Post: List-Unsubscribe=One-Click' ) === $headers );
	check( 'day-30 email: footer link, beside the dashboard one', false !== strpos( $html, 'href="' . htmlspecialchars( $off ) . '" style="color:#6b7280;">Turn off market emails</a>' ) && false !== strpos( $html, '>Open your dashboard</a>' ) && false !== strpos( $text, 'Turn off market emails: ' . $off ) );
	reset_world();
	$GLOBALS['meta'][ Competition::SENT_META ] = time() - WEEK_IN_SECONDS;
	$GLOBALS['rows']                           = array( for_sale( 1, 700000, array( 'baseline' => 0, 'first_seen' => day( 1 ) . ' 00:00:00' ) ) );
	Competition::send_digests();
	list( , , $html, $text, $headers ) = $GLOBALS['sent'][0];
	check( 'weekly email: headers and footer link', array( 'List-Unsubscribe: <' . $off . '>', 'List-Unsubscribe-Post: List-Unsubscribe=One-Click' ) === $headers && false !== strpos( $html, '>Turn off market emails</a>' ) && false !== strpos( $html, 'turn it off on your dashboard' ) && false !== strpos( $text, 'Turn off market emails: ' . $off ) );
	$token = Competition::off_token( 7 );
	check( 'the URL has the listing and token only', 'https://example.com/?fsbo_market=off&l=7&t=' . $token === urldecode( $off ) && false === strpos( $off, '@' ) && false === strpos( $off, '%40' ) && (bool) preg_match( '/^[A-Za-z0-9_-]{43}$/', $token ) );
	check( 'a token is for one listing and one salt', Competition::off_token( 8 ) !== $token && ( $GLOBALS['salt'] = 'other' ) && Competition::off_token( 7 ) !== $token );

	$follow = static function ( $method, array $get, array $body = array() ) {
		$_SERVER['REQUEST_METHOD'] = $method;
		$_GET                      = $get + array( 'fsbo_market' => 'off' );
		$_POST                     = $body;
		$GLOBALS['pages']          = array();
		Competition::maybe_handle_link();
		return $GLOBALS['pages'] ? $GLOBALS['pages'][0] : null;
	};
	reset_world();
	$good   = array( 'l' => '7', 't' => Competition::off_token( 7 ) );
	$before = $GLOBALS['meta'];
	$page   = $follow( 'GET', $good );
	check( 'GET asks and changes nothing', 200 === $page[0] && 'Turn off market emails for 1 <Example> St, Springfield?' === $page[1] && false !== strpos( $page[2], '<form method="post"' ) && $before === $GLOBALS['meta'] );
	check( 'HEAD too', null !== $follow( 'HEAD', $good ) && $before === $GLOBALS['meta'] );
	foreach ( array( 'no token' => array( 'l' => '7' ), 'wrong token' => array( 'l' => '7', 't' => 'x' ), 'tampered token' => array( 't' => strrev( $good['t'] ) ) + $good, 'another listing' => array( 'l' => '8' ) + $good, 'token as an array' => array( 't' => array( $good['t'] ) ) + $good ) as $label => $get ) {
		$page = $follow( 'POST', $get );
		check( $label . ': 403, nothing changed', 403 === $page[0] && false !== strpos( $page[2], 'This link isn' ) && $before === $GLOBALS['meta'] );
	}
	$GLOBALS['post_type'] = 'page';
	check( 'not a listing: 403', 403 === $follow( 'POST', $good )[0] && $before === $GLOBALS['meta'] );
	$GLOBALS['post_type'] = 'fsbo_listing';
	$page                 = $follow( 'POST', $good );
	check( 'POST turns them off', 200 === $page[0] && 'off' === $GLOBALS['meta'][ Competition::EMAIL_META ] && false !== strpos( $page[2], 'You can turn them back on from your dashboard.' ) && ! Competition::email_on( get_post( 7 ) ) );
	check( 'again is the same', 200 === $follow( 'POST', $good )[0] && 'off' === $GLOBALS['meta'][ Competition::EMAIL_META ] );
	reset_world();
	check( 'a mail app one-click POST works', 200 === $follow( 'POST', $good, array( 'List-Unsubscribe' => 'One-Click' ) )[0] && 'off' === $GLOBALS['meta'][ Competition::EMAIL_META ] );
	reset_world();
	for ( $i = 0; $i < 30; $i++ ) {
		$page = $follow( 'GET', array( 'l' => '7', 't' => 'x' ) );
	}
	check( 'bad links are limited', 403 === $page[0] && 429 === $follow( 'GET', array( 'l' => '7', 't' => 'x' ) )[0] );
	check( 'a good link never is', 200 === $follow( 'POST', $good )[0] && 'off' === $GLOBALS['meta'][ Competition::EMAIL_META ] );
	$_GET = array();
	check( 'other requests are left alone', null === ( static function () { $GLOBALS['pages'] = array(); Competition::maybe_handle_link(); return $GLOBALS['pages'] ?: null; } )() );

	echo "--- the request ---\n";
	foreach ( array( 'card_30_day' => '30-day prompt', 'email_30_day' => '30-day email', 'email_45_day' => '45-day email', 'email_60_day' => '60-day email' ) as $trigger => $label ) {
		reset_world();
		$GLOBALS['user'] = 3;
		Agent_Requests::rest_request( new \WP_REST_Request( array( 'consent' => true, 'phone' => '555 010 0000', 'best_time' => 'morning', 'trigger' => $trigger ) ) );
		$body = $GLOBALS['mail'][0];
		check( $trigger . ': the agent email has the block', false !== strpos( $body, 'How they asked: ' . $label ) && false !== strpos( $body, 'Market (homes like theirs in 90012)' ) && false !== strpos( $body, 'Median asking: $800,000 (theirs $750,000)' ) && false !== strpos( $body, 'Median days listed: 40 (theirs 30)' ) && false !== strpos( $body, 'Price cuts this week: 0' ) && false !== strpos( $body, 'Sold in last 30 days: 3, median $700,000, 20 days on market' ) );
		$context = $GLOBALS['leads'][0]['context'];
		check( $trigger . ': the lead has no market or street', $trigger === $context['trigger'] && array( 'listing_id', 'listing_status', 'trigger', 'city', 'state', 'price', 'status', 'days_live', 'views_7d', 'showings', 'offers', 'best_time', 'note', 'request_id' ) === array_keys( $context ) && false === strpos( json_encode( $context ), 'Example St' ) );
	}
	reset_world();
	$GLOBALS['user'] = 3;
	Agent_Requests::rest_request( new \WP_REST_Request( array( 'consent' => true, 'phone' => '555 010 0000', 'best_time' => 'morning' ) ) );
	check( 'other triggers have no block', false === strpos( $GLOBALS['mail'][0], 'Market (' ) );

	echo "--- uninstall ---\n";
	$uninstall = file_get_contents( dirname( __DIR__ ) . '/plugins/dos-fsbo-core/uninstall.php' );
	foreach ( array( 'fsbo_zip_listings', 'fsbo_zip_weeks', 'fsbo_zip_sold' ) as $table ) {
		check( 'drops ' . $table, (bool) preg_match( '/DROP TABLE IF EXISTS [^"]*\}' . $table . '\b/', $uninstall ) );
	}

	echo "\n{$GLOBALS['pass']} passed, {$GLOBALS['fail']} failed\n";
	exit( $GLOBALS['fail'] ? 1 : 0 );
}
