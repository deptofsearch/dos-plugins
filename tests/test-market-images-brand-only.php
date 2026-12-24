<?php
/**
 * Market Images 1.11.0: accounts hidden from the public, and the filename prefix swap, run against real
 * files in a temporary folder and a real (SQLite) database.
 */

define( 'ABSPATH', '/tmp/' );
define( 'ARRAY_A', 'ARRAY_A' );
$GLOBALS['opts']  = array();
$GLOBALS['user']  = false;
$GLOBALS['up']    = sys_get_temp_dir() . '/dos-mi-' . getmypid();
$GLOBALS['is404'] = true;

class WP_Error { public $code; public $msg; public function __construct( $c, $m = '', $d = '' ) { $this->code = $c; $this->msg = $m; } }
class WP_REST_Request { public $b; public function __construct( $b ) { $this->b = $b; } public function get_json_params() { return $this->b; } }
class RedirectHalt extends Exception { public $url; public function __construct( $u ) { $this->url = $u; parent::__construct( 'r' ); } }
class Fake_DB {
	public $posts = 'wp_posts', $postmeta = 'wp_postmeta', $termmeta = 'wp_termmeta', $options = 'wp_options', $last_error = '', $pdo;
	public function __construct() { $this->pdo = new PDO( 'sqlite::memory:' ); $this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION ); }
	public function esc_like( $s ) { return $s; }
	public function prepare( $q, ...$a ) { foreach ( $a as $v ) { $q = preg_replace_callback( '/%[sd]/', function () use ( $v ) { return is_int( $v ) ? $v : $this->pdo->quote( $v ); }, $q, 1 ); } return $q; }
	public function get_results( $q, $o = '' ) { return $this->pdo->query( $q )->fetchAll( PDO::FETCH_ASSOC ); }
	public function get_var( $q ) { return $this->pdo->query( $q )->fetchColumn(); }
	public function query( $q ) { return $this->pdo->exec( $q ); }
}
function add_filter() {}
function add_action() {}
function apply_filters( $t, $v ) { return $v; }
function is_user_logged_in() { return $GLOBALS['user']; }
function get_option( $k, $d = false ) { return $GLOBALS['opts'][ $k ] ?? $d; }
function update_option( $k, $v ) { $GLOBALS['opts'][ $k ] = $v; return true; }
function wp_basename( $p ) { return basename( $p ); }
function absint( $n ) { return abs( (int) $n ); }
function wp_get_upload_dir() { return array( 'basedir' => $GLOBALS['up'], 'baseurl' => 'https://example.com/wp-content/uploads' ); }
function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
function wp_cache_flush() { $GLOBALS['flushed'] = true; }
function is_404() { return $GLOBALS['is404']; }
function wp_safe_redirect( $u ) { throw new RedirectHalt( $u ); }

require dirname( __DIR__ ) . '/plugins/dos-market-images/includes/brand-only.php';

$fails = 0;
function bo( $label, $cond ) { global $fails; if ( ! $cond ) { $fails++; echo "FAIL: $label\n"; } }
function call( $b ) { return dos_mi_rest_media_prefix( new WP_REST_Request( $b + array( 'from' => 'Jane_Doe_x_', 'to' => 'SITE_img_x_' ) ) ); }

// Accounts.
$routes = array( '/wp/v2/users' => 1, '/wp/v2/users/(?P<id>[\d]+)' => 1, '/wp/v2/posts' => 1 );
bo( 'visitors get no users route', array( '/wp/v2/posts' => 1 ) === dos_mi_no_public_users_route( $routes ) );
$GLOBALS['user'] = true;
bo( 'signed-in users keep it', $routes === dos_mi_no_public_users_route( $routes ) );
bo( 'no users sitemap', false === dos_mi_no_users_sitemap( 'p', 'users' ) && 'p' === dos_mi_no_users_sitemap( 'p', 'posts' ) );

// Fixture: two uploads whose stems overlap (_1 and _10), plus an unrelated file.
$dir = $GLOBALS['up'] . '/2026/04';
mkdir( $dir, 0777, true );
$files = array( 'Jane_Doe_x_A_1.png', 'Jane_Doe_x_A_1-300x226.png', 'Jane_Doe_x_A_1-300x226.png.webp', 'Jane_Doe_x_A_10.png', 'Jane_Doe_x_A_10-300x226.png', 'other.png' );
foreach ( $files as $f ) { file_put_contents( "$dir/$f", $f ); }
$wpdb = $GLOBALS['wpdb'] = new Fake_DB();
$wpdb->pdo->exec( 'CREATE TABLE wp_posts (ID INTEGER, post_content TEXT, post_excerpt TEXT, post_title TEXT, guid TEXT, post_name TEXT); CREATE TABLE wp_postmeta (meta_id INTEGER, post_id INTEGER, meta_key TEXT, meta_value TEXT); CREATE TABLE wp_termmeta (meta_id INTEGER, meta_value TEXT); CREATE TABLE wp_options (option_id INTEGER, option_name TEXT, option_value TEXT);' );
$meta = serialize( array( 'file' => '2026/04/Jane_Doe_x_A_1.png', 'sizes' => array( 'm' => array( 'file' => 'Jane_Doe_x_A_1-300x226.png' ) ) ) );
$json = '{"img":"https:\/\/example.com\/wp-content\/uploads\/2026\/04\/Jane_Doe_x_A_1.png"}';
foreach ( array(
	array( 'wp_posts', array( 11, '', '', 'Jane_Doe_x_A_1', 'https://example.com/wp-content/uploads/2026/04/Jane_Doe_x_A_1.png', 'jane_doe_x_a_1' ) ),
	array( 'wp_posts', array( 20, '<img src="/wp-content/uploads/2026/04/Jane_Doe_x_A_1.png"> Jane Doe Street', '', 't', 'g', 'p' ) ),
	array( 'wp_postmeta', array( 1, 11, '_wp_attached_file', '2026/04/Jane_Doe_x_A_1.png' ) ),
	array( 'wp_postmeta', array( 2, 11, '_wp_attachment_metadata', $meta ) ),
	array( 'wp_postmeta', array( 3, 12, '_wp_attached_file', '2026/04/Jane_Doe_x_A_10.png' ) ),
	array( 'wp_postmeta', array( 4, 20, 'builder', $json ) ),
	array( 'wp_options', array( 1, 'widget', serialize( array( 'Jane_Doe_x_A_1.png' ) ) ) ),
	array( 'wp_options', array( 2, DOS_MI_PREFIXES, 'Jane_Doe_x_' ) ),
) as $r ) {
	$wpdb->pdo->prepare( "INSERT INTO {$r[0]} VALUES (" . implode( ',', array_fill( 0, count( $r[1] ), '?' ) ) . ')' )->execute( $r[1] );
}
$list = function () use ( $dir ) { return array_values( array_diff( scandir( $dir ), array( '.', '..' ) ) ); };

// Guards.
bo( 'lengths must match', call( array( 'to' => 'SITE_image_x_', 'step' => 'files' ) ) instanceof WP_Error );
bo( 'odd characters refused', call( array( 'from' => 'Jane%Doe_x_', 'step' => 'files' ) ) instanceof WP_Error );
bo( 'unknown step refused', call( array( 'step' => 'x' ) ) instanceof WP_Error );
bo( 'unknown table refused', call( array( 'step' => 'database', 'table' => 'users', 'min' => 1, 'max' => 9 ) ) instanceof WP_Error );
$before = $list();
$dry    = call( array( 'step' => 'files' ) );
bo( 'dry run counts and changes nothing', 5 === $dry['files'] && 2 === $dry['attachments'] && $before === $list() && ! isset( $GLOBALS['opts'][ DOS_MI_PREFIXES ] ) );
$db = array( 'step' => 'database', 'table' => 'postmeta', 'min' => 1, 'max' => 99 );
bo( 'database waits for the files', call( $db + array( 'dry_run' => false ) ) instanceof WP_Error );
bo( 'database dry run counts', array( 'meta_value' => 4 ) === call( $db )['rows'] );

// Files, in two batches.
$a = call( array( 'step' => 'files', 'limit' => 1, 'dry_run' => false ) );
bo( 'first batch takes only its own files', 3 === $a['files'] && 11 === $a['next'] && file_exists( "$dir/Jane_Doe_x_A_10.png" ) );
bo( 'old address redirects before the database step', 'https://example.com/wp-content/uploads/2026/04/SITE_img_x_A_1-300x226.png' === dos_mi_prefix_target( '/wp-content/uploads/2026/04/Jane_Doe_x_A_1-300x226.png' ) );
$b = call( array( 'step' => 'files', 'after' => 11, 'dry_run' => false ) );
bo( 'second batch', 2 === $b['files'] && ! $b['errors'] && ! $b['missing'] );
bo( 'a repeat finds nothing to do and nothing missing', 0 === ( $c = call( array( 'step' => 'files', 'dry_run' => false ) ) )['files'] && ! $c['missing'] );
bo( 'unrelated file untouched, contents kept', file_exists( "$dir/other.png" ) && 'Jane_Doe_x_A_1.png' === file_get_contents( "$dir/SITE_img_x_A_1.png" ) );

// Database.
foreach ( array( 'postmeta', 'posts', 'termmeta', 'options' ) as $t ) {
	$r = call( array( 'step' => 'database', 'table' => $t, 'min' => 1, 'max' => 99, 'dry_run' => false ) );
	bo( "$t step has no errors", ! $r['errors'] );
}
$m = unserialize( $wpdb->get_var( 'SELECT meta_value FROM wp_postmeta WHERE meta_id = 2' ) );
bo( 'serialized metadata still reads', is_array( $m ) && 'SITE_img_x_A_1-300x226.png' === $m['sizes']['m']['file'] );
bo( 'builder JSON updated', false !== strpos( $wpdb->get_var( 'SELECT meta_value FROM wp_postmeta WHERE meta_id = 4' ), '\/SITE_img_x_A_1.png' ) );
bo( 'content updated, other words kept', '<img src="/wp-content/uploads/2026/04/SITE_img_x_A_1.png"> Jane Doe Street' === $wpdb->get_var( 'SELECT post_content FROM wp_posts WHERE ID = 20' ) );
bo( 'slug updated', 'site_img_x_a_1' === $wpdb->get_var( 'SELECT post_name FROM wp_posts WHERE ID = 11' ) );
bo( 'widget updated', array( 'SITE_img_x_A_1.png' ) === unserialize( $wpdb->get_var( 'SELECT option_value FROM wp_options WHERE option_id = 1' ) ) );
bo( 'redirect record left alone', 'Jane_Doe_x_' === $wpdb->get_var( 'SELECT option_value FROM wp_options WHERE option_id = 2' ) );
$f = call( array( 'step' => 'finish', 'dry_run' => false ) );
bo( 'finish: none left, cache cleared', 0 === $f['left'] && ! empty( $GLOBALS['flushed'] ) && 20 === $f['max']['posts'] );

// Redirect.
$go = function ( $uri ) { $_SERVER['REQUEST_URI'] = $uri; try { dos_mi_prefix_redirect(); } catch ( RedirectHalt $e ) { return $e->url; } return null; };
bo( 'old address 301s', 'https://example.com/wp-content/uploads/2026/04/SITE_img_x_A_10.png' === $go( '/wp-content/uploads/2026/04/Jane_Doe_x_A_10.png?x=1' ) );
bo( 'no redirect to a missing file', null === $go( '/wp-content/uploads/2026/04/Jane_Doe_x_B.png' ) );
bo( 'no redirect outside uploads', null === $go( '/Jane_Doe_x_A_10.png' ) && null === $go( '/wp-content/uploads/../Jane_Doe_x_A_10.png' ) );

// Undo.
$swap = array( 'from' => 'SITE_img_x_', 'to' => 'Jane_Doe_x_', 'dry_run' => false );
call( $swap + array( 'step' => 'files' ) );
call( $swap + array( 'step' => 'database', 'table' => 'postmeta', 'min' => 1, 'max' => 99 ) );
bo( 'swapping the prefixes undoes it', $before === $list() && $meta === $wpdb->get_var( 'SELECT meta_value FROM wp_postmeta WHERE meta_id = 2' ) && null === $go( '/wp-content/uploads/2026/04/Jane_Doe_x_A_1.png' ) );

array_map( 'unlink', glob( "$dir/*" ) );
rmdir( $dir ); rmdir( dirname( $dir ) ); rmdir( $GLOBALS['up'] );
echo $fails ? "$fails failed\n" : "brand only: all passed\n";
exit( $fails ? 1 : 0 );
