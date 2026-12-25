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
	const MIN_RANGE = 5;

	const MIN_HEAT = 30;   // Sales in the two windows together before a direction means anything.
	const MOVED    = 0.05; // Closer to the state than this is steady.
	const FAST     = 0.15;
	const SURE     = 1.28; // The change must beat chance by this many standard errors, about 80% sure.
	const HEAT     = array(
		2  => 'Heating up fast',
		1  => 'Heating up',
		0  => 'Steady',
		-1 => 'Cooling',
		-2 => 'Cooling fast',
	);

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

	/** "3.2 homes sold a day" or "1 home sold every 8 days". The dashboard's rate() rounds the same way. */
	public static function rate( $per_day ) {
		if ( $per_day * 7 < 1 ) {
			return sprintf( '1 home sold every %d days', round( 1 / $per_day ) );
		}
		$n = round( $per_day >= 1 ? $per_day : $per_day * 7, 1 );
		return sprintf( '%s %s sold a %s', $n, 1.0 === $n ? 'home' : 'homes', $per_day >= 1 ? 'day' : 'week' );
	}

	public static function date( $ymd, $format = 'M j' ) {
		$t = strtotime( $ymd . ' 12:00:00 UTC' );
		return $t ? gmdate( $format, $t ) : '';
	}

	/**
	 * Sales a month over three 30-day windows, oldest first, and whether they are heating up or cooling.
	 *
	 * Null in active mode: homes listed two months ago that already sold are missing from a list of
	 * homes for sale, so older windows would always look smaller. Null too when the city's pull was
	 * cut off before 90 days.
	 *
	 * @param string     $today Y-m-d.
	 * @param array|null $state City_Data::state_pace(): how the rest of the state moved.
	 */
	public static function speed( $snapshot, array $rows, $city, $today, $state = null ) {
		if ( ! $snapshot || 'active' === $snapshot['mode'] || ! empty( $snapshot['capped'] ) ) {
			return null;
		}
		$counts = null;
		$label  = 'all homes in ' . $city;
		$end    = strtotime( $snapshot['date'] . ' 12:00:00 UTC' );
		$b      = array( array(), array(), array() );
		foreach ( $rows as $r ) {
			$ago = (int) round( ( $end - strtotime( $r[ self::DATE ] . ' 12:00:00 UTC' ) ) / DAY_IN_SECONDS );
			if ( $ago >= 0 && $ago <= 90 ) {
				$b[ $ago <= 30 ? 2 : ( $ago <= 60 ? 1 : 0 ) ][] = 1;
			}
		}
		if ( count( $b[0] ) + count( $b[1] ) + count( $b[2] ) >= self::MIN_LEVEL ) {
			$counts = array_map( 'count', $b );
		}
		// Without sale rows, the city's own three counts still give the whole-city trend.
		if ( ! $counts && ! $rows && 3 === count( $snapshot['buckets'] ) ) {
			$counts = array_column( $snapshot['buckets'], 'count' );
		}
		return self::pace( (array) $counts, $label, $snapshot, $today, $state );
	}

	/** Three windows, oldest first, with where they are heading. */
	private static function pace( array $counts, $label, $snapshot, $today, $state ) {
		if ( array_sum( $counts ) < self::MIN_LEVEL ) {
			return array(
				'label'   => $label,
				'counts'  => array(),
				'heat'    => null,
				'text'    => 'Not enough sales to call a trend.',
				'filling' => false,
			);
		}
		$filling = strtotime( $today . ' 12:00:00 UTC' ) - strtotime( $snapshot['date'] . ' 12:00:00 UTC' ) < 14 * DAY_IN_SECONDS;
		return array(
			'label'   => $label,
			'counts'  => $counts,
			'filling' => $filling,
		) + self::heat( $counts[1], $counts[2], $state );
	}

	/**
	 * Heating up or cooling, and how fast: the last 30 days against the 30 before, next to the same
	 * change in the rest of the state.
	 *
	 * The state is the yardstick because sales drop everywhere in winter, and the newest weeks always
	 * look low while sales are still being recorded. Against zero, three cities in four "cooled" in
	 * December 2026. A change that chance alone would often produce in a city this size is steady.
	 *
	 * @return array heat (level -2 to 2, its name and the percent it differs from the state) or null, and text.
	 */
	public static function heat( $before, $now, $state ) {
		if ( $before + $now < self::MIN_HEAT || $before < 1 || $now < 1 ) {
			return array(
				'heat' => null,
				'text' => 'Too few sales to say if it is heating up or cooling.',
			);
		}
		if ( ! $state ) {
			return array(
				'heat' => null,
				'text' => 'We can’t say if it is heating up or cooling yet, because too few cities in the state have numbers this recent to compare with.',
			);
		}
		$change = $now / $before;
		$gap    = $change / $state['ratio'] - 1;
		$chance = sqrt( 1 / $before + 1 / $now );
		$level  = 0;
		$swing  = abs( $gap ) < self::SURE * $chance;
		if ( abs( $gap ) >= self::MOVED && ! $swing ) {
			$level = ( $gap > 0 ? 1 : -1 ) * ( abs( $gap ) >= self::FAST ? 2 : 1 );
		}
		$text = sprintf( 'Sales %s the 30 days before. Across the rest of %s, they %s.', self::moved( $change, true ), $state['name'], self::moved( $state['ratio'], false ) );
		if ( ! $level && abs( $gap ) >= self::MOVED ) {
			$text .= ' That difference is within the normal ups and downs for this many sales.';
		}
		return array(
			'heat' => array(
				'level' => $level,
				'name'  => self::HEAT[ $level ],
				'gap'   => (int) round( $gap * 100 ),
			),
			'text' => $text,
		);
	}

	private static function moved( $ratio, $from ) {
		$n = (int) round( ( $ratio - 1 ) * 100 );
		if ( ! $n ) {
			return $from ? 'are level with' : 'held level';
		}
		return $from ? sprintf( 'are %s %d%% from', $n > 0 ? 'up' : 'down', abs( $n ) ) : sprintf( '%s %d%%', $n > 0 ? 'rose' : 'fell', abs( $n ) );
	}

	/**
	 * The city's speed by price range, all prices first. A range with fewer than five sales keeps only
	 * its count: a pace from two or three homes says nothing. Days are for homes for sale only.
	 *
	 * @return array|null days covered and the groups. Null without ranges, or when the feed cut the city off.
	 */
	public static function ranges( $snapshot, $city, $today, $state = null ) {
		if ( empty( $snapshot['prices'] ) || ! empty( $snapshot['partial'] ) ) {
			return null;
		}
		$p      = $snapshot['prices'];
		$active = 'active' === $snapshot['mode'];
		$out    = array();
		foreach ( array_merge( array( $p['all'] ), $p['ranges'] ) as $i => $g ) {
			// The open range at the top is there for homes above the set. With none, it is noise.
			if ( $i && ! $g['hi'] && ! $g['count'] ) {
				continue;
			}
			$name  = ! $i ? 'All prices' : self::money( $g['lo'] ) . ( $g['hi'] ? ' to ' . self::money( $g['hi'] ) : ' and up' );
			$few   = $g['count'] < self::MIN_RANGE;
			$out[] = array(
				'name'   => $name,
				'count'  => $g['count'],
				'few'    => $few,
				'perDay' => $few || $active ? 0 : round( $g['count'] / $p['days'], 3 ),
				'days'   => $few || ! $active ? 0 : $g['days'],
				'ppsf'   => $few ? 0 : $g['ppsf'],
				'speed'  => $few || $active || 3 !== count( $g['buckets'] ) ? null : self::pace(
					array_column( $g['buckets'], 0 ),
					$i ? $name : 'all homes in ' . $city,
					$snapshot,
					$today,
					$state
				),
			);
		}
		return array(
			'days'   => $p['days'],
			'groups' => $out,
		);
	}

	/**
	 * For the sales near one home, where there is no state to compare with: more sales or faster
	 * closings, by 15% or more, mean demand is rising; the reverse, cooling.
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
		if ( ! empty( $snapshot['partial'] ) && in_array( $field, array( 'count', 'days' ), true ) ) {
			return null;
		}
		$now = isset( $snapshot['summary']['All'][ $field ] ) ? $snapshot['summary']['All'][ $field ] : 0;
		$was = isset( $snapshot['prev']['All'][ $field ] ) ? $snapshot['prev']['All'][ $field ] : 0;
		return $now > 0 && $was > 0 ? (int) round( ( $now - $was ) / $was * 100 ) : null;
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
