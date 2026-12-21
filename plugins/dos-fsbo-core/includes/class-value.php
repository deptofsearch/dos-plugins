<?php
/**
 * The free home value tool: [fsbo_home_value] and its public REST routes (fsbo/v1/value/*).
 *
 * A visitor types an address and sees a value range and how fast homes sell, with no account. The
 * facts come from one lookup by an outside webhook (an n8n workflow that holds the data provider's key);
 * the range comes from the same webhook. Only when the visitor chooses "List it free" do they give an email,
 * prove it with an emailed 6-digit code, and become a seller with a draft listing already filled in.
 *
 * What lives where:
 * - A visit is a transient (fsbo_val_<id>) tied to the browser by a cookie. It holds the typed address, the
 *   lookup answer, the confirmed facts and the analysis until the code is entered (or 24 hours pass).
 * - Webhook answers for an address are cached (found 30 days, not found 24 hours), never the visitor's edits.
 * - The finished analysis of a listing is private post meta (_fsbo_owner_cma). It is never read by the
 *   public listing page, and only the listing's own author gets it back.
 *
 * Nothing here names a market, a city or a brand: the area comes from the service-area settings.
 *
 * @package FSBO
 */

namespace FSBO;

defined( 'ABSPATH' ) || exit;

final class Value {

	const OPTION_URL    = 'fsbo_value_url';
	const OPTION_SECRET = 'fsbo_value_secret';
	const OWNER_CMA     = '_fsbo_owner_cma';
	const COOKIE        = 'fsbo_vs';
	const SESSION_KEY   = 'fsbo_val_';
	const ADDR_KEY      = 'fsbo_val_addr_';
	const LOCK          = 'fsbo_value_budget';
	/** Property types the tool values; the owner picks one when the lookup can't tell. */
	const PTYPES        = array( 'house', 'condo', 'townhouse', 'multi_family', 'manufactured' );

	public static function hooks() {
		add_shortcode( 'fsbo_home_value', array( __CLASS__, 'render' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'init', array( __CLASS__, 'register_assets' ) );
	}

	public static function register_assets() {
		wp_register_script( 'fsbo-home-value', plugins_url( 'assets/home-value.js', PLUGIN_FILE ), array(), VERSION, array( 'in_footer' => true ) );
		// Needs DoS - City Search's script; enqueued only once City Search has registered it (suggest()).
		wp_register_script( 'fsbo-address-suggest', plugins_url( 'assets/address-suggest.js', PLUGIN_FILE ), array( 'dos-city-search' ), VERSION, array( 'in_footer' => true ) );
	}

	/**
	 * Google address suggestions on this page's address form, when DoS - City Search 2.2.0+ is active
	 * with address mode on. City Search holds the key and the Google code; without it the form stays plain.
	 */
	public static function suggest() {
		if ( function_exists( 'dos_city_search_enqueue_address' ) && dos_city_search_enqueue_address() ) {
			wp_enqueue_script( 'fsbo-address-suggest' );
			return true;
		}
		return false;
	}

	/* ---------- Settings ---------- */

	public static function url() {
		$url = (string) get_option( self::OPTION_URL, '' );
		return 0 === strpos( $url, 'https://' ) ? $url : '';
	}

	/** On only when the webhook, its secret, a non-empty ZIP list and a state are all set. */
	public static function enabled() {
		$area = Fields::service_area();
		return '' !== self::url() && '' !== (string) get_option( self::OPTION_SECRET, '' ) && $area['zips'] && '' !== $area['state'];
	}

	public static function sanitize_url( $value ) {
		$raw = trim( (string) $value );
		$url = esc_url_raw( $raw, array( 'https' ) );
		if ( '' !== $raw && '' === $url && function_exists( 'add_settings_error' ) ) {
			add_settings_error( self::OPTION_URL, self::OPTION_URL, __( 'The home value address was not saved: it must be a valid https:// address.', 'dos-fsbo-core' ) );
		}
		return $url;
	}

	/** A blank box keeps the stored secret, so it never has to be printed back. */
	public static function sanitize_secret( $value ) {
		$raw   = trim( (string) $value );
		$clean = trim( preg_replace( '/[\x00-\x1F\x7F]/', '', $raw ) );
		if ( '' === $raw ) {
			return (string) get_option( self::OPTION_SECRET, '' );
		}
		if ( $clean !== $raw ) {
			if ( function_exists( 'add_settings_error' ) ) {
				add_settings_error( self::OPTION_SECRET, self::OPTION_SECRET, __( 'The home value secret was not changed: it contains control characters.', 'dos-fsbo-core' ) );
			}
			return (string) get_option( self::OPTION_SECRET, '' );
		}
		return $clean;
	}

	/** What this site thinks the visitor's address is, for the Settings screen's IP check. */
	public static function ip_check_html() {
		return '<p class="description">' . esc_html( sprintf( /* translators: %s: IP address. */ __( 'This site sees your address as %s.', 'dos-fsbo-core' ), Security::client_ip() ) ) . ' '
			. esc_html__( 'Compare it on Wi-Fi and on phone data. If both show the same address, the per-visitor limits are counting your host or CDN, not visitors: use the fsbo_client_ip filter to read the CDN\'s client-address header.', 'dos-fsbo-core' ) . '</p>';
	}

	/* ---------- Validation (one place) ---------- */

	/** The ranges the form, the routes and the webhook all apply. */
	public static function ranges() {
		return array(
			'beds'      => array( 'min' => 0, 'max' => 20, 'step' => 1 ),
			'baths'     => array( 'min' => 0, 'max' => 20, 'step' => 0.5 ),
			'sqft'      => array( 'min' => 200, 'max' => 30000, 'step' => 1 ),
			'lotSqft'   => array( 'min' => 0, 'max' => 10000000, 'step' => 1, 'optional' => true ),
			'yearBuilt' => array( 'min' => 1800, 'max' => (int) gmdate( 'Y' ) + 1, 'step' => 1, 'optional' => true ),
		);
	}

	/**
	 * Check the facts the visitor confirmed.
	 *
	 * @param array $in ptype, beds, baths, sqft, lotSqft, yearBuilt.
	 * @return array|\WP_Error Clean facts.
	 */
	public static function clean_facts( array $in ) {
		$errors = array();
		$out    = array();
		$ptype  = isset( $in['ptype'] ) && is_string( $in['ptype'] ) ? strtolower( trim( $in['ptype'] ) ) : '';
		if ( ! in_array( $ptype, self::PTYPES, true ) ) {
			$errors['ptype'] = __( 'Choose the type of home.', 'dos-fsbo-core' );
		}
		$out['ptype'] = $ptype;
		foreach ( self::ranges() as $name => $range ) {
			$raw = isset( $in[ $name ] ) && ( is_int( $in[ $name ] ) || is_float( $in[ $name ] ) || is_string( $in[ $name ] ) ) ? trim( (string) $in[ $name ] ) : '';
			if ( '' === $raw ) {
				if ( empty( $range['optional'] ) ) {
					$errors[ $name ] = __( 'Enter a number.', 'dos-fsbo-core' );
				}
				$out[ $name ] = '';
				continue;
			}
			if ( ! is_numeric( $raw ) ) {
				$errors[ $name ] = __( 'Enter a number.', 'dos-fsbo-core' );
				continue;
			}
			$number = (float) $raw;
			if ( $number < $range['min'] || $number > $range['max'] ) {
				/* translators: 1: smallest allowed number. 2: largest allowed number. */
				$errors[ $name ] = sprintf( __( 'Use a number from %1$s to %2$s.', 'dos-fsbo-core' ), number_format_i18n( $range['min'] ), number_format_i18n( $range['max'] ) );
				continue;
			}
			$out[ $name ] = 'baths' === $name ? round( $number * 2 ) / 2 : (int) round( $number );
		}
		if ( $errors ) {
			return new \WP_Error( 'fsbo_invalid_fields', implode( ' ', array_values( $errors ) ), array( 'status' => 400, 'fields' => $errors ) );
		}
		return $out;
	}

	private static function cap( $filter, $default ) {
		return max( 1, (int) apply_filters( $filter, $default ) );
	}

	/* ---------- Routes ---------- */

	public static function register_routes() {
		if ( ! self::enabled() ) {
			return;
		}
		$routes = array(
			'lookup'   => array(
				'street' => array( 'type' => 'string', 'required' => true ),
				'unit'   => array( 'type' => 'string' ),
				'city'   => array( 'type' => 'string', 'required' => true ),
				'zip'    => array( 'type' => 'string', 'required' => true ),
			),
			'estimate' => array(),
			'speed'    => array(),
			'start'    => array(),
			'confirm'  => array( 'code' => array( 'type' => 'string', 'required' => true ) ),
		);
		foreach ( $routes as $name => $args ) {
			register_rest_route(
				Rest::NAMESPACE_V1,
				'/value/' . $name,
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'route_' . $name ),
					// Public by design: no account yet. Every callback checks origin, session, caps and codes.
					'permission_callback' => '__return_true',
					'args'                => $args,
				)
			);
		}
	}

	private static function error( $code, $message, $status, array $data = array() ) {
		return new \WP_Error( $code, $message, array( 'status' => $status ) + $data );
	}

	/** Same-site JSON requests only: a form post from another site can't use the tool or spend its caps. */
	public static function origin_ok( \WP_REST_Request $request ) {
		$type = $request->get_content_type();
		if ( ! $type || 'application/json' !== strtolower( (string) $type['value'] ) ) {
			return false;
		}
		$origin = (string) $request->get_header( 'origin' );
		if ( '' !== $origin ) {
			$allowed = array_unique( array( self::origin_of( home_url() ), self::origin_of( site_url() ) ) );
			return in_array( self::origin_of( $origin ), $allowed, true );
		}
		return 'same-origin' === strtolower( (string) $request->get_header( 'sec_fetch_site' ) );
	}

	private static function origin_of( $url ) {
		$p = wp_parse_url( (string) $url );
		if ( empty( $p['scheme'] ) || empty( $p['host'] ) ) {
			return '';
		}
		$port = isset( $p['port'] ) ? (int) $p['port'] : ( 'https' === $p['scheme'] ? 443 : 80 );
		return strtolower( $p['scheme'] . '://' . $p['host'] ) . ':' . $port;
	}

	/** Checks every route shares. Returns a WP_Error, or null to go on. */
	private static function gate( \WP_REST_Request $request ) {
		if ( ! self::origin_ok( $request ) ) {
			return self::error( 'fsbo_origin', __( 'This request did not come from this site.', 'dos-fsbo-core' ), 403 );
		}
		if ( is_user_logged_in() ) {
			$user = wp_get_current_user();
			if ( ! Roles::is_seller( $user ) && ! Buyers::is_buyer( $user ) ) {
				return self::error( 'fsbo_staff', __( "You're signed in as a site administrator. Use a private window to try the tool as a visitor.", 'dos-fsbo-core' ), 403 );
			}
		}
		return null;
	}

	private static function params( \WP_REST_Request $request ) {
		$json = $request->get_json_params();
		return is_array( $json ) ? $json : array();
	}

	private static function text( $params, $key, $max ) {
		return isset( $params[ $key ] ) && is_scalar( $params[ $key ] ) ? mb_substr( trim( sanitize_text_field( (string) $params[ $key ] ) ), 0, $max ) : '';
	}

	/** Typed address text with curly apostrophes made plain ("O’Farrell" becomes "O'Farrell"). Accents stay for the draft. */
	private static function address_text( $params, $key, $max ) {
		$text = self::text( $params, $key, $max );
		return str_replace( array( "\u{2019}", "\u{2018}", "\u{02BC}", "\u{2032}", '`' ), "'", $text );
	}

	private static function bot_check( array $params ) {
		if ( isset( $params[ Security::HONEYPOT ] ) && Security::honeypot_tripped( $params[ Security::HONEYPOT ] ) ) {
			return 'honeypot';
		}
		$token = isset( $params['cf-turnstile-response'] ) && is_string( $params['cf-turnstile-response'] ) ? $params['cf-turnstile-response'] : '';
		return Security::turnstile_ok( $token ) ? '' : 'bot';
	}

	/* ---------- Visit (session) ---------- */

	/** The visitor's session, or null. Needs the cookie and a matching token. */
	private static function session() {
		$cookie = isset( $_COOKIE[ self::COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) : '';
		if ( ! preg_match( '/^([A-Za-z0-9]{32})\.([A-Za-z0-9]{32})$/', $cookie, $m ) ) {
			return null;
		}
		$data = get_transient( self::SESSION_KEY . $m[1] );
		if ( ! is_array( $data ) || empty( $data['token'] ) || ! hash_equals( $data['token'], hash( 'sha256', $m[2] ) ) ) {
			return null;
		}
		$data['id'] = $m[1];
		return $data;
	}

	private static function session_save( array $data ) {
		$id = $data['id'];
		unset( $data['id'] );
		set_transient( self::SESSION_KEY . $id, $data, max( 60, (int) $data['created'] + DAY_IN_SECONDS - time() ) );
	}

	private static function set_cookie( $value, $expires ) {
		if ( headers_sent() ) {
			return;
		}
		setcookie(
			self::COOKIE,
			$value,
			array(
				'expires'  => $expires,
				'path'     => '/',
				'domain'   => COOKIE_DOMAIN,
				'secure'   => 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME ),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
		if ( $expires > time() ) {
			$_COOKIE[ self::COOKIE ] = $value;
		} else {
			unset( $_COOKIE[ self::COOKIE ] );
		}
	}

	private static function session_start( array $data ) {
		$old = self::session();
		if ( $old ) {
			delete_transient( self::SESSION_KEY . $old['id'] );
		}
		$id    = wp_generate_password( 32, false );
		$token = wp_generate_password( 32, false );
		$data  = $data + array(
			'id'        => $id,
			'token'     => hash( 'sha256', $token ),
			'estimates' => 0,
			'pending'   => '',
			'created'   => time(),
		);
		self::session_save( $data );
		self::set_cookie( $id . '.' . $token, time() + DAY_IN_SECONDS );
		return $data;
	}

	private static function session_end( array $data ) {
		delete_transient( self::SESSION_KEY . $data['id'] );
		self::set_cookie( '', time() - YEAR_IN_SECONDS );
	}

	/* ---------- The webhook ---------- */

	private static function busy() {
		return self::error( 'fsbo_value_down', __( 'The value tool is busy. Try again in a few minutes.', 'dos-fsbo-core' ), 503 );
	}

	/** One call to the lookup service. Any answer other than 200 with JSON counts as down. */
	private static function webhook( array $body ) {
		$body['site'] = self::site_host();
		$response = wp_safe_remote_post(
			self::url(),
			array(
				'timeout'             => 20,
				'redirection'         => 0,
				'limit_response_size' => 65536,
				'headers'             => array(
					'Content-Type'  => 'application/json',
					'x-fsbo-secret' => (string) get_option( self::OPTION_SECRET, '' ),
				),
				'body'                => wp_json_encode( $body ),
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return self::busy();
		}
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		return is_array( $data ) ? $data : self::busy();
	}

	/**
	 * Tell the lookup service about a lookup the site answered by itself (its 30-day cache, a Zillow home
	 * it holds, or an owner listing), so the workflow's address log counts every lookup, not only the ones
	 * that cost an API call. Department of Search LLC's choice (2026-12-21): addresses entered here are kept in n8n. It does not
	 * wait for an answer, and a failure changes nothing for the visitor.
	 */
	private static function seen( $source, $street, $unit, $city, $state, $zip ) {
		wp_safe_remote_post(
			self::url(),
			array(
				'timeout'     => 1,
				'blocking'    => false,
				'redirection' => 0,
				'headers'     => array(
					'Content-Type'  => 'application/json',
					'x-fsbo-secret' => (string) get_option( self::OPTION_SECRET, '' ),
				),
				'body'        => wp_json_encode( array( 'mode' => 'seen', 'site' => self::site_host(), 'source' => $source, 'street' => $street, 'unit' => $unit, 'city' => $city, 'state' => $state, 'zip' => $zip ) ),
			)
		);
	}

	/** This site's host name, sent with every call so one n8n table can hold lookups from several sites. */
	private static function site_host() {
		return strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
	}

	/** MySQL lock names are server-wide: a short hash of this site's database keeps two sites on one server apart. */
	public static function lock_name() {
		global $wpdb;
		return self::LOCK . '_' . substr( md5( DB_NAME . $wpdb->prefix ), 0, 8 );
	}

	/** Run $fn while holding the budget lock, so "check caps, count" can't be raced past the caps. The webhook call itself happens after, outside the lock. */
	private static function locked( callable $fn ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$name = self::lock_name();
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $name ) ) ) {
			return self::busy();
		}
		try {
			return $fn();
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		}
	}

	/* ---------- Lookup ---------- */

	/** An owner listing here at this address key that is live, under contract or paused, or 0. */
	private static function owner_listing_at( $key ) {
		$ids = get_posts(
			array(
				'post_type'      => Data_Model::POST_TYPE,
				'post_status'    => array( 'publish', Data_Model::ST_CONTRACT, Data_Model::ST_PAUSED ),
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					'relation' => 'AND',
					array(
						'key'   => Fields::ADDR_KEY_META,
						'value' => $key,
					),
					Zillow::not_zillow_meta_query(),
				),
			)
		);
		return $ids ? (int) $ids[0] : 0;
	}

	private static function valid_coord( $lat, $lng ) {
		return is_numeric( $lat ) && is_numeric( $lng ) && abs( (float) $lat ) <= 90 && abs( (float) $lng ) <= 180 && ( 0.0 !== (float) $lat || 0.0 !== (float) $lng );
	}

	private static function num_or_empty( $value ) {
		return is_numeric( $value ) && (float) $value > 0 ? $value + 0 : '';
	}

	/** The lookup webhook's answer, trimmed to what we use, or a not-found record. */
	private static function normalize_lookup( array $data, $zip ) {
		$not_found = array( 'found' => false );
		if ( true !== ( isset( $data['found'] ) ? $data['found'] : null ) ) {
			return $not_found;
		}
		$area  = Fields::service_area();
		$state = isset( $data['state'] ) && is_string( $data['state'] ) ? strtoupper( trim( $data['state'] ) ) : '';
		$rzip  = isset( $data['zip'] ) && is_scalar( $data['zip'] ) ? substr( preg_replace( '/\D/', '', (string) $data['zip'] ), 0, 5 ) : '';
		// A different ZIP or state is a different home than the one typed.
		if ( $rzip !== $zip || ( '' !== $state && $state !== $area['state'] ) ) {
			return $not_found;
		}
		$ptype = isset( $data['ptype'] ) && is_string( $data['ptype'] ) && in_array( $data['ptype'], self::PTYPES, true ) ? $data['ptype'] : '';
		$lat   = isset( $data['lat'] ) ? $data['lat'] : null;
		$lng   = isset( $data['lng'] ) ? $data['lng'] : null;
		$loc   = self::valid_coord( $lat, $lng );
		return array(
			'found'  => true,
			'zpid'   => isset( $data['zpid'] ) && is_scalar( $data['zpid'] ) ? preg_replace( '/\D/', '', (string) $data['zpid'] ) : '',
			'city'   => isset( $data['city'] ) && is_string( $data['city'] ) ? mb_substr( sanitize_text_field( $data['city'] ), 0, 80 ) : '',
			'lat'    => $loc ? round( (float) $lat, 6 ) : null,
			'lng'    => $loc ? round( (float) $lng, 6 ) : null,
			'facts'  => array(
				'ptype'     => $ptype,
				'beds'      => self::num_or_empty( isset( $data['beds'] ) ? $data['beds'] : null ),
				'baths'     => self::num_or_empty( isset( $data['baths'] ) ? $data['baths'] : null ),
				'sqft'      => self::num_or_empty( isset( $data['sqft'] ) ? $data['sqft'] : null ),
				'lotSqft'   => self::num_or_empty( isset( $data['lotSqft'] ) ? $data['lotSqft'] : null ),
				'yearBuilt' => self::num_or_empty( isset( $data['yearBuilt'] ) ? $data['yearBuilt'] : null ),
			),
		);
	}

	/** A Zillow home we already hold at this address: its stored facts and location, no API call. */
	private static function zillow_lookup( $post_id ) {
		$ptype = (string) Repository::get_field( $post_id, 'property_type' );
		$lat   = Repository::get_field( $post_id, 'lat' );
		$lng   = Repository::get_field( $post_id, 'lng' );
		$loc   = self::valid_coord( $lat, $lng );
		return array(
			'found' => true,
			'zpid'  => (string) Repository::get_field( $post_id, 'zpid' ),
			'city'  => (string) Repository::get_field( $post_id, 'city' ),
			'lat'   => $loc ? round( (float) $lat, 6 ) : null,
			'lng'   => $loc ? round( (float) $lng, 6 ) : null,
			'facts' => array(
				'ptype'     => in_array( $ptype, self::PTYPES, true ) ? $ptype : '',
				'beds'      => self::num_or_empty( Repository::get_field( $post_id, 'beds' ) ),
				'baths'     => self::num_or_empty( Repository::get_field( $post_id, 'baths' ) ),
				'sqft'      => self::num_or_empty( Repository::get_field( $post_id, 'sqft' ) ),
				'lotSqft'   => self::num_or_empty( Repository::get_field( $post_id, 'lot_sqft' ) ),
				'yearBuilt' => self::num_or_empty( Repository::get_field( $post_id, 'year_built' ) ),
			),
		);
	}

	public static function route_lookup( \WP_REST_Request $request ) {
		$gate = self::gate( $request );
		if ( $gate ) {
			return $gate;
		}
		$p      = self::params( $request );
		$street = self::address_text( $p, 'street', 120 );
		$unit   = self::address_text( $p, 'unit', 40 );
		$city   = self::address_text( $p, 'city', 80 );
		// The webhook only ever sees plain ASCII: accents removed, then nothing outside letters, digits, space and # . , ' / -.
		$w_street = remove_accents( $street );
		$w_unit   = remove_accents( $unit );
		$w_city   = remove_accents( $city );
		$zip    = isset( $p['zip'] ) && is_scalar( $p['zip'] ) ? trim( (string) $p['zip'] ) : '';
		$fields = array();
		$chars  = '/^[A-Za-z0-9 #.,\'\/\-]+$/';
		if ( '' === $street || ! preg_match( $chars, $w_street ) ) {
			$fields['street'] = __( 'Enter the street number and name. Use only letters, numbers and # . , \' / -', 'dos-fsbo-core' );
		}
		if ( '' !== $unit && ! preg_match( $chars, $w_unit ) ) {
			$fields['unit'] = __( 'Use only letters, numbers and # . , \' / -', 'dos-fsbo-core' );
		}
		if ( '' === $city || ! preg_match( $chars, $w_city ) ) {
			$fields['city'] = __( 'Enter the city.', 'dos-fsbo-core' );
		}
		if ( ! preg_match( '/^\d{5}$/', $zip ) ) {
			$fields['zip'] = __( 'Enter a 5-digit ZIP code.', 'dos-fsbo-core' );
		}
		$key = $fields ? '' : Fields::address_key( array( 'street' => $street, 'unit' => $unit, 'zip' => $zip, 'city' => $city ) );
		if ( ! $fields && '' === $key ) {
			$fields['street'] = __( 'Enter the street number and name.', 'dos-fsbo-core' );
		}
		if ( $fields ) {
			return self::error( 'fsbo_invalid_fields', implode( ' ', array_values( $fields ) ), 400, array( 'fields' => $fields ) );
		}
		$area = Fields::service_area();
		if ( ! in_array( $zip, $area['zips'], true ) ) {
			$where = '' !== $area['name'] ? $area['name'] : __( 'the area this site covers', 'dos-fsbo-core' );
			/* translators: %s: service area name. */
			return self::error( 'fsbo_outside_area', sprintf( __( 'This tool only covers homes in %s.', 'dos-fsbo-core' ), $where ), 400, array( 'fields' => array( 'zip' => '' ) ) );
		}
		$bot = self::bot_check( $p );
		if ( 'honeypot' === $bot ) {
			return rest_ensure_response( array( 'found' => false, 'hasLocation' => false, 'facts' => (object) array(), 'address' => array( 'street' => $street, 'unit' => $unit, 'city' => $city, 'state' => $area['state'], 'zip' => $zip ) ) );
		}
		if ( 'bot' === $bot ) {
			return self::error( 'fsbo_bot', __( 'We could not verify you are human. Please try again.', 'dos-fsbo-core' ), 403 );
		}
		// Every lookup counts per visitor, even one answered from our own data or the cache. The lookups that
		// call the webhook count inside the budget lock instead (below).
		$ip_cap   = self::cap( 'fsbo_value_lookups_per_ip', 5 );
		$ip_bucket = 'val_lookup_ip:' . Security::ip_hash();
		$ip_error = self::error( 'fsbo_rate', __( "You've looked up several homes today. Please try again tomorrow.", 'dos-fsbo-core' ), 429 );
		if ( Security::over( $ip_bucket, $ip_cap ) ) {
			return $ip_error;
		}

		// A home already listed here by its owner: nothing else to say.
		$listed = self::owner_listing_at( $key );
		if ( $listed ) {
			Security::hit( $ip_bucket, $ip_cap, DAY_IN_SECONDS );
			self::seen( 'listed', $w_street, $w_unit, $w_city, $area['state'], $zip );
			$live = in_array( get_post_status( $listed ), Data_Model::live_statuses(), true );
			return rest_ensure_response( array( 'listed' => true, 'url' => $live ? get_permalink( $listed ) : '' ) );
		}

		$lookup = null;
		$zhome  = Zillow::home_at( $key );
		if ( $zhome ) {
			Security::hit( $ip_bucket, $ip_cap, DAY_IN_SECONDS );
			self::seen( 'zillow', $w_street, $w_unit, $w_city, $area['state'], $zip );
			$lookup = self::zillow_lookup( $zhome );
		} else {
			$cache  = self::ADDR_KEY . md5( $key );
			$cached = get_transient( $cache );
			if ( is_array( $cached ) && isset( $cached['found'] ) ) {
				Security::hit( $ip_bucket, $ip_cap, DAY_IN_SECONDS );
				self::seen( 'cache', $w_street, $w_unit, $w_city, $area['state'], $zip );
				$lookup = $cached;
			} else {
				// Caps are checked and counted under the lock; the slow call happens after it is released.
				$counted = self::locked(
					static function () use ( $ip_bucket, $ip_cap, $ip_error ) {
						if ( ! Security::hit( $ip_bucket, $ip_cap, DAY_IN_SECONDS ) ) {
							return $ip_error;
						}
						$site = self::cap( 'fsbo_value_lookups_per_site', 120 );
						if ( Security::over( 'val_lookup_site', $site ) ) {
							return self::error( 'fsbo_rate', __( 'The value tool is very busy today. Please try again tomorrow.', 'dos-fsbo-core' ), 429 );
						}
						Security::hit( 'val_lookup_site', $site, DAY_IN_SECONDS );
						return true;
					}
				);
				if ( is_wp_error( $counted ) ) {
					return $counted;
				}
				// Plain ASCII only: accents removed (the draft keeps what was typed).
				$answer = self::webhook( array( 'mode' => 'lookup', 'street' => $w_street, 'unit' => $w_unit, 'city' => $w_city, 'state' => $area['state'], 'zip' => $zip ) );
				if ( is_wp_error( $answer ) ) {
					return $answer;
				}
				$lookup = self::normalize_lookup( $answer, $zip );
				set_transient( $cache, $lookup, $lookup['found'] ? 30 * DAY_IN_SECONDS : DAY_IN_SECONDS );
			}
		}

		$state   = $area['state'];
		$address = array(
			'street' => $street,
			'unit'   => $unit,
			'city'   => ! empty( $lookup['found'] ) && '' !== $lookup['city'] ? $lookup['city'] : $city,
			'state'  => $state,
			'zip'    => $zip,
		);
		$has_loc = ! empty( $lookup['found'] ) && isset( $lookup['lat'] ) && null !== $lookup['lat'];
		self::session_start( array( 'address' => $address, 'lookup' => $lookup, 'facts' => array() ) );
		return rest_ensure_response(
			array(
				'found'       => ! empty( $lookup['found'] ),
				'hasLocation' => $has_loc,
				'facts'       => ! empty( $lookup['found'] ) ? $lookup['facts'] : (object) array(),
				'address'     => $address,
			)
		);
	}

	/* ---------- Estimate and speed ---------- */

	/** The session a later step needs: a lookup was done in this browser. */
	private static function need_session() {
		$session = self::session();
		return $session ? $session : self::error( 'fsbo_no_session', __( 'Start with your home\'s address.', 'dos-fsbo-core' ), 403 );
	}

	/**
	 * Count one estimate against the visit and the visitor, under the budget lock, then call the webhook.
	 *
	 * @param array $body Webhook body.
	 * @return array|\WP_Error Webhook answer.
	 */
	private static function counted_call( array $body ) {
		$counted = self::locked(
			static function () {
				$session = self::session();
				if ( ! $session ) {
					return self::error( 'fsbo_no_session', __( 'Start with your home\'s address.', 'dos-fsbo-core' ), 403 );
				}
				if ( (int) $session['estimates'] >= self::cap( 'fsbo_value_estimates_per_session', 4 ) ) {
					return self::error( 'fsbo_rate', __( "You've run the estimate several times. Start again with the address, or list your home to keep going.", 'dos-fsbo-core' ), 429 );
				}
				if ( ! Security::hit( 'val_est_ip:' . Security::ip_hash(), self::cap( 'fsbo_value_estimates_per_ip', 12 ), DAY_IN_SECONDS ) ) {
					return self::error( 'fsbo_rate', __( "You've run the estimate several times today. Please try again tomorrow.", 'dos-fsbo-core' ), 429 );
				}
				++$session['estimates'];
				self::session_save( $session );
				return true;
			}
		);
		return is_wp_error( $counted ) ? $counted : self::webhook( $body );
	}

	/** The call to action after an analysis: the list-it-free button the page script wires up. */
	private static function cta_html() {
		return '<div class="fsbo-hv-cta"><h2>' . esc_html__( 'List it free. Takes about 10 minutes.', 'dos-fsbo-core' ) . '</h2>'
			. '<p>' . esc_html__( 'Your address and these details are already filled in.', 'dos-fsbo-core' ) . '</p>'
			. '<p><button type="button" class="fsbo-button fsbo-button-primary" data-fsbo-hv-list>' . esc_html__( 'List it free', 'dos-fsbo-core' ) . '</button></p></div>';
	}

	public static function route_estimate( \WP_REST_Request $request ) {
		$gate = self::gate( $request );
		if ( $gate ) {
			return $gate;
		}
		$session = self::need_session();
		if ( is_wp_error( $session ) ) {
			return $session;
		}
		$lookup = $session['lookup'];
		if ( empty( $lookup['found'] ) || ! isset( $lookup['lat'] ) || null === $lookup['lat'] ) {
			return self::error( 'fsbo_no_location', __( "We couldn't find this home's records, so we can't estimate a range.", 'dos-fsbo-core' ), 400 );
		}
		$facts = self::clean_facts( self::params( $request ) );
		if ( is_wp_error( $facts ) ) {
			return $facts;
		}
		$addr   = $session['address'];
		$answer = self::counted_call(
			array(
				'mode'      => 'value',
				'zpid'      => $lookup['zpid'],
				'street'    => $addr['street'],
				'city'      => $addr['city'],
				'zip'       => $addr['zip'],
				'lat'       => $lookup['lat'],
				'lng'       => $lookup['lng'],
				'ptype'     => $facts['ptype'],
				'beds'      => $facts['beds'],
				'baths'     => $facts['baths'],
				'sqft'      => $facts['sqft'],
				'lotSqft'   => '' === $facts['lotSqft'] ? null : $facts['lotSqft'],
				'yearBuilt' => '' === $facts['yearBuilt'] ? null : $facts['yearBuilt'],
			)
		);
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		$cma = isset( $answer['cma'] ) && ! empty( $answer['ok'] ) ? Analysis::valid_cma( $answer['cma'] ) : null;
		if ( null === $cma ) {
			return self::error( 'fsbo_value_bad', __( "The value tool's answer couldn't be read. Try again in a few minutes.", 'dos-fsbo-core' ), 502 );
		}
		$session = self::session();
		if ( ! $session ) {
			return self::error( 'fsbo_no_session', __( 'Start with your home\'s address.', 'dos-fsbo-core' ), 403 );
		}
		$session['facts'] = $facts;
		$session['cma']   = $cma;
		unset( $session['speed'] );
		self::session_save( $session );
		return rest_ensure_response( array( 'html' => Analysis::panel_html( $cma, $addr['zip'], 'visitor' ) . self::cta_html() ) );
	}

	public static function route_speed( \WP_REST_Request $request ) {
		$gate = self::gate( $request );
		if ( $gate ) {
			return $gate;
		}
		$session = self::need_session();
		if ( is_wp_error( $session ) ) {
			return $session;
		}
		$zip    = $session['address']['zip'];
		$answer = self::counted_call( array( 'mode' => 'speed', 'zip' => $zip ) );
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		$speed = isset( $answer['speed'] ) && ! empty( $answer['ok'] ) && is_array( $answer['speed'] ) && $answer['speed'] ? $answer['speed'] : null;
		if ( null === $speed ) {
			return self::error( 'fsbo_value_bad', __( "The value tool's answer couldn't be read. Try again in a few minutes.", 'dos-fsbo-core' ), 502 );
		}
		$session = self::session();
		if ( ! $session ) {
			return self::error( 'fsbo_no_session', __( 'Start with your home\'s address.', 'dos-fsbo-core' ), 403 );
		}
		$session['speed'] = $speed;
		unset( $session['cma'] );
		self::session_save( $session );
		$cma = Analysis::speed_only_cma( $speed );
		return rest_ensure_response( array( 'html' => Analysis::panel_html( $cma, $zip, 'visitor' ) . self::cta_html() ) );
	}

	/* ---------- Start and confirm ---------- */

	public static function route_start( \WP_REST_Request $request ) {
		$gate = self::gate( $request );
		if ( $gate ) {
			return $gate;
		}
		$session = self::need_session();
		if ( is_wp_error( $session ) ) {
			return $session;
		}
		$p = self::params( $request );

		// A signed-in seller already proved their email: straight to the draft.
		if ( is_user_logged_in() && Roles::is_seller() ) {
			return self::finish( get_current_user_id(), $session );
		}

		$bot = self::bot_check( $p );
		if ( 'honeypot' === $bot ) {
			return rest_ensure_response( array( 'pending' => true ) );
		}
		if ( 'bot' === $bot ) {
			return self::error( 'fsbo_bot', __( 'We could not verify you are human. Please try again.', 'dos-fsbo-core' ), 403 );
		}
		$name  = self::text( $p, 'name', 80 );
		$email = isset( $p['email'] ) && is_scalar( $p['email'] ) ? sanitize_email( (string) $p['email'] ) : '';
		if ( '' === $name ) {
			return self::error( 'fsbo_bad_name', __( 'Enter your name.', 'dos-fsbo-core' ), 400 );
		}
		if ( ! is_email( $email ) ) {
			return self::error( 'fsbo_bad_email', __( 'Enter a valid email address.', 'dos-fsbo-core' ), 400 );
		}
		if ( empty( $p['terms'] ) ) {
			return self::error( 'fsbo_terms', __( 'Please accept the terms to continue.', 'dos-fsbo-core' ), 400 );
		}

		// Same answer, status and cookie whatever the address belongs to. Staff and other accounts get
		// an email that says so, with no code, and a pending code nobody can read.
		$user = get_user_by( 'email', $email );
		if ( ! $user || Roles::is_seller( $user ) || Buyers::is_buyer( $user ) ) {
			$pending = Buyers::start( $email, 'seller_start', array( 'session' => $session['id'], 'name' => $name ) );
		} else {
			$pending = Buyers::start(
				$email,
				'seller_start_dead',
				array(),
				array(
					'subject' => 'About your email address',
					'lines'   => array(
						'This email already has an account here. If you meant to list a home, use a different email or contact us.',
						'',
						'If you did not ask for this, ignore this email.',
					),
				)
			);
		}
		if ( is_wp_error( $pending ) ) {
			return $pending;
		}
		$session = self::session();
		if ( $session ) {
			$session['pending'] = $pending;
			self::session_save( $session );
		}
		return rest_ensure_response( array( 'pending' => true ) );
	}

	public static function route_confirm( \WP_REST_Request $request ) {
		$gate = self::gate( $request );
		if ( $gate ) {
			return $gate;
		}
		$session = self::need_session();
		if ( is_wp_error( $session ) ) {
			return $session;
		}
		$p = self::params( $request );
		// The pending code comes from the visit, never from the browser.
		if ( '' === (string) $session['pending'] ) {
			return self::error( 'fsbo_code_expired', __( 'That code has expired. Ask for a new one.', 'dos-fsbo-core' ), 400 );
		}
		if ( ! Security::hit( 'code_try_ip:' . Security::ip_hash(), 20, HOUR_IN_SECONDS ) ) {
			return self::error( 'fsbo_rate', __( 'Too many tries. Please wait a few minutes.', 'dos-fsbo-core' ), 429 );
		}
		$entry = Buyers::verify( $session['pending'], isset( $p['code'] ) && is_scalar( $p['code'] ) ? (string) $p['code'] : '' );
		if ( is_wp_error( $entry ) ) {
			return $entry;
		}
		if ( 'seller_start' !== $entry['purpose'] || empty( $entry['payload']['session'] ) || $entry['payload']['session'] !== $session['id'] ) {
			return self::error( 'fsbo_code_expired', __( 'That code is for something else. Ask for a new one.', 'dos-fsbo-core' ), 400 );
		}
		$user_id = Accounts::seller_from_code( $entry['email'], isset( $entry['payload']['name'] ) ? (string) $entry['payload']['name'] : '' );
		if ( is_wp_error( $user_id ) ) {
			return self::error( 'fsbo_account', __( "We couldn't finish setting up your account. If you already have an account, log in with your password.", 'dos-fsbo-core' ), 400 );
		}
		return self::finish( $user_id, $session );
	}

	/* ---------- The draft ---------- */

	/** The seller's own listing at this address key (any status but trash), or 0. */
	private static function own_listing_at( $user_id, $key ) {
		$ids = get_posts(
			array(
				'post_type'      => Data_Model::POST_TYPE,
				'post_status'    => array_keys( Data_Model::statuses() ),
				'author'         => (int) $user_id,
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					'relation' => 'AND',
					array(
						'key'   => Fields::ADDR_KEY_META,
						'value' => $key,
					),
					Zillow::not_zillow_meta_query(),
				),
			)
		);
		return $ids ? (int) $ids[0] : 0;
	}

	/** Facts as listing fields. */
	private static function listing_facts( array $facts ) {
		$map = array(
			'ptype'     => 'property_type',
			'beds'      => 'beds',
			'baths'     => 'baths',
			'sqft'      => 'sqft',
			'lotSqft'   => 'lot_sqft',
			'yearBuilt' => 'year_built',
		);
		$out = array();
		foreach ( $map as $from => $to ) {
			if ( isset( $facts[ $from ] ) && '' !== $facts[ $from ] ) {
				$out[ $to ] = $facts[ $from ];
			}
		}
		return $out;
	}

	/** Create (or reuse) the draft for a signed-in seller, store the analysis, end the visit. */
	private static function finish( $user_id, array $session ) {
		$addr   = $session['address'];
		$lookup = $session['lookup'];
		$facts  = ! empty( $session['facts'] ) ? $session['facts'] : ( ! empty( $lookup['found'] ) ? $lookup['facts'] : array() );
		$cma    = null;
		if ( ! empty( $session['cma'] ) ) {
			$cma = $session['cma'];
		} elseif ( ! empty( $session['speed'] ) ) {
			$cma = Analysis::speed_only_cma( $session['speed'] );
		}
		$dash = Lifecycle::page_url( 'dashboard' );
		$key  = Fields::address_key( $addr );
		$loc  = ! empty( $lookup['found'] ) && isset( $lookup['lat'] ) && null !== $lookup['lat'];

		$redirect = $dash;
		$id       = $key ? self::own_listing_at( $user_id, $key ) : 0;
		if ( $id ) {
			// The seller already has this home: a draft takes the facts; a submitted or live listing is left alone.
			if ( in_array( get_post_status( $id ), array( 'draft', Data_Model::ST_REJECTED ), true ) ) {
				$clean = Fields::sanitize_set( self::listing_facts( $facts ), array_keys( self::listing_facts( $facts ) ) );
				Repository::save_fields( $id, $clean['values'] + ( $loc ? array( 'lat' => $lookup['lat'], 'lng' => $lookup['lng'] ) : array() ) );
				$redirect = Lifecycle::builder_url( $id );
			} else {
				// Submitted, live, sold, expired...: the analysis goes on that listing; say so.
				$redirect = add_query_arg( 'fsbo_notice', 'value_saved', $dash );
			}
		} else {
			$input = array(
				'street' => $addr['street'],
				'unit'   => $addr['unit'],
				'city'   => $addr['city'],
				'state'  => $addr['state'],
				'zip'    => $addr['zip'],
			) + self::listing_facts( $facts );
			$id = Repository::create_draft( $user_id, $input );
			if ( is_wp_error( $id ) ) {
				$notice = 'fsbo_limit' === $id->get_error_code() ? 'listing_limit' : 'value_failed';
				$id     = 0;
				self::session_end( $session );
				return rest_ensure_response( array( 'redirect' => add_query_arg( 'fsbo_notice', $notice, $dash ) ) );
			}
			if ( $loc ) {
				Repository::save_fields( $id, array( 'lat' => $lookup['lat'], 'lng' => $lookup['lng'] ) );
			}
			$redirect = Lifecycle::builder_url( $id );
		}
		if ( $id && $cma ) {
			// Slashed: meta values are unslashed on the way in, and JSON has backslashes of its own.
			update_post_meta( $id, self::OWNER_CMA, wp_slash( wp_json_encode( $cma ) ) );
		}
		self::session_end( $session );
		return rest_ensure_response( array( 'redirect' => $redirect ) );
	}

	/* ---------- The owner's private analysis ---------- */

	public static function owner_cma( $post_id ) {
		$raw  = get_post_meta( $post_id, self::OWNER_CMA, true );
		$data = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : null;
		return Analysis::valid_cma( $data );
	}

	/** The card's numbers for the dashboard, or null when the listing has no analysis. */
	public static function analysis_summary( $post_id ) {
		$cma = self::owner_cma( $post_id );
		if ( ! $cma ) {
			return null;
		}
		$est   = isset( $cma['estimate'] ) && is_array( $cma['estimate'] ) && isset( $cma['estimate']['low'], $cma['estimate']['high'] ) && is_numeric( $cma['estimate']['low'] ) && is_numeric( $cma['estimate']['high'] ) && (float) $cma['estimate']['low'] > 0 && (float) $cma['estimate']['high'] >= (float) $cma['estimate']['low'] ? $cma['estimate'] : null;
		$speed = isset( $cma['speed'] ) && is_array( $cma['speed'] ) ? $cma['speed'] : array();
		$ts    = isset( $cma['computedAt'] ) && is_string( $cma['computedAt'] ) ? strtotime( $cma['computedAt'] ) : false;
		return array(
			'low'         => $est ? Zillow::round_price( $est['low'] ) : null,
			'high'        => $est ? Zillow::round_price( $est['high'] ) : null,
			'confidence'  => $est && isset( $est['confidence'] ) && is_string( $est['confidence'] ) ? $est['confidence'] : '',
			'speedLabel'  => isset( $speed['label'] ) && is_string( $speed['label'] ) ? $speed['label'] : '',
			'speedOnly'   => Analysis::is_speed_only( $cma ),
			'computedAt'  => $ts ? wp_date( 'F j, Y', $ts ) : '',
		);
	}

	/** GET my/listings/{id}/analysis: the full panel, for the listing's own author only. */
	public static function rest_owner_analysis( \WP_REST_Request $request ) {
		$post = get_post( (int) $request['id'] );
		$cma  = $post && (int) $post->post_author === get_current_user_id() ? self::owner_cma( $post->ID ) : null;
		if ( ! $cma ) {
			return new \WP_Error( 'fsbo_not_found', __( 'There is no analysis for this listing.', 'dos-fsbo-core' ), array( 'status' => 404 ) );
		}
		return rest_ensure_response( array( 'html' => Analysis::panel_html( $cma, (string) Repository::get_field( $post->ID, 'zip' ), 'owner' ) ) );
	}

	/* ---------- Shortcode ---------- */

	private static function terms_label() {
		$page = (int) get_option( 'fsbo_page_terms' );
		if ( ! $page || 'publish' !== get_post_status( $page ) ) {
			return esc_html__( 'I agree to the site terms and I own this home or have the right to sell it.', 'dos-fsbo-core' );
		}
		$link = '<a href="' . esc_url( get_permalink( $page ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'site terms', 'dos-fsbo-core' ) . '</a>';
		/* translators: %s: link reading "site terms". */
		return sprintf( esc_html__( 'I agree to the %s and I own this home or have the right to sell it.', 'dos-fsbo-core' ), $link );
	}

	private static function address_fields( $prefix, array $values = array() ) {
		$html  = '<p><label for="' . esc_attr( $prefix ) . '-street">' . esc_html__( 'Street address', 'dos-fsbo-core' ) . '</label><input id="' . esc_attr( $prefix ) . '-street" type="text" name="street" autocomplete="address-line1" maxlength="120" required></p>';
		$html .= '<p><label for="' . esc_attr( $prefix ) . '-unit">' . esc_html__( 'Unit or apartment (optional)', 'dos-fsbo-core' ) . '</label><input id="' . esc_attr( $prefix ) . '-unit" type="text" name="unit" autocomplete="address-line2" maxlength="40"></p>';
		$html .= '<p><label for="' . esc_attr( $prefix ) . '-city">' . esc_html__( 'City', 'dos-fsbo-core' ) . '</label><input id="' . esc_attr( $prefix ) . '-city" type="text" name="city" autocomplete="address-level2" maxlength="80" required></p>';
		$html .= '<p><label for="' . esc_attr( $prefix ) . '-zip">' . esc_html__( 'ZIP code', 'dos-fsbo-core' ) . '</label><input id="' . esc_attr( $prefix ) . '-zip" type="text" name="zip" inputmode="numeric" autocomplete="postal-code" pattern="[0-9]{5}" maxlength="5" required></p>';
		return $html;
	}

	public static function render( $atts = array() ) {
		$atts = shortcode_atts( array( 'form' => '' ), (array) $atts, 'fsbo_home_value' );
		wp_enqueue_style( 'fsbo-listings' );
		if ( 'compact' === $atts['form'] ) {
			return self::compact_html();
		}
		if ( ! self::enabled() ) {
			return '';
		}
		wp_enqueue_script( 'fsbo-home-value' );
		self::suggest();
		$config = array(
			'root'     => esc_url_raw( rest_url( Rest::NAMESPACE_V1 . '/value/' ) ),
			'nonce'    => is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '',
			'seller'   => is_user_logged_in() && Roles::is_seller(),
			'ranges'   => self::ranges(),
			'turnstile' => Security::turnstile_enabled(),
		);
		wp_add_inline_script( 'fsbo-home-value', 'window.fsboHomeValue = ' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ';', 'before' );

		$widget = Security::turnstile_widget();
		$types  = '<option value="">' . esc_html__( 'Choose…', 'dos-fsbo-core' ) . '</option>';
		foreach ( self::PTYPES as $type ) {
			$types .= '<option value="' . esc_attr( $type ) . '">' . esc_html( Fields::PROPERTY_TYPES[ $type ] ) . '</option>';
		}
		$r = self::ranges();

		$html  = '<div class="fsbo-hv" data-fsbo-hv>';
		$html .= '<noscript><p class="fsbo-notice fsbo-notice-error">' . esc_html__( 'Turn on JavaScript to use the home value tool.', 'dos-fsbo-core' ) . '</p></noscript>';
		$html .= '<p class="fsbo-hv-intro">' . esc_html__( 'Type your address to see an estimated value range and how fast homes like yours are selling. Free, no account needed.', 'dos-fsbo-core' ) . '</p>';
		$html .= '<form class="fsbo-form fsbo-hv-address" data-hv="address" novalidate>' . Security::honeypot_field() . self::address_fields( 'fsbo-hv' ) . $widget;
		$html .= '<p><button type="submit" class="fsbo-button fsbo-button-primary">' . esc_html__( 'Get my free home value', 'dos-fsbo-core' ) . '</button></p></form>';
		$html .= '<p class="fsbo-form-status fsbo-hv-status" role="status" aria-live="polite" data-hv="status"></p>';

		$html .= '<form class="fsbo-form fsbo-hv-facts" data-hv="facts" novalidate hidden>';
		$html .= '<h2>' . esc_html__( 'Is this right? Fix anything that\'s off.', 'dos-fsbo-core' ) . '</h2>';
		$html .= '<p><label for="fsbo-hv-ptype">' . esc_html__( 'Type of home', 'dos-fsbo-core' ) . '</label><select id="fsbo-hv-ptype" name="ptype">' . $types . '</select></p>';
		$html .= '<p><label for="fsbo-hv-beds">' . esc_html__( 'Bedrooms', 'dos-fsbo-core' ) . '</label><input id="fsbo-hv-beds" type="number" name="beds" min="' . (int) $r['beds']['min'] . '" max="' . (int) $r['beds']['max'] . '" step="1" inputmode="numeric"></p>';
		$html .= '<p><label for="fsbo-hv-baths">' . esc_html__( 'Bathrooms', 'dos-fsbo-core' ) . '</label><input id="fsbo-hv-baths" type="number" name="baths" min="' . (int) $r['baths']['min'] . '" max="' . (int) $r['baths']['max'] . '" step="0.5" inputmode="decimal"></p>';
		$html .= '<p><label for="fsbo-hv-sqft">' . esc_html__( 'Living area (sq ft)', 'dos-fsbo-core' ) . '</label><input id="fsbo-hv-sqft" type="number" name="sqft" min="' . (int) $r['sqft']['min'] . '" max="' . (int) $r['sqft']['max'] . '" step="1" inputmode="numeric"></p>';
		$html .= '<p><label for="fsbo-hv-lot">' . esc_html__( 'Lot size (sq ft, optional)', 'dos-fsbo-core' ) . '</label><input id="fsbo-hv-lot" type="number" name="lotSqft" min="' . (int) $r['lotSqft']['min'] . '" max="' . (int) $r['lotSqft']['max'] . '" step="1" inputmode="numeric"></p>';
		$html .= '<p><label for="fsbo-hv-year">' . esc_html__( 'Year built (optional)', 'dos-fsbo-core' ) . '</label><input id="fsbo-hv-year" type="number" name="yearBuilt" min="' . (int) $r['yearBuilt']['min'] . '" max="' . (int) $r['yearBuilt']['max'] . '" step="1" inputmode="numeric"></p>';
		$html .= '<p><button type="submit" class="fsbo-button fsbo-button-primary">' . esc_html__( "See my home's value", 'dos-fsbo-core' ) . '</button></p></form>';

		$html .= '<div class="fsbo-hv-result" data-hv="result" aria-live="polite" hidden></div>';

		$html .= '<form class="fsbo-form fsbo-hv-list" data-hv="list" novalidate hidden>' . Security::honeypot_field();
		$html .= '<p><button type="button" class="fsbo-linkbutton" data-hv="back">' . esc_html__( '← Back to my results', 'dos-fsbo-core' ) . '</button></p>';
		$html .= '<h2>' . esc_html__( 'List it free', 'dos-fsbo-core' ) . '</h2>';
		if ( $config['seller'] ) {
			$html .= '<p>' . esc_html__( 'We will add this home to your dashboard as a draft, with the address and details already filled in.', 'dos-fsbo-core' ) . '</p>';
			$html .= '<p><button type="submit" class="fsbo-button fsbo-button-primary">' . esc_html__( 'Create my draft listing', 'dos-fsbo-core' ) . '</button></p>';
		} else {
			$html .= '<div data-hv="who">';
			$html .= '<p><label for="fsbo-hv-name">' . esc_html__( 'Your name', 'dos-fsbo-core' ) . '</label><input id="fsbo-hv-name" type="text" name="name" autocomplete="name" maxlength="80"></p>';
			$html .= '<p><label for="fsbo-hv-email">' . esc_html__( 'Email', 'dos-fsbo-core' ) . '</label><input id="fsbo-hv-email" type="email" name="email" autocomplete="email"></p>';
			$html .= '<p class="fsbo-check"><label><input type="checkbox" name="terms" value="1"> ' . self::terms_label() . '</label></p>' . $widget;
			$html .= '<p><button type="submit" class="fsbo-button fsbo-button-primary">' . esc_html__( 'Email me a code', 'dos-fsbo-core' ) . '</button></p></div>';
			$html .= '<div data-hv="code" hidden><p data-hv="code-note"></p>';
			$html .= '<p><label for="fsbo-hv-code">' . esc_html__( 'Code', 'dos-fsbo-core' ) . '</label><input id="fsbo-hv-code" class="fsbo-code-input" type="text" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6"></p>';
			$html .= '<p><button type="button" class="fsbo-button fsbo-button-primary" data-hv="confirm">' . esc_html__( 'Finish and list my home', 'dos-fsbo-core' ) . '</button></p>';
			$html .= '<p class="fsbo-hint"><button type="button" class="fsbo-linkbutton" data-hv="resend">' . esc_html__( 'Send a new code', 'dos-fsbo-core' ) . '</button> &middot; <button type="button" class="fsbo-linkbutton" data-hv="other-email">' . esc_html__( 'Use a different email', 'dos-fsbo-core' ) . '</button></p></div>';
		}
		$html .= '</form></div>';
		return $html;
	}

	/** The home page's box: the address row, posted by GET to the home value page. With the tool off: a plain account link. */
	private static function compact_html() {
		if ( ! self::enabled() ) {
			return '<p class="fsbo-hv-compact-off"><a class="fsbo-button fsbo-button-primary" href="' . esc_url( Lifecycle::page_url( 'account' ) ) . '">' . esc_html__( 'Create a seller account', 'dos-fsbo-core' ) . '</a></p>';
		}
		self::suggest();
		$action = Lifecycle::page_url( 'home_value' );
		$html   = '<form class="fsbo-form fsbo-hv-compact" method="get" action="' . esc_url( $action ) . '">';
		// A GET form drops the action's own query string (plain permalinks), so carry it as hidden fields.
		$query = (string) wp_parse_url( $action, PHP_URL_QUERY );
		parse_str( $query, $args );
		foreach ( $args as $key => $value ) {
			if ( is_scalar( $value ) ) {
				$html .= '<input type="hidden" name="' . esc_attr( (string) $key ) . '" value="' . esc_attr( (string) $value ) . '">';
			}
		}
		$html .= self::address_fields( 'fsbo-hvc' );
		$html .= '<p><button type="submit" class="fsbo-button fsbo-button-primary">' . esc_html__( 'Get my free home value', 'dos-fsbo-core' ) . '</button></p></form>';
		return $html;
	}
}
