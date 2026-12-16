<?php
/**
 * Market Images 1.9.0: the hero image in front of a v2 city page's panel. City image first, then
 * the state's from the breadcrumb, none when there's a featured image, and never twice.
 * Loads only includes/city-hero.php, with its own stubs.
 */

define( 'ABSPATH', '/tmp/' );
$GLOBALS['filters'] = array();
$GLOBALS['thumbs']  = array();
$GLOBALS['data']    = array(
	'cities' => array( array( 'key' => 'seattle-wa', 'label' => 'Seattle, WA', 'page_id' => 50, 'attachment_id' => 7 ) ),
	'states' => array(
		array( 'key' => 'washington', 'slug' => 'washington', 'label' => 'Washington', 'attachment_id' => 9 ),
		array( 'key' => 'oregon', 'slug' => 'oregon', 'label' => 'Oregon', 'attachment_id' => 11, 'hidden' => 1 ),
	),
);
function add_filter( $hook, $cb, $prio = 10 ) {}
function apply_filters( $hook, $value ) { return isset( $GLOBALS['filters'][ $hook ] ) ? $GLOBALS['filters'][ $hook ]( $value ) : $value; }
function has_post_thumbnail( $id ) { return ! empty( $GLOBALS['thumbs'][ $id ] ); }
function dos_mi_data() { return $GLOBALS['data']; }
function dos_mi_img( $id, $alt, $sizes ) { return $id ? '<img src="/img-' . $id . '.webp" alt="' . $alt . '" loading="lazy">' : ''; }

require dirname( __DIR__ ) . '/plugins/dos-market-images/includes/city-hero.php';

$pass = 0; $fail = 0;
function check( $label, $cond, $detail = '' ) {
	global $pass, $fail;
	if ( $cond ) { $pass++; echo "  PASS  $label\n"; } else { $fail++; echo "  FAIL  $label  $detail\n"; }
}

$page = function ( $state ) {
	return '<div class="revnm-city revnm-city--v2"><nav class="revnm-crumbs" aria-label="Breadcrumb"><a href="/">Home</a> <span aria-hidden="true">›</span> <a href="/' . $state . '/">State</a> <span aria-hidden="true">›</span> <span>City</span></nav><p>body</p></div>';
};

$out = dos_mi_city_hero( $page( 'washington' ), 104 );
check( 'a city with no image of its own gets its state image', false !== strpos( $out, 'img-9.webp' ) );
check( '  in front of the v2 panel', 0 === strpos( $out, '<figure class="revnm-hero"><img' ) && false !== strpos( $out, '</figure><div class="revnm-city revnm-city--v2"' ) );
check( '  loaded eagerly, above the fold', false !== strpos( $out, 'loading="eager" fetchpriority="high"' ) );
check( '  with the place as alt text', false !== strpos( $out, 'alt="Illustration of Washington"' ) );
check( 'never added twice', dos_mi_city_hero( $out, 104 ) === $out );

$out = dos_mi_city_hero( $page( 'washington' ), 50 );
check( 'a city with its own image uses it', false !== strpos( $out, 'img-7.webp' ) && false === strpos( $out, 'img-9.webp' ) );

check( 'a hidden state image is not used', dos_mi_city_hero( $page( 'oregon' ), 104 ) === $page( 'oregon' ) );
check( 'an unknown state adds nothing', dos_mi_city_hero( $page( 'nowhere' ), 104 ) === $page( 'nowhere' ) );
check( 'a page that is not template v2 is left alone', dos_mi_city_hero( '<div class="revnm-city"><p>old</p></div>', 104 ) === '<div class="revnm-city"><p>old</p></div>' );

$GLOBALS['thumbs'][104] = true;
check( 'a page with a featured image gets none (the theme prints it)', dos_mi_city_hero( $page( 'washington' ), 104 ) === $page( 'washington' ) );
$GLOBALS['thumbs'] = array();

$GLOBALS['filters']['dos_mi_city_hero'] = function () { return false; };
check( 'dos_mi_city_hero false turns it off', dos_mi_city_hero( $page( 'washington' ), 104 ) === $page( 'washington' ) );
unset( $GLOBALS['filters']['dos_mi_city_hero'] );

echo "\n$pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
