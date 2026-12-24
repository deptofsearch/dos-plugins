<?php
/**
 * Add a home by its address: Google suggestions (DoS City Search's script and key), the city page
 * from City Search, and one property lookup through n8n for the size, beds, baths and year.
 *
 * The site never sends the address to the webhook. It sends a random one-time ID, and n8n reads the
 * address back over the REST API with its WordPress login. So the webhook needs no shared secret:
 * a made-up ID finds nothing and costs nothing.
 *
 * Google's terms allow keeping its place ID but not its address text, so what is stored is the
 * place ID and the address as the property lookup writes it. The lookup's own value estimate is
 * never read, shown or stored.
 *
 * @package DOS_REVNM_Members
 */

namespace REVNM_Members;

defined( 'ABSPATH' ) || exit;

final class Lookup {

	const URL       = 'revnm_members_lookup_url';
	const LOG       = 'revnm_lookups';
	const PAUSE     = 'revnm_lookup_pause';
	const PER_DAY   = 5;
	const PER_MONTH = 20;
	const SITE_DAY  = 100;
	/** Requests left on the shared property data plan before member lookups stop. */
	const RESERVE   = 20000;
	const KEEP      = 30 * DAY_IN_SECONDS;

	public static function hooks() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ), 20 );
	}

	public static function routes() {
		$n8n = static function () {
			return current_user_can( 'edit_others_pages' );
		};
		register_rest_route( 'revnm/v1', '/home-lookup', array( 'methods' => 'POST', 'permission_callback' => $n8n, 'callback' => array( __CLASS__, 'connect' ) ) );
		register_rest_route( 'revnm/v1', '/home-lookup/(?P<id>[A-Za-z0-9]{32})', array( 'methods' => 'GET', 'permission_callback' => $n8n, 'callback' => array( __CLASS__, 'claim' ) ) );
	}

	/** Google suggestions are set up and the lookup webhook is known. Without both, homes are typed in. */
	public static function ready() {
		return function_exists( 'dos_city_search_google_on' ) && function_exists( 'dos_city_search_route' ) && dos_city_search_google_on() && '' !== (string) get_option( self::URL, '' );
	}

	public static function enqueue() {
		$page = class_exists( '\DOS_Accounts\Settings' ) ? (int) \DOS_Accounts\Settings::get( 'page_id' ) : 0;
		if ( $page && is_page( $page ) && self::ready() && function_exists( 'dos_city_search_enqueue_address' ) ) {
			dos_city_search_enqueue_address();
		}
	}

	/** n8n tells the site where its webhook is. An empty url turns address lookup off. */
	public static function connect( $req ) {
		$url = is_string( $req['url'] ) ? esc_url_raw( trim( $req['url'] ), array( 'https' ) ) : '';
		if ( '' === $url && '' !== $req['url'] ) {
			return new \WP_Error( 'bad_url', 'url must be an https address, or empty to turn lookups off', array( 'status' => 400 ) );
		}
		update_option( self::URL, $url );
		return array( 'connected' => '' !== $url );
	}

	/** The address behind a one-time ID. Reading it uses it up. */
	public static function claim( $req ) {
		$key     = 'revnm_ask_' . $req['id'];
		$address = get_transient( $key );
		delete_transient( $key );
		if ( ! is_string( $address ) || '' === $address ) {
			return new \WP_Error( 'gone', 'No such lookup', array( 'status' => 404 ) );
		}
		$res = new \WP_REST_Response( array( 'address' => $address ) );
		$res->header( 'Cache-Control', 'no-store' );
		return $res;
	}

	/* ---------- Rules (no WordPress needed) ---------- */

	/** "Apt. 4-B", "#4b" and "Unit 4 B" are the same unit. */
	public static function unit_key( $unit ) {
		$unit = preg_replace( '/\b(apartment|apt|unit|suite|ste|number|no|lot|trlr|spc|space)\b\.?/i', '', (string) $unit );
		return strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', $unit ) );
	}

	/** The unit at the end of a street line, or ''. */
	public static function unit_in( $street ) {
		return preg_match( '/(?:\b(?:apartment|apt|unit|suite|ste|lot|trlr|spc)\b\.?|#)\s*#?\s*([A-Za-z0-9-]+)\s*$/i', (string) $street, $m ) ? self::unit_key( $m[1] ) : '';
	}

	/**
	 * Whether the record that came back is the home that was asked for. The lookup answers a wrong
	 * or partial address with its nearest guess.
	 *
	 * @return string '' when it is, 'unit' when a unit number is needed or differs, else 'none'.
	 */
	public static function mismatch( array $asked, $got ) {
		if ( ! is_array( $got ) || empty( $got['found'] ) || empty( $got['street'] ) || empty( $got['zip'] ) || (string) $got['zip'] !== substr( $asked['zip'], 0, 5 ) ) {
			return 'none';
		}
		$number = static function ( $s ) {
			return strtoupper( (string) strtok( trim( (string) $s ), ' ' ) );
		};
		if ( $number( $asked['street'] ) !== $number( $got['street'] ) ) {
			return 'none';
		}
		$want = self::unit_key( $asked['unit'] );
		if ( self::unit_in( $got['street'] ) !== $want ) {
			return 'unit';
		}
		return '' === $want && isset( $got['homeType'] ) && 'APARTMENT' === $got['homeType'] ? 'unit' : '';
	}

	/** The record's facts, in the names and limits a saved home uses. Unknown ones are 0. */
	public static function facts( array $got ) {
		$n = static function ( $key, $min, $max ) use ( $got ) {
			$v = isset( $got[ $key ] ) && is_numeric( $got[ $key ] ) ? (float) $got[ $key ] : 0;
			return $v >= $min && $v <= $max ? $v : 0;
		};
		$type = isset( $got['homeType'] ) ? (string) $got['homeType'] : '';
		return array(
			'type'  => in_array( $type, array( 'CONDO', 'TOWNHOUSE' ), true ) ? 'condo' : 'house',
			'sqft'  => (int) round( $n( 'sqft', 200, 20000 ) ),
			'beds'  => (int) $n( 'beds', 1, 20 ),
			'baths' => round( $n( 'baths', 0.5, 20 ) * 2 ) / 2,
			'built' => (int) $n( 'built', 1700, (int) gmdate( 'Y' ) + 1 ),
			'zip'   => (string) $got['zip'],
		);
	}

	/** Records of these are compared with houses for want of anything closer, so say so. */
	public static function note( array $got ) {
		$odd = array( 'MULTI_FAMILY' => 'a multi-family home', 'MANUFACTURED' => 'a manufactured home', 'LOT' => 'a lot' );
		$t   = isset( $got['homeType'] ) ? (string) $got['homeType'] : '';
		return isset( $odd[ $t ] ) ? 'The records list this as ' . $odd[ $t ] . '. We compare it with single-family houses, so the range may be off.' : '';
	}

	/** @return string '' or why this member can't look up another address. */
	public static function over( array $times, $now ) {
		$day = count(
			array_filter(
				$times,
				static function ( $t ) use ( $now ) {
					return $t > $now - DAY_IN_SECONDS;
				}
			)
		);
		if ( $day >= self::PER_DAY ) {
			return 'You can look up ' . self::PER_DAY . ' addresses a day. Try again tomorrow, or enter the details by hand.';
		}
		return count( $times ) >= self::PER_MONTH ? 'You can look up ' . self::PER_MONTH . ' addresses in 30 days. You can still enter the details by hand.' : '';
	}

	/* ---------- Looking up ---------- */

	/** A finished lookup, kept 30 days under the place and unit, so asking again costs nothing. */
	public static function record( $token ) {
		$r = is_string( $token ) && preg_match( '/^[a-f0-9]{32}$/', $token ) ? get_transient( 'revnm_home_' . $token ) : null;
		return is_array( $r ) ? $r : null;
	}

	/**
	 * @param array $in The place the member picked, as DoS City Search's script describes it.
	 * @return array|\WP_Error
	 */
	public static function find( $user_id, array $in ) {
		if ( ! self::ready() ) {
			return new \WP_Error( 'revnm_lookup_off', 'Address lookup is off right now. Please enter the details by hand.', array( 'status' => 503 ) );
		}
		$place = dos_city_search_clean_lookup( $in );
		if ( '' === $place['place_id'] || '' === $place['street'] || '' === $place['zip'] || '' === $place['state'] ) {
			return new \WP_Error( 'revnm_address', 'Pick a street address from the list.', array( 'status' => 400 ) );
		}
		$hit  = dos_city_search_route( $place );
		$page = $hit ? get_page_by_path( $hit['s'] ) : null;
		$city = $page ? City_Data::city( $page->ID, true ) : null;
		if ( ! $city ) {
			$name = $place['cities'] ? $place['cities'][0] . ', ' . $place['state'] : 'that city';
			return new \WP_Error( 'revnm_city', 'We don’t have a page for ' . $name . ' yet, so we can’t track a home there.', array( 'status' => 404 ) );
		}
		$out    = array(
			'found' => false,
			'page'  => $city['id'],
			'city'  => $city['name'],
			'zip'   => substr( $place['zip'], 0, 5 ),
		);
		$token  = md5( $place['place_id'] . '|' . self::unit_key( $place['unit'] ) );
		$record = self::record( $token );
		if ( ! $record ) {
			$postal = isset( $in['postal_city'] ) && is_scalar( $in['postal_city'] ) ? mb_substr( sanitize_text_field( (string) $in['postal_city'] ), 0, 100 ) : '';
			$unit   = self::unit_key( $place['unit'] );
			$got    = self::ask(
				$user_id,
				$place['street'] . ( '' !== $unit ? ' UNIT ' . $unit : '' ) . ', ' . ( '' !== $postal ? $postal : $city['city'] ) . ', ' . $place['state'] . ' ' . $out['zip']
			);
			if ( is_wp_error( $got ) ) {
				return $got;
			}
			$why = self::mismatch( $place, $got );
			if ( '' !== $why ) {
				return $out + array( 'reason' => $why );
			}
			$record = array(
				'page'     => $city['id'],
				'address'  => mb_substr( sanitize_text_field( (string) $got['street'] ), 0, 120 ),
				'zpid'     => isset( $got['zpid'] ) && is_scalar( $got['zpid'] ) ? substr( preg_replace( '/\D/', '', (string) $got['zpid'] ), 0, 20 ) : '',
				'place_id' => $place['place_id'],
				'facts'    => self::facts( $got ),
				'note'     => self::note( $got ),
			);
			set_transient( 'revnm_home_' . $token, $record, self::KEEP );
		}
		if ( Homes::has( $user_id, $record['zpid'] ) ) {
			return new \WP_Error( 'revnm_have', 'You already track ' . $record['address'] . '.', array( 'status' => 409 ) );
		}
		return array(
			'found'   => true,
			'token'   => $token,
			'address' => $record['address'],
			'facts'   => $record['facts'],
			'note'    => $record['note'],
		) + $out;
	}

	private static function ask( $user_id, $address ) {
		$sorry = new \WP_Error( 'revnm_lookup', 'We couldn’t look that address up right now. Try again in a minute, or enter the details by hand.', array( 'status' => 503 ) );
		if ( get_transient( self::PAUSE ) ) {
			return $sorry;
		}
		// Counted before asking, under the member's lock, so parallel requests can't slip past.
		$ok = \DOS_Accounts\Store::locked(
			$user_id,
			static function () use ( $user_id ) {
				$now   = time();
				$times = array_values(
					array_filter(
						array_map( 'intval', (array) get_user_meta( $user_id, self::LOG, true ) ),
						static function ( $t ) use ( $now ) {
							return $t > $now - self::KEEP;
						}
					)
				);
				$why   = self::over( $times, $now );
				if ( '' !== $why ) {
					return new \WP_Error( 'revnm_lookups', $why, array( 'status' => 429 ) );
				}
				$times[] = $now;
				update_user_meta( $user_id, self::LOG, $times );
				return true;
			}
		);
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		if ( ! \DOS_Accounts\Security::hit( 'revnm_home_lookup', self::SITE_DAY, DAY_IN_SECONDS ) ) {
			return $sorry;
		}
		$id = wp_generate_password( 32, false );
		set_transient( 'revnm_ask_' . $id, $address, 2 * MINUTE_IN_SECONDS );
		$res = wp_safe_remote_post(
			get_option( self::URL ),
			array(
				'timeout' => 25,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode( array( 'id' => $id ) ),
			)
		);
		delete_transient( 'revnm_ask_' . $id );
		$got = is_wp_error( $res ) || 200 !== wp_remote_retrieve_response_code( $res ) ? null : json_decode( wp_remote_retrieve_body( $res ), true );
		if ( ! is_array( $got ) || ! isset( $got['found'] ) ) {
			return $sorry;
		}
		if ( isset( $got['remaining'] ) && is_numeric( $got['remaining'] ) && $got['remaining'] < self::RESERVE ) {
			set_transient( self::PAUSE, 1, 6 * HOUR_IN_SECONDS );
		}
		return $got;
	}
}
