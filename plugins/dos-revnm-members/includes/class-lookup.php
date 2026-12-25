<?php
/**
 * Add a home by its address or a link to its listing (class-link.php reads those): Google
 * suggestions (DoS City Search's script and key), the city page from City Search, and one property
 * lookup through n8n for the size, beds, baths and year, which the member confirms.
 *
 * The site never sends the address to the webhook. It sends a random one-time ID, and n8n reads the
 * address back over the REST API with its WordPress login. So the webhook needs no shared secret:
 * a made-up ID finds nothing and costs nothing.
 *
 * Google's terms allow keeping its place ID but not its address text, so what is stored is the
 * place ID and the address as the property lookup writes it. The lookup's own value estimate is
 * never read, shown or stored. Pasted links are not stored.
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

	/** The lookup webhook is known. Google's suggestions are a help, not a need: an address can be typed in full. */
	public static function ready() {
		return function_exists( 'dos_city_search_route' ) && self::connected();
	}

	public static function connected() {
		return '' !== (string) get_option( self::URL, '' );
	}

	public static function enqueue() {
		$page = class_exists( '\DOS_Accounts\Settings' ) ? (int) \DOS_Accounts\Settings::get( 'page_id' ) : 0;
		if ( $page && is_page( $page ) && self::ready() && function_exists( 'dos_city_search_enqueue_address' ) && dos_city_search_google_on() ) {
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

	/** The address, or the property ID, behind a one-time ID. Reading it uses it up. */
	public static function claim( $req ) {
		$key = 'revnm_ask_' . $req['id'];
		$ask = get_transient( $key );
		delete_transient( $key );
		if ( ! is_array( $ask ) ) {
			return new \WP_Error( 'gone', 'No such lookup', array( 'status' => 404 ) );
		}
		$res = new \WP_REST_Response( $ask );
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
		if ( ! is_array( $got ) || empty( $got['found'] ) || empty( $got['street'] ) || empty( $got['zip'] ) ) {
			return 'none';
		}
		// Some listing links leave the ZIP out. Their state has to match instead.
		if ( '' !== $asked['zip'] ? (string) $got['zip'] !== substr( $asked['zip'], 0, 5 ) : ! isset( $got['state'] ) || $got['state'] !== $asked['state'] ) {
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
			return 'You can look up ' . self::PER_DAY . ' addresses a day. Try again tomorrow.';
		}
		return count( $times ) >= self::PER_MONTH ? 'You can look up ' . self::PER_MONTH . ' addresses in 30 days. Try again in a few days.' : '';
	}

	/* ---------- Looking up ---------- */

	/** A finished lookup, kept 30 days under the place and unit, so asking again costs nothing. */
	public static function record( $token ) {
		$r = is_string( $token ) && preg_match( '/^[a-f0-9]{32}$/', $token ) ? get_transient( 'revnm_home_' . $token ) : null;
		return is_array( $r ) ? $r : null;
	}

	/** What the member gave: a listing link, a typed address, or a place picked from Google's list. */
	private static function asked( array $in ) {
		$text = static function ( $key, $max ) use ( $in ) {
			return isset( $in[ $key ] ) && is_string( $in[ $key ] ) && strlen( $in[ $key ] ) <= $max && preg_match( '//u', $in[ $key ] ) ? trim( $in[ $key ] ) : '';
		};
		$link = $text( 'link', 2000 );
		if ( '' !== $link ) {
			$url = preg_match( '#^https?://#i', $link ) ? $link : 'https://' . $link;
			$got = Link::from_url( $url );
			if ( $got ) {
				return $got;
			}
			return Link::can_open( $url ) ? array( 'open' => $url ) : self::no_link();
		}
		$typed = $text( 'text', 300 );
		if ( '' !== $typed ) {
			$got = Link::from_text( $typed );
			return $got ? $got : new \WP_Error( 'revnm_address', 'Pick the address from the list, or type all of it, with the city, state and ZIP code.', array( 'status' => 400 ) );
		}
		$place = dos_city_search_clean_lookup( $in );
		if ( '' === $place['street'] || '' === $place['zip'] || '' === $place['state'] || ! $place['cities'] ) {
			return new \WP_Error( 'revnm_address', 'Pick a street address from the list.', array( 'status' => 400 ) );
		}
		$city = self::city( $place );
		if ( is_wp_error( $city ) ) {
			return $city;
		}
		$postal = isset( $in['postal_city'] ) && is_scalar( $in['postal_city'] ) ? mb_substr( sanitize_text_field( (string) $in['postal_city'] ), 0, 100 ) : '';
		$unit   = self::unit_key( $place['unit'] );
		return array(
			'address'  => $place['street'] . ( '' !== $unit ? ' UNIT ' . $unit : '' ) . ', ' . ( '' !== $postal ? $postal : $city['city'] ) . ', ' . $place['state'] . ' ' . substr( $place['zip'], 0, 5 ),
			'street'   => $place['street'],
			'unit'     => $place['unit'],
			'state'    => $place['state'],
			'zip'      => $place['zip'],
			'zpid'     => '',
			'place_id' => $place['place_id'],
			'city'     => $city,
		);
	}

	private static function no_link() {
		return new \WP_Error( 'revnm_link', 'We couldn’t read an address from that link. Type the home’s address instead.', array( 'status' => 400 ) );
	}

	/** The city page a place belongs to. */
	private static function city( array $place ) {
		$hit  = dos_city_search_route( $place );
		$page = $hit ? get_page_by_path( $hit['s'] ) : null;
		$city = $page ? City_Data::city( $page->ID, true ) : null;
		if ( $city ) {
			return $city;
		}
		$name = $place['cities'] ? $place['cities'][0] . ', ' . $place['state'] : 'that city';
		return new \WP_Error( 'revnm_city', 'We don’t have a page for ' . $name . ' yet, so we can’t track a home there.', array( 'status' => 404 ) );
	}

	private static function token( array $asked ) {
		$what = ! empty( $asked['place_id'] ) ? $asked['place_id'] . '|' . self::unit_key( $asked['unit'] ) : strtolower( $asked['zpid'] . '|' . $asked['address'] );
		return md5( $what );
	}

	/**
	 * The home for the member to confirm. Nothing is saved to their account here.
	 *
	 * @param array $in link, or text, or a picked place as DoS City Search's script describes it.
	 * @return array|\WP_Error
	 */
	public static function find( $user_id, array $in ) {
		if ( ! self::ready() ) {
			return new \WP_Error( 'revnm_lookup_off', 'Adding a home isn’t available right now. Please try again later.', array( 'status' => 503 ) );
		}
		$asked = self::asked( $in );
		if ( is_wp_error( $asked ) ) {
			return $asked;
		}
		$paid = false;
		if ( isset( $asked['open'] ) ) {
			$paid = self::charge( $user_id );
			if ( is_wp_error( $paid ) ) {
				return $paid;
			}
			$asked = Link::open( $asked['open'] );
			if ( ! $asked ) {
				return self::no_link();
			}
		}
		$token  = self::token( $asked );
		$record = self::record( $token );
		if ( ! $record ) {
			$paid = $paid ? $paid : self::charge( $user_id );
			$got  = is_wp_error( $paid ) ? $paid : self::ask( $asked );
			if ( is_wp_error( $got ) ) {
				return $got;
			}
			// A property ID is exact. An address isn't.
			$why = '' === $asked['zpid'] ? self::mismatch( $asked, $got ) : ( empty( $got['found'] ) || empty( $got['street'] ) || empty( $got['zip'] ) ? 'none' : '' );
			if ( '' !== $why ) {
				$out = array( 'found' => false, 'reason' => $why );
				if ( 'unit' === $why && ! empty( $got['city'] ) && ! empty( $got['state'] ) ) {
					// Enough to ask again with a unit number, however the address came in.
					$out['place'] = array(
						'street'      => trim( preg_replace( '/\s*(?:\b(?:apartment|apt|unit|suite|ste|lot|trlr|spc)\b\.?|#).*$/i', '', (string) $got['street'] ) ),
						'cities'      => array( (string) $got['city'] ),
						'postal_city' => (string) $got['city'],
						'state'       => (string) $got['state'],
						'zip'         => (string) $got['zip'],
					);
				}
				return $out;
			}
			$city = isset( $asked['city'] ) ? $asked['city'] : self::city(
				dos_city_search_clean_lookup(
					array(
						'cities' => array( isset( $got['city'] ) ? $got['city'] : '' ),
						'state'  => isset( $got['state'] ) ? $got['state'] : '',
						'zip'    => $got['zip'],
					)
				)
			);
			if ( is_wp_error( $city ) ) {
				return $city;
			}
			$record = array(
				'page'     => $city['id'],
				'address'  => mb_substr( sanitize_text_field( (string) $got['street'] ), 0, 120 ),
				'zpid'     => isset( $got['zpid'] ) && is_scalar( $got['zpid'] ) ? substr( preg_replace( '/\D/', '', (string) $got['zpid'] ), 0, 20 ) : '',
				'place_id' => isset( $asked['place_id'] ) ? $asked['place_id'] : '',
				'facts'    => self::facts( $got ),
				'note'     => self::note( $got ),
			);
			set_transient( 'revnm_home_' . $token, $record, self::KEEP );
		}
		if ( ! $record['facts']['sqft'] ) {
			return new \WP_Error( 'revnm_size', 'We found ' . $record['address'] . ', but its records don’t list the living area, so we can’t work out a value range for it.', array( 'status' => 404 ) );
		}
		if ( Homes::has( $user_id, $record['zpid'] ) ) {
			return new \WP_Error( 'revnm_have', 'You already track ' . $record['address'] . '.', array( 'status' => 409 ) );
		}
		$city = City_Data::city( $record['page'] );
		return array(
			'found'   => true,
			'token'   => $token,
			'address' => $record['address'],
			'city'    => $city ? $city['name'] : '',
			'facts'   => $record['facts'],
			'note'    => $record['note'],
		);
	}

	public static function sorry() {
		return new \WP_Error( 'revnm_lookup', 'We couldn’t look that home up right now. Try again in a few minutes.', array( 'status' => 503 ) );
	}

	/**
	 * Count one lookup for this member and the site, before anything goes out, under the member's
	 * lock, so parallel requests can't slip past.
	 *
	 * @return true|\WP_Error
	 */
	private static function charge( $user_id ) {
		if ( get_transient( self::PAUSE ) ) {
			return self::sorry();
		}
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
		return \DOS_Accounts\Security::hit( 'revnm_home_lookup', self::SITE_DAY, DAY_IN_SECONDS ) ? true : self::sorry();
	}

	/**
	 * One call to the webhook. With want "value" it also works out the home's value (class-value.php).
	 *
	 * @return array|\WP_Error
	 */
	public static function ask( array $asked, $timeout = 25 ) {
		return self::call( get_option( self::URL ), array( 'address' => $asked['address'], 'zpid' => $asked['zpid'] ) + ( isset( $asked['want'] ) ? array( 'want' => $asked['want'] ) : array() ), $timeout );
	}

	/**
	 * Hands a webhook a one-time ID for what is asked, and reads its answer. Next_Home uses it too.
	 *
	 * @return array|\WP_Error
	 */
	public static function call( $url, array $what, $timeout ) {
		if ( get_transient( self::PAUSE ) ) {
			return self::sorry();
		}
		$id = wp_generate_password( 32, false );
		set_transient( 'revnm_ask_' . $id, $what, 2 * MINUTE_IN_SECONDS );
		$res = wp_safe_remote_post(
			$url,
			array(
				'timeout' => $timeout,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode( array( 'id' => $id ) ),
			)
		);
		delete_transient( 'revnm_ask_' . $id );
		$got = is_wp_error( $res ) || 200 !== wp_remote_retrieve_response_code( $res ) ? null : json_decode( wp_remote_retrieve_body( $res ), true );
		if ( ! is_array( $got ) || ! isset( $got['found'] ) ) {
			return self::sorry();
		}
		if ( isset( $got['remaining'] ) && is_numeric( $got['remaining'] ) && $got['remaining'] < self::RESERVE ) {
			set_transient( self::PAUSE, 1, 6 * HOUR_IN_SECONDS );
		}
		return $got;
	}
}
