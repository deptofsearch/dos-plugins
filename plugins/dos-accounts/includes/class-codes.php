<?php
/**
 * Emailed 6-digit codes.
 *
 * - Stored only as an HMAC, valid 10 minutes, 5 tries, 10 wrong codes a day per address.
 * - Bound to the browser that asked (an HttpOnly cookie whose hash is stored with the code), so
 *   nobody can be signed in to someone else's account with a code they didn't ask for.
 * - One check at a time per code (a MySQL named lock), so parallel guesses can't share a try.
 *
 * @package DOS_Accounts
 */

namespace DOS_Accounts;

defined( 'ABSPATH' ) || exit;

final class Codes {

	const COOKIE    = 'dos_acct_pc';
	const TTL       = 600;
	const MAX_TRIES = 5;

	private static function key( $pending ) {
		return 'dos_acct_code_' . $pending;
	}

	private static function fail_key( $email ) {
		return 'dos_acct_fail_' . md5( $email );
	}

	private static function hash( $pending, $code ) {
		return hash_hmac( 'sha256', $pending . '|' . $code, wp_salt( 'nonce' ) );
	}

	private static function error( $code, $message, $status = 400 ) {
		return new \WP_Error( $code, $message, array( 'status' => $status ) );
	}

	/**
	 * Email a code and remember what it is for.
	 *
	 * @param string $email   Address, already validated.
	 * @param array  $context Passed to dos_accounts_signed_in once the code is right.
	 * @return string|\WP_Error Pending ID.
	 */
	public static function start( $email, array $context = array() ) {
		$email = strtolower( $email );
		if ( (int) get_transient( self::fail_key( $email ) ) >= 10 ) {
			return self::error( 'dos_rate', __( 'Too many wrong codes for this address today. Please try again tomorrow.', 'dos-accounts' ), 429 );
		}
		$limits = (array) apply_filters(
			'dos_accounts_code_limits',
			array(
				'email' => 5,
				'ip'    => 20,
				'site'  => 300,
			)
		);
		if ( ! Security::hit( 'ip:' . Security::ip_hash(), $limits['ip'], HOUR_IN_SECONDS )
			|| ! Security::hit( 'email:' . $email, $limits['email'], HOUR_IN_SECONDS )
			|| ! Security::hit( 'site', $limits['site'], HOUR_IN_SECONDS ) ) {
			return self::error( 'dos_rate', __( 'Too many codes were requested. Please wait a while and try again.', 'dos-accounts' ), 429 );
		}
		$pending = wp_generate_password( 32, false );
		$browser = wp_generate_password( 32, false );
		$code    = str_pad( (string) random_int( 0, 999999 ), 6, '0', STR_PAD_LEFT );
		set_transient(
			self::key( $pending ),
			array(
				'email'   => $email,
				'context' => $context,
				'hash'    => self::hash( $pending, $code ),
				'browser' => hash( 'sha256', $browser ),
				'tries'   => 0,
				'expires' => time() + self::TTL,
			),
			self::TTL
		);
		$sent = Mailer::send(
			$email,
			/* translators: %s: 6-digit code. */
			sprintf( __( 'Your code: %s', 'dos-accounts' ), $code ),
			array(
				/* translators: %s: site name. */
				sprintf( __( 'Enter this code to sign in to %s:', 'dos-accounts' ), Settings::site_name() ),
				'',
				$code,
				'',
				__( "It expires in 10 minutes. If you didn't ask for it, you can ignore this email.", 'dos-accounts' ),
			)
		);
		if ( ! $sent ) {
			delete_transient( self::key( $pending ) );
			return self::error( 'dos_mail', __( 'We could not send the code. Please try again in a few minutes.', 'dos-accounts' ), 502 );
		}
		self::set_cookie( $browser );
		return $pending;
	}

	private static function set_cookie( $value ) {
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
	}

	/**
	 * Check a code. A right one is used up.
	 *
	 * @return array|\WP_Error email and context.
	 */
	public static function verify( $pending, $code ) {
		global $wpdb;
		if ( ! is_string( $pending ) || ! preg_match( '/^[A-Za-z0-9]{32}$/', $pending ) ) {
			return self::expired();
		}
		$lock = 'dos_acct_p_' . $pending;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) {
			return self::error( 'dos_rate', __( 'Please wait a moment and try again.', 'dos-accounts' ), 429 );
		}
		try {
			return self::check( $pending, $code );
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
		// phpcs:enable
	}

	private static function expired() {
		return self::error( 'dos_code_expired', __( 'That code has expired. Ask for a new one.', 'dos-accounts' ) );
	}

	private static function check( $pending, $code ) {
		$entry = get_transient( self::key( $pending ) );
		if ( ! is_array( $entry ) || $entry['expires'] < time() ) {
			return self::expired();
		}
		$browser = isset( $_COOKIE[ self::COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) : '';
		if ( '' === $browser || ! hash_equals( $entry['browser'], hash( 'sha256', $browser ) ) ) {
			return self::error( 'dos_code_browser', __( 'Enter the code in the same browser where you asked for it.', 'dos-accounts' ) );
		}
		if ( $entry['tries'] >= self::MAX_TRIES || (int) get_transient( self::fail_key( $entry['email'] ) ) >= 10 ) {
			delete_transient( self::key( $pending ) );
			return self::error( 'dos_code_locked', __( 'Too many wrong codes. Ask for a new one.', 'dos-accounts' ), 429 );
		}
		$code = is_scalar( $code ) ? preg_replace( '/\D/', '', (string) $code ) : '';
		if ( 6 !== strlen( $code ) || ! hash_equals( $entry['hash'], self::hash( $pending, $code ) ) ) {
			++$entry['tries'];
			set_transient( self::fail_key( $entry['email'] ), (int) get_transient( self::fail_key( $entry['email'] ) ) + 1, DAY_IN_SECONDS );
			set_transient( self::key( $pending ), $entry, max( 1, $entry['expires'] - time() ) );
			$left = self::MAX_TRIES - $entry['tries'];
			if ( $left < 1 ) {
				return self::error( 'dos_code_locked', __( 'Too many wrong codes. Ask for a new one.', 'dos-accounts' ), 429 );
			}
			/* translators: %d: tries left. */
			return self::error( 'dos_code_wrong', sprintf( _n( "That code isn't right. %d try left.", "That code isn't right. %d tries left.", $left, 'dos-accounts' ), $left ) );
		}
		delete_transient( self::key( $pending ) );
		return array(
			'email'   => $entry['email'],
			'context' => (array) $entry['context'],
		);
	}
}
