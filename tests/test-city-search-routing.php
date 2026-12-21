<?php
/**
 * City Search 2.2.0 routing: neighbourhood first, the ZIP map, the state lock, and handing a picked
 * street address to a form. The case is a Los Angeles FSBO site whose City pages are named by term
 * (silver-lake-california) and where Google's locality is "Los Angeles" for every neighbourhood.
 */

require __DIR__ . '/wp-stubs-city-search.php';

define( 'ARRAY_A', 'ARRAY_A' );
function remove_accents( $s ) { return strtr( $s, array( 'é' => 'e', 'ñ' => 'n', 'ü' => 'u' ) ); }
function wp_salt( $s = '' ) { return 'salt'; }
function wp_schedule_single_event( $t, $hook, $args ) { $GLOBALS['scheduled'][] = array( $hook, $args ); return true; }
function wp_next_scheduled() { return false; }
function wp_schedule_event() { return true; }
function dbDelta( $sql ) { $GLOBALS['ddl'][] = $sql; }
function add_query_arg( $args, $url ) { return $url . '?' . http_build_query( $args ); }
function wp_remote_get( $url, $a = array() ) { $GLOBALS['http'][] = $url; return $GLOBALS['http_reply']; }
function wp_remote_retrieve_body( $r ) { return $r['body']; }

class Stub_Request {
	private $p;
	public function __construct( $p ) { $this->p = $p; }
	public function get_json_params() { return $this->p; }
}

require dirname( __DIR__ ) . '/plugins/dos-city-search/dos-city-search.php';

$GLOBALS['wpdb'] = new class() {
	public $posts     = 'wp_posts';
	public $prefix    = 'wp_';
	public $rows      = array();
	public $inserted  = array();
	public $updated   = array();
	public $queries   = array();
	public $insert_id = 0;
	public $row       = null;
	public function get_results( $sql, $o = null ) { $this->queries[] = $sql; return $this->rows; }
	public function get_charset_collate() { return ''; }
	public function insert( $t, $row, $fmt ) { $this->inserted[] = array( $t, $row, $fmt ); $this->insert_id = count( $this->inserted ); return 1; }
	public function update( $t, $data, $where ) { $this->updated[] = array( $t, $data, $where ); return 1; }
	public function query( $sql ) { $this->queries[] = $sql; return 1; }
	public function prepare( $sql, ...$a ) { return vsprintf( str_replace( array( '%s', '%d' ), array( "'%s'", '%d' ), $sql ), $a ); }
	public function get_row( $sql ) { return $this->row; }
	public function get_var( $sql ) { return 0; }
};

function cs_set( array $s ) {
	$GLOBALS['options'][ DOS_CITY_SEARCH_OPTION ] = array_merge( dos_city_search_defaults(), $s );
	dos_city_search_flush();
}
	dos_city_search_flush();

require dirname( __DIR__ ) . '/plugins/dos-city-search/includes/admin.php';

function la() {
	return array(
		array( 'n' => 'Los Angeles', 'u' => 'https://example.com/los-angeles-california/', 's' => 'los-angeles-california' ),
		array( 'n' => 'Silver Lake', 'u' => 'https://example.com/silver-lake-california/', 's' => 'silver-lake-california' ),
		array( 'n' => 'Echo Park', 'u' => 'https://example.com/echo-park-california/', 's' => 'echo-park-california' ),
		array( 'n' => 'Sherman Oaks', 'u' => 'https://example.com/sherman-oaks-california/', 's' => 'sherman-oaks-california' ),
		array( 'n' => 'Santa Monica', 'u' => 'https://example.com/santa-monica-california/', 's' => 'santa-monica-california' ),
		array( 'n' => 'Glendale', 'u' => 'https://example.com/glendale-california/', 's' => 'glendale-california' ),
	);
}
function lookup( array $in ) {
	$GLOBALS['transients'][ DOS_CITY_SEARCH_TRANSIENT ] = la();
	return dos_city_search_rest_lookup( new Stub_Request( $in ) )->data;
}
function sl( $place ) {
	return array(
		'q'        => '1234 Sunset',
		'place_id' => 'ChIJx',
		'street'   => '1234 Sunset Blvd',
		'cities'   => array( 'Los Angeles', $place ),
		'parts'    => array( 'locality' => 'Los Angeles', 'neighborhood' => $place ),
		'state'    => 'CA',
		'zip'      => '90026',
	);
}
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';

echo "--- city first (the default) is unchanged ---\n";
cs_reset();
cs_set( array() );
$r = lookup( sl( 'Silver Lake' ) );
check( 'an LA address goes to the Los Angeles page, as in 2.1.0', 'https://example.com/los-angeles-california/' === $r['url'] );
check( 'no handoff unless asked for', empty( $r['handoff'] ) );

echo "\n--- neighborhood first ---\n";
cs_reset();
cs_set( array( 'match_order' => 'neighborhood', 'zip_map' => "90026 = echo-park\n91403 = Sherman Oaks\nnot a line\n9002 = short" ) );
check( 'Google\'s neighborhood wins over the city', 'https://example.com/silver-lake-california/' === lookup( sl( 'Silver Lake' ) )['url'] );
$p = sl( '' );
check( 'no neighborhood: the ZIP map (by slug, -california added by the page)', 'https://example.com/echo-park-california/' === lookup( $p )['url'] );
$p = sl( 'Elysian Heights' );
check( 'a neighborhood with no page: the ZIP map', 'https://example.com/echo-park-california/' === lookup( $p )['url'] );
$p        = sl( '' );
$p['zip'] = '91403';
check( 'the ZIP map also matches a page by its city name', 'https://example.com/sherman-oaks-california/' === lookup( $p )['url'] );
$p        = sl( '' );
$p['zip'] = '90012';
check( 'unmapped ZIP, no neighborhood: the city page', 'https://example.com/los-angeles-california/' === lookup( $p )['url'] );
$p = array( 'place_id' => 'ChIJy', 'street' => '1 Ocean Ave', 'cities' => array( 'Santa Monica', 'Ocean Park' ), 'parts' => array( 'locality' => 'Santa Monica', 'neighborhood' => 'Ocean Park' ), 'state' => 'CA', 'zip' => '90405' );
check( 'an incorporated city keeps its own page', 'https://example.com/santa-monica-california/' === lookup( $p )['url'] );
$p = array( 'place_id' => 'ChIJz', 'cities' => array( 'Los Angeles', 'Silver Lake' ), 'state' => 'CA', 'zip' => '90026' );
check( 'an older browser (no parts): ZIP map, then the city list', 'https://example.com/echo-park-california/' === lookup( $p )['url'] );
check( 'typed text: the ZIP is read from it and routed', 'https://example.com/echo-park-california/' === lookup( array( 'q' => '1234 Sunset Blvd, Los Angeles, CA 90026' ) )['url'] );
check( 'typed text with USA on the end still finds the ZIP', '90026' === dos_city_search_clean_lookup( array( 'q' => '1 Main St, Los Angeles, CA 90026, USA' ) )['zip'] );
check( 'bad map lines are ignored', array( '90026' => 'echo-park', '91403' => 'Sherman Oaks' ) === dos_city_search_zip_map() );
check( 'parts: unknown keys dropped, long values cut', ! isset( dos_city_search_clean_lookup( array( 'parts' => array( 'evil' => 'x' ) ) )['parts']['evil'] ) && 100 === mb_strlen( dos_city_search_clean_lookup( array( 'parts' => array( 'neighborhood' => str_repeat( 'a', 300 ) ) ) )['parts']['neighborhood'] ) );

echo "\n--- only these states ---\n";
$glendale_az = array( 'place_id' => 'ChIJaz', 'street' => '1 W Main', 'cities' => array( 'Glendale' ), 'parts' => array( 'locality' => 'Glendale' ), 'state' => 'AZ', 'zip' => '85301' );
cs_reset();
cs_set( array() );
check( 'without the lock, a name match crosses states (the 2.1.0 behavior)', 'https://example.com/glendale-california/' === lookup( $glendale_az )['url'] );
cs_reset();
cs_set( array( 'states' => 'CA' ) );
check( 'with CA only, Glendale AZ has no page', '' === lookup( $glendale_az )['url'] );
$glendale_az['state'] = 'CA';
check( 'Glendale CA still does', 'https://example.com/glendale-california/' === lookup( $glendale_az )['url'] );

echo "\n--- handing a street address to a form ---\n";
cs_reset();
cs_set( array( 'match_order' => 'neighborhood', 'on_street' => 'form', 'street_url' => '/home-value/', 'states' => 'CA' ) );
$GLOBALS['wpdb']->inserted = array();
$r = lookup( sl( 'Silver Lake' ) );
check( 'a picked street address goes to the form', 'https://example.com/home-value/' === $r['url'] && true === $r['handoff'] );
check( 'the address is not in the URL', false === strpos( $r['url'], 'Sunset' ) );
$ins = end( $GLOBALS['wpdb']->inserted );
check( 'the log still records the neighborhood page it matched', $ins && 1 === $ins[1]['matched'] );
$p = sl( 'Silver Lake' );
unset( $p['street'] );
check( 'a picked neighborhood or ZIP (no street) still goes to its page', 'https://example.com/silver-lake-california/' === lookup( $p )['url'] );
check( 'typed text (no Google place) is not handed over', empty( lookup( array( 'q' => '1234 Sunset Blvd, Los Angeles, CA 90026' ) )['handoff'] ) );
$az = sl( 'Silver Lake' );
$az['state'] = 'AZ';
check( 'an out-of-state address is not handed over', empty( lookup( $az )['handoff'] ) );

echo "\n--- saving the settings ---\n";
cs_reset();
cs_set( array() );
$o = dos_city_search_sanitize( array( 'match_order' => 'neighborhood', 'zip_map' => "90026=Silver Lake\r\n90027 , los-feliz\njunk", 'states' => 'ca, zz, CA, nv', 'on_street' => 'form', 'street_url' => '/home-value/?x=<b>' ) );
check( 'match order kept', 'neighborhood' === $o['match_order'] );
check( 'ZIP map tidied to slug lines', "90026 = silver-lake\n90027 = los-feliz" === $o['zip_map'] );
check( 'states checked, upper-cased, de-duplicated', 'CA, NV' === $o['states'] );
check( 'form path keeps only the path', 'form' === $o['on_street'] && '/home-value/' === $o['street_url'] );
$o = dos_city_search_sanitize( array( 'match_order' => 'x', 'on_street' => 'x', 'street_url' => 'javascript:alert(1)' ) );
check( 'anything else falls back to the defaults', 'city' === $o['match_order'] && 'page' === $o['on_street'] && '' === $o['street_url'] );
$o = dos_city_search_sanitize( array( 'street_url' => 'https://example.com/value/' ) );
check( 'a full https URL is allowed', 'https://example.com/value/' === $o['street_url'] );

echo "\n--- the script other plugins attach to ---\n";
$js = dos_city_search_address_js();
check( 'exposes window.dosCitySearch with attach and takeHandoff', false !== strpos( $js, 'window.dosCitySearch = { attach: attach, takeHandoff: takeHandoff' ) );
check( 'fires dos-city-search:place for a picked address', false !== strpos( $js, "'dos-city-search:place'" ) );
check( 'carries the handoff in sessionStorage, not the URL', false !== strpos( $js, 'sessionStorage.setItem(HANDOFF' ) );
check( 'sends parts by type', false !== strpos( $js, 'parts: parts' ) );
check( 'no key, no address script for other plugins', false === dos_city_search_enqueue_address() );

finish();
