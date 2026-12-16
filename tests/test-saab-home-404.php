<?php
/**
 * DoS Shot and a Beer Home: the 404 page (0.2.0). When the template is swapped, which version a request gets, how a
 * review title is split for its card, which pages count as specials, and that every version renders.
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'DOS_SAAB_HOME_FILE', dirname( __DIR__ ) . '/plugins/dos-saab-home/dos-saab-home.php' );

class WP_Post {
	public $ID; public $post_title; public $post_name; public $post_type;
	function __construct( $id, $type, $name, $title ) { $this->ID = $id; $this->post_type = $type; $this->post_name = $name; $this->post_title = $title; }
}

$GLOBALS['req'] = array();
function saab_req( array $r ) {
	$GLOBALS['req'] = array_merge( array( 'admin' => false, 'wp' => true, 'nf' => true, 'feed' => false, 'on' => true, 'version' => 'rotate', 'cap' => false ), $r );
	$_GET = $r['get'] ?? array();
	DOS_SAAB\Not_Found::reset();
}
function is_admin() { return $GLOBALS['req']['admin']; }
function did_action( $a ) { return 'wp' === $a && $GLOBALS['req']['wp'] ? 1 : 0; }
function is_404() { return $GLOBALS['req']['nf']; }
function is_feed() { return $GLOBALS['req']['feed']; }
function current_user_can( $c ) { return $GLOBALS['req']['cap']; }
function get_option( $k, $d = false ) {
	if ( 'saab_404' === $k ) { return array( 'on' => $GLOBALS['req']['on'], 'version' => $GLOBALS['req']['version'] ); }
	return 'page_for_posts' === $k ? 77 : $d;
}
function sanitize_key( $k ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', $k ) ); }
function wp_unslash( $v ) { return $v; }
function wp_rand( $a, $b ) { return mt_rand( $a, $b ); }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_url( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_html__( $s, $d ) { return esc_html( $s ); }
function esc_attr__( $s, $d ) { return esc_attr( $s ); }
function __( $s, $d ) { return $s; }
function home_url( $p = '' ) { return 'https://example.com' . $p; }
function add_query_arg( $k, $v, $u ) { return $u . '?' . $k . '=' . $v; }
function taxonomy_exists( $t ) { return 'saab_restaurant' === $t; }
function is_wp_error( $x ) { return false; }
function get_the_terms( $id, $tax ) { return 1 === $id ? array( (object) array( 'name' => 'Bruchi&#8217;s' ) ) : false; }
function get_the_title( $p ) { return $p->post_title; }
function get_permalink( $p ) { $id = is_object( $p ) ? $p->ID : $p; return 'https://example.com/p' . $id . '/'; }
function get_the_date( $f, $p ) { return 'Nov 19, 2026'; }
function get_the_post_thumbnail( $p, $size, $attr ) { return '<img src="x.jpg" alt="">'; }
function get_page_by_path( $p ) { return new WP_Post( 9, 'page', $p, 'Best in Tri-Cities' ); }
function get_posts( $args ) {
	if ( 'page' === $args['post_type'] ) {
		return array(
			new WP_Post( 9, 'page', 'best-in-tri-cities', 'Best in Tri-Cities' ),
			new WP_Post( 10, 'page', 'best-burger-in-tri-cities', 'Best Burger in Tri-Cities' ),
			new WP_Post( 11, 'page', 'best-fish-chips-in-tri-cities', 'Best Fish &#038; Chips in Tri-Cities' ),
			new WP_Post( 12, 'page', 'about', 'About' ),
		);
	}
	return array(
		new WP_Post( 1, 'post', 'a', 'Classic Cheesesteak at Bruchi&#8217;s &#8211; November 19, 2026' ),
		new WP_Post( 2, 'post', 'b', 'Beef Pho at Yummie Pho – November 20, 2026' ),
		new WP_Post( 3, 'post', 'c', '<script>x</script> Road trip notes' ),
	);
}

require dirname( __DIR__ ) . '/plugins/dos-saab-home/includes/class-not-found.php';

use DOS_SAAB\Not_Found;

$pass = 0;
$fail = 0;
function check( $label, $cond, $detail = '' ) {
	global $pass, $fail;
	if ( $cond ) { $pass++; echo "  PASS  $label\n"; }
	else { $fail++; echo "  FAIL  $label  $detail\n"; }
}

$theme = '/themes/magazine/404.php';
$ours  = dirname( DOS_SAAB_HOME_FILE ) . '/templates/404.php';
check( 'the template file ships with the plugin', is_readable( $ours ) );

saab_req( array() );
check( 'on, a 404: our template', $ours === Not_Found::template( $theme ) );
saab_req( array( 'nf' => false ) );
check( 'on, a page that exists: the theme\'s template', $theme === Not_Found::template( $theme ) );
saab_req( array( 'on' => false ) );
check( 'off: the theme\'s 404', $theme === Not_Found::template( $theme ) );
saab_req( array( 'on' => false, 'get' => array( 'saab_404' => 'table' ), 'cap' => true ) );
check( 'off, admin preview: our template', $ours === Not_Found::template( $theme ) );
check( 'admin preview forces its version', 'table' === Not_Found::version() );
saab_req( array( 'on' => false, 'get' => array( 'saab_404' => 'table' ) ) );
check( 'off, preview by a visitor: the theme\'s 404', $theme === Not_Found::template( $theme ) );
saab_req( array( 'admin' => true ) );
check( 'never in wp-admin', $theme === Not_Found::template( $theme ) );

saab_req( array( 'version' => 'plate' ) );
check( 'a fixed version is used', 'plate' === Not_Found::version() );
$seen = array();
for ( $i = 0; $i < 200; $i++ ) { saab_req( array() ); $seen[ Not_Found::version() ] = true; }
check( 'rotate reaches all three versions', 3 === count( $seen ), implode( ',', array_keys( $seen ) ) );
saab_req( array( 'version' => 'nonsense' ) );
check( 'an unknown setting rotates', in_array( Not_Found::version(), Not_Found::VERSIONS, true ) );

$t = Not_Found::split_title( 'Fable Bacon Smash and Chicken Bento Bowl at Fable – November 25, 2026' );
check( 'title split: dish', 'Fable Bacon Smash and Chicken Bento Bowl' === $t['dish'], $t['dish'] );
check( 'title split: place', 'Fable' === $t['place'], $t['place'] );
$t = Not_Found::split_title( 'Road trip notes' );
check( 'title without " at ": all dish', 'Road trip notes' === $t['dish'] && '' === $t['place'] );

$sp = Not_Found::specials();
$labels = array_column( $sp, 'label' );
sort( $labels );
check( 'specials: only Best pages, not the hub', array( 'Best Burger', 'Best Fish & Chips' ) === $labels, implode( '|', $labels ) );

$r = Not_Found::reviews();
check( 'review card prefers the restaurant tag', 'Bruchi’s' === $r[0]['place'], $r[0]['place'] );
check( 'review card falls back to the title', 'Yummie Pho' === $r[1]['place'], $r[1]['place'] );

foreach ( Not_Found::VERSIONS as $v ) {
	$html = Not_Found::render( $v );
	check( "$v renders one h1", 1 === substr_count( $html, '<h1' ) );
	check( "$v has the search box", false !== strpos( $html, 'name="s"' ) );
	check( "$v escapes titles", false === strpos( $html, '<script>' ) );
}
check( 'plate shows reviews, no ticket', false !== strpos( Not_Found::render( 'plate' ), 'Just Served' ) && false === strpos( Not_Found::render( 'plate' ), 'Server Ticket' ) );
check( 'table shows the ticket and specials, no reviews', false !== strpos( Not_Found::render( 'table' ), 'Best Burger' ) && false === strpos( Not_Found::render( 'table' ), 'Just Served' ) );
check( 'both shows reviews and ticket', false !== strpos( Not_Found::render( 'both' ), 'Just Served' ) && false !== strpos( Not_Found::render( 'both' ), 'Server Ticket' ) );

echo "\n$pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );
