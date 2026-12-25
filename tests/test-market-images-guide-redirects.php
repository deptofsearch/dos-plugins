<?php
/**
 * Market Images 1.12.0: older posts 301 to the guide that replaces them, only while the guide is published.
 * Loads only includes/guide-redirects.php, with its own stubs.
 */

define( 'ABSPATH', '/tmp/' );
define( 'OBJECT', 'OBJECT' );

$GLOBALS['posts'] = array();
$GLOBALS['view']  = array( 'post' => null, 'preview' => false, 'off' => false );

class RedirectHalt extends Exception {
	public $url;
	public $status;
	public function __construct( $url, $status ) { $this->url = $url; $this->status = $status; parent::__construct( 'redirect' ); }
}
function add_filter( $t, $cb, $p = 10, $n = 1 ) {}
function add_action( $t, $cb, $p = 10, $n = 1 ) {}
function apply_filters( $t, $v ) { return ( 'dos_mi_guide_redirects' === $t && $GLOBALS['view']['off'] ) ? false : $v; }
function get_page_by_path( $slug, $out = OBJECT, $type = 'page' ) { return 'post' === $type ? ( $GLOBALS['posts'][ $slug ] ?? null ) : null; }
function get_permalink( $p ) { return 'https://example.com/' . $p->post_name . '/'; }
function is_singular( $type = '' ) { return (bool) $GLOBALS['view']['post']; }
function is_preview() { return $GLOBALS['view']['preview']; }
function get_queried_object() { return $GLOBALS['view']['post']; }
function wp_safe_redirect( $url, $status = 302 ) { throw new RedirectHalt( $url, $status ); }

require dirname( __DIR__ ) . '/plugins/dos-market-images/includes/guide-redirects.php';

$fails = 0;
function gr_check( $label, $cond ) {
	global $fails;
	if ( ! $cond ) {
		$fails++;
		echo "FAIL: $label\n";
	}
}
function gr_add( $slug, $id, $status = 'publish' ) {
	return $GLOBALS['posts'][ $slug ] = (object) array( 'ID' => $id, 'post_name' => $slug, 'post_status' => $status, 'post_password' => '' );
}
function gr_visit( $post ) {
	$GLOBALS['view']['post'] = $post;
	try {
		dos_mi_guide_redirect();
	} catch ( RedirectHalt $e ) {
		return array( $e->url, $e->status );
	}
	return null;
}

$old   = gr_add( 'how-property-tax-law-changes-may-impact-home-values-in-seattle', 1984 );
$other = gr_add( 'how-pools-affect-home-values-in-seattle', 5 );
$guide = gr_add( 'seattle-property-tax', 900, 'future' );

gr_check( 'no redirect while the guide is only scheduled', null === gr_visit( $old ) );
gr_check( 'old post stays in the sitemap until then', array() === dos_mi_guide_sitemap_args( array(), 'post' ) );
$guide->post_status = 'publish';
gr_check( 'old post 301s once the guide is live', array( 'https://example.com/seattle-property-tax/', 301 ) === gr_visit( $old ) );
gr_check( 'the guide itself does not redirect', null === gr_visit( $guide ) );
gr_check( 'other posts stay put', null === gr_visit( $other ) );
$args = dos_mi_guide_sitemap_args( array( 'post__not_in' => array( 1 ) ), 'post' );
gr_check( 'redirecting post leaves the sitemap', array( 1, 1984 ) === $args['post__not_in'] );
gr_check( 'page sitemap untouched', array() === dos_mi_guide_sitemap_args( array(), 'page' ) );
$GLOBALS['view']['preview'] = true;
gr_check( 'previews stay put', null === gr_visit( $old ) );
$GLOBALS['view']['preview'] = false;
$GLOBALS['view']['off']     = true;
gr_check( 'filter turns it off', null === gr_visit( $old ) );
$GLOBALS['view']['off'] = false;
$guide->post_password   = 'x';
gr_check( 'no redirect to a password-protected guide', null === gr_visit( $old ) );

// The map: no slug twice, and no guide listed as an old post (a loop).
$all = array_merge( ...array_values( dos_mi_guide_map() ) );
gr_check( '22 old posts, each listed once', 22 === count( $all ) && 22 === count( array_unique( $all ) ) );
gr_check( 'no guide redirects to a guide', array() === array_intersect( $all, array_keys( dos_mi_guide_map() ) ) );

echo $fails ? "$fails failed\n" : "guide redirects: all passed\n";
exit( $fails ? 1 : 0 );
