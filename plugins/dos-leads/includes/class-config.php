<?php
/**
 * The three wp-config.php constants. They are never stored in the database and the key is never shown.
 *
 * @package DOS_Leads
 */

namespace DOS_Leads;

defined( 'ABSPATH' ) || exit;

final class Config {

	const SITE = 'DOS_LEADS_SITE';
	const KEY  = 'DOS_LEADS_KEY';
	const URL  = 'DOS_LEADS_URL';

	private static function raw( $name ) {
		return defined( $name ) ? (string) constant( $name ) : '';
	}

	/** Whether a value is well-formed for the named constant. */
	public static function valid( $name, $value ) {
		$value = (string) $value;
		switch ( $name ) {
			case self::SITE:
				return (bool) preg_match( '/^[a-z0-9][a-z0-9-]{0,62}$/D', $value );
			case self::KEY:
				return strlen( $value ) >= 32;
			case self::URL:
				// The second check is the one wp_safe_remote_post() applies, so "Set" means it can be posted to.
				return 0 === strpos( $value, 'https://' ) && wp_parse_url( $value, PHP_URL_HOST ) && false !== wp_http_validate_url( $value );
		}
		return false;
	}

	/** The constant's value, or '' when it is missing or malformed. */
	private static function get( $name ) {
		$value = self::raw( $name );
		return self::valid( $name, $value ) ? $value : '';
	}

	public static function site() {
		return self::get( self::SITE );
	}

	public static function key() {
		return self::get( self::KEY );
	}

	public static function url() {
		return self::get( self::URL );
	}

	/** @return array Constant name => 'missing', 'malformed' or '' (fine). */
	public static function status() {
		$out = array();
		foreach ( array( self::SITE, self::KEY, self::URL ) as $name ) {
			$value = self::raw( $name );
			if ( '' === $value ) {
				$out[ $name ] = 'missing';
			} else {
				$out[ $name ] = self::valid( $name, $value ) ? '' : 'malformed';
			}
		}
		return $out;
	}

	/** Leads are only sent when all three are set and well-formed. */
	public static function ready() {
		return ! array_filter( self::status() );
	}
}
