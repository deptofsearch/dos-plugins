<?php
/**
 * Market Images 1.10.0: state roundup posts 301 to their hubs, and the hubs show the roundup.
 * Loads only includes/state-roundups.php, with its own stubs.
 */

define( 'ABSPATH', '/tmp/' );
define( 'OBJECT', 'OBJECT' );

$GLOBALS['objects'] = array(); // "type/slug" => object
$GLOBALS['filters'] = array();
$GLOBALS['view']    = array( 'post' => null, 'preview' => false, 'off' => false, 'page' => false, 'loop' => true, 'id' => 0 );

class RedirectHalt extends Exception {
	public $url;
	public $status;
	public function __construct( $url, $status ) { $this->url = $url; $this->status = $status; parent::__construct( 'redirect' ); }
}
function add_filter( $t, $cb, $p = 10, $n = 1 ) { $GLOBALS['filters'][ $t ][ $p ] = $cb; }
function add_action( $t, $cb, $p = 10, $n = 1 ) { $GLOBALS['filters'][ $t ][ $p ] = $cb; }
function apply_filters( $t, $v ) { return ( 'dos_mi_state_roundups' === $t && $GLOBALS['view']['off'] ) ? false : $v; }
function get_page_by_path( $slug, $out = OBJECT, $type = 'page' ) { return $GLOBALS['objects'][ $type . '/' . $slug ] ?? null; }
function get_permalink( $p ) { return 'https://example.com/' . $p->post_name . '/'; }
function is_singular( $type = '' ) { return (bool) $GLOBALS['view']['post']; }
function is_preview() { return $GLOBALS['view']['preview']; }
function get_queried_object() { return $GLOBALS['view']['post']; }
function wp_safe_redirect( $url, $status = 302 ) { throw new RedirectHalt( $url, $status ); }
function do_blocks( $c ) { return $c; }
function is_page() { return $GLOBALS['view']['page']; }
function in_the_loop() { return $GLOBALS['view']['loop']; }
function get_the_ID() { return $GLOBALS['view']['id']; }
function get_queried_object_id() { return 32; }
function get_post_field( $f, $id ) { return 32 === $id ? 'washington' : 'other'; }

require dirname( __DIR__ ) . '/plugins/dos-market-images/includes/state-roundups.php';

$fails = 0;
function sr_check( $label, $cond ) {
	global $fails;
	if ( ! $cond ) {
		$fails++;
		echo "FAIL: $label\n";
	}
}
function sr_add( $type, $slug, $id, $status = 'publish', $content = '' ) {
	$o = (object) array( 'ID' => $id, 'post_name' => $slug, 'post_status' => $status, 'post_password' => '', 'post_content' => $content );
	$GLOBALS['objects'][ $type . '/' . $slug ] = $o;
	return $o;
}
function sr_visit( $post ) {
	$GLOBALS['view']['post'] = $post;
	try {
		dos_mi_state_roundup_redirect();
	} catch ( RedirectHalt $e ) {
		return array( $e->url, $e->status );
	}
	return null;
}

$hub   = sr_add( 'page', 'washington', 32 );
$post  = sr_add( 'post', 'washington-home-values-by-city', 87715, 'publish', '<h2>Washington at a Glance</h2>' );
$other = sr_add( 'post', 'seattle-metro-home-values', 5 );

// Redirect.
sr_check( 'roundup 301s to its hub', array( 'https://example.com/washington/', 301 ) === sr_visit( $post ) );
sr_check( 'other posts stay put', null === sr_visit( $other ) );
$GLOBALS['view']['preview'] = true;
sr_check( 'previews stay put', null === sr_visit( $post ) );
$GLOBALS['view']['preview'] = false;
$GLOBALS['view']['off']     = true;
sr_check( 'filter turns the redirect off', null === sr_visit( $post ) );
sr_check( 'filter turns the hub half off', 'LIST' === dos_mi_state_roundup_append( 'LIST', 'washington' ) );
$GLOBALS['view']['off'] = false;
$hub->post_status       = 'draft';
sr_check( 'no redirect to an unpublished hub', null === sr_visit( $post ) );
sr_check( 'post stays in the sitemap while its hub is unpublished', array() === dos_mi_state_roundup_sitemap_args( array(), 'post' ) );
$hub->post_status = 'publish';
sr_check( 'no redirect when the hub is missing', null === sr_visit( sr_add( 'post', 'oregon-home-values-by-city', 87716 ) ) );

// Hub content, through the real filter.
$filter                  = $GLOBALS['filters']['the_content'][22];
$GLOBALS['view']['page'] = true;
$GLOBALS['view']['id']   = 32;
$out                     = $filter( 'LIST' );
sr_check( 'hub keeps its list, then the roundup', strpos( $out, 'LIST' ) !== false && strpos( $out, 'LIST' ) < strpos( $out, 'Washington at a Glance' ) );
sr_check( 'hub links down to the report', false !== strpos( $out, 'href="#market-report"' ) );
sr_check( 'running twice adds it once', $out === $filter( $out ) );
$GLOBALS['view']['id'] = 99;
sr_check( 'nested loops are left alone', 'LIST' === $filter( 'LIST' ) );
$GLOBALS['view']['id']   = 32;
$GLOBALS['view']['loop'] = false;
sr_check( 'outside the loop is left alone', 'LIST' === $filter( 'LIST' ) );
sr_check( 'other pages are left alone', 'LIST' === dos_mi_state_roundup_append( 'LIST', 'idaho' ) );
$post->post_status = 'draft';
sr_check( 'a drafted roundup is not shown', 'LIST' === dos_mi_state_roundup_append( 'LIST', 'washington' ) );
$post->post_status   = 'publish';
$post->post_password = 'x';
sr_check( 'a password-protected roundup is not shown', 'LIST' === dos_mi_state_roundup_append( 'LIST', 'washington' ) );
$post->post_password = '';

// Sitemap.
$args = dos_mi_state_roundup_sitemap_args( array( 'post__not_in' => array( 1 ) ), 'post' );
sr_check( 'redirecting post leaves the sitemap', array( 1, 87715 ) === $args['post__not_in'] );
sr_check( 'page sitemap untouched', array() === dos_mi_state_roundup_sitemap_args( array(), 'page' ) );

echo $fails ? "$fails failed\n" : "state roundups: all passed\n";
exit( $fails ? 1 : 0 );
