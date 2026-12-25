<?php
/**
 * dos-accounts/v1, and the session endpoint cached pages use to find out who is signed in.
 *
 * @package DOS_Accounts
 */

namespace DOS_Accounts;

defined( 'ABSPATH' ) || exit;

final class Rest {

	const NS = 'dos-accounts/v1';

	public static function hooks() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'wp_ajax_dos_accounts_session', array( __CLASS__, 'session' ) );
		add_action( 'wp_ajax_nopriv_dos_accounts_session', array( __CLASS__, 'session' ) );
	}

	/** Permission for every member route here and in other plugins: signed in, nonce checked by core. */
	public static function member_only() {
		if ( Members::is_member() ) {
			return true;
		}
		return new \WP_Error( 'dos_signed_out', __( 'Please sign in again.', 'dos-accounts' ), array( 'status' => 401 ) );
	}

	/** A response no page cache or CDN may keep. */
	public static function reply( $data, $status = 200 ) {
		$res = new \WP_REST_Response( $data, $status );
		$res->header( 'Cache-Control', 'no-store, private' );
		return $res;
	}

	public static function routes() {
		$open   = '__return_true';
		$member = array( __CLASS__, 'member_only' );
		register_rest_route( self::NS, '/code', array( 'methods' => 'POST', 'permission_callback' => $open, 'callback' => array( __CLASS__, 'code' ) ) );
		register_rest_route( self::NS, '/verify', array( 'methods' => 'POST', 'permission_callback' => $open, 'callback' => array( __CLASS__, 'verify' ) ) );
		register_rest_route(
			self::NS,
			'/account',
			array(
				array( 'methods' => 'GET', 'permission_callback' => $member, 'callback' => array( __CLASS__, 'account' ) ),
				array( 'methods' => 'POST', 'permission_callback' => $member, 'callback' => array( __CLASS__, 'update' ) ),
				array( 'methods' => 'DELETE', 'permission_callback' => $member, 'callback' => array( __CLASS__, 'delete' ) ),
			)
		);
		register_rest_route( self::NS, '/export', array( 'methods' => 'GET', 'permission_callback' => $member, 'callback' => array( __CLASS__, 'export' ) ) );
		register_rest_route( self::NS, '/sign-out', array( 'methods' => 'POST', 'permission_callback' => $member, 'callback' => array( __CLASS__, 'sign_out' ) ) );
	}

	/** Page caches can't hold a nonce, so the script asks for one after it loads. */
	public static function session() {
		nocache_headers();
		$user = wp_get_current_user();
		if ( ! Members::is_member( $user ) ) {
			// Pages show the member's version on the hint alone, so a stale one has to go.
			if ( isset( $_COOKIE[ Members::HINT_COOKIE ] ) ) {
				Members::clear_hint();
			}
			$staff = Members::is_staff( $user );
			wp_send_json(
				array(
					'signedIn'   => false,
					'staff'      => $staff,
					// Their own address, to their own login only. Anyone else who types it must not learn it is a staff account.
					'staffEmail' => $staff ? $user->user_email : '',
				)
			);
		}
		Members::touch( $user->ID );
		wp_send_json(
			array(
				'signedIn' => true,
				'first'    => Members::first_name( $user ),
				'email'    => $user->user_email,
				'nonce'    => wp_create_nonce( 'wp_rest' ),
			)
		);
	}

	/** What a sign-in form may pass along: a few short strings. */
	private static function context( $in ) {
		$out = array();
		foreach ( array_slice( is_array( $in ) ? $in : array(), 0, 6, true ) as $k => $v ) {
			if ( is_scalar( $v ) ) {
				$out[ sanitize_key( $k ) ] = substr( sanitize_text_field( (string) $v ), 0, 100 );
			}
		}
		return $out;
	}

	private static function foreign() {
		return Security::same_origin() ? null : new \WP_Error( 'dos_origin', __( 'Please use the form on our site.', 'dos-accounts' ), array( 'status' => 403 ) );
	}

	public static function code( \WP_REST_Request $req ) {
		$bad = self::foreign();
		if ( $bad ) {
			return $bad;
		}
		$email = sanitize_email( (string) ( is_scalar( $req['email'] ) ? $req['email'] : '' ) );
		if ( ! is_email( $email ) ) {
			return new \WP_Error( 'dos_email', __( 'Please enter a full email address.', 'dos-accounts' ), array( 'status' => 400 ) );
		}
		if ( Security::honeypot_tripped( $req[ Security::HONEYPOT ] ) ) {
			// Looks like success to a bot; no code is sent.
			return self::reply( array( 'pending' => wp_generate_password( 32, false ) ) );
		}
		if ( ! Security::turnstile_ok( $req['turnstile'] ) ) {
			return new \WP_Error( 'dos_turnstile', __( 'Please complete the check that you are human, then try again.', 'dos-accounts' ), array( 'status' => 400 ) );
		}
		$pending = Codes::start( $email, self::context( $req['context'] ) );
		return is_wp_error( $pending ) ? $pending : self::reply( array( 'pending' => $pending ) );
	}

	public static function verify( \WP_REST_Request $req ) {
		$bad = self::foreign();
		if ( $bad ) {
			return $bad;
		}
		$entry = Codes::verify( $req['pending'], $req['code'] );
		if ( is_wp_error( $entry ) ) {
			return $entry;
		}
		$user = Members::sign_in( $entry['email'], $entry['context'] );
		return is_wp_error( $user ) ? $user : self::reply( array( 'ok' => true ) );
	}

	public static function account() {
		$user  = wp_get_current_user();
		$lists = array();
		foreach ( Lists::all() as $id => $list ) {
			$lists[] = array(
				'id'          => $id,
				'label'       => $list['label'],
				'description' => $list['description'],
				'on'          => Lists::is_on( $user->ID, $id ),
			);
		}
		return self::reply(
			array(
				'email'  => $user->user_email,
				'first'  => Members::first_name( $user ),
				'lists'  => $lists,
				'paused' => Lists::is_paused( $user->ID ),
			)
		);
	}

	public static function update( \WP_REST_Request $req ) {
		$user = wp_get_current_user();
		if ( is_string( $req['first'] ) ) {
			$first = trim( mb_substr( sanitize_text_field( $req['first'] ), 0, 40 ) );
			wp_update_user(
				array(
					'ID'           => $user->ID,
					'first_name'   => $first,
					'display_name' => '' !== $first ? $first : __( 'Member', 'dos-accounts' ),
				)
			);
		}
		if ( is_array( $req['lists'] ) ) {
			foreach ( $req['lists'] as $id => $on ) {
				if ( Lists::set( $user->ID, sanitize_key( $id ), (bool) $on ) && $on ) {
					Lists::resume( $user->ID );
				}
			}
		}
		wp_set_current_user( 0 );
		wp_set_current_user( $user->ID );
		return self::account();
	}

	public static function delete( \WP_REST_Request $req ) {
		if ( 'delete' !== strtolower( trim( (string) $req['confirm'] ) ) ) {
			return new \WP_Error( 'dos_confirm', __( 'Type DELETE to confirm.', 'dos-accounts' ), array( 'status' => 400 ) );
		}
		$id = get_current_user_id();
		if ( ! Members::delete( $id ) ) {
			return new \WP_Error( 'dos_delete', __( 'Your account could not be deleted. Please try again.', 'dos-accounts' ), array( 'status' => 500 ) );
		}
		Members::end_session();
		return self::reply( array( 'ok' => true ) );
	}

	public static function export() {
		return self::reply( Privacy::export( wp_get_current_user() ) );
	}

	public static function sign_out() {
		Members::end_session();
		return self::reply( array( 'ok' => true ) );
	}
}
