<?php
/**
 * A seller's import from their own Zillow listing.
 *
 * Facts come from the Zillow home already stored on this site (same address key). The description needs a phone check:
 * the seller types the number shown on their Zillow listing, a lookup service compares it, and the description comes back
 * only on a match. The typed phone and the Zillow phone are never stored or logged and never reach the browser.
 *
 * Not proof of ownership: the phone number is shown publicly on the Zillow listing, so anyone can enter it. The result
 * is only a hint for the moderator on the review page. It must never drive auto-approval or any trust decision.
 *
 * @package FSBO
 */

namespace FSBO;

defined( 'ABSPATH' ) || exit;

final class Zillow_Import {

	const CHECK_META    = '_fsbo_zillow_owner_check';
	const VERIFIED_META = '_fsbo_zillow_verified_ts';
	const IMPORTED_META = '_fsbo_zillow_imported_ts';
	const FACTS         = array( 'beds', 'baths', 'sqft', 'lot_sqft', 'year_built', 'property_type', 'price' );
	/** Statuses where the seller may import: nothing live yet (live listings have a locked address), and only where the seller may edit. */
	public static function statuses() {
		return array_values( array_intersect( array( 'draft', 'pending', Data_Model::ST_AWAITING, Data_Model::ST_REJECTED ), Repository::EDITABLE ) );
	}

	public static function hooks() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/* ---------- Settings ---------- */

	public static function lookup_url() {
		$url = (string) get_option( 'fsbo_zillow_lookup_url', '' );
		return 0 === strpos( $url, 'https://' ) ? $url : '';
	}

	public static function lookup_ready() {
		return '' !== self::lookup_url() && '' !== (string) get_option( 'fsbo_zillow_lookup_secret', '' );
	}

	public static function sanitize_url( $value ) {
		$raw = trim( (string) $value );
		$url = esc_url_raw( $raw, array( 'https' ) );
		if ( '' !== $raw && '' === $url && function_exists( 'add_settings_error' ) ) {
			add_settings_error( 'fsbo_zillow_lookup_url', 'fsbo_zillow_lookup_url', __( 'The Zillow lookup address was not saved: it must be a valid https:// address.', 'dos-fsbo-core' ) );
		}
		return $url;
	}

	/** A blank box keeps the stored secret, so it never has to be printed back. */
	public static function sanitize_secret( $value ) {
		$raw   = trim( (string) $value );
		$clean = trim( preg_replace( '/[\x00-\x1F\x7F]/', '', $raw ) );
		if ( '' === $raw ) {
			return (string) get_option( 'fsbo_zillow_lookup_secret', '' );
		}
		// A secret with control characters can't be sent as a header: keep the old one and say so.
		if ( $clean !== $raw ) {
			if ( function_exists( 'add_settings_error' ) ) {
				add_settings_error( 'fsbo_zillow_lookup_secret', 'fsbo_zillow_lookup_secret', __( 'The lookup secret was not changed: it contains control characters.', 'dos-fsbo-core' ) );
			}
			return (string) get_option( 'fsbo_zillow_lookup_secret', '' );
		}
		return $clean;
	}

	/* ---------- Matching ---------- */

	/** The Zillow home on this site at the listing's address (any status but trash), or null. */
	public static function twin( $post ) {
		if ( Zillow::is_zillow( $post ) ) {
			return null;
		}
		$statuses = array_keys( Data_Model::statuses() );
		$twins    = Zillow::twins_of( $post, $statuses );
		return $twins ? $twins[0] : null;
	}

	private static function twin_zpid( $twin ) {
		return $twin ? (string) Repository::get_field( $twin->ID, 'zpid' ) : '';
	}

	/** When the phone entry matched, only while it was made for the Zillow home at the listing's current address. */
	private static function verified_ts( $post_id, $zpid ) {
		$v = get_post_meta( $post_id, self::VERIFIED_META, true );
		return is_array( $v ) && '' !== $zpid && (string) ( $v['zpid'] ?? '' ) === $zpid ? (int) ( $v['ts'] ?? 0 ) : 0;
	}

	/** The address changed: whatever was checked for the old address says nothing about the new one. */
	public static function forget( $post_id ) {
		delete_post_meta( $post_id, self::CHECK_META );
		delete_post_meta( $post_id, self::VERIFIED_META );
		$author = (int) get_post_field( 'post_author', $post_id );
		delete_transient( self::pending_key( $post_id, $author ) );
	}

	/** What owner_view reports: whether to show the box, and whether the phone check already succeeded. */
	public static function state( $post ) {
		$twin = Zillow::is_zillow( $post ) ? null : self::twin( $post );
		$out  = array(
			'match'               => false,
			'verified'            => (bool) self::verified_ts( $post->ID, self::twin_zpid( $twin ) ),
			'descriptionImported' => (bool) get_post_meta( $post->ID, self::IMPORTED_META, true ),
		);
		if ( $twin && (int) $post->post_author === get_current_user_id() && in_array( $post->post_status, self::statuses(), true ) ) {
			$out['match'] = true;
		}
		return $out;
	}

	private static function facts_of( $twin ) {
		$input = array();
		foreach ( self::FACTS as $name ) {
			$value = Repository::get_field( $twin->ID, $name );
			if ( '' !== $value && null !== $value && false !== $value ) {
				$input[ $name ] = $value;
			}
		}
		$clean = Fields::sanitize_set( $input, self::FACTS );
		return $clean['values'];
	}

	/* ---------- Routes ---------- */

	public static function register_routes() {
		$id = '(?P<id>\d+)';
		foreach ( array(
			'zillow-match'       => array( \WP_REST_Server::READABLE, 'rest_match' ),
			'zillow-facts'       => array( \WP_REST_Server::CREATABLE, 'rest_facts' ),
			'zillow-description' => array( \WP_REST_Server::CREATABLE, 'rest_description' ),
		) as $route => $def ) {
			register_rest_route(
				Rest::NAMESPACE_V1,
				"/my/listings/{$id}/{$route}",
				array(
					'methods'             => $def[0],
					'callback'            => array( __CLASS__, $def[1] ),
					'permission_callback' => array( Rest::class, 'is_owner' ),
				)
			);
		}
	}

	/** The seller's own pre-live listing and its Zillow twin, or an error. */
	private static function context( \WP_REST_Request $request ) {
		$post = get_post( (int) $request['id'] );
		if ( (int) $post->post_author !== get_current_user_id() ) {
			return new \WP_Error( 'fsbo_forbidden', __( 'Only the seller can import details for this listing.', 'dos-fsbo-core' ), array( 'status' => 403 ) );
		}
		if ( ! in_array( $post->post_status, self::statuses(), true ) ) {
			return new \WP_Error( 'fsbo_zillow_status', __( 'Details can be imported before the listing goes live.', 'dos-fsbo-core' ), array( 'status' => 409 ) );
		}
		$twin = self::twin( $post );
		if ( ! $twin ) {
			return new \WP_Error( 'fsbo_zillow_nomatch', __( 'We did not find this home on Zillow.', 'dos-fsbo-core' ), array( 'status' => 404 ) );
		}
		return array( $post, $twin );
	}

	private static function body( \WP_REST_Request $request ) {
		$json = $request->get_json_params();
		return is_array( $json ) ? $json : (array) $request->get_body_params();
	}

	/** GET my/listings/{id}/zillow-match: the facts to offer, never the zpid or the Zillow URL. */
	public static function rest_match( \WP_REST_Request $request ) {
		$post = get_post( (int) $request['id'] );
		if ( (int) $post->post_author !== get_current_user_id() ) {
			return new \WP_Error( 'fsbo_forbidden', __( 'Only the seller can import details for this listing.', 'dos-fsbo-core' ), array( 'status' => 403 ) );
		}
		if ( ! in_array( $post->post_status, self::statuses(), true ) ) {
			return new \WP_Error( 'fsbo_zillow_status', __( 'Details can be imported before the listing goes live.', 'dos-fsbo-core' ), array( 'status' => 409 ) );
		}
		$twin = self::twin( $post );
		return rest_ensure_response(
			array(
				'match'                => (bool) $twin,
				'facts'                => $twin ? self::facts_of( $twin ) : null,
				'canImportDescription' => $twin && self::lookup_ready() && '' !== (string) Repository::get_field( $twin->ID, 'zpid' ),
				'verified'             => (bool) self::verified_ts( $post->ID, self::twin_zpid( $twin ) ),
			)
		);
	}

	private static function empty_value( $value ) {
		return '' === $value || null === $value || false === $value;
	}

	/** POST my/listings/{id}/zillow-facts { replace } */
	public static function rest_facts( \WP_REST_Request $request ) {
		$ctx = self::context( $request );
		if ( is_wp_error( $ctx ) ) {
			return $ctx;
		}
		list( $post, $twin ) = $ctx;
		$replace = ! empty( self::body( $request )['replace'] ) && rest_sanitize_boolean( self::body( $request )['replace'] );
		$fill    = array();
		$skipped = array();
		foreach ( self::facts_of( $twin ) as $name => $value ) {
			if ( $replace || self::empty_value( Repository::get_field( $post->ID, $name ) ) ) {
				$fill[ $name ] = $value;
			} else {
				$skipped[] = $name;
			}
		}
		if ( $fill ) {
			Repository::save_fields( $post->ID, $fill );
		}
		$view            = Repository::owner_view( get_post( $post->ID ) );
		$view['zillow']  = array(
			'filled'  => array_keys( $fill ),
			'skipped' => $skipped,
		);
		return rest_ensure_response( $view );
	}

	/** Digits only: 10, or 11 with a leading 1. Anything else is not a phone number. */
	public static function normalize_phone( $phone ) {
		$digits = preg_replace( '/\D+/', '', (string) $phone );
		if ( 11 === strlen( $digits ) && '1' === $digits[0] ) {
			$digits = substr( $digits, 1 );
		}
		return 10 === strlen( $digits ) ? $digits : '';
	}

	private static function record_check( $post_id, $result, $zpid ) {
		$old  = get_post_meta( $post_id, self::CHECK_META, true );
		$old  = is_array( $old ) ? $old : array();
		$data = array(
			'ts'     => time(),
			'result' => $result,
			'zpid'   => (string) $zpid,
			'tries'  => (int) ( $old['tries'] ?? 0 ) + 1,
			'misses' => (int) ( $old['misses'] ?? 0 ) + ( 'no_match' === $result ? 1 : 0 ),
		);
		update_post_meta( $post_id, self::CHECK_META, $data );
		if ( 'match' === $result ) {
			update_post_meta( $post_id, self::VERIFIED_META, array( 'ts' => time(), 'zpid' => (string) $zpid ) );
		}
	}

	private static function pending_key( $post_id, $user_id = null ) {
		return 'fsbo_zl_pending_' . (int) $post_id . '_' . ( null === $user_id ? get_current_user_id() : (int) $user_id );
	}

	private static function save_description( $post, $text ) {
		$text = mb_substr( sanitize_textarea_field( (string) $text ), 0, 10000 );
		$done = wp_update_post( array( 'ID' => $post->ID, 'post_content' => $text ), true );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		update_post_meta( $post->ID, self::IMPORTED_META, time() );
		return rest_ensure_response(
			array(
				'result'  => 'imported',
				'message' => __( 'Description imported. You’ll find it in the Description step.', 'dos-fsbo-core' ),
				'listing' => Repository::owner_view( get_post( $post->ID ) ),
			)
		);
	}

	/** POST my/listings/{id}/zillow-description { phone, replace } */
	public static function rest_description( \WP_REST_Request $request ) {
		$ctx = self::context( $request );
		if ( is_wp_error( $ctx ) ) {
			return $ctx;
		}
		list( $post, $twin ) = $ctx;
		if ( ! self::lookup_ready() ) {
			return new \WP_Error( 'fsbo_zillow_off', __( 'Importing a description is not available right now.', 'dos-fsbo-core' ), array( 'status' => 503 ) );
		}
		$body    = self::body( $request );
		$replace = ! empty( $body['replace'] ) && rest_sanitize_boolean( $body['replace'] );

		// The seller confirmed replacing their text: use the description the matched lookup just returned, no second lookup.
		if ( $replace && ! empty( $body['confirm'] ) ) {
			$pending = get_transient( self::pending_key( $post->ID ) );
			if ( is_string( $pending ) && '' !== $pending ) {
				delete_transient( self::pending_key( $post->ID ) );
				return self::save_description( $post, $pending );
			}
			return new \WP_Error( 'fsbo_zillow_expired', __( 'That took too long. Enter the phone number again.', 'dos-fsbo-core' ), array( 'status' => 410 ) );
		}

		$phone = self::normalize_phone( isset( $body['phone'] ) && is_scalar( $body['phone'] ) ? $body['phone'] : '' );
		if ( '' === $phone ) {
			return new \WP_Error( 'fsbo_zillow_phone', __( 'Enter the 10-digit phone number shown on your Zillow listing.', 'dos-fsbo-core' ), array( 'status' => 400 ) );
		}
		// Limits count attempts that got a real answer from the lookup; an outage or an unreadable answer costs nothing.
		$site_cap = max( 1, (int) apply_filters( 'fsbo_zillow_import_site_cap', 60 ) );
		if ( Security::over( 'zl_listing:' . $post->ID, 5 ) || Security::over( 'zl_user:' . get_current_user_id(), 10 ) ) {
			return new \WP_Error( 'fsbo_rate', __( 'You have tried the phone check too many times today. You can still write your own description.', 'dos-fsbo-core' ), array( 'status' => 429 ) );
		}
		if ( Security::over( 'zl_site', $site_cap ) ) {
			return new \WP_Error( 'fsbo_rate', __( 'The Zillow import is busy today. Try again tomorrow.', 'dos-fsbo-core' ), array( 'status' => 429 ) );
		}
		// One lookup at a time per seller, so a burst of parallel requests can't run past the limits.
		$lock = 'fsbo_zl_lock_' . get_current_user_id();
		if ( get_transient( $lock ) ) {
			return new \WP_Error( 'fsbo_rate', __( 'The Zillow import is busy. Try again in a moment.', 'dos-fsbo-core' ), array( 'status' => 429 ) );
		}
		set_transient( $lock, 1, 30 );

		$zpid     = self::twin_zpid( $twin );
		$response = wp_safe_remote_post(
			self::lookup_url(),
			array(
				'timeout'             => 20,
				'redirection'         => 0,
				'limit_response_size' => 65536,
				'headers'             => array(
					'Content-Type'  => 'application/json',
					'x-fsbo-secret' => (string) get_option( 'fsbo_zillow_lookup_secret', '' ),
				),
				'body'                => wp_json_encode( array( 'zpid' => $zpid, 'phone' => $phone ) ),
			)
		);
		delete_transient( $lock );
		$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		$data = 200 === $code ? json_decode( wp_remote_retrieve_body( $response ), true ) : null;
		// A usable answer has a real boolean "match". Anything else ("Workflow was started", match as a string) is an outage.
		if ( ! is_array( $data ) || ! array_key_exists( 'match', $data ) || ! is_bool( $data['match'] ) ) {
			self::record_check( $post->ID, 'error', $zpid );
			return new \WP_Error( 'fsbo_zillow_down', __( 'The Zillow lookup isn’t available right now.', 'dos-fsbo-core' ), array( 'status' => 502 ) );
		}
		// The service couldn't look the listing up at all: not a mismatch, and not counted.
		foreach ( array( 'found', 'fsbo', 'hasPhone' ) as $flag ) {
			if ( array_key_exists( $flag, $data ) && false === $data[ $flag ] ) {
				self::record_check( $post->ID, 'unavailable', $zpid );
				return rest_ensure_response(
					array(
						'result'  => 'unavailable',
						'message' => __( 'We couldn’t check this Zillow listing. You can still write your own description.', 'dos-fsbo-core' ),
					)
				);
			}
		}
		// A real verdict: now it counts.
		Security::hit( 'zl_listing:' . $post->ID, 5, DAY_IN_SECONDS );
		Security::hit( 'zl_user:' . get_current_user_id(), 10, DAY_IN_SECONDS );
		Security::hit( 'zl_site', $site_cap, DAY_IN_SECONDS );

		if ( true !== $data['match'] ) {
			self::record_check( $post->ID, 'no_match', $zpid );
			return rest_ensure_response(
				array(
					'result'  => 'no_match',
					'message' => __( 'That number doesn’t match the Zillow listing. You can still write your own description.', 'dos-fsbo-core' ),
				)
			);
		}
		self::record_check( $post->ID, 'match', $zpid );
		$text = isset( $data['description'] ) && is_string( $data['description'] ) ? trim( $data['description'] ) : '';
		if ( '' === $text ) {
			return rest_ensure_response(
				array(
					'result'  => 'no_description',
					'message' => __( 'Your Zillow listing has no description to import.', 'dos-fsbo-core' ),
				)
			);
		}
		if ( '' !== trim( (string) $post->post_content ) && ! $replace ) {
			set_transient( self::pending_key( $post->ID ), $text, 10 * MINUTE_IN_SECONDS );
			return rest_ensure_response(
				array(
					'result'      => 'confirm',
					'description' => mb_substr( sanitize_textarea_field( $text ), 0, 10000 ),
					'message'     => __( 'Replace your current description?', 'dos-fsbo-core' ),
				)
			);
		}
		return self::save_description( $post, $text );
	}

	/* ---------- Review page ---------- */

	/**
	 * array( kind, text ) for the review page, or null when the seller never tried the check (or the home has no twin).
	 * Only a hint: the number is public on Zillow, so a match is not proof of ownership.
	 */
	public static function review_check( $post ) {
		if ( Zillow::is_zillow( $post ) ) {
			return null;
		}
		$twins = Zillow::twins_of( $post );
		if ( ! $twins ) {
			return null;
		}
		foreach ( $twins as $twin ) {
			$verified = self::verified_ts( $post->ID, self::twin_zpid( $twin ) );
			if ( $verified ) {
				/* translators: %s: date. */
				return array( 'ok', sprintf( __( 'Seller entered the phone number shown on the Zillow listing (%s)', 'dos-fsbo-core' ), wp_date( 'M j, Y', $verified ) ) );
			}
		}
		$check  = get_post_meta( $post->ID, self::CHECK_META, true );
		$misses = is_array( $check ) ? (int) ( $check['misses'] ?? 0 ) : 0;
		if ( $misses > 0 ) {
			/* translators: %d: number of failed tries. */
			return array( 'warn', sprintf( _n( 'Seller’s phone entry didn’t match the Zillow listing (%d time)', 'Seller’s phone entry didn’t match the Zillow listing (%d times)', $misses, 'dos-fsbo-core' ), $misses ) );
		}
		return null;
	}
}
