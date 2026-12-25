<?php
/**
 * My next home: the kind of home a member wants, and what it sells for in each city they compare.
 *
 * Every detail offered here is one the listing feed can really search on. Checked on 2026-12-25 and
 * left out: HOA fees (the feed ignores them), views, waterfront and parking spaces (hardly ever filled
 * in), and basements (homes recorded as "No Basement" count as having one). The feed can also leave out
 * communities for people 55 and over; that is about age, so it is never offered.
 *
 * One city takes two searches: homes sold in the last 90 days and homes for sale now. Price is not part
 * of the search. The answer keeps prices as 21 steps, 5% of the homes apart, so a new budget costs
 * nothing, and two members who want the same kind of home share one answer. The homes for sale come with
 * it for the gallery, in a second transient that only the tab reads: a big city has hundreds. Each home
 * links to its Zillow page. No photo and no Zestimate is asked for or kept. The searches run in the n8n
 * workflow "REVNM v2 - Home Match", asked the way class-lookup.php asks for a home.
 *
 * @package DOS_REVNM_Members
 */

namespace REVNM_Members;

defined( 'ABSPATH' ) || exit;

final class Next_Home {

	const META       = 'revnm_next_home';
	const LOG        = 'revnm_next_searches';
	const PATH       = 'revnm-home-match';
	const MAX_CITIES = 6;
	const KEEP       = 14 * DAY_IN_SECONDS;
	const FRESH      = 2 * DAY_IN_SECONDS; // Homes for sale go fast, so an answer older than this is asked for again.
	const GALLERY    = 24;                 // Homes sent to the page for each city.
	const PER_DAY    = 30;
	const SITE_DAY   = 150;
	const MIN_SALES  = 5;
	const WINDOW     = 90;

	const TYPES = array( 'house' => 'House', 'townhome' => 'Townhome', 'condo' => 'Condo' );
	/** The poster drawings in assets/posters, as <kind>-<n>.webp, and how many there are of each. */
	const POSTERS = array( 'house-classic' => 2, 'house-midcentury' => 2, 'house-suburban' => 2, 'house-new' => 2, 'townhome' => 2, 'condo' => 2 );
	const BEDS  = array( '' => 'Any', '2' => '2+', '3' => '3+', '4' => '4+', '5' => '5+' );
	const BATHS = array( '' => 'Any', '1.5' => '1.5+', '2' => '2+', '3' => '3+', '4' => '4+' );
	const BUILT = array( '' => 'Any', '1980' => '1980+', '2000' => '2000+', '2015' => '2015+', '2024' => '2024+' );
	const LOTS  = array( '' => 'Any', '10890' => '¼ acre+', '21780' => '½ acre+', '43560' => '1 acre+', '217800' => '5 acres+' );
	const MUST  = array( 'garage' => 'Garage', 'single' => 'Single story', 'ac' => 'A/C', 'pool' => 'Pool' );

	/* ---------- The home (no WordPress needed) ---------- */

	/** What the form sent, in the shape that is kept. Anything unknown is dropped. */
	public static function clean( array $in ) {
		$n    = static function ( $key, $min, $max, $step ) use ( $in ) {
			$v = isset( $in[ $key ] ) && is_numeric( $in[ $key ] ) ? (float) $in[ $key ] : 0;
			return $v > 0 ? (int) ( round( max( $min, min( $max, $v ) ) / $step ) * $step ) : 0;
		};
		$pick = static function ( $key, array $options ) use ( $in ) {
			$v = isset( $in[ $key ] ) && is_scalar( $in[ $key ] ) ? (string) $in[ $key ] : '';
			return isset( $options[ $v ] ) ? $v : '';
		};
		$some = static function ( $key, array $options ) use ( $in ) {
			$v = isset( $in[ $key ] ) && is_array( $in[ $key ] ) ? $in[ $key ] : array();
			return array_values( array_intersect( array_keys( $options ), array_filter( $v, 'is_string' ) ) );
		};
		$home = array(
			'min'      => $n( 'min', 10000, 100000000, 1 ),
			'max'      => $n( 'max', 10000, 100000000, 1 ),
			// To the nearest 50, so homes that are the same to a buyer share one search.
			'sqft_min' => $n( 'sqft_min', 200, 20000, 50 ),
			'sqft_max' => $n( 'sqft_max', 200, 20000, 50 ),
			'type'     => $some( 'type', self::TYPES ),
			'beds'     => $pick( 'beds', self::BEDS ),
			'baths'    => $pick( 'baths', self::BATHS ),
			'built'    => $pick( 'built', self::BUILT ),
			'lot'      => $pick( 'lot', self::LOTS ),
			'must'     => $some( 'must', self::MUST ),
		);
		foreach ( array( array( 'min', 'max' ), array( 'sqft_min', 'sqft_max' ) ) as $pair ) {
			if ( $home[ $pair[1] ] && $home[ $pair[0] ] > $home[ $pair[1] ] ) {
				list( $home[ $pair[1] ], $home[ $pair[0] ] ) = array( $home[ $pair[0] ], $home[ $pair[1] ] );
			}
		}
		return $home;
	}

	/** "$450,000 to $600,000", "Up to $600,000", "From $450,000" or ''. */
	public static function budget( array $home ) {
		if ( $home['min'] && $home['max'] ) {
			return Market::money( $home['min'] ) . ' to ' . Market::money( $home['max'] );
		}
		return $home['max'] ? 'Up to ' . Market::money( $home['max'] ) : ( $home['min'] ? 'From ' . Market::money( $home['min'] ) : '' );
	}

	/** Everything but the price, in words, one detail each. */
	public static function details( array $home ) {
		$out = $home['type'] ? array( implode( ' or ', array_map( static function ( $t ) {
			return self::TYPES[ $t ];
		}, $home['type'] ) ) ) : array( 'Any home type' );
		if ( '' !== $home['beds'] ) {
			$out[] = $home['beds'] . ' or more beds';
		}
		if ( '' !== $home['baths'] ) {
			$out[] = $home['baths'] . ' or more baths';
		}
		if ( $home['sqft_min'] || $home['sqft_max'] ) {
			$out[] = ( $home['sqft_min'] && $home['sqft_max'] ? number_format( $home['sqft_min'] ) . ' to ' . number_format( $home['sqft_max'] ) : ( $home['sqft_max'] ? 'Up to ' . number_format( $home['sqft_max'] ) : number_format( $home['sqft_min'] ) . ' or more' ) ) . ' sq ft';
		}
		if ( '' !== $home['built'] ) {
			$out[] = 'Built ' . $home['built'] . ' or later';
		}
		if ( '' !== $home['lot'] ) {
			$out[] = 'Lot of ' . rtrim( self::LOTS[ $home['lot'] ], '+' ) . ' or more';
		}
		foreach ( $home['must'] as $m ) {
			$out[] = self::MUST[ $m ];
		}
		return $out;
	}

	/** One search, whoever asks: the city and every detail but the price. */
	public static function key( $page_id, array $home ) {
		return 'revnm_match_' . md5( (int) $page_id . '|' . wp_json_encode( array_diff_key( $home, array( 'min' => 1, 'max' => 1 ) ) ) );
	}

	/* ---------- One city's answer (no WordPress needed) ---------- */

	/** The workflow's answer, checked, or null when it isn't one. */
	public static function clean_answer( $got ) {
		if ( ! is_array( $got ) || empty( $got['found'] ) ) {
			return null;
		}
		$out = array();
		foreach ( array( 'sold', 'sale' ) as $side ) {
			$s = isset( $got[ $side ] ) ? $got[ $side ] : null;
			if ( ! is_array( $s ) || ! isset( $s['count'] ) || ! is_numeric( $s['count'] ) ) {
				return null;
			}
			$list         = static function ( $key, $size ) use ( $s ) {
				$v = isset( $s[ $key ] ) && is_array( $s[ $key ] ) ? array_values( array_filter( $s[ $key ], 'is_numeric' ) ) : array();
				return $size === count( $v ) ? array_map( 'intval', $v ) : array();
			};
			$out[ $side ] = array(
				'count'  => max( 0, (int) $s['count'] ),
				'priced' => isset( $s['priced'] ) ? (int) $s['priced'] : 0,
				'steps'  => $list( 'steps', 21 ),
				'ppsf'   => isset( $s['ppsf'] ) ? (int) $s['ppsf'] : 0,
				'days'   => isset( $s['days'] ) ? (int) $s['days'] : 0,
				'counts' => $list( 'counts', 3 ),
			);
		}
		return $out;
	}

	/** The homes for sale in the workflow's answer, checked. One without a price or an ID is left out. */
	public static function clean_homes( $got ) {
		$out  = array();
		$text = static function ( $home, $key ) {
			return isset( $home[ $key ] ) && is_string( $home[ $key ] ) ? mb_substr( trim( wp_strip_all_tags( $home[ $key ] ) ), 0, 80 ) : '';
		};
		$n    = static function ( $home, $key ) {
			return isset( $home[ $key ] ) && is_numeric( $home[ $key ] ) && $home[ $key ] > 0 ? $home[ $key ] + 0 : 0;
		};
		foreach ( isset( $got['sale']['homes'] ) && is_array( $got['sale']['homes'] ) ? array_slice( $got['sale']['homes'], 0, 1000 ) : array() as $home ) {
			if ( ! is_array( $home ) || ! $n( $home, 'id' ) || ! $n( $home, 'price' ) ) {
				continue;
			}
			$out[] = array(
				'id'     => (int) $home['id'],
				'price'  => (int) $home['price'],
				'street' => $text( $home, 'street' ),
				'zip'    => $text( $home, 'zip' ),
				'beds'   => (int) $n( $home, 'beds' ),
				'baths'  => (float) $n( $home, 'baths' ),
				'sqft'   => (int) $n( $home, 'sqft' ),
				'built'  => (int) $n( $home, 'built' ),
				'listed' => (int) $n( $home, 'listed' ),
				'broker' => $text( $home, 'broker' ),
				'type'   => isset( $home['type'], self::TYPES[ $home['type'] ] ) ? $home['type'] : '',
			);
		}
		return $out;
	}

	/** The homes in the member's price range, newest first: how many there are, and the first of them. */
	public static function gallery( array $homes, array $home, $now ) {
		$fit = array_values(
			array_filter(
				$homes,
				static function ( $h ) use ( $home ) {
					return $h['price'] >= $home['min'] && ( ! $home['max'] || $h['price'] <= $home['max'] );
				}
			)
		);
		usort(
			$fit,
			static function ( $a, $b ) {
				return $b['listed'] - $a['listed'];
			}
		);
		$drawn = array();
		return array(
			'count' => count( $fit ),
			'list'  => array_map(
				static function ( $h ) use ( $now, $home, &$drawn ) {
					$kind = self::poster( $h, $home );
					if ( $kind ) {
						$drawn[ $kind ] = isset( $drawn[ $kind ] ) ? $drawn[ $kind ] + 1 : 0;
						$kind          .= '-' . ( $drawn[ $kind ] % self::POSTERS[ $kind ] + 1 );
					}
					$h['poster'] = $kind;
					$h['days'] = $h['listed'] ? max( 0, (int) floor( ( $now - $h['listed'] ) / DAY_IN_SECONDS ) ) : null;
					$h['url']  = 'https://www.zillow.com/homedetails/' . $h['id'] . '_zpid/';
					unset( $h['id'], $h['listed'], $h['type'] );
					return $h;
				},
				array_slice( $fit, 0, self::GALLERY )
			),
		);
	}

	/**
	 * The kind of poster for a home: its type, and for a house its age. Empty when the type isn't known,
	 * because a drawing of the wrong kind of home is worse than none.
	 */
	private static function poster( array $h, array $home ) {
		$type = ! empty( $h['type'] ) ? $h['type'] : ( 1 === count( $home['type'] ) ? $home['type'][0] : '' );
		if ( 'house' !== $type ) {
			return $type;
		}
		$built = $h['built'];
		if ( ! $built ) {
			return 'house-suburban';
		}
		return $built < 1946 ? 'house-classic' : ( $built < 1980 ? 'house-midcentury' : ( $built < 2010 ? 'house-suburban' : 'house-new' ) );
	}

	/** The percent of homes at or under a price, read off the steps. */
	public static function under( array $steps, $price ) {
		if ( $price < $steps[0] ) {
			return 0;
		}
		if ( $price >= $steps[20] ) {
			return 100;
		}
		$i = 1;
		while ( $steps[ $i ] <= $price ) {
			++$i;
		}
		return (int) round( ( $i - 1 + ( $price - $steps[ $i - 1 ] ) / ( $steps[ $i ] - $steps[ $i - 1 ] ) ) * 5 );
	}

	/**
	 * What a city's card shows.
	 *
	 * Where a state keeps sale prices private, or too few homes like this sold, asking prices stand in
	 * and say so. Speed is months of supply, as for a member's own home: under 3 is fast, over 6 slow.
	 * There is no heating or cooling label: one kind of home in one city sells too few to call it.
	 */
	public static function card( array $answer, array $home ) {
		$sold   = $answer['sold'];
		$sale   = $answer['sale'];
		$asking = ! $sold['steps'];
		$from   = $asking ? $sale : $sold;
		$enough = $sold['count'] >= self::MIN_SALES;
		$months = $enough ? round( $sale['count'] / ( $sold['count'] / 3 ), 1 ) : null;
		$card   = array(
			'asking'   => $asking,
			'sold'     => $sold['count'],
			'sale'     => $sale['count'],
			'saleDays' => $sale['days'],
			'perDay'   => $enough ? round( $sold['count'] / self::WINDOW, 3 ) : 0,
			'months'   => $months,
			'label'    => null === $months ? '' : ( $months < 3 ? 'fast' : ( $months <= 6 ? 'balanced' : 'slow' ) ),
			'counts'   => array_sum( $sold['counts'] ) >= Market::MIN_LEVEL ? $sold['counts'] : array(),
			'median'   => 0,
		);
		if ( ! $from['steps'] ) {
			return $card;
		}
		$ppsf = $from['ppsf'];
		return array_merge(
			$card,
			array(
				'low'    => $from['steps'][5],
				'median' => $from['steps'][10],
				'high'   => $from['steps'][15],
				'from'   => $from['priced'],
				'ppsf'   => $ppsf,
				'under'  => $home['max'] ? self::under( $from['steps'], $home['max'] ) : null,
				'buys'   => $home['max'] && $ppsf ? (int) ( round( $home['max'] / $ppsf / 50 ) * 50 ) : 0,
			)
		);
	}

	/* ---------- One member's ---------- */

	/** The home they want and the cities to compare, or null. */
	public static function saved( $user_id ) {
		$got = get_user_meta( $user_id, self::META, true );
		return is_array( $got ) && isset( $got['home'], $got['cities'] ) ? $got : null;
	}

	/** The cities the form starts with: the one with their home, then the others they follow. */
	private static function suggested( $user_id ) {
		$cities = Homes::cities( $user_id );
		$lead   = Dashboard::lead_city( $cities, Homes::homes( $user_id ) );
		return array_slice( array_values( array_unique( array_filter( array_merge( array( $lead ), array_keys( $cities ) ) ) ) ), 0, self::MAX_CITIES );
	}

	/**
	 * Everything the tab shows. A city with no answer yet, or an old one, is "due", and the page asks for it.
	 *
	 * @param bool $gallery Send the homes for sale too.
	 */
	public static function view( $user_id, $gallery = false ) {
		$got    = self::saved( $user_id );
		$home   = $got ? $got['home'] : null;
		$homes  = Homes::homes( $user_id );
		$mine   = $homes && 'home' === $homes[0]['tag'] ? $homes[0]['page_id'] : 0;
		$cities = array();
		foreach ( $got ? $got['cities'] : self::suggested( $user_id ) as $id ) {
			$city = City_Data::city( $id );
			if ( $city ) {
				$cities[] = array( 'id' => $city['id'], 'name' => $city['name'], 'city' => $city['city'], 'mine' => $city['id'] === $mine ) + ( $home ? self::result( $city, $home, $gallery ) : array() );
			}
		}
		// Their own city leads, and the rest are compared with it.
		usort(
			$cities,
			static function ( $a, $b ) {
				return $b['mine'] - $a['mine'];
			}
		);
		return array(
			'home'    => $home,
			'budget'  => $home ? self::budget( $home ) : '',
			'details' => $home ? self::details( $home ) : array(),
			'cities'  => $cities,
		);
	}

	/** The answer is new enough, and its homes for sale are still there: a cache may drop one without the other. */
	private static function fresh( $got, $homes ) {
		return is_array( $got ) && isset( $got['time'] ) && $got['time'] > time() - self::FRESH && is_array( $homes );
	}

	private static function result( array $city, array $home, $gallery ) {
		$key = self::key( $city['id'], $home );
		$got = get_transient( $key );
		if ( ! is_array( $got ) || ! isset( $got['answer'], $got['time'] ) ) {
			return array( 'due' => true );
		}
		$snap = City_Data::snapshot( $city['id'] );
		// The Overview needs neither the homes nor the check on them, so it doesn't load the list.
		$homes = $gallery ? get_transient( $key . '_homes' ) : array();
		$show  = $gallery ? array( 'homes' => self::gallery( is_array( $homes ) ? $homes : array(), $home, time() ) + array( 'posters' => plugins_url( 'assets/posters/', PLUGIN_FILE ) ) ) : array();
		return $show + array(
			'due'     => ! self::fresh( $got, $homes ),
			'date'    => wp_date( 'M j, Y', $got['time'] ),
			'private' => $snap && 'active' === $snap['mode'] ? City_Data::STATES[ $city['state'] ] : '',
		) + self::card( $got['answer'], $home );
	}

	/** The tab, with what its form offers. Lists, because a script puts number-like keys in its own order. */
	public static function tab( $user_id ) {
		$list = static function ( array $options ) {
			$out = array();
			foreach ( $options as $value => $text ) {
				$out[] = array( (string) $value, $text );
			}
			return $out;
		};
		return self::view( $user_id, true ) + array(
			'options' => array(
				'type'  => $list( self::TYPES ),
				'beds'  => $list( self::BEDS ),
				'baths' => $list( self::BATHS ),
				'built' => $list( self::BUILT ),
				'lot'   => $list( self::LOTS ),
				'must'  => $list( self::MUST ),
			),
			'max'     => self::MAX_CITIES,
			'ready'   => Lookup::connected(),
			'advice'  => Value::ADVICE,
		);
	}

	/** @return true|\WP_Error */
	public static function save( $user_id, array $in ) {
		$old = self::saved( $user_id );
		$had = $old ? $old['cities'] : array();
		$ids = array();
		foreach ( isset( $in['cities'] ) && is_array( $in['cities'] ) ? array_slice( $in['cities'], 0, 20 ) : array() as $id ) {
			$id = is_scalar( $id ) ? (int) $id : 0;
			if ( $id > 0 && ! in_array( $id, $ids, true ) && City_Data::city( $id, ! in_array( $id, $had, true ) ) ) {
				$ids[] = $id;
			}
		}
		if ( ! $ids ) {
			return new \WP_Error( 'revnm_next_city', 'Add at least one city to compare.', array( 'status' => 400 ) );
		}
		if ( count( $ids ) > self::MAX_CITIES ) {
			return new \WP_Error( 'revnm_next_city', sprintf( 'You can compare up to %d cities. Remove one to add another.', self::MAX_CITIES ), array( 'status' => 400 ) );
		}
		update_user_meta( $user_id, self::META, array( 'home' => self::clean( $in ), 'cities' => $ids ) );
		return true;
	}

	public static function clear( $user_id ) {
		delete_user_meta( $user_id, self::META );
	}

	/** One of their cities, searched if nobody has asked for this kind of home there lately. */
	public static function search( $user_id, $page_id ) {
		$got  = self::saved( $user_id );
		$city = $got && in_array( (int) $page_id, $got['cities'], true ) ? City_Data::city( $page_id ) : null;
		if ( ! $city ) {
			return new \WP_Error( 'revnm_next_city', 'That city is not in your comparison any more.', array( 'status' => 404 ) );
		}
		$key = self::key( $page_id, $got['home'] );
		if ( ! self::fresh( get_transient( $key ), get_transient( $key . '_homes' ) ) ) {
			if ( ! Lookup::connected() ) {
				return self::sorry();
			}
			$ok = self::charge( $user_id );
			if ( is_wp_error( $ok ) ) {
				return $ok;
			}
			$answer = Lookup::call(
				// The workflow's webhook sits beside the home lookup's.
				preg_replace( '#[^/]+/?$#', self::PATH, (string) get_option( Lookup::URL ) ),
				array(
					'want'     => 'match',
					'location' => $city['name'],
					'home'     => array_diff_key( $got['home'], array( 'min' => 1, 'max' => 1 ) ),
				),
				60
			);
			$homes  = is_wp_error( $answer ) ? array() : self::clean_homes( $answer );
			$answer = is_wp_error( $answer ) ? null : self::clean_answer( $answer );
			if ( ! $answer ) {
				return self::sorry();
			}
			set_transient( $key . '_homes', $homes, self::KEEP );
			set_transient( $key, array( 'answer' => $answer, 'time' => time() ), self::KEEP );
		}
		return self::view( $user_id, true );
	}

	private static function sorry() {
		return new \WP_Error( 'revnm_next', 'We couldn’t get the numbers for this city right now. Try again in a few minutes.', array( 'status' => 503 ) );
	}

	/** Count one city's search for this member and the site before anything goes out. */
	private static function charge( $user_id ) {
		$ok = \DOS_Accounts\Store::locked(
			$user_id,
			static function () use ( $user_id ) {
				$now   = time();
				$times = array_values(
					array_filter(
						array_map( 'intval', (array) get_user_meta( $user_id, self::LOG, true ) ),
						static function ( $t ) use ( $now ) {
							return $t > $now - DAY_IN_SECONDS;
						}
					)
				);
				if ( count( $times ) >= self::PER_DAY ) {
					return new \WP_Error( 'revnm_next_day', sprintf( 'You can look up %d new city comparisons a day. The rest of your cities will be here tomorrow.', self::PER_DAY ), array( 'status' => 429 ) );
				}
				$times[] = $now;
				update_user_meta( $user_id, self::LOG, $times );
				return true;
			}
		);
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		return \DOS_Accounts\Security::hit( 'revnm_next_home', self::SITE_DAY, DAY_IN_SECONDS ) ? true : self::sorry();
	}

	/** The home and the cities on one line, for the member list and the data export. */
	public static function line( $user_id ) {
		$got = self::saved( $user_id );
		if ( ! $got ) {
			return '';
		}
		$names = array();
		foreach ( $got['cities'] as $id ) {
			$city = City_Data::city( $id );
			if ( $city ) {
				$names[] = $city['name'];
			}
		}
		return implode( '; ', array_filter( array_merge( array( self::budget( $got['home'] ) ), self::details( $got['home'] ), array( $names ? 'Comparing ' . implode( ' / ', $names ) : '' ) ) ) );
	}
}
