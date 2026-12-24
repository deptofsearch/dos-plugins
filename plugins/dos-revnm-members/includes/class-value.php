<?php
/**
 * A home's value range and the market around it, worked out from recent sales near it.
 *
 * The analysis comes from the same n8n service as the For Sale By Owner sites: 12 months of sales
 * in the ZIP, the ones most like the home, each price adjusted for size, bathrooms, age, lot and
 * the market's direction since. It is asked for through the home lookup (class-lookup.php), stored
 * with the home, and used for 30 days.
 *
 * Two rules are applied here, not on the page. The addresses of sold homes are dropped before
 * anything is stored. And the range is this plugin's own: the service's range is the middle half
 * of the adjusted prices, which about half of homes sell outside of.
 *
 * @package DOS_REVNM_Members
 */

namespace REVNM_Members;

defined( 'ABSPATH' ) || exit;

final class Value {

	const FRESH    = 30 * DAY_IN_SECONDS;
	/** Too old to show. */
	const EXPIRED  = 75 * DAY_IN_SECONDS;
	const SITE_DAY = 60;
	const PER_CRON = 10;
	const COMPS    = 15;
	/** From this share of the middle up, a range is wide enough to need explaining. It is never under 0.2. */
	const WIDE     = 0.25;
	/** Shown with every value, on the page and in the email. No agent or brokerage is ever named here. */
	const ADVICE   = 'Before you buy or sell any property, get a comparative market analysis (CMA) from an experienced real estate professional. It gives you an up-to-date market value.';

	public static function hooks() {
		add_action( Monthly::HOOK, array( __CLASS__, 'refresh_due' ), 5 );
	}

	/* ---------- Rules (no WordPress needed) ---------- */

	/** The value at quantile $q of [price, weight] pairs, between the midpoints of their weights. */
	public static function quantile( array $pairs, $q ) {
		usort(
			$pairs,
			static function ( $a, $b ) {
				return $a[0] <=> $b[0];
			}
		);
		$total = array_sum( array_column( $pairs, 1 ) );
		$sum   = 0;
		$last  = null;
		foreach ( $pairs as $p ) {
			$at = ( $sum + $p[1] / 2 ) / $total;
			if ( $at >= $q ) {
				return null === $last ? $p[0] : $last[0] + ( $p[0] - $last[0] ) * ( $q - $last[1] ) / ( $at - $last[1] );
			}
			$last = array( $p[0], $at );
			$sum += $p[1];
		}
		return $last[0];
	}

	/** To the nearest $5,000, or $10,000 from a million up, so it doesn't look more exact than it is. */
	public static function round_price( $n ) {
		$step = $n >= 1000000 ? 10000 : 5000;
		return (int) ( round( $n / $step ) * $step );
	}

	/**
	 * From the 15th to the 85th percentile of the adjusted prices, at least 10% and at most 20%
	 * either side of the middle. In a December 2026 test on 48 sold homes, 79% sold inside a range
	 * made this way.
	 *
	 * @param float $mid   The service's middle.
	 * @param array $pairs [adjusted price, weight] of each sale.
	 * @return array low, high.
	 */
	public static function range( $mid, array $pairs ) {
		$pairs = array_filter(
			$pairs,
			static function ( $p ) {
				return $p[0] > 0 && $p[1] > 0;
			}
		);
		$low  = $pairs ? self::quantile( $pairs, 0.15 ) : $mid;
		$high = $pairs ? self::quantile( $pairs, 0.85 ) : $mid;
		return array(
			'low'  => self::round_price( max( $mid * 0.8, min( $mid * 0.9, $low ) ) ),
			'high' => self::round_price( min( $mid * 1.2, max( $mid * 1.1, $high ) ) ),
		);
	}

	public static function wide( $estimate ) {
		return $estimate && $estimate['high'] - $estimate['low'] >= $estimate['mid'] * self::WIDE;
	}

	private static function num( $a, $key ) {
		return is_array( $a ) && isset( $a[ $key ] ) && is_numeric( $a[ $key ] ) && is_finite( (float) $a[ $key ] ) ? $a[ $key ] + 0 : null;
	}

	/** Only these number fields of an array, unknown ones null. */
	private static function nums( $a, array $keys ) {
		$out = array();
		foreach ( $keys as $key ) {
			$out[ $key ] = self::num( $a, $key );
		}
		return $out;
	}

	private static function word( $a, $key, array $allowed ) {
		return is_array( $a ) && isset( $a[ $key ] ) && in_array( $a[ $key ], $allowed, true ) ? $a[ $key ] : '';
	}

	private static function text( $a, $key ) {
		return is_array( $a ) && isset( $a[ $key ] ) && is_string( $a[ $key ] ) ? mb_substr( trim( wp_strip_all_tags( $a[ $key ] ) ), 0, 160 ) : '';
	}

	private static function day( $a, $key ) {
		return is_array( $a ) && isset( $a[ $key ] ) && is_string( $a[ $key ] ) && preg_match( '/^\d{4}-\d{2}-\d{2}/', $a[ $key ] ) ? substr( $a[ $key ], 0, 10 ) : '';
	}

	private static function rows( $a, $key, $max ) {
		return is_array( $a ) && isset( $a[ $key ] ) && is_array( $a[ $key ] ) ? array_slice( array_values( array_filter( $a[ $key ], 'is_array' ) ), 0, $max ) : array();
	}

	/**
	 * What is kept of an answer. Every field is named here, so an address, a listing ID or an
	 * estimate from the property feed can't come along.
	 *
	 * @param array $got The lookup's answer: the home's facts, and the analysis in "cma".
	 */
	public static function clean( array $got ) {
		$cma   = isset( $got['cma'] ) && is_array( $got['cma'] ) ? $got['cma'] : array();
		$facts = self::nums( $got, array( 'beds', 'baths', 'sqft', 'built', 'lot' ) );
		$comps = array();
		$pairs = array();
		foreach ( self::rows( $cma, 'comps', self::COMPS ) as $c ) {
			$row = self::nums( $c, array( 'dist', 'price', 'beds', 'baths', 'sqft', 'yearBuilt', 'adjusted' ) ) + array( 'sold' => self::day( $c, 'soldDate' ) );
			if ( ! $row['price'] || ! $row['adjusted'] || '' === $row['sold'] ) {
				continue;
			}
			$comps[] = $row;
			$pairs[] = array( $row['adjusted'], (float) self::num( $c, 'weight' ) );
		}
		$est      = isset( $cma['estimate'] ) ? $cma['estimate'] : null;
		$mid      = self::num( $est, 'mid' );
		$estimate = null;
		if ( $mid > 0 && count( $comps ) >= 3 ) {
			$reasons = array();
			foreach ( isset( $est['reasons'] ) && is_array( $est['reasons'] ) ? $est['reasons'] : array() as $i => $why ) {
				// One reason quotes the width of the service's own range, which isn't the one shown.
				$reasons[] = preg_replace( '/\s*\([^)]*\)$/', '', self::text( $est['reasons'], $i ) );
			}
			$estimate = self::range( $mid, $pairs ) + array(
				'mid'        => self::round_price( $mid ),
				'confidence' => self::word( $est, 'confidence', array( 'High', 'Medium', 'Low' ) ),
				'reasons'    => array_values( array_filter( $reasons ) ),
				'count'      => count( $comps ),
			);
		}
		$speed = isset( $cma['speed'] ) && is_array( $cma['speed'] ) ? $cma['speed'] : null;
		if ( $speed ) {
			$trend = isset( $speed['trend'] ) ? $speed['trend'] : null;
			$rival = isset( $speed['competition'] ) ? $speed['competition'] : null;
			$whole = isset( $speed['zip'] ) ? $speed['zip'] : null;
			$out   = self::nums( $speed, array( 'windowDays', 'soldInWindow', 'newListingsInWindow', 'soldPerDay', 'newListingsPerDay', 'monthsOfSupply', 'competingNow', 'competingMedianDaysListed', 'medianListToClose', 'listToCloseLow', 'listToCloseHigh' ) );
			$out  += array(
				'label'    => self::word( $speed, 'label', array( 'fast', 'balanced', 'slow' ) ),
				'supply'   => self::word( $speed, 'inventoryTrend', array( 'growing', 'shrinking', 'steady' ) ),
				'basis'    => self::text( $speed, 'basisLabel' ),
				'broad'    => isset( $speed['specific'] ) && ! $speed['specific'],
				'zip'      => is_array( $whole ) ? self::nums( $whole, array( 'soldPerDay', 'newListingsPerDay', 'monthsOfSupply' ) ) : null,
				'trend'    => null,
				'rivals'   => null,
			);
			if ( is_array( $trend ) && ! empty( $trend['enough'] ) && 3 === count( self::rows( $trend, 'buckets', 4 ) ) ) {
				$buckets      = self::rows( $trend, 'buckets', 3 );
				$counts       = array_map( static function ( $b ) {
					return (int) self::num( $b, 'sales' );
				}, $buckets );
				$days         = array_map( static function ( $b ) {
					return self::num( $b, 'medianListToClose' );
				}, $buckets );
				$filling      = ! empty( $trend['newestPartial'] );
				$out['trend'] = array(
					// Our own word for it, by the same rule as the city cards.
					'word'    => Market::trend( $counts, $days, $filling ),
					'counts'  => $counts,
					'days'    => $days,
					'filling' => $filling,
					'label'   => self::text( $trend, 'basisLabel' ),
				);
			}
			if ( is_array( $rival ) ) {
				$out['rivals'] = self::nums( $rival, array( 'count', 'zipCount', 'newThisWeek', 'priceLow', 'priceHigh', 'priceMedian', 'priceQ1', 'priceQ3', 'medianPpsf', 'medianDaysListed', 'listed60Plus' ) ) + array(
					'enough' => ! empty( $rival['enough'] ),
					'basis'  => self::text( $rival, 'basisLabel' ),
					'date'   => self::day( $rival, 'dataAt' ),
					'list'   => array_map( static function ( $r ) {
						return self::nums( $r, array( 'beds', 'baths', 'sqft', 'price', 'ppsf', 'daysListed' ) );
					}, self::rows( $rival, 'list', 10 ) ),
				);
			}
			$speed = $out;
		}
		return array(
			'facts'    => $facts,
			'zip'      => isset( $got['zip'] ) && is_scalar( $got['zip'] ) ? substr( preg_replace( '/\D/', '', (string) $got['zip'] ), 0, 5 ) : '',
			'kind'     => self::word( $cma, 'group', array( 'house', 'attached', 'multi', 'manufactured' ) ),
			'estimate' => $estimate,
			'comps'    => $estimate ? $comps : array(),
			'speed'    => $speed,
		);
	}

	/** Where the middle of the range sits among the asking prices nearby: below, middle, above or ''. */
	public static function placing( $analysis ) {
		$mid = self::num( $analysis['estimate'], 'mid' );
		$r   = isset( $analysis['speed']['rivals'] ) ? $analysis['speed']['rivals'] : null;
		$q1  = self::num( $r, 'priceQ1' );
		$q3  = self::num( $r, 'priceQ3' );
		if ( ! $mid || ! $q1 || ! $q3 || empty( $r['enough'] ) ) {
			return '';
		}
		return $mid < $q1 ? 'below' : ( $mid > $q3 ? 'above' : 'middle' );
	}

	/* ---------- For the page ---------- */

	/** The stored analysis, or null when there is none or it is too old to show. */
	public static function stored( array $home ) {
		return ! empty( $home['analysis'] ) && $home['analyzed'] > time() - self::EXPIRED ? $home['analysis'] : null;
	}

	/** Whether the page should ask for a new one. */
	public static function due( array $home ) {
		return '' !== $home['zpid'] && Lookup::connected() && $home['analyzed'] < time() - self::FRESH;
	}

	/** The range on its own, for the Overview tab and the email. */
	public static function brief( array $home ) {
		$a = self::stored( $home );
		if ( ! $a || ! $a['estimate'] ) {
			return null;
		}
		return array(
			'low'  => $a['estimate']['low'],
			'high' => $a['estimate']['high'],
			'note' => sprintf( '%s confidence. From %d recent sales near the home, as of %s. Not an appraisal. %s', $a['estimate']['confidence'] ? $a['estimate']['confidence'] : 'Some', $a['estimate']['count'], wp_date( 'M j, Y', $home['analyzed'] ), self::ADVICE ),
		);
	}

	/** Everything the home's card shows. */
	public static function card( array $home, $city ) {
		$a = self::stored( $home );
		if ( ! $a ) {
			return null;
		}
		foreach ( $a['comps'] as $i => $c ) {
			$a['comps'][ $i ]['sold'] = Market::date( $c['sold'], 'M Y' );
		}
		$a['date']   = wp_date( 'F j, Y', $home['analyzed'] );
		$a['wide']   = self::wide( $a['estimate'] );
		$a['advice'] = self::ADVICE;
		// Where sale prices aren't public there is nothing to estimate from, and the card says why.
		$s            = City_Data::snapshot( $home['page_id'] );
		$a['private'] = ! $a['estimate'] && $s && 'active' === $s['mode'] && $city ? City_Data::STATES[ $city['state'] ] : '';
		return $a;
	}

	/* ---------- Getting one ---------- */

	/**
	 * Work out a home's value now, unless a member tracking the same property already has a fresh one.
	 *
	 * @return true|\WP_Error
	 */
	public static function refresh( array $home ) {
		if ( ! self::due( $home ) ) {
			return true;
		}
		$fresh = Homes::analysis_of( $home['zpid'] );
		if ( $fresh && $fresh['analyzed'] >= time() - self::FRESH ) {
			Homes::analyzed( $home['zpid'], $fresh['analysis'], $fresh['analyzed'] );
			return true;
		}
		// Two tabs, or two members with the same home, would otherwise pay twice.
		$lock = 'revnm_valuing_' . $home['zpid'];
		if ( get_transient( $lock ) ) {
			return new \WP_Error( 'revnm_busy', 'We’re still working on this one. Try again in a minute.', array( 'status' => 409 ) );
		}
		set_transient( $lock, 1, MINUTE_IN_SECONDS );
		if ( ! \DOS_Accounts\Security::hit( 'revnm_home_value', self::SITE_DAY, DAY_IN_SECONDS ) ) {
			return Lookup::sorry();
		}
		$got = Lookup::ask( array( 'address' => '', 'zpid' => $home['zpid'], 'want' => 'value' ), 55 );
		if ( is_wp_error( $got ) ) {
			return $got;
		}
		if ( empty( $got['found'] ) || ! array_key_exists( 'cma', $got ) ) {
			return Lookup::sorry();
		}
		Homes::analyzed( $home['zpid'], self::clean( $got ), time() );
		delete_transient( $lock );
		return true;
	}

	/** Daily: renew the oldest few, so the monthly email has current ranges for people who don't visit. */
	public static function refresh_due() {
		$start = time();
		foreach ( Homes::due( $start - self::FRESH, self::PER_CRON ) as $home ) {
			if ( time() - $start > 90 || is_wp_error( self::refresh( $home ) ) ) {
				return;
			}
		}
	}
}
