<?php
/**
 * Seller accounts: [fsbo_account] with login, registration, password reset,
 * email verification and account deletion.
 *
 * Every form posts to admin-post.php with a nonce. Results come back as a
 * fixed notice code in the query string, never as text from the request.
 *
 * @package FSBO
 */

namespace FSBO;

defined( 'ABSPATH' ) || exit;

final class Accounts {

	const MIN_PASSWORD  = 10;
	const VERIFY_WINDOW = 48 * HOUR_IN_SECONDS;

	public static function hooks() {
		add_shortcode( 'fsbo_account', array( __CLASS__, 'render' ) );
		add_action( 'init', array( __CLASS__, 'handle_verification_link' ), 20 );

		foreach ( array( 'register', 'login', 'forgot' ) as $action ) {
			add_action( 'admin_post_nopriv_fsbo_' . $action, array( __CLASS__, 'handle_' . $action ) );
			add_action( 'admin_post_fsbo_' . $action, array( __CLASS__, 'handle_' . $action ) );
		}
		foreach ( array( 'seller_code', 'seller_verify' ) as $action ) {
			add_action( 'admin_post_nopriv_fsbo_' . $action, array( __CLASS__, 'handle_' . $action ) );
			add_action( 'admin_post_fsbo_' . $action, array( __CLASS__, 'handle_' . $action ) );
		}
		add_action( 'admin_post_fsbo_resend_verification', array( __CLASS__, 'handle_resend' ) );
		add_action( 'admin_post_fsbo_delete_account', array( __CLASS__, 'handle_delete' ) );

		// Login throttling lives in core's own login flow so wp-login.php and the account form share it.
		add_filter( 'authenticate', array( __CLASS__, 'throttle_login' ), 30, 2 );
		add_action( 'wp_login_failed', array( __CLASS__, 'count_failed_login' ) );
		add_action( 'wp_login', array( __CLASS__, 'clear_failed_logins' ) );
		add_action( 'profile_update', array( __CLASS__, 'email_changed' ), 10, 2 );
	}

	/** Notice code => message and tone. */
	private static function notices() {
		return array(
			'registered'     => array( 'ok', __( 'Check your email for a link that confirms your address. You can start your listing now; you need to confirm before submitting it.', 'dos-fsbo-core' ) ),
			'verify_ok'      => array( 'ok', __( 'Your email address is confirmed.', 'dos-fsbo-core' ) ),
			'verify_bad'     => array( 'error', __( 'That confirmation link is invalid or has expired. Log in and ask for a new one.', 'dos-fsbo-core' ) ),
			'resent'         => array( 'ok', __( 'We sent a new confirmation link.', 'dos-fsbo-core' ) ),
			'resend_limit'   => array( 'error', __( 'Please wait before asking for another confirmation email.', 'dos-fsbo-core' ) ),
			'login_failed'   => array( 'error', __( 'The email or password is incorrect.', 'dos-fsbo-core' ) ),
			'rate'           => array( 'error', __( 'Too many attempts. Please wait a few minutes and try again.', 'dos-fsbo-core' ) ),
			'bot'            => array( 'error', __( 'We could not verify you are human. Please try again.', 'dos-fsbo-core' ) ),
			'forgot_sent'    => array( 'ok', __( 'If that email belongs to an account, a reset link is on its way.', 'dos-fsbo-core' ) ),
			'name_required'  => array( 'error', __( 'Enter your name.', 'dos-fsbo-core' ) ),
			'email_invalid'  => array( 'error', __( 'Enter a valid email address.', 'dos-fsbo-core' ) ),
			'pw_short'       => array( 'error', sprintf( /* translators: %d: minimum length. */ __( 'Use a password of at least %d characters.', 'dos-fsbo-core' ), self::MIN_PASSWORD ) ),
			'terms'          => array( 'error', __( 'Please accept the terms to create an account.', 'dos-fsbo-core' ) ),
			'delete_failed'  => array( 'error', __( 'We could not delete the account. Check your password and the confirmation box.', 'dos-fsbo-core' ) ),
			'value_saved'    => array( 'ok', __( 'We saved the value analysis to your existing listing at this address. Find it under My listings.', 'dos-fsbo-core' ) ),
			'listing_limit'  => array( 'error', __( "You've reached the listing limit.", 'dos-fsbo-core' ) ),
			'value_failed'   => array( 'error', __( "You're signed in, but we couldn't start the listing. Use List a home on your dashboard.", 'dos-fsbo-core' ) ),
			'no_seller_account' => array( 'error', __( 'No seller account for this email yet. Start with your home\'s address.', 'dos-fsbo-core' ) ),
			'code_staff'     => array( 'error', __( 'That email belongs to a staff account. Log in with your password instead.', 'dos-fsbo-core' ) ),
			'deleted'        => array( 'ok', __( 'Your account and everything on it was deleted.', 'dos-fsbo-core' ) ),
		);
	}

	/** Notice banner for the code in the query string, or ''. */
	public static function notice_html() {
		$code    = isset( $_GET['fsbo_notice'] ) ? sanitize_key( wp_unslash( $_GET['fsbo_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$notices = self::notices();
		if ( ! isset( $notices[ $code ] ) ) {
			return '';
		}
		list( $tone, $text ) = $notices[ $code ];
		$link = 'no_seller_account' === $code && Value::enabled() ? ' <a href="' . esc_url( Lifecycle::page_url( 'home_value' ) ) . '">' . esc_html__( 'Check your home\'s value', 'dos-fsbo-core' ) . '</a>' : '';
		return '<p class="fsbo-notice fsbo-notice-' . esc_attr( $tone ) . '" role="' . ( 'error' === $tone ? 'alert' : 'status' ) . '">' . esc_html( $text ) . $link . '</p>';
	}

	/* ---------- Login throttle ---------- */

	const LOGIN_LIMIT  = 5;
	const LOGIN_WINDOW = 15 * MINUTE_IN_SECONDS;

	private static function login_bucket() {
		return 'login:' . Security::ip_hash();
	}

	/** After 5 failures in 15 minutes from one address, every attempt is refused, even a correct password. */
	public static function throttle_login( $user, $username ) {
		if ( '' !== (string) $username && Security::over( self::login_bucket(), self::LOGIN_LIMIT ) ) {
			return new \WP_Error( 'fsbo_locked', __( 'Too many attempts. Please wait a few minutes and try again.', 'dos-fsbo-core' ) );
		}
		return $user;
	}

	public static function count_failed_login( $username ) {
		if ( '' !== (string) $username ) {
			Security::hit( self::login_bucket(), self::LOGIN_LIMIT, self::LOGIN_WINDOW );
		}
	}

	public static function clear_failed_logins() {
		Security::clear( self::login_bucket() );
	}

	/** A seller who changes their email (for example through wp/v2/users/me) must confirm the new address. */
	public static function email_changed( $user_id, $old_user ) {
		$user = get_userdata( $user_id );
		// Defense in depth: a buyer whose email changes by any route is signed out everywhere.
		if ( $user && $old_user && Buyers::is_buyer( $user ) && strtolower( $user->user_email ) !== strtolower( $old_user->user_email ) ) {
			\WP_Session_Tokens::get_instance( $user_id )->destroy_all();
			return;
		}
		if ( ! $user || ! $old_user || strtolower( $user->user_email ) === strtolower( $old_user->user_email ) || ! in_array( Roles::SELLER, (array) $user->roles, true ) ) {
			return;
		}
		delete_user_meta( $user_id, '_fsbo_email_verified' );
		self::send_verification( (int) $user_id );
	}

	/* ---------- Verification ---------- */

	public static function is_verified( $user_id ) {
		return (int) get_user_meta( $user_id, '_fsbo_email_verified', true ) > 0;
	}

	/** Create a token, store only its hash, and email the link. */
	public static function send_verification( $user_id ) {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return;
		}
		$token = wp_generate_password( 40, false, false );
		update_user_meta( $user_id, '_fsbo_verify_hash', hash( 'sha256', $token ) );
		update_user_meta( $user_id, '_fsbo_verify_expires', time() + self::VERIFY_WINDOW );
		$url = add_query_arg(
			array(
				'fsbo_verify' => (int) $user_id,
				'fsbo_token'  => $token,
			),
			Lifecycle::page_url( 'account' )
		);
		Mailer::verification( $user, $url );
	}

	public static function handle_verification_link() {
		if ( ! isset( $_GET['fsbo_verify'], $_GET['fsbo_token'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$user_id = absint( $_GET['fsbo_verify'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$token   = sanitize_text_field( wp_unslash( $_GET['fsbo_token'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$stored  = (string) get_user_meta( $user_id, '_fsbo_verify_hash', true );
		$expires = (int) get_user_meta( $user_id, '_fsbo_verify_expires', true );

		$ok = $user_id && '' !== $stored && $expires >= time() && hash_equals( $stored, hash( 'sha256', $token ) );
		if ( $ok ) {
			update_user_meta( $user_id, '_fsbo_email_verified', time() );
			delete_user_meta( $user_id, '_fsbo_verify_hash' );
			delete_user_meta( $user_id, '_fsbo_verify_expires' );
		}
		wp_safe_redirect( add_query_arg( 'fsbo_notice', $ok ? 'verify_ok' : 'verify_bad', Lifecycle::page_url( $ok ? 'dashboard' : 'account' ) ) );
		exit;
	}

	/* ---------- Form handlers ---------- */

	/**
	 * The dashboard's "open the agent form" arguments (from the weekly email), carried through sign-in. Only a known
	 * trigger and a listing ID survive; no address to go to is ever read from the request.
	 *
	 * @param array $source Unslashed query or form values.
	 */
	public static function agent_args( array $source ) {
		$out = array();
		if ( isset( $source['fsbo_agent'] ) && in_array( $source['fsbo_agent'], array_merge( array( 'market_new', 'market_gone', 'link' ), Agent_Requests::email_triggers() ), true ) ) {
			$out['fsbo_agent'] = $source['fsbo_agent'];
		}
		if ( isset( $source['fsbo_for'] ) && is_scalar( $source['fsbo_for'] ) && preg_match( '/^[1-9][0-9]{0,17}$/D', (string) $source['fsbo_for'] ) ) {
			$out['fsbo_for'] = (int) $source['fsbo_for'];
		}
		return $out;
	}

	private static function posted_agent_args() {
		return self::agent_args( wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
	}

	private static function agent_fields( array $args ) {
		$html = '';
		foreach ( $args as $name => $value ) {
			$html .= '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
		}
		return $html;
	}

	private static function back( $code, $page = 'account', array $args = array() ) {
		wp_safe_redirect( add_query_arg( array( 'fsbo_notice' => $code ) + $args, Lifecycle::page_url( $page ) ) );
		exit;
	}

	private static function check_nonce( $action ) {
		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, $action ) ) {
			wp_die( esc_html__( 'This page expired. Go back, reload it, and try again.', 'dos-fsbo-core' ), '', array( 'response' => 403, 'back_link' => true ) );
		}
	}

	/** Honeypot and Turnstile shared by the public forms. Returns a notice code, or '' when clean. */
	private static function bot_check() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		if ( isset( $_POST[ Security::HONEYPOT ] ) && Security::honeypot_tripped( wp_unslash( $_POST[ Security::HONEYPOT ] ) ) ) {
			return 'honeypot';
		}
		$token = isset( $_POST['cf-turnstile-response'] ) ? sanitize_text_field( wp_unslash( $_POST['cf-turnstile-response'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		return Security::turnstile_ok( $token ) ? '' : 'bot';
	}

	public static function handle_register() {
		self::check_nonce( 'fsbo_register' );

		$bot = self::bot_check();
		if ( 'honeypot' === $bot ) {
			self::back( 'registered', 'dashboard' );
		}
		if ( 'bot' === $bot ) {
			self::back( 'bot' );
		}
		if ( ! Security::hit( 'register:' . Security::ip_hash(), 5, HOUR_IN_SECONDS ) ) {
			self::back( 'rate' );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$name     = isset( $_POST['name'] ) ? mb_substr( sanitize_text_field( wp_unslash( $_POST['name'] ) ), 0, 80 ) : '';
		$email    = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		$password = isset( $_POST['password'] ) ? (string) wp_unslash( $_POST['password'] ) : '';
		$terms    = ! empty( $_POST['terms'] );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( '' === $name ) {
			self::back( 'name_required' );
		}
		if ( ! is_email( $email ) ) {
			self::back( 'email_invalid' );
		}
		if ( strlen( $password ) < self::MIN_PASSWORD || strlen( $password ) > 200 ) {
			self::back( 'pw_short' );
		}
		if ( ! $terms ) {
			self::back( 'terms' );
		}
		// Same answer whether or not the address is already registered.
		if ( email_exists( $email ) ) {
			self::back( 'registered', 'dashboard' );
		}

		$local = sanitize_user( strstr( $email, '@', true ), true );
		$login = substr( '' !== $local ? $local : 'seller', 0, 30 );
		while ( username_exists( $login ) ) {
			$login = substr( $login, 0, 30 ) . wp_rand( 100, 9999 );
		}

		$user_id = wp_insert_user(
			array(
				'user_login'           => $login,
				'user_email'           => $email,
				'user_pass'            => $password,
				'display_name'         => $name,
				'first_name'           => $name,
				'nickname'             => $name,
				// The public author URL slug carries no part of the login or email.
				'user_nicename'        => 'seller-' . strtolower( wp_generate_password( 10, false ) ),
				'role'                 => Roles::SELLER,
				'show_admin_bar_front' => 'false',
			)
		);
		if ( is_wp_error( $user_id ) ) {
			self::back( 'registered', 'dashboard' );
		}

		self::send_verification( (int) $user_id );
		wp_set_current_user( (int) $user_id );
		wp_set_auth_cookie( (int) $user_id, false );
		// Straight into the listing builder. The already-registered case gets the same Location,
		// but only a new account is logged in, so the page that follows still differs. Accepted
		// trade-off: registration is rate-limited per IP (and Turnstile-checked when configured).
		self::back( 'registered', 'dashboard' );
	}

	public static function handle_login() {
		self::check_nonce( 'fsbo_login' );
		$agent = self::posted_agent_args();
		// A failed try lands back on the Log in tab with the arguments still there.
		$again = $agent ? array( 'fsbo_tab' => 'login' ) + $agent : array();

		if ( 'bot' === self::bot_check() ) {
			self::back( 'bot', 'account', $again );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$email    = isset( $_POST['email'] ) ? sanitize_text_field( wp_unslash( $_POST['email'] ) ) : '';
		$password = isset( $_POST['password'] ) ? (string) wp_unslash( $_POST['password'] ) : '';
		$remember = ! empty( $_POST['remember'] );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$user = wp_signon(
			array(
				'user_login'    => $email,
				'user_password' => $password,
				'remember'      => $remember,
			),
			is_ssl()
		);
		if ( is_wp_error( $user ) ) {
			self::back( 'fsbo_locked' === $user->get_error_code() ? 'rate' : 'login_failed', 'account', $again );
		}
		wp_safe_redirect( Roles::is_seller( $user ) ? add_query_arg( $agent, Lifecycle::page_url( 'dashboard' ) ) : Lifecycle::page_url( 'account' ) );
		exit;
	}

	public static function handle_forgot() {
		self::check_nonce( 'fsbo_forgot' );
		if ( ! Security::hit( 'forgot:' . Security::ip_hash(), 5, HOUR_IN_SECONDS ) ) {
			self::back( 'rate' );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$_POST['user_login'] = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		// The result is ignored on purpose: the page answers the same either way.
		if ( '' !== $_POST['user_login'] ) {
			retrieve_password();
		}
		self::back( 'forgot_sent' );
	}

	public static function handle_resend() {
		self::check_nonce( 'fsbo_resend' );
		if ( ! is_user_logged_in() ) {
			self::back( 'login_failed' );
		}
		$user_id = get_current_user_id();
		if ( self::is_verified( $user_id ) ) {
			self::back( 'verify_ok', 'dashboard' );
		}
		if ( ! Security::hit( 'resend:' . $user_id, 3, HOUR_IN_SECONDS ) ) {
			self::back( 'resend_limit', 'dashboard' );
		}
		self::send_verification( $user_id );
		self::back( 'resent', 'dashboard' );
	}

	/** Delete the account, its listings, its photos and its messages. */
	public static function handle_delete() {
		self::check_nonce( 'fsbo_delete_account' );
		$user = wp_get_current_user();
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$password = isset( $_POST['password'] ) ? (string) wp_unslash( $_POST['password'] ) : '';
		$confirmed = ! empty( $_POST['confirm'] );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		// Staff accounts are never deleted from here.
		if ( ! $user->exists() || ! Roles::is_seller( $user ) || user_can( $user, 'manage_options' ) || ! $confirmed || ! wp_check_password( $password, $user->user_pass, $user->ID ) ) {
			self::back( 'delete_failed' );
		}
		if ( ! Security::hit( 'delete:' . $user->ID, 5, HOUR_IN_SECONDS ) ) {
			self::back( 'rate' );
		}

		self::erase_user( $user->ID );
		wp_clear_auth_cookie();
		wp_set_current_user( 0 );
		self::back( 'deleted' );
	}

	/** Remove everything a seller owns, then the user. */
	public static function erase_user( $user_id ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';

		foreach ( Repository::owner_posts( $user_id ) as $post ) {
			wp_delete_post( $post->ID, true );
		}
		$attachments = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'any',
				'author'         => (int) $user_id,
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		foreach ( $attachments as $attachment_id ) {
			wp_delete_attachment( (int) $attachment_id, true );
		}
		Messages::delete_for_seller( (int) $user_id );
		wp_delete_user( (int) $user_id );
	}

	/* ---------- Sign in and listing by emailed code ---------- */

	/**
	 * Find or create the seller account for an email that just proved itself with a code, and sign it in.
	 * The buyer code machinery is only the transport: nothing here changes Buyers::account_for().
	 *
	 * - No account: a seller with a random password and a verified email (unless $create is false).
	 * - A seller whose email was never verified: the address is now proven, so whoever registered it earlier
	 *   loses their password and every session.
	 * - A buyer: becomes a seller. Their conversations stay theirs (same user).
	 * - Anything else (staff, other roles): refused.
	 *
	 * @param string $email  Verified email.
	 * @param string $name   Name typed when asking for the code (new accounts only).
	 * @param bool   $create Create an account when there is none.
	 * @return int|\WP_Error User ID, signed in.
	 */
	public static function seller_from_code( $email, $name, $create = true ) {
		global $wpdb;
		$email = strtolower( sanitize_email( $email ) );
		if ( ! is_email( $email ) ) {
			return new \WP_Error( 'fsbo_account', __( 'Enter a valid email address.', 'dos-fsbo-core' ) );
		}
		$lock = 'fsbo_sfc_' . md5( $email ) . '_' . substr( md5( DB_NAME . $wpdb->prefix ), 0, 8 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) {
			return new \WP_Error( 'fsbo_account', __( 'Please try again in a moment.', 'dos-fsbo-core' ) );
		}
		try {
			$user = self::find_or_make_seller( $email, $name, $create );
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
		if ( is_wp_error( $user ) ) {
			return $user;
		}
		if ( ! self::is_verified( $user->ID ) ) {
			update_user_meta( $user->ID, '_fsbo_email_verified', time() );
		}
		delete_user_meta( $user->ID, '_fsbo_verify_hash' );
		delete_user_meta( $user->ID, '_fsbo_verify_expires' );
		wp_set_current_user( $user->ID );
		wp_set_auth_cookie( $user->ID, true );
		return (int) $user->ID;
	}

	private static function find_or_make_seller( $email, $name, $create ) {
		$user = get_user_by( 'email', $email );
		if ( ! $user ) {
			if ( ! $create ) {
				return new \WP_Error( 'fsbo_no_account', __( 'No seller account for this email yet.', 'dos-fsbo-core' ) );
			}
			$name  = '' !== $name ? mb_substr( $name, 0, 80 ) : '';
			$local = sanitize_user( strstr( $email, '@', true ), true );
			$login = substr( '' !== $local ? $local : 'seller', 0, 30 );
			while ( username_exists( $login ) ) {
				$login = substr( $login, 0, 30 ) . wp_rand( 100, 9999 );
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
					'user_nicename'        => 'seller-' . strtolower( wp_generate_password( 10, false ) ),
					'role'                 => Roles::SELLER,
					'show_admin_bar_front' => 'false',
				)
			);
			if ( is_wp_error( $user_id ) ) {
				// Another request may have made the account a moment ago.
				$user = get_user_by( 'email', $email );
				return $user && Roles::is_seller( $user ) ? $user : new \WP_Error( 'fsbo_account', __( 'We could not create the account.', 'dos-fsbo-core' ) );
			}
			return get_userdata( $user_id );
		}
		if ( Roles::is_seller( $user ) ) {
			if ( ! self::is_verified( $user->ID ) ) {
				// Someone registered this address without proving it. Lock them out before the real owner continues.
				wp_set_password( wp_generate_password( 40, true, true ), $user->ID );
				\WP_Session_Tokens::get_instance( $user->ID )->destroy_all();
				if ( class_exists( '\WP_Application_Passwords' ) ) {
					\WP_Application_Passwords::delete_all_application_passwords( $user->ID );
				}
			}
			return $user;
		}
		if ( Buyers::is_buyer( $user ) ) {
			$user->set_role( Roles::SELLER );
			return get_userdata( $user->ID );
		}
		return new \WP_Error( 'fsbo_account', __( 'This email belongs to another kind of account.', 'dos-fsbo-core' ) );
	}

	/** Log in tab: "Email me a sign-in code instead". The same next step whatever the address. */
	public static function handle_seller_code() {
		$page = add_query_arg( array( 'fsbo_tab' => 'login' ) + self::posted_agent_args(), Lifecycle::page_url( 'account' ) );
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		$trap  = isset( $_POST[ Security::HONEYPOT ] ) && Security::honeypot_tripped( wp_unslash( $_POST[ Security::HONEYPOT ] ) );
		$token = isset( $_POST['cf-turnstile-response'] ) ? sanitize_text_field( wp_unslash( $_POST['cf-turnstile-response'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( ! is_email( $email ) ) {
			wp_safe_redirect( add_query_arg( 'fsbo_notice', 'email_invalid', $page ) );
			exit;
		}
		if ( ! Security::turnstile_ok( $token ) ) {
			wp_safe_redirect( add_query_arg( 'fsbo_notice', 'bot', $page ) );
			exit;
		}
		$pending = $trap ? wp_generate_password( 32, false ) : Buyers::start( $email, 'seller_signin', array() );
		if ( is_wp_error( $pending ) ) {
			wp_safe_redirect( add_query_arg( 'fsbo_notice', 'rate', $page ) );
			exit;
		}
		wp_safe_redirect( add_query_arg( array( 'step' => 'code', 'p' => $pending ), $page ) );
		exit;
	}

	public static function handle_seller_verify() {
		$page = add_query_arg( array( 'fsbo_tab' => 'login' ) + self::posted_agent_args(), Lifecycle::page_url( 'account' ) );
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$pending = isset( $_POST['p'] ) ? sanitize_text_field( wp_unslash( $_POST['p'] ) ) : '';
		$code    = isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( ! Security::hit( 'code_try_ip:' . Security::ip_hash(), 20, HOUR_IN_SECONDS ) ) {
			wp_safe_redirect( add_query_arg( 'fsbo_error', 'rate', $page ) );
			exit;
		}
		$entry = Buyers::verify( $pending, $code );
		if ( ! is_wp_error( $entry ) && 'seller_signin' !== $entry['purpose'] ) {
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
				$data         = get_transient( 'fsbo_pending_' . $pending );
				$args['step'] = 'code';
				$args['p']    = $pending;
				$args['left'] = is_array( $data ) ? max( 0, Buyers::MAX_TRIES - (int) $data['tries'] ) : 0;
			}
			wp_safe_redirect( add_query_arg( $args, $page ) );
			exit;
		}
		$user_id = self::seller_from_code( $entry['email'], '', false );
		if ( is_wp_error( $user_id ) ) {
			wp_safe_redirect( add_query_arg( 'fsbo_notice', 'fsbo_no_account' === $user_id->get_error_code() ? 'no_seller_account' : 'code_staff', $page ) );
			exit;
		}
		wp_safe_redirect( add_query_arg( self::posted_agent_args(), Lifecycle::page_url( 'dashboard' ) ) );
		exit;
	}

	/** The sign-in-by-code forms on the Log in tab: ask for a code, then enter it. */
	private static function code_signin_html( $action, $widget ) {
		$agent   = self::agent_fields( self::agent_args( wp_unslash( $_GET ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$step    = isset( $_GET['step'] ) ? sanitize_key( wp_unslash( $_GET['step'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$pending = isset( $_GET['p'] ) ? sanitize_text_field( wp_unslash( $_GET['p'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$error   = isset( $_GET['fsbo_error'] ) ? Buyers::error_text( sanitize_key( wp_unslash( $_GET['fsbo_error'] ) ), isset( $_GET['left'] ) ? absint( $_GET['left'] ) : 0 ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$html    = '<div class="fsbo-code-signin">';
		if ( '' !== $error ) {
			$html .= '<p class="fsbo-notice fsbo-notice-error" role="alert">' . esc_html( $error ) . '</p>';
		}
		if ( 'code' === $step ) {
			$email = Buyers::pending_email( $pending );
			$html .= '<p>' . esc_html( '' !== $email ? sprintf( /* translators: %s: email. */ __( 'We sent a 6-digit code to %s. It expires in 10 minutes.', 'dos-fsbo-core' ), $email ) : __( 'Enter the 6-digit code from your email. It expires in 10 minutes.', 'dos-fsbo-core' ) ) . '</p>';
			$html .= '<form class="fsbo-form" method="post" action="' . $action . '"><input type="hidden" name="action" value="fsbo_seller_verify"><input type="hidden" name="p" value="' . esc_attr( $pending ) . '">' . $agent;
			$html .= '<p><label for="fsbo-seller-code">' . esc_html__( 'Code', 'dos-fsbo-core' ) . '</label><input id="fsbo-seller-code" class="fsbo-code-input" type="text" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required></p>';
			$html .= '<p><button type="submit" class="fsbo-button fsbo-button-primary">' . esc_html__( 'Sign in', 'dos-fsbo-core' ) . '</button></p>';
			$html .= '<p class="fsbo-hint">' . esc_html__( 'Locked out by too many wrong codes? Use Forgot password.', 'dos-fsbo-core' ) . '</p></form></div>';
			return $html;
		}
		$html .= '<details class="fsbo-forgot"' . ( '' !== $error ? ' open' : '' ) . '><summary>' . esc_html__( 'Email me a sign-in code instead', 'dos-fsbo-core' ) . '</summary>';
		$html .= '<form class="fsbo-form" method="post" action="' . $action . '"><input type="hidden" name="action" value="fsbo_seller_code">' . $agent . Security::honeypot_field();
		$html .= '<p><label for="fsbo-seller-code-email">' . esc_html__( 'Email', 'dos-fsbo-core' ) . '</label><input id="fsbo-seller-code-email" type="email" name="email" autocomplete="email" required></p>';
		$html .= $widget . '<p><button type="submit" class="fsbo-button">' . esc_html__( 'Email me a code', 'dos-fsbo-core' ) . '</button></p>';
		$html .= '<p class="fsbo-hint">' . esc_html__( 'Locked out by too many wrong codes? Use Forgot password.', 'dos-fsbo-core' ) . '</p></form></details></div>';
		return $html;
	}

	/* ---------- Shortcode ---------- */

	public static function render() {
		wp_enqueue_style( 'fsbo-listings' );
		wp_enqueue_script( 'fsbo-listings' );
		$html = Heroes::account() . '<div class="fsbo-account">' . self::notice_html();

		if ( is_user_logged_in() ) {
			return $html . self::account_box() . '</div>';
		}

		$action = esc_url( admin_url( 'admin-post.php' ) );
		$widget = Security::turnstile_widget();

		// Account first: new sellers land on Create account. Returning sellers, and anyone sent back
		// from a login-side form, get the Log in tab.
		$code  = isset( $_GET['fsbo_notice'] ) ? sanitize_key( wp_unslash( $_GET['fsbo_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$want  = isset( $_GET['fsbo_tab'] ) ? sanitize_key( wp_unslash( $_GET['fsbo_tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$login = 'login' === $want || in_array( $code, array( 'login_failed', 'forgot_sent', 'verify_bad', 'no_seller_account', 'code_staff' ), true ) || isset( $_GET['step'] ) || isset( $_GET['fsbo_error'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		$html .= '<div class="fsbo-account-intro">';
		$html .= '<h2>' . esc_html__( 'How it works', 'dos-fsbo-core' ) . '</h2>';
		$html .= '<ol class="fsbo-how">';
		$html .= '<li>' . esc_html__( 'Create your free seller account.', 'dos-fsbo-core' ) . '</li>';
		$html .= '<li>' . esc_html__( 'Add your home one step at a time: the address, the details, photos and a description. Your progress is saved as you go.', 'dos-fsbo-core' ) . '</li>';
		$html .= '<li>' . esc_html__( 'Submit it. Every listing is reviewed before it goes live, and buyers message you through the site, so your email and phone number are never posted.', 'dos-fsbo-core' ) . '</li>';
		$html .= '</ol></div>';

		$html .= '<div class="fsbo-tabs" data-fsbo-tabs>';
		$html .= '<div class="fsbo-tab-list" role="tablist">';
		$html .= '<button type="button" role="tab" id="fsbo-tab-register" aria-controls="fsbo-panel-register" aria-selected="' . ( $login ? 'false' : 'true' ) . '"' . ( $login ? ' tabindex="-1"' : '' ) . '>' . esc_html__( 'Create account', 'dos-fsbo-core' ) . '</button>';
		$html .= '<button type="button" role="tab" id="fsbo-tab-login" aria-controls="fsbo-panel-login" aria-selected="' . ( $login ? 'true' : 'false' ) . '"' . ( $login ? '' : ' tabindex="-1"' ) . '>' . esc_html__( 'Log in', 'dos-fsbo-core' ) . '</button>';
		$html .= '</div>';

		$html .= '<div class="fsbo-tab-panel" role="tabpanel" id="fsbo-panel-register" aria-labelledby="fsbo-tab-register">';
		$html .= '<form class="fsbo-form" method="post" action="' . $action . '">';
		$html .= '<input type="hidden" name="action" value="fsbo_register">' . wp_nonce_field( 'fsbo_register', '_wpnonce', true, false ) . Security::honeypot_field();
		$html .= '<p><label for="fsbo-reg-name">' . esc_html__( 'Your name', 'dos-fsbo-core' ) . '</label><input id="fsbo-reg-name" type="text" name="name" autocomplete="name" maxlength="80" required></p>';
		$html .= '<p><label for="fsbo-reg-email">' . esc_html__( 'Email', 'dos-fsbo-core' ) . '</label><input id="fsbo-reg-email" type="email" name="email" autocomplete="email" required></p>';
		$html .= '<p><label for="fsbo-reg-password">' . esc_html( sprintf( /* translators: %d: minimum length. */ __( 'Password (at least %d characters)', 'dos-fsbo-core' ), self::MIN_PASSWORD ) ) . '</label><input id="fsbo-reg-password" type="password" name="password" autocomplete="new-password" minlength="' . (int) self::MIN_PASSWORD . '" required></p>';
		$html .= '<p class="fsbo-check"><label><input type="checkbox" name="terms" value="1" required> ' . self::terms_label() . '</label></p>';
		$html .= $widget . '<p><button type="submit" class="fsbo-button fsbo-button-primary">' . esc_html__( 'Create account and start my listing', 'dos-fsbo-core' ) . '</button></p></form>';
		$html .= '</div>';
		$html .= '<div class="fsbo-tab-panel" role="tabpanel" id="fsbo-panel-login" aria-labelledby="fsbo-tab-login">';
		$html .= '<form class="fsbo-form" method="post" action="' . $action . '">';
		$html .= '<input type="hidden" name="action" value="fsbo_login">' . wp_nonce_field( 'fsbo_login', '_wpnonce', true, false ) . self::agent_fields( self::agent_args( wp_unslash( $_GET ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$html .= '<p><label for="fsbo-login-email">' . esc_html__( 'Email', 'dos-fsbo-core' ) . '</label><input id="fsbo-login-email" type="email" name="email" autocomplete="username" required></p>';
		$html .= '<p><label for="fsbo-login-password">' . esc_html__( 'Password', 'dos-fsbo-core' ) . '</label><input id="fsbo-login-password" type="password" name="password" autocomplete="current-password" required></p>';
		$html .= '<p class="fsbo-check"><label><input type="checkbox" name="remember" value="1"> ' . esc_html__( 'Keep me logged in', 'dos-fsbo-core' ) . '</label></p>';
		$html .= $widget . '<p><button type="submit" class="fsbo-button">' . esc_html__( 'Log in', 'dos-fsbo-core' ) . '</button></p></form>';

		$html .= self::code_signin_html( $action, $widget );
		$html .= '<details class="fsbo-forgot"><summary>' . esc_html__( 'Forgot your password?', 'dos-fsbo-core' ) . '</summary>';
		$html .= '<form class="fsbo-form" method="post" action="' . $action . '">';
		$html .= '<input type="hidden" name="action" value="fsbo_forgot">' . wp_nonce_field( 'fsbo_forgot', '_wpnonce', true, false );
		$html .= '<p><label for="fsbo-forgot-email">' . esc_html__( 'Email', 'dos-fsbo-core' ) . '</label><input id="fsbo-forgot-email" type="email" name="email" autocomplete="email" required></p>';
		$html .= '<p><button type="submit" class="fsbo-button">' . esc_html__( 'Email me a reset link', 'dos-fsbo-core' ) . '</button></p></form></details>';
		$html .= '</div></div></div>';

		return $html;
	}

	/** "I agree to the site terms…", with "site terms" linked to the terms page once it is published. */
	private static function terms_label() {
		$page = (int) get_option( 'fsbo_page_terms' );
		if ( ! $page || 'publish' !== get_post_status( $page ) ) {
			return esc_html__( 'I agree to the site terms and I am the owner of any home I list.', 'dos-fsbo-core' );
		}
		$link = '<a href="' . esc_url( get_permalink( $page ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'site terms', 'dos-fsbo-core' ) . '</a>';
		return sprintf(
			/* translators: %s: link reading "site terms". */
			esc_html__( 'I agree to the %s and I am the owner of any home I list.', 'dos-fsbo-core' ),
			$link
		);
	}

	private static function account_box() {
		$user     = wp_get_current_user();
		$verified = self::is_verified( $user->ID );
		$action   = esc_url( admin_url( 'admin-post.php' ) );

		$html  = '<div class="fsbo-box">';
		$html .= '<h2 class="fsbo-box-title">' . esc_html__( 'Your account', 'dos-fsbo-core' ) . '</h2>';
		$html .= '<p>' . esc_html( $user->user_email ) . ' &middot; ';
		$html .= esc_html( $verified ? __( 'email confirmed', 'dos-fsbo-core' ) : __( 'email not confirmed yet', 'dos-fsbo-core' ) ) . '</p>';

		if ( ! $verified ) {
			$html .= '<form method="post" action="' . $action . '"><input type="hidden" name="action" value="fsbo_resend_verification">' . wp_nonce_field( 'fsbo_resend', '_wpnonce', true, false );
			$html .= '<button type="submit" class="fsbo-button fsbo-button-secondary">' . esc_html__( 'Resend the confirmation email', 'dos-fsbo-core' ) . '</button></form>';
		}

		// The hero's "Go to my listings" button covers the dashboard link (0.22.1).
		$html .= '<p class="fsbo-actions"><a class="fsbo-button fsbo-button-secondary" href="' . esc_url( wp_logout_url( Lifecycle::page_url( 'account' ) ) ) . '">' . esc_html__( 'Log out', 'dos-fsbo-core' ) . '</a></p>';

		if ( Roles::is_seller( $user ) ) {
			$html .= '<form method="post" action="' . $action . '" class="fsbo-set-password"><input type="hidden" name="action" value="fsbo_forgot"><input type="hidden" name="email" value="' . esc_attr( $user->user_email ) . '">' . wp_nonce_field( 'fsbo_forgot', '_wpnonce', true, false );
			$html .= '<button type="submit" class="fsbo-button fsbo-button-secondary">' . esc_html__( 'Set a password', 'dos-fsbo-core' ) . '</button> <span class="fsbo-hint">' . esc_html__( 'We email you a link to choose one.', 'dos-fsbo-core' ) . '</span></form>';
		}

		if ( Roles::is_seller( $user ) && ! user_can( $user, 'manage_options' ) ) {
			$html .= '<details class="fsbo-delete"><summary>' . esc_html__( 'Delete my account', 'dos-fsbo-core' ) . '</summary>';
			$html .= '<form class="fsbo-form" method="post" action="' . $action . '"><input type="hidden" name="action" value="fsbo_delete_account">' . wp_nonce_field( 'fsbo_delete_account', '_wpnonce', true, false );
			$html .= '<p>' . esc_html__( 'This permanently deletes your account, your listings, their photos and your messages. It cannot be undone.', 'dos-fsbo-core' ) . '</p>';
			$html .= '<p><label for="fsbo-delete-password">' . esc_html__( 'Your password', 'dos-fsbo-core' ) . '</label><input id="fsbo-delete-password" type="password" name="password" autocomplete="current-password" required> <span class="fsbo-hint">' . esc_html__( "Don't have a password? Set one first.", 'dos-fsbo-core' ) . '</span></p>';
			$html .= '<p class="fsbo-check"><label><input type="checkbox" name="confirm" value="1" required> ' . esc_html__( 'Yes, delete everything.', 'dos-fsbo-core' ) . '</label></p>';
			$html .= '<p><button type="submit" class="fsbo-button fsbo-button-danger">' . esc_html__( 'Delete my account', 'dos-fsbo-core' ) . '</button></p></form></details>';
		}
		return $html . '</div>';
	}
}
