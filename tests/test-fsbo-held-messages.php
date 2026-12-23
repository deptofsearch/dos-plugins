<?php
/**
 * FSBO Core 0.48.0: a buyer's message on a Zillow home waits (seller_id 0) and is delivered only to a live owner
 * listing at the same address, once.
 */

namespace {
	define( 'ABSPATH', __DIR__ );
	define( 'DAY_IN_SECONDS', 86400 );

	$GLOBALS['fail'] = 0;
	function check( $label, $ok ) {
		echo ( $ok ? '  PASS  ' : '  FAIL  ' ) . $label . "\n";
		$GLOBALS['fail'] += $ok ? 0 : 1;
	}
	function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['options'] ) ? $GLOBALS['options'][ $k ] : $d; }
	function absint( $n ) { return abs( (int) $n ); }
	function wp_list_pluck( $list, $field ) { return array_map( static function ( $row ) use ( $field ) { return $row->$field; }, $list ); }
	function current_time() { return '2026-12-23 00:00:00'; }

	/** Just enough of wpdb: rows in memory, and an update that honors its WHERE. */
	class Fake_DB {
		public $rows = array();
		private function held( $sql ) {
			preg_match( '/listing_id IN \(([\d,]+)\)/', $sql, $m );
			$ids = array_map( 'intval', explode( ',', $m[1] ) );
			return array_values( array_filter( $this->rows, static function ( $r ) use ( $ids ) { return 0 === $r->seller_id && in_array( $r->listing_id, $ids, true ); } ) );
		}
		public function get_var( $sql ) { return count( $this->held( $sql ) ); }
		public function get_results( $sql ) { return array_map( static function ( $r ) { return clone $r; }, $this->held( $sql ) ); }
		public function update( $table, $data, $where ) {
			$n = 0;
			foreach ( $this->rows as $row ) {
				if ( $row->id === $where['id'] && $row->seller_id === $where['seller_id'] ) {
					foreach ( $data as $k => $v ) { $row->$k = $v; }
					++$n;
				}
			}
			return $n;
		}
	}
	function thread( $id, $listing, $seller, $email ) {
		return (object) array( 'id' => $id, 'listing_id' => $listing, 'seller_id' => $seller, 'buyer_email' => $email, 'created' => '2026-12-01 00:00:00' );
	}
	function listing( $id, $status, $author = 9 ) { return (object) array( 'ID' => $id, 'post_status' => $status, 'post_author' => $author ); }
}

namespace FSBO {
	class Data_Model { public static function live_statuses() { return array( 'publish', 'fsbo_under_contract' ); } }
	class Zillow {
		public static function is_zillow( $p ) { return 10 === (int) ( is_object( $p ) ? $p->ID : $p ); }
		public static function is_visible() { return $GLOBALS['visible']; }
		public static function twins_of() { return $GLOBALS['twins']; }
	}
	class Messages {
		public static function threads_table() { return 'threads'; }
		public static function token_for( $id ) { return 'token' . $id; }
		public static function thread_url( $t ) { return 'https://example.com/message/?t=' . $t; }
	}
	class Lifecycle { const CRON_HOOK = 'fsbo_daily'; public static function page_url( $k ) { return 'https://example.com/' . $k . '/'; } }
	class Mailer {
		public static function address_line() { return '100 Example St'; }
		public static function seller_email() { return 'owner@example.com'; }
		public static function send( $to, $subject, $lines ) { $GLOBALS['mail'][] = array( $to, $subject, implode( "\n", $lines ) ); }
	}
	require dirname( __DIR__ ) . '/plugins/dos-fsbo-core/includes/class-held-messages.php';

	$GLOBALS['options'] = array();
	$GLOBALS['visible'] = true;
	$GLOBALS['mail']    = array();
	$GLOBALS['twins']   = array( listing( 10, 'trash' ) );
	$GLOBALS['wpdb']    = new \Fake_DB();
	$db                 = $GLOBALS['wpdb'];
	$db->rows           = array( thread( 1, 10, 0, 'a@example.com' ), thread( 2, 10, 0, 'b@example.com' ), thread( 3, 11, 0, 'c@example.com' ), thread( 4, 10, 5, 'd@example.com' ) );

	check( 'a visible Zillow home takes messages', Held_Messages::accepts( listing( 10, 'publish' ) ) );
	check( 'an owner listing is not a held one', ! Held_Messages::accepts( listing( 20, 'publish' ) ) );
	$GLOBALS['visible'] = false;
	check( 'a hidden Zillow home does not', ! Held_Messages::accepts( listing( 10, 'publish' ) ) );
	$GLOBALS['visible']                         = true;
	$GLOBALS['options']['fsbo_zillow_messages'] = false;
	check( 'nor any home when switched off', ! Held_Messages::accepts( listing( 10, 'publish' ) ) );

	check( 'two are waiting', 2 === Held_Messages::waiting_for( listing( 20, 'pending' ) ) );
	foreach ( array( 'draft', 'pending', 'fsbo_paused', 'fsbo_sold' ) as $status ) {
		check( "nothing is delivered to a $status listing", 0 === Held_Messages::deliver( listing( 20, $status ) ) );
	}
	check( 'nor to a listing with no author, or a Zillow home', 0 === Held_Messages::deliver( listing( 20, 'publish', 0 ) ) && 0 === Held_Messages::deliver( listing( 10, 'publish' ) ) );
	check( 'no emails so far', array() === $GLOBALS['mail'] );

	check( 'both go to the approved listing', 2 === Held_Messages::deliver( listing( 20, 'publish' ) ) );
	check( 'and belong to its seller', 20 === $db->rows[0]->listing_id && 9 === $db->rows[1]->seller_id );
	check( 'other homes and other sellers are untouched', 0 === $db->rows[2]->seller_id && 5 === $db->rows[3]->seller_id );
	check( 'one email to the owner, one to each buyer', array( 'owner@example.com', 'a@example.com', 'b@example.com' ) === array_column( $GLOBALS['mail'], 0 ) );
	check( 'the owner never sees a buyer email', false === strpos( $GLOBALS['mail'][0][2], 'a@' ) );
	check( 'a second pass delivers nothing', 0 === Held_Messages::deliver( listing( 20, 'publish' ) ) && 3 === count( $GLOBALS['mail'] ) );

	exit( $GLOBALS['fail'] ? 1 : 0 );
}
