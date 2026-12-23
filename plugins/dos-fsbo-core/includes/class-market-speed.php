<?php
/**
 * Homes by market speed: every home on the site, filtered to fast, balanced or slow markets and sorted by how
 * fast homes like it are selling.
 *
 *     [fsbo_market_speed]         the page: heading, speed buttons, price slider, sort and the grid
 *     [fsbo_market_speed_button]  a button to that page with live counts; prints nothing until the page is published
 *
 * The speed is the one each home's page already shows: the market label and months of supply in its stored analysis.
 * A home without an analysis (an owner listing) takes the whole-ZIP figure from another home in the same ZIP. The
 * owner's private analysis is never used. A home with neither is listed last and only under "All".
 *
 * Works without script: the buttons are links and the sort is a form. assets/market-speed.js swaps the results in place.
 *
 * @package FSBO
 */

namespace FSBO;

defined( 'ABSPATH' ) || exit;

final class Market_Speed {

	const PAGE   = 'market_speed';
	const SPEEDS = array( 'fast', 'balanced', 'slow' );
	const SORTS  = array( 'fast', 'slow', 'new' );

	public static function hooks() {
		add_shortcode( 'fsbo_market_speed', array( __CLASS__, 'render' ) );
		add_shortcode( 'fsbo_market_speed_button', array( __CLASS__, 'render_button' ) );
		add_action( 'init', array( __CLASS__, 'register_assets' ) );
		// A new analysis changes a home's speed without touching its price or status.
		add_action( 'added_post_meta', array( __CLASS__, 'on_meta' ), 10, 3 );
		add_action( 'updated_post_meta', array( __CLASS__, 'on_meta' ), 10, 3 );
	}

	public static function register_assets() {
		wp_register_script( 'fsbo-market-speed', plugins_url( 'assets/market-speed.js', PLUGIN_FILE ), array(), VERSION, array( 'in_footer' => true ) );
	}

	/** @return array Page option suffix => title, slug and content, for Lifecycle::pages(). */
	public static function pages() {
		return array(
			self::PAGE => array( __( 'Homes by Market Speed', 'dos-fsbo-core' ), 'homes-by-market-speed', '[fsbo_market_speed]' ),
		);
	}

	public static function on_meta( $meta_id, $post_id, $key ) {
		if ( Zillow::CMA_META === $key ) {
			Public_Pages::bump_price_stops();
		}
	}

	/* ---------- Each home's speed ---------- */

	/** fast (under 3 months of supply), balanced (3 to 6) or slow (over 6): the same cut-offs as the meter on a home's page. */
	public static function zone( $months ) {
		return $months < 3 ? 'fast' : ( $months <= 6 ? 'balanced' : 'slow' );
	}

	/**
	 * A home's speed from its stored analysis.
	 *
	 * @return array|null zone, months (float or null), zip (false: from homes like this one).
	 */
	public static function from_cma( $cma ) {
		$speed = is_array( $cma ) && isset( $cma['speed'] ) && is_array( $cma['speed'] ) ? $cma['speed'] : array();
		$known = isset( $speed['monthsOfSupply'] ) && is_numeric( $speed['monthsOfSupply'] );
		$label = isset( $speed['label'] ) && in_array( $speed['label'], self::SPEEDS, true ) ? $speed['label'] : '';
		if ( ! $known && '' === $label ) {
			return null;
		}
		$months = $known ? (float) $speed['monthsOfSupply'] : null;
		return array(
			'zone'   => '' !== $label ? $label : self::zone( $months ),
			'months' => $months,
			'zip'    => false,
		);
	}

	/** Months of supply across the home's whole ZIP, from its analysis, or null. */
	private static function zip_months( $cma ) {
		return is_array( $cma ) && isset( $cma['speed']['zip']['monthsOfSupply'] ) && is_numeric( $cma['speed']['zip']['monthsOfSupply'] ) ? (float) $cma['speed']['zip']['monthsOfSupply'] : null;
	}

	/**
	 * Speeds for a set of homes.
	 *
	 * @param array $homes Post ID => array( cma (array or null), zip ).
	 * @return array Post ID => speed (see from_cma); homes with no known speed are left out.
	 */
	public static function speeds( array $homes ) {
		$zips = array();
		foreach ( $homes as $home ) {
			$months = self::zip_months( $home[0] );
			if ( null !== $months && '' !== (string) $home[1] && ! isset( $zips[ (string) $home[1] ] ) ) {
				$zips[ (string) $home[1] ] = $months;
			}
		}
		$out = array();
		foreach ( $homes as $id => $home ) {
			$speed = self::from_cma( $home[0] );
			if ( ! $speed && isset( $zips[ (string) $home[1] ] ) ) {
				$months = $zips[ (string) $home[1] ];
				$speed  = array(
					'zone'   => self::zone( $months ),
					'months' => $months,
					'zip'    => true,
				);
			}
			if ( $speed ) {
				$out[ $id ] = $speed;
			}
		}
		return $out;
	}

	private static function query_ids( array $args ) {
		$args['posts_per_page'] = -1;
		$args['fields']         = 'ids';
		$args['no_found_rows']  = true;
		return array_map( 'intval', ( new \WP_Query( $args ) )->posts );
	}

	/** Speeds of every home the public can see, cached until a home or an analysis changes (an hour at most). */
	public static function all() {
		$key    = 'fsbo_speeds_' . md5( (int) get_option( 'fsbo_price_stops_gen', 0 ) . '|' . (int) Zillow::enabled() );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$ids = self::query_ids( Public_Pages::grid_args( '' ) );
		update_meta_cache( 'post', $ids );
		$homes = array();
		foreach ( $ids as $id ) {
			$homes[ $id ] = array( Zillow::cma( $id ), (string) Repository::get_field( $id, 'zip' ) );
		}
		$speeds = self::speeds( $homes );
		set_transient( $key, $speeds, HOUR_IN_SECONDS );
		return $speeds;
	}

	/* ---------- The list ---------- */

	/**
	 * Filter and sort homes by speed. Homes with no known speed come last; equal ones keep the order they came in.
	 *
	 * @param int[]  $ids    In the site's own order (owner listings first, then newest).
	 * @param array  $speeds See speeds().
	 * @param string $speed  fast, balanced, slow, or '' for all.
	 * @param string $sort   fast, slow or new.
	 */
	public static function arrange( array $ids, array $speeds, $speed, $sort ) {
		if ( '' !== $speed ) {
			$ids = array_filter(
				$ids,
				static function ( $id ) use ( $speeds, $speed ) {
					return isset( $speeds[ $id ] ) && $speed === $speeds[ $id ]['zone'];
				}
			);
		}
		$ids = array_values( $ids );
		if ( 'new' === $sort ) {
			return $ids;
		}
		$rank = array_flip( self::SPEEDS );
		$keys = array();
		foreach ( $ids as $at => $id ) {
			if ( ! isset( $speeds[ $id ] ) ) {
				$keys[ $id ] = array( 1, 0, 0, $at );
				continue;
			}
			$sign   = 'slow' === $sort ? -1 : 1;
			$months = $speeds[ $id ]['months'];
			// By label first, so a sorted list never mixes fast, balanced and slow; then by months.
			$keys[ $id ] = array( 0, $sign * $rank[ $speeds[ $id ]['zone'] ], $sign * ( null === $months ? 0 : $months ), $at );
		}
		usort(
			$ids,
			static function ( $a, $b ) use ( $keys ) {
				return $keys[ $a ] <=> $keys[ $b ];
			}
		);
		return $ids;
	}

	public static function clean_speed( $value ) {
		return in_array( $value, self::SPEEDS, true ) ? $value : '';
	}

	public static function clean_sort( $value ) {
		return in_array( $value, self::SORTS, true ) ? $value : 'fast';
	}

	/** Homes in a price range, in the site's own order. */
	private static function priced_ids( $min, $max ) {
		$args = Public_Pages::grid_args( '' );
		list( $min, $max ) = Public_Pages::price_bounds( Public_Pages::stops_for( $args, '' ), $min, $max );
		return self::query_ids( Public_Pages::with_price( $args, $min, $max ) );
	}

	/** The page's list, across all its pages. The previous and next links on a home's page (Browse) use it too. */
	public static function ids( $speed, $sort, $min, $max ) {
		return self::arrange( self::priced_ids( $min, $max ), self::all(), self::clean_speed( $speed ), self::clean_sort( $sort ) );
	}

	/** How many of these homes are in each kind of market, plus "all" and "unknown". */
	public static function counts( array $ids, array $speeds ) {
		$counts = array( 'all' => count( $ids ), 'fast' => 0, 'balanced' => 0, 'slow' => 0, 'unknown' => 0 );
		foreach ( $ids as $id ) {
			++$counts[ isset( $speeds[ $id ] ) ? $speeds[ $id ]['zone'] : 'unknown' ];
		}
		return $counts;
	}

	/* ---------- Output ---------- */

	private static function homes_text( $n ) {
		/* translators: %s: number of homes. */
		return sprintf( _n( '%s home', '%s homes', $n, 'dos-fsbo-core' ), number_format_i18n( $n ) );
	}

	/** The line on a card: the market label and the months of supply behind it. */
	private static function card_html( $speed ) {
		if ( ! $speed ) {
			return '<span class="fsbo-card-speed"><span class="fsbo-card-supply">' . esc_html__( 'Not enough nearby sales to tell', 'dos-fsbo-core' ) . '</span></span>';
		}
		$pills = array(
			'fast'     => __( 'Fast market', 'dos-fsbo-core' ),
			'balanced' => __( 'Balanced market', 'dos-fsbo-core' ),
			'slow'     => __( 'Slow market', 'dos-fsbo-core' ),
		);
		$text  = '';
		if ( null !== $speed['months'] ) {
			$shown = round( $speed['months'], 1 );
			$text  = $shown < 1
				? __( 'Under 1 month of supply', 'dos-fsbo-core' )
				/* translators: %s: months of supply, e.g. 2.4. */
				: sprintf( _n( '%s month of supply', '%s months of supply', 1.0 === $shown ? 1 : 2, 'dos-fsbo-core' ), (string) $shown );
			if ( $speed['zip'] ) {
				/* translators: %s: e.g. "2.4 months of supply". */
				$text = sprintf( __( '%s in this ZIP', 'dos-fsbo-core' ), $text );
			}
		}
		return '<span class="fsbo-card-speed"><span class="fsbo-speed-pill fsbo-speed-pill--' . esc_attr( $speed['zone'] ) . '">' . esc_html( $pills[ $speed['zone'] ] ) . '</span>'
			. ( '' !== $text ? '<span class="fsbo-card-supply">' . esc_html( $text ) . '</span>' : '' ) . '</span>';
	}

	private static function tabs_html( $url, array $query, array $counts, $speed ) {
		$tabs = array(
			''         => array( __( 'All homes', 'dos-fsbo-core' ), __( 'every market', 'dos-fsbo-core' ), $counts['all'] ),
			'fast'     => array( __( 'Fast', 'dos-fsbo-core' ), __( 'under 3 months', 'dos-fsbo-core' ), $counts['fast'] ),
			'balanced' => array( __( 'Balanced', 'dos-fsbo-core' ), __( '3–6 months', 'dos-fsbo-core' ), $counts['balanced'] ),
			'slow'     => array( __( 'Slow', 'dos-fsbo-core' ), __( 'over 6 months', 'dos-fsbo-core' ), $counts['slow'] ),
		);
		$html = '<nav class="fsbo-speedtabs" data-fsbo-live="tabs" aria-label="' . esc_attr__( 'Filter by market speed', 'dos-fsbo-core' ) . '">';
		foreach ( $tabs as $key => $tab ) {
			$link  = add_query_arg( array_filter( array_merge( $query, array( 'fsbo_speed' => $key ) ) ), $url );
			$html .= '<a id="fsbo-speedtab-' . esc_attr( '' === $key ? 'all' : $key ) . '" class="fsbo-speedtab fsbo-speedtab--' . esc_attr( '' === $key ? 'all' : $key ) . '" href="' . esc_url( $link ) . '" rel="nofollow"' . ( $key === $speed ? ' aria-current="true"' : '' ) . '>'
				. '<strong>' . esc_html( $tab[0] ) . '</strong> <span class="fsbo-speedtab-range">' . esc_html( $tab[1] ) . '</span> <span class="fsbo-speedtab-count">' . esc_html( self::homes_text( $tab[2] ) ) . '</span></a>';
		}
		return $html . '</nav>';
	}

	private static function bar_html( $url, array $query, $speed, $sort ) {
		$said  = array(
			''         => __( 'Months of supply is how long it would take to sell every similar home now for sale nearby. Fewer months means a faster market.', 'dos-fsbo-core' ),
			'fast'     => __( 'Under 3 months of supply. Homes like these are selling quickly for how many are on the market.', 'dos-fsbo-core' ),
			'balanced' => __( '3 to 6 months of supply. Homes like these are selling at a steady pace, neither rushed nor stalled.', 'dos-fsbo-core' ),
			'slow'     => __( 'Over 6 months of supply. Homes like these have a lot of competition for buyers, so they tend to take longer to sell.', 'dos-fsbo-core' ),
		);
		$names = array(
			'fast' => __( 'Fastest markets first', 'dos-fsbo-core' ),
			'slow' => __( 'Slowest markets first', 'dos-fsbo-core' ),
			'new'  => __( 'Newest first', 'dos-fsbo-core' ),
		);
		$html  = '<div class="fsbo-speedbar" data-fsbo-live="bar" data-speed="' . esc_attr( $speed ) . '" data-sort="' . esc_attr( $sort ) . '"><p>' . esc_html( $said[ $speed ] ) . '</p>';
		$html .= '<form class="fsbo-speedsort" method="get" action="' . esc_url( $url ) . '">';
		// A GET form drops the address's own query, so carry it (sites without pretty links need it).
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $own );
		foreach ( array_filter( array_merge( $own, $query, array( 'fsbo_speed' => $speed, 'fsbo_sort' => null ) ) ) as $name => $value ) {
			$html .= '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
		}
		$html .= '<label for="fsbo-speedsort">' . esc_html__( 'Sort by', 'dos-fsbo-core' ) . '</label> <select id="fsbo-speedsort" name="fsbo_sort">';
		foreach ( $names as $key => $name ) {
			$html .= '<option value="' . esc_attr( $key ) . '"' . selected( $key, $sort, false ) . '>' . esc_html( $name ) . '</option>';
		}
		return $html . '</select><noscript><button type="submit">' . esc_html__( 'Sort', 'dos-fsbo-core' ) . '</button></noscript></form></div>';
	}

	public static function render( $atts ) {
		$atts = shortcode_atts( array( 'per_page' => 24 ), $atts, 'fsbo_market_speed' );
		wp_enqueue_style( 'fsbo-listings' );
		wp_enqueue_script( 'fsbo-browse' );
		wp_enqueue_script( 'fsbo-market-speed' );

		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$get   = static function ( $name ) {
			return isset( $_GET[ $name ] ) && is_string( $_GET[ $name ] ) ? sanitize_key( wp_unslash( $_GET[ $name ] ) ) : '';
		};
		$paged = isset( $_GET['fsbo_page'] ) ? max( 1, absint( $_GET['fsbo_page'] ) ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$speed = self::clean_speed( $get( 'fsbo_speed' ) );
		$sort  = self::clean_sort( $get( 'fsbo_sort' ) );
		$stops = Public_Pages::stops_for( Public_Pages::grid_args( '' ), '' );
		list( $min, $max ) = Public_Pages::price_bounds( $stops, absint( $get( 'fsbo_min' ) ), absint( $get( 'fsbo_max' ) ) );

		$speeds = self::all();
		$priced = self::priced_ids( (int) $min, (int) $max );
		$counts = self::counts( $priced, $speeds );
		$ids    = self::arrange( $priced, $speeds, $speed, $sort );
		$per    = max( 1, min( 48, (int) $atts['per_page'] ) );
		$pages  = (int) ceil( count( $ids ) / $per );
		$paged  = min( $paged, max( 1, $pages ) );
		$url    = is_singular() ? get_permalink() : home_url( '/' );
		$query  = array_filter(
			array(
				'fsbo_sort' => 'fast' === $sort ? null : $sort,
				'fsbo_min'  => $min,
				'fsbo_max'  => $max,
			)
		);

		$area = trim( (string) get_option( 'fsbo_service_area_name', '' ) );
		$html = Heroes::band(
			'account',
			'h1',
			/* translators: %s: the site's area, e.g. "Orange County". */
			'' !== $area ? sprintf( __( '%s Homes for Sale by Owner, by Market Speed', 'dos-fsbo-core' ), $area ) : __( 'Homes for Sale by Owner, by Market Speed', 'dos-fsbo-core' ),
			__( 'See which homes are in fast, balanced and slow markets, and sort the whole list by how quickly homes like them are selling.', 'dos-fsbo-core' )
		);

		$html .= '<div class="fsbo-listings fsbo-speedpage" data-fsbo-grid="speed" data-fsbo-city="">';
		$html .= self::tabs_html( $url, $query, $counts, $speed );
		if ( $stops ) {
			wp_enqueue_script( 'fsbo-price-filter' );
			$html .= Public_Pages::price_filter_html( $stops, $min, $max, count( $ids ) );
		}
		$html .= self::bar_html( $url, $query, $speed, $sort );
		$html .= '<div class="fsbo-results">';
		if ( ! $ids ) {
			$html .= '<p class="fsbo-empty">' . esc_html( null !== $min || null !== $max || '' !== $speed ? __( 'No homes match. Try another market speed or a wider price range.', 'dos-fsbo-core' ) : __( 'No homes are listed here right now. Check back soon.', 'dos-fsbo-core' ) ) . '</p>';
		} else {
			$show = array_slice( $ids, ( $paged - 1 ) * $per, $per );
			_prime_post_caches( $show );
			$html .= '<ul class="fsbo-grid">';
			foreach ( $show as $id ) {
				$html .= Public_Pages::card( get_post( $id ), self::card_html( isset( $speeds[ $id ] ) ? $speeds[ $id ] : null ) );
			}
			$html .= '</ul>' . Public_Pages::pager_html( add_query_arg( array_filter( array_merge( $query, array( 'fsbo_speed' => $speed ) ) ), $url ), $paged, $pages );
			if ( '' === $speed && $counts['unknown'] ) {
				/* translators: %d: number of homes. */
				$html .= '<p class="fsbo-speednote">' . esc_html( sprintf( _n( "%d home has no speed yet, because we don't have enough nearby sales to tell. It is only listed under All homes.", "%d homes have no speed yet, because we don't have enough nearby sales to tell. They are only listed under All homes.", $counts['unknown'], 'dos-fsbo-core' ), $counts['unknown'] ) ) . '</p>';
			}
		}
		$html .= '</div>';
		$html .= '<div class="fsbo-speedhow"><h2>' . esc_html__( 'How we measure market speed', 'dos-fsbo-core' ) . '</h2><p>'
			. esc_html__( 'We use months of supply: how long it would take to sell every similar home now for sale nearby, at the pace homes have sold over the last 4 months. Under 3 months is a fast market, 3 to 6 is balanced and over 6 is slow. Each figure compares homes like that one, so two homes in the same ZIP can be in different markets.', 'dos-fsbo-core' )
			. '</p><p>' . esc_html__( "It describes the area's recent sales. It doesn't predict how fast a particular home will sell.", 'dos-fsbo-core' ) . '</p></div>';
		return $html . '</div>';
	}

	/** The button to the page, for the home page. */
	public static function render_button() {
		$page = (int) get_option( 'fsbo_page_' . self::PAGE );
		if ( ! $page || 'publish' !== get_post_status( $page ) ) {
			return '';
		}
		$counts = self::counts( self::priced_ids( 0, 0 ), self::all() );
		if ( $counts['all'] === $counts['unknown'] ) {
			return '';
		}
		wp_enqueue_style( 'fsbo-listings' );
		/* translators: 1, 2, 3: number of homes. */
		$text = sprintf( __( '%1$s in fast markets, %2$s in balanced, %3$s in slow', 'dos-fsbo-core' ), number_format_i18n( $counts['fast'] ), number_format_i18n( $counts['balanced'] ), number_format_i18n( $counts['slow'] ) );
		return '<div class="fsbo-speedcta"><a href="' . esc_url( get_permalink( $page ) ) . '">'
			. '<svg viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4.5 18.5a9 9 0 1 1 15 0M12 14l4-5"/><circle cx="12" cy="14" r="1.5"/></svg>'
			. '<span class="fsbo-speedcta-text"><strong>' . esc_html__( 'Browse homes by market speed', 'dos-fsbo-core' ) . '</strong> <span>' . esc_html( $text ) . '</span></span>'
			. ' <span class="fsbo-speedcta-go">' . esc_html__( 'See the list', 'dos-fsbo-core' ) . '</span></a></div>';
	}
}
