<?php
/**
 * The numbers: value range, market speed, the "If you listed today" report and equity. Pure
 * functions over stored city data; nothing here reads the database or calls an API.
 *
 * A sale row is a list: ZIP, type (s house, c condo or townhome, o other), sq ft, beds, date sold
 * (Y-m-d), days from listing to closing, price, last list price. Unknown numbers are 0.
 *
 * Non-disclosure states run in "active" mode: their numbers are homes for sale, so the wording is
 * asking prices and listings, never sales.
 *
 * @package DOS_REVNM_Members
 */

namespace REVNM_Members;

defined( 'ABSPATH' ) || exit;

final class Market {

	const ZIP   = 0;
	const TYPE  = 1;
	const SQFT  = 2;
	const BEDS  = 3;
	const DATE  = 4;
	const DAYS  = 5;
	const PRICE = 6;
	const LIST  = 7;

	const MIN_RANGE = 5;
	const MIN_LEVEL = 8;
	const SPREAD    = 0.10;

	public static function median( array $n ) {
		$n = array_values( $n );
		if ( ! $n ) {
			return null;
		}
		sort( $n );
		$m = intdiv( count( $n ), 2 );
		return count( $n ) % 2 ? $n[ $m ] : ( $n[ $m - 1 ] + $n[ $m ] ) / 2;
	}

	/** Linear-interpolated quantile, $q from 0 to 1. */
	private static function quantile( array $n, $q ) {
		sort( $n );
		$at = ( count( $n ) - 1 ) * $q;
		$lo = (int) floor( $at );
		$hi = (int) ceil( $at );
		return $n[ $lo ] + ( $n[ $hi ] - $n[ $lo ] ) * ( $at - $lo );
	}

	public static function money( $n ) {
		return ( $n < 0 ? '-$' : '$' ) . number_format( abs( round( $n ) ) );
	}

	public static function date( $ymd, $format = 'M j' ) {
		$t = strtotime( $ymd . ' 12:00:00 UTC' );
		return $t ? gmdate( $format, $t ) : '';
	}

	private static function k( $n ) {
		return (int) ( round( $n / 1000 ) * 1000 );
	}

	private static function segment( $type ) {
		return 'condo' === $type ? 'condoTownhome' : 'singleFamily';
	}

	private static function kind( $type ) {
		return 'condo' === $type ? 'condos and townhomes' : 'houses';
	}

	/**
	 * Square feet times the median price per square foot, plus and minus 10%.
	 *
	 * Uses this ZIP and home type when 5 or more sold in 90 days, then the city for that type, then
	 * every home in the city; "basis" says which.
	 *
	 * @param array $home     type (house|condo), sqft, zip.
	 * @param array $snapshot See City_Data::clean_snapshot().
	 * @param array $rows     90-day sale rows, or empty.
	 * @return array|null
	 */
	public static function value_range( array $home, $snapshot, array $rows, $city ) {
		$sqft = isset( $home['sqft'] ) ? (int) $home['sqft'] : 0;
		if ( $sqft < 1 || ! $snapshot ) {
			return null;
		}
		$active = 'active' === $snapshot['mode'];
		$what   = $active ? 'listings' : 'sales';
		$code   = 'condo' === $home['type'] ? 'c' : 's';
		$ppsf   = 0;
		$basis  = '';
		if ( ! empty( $home['zip'] ) && ! $active ) {
			$near = array();
			foreach ( $rows as $r ) {
				if ( $r[ self::ZIP ] === $home['zip'] && $r[ self::TYPE ] === $code && $r[ self::SQFT ] > 0 && $r[ self::PRICE ] > 0 ) {
					$near[] = $r[ self::PRICE ] / $r[ self::SQFT ];
				}
			}
			if ( count( $near ) >= self::MIN_RANGE ) {
				$ppsf  = self::median( $near );
				$basis = sprintf( 'the last 90 days of sales of %s in %s (%d)', self::kind( $home['type'] ), $home['zip'], count( $near ) );
			}
		}
		if ( ! $ppsf ) {
			$seg = isset( $snapshot['summary'][ self::segment( $home['type'] ) ] ) ? $snapshot['summary'][ self::segment( $home['type'] ) ] : null;
			if ( $seg && $seg['count'] >= self::MIN_RANGE && $seg['ppsf'] > 0 ) {
				$ppsf  = $seg['ppsf'];
				$basis = sprintf( 'recent %s of %s in %s (%d)', $what, self::kind( $home['type'] ), $city, $seg['count'] );
			}
		}
		if ( ! $ppsf ) {
			$all = isset( $snapshot['summary']['All'] ) ? $snapshot['summary']['All'] : null;
			if ( ! $all || $all['count'] < 1 || $all['ppsf'] <= 0 ) {
				return null;
			}
			$ppsf  = $all['ppsf'];
			$basis = sprintf( 'recent %s of all home types in %s, because there were too few of yours', $what, $city );
		}
		$mid = $sqft * $ppsf;
		return array(
			'low'   => self::k( $mid * ( 1 - self::SPREAD ) ),
			'high'  => self::k( $mid * ( 1 + self::SPREAD ) ),
			'mid'   => self::k( $mid ),
			'ppsf'  => (int) round( $ppsf ),
			'basis' => $basis,
			'date'  => $snapshot['date'],
			'note'  => $active
				? sprintf( 'A starting point from recent %s asking prices, not an appraisal.', $city )
				: sprintf( 'A starting point from recent %s sales, not an appraisal.', $city ),
		);
	}

	/**
	 * The groups of similar homes to try, closest match first: label => rows.
	 */
	public static function levels( $home, array $rows, $city ) {
		$out = array();
		if ( $home && ! empty( $home['type'] ) ) {
			$code = 'condo' === $home['type'] ? 'c' : 's';
			$same = array_filter(
				$rows,
				static function ( $r ) use ( $code ) {
					return $r[ self::TYPE ] === $code;
				}
			);
			if ( ! empty( $home['sqft'] ) ) {
				$size = array_filter(
					$same,
					static function ( $r ) use ( $home ) {
						return $r[ self::SQFT ] >= $home['sqft'] * 0.7 && $r[ self::SQFT ] <= $home['sqft'] * 1.3
							&& ( empty( $home['beds'] ) || ! $r[ self::BEDS ] || abs( $r[ self::BEDS ] - $home['beds'] ) <= 1 );
					}
				);
				if ( ! empty( $home['zip'] ) ) {
					$out[ 'homes like yours in ' . $home['zip'] ] = array_filter(
						$size,
						static function ( $r ) use ( $home ) {
							return $r[ self::ZIP ] === $home['zip'];
						}
					);
				}
				$out[ 'homes like yours in ' . $city ] = $size;
			}
			$out[ self::kind( $home['type'] ) . ' in ' . $city ] = $same;
		}
		$out[ 'all homes in ' . $city ] = $rows;
		return $out;
	}

	/**
	 * Sales a month and days to close over three 30-day windows, oldest first.
	 *
	 * Null in active mode: homes listed two months ago that already sold are missing from a list of
	 * homes for sale, so older windows would always look smaller. Null too when the city's pull was
	 * cut off before 90 days.
	 *
	 * @param array|null $home  Member's home, or null for the whole city.
	 * @param string     $today Y-m-d.
	 */
	public static function speed( $home, $snapshot, array $rows, $city, $today ) {
		if ( ! $snapshot || 'active' === $snapshot['mode'] || ! empty( $snapshot['capped'] ) ) {
			return null;
		}
		$counts = null;
		$days   = array( null, null, null );
		$label  = 'all homes in ' . $city;
		$end    = strtotime( $snapshot['date'] . ' 12:00:00 UTC' );
		foreach ( self::levels( $home, $rows, $city ) as $name => $set ) {
			$b = array( array(), array(), array() );
			$n = 0;
			foreach ( $set as $r ) {
				$ago = (int) round( ( $end - strtotime( $r[ self::DATE ] . ' 12:00:00 UTC' ) ) / DAY_IN_SECONDS );
				if ( $ago < 0 || $ago > 90 ) {
					continue;
				}
				++$n;
				$b[ $ago <= 30 ? 2 : ( $ago <= 60 ? 1 : 0 ) ][] = $r[ self::DAYS ];
			}
			if ( $n >= self::MIN_LEVEL ) {
				$label  = $name;
				$counts = array_map( 'count', $b );
				foreach ( $b as $i => $list ) {
					$list = array_filter( $list );
					$days[ $i ] = count( $list ) >= 5 ? (int) round( self::median( $list ) ) : null;
				}
				break;
			}
		}
		// Without sale rows, the city's own three counts still give the whole-city trend.
		if ( ! $counts && ! $rows && 3 === count( $snapshot['buckets'] ) ) {
			$counts = array_column( $snapshot['buckets'], 'count' );
			$days   = array_column( $snapshot['buckets'], 'days' );
		}
		if ( ! $counts || array_sum( $counts ) < self::MIN_LEVEL ) {
			return array(
				'label'  => $label,
				'counts' => array(),
				'days'   => array(),
				'word'   => '',
				'text'   => 'Not enough sales of similar homes to call a trend.',
				'filling' => false,
			);
		}
		$filling = strtotime( $today . ' 12:00:00 UTC' ) - $end < 14 * DAY_IN_SECONDS;
		$word    = self::trend( $counts, $days, $filling );
		return array(
			'label'   => $label,
			'counts'  => $counts,
			'days'    => $days,
			'word'    => $word,
			'text'    => array(
				'rising'  => 'Demand rising',
				'cooling' => 'Demand cooling',
				'mixed'   => 'Mixed',
				'steady'  => 'Steady',
			)[ $word ],
			'filling' => $filling,
		);
	}

	/**
	 * More sales or faster closings, by 15% or more, mean demand is rising; the reverse, cooling.
	 *
	 * Recent sales take weeks to be recorded, so while the newest window is still filling in, a drop
	 * in its count is no evidence. A rise is, because it can only grow.
	 */
	public static function trend( array $counts, array $days, $filling ) {
		$sales = self::direction( $counts[0], $counts[2] );
		if ( $filling && -1 === $sales ) {
			$sales = 0;
		}
		$speed = null === $days[0] || null === $days[2] ? 0 : -self::direction( $days[0], $days[2] );
		if ( $sales * $speed < 0 ) {
			return 'mixed';
		}
		$sum = $sales + $speed;
		return $sum > 0 ? 'rising' : ( $sum < 0 ? 'cooling' : 'steady' );
	}

	private static function direction( $from, $to ) {
		if ( $from <= 0 ) {
			return $to > 0 ? 1 : 0;
		}
		$change = ( $to - $from ) / $from;
		return $change >= 0.15 ? 1 : ( $change <= -0.15 ? -1 : 0 );
	}

	/**
	 * How long a home like this took to sell, and how close to asking it sold.
	 *
	 * @return array|null Null in active mode or when no level has 5 usable sales.
	 */
	public static function if_listed( array $home, $snapshot, array $rows, $city ) {
		if ( ! $snapshot || 'active' === $snapshot['mode'] ) {
			return null;
		}
		$out = array();
		foreach ( self::levels( $home, $rows, $city ) as $label => $set ) {
			$days  = array();
			$ratio = array();
			foreach ( $set as $r ) {
				if ( $r[ self::DAYS ] > 0 ) {
					$days[] = $r[ self::DAYS ];
				}
				if ( $r[ self::LIST ] > 0 && $r[ self::PRICE ] > 0 ) {
					$ratio[] = $r[ self::PRICE ] / $r[ self::LIST ];
				}
			}
			if ( ! isset( $out['days'] ) && count( $days ) >= self::MIN_RANGE ) {
				$out['days'] = array(
					'median' => (int) round( self::median( $days ) ),
					'from'   => (int) round( self::quantile( $days, 0.25 ) ),
					'to'     => (int) round( self::quantile( $days, 0.75 ) ),
					'label'  => $label,
					'count'  => count( $days ),
				);
			}
			if ( ! isset( $out['ratio'] ) && count( $ratio ) >= self::MIN_RANGE ) {
				$out['ratio'] = array(
					'percent' => (int) round( self::median( $ratio ) * 100 ),
					'label'   => $label,
				);
			}
		}
		return $out ? $out : null;
	}

	/** Up to 5 recent sales of the same type and similar size in the ZIP. Never an address. */
	public static function similar_sales( array $home, array $rows, $city ) {
		if ( empty( $home['zip'] ) || empty( $home['sqft'] ) ) {
			return array();
		}
		$levels = self::levels( $home, $rows, $city );
		$near   = array_values(
			array_filter(
				$levels[ 'homes like yours in ' . $home['zip'] ],
				static function ( $r ) {
					return $r[ self::PRICE ] > 0;
				}
			)
		);
		usort(
			$near,
			static function ( $a, $b ) {
				return strcmp( $b[ self::DATE ], $a[ self::DATE ] );
			}
		);
		return array_map(
			static function ( $r ) {
				return array(
					'beds'  => $r[ self::BEDS ],
					'sqft'  => $r[ self::SQFT ],
					'price' => $r[ self::PRICE ],
					'ppsf'  => (int) round( $r[ self::PRICE ] / $r[ self::SQFT ] ),
					'date'  => $r[ self::DATE ],
				);
			},
			array_slice( $near, 0, 5 )
		);
	}

	/** Gain since purchase, equity after the loan, and gross rent yield, from what the member entered. */
	public static function equity( array $home, $range ) {
		if ( ! $range ) {
			return null;
		}
		$out = array();
		if ( ! empty( $home['bought_price'] ) ) {
			$out['gain']        = $range['mid'] - $home['bought_price'];
			$out['gainPercent'] = (int) round( $out['gain'] / $home['bought_price'] * 100 );
		}
		if ( ! empty( $home['loan'] ) ) {
			$out['equity'] = $range['mid'] - $home['loan'];
		}
		if ( ! empty( $home['rent'] ) && $range['mid'] > 0 ) {
			$out['yield'] = round( $home['rent'] * 12 / $range['mid'] * 100, 1 );
		}
		return $out ? $out : null;
	}

	/** Percent change of one figure since the city's previous refresh, or null. */
	public static function change( $snapshot, $field ) {
		$now = isset( $snapshot['summary']['All'][ $field ] ) ? $snapshot['summary']['All'][ $field ] : 0;
		$was = isset( $snapshot['prev']['All'][ $field ] ) ? $snapshot['prev']['All'][ $field ] : 0;
		return $now > 0 && $was > 0 ? (int) round( ( $now - $was ) / $was * 100 ) : null;
	}

	/** "1 home every 3 days" or "2.4 homes a day". */
	public static function pace( $per_day ) {
		if ( $per_day <= 0 ) {
			return '';
		}
		if ( $per_day > 1 ) {
			return rtrim( rtrim( number_format( $per_day, 1 ), '0' ), '.' ) . ' homes a day';
		}
		$n = (int) round( 1 / $per_day );
		return 1 === $n ? '1 home a day' : sprintf( '1 home every %d days', $n );
	}

	/** One plain sentence about a city. */
	public static function sentence( $snapshot, $city ) {
		if ( ! $snapshot || empty( $snapshot['summary']['All']['median'] ) ) {
			return sprintf( "There is no market data for %s right now. It will show here when it's back.", $city );
		}
		$price  = 'active' === $snapshot['mode'] ? 'median asking price' : 'median sale price';
		$median = self::money( $snapshot['summary']['All']['median'] );
		$change = self::change( $snapshot, 'median' );
		$owner  = $city . ( 's' === substr( $city, -1 ) ? "'" : "'s" );
		if ( null === $change ) {
			return sprintf( '%s %s was %s as of %s.', $owner, $price, $median, self::date( $snapshot['date'] ) );
		}
		if ( 0 === $change ) {
			return sprintf( '%s %s is about the same as on %s, at %s.', $owner, $price, self::date( $snapshot['prev']['date'] ), $median );
		}
		return sprintf( '%s %s is %s %d%% since %s, at %s.', $owner, $price, $change > 0 ? 'up' : 'down', abs( $change ), self::date( $snapshot['prev']['date'] ), $median );
	}
}
