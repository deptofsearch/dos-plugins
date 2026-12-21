<?php
/**
 * City Search address mode: matching an address's city to a page, reading city and state from typed
 * text, cleaning what the browser sends, logging (and its limits), the Geocoding re-read, the purge,
 * and the markup the homepage gets in each mode.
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

function idx() {
	return array(
		array( 'n' => 'Kennewick, WA', 'u' => 'https://example.com/kennewick-wa/', 's' => 'kennewick-wa' ),
		array( 'n' => 'St. Paul, MN', 'u' => 'https://example.com/st-paul-mn/', 's' => 'st-paul-mn' ),
		array( 'n' => "Coeur d'Alene, ID", 'u' => 'https://example.com/coeur-dalene-id/', 's' => 'coeur-dalene-id' ),
		array( 'n' => 'Portland, OR', 'u' => 'https://example.com/portland-or/', 's' => 'portland-or' ),
		array( 'n' => 'Portland, ME', 'u' => 'https://example.com/portland-me/', 's' => 'portland-me' ),
	);
}

echo "--- matching an address's city to a page ---\n";
cs_reset();
cs_set( array() );
$m = function ( $cities, $st ) { $h = dos_city_search_match_city( $cities, $st, idx() ); return $h ? $h['s'] : null; };
check( 'Kennewick, WA -> kennewick-wa', 'kennewick-wa' === $m( array( 'Kennewick' ), 'WA' ) );
check( 'state is case-insensitive', 'kennewick-wa' === $m( array( 'Kennewick' ), 'wa' ) );
check( 'Google\'s "Saint Paul" finds the st-paul-mn page', 'st-paul-mn' === $m( array( 'Saint Paul' ), 'MN' ) );
check( 'an apostrophe city finds its page', 'coeur-dalene-id' === $m( array( "Coeur d'Alene" ), 'ID' ) );
check( 'the state decides between two Portlands', 'portland-me' === $m( array( 'Portland' ), 'ME' ) && 'portland-or' === $m( array( 'Portland' ), 'OR' ) );
check( 'a city in the wrong state has no page', null === $m( array( 'Kennewick' ), 'OR' ) );
check( 'falls through to the next name (neighbourhood first, then the city)', 'kennewick-wa' === $m( array( 'Southridge', 'Kennewick' ), 'WA' ) );
check( 'no city, no page', null === $m( array(), 'WA' ) );
$tax = array( array( 'n' => 'San Jose', 'u' => 'https://example.com/open-houses-san-jose/', 's' => 'open-houses-san-jose' ) );
$h   = dos_city_search_match_city( array( 'San Jose' ), 'CA', $tax );
check( 'a taxonomy site (labels without state) still matches by name', $h && 'open-houses-san-jose' === $h['s'] );

echo "\n--- typed text ---\n";
check( 'full address with ZIP', array( 'Kennewick', 'WA' ) === dos_city_search_parse_typed( '12 Oak St, Kennewick, WA 99336' ) );
check( 'with ", USA" on the end', array( 'Kennewick', 'WA' ) === dos_city_search_parse_typed( '12 Oak St, Kennewick, WA 99336, USA' ) );
check( '"Kennewick WA"', array( 'Kennewick', 'WA' ) === dos_city_search_parse_typed( 'Kennewick WA' ) );
check( 'no state: nothing', null === dos_city_search_parse_typed( '12 Oak St' ) );

echo "\n--- cleaning the request ---\n";
$p = dos_city_search_clean_lookup(
	array(
		'q'        => '12 oak',
		'cities'   => array( 'Kennewick', 'Kennewick', array( 'x' ), '<b>Finley</b>' ),
		'state'    => 'wa',
		'zip'      => '99336',
		'lat'      => '46.2',
		'lng'      => '999',
		'place_id' => 'ChIJ"bad',
		'ref'      => 'https://google.com/',
		'extra'    => 'dropped',
	)
);
check( 'cities de-duplicated, tags stripped, non-strings dropped', array( 'Kennewick', 'Finley' ) === $p['cities'], json_encode( $p['cities'] ) );
check( 'state upper-cased and checked', 'WA' === $p['state'] );
check( 'an out-of-range longitude is dropped, latitude kept', 46.2 === $p['lat'] && null === $p['lng'] );
check( 'place_id keeps only its own characters', 'ChIJbad' === $p['place_id'] );
check( 'unknown keys never reach the row', ! isset( $p['extra'] ) );
check( 'a made-up state is dropped', '' === dos_city_search_clean_lookup( array( 'state' => 'ZZ' ) )['state'] );
$p = dos_city_search_clean_lookup( array( 'q' => '12 Oak St, Kennewick, WA 99336' ) );
check( 'typed without a suggestion: city and state read from the text', array( 'Kennewick' ) === $p['cities'] && 'WA' === $p['state'] );

echo "\n--- the lookup endpoint and the log ---\n";
cs_reset();
cs_set( array() );
$GLOBALS['transients'][ DOS_CITY_SEARCH_TRANSIENT ] = idx();
$GLOBALS['wpdb']->inserted = array();
$GLOBALS['scheduled']      = array();
$_SERVER['REMOTE_ADDR']    = '203.0.113.9';
$res = dos_city_search_rest_lookup( new Stub_Request( array( 'q' => '12 oak', 'place_id' => 'abc', 'address' => '12 Oak St, Kennewick, WA 99336, USA', 'cities' => array( 'Kennewick' ), 'state' => 'WA', 'lat' => 46.2, 'lng' => -119.1 ) ) );
check( 'answers with the city page', true === $res->data['matched'] && 'https://example.com/kennewick-wa/' === $res->data['url'] && 'Kennewick, WA' === $res->data['label'] );
check( 'the answer is never cached', 'no-store' === $res->headers['Cache-Control'] );
$ins = $GLOBALS['wpdb']->inserted[0] ?? null;
check( 'one row logged, to wp_dos_city_searches', $ins && 'wp_dos_city_searches' === $ins[0] );
check( 'the row holds the address, city, state, page and a place ID', $ins && '12 Oak St, Kennewick, WA 99336, USA' === $ins[1]['address'] && 'Kennewick' === $ins[1]['city'] && 1 === $ins[1]['matched'] && 'abc' === $ins[1]['place_id'] && 'places' === $ins[1]['address_source'] );
check( 'coordinates are written as numbers', $ins && 46.2 === $ins[1]['lat'] && '%f' === end( $ins[2] ) );
check( 'matched is written as a number', $ins && '%d' === $ins[2][11] );
check( 'the IP is never stored, only a 16-character hash', $ins && 16 === strlen( $ins[1]['visitor'] ) && false === strpos( json_encode( $ins[1] ), '203.0.113.9' ) );
check( 'the table was created before the first write', ! empty( $GLOBALS['ddl'] ) && DOS_CITY_SEARCH_DB_VERSION === $GLOBALS['options'][ DOS_CITY_SEARCH_DB_OPTION ] );
check( 'no server key: no Geocoding re-read scheduled', empty( $GLOBALS['scheduled'] ) );

$res = dos_city_search_rest_lookup( new Stub_Request( array( 'cities' => array( 'Finley' ), 'state' => 'WA' ) ) );
check( 'a city with no page: matched false, and says which place', false === $res->data['matched'] && 'Finley, WA' === $res->data['place'] );
check( 'and it is logged as unmatched (the report of missing cities)', 0 === end( $GLOBALS['wpdb']->inserted )[1]['matched'] && 'typed' === end( $GLOBALS['wpdb']->inserted )[1]['address_source'] );

cs_set( array( 'google_server_key' => 'SERVERKEY' ) );
$GLOBALS['transients'][ DOS_CITY_SEARCH_TRANSIENT ] = idx();
dos_city_search_rest_lookup( new Stub_Request( array( 'place_id' => 'abc', 'cities' => array( 'Kennewick' ), 'state' => 'WA' ) ) );
check( 'with a server key, the row is queued for a Geocoding re-read', array( 'dos_city_search_geocode_row', array( $GLOBALS['wpdb']->insert_id ) ) === end( $GLOBALS['scheduled'] ) );

cs_set( array( 'log_searches' => 0 ) );
$GLOBALS['transients'][ DOS_CITY_SEARCH_TRANSIENT ] = idx();
$before = count( $GLOBALS['wpdb']->inserted );
$res    = dos_city_search_rest_lookup( new Stub_Request( array( 'cities' => array( 'Kennewick' ), 'state' => 'WA' ) ) );
check( 'logging off: still sends the visitor on, writes nothing', $res->data['matched'] && count( $GLOBALS['wpdb']->inserted ) === $before );

cs_set( array() );
$GLOBALS['transients'][ DOS_CITY_SEARCH_TRANSIENT ] = idx();
$_SERVER['REMOTE_ADDR'] = '198.51.100.1';
$before = count( $GLOBALS['wpdb']->inserted );
for ( $i = 0; $i < DOS_CITY_SEARCH_LOG_LIMIT + 5; $i++ ) {
	$res = dos_city_search_rest_lookup( new Stub_Request( array( 'cities' => array( 'Kennewick' ), 'state' => 'WA' ) ) );
}
check( 'one visitor logs at most the limit per window, and is still sent on', DOS_CITY_SEARCH_LOG_LIMIT === count( $GLOBALS['wpdb']->inserted ) - $before && $res->data['matched'] );

echo "\n--- Geocoding re-read ---\n";
$f = dos_city_search_geocode_fields(
	array(
		'formatted_address'  => '12 Oak St, Kennewick, WA 99336, USA',
		'address_components' => array(
			array( 'long_name' => '12', 'short_name' => '12', 'types' => array( 'street_number' ) ),
			array( 'long_name' => 'Oak Street', 'short_name' => 'Oak St', 'types' => array( 'route' ) ),
			array( 'long_name' => 'Kennewick', 'short_name' => 'Kennewick', 'types' => array( 'locality', 'political' ) ),
			array( 'long_name' => 'Benton County', 'short_name' => 'Benton County', 'types' => array( 'administrative_area_level_2' ) ),
			array( 'long_name' => 'Washington', 'short_name' => 'WA', 'types' => array( 'administrative_area_level_1' ) ),
			array( 'long_name' => '99336', 'short_name' => '99336', 'types' => array( 'postal_code' ) ),
		),
	)
);
check( 'fields come from the Geocoding result', '12 Oak Street' === $f['street'] && 'Kennewick' === $f['city'] && 'Benton County' === $f['county'] && 'WA' === $f['state'] && '99336' === $f['zip'] && 'geocoding' === $f['address_source'] );
$GLOBALS['wpdb']->row     = (object) array( 'id' => 7, 'place_id' => 'abc' );
$GLOBALS['wpdb']->updated = array();
$GLOBALS['http_reply']    = array( 'body' => json_encode( array( 'status' => 'OK', 'results' => array( array( 'formatted_address' => 'X', 'address_components' => array() ) ) ) ) );
cs_set( array( 'google_server_key' => 'SERVERKEY' ) );
dos_city_search_geocode_row( 7 );
check( 'the re-read updates that row', 1 === count( $GLOBALS['wpdb']->updated ) && array( 'id' => 7 ) === $GLOBALS['wpdb']->updated[0][2] );
check( 'it asks the Geocoding API by place_id with the server key', false !== strpos( end( $GLOBALS['http'] ), 'geocode/json' ) && false !== strpos( end( $GLOBALS['http'] ), 'place_id=abc' ) );
$GLOBALS['http_reply']    = array( 'body' => json_encode( array( 'status' => 'REQUEST_DENIED' ) ) );
$GLOBALS['wpdb']->updated = array();
dos_city_search_geocode_row( 7 );
check( 'a refused re-read leaves the row alone', empty( $GLOBALS['wpdb']->updated ) );

echo "\n--- purge ---\n";
$GLOBALS['wpdb']->queries = array();
cs_set( array( 'log_days' => 0 ) );
dos_city_search_purge();
$q = implode( "\n", $GLOBALS['wpdb']->queries );
check( 'coordinates older than 30 days are cleared', false !== strpos( $q, 'SET lat = NULL, lng = NULL' ) );
check( 'Places address text not re-read from Geocoding is cleared after 30 days', false !== strpos( $q, "WHERE address_source = 'places'" ) );
check( 'with no retention set, no rows are deleted', false === strpos( $q, 'DELETE' ) );
$GLOBALS['wpdb']->queries = array();
cs_set( array( 'log_days' => 365 ) );
dos_city_search_purge();
check( 'with a retention period, older rows are deleted', false !== strpos( implode( "\n", $GLOBALS['wpdb']->queries ), 'DELETE FROM wp_dos_city_searches' ) );

echo "\n--- homepage markup ---\n";
cs_reset();
cs_set( array( 'source' => 'slug_state' ) );
$GLOBALS['transients'][ DOS_CITY_SEARCH_TRANSIENT ] = idx();
$html = dos_city_search_markup();
check( 'city mode by default: no address attributes', false === strpos( $html, 'data-mode' ) && false === strpos( $html, 'data-gkey' ) );
cs_set( array( 'source' => 'slug_state', 'mode' => 'address' ) );
$GLOBALS['transients'][ DOS_CITY_SEARCH_TRANSIENT ] = idx();
check( 'address mode without a key stays a city search', false === strpos( dos_city_search_markup(), 'data-mode' ) );
cs_set( array( 'source' => 'slug_state', 'mode' => 'address', 'google_key' => 'BROWSERKEY' ) );
$GLOBALS['transients'][ DOS_CITY_SEARCH_TRANSIENT ] = idx();
$html = dos_city_search_markup();
check( 'address mode with a key: mode, key and lookup URL in the markup', false !== strpos( $html, 'data-mode="address"' ) && false !== strpos( $html, 'data-gkey="BROWSERKEY"' ) && false !== strpos( $html, 'data-lookup="https://example.com/wp-json/dos-city-search/v1/lookup"' ) );
check( 'address copy replaces the city copy', false !== strpos( $html, 'Start typing your address' ) && false !== strpos( $html, esc_html( "What's Your Home Worth?" ) ) );
check( 'the city placeholder rides along for the fallback', false !== strpos( $html, 'data-city-ph="City, State (e.g. Kennewick, WA)"' ) );
check( 'the city list is still inlined, so the fallback works offline', false !== strpos( $html, 'data-cities=' ) );
check( 'the server key never reaches the page', false === strpos( dos_city_search_markup(), 'SERVERKEY' ) );
check( 'the address script carries the Google attribution', false !== strpos( dos_city_search_address_js(), 'Powered by Google' ) );
check( 'the city script stands aside for address boxes and exposes its init', false !== strpos( dos_city_search_js(), "data-mode') === 'address'" ) && false !== strpos( dos_city_search_js(), 'window.dosCitySearchInit = init' ) );

echo "\n--- REST route ---\n";
cs_reset();
cs_set( array() );
dos_city_search_register_lookup_route();
check( 'POST /dos-city-search/v1/lookup is registered and public', 'POST' === ( $GLOBALS['routes']['dos-city-search/v1/lookup']['methods'] ?? '' ) );

echo "\n--- Suggestion area ---\n";
$b = dos_city_search_parse_bounds( '33.70, -118.95, 34.83, -117.65' );
check( 'a map box parses to south, west, north, east', $b && 33.7 === $b['south'] && -118.95 === $b['west'] && 34.83 === $b['north'] && -117.65 === $b['east'] );
check( 'spaces alone separate too', null !== dos_city_search_parse_bounds( '33.7 -118.95 34.83 -117.65' ) );
check( 'empty, short, wordy or flipped boxes are refused', null === dos_city_search_parse_bounds( '' ) && null === dos_city_search_parse_bounds( '33.7, -118.95, 34.83' ) && null === dos_city_search_parse_bounds( 'a, b, c, d' ) && null === dos_city_search_parse_bounds( '34.83, -118.95, 33.7, -117.65' ) );
check( 'the address script restricts to the box and hides other states', false !== strpos( dos_city_search_address_js(), 'req.locationRestriction = cfg.bounds' ) && false !== strpos( dos_city_search_address_js(), 'inStates(' ) );

finish();
