<?php
/**
 * DoS SAAB Gallery: page routing (which template, who may see a gallery while switched off, permalinks, sitemap),
 * alt text that never says more than Ryan's own words, and the [foogallery] fallback for old posts.
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'DOS_SAAB_GALLERY_FILE', dirname( __DIR__ ) . '/plugins/dos-saab-gallery/dos-saab-gallery.php' );
define( 'DOS_SAAB_GALLERY_URL', '/p/' );
define( 'DOS_SAAB_GALLERY_VERSION', 'test' );

$GLOBALS['req'] = array();
$GLOBALS['meta'] = array();
$GLOBALS['shortcodes'] = array();
function saab_req( array $r ) {
	$GLOBALS['req'] = array_merge(
		array( 'admin' => false, 'single' => false, 'page' => 0, 'on' => true, 'cap' => false, 'lightbox' => false ),
		$r
	);
	$_GET = $r['get'] ?? array();
}
function __( $s ) { return $s; }
function is_admin() { return $GLOBALS['req']['admin']; }
function is_singular( $t = '' ) { return $GLOBALS['req']['single'] && ( '' === $t || 'saab_gallery' === $t || ( is_array( $t ) && in_array( 'saab_gallery', $t, true ) ) ); }
function is_page( $id ) { return $GLOBALS['req']['page'] === $id; }
function current_user_can( $c ) { return $GLOBALS['req']['cap']; }
function get_option( $k, $d = false ) {
	if ( 'saab_gallery' === $k ) {
		return array( 'on' => $GLOBALS['req']['on'], 'page_id' => 48, 'lightbox' => $GLOBALS['req']['lightbox'] );
	}
	if ( 'active_plugins' === $k ) {
		return $GLOBALS['req']['plugins'] ?? array();
	}
	return $d;
}
function home_url( $p = '' ) { return 'https://shotandabeer.com' . $p; }
function add_query_arg( $k, $v, $u ) { return $u . '?' . $k . '=' . $v; }
function get_post_meta( $id, $k, $s = false ) { return $GLOBALS['meta'][ $id ][ $k ] ?? ''; }
function shortcode_exists( $t ) { return isset( $GLOBALS['shortcodes'][ $t ] ); }
function add_shortcode( $t, $cb ) { $GLOBALS['shortcodes'][ $t ] = $cb; }

require dirname( __DIR__ ) . '/plugins/dos-saab-gallery/includes/class-gallery.php';
require dirname( __DIR__ ) . '/plugins/dos-saab-gallery/includes/class-render.php';
require dirname( __DIR__ ) . '/plugins/dos-saab-gallery/includes/class-shortcodes.php';
require dirname( __DIR__ ) . '/plugins/dos-saab-gallery/includes/class-lightbox.php';

use DOS_SAAB_Gallery\Gallery;
use DOS_SAAB_Gallery\Render;
use DOS_SAAB_Gallery\Shortcodes;
use DOS_SAAB_Gallery\Lightbox;

$pass = 0;
$fail = 0;
function check( $label, $cond, $detail = '' ) {
	global $pass, $fail;
	if ( $cond ) { $pass++; echo "  PASS  $label\n"; }
	else { $fail++; echo "  FAIL  $label  $detail\n"; }
}

$theme  = '/themes/magazine/page.php';
$dir    = dirname( DOS_SAAB_GALLERY_FILE ) . '/templates/';
$single = $dir . 'single.php';
$index  = $dir . 'index.php';

echo "Templates\n";
check( 'both templates ship with the plugin', is_readable( $single ) && is_readable( $index ) );

saab_req( array( 'single' => true ) );
check( 'on, a gallery: our gallery template', $single === Render::template( $theme ) );
saab_req( array( 'page' => 48 ) );
check( 'on, the Photo Galleries page: our index', $index === Render::template( $theme ) );
saab_req( array( 'page' => 12 ) );
check( 'on, any other page: the theme\'s', $theme === Render::template( $theme ) );

saab_req( array( 'on' => false, 'page' => 48 ) );
check( 'off, Photo Galleries page: FooGallery\'s album stays', $theme === Render::template( $theme ) );
saab_req( array( 'on' => false, 'page' => 48, 'cap' => true, 'get' => array( 'saab_gallery_preview' => '1' ) ) );
check( 'off, editor preview: our index', $index === Render::template( $theme ) );
saab_req( array( 'on' => false, 'page' => 48, 'cap' => false, 'get' => array( 'saab_gallery_preview' => '1' ) ) );
check( 'off, visitor adding ?saab_gallery_preview: FooGallery\'s', $theme === Render::template( $theme ) );
saab_req( array( 'on' => false, 'single' => true ) );
check( 'off, a gallery, visitor: not ours', $theme === Render::template( $theme ) );
saab_req( array( 'on' => false, 'single' => true, 'cap' => true ) );
check( 'off, a gallery, editor: ours', $single === Render::template( $theme ) );
saab_req( array( 'admin' => true, 'single' => true ) );
check( 'never in wp-admin', $theme === Render::template( $theme ) );

echo "\nAccess and URLs\n";
saab_req( array( 'on' => false ) );
check( 'off: visitors cannot view', ! Gallery::can_view() );
saab_req( array( 'on' => false, 'cap' => true ) );
check( 'off: editors can', Gallery::can_view() );
saab_req( array() );
check( 'on: everyone can', Gallery::can_view() );

$post = (object) array( 'post_type' => 'saab_gallery', 'post_name' => 'bookwalter' );
saab_req( array() );
check( 'on: the FooGallery album address', 'https://shotandabeer.com/photo-galleries/gallery/bookwalter/' === Gallery::permalink( 'x', $post ), Gallery::permalink( 'x', $post ) );
saab_req( array( 'on' => false ) );
check( 'off: the query-string preview address', 'https://shotandabeer.com/?saab_gallery=bookwalter' === Gallery::permalink( 'x', $post ), Gallery::permalink( 'x', $post ) );
check( 'other post types untouched', 'x' === Gallery::permalink( 'x', (object) array( 'post_type' => 'post', 'post_name' => 'a' ) ) );

saab_req( array( 'on' => false ) );
check( 'off: galleries kept out of the sitemap', ! isset( Gallery::sitemap_post_types( array( 'post' => 1, 'saab_gallery' => 1 ) )['saab_gallery'] ) );
saab_req( array() );
check( 'on: galleries in the sitemap', isset( Gallery::sitemap_post_types( array( 'post' => 1, 'saab_gallery' => 1 ) )['saab_gallery'] ) );

echo "\nData helpers\n";
check( 'IDs from JSON', array( 3, 1, 2 ) === Gallery::parse_ids( '[3,1,2]' ) );
check( 'IDs from a typed list, duplicates and junk dropped', array( 12, 34, 56 ) === Gallery::parse_ids( '12, 34 56,,12, x' ) );
check( 'IDs from an array of strings', array( 8, 9 ) === Gallery::parse_ids( array( '8', '9', '0', -2 ) ) );
check( 'IDs from nothing', array() === Gallery::parse_ids( '' ) );
check( 'display name drops the album\'s place suffix', 'Seastar' === Gallery::display_name( 'Seastar - Bellevue' ) );
check( 'display name keeps hyphenated names', 'Chick-fil-A' === Gallery::display_name( 'Chick-fil-A' ) );
check( 'Kennewick is home', Gallery::is_home_city( 'Kennewick' ) );
check( 'West Richland is home', Gallery::is_home_city( 'west richland' ) );
check( 'no city counts as home (not "out of town")', Gallery::is_home_city( '' ) );
check( 'Seattle is out of town', ! Gallery::is_home_city( 'Seattle' ) );

echo "\nAlt text (Ryan's words or nothing about the food)\n";
$GLOBALS['meta'][1]['_wp_attachment_image_alt'] = 'Brisket plate with mac and cheese';
$GLOBALS['meta'][2]['_wp_attachment_image_alt'] = 'Bookwalter-10';
$GLOBALS['meta'][3]['_wp_attachment_image_alt'] = 'IMG_2041';
$GLOBALS['meta'][4]['_wp_attachment_image_alt'] = 'bookwalter';
check( 'his own alt text is kept', 'Brisket plate with mac and cheese' === Render::alt( 1, 'Bookwalter', 'Richland', 1, 9 ) );
check( 'a file-name alt is replaced', 'Bookwalter, Richland: photo 2 of 9' === Render::alt( 2, 'Bookwalter', 'Richland', 2, 9 ), Render::alt( 2, 'Bookwalter', 'Richland', 2, 9 ) );
check( 'a camera file name is replaced', 'Bookwalter, Richland: photo 3 of 9' === Render::alt( 3, 'Bookwalter', 'Richland', 3, 9 ) );
check( 'the bare restaurant name is replaced', 'Bookwalter: photo 4 of 9' === Render::alt( 4, 'Bookwalter', '', 4, 9 ) );
check( 'no alt at all: restaurant, city and position only', 'Bookwalter, Richland: photo 5 of 9' === Render::alt( 5, 'Bookwalter', 'Richland', 5, 9 ) );

echo "\nIndex filters\n";
$f = Render::filters(
	array(
		array( 'city' => 'Kennewick', 'away' => false, 'cuisines' => array( 'Mexican' ) ),
		array( 'city' => 'Richland', 'away' => false, 'cuisines' => array( 'Thai', 'Mexican' ) ),
		array( 'city' => 'Kennewick', 'away' => false, 'cuisines' => array() ),
		array( 'city' => 'Seattle', 'away' => true, 'cuisines' => array( 'Burgers' ) ),
		array( 'city' => '', 'away' => false, 'cuisines' => array() ),
	)
);
check( 'cities by count, out-of-town and blank left out', array( 'Kennewick' => 2, 'Richland' => 1 ) === $f['cities'], json_encode( $f['cities'] ) );
check( 'out-of-town counted', 1 === $f['away'] );
check( 'cuisines unique and sorted', array( 'Burgers', 'Mexican', 'Thai' ) === $f['cuisines'] );

echo "\n[foogallery] fallback\n";
$GLOBALS['shortcodes'] = array();
saab_req( array( 'on' => false ) );
Shortcodes::register();
check( 'off: [foogallery] left to FooGallery', ! isset( $GLOBALS['shortcodes']['foogallery'] ) );
check( '[saab_gallery] always registered', isset( $GLOBALS['shortcodes']['saab_gallery'] ) );
$GLOBALS['shortcodes'] = array( 'foogallery' => 'FooGallery' );
saab_req( array() );
Shortcodes::register();
check( 'on, FooGallery still active: its shortcode is not taken over', 'FooGallery' === $GLOBALS['shortcodes']['foogallery'] );
$GLOBALS['shortcodes'] = array();
Shortcodes::register();
check( 'on, FooGallery gone: we answer [foogallery]', is_array( $GLOBALS['shortcodes']['foogallery'] ?? null ) );
check( 'an embed of nothing prints nothing', '' === Shortcodes::embed( null, 0 ) );
$draft = (object) array( 'ID' => 900, 'post_type' => 'saab_gallery', 'post_status' => 'draft', 'post_name' => 'maple-counter-cafe-09032017' );
check( '[saab_gallery] never shows a draft', '' === Shortcodes::embed( $draft, 12 ) );
$trash = (object) array( 'ID' => 901, 'post_type' => 'saab_gallery', 'post_status' => 'trash', 'post_name' => 'x' );
check( '[foogallery] never shows a trashed gallery', '' === Shortcodes::embed( $trash, 0, true ) );

echo "\nLightbox hand-over\n";
saab_req( array( 'lightbox' => true, 'plugins' => array( 'foobox-image-lightbox/foobox-free.php' ) ) );
check( 'FooBox active: ours waits', ! Lightbox::wanted() );
saab_req( array( 'lightbox' => true, 'plugins' => array( 'akismet/akismet.php' ) ) );
check( 'FooBox gone: ours runs', Lightbox::wanted() );
saab_req( array( 'lightbox' => false ) );
check( 'setting off: ours does not run', ! Lightbox::wanted() );

echo "\n$pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );
