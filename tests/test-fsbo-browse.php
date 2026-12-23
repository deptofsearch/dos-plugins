<?php
/**
 * FSBO Core 0.50.0: previous / next home. Where a home sits in the list the visitor came from, and when the
 * whole site's list is used instead.
 */

namespace {
	define( 'ABSPATH', __DIR__ );

	$GLOBALS['pass'] = 0;
	$GLOBALS['fail'] = 0;
	function check( $label, $ok ) {
		echo ( $ok ? '  PASS  ' : '  FAIL  ' ) . $label . "\n";
		$GLOBALS[ $ok ? 'pass' : 'fail' ]++;
	}

	function get_term_by( $by, $slug ) {
		return in_array( $slug, array( 'alder', 'cedar' ), true ) ? (object) array( 'slug' => $slug, 'name' => ucfirst( $slug ) ) : false;
	}
	class WP_Query {
		public $posts;
		public function __construct( $args ) { $this->posts = $args['homes']; }
	}
}

namespace FSBO {
	final class Data_Model { const TAXONOMY = 'fsbo_city'; }
	final class Public_Pages {
		public static function grid_args( $slug ) {
			$lists = array( '' => array( 9, 8, 7, 6, 5 ), 'alder' => array( 9, 7, 5 ), 'cedar' => array( 8 ) );
			return array( 'homes' => $lists[ $slug ] );
		}
		public static function stops_for( $args, $slug ) { return array( 1, 2, 3 ); }
		public static function price_bounds( $stops, $min, $max ) { return array( $min ? $min : null, $max ? $max : null ); }
		public static function with_price( $args, $min, $max ) {
			$args['homes'] = array_values( array_filter( $args['homes'], static function ( $id ) use ( $min ) { return $id >= $min; } ) );
			return $args;
		}
	}

	require dirname( __DIR__ ) . '/plugins/dos-fsbo-core/includes/class-browse.php';

	$at = static function ( ...$args ) {
		$p = Browse::place( ...$args );
		return array( $p['prev'], $p['next'], $p['position'], $p['total'], $p['same_list'] );
	};

	check( 'middle of the whole site', array( 8, 6, 3, 5, true ) === $at( 7 ) );
	check( 'first home has no previous', array( 0, 8, 1, 5, true ) === $at( 9 ) );
	check( 'last home has no next', array( 6, 0, 5, 5, true ) === $at( 5 ) );
	check( 'a city list skips other cities', array( 9, 5, 2, 3, true ) === $at( 7, 'alder' ) );
	check( 'a price range narrows the list', array( 8, 0, 3, 3, true ) === $at( 7, '', 7 ) );
	check( 'a city with one home uses the whole site', array( 9, 7, 2, 5, false ) === $at( 8, 'cedar' ) );
	check( 'a home outside the list uses the whole site', array( 9, 7, 2, 5, false ) === $at( 8, 'alder' ) );
	check( 'an unknown city uses the whole site', array( 8, 6, 3, 5, false ) === $at( 7, 'nowhere' ) );
	check( 'a home in no list has no neighbours', array( 0, 0, 0, 5, true ) === $at( 99 ) );
	check( 'the fallback drops the city and price labels', null === Browse::place( 8, 'cedar', 3 )['city'] && false === Browse::place( 8, 'cedar', 3 )['filtered'] );
}

namespace {
	echo "\n{$GLOBALS['pass']} passed, {$GLOBALS['fail']} failed\n";
	exit( $GLOBALS['fail'] ? 1 : 0 );
}
