<?php
/**
 * FSBO Core 0.34.0 "If you listed today": the report built from the speed block the value tool's
 * webhook returns. Checks what each piece says, what visitors and owners see, and that an analysis
 * saved before 0.34.0 (no report fields) shows nothing new.
 */

namespace {
	define( 'ABSPATH', __DIR__ );
	function __( $s ) { return $s; }
	function esc_html__( $s ) { return htmlspecialchars( $s, ENT_QUOTES ); }
	function _n( $one, $many, $n ) { return 1 === (int) $n ? $one : $many; }
	function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
	function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
	function number_format_i18n( $n, $d = 0 ) { return number_format( (float) $n, $d ); }
	function wp_date( $f, $ts ) { return gmdate( $f, $ts ); }

	$GLOBALS['pass'] = 0;
	$GLOBALS['fail'] = 0;
	function check( $label, $ok ) {
		echo ( $ok ? '  PASS  ' : '  FAIL  ' ) . $label . "\n";
		$GLOBALS[ $ok ? 'pass' : 'fail' ]++;
	}
}

namespace FSBO {
	require dirname( __DIR__ ) . '/plugins/dos-fsbo-core/includes/class-analysis.php';

	$speed = array(
		'medianListToClose' => 36,
		'listToCloseLow'    => 21,
		'listToCloseHigh'   => 103,
		'trend'             => array(
			'enough'        => true,
			'basisLabel'    => 'homes like this within 2 miles',
			'direction'     => 'mixed',
			'newestPartial' => true,
			'buckets'       => array(
				array( 'sales' => 5, 'medianListToClose' => 42 ),
				array( 'sales' => 9, 'medianListToClose' => 28 ),
				array( 'sales' => 6, 'medianListToClose' => 109 ),
			),
		),
		'competition'       => array(
			'enough' => true, 'count' => 14, 'zipCount' => 98, 'basisLabel' => 'homes like this within 2 miles', 'dataAt' => '2026-12-17',
			'newThisWeek' => 1, 'priceLow' => 439900, 'priceHigh' => 1100000, 'priceQ1' => 725000, 'priceMedian' => 811450, 'priceQ3' => 937250,
			'medianPpsf' => 576, 'medianDaysListed' => 71, 'listed60Plus' => 9,
			'list' => array( array( 'beds' => 3, 'baths' => 2.5, 'sqft' => 1400, 'price' => 690000, 'ppsf' => 493, 'daysListed' => 12, 'byOwner' => true, 'street' => '1 Secret St' ) ),
		),
	);
	$cma = array( 'estimate' => array( 'low' => 715000, 'mid' => 735000, 'high' => 795000 ), 'speed' => $speed );

	echo "--- the report ---\n";
	$v = Analysis::report_html( $cma, '91342', false );
	$o = Analysis::report_html( $cma, '91342', true );
	check( 'has the heading', false !== strpos( $v, 'If you listed today' ) );
	check( 'time to sell: median and middle half', false !== strpos( $v, 'a median 36 days' ) && false !== strpos( $v, 'Most took 21 to 103 days' ) );
	check( 'direction: oldest first, with the pill', false !== strpos( $v, '5 → 9 → 6 sales a month' ) && false !== strpos( $v, 'Mixed signals' ) );
	check( 'the newest bar is hollow', false !== strpos( $v, 'fsbo-rp-bar--partial' ) && 1 === substr_count( $v, 'fsbo-rp-bar--partial' ) );
	check( 'competition head count and new this week', false !== strpos( $v, '14 homes for sale among homes like this within 2 miles. 1 is new this week.' ) );
	check( 'asking range and $/sq ft', false !== strpos( $v, 'Asking $439,900 to $1,100,000, median $811,450, median $576 a square foot.' ) );
	check( 'placing: 735k is in the middle of 725k–937k', false !== strpos( $v, 'in the middle of their asking prices' ) );
	check( 'days listed', false !== strpos( $v, 'listed a median 71 days; 9 for 60 days or more' ) );
	check( 'carries its data date', false !== strpos( $v, 'as of the Dec 17 check' ) );
	check( 'says it is not an appraisal or pricing advice', false !== strpos( $v, 'not an appraisal or a pricing recommendation' ) );
	check( 'visitors get no list of homes', false === strpos( $v, '<table' ) );
	check( 'owners get the list', false !== strpos( $o, '<table' ) && false !== strpos( $o, '$690,000' ) && false !== strpos( $o, 'by owner' ) );
	check( 'never a street, even if one is in the data', false === strpos( $o, 'Secret' ) );

	echo "\n--- edges ---\n";
	check( 'an analysis from before 0.34.0 shows nothing new', '' === Analysis::report_html( array( 'speed' => array( 'medianListToClose' => 30 ) ), '91342' ) );
	$few = $cma;
	$few['speed']['competition'] = array( 'enough' => false, 'count' => 1, 'zipCount' => 4, 'dataAt' => '2026-12-17' );
	check( 'few competitors: a plain line and the ZIP count', false !== strpos( Analysis::report_html( $few, '90026' ), 'Few similar homes are for sale in 90026 right now. 4 homes of any kind are for sale in the ZIP.' ) );
	$thin = $cma;
	$thin['speed']['trend'] = array( 'enough' => false );
	check( 'thin trend: says so', false !== strpos( Analysis::report_html( $thin, '91342' ), 'Not enough sales to call a trend' ) );
	check( 'placing below / above', 'below' === Analysis::placing( array( 'estimate' => array( 'mid' => 500000 ) ), $speed['competition'] ) && 'above' === Analysis::placing( array( 'estimate' => array( 'mid' => 990000 ) ), $speed['competition'] ) );
	check( 'no estimate, no placing line', '' === Analysis::placing( array(), $speed['competition'] ) );
	$t = array( 'enough' => true, 'direction' => 'rising', 'buckets' => array( array( 'sales' => 6 ), array( 'sales' => 8 ), array( 'sales' => 11 ) ) );
	check( 'rising reads "6 → 8 → 11"', array( 'Demand rising', '6 → 8 → 11 sales a month over the last 90 days, oldest first.' ) === Analysis::direction_words( $t ) );
	$x = $cma;
	$x['speed']['competition']['basisLabel'] = '<script>x</script>';
	check( 'text from the webhook is escaped', false === strpos( Analysis::report_html( $x, '1' ), '<script>' ) );

	echo "\n" . $GLOBALS['pass'] . ' passed, ' . $GLOBALS['fail'] . " failed\n";
	exit( $GLOBALS['fail'] ? 1 : 0 );
}
