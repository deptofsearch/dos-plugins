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

	const OPTION = 'dos_accounts';

	public static function defaults() {
		return array(
			'page_id'          => 0,
			'from_email'       => '',
			'reply_to'         => '',
			'menu_location'    => '',
			'menu_label'       => '',
			'turnstile_key'    => '',
			'turnstile_secret' => '',
			'postal'           => '',
			'batch'            => 50,
			'consent'          => '',
		);
	}

	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : '';
	}

	public static function all() {
		$saved = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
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
		$secret = $text( 'turnstile_secret' );
		return array(
			'page_id'          => absint( $text( 'page_id' ) ),
			'from_email'       => $mail( 'from_email' ),
			'reply_to'         => $mail( 'reply_to' ),
			'menu_location'    => sanitize_key( $text( 'menu_location' ) ),
			'menu_label'       => $text( 'menu_label' ),
			'turnstile_key'    => $text( 'turnstile_key' ),
			'turnstile_secret' => '' === $text( 'turnstile_key' ) ? '' : ( '' !== $secret ? $secret : $old['turnstile_secret'] ),
			'postal'           => $text( 'postal' ),
			'batch'            => max( 1, min( 200, absint( $text( 'batch' ) ) ) ),
			'consent'          => $text( 'consent' ),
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
