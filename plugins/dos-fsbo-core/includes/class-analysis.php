<?php
/**
 * The market analysis blocks: estimated value range, how fast homes sell, recent sales nearby.
 *
 * One renderer for three places: the public page of a Zillow home, the free home value tool's
 * answer, and the owner's private analysis card in the seller dashboard. The analysis itself is
 * the JSON object tools/cma/cma.js produces. Everything printed here is escaped; the object is
 * data from outside this plugin, so every key is checked before it is used.
 *
 * @package FSBO
 */

namespace FSBO;

defined( 'ABSPATH' ) || exit;

final class Analysis {

	/** Speed-only analysis (the home was not found, so there is no estimate): the group marker it carries. */
	const SPEED_ONLY = 'speed_only';

	/** The cma object when it looks right (an array with a version key), else null. */
	public static function valid_cma( $cma ) {
		if ( ! is_array( $cma ) || ! $cma || ! array_key_exists( 'version', $cma ) || array_keys( $cma ) === range( 0, count( $cma ) - 1 ) ) {
			return null;
		}
		return array_intersect_key( $cma, array_flip( array( 'version', 'computedAt', 'zpid', 'group', 'flags', 'fit', 'estimate', 'comps', 'speed' ) ) );
	}

	/** A stored or new analysis for a home we could not look up: the ZIP's market speed, no estimate. */
	public static function speed_only_cma( array $speed ) {
		return array(
			'version'    => 'speed-only',
			'computedAt' => gmdate( 'c' ),
			'group'      => self::SPEED_ONLY,
			'estimate'   => null,
			'comps'      => array(),
			'speed'      => $speed,
		);
	}

	public static function is_speed_only( array $cma ) {
		return isset( $cma['group'] ) && self::SPEED_ONLY === $cma['group'];
	}

	private static function money( $value ) {
		return '$' . number_format_i18n( (int) round( (float) $value ) );
	}


	/** "a, b and c" */
	public static function join_words( array $items ) {
		$items = array_values( $items );
		$last  = array_pop( $items );
		return $items ? implode( ', ', $items ) . ' ' . __( 'and', 'dos-fsbo-core' ) . ' ' . $last : (string) $last;
	}

	public static function value_html( array $cma ) {
		$html = '<div class="fsbo-section fsbo-az-value"><h2>' . esc_html__( 'Estimated value range', 'dos-fsbo-core' ) . '</h2>';
		$est  = isset( $cma['estimate'] ) && is_array( $cma['estimate'] ) && isset( $cma['estimate']['low'], $cma['estimate']['high'] ) && is_numeric( $cma['estimate']['low'] ) && is_numeric( $cma['estimate']['high'] ) && (float) $cma['estimate']['low'] > 0 && (float) $cma['estimate']['high'] >= (float) $cma['estimate']['low'] ? $cma['estimate'] : null;
		if ( ! $est ) {
			$group = isset( $cma['group'] ) && is_string( $cma['group'] ) ? $cma['group'] : '';
			$flags = isset( $cma['flags'] ) && is_array( $cma['flags'] ) ? implode( ' ', array_filter( $cma['flags'], 'is_string' ) ) : '';
			if ( 'multi' === $group || false !== stripos( $flags, 'multifamily' ) ) {
				$text = __( "We don't estimate multifamily homes yet.", 'dos-fsbo-core' );
			} elseif ( 'manufactured' === $group || false !== stripos( $flags, 'manufactured' ) ) {
				$text = __( "We don't estimate manufactured homes.", 'dos-fsbo-core' );
			} else {
				$text = __( "There weren't enough recent sales of similar homes nearby to estimate this one.", 'dos-fsbo-core' );
			}
			return $html . '<p>' . esc_html( $text ) . '</p></div>';
		}
		// Layout B (Department of Search LLC, 2026-12-05): the range sits in a band, with the confidence and the basis beside it.
		$html  = '<div class="fsbo-section fsbo-az-value"><div class="fsbo-az-band"><h2>' . esc_html__( 'Estimated value range', 'dos-fsbo-core' ) . '</h2>';
		$html .= '<p class="fsbo-az-range">' . esc_html( self::money( Zillow::round_price( $est['low'] ) ) . ' – ' . self::money( Zillow::round_price( $est['high'] ) ) ) . '</p>';
		$why   = '';

		$confidence = isset( $est['confidence'] ) && is_string( $est['confidence'] ) ? $est['confidence'] : '';
		$reasons    = isset( $est['reasons'] ) && is_array( $est['reasons'] ) ? array_values( array_filter( $est['reasons'], 'is_string' ) ) : array();
		if ( '' !== $confidence ) {
			/* translators: %s: High, Medium or Low. */
			$line = '<strong>' . esc_html( sprintf( __( '%s confidence', 'dos-fsbo-core' ), $confidence ) ) . '</strong>';
			if ( $reasons ) {
				$line .= esc_html( ', ' . __( 'because', 'dos-fsbo-core' ) . ' ' . self::join_words( $reasons ) . '.' );
			}
			$why .= '<p class="fsbo-az-confidence">' . $line . '</p>';
		}
		if ( ! empty( $est['compCount'] ) ) {
			/* translators: %d: number of recent sales. */
			$why .= '<p class="fsbo-az-basis">' . esc_html( sprintf( _n( "Based on %d recent sale nearby, adjusted for size, bathrooms, age, lot size and the market's direction since the sale.", "Based on %d recent sales nearby, adjusted for size, bathrooms, age, lot size and the market's direction since each sale.", (int) $est['compCount'], 'dos-fsbo-core' ), (int) $est['compCount'] ) ) . '</p>';
		}
		if ( '' !== $why ) {
			$html .= '<div class="fsbo-az-why">' . $why . '</div>';
		}
		return $html . '</div></div>';
	}

	public static function speed_html( array $cma, $zip, $owner = false, $heading = null ) {
		$speed = isset( $cma['speed'] ) && is_array( $cma['speed'] ) ? $cma['speed'] : null;
		if ( ! $speed ) {
			return '';
		}
		$days = ! empty( $speed['windowDays'] ) ? (int) $speed['windowDays'] : 120;
		$num  = static function ( $key ) use ( $speed ) {
			return isset( $speed[ $key ] ) && is_numeric( $speed[ $key ] ) ? (float) $speed[ $key ] : null;
		};
		if ( null === $heading ) {
			$heading = $owner ? __( 'How fast homes like yours are selling', 'dos-fsbo-core' ) : __( 'How fast homes like this are selling', 'dos-fsbo-core' );
		}
		$html = '<div class="fsbo-section fsbo-az-speed"><h2>' . esc_html( $heading ) . '</h2>';

		// 1. Headline: the market label and one plain sentence about supply.
		$label = isset( $speed['label'] ) && is_string( $speed['label'] ) ? $speed['label'] : '';
		$trend = isset( $speed['inventoryTrend'] ) && is_string( $speed['inventoryTrend'] ) ? $speed['inventoryTrend'] : '';
		$said  = array(
			'growing'   => __( 'More homes are being listed than are selling, so buyers have more choices.', 'dos-fsbo-core' ),
			'shrinking' => __( "Homes are selling faster than new ones are listed, so there's less to choose from.", 'dos-fsbo-core' ),
			'steady'    => __( 'New listings and sales are about even.', 'dos-fsbo-core' ),
		);
		$pills = array(
			'fast'     => __( 'Fast market', 'dos-fsbo-core' ),
			'balanced' => __( 'Balanced market', 'dos-fsbo-core' ),
			'slow'     => __( 'Slow market', 'dos-fsbo-core' ),
		);
		if ( isset( $pills[ $label ] ) || isset( $said[ $trend ] ) ) {
			$html .= '<p class="fsbo-speed-head">';
			if ( isset( $pills[ $label ] ) ) {
				$html .= '<span class="fsbo-speed-pill fsbo-speed-pill--' . esc_attr( $label ) . '">' . esc_html( $pills[ $label ] ) . '</span> ';
			}
			if ( isset( $said[ $trend ] ) ) {
				$html .= '<span class="fsbo-speed-sentence">' . esc_html( $said[ $trend ] ) . '</span>';
			}
			$html .= '</p>';
		}

		// 2. Stat tiles.
		$tiles = array();
		if ( null !== $num( 'soldPerDay' ) ) {
			$note = null !== $num( 'soldInWindow' ) ? sprintf( /* translators: %d: number of homes. */ __( '%d sold in the last 4 months', 'dos-fsbo-core' ), (int) $num( 'soldInWindow' ) ) : '';
			$tiles[] = array( __( 'Selling', 'dos-fsbo-core' ), self::rate_big( $num( 'soldPerDay' ) ), $note );
		}
		if ( null !== $num( 'newListingsPerDay' ) ) {
			$note = null !== $num( 'newListingsInWindow' ) ? sprintf( /* translators: %d: number of homes. */ __( '%d listed in the last 4 months', 'dos-fsbo-core' ), (int) $num( 'newListingsInWindow' ) ) : '';
			$tiles[] = array( __( 'New listings', 'dos-fsbo-core' ), self::rate_big( $num( 'newListingsPerDay' ) ), $note );
		}
		if ( null !== $num( 'competingNow' ) ) {
			$note = null !== $num( 'competingMedianDaysListed' ) ? sprintf( /* translators: %d: number of days. */ __( 'listed a median %d days', 'dos-fsbo-core' ), (int) $num( 'competingMedianDaysListed' ) ) : '';
			$tiles[] = array( __( 'For sale now', 'dos-fsbo-core' ), number_format_i18n( (int) $num( 'competingNow' ) ), $note );
		}
		if ( null !== $num( 'medianListToClose' ) ) {
			/* translators: %d: number of days. */
			$tiles[] = array( __( 'Listing to closing', 'dos-fsbo-core' ), sprintf( __( '%d days', 'dos-fsbo-core' ), (int) $num( 'medianListToClose' ) ), __( 'median', 'dos-fsbo-core' ) );
		}
		$tiles_html = '';
		if ( $tiles ) {
			$tiles_html .= '<div class="fsbo-speed-tiles">';
			foreach ( $tiles as $tile ) {
				$tiles_html .= '<div class="fsbo-speed-tile"><span class="fsbo-speed-tile-label">' . esc_html( $tile[0] ) . '</span><strong class="fsbo-speed-tile-value">' . esc_html( $tile[1] ) . '</strong>' . ( '' !== $tile[2] ? '<span class="fsbo-speed-tile-note">' . esc_html( $tile[2] ) . '</span>' : '' ) . '</div>';
			}
			$tiles_html .= '</div>';
		}

		// 3. Supply meter: three zones on a 0 to 9 month scale, a marker at this market's value.
		$meter  = '';
		$months = $num( 'monthsOfSupply' );
		if ( null !== $months ) {
			$shown = (string) ( round( $months * 10 ) / 10 );
			$zone  = $months < 3 ? 'fast' : ( $months <= 6 ? 'balanced' : 'slow' );
			$aria  = sprintf( /* translators: 1: months of supply. 2: Fast, balanced or slow. */ __( 'About %1$s months of supply: a %2$s market', 'dos-fsbo-core' ), $shown, self::market_word( $zone ) );
			$left  = round( max( 0, min( 9, $months ) ) / 9 * 100, 1 );
			// A dark label rides on the marker; near either end it hangs inward so it stays inside the box.
			$edge   = $left < 15 ? ' fsbo-speed-bubble--start' : ( $left > 85 ? ' fsbo-speed-bubble--end' : '' );
			/* translators: %s: months of supply. */
			$bubble = '<span class="fsbo-speed-bubble' . $edge . '">' . esc_html( sprintf( __( '%s months', 'dos-fsbo-core' ), $shown ) ) . '</span>';
			$meter  = '<div class="fsbo-speed-meter" role="img" aria-label="' . esc_attr( $aria ) . '"><div class="fsbo-speed-track" aria-hidden="true">';
			$meter .= '<span class="fsbo-speed-marker" style="left:' . esc_attr( (string) $left ) . '%">' . $bubble . '</span>';
			$meter .= '<div class="fsbo-speed-bar"><span class="fsbo-speed-zone fsbo-speed-zone--fast"></span><span class="fsbo-speed-zone fsbo-speed-zone--balanced"></span><span class="fsbo-speed-zone fsbo-speed-zone--slow"></span></div></div>';
			$meter .= '<div class="fsbo-speed-scale" aria-hidden="true">';
			foreach ( array(
				array( __( 'Fast', 'dos-fsbo-core' ), __( 'under 3 months', 'dos-fsbo-core' ) ),
				array( __( 'Balanced', 'dos-fsbo-core' ), __( '3–6 months', 'dos-fsbo-core' ) ),
				array( __( 'Slow', 'dos-fsbo-core' ), __( 'over 6 months', 'dos-fsbo-core' ) ),
			) as $zone_label ) {
				$meter .= '<span><strong>' . esc_html( $zone_label[0] ) . '</strong>' . esc_html( $zone_label[1] ) . '</span>';
			}
			/* translators: %s: months of supply. */
			$meter .= '</div><p class="fsbo-speed-caption" aria-hidden="true">' . esc_html( sprintf( __( 'About %s months of supply', 'dos-fsbo-core' ), $shown ) ) . '</p></div>';
		}

		// Layout B (Department of Search LLC, 2026-12-05): the meter in its own box beside the tiles (2 by 2); on phones, the meter first.
		if ( '' !== $tiles_html && '' !== $meter ) {
			$html .= '<div class="fsbo-speed-grid"><div class="fsbo-speed-meterbox">' . $meter . '</div>' . $tiles_html . '</div>';
		} else {
			$html .= '' !== $meter ? '<div class="fsbo-speed-meterbox">' . $meter . '</div>' : $tiles_html;
		}

		// 4. Footnote and the whole-ZIP context.
		$foot = '';
		if ( ! empty( $speed['basisLabel'] ) && is_string( $speed['basisLabel'] ) ) {
			/* translators: 1: the kind of homes counted, e.g. "homes like this within 1 mile". 2: number of days. */
			$foot = sprintf( __( 'Based on %1$s, over the last %2$d days.', 'dos-fsbo-core' ), $speed['basisLabel'], $days );
			if ( isset( $speed['specific'] ) && ! $speed['specific'] ) {
				$foot .= ' ' . __( "There weren't enough sales of homes like this nearby, so we used broader data.", 'dos-fsbo-core' );
			}
		}
		$whole = isset( $speed['zip'] ) && is_array( $speed['zip'] ) ? $speed['zip'] : null;
		$zline = '';
		if ( $whole && '' !== $zip && isset( $whole['soldPerDay'], $whole['newListingsPerDay'] ) ) {
			/* translators: 1: ZIP code. 2: how often homes sell. 3: how often homes are listed. */
			$zline = sprintf( __( 'Whole ZIP %1$s: %2$s sold, %3$s listed.', 'dos-fsbo-core' ), $zip, self::rate_big( $whole['soldPerDay'] ), self::rate_big( $whole['newListingsPerDay'] ) );
			if ( isset( $whole['monthsOfSupply'] ) && is_numeric( $whole['monthsOfSupply'] ) ) {
				/* translators: %s: months of supply. */
				$zline = rtrim( $zline, '.' ) . ', ' . sprintf( __( 'about %s months of supply', 'dos-fsbo-core' ), (string) ( round( (float) $whole['monthsOfSupply'] * 10 ) / 10 ) ) . '.';
			}
		}
		if ( '' !== $foot || '' !== $zline ) {
			$html .= '<p class="fsbo-az-small">' . esc_html( $foot ) . ( '' !== $foot && '' !== $zline ? ' ' : '' ) . esc_html( $zline ) . '</p>';
		}
		return $html . '</div>';
	}

	/** rate_words without the "about" lead-in for a big number: "1 every 12 days", "3.2 a day". */
	public static function rate_big( $per_day ) {
		return preg_replace( '/^about /', '', Zillow::rate_words( $per_day ) );
	}

	private static function market_word( $word ) {
		$words = array(
			'fast'     => __( 'fast', 'dos-fsbo-core' ),
			'balanced' => __( 'balanced', 'dos-fsbo-core' ),
			'slow'     => __( 'slow', 'dos-fsbo-core' ),
		);
		return isset( $words[ $word ] ) ? $words[ $word ] : $word;
	}

	public static function comps_html( array $cma, $owner = false ) {
		$comps = isset( $cma['comps'] ) && is_array( $cma['comps'] ) ? array_slice( array_filter( $cma['comps'], 'is_array' ), 0, 15 ) : array();
		if ( ! $comps ) {
			return '';
		}
		$html  = '<div class="fsbo-section fsbo-az-comps"><h2>' . esc_html__( 'Recent sales nearby', 'dos-fsbo-core' ) . '</h2>';
		/* translators: %d: number of sales. */
		$html .= '<p class="fsbo-az-small">' . esc_html( $owner
			? sprintf( _n( '%d sale of a similar home, closest and most similar first. Each price is adjusted for differences from your home.', '%d sales of similar homes, closest and most similar first. Each price is adjusted for differences from your home.', count( $comps ), 'dos-fsbo-core' ), count( $comps ) )
			: sprintf( _n( '%d sale of a similar home, closest and most similar first. Each price is adjusted for differences from this home.', '%d sales of similar homes, closest and most similar first. Each price is adjusted for differences from this home.', count( $comps ), 'dos-fsbo-core' ), count( $comps ) ) ) . '</p>';
		$html .= '<ol class="fsbo-sales">';
		foreach ( $comps as $comp ) {
			$street = isset( $comp['street'] ) && is_scalar( $comp['street'] ) ? (string) $comp['street'] : '';
			$city   = isset( $comp['city'] ) && is_scalar( $comp['city'] ) ? (string) $comp['city'] : '';
			$sold   = '';
			if ( ! empty( $comp['soldDate'] ) && is_string( $comp['soldDate'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $comp['soldDate'] ) ) {
				$sold = wp_date( 'M Y', strtotime( $comp['soldDate'] . ' 12:00:00 UTC' ), new \DateTimeZone( 'UTC' ) );
			}
			$meta = array();
			if ( isset( $comp['dist'] ) && is_numeric( $comp['dist'] ) ) {
				/* translators: %s: distance in miles. */
				$meta[] = sprintf( __( '%s mi away', 'dos-fsbo-core' ), number_format_i18n( (float) $comp['dist'], 1 ) );
			}
			if ( isset( $comp['beds'] ) && is_numeric( $comp['beds'] ) ) {
				/* translators: %s: bedrooms. */
				$meta[] = sprintf( __( '%s bd', 'dos-fsbo-core' ), Public_Pages::number( $comp['beds'] ) );
			}
			if ( isset( $comp['baths'] ) && is_numeric( $comp['baths'] ) ) {
				/* translators: %s: bathrooms. */
				$meta[] = sprintf( __( '%s ba', 'dos-fsbo-core' ), Public_Pages::number( $comp['baths'] ) );
			}
			if ( ! empty( $comp['sqft'] ) && is_numeric( $comp['sqft'] ) ) {
				/* translators: %s: square feet. */
				$meta[] = sprintf( __( '%s sq ft', 'dos-fsbo-core' ), number_format_i18n( (int) $comp['sqft'] ) );
			}
			if ( ! empty( $comp['yearBuilt'] ) && is_numeric( $comp['yearBuilt'] ) ) {
				/* translators: %d: year built. */
				$meta[] = sprintf( __( 'Built %d', 'dos-fsbo-core' ), (int) $comp['yearBuilt'] );
			}
			$html .= '<li class="fsbo-sale"><div class="fsbo-sale-top"><div class="fsbo-sale-where"><strong class="fsbo-sale-street">' . esc_html( $street ) . '</strong>';
			$html .= '' !== $city ? '<span class="fsbo-sale-city">' . esc_html( $city ) . '</span>' : '';
			$html .= '</div><div class="fsbo-sale-what">';
			$html .= isset( $comp['price'] ) && is_numeric( $comp['price'] ) ? '<strong class="fsbo-sale-price">' . esc_html( self::money( $comp['price'] ) ) . '</strong>' : '';
			/* translators: %s: month and year of the sale. */
			$html .= '' !== $sold ? '<span class="fsbo-sale-date">' . esc_html( sprintf( __( 'Sold %s', 'dos-fsbo-core' ), $sold ) ) . '</span>' : '';
			$html .= '</div></div>';
			$html .= $meta ? '<p class="fsbo-sale-meta">' . esc_html( implode( ' · ', $meta ) ) . '</p>' : '';
			if ( isset( $comp['adjusted'] ) && is_numeric( $comp['adjusted'] ) ) {
				/* translators: %s: dollar amount. */
				$html .= '<p class="fsbo-sale-adjusted">' . esc_html__( 'Adjusted to this home:', 'dos-fsbo-core' ) . ' <strong>' . esc_html( self::money( $comp['adjusted'] ) ) . '</strong></p>';
			}
			$html .= '</li>';
		}
		return $html . '</ol></div>';
	}

	/** The automated-estimate disclaimer. */
	/* ---------- "If you listed today" (0.34.0) ---------- */

	/** A number from an array, or null. */
	private static function n( array $a, $key ) {
		return isset( $a[ $key ] ) && is_numeric( $a[ $key ] ) ? (float) $a[ $key ] : null;
	}

	/** "Dec 17" from a Y-m-d date, or ''. */
	private static function short_date( $ymd ) {
		$ts = is_string( $ymd ) ? strtotime( $ymd . ' 12:00:00 UTC' ) : false;
		return $ts ? wp_date( 'M j', $ts ) : '';
	}

	/**
	 * Where the estimate sits among the competing asking prices: below, middle or above, or '' when
	 * either is missing. Describes the market only; it is never pricing advice.
	 */
	public static function placing( array $cma, array $comp ) {
		$mid = isset( $cma['estimate'] ) && is_array( $cma['estimate'] ) ? self::n( $cma['estimate'], 'mid' ) : null;
		$q1  = self::n( $comp, 'priceQ1' );
		$q3  = self::n( $comp, 'priceQ3' );
		if ( null === $mid || null === $q1 || null === $q3 || $mid <= 0 ) {
			return '';
		}
		return $mid < $q1 ? 'below' : ( $mid > $q3 ? 'above' : 'middle' );
	}

	/**
	 * Direction words from the trend's buckets: a pill and the numbers behind it, oldest first.
	 *
	 * @return array{0:string,1:string} The pill text and the sentence. Both '' when there is no trend.
	 */
	public static function direction_words( array $trend ) {
		if ( empty( $trend['enough'] ) ) {
			return array( __( 'Not enough sales to call a trend', 'dos-fsbo-core' ), '' );
		}
		$buckets = isset( $trend['buckets'] ) && is_array( $trend['buckets'] ) ? array_values( $trend['buckets'] ) : array();
		if ( 3 !== count( $buckets ) ) {
			return array( '', '' );
		}
		$sales = array_map( static function ( $b ) { return is_array( $b ) && isset( $b['sales'] ) ? (int) $b['sales'] : 0; }, $buckets );
		$pills = array(
			'rising'  => __( 'Demand rising', 'dos-fsbo-core' ),
			'cooling' => __( 'Demand cooling', 'dos-fsbo-core' ),
			'steady'  => __( 'Steady', 'dos-fsbo-core' ),
			'mixed'   => __( 'Mixed signals', 'dos-fsbo-core' ),
		);
		$dir  = isset( $trend['direction'] ) && isset( $pills[ $trend['direction'] ] ) ? $trend['direction'] : 'steady';
		/* translators: 1, 2, 3: sales in each 30-day period, oldest first. */
		$line = sprintf( __( '%1$d → %2$d → %3$d sales a month over the last 90 days, oldest first.', 'dos-fsbo-core' ), $sales[0], $sales[1], $sales[2] );
		$old  = self::n( $buckets[0], 'medianListToClose' );
		$new  = self::n( $buckets[2], 'medianListToClose' );
		if ( null !== $old && null !== $new ) {
			/* translators: 1: median days then. 2: median days now. */
			$line .= ' ' . sprintf( __( 'Listing to closing went from a median %1$d days to %2$d.', 'dos-fsbo-core' ), (int) $old, (int) $new );
		}
		return array( $pills[ $dir ], $line );
	}

	/** Three bars, oldest on the left; the newest is hollow because recent sales are recorded late. */
	private static function trend_bars_html( array $trend ) {
		$buckets = isset( $trend['buckets'] ) && is_array( $trend['buckets'] ) ? array_values( $trend['buckets'] ) : array();
		if ( 3 !== count( $buckets ) ) {
			return '';
		}
		$sales = array_map( static function ( $b ) { return is_array( $b ) && isset( $b['sales'] ) ? max( 0, (int) $b['sales'] ) : 0; }, $buckets );
		$top   = max( 1, max( $sales ) );
		$names = array( __( '90–61 days ago', 'dos-fsbo-core' ), __( '60–31 days ago', 'dos-fsbo-core' ), __( 'Last 30 days', 'dos-fsbo-core' ) );
		$html  = '<div class="fsbo-rp-bars" aria-hidden="true">';
		foreach ( $sales as $i => $count ) {
			$partial = 2 === $i && ! empty( $trend['newestPartial'] );
			$html   .= '<div class="fsbo-rp-bar' . ( $partial ? ' fsbo-rp-bar--partial' : '' ) . '"><span class="fsbo-rp-bar-n">' . esc_html( (string) $count ) . '</span>'
				. '<span class="fsbo-rp-bar-track"><span class="fsbo-rp-bar-fill" style="height:' . esc_attr( (string) round( $count / $top * 100 ) ) . '%"></span></span>'
				. '<span class="fsbo-rp-bar-label">' . esc_html( $names[ $i ] ) . ( $partial ? '<br>' . esc_html__( '(still filling in)', 'dos-fsbo-core' ) : '' ) . '</span></div>';
		}
		return $html . '</div>';
	}

	/**
	 * "If you listed today": time to sell, the market's direction and the competition, from the
	 * speed block the value tool returns (n8n "Add Report"). Empty when the answer has none of it,
	 * so an analysis saved before 0.34.0 shows exactly as it did.
	 *
	 * @param bool $owner The owner's dashboard: also the list of competing homes (no addresses).
	 */
	public static function report_html( array $cma, $zip, $owner = false ) {
		$speed = isset( $cma['speed'] ) && is_array( $cma['speed'] ) ? $cma['speed'] : array();
		$trend = isset( $speed['trend'] ) && is_array( $speed['trend'] ) ? $speed['trend'] : null;
		$comp  = isset( $speed['competition'] ) && is_array( $speed['competition'] ) ? $speed['competition'] : null;
		$med   = self::n( $speed, 'medianListToClose' );
		$lo    = self::n( $speed, 'listToCloseLow' );
		$hi    = self::n( $speed, 'listToCloseHigh' );
		if ( ! $trend && ! $comp && null === $lo ) {
			return '';
		}
		$parts = array();

		// Time to sell.
		if ( null !== $med && null !== $lo && null !== $hi ) {
			$parts[] = '<div class="fsbo-rp-item"><h3>' . esc_html__( 'Likely time to sell', 'dos-fsbo-core' ) . '</h3><p>'
				/* translators: 1: median days. 2: low end of the middle half. 3: high end. */
				. esc_html( sprintf( __( 'Similar homes took a median %1$d days from listing to closing. Most took %2$d to %3$d days.', 'dos-fsbo-core' ), (int) $med, (int) $lo, (int) $hi ) )
				. '</p><p class="fsbo-az-small">' . esc_html__( 'Closing usually comes about a month after an offer is accepted.', 'dos-fsbo-core' ) . '</p></div>';
		}

		// Direction.
		if ( $trend ) {
			list( $pill, $line ) = self::direction_words( $trend );
			if ( '' !== $pill ) {
				$item = '<div class="fsbo-rp-item"><h3>' . esc_html__( 'Which way the market is heading', 'dos-fsbo-core' ) . '</h3>'
					. '<p><span class="fsbo-speed-pill fsbo-rp-pill">' . esc_html( $pill ) . '</span></p>';
				if ( '' !== $line ) {
					$item .= self::trend_bars_html( $trend ) . '<p>' . esc_html( $line ) . '</p>';
					if ( ! empty( $trend['basisLabel'] ) && is_string( $trend['basisLabel'] ) ) {
						/* translators: %s: the kind of homes counted. */
						$item .= '<p class="fsbo-az-small">' . esc_html( sprintf( __( 'Based on %s. Recent sales are recorded late, so the last 30 days will still rise.', 'dos-fsbo-core' ), $trend['basisLabel'] ) ) . '</p>';
					}
				}
				$parts[] = $item . '</div>';
			}
		}

		// The competition.
		if ( $comp ) {
			$asof  = self::short_date( isset( $comp['dataAt'] ) ? $comp['dataAt'] : '' );
			$item  = '<div class="fsbo-rp-item fsbo-rp-comp"><h3>' . esc_html__( 'Your competition', 'dos-fsbo-core' ) . '</h3>';
			$count = (int) self::n( $comp, 'count' );
			if ( empty( $comp['enough'] ) ) {
				$wide = (int) self::n( $comp, 'zipCount' );
				/* translators: %s: ZIP code. */
				$item .= '<p>' . esc_html( sprintf( __( 'Few similar homes are for sale in %s right now.', 'dos-fsbo-core' ), $zip ) );
				if ( $wide > 0 ) {
					/* translators: %d: number of homes. */
					$item .= ' ' . esc_html( sprintf( _n( '%d home of any kind is for sale in the ZIP.', '%d homes of any kind are for sale in the ZIP.', $wide, 'dos-fsbo-core' ), $wide ) );
				}
				$item .= '</p>';
			} else {
				$label = ! empty( $comp['basisLabel'] ) && is_string( $comp['basisLabel'] ) ? $comp['basisLabel'] : '';
				/* translators: 1: number of homes. 2: which homes, e.g. "homes like this within 1 mile". */
				$head  = sprintf( _n( '%1$d home for sale among %2$s.', '%1$d homes for sale among %2$s.', $count, 'dos-fsbo-core' ), $count, $label );
				$new   = (int) self::n( $comp, 'newThisWeek' );
				if ( $new > 0 ) {
					/* translators: %d: number of homes. */
					$head .= ' ' . sprintf( _n( '%d is new this week.', '%d are new this week.', $new, 'dos-fsbo-core' ), $new );
				}
				$item .= '<p>' . esc_html( $head ) . '</p>';

				$prices = array();
				if ( null !== self::n( $comp, 'priceLow' ) && null !== self::n( $comp, 'priceHigh' ) ) {
					/* translators: 1: lowest asking price. 2: highest. 3: median. */
					$prices[] = sprintf( __( 'Asking %1$s to %2$s, median %3$s', 'dos-fsbo-core' ), self::money( self::n( $comp, 'priceLow' ) ), self::money( self::n( $comp, 'priceHigh' ) ), self::money( self::n( $comp, 'priceMedian' ) ) );
				}
				if ( null !== self::n( $comp, 'medianPpsf' ) ) {
					/* translators: %s: dollars per square foot. */
					$prices[] = sprintf( __( 'median %s a square foot', 'dos-fsbo-core' ), self::money( self::n( $comp, 'medianPpsf' ) ) );
				}
				if ( $prices ) {
					$item .= '<p>' . esc_html( implode( ', ', $prices ) . '.' ) . '</p>';
				}
				$place = self::placing( $cma, $comp );
				$said  = array(
					'below'  => __( 'The estimated value is below most of their asking prices.', 'dos-fsbo-core' ),
					'middle' => __( 'The estimated value is in the middle of their asking prices.', 'dos-fsbo-core' ),
					'above'  => __( 'The estimated value is above most of their asking prices.', 'dos-fsbo-core' ),
				);
				if ( isset( $said[ $place ] ) ) {
					$item .= '<p><strong>' . esc_html( $said[ $place ] ) . '</strong></p>';
				}
				$days = self::n( $comp, 'medianDaysListed' );
				if ( null !== $days ) {
					$long = (int) self::n( $comp, 'listed60Plus' );
					/* translators: 1: median days on the market. 2: how many have been listed 60 days or more. */
					$item .= '<p>' . esc_html( sprintf( __( 'They have been listed a median %1$d days; %2$d for 60 days or more.', 'dos-fsbo-core' ), (int) $days, $long ) ) . '</p>';
				}
				$rows = $owner && isset( $comp['list'] ) && is_array( $comp['list'] ) ? array_slice( array_values( array_filter( $comp['list'], 'is_array' ) ), 0, 10 ) : array();
				if ( $rows ) {
					$item .= '<div class="fsbo-table-wrap"><table class="fsbo-rp-table"><caption class="screen-reader-text">' . esc_html__( 'Similar homes for sale', 'dos-fsbo-core' ) . '</caption><thead><tr>'
						. '<th scope="col">' . esc_html__( 'Beds', 'dos-fsbo-core' ) . '</th><th scope="col">' . esc_html__( 'Baths', 'dos-fsbo-core' ) . '</th><th scope="col">' . esc_html__( 'Sq ft', 'dos-fsbo-core' ) . '</th>'
						. '<th scope="col">' . esc_html__( 'Asking', 'dos-fsbo-core' ) . '</th><th scope="col">' . esc_html__( '$/sq ft', 'dos-fsbo-core' ) . '</th><th scope="col">' . esc_html__( 'Days listed', 'dos-fsbo-core' ) . '</th></tr></thead><tbody>';
					foreach ( $rows as $r ) {
						$cell = static function ( $v, $money = false ) {
							return is_numeric( $v ) ? ( $money ? '$' . number_format_i18n( (int) $v ) : number_format_i18n( (float) $v, floor( (float) $v ) == (float) $v ? 0 : 1 ) ) : '–';
						};
						$item .= '<tr><td>' . esc_html( $cell( $r['beds'] ?? null ) ) . '</td><td>' . esc_html( $cell( $r['baths'] ?? null ) ) . '</td><td>' . esc_html( $cell( $r['sqft'] ?? null ) ) . '</td>'
							. '<td>' . esc_html( $cell( $r['price'] ?? null, true ) ) . ( ! empty( $r['byOwner'] ) ? ' <span class="fsbo-rp-tag">' . esc_html__( 'by owner', 'dos-fsbo-core' ) . '</span>' : '' ) . '</td>'
							. '<td>' . esc_html( $cell( $r['ppsf'] ?? null, true ) ) . '</td><td>' . esc_html( $cell( $r['daysListed'] ?? null ) ) . '</td></tr>';
					}
					$item .= '</tbody></table></div>';
				}
			}
			if ( '' !== $asof ) {
				/* translators: %s: date, e.g. Dec 17. */
				$item .= '<p class="fsbo-az-small">' . esc_html( sprintf( __( 'For-sale homes as of the %s check.', 'dos-fsbo-core' ), $asof ) ) . '</p>';
			}
			$parts[] = $item . '</div>';
		}

		if ( ! $parts ) {
			return '';
		}
		return '<div class="fsbo-section fsbo-rp"><h2>' . esc_html__( 'If you listed today', 'dos-fsbo-core' ) . '</h2>' . implode( '', $parts )
			. '<p class="fsbo-az-small">' . esc_html__( 'An estimate from recent sales and listings of similar homes, not an appraisal or a pricing recommendation.', 'dos-fsbo-core' ) . '</p></div>';
	}

	public static function disclaimer_html( $owner = false ) {
		$text = $owner
			? __( "This is an automated estimate from public records and recent sales. We haven't seen the inside of your home, so its condition and updates aren't reflected. It is not an appraisal or a price opinion from a licensed agent. This site is not a real estate brokerage.", 'dos-fsbo-core' )
			: __( "This is an automated estimate from public records and recent sales. We haven't seen the inside of this home, so its condition and updates aren't reflected. It is not an appraisal or a price opinion from a licensed agent. This site is not a real estate brokerage.", 'dos-fsbo-core' );
		return '<p class="fsbo-az-disclaimer">' . esc_html( $text ) . '</p>';
	}

	/** "As of November 30, 2026." from the analysis's computedAt, or ''. */
	public static function as_of_html( array $cma ) {
		$ts = isset( $cma['computedAt'] ) && is_string( $cma['computedAt'] ) ? strtotime( $cma['computedAt'] ) : false;
		if ( ! $ts ) {
			return '';
		}
		/* translators: %s: date, e.g. November 30, 2026. */
		return '<p class="fsbo-az-asof">' . esc_html( sprintf( __( 'As of %s.', 'dos-fsbo-core' ), wp_date( 'F j, Y', $ts ) ) ) . '</p>';
	}

	/**
	 * The whole analysis as a panel, for the home value tool and the seller's dashboard.
	 *
	 * @param array  $cma     A checked analysis (see valid_cma).
	 * @param string $zip     The home's ZIP, for the whole-ZIP line.
	 * @param string $context visitor (the tool's answer) or owner (the dashboard card: "your home").
	 */
	public static function panel_html( array $cma, $zip, $context = 'visitor' ) {
		$owner = 'owner' === $context;
		if ( self::is_speed_only( $cma ) ) {
			return self::speed_only_html( isset( $cma['speed'] ) && is_array( $cma['speed'] ) ? $cma['speed'] : array(), $zip, $cma );
		}
		$html  = '<div class="fsbo-hv-panel fsbo-hv-panel--' . esc_attr( $owner ? 'owner' : 'visitor' ) . '">';
		$html .= self::value_html( $cma );
		$html .= self::speed_html( $cma, $zip, $owner );
		$html .= self::report_html( $cma, $zip, $owner );
		$html .= self::comps_html( $cma, $owner );
		$html .= self::disclaimer_html( $owner );
		$html .= self::as_of_html( $cma );
		return $html . '</div>';
	}

	/** The not-found path: only how fast homes sell in the ZIP, with a plain note that there is no estimate. */
	public static function speed_only_html( array $speed, $zip, array $cma = array() ) {
		$html  = '<div class="fsbo-hv-panel fsbo-hv-panel--speed">';
		$html .= '<p class="fsbo-hv-note">' . esc_html__( "We couldn't find this home's records, so we can't estimate a range.", 'dos-fsbo-core' ) . '</p>';
		$heading = '' !== (string) $zip
			/* translators: %s: ZIP code. */
			? sprintf( __( 'How fast homes are selling in %s', 'dos-fsbo-core' ), $zip )
			: __( 'How fast homes are selling nearby', 'dos-fsbo-core' );
		$html .= self::speed_html( array( 'speed' => $speed ), $zip, false, $heading );
		$html .= self::report_html( array( 'speed' => $speed ), $zip, false );
		$html .= self::as_of_html( $cma ? $cma : array( 'computedAt' => gmdate( 'c' ) ) );
		return $html . '</div>';
	}
}
