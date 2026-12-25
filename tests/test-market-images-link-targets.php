<?php
/**
 * Market Images 1.13.0: city page headings, state pages split by index status, and post links that go
 * to the city page. Loads only includes/link-targets.php, with its own stubs.
 */

define( 'ABSPATH', '/tmp/' );
define( 'DOS_MI_NOINDEX_META', '_revnm_noindex' );

$GLOBALS['off']     = array();
$GLOBALS['flagged'] = array();
$GLOBALS['control'] = true;

function add_filter() {}
function add_action() {}
function get_option( $k, $d ) { return $GLOBALS['mode'] ?? $d; }
function apply_filters( $hook, $value, $part = '' ) { return ( 'dos_mi_link_targets' === $hook && in_array( $part, $GLOBALS['off'], true ) ) ? false : $value; }
function wp_strip_all_tags( $s ) { return strip_tags( $s ); }
function esc_html( $s ) { return htmlspecialchars( $s, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $s ) { return $s; }
function wp_parse_url( $u, $c ) { return parse_url( $u, $c ); }
function dos_mi_index_control_enabled() { return $GLOBALS['control']; }

class Fake_DB {
	public $posts    = 'posts';
	public $postmeta = 'postmeta';
	public function prepare( $sql, $args ) { return array( $sql, $args ); }
	public function get_col( $q ) { return array_values( array_intersect( array_slice( $q[1], 1 ), $GLOBALS['flagged'] ) ); }
}
$GLOBALS['wpdb'] = new Fake_DB();

require dirname( __DIR__ ) . '/plugins/dos-market-images/includes/link-targets.php';

$pass = 0; $fail = 0;
function check( $label, $cond, $detail = '' ) {
	global $pass, $fail;
	if ( $cond ) { $pass++; echo "  PASS  $label\n"; } else { $fail++; echo "  FAIL  $label  $detail\n"; }
}

/* Trial mode. */
check( 'starts on the trial pages only', dos_mi_link_targets_on( 'kennewick-wa' ) && ! dos_mi_link_targets_on( 'pasco-wa' ) );
$GLOBALS['mode'] = 'all';
check( 'all means every page', dos_mi_link_targets_on( 'pasco-wa' ) );
$GLOBALS['mode'] = 'off';
check( 'off means none', ! dos_mi_link_targets_on( 'kennewick-wa' ) );
$GLOBALS['mode'] = 'nonsense';
check( 'an unknown mode falls back to trial', ! dos_mi_link_targets_on( 'pasco-wa' ) && dos_mi_link_targets_on( 'washington' ) );

/* City headings. */
$city = '<div class="revnm-city revnm-city--v2"><nav class="revnm-crumbs"><a href="/">Home</a></nav><p>body</p></div>';
$out  = dos_mi_city_heading( $city, 'Kennewick WA Home Values: What&#8217;s My Home Worth (Dec 2026)' );
check( 'a city page gets one h1 with the city and state', 1 === substr_count( $out, '<h1' ) && false !== strpos( $out, 'Kennewick, WA home values: what’s my home worth?' ), $out );
check( '  right after the breadcrumb', false !== strpos( $out, '</nav><h1' ) );
check( '  and never twice', dos_mi_city_heading( $out, 'Kennewick WA Home Values: x' ) === $out );
check( 'a for-sale state says homes for sale', false !== strpos( dos_mi_city_heading( $city, 'Fort Worth TX Homes For Sale: What’s My Home Worth (Dec 2026)' ), 'Fort Worth, TX homes for sale:' ) );
check( 'an unexpected title adds nothing', dos_mi_city_heading( $city, 'Kennewick' ) === $city );
check( 'the old template is left alone', '<p>old</p>' === dos_mi_city_heading( '<p>old</p>', 'Kennewick WA Home Values: x' ) );
$GLOBALS['off'] = array( 'heading' );
check( 'the heading can be turned off alone', dos_mi_city_heading( $city, 'Kennewick WA Home Values: x' ) === $city );
$GLOBALS['off'] = array();

/* State pages. */
$a     = function ( $slug, $name ) { return '<td><a href="https://example.com/' . $slug . '/">' . $name . '</a></td>'; };
$state = '<div class="rev-st" data-noun="cities"><h3>All Cities in Washington (5)</h3> <table><tbody><tr class="rev-band"><td colspan="3">A</td></tr><tr>'
	. $a( 'addy-wa', 'Addy' ) . $a( 'auburn-wa', 'Auburn' ) . $a( 'anacortes-wa', 'Anacortes' ) . '</tr><tr>' . $a( 'bow-wa', 'Bow' ) . $a( 'bellevue-wa', 'Bellevue' ) . '<td></td></tr></tbody></table><p class="rev-empty">none</p></div>';
$GLOBALS['flagged'] = array( 'addy-wa', 'bow-wa' );
$out   = dos_mi_state_split( $state );
$parts = explode( '<details', $out );
check( 'a state page splits into two lists', 2 === count( $parts ) );
check( '  indexable cities first, counted, A to Z', false !== strpos( $parts[0], 'Washington home values by city (3)' ) && strpos( $parts[0], 'Anacortes' ) < strpos( $parts[0], 'Auburn' ) && false !== strpos( $parts[0], 'Bellevue' ) );
check( '  hidden cities below', false === strpos( $parts[0], 'addy-wa' ) && false !== strpos( $parts[1], 'addy-wa' ) && false !== strpos( $parts[1], '(2)' ) );
check( '  every link kept', substr_count( $state, '<a ' ) === substr_count( $out, '<a ' ) );
check( '  the rest of the page kept', false !== strpos( $out, '<p class="rev-empty">none</p></div>' ) );
$GLOBALS['flagged'] = array( 'bow-wa' );
check( 'a cleared flag moves the city up', false !== strpos( explode( '<details', dos_mi_state_split( $state ) )[0], 'addy-wa' ) );
$GLOBALS['flagged'] = array();
check( 'nothing hidden, nothing changed', dos_mi_state_split( $state ) === $state );
$GLOBALS['flagged'] = array( 'bow-wa' );
$odd = str_replace( '<a href="https://example.com/addy-wa/">Addy</a>', '<a href="https://example.com/addy-wa/"><b>Addy</b></a>', $state );
check( 'a link it cannot read leaves the page alone', dos_mi_state_split( $odd ) === $odd );
$GLOBALS['control'] = false;
check( 'no split while index control is off', dos_mi_state_split( $state ) === $state );
$GLOBALS['control'] = true;
$by = '<div class="rev-st" data-noun="states"><h3>All Cities in X (1)</h3><table></table></div>';
check( 'the by-state page is left alone', dos_mi_state_split( $by ) === $by );

/* Post links. */
$h   = 'https://example.com';
$url = $h . '/seattle-wa/';
$go  = function ( $c ) use ( $h, $url ) { return dos_mi_post_links( $c, 'Seattle', $url, $h ); };
$l   = function ( $t ) use ( $h ) { return '<a style="x" href="' . $h . '/">' . $t . '</a>'; };
$out = $go( 'your ' . $l( 'home value' ) . ', ' . $l( 'real estate values near me' ) . ' or ' . $l( 'what’s my home worth' ) . '; ' . $l( 'real estate values near me' ) . '.' );
check( 'one link to the city page, the rest plain text', 'your home value, <a href="' . $url . '">Seattle home values</a> or what’s my home worth; Seattle home values.' === $out, $out );
check( '"near me in <place>" does not name the city twice', '<a href="' . $url . '">home values</a> in the greater Seattle area' === $go( $l( 'real estate values near me' ) . ' in the greater Seattle area' ) );
check( 'without that phrase the first other link moves', '<a href="' . $url . '">home prices</a> and property value' === $go( $l( 'home prices' ) . ' and ' . $l( 'property value' ) ) );
check( 'a post that already links the city gets no second link', '<a href="' . $url . '">Seattle</a> Seattle home values' === $go( '<a href="' . $url . '">Seattle</a> ' . $l( 'real estate values near me' ) ) );
check( 'the old city address is updated', '<a href="' . $url . '">Seattle</a>' === $go( '<a href="' . $h . '/seattle-wa-whats-my-home-worth/">Seattle</a>' ) );
check( 'other links and image links stay', $go( '<a href="' . $h . '/blog/">Blog</a><a href="' . $h . '/"><img src="x"></a>' ) === '<a href="' . $h . '/blog/">Blog</a><a href="' . $h . '/"><img src="x"></a>' );
check( 'the city comes from the post slug', 'seattle-wa' === dos_mi_post_city( 'how-seattles-parking-laws' )[1] && 'everett-wa' === dos_mi_post_city( 'light-rail-plans-in-everett' )[1] && null === dos_mi_post_city( 'boise-area-homes' ) );

echo "\n$pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
