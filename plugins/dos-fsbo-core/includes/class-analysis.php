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
		$html .= self::as_of_html( $cma ? $cma : array( 'computedAt' => gmdate( 'c' ) ) );
		return $html . '</div>';
	}
}
