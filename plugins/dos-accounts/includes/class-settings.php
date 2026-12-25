<?php
/**
 * Settings, one option. SMTP and the Turnstile secret can also come from wp-config.php; the SMTP
 * password only comes from there, so it never sits in the database or an export of it.
 *
 * @package DOS_Accounts
 */

namespace DOS_Accounts;

defined( 'ABSPATH' ) || exit;

final class Settings {

	const OPTION    = 'dos_accounts';
	const TURNSTILE = array( 'turnstile_key', 'turnstile_secret' );

	public static function defaults() {
		return array(
			'page_id'          => 0,
			'from_email'       => '',
			'reply_to'         => '',
			'menu_location'    => '',
			'menu_label'       => '',
			'menu_button'      => '',
			'turnstile_key'    => '',
			'turnstile_secret' => '',
			'postal'           => '',
			'batch'            => 50,
			'consent'          => '',
			'report_to'        => '',
			'report_skip'      => '',
		);
	}

	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : '';
	}

	public static function all() {
		$saved = get_option( self::OPTION, array() );
		$all   = array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
		foreach ( self::TURNSTILE as $k ) {
			$all[ $k ] = self::cloudflare( $all[ $k ] );
		}
		return $all;
	}

	/**
	 * The value when it looks like a Turnstile key or secret ("0x4AAA…", or Cloudflare's 1x, 2x and
	 * 3x test keys), else ''. The site key is printed on public pages, so nothing else may pass:
	 * browsers have filled these fields with a saved login.
	 */
	public static function cloudflare( $v ) {
		return is_string( $v ) && preg_match( '/^[0-3]x[A-Za-z0-9_-]{18,98}$/D', $v ) ? $v : '';
	}

	/** Remove stored Turnstile values that can't be keys. They may be someone's saved login. */
	public static function drop_bad_turnstile() {
		$saved = get_option( self::OPTION, array() );
		if ( ! is_array( $saved ) ) {
			return;
		}
		$clean = $saved;
		foreach ( self::TURNSTILE as $k ) {
			if ( isset( $clean[ $k ] ) ) {
				$clean[ $k ] = self::cloudflare( $clean[ $k ] );
			}
		}
		if ( $clean !== $saved ) {
			update_option( self::OPTION, $clean );
		}
	}

	/** Clean a settings form. An empty secret field keeps the stored secret. */
	public static function sanitize( array $in ) {
		$old  = self::all();
		$text = static function ( $k ) use ( $in ) {
			return isset( $in[ $k ] ) && is_scalar( $in[ $k ] ) ? sanitize_text_field( (string) $in[ $k ] ) : '';
		};
		$mail = static function ( $k ) use ( $text ) {
			$v = sanitize_email( $text( $k ) );
			return is_email( $v ) ? $v : '';
		};
		$key    = self::cloudflare( $text( 'turnstile_key' ) );
		$secret = self::cloudflare( $text( 'turnstile_secret' ) );
		return array(
			'page_id'          => absint( $text( 'page_id' ) ),
			'from_email'       => $mail( 'from_email' ),
			'reply_to'         => $mail( 'reply_to' ),
			'menu_location'    => sanitize_key( $text( 'menu_location' ) ),
			'menu_label'       => $text( 'menu_label' ),
			'menu_button'      => $text( 'menu_button' ),
			'turnstile_key'    => $key,
			'turnstile_secret' => '' === $key ? '' : ( '' !== $secret ? $secret : $old['turnstile_secret'] ),
			'postal'           => $text( 'postal' ),
			'batch'            => max( 1, min( 200, absint( $text( 'batch' ) ) ) ),
			'consent'          => $text( 'consent' ),
			'report_to'        => $mail( 'report_to' ),
			'report_skip'      => implode( "\n", array_filter( preg_split( '/[\s,;<>]+/', isset( $in['report_skip'] ) && is_string( $in['report_skip'] ) ? sanitize_textarea_field( $in['report_skip'] ) : '' ), 'is_email' ) ),
		);
	}

	public static function turnstile_secret() {
		return defined( 'DOS_ACCOUNTS_TURNSTILE_SECRET' ) ? (string) DOS_ACCOUNTS_TURNSTILE_SECRET : (string) self::get( 'turnstile_secret' );
	}

	/** SMTP settings from wp-config.php, or null to use the site's normal mail path. */
	public static function smtp() {
		if ( ! defined( 'DOS_ACCOUNTS_SMTP_HOST' ) || ! DOS_ACCOUNTS_SMTP_HOST ) {
			return null;
		}
		return array(
			'host'   => (string) DOS_ACCOUNTS_SMTP_HOST,
			'port'   => defined( 'DOS_ACCOUNTS_SMTP_PORT' ) ? (int) DOS_ACCOUNTS_SMTP_PORT : 465,
			'secure' => defined( 'DOS_ACCOUNTS_SMTP_SECURE' ) ? (string) DOS_ACCOUNTS_SMTP_SECURE : 'ssl',
			'user'   => defined( 'DOS_ACCOUNTS_SMTP_USER' ) ? (string) DOS_ACCOUNTS_SMTP_USER : '',
			'pass'   => defined( 'DOS_ACCOUNTS_SMTP_PASS' ) ? (string) DOS_ACCOUNTS_SMTP_PASS : '',
		);
	}

	public static function site_name() {
		return wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	}
}
