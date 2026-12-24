<?php
/**
 * Request guards: client IP, rate limits, honeypot, same-origin check and Cloudflare Turnstile.
 *
 * @package DOS_Accounts
 */

namespace DOS_Accounts;

defined( 'ABSPATH' ) || exit;

final class Security {

	const HONEYPOT = 'website';

	/** Remote address as the web server reports it. Proxies are the host's job, not trusted here. */
	public static function client_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$ip = filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '0.0.0.0';
		return (string) apply_filters( 'dos_accounts_client_ip', $ip );
	}

	public static function ip_hash() {
		return hash_hmac( 'sha256', self::client_ip(), wp_salt( 'auth' ) );
	}

	/** Count one hit against a bucket. True while the caller is still within the limit. */
	public static function hit( $key, $limit, $window ) {
		$name = 'dos_acct_rl_' . md5( $key );
		$data = get_transient( $name );
		$now  = time();
		if ( ! is_array( $data ) || $data['expires'] <= $now ) {
			$data = array(
				'count'   => 0,
				'expires' => $now + $window,
			);
		}
		++$data['count'];
		set_transient( $name, $data, max( 1, $data['expires'] - $now ) );
		return $data['count'] <= $limit;
	}

	public static function honeypot_tripped( $value ) {
		return is_scalar( $value ) && '' !== trim( (string) $value );
	}

	/** False when the browser says the request came from another site. No Origin header passes. */
	public static function same_origin() {
		$origin = isset( $_SERVER['HTTP_ORIGIN'] ) ? esc_url_raw( wp_unslash( $_SERVER['HTTP_ORIGIN'] ) ) : '';
		if ( ! isset( $_SERVER['HTTP_ORIGIN'] ) ) {
			return true;
		}
		$host  = self::bare_host( wp_parse_url( $origin, PHP_URL_HOST ) );
		$hosts = array( self::bare_host( wp_parse_url( home_url(), PHP_URL_HOST ) ), self::bare_host( wp_parse_url( site_url(), PHP_URL_HOST ) ) );
		return '' !== $host && in_array( $host, $hosts, true );
	}

	private static function bare_host( $host ) {
		return preg_replace( '/^www\./', '', strtolower( (string) $host ) );
	}

	public static function turnstile_enabled() {
		return '' !== (string) Settings::get( 'turnstile_key' ) && '' !== Settings::turnstile_secret();
	}

	/** Verify a Turnstile response server-side. Passes when Turnstile isn't set up. */
	public static function turnstile_ok( $token ) {
		if ( ! self::turnstile_enabled() ) {
			return true;
		}
		$token = is_string( $token ) ? trim( $token ) : '';
		if ( '' === $token || strlen( $token ) > 2048 ) {
			return false;
		}
		$response = wp_remote_post(
			'https://challenges.cloudflare.com/turnstile/v0/siteverify',
			array(
				'timeout' => 8,
				'body'    => array(
					'secret'   => Settings::turnstile_secret(),
					'response' => $token,
					'remoteip' => self::client_ip(),
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return false;
		}
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		return is_array( $body ) && ! empty( $body['success'] );
	}
}
