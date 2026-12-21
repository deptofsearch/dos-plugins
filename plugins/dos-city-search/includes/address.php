<?php
/**
 * Address mode: the box takes a street address (Google Places suggestions, US only), works out the
 * city and state, and sends the visitor to that city's page. Every lookup is logged to its own table
 * so the site can see which addresses people search and which cities have no page yet.
 *
 * Google's terms shape what is kept:
 * - place_id may be kept indefinitely.
 * - Latitude and longitude from Google may be kept for 30 days at most; a daily job clears them.
 * - Address text from the Places API has no caching allowance, but the Geocoding API's structured
 *   address may be kept. With a server key set, each logged row is re-read from the Geocoding API
 *   (by place_id, in the background) and the stored address comes from there.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'DOS_CITY_SEARCH_DB_VERSION', '1' );
define( 'DOS_CITY_SEARCH_DB_OPTION', 'dos_city_search_db' );
define( 'DOS_CITY_SEARCH_GEO_DAYS', 30 );
// Lookups logged per visitor (hashed IP) per ten minutes; past it the visitor is still sent on, just not logged.
define( 'DOS_CITY_SEARCH_LOG_LIMIT', 30 );

function dos_city_search_table() {
	global $wpdb;
	return $wpdb->prefix . 'dos_city_searches';
}

/**
 * Whether the box runs in address mode: chosen in the settings and a browser key is set. Without the
 * key it stays a city search, so switching the mode on early breaks nothing.
 */
/** A Google browser key is saved: enough for other plugins' address fields (FSBO's value form), whatever the box's mode. */
function dos_city_search_google_on() {
	return '' !== trim( (string) dos_city_search_settings()['google_key'] );
}

function dos_city_search_address_on() {
	$o = dos_city_search_settings();
	return 'address' === $o['mode'] && '' !== trim( (string) $o['google_key'] );
}

/**
 * Creates or updates the log table. No activation hook fires on updater installs, so this runs from
 * admin_init and before the first write, and costs one get_option() once the table is current.
 */
function dos_city_search_install_table() {
	if ( DOS_CITY_SEARCH_DB_VERSION === get_option( DOS_CITY_SEARCH_DB_OPTION ) ) {
		return;
	}
	global $wpdb;
	if ( ! function_exists( 'dbDelta' ) ) {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	}
	$t       = dos_city_search_table();
	$charset = $wpdb->get_charset_collate();
	dbDelta(
		"CREATE TABLE $t (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		created_at datetime NOT NULL,
		query varchar(255) NOT NULL DEFAULT '',
		address varchar(255) NOT NULL DEFAULT '',
		street varchar(191) NOT NULL DEFAULT '',
		unit varchar(50) NOT NULL DEFAULT '',
		city varchar(100) NOT NULL DEFAULT '',
		county varchar(100) NOT NULL DEFAULT '',
		state varchar(2) NOT NULL DEFAULT '',
		zip varchar(10) NOT NULL DEFAULT '',
		lat decimal(9,6) NULL,
		lng decimal(9,6) NULL,
		place_id varchar(255) NOT NULL DEFAULT '',
		address_source varchar(12) NOT NULL DEFAULT '',
		matched tinyint(1) NOT NULL DEFAULT 0,
		page_url varchar(255) NOT NULL DEFAULT '',
		from_page varchar(255) NOT NULL DEFAULT '',
		referrer varchar(255) NOT NULL DEFAULT '',
		visitor char(16) NOT NULL DEFAULT '',
		PRIMARY KEY  (id),
		KEY created_at (created_at),
		KEY city_state (state,city),
		KEY matched (matched)
		) $charset;"
	);
	update_option( DOS_CITY_SEARCH_DB_OPTION, DOS_CITY_SEARCH_DB_VERSION );
}

/**
 * "Saint John's  Wood" -> "st johns wood": the same folding the browser script does, so a city from
 * Google and a city in the page index compare equal however each was written.
 */
function dos_city_search_norm( $s ) {
	$s = strtolower( remove_accents( html_entity_decode( (string) $s, ENT_QUOTES, 'UTF-8' ) ) );
	$s = preg_replace( array( '/\bsaint\b/', '/\bmount\b/', '/\bfort\b/' ), array( 'st', 'mt', 'ft' ), $s );
	$s = preg_replace( '/[.,\'’]/u', '', $s );
	return trim( preg_replace( '/[\s-]+/', ' ', $s ) );
}

/**
 * "Coeur d'Alene", "ID" -> "coeur-dalene-id": the slug a city page would have.
 */
function dos_city_search_slug_for( $city, $state ) {
	$s = strtolower( remove_accents( $city . ' ' . $state ) );
	$s = preg_replace( '/[.\'’]/u', '', $s );
	return trim( preg_replace( '/[^a-z0-9]+/', '-', $s ), '-' );
}

/**
 * The city page for an address: the first of $cities (most specific name first: locality, then
 * postal town, neighbourhood, township) that has a page in $state. Matches the page slug, then the
 * label ("City, ST", or just "City" on a site whose list comes from City tags). Null when none has one.
 */
function dos_city_search_match_city( array $cities, $state, $index = null ) {
	$index = null === $index ? dos_city_search_get_index() : $index;
	$state = strtoupper( (string) $state );
	if ( ! $index || ! $cities ) {
		return null;
	}

	$by_slug  = array();
	$by_label = array();
	foreach ( $index as $c ) {
		$by_slug[ $c['s'] ]                    = $c;
		$by_label[ dos_city_search_norm( $c['n'] ) ] = $c;
	}

	foreach ( $cities as $city ) {
		$city = trim( (string) $city );
		if ( '' === $city ) {
			continue;
		}
		$keys = array();
		if ( '' !== $state ) {
			// A page slug can't hold "saint": Google says "Saint Paul", the page is st-paul-mn.
			$keys[] = array( $by_slug, dos_city_search_slug_for( $city, $state ) );
			$keys[] = array( $by_slug, dos_city_search_slug_for( dos_city_search_norm( $city ), $state ) );
			$keys[] = array( $by_label, dos_city_search_norm( $city . ', ' . $state ) );
		}
		$keys[] = array( $by_label, dos_city_search_norm( $city ) );
		foreach ( $keys as $k ) {
			if ( isset( $k[0][ $k[1] ] ) ) {
				return $k[0][ $k[1] ];
			}
		}
	}
	return null;
}

/**
 * The ZIP map setting, "90026 = silver-lake" one per line, as array( '90026' => 'silver-lake' ).
 * Lines that aren't a five-digit ZIP and a name are skipped.
 */
function dos_city_search_zip_map( $text = null ) {
	$text = null === $text ? (string) dos_city_search_settings()['zip_map'] : (string) $text;
	$out  = array();
	foreach ( preg_split( '/\r\n|\r|\n/', $text ) as $line ) {
		if ( preg_match( '/^\s*(\d{5})\s*[=,:\t]\s*(.+?)\s*$/', $line, $m ) ) {
			$out[ $m[1] ] = $m[2];
		}
	}
	return $out;
}

/**
 * The page a ZIP is mapped to: the map's value matched against the index by slug, then by label
 * ("silver-lake" finds the page slugged silver-lake or silver-lake-california, or labelled Silver Lake).
 */
function dos_city_search_match_zip( $zip, $index = null ) {
	$map = dos_city_search_zip_map();
	$zip = substr( (string) $zip, 0, 5 );
	if ( ! isset( $map[ $zip ] ) ) {
		return null;
	}
	$index = null === $index ? dos_city_search_get_index() : $index;
	$want  = $map[ $zip ];
	$slug  = trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( remove_accents( $want ) ) ), '-' );
	$label = dos_city_search_norm( $want );
	foreach ( (array) $index as $c ) {
		if ( $c['s'] === $slug ) {
			return $c;
		}
	}
	foreach ( (array) $index as $c ) {
		if ( 0 === strpos( $c['s'], $slug . '-' ) || dos_city_search_norm( $c['n'] ) === $label ) {
			return $c;
		}
	}
	return null;
}

/**
 * "south, west, north, east" -> array of floats, or null when it isn't a valid box.
 */
function dos_city_search_parse_bounds( $text ) {
	$n = preg_split( '/[\s,]+/', trim( (string) $text ), -1, PREG_SPLIT_NO_EMPTY );
	if ( 4 !== count( $n ) ) {
		return null;
	}
	foreach ( $n as $v ) {
		if ( ! is_numeric( $v ) ) {
			return null;
		}
	}
	$b = array(
		'south' => round( (float) $n[0], 4 ),
		'west'  => round( (float) $n[1], 4 ),
		'north' => round( (float) $n[2], 4 ),
		'east'  => round( (float) $n[3], 4 ),
	);
	if ( $b['south'] < -90 || $b['north'] > 90 || $b['south'] >= $b['north'] || $b['west'] < -180 || $b['east'] > 180 || $b['west'] >= $b['east'] ) {
		return null;
	}
	return $b;
}

/** The states pages may be matched in (the "Only these states" setting), upper case. Empty: any. */
function dos_city_search_allowed_states() {
	$out = array();
	foreach ( preg_split( '/[\s,]+/', strtolower( (string) dos_city_search_settings()['states'] ), -1, PREG_SPLIT_NO_EMPTY ) as $st ) {
		if ( in_array( $st, dos_city_search_states(), true ) ) {
			$out[] = strtoupper( $st );
		}
	}
	return $out;
}

/** False when the site only serves some states and this address is known to be in another. */
function dos_city_search_state_ok( $state ) {
	$allowed = dos_city_search_allowed_states();
	return ! $allowed || '' === (string) $state || in_array( strtoupper( (string) $state ), $allowed, true );
}

/**
 * The page a cleaned lookup goes to, or null.
 *
 * City first (the default, as before 2.2.0): locality, then postal town, neighbourhood, township.
 * Neighbourhood first: for a city whose pages are its neighbourhoods (Los Angeles: Google's
 * locality is "Los Angeles" for Silver Lake and Sherman Oaks alike), the neighbourhood and
 * sublocality Google named, then the ZIP map, then the city. A separately incorporated city
 * (Santa Monica) has no neighbourhood page, so it still lands on its own page.
 */
function dos_city_search_route( array $p, $index = null ) {
	if ( ! dos_city_search_state_ok( $p['state'] ) ) {
		return null;
	}
	$index = null === $index ? dos_city_search_get_index() : $index;
	if ( 'neighborhood' !== dos_city_search_settings()['match_order'] ) {
		return dos_city_search_match_city( $p['cities'], $p['state'], $index );
	}
	$parts = isset( $p['parts'] ) ? $p['parts'] : array();
	$fine  = array_values( array_filter( array( $parts['neighborhood'] ?? '', $parts['sublocality'] ?? '' ) ) );
	$hit   = $fine ? dos_city_search_match_city( $fine, $p['state'], $index ) : null;
	if ( ! $hit && '' !== $p['zip'] ) {
		$hit = dos_city_search_match_zip( $p['zip'], $index );
	}
	return $hit ? $hit : dos_city_search_match_city( $p['cities'], $p['state'], $index );
}

/**
 * Where a picked street address goes when "On a street address" is set to a form: that page's
 * URL, or '' to send it to its city page as usual.
 */
function dos_city_search_street_url() {
	$o = dos_city_search_settings();
	$u = trim( (string) $o['street_url'] );
	if ( 'form' !== $o['on_street'] || '' === $u ) {
		return '';
	}
	return '/' === $u[0] ? home_url( $u ) : $u;
}

/**
 * Best guess at city and state from text typed without picking a suggestion:
 * "12 Oak St, Kennewick, WA 99336" or "Kennewick WA" -> array( 'Kennewick', 'WA' ). Null if no state code ends it.
 */
function dos_city_search_parse_typed( $q ) {
	$q      = trim( preg_replace( '/\s*,?\s*(usa|united states)$/i', '', trim( (string) $q ) ) );
	$states = implode( '|', dos_city_search_states() );
	if ( ! preg_match( '/(?:^|,)\s*([^,]+?)[\s,]+(' . $states . ')\.?(?:\s+\d{5}(?:-\d{4})?)?$/i', $q, $m ) ) {
		return null;
	}
	// "12 Oak St Kennewick" with no comma: the city is whatever words follow the street number run.
	$city = trim( $m[1] );
	return array( $city, strtoupper( $m[2] ) );
}

/**
 * Cleans what the browser sent. Every field is optional; anything unexpected is dropped.
 */
function dos_city_search_clean_lookup( array $in ) {
	$s   = function ( $k, $len ) use ( $in ) {
		return isset( $in[ $k ] ) && is_scalar( $in[ $k ] ) ? mb_substr( sanitize_text_field( (string) $in[ $k ] ), 0, $len ) : '';
	};
	$num = function ( $k, $lim ) use ( $in ) {
		if ( ! isset( $in[ $k ] ) || ! is_numeric( $in[ $k ] ) ) {
			return null;
		}
		$v = round( (float) $in[ $k ], 6 );
		return abs( $v ) <= $lim ? $v : null;
	};

	$cities = array();
	foreach ( isset( $in['cities'] ) && is_array( $in['cities'] ) ? array_slice( $in['cities'], 0, 5 ) : array() as $c ) {
		$c = is_scalar( $c ) ? mb_substr( sanitize_text_field( (string) $c ), 0, 100 ) : '';
		if ( '' !== $c && ! in_array( $c, $cities, true ) ) {
			$cities[] = $c;
		}
	}

	// 2.2.0 browsers say which name is which; older ones only send the list above.
	$parts = array();
	$raw   = isset( $in['parts'] ) && is_array( $in['parts'] ) ? $in['parts'] : array();
	foreach ( array( 'locality', 'postal_town', 'sublocality', 'neighborhood', 'township' ) as $k ) {
		$parts[ $k ] = isset( $raw[ $k ] ) && is_scalar( $raw[ $k ] ) ? mb_substr( sanitize_text_field( (string) $raw[ $k ] ), 0, 100 ) : '';
	}

	$state = strtoupper( $s( 'state', 2 ) );
	$state = in_array( strtolower( $state ), dos_city_search_states(), true ) ? $state : '';
	$zip   = preg_match( '/^\d{5}(-\d{4})?$/', $s( 'zip', 10 ) ) ? $s( 'zip', 10 ) : '';

	$out = array(
		'query'    => $s( 'q', 255 ),
		'address'  => $s( 'address', 255 ),
		'street'   => $s( 'street', 191 ),
		'unit'     => $s( 'unit', 50 ),
		'cities'   => $cities,
		'parts'    => $parts,
		'county'   => $s( 'county', 100 ),
		'state'    => $state,
		'zip'      => $zip,
		'lat'      => $num( 'lat', 90 ),
		'lng'      => $num( 'lng', 180 ),
		'place_id' => preg_replace( '/[^A-Za-z0-9_-]/', '', $s( 'place_id', 255 ) ),
		'page'     => $s( 'page', 255 ),
		'referrer' => isset( $in['ref'] ) && is_string( $in['ref'] ) ? mb_substr( esc_url_raw( $in['ref'] ), 0, 255 ) : '',
	);

	// Typed and submitted without a suggestion (or Google unavailable): read city and state from the text.
	if ( ! $out['cities'] && '' === $out['place_id'] ) {
		$typed = dos_city_search_parse_typed( $out['query'] );
		if ( $typed ) {
			$out['cities'] = array( $typed[0] );
			$out['state']  = $typed[1];
		}
		// "..., Los Angeles, CA 90026": the ZIP is what the ZIP map routes on.
		if ( '' === $out['zip'] && preg_match( '/\b(\d{5})(?:-\d{4})?\s*(?:,?\s*(?:usa|united states))?\s*$/i', $out['query'], $m ) ) {
			$out['zip'] = $m[1];
		}
	}
	return $out;
}

/**
 * A short, salted hash of the visitor's IP: enough to rate-limit and count repeat visitors, never
 * the address itself.
 */
function dos_city_search_visitor() {
	$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : '';
	return substr( hash( 'sha256', $ip . wp_salt( 'nonce' ) ), 0, 16 );
}

/**
 * Whether this visitor is still under the logging limit for the current ten-minute window.
 */
function dos_city_search_under_limit( $visitor ) {
	$key = 'dos_cs_rl_' . $visitor;
	$n   = (int) get_transient( $key );
	if ( $n >= DOS_CITY_SEARCH_LOG_LIMIT ) {
		return false;
	}
	set_transient( $key, $n + 1, 10 * MINUTE_IN_SECONDS );
	return true;
}

/**
 * Writes one lookup to the log. Returns the row id, or 0 when nothing was written.
 */
function dos_city_search_log( array $p, $hit ) {
	if ( ! dos_city_search_settings()['log_searches'] ) {
		return 0;
	}
	$visitor = dos_city_search_visitor();
	if ( ! dos_city_search_under_limit( $visitor ) ) {
		return 0;
	}
	dos_city_search_install_table();

	global $wpdb;
	$row = array(
		'created_at'     => gmdate( 'Y-m-d H:i:s' ),
		'query'          => $p['query'],
		'address'        => $p['address'],
		'street'         => $p['street'],
		'unit'           => $p['unit'],
		'city'           => (string) ( $p['cities'][0] ?? '' ),
		'county'         => $p['county'],
		'state'          => $p['state'],
		'zip'            => $p['zip'],
		'place_id'       => $p['place_id'],
		'address_source' => '' !== $p['place_id'] ? 'places' : 'typed',
		'matched'        => $hit ? 1 : 0,
		'page_url'       => $hit ? mb_substr( $hit['u'], 0, 255 ) : '',
		'from_page'      => $p['page'],
		'referrer'       => $p['referrer'],
		'visitor'        => $visitor,
	);
	$fmt = array_fill( 0, count( $row ), '%s' );
	$fmt[11] = '%d'; // matched
	if ( null !== $p['lat'] && null !== $p['lng'] ) {
		$row['lat'] = $p['lat'];
		$row['lng'] = $p['lng'];
		$fmt[]      = '%f';
		$fmt[]      = '%f';
	}
	if ( ! $wpdb->insert( dos_city_search_table(), $row, $fmt ) ) {
		return 0;
	}
	$id = (int) $wpdb->insert_id;

	if ( '' !== $p['place_id'] && '' !== trim( (string) dos_city_search_settings()['google_server_key'] ) ) {
		wp_schedule_single_event( time(), 'dos_city_search_geocode_row', array( $id ) );
	}
	return $id;
}

/**
 * Background: re-reads a logged row's address from the Geocoding API by place_id, so the address
 * kept is one Google's terms allow keeping. A failure leaves the row as it was.
 */
function dos_city_search_geocode_row( $id ) {
	global $wpdb;
	$key = trim( (string) dos_city_search_settings()['google_server_key'] );
	$t   = dos_city_search_table();
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, place_id FROM $t WHERE id = %d", $id ) );
	if ( '' === $key || ! $row || '' === $row->place_id ) {
		return;
	}
	$res = wp_remote_get(
		add_query_arg(
			array(
				'place_id' => rawurlencode( $row->place_id ),
				'key'      => rawurlencode( $key ),
			),
			'https://maps.googleapis.com/maps/api/geocode/json'
		),
		array( 'timeout' => 8 )
	);
	if ( is_wp_error( $res ) ) {
		return;
	}
	$body = json_decode( (string) wp_remote_retrieve_body( $res ), true );
	if ( ! is_array( $body ) || 'OK' !== ( $body['status'] ?? '' ) || empty( $body['results'][0] ) ) {
		return;
	}
	$wpdb->update( $t, dos_city_search_geocode_fields( $body['results'][0] ), array( 'id' => (int) $id ) );
}

/**
 * Geocoding API result -> the log columns it replaces.
 */
function dos_city_search_geocode_fields( array $r ) {
	$c = array();
	foreach ( (array) ( $r['address_components'] ?? array() ) as $a ) {
		foreach ( (array) ( $a['types'] ?? array() ) as $type ) {
			if ( ! isset( $c[ $type ] ) ) {
				$c[ $type ] = $a;
			}
		}
	}
	$long  = function ( $t ) use ( $c ) { return isset( $c[ $t ] ) ? (string) $c[ $t ]['long_name'] : ''; };
	$short = function ( $t ) use ( $c ) { return isset( $c[ $t ] ) ? (string) $c[ $t ]['short_name'] : ''; };
	$city  = $long( 'locality' ) ?: ( $long( 'postal_town' ) ?: ( $long( 'sublocality_level_1' ) ?: $long( 'neighborhood' ) ) );

	return array(
		'address'        => mb_substr( (string) ( $r['formatted_address'] ?? '' ), 0, 255 ),
		'street'         => mb_substr( trim( $short( 'street_number' ) . ' ' . $long( 'route' ) ), 0, 191 ),
		'unit'           => mb_substr( $short( 'subpremise' ), 0, 50 ),
		'city'           => mb_substr( $city, 0, 100 ),
		'county'         => mb_substr( $long( 'administrative_area_level_2' ), 0, 100 ),
		'state'          => mb_substr( $short( 'administrative_area_level_1' ), 0, 2 ),
		'zip'            => mb_substr( $short( 'postal_code' ), 0, 10 ),
		'address_source' => 'geocoding',
	);
}

/**
 * Daily: clears coordinates older than Google allows, and, when a retention period is set, deletes
 * rows past it.
 */
function dos_city_search_purge() {
	global $wpdb;
	if ( DOS_CITY_SEARCH_DB_VERSION !== get_option( DOS_CITY_SEARCH_DB_OPTION ) ) {
		return;
	}
	$t = dos_city_search_table();
	$wpdb->query( $wpdb->prepare( "UPDATE $t SET lat = NULL, lng = NULL WHERE lat IS NOT NULL AND created_at < %s", gmdate( 'Y-m-d H:i:s', time() - DOS_CITY_SEARCH_GEO_DAYS * DAY_IN_SECONDS ) ) );
	// Typed-in rows never came from Google; Places rows the Geocoding API never re-read hold Places text, which isn't kept past 30 days either.
	$wpdb->query( $wpdb->prepare( "UPDATE $t SET address = '', street = '', unit = '', zip = '', address_source = 'expired' WHERE address_source = 'places' AND created_at < %s", gmdate( 'Y-m-d H:i:s', time() - DOS_CITY_SEARCH_GEO_DAYS * DAY_IN_SECONDS ) ) );
	$days = (int) dos_city_search_settings()['log_days'];
	if ( $days > 0 ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM $t WHERE created_at < %s", gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) );
	}
}

/**
 * POST /dos-city-search/v1/lookup: where an address should go, logged on the way.
 */
function dos_city_search_rest_lookup( $req ) {
	$p   = dos_city_search_clean_lookup( (array) $req->get_json_params() );
	$hit = dos_city_search_route( $p );
	dos_city_search_log( $p, $hit );

	$place = $p['cities'] ? $p['cities'][0] . ( '' !== $p['state'] ? ', ' . $p['state'] : '' ) : '';
	$out   = array(
		'matched' => (bool) $hit,
		'url'     => $hit ? $hit['u'] : '',
		'label'   => $hit ? $hit['n'] : '',
		'place'   => $place,
	);
	// A street address picked from Google goes to the form (the browser carries the address over in
	// sessionStorage, never in the URL). The log still records the page it would have gone to.
	$form = dos_city_search_street_url();
	if ( '' !== $form && '' !== $p['street'] && '' !== $p['place_id'] && dos_city_search_state_ok( $p['state'] ) ) {
		$out['url']     = esc_url_raw( $form );
		$out['handoff'] = true;
	}
	$res = new WP_REST_Response( $out );
	$res->header( 'Cache-Control', 'no-store' );
	return $res;
}

function dos_city_search_register_address() {
	add_action( 'rest_api_init', 'dos_city_search_register_lookup_route' );
	add_action( 'dos_city_search_geocode_row', 'dos_city_search_geocode_row' );
	add_action( 'dos_city_search_purge', 'dos_city_search_purge' );
	add_action( 'init', 'dos_city_search_schedule_purge' );
	add_action( 'admin_init', 'dos_city_search_install_table' );
	add_action( 'admin_init', 'dos_city_search_privacy_text' );
}

function dos_city_search_register_lookup_route() {
	register_rest_route(
		'dos-city-search/v1',
		'/lookup',
		array(
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => 'dos_city_search_rest_lookup',
		)
	);
}

function dos_city_search_schedule_purge() {
	if ( ! wp_next_scheduled( 'dos_city_search_purge' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'dos_city_search_purge' );
	}
}

/**
 * Suggested wording for the site's privacy policy (Settings → Privacy shows it to the admin).
 */
function dos_city_search_privacy_text() {
	if ( ! function_exists( 'wp_add_privacy_policy_content' ) || ! dos_city_search_settings()['log_searches'] ) {
		return;
	}
	wp_add_privacy_policy_content(
		'DoS - City Search',
		'<p>When you search for an address on our homepage, we record the address, the city and state it is in, the page you were sent to, the time, and a one-way code made from your IP address (not the IP address itself). We use this to send you to the right page and to decide which cities to cover next. Address suggestions are provided by Google; what you type is sent to Google to fetch them, under Google\'s privacy policy.</p>'
	);
}

/**
 * Admin report numbers: totals, unmatched cities (where a page is missing) and the latest rows.
 */
function dos_city_search_log_report( $limit = 50 ) {
	global $wpdb;
	if ( DOS_CITY_SEARCH_DB_VERSION !== get_option( DOS_CITY_SEARCH_DB_OPTION ) ) {
		return null;
	}
	$t    = dos_city_search_table();
	$since = function ( $days ) { return gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ); };
	return array(
		'day'       => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $t WHERE created_at >= %s", $since( 1 ) ) ),
		'week'      => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $t WHERE created_at >= %s", $since( 7 ) ) ),
		'month'     => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $t WHERE created_at >= %s", $since( 30 ) ) ),
		'unmatched' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $t WHERE matched = 0 AND created_at >= %s", $since( 30 ) ) ),
		'missing'   => $wpdb->get_results( $wpdb->prepare( "SELECT city, state, COUNT(*) AS n FROM $t WHERE matched = 0 AND city <> '' AND created_at >= %s GROUP BY state, city ORDER BY n DESC LIMIT 25", $since( 90 ) ) ),
		'top'       => $wpdb->get_results( $wpdb->prepare( "SELECT city, state, COUNT(*) AS n FROM $t WHERE matched = 1 AND created_at >= %s GROUP BY state, city ORDER BY n DESC LIMIT 25", $since( 30 ) ) ),
		'latest'    => $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $t ORDER BY id DESC LIMIT %d", $limit ) ),
	);
}

/**
 * The CSV export's header and rows, newest first.
 */
function dos_city_search_csv_rows( $days = 0 ) {
	global $wpdb;
	$t    = dos_city_search_table();
	$cols = array( 'id', 'created_at', 'query', 'address', 'street', 'unit', 'city', 'county', 'state', 'zip', 'lat', 'lng', 'place_id', 'address_source', 'matched', 'page_url', 'from_page', 'referrer', 'visitor' );
	$sql  = 'SELECT ' . implode( ', ', $cols ) . " FROM $t";
	$sql .= $days > 0 ? $wpdb->prepare( ' WHERE created_at >= %s', gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) : '';
	$sql .= ' ORDER BY id DESC';
	return array( $cols, (array) $wpdb->get_results( $sql, ARRAY_A ) );
}

/**
 * Browser script for address mode. Loaded alongside the city script; a box in address mode that
 * can't reach Google (no network, bad key, blocked) falls back to the city search.
 */
function dos_city_search_address_js() {
	return <<<'JS'
(function () {
  var gload = null, boxes = [];
  var TYPES = ['street_address', 'premise', 'subpremise', 'locality', 'postal_code'];
  var STREET = ['street_address', 'premise', 'subpremise'];
  var HANDOFF = 'dosCitySearchAddress';
  var cfg = window.dosCitySearchCfg || {};

  function esc(s) {
    return String(s).replace(/[&<>"]/g, function (ch) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[ch]; });
  }
  // "123 Main St, Alhambra, CA, USA": hide places in states the site doesn't serve.
  var stateRe = cfg.states && cfg.states.length ? new RegExp(', (' + cfg.states.join('|') + ')( \\d{5})?, USA$') : null;
  function inStates(text) { return !stateRe || stateRe.test(String(text || '')); }
  function slugGuess(s) {
    return s.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '')
      .replace(/[.'’]/g, '').replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
  }
  function loadGoogle(key) {
    if (!gload) {
      gload = new Promise(function (res, rej) {
        if (window.google && google.maps && google.maps.importLibrary) { res(); return; }
        var cb = 'dosCsGoogle' + Date.now();
        window[cb] = function () { res(); };
        var s = document.createElement('script');
        s.async = true;
        s.src = 'https://maps.googleapis.com/maps/api/js?key=' + encodeURIComponent(key) + '&v=weekly&loading=async&libraries=places&callback=' + cb;
        s.onerror = function () { rej(new Error('load')); };
        document.head.appendChild(s);
        setTimeout(function () { rej(new Error('timeout')); }, 6000);
      }).then(function () { return google.maps.importLibrary('places'); });
    }
    return gload;
  }
  // A bad or restricted key: Google calls this instead of failing a request.
  window.gm_authFailure = function () { boxes.slice().forEach(function (b) { b.fallback(); }); };

  // The parts of a picked place. `parts` says which name is which, so the server can try the
  // neighbourhood before the city; `cities` is the same names as a list, for older servers.
  function fromPlace(place, id, typed) {
    var c = {};
    (place.addressComponents || []).forEach(function (a) { (a.types || []).forEach(function (t) { if (!(t in c)) c[t] = a; }); });
    function L(t) { return c[t] ? c[t].longText : ''; }
    function S(t) { return c[t] ? c[t].shortText : ''; }
    var parts = {
      locality: L('locality'), postal_town: L('postal_town'), sublocality: L('sublocality_level_1') || L('sublocality'),
      neighborhood: L('neighborhood'), township: L('administrative_area_level_3')
    };
    var cities = [parts.locality, parts.postal_town, parts.sublocality, parts.neighborhood, parts.township]
      .filter(function (v, i, a) { return v && a.indexOf(v) === i; });
    // The mailing city ("North Hollywood") from the formatted address: Google's locality there is
    // "Los Angeles", but forms and property lookups expect the postal name.
    var fa = (place.formattedAddress || '').split(', '), postal = '';
    for (var i = 1; i < fa.length; i++) { if (/^[A-Z]{2} \d{5}/.test(fa[i])) { postal = fa[i - 1]; break; } }
    var loc = place.location;
    return {
      q: typed, place_id: id, address: place.formattedAddress || '',
      street: [S('street_number'), L('route')].filter(Boolean).join(' '), unit: S('subpremise'),
      city: cities[0] || '', postal_city: postal || cities[0] || '', cities: cities, parts: parts,
      county: L('administrative_area_level_2'), state: S('administrative_area_level_1'), zip: S('postal_code'),
      lat: loc ? loc.lat() : '', lng: loc ? loc.lng() : ''
    };
  }

  // Google suggestions on one input, painted into `ul`.
  // o: { key, max, types, onStart(), onPick(data), onFail() }. Returns { pickFirst(), busy(), dead() }.
  function suggestions(input, ul, o) {
    var results = [], active = -1, seq = 0, timer = null, token = null, busy = false, dead = false, typed = '';
    var box = { fallback: fail };
    boxes.push(box);

    function fail() {
      if (dead) return;
      dead = true;
      boxes.splice(boxes.indexOf(box), 1);
      close();
      if (o.onFail) o.onFail();
    }
    function close() {
      ul.hidden = true;
      input.setAttribute('aria-expanded', 'false');
      input.removeAttribute('aria-activedescendant');
      active = -1;
    }
    function paint() {
      if (!results.length) { close(); return; }
      ul.innerHTML = results.map(function (s, i) {
        var p = s.placePrediction;
        var main = p.mainText ? p.mainText.text : p.text.text, sub = p.secondaryText ? p.secondaryText.text : '';
        return '<li role="option" data-i="' + i + '" id="' + input.id + '-o' + i + '" aria-selected="' + (i === active) + '"><strong>' + esc(main) + '</strong>' + (sub ? ' <span class="dos-cs-sub">' + esc(sub) + '</span>' : '') + '</li>';
      }).join('') + '<li class="dos-cs-attr" role="presentation" aria-hidden="true">Powered by Google</li>';
      ul.hidden = false;
      input.setAttribute('aria-expanded', 'true');
      if (active >= 0) input.setAttribute('aria-activedescendant', input.id + '-o' + active);
      else input.removeAttribute('aria-activedescendant');
    }
    function suggest() {
      if (dead) return;
      var q = input.value.trim(), my = ++seq;
      typed = input.value;
      if (q.length < 3) { results = []; paint(); return; }
      loadGoogle(o.key).then(function (l) {
        if (!token) token = new l.AutocompleteSessionToken();
        var req = { input: q, sessionToken: token, includedRegionCodes: ['us'], includedPrimaryTypes: o.types || TYPES };
        // The site's area: Google suggests nothing outside the box.
        if (cfg.bounds) req.locationRestriction = cfg.bounds;
        return l.AutocompleteSuggestion.fetchAutocompleteSuggestions(req);
      }).then(function (r) {
        if (my !== seq || dead) return;
        results = (r.suggestions || []).filter(function (s) { return s.placePrediction && inStates(s.placePrediction.text.text); }).slice(0, o.max || 5);
        active = -1;
        paint();
      }).catch(function () { if (my === seq) fail(); });
    }
    function pick(s) {
      if (busy) return;
      var p = s.placePrediction;
      input.value = p.text.text;
      close();
      busy = true;
      if (o.onStart) o.onStart();
      var place = p.toPlace();
      place.fetchFields({ fields: ['addressComponents', 'formattedAddress', 'location'] })
        .then(function () { token = null; busy = false; o.onPick(fromPlace(place, p.placeId, typed)); })
        .catch(function () { token = null; busy = false; o.onPick({ q: input.value }); });
    }

    input.setAttribute('role', 'combobox');
    input.setAttribute('aria-autocomplete', 'list');
    input.setAttribute('aria-expanded', 'false');
    input.setAttribute('aria-controls', ul.id);
    input.addEventListener('input', function () {
      if (dead) return;
      clearTimeout(timer);
      timer = setTimeout(suggest, 180);
    });
    input.addEventListener('focus', function () { if (!dead) loadGoogle(o.key).catch(fail); });
    input.addEventListener('keydown', function (e) {
      if (dead) return;
      if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        if (!results.length) return;
        e.preventDefault();
        active = e.key === 'ArrowDown' ? (active + 1) % results.length : (active <= 0 ? results.length - 1 : active - 1);
        paint();
      } else if (e.key === 'Escape') {
        close();
      } else if (e.key === 'Enter' && !ul.hidden && results.length) {
        // Enter on an open list picks, it doesn't submit the form underneath.
        e.preventDefault();
        pick(results[active >= 0 ? active : 0]);
      }
    });
    ul.addEventListener('mousedown', function (e) {
      if (dead) return;
      var li = e.target.closest('li[data-i]');
      if (!li) return;
      e.preventDefault();
      pick(results[+li.getAttribute('data-i')]);
    });
    input.addEventListener('blur', function () { setTimeout(close, 150); });

    return {
      pickFirst: function () { if (!results.length) return false; pick(results[active >= 0 ? active : 0]); return true; },
      busy: function () { return busy; },
      dead: function () { return dead; }
    };
  }

  // Tell the page an address was picked. A listener that calls preventDefault() takes it over.
  function announce(el, data) {
    var ev;
    try { ev = new CustomEvent('dos-city-search:place', { bubbles: true, cancelable: true, detail: data }); } catch (x) { return true; }
    return el.dispatchEvent(ev);
  }

  // Carry a street address to the form page without putting it in the URL.
  function stash(d) {
    try {
      sessionStorage.setItem(HANDOFF, JSON.stringify({ street: d.street, unit: d.unit, city: d.postal_city || d.city, state: d.state, zip: d.zip, place_id: d.place_id, at: Date.now() }));
    } catch (x) { /* private mode: the form just starts empty */ }
  }

  function init(sec) {
    var key = sec.getAttribute('data-gkey'), lookup = sec.getAttribute('data-lookup');
    var home = sec.getAttribute('data-home'), browse = sec.getAttribute('data-browse');
    var bySlug = sec.getAttribute('data-source') === 'slug_state';
    var max = Math.min(parseInt(sec.getAttribute('data-max'), 10) || 5, 8);
    var form = sec.querySelector('form'), input = sec.querySelector('input');
    var ul = sec.querySelector('.dos-cs-list'), msg = sec.querySelector('.dos-cs-msg');
    var busy = false, dead = false;

    // Back to the plain city search: a fresh copy of the form drops this script's listeners.
    function fallback() {
      if (dead) return;
      dead = true;
      var fresh = form.cloneNode(true);
      var inp = fresh.querySelector('input');
      inp.value = '';
      inp.placeholder = sec.getAttribute('data-city-ph') || inp.placeholder;
      fresh.querySelector('.dos-cs-list').hidden = true;
      form.parentNode.replaceChild(fresh, form);
      sec.removeAttribute('data-mode');
      msg.textContent = '';
      if (window.dosCitySearchInit) window.dosCitySearchInit(sec);
    }

    function send(data) {
      busy = true;
      msg.textContent = 'Finding your city…';
      data.page = location.pathname;
      data.ref = (document.referrer || '').slice(0, 255);
      fetch(lookup, { method: 'POST', credentials: 'omit', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(data) })
        .then(function (r) { if (!r.ok) throw new Error(r.status); return r.json(); })
        .then(function (r) {
          if (r.url) {
            if (r.handoff) { stash(data); msg.textContent = 'One moment…'; } else msg.textContent = 'Opening ' + r.label + '…';
            window.location.href = r.url;
            return;
          }
          busy = false;
          msg.innerHTML = (r.place ? 'We don’t have a page for ' + esc(r.place) + ' yet.' : 'Please pick your address from the list.') +
            (browse ? ' <a href="' + esc(browse) + '">See every city</a>.' : '');
        })
        .catch(function () {
          busy = false;
          // The lookup failed: on a site whose pages are named city-st, the page it would have is a good guess.
          var city = (data.cities || [])[0], st = data.state;
          if (bySlug && city && st) window.location.href = home.replace(/\/?$/, '/') + slugGuess(city + ' ' + st) + '/';
          else msg.textContent = 'Something went wrong. Please try again.';
        });
    }

    var sb = suggestions(input, ul, {
      key: key, max: max,
      onStart: function () { msg.textContent = 'Finding your city…'; },
      onPick: function (d) {
        if (d.place_id && !announce(form, d)) { msg.textContent = ''; return; }
        send(d);
      },
      onFail: fallback
    });

    input.addEventListener('input', function () { if (!dead) msg.textContent = ''; });
    form.addEventListener('submit', function (e) {
      if (dead) return;
      e.preventDefault();
      if (busy || sb.busy()) return;
      if (sb.pickFirst()) return;
      var q = input.value.trim();
      if (!q) { input.focus(); return; }
      send({ q: q });
    });
  }

  // For other plugins: Google address suggestions on any text input, with the same key, loading,
  // billing session and quiet fallback as the box. onPlace(data) gets { street, unit, city, state,
  // zip, place_id, parts, postal_city ... }; postal_city is the mailing city name to put in a form. Without a key it does nothing and returns null, so the input
  // stays a plain field. Also fires "dos-city-search:place" on the input.
  function attach(input, onPlace, opts) {
    opts = opts || {};
    if (!cfg.key || !input || input.getAttribute('data-dos-cs')) return null;
    if (!input.id) input.id = 'dos-cs-a' + Math.random().toString(36).slice(2, 8);
    input.setAttribute('data-dos-cs', '1');
    var wrap = document.createElement('span');
    wrap.className = 'dos-cs-awrap';
    input.parentNode.insertBefore(wrap, input);
    wrap.appendChild(input);
    var ul = document.createElement('ul');
    ul.id = input.id + '-dcs';
    ul.className = 'dos-cs-alist';
    ul.setAttribute('role', 'listbox');
    ul.hidden = true;
    wrap.appendChild(ul);
    var auto = input.getAttribute('autocomplete');
    input.setAttribute('autocomplete', 'off');
    suggestions(input, ul, {
      key: cfg.key, max: opts.max || 5, types: opts.types || STREET,
      onPick: function (d) { if (d.place_id) { announce(input, d); onPlace(d); } },
      onFail: function () {
        ul.remove();
        if (auto === null) input.removeAttribute('autocomplete'); else input.setAttribute('autocomplete', auto);
        input.removeAttribute('role'); input.removeAttribute('aria-expanded'); input.removeAttribute('aria-controls');
      }
    });
    return { input: input };
  }

  // The address the homepage box handed over, once, if it is under 30 minutes old.
  function takeHandoff() {
    try {
      var v = sessionStorage.getItem(HANDOFF);
      sessionStorage.removeItem(HANDOFF);
      v = v ? JSON.parse(v) : null;
      return v && v.at && Date.now() - v.at < 30 * 60 * 1000 ? v : null;
    } catch (x) { return null; }
  }

  window.dosCitySearch = { attach: attach, takeHandoff: takeHandoff, on: !!cfg.key };
  try { document.dispatchEvent(new CustomEvent('dos-city-search:ready')); } catch (x) { /* old browser */ }

  function boot() { document.querySelectorAll('.dos-city-search[data-mode="address"]').forEach(init); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot); else boot();
})();
JS;
}
