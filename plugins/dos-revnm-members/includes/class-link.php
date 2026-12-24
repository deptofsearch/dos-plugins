<?php
/**
 * The address in what a member types or pastes: a plain address, or a link to a home's listing.
 *
 * Big listing sites put the address, or Zillow's property ID, in the link itself, so their pages are
 * never opened. For any other site the page is opened once and only an address is taken from it.
 * The facts always come from the property lookup, not from the listing.
 *
 * Opening a link somebody else chose is guarded: web addresses on public servers only, the
 * connection pinned to the IP that was checked, every redirect checked again, and nothing from
 * the page shown to the member.
 *
 * @package DOS_REVNM_Members
 */

namespace REVNM_Members;

defined( 'ABSPATH' ) || exit;

final class Link {

	/** Sites that refuse automated visits. Their links are read, never opened. */
	const NEVER_OPEN = array( 'zillow.com', 'redfin.com', 'homes.com', 'realtor.com', 'trulia.com', 'apartments.com' );
	const HOPS       = 4;
	const MAX_BYTES  = 1500000;
	const UNIT       = '(?:apartment|apt|unit|suite|ste|spc|trlr)';
	/** Words that follow a number that isn't a house number: "3 beds", "24 photos". */
	const COUNTS     = array( 'bed', 'beds', 'bedroom', 'bedrooms', 'bd', 'bds', 'br', 'bath', 'baths', 'bathroom', 'bathrooms', 'ba', 'sq', 'sqft', 'acre', 'acres', 'car', 'story', 'photos', 'home', 'homes', 'day', 'days' );

	/* ---------- Reading (no WordPress needed) ---------- */

	private static function words( $s ) {
		$s = str_replace( '#', ' unit ', (string) $s );
		$s = preg_replace( "/[^\p{L}\p{N}'\/]+/u", ' ', $s );
		$s = preg_replace( '/\b(' . self::UNIT . ') (?:unit|no) /i', '$1 ', (string) $s );
		return trim( (string) $s );
	}

	private static function state( $s ) {
		$s = strtoupper( $s );
		return isset( City_Data::STATES[ $s ] ) ? $s : '';
	}

	/** "163 297977 519 Cullum" is 519 Cullum: from the first number that is followed by a street name. */
	private static function from_house_number( $s ) {
		$t = explode( ' ', $s );
		foreach ( $t as $i => $w ) {
			if ( preg_match( '/^\d{1,6}[a-z]?$/i', $w ) && isset( $t[ $i + 1 ] ) && preg_match( '/\p{L}/u', $t[ $i + 1 ] ) && ! in_array( strtolower( $t[ $i + 1 ] ), self::COUNTS, true ) ) {
				$t = array_slice( $t, $i );
				return count( $t ) >= 2 && count( $t ) <= 14 ? implode( ' ', $t ) : '';
			}
		}
		return '';
	}

	private static function made( $street, $city, $state, $zip ) {
		$street = self::from_house_number( $street );
		if ( '' === $street || '' === $state ) {
			return null;
		}
		return array(
			'address' => $street . ( '' !== $city ? ', ' . $city : '' ) . ', ' . $state . ( '' !== $zip ? ' ' . $zip : '' ),
			'street'  => $street,
			'unit'    => preg_match( '/\b' . self::UNIT . ' ([a-z0-9]+)\b/i', $street, $m ) ? $m[1] : '',
			'state'   => $state,
			'zip'     => $zip,
			'zpid'    => '',
		);
	}

	/** An address in a line of text. It needs a house number, and a state with a ZIP or at the end. */
	public static function from_text( $text ) {
		$s = self::words( $text );
		if ( preg_match_all( '/ ([a-z]{2}) (\d{5})(?!\d)/i', $s, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			foreach ( $all as $m ) {
				$got = self::made( substr( $s, 0, $m[0][1] ), '', self::state( $m[1][0] ), $m[2][0] );
				if ( $got ) {
					return $got;
				}
			}
		}
		if ( preg_match( '/^(.+) ([a-z]{2})( ' . self::UNIT . ' [a-z0-9]+)?$/i', $s, $m ) ) {
			$got = self::made( $m[1], '', self::state( $m[2] ), '' );
			if ( $got && ! empty( $m[3] ) ) {
				$got['unit'] = substr( strrchr( $m[3], ' ' ), 1 );
				$got['address'] = $got['street'] . ' UNIT ' . $got['unit'] . ', ' . $got['state'];
			}
			return $got;
		}
		return null;
	}

	public static function host( $url ) {
		return preg_replace( '/^www\./', '', strtolower( trim( (string) parse_url( $url, PHP_URL_HOST ), '.' ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}

	private static function on( $host, array $sites ) {
		foreach ( $sites as $site ) {
			if ( $host === $site || substr( $host, -strlen( '.' . $site ) ) === '.' . $site ) {
				return true;
			}
		}
		return false;
	}

	/** The address written in a link's path, or Zillow's property ID. */
	public static function from_url( $url ) {
		$path = rawurldecode( (string) parse_url( $url, PHP_URL_PATH ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! preg_match( '//u', $path ) ) {
			return null;
		}
		if ( self::on( self::host( $url ), array( 'zillow.com' ) ) && preg_match( '#/(\d{1,12})_zpid#', $path, $m ) ) {
			return array( 'address' => '', 'street' => '', 'unit' => '', 'state' => '', 'zip' => '', 'zpid' => $m[1] );
		}
		$parts = array_values( array_filter( array_map( array( __CLASS__, 'words' ), explode( '/', $path ) ), 'strlen' ) );
		// The whole address in one part, with its ZIP.
		foreach ( $parts as $p ) {
			$got = self::from_text( $p );
			if ( $got && '' !== $got['zip'] ) {
				return $got;
			}
		}
		// /WA/Kennewick/120-Example-St-99336/unit-4B
		foreach ( $parts as $i => $p ) {
			if ( 2 === strlen( $p ) && self::state( $p ) && isset( $parts[ $i + 2 ] ) && preg_match( '/^[^\d]+$/', $parts[ $i + 1 ] ) && preg_match( '/^(\d+[a-z]? .*?)(?: (\d{5}))?$/i', $parts[ $i + 2 ], $m ) ) {
				$unit = isset( $parts[ $i + 3 ] ) && preg_match( '/^' . self::UNIT . ' [a-z0-9]+$/i', $parts[ $i + 3 ] ) ? ' ' . $parts[ $i + 3 ] : '';
				$got  = self::made( $m[1] . $unit, $parts[ $i + 1 ], self::state( $p ), isset( $m[2] ) ? $m[2] : '' );
				if ( $got ) {
					return $got;
				}
			}
		}
		// /120-Example-St/Kennewick/WA/99336, then one part without a ZIP.
		$got = self::from_text( implode( ' ', $parts ) );
		if ( $got && '' !== $got['zip'] ) {
			return $got;
		}
		foreach ( $parts as $p ) {
			$got = self::from_text( $p );
			if ( $got ) {
				return $got;
			}
		}
		return null;
	}

	/** The home's address in a listing page: its structured data, else its title and description. */
	public static function from_html( $html ) {
		preg_match_all( '#<script[^>]+application/ld\+json[^>]*>(.*?)</script>#is', $html, $blocks );
		foreach ( $blocks[1] as $json ) {
			$got = self::from_data( json_decode( trim( $json ), true ), 0 );
			if ( $got ) {
				return $got;
			}
		}
		$lines = array();
		preg_match_all( '#<meta\s[^>]*>#i', $html, $metas );
		foreach ( $metas[0] as $tag ) {
			if ( preg_match( '#(?:name|property)\s*=\s*["\'](?:og:title|og:description|description|twitter:title)["\']#i', $tag ) && preg_match( '#content\s*=\s*(["\'])(.*?)\1#is', $tag, $m ) ) {
				$lines[] = $m[2];
			}
		}
		if ( preg_match( '#<title[^>]*>(.*?)</title>#is', $html, $m ) ) {
			array_unshift( $lines, $m[1] );
		}
		if ( preg_match( '#<h1[^>]*>(.*?)</h1>#is', $html, $m ) ) {
			$lines[] = preg_replace( '/<[^>]*>/', ' ', $m[1] );
		}
		foreach ( $lines as $line ) {
			$got = self::from_text( html_entity_decode( $line, ENT_QUOTES, 'UTF-8' ) );
			if ( $got && '' !== $got['zip'] ) {
				return $got;
			}
		}
		return null;
	}

	/** Skips the addresses of the agent, the brokerage and the site itself. */
	private static function from_data( $node, $depth ) {
		if ( ! is_array( $node ) || $depth > 8 ) {
			return null;
		}
		$type = implode( ' ', array_filter( (array) ( isset( $node['@type'] ) ? $node['@type'] : '' ), 'is_string' ) );
		if ( preg_match( '/agent|organi[sz]ation|business|person|broker|office/i', $type ) ) {
			return null;
		}
		$a = isset( $node['address'] ) && is_array( $node['address'] ) ? $node['address'] : array();
		$s = static function ( $key ) use ( $a ) {
			return isset( $a[ $key ] ) && is_scalar( $a[ $key ] ) ? (string) $a[ $key ] : '';
		};
		if ( '' !== $s( 'streetAddress' ) ) {
			$state = array_search( strtolower( $s( 'addressRegion' ) ), array_map( 'strtolower', City_Data::STATES ), true );
			$got   = self::from_text( $s( 'streetAddress' ) . ', ' . $s( 'addressLocality' ) . ', ' . ( $state ? $state : $s( 'addressRegion' ) ) . ' ' . substr( $s( 'postalCode' ), 0, 5 ) );
			if ( $got ) {
				return $got;
			}
		}
		foreach ( $node as $child ) {
			$got = self::from_data( $child, $depth + 1 );
			if ( $got ) {
				return $got;
			}
		}
		return null;
	}

	/** Whether every address a host has is a public one. */
	public static function is_public( array $ips ) {
		foreach ( $ips as $ip ) {
			// PHP's reserved list leaves out carrier NAT, benchmarking and multicast.
			if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) || preg_match( '/^(100\.(6[4-9]|[7-9]\d|1[01]\d|12[0-7])|198\.1[89]|192\.0\.0|22[4-9]|23\d)\./', $ip ) ) {
				return false;
			}
		}
		return (bool) $ips;
	}

	/* ---------- Opening a page ---------- */

	/** Whether open() may be tried: a web link to a site other than this one that allows visits. */
	public static function can_open( $url ) {
		$p = parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return $p && isset( $p['scheme'], $p['host'] ) && in_array( strtolower( $p['scheme'] ), array( 'http', 'https' ), true ) && ! isset( $p['port'] ) && ! isset( $p['user'] )
			&& self::host( $url ) !== self::host( home_url() ) && ! self::on( self::host( $url ), self::NEVER_OPEN );
	}

	/** Follows a link, for shortened ones too, until an address turns up. */
	public static function open( $url ) {
		for ( $i = 0; $i < self::HOPS; $i++ ) {
			if ( ! self::can_open( $url ) ) {
				return null;
			}
			$host = parse_url( $url, PHP_URL_HOST ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			$ips  = (array) gethostbynamel( $host );
			if ( ! self::is_public( array_filter( $ips ) ) ) {
				return null;
			}
			// Connect to the IP just checked, so a second DNS answer can't point inside.
			$pin = static function ( $curl ) use ( $host, $ips ) {
				curl_setopt( $curl, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4 ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				curl_setopt( $curl, CURLOPT_RESOLVE, array( "$host:443:{$ips[0]}", "$host:80:{$ips[0]}" ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			};
			add_action( 'http_api_curl', $pin );
			$res = wp_safe_remote_get( $url, array( 'timeout' => 8, 'redirection' => 0, 'limit_response_size' => self::MAX_BYTES ) );
			remove_action( 'http_api_curl', $pin );
			if ( is_wp_error( $res ) ) {
				return null;
			}
			$to = wp_remote_retrieve_header( $res, 'location' );
			if ( wp_remote_retrieve_response_code( $res ) < 300 || ! is_string( $to ) || '' === $to ) {
				return self::from_html( wp_remote_retrieve_body( $res ) );
			}
			$url = \WP_Http::make_absolute_url( $to, $url );
			$got = self::from_url( $url );
			if ( $got ) {
				return $got;
			}
		}
		return null;
	}
}
