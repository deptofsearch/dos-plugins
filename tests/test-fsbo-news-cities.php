<?php
/**
 * FSBO Core 0.49.0: the cities a seller picks for the news page. What the route keeps and refuses, and how
 * "never picked" differs from "removed them all".
 */

namespace {
	define( 'ABSPATH', __DIR__ );

	$GLOBALS['pass'] = 0;
	$GLOBALS['fail'] = 0;
	$GLOBALS['meta'] = array();
	function check( $label, $ok ) {
		echo ( $ok ? '  PASS  ' : '  FAIL  ' ) . $label . "\n";
		$GLOBALS[ $ok ? 'pass' : 'fail' ]++;
	}

	class WP_Error {
		private $code;
		public function __construct( $code = '' ) { $this->code = $code; }
		public function get_error_code() { return $this->code; }
	}
	class WP_REST_Request {
		private $body;
		public function __construct( $body ) { $this->body = $body; }
		public function get_json_params() { return $this->body; }
	}
	function __( $s, $d = '' ) { return $s; }
	function get_current_user_id() { return 3; }
	function get_user_meta( $id, $k, $single = false ) { return $GLOBALS['meta'][ $id ][ $k ] ?? ''; }
	function update_user_meta( $id, $k, $v ) { $GLOBALS['meta'][ $id ][ $k ] = $v; return true; }
	function rest_ensure_response( $r ) { return $r; }
	function get_terms() {
		return array_merge( array( 'Alhambra', 'Los Angeles', 'Pacific Palisades', 'St. John&#039;s' ), array_map( static function ( $n ) { return "City $n"; }, range( 1, 12 ) ) );
	}
}

namespace FSBO {
	final class Data_Model { const TAXONOMY = 'fsbo_city'; }

	require dirname( __DIR__ ) . '/plugins/dos-fsbo-core/includes/class-dashboard.php';

	$send = static function ( $body ) { return Dashboard::rest_news_cities( new \WP_REST_Request( $body ) ); };

	check( 'never picked is null', null === Dashboard::news_cities( 3 ) );

	$r = $send( array( 'cities' => array( 'los angeles', 'Alhambra', 'Los Angeles', 'Atlantis', 7, array( 'x' ) ) ) );
	check( 'keeps known cities once, spelled the site\'s way, in order', array( 'Los Angeles', 'Alhambra' ) === $r['cities'] );
	check( 'and saves them for the caller only', array( 'Los Angeles', 'Alhambra' ) === Dashboard::news_cities( 3 ) && null === Dashboard::news_cities( 4 ) );

	$r = $send( array( 'cities' => array( "St. John's" ) ) );
	check( 'a name stored with an entity matches', array( "St. John's" ) === $r['cities'] );

	$r = $send( array( 'cities' => array_map( static function ( $n ) { return "City $n"; }, range( 1, 12 ) ) ) );
	check( 'stops at the limit', Dashboard::MAX_NEWS_CITIES === count( $r['cities'] ) );

	check( 'no list is refused', 'fsbo_bad_cities' === $send( array() )->get_error_code() );
	check( 'a non-list is refused', 'fsbo_bad_cities' === $send( array( 'cities' => 'Alhambra' ) )->get_error_code() );
	check( 'a non-JSON body is refused', 'fsbo_bad_cities' === $send( null )->get_error_code() );
	check( 'a refusal changes nothing', Dashboard::MAX_NEWS_CITIES === count( Dashboard::news_cities( 3 ) ) );

	$send( array( 'cities' => array() ) );
	check( 'removing them all is remembered as empty, not as never picked', array() === Dashboard::news_cities( 3 ) );

	echo "\n{$GLOBALS['pass']} passed, {$GLOBALS['fail']} failed\n";
	exit( $GLOBALS['fail'] ? 1 : 0 );
}
