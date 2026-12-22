<?php
/**
 * FSBO Core 0.40.0: an agent request is also queued with DoS Leads when it is active. Without it nothing
 * changes; with it, one lead under the request's own UUID, and the 15-minute retry queues nothing.
 */

namespace {
	define( 'ABSPATH', __DIR__ );
	define( 'DAY_IN_SECONDS', 86400 );
	define( 'MINUTE_IN_SECONDS', 60 );

	$GLOBALS['pass'] = 0;
	$GLOBALS['fail'] = 0;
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
	function is_wp_error( $t ) { return $t instanceof WP_Error; }
	function __( $s, $d = '' ) { return $s; }
	function get_option( $k, $d = false ) { return 'fsbo_agent_email' === $k ? 'agent@example.com' : $d; }
	function sanitize_email( $e ) { return $e; }
	function is_email( $e ) { return (bool) strpos( $e, '@' ); }
	function sanitize_textarea_field( $s ) { return trim( strip_tags( $s ) ); }
	function get_current_user_id() { return 3; }
	function get_post( $id ) { return (object) array( 'ID' => 7, 'post_author' => 3, 'post_status' => 'publish', 'post_type' => 'fsbo_listing' ); }
	function get_post_meta( $id, $k, $single = false ) { return $GLOBALS['meta'][ $k ] ?? ''; }
	function get_user_meta() { return ''; }
	function add_post_meta() { return true; }
	function wp_cache_delete() {}
	function delete_post_meta() {}
	function update_post_meta( $id, $k, $v ) { $GLOBALS['meta'][ $k ] = $v; return true; }
	function get_post_time() { return time() - 40 * DAY_IN_SECONDS; }
	function get_userdata() { return (object) array( 'display_name' => 'Pat Seller', 'user_email' => 'pat@example.com' ); }
	function get_permalink() { return 'https://example.com/homes/one/'; }
	function home_url( $p = '' ) { return 'https://example.com' . $p; }
	function number_format_i18n( $n ) { return number_format( $n ); }
	function wp_generate_uuid4() { return '11111111-2222-4333-8444-555555555555'; }
	function wp_schedule_single_event( $t, $h, $a ) { $GLOBALS['scheduled'][] = $h; }
	function wp_date( $f, $t = null ) { return date( $f, $t ?? time() ); }
	function rest_ensure_response( $r ) { return $r; }
}

namespace FSBO {
	class Data_Model {
		const POST_TYPE = 'fsbo_listing';
		const ST_SOLD   = 'fsbo_sold';
		const ST_AWAITING = 'fsbo_awaiting_payment';
		public static function live_statuses() { return array( 'publish' ); }
		public static function statuses() { return array( 'publish' => array( 'label' => 'Live' ) ); }
	}
	class Security { public static function hit() { return true; } }
	class Activity {
		public static function summary() { return array( 'showings' => 4, 'groups' => 5 ); }
		public static function groups_text() { return ''; }
		public static function entries() {
			return array(
				array( 'type' => 'offer', 'happened_on' => '2026-12-01', 'price' => 1, 'financing' => 'cash', 'status' => 'open', 'note' => 'PRIVATE-NOTE' ),
				array( 'type' => 'showing', 'note' => 'PRIVATE-NOTE' ),
			);
		}
	}
	class Messages { public static function count_for_listing() { return 2; } }
	class Repository {
		const VIEWS_TOTAL = '_views';
		public static function address_text() { return '1 Example St, Springfield, WA 00000'; }
		public static function get_field( $id, $name ) { return array( 'price' => 450000, 'city' => 'Springfield', 'state' => 'WA' )[ $name ] ?? ''; }
		public static function views_last_days() { return 12; }
		public static function owner_view() { return array( 'ok' => true ); }
	}
	class Mailer {
		public static function send( $to, $subject, $lines, $headers ) {
			$GLOBALS['mail'][] = func_get_args();
			return $GLOBALS['mail_ok'];
		}
	}

	require dirname( __DIR__ ) . '/plugins/dos-fsbo-core/includes/class-agent-requests.php';

	function submit() {
		$GLOBALS['meta'] = array();
		$GLOBALS['mail'] = array();
		return Agent_Requests::rest_request( new \WP_REST_Request( array( 'consent' => true, 'phone' => '555 010 0000', 'best_time' => 'morning', 'note' => 'Call me' ) ) );
	}
	$GLOBALS['mail_ok'] = false;

	echo "--- without DoS Leads ---\n";
	$out     = submit();
	$without = $GLOBALS['mail'];
	check( 'request goes through and is emailed', array( 'ok' => true ) === $out && 1 === count( $without ) );
	$stored = Agent_Requests::requests( 7 );

	echo "--- with DoS Leads ---\n";
	eval( 'function dos_lead( $type, $data ) { $GLOBALS["leads"][] = array( $type, $data, count( $GLOBALS["mail"] ), count( $GLOBALS["meta"]["_fsbo_agent_requests"] ?? array() ) ); if ( ! empty( $GLOBALS["lead_throws"] ) ) { throw new \\Error( "boom pat@example.com" ); } return $GLOBALS["lead_result"] ?? $data["event_id"]; }' );
	$GLOBALS['leads'] = array();
	$out              = submit();
	check( 'one call', 1 === count( $GLOBALS['leads'] ) );
	list( $type, $data, $mails, $saved ) = $GLOBALS['leads'][0];
	check( 'after the request is saved, before the email', 0 === $mails && 1 === $saved );
	check( 'type and the request UUID', 'seller.agent_request' === $type && Agent_Requests::requests( 7 )[0]['id'] === $data['event_id'] );
	check( 'person', array( 'email' => 'pat@example.com', 'name' => 'Pat Seller', 'phone' => '555 010 0000' ) === $data['person'] );
	check(
		'consent',
		array(
			'share_with_agent' => true,
			'contact_by_phone' => true,
			'contact_by_text'  => false,
			'marketing_email'  => false,
			'text'             => Agent_Requests::consent_text(),
			'text_version'     => 'fsbo-agent-1',
		) === $data['consent']
	);
	check(
		'intent and context',
		'sell' === $data['intent'] && array(
			'listing_id'  => 7,
			'listing_status' => 'publish',
			'trigger'     => 'link',
			'city'        => 'Springfield',
			'state'       => 'WA',
			'price'       => 450000,
			'status'      => 'Live',
			'days_live'   => 40,
			'views_7d'    => 12,
			'showings'    => 4,
			'offers'      => 1,
			'best_time'   => 'morning',
			'note'        => 'Call me',
			'request_id'  => $data['event_id'],
		) === $data['context']
	);
	check( 'no activity notes', false === strpos( json_encode( $data ), 'PRIVATE-NOTE' ) );
	check( 'no listing URL (slugs carry the street address)', false === strpos( json_encode( $data ), 'example.com\\/homes' ) );
	check( 'email unchanged', $without === $GLOBALS['mail'] );
	check( 'stored request unchanged in shape', array_keys( $stored[0] ) === array_keys( Agent_Requests::requests( 7 )[0] ) );

	echo "--- the retry ---\n";
	Agent_Requests::retry( 7, $data['event_id'] );
	check( 'queues nothing new', 1 === count( $GLOBALS['leads'] ) && 2 === count( $GLOBALS['mail'] ) );

	echo "--- a failed queue ---\n";
	$GLOBALS['lead_result'] = new \WP_Error( 'dos_leads_db' );
	$log                    = tempnam( sys_get_temp_dir(), 'log' );
	ini_set( 'error_log', $log );
	$out   = submit();
	$lines = (string) file_get_contents( $log );
	unlink( $log );
	check( 'the request still goes through', array( 'ok' => true ) === $out && 1 === count( $GLOBALS['mail'] ) );
	check( 'logged without personal data', false !== strpos( $lines, 'dos_leads_db' ) && false === strpos( $lines, 'pat' ) && false === strpos( $lines, '555' ) );

	echo "--- a queue that throws ---\n";
	$GLOBALS['lead_result'] = null;
	$GLOBALS['lead_throws'] = true;
	$log                    = tempnam( sys_get_temp_dir(), 'log' );
	ini_set( 'error_log', $log );
	$out   = submit();
	$lines = (string) file_get_contents( $log );
	unlink( $log );
	check( 'the request still goes through and is emailed', array( 'ok' => true ) === $out && 1 === count( $GLOBALS['mail'] ) );
	check( 'logged with a fixed line', false !== strpos( $lines, 'lead not queued (exception)' ) && false === strpos( $lines, 'pat' ) && false === strpos( $lines, 'boom' ) );

	echo "\n{$GLOBALS['pass']} passed, {$GLOBALS['fail']} failed\n";
	exit( $GLOBALS['fail'] > 0 ? 1 : 0 );
}
