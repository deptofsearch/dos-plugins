<?php
/**
 * FSBO Core 0.51.0: homes by market speed. Which speed a home gets, what the filter keeps and what each sort does.
 */

namespace {
	define( 'ABSPATH', __DIR__ );

	$GLOBALS['pass'] = 0;
	$GLOBALS['fail'] = 0;
	function check( $label, $ok ) {
		echo ( $ok ? '  PASS  ' : '  FAIL  ' ) . $label . "\n";
		$GLOBALS[ $ok ? 'pass' : 'fail' ]++;
	}
}

namespace FSBO {
	require dirname( __DIR__ ) . '/plugins/dos-fsbo-core/includes/class-market-speed.php';

	$cma = static function ( $label, $months, $zip = null ) {
		$speed = array_filter( array( 'label' => $label, 'monthsOfSupply' => $months ), static function ( $v ) { return null !== $v; } );
		if ( null !== $zip ) {
			$speed['zip'] = array( 'monthsOfSupply' => $zip );
		}
		return array( 'speed' => $speed );
	};

	check( 'cut-offs match the meter', array( 'fast', 'balanced', 'balanced', 'slow' ) === array_map( array( Market_Speed::class, 'zone' ), array( 2.9, 3, 6, 6.1 ) ) );
	check( "the home page's label wins over the months", 'balanced' === Market_Speed::from_cma( $cma( 'balanced', 2.96 ) )['zone'] );
	check( 'no label: the months decide', 'slow' === Market_Speed::from_cma( $cma( null, 9 ) )['zone'] );
	check( 'an unknown label is ignored', null === Market_Speed::from_cma( $cma( 'hot', null ) ) );
	check( 'no analysis, no speed', null === Market_Speed::from_cma( null ) && null === Market_Speed::from_cma( array( 'speed' => null ) ) );

	$speeds = Market_Speed::speeds( array(
		1 => array( null, '90001' ),
		2 => array( null, '90009' ),
		3 => array( $cma( 'slow', 9.4, 4.2 ), '90001' ),
		4 => array( $cma( 'fast', 1.1 ), '90002' ),
		5 => array( $cma( 'balanced', 3.2 ), '90003' ),
		6 => array( $cma( 'fast', 0 ), '90004' ),
		7 => array( $cma( 'fast', 1.1 ), '90005' ),
		8 => array( null, '' ),
	) );
	check( 'a home without an analysis takes its ZIP figure', array( 'zone' => 'balanced', 'months' => 4.2, 'zip' => true ) === $speeds[1] );
	check( 'no other home in the ZIP: no speed', ! isset( $speeds[2] ) && ! isset( $speeds[8] ) );

	$ids = array( 1, 2, 3, 4, 5, 6, 7 );
	check( 'fastest first, unknown last, ties in site order', array( 6, 4, 7, 5, 1, 3, 2 ) === Market_Speed::arrange( $ids, $speeds, '', 'fast' ) );
	check( 'slowest first, unknown still last', array( 3, 1, 5, 4, 7, 6, 2 ) === Market_Speed::arrange( $ids, $speeds, '', 'slow' ) );
	check( 'newest keeps the site order', $ids === Market_Speed::arrange( $ids, $speeds, '', 'new' ) );
	check( 'the filter keeps one speed', array( 4, 6, 7 ) === Market_Speed::arrange( $ids, $speeds, 'fast', 'new' ) );
	check( 'counts', array( 'all' => 7, 'fast' => 3, 'balanced' => 2, 'slow' => 1, 'unknown' => 1 ) === Market_Speed::counts( $ids, $speeds ) );
	check( 'bad values fall back', '' === Market_Speed::clean_speed( 'x' ) && 'fast' === Market_Speed::clean_sort( 'x' ) );
}

namespace {
	echo "\n{$GLOBALS['pass']} passed, {$GLOBALS['fail']} failed\n";
	exit( $GLOBALS['fail'] ? 1 : 0 );
}
