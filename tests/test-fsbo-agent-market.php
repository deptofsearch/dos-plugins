<?php
/**
 * FSBO Core 0.40.0: agent requests at every status but sold, what the agent's email and the lead say, and the
 * market prompts raised by the weekly competition check (their limits, "Not now" and the email line).
 */

namespace {
	define( 'ABSPATH', __DIR__ );
	define( 'DAY_IN_SECONDS', 86400 );
	define( 'WEEK_IN_SECONDS', 604800 );
	define( 'MINUTE_IN_SECONDS', 60 );
	define( 'ARRAY_A', 'ARRAY_A' );

	$GLOBALS['pass'] = 0;
	$GLOBALS['fail'] = 0;
	function check( $label, $ok ) {
		echo ( $ok ? '  PASS  ' : '  FAIL  ' ) . $label . "\n";
		$GLOBALS[ $ok ? 'pass' : 'fail' ]++;
	}

	class WP_Error {
		private $code;
		private $data;
		public function __construct( $code = '', $msg = '', $data = null ) { $this->code = $code; $this->data = $data; }
		public function get_error_data() { return $this->data; }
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
		public function prepare( $sql ) { return $sql; }
		public function get_results( $sql ) {
			$GLOBALS['selects'][] = $sql;
			$rows = $GLOBALS['rows'];
			return false === strpos( $sql, 'gone_at IS NULL' ) ? $rows : array_values( array_filter( $rows, static function ( $r ) { return empty( $r['gone_at'] ); } ) );
		}
		public function get_var() { return $GLOBALS['checked']; }
		public function get_row() { return null; }
		public function insert() {}
		public function query( $sql ) { $GLOBALS['queries'][] = $sql; return 0; }
	}
	function rest_sanitize_boolean( $v ) { return (bool) $v; }
	function wp_unslash( $v ) { return $v; }
	function delete_post_meta( $id, $k ) { unset( $GLOBALS['meta'][ $k ] ); }
	function wp_list_pluck( $list, $key ) { return array_column( $list, $key ); }
	function is_wp_error( $t ) { return $t instanceof WP_Error; }
	function __( $s, $d = '' ) { return $s; }
	function get_option( $k, $d = false ) { return 'fsbo_agent_email' === $k ? $GLOBALS['recipient'] : $d; }
	function sanitize_email( $e ) { return $e; }
	function sanitize_key( $k ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $k ) ); }
	function is_email( $e ) { return (bool) strpos( $e, '@' ); }
	function sanitize_textarea_field( $s ) { return trim( strip_tags( $s ) ); }
	function get_current_user_id() { return 3; }
	function get_post( $id ) { return (object) array( 'ID' => $id, 'post_author' => $GLOBALS['author'], 'post_status' => $GLOBALS['status'], 'post_type' => 'fsbo_listing', 'post_title' => $GLOBALS['title'] ); }
	function get_posts() { return $GLOBALS['ids']; }
	function get_post_meta( $id, $k, $single = false ) { return $GLOBALS['meta'][ $k ] ?? ''; }
	function update_post_meta( $id, $k, $v ) { $GLOBALS['meta'][ $k ] = $v; return true; }
	function get_user_meta() { return ''; }
	function add_post_meta() { return true; }
	function wp_cache_delete() {}
	function get_post_time() { return $GLOBALS['post_time']; }
	function get_userdata() { return (object) array( 'display_name' => 'Pat Seller', 'user_email' => 'pat@example.com' ); }
	function get_permalink() { return 'https://example.com/homes/one/'; }
	function home_url( $p = '' ) { return 'https://example.com' . $p; }
	function wp_salt() { return 'salt'; }
	function get_bloginfo() { return 'Example Site'; }
	function wp_specialchars_decode( $s ) { return $s; }
	function add_query_arg( $args, $url ) { return $url . '?' . http_build_query( $args ); }
	function number_format_i18n( $n ) { return number_format( $n ); }
	function wp_generate_uuid4() { return '11111111-2222-4333-8444-555555555555'; }
	function wp_schedule_single_event() {}
	function wp_date( $f, $t = null ) { return date( $f, $t ?? time() ); }
	function rest_ensure_response( $r ) { return $r; }
	function dos_lead( $type, $data ) { $GLOBALS['leads'][] = $data; return $data['event_id']; }

	$GLOBALS['wpdb']      = new Fake_Db();
	$GLOBALS['recipient'] = 'agent@example.com';
}

namespace FSBO {
	class Data_Model {
		const POST_TYPE   = 'fsbo_listing';
		const ST_AWAITING = 'fsbo_awaiting_payment';
		const ST_CONTRACT = 'fsbo_under_contract';
		const ST_SOLD     = 'fsbo_sold';
		public static function live_statuses() { return array( 'publish', self::ST_CONTRACT ); }
		public static function statuses() {
			$out = array();
			foreach ( array( 'draft' => 'Draft', 'pending' => 'Pending review', 'publish' => 'Live', 'fsbo_awaiting_payment' => 'Awaiting payment', 'fsbo_under_contract' => 'Under contract', 'fsbo_paused' => 'Paused', 'fsbo_sold' => 'Sold', 'fsbo_expired' => 'Expired', 'fsbo_rejected' => 'Rejected' ) as $slug => $label ) {
				$out[ $slug ] = array( 'label' => $label );
			}
			return $out;
		}
	}
	class Security { public static function hit() { return true; } }
	class Activity {
		const FIRST_LIVE = '_fsbo_first_live_ts';
		public static function summary() { return array( 'showings' => 0, 'groups' => 0, 'open_offer' => $GLOBALS['open_offer'] ); }
		public static function groups_text() { return ''; }
		public static function entries() { return array(); }
	}
	class Messages { public static function count_for_listing() { return 0; } }
	class Repository {
		const VIEWS_TOTAL = '_views';
		public static function address_text() { return $GLOBALS['address']; }
		public static function get_field( $id, $name ) { return $GLOBALS['fields'][ $name ] ?? ''; }
		public static function views_last_days() { return 0; }
		public static function owner_view() { return array( 'ok' => true ); }
	}
	class Zillow {
		const TWIN_URL = '_twin';
		public static function not_zillow_meta_query() { return array(); }
		public static function is_zillow() { return false; }
	}
	class Lifecycle { public static function page_url() { return 'https://example.com/dashboard/'; } }
	class Mailer {
		public static function send( $to, $subject, $lines, $headers ) {
			$GLOBALS['mail'][] = array( $subject, implode( "\n", $lines ) );
			return true;
		}
		public static function seller_email() { return 'pat@example.com'; }
		public static function send_html( $to, $subject, $html, $text ) {
			$GLOBALS['digests'][] = array( $html, $text );
			return true;
		}
	}

	require dirname( __DIR__ ) . '/plugins/dos-fsbo-core/includes/class-agent-requests.php';
	require dirname( __DIR__ ) . '/plugins/dos-fsbo-core/includes/class-competition.php';
	require dirname( __DIR__ ) . '/plugins/dos-fsbo-core/includes/class-accounts.php';

	function reset_world( $status = 'publish' ) {
		$GLOBALS['status']     = $status;
		$GLOBALS['title']      = 'Bright bungalow';
		$GLOBALS['meta']       = array();
		$GLOBALS['mail']       = array();
		$GLOBALS['digests']    = array();
		$GLOBALS['leads']      = array();
		$GLOBALS['rows']       = array();
		$GLOBALS['selects']    = array();
		$GLOBALS['queries']    = array();
		$GLOBALS['checked']    = 1;
		$GLOBALS['author']     = 3;
		$GLOBALS['ids']        = array( 7 );
		$GLOBALS['open_offer'] = false;
		$GLOBALS['post_time']  = time() - 40 * DAY_IN_SECONDS;
		$GLOBALS['address']    = '1 Example St, Springfield, WA 00000';
		$GLOBALS['fields']     = array( 'price' => 450000, 'zip' => '91803', 'beds' => 3, 'sqft' => 1500, 'property_type' => 'single_family', 'city' => 'Springfield', 'state' => 'WA' );
	}
	function ask( array $extra = array() ) {
		return Agent_Requests::rest_request( new \WP_REST_Request( $extra + array( 'consent' => true, 'phone' => '555 010 0000', 'best_time' => 'morning' ) ) );
	}
	function ago( $days ) {
		return gmdate( 'Y-m-d H:i:s', time() - (int) ( $days * DAY_IN_SECONDS ) );
	}
	function home( $zpid, array $over = array() ) {
		return $over + array( 'zpid' => $zpid, 'ptype' => 'single_family', 'beds' => 3, 'baths' => '2.0', 'sqft' => 1450, 'price' => 899000, 'by_owner' => 0, 'baseline' => 0, 'cuts' => 0, 'last_cut_pct' => null, 'last_cut_at' => null, 'listed_at' => null, 'first_seen' => ago( 0.01 ), 'gone_at' => null, 'street' => '9 Secret St' );
	}
	$state = static function () {
		return Agent_Requests::state( get_post( 7 ), Activity::summary() );
	};

	echo "--- every status but sold ---\n";
	foreach ( array_keys( Data_Model::statuses() ) as $status ) {
		reset_world( $status );
		$can = $state()['can_request'];
		$out = ask();
		if ( 'fsbo_sold' === $status ) {
			check( 'sold is refused', ! $can && is_wp_error( $out ) && 'fsbo_agent_status' === $out->get_error_code() && ! $GLOBALS['mail'] );
		} else {
			check( $status . ' may ask', $can && array( 'ok' => true ) === $out && 1 === count( $GLOBALS['mail'] ) );
		}
	}

	echo "--- refused ---\n";
	reset_world();
	$GLOBALS['author'] = 4;
	$out               = ask();
	check( 'not the owner: 403, nothing sent', is_wp_error( $out ) && 403 === $out->get_error_data()['status'] && ! $GLOBALS['mail'] && ! $GLOBALS['leads'] );
	foreach ( array( 'missing' => null, 'false' => false, '"false"' => 'false' ) as $label => $consent ) {
		reset_world();
		$body = array( 'phone' => '555 010 0000', 'best_time' => 'morning' ) + ( null === $consent ? array() : array( 'consent' => $consent ) );
		$out  = Agent_Requests::rest_request( new \WP_REST_Request( $body ) );
		check( 'consent ' . $label . ': 400, nothing sent', is_wp_error( $out ) && 400 === $out->get_error_data()['status'] && ! $GLOBALS['mail'] && ! $GLOBALS['leads'] );
	}

	echo "--- the trigger ---\n";
	foreach ( array( 'link', 'card_30_day', 'market_new', 'market_gone' ) as $trigger ) {
		reset_world();
		ask( array( 'trigger' => $trigger ) );
		check( $trigger . ' is kept', $trigger === Agent_Requests::requests( 7 )[0]['trigger'] && $trigger === $GLOBALS['leads'][0]['context']['trigger'] );
	}
	foreach ( array( null, 'nonsense', array( 'link' ), 1 ) as $bad ) {
		reset_world();
		ask( null === $bad ? array() : array( 'trigger' => $bad ) );
		check( 'anything else reads as link', 'link' === Agent_Requests::requests( 7 )[0]['trigger'] );
	}

	echo "--- the email ---\n";
	reset_world();
	ask( array( 'trigger' => 'market_gone' ) );
	$body = $GLOBALS['mail'][0][1];
	check( 'live: days, address, price, link', false !== strpos( $body, 'Status: Live, 40 days live' ) && false !== strpos( $body, 'Address: 1 Example St' ) && false !== strpos( $body, 'Asking price: $450,000' ) && false !== strpos( $body, 'Listing: https://example.com/homes/one/' ) );
	check( 'how they asked', false !== strpos( $body, 'How they asked: Home like theirs came off the market' ) );
	foreach ( array( 'link' => 'Asked from the dashboard', 'card_30_day' => '30-day prompt', 'market_new' => 'New home like theirs on the market' ) as $trigger => $words ) {
		reset_world();
		ask( array( 'trigger' => $trigger ) );
		check( 'label for ' . $trigger, false !== strpos( $GLOBALS['mail'][0][1], 'How they asked: ' . $words ) );
	}
	reset_world( 'draft' );
	$GLOBALS['post_time'] = 0;
	$GLOBALS['address']   = '';
	unset( $GLOBALS['fields']['price'] );
	ask();
	list( $subject, $body ) = $GLOBALS['mail'][0];
	check( 'draft: says it is not live, no day count', false !== strpos( $body, 'Status: Draft (not live yet)' ) && false === strpos( $body, 'days live' ) );
	check( 'draft: empty address and price and the link are left out', false === strpos( $body, 'Address:' ) && false === strpos( $body, 'Asking price' ) && false === strpos( $body, 'Listing:' ) && false === strpos( $body, 'example.com/homes' ) );
	check( 'subject falls back to the headline', 'Listing agent request: Bright bungalow' === $subject );
	reset_world( 'fsbo_paused' );
	ask();
	check( 'paused: not live', false !== strpos( $GLOBALS['mail'][0][1], 'Status: Paused (not live)' ) );
	reset_world();
	$GLOBALS['post_time'] = 0;
	ask();
	check( 'live with no publish time: no absurd count', false !== strpos( $GLOBALS['mail'][0][1], "Status: Live\n" ) );
	reset_world();
	$GLOBALS['post_time']                          = false;
	$GLOBALS['meta']['_fsbo_first_live_ts'] = time() - 5 * DAY_IN_SECONDS;
	ask();
	check( 'live with no publish time: the first approval counts', false !== strpos( $GLOBALS['mail'][0][1], '5 days live' ) );

	echo "--- the lead ---\n";
	reset_world( 'draft' );
	ask( array( 'trigger' => 'market_new' ) );
	$context = $GLOBALS['leads'][0]['context'];
	check( 'status and trigger', 'draft' === $context['listing_status'] && 'market_new' === $context['trigger'] && 0 === $context['days_live'] );
	reset_world( 'publish' );
	ask();
	$json = json_encode( $GLOBALS['leads'][0] );
	check( 'no street address or listing URL, on a listing that has one', false === strpos( $json, 'Example St' ) && false === strpos( $json, 'example.com\\/homes' ) && false !== strpos( $GLOBALS['mail'][0][1], 'example.com/homes' ) );

	echo "--- market events ---\n";
	$mine  = array( 'ptype' => 'single_family', 'beds' => 3, 'sqft' => 1500 );
	$since = time() - WEEK_IN_SECONDS;
	$gone  = array( 'first_seen' => ago( 30 ), 'gone_at' => ago( 0.01 ) );
	$event = Competition::market_event( array( home( '1' ) ), $mine, '', $since );
	check( 'new, with facts only', 'new' === $event['type'] && array( 'beds' => 3, 'baths' => 2.0, 'sqft' => 1450, 'price' => 899000 ) === $event['home'] );
	check( 'gone', 'gone' === Competition::market_event( array( home( '2', $gone ) ), $mine, '', $since )['type'] );
	$both = Competition::market_event( array( home( '2', $gone + array( 'price' => 1 ) ), home( '1' ) ), $mine, '', $since );
	check( 'both, showing the new one', 'both' === $both['type'] && 899000 === $both['home']['price'] );
	check( 'the first check of a ZIP is not new', null === Competition::market_event( array( home( '1', array( 'baseline' => 1 ) ) ), $mine, '', $since ) );
	check( 'a first-check home can still leave', 'gone' === Competition::market_event( array( home( '1', $gone + array( 'baseline' => 1 ) ) ), $mine, '', $since )['type'] );
	check( 'not similar is ignored', null === Competition::market_event( array( home( '1', array( 'beds' => 6 ) ), home( '2', $gone + array( 'ptype' => 'condo' ) ) ), $mine, '', $since ) );
	check( 'the own home is ignored', null === Competition::market_event( array( home( '55' ) ), $mine, '55', $since ) );
	check( 'older changes are ignored', null === Competition::market_event( array( home( '1', array( 'first_seen' => ago( 9 ) ) ), home( '2', array( 'first_seen' => ago( 30 ), 'gone_at' => ago( 9 ) ) ) ), $mine, '', $since ) );

	echo "--- enough facts to compare ---\n";
	reset_world( 'draft' );
	$GLOBALS['rows']   = array( home( '1' ) );
	$GLOBALS['fields'] = array( 'zip' => '91803' );
	check( 'only a ZIP: no event', null === Competition::update_market( get_post( 7 ), time() ) && ! isset( $GLOBALS['meta'][ Competition::MARKET_META ] ) );
	$GLOBALS['fields'] = array( 'zip' => '91803', 'beds' => 3, 'sqft' => 1500 );
	check( 'no type: no event', null === Competition::update_market( get_post( 7 ), time() ) );
	$GLOBALS['fields'] = array( 'zip' => '91803', 'property_type' => 'single_family' );
	check( 'type alone: no event', null === Competition::update_market( get_post( 7 ), time() ) );
	$GLOBALS['fields'] = array( 'zip' => '91803', 'property_type' => 'single_family', 'beds' => 3 );
	check( 'type and beds: an event', 'new' === Competition::update_market( get_post( 7 ), time() )['type'] && null !== $state()['market'] );
	unset( $GLOBALS['fields']['beds'] );
	check( 'and hidden if the facts are removed', null === $state()['market'] );

	echo "--- one prompt a week ---\n";
	reset_world( 'draft' );
	$now             = time();
	$GLOBALS['rows'] = array( home( '1', array( 'first_seen' => ago( 0.1 ) ) ) );
	$first           = Competition::update_market( get_post( 7 ), $now - 3600 );
	check( 'stored with week and zip, and says it was created', 'new' === $first['type'] && '91803' === $first['zip'] && true === $first['created'] && ! isset( $GLOBALS['meta'][ Competition::MARKET_META ]['created'] ) );
	$again = Competition::update_market( get_post( 7 ), $now - 1800 );
	check( 'a second run with nothing new keeps it', false === $again['created'] && 'new' === $again['type'] && $now - 3600 === $again['ts'] );
	$GLOBALS['rows'][] = home( '2', $gone );
	$later             = Competition::update_market( get_post( 7 ), $now );
	check( 'a second run with new changes replaces it, not as a new prompt', false === $later['created'] && 'gone' === $later['type'] && 'gone' === $GLOBALS['meta'][ Competition::MARKET_META ]['type'] );

	echo "--- an old card ---\n";
	$last = array( 'type' => 'new', 'home' => array( 'price' => 1 ), 'zip' => '91803', 'week' => '2000-01-03', 'ts' => time() - WEEK_IN_SECONDS );
	reset_world( 'draft' );
	$GLOBALS['meta'][ Competition::MARKET_META ] = $last;
	$GLOBALS['checked']                          = 0;
	Competition::update_market( get_post( 7 ), time() );
	check( 'kept when the ZIP has no complete check this week', isset( $GLOBALS['meta'][ Competition::MARKET_META ] ) );
	$GLOBALS['checked'] = 1;
	Competition::update_market( get_post( 7 ), time() );
	check( 'deleted when a complete check finds nothing', ! isset( $GLOBALS['meta'][ Competition::MARKET_META ] ) );

	echo "--- showing it, and holding it back ---\n";
	$seed = static function ( $status = 'draft' ) {
		reset_world( $status );
		$GLOBALS['rows'] = array( home( '1' ) );
		Competition::update_market( get_post( 7 ), time() );
	};
	$seed();
	$market = $state()['market'];
	check( 'in the owner view', 'new' === $market['type'] && 'market_new' === $market['trigger'] && '91803' === $market['zip'] && 899000 === $market['price'] && ! isset( $market['zpid'] ) );
	Agent_Requests::rest_card( new \WP_REST_Request( array( 'action' => 'market_later' ) ) );
	check( '"Not now" hides this week', null === $state()['market'] );
	$GLOBALS['meta'][ Competition::MARKET_META ]['week'] = '2999-01-07';
	check( 'but not another week', null !== $state()['market'] );
	$seed();
	Agent_Requests::rest_card( new \WP_REST_Request( array( 'action' => 'dismiss' ) ) );
	check( '"Don\'t show again" stops them', null === $state()['market'] );
	$seed();
	$GLOBALS['meta'][ Agent_Requests::REQUESTS_META ] = array( array( 'ts' => time() - 29 * DAY_IN_SECONDS ) );
	check( 'quiet for 30 days after a request', null === $state()['market'] );
	$GLOBALS['meta'][ Agent_Requests::REQUESTS_META ] = array( array( 'ts' => time() - 31 * DAY_IN_SECONDS ) );
	check( 'and back after them', null !== $state()['market'] );
	$seed();
	$GLOBALS['open_offer'] = true;
	check( 'not while an offer is open', null === $state()['market'] );
	foreach ( array( 'pending', 'publish', 'fsbo_awaiting_payment' ) as $status ) {
		$seed( $status );
		check( 'shown when ' . $status, null !== $state()['market'] );
	}
	foreach ( array( 'fsbo_under_contract', 'fsbo_paused', 'fsbo_expired', 'fsbo_rejected', 'fsbo_sold' ) as $status ) {
		$to = $status;
		$seed();
		$GLOBALS['status'] = $to;
		$out               = $state();
		check( 'none when ' . $to, null === $out['market'] && ( 'fsbo_sold' === $to ) !== $out['can_request'] );
	}
	$seed();
	$GLOBALS['fields']['zip'] = '91000';
	check( 'not for an earlier ZIP', null === $state()['market'] );
	$seed();
	$GLOBALS['meta'][ Competition::MARKET_META ]['ts'] = time() - 9 * DAY_IN_SECONDS;
	check( 'a stale one is dropped', null === $state()['market'] );

	echo "--- the weekly email ---\n";
	$digest = static function ( $status, array $set = array(), $rows = null ) {
		reset_world( $status );
		$GLOBALS['rows'] = null === $rows ? array( home( '1' ) ) : $rows;
		$GLOBALS['meta'] = $set + array( Competition::SENT_META => time() - WEEK_IN_SECONDS );
		Competition::send_digests();
		return $GLOBALS['digests'];
	};
	$sent = $digest( 'publish' );
	check( 'line and button, linking to the form', 1 === count( $sent ) && false !== strpos( $sent[0][1], 'came on the market. Want an agent' ) && false !== strpos( $sent[0][1], 'Talk to an agent: https://example.com/dashboard/?fsbo_agent=market_new&fsbo_for=7' ) && false !== strpos( $sent[0][0], '>Talk to an agent</a>' ) );
	check( 'no street in it', false === strpos( $sent[0][0] . $sent[0][1], 'Secret' ) );
	Competition::send_digests();
	check( 'a second run that week adds no second prompt', 1 === count( array_filter( $GLOBALS['digests'], static function ( $d ) { return false !== strpos( $d[1], 'Talk to an agent' ); } ) ) );
	check( 'email off (before listing): no email, the dashboard still has it', array() === $digest( 'draft' ) && null !== $state()['market'] );
	check( 'email on before listing: the line is there', false !== strpos( $digest( 'draft', array( Competition::EMAIL_META => 'on' ) )[0][1], 'Talk to an agent' ) );
	$sent = $digest( 'publish', array( Agent_Requests::DISMISS_META => 1 ) );
	check( 'suppressed: the email goes without the line', 1 === count( $sent ) && false === strpos( $sent[0][0] . $sent[0][1], 'Talk to an agent' ) );

	echo "--- a week where a home only left ---\n";
	$left = array( home( '2', $gone ) );
	$sent = $digest( 'publish', array(), $left );
	check( 'a short email is sent', 1 === count( $sent ) && false !== strpos( $sent[0][1], 'A home like yours in 91803 came off the market this week.' ) && false !== strpos( $sent[0][1], '?fsbo_agent=market_gone&fsbo_for=7' ) && false !== strpos( $sent[0][1], 'See your dashboard: https://example.com/dashboard/' ) && false !== strpos( $sent[0][1], 'turn these emails off' ) );
	check( 'html: sentence, button, turn-off line, no counts', false !== strpos( $sent[0][0], 'came off the market this week' ) && false !== strpos( $sent[0][0], '>Talk to an agent</a>' ) && false !== strpos( $sent[0][0], 'turn it off on your dashboard' ) && false === strpos( $sent[0][0], 'price cuts' ) && false === strpos( $sent[0][0], 'Secret' ) );
	check( 'and the clock moves', $GLOBALS['meta'][ Competition::SENT_META ] > time() - 60 );
	Competition::send_digests();
	check( 'not twice in a week', 1 === count( $GLOBALS['digests'] ) );
	check( 'not when the email is off', array() === $digest( 'publish', array( Competition::EMAIL_META => 'off' ), $left ) );
	check( 'not when suppressed', array() === $digest( 'publish', array( Agent_Requests::DISMISS_META => 1 ), $left ) );
	check( 'not when under contract', array() === $digest( 'fsbo_under_contract', array(), $left ) );
	check( 'not after another email this week', array() === $digest( 'publish', array( Competition::SENT_META => time() - 1 ), $left ) );
	$GLOBALS['recipient'] = '';
	check( 'no agent recipient: no line', false === strpos( $digest( 'publish' )[0][1], 'Talk to an agent' ) && array() === $digest( 'publish', array(), $left ) );
	$GLOBALS['recipient'] = 'agent@example.com';

	echo "--- one query per ZIP ---\n";
	reset_world();
	$GLOBALS['ids']  = array( 7, 8, 9 );
	$GLOBALS['rows'] = array( home( '1' ) );
	Competition::send_digests();
	check( 'three listings, one ZIP, one query', 1 === count( $GLOBALS['selects'] ) );

	echo "--- a cut-off batch ---\n";
	$marks = static function ( $n ) {
		reset_world();
		$rows = array();
		for ( $i = 1; $i <= $n; $i++ ) {
			$rows[] = array( 'zpid' => (string) $i, 'price' => 500000 );
		}
		Competition::route_rows( new \WP_REST_Request( array( 'zip' => '91803', 'complete' => true, 'rows' => $rows ) ) );
		return count( array_filter( $GLOBALS['queries'], static function ( $q ) { return false !== strpos( $q, 'SET gone_at' ); } ) );
	};
	check( 'under the limit marks the missing homes gone', 1 === $marks( Competition::MAX_ROWS - 1 ) );
	check( 'at the limit does not', 0 === $marks( Competition::MAX_ROWS ) );
	check( 'nor over it', 0 === $marks( Competition::MAX_ROWS + 1 ) );

	echo "--- carried through sign-in ---\n";
	check( 'known values kept', array( 'fsbo_agent' => 'market_gone', 'fsbo_for' => 7 ) === Accounts::agent_args( array( 'fsbo_agent' => 'market_gone', 'fsbo_for' => '7', 'redirect_to' => 'https://evil.example/' ) ) );
	check( 'link is allowed', array( 'fsbo_agent' => 'link' ) === Accounts::agent_args( array( 'fsbo_agent' => 'link' ) ) );
	foreach ( array( 30, 45, 60 ) as $day ) {
		check( "the {$day}-day email's link too", array( 'fsbo_agent' => "email_{$day}_day", 'fsbo_for' => 7 ) === Accounts::agent_args( array( 'fsbo_agent' => "email_{$day}_day", 'fsbo_for' => '7' ) ) );
	}
	check( 'a day that is no step is not', array() === Accounts::agent_args( array( 'fsbo_agent' => 'email_50_day' ) ) );
	$clean = true;
	foreach ( array( 'card_30_day', 'https://evil.example/', '"><script>', array( 'link' ), '' ) as $bad ) {
		$clean = $clean && array() === Accounts::agent_args( array( 'fsbo_agent' => $bad ) );
	}
	foreach ( array( '0', '-3', '7a', "7\n", '1.5', array( 7 ), '', '99999999999999999999' ) as $bad ) {
		$clean = $clean && array() === Accounts::agent_args( array( 'fsbo_for' => $bad ) );
	}
	check( 'anything else is dropped', $clean );

	echo "\n{$GLOBALS['pass']} passed, {$GLOBALS['fail']} failed\n";
	exit( $GLOBALS['fail'] ? 1 : 0 );
}
