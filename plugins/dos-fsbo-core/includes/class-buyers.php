<?php
/**
 * Buyer accounts with emailed sign-in codes. No password: a buyer proves they own their email
 * by typing a 6-digit code, and that creates (or signs in to) a buyer account.
 *
 * - Codes are 6 digits, stored only as an HMAC, valid 10 minutes, 5 tries.
 * - Each pending code is bound to the browser that asked for it (an HttpOnly cookie whose hash
 *   is stored with the code), so a code or link cannot sign someone else in (login CSRF).
 * - Only buyer accounts are signed in by code. An email that belongs to a seller or staff
 *   account can still send a message once verified, but is never signed in this way.
 *
 * @package FSBO
 */

namespace FSBO;

defined( 'ABSPATH' ) || exit;

final class Buyers {

	const ROLE        = 'fsbo_buyer';
	const COOKIE      = 'fsbo_pc';
	const TTL         = 10 * MINUTE_IN_SECONDS;
	const MAX_TRIES   = 5;
	const SESSION_DAYS = 30;

	public static function hooks() {
		add_action( 'wp_ajax_fsbo_session', array( __CLASS__, 'ajax_session' ) );
		add_action( 'wp_ajax_nopriv_fsbo_session', array( __CLASS__, 'ajax_session' ) );
		add_action( 'admin_init', array( __CLASS__, 'keep_out_of_admin' ) );
		add_filter( 'show_admin_bar', array( __CLASS__, 'hide_admin_bar' ) );
		add_filter( 'auth_cookie_expiration', array( __CLASS__, 'session_length' ), 10, 3 );
		add_action( 'admin_post_nopriv_fsbo_buyer_code', array( __CLASS__, 'handle_code_request' ) );
		add_action( 'admin_post_fsbo_buyer_code', array( __CLASS__, 'handle_code_request' ) );
		add_action( 'admin_post_nopriv_fsbo_buyer_verify', array( __CLASS__, 'handle_verify' ) );
		add_action( 'admin_post_fsbo_buyer_verify', array( __CLASS__, 'handle_verify' ) );
		add_filter( 'wp_is_application_passwords_available_for_user', array( __CLASS__, 'no_app_passwords' ), 10, 2 );
	}

	public static function no_app_passwords( $available, $user ) {
		return $user instanceof \WP_User && self::is_buyer( $user ) ? false : $available;
	}

	/* ---------- Role ---------- */

	public static function install() {
		if ( ! get_role( self::ROLE ) ) {
			add_role( self::ROLE, __( 'Buyer', 'dos-fsbo-core' ), array( 'read' => true ) );
		}
	}

	public static function uninstall() {
		remove_role( self::ROLE );
	}

	/** A buyer account that is not also a seller or site staff. */
	public static function is_buyer( $user = null ) {
		$user = $user ? $user : wp_get_current_user();
		return $user && $user->exists() && in_array( self::ROLE, (array) $user->roles, true ) && ! user_can( $user, 'edit_fsbo_listings' );
	}

	public static function keep_out_of_admin() {
		global $pagenow;
		if ( ! self::is_buyer() || wp_doing_ajax() || 'admin-post.php' === $pagenow ) {
			return;
		}
		wp_safe_redirect( Lifecycle::page_url( 'thread' ) );
		exit;
	}

	public static function hide_admin_bar( $show ) {
		return self::is_buyer() ? false : $show;
	}

	/** Buyers stay signed in for 30 days ("remember me" is always on for them). */
	public static function session_length( $length, $user_id, $remember ) {
		$user = get_userdata( $user_id );
		return $user && self::is_buyer( $user ) ? self::SESSION_DAYS * DAY_IN_SECONDS : $length;
	}

	/**
	 * Who may send a message without a code: a signed-in buyer, a seller who confirmed their email,
	 * or site staff.
	 */
	public static function verified_sender() {
		$user = wp_get_current_user();
		if ( ! $user->exists() ) {
			return null;
		}
		if ( self::is_buyer( $user ) || Accounts::is_verified( $user->ID ) || user_can( $user, 'edit_others_fsbo_listings' ) ) {
			return $user;
		}
		return null;
	}

	/* ---------- Codes ---------- */

	private static function code_hash( $pending_id, $code ) {
		return hash_hmac( 'sha256', $pending_id . '|' . $code, wp_salt( 'nonce' ) );
	}

	private static function key( $pending_id ) {
		return 'fsbo_pending_' . $pending_id;
	}

	/**
	 * Start a code: store the pending action, email the code, bind it to this browser.
	 *
	 * @param string $email   Address to verify.
	 * @param string $purpose message | signin | seller_start | seller_signin (or any other label; it is only matched on verify).
	 * @param array  $payload Data to act on once verified.
	 * @param array  $wording Optional { subject, lines }: "%s" in the subject and "{code}" in a line are replaced by the code.
	 *                        Default: the wording for the purpose.
	 * @return string|\WP_Error Pending ID.
	 */
	public static function start( $email, $purpose, array $payload, array $wording = array() ) {
		$email = strtolower( $email );
		// An address that has had 10 wrong codes today gets no more codes until tomorrow.
		if ( (int) get_transient( 'fsbo_codefail_' . md5( $email ) ) >= 10 ) {
			return new \WP_Error( 'fsbo_rate', __( 'Too many wrong codes for this address today. Please try again tomorrow.', 'dos-fsbo-core' ), array( 'status' => 429 ) );
		}
		if ( ! Security::hit( 'code_email:' . $email, 5, HOUR_IN_SECONDS ) || ! Security::hit( 'code_ip:' . Security::ip_hash(), 10, HOUR_IN_SECONDS ) ) {
			return new \WP_Error( 'fsbo_rate', __( 'Too many codes were requested. Please wait a few minutes and try again.', 'dos-fsbo-core' ), array( 'status' => 429 ) );
		}
		$pending_id = wp_generate_password( 32, false );
		$code       = str_pad( (string) wp_rand( 0, 999999 ), 6, '0', STR_PAD_LEFT );
		$browser    = wp_generate_password( 32, false );
		set_transient(
			self::key( $pending_id ),
			array(
				'email'   => $email,
				'purpose' => $purpose,
				'payload' => $payload,
				'hash'    => self::code_hash( $pending_id, $code ),
				'browser' => hash( 'sha256', $browser ),
				'tries'   => 0,
				'expires' => time() + self::TTL,
			),
			self::TTL
		);
		self::set_browser_cookie( $browser );

		$wording = $wording ? $wording : self::wording( $purpose, $payload );
		Mailer::send(
			$email,
			sprintf( $wording['subject'], $code ),
			array_map(
				static function ( $line ) use ( $code ) {
					return str_replace( '{code}', $code, $line );
				},
				$wording['lines']
			)
		);
		return $pending_id;
	}

	/** Email subject and lines per purpose. Every subject starts "Your code: " and carries the code once. */
	public static function wording( $purpose, array $payload = array() ) {
		if ( in_array( $purpose, array( 'seller_start', 'seller_signin' ), true ) ) {
			return array(
				'subject' => 'Your code: %s',
				'lines'   => array(
					'Your code is {code}.',
					'seller_start' === $purpose ? 'Enter it on the site to finish listing your home.' : 'Enter it on the site to sign in.',
					'',
					"It expires in 10 minutes. If you didn't ask for this, ignore this email.",
				),
			);
		}
		$what = 'message' === $purpose && ! empty( $payload['listing_id'] )
			? sprintf( Zillow::is_zillow( (int) $payload['listing_id'] ) ? 'to save your message about %s' : 'to send your message about %s', Mailer::address_line( (int) $payload['listing_id'] ) )
			: 'to sign in and see your messages';
		return array(
			'subject' => 'Your code: %s',
			'lines'   => array(
				sprintf( 'Enter this code %s:', $what ),
				'',
				'{code}',
				'',
				'It expires in 10 minutes. If you did not ask for it, you can ignore this email.',
			),
		);
	}

	private static function set_browser_cookie( $value ) {
		if ( headers_sent() ) {
			return;
		}
		setcookie(
			self::COOKIE,
			$value,
			array(
				'expires'  => time() + self::TTL,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => COOKIE_DOMAIN,
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
		$_COOKIE[ self::COOKIE ] = $value;
	}

	/**
	 * Check a code. On success the pending entry is used up and returned.
	 *
	 * @return array|\WP_Error { email, purpose, payload }
	 */
	public static function verify( $pending_id, $code ) {
		global $wpdb;
		$pending_id = is_string( $pending_id ) && preg_match( '/^[A-Za-z0-9]{32}$/', $pending_id ) ? $pending_id : '';
		if ( '' === $pending_id ) {
			return new \WP_Error( 'fsbo_code_expired', __( 'That code has expired. Ask for a new one.', 'dos-fsbo-core' ), array( 'status' => 400 ) );
		}
		// One check at a time per code, so parallel guesses cannot all read "0 tries" (or two
		// correct submissions both act). MySQL named lock; released below on every path.
		$lock = 'fsbo_p_' . $pending_id;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) {
			return new \WP_Error( 'fsbo_rate', __( 'Too many tries. Please wait a few minutes.', 'dos-fsbo-core' ), array( 'status' => 429 ) );
		}
		$result = self::verify_locked( $pending_id, $code );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		return $result;
	}

	private static function verify_locked( $pending_id, $code ) {
		$code       = is_scalar( $code ) ? preg_replace( '/\D/', '', (string) $code ) : '';
		$entry      = $pending_id ? get_transient( self::key( $pending_id ) ) : false;
		if ( ! is_array( $entry ) || $entry['expires'] < time() ) {
			return new \WP_Error( 'fsbo_code_expired', __( 'That code has expired. Ask for a new one.', 'dos-fsbo-core' ), array( 'status' => 400 ) );
		}
		$browser = isset( $_COOKIE[ self::COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) : '';
		if ( '' === $browser || ! hash_equals( $entry['browser'], hash( 'sha256', $browser ) ) ) {
			return new \WP_Error( 'fsbo_code_browser', __( 'Enter the code in the same browser where you asked for it.', 'dos-fsbo-core' ), array( 'status' => 400 ) );
		}
		if ( $entry['tries'] >= self::MAX_TRIES ) {
			delete_transient( self::key( $pending_id ) );
			return new \WP_Error( 'fsbo_code_locked', __( 'Too many wrong codes. Ask for a new one.', 'dos-fsbo-core' ), array( 'status' => 429 ) );
		}
		if ( 6 !== strlen( $code ) || ! hash_equals( $entry['hash'], self::code_hash( $pending_id, $code ) ) ) {
			++$entry['tries'];
			$fail_key = 'fsbo_codefail_' . md5( $entry['email'] );
			set_transient( $fail_key, (int) get_transient( $fail_key ) + 1, DAY_IN_SECONDS );
			set_transient( self::key( $pending_id ), $entry, max( 1, $entry['expires'] - time() ) );
			$left = self::MAX_TRIES - $entry['tries'];
			return new \WP_Error(
				'fsbo_code_wrong',
				$left > 0
					/* translators: %d: tries left. */
					? sprintf( _n( 'That code is not right. %d try left.', 'That code is not right. %d tries left.', $left, 'dos-fsbo-core' ), $left )
					: __( 'Too many wrong codes. Ask for a new one.', 'dos-fsbo-core' ),
				array( 'status' => 400 )
			);
		}
		delete_transient( self::key( $pending_id ) );
		return $entry;
	}

	/**
	 * The verified email's account: find or create a buyer, and sign in buyers only.
	 *
	 * @return array{user_id:int, signed_in:bool}
	 */
	public static function account_for( $email, $name ) {
		$user = get_user_by( 'email', $email );
		if ( ! $user ) {
			$local = sanitize_user( strstr( $email, '@', true ), true );
			$login = 'buyer-' . substr( '' !== $local ? $local : 'b', 0, 20 );
			while ( username_exists( $login ) ) {
				$login = substr( $login, 0, 26 ) . wp_rand( 100, 9999 );
			}
			$name    = '' !== $name ? $name : $local;
			$user_id = wp_insert_user(
				array(
					'user_login'           => $login,
					'user_email'           => $email,
					'user_pass'            => wp_generate_password( 40, true, true ),
					'display_name'         => $name,
					'first_name'           => $name,
					'nickname'             => $name,
					'user_nicename'        => 'buyer-' . strtolower( wp_generate_password( 10, false ) ),
					'role'                 => self::ROLE,
					'show_admin_bar_front' => 'false',
				)
			);
			if ( is_wp_error( $user_id ) ) {
				return array( 'user_id' => 0, 'signed_in' => false );
			}
			$user = get_userdata( $user_id );
		}
		if ( self::is_buyer( $user ) ) {
			wp_set_current_user( $user->ID );
			wp_set_auth_cookie( $user->ID, true );
			return array( 'user_id' => (int) $user->ID, 'signed_in' => true );
		}
		return array( 'user_id' => (int) $user->ID, 'signed_in' => false );
	}

	/* ---------- Session for cached pages ---------- */

	/** Listing pages may be cached, so the contact form asks who is signed in after it loads. */
	public static function ajax_session() {
		nocache_headers();
		$user = self::verified_sender();
		wp_send_json(
			$user
				? array(
					'signedIn'    => true,
					'name'        => $user->display_name,
					'email'       => $user->user_email,
					'nonce'       => wp_create_nonce( 'wp_rest' ),
					'messagesUrl' => Lifecycle::page_url( 'thread' ),
					// wp_logout_url() is HTML-escaped (&amp;); the script sets it as an href, so decode it.
					'signOutUrl'  => wp_specialchars_decode( wp_logout_url( isset( $_SERVER['HTTP_REFERER'] ) ? esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : home_url( '/' ) ) ),
				)
				: array( 'signedIn' => false )
		);
	}

	/* ---------- Sign in from the My messages page (no JavaScript needed) ---------- */

	public static function handle_code_request() {
		$page = Lifecycle::page_url( 'thread' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		$trap  = isset( $_POST[ Security::HONEYPOT ] ) && Security::honeypot_tripped( wp_unslash( $_POST[ Security::HONEYPOT ] ) );
		$token = isset( $_POST['cf-turnstile-response'] ) ? sanitize_text_field( wp_unslash( $_POST['cf-turnstile-response'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( ! is_email( $email ) ) {
			wp_safe_redirect( add_query_arg( 'fsbo_notice', 'bad_email', $page ) );
			exit;
		}
		if ( ! Security::turnstile_ok( $token ) ) {
			wp_safe_redirect( add_query_arg( 'fsbo_notice', 'bot', $page ) );
			exit;
		}
		// Same next step whether or not the address has an account; a honeypot hit gets a dead code.
		$pending = $trap ? wp_generate_password( 32, false ) : self::start( $email, 'signin', array() );
		if ( is_wp_error( $pending ) ) {
			wp_safe_redirect( add_query_arg( 'fsbo_notice', 'rate', $page ) );
			exit;
		}
		wp_safe_redirect( add_query_arg( array( 'step' => 'code', 'p' => $pending ), $page ) );
		exit;
	}

	/** The address a pending code was sent to, for the "we sent a code to…" line (no email in URLs). */
	public static function pending_email( $pending_id ) {
		$entry = is_string( $pending_id ) && preg_match( '/^[A-Za-z0-9]{32}$/', $pending_id ) ? get_transient( self::key( $pending_id ) ) : false;
		return is_array( $entry ) ? $entry['email'] : '';
	}

	/** Fixed texts for the messages page, keyed by code (never free text from the URL). */
	public static function error_text( $code, $left = 0 ) {
		switch ( $code ) {
			case 'wrong':
				/* translators: %d: tries left. */
				return $left > 0 ? sprintf( _n( 'That code is not right. %d try left.', 'That code is not right. %d tries left.', $left, 'dos-fsbo-core' ), $left ) : __( 'Too many wrong codes. Ask for a new one.', 'dos-fsbo-core' );
			case 'expired':
				return __( 'That code has expired. Ask for a new one.', 'dos-fsbo-core' );
			case 'browser':
				return __( 'Enter the code in the same browser where you asked for it.', 'dos-fsbo-core' );
			case 'locked':
				return __( 'Too many wrong codes. Ask for a new one.', 'dos-fsbo-core' );
			case 'rate':
				return __( 'Too many tries. Please wait a few minutes.', 'dos-fsbo-core' );
		}
		return '';
	}

	public static function handle_verify() {
		$page = Lifecycle::page_url( 'thread' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$pending = isset( $_POST['p'] ) ? sanitize_text_field( wp_unslash( $_POST['p'] ) ) : '';
		$code    = isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( ! Security::hit( 'code_try_ip:' . Security::ip_hash(), 20, HOUR_IN_SECONDS ) ) {
			wp_safe_redirect( add_query_arg( 'fsbo_error', 'rate', $page ) );
			exit;
		}
		$entry = self::verify( $pending, $code );
		if ( ! is_wp_error( $entry ) && 'signin' !== $entry['purpose'] ) {
			$entry = new \WP_Error( 'fsbo_code_expired', '' );
		}
		if ( is_wp_error( $entry ) ) {
			$map  = array(
				'fsbo_code_wrong'   => 'wrong',
				'fsbo_code_expired' => 'expired',
				'fsbo_code_browser' => 'browser',
				'fsbo_code_locked'  => 'locked',
				'fsbo_rate'         => 'rate',
			);
			$key  = isset( $map[ $entry->get_error_code() ] ) ? $map[ $entry->get_error_code() ] : 'expired';
			$args = array( 'fsbo_error' => $key );
			if ( 'wrong' === $key ) {
				$data          = get_transient( self::key( $pending ) );
				$args['step']  = 'code';
				$args['p']     = $pending;
				$args['left']  = is_array( $data ) ? max( 0, self::MAX_TRIES - (int) $data['tries'] ) : 0;
			}
			wp_safe_redirect( add_query_arg( $args, $page ) );
			exit;
		}
		$account = self::account_for( $entry['email'], '' );
		wp_safe_redirect( add_query_arg( 'fsbo_notice', $account['signed_in'] ? 'signed_in' : 'staff_account', $page ) );
		exit;
	}
}
