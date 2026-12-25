<?php
/**
 * DoS REVNM Members: the market speed label on public city pages. Pins that every place the old label
 * appears changes together, that the words match the page's own bars, that the label is the
 * dashboard's, and that a page it can't read is left alone.
 */

define( 'ABSPATH', __DIR__ );
define( 'DAY_IN_SECONDS', 86400 );
define( 'HOUR_IN_SECONDS', 3600 );
$GLOBALS['off'] = false;
function apply_filters( $h, $v ) { return $GLOBALS['off'] ? false : $v; }
function add_filter() {}
function esc_html( $s ) { return htmlspecialchars( $s, ENT_QUOTES ); }
function wp_strip_all_tags( $s ) { return strip_tags( $s ); }
function get_the_ID() { return 9; }
function get_permalink() { return 'https://example.com/seattle-wa/'; }
function get_post( $id ) { return (object) $GLOBALS['post']; }
function get_post_meta() { return ''; }
$GLOBALS['post'] = array( 'ID' => 9, 'post_type' => 'page', 'post_parent' => 0, 'post_status' => 'publish', 'post_title' => 'Seattle WA Home Values', 'post_name' => 'seattle-wa' );
foreach ( array( 'market', 'city-data', 'city-speed' ) as $f ) {
	require dirname( __DIR__ ) . "/plugins/dos-revnm-members/includes/class-$f.php";
}
use REVNM_Members\City_Speed;
use REVNM_Members\Market;

$pass = 0; $fail = 0;
function check( $label, $cond, $detail = '' ) {
	global $pass, $fail;
	if ( $cond ) { $pass++; echo "  PASS  $label\n"; }
	else { $fail++; echo "  FAIL  $label  $detail\n"; }
}
function page( $a, $b, $c, $finding = true ) {
	$bars = '';
	foreach ( array( $a, $b, $c ) as $n ) { $bars .= "<div class=\"revnm-bars__col\" role=\"listitem\">\n<div class=\"revnm-bars__value\">$n</div>\n</div>\n"; }
	return "<ul class=\"revnm-findings\">\n<li class=\"revnm-finding revnm-finding--zip\">ZIP code 98112.</li>\n" . ( $finding ? "<li class=\"revnm-finding revnm-finding--speed\">Sales are slowing: $c closed.</li>\n" : '' ) . "</ul>\n"
		. "<div class=\"revnm-speed revnm-speed--cooling\">\n<div class=\"revnm-speed__summary\"><span class=\"revnm-speed__from\">$a</span> <span aria-hidden=\"true\">→</span> <span class=\"revnm-speed__to\">$c</span> <span class=\"revnm-speed__word\">Cooling, −25%</span></div>\n<div class=\"revnm-bars\" role=\"list\">\n$bars</div>\n<p class=\"revnm-note\">Closed sales in each 30-day window, oldest on the left.</p>\n</div>\n"
		. "<details><summary>Are Seattle home sales rising or falling?</summary>\n<p>Cooling. There were $c sales in the last 30 days, against $b in the 30 days before.</p></details>"
		. '<script type="application/ld+json">{"text":"Cooling. There were ' . $c . ' sales in the last 30 days, against ' . $b . '."}</script>';
}
$wa = static function ( $ratio ) { return array( 'name' => 'Washington', 'ratio' => $ratio ); };

$out = City_Speed::rewrite( page( '691', '609', '516' ), 'Seattle', $wa( 0.92 ) );
check( 'the card compares the two latest months', false !== strpos( $out, 'revnm-speed__from">609<' ) && false !== strpos( $out, 'revnm-speed__to">516<' ) );
check( 'the label is the dashboard\'s', false !== strpos( $out, '↓ ' . Market::heat( 609, 516, $wa( 0.92 ) )['heat']['name'] . '</span>' ) && false !== strpos( $out, 'revnm-speed--cold' ) );
check( 'the card says why', false !== strpos( $out, '<p class="revnm-speed__why">Sales are down 15% from the 30 days before. Across the rest of Washington, they fell 8%.' ) );
check( 'the finding says the same', false !== strpos( $out, 'The Seattle market is cooling. Sales are down 15%' ) && false === strpos( $out, 'slowing' ) );
check( 'the FAQ and its schema say the same', 2 === substr_count( $out, 'Cooling, compared with the rest of Washington. There were 516 sales' ) );
check( 'nothing of the old label is left', false === strpos( $out, '−25%' ) && false === strpos( $out, 'Cooling. There' ) );
check( 'the bars and their note stay', 3 === substr_count( $out, 'revnm-bars__value' ) && false !== strpos( $out, 'oldest on the left' ) );
check( 'the schema is still valid', null !== json_decode( preg_replace( '#.*<script[^>]*>|</script>.*#s', '', $out ) ) );

$out = City_Speed::rewrite( page( '1,800', '1,400', '1,200' ), 'Seattle', $wa( 0.85 ) );
check( 'falling like the state is steady', false !== strpos( $out, 'revnm-speed--steady' ) && false !== strpos( $out, 'revnm-speed__word">Steady<' ) && false !== strpos( $out, '>1,400<' ) );
$out = City_Speed::rewrite( page( '500', '500', '600' ), 'St. John’s', $wa( 0.85 ) );
check( 'holding up while the state falls is heating up', false !== strpos( $out, 'revnm-speed--hot' ) && false !== strpos( $out, '↑ Heating up fast' ) );

foreach ( array( 'too few sales' => array( page( '12', '11', '9' ), $wa( 0.9 ) ), 'no state numbers' => array( page( '691', '609', '516' ), null ) ) as $why => $case ) {
	$out = City_Speed::rewrite( $case[0], 'Seattle', $case[1] );
	check( "$why: no label anywhere, and the card says why", false === strpos( $out, 'revnm-speed__word' ) && false === stripos( $out, 'cooling, ' ) && false === strpos( $out, 'Cooling.' ) && false === strpos( $out, 'finding--speed' ) && 1 === substr_count( $out, 'heating up or cooling' ) && false !== strpos( $out, '<p>There were ' ) );
}

$odd = str_replace( 'revnm-bars__value', 'x', page( '1', '2', '3' ) );
check( 'a page it can\'t read is left alone', $odd === City_Speed::rewrite( $odd, 'Seattle', $wa( 1 ) ) );
check( 'a page without the card is left alone', '<p>Cooling.</p>' === City_Speed::content( '<p>Cooling.</p>' ) );
check( 'a city page with no stored numbers gets no label', false === strpos( City_Speed::content( page( '691', '609', '516' ) ), 'revnm-speed__word' ) );
$GLOBALS['off'] = true;
check( 'revnm_city_speed off: left as saved', page( '691', '609', '516' ) === City_Speed::content( page( '691', '609', '516' ) ) );

echo "\n$pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );
