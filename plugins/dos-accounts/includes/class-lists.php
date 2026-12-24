<?php
/**
 * Mail lists, each member's on/off choices, and one-click unsubscribe (RFC 8058).
 *
 * Unsubscribe links work without signing in. The token is an HMAC over the member, the list and a
 * per-member random value, so it can't be guessed and stops working when the account is deleted.
 *
 * @package DOS_Accounts
 */

namespace DOS_Accounts;

defined( 'ABSPATH' ) || exit;

final class Lists {

	const PREFS  = 'dos_accounts_mail';
	const SEED   = 'dos_accounts_seed';
	const PAUSED = 'dos_accounts_paused';
	const VAR    = 'dos_unsubscribe';

	private static $lists = array();

	public static function hooks() {
		add_action( 'init', array( __CLASS__, 'collect' ), 20 );
		add_action( 'init', array( __CLASS__, 'handle' ), 30 );
	}

	public static function collect() {
		do_action( 'dos_accounts_register' );
	}

	public static function register( $id, array $args ) {
		$id = sanitize_key( $id );
		if ( '' !== $id ) {
			self::$lists[ $id ] = array(
				'label'       => isset( $args['label'] ) ? (string) $args['label'] : $id,
				'description' => isset( $args['description'] ) ? (string) $args['description'] : '',
				'default'     => ! empty( $args['default'] ),
			);
		}
	}

	public static function all() {
		return self::$lists;
	}

	public static function is_on( $user_id, $list ) {
		if ( ! isset( self::$lists[ $list ] ) ) {
			return false;
		}
		$prefs = get_user_meta( $user_id, self::PREFS, true );
		return is_array( $prefs ) && isset( $prefs[ $list ] ) ? (bool) $prefs[ $list ] : self::$lists[ $list ]['default'];
	}

	public static function set( $user_id, $list, $on ) {
		if ( ! isset( self::$lists[ $list ] ) ) {
			return false;
		}
		$prefs          = get_user_meta( $user_id, self::PREFS, true );
		$prefs          = is_array( $prefs ) ? $prefs : array();
		$prefs[ $list ] = (bool) $on;
		update_user_meta( $user_id, self::PREFS, $prefs );
		return true;
	}

	/** Paused after a bounce: no list mail until the member turns a list on again. */
	public static function is_paused( $user_id ) {
		return (bool) get_user_meta( $user_id, self::PAUSED, true );
	}

	public static function pause( $user_id, $why = 'bounce' ) {
		update_user_meta( $user_id, self::PAUSED, $why );
	}

	public static function resume( $user_id ) {
		delete_user_meta( $user_id, self::PAUSED );
	}

	/* ---------- Unsubscribe ---------- */

	private static function sign( $user_id, $list, $seed ) {
		return substr( hash_hmac( 'sha256', 'unsub|' . $user_id . '|' . $list . '|' . $seed, wp_salt( 'auth' ) ), 0, 40 );
	}

	public static function token( $user_id, $list ) {
		$seed = (string) get_user_meta( $user_id, self::SEED, true );
		if ( '' === $seed ) {
			$seed = wp_generate_password( 24, false );
			update_user_meta( $user_id, self::SEED, $seed );
		}
		return (int) $user_id . '.' . $list . '.' . self::sign( $user_id, $list, $seed );
	}

	/** @return array|null user_id and list. */
	public static function read_token( $token ) {
		$parts = is_string( $token ) ? explode( '.', $token ) : array();
		if ( 3 !== count( $parts ) || ! ctype_digit( $parts[0] ) ) {
			return null;
		}
		$user_id = (int) $parts[0];
		$seed    = (string) get_user_meta( $user_id, self::SEED, true );
		if ( '' === $seed || ! hash_equals( self::sign( $user_id, $parts[1], $seed ), $parts[2] ) ) {
			return null;
		}
		return array(
			'user_id' => $user_id,
			'list'    => $parts[1],
		);
	}

	public static function unsubscribe_url( $user_id, $list ) {
		return add_query_arg( self::VAR, rawurlencode( self::token( $user_id, $list ) ), home_url( '/' ) );
	}

	public static function headers( $user_id, $list ) {
		return array(
			'List-Unsubscribe: <' . self::unsubscribe_url( $user_id, $list ) . '>',
			'List-Unsubscribe-Post: List-Unsubscribe=One-Click',
		);
	}

	/**
	 * A POST (the mail app's button, or ours) turns the list off. A GET only shows the button,
	 * because mail scanners open every link in a message.
	 */
	public static function handle() {
		// phpcs:disable WordPress.Security.NonceVerification -- the token is the authorization.
		if ( ! isset( $_GET[ self::VAR ] ) ) {
			return;
		}
		$found = self::read_token( sanitize_text_field( wp_unslash( $_GET[ self::VAR ] ) ) );
		$post  = isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'];
		// phpcs:enable
		$name  = $found && isset( self::$lists[ $found['list'] ] ) ? self::$lists[ $found['list'] ]['label'] : __( 'these emails', 'dos-accounts' );
		$ok    = $found && $post && self::set( $found['user_id'], $found['list'], false );
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Referrer-Policy: no-referrer' );
		if ( ! $found ) {
			$body = '<h1>' . esc_html__( "This link doesn't work any more", 'dos-accounts' ) . '</h1><p><a href="' . esc_url( Front::url( 'account' ) ) . '">' . esc_html__( 'Sign in to change your email settings', 'dos-accounts' ) . '</a></p>';
		} elseif ( $ok ) {
			$body = '<h1>' . esc_html__( "You're unsubscribed", 'dos-accounts' ) . '</h1><p>'
				/* translators: %s: name of the mail list. */
				. esc_html( sprintf( __( "We won't send you “%s” any more. Your account is still open.", 'dos-accounts' ), $name ) )
				. '</p><p><a href="' . esc_url( Front::url( 'account' ) ) . '">' . esc_html__( 'Change your email settings', 'dos-accounts' ) . '</a></p>';
		} else {
			$body = '<h1>' . esc_html__( 'Unsubscribe?', 'dos-accounts' ) . '</h1><p>'
				/* translators: %s: name of the mail list. */
				. esc_html( sprintf( __( 'Stop getting “%s”.', 'dos-accounts' ), $name ) )
				. '</p><form method="post"><button type="submit">' . esc_html__( 'Unsubscribe', 'dos-accounts' ) . '</button></form>';
		}
		wp_die( $body, esc_html( Settings::site_name() ), array( 'response' => $found ? 200 : 400 ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above.
	}
}
