<?php
/**
 * Market Images 1.8.0: the noindex flag (robots tag, sitemap, bulk endpoint) and the 301s for the old
 * /<city>-<st>-whats-my-home-worth/ URLs. Loads only includes/index-control.php, with its own stubs.
 */

define( 'ABSPATH', '/tmp/' );

$GLOBALS['filters'] = array();
$GLOBALS['actions'] = array();
$GLOBALS['routes']  = array();
$GLOBALS['meta']    = array();   // id => [ key => value ]
$GLOBALS['posts']   = array();   // id => object
$GLOBALS['pages']   = array();   // slug => object
$GLOBALS['view']    = array( 'singular' => false, 'id' => 0, 'is_404' => false, 'off' => false );

class WP_Error {
	public $code;
	public function __construct( $code = '', $msg = '', $data = '' ) { $this->code = $code; }
}
class WP_REST_Request {
	public $json;
	public function __construct( $json ) { $this->json = $json; }
	public function get_json_params() { return $this->json; }
}
class RedirectHalt extends Exception {
	public $url;
	public $status;
	public function __construct( $url, $status ) { $this->url = $url; $this->status = $status; parent::__construct( 'redirect' ); }
}

function add_filter( $t, $cb, $p = 10, $n = 1 ) { $GLOBALS['filters'][ $t ][] = $cb; return true; }
function add_action( $t, $cb = null, $p = 10, $n = 1 ) { $GLOBALS['actions'][ $t ][ $p ][] = $cb; return true; }
function apply_filters( $t, $v ) { return ( 'dos_mi_index_control' === $t && $GLOBALS['view']['off'] ) ? false : $v; }
function register_rest_route( $ns, $route, $args ) { $GLOBALS['routes'][ $ns . $route ] = $args; }
function current_user_can() { return true; }
function absint( $n ) { return abs( (int) $n ); }
function is_singular() { return $GLOBALS['view']['singular']; }
function get_queried_object_id() { return $GLOBALS['view']['id']; }
function is_404() { return $GLOBALS['view']['is_404']; }
function get_post( $id ) { return $GLOBALS['posts'][ $id ] ?? null; }
function get_post_meta( $id, $k, $single = false ) { return $GLOBALS['meta'][ $id ][ $k ] ?? ''; }
function update_post_meta( $id, $k, $v ) { $GLOBALS['meta'][ $id ][ $k ] = $v; return true; }
function delete_post_meta( $id, $k ) { unset( $GLOBALS['meta'][ $id ][ $k ] ); return true; }
function get_page_by_path( $slug ) { return $GLOBALS['pages'][ $slug ] ?? null; }
function get_permalink( $p ) { return 'https://example.com/' . $p->post_name . '/'; }
function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
function wp_safe_redirect( $url, $status = 302 ) { throw new RedirectHalt( $url, $status ); }

require dirname( __DIR__ ) . '/plugins/dos-market-images/includes/index-control.php';

$fails = 0;
function ic_check( $label, $cond ) {
	global $fails;
	if ( ! $cond ) {
		$fails++;
		echo "FAIL: $label\n";
	}
}
function ic_post( $id, $type = 'page', $slug = '', $status = 'publish' ) {
	$p = (object) array( 'ID' => $id, 'post_type' => $type, 'post_name' => $slug, 'post_status' => $status );
	$GLOBALS['posts'][ $id ] = $p;
	if ( $slug && 'page' === $type ) {
		$GLOBALS['pages'][ $slug ] = $p;
	}
	return $p;
}
function ic_redirect( $uri, $is_404 = true ) {
	$GLOBALS['view']['is_404'] = $is_404;
	$_SERVER['REQUEST_URI']    = $uri;
	try {
		dos_mi_old_slug_redirect();
	} catch ( RedirectHalt $e ) {
		return array( $e->url, $e->status );
	}
	return null;
}

// ---- hooks ------------------------------------------------------------------------------------
ic_check( 'wp_robots hooked', in_array( 'dos_mi_index_robots', $GLOBALS['filters']['wp_robots'] ?? array(), true ) );
ic_check( 'sitemap args hooked', in_array( 'dos_mi_index_sitemap_args', $GLOBALS['filters']['wp_sitemaps_posts_query_args'] ?? array(), true ) );
ic_check( 'redirect at template_redirect priority 1', in_array( 'dos_mi_old_slug_redirect', $GLOBALS['actions']['template_redirect'][1] ?? array(), true ) );

// ---- robots -----------------------------------------------------------------------------------
$default = array( 'index' => true, 'follow' => true, 'max-image-preview' => 'large' );
ic_post( 10, 'page', 'goldendale-wa' );
update_post_meta( 10, '_revnm_noindex', '1' );
$GLOBALS['view']['singular'] = true;
$GLOBALS['view']['id']       = 10;
$r = dos_mi_index_robots( $default );
ic_check( 'flagged page: noindex', ! empty( $r['noindex'] ) && ! isset( $r['index'] ) );
ic_check( 'flagged page: follow kept', ! empty( $r['follow'] ) );
ic_check( 'flagged page: other directives kept', 'large' === $r['max-image-preview'] );
ic_post( 11, 'page', 'seattle-wa' );
$GLOBALS['view']['id'] = 11;
ic_check( 'unflagged page: untouched', $default === dos_mi_index_robots( $default ) );
$GLOBALS['view']['singular'] = false;
$GLOBALS['view']['id']       = 10;
ic_check( 'not singular: untouched', $default === dos_mi_index_robots( $default ) );
$GLOBALS['view']['singular'] = true;
$GLOBALS['view']['off']      = true;
ic_check( 'kill switch: untouched', $default === dos_mi_index_robots( $default ) );
$GLOBALS['view']['off'] = false;
update_post_meta( 10, '_revnm_noindex', '0' );
ic_check( 'flag "0": untouched', $default === dos_mi_index_robots( $default ) );

// ---- sitemap ----------------------------------------------------------------------------------
$a = dos_mi_index_sitemap_args( array( 'post_type' => 'page' ) );
ic_check( 'sitemap: OR clause added', 'OR' === ( $a['meta_query']['relation'] ?? '' ) && 'NOT EXISTS' === $a['meta_query'][0]['compare'] );
$a = dos_mi_index_sitemap_args( array( 'meta_query' => array( array( 'key' => 'x' ) ) ) );
ic_check( 'sitemap: existing meta_query kept with AND', 'AND' === $a['meta_query']['relation'] && 'x' === $a['meta_query'][0][0]['key'] );
$GLOBALS['view']['off'] = true;
ic_check( 'sitemap: kill switch', array( 'post_type' => 'page' ) === dos_mi_index_sitemap_args( array( 'post_type' => 'page' ) ) );
$GLOBALS['view']['off'] = false;

// ---- bulk endpoint ----------------------------------------------------------------------------
$GLOBALS['meta'] = array();
ic_post( 20, 'post', 'how-x-affects-seattle' );
ic_post( 21, 'attachment', 'img' );
$r = dos_mi_rest_noindex_set( new WP_REST_Request( array( 'ids' => array( 10, 11, 20, 21, 999 ) ) ) );
ic_check( 'dry run by default', true === $r['dry_run'] );
ic_check( 'dry run: reports 3 changes', array( 10, 11, 20 ) === $r['changed'] );
ic_check( 'dry run: skips attachment and unknown', array( 21, 999 ) === $r['skipped'] );
ic_check( 'dry run: writes nothing', array() === $GLOBALS['meta'] );
$r = dos_mi_rest_noindex_set( new WP_REST_Request( array( 'ids' => array( 10, 20 ), 'dry_run' => false ) ) );
ic_check( 'apply: sets the flag', dos_mi_is_noindexed( 10 ) && dos_mi_is_noindexed( 20 ) && ! dos_mi_is_noindexed( 11 ) );
$r = dos_mi_rest_noindex_set( new WP_REST_Request( array( 'ids' => array( 10, 11 ), 'dry_run' => false ) ) );
ic_check( 'apply again: already flagged is unchanged', array( 10 ) === $r['unchanged'] && array( 11 ) === $r['changed'] );
$r = dos_mi_rest_noindex_set( new WP_REST_Request( array( 'ids' => array( 10 ), 'noindex' => false, 'dry_run' => false ) ) );
ic_check( 'clear: removes the flag', ! dos_mi_is_noindexed( 10 ) && array( 10 ) === $r['changed'] );
$r = dos_mi_rest_noindex_set( new WP_REST_Request( array( 'ids' => range( 1, 501 ) ) ) );
ic_check( 'over 500 IDs refused', $r instanceof WP_Error );
$r = dos_mi_rest_noindex_set( new WP_REST_Request( array( 'ids' => array( 11 ), 'dry_run' => 'false' ) ) );
ic_check( 'dry_run must be boolean false to write', true === $r['dry_run'] );
ic_check( 'rest_api_init hooked', ! empty( $GLOBALS['actions']['rest_api_init'][10] ) );

// ---- old slug redirects -----------------------------------------------------------------------
$GLOBALS['pages'] = array();
ic_post( 30, 'page', 'seattle-wa' );
ic_post( 31, 'page', 'washington' );
ic_post( 32, 'page', 'by-state' );
ic_post( 33, 'page', 'medina-wa' );
ic_post( 34, 'page', 'acme-wa', 'draft' );
ic_check( 'live city: 301 to it', array( 'https://example.com/seattle-wa/', 301 ) === ic_redirect( '/seattle-wa-whats-my-home-worth/' ) );
ic_check( 'no trailing slash, query ignored', array( 'https://example.com/seattle-wa/', 301 ) === ic_redirect( '/seattle-wa-whats-my-home-worth?x=1' ) );
ic_check( 'case folded', array( 'https://example.com/seattle-wa/', 301 ) === ic_redirect( '/Seattle-WA-Whats-My-Home-Worth/' ) );
ic_check( 'drafted city: state hub', array( 'https://example.com/washington/', 301 ) === ic_redirect( '/acme-wa-whats-my-home-worth/' ) );
ic_check( 'no state hub: by-state', array( 'https://example.com/by-state/', 301 ) === ic_redirect( '/nowhere-or-whats-my-home-worth/' ) );
ic_check( 'unknown state code: by-state', array( 'https://example.com/by-state/', 301 ) === ic_redirect( '/x-zz-whats-my-home-worth/' ) );
ic_check( 'one-off slug', array( 'https://example.com/medina-wa/', 301 ) === ic_redirect( '/medina-wa-2/' ) );
ic_check( 'not a 404: nothing', null === ic_redirect( '/seattle-wa-whats-my-home-worth/', false ) );
ic_check( 'nested path: nothing (ZIP URLs already redirect)', null === ic_redirect( '/seattle-wa-whats-my-home-worth/in-98103/' ) );
ic_check( 'other 404: nothing', null === ic_redirect( '/kipnuk-ak/' ) );
ic_check( 'root: nothing', null === ic_redirect( '/' ) );
$GLOBALS['view']['off'] = true;
ic_check( 'kill switch: nothing', null === ic_redirect( '/seattle-wa-whats-my-home-worth/' ) );
$GLOBALS['view']['off'] = false;
// 1.8.1: the late hook, and the path taken from $wp->request when WordPress has parsed it.
ic_check( 'template_include hooked', in_array( 'dos_mi_old_slug_late', $GLOBALS['filters']['template_include'] ?? array(), true ) );
$GLOBALS['view']['is_404'] = true;
$_SERVER['REQUEST_URI']    = '/index.php';
$GLOBALS['wp']             = (object) array( 'request' => 'seattle-wa-whats-my-home-worth' );
try {
	dos_mi_old_slug_late( 'tpl.php' );
	$late = null;
} catch ( RedirectHalt $e ) {
	$late = array( $e->url, $e->status );
}
ic_check( 'late hook redirects, path from $wp->request', array( 'https://example.com/seattle-wa/', 301 ) === $late );
$GLOBALS['view']['is_404'] = false;
ic_check( 'late hook on a normal page returns the template', 'tpl.php' === dos_mi_old_slug_late( 'tpl.php' ) );
unset( $GLOBALS['wp'] );
unset( $GLOBALS['pages']['by-state'] );
ic_check( 'nothing to send to: nothing', null === ic_redirect( '/nowhere-or-whats-my-home-worth/' ) );

echo $fails ? "$fails failed\n" : "index-control: all passed\n";
exit( $fails ? 1 : 0 );
