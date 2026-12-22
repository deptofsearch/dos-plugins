<?php
/**
 * FSBO Core 0.42.0: asking for an agent with no listing. What the route takes and refuses, the 30-day limit and
 * how it carries to a listing added afterwards, and what the email, lead and webhook say. 0.42.1: the typed
 * address is in the email and webhook, never in the lead.
 */

namespace {
	define( 'ABSPATH', __DIR__ );
	define( 'DAY_IN_SECONDS', 86400 );
	define( 'MINUTE_IN_SECONDS', 60 );
	define( 'ENT_WP', ENT_QUOTES );

	$GLOBALS['pass'] = 0;
	$GLOBALS['fail'] = 0;
	function check( $label, $ok ) {
		echo ( $ok ? '  PASS  ' : '  FAIL  ' ) . $label . "\n";
		$GLOBALS[ $ok ? 'pass' : 'fail' ]++;
	}

	class WP_Error {
		private $code;
		private $data;
		private $msg;
		public function __construct( $code = '', $msg = '', $data = null ) { $this->code = $code; $this->msg = $msg; $this->data = $data; }
		public function get_error_data() { return $this->data; }
		public function get_error_code() { return $this->code; }
		public function get_error_message() { return $this->msg; }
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
	function __( $s, $d = '' ) { return $s; }
	function is_wp_error( $t ) { return $t instanceof WP_Error; }
	function get_option( $k, $d = false ) {
		$options = array( 'fsbo_agent_email' => $GLOBALS['recipient'], 'fsbo_agent_webhook' => $GLOBALS['hook'] );
		return isset( $options[ $k ] ) ? $options[ $k ] : $d;
	}
	function sanitize_email( $e ) { return $e; }
	function is_email( $e ) { return (bool) strpos( $e, '@' ); }
	function sanitize_text_field( $s ) { return trim( preg_replace( '/\s+/', ' ', strip_tags( $s ) ) ); }
	function sanitize_textarea_field( $s ) { return trim( strip_tags( $s ) ); }
	function wp_parse_url( $url, $part = -1 ) { return parse_url( $url, $part ); }
	function wp_salt() { return 'salt'; }
	function wp_json_encode( $v ) { return json_encode( $v ); }
	function wp_safe_remote_post( $url, $args ) { $GLOBALS['posts'][] = json_decode( $args['body'], true ); return array( 'code' => $GLOBALS['hook_code'] ); }
	function wp_remote_retrieve_response_code( $r ) { return $r['code']; }
	function get_current_user_id() { return 3; }
	function get_post( $id ) { return (object) array( 'ID' => $id, 'post_author' => 3, 'post_status' => $GLOBALS['status'], 'post_type' => 'fsbo_listing', 'post_title' => '' ); }
	function get_post_meta( $id, $k, $single = false ) { return $GLOBALS['meta'][ $k ] ?? ''; }
	function update_post_meta( $id, $k, $v ) { $GLOBALS['meta'][ $k ] = $v; return true; }
	function get_user_meta( $id, $k, $single = false ) { return $GLOBALS['user_meta'][ $id ][ $k ] ?? ''; }
	function update_user_meta( $id, $k, $v ) { $GLOBALS['user_meta'][ $id ][ $k ] = $v; return true; }
	function add_post_meta( $id, $k, $v, $unique = false ) {
		if ( $unique && isset( $GLOBALS['meta'][ $k ] ) ) {
			return false;
		}
		$GLOBALS['meta'][ $k ] = $v;
		return true;
	}
	function delete_post_meta( $id, $k ) { unset( $GLOBALS['meta'][ $k ] ); }
	function add_user_meta( $id, $k, $v, $unique = false ) {
		if ( $unique && isset( $GLOBALS['user_meta'][ $id ][ $k ] ) ) {
			return false;
		}
		$GLOBALS['user_meta'][ $id ][ $k ] = $v;
		return true;
	}
	function delete_user_meta( $id, $k ) { unset( $GLOBALS['user_meta'][ $id ][ $k ] ); }
	function wp_cache_delete() {}
	function current_user_can( $cap ) { return in_array( $cap, $GLOBALS['caps'], true ); }
	function get_post_time() { return time() - 40 * DAY_IN_SECONDS; }
	function get_userdata() { return (object) array( 'display_name' => 'Pat Seller', 'user_email' => 'pat@example.com' ); }
	function home_url( $p = '' ) { return 'https://example.com' . $p; }
	function get_bloginfo() { return 'Example Site'; }
	function wp_specialchars_decode( $s ) { return $s; }
	function number_format_i18n( $n ) { return number_format( $n ); }
	function wp_generate_uuid4() { return sprintf( '11111111-2222-4333-8444-%012d', ++$GLOBALS['uuid'] ); }
	function wp_schedule_single_event( $when, $hook, $args ) { $GLOBALS['events'][] = array( $hook, $args ); }
	function wp_date( $f, $t = null ) { return date( $f, $t ?? time() ); }
	function rest_ensure_response( $r ) { return $r; }
	function get_posts() {
		return array_map( static function ( $status ) { return (object) array( 'post_status' => $status ); }, $GLOBALS['mine'] );
	}
	function dos_lead( $type, $data ) { $GLOBALS['leads'][] = array( 'type' => $type ) + $data; return $data['event_id']; }
}

namespace FSBO {
	class Data_Model {
		const POST_TYPE   = 'fsbo_listing';
		const ST_AWAITING = 'fsbo_awaiting_payment';
		const ST_SOLD     = 'fsbo_sold';
		public static function live_statuses() { return array( 'publish' ); }
		public static function statuses() { return array(); }
	}
	class Security {
		public static function ip_hash() { return $GLOBALS['ip']; }
		public static function hit( $key, $limit, $window ) {
			$GLOBALS['hits'][ $key ] = ( $GLOBALS['hits'][ $key ] ?? 0 ) + 1;
			return $GLOBALS['hits'][ $key ] <= $limit;
		}
	}
	class Activity {
		const FIRST_LIVE = '_fsbo_first_live_ts';
		public static function summary() { return array( 'showings' => 0, 'groups' => 0, 'open_offer' => false ); }
	}
	class Competition {
		const MARKET_META = '_fsbo_market_event';
		public static function comparable() { return true; }
		public static function clean_zip( $z ) { return $z; }
	}
	class Zillow {
		public static function not_zillow_meta_query() { return array(); }
	}
	class Rest {
		public static function list_mine() { return array( 'listings' => array(), 'agent' => Agent_Requests::seller_state( 3 ) ); }
	}
	class Fields {
		public static function meta_key( $name ) { return '_fsbo_' . $name; }
		public static function service_area() { return array( 'name' => $GLOBALS['area'], 'state' => 'WA', 'zips' => array() ); }
	}
	class Mailer {
		public static function send( $to, $subject, $lines, $headers ) {
			$GLOBALS['mail'][] = array( $subject, implode( "\n", $lines ), $headers );
			return $GLOBALS['mail_ok'];
		}
	}

	// The real Repository, so the no-listing address and the listing address are built by the same code.
	require dirname( __DIR__ ) . '/plugins/dos-fsbo-core/includes/class-repository.php';
	require dirname( __DIR__ ) . '/plugins/dos-fsbo-core/includes/class-agent-requests.php';

	function reset_world( array $mine = array() ) {
		$GLOBALS['recipient'] = 'agent@example.com';
		$GLOBALS['hook']      = '';
		$GLOBALS['hook_code'] = 200;
		$GLOBALS['mail_ok']   = true;
		$GLOBALS['mine']      = $mine;
		$GLOBALS['status']    = 'draft';
		$GLOBALS['area']      = 'Springfield County';
		$GLOBALS['uuid']      = 0;
		$GLOBALS['caps']      = array();
		$GLOBALS['ip']        = 'ip-one';
		foreach ( array( 'mail', 'leads', 'posts', 'events', 'meta', 'user_meta', 'hits' ) as $key ) {
			$GLOBALS[ $key ] = array();
		}
	}
	function body( array $extra = array() ) {
		return $extra + array( 'consent' => true, 'phone' => '555 010 0000', 'best_time' => 'morning' );
	}
	function ask( array $extra = array() ) {
		return Agent_Requests::rest_seller_request( new \WP_REST_Request( body( $extra ) ) );
	}
	function code( $out ) {
		return is_wp_error( $out ) ? $out->get_error_data()['status'] : 200;
	}
	function nothing_sent() {
		return ! $GLOBALS['mail'] && ! $GLOBALS['leads'] && ! Agent_Requests::seller_requests( 3 );
	}
	function aged( $days ) {
		$GLOBALS['user_meta'][3][ Agent_Requests::SELLER_META ] = array( array( 'id' => 'x', 'ts' => time() - $days * DAY_IN_SECONDS ) );
	}

	echo "--- what the route takes ---\n";
	foreach ( array( 'missing' => null, 'false' => false, '"false"' => 'false' ) as $label => $consent ) {
		reset_world();
		check( 'consent ' . $label . ': 400, nothing sent', 400 === code( ask( array( 'consent' => $consent ) ) ) && nothing_sent() );
	}
	foreach ( array( 'bad phone' => array( 'phone' => 'x' ), 'bad time' => array( 'best_time' => 'noon' ), 'long note' => array( 'note' => str_repeat( 'a', 1001 ) ) ) as $label => $bad ) {
		reset_world();
		check( $label . ': 400, nothing sent', 400 === code( ask( $bad ) ) && nothing_sent() );
	}
	foreach ( array( '9180', '918031', '9180a', "91803x" ) as $zip ) {
		reset_world();
		check( 'ZIP ' . $zip . ': 400, nothing sent', 400 === code( ask( array( 'zip' => $zip ) ) ) && nothing_sent() );
	}
	reset_world();
	ask( array( 'city' => ' <b>Springfield</b> ', 'state' => 'wa', 'zip' => '91803', 'street' => ' <i>1 Secret St</i> ', 'unit' => 'Apt 9', 'address' => '9 Posted Ave', 'trigger' => 'market_new' ) );
	$entry = Agent_Requests::seller_requests( 3 )[0];
	check( 'stored: id, time, contact, flags', 36 === strlen( $entry['id'] ) && $entry['ts'] > time() - 5 && '555 010 0000' === $entry['phone'] && 'link' === $entry['trigger'] && true === $entry['email_ok'] && true === $entry['consent'] );
	check( 'the trigger is always link', 'link' === $GLOBALS['leads'][0]['context']['trigger'] );
	check( 'the lock is released', ! isset( $GLOBALS['user_meta'][3][ Agent_Requests::LOCK_META ] ) );
	check( 'city, state and ZIP cleaned', 'Springfield' === $entry['city'] && 'WA' === $entry['state'] && '91803' === $entry['zip'] );
	check( 'street and unit cleaned and stored', '1 Secret St' === $entry['street'] && 'Apt 9' === $entry['unit'] );
	check( 'a posted address is not read', false === strpos( json_encode( array( $GLOBALS['user_meta'], $GLOBALS['mail'], $GLOBALS['leads'] ) ), 'Posted' ) );

	echo "--- the email ---\n";
	list( $subject, $text, $headers ) = $GLOBALS['mail'][0];
	check( 'subject is the address', 'Listing agent request: 1 Secret St Apt 9, Springfield, WA 91803' === $subject );
	check( 'address line, and no city/state/ZIP lines', false !== strpos( $text, "Status: No active listing\nAddress: 1 Secret St Apt 9, Springfield, WA 91803\n\n" ) && ! preg_match( '/City:|State:|ZIP code:/', $text ) );
	check( 'contact, how they asked, consent, id', false !== strpos( $text, 'Phone: 555 010 0000' ) && false !== strpos( $text, 'Best time: morning' ) && false !== strpos( $text, 'How they asked: Asked from the dashboard' ) && false !== strpos( $text, 'Request ID: ' . $entry['id'] ) );
	check( 'no link, price or stats', ! preg_match( '/Listing:|Asking price|Views|Showings|Offers|https?:/', $text ) );
	check( 'reply goes to the seller', array( 'Reply-To: Pat Seller <pat@example.com>' ) === $headers );
	foreach ( array( 'street' => '1 Secret St', 'unit' => 'Apt 9', 'city' => 'Springfield', 'state' => 'WA', 'zip' => '91803' ) as $name => $value ) {
		$GLOBALS['meta'][ '_fsbo_' . $name ] = $value;
	}
	check( 'reads the same as a listing address', Repository::address_text( 7 ) === Agent_Requests::seller_payload( $entry )['address'] );
	reset_world();
	ask( array( 'street' => '1 Secret St' ) );
	check( 'street alone: empty parts skipped', 'Listing agent request: 1 Secret St' === $GLOBALS['mail'][0][0] && false !== strpos( $GLOBALS['mail'][0][1], "Address: 1 Secret St\n" ) );
	reset_world();
	ask( array( 'city' => 'Springfield', 'state' => 'wa', 'zip' => '91803', 'unit' => 'Apt 9' ) );
	check( 'no street: city, state and ZIP lines, subject from the city', 'Listing agent request: Springfield, WA' === $GLOBALS['mail'][0][0] && false !== strpos( $GLOBALS['mail'][0][1], "Status: No active listing\nCity: Springfield\nState: WA\nZIP code: 91803" ) && ! preg_match( '/Address:|Apt 9/', $GLOBALS['mail'][0][1] ) );
	reset_world();
	ask( array( 'street' => "1 Se\x07cret\x00 St\r\nBcc: x\x7f", 'unit' => "A\x1bpt 9\xc2\x85" ) );
	$entry = Agent_Requests::seller_requests( 3 )[0];
	check( 'control characters stripped', '1 Secret St Bcc: x' === $entry['street'] && 'Apt 9' === $entry['unit'] && ! preg_match( '/\p{Cc}/u', $GLOBALS['mail'][0][0] ) );
	reset_world();
	ask( array( 'street' => str_repeat( 's', 200 ), 'unit' => str_repeat( 'u', 80 ) ) );
	$entry = Agent_Requests::seller_requests( 3 )[0];
	check( 'street and unit capped', 120 === strlen( $entry['street'] ) && 40 === strlen( $entry['unit'] ) );
	reset_world();
	ask( array( 'street' => array( 'x' ) ) );
	check( 'a street that is not text is dropped', '' === Agent_Requests::seller_requests( 3 )[0]['street'] );
	reset_world();
	ask( array( 'note' => 'Call late' ) );
	check( 'no location: the site market, no empty lines', 'Listing agent request: Springfield County' === $GLOBALS['mail'][0][0] && ! preg_match( '/Address:|City:|ZIP/', $GLOBALS['mail'][0][1] ) && false !== strpos( $GLOBALS['mail'][0][1], 'Note: Call late' ) );
	reset_world();
	$GLOBALS['area'] = '';
	ask();
	check( 'no market either: the site name', 'Listing agent request: Example Site' === $GLOBALS['mail'][0][0] );

	echo "--- the lead ---\n";
	reset_world();
	ask( array( 'street' => '1 Secret St', 'unit' => 'Apt 9', 'city' => 'Springfield', 'zip' => '91803', 'note' => 'n' ) );
	$lead = $GLOBALS['leads'][0];
	check( 'same envelope', 'seller.agent_request' === $lead['type'] && 'sell' === $lead['intent'] && 'fsbo-agent-1' === $lead['consent']['text_version'] && 'pat@example.com' === $lead['person']['email'] && $lead['event_id'] === $lead['context']['request_id'] );
	check( 'context: no listing', array( 'listing_status', 'trigger', 'city', 'zip', 'best_time', 'note', 'request_id' ) === array_keys( $lead['context'] ) && 'none' === $lead['context']['listing_status'] );

	check( 'no street, unit or address in the lead', ! preg_match( '/Secret|Apt 9|"street"|"unit"|"address"/', json_encode( $lead ) ) );

	echo "--- an open listing ---\n";
	foreach ( array( 'draft', 'pending', 'publish', 'fsbo_paused', 'fsbo_expired', 'fsbo_rejected' ) as $open ) {
		reset_world( array( 'fsbo_sold', $open ) );
		check( $open . ': 409, nothing sent', 409 === code( ask() ) && nothing_sent() && false === Agent_Requests::seller_state( 3 )['can_request'] );
	}
	reset_world( array( 'fsbo_sold', 'fsbo_sold' ) );
	check( 'only sold homes: allowed', Agent_Requests::seller_state( 3 )['can_request'] && 200 === code( ask() ) && 1 === count( $GLOBALS['mail'] ) );

	echo "--- every 30 days ---\n";
	reset_world();
	$out = ask();
	check( 'answers with the list shape', isset( $out['listings'], $out['agent'] ) && false === $out['agent']['can_request'] && true === $out['agent']['limited'] && $out['agent']['last_request_ts'] > 0 );
	check( 'a second is refused', 429 === code( ask() ) && 1 === count( $GLOBALS['mail'] ) );
	reset_world();
	aged( 29 );
	check( '29 days: refused', 429 === code( ask() ) );
	reset_world();
	aged( 31 );
	$state = Agent_Requests::seller_state( 3 );
	check( '31 days: allowed', $state['can_request'] && ! $state['limited'] && 200 === code( ask() ) && 2 === count( Agent_Requests::seller_requests( 3 ) ) );
	reset_world();
	$GLOBALS['recipient'] = '';
	check( 'no recipient: off', 503 === code( ask() ) && false === Agent_Requests::seller_state( 3 )['can_request'] );
	reset_world();
	$GLOBALS['meta'][ Agent_Requests::REQUESTS_META ] = array( array( 'ts' => time() ) );
	check( 'a request about a listing does not count', 200 === code( ask() ) );

	echo "--- carried to a listing added afterwards ---\n";
	reset_world();
	ask();
	$ts    = Agent_Requests::seller_requests( 3 )[0]['ts'];
	$state = Agent_Requests::state( get_post( 7 ), Activity::summary() );
	check( 'the listing cannot ask, and shows when', false === $state['can_request'] && false === $state['card'] && $ts === $state['last_request_ts'] );
	$out = Agent_Requests::rest_request( new \WP_REST_Request( body() ) );
	check( 'the listing route refuses the same way', is_wp_error( $out ) && 'fsbo_agent_limit' === $out->get_error_code() && 429 === code( $out ) && 1 === count( $GLOBALS['mail'] ) );
	$GLOBALS['meta']['_fsbo_zip']                     = '91803';
	$GLOBALS['meta'][ Competition::MARKET_META ] = array( 'ts' => time(), 'week' => 'w', 'zip' => '91803', 'type' => 'new', 'home' => array() );
	check( 'and no market prompt', null === Agent_Requests::market_for( get_post( 7 ), Activity::summary() ) );
	reset_world();
	aged( 31 );
	$state = Agent_Requests::state( get_post( 7 ), Activity::summary() );
	check( 'after 30 days the listing is free', $state['can_request'] && 0 === $state['last_request_ts'] );

	echo "--- daily caps ---\n";
	reset_world();
	$codes = array();
	for ( $i = 0; $i < 4; $i++ ) {
		unset( $GLOBALS['user_meta'][3] );
		$codes[] = code( ask() );
	}
	check( 'three a day from one connection, then 429', array( 200, 200, 200, 429 ) === $codes && 3 === count( $GLOBALS['mail'] ) );
	$GLOBALS['ip'] = 'ip-two';
	check( 'another connection may still ask', 200 === code( ask() ) );
	reset_world();
	$codes = array();
	for ( $i = 0; $i < 11; $i++ ) {
		unset( $GLOBALS['user_meta'][3] );
		$GLOBALS['ip'] = 'ip-' . $i;
		$codes[]       = code( ask() );
	}
	check( 'ten a day per seller across connections', array_fill( 0, 10, 200 ) === array_slice( $codes, 0, 10 ) && 429 === $codes[10] && 10 === count( $GLOBALS['mail'] ) );
	check( 'the seller bucket is shared with the listing route', 11 === $GLOBALS['hits']['agent_request:3'] );
	reset_world();
	ask( array( 'consent' => false ) );
	check( 'a refused request does not count toward the connection cap', ! isset( $GLOBALS['hits']['agent_request_ip:ip-one'] ) );

	echo "--- double submit ---\n";
	reset_world();
	$GLOBALS['user_meta'][3][ Agent_Requests::LOCK_META ] = time() - 5;
	$out = ask();
	check( 'seller route: locked, 409, nothing sent', 409 === code( $out ) && 'fsbo_agent_busy' === $out->get_error_code() && nothing_sent() );
	check( 'and another\'s lock is left alone', isset( $GLOBALS['user_meta'][3][ Agent_Requests::LOCK_META ] ) );
	$GLOBALS['user_meta'][3][ Agent_Requests::LOCK_META ] = time() - 61;
	check( 'a stale lock is cleared', 200 === code( ask() ) && ! isset( $GLOBALS['user_meta'][3][ Agent_Requests::LOCK_META ] ) );
	reset_world();
	$GLOBALS['meta'][ Agent_Requests::LOCK_META ] = time() - 5;
	$out = Agent_Requests::rest_request( new \WP_REST_Request( body() ) );
	check( 'listing route: locked, 409, nothing sent', 409 === code( $out ) && ! $GLOBALS['mail'] && ! $GLOBALS['leads'] && ! Agent_Requests::requests( 7 ) );
	reset_world();
	$lock = new \ReflectionMethod( Agent_Requests::class, 'lock' );
	if ( PHP_VERSION_ID < 80100 ) {
		$lock->setAccessible( true );
	}
	$GLOBALS['meta'][ Agent_Requests::LOCK_META ] = time() - 61;
	check( 'listing lock: a stale one is retaken, a fresh one holds', true === $lock->invoke( null, 'post', 7 ) && false === $lock->invoke( null, 'post', 7 ) );

	echo "--- admins and moderators ---\n";
	reset_world();
	$GLOBALS['caps'] = array( 'edit_others_fsbo_listings' );
	check( '403, nothing sent, and the state says no', 403 === code( ask() ) && nothing_sent() && false === Agent_Requests::seller_state( 3 )['can_request'] );

	echo "--- the refusal's wording ---\n";
	reset_world();
	aged( 1 );
	$out = Agent_Requests::rest_request( new \WP_REST_Request( body() ) );
	check( 'from a request with no listing: does not name the listing', 429 === code( $out ) && 0 === strpos( $out->get_error_message(), 'You already asked for an agent on ' ) );
	reset_world();
	$GLOBALS['meta'][ Agent_Requests::REQUESTS_META ] = array( array( 'ts' => time() - DAY_IN_SECONDS ) );
	$out = Agent_Requests::rest_request( new \WP_REST_Request( body() ) );
	check( 'from the listing\'s own request: names the listing', 429 === code( $out ) && 0 === strpos( $out->get_error_message(), 'You already asked about this listing on ' ) );

	echo "--- webhook and retry ---\n";
	reset_world();
	$GLOBALS['hook'] = 'https://example.com/hook';
	ask( array( 'street' => '1 Secret St', 'city' => 'Springfield' ) );
	$sent = $GLOBALS['posts'][0];
	check( 'same event, no listing fields', 'fsbo.agent_request' === $sent['event'] && array( 'seller_name', 'seller_email', 'phone', 'best_time', 'note', 'address', 'listing_status', 'trigger', 'city', 'state', 'zip', 'request_id', 'site_url' ) === array_keys( $sent['request'] ) );
	check( 'the webhook has the address', '1 Secret St, Springfield' === $sent['request']['address'] );
	check( 'delivered: no retry', ! $GLOBALS['events'] );
	reset_world();
	$GLOBALS['hook']      = 'https://example.com/hook';
	$GLOBALS['hook_code'] = 500;
	$GLOBALS['mail_ok']   = false;
	ask( array( 'street' => '1 Secret St' ) );
	$id = Agent_Requests::seller_requests( 3 )[0]['id'];
	check( 'failed: its own retry', array( array( Agent_Requests::SELLER_RETRY_HOOK, array( 3, $id ) ) ) === $GLOBALS['events'] );
	$GLOBALS['hook_code'] = 200;
	$GLOBALS['mail_ok']   = true;
	Agent_Requests::retry_seller( 3, $id );
	$entry = Agent_Requests::seller_requests( 3 )[0];
	check( 'retry sends both and records it', $entry['email_ok'] && $entry['webhook_ok'] && 2 === $entry['attempts'] && 2 === count( $GLOBALS['mail'] ) && 1 === count( $GLOBALS['leads'] ) );

	check( 'the retried email and webhook keep the address', 'Listing agent request: 1 Secret St' === $GLOBALS['mail'][1][0] && '1 Secret St' === $GLOBALS['posts'][1]['request']['address'] );
	reset_world();
	$GLOBALS['user_meta'][3][ Agent_Requests::SELLER_META ] = array( array( 'id' => 'old', 'ts' => time(), 'user_id' => 3, 'phone' => '555 010 0000', 'best_time' => 'morning', 'note' => '', 'trigger' => 'link', 'city' => 'Springfield', 'state' => '', 'zip' => '', 'to' => 'agent@example.com', 'webhook' => false, 'email_ok' => false, 'webhook_ok' => false, 'attempts' => 1 ) );
	Agent_Requests::retry_seller( 3, 'old' );
	check( 'a request stored by 0.42.0 still retries', 'Listing agent request: Springfield' === $GLOBALS['mail'][0][0] && false === strpos( $GLOBALS['mail'][0][1], 'Address:' ) );

	echo "\n{$GLOBALS['pass']} passed, {$GLOBALS['fail']} failed\n";
	exit( $GLOBALS['fail'] ? 1 : 0 );
}
