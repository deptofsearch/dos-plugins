<?php
/**
 * Shared request guards: client IP, rate limits, honeypot and Cloudflare Turnstile.
 *
 * @package FSBO
 */

namespace FSBO;

defined( 'ABSPATH' ) || exit;

final class Security {

	const HONEYPOT = 'website';

	/** Hostnames that are a host's temporary address for the site, never its real one (0.22.5). */
	const STAGING_HOST_SUFFIXES = array( '.hostingersite.com' );

	public static function hooks() {
		// The other helpers below are called by the pages that need them.
		add_action( 'init', array( __CLASS__, 'redirect_staging_host' ), 0 );
	}

	/**
	 * Where a request on a temporary host address should go: the same path and query on the site's real
	 * address. Hostinger keeps serving the temporary *.hostingersite.com name after a domain goes live, which
	 * would be an indexable copy of the whole site. Returns '' for every other host.
	 *
	 * @param string $host Request Host header.
	 * @param string $uri  Request path and query.
	 * @return string
	 */
	public static function staging_target( $host, $uri ) {
		$host = strtolower( (string) preg_replace( '/:\d+$/', '', trim( (string) $host ) ) );
		if ( ! self::is_staging_host( $host ) ) {
			return '';
		}
		// The stored address, not home_url(): on a temporary host, Hostinger's own plugin filters home_url()
		// to that temporary host (0.22.6), which made 0.22.5 compare the host with itself.
		$home = wp_parse_url( self::stored_home() );
		if ( empty( $home['host'] ) || self::is_staging_host( strtolower( $home['host'] ) ) || strtolower( $home['host'] ) === $host ) {
			return '';
		}
		$uri = (string) $uri;
		if ( '' === $uri || '/' !== $uri[0] ) {
			$uri = '/' . ltrim( $uri, '/' );
		}
		$base = ( empty( $home['scheme'] ) ? 'https' : $home['scheme'] ) . '://' . $home['host'] . ( empty( $home['port'] ) ? '' : ':' . $home['port'] );
		return $base . $uri;
	}

	private static function is_staging_host( $host ) {
		foreach ( (array) apply_filters( 'fsbo_staging_host_suffixes', self::STAGING_HOST_SUFFIXES ) as $suffix ) {
			$suffix = strtolower( (string) $suffix );
			if ( '' !== $suffix && strlen( $host ) > strlen( $suffix ) && substr( $host, -strlen( $suffix ) ) === $suffix ) {
				return true;
			}
		}
		return false;
	}

	/** The site address as saved in Settings (WP_HOME wins when wp-config sets it), past any option filters. */
	public static function stored_home() {
		if ( defined( 'WP_HOME' ) && WP_HOME ) {
			return (string) WP_HOME;
		}
		global $wpdb;
		$home = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'home' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the cached value is the filtered one.
		return $home ? (string) $home : home_url( '/' );
	}

	/**
	 * Requests on a temporary host address get a small "this site has moved" page (0.22.7), not a redirect.
	 *
	 * Hostinger's preview proxy swaps the real domain for the temporary one in everything it passes on, the
	 * Location header included, so 0.22.6's 301 pointed back at itself and looped. This page is 410 Gone with
	 * an X-Robots-Tag noindex header (no domain in it, so nothing to swap), and it forwards the visitor in the
	 * browser to an address it builds from a reversed string the proxy can't recognize.
	 */
	public static function redirect_staging_host() {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return;
		}
		$host   = isset( $_SERVER['HTTP_HOST'] ) ? wp_unslash( $_SERVER['HTTP_HOST'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared, never printed.
		$uri    = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- escaped below.
		$target = esc_url_raw( self::staging_target( $host, $uri ) );
		if ( '' === $target ) {
			return;
		}
		status_header( 410 );
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Content-Type: text/html; charset=utf-8' );
		echo self::moved_page( $target ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built and escaped in moved_page().
		exit;
	}

	/** The "moved" page. The target address appears only reversed, so no proxy rewrite can match it. */
	public static function moved_page( $target ) {
		$name     = get_bloginfo( 'name' );
		$reversed = wp_json_encode( strrev( $target ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES );
		return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
			. '<meta name="robots" content="noindex,nofollow"><title>' . esc_html__( 'This site has moved', 'dos-fsbo-core' ) . '</title>'
			. '<style>body{margin:0;font:17px/1.5 system-ui,-apple-system,sans-serif;background:#f5f7fa;color:#1f3a5f}main{max-width:34rem;margin:15vh auto;padding:2rem;background:#fff;border-radius:12px;box-shadow:0 1px 6px rgba(0,0,0,.08)}h1{margin:0 0 .5rem;font-size:1.5rem}a{color:#c2541f;font-weight:600}</style></head>'
			. '<body><main><h1>' . esc_html__( 'This site has moved', 'dos-fsbo-core' ) . '</h1>'
			/* translators: %s: site name. */
			. '<p>' . esc_html( sprintf( __( '%s now lives at its own address. Taking you there now.', 'dos-fsbo-core' ), $name ) ) . '</p>'
			. '<p><a id="fsbo-moved" href="#">' . esc_html__( 'Go to the new site', 'dos-fsbo-core' ) . '</a></p></main>'
			. '<script>(function(){var u=' . $reversed . '.split("").reverse().join("");document.getElementById("fsbo-moved").href=u;location.replace(u);})();</script>'
			. '</body></html>';
	}

	/** Remote address as the web server reports it. Proxies are handled by the host, not trusted here. */
	public static function client_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$ip = filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '0.0.0.0';
		return apply_filters( 'fsbo_client_ip', $ip );
	}

	public static function ip_hash() {
		return hash_hmac( 'sha256', self::client_ip(), wp_salt( 'auth' ) );
	}

	/**
	 * Count one hit against a bucket.
	 *
	 * @param string $key    Bucket name (hashed before it is stored).
	 * @param int    $limit  Hits allowed per window.
	 * @param int    $window Window in seconds.
	 * @return bool True while the caller is still within the limit.
	 */
	public static function hit( $key, $limit, $window ) {
		$option = 'fsbo_rl_' . md5( $key );
		$data   = get_transient( $option );
		$now    = time();
		if ( ! is_array( $data ) || $data['expires'] <= $now ) {
			$data = array(
				'count'   => 0,
				'expires' => $now + $window,
			);
		}
		++$data['count'];
		set_transient( $option, $data, max( 1, $data['expires'] - $now ) );
		return $data['count'] <= $limit;
	}

	/** True when the bucket is already past its limit, without counting a hit. */
	public static function over( $key, $limit ) {
		$data = get_transient( 'fsbo_rl_' . md5( $key ) );
		return is_array( $data ) && $data['expires'] > time() && $data['count'] >= $limit;
	}

	public static function clear( $key ) {
		delete_transient( 'fsbo_rl_' . md5( $key ) );
	}

	/** Hidden field bots fill in. */
	public static function honeypot_field() {
		return '<p class="fsbo-hp" aria-hidden="true"><label>' . esc_html__( 'Leave this field empty', 'dos-fsbo-core' ) . '<input type="text" name="' . esc_attr( self::HONEYPOT ) . '" value="" tabindex="-1" autocomplete="off"></label></p>';
	}

	public static function honeypot_tripped( $value ) {
		return is_scalar( $value ) && '' !== trim( (string) $value );
	}

	public static function turnstile_enabled() {
		return '' !== (string) get_option( 'fsbo_turnstile_site_key', '' ) && '' !== (string) get_option( 'fsbo_turnstile_secret', '' );
	}

	/** Widget markup, or '' when Turnstile is not configured (local development). */
	public static function turnstile_widget() {
		if ( ! self::turnstile_enabled() ) {
			return '';
		}
		wp_enqueue_script( 'fsbo-turnstile', 'https://challenges.cloudflare.com/turnstile/v0/api.js', array(), null, array( 'strategy' => 'async' ) ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
		return '<div class="cf-turnstile" data-sitekey="' . esc_attr( (string) get_option( 'fsbo_turnstile_site_key' ) ) . '"></div>';
	}

	/**
	 * Verify a Turnstile response server-side. Passes when Turnstile is not configured.
	 *
	 * @param string $token The cf-turnstile-response value.
	 * @return bool
	 */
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
					'secret'   => (string) get_option( 'fsbo_turnstile_secret' ),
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
