<?php
/**
 * A city's numbers: market speed, changes and the sentence about them. Pure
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

	const MIN_LEVEL = 8;

	public static function median( array $n ) {
		$n = array_values( $n );
		if ( ! $n ) {
			return null;
		}
		sort( $n );
		$m = intdiv( count( $n ), 2 );
		return count( $n ) % 2 ? $n[ $m ] : ( $n[ $m - 1 ] + $n[ $m ] ) / 2;
	}

	public static function money( $n ) {
		return ( $n < 0 ? '-$' : '$' ) . number_format( abs( round( $n ) ) );
	}

	public static function date( $ymd, $format = 'M j' ) {
		$t = strtotime( $ymd . ' 12:00:00 UTC' );
		return $t ? gmdate( $format, $t ) : '';
	}

	/**
	 * Sales a month and days to close over three 30-day windows, oldest first.
	 *
	 * Null in active mode: homes listed two months ago that already sold are missing from a list of
	 * homes for sale, so older windows would always look smaller. Null too when the city's pull was
	 * cut off before 90 days.
	 *
	 * @param string $today Y-m-d.
	 */
	public static function speed( $snapshot, array $rows, $city, $today ) {
		if ( ! $snapshot || 'active' === $snapshot['mode'] || ! empty( $snapshot['capped'] ) ) {
			return null;
		}
		$counts = null;
		$days   = array( null, null, null );
		$label  = 'all homes in ' . $city;
		$end    = strtotime( $snapshot['date'] . ' 12:00:00 UTC' );
		$b      = array( array(), array(), array() );
		foreach ( $rows as $r ) {
			$ago = (int) round( ( $end - strtotime( $r[ self::DATE ] . ' 12:00:00 UTC' ) ) / DAY_IN_SECONDS );
			if ( $ago >= 0 && $ago <= 90 ) {
				$b[ $ago <= 30 ? 2 : ( $ago <= 60 ? 1 : 0 ) ][] = $r[ self::DAYS ];
			}
		}
		if ( count( $b[0] ) + count( $b[1] ) + count( $b[2] ) >= self::MIN_LEVEL ) {
			$counts = array_map( 'count', $b );
			foreach ( $b as $i => $list ) {
				$list       = array_filter( $list );
				$days[ $i ] = count( $list ) >= 5 ? (int) round( self::median( $list ) ) : null;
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
				'text'   => 'Not enough sales to call a trend.',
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
