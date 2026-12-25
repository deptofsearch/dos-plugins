<?php
/**
 * The member role, and what a member account may and may not do.
 *
 * @package DOS_Accounts
 */

namespace DOS_Accounts;

defined( 'ABSPATH' ) || exit;

final class Members {

	const ROLE         = 'dos_member';
	const SESSION_DAYS = 30;
	const LAST_VISIT   = 'dos_accounts_last_visit';
	const PREV_VISIT   = 'dos_accounts_prev_visit';
	/** Not a login: only tells cached pages to say "My account" instead of "Sign in". */
	const HINT_COOKIE  = 'dos_member';
	/** Which button or box the account was opened from. */
	const FROM         = 'dos_acct_from';
	/**
	 * On a member account that belongs to a staff account: that staff account's ID. WordPress allows one
	 * account per email, so the member account has no email of its own and email() reads the owner's.
	 */
	const OWNER        = 'dos_acct_owner';
	/** Our script sends this header with every call it makes for a member. */
	const HEADER       = 'HTTP_X_DOS_MEMBER';

	public static function hooks() {
		add_filter( 'determine_current_user', array( __CLASS__, 'current_member' ), 99 );
		// auth_redirect runs before WordPress builds the admin menu and refuses a page; admin_init is after.
		add_action( 'auth_redirect', array( __CLASS__, 'keep_out_of_admin' ) );
		add_action( 'admin_init', array( __CLASS__, 'keep_out_of_admin' ) );
		add_filter( 'show_admin_bar', array( __CLASS__, 'hide_admin_bar' ) );
		add_filter( 'auth_cookie_expiration', array( __CLASS__, 'session_length' ), 10, 2 );
		add_filter( 'wp_is_application_passwords_available_for_user', array( __CLASS__, 'no_app_passwords' ), 10, 2 );
		add_filter( 'allow_password_reset', array( __CLASS__, 'no_password_reset' ), 10, 2 );
		add_action( 'wp_logout', array( __CLASS__, 'logged_out' ) );
		// Before WordPress removes the user, so other plugins can still read what they need.
		add_action( 'delete_user', array( __CLASS__, 'announce_delete' ) );
		add_action( 'deleted_user', array( __CLASS__, 'owner_deleted' ), 10, 3 );
	}

	public static function add_role() {
		if ( ! get_role( self::ROLE ) ) {
			add_role( self::ROLE, __( 'Member', 'dos-accounts' ), array( 'read' => true ) );
		}
	}

	/**
	 * A member account and nothing more. Any capability beyond "read" (an author, a shop manager, an
	 * admin who also has the role) means no: those accounts are never signed in by an emailed code.
	 */
	public static function is_member( $user = null ) {
		if ( is_numeric( $user ) ) {
			$user = get_userdata( (int) $user );
		}
		$user = $user ? $user : wp_get_current_user();
		if ( ! $user instanceof \WP_User || ! $user->exists() || ! in_array( self::ROLE, (array) $user->roles, true ) || is_super_admin( $user->ID ) ) {
			return false;
		}
		$extra = array_diff( array_keys( array_filter( (array) $user->allcaps ) ), array_merge( array( 'read', 'level_0' ), (array) $user->roles ) );
		return ! $extra;
	}

	/** A WordPress account that never signs in as a member itself; its member account is a separate one. A plain subscriber can become a member. */
	public static function is_staff( $user ) {
		return $user->exists() && ! self::is_member( $user ) && ! self::is_plain_subscriber( $user );
	}

	/** The member account that belongs to a staff account, if it has one. */
	public static function account_of( $owner_id ) {
		$found = get_users(
			array(
				'role'       => self::ROLE,
				'meta_key'   => self::OWNER, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value' => (int) $owner_id, // phpcs:ignore WordPress.DB.SlowDBQuery
				'number'     => 1,
			)
		);
		return $found ? $found[0] : null;
	}

	/** Where a member's email goes. Use this, never $user->user_email. */
	public static function email( $user ) {
		$owner = (int) get_user_meta( $user->ID, self::OWNER, true );
		if ( ! $owner ) {
			return (string) $user->user_email;
		}
		$owner = get_userdata( $owner );
		return $owner ? (string) $owner->user_email : '';
	}

	/** The member account for an address: its own, or the one a staff account has. */
	public static function by_email( $email ) {
		$user = get_user_by( 'email', $email );
		if ( ! $user || self::is_member( $user ) ) {
			return $user ? $user : null;
		}
		$account = self::account_of( $user->ID );
		return $account && self::is_member( $account ) ? $account : null;
	}

	/** Once the staff account is gone, its email is free, and the dashboard keeps it. */
	public static function owner_deleted( $id, $reassign = null, $owner = null ) {
		$account = self::account_of( $id );
		if ( ! $account || ! $owner instanceof \WP_User ) {
			return;
		}
		add_filter( 'send_email_change_email', '__return_false' );
		$done = wp_update_user(
			array(
				'ID'         => $account->ID,
				'user_email' => $owner->user_email,
			)
		);
		remove_filter( 'send_email_change_email', '__return_false' );
		if ( ! is_wp_error( $done ) ) {
			delete_user_meta( $account->ID, self::OWNER );
		}
	}

	private static function is_plain_subscriber( $user ) {
		return array( 'subscriber' ) === array_values( (array) $user->roles );
	}

	/**
	 * The member sign-in has its own cookie, apart from the WordPress login, so signing in as a member
	 * never replaces an administrator's login in the same browser. The name starts like WordPress's own
	 * because page caches use that to leave a signed-in visitor's requests alone.
	 */
	public static function cookie_name() {
		return 'wordpress_logged_in_dos_member_' . COOKIEHASH;
	}

	private static function cookie() {
		$name = self::cookie_name();
		return isset( $_COOKIE[ $name ] ) && is_string( $_COOKIE[ $name ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) ) : '';
	}

	/** Only our own script's calls run as the member. Everything else, wp-admin included, never sees that sign-in. */
	private static function is_member_call() {
		if ( isset( $_SERVER[ self::HEADER ] ) ) {
			return ! is_admin();
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return wp_doing_ajax() && isset( $_REQUEST['action'] ) && 'dos_accounts_session' === $_REQUEST['action'];
	}

	/**
	 * Who is making the call, from the member cookie. A bad one means nobody: falling back to a WordPress
	 * login here would let WordPress skip its nonce check for that login.
	 */
	public static function current_member( $user_id ) {
		$cookie = self::cookie();
		if ( '' === $cookie || ! self::is_member_call() ) {
			return $user_id;
		}
		$id = (int) wp_validate_auth_cookie( $cookie, 'logged_in' );
		if ( ! $id || ! self::is_member( $id ) ) {
			return 0;
		}
		// For this request only: nonces are tied to the member's session, not to a WordPress login beside it.
		$_COOKIE[ LOGGED_IN_COOKIE ] = $cookie;
		return $id;
	}

	private static function start_session( $user_id ) {
		$expires = time() + self::SESSION_DAYS * DAY_IN_SECONDS;
		$token   = \WP_Session_Tokens::get_instance( $user_id )->create( $expires );
		self::set_session( wp_generate_auth_cookie( $user_id, $expires, 'logged_in', $token ), $expires );
	}

	/** End the member's sign-in in this browser. A WordPress login beside it stays. */
	public static function end_session() {
		$cookie = self::cookie();
		if ( '' !== $cookie ) {
			$parts = wp_parse_auth_cookie( $cookie, 'logged_in' );
			$id    = get_current_user_id();
			if ( $parts && $id && self::is_member( $id ) ) {
				\WP_Session_Tokens::get_instance( $id )->destroy( $parts['token'] );
			}
			self::set_session( '', time() - YEAR_IN_SECONDS );
		} else {
			// Signed in before 0.2.0, when members used the WordPress login cookie.
			wp_logout();
		}
		self::clear_hint();
	}

	private static function set_session( $value, $expires ) {
		if ( headers_sent() ) {
			return;
		}
		setcookie(
			self::cookie_name(),
			$value,
			array(
				'expires'  => $expires,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => COOKIE_DOMAIN,
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
	}

	/**
	 * A member in wp-admin holds a WordPress login from before 0.2.0. Drop it and show the login screen,
	 * which goes on to the page asked for: whoever opens wp-admin on purpose has another account.
	 */
	public static function keep_out_of_admin() {
		global $pagenow;
		if ( wp_doing_ajax() || 'admin-post.php' === $pagenow || ! self::is_member() ) {
			return;
		}
		$to = isset( $_SERVER['HTTP_HOST'], $_SERVER['REQUEST_URI'] ) ? set_url_scheme( esc_url_raw( wp_unslash( 'http://' . $_SERVER['HTTP_HOST'] . $_SERVER['REQUEST_URI'] ) ) ) : admin_url();
		wp_clear_auth_cookie();
		wp_safe_redirect( wp_login_url( $to ) );
		exit;
	}

	/** Leaving a WordPress account says nothing about the member sign-in beside it. */
	public static function logged_out( $user_id = 0 ) {
		if ( $user_id && self::is_member( (int) $user_id ) ) {
			self::clear_hint();
		}
	}

	public static function hide_admin_bar( $show ) {
		return is_user_logged_in() && self::is_member() ? false : $show;
	}

	public static function session_length( $length, $user_id ) {
		return self::is_member( $user_id ) ? self::SESSION_DAYS * DAY_IN_SECONDS : $length;
	}

	public static function no_app_passwords( $available, $user ) {
		return $user instanceof \WP_User && self::is_member( $user ) ? false : $available;
	}

	/** Members have no password to reset; the emailed code is the only way in. */
	public static function no_password_reset( $allow, $user_id ) {
		return self::is_member( $user_id ) ? false : $allow;
	}

	/**
	 * The account behind a verified email: found or created, and signed in.
	 *
	 * @return \WP_User|\WP_Error
	 */
	public static function sign_in( $email, $context = array() ) {
		$user    = get_user_by( 'email', $email );
		$created = false;
		$owner   = 0;
		if ( $user && ! self::is_member( $user ) ) {
			$account = self::account_of( $user->ID );
			if ( $account ) {
				$user = $account;
			} elseif ( self::is_staff( $user ) ) {
				$owner = $user->ID;
				$user  = null;
			}
		}
		if ( ! $user ) {
			$new = array(
				// One name per staff account, so two sign-ins at once can't make two.
				'user_login'           => $owner ? 'member-of-' . $owner : 'member-' . strtolower( wp_generate_password( 14, false ) ),
				'user_nicename'        => 'member-' . strtolower( wp_generate_password( 14, false ) ),
				'user_email'           => $owner ? '' : $email,
				'user_pass'            => wp_generate_password( 40, true, true ),
				'display_name'         => __( 'Member', 'dos-accounts' ),
				'role'                 => self::ROLE,
				'show_admin_bar_front' => 'false',
			);
			if ( $owner ) {
				$new['meta_input'] = array( self::OWNER => $owner );
			}
			$id = wp_insert_user( $new );
			if ( is_wp_error( $id ) ) {
				return new \WP_Error( 'dos_account', __( 'Your account could not be created. Please try again.', 'dos-accounts' ), array( 'status' => 500 ) );
			}
			$user    = get_userdata( $id );
			$created = true;
		} elseif ( self::is_plain_subscriber( $user ) ) {
			// A plain WordPress subscriber proved the email is theirs; make them a member too.
			$user->add_role( self::ROLE );
			$user    = get_userdata( $user->ID );
			$created = self::is_member( $user );
		}
		if ( ! self::is_member( $user ) ) {
			return new \WP_Error( 'dos_not_member', __( 'This email belongs to a site account that signs in another way.', 'dos-accounts' ), array( 'status' => 403 ) );
		}
		wp_set_current_user( $user->ID );
		self::start_session( $user->ID );
		self::set_hint();
		if ( $created ) {
			$from = is_array( $context ) && isset( $context['from'] ) ? substr( sanitize_key( $context['from'] ), 0, 40 ) : '';
			update_user_meta( $user->ID, self::FROM, '' !== $from ? $from : 'account' );
			do_action( 'dos_accounts_created', $user->ID );
		}
		do_action( 'dos_accounts_signed_in', $user->ID, $context );
		return $user;
	}

	/** Sign a staff account in to its own member account. The caller has checked the WordPress login and a nonce. */
	public static function open_own( $user, $context = array() ) {
		if ( ! self::is_staff( $user ) || '' === (string) $user->user_email ) {
			return new \WP_Error( 'dos_not_staff', __( 'Please sign in with your email.', 'dos-accounts' ), array( 'status' => 403 ) );
		}
		return self::sign_in( $user->user_email, $context );
	}

	/** A new visit starts after an hour away. The one before it is kept, so a tab can say what is new. */
	public static function touch( $user_id ) {
		$now  = time();
		$last = (int) get_user_meta( $user_id, self::LAST_VISIT, true );
		if ( $now - $last > HOUR_IN_SECONDS ) {
			update_user_meta( $user_id, self::PREV_VISIT, $last );
			update_user_meta( $user_id, self::LAST_VISIT, $now );
		}
	}

	public static function set_hint() {
		self::hint( '1', time() + self::SESSION_DAYS * DAY_IN_SECONDS );
	}

	public static function clear_hint() {
		self::hint( '', time() - YEAR_IN_SECONDS );
	}

	private static function hint( $value, $expires ) {
		if ( headers_sent() ) {
			return;
		}
		setcookie(
			self::HINT_COOKIE,
			$value,
			array(
				'expires'  => $expires,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => COOKIE_DOMAIN,
				'secure'   => is_ssl(),
				'httponly' => false,
				'samesite' => 'Lax',
			)
		);
	}

	public static function announce_delete( $user_id ) {
		do_action( 'dos_accounts_delete_user', (int) $user_id );
	}

	/** Delete a member account. Refuses anything that isn't strictly a member. */
	public static function delete( $user_id ) {
		if ( ! self::is_member( (int) $user_id ) ) {
			return false;
		}
		require_once ABSPATH . 'wp-admin/includes/user.php';
		return wp_delete_user( (int) $user_id );
	}

	public static function first_name( $user ) {
		return trim( (string) $user->first_name );
	}
}
