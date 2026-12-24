<?php
/**
 * DoS SAAB Toolkit: the thin pages module and the "Where I've Been" section.
 *
 * Which restaurant pages and archives are hidden, that a page comes back once it is reviewed or fills up, where the
 * restaurant-name archives redirect, that the sitemap agrees with the robots tag, and which reviews an unreviewed
 * page links to.
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'HOUR_IN_SECONDS', 3600 );

class WP_Post {
	public $ID, $post_name, $post_title, $post_type, $post_status = 'publish', $post_content = '', $post_excerpt = '', $post_date = '2026-01-01 00:00:00';
	function __construct( $a ) { foreach ( $a as $k => $v ) { $this->$k = $v; } }
}
class WP_Term {
	public $term_id, $slug, $name, $taxonomy, $count;
	function __construct( $id, $tax, $slug, $count, $name = '' ) { $this->term_id = $id; $this->taxonomy = $tax; $this->slug = $slug; $this->count = $count; $this->name = $name ?: $slug; }
}

$GLOBALS['posts'] = $GLOBALS['meta'] = $GLOBALS['terms'] = $GLOBALS['cats'] = $GLOBALS['transients'] = $GLOBALS['hooks'] = array();
$GLOBALS['queried'] = null;
$GLOBALS['feed']    = false;

function add_action( $h, $cb, $p = 10, $n = 1 ) { $GLOBALS['hooks'][ $h ][] = array( $cb, $p ); }
function add_filter( $h, $cb, $p = 10, $n = 1 ) { add_action( $h, $cb, $p, $n ); }
function get_post( $p ) { return is_object( $p ) ? $p : ( $GLOBALS['posts'][ (int) $p ] ?? null ); }
function get_post_field( $f, $id ) { return get_post( $id )->$f ?? ''; }
function get_post_meta( $id, $k, $s = false ) { return $GLOBALS['meta'][ $id ][ $k ] ?? ''; }
function get_posts( $args ) {
	return array_values( array_filter( $GLOBALS['posts'], function ( $p ) use ( $args ) {
		return $p->post_type === $args['post_type'] && $p->post_status === $args['post_status']
			&& ( ! isset( $args['name'] ) || $p->post_name === $args['name'] )
			&& ( ! isset( $args['post_name__in'] ) || in_array( $p->post_name, $args['post_name__in'], true ) )
			&& ( ! isset( $args['meta_key'] ) || get_post_meta( $p->ID, $args['meta_key'] ) === $args['meta_value'] )
			&& ( ! isset( $args['meta_query'] ) || ! in_array( get_post_meta( $p->ID, $args['meta_query'][0]['key'] ), $args['meta_query'][0]['value'], true ) );
	} ) );
}
function get_terms( $a ) { return array_values( array_filter( $GLOBALS['terms'], fn( $t ) => $t->taxonomy === $a['taxonomy'] ) ); }
function get_the_terms() { return false; }
function get_the_category( $id ) { return $GLOBALS['cats'][ $id ] ?? array(); }
function get_permalink( $p ) { return 'https://example.com/' . get_post( $p )->post_name . '/'; }
function get_post_thumbnail_id( $p ) { return (int) get_post_meta( get_post( $p )->ID, '_thumb' ); }
function get_transient( $k ) { return $GLOBALS['transients'][ $k ] ?? false; }
function set_transient( $k, $v, $t ) { $GLOBALS['transients'][ $k ] = $v; }
function delete_transient( $k ) { unset( $GLOBALS['transients'][ $k ] ); }
function is_wp_error( $x ) { return false; }
function wp_list_pluck( $l, $f ) { return array_map( fn( $o ) => $o->$f, $l ); }
function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
function strip_shortcodes( $s ) { return preg_replace( '/\[[^\]]*\]/', '', $s ); }
function wp_trim_words( $t, $n, $more ) { $w = preg_split( '/\s+/', $t, -1, PREG_SPLIT_NO_EMPTY ); return count( $w ) > $n ? implode( ' ', array_slice( $w, 0, $n ) ) . $more : $t; }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8', false ); }
function esc_url( $s ) { return esc_html( $s ); }
function wp_get_attachment_image( $id, $size, $icon, $a ) { return '<img data-id="' . $id . '" alt="' . esc_html( $a['alt'] ) . '">'; }
function is_singular( $t ) { return $GLOBALS['queried'] instanceof WP_Post && $GLOBALS['queried']->post_type === $t; }
function is_tag() { return $GLOBALS['queried'] instanceof WP_Term && 'post_tag' === $GLOBALS['queried']->taxonomy; }
function is_tax( $t = null ) { $q = $GLOBALS['queried']; return $q instanceof WP_Term && 'post_tag' !== $q->taxonomy && ( null === $t || $q->taxonomy === $t ); }
function is_feed() { return $GLOBALS['feed']; }
function get_queried_object() { return $GLOBALS['queried']; }
function get_queried_object_id() { return $GLOBALS['queried']->ID ?? $GLOBALS['queried']->term_id; }
function wp_safe_redirect( $url, $status ) { throw new Exception( $status . ' ' . $url ); }

$plugin = dirname( __DIR__ ) . '/plugins/dos-saab-toolkit/';
require $plugin . 'includes/class-saab-restaurants.php';
require $plugin . 'includes/class-saab-restaurant-browse.php';
require $plugin . 'includes/class-saab-been-there.php';
require $plugin . 'includes/class-saab-thin-pages.php';

$pass = 0;
$fail = 0;
function check( $label, $cond, $detail = '' ) {
	global $pass, $fail;
	if ( $cond ) { $pass++; echo "  PASS  $label\n"; }
	else { $fail++; echo "  FAIL  $label  $detail\n"; }
}
function post( $id, $type, $slug, $title, $meta = array(), $extra = array() ) {
	$GLOBALS['posts'][ $id ] = new WP_Post( array( 'ID' => $id, 'post_type' => $type, 'post_name' => $slug, 'post_title' => $title ) + $extra );
	foreach ( $meta as $k => $v ) { $GLOBALS['meta'][ $id ][ $k ] = is_array( $v ) ? json_encode( $v ) : $v; }
}
function redirect() {
	try { SAAB_Thin_Pages::maybe_redirect(); } catch ( Exception $e ) { return $e->getMessage(); }
	return '';
}

$data   = json_decode( file_get_contents( $plugin . 'data/thin-pages.json' ), true );
$listed = $data['restaurants'];
$from   = array_key_first( $data['redirects'] );
$to     = $data['redirects'][ $from ];

echo "--- the list ---\n";
check( '89 restaurant pages, 93 redirects', 89 === count( $listed ) && 93 === count( $data['redirects'] ) );
check( 'no page is both hidden and a redirect target', ! array_intersect( $listed, $data['redirects'] ), json_encode( array_values( array_intersect( $listed, $data['redirects'] ) ) ) );
check( 'the page with the most search clicks is not on it', ! in_array( 'richland-food-truck-hub-richland-wa', $listed, true ) );

echo "--- restaurant pages ---\n";
$full = array( 'saab_menu' => array( array( 'item' => 'Pho' ) ), 'saab_popular_dishes' => array( array( 'name' => 'Pho' ) ), 'saab_review_count' => 50 );
post( 1, 'saab_restaurant', $listed[0], 'Listed, weak' );
post( 2, 'saab_restaurant', $listed[1], 'Listed, reviewed since', array( 'saab_linked_posts' => array( 90 ) ) );
post( 3, 'saab_restaurant', $listed[2], 'Listed, data filled in', $full );
post( 4, 'saab_restaurant', 'brand-new-place', 'Weak, not listed' );
post( 5, 'saab_restaurant', $listed[3], 'Listed, few reviews', array( 'saab_review_count' => 19 ) + $full );
post( 6, 'saab_restaurant', $listed[4], 'Listed, always show', array( 'saab_search_visibility' => 'index' ) );
post( 7, 'saab_restaurant', 'chosen-by-hand', 'Always hide', array( 'saab_search_visibility' => 'noindex' ) + $full );
post( 8, 'saab_restaurant', $listed[5], 'Listed, has a take', array(), array( 'post_content' => '<p>Great.</p>' ) );
foreach ( array( 1 => true, 2 => false, 3 => false, 4 => false, 5 => true, 6 => false, 7 => true, 8 => false ) as $id => $hidden ) {
	check( $GLOBALS['posts'][ $id ]->post_title . ( $hidden ? ': hidden' : ': shown' ), $hidden === SAAB_Thin_Pages::is_restaurant_hidden( $id ) );
}
$args = SAAB_Thin_Pages::filter_sitemap_posts( array( 'post__not_in' => array( 99 ) ), 'saab_restaurant' );
sort( $args['post__not_in'] );
check( 'the sitemap leaves out exactly the hidden pages, and keeps earlier exclusions', array( 1, 5, 7, 99 ) === $args['post__not_in'], json_encode( $args ) );
check( 'other post types are untouched', array() === SAAB_Thin_Pages::filter_sitemap_posts( array(), 'post' ) );

echo "--- archives ---\n";
post( 20, 'saab_restaurant', $to, 'Redirect target', $full );
$GLOBALS['terms'] = array(
	new WP_Term( 1, 'post_tag', 'two-posts', 2 ),
	new WP_Term( 2, 'post_tag', 'three-posts', 3 ),
	new WP_Term( 3, 'saab_dish', 'one-post', 1 ),
	new WP_Term( 4, 'saab_dish', 'two', 2 ),
	new WP_Term( 5, 'saab_restaurant', $from, 9 ),
	new WP_Term( 6, 'saab_restaurant', 'no-page-one-post', 1 ),
	new WP_Term( 7, 'saab_restaurant', 'no-page-two-posts', 2 ),
	new WP_Term( 8, 'category', 'one-post-category', 1 ),
);
$t = $GLOBALS['terms'];
foreach ( array( true, false, true, false, false, true, false, false ) as $i => $hidden ) {
	check( $t[ $i ]->taxonomy . ' with ' . $t[ $i ]->count . ( $hidden ? ' hidden' : ' shown' ), $hidden === SAAB_Thin_Pages::is_term_hidden( $t[ $i ] ) );
}
check( 'sitemap: thin tags out', array( 1 ) === SAAB_Thin_Pages::filter_sitemap_terms( array(), 'post_tag' )['exclude'] );
check( 'sitemap: a redirecting archive is out too', array( 5, 6 ) === SAAB_Thin_Pages::filter_sitemap_terms( array(), 'saab_restaurant' )['exclude'] );
check( 'sitemap: categories untouched', array() === SAAB_Thin_Pages::filter_sitemap_terms( array(), 'category' ) );

echo "--- redirects ---\n";
$GLOBALS['queried'] = $t[4];
check( 'a listed archive goes to its page for good', "301 https://example.com/$to/" === redirect(), redirect() );
$GLOBALS['feed'] = true;
check( 'its feed does not', '' === redirect() );
$GLOBALS['feed'] = false;
$GLOBALS['posts'][20]->post_status = 'draft';
check( 'never to a page that is not published', '' === redirect() );
$GLOBALS['posts'][20]->post_status = 'publish';
$GLOBALS['queried'] = $t[6];
check( 'an unlisted archive stays', '' === redirect() );
$GLOBALS['queried'] = new WP_Term( 9, 'saab_dish', $from, 9 );
check( 'the same slug in another taxonomy stays', '' === redirect() );
$GLOBALS['queried'] = $GLOBALS['posts'][1];
check( 'a restaurant page stays (same name as the taxonomy)', '' === redirect() );

echo "--- robots ---\n";
$robots = SAAB_Thin_Pages::filter_robots( array( 'index' => true, 'max-image-preview' => 'large' ) );
check( 'hidden page: noindex, follow and nothing contrary', array( 'noindex' => true, 'follow' => true ) === $robots );
check( 'hidden page: the SEO tag agrees', true === SAAB_Thin_Pages::filter_seo_noindex( false ) );
$GLOBALS['queried'] = $GLOBALS['posts'][4];
check( 'shown page: untouched', array( 'index' => true ) === SAAB_Thin_Pages::filter_robots( array( 'index' => true ) ) && false === SAAB_Thin_Pages::filter_seo_noindex( false ) );
check( 'a noindex set elsewhere stays', true === SAAB_Thin_Pages::filter_seo_noindex( true ) );

echo "--- where I've been ---\n";
$mex   = new WP_Term( 50, 'category', 'mexican-cuisine-in-tri-cities', 9, 'Mexican Cuisine in Tri-Cities' );
$pizza = new WP_Term( 51, 'category', 'pizza-in-tri-cities', 9, 'Pizza in Tri-Cities' );
$best  = new WP_Term( 52, 'category', 'best-of-the-best', 9, 'Best of the Best' );
$area  = new WP_Term( 53, 'category', 'eating-in-walla-walla', 9, 'Eating in Walla Walla' );
$at    = fn( $lat, $lng ) => array( array( 'lat' => $lat, 'lng' => $lng ) );
$place = function ( $id, $name, $cats, $loc, $dish, $body = '' ) use ( $at ) {
	post( $id + 100, 'post', "review-$id", "$dish at $name - March 8, 2026", array( '_thumb' => $id + 500 ), array( 'post_content' => $body ) );
	post( $id, 'saab_restaurant', "place-$id", $name, array(
		'saab_linked_posts' => array( $id + 100 ),
		'saab_ryan_dishes'  => array( array( 'name' => $dish, 'post_id' => $id + 100, 'photo_id' => $id + 500 ) ),
		'saab_locations'    => $loc,
	) );
	$GLOBALS['cats'][ $id ] = $cats;
};
unset( $GLOBALS['posts'][2] );
$place( 201, 'Far Tacos', array( $mex ), $at( 47.6, -122.3 ), 'Carnitas Tacos' );
$place( 202, 'Near Tacos & Co', array( $mex, $best ), $at( 46.21, -119.17 ), 'Asada Fries', '[box]<h2>Lunch run</h2><p>Loaded &amp; crispy, worth the drive.</p>' );
$place( 203, 'Near Birria', array( $mex ), $at( 46.22, -119.18 ), 'Birria Tacos' );
$place( 204, 'Pie Shop', array( $pizza, $best, $area ), $at( 46.2, -119.17 ), 'Pepperoni Pizza' );
$place( 205, 'Taco Night Pizza', array( $pizza ), $at( 46.2, -119.17 ), 'Birria Tacos' );
post( 300, 'saab_restaurant', 'new-taqueria', 'New Taqueria', array( 'saab_locations' => $at( 46.2, -119.17 ), 'saab_menu' => array( array( 'item' => 'Birria Tacos' ) ) ) );
$GLOBALS['cats'][300] = array( $mex, $best, $area );

$GLOBALS['meta'][201]['saab_ryan_dishes'] = json_encode( array( array( 'name' => 'Lunch at Far Tacos', 'post_id' => 301 ), array( 'name' => 'Salads', 'post_id' => 301 ), array( 'name' => 'Carnitas Tacos', 'post_id' => 301 ) ) );
$names = array_column( SAAB_Been_There::find( 300 ), 'name' );
check( 'same cuisine first; nearby, then the shared dish; a shared dish alone comes last', array( 'Near Birria', 'Near Tacos & Co', 'Far Tacos', 'Taco Night Pizza' ) === $names, json_encode( $names ) );
check( '"Best of the Best" and "Eating in Walla Walla" are not cuisines: the pie shop is out', ! in_array( 'Pie Shop', $names, true ) );
$html = SAAB_Been_There::render( 300 );
check( 'cards link to the reviews', 4 === substr_count( $html, 'https://example.com/review-' ) );
check( 'the intro names the cuisine without the region', str_contains( $html, 'If you like Mexican Cuisine, here' ), $html );
check( 'dish, photo and opening line are shown, clean', str_contains( $html, 'I had: Asada Fries' ) && str_contains( $html, 'data-id="702"' ) && str_contains( $html, 'Lunch run Loaded &amp; crispy, worth the drive.' ), $html );
check( 'a visit or a generic word is not listed as a dish', str_contains( $html, 'I had: Carnitas Tacos<' ) && ! preg_match( '/I had: [^<]*(Lunch at|Salads)/', $html ) );
check( 'a reviewed page has no section', '' === SAAB_Been_There::render( 203 ) );

$GLOBALS['posts'][303]->post_status = 'draft';
check( 'a review unpublished since the cache was built drops its card', ! str_contains( SAAB_Been_There::render( 300 ), 'Near Birria' ) );
$GLOBALS['cats'][301] = array( $best );
post( 301, 'saab_restaurant', 'nothing-alike', 'Nothing Alike' );
check( 'nothing in common: no section', '' === SAAB_Been_There::render( 301 ) );
SAAB_Been_There::maybe_flush_on_meta( 1, 2, 'saab_menu' );
$kept = isset( $GLOBALS['transients']['saab_been_there'] );
SAAB_Been_There::maybe_flush_on_meta( 1, 2, 'saab_linked_posts' );
check( 'a new linked review clears the cache, a menu sync does not', $kept && ! isset( $GLOBALS['transients']['saab_been_there'] ) );
check( 'miles: Kennewick to Seattle is about 170', abs( SAAB_Been_There::miles( array( 46.21, -119.14 ), array( 47.61, -122.33 ) ) - 178 ) < 12 );

// The post type and the review taxonomy share a name. A shared query var makes core look for a restaurant page at
// /restaurant/<name>/, so the archive 404s and the redirect never runs.
$source = file_get_contents( dirname( __DIR__ ) . '/plugins/dos-saab-toolkit/includes/class-saab-restaurants.php' );
$type   = substr( $source, strpos( $source, 'register_post_type( self::POST_TYPE' ) );
$type   = substr( $type, 0, strpos( $type, 'private static function' ) );
check( 'the restaurant post type gives up its query var to the review taxonomy', 1 === preg_match( "/'query_var'\\s*=>\\s*false/", $type ) );

echo "\n$pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
