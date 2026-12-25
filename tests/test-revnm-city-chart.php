<?php
/**
 * DoS - REVNM Styles: the redrawn city page price chart (includes/city-chart.php). Pins that it is
 * drawn from the page's own table, that the table stays, that the axis is round and never tight,
 * that missing and token-price months are handled and named, and that anything it can't read is
 * left exactly as saved.
 */

define( 'ABSPATH', '/tmp/' );
$GLOBALS['off'] = array();
function apply_filters( $hook, $value ) { return in_array( $hook, $GLOBALS['off'], true ) ? false : $value; }
function dos_revnm_styles_enabled() { return (bool) apply_filters( 'dos_revnm_styles', true ); }
require dirname( __DIR__ ) . '/plugins/dos-revnm-styles/includes/city-chart.php';

$pass = 0; $fail = 0;
function check( $label, $cond, $detail = '' ) {
	global $pass, $fail;
	if ( $cond ) { $pass++; echo "  PASS  $label\n"; }
	else { $fail++; echo "  FAIL  $label  $detail\n"; }
}
/** A saved chart as WordPress hands it over: wpautop adds line breaks and a stray </p>. */
function page( $rows, $count = 'Sales' ) {
	$h = '<p>Before</p><figure class="revnm-chart"><svg viewBox="0 0 640 220"><text>old</text></svg></p>' . "\n<details class=\"revnm-chart__data\">\n<summary>Show the numbers</summary>\n<table>\n<tr>\n<th>Month</th>\n<th>$count</th>\n<th>Median</th>\n<th>Per sq ft</th>\n</tr>\n";
	foreach ( $rows as $r ) { $h .= "<tr>\n<td>$r[0]</td>\n<td>$r[1]</td>\n<td>$r[2]</td>\n<td>\$500</td>\n</tr>\n"; }
	return $h . "</table>\n</details>\n</figure>\n<p>After</p>";
}

$seattle = page( array( array( 'July 2026', '803', '$860,000' ), array( 'August 2026', '745', '$820,000' ), array( 'October 2026', '761', '$875,000' ), array( 'November 2026', '547', '$770,000' ) ) );
$out     = dos_revnm_city_chart_content( $seattle );
check( 'the saved SVG is gone', false === strpos( $out, '>old<' ) && false === strpos( $out, '</svg></p>' ) );
check( 'the table and the rest of the page stay', false !== strpos( $out, 'Show the numbers' ) && false !== strpos( $out, '<p>Before</p>' ) && false !== strpos( $out, '<p>After</p>' ) );
check( 'the latest month is in words', false !== strpos( $out, '$770,000</span>' ) && false !== strpos( $out, 'in November 2026, 12% lower than October' ) );
check( 'the missing month is dashed and named', false !== strpos( $out, 'revnm-trend__line--gap' ) && false !== strpos( $out, 'no figures for September 2026.' ) );
check( 'the missing month keeps its place on the axis', false !== strpos( $out, '>Sep<' ) );
check( 'the last point is a dip, so its label goes below', false !== strpos( $out, 'revnm-trend__point--dip revnm-trend__point--now' ) );
check( 'running it twice changes nothing', $out === dos_revnm_city_chart_content( $out ) );

foreach ( array( array( 770000, 875000 ), array( 350000, 351000 ), array( 72000, 212000 ), array( 38000, 41000 ), array( 2400000, 3100000 ), array( 990000, 1200000 ) ) as $p ) {
	list( $lo, $hi, $step ) = dos_revnm_city_chart_axis( $p );
	$n = ( $hi - $lo ) / $step;
	check( "axis for $p[0] to $p[1] is round, roomy and holds both", $lo >= 0 && $lo < $p[0] && $hi > $p[1] && 0.0 === fmod( $step, 1000 ) && $n >= 3 && $n <= 7 && $hi - $lo >= 0.3 * ( $p[0] + $p[1] ) / 2, "$lo $hi $step" );
}
check( 'money labels', array( '$0', '$850K', '$1M', '$1.25M' ) === array_map( 'dos_revnm_city_chart_money', array( 0, 850000, 999900, 1250000 ) ) );

$token = dos_revnm_city_chart_content( page( array( array( 'August 2026', '31', '$239,900' ), array( 'September 2026', '81', '$8,000' ), array( 'October 2026', '26', '$150,159' ), array( 'November 2026', '25', '$100,000' ) ) ) );
check( 'a token-price month is left off, and the note says so', false !== strpos( $token, 'September 2026 is left off' ) && false === strpos( $token, 'no figures for' ) && false === strpos( $token, '>$8K<' ) );

$year = dos_revnm_city_chart_content( page( array( array( 'October 2026', '1,000', '$640,000' ), array( 'November 2026', '1,000', '$646,900' ), array( 'December 2026', '1,000', '$645,000' ), array( 'January 2027', '900', '$646,000' ) ), 'Listings' ) );
check( 'an asking-price page says so', false !== strpos( $year, 'Median asking price by month' ) && false !== strpos( $year, '900 listings' ) );
check( 'a move under half a percent is "about the same"', false !== strpos( $year, 'in January 2027, about the same as December' ) );
check( 'January carries the new year', false !== strpos( $year, 'Jan<span class="revnm-trend__year">2027' ) );

$rows = array();
for ( $i = 0; $i < 13; $i++ ) { $rows[] = array( 24318 + $i, 50, 300000 + 1000 * ( $i * 7 % 13 ) ); }
check( 'a long chart labels only the high, the low and the latest', 3 === substr_count( dos_revnm_city_chart_html( $rows ), 'revnm-trend__value' ) );

$few = page( array( array( 'October 2026', '3', '$1,000' ), array( 'November 2026', '5', '$2,000' ) ) );
check( 'too few months: left as saved', $few === dos_revnm_city_chart_content( $few ) );
check( 'no chart: untouched', '<p>x</p>' === dos_revnm_city_chart_content( '<p>x</p>' ) );
$GLOBALS['off'] = array( 'dos_revnm_city_chart' );
check( 'dos_revnm_city_chart off: left as saved', $seattle === dos_revnm_city_chart_content( $seattle ) );

$css = file_get_contents( dirname( __DIR__ ) . '/plugins/dos-revnm-styles/assets/revnm-styles.css' );
preg_match_all( '/revnm-trend[a-z_-]*/', $out . $token, $m );
$bare = array_filter( array_unique( $m[0] ), function ( $c ) use ( $css ) { return ! preg_match( '/\.' . $c . '(?![a-z0-9_-])/', $css ); } );
check( 'every class it writes has a rule', ! $bare, implode( ' ', $bare ) );

echo "\n$pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );
