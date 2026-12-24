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

	public static function hooks() {
		add_action( 'admin_init', array( __CLASS__, 'keep_out_of_admin' ) );
		add_filter( 'show_admin_bar', array( __CLASS__, 'hide_admin_bar' ) );
		add_filter( 'auth_cookie_expiration', array( __CLASS__, 'session_length' ), 10, 2 );
		add_filter( 'wp_is_application_passwords_available_for_user', array( __CLASS__, 'no_app_passwords' ), 10, 2 );
		add_filter( 'allow_password_reset', array( __CLASS__, 'no_password_reset' ), 10, 2 );
		add_action( 'wp_logout', array( __CLASS__, 'clear_hint' ) );
		// Before WordPress removes the user, so other plugins can still read what they need.
		add_action( 'delete_user', array( __CLASS__, 'announce_delete' ) );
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

	public static function keep_out_of_admin() {
		global $pagenow;
		if ( wp_doing_ajax() || 'admin-post.php' === $pagenow || ! self::is_member() ) {
			return;
		}
		wp_safe_redirect( Front::url() );
		exit;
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
		if ( ! $user ) {
			$id = wp_insert_user(
				array(
					'user_login'           => 'member-' . strtolower( wp_generate_password( 14, false ) ),
					'user_nicename'        => 'member-' . strtolower( wp_generate_password( 14, false ) ),
					'user_email'           => $email,
					'user_pass'            => wp_generate_password( 40, true, true ),
					'display_name'         => __( 'Member', 'dos-accounts' ),
					'role'                 => self::ROLE,
					'show_admin_bar_front' => 'false',
				)
			);
			if ( is_wp_error( $id ) ) {
				return new \WP_Error( 'dos_account', __( 'Your account could not be created. Please try again.', 'dos-accounts' ), array( 'status' => 500 ) );
			}
			$user    = get_userdata( $id );
			$created = true;
		} elseif ( array( 'subscriber' ) === array_values( (array) $user->roles ) ) {
			// A plain WordPress subscriber proved the email is theirs; make them a member too.
			$user->add_role( self::ROLE );
			$user    = get_userdata( $user->ID );
			$created = self::is_member( $user );
		}
		if ( ! self::is_member( $user ) ) {
			return new \WP_Error( 'dos_not_member', __( 'This email belongs to a site account that signs in another way.', 'dos-accounts' ), array( 'status' => 403 ) );
		}
		wp_set_current_user( $user->ID );
		wp_set_auth_cookie( $user->ID, true, is_ssl() );
		self::set_hint();
		if ( $created ) {
			do_action( 'dos_accounts_created', $user->ID );
		}
		do_action( 'dos_accounts_signed_in', $user->ID, $context );
		return $user;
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
