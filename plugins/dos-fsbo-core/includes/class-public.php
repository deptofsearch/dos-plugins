<?php
/**
 * Public output: the single listing page, the [fsbo_listings] city grid, the
 * redirect for listings that are no longer visible, structured data and og:image.
 *
 * Output is theme-agnostic: shortcodes and the_content filters, no templates.
 *
 * @package FSBO
 */

namespace FSBO;

defined( 'ABSPATH' ) || exit;

final class Public_Pages {

	public static function hooks() {
		add_shortcode( 'fsbo_listings', array( __CLASS__, 'render_grid' ) );
		add_filter( 'the_content', array( __CLASS__, 'single_content' ), 20 );
		add_action( 'wp_head', array( __CLASS__, 'head_tags' ), 5 );
		add_action( 'template_redirect', array( __CLASS__, 'redirect_hidden' ), 1 );
		add_action( 'template_redirect', array( __CLASS__, 'noindex_filtered' ) );
		add_action( 'init', array( __CLASS__, 'register_assets' ) );
		add_action( 'fsbo_listing_visibility_changed', array( __CLASS__, 'bump_price_stops' ) );
		add_filter( 'body_class', array( __CLASS__, 'full_width_body' ) );
		// Some themes (Themify's on-the-fly image sizes) hand back root-relative image URLs. Cards
		// don't mind, but og:image, JSON-LD and SEO plugins need absolute ones. Runs last.
		add_filter( 'wp_get_attachment_image_src', array( __CLASS__, 'absolute_image_src' ), PHP_INT_MAX );

		// Listings show no author: the byline would name the seller and link to an author page.
		add_filter( 'the_author', array( __CLASS__, 'hide_author_name' ) );
		add_filter( 'get_the_author_display_name', array( __CLASS__, 'hide_author_name' ) );
		add_filter( 'author_link', array( __CLASS__, 'hide_author_link' ) );
		add_filter( 'render_block', array( __CLASS__, 'hide_author_block' ), 10, 2 );
	}

	/**
	 * A listing page uses the full content width: the theme's sidebar class becomes "sidebar-none"
	 * (Themify sizes the content column from it) and listings.css hides the sidebar itself.
	 */
	public static function full_width_body( $classes ) {
		if ( ! is_singular( Data_Model::POST_TYPE ) ) {
			return $classes;
		}
		$classes   = array_values( array_diff( $classes, array( 'sidebar1', 'sidebar2', 'sidebar-left', 'sidebar1 sidebar-left' ) ) );
		$classes[] = 'sidebar-none';
		$classes[] = 'fsbo-full-width';
		return $classes;
	}

	/** The listing's location: an embedded map of the address and a link to open it in Google Maps. */
	private static function map_html( $addr ) {
		if ( '' === trim( $addr ) ) {
			return '';
		}
		$embed = 'https://www.google.com/maps?q=' . rawurlencode( $addr ) . '&z=15&output=embed';
		$open  = 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode( $addr );
		$html  = '<div class="fsbo-section fsbo-location"><h2>' . esc_html__( 'Location', 'dos-fsbo-core' ) . '</h2>';
		$html .= '<div class="fsbo-map"><iframe src="' . esc_url( $embed ) . '" title="' . esc_attr( sprintf( /* translators: %s: address. */ __( 'Map of %s', 'dos-fsbo-core' ), $addr ) ) . '" loading="lazy" referrerpolicy="no-referrer-when-downgrade" allowfullscreen></iframe></div>';
		$html .= '<p class="fsbo-map-link"><a href="' . esc_url( $open ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Open in Google Maps', 'dos-fsbo-core' ) . '</a></p></div>';
		return $html;
	}

	private static function is_listing_context() {
		return Data_Model::POST_TYPE === get_post_type();
	}

	public static function hide_author_name( $name ) {
		return self::is_listing_context() ? '' : $name;
	}

	public static function hide_author_link( $link ) {
		return self::is_listing_context() ? home_url( '/' ) : $link;
	}

	public static function hide_author_block( $content, $block ) {
		if ( ! empty( $block['blockName'] ) && 0 === strpos( $block['blockName'], 'core/post-author' ) && self::is_listing_context() ) {
			return '';
		}
		return $content;
	}

	/* ---------- Helpers ---------- */

	public static function format_price( $price ) {
		return '' === $price || null === $price ? '' : '$' . number_format_i18n( (int) $price );
	}

	/** "3 bd · 2 ba · 1,800 sq ft" from whatever is filled in. */
	public static function facts_line( $post_id ) {
		$parts = array();
		$beds  = Repository::get_field( $post_id, 'beds' );
		if ( '' !== $beds ) {
			$parts[] = sprintf( /* translators: %s: bedrooms. */ __( '%s bd', 'dos-fsbo-core' ), self::number( $beds ) );
		}
		$baths = Repository::get_field( $post_id, 'baths' );
		if ( '' !== $baths ) {
			$parts[] = sprintf( /* translators: %s: bathrooms. */ __( '%s ba', 'dos-fsbo-core' ), self::number( $baths ) );
		}
		$sqft = Repository::get_field( $post_id, 'sqft' );
		if ( '' !== $sqft ) {
			$parts[] = sprintf( /* translators: %s: square feet. */ __( '%s sq ft', 'dos-fsbo-core' ), number_format_i18n( (int) $sqft ) );
		}
		return implode( ' · ', $parts );
	}

	public static function number( $value ) {
		return rtrim( rtrim( number_format( (float) $value, 1, '.', '' ), '0' ), '.' );
	}

	private static function badge( $post ) {
		return Data_Model::ST_CONTRACT === $post->post_status
			? '<span class="fsbo-badge">' . esc_html__( 'Under contract', 'dos-fsbo-core' ) . '</span>'
			: '';
	}

	/**
	 * Card images: native lazy loading, and Themify's opt-out (data-tf-not-load). Themify's own lazy loader only
	 * prepares images present at page load, so cards the price filter swaps in showed blank; and with full URLs it
	 * costs ~0.2 s of render per image.
	 */
	public static function card_img_attrs() {
		return array( 'loading' => 'lazy', 'data-tf-not-load' => '1' );
	}

	private static function photo_img( $attachment_id, $size, $alt, array $extra = array() ) {
		if ( Photos::is_placeholder( $attachment_id ) ) {
			$alt = __( 'Photos coming soon', 'dos-fsbo-core' );
		}
		return wp_get_attachment_image( $attachment_id, $size, false, array_merge( array( 'alt' => $alt ), $extra ) );
	}

	/* ---------- City grid ---------- */

	/** Default price steps for the grid's range slider; filterable. */
	const PRICE_LADDER = array( 0, 100000, 150000, 200000, 250000, 300000, 350000, 400000, 450000, 500000, 600000, 700000, 800000, 900000, 1000000, 1250000, 1500000, 2000000, 2500000, 3000000, 4000000, 5000000, 7500000, 10000000 );

	/**
	 * Price steps for the slider: the ladder trimmed to the span of the prices in this grid's context. Prices
	 * are skewed, so the slider moves between steps rather than dollars. Empty when there is too little spread
	 * to be worth filtering (fewer than 3 steps).
	 */
	public static function price_stops( array $prices ) {
		$prices = array_filter( $prices, 'is_numeric' );
		if ( count( $prices ) < 2 ) {
			return array();
		}
		$ladder = apply_filters( 'fsbo_price_filter_stops', self::PRICE_LADDER );
		$ladder = array_values( array_unique( array_map( 'intval', (array) $ladder ) ) );
		sort( $ladder );
		$low  = (int) min( $prices );
		$high = (int) max( $prices );
		// The first step is the lowest-priced home itself (Department of Search LLC, 2026-12-01), then the ladder's round
		// steps above it, ending at the first step at or above the highest price.
		$stops = array( $low );
		$top   = null;
		foreach ( $ladder as $step ) {
			if ( $step > $low && $step < $high ) {
				$stops[] = $step;
			} elseif ( $step >= $high && null === $top && $step > $low ) {
				$top = $step;
			}
		}
		$stops[] = null === $top ? $high : $top;
		$stops   = array_values( array_unique( $stops ) );
		return count( $stops ) >= 3 ? $stops : array();
	}

	/** Bump the version the stops cache is keyed on (a listing went live or left, or its price changed). */
	public static function bump_price_stops() {
		update_option( 'fsbo_price_stops_gen', (int) get_option( 'fsbo_price_stops_gen', 0 ) + 1, false );
	}

	/**
	 * The slider's steps for one grid context (a city term, or the whole site): from the prices of every live,
	 * visible listing there, not just this page's. Cached for 10 minutes per context.
	 *
	 * @param array $base_args WP_Query args of the grid without paging or price bounds.
	 * @param string $slug     City slug or ''.
	 */
	public static function stops_for( array $base_args, $slug ) {
		$key    = 'fsbo_pstops_' . md5( (int) get_option( 'fsbo_price_stops_gen', 0 ) . '|' . $slug . '|' . (int) Zillow::enabled() . '|' . wp_json_encode( apply_filters( 'fsbo_price_filter_stops', self::PRICE_LADDER ) ) );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$args = array_merge(
			$base_args,
			array(
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'orderby'        => 'none',
				'paged'          => 1,
			)
		);
		$ids = get_posts( $args );
		update_meta_cache( 'post', $ids );
		$prices = array();
		foreach ( $ids as $id ) {
			$price = get_post_meta( $id, Fields::meta_key( 'price' ), true );
			if ( is_numeric( $price ) && (int) $price > 0 ) {
				$prices[] = (int) $price;
			}
		}
		$stops = self::price_stops( $prices );
		set_transient( $key, $stops, 10 * MINUTE_IN_SECONDS );
		return $stops;
	}

	/** The asked-for bounds that are valid for these stops: array( min|null, max|null ). 0 means none asked for. */
	public static function price_bounds( array $stops, $min, $max ) {
		if ( ! $stops ) {
			return array( null, null );
		}
		// The lowest step means "no minimum" and the highest "no maximum", so neither is a real bound.
		$last = count( $stops ) - 1;
		$min  = $min && in_array( $min, array_slice( $stops, 1 ), true ) ? $min : null;
		$max  = $max && in_array( $max, array_slice( $stops, 0, $last ), true ) ? $max : null;
		if ( null !== $min && null !== $max && $min >= $max ) {
			return array( null, null );
		}
		return array( $min, $max );
	}

	/** Search engines index the clean grid, not every slider position. */
	public static function noindex_filtered() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['fsbo_min'] ) || isset( $_GET['fsbo_max'] ) || isset( $_GET['fsbo_speed'] ) || isset( $_GET['fsbo_sort'] ) ) {
			add_filter(
				'wp_robots',
				static function ( $robots ) {
					$robots['noindex'] = true;
					$robots['follow']  = true;
					return $robots;
				}
			);
		}
	}

	public static function register_assets() {
		wp_register_script( 'fsbo-price-filter', plugins_url( 'assets/price-filter.js', PLUGIN_FILE ), array(), VERSION, array( 'in_footer' => true ) );
	}

	/**
	 * A two-handle price range slider above the grid. Rendered hidden: price-filter.js reveals it and reloads the
	 * grid from the server when a handle is released (the grid is paged on the server, so filtering can't happen in
	 * the browser). The lowest step means "no minimum" and the highest "no maximum".
	 */
	public static function price_filter_html( array $stops, $min, $max, $found ) {
		$last = count( $stops ) - 1;
		$lo   = null === $min ? 0 : (int) array_search( $min, $stops, true );
		$hi   = null === $max ? $last : (int) array_search( $max, $stops, true );
		$html = sprintf(
			'<div class="fsbo-filter" hidden data-stops="%1$s" data-lo="%2$d" data-hi="%3$d" data-label-any="%4$s" data-label-min="%5$s" data-label-max="%6$s" data-label-range="%7$s" data-label-loading="%8$s">',
			esc_attr( wp_json_encode( $stops ) ),
			$lo,
			$hi,
			esc_attr__( 'Any price', 'dos-fsbo-core' ),
			/* translators: %s: minimum price, e.g. $300K */
			esc_attr__( '%s and up', 'dos-fsbo-core' ),
			/* translators: %s: maximum price, e.g. $500K */
			esc_attr__( 'Up to %s', 'dos-fsbo-core' ),
			/* translators: 1: minimum price, 2: maximum price */
			esc_attr__( '%1$s – %2$s', 'dos-fsbo-core' ),
			esc_attr__( 'Loading…', 'dos-fsbo-core' )
		);
		$html .= '<div class="fsbo-filter-head"><span class="fsbo-filter-label">' . esc_html__( 'Price', 'dos-fsbo-core' ) . '</span> <output class="fsbo-filter-value" aria-live="polite"></output>'
			/* translators: %s: number of homes. */
			. ' <span class="fsbo-filter-count">' . esc_html( sprintf( _n( '%s home', '%s homes', $found, 'dos-fsbo-core' ), number_format_i18n( $found ) ) ) . '</span></div>';
		$html .= sprintf(
			'<div class="fsbo-range"><input type="range" class="fsbo-range-min" min="0" max="%1$d" step="1" value="%2$d" aria-label="%3$s"><input type="range" class="fsbo-range-max" min="0" max="%1$d" step="1" value="%4$d" aria-label="%5$s"></div>',
			$last,
			$lo,
			esc_attr__( 'Minimum price', 'dos-fsbo-core' ),
			$hi,
			esc_attr__( 'Maximum price', 'dos-fsbo-core' )
		);
		return $html . '</div>';
	}

	/**
	 * WP_Query args for a grid's homes, in the order the grid shows them, without paging or price bounds.
	 * The previous and next links on a home's page (Browse) use the same args, so both always agree.
	 *
	 * @param string $slug City slug, or '' for the whole site.
	 */
	public static function grid_args( $slug ) {
		$args = array(
			'post_type'   => Data_Model::POST_TYPE,
			'post_status' => Data_Model::live_statuses(),
			// Owner listings first, then Zillow homes (left out here when the switch is off); each group newest first.
			'meta_query'  => Zillow::grid_meta_query(), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			'orderby'     => array(
				'src'  => 'ASC',
				'date' => 'DESC',
				// Imported homes can share a date; without a tie-breaker their order could change between pages.
				'ID'   => 'DESC',
			),
		);
		// Zillow homes that are switched off, or whose city has enough owner listings, stay out of the query so paging stays right.
		$hidden = Zillow::enabled() ? Zillow::hidden_ids() : array();
		if ( $hidden ) {
			$args['post__not_in'] = $hidden; // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in
		}
		if ( '' !== $slug ) {
			$args['tax_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
				array(
					'taxonomy' => Data_Model::TAXONOMY,
					'field'    => 'slug',
					'terms'    => $slug,
				),
			);
		}
		return $args;
	}

	/** Grid args narrowed to a price range (null = no bound). */
	public static function with_price( array $args, $min, $max ) {
		if ( null === $min && null === $max ) {
			return $args;
		}
		$args['meta_query']['relation'] = 'AND';
		if ( null !== $min ) {
			$args['meta_query']['pmin'] = array( 'key' => Fields::meta_key( 'price' ), 'value' => $min, 'type' => 'NUMERIC', 'compare' => '>=' );
		}
		if ( null !== $max ) {
			$args['meta_query']['pmax'] = array( 'key' => Fields::meta_key( 'price' ), 'value' => $max, 'type' => 'NUMERIC', 'compare' => '<=' );
		}
		return $args;
	}

	public static function render_grid( $atts ) {
		static $grid_index = -1;
		++$grid_index;
		$atts = shortcode_atts(
			array(
				'city'         => '',
				'per_page'     => 12,
				// "swipe": on narrow screens the cards become one swipeable row (the home page).
				'layout'       => '',
				// "0" hides the price slider.
				'price_filter' => '',
			),
			$atts,
			'fsbo_listings'
		);
		wp_enqueue_style( 'fsbo-listings' );
		wp_enqueue_script( 'fsbo-browse' );

		$per_page = max( 1, min( 48, (int) $atts['per_page'] ) );
		$paged    = isset( $_GET['fsbo_page'] ) ? max( 1, absint( $_GET['fsbo_page'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		$slug = sanitize_title( (string) $atts['city'] );
		if ( '' === $slug && is_singular() ) {
			$terms = wp_get_object_terms( get_the_ID(), Data_Model::TAXONOMY );
			if ( ! is_wp_error( $terms ) && $terms ) {
				$slug = $terms[0]->slug;
			}
		}
		$args = array_merge(
			self::grid_args( $slug ),
			array(
				'posts_per_page' => $per_page,
				'paged'          => $paged,
			)
		);

		// The price slider: steps from every live, visible listing in this context; the bounds in the URL filter the query.
		$stops = array();
		$min   = null;
		$max   = null;
		if ( '0' !== (string) $atts['price_filter'] ) {
			$stops = self::stops_for( $args, $slug );
			// phpcs:disable WordPress.Security.NonceVerification.Recommended
			list( $min, $max ) = self::price_bounds(
				$stops,
				isset( $_GET['fsbo_min'] ) ? absint( $_GET['fsbo_min'] ) : 0,
				isset( $_GET['fsbo_max'] ) ? absint( $_GET['fsbo_max'] ) : 0
			);
			// phpcs:enable WordPress.Security.NonceVerification.Recommended
			$args = self::with_price( $args, $min, $max );
		}
		$filtered = null !== $min || null !== $max;

		$query = new \WP_Query( $args );
		$html  = '<div class="fsbo-listings" data-fsbo-grid="' . (int) $grid_index . '" data-fsbo-city="' . esc_attr( $slug ) . '">';
		$city  = '' !== $slug ? get_term_by( 'slug', $slug, Data_Model::TAXONOMY ) : false;
		if ( $stops ) {
			wp_enqueue_script( 'fsbo-price-filter' );
			$html .= self::price_filter_html( $stops, $min, $max, (int) $query->found_posts );
		}
		$html .= '<div class="fsbo-results">';
		if ( ! $query->have_posts() ) {
			if ( $filtered ) {
				$text = __( 'No homes in this price range. Try widening it.', 'dos-fsbo-core' );
			} else {
				$text = $city
					/* translators: %s: city or neighborhood name. */
					? sprintf( __( 'No homes are listed for sale by owner in %s right now.', 'dos-fsbo-core' ), $city->name )
					: __( 'No homes are listed here right now. Check back soon.', 'dos-fsbo-core' );
				$text = apply_filters( 'fsbo_empty_text', $text, $slug );
			}
			$html .= '<p class="fsbo-empty">' . esc_html( $text ) . '</p></div>';
			return $html . ( $city ? self::city_ctas( $city ) . Alerts::city_page_form( $city ) : '' ) . '</div>';
		}

		$swipe = 'swipe' === $atts['layout'];
		if ( $swipe && $query->post_count > 1 ) {
			$html .= '<p class="fsbo-swipe-hint">' . esc_html__( 'Swipe to see more homes', 'dos-fsbo-core' ) . ' <span aria-hidden="true">→</span></p>';
		}
		$html .= '<ul class="fsbo-grid' . ( $swipe ? ' fsbo-grid--swipe' : '' ) . '">';
		foreach ( $query->posts as $post ) {
			$html .= self::card( $post );
		}
		$html .= '</ul>';

		$url = remove_query_arg( 'fsbo_page', is_singular() ? get_permalink() : home_url( '/' ) );
		// The slider's bounds travel with every page link.
		$html .= self::pager_html( add_query_arg( array_filter( array( 'fsbo_min' => $min, 'fsbo_max' => $max ), 'is_int' ), $url ), $paged, (int) $query->max_num_pages );
		$html .= '</div>';
		// A city page with no owner listings yet (only Zillow homes) gets the same nudge as an empty one.
		// Decided by the city's live owner listings, not by which cards sit on this page of the grid.
		$owner_counts = $city ? Zillow::owner_counts() : array();
		if ( $city && empty( $owner_counts[ (int) $city->term_id ] ) ) {
			$html .= self::city_ctas( $city );
		}
		// Every city page offers new-home alerts under the grid and the calls to action.
		if ( $city ) {
			$html .= Alerts::city_page_form( $city );
		}
		return $html . '</div>';
	}

	/** Numbered page links under a grid, or '' for a single page. $base is the grid's address with its filters. */
	public static function pager_html( $base, $paged, $pages ) {
		if ( $pages < 2 ) {
			return '';
		}
		$links = paginate_links(
			array(
				'base'      => $base . ( false === strpos( $base, '?' ) ? '?' : '&' ) . 'fsbo_page=%#%',
				'format'    => '',
				'current'   => $paged,
				'total'     => $pages,
				'type'      => 'plain',
				'prev_text' => esc_html__( 'Previous', 'dos-fsbo-core' ),
				'next_text' => esc_html__( 'Next', 'dos-fsbo-core' ),
			)
		);
		return '<nav class="fsbo-pager" aria-label="' . esc_attr__( 'Listings pages', 'dos-fsbo-core' ) . '">' . $links . '</nav>';
	}

	/**
	 * "Selling in <City>?" calls to action for city pages without owner listings: the free home
	 * value (when that tool is on) and listing for free.
	 */
	public static function city_ctas( $city ) {
		$account = Lifecycle::page_url( 'account' );
		$html    = '<div class="fsbo-az-ctas fsbo-city-ctas">';
		if ( Value::enabled() ) {
			$html .= Zillow::cta_card(
				Lifecycle::page_url( 'home_value' ),
				'analysis',
				/* translators: %s: city or neighborhood name. */
				sprintf( __( 'Selling in %s?', 'dos-fsbo-core' ), $city->name ),
				__( 'See what your home is worth and how fast homes like it are selling. Free, no account needed.', 'dos-fsbo-core' ),
				__( 'Get my free home value', 'dos-fsbo-core' )
			);
		}
		$html .= Zillow::cta_card(
			$account,
			'claim',
			Value::enabled()
				? __( 'List your home free', 'dos-fsbo-core' )
				/* translators: %s: city or neighborhood name. */
				: sprintf( __( 'Selling in %s?', 'dos-fsbo-core' ), $city->name ),
			__( 'List it here for free. Every listing is reviewed before it goes live, and buyers message you through the site, so your email and phone number stay private.', 'dos-fsbo-core' ),
			__( 'List it free', 'dos-fsbo-core' )
		);
		return $html . '</div>';
	}

	/** @param string $extra Escaped HTML for the bottom of the card. */
	public static function card( $post, $extra = '' ) {
		$photos = Repository::photo_ids( $post->ID );
		$addr   = Repository::address_text( $post->ID );
		$street = trim( Repository::get_field( $post->ID, 'street' ) . ' ' . Repository::get_field( $post->ID, 'unit' ) );
		$city   = (string) Repository::get_field( $post->ID, 'city' );

		$zillow = Zillow::is_zillow( $post );
		$html   = '<li class="fsbo-card' . ( $zillow ? ' fsbo-card--zillow' : '' ) . '"><a class="fsbo-card-link" href="' . esc_url( get_permalink( $post ) ) . '">';
		if ( $zillow ) {
			// The city's image, never a Zillow photo.
			$html .= Zillow::card_photo_html( $post );
		} else {
			$html .= '<span class="fsbo-card-photo">';
			if ( $photos ) {
				$html .= self::photo_img( $photos[0], 'fsbo_card', sprintf( /* translators: %s: address. */ __( 'Photo 1 of %s', 'dos-fsbo-core' ), $addr ), self::card_img_attrs() );
			}
			$html .= self::badge( $post ) . '</span>';
		}
		$html .= '<span class="fsbo-card-body">';
		$html .= '<span class="fsbo-card-price">' . esc_html( self::format_price( Repository::get_field( $post->ID, 'price' ) ) ) . '</span>';
		$facts = self::facts_line( $post->ID );
		if ( '' !== $facts ) {
			$html .= '<span class="fsbo-card-facts">' . esc_html( $facts ) . '</span>';
		}
		$html .= '<span class="fsbo-card-address">' . esc_html( trim( $street . ( '' !== $city ? ', ' . $city : '' ) ) ) . '</span>';
		$html .= $extra . '</span></a></li>';
		return $html;
	}

	/* ---------- Single listing ---------- */

	public static function single_content( $content ) {
		if ( ! is_singular( Data_Model::POST_TYPE ) || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}
		$post = get_post();
		if ( ! $post || ! in_array( $post->post_status, Data_Model::live_statuses(), true ) ) {
			return $content;
		}
		wp_enqueue_style( 'fsbo-listings' );
		wp_enqueue_script( 'fsbo-listings' );
		// Page views are counted by a beacon from the browser, since cached pages never reach PHP.
		wp_add_inline_script( 'fsbo-listings', 'window.fsboView = ' . wp_json_encode( array( 'id' => (int) $post->ID, 'url' => esc_url_raw( rest_url( Rest::NAMESPACE_V1 . '/listings/' . (int) $post->ID . '/view' ) ) ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ';', 'before' );
		return Browse::wrap( $post, Zillow::is_zillow( $post ) ? Zillow::single_html( $post ) : self::single_html( $post ) );
	}

	private static function single_html( $post ) {
		$id    = $post->ID;
		$addr  = Repository::address_text( $id );
		$price = self::format_price( Repository::get_field( $id, 'price' ) );

		$html = '<div class="fsbo-single">';
		// Photos on the left, price/address/facts on the right on wide screens (stacked on phones),
		// so the photo isn't the whole first screen (Department of Search LLC, 2026-11-13).
		$gallery = self::gallery_html( $post, $addr );
		$html   .= '<div class="fsbo-single-top' . ( '' === $gallery ? ' fsbo-single-top--nophoto' : '' ) . '">';
		$html   .= '' === $gallery ? '' : '<div class="fsbo-single-media">' . $gallery . '</div>';
		$html .= '<div class="fsbo-single-summary">';
		$html .= '<div class="fsbo-single-head"><p class="fsbo-single-price">' . esc_html( $price ) . ' ' . self::badge( $post ) . '</p>';
		$html .= '<p class="fsbo-single-address">' . esc_html( $addr ) . '</p></div>';
		$html .= self::facts_html( $id );
		$html .= self::activity_html( $id );
		$html .= self::zillow_link_html( $id );
		$html .= '<p class="fsbo-single-jump"><a class="fsbo-button fsbo-button-primary" href="#fsbo-contact">' . esc_html__( 'Message the owner', 'dos-fsbo-core' ) . '</a></p>';
		$html .= '</div></div>';

		$description = trim( (string) $post->post_content );
		if ( '' !== $description ) {
			$html .= '<div class="fsbo-section fsbo-description"><h2>' . esc_html__( 'About this home', 'dos-fsbo-core' ) . '</h2>';
			$html .= wp_kses_post( wpautop( esc_html( $description ) ) ) . '</div>';
		}

		$features = Repository::get_field( $id, 'features' );
		if ( is_array( $features ) && $features ) {
			$html .= '<div class="fsbo-section"><h2>' . esc_html__( 'Features', 'dos-fsbo-core' ) . '</h2><ul class="fsbo-features">';
			$details = Repository::get_field( $id, 'feature_details' );
			foreach ( $features as $feature ) {
				$more  = Fields::feature_detail_text( $details, $feature );
				$html .= '<li><span class="fsbo-feature-name">' . esc_html( $feature ) . '</span>' . ( '' !== $more ? ' <span class="fsbo-feature-more">' . esc_html( $more ) . '</span>' : '' ) . '</li>';
			}
			$html .= '</ul></div>';
		}

		$html .= self::map_html( $addr );
		$html .= self::open_houses_html( $id );

		$tour = (string) Repository::get_field( $id, 'virtual_tour_url' );
		if ( '' !== $tour ) {
			$html .= '<p class="fsbo-tour"><a href="' . esc_url( $tour ) . '" target="_blank" rel="noopener noreferrer nofollow">' . esc_html__( 'Take the virtual tour', 'dos-fsbo-core' ) . '</a></p>';
		}


		$html .= '<p class="fsbo-scam" role="note"><strong>' . esc_html__( 'Stay safe.', 'dos-fsbo-core' ) . '</strong> ' . esc_html__( "Never wire money or pay a deposit before you've seen the home in person and verified the owner.", 'dos-fsbo-core' ) . '</p>';

		$html .= self::inquiry_form( $post );
		$html .= self::report_form( $post );
		return $html . '</div>';
	}

	private static function gallery_html( $post, $addr ) {
		$ids = Repository::photo_ids( $post->ID );
		if ( ! $ids ) {
			return '';
		}
		$html = '<div class="fsbo-gallery" data-fsbo-gallery>';
		$main_alt = sprintf( /* translators: 1: photo number, 2: address. */ __( 'Photo %1$d of %2$s', 'dos-fsbo-core' ), 1, $addr );
		$html .= '<div class="fsbo-gallery-main">' . self::photo_img( $ids[0], 'fsbo_gallery', $main_alt, array( 'class' => 'fsbo-gallery-image', 'loading' => 'eager' ) ) . '</div>';

		if ( count( $ids ) > 1 ) {
			$html .= '<ul class="fsbo-gallery-thumbs">';
			foreach ( $ids as $index => $attachment_id ) {
				$large = wp_get_attachment_image_src( $attachment_id, 'fsbo_gallery' );
				if ( ! $large ) {
					continue;
				}
				$alt   = sprintf( /* translators: 1: photo number, 2: address. */ __( 'Photo %1$d of %2$s', 'dos-fsbo-core' ), $index + 1, $addr );
				$html .= '<li><a href="' . esc_url( $large[0] ) . '" data-fsbo-large="' . esc_url( $large[0] ) . '" data-fsbo-alt="' . esc_attr( $alt ) . '"' . ( 0 === $index ? ' aria-current="true"' : '' ) . '>';
				$html .= self::photo_img( $attachment_id, 'thumbnail', $alt, array( 'loading' => 'lazy' ) ) . '</a></li>';
			}
			$html .= '</ul>';
		}
		return $html . '</div>';
	}

	private static function facts_html( $id ) {
		$rows = array();
		$map  = array(
			'beds'          => __( 'Bedrooms', 'dos-fsbo-core' ),
			'baths'         => __( 'Bathrooms', 'dos-fsbo-core' ),
			'sqft'          => __( 'Living area', 'dos-fsbo-core' ),
			'lot_sqft'      => __( 'Lot size', 'dos-fsbo-core' ),
			'year_built'    => __( 'Year built', 'dos-fsbo-core' ),
			'property_type' => __( 'Type', 'dos-fsbo-core' ),
			'hoa_monthly'   => __( 'HOA dues', 'dos-fsbo-core' ),
		);
		foreach ( $map as $name => $label ) {
			$value = Repository::get_field( $id, $name );
			if ( '' === $value || false === $value ) {
				continue;
			}
			switch ( $name ) {
				case 'beds':
				case 'baths':
					$text = self::number( $value );
					break;
				case 'sqft':
				case 'lot_sqft':
					$text = number_format_i18n( (int) $value ) . ' ' . __( 'sq ft', 'dos-fsbo-core' );
					break;
				case 'year_built':
					$text = (string) (int) $value;
					break;
				case 'property_type':
					$types = Fields::PROPERTY_TYPES;
					$text  = isset( $types[ $value ] ) ? $types[ $value ] : $value;
					break;
				default:
					$text = self::format_price( $value ) . ' ' . __( 'per month', 'dos-fsbo-core' );
			}
			$rows[] = '<div><dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $text ) . '</dd></div>';
		}
		return $rows ? '<dl class="fsbo-facts">' . implode( '', $rows ) . '</dl>' : '';
	}

	/**
	 * "Last 14 days: 4 showings · 1 offer", only when the seller turned it on. Counts only: never prices, names or notes.
	 * A part that is 0 is left out, and nothing shows when both are 0.
	 */
	public static function activity_line( $id ) {
		if ( ! Activity::public_on( $id ) ) {
			return '';
		}
		$summary = Activity::summary( $id );
		$parts   = array();
		if ( $summary['showings_14d'] > 0 ) {
			/* translators: %d: number of showings. */
			$parts[] = sprintf( _n( '%d showing', '%d showings', $summary['showings_14d'], 'dos-fsbo-core' ), $summary['showings_14d'] );
		}
		if ( $summary['offers_14d'] > 0 ) {
			/* translators: %d: number of offers. */
			$parts[] = sprintf( _n( '%d offer', '%d offers', $summary['offers_14d'], 'dos-fsbo-core' ), $summary['offers_14d'] );
		}
		return $parts ? __( 'Last 14 days:', 'dos-fsbo-core' ) . ' ' . implode( ' · ', $parts ) : '';
	}

	/** "Also listed on Zillow": a small outbound link under the facts, when the owner listing replaced a Zillow home and the seller hasn't hidden it. */
	private static function zillow_link_html( $id ) {
		$url = Zillow::twin_link( $id );
		if ( '' === $url ) {
			return '';
		}
		return '<p class="fsbo-single-zillow"><a href="' . esc_url( $url ) . '" target="_blank" rel="nofollow noopener">' . esc_html__( 'Also listed on Zillow', 'dos-fsbo-core' ) . ' <span aria-hidden="true">↗</span><span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'dos-fsbo-core' ) . '</span></a></p>';
	}

	private static function activity_html( $id ) {
		$line = self::activity_line( $id );
		return '' === $line ? '' : '<p class="fsbo-single-activity">' . esc_html( $line ) . '</p>';
	}

	private static function open_houses_html( $id ) {
		$rows = Repository::get_field( $id, 'open_houses' );
		$list = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( empty( $row['start_ts'] ) || empty( $row['end_ts'] ) || (int) $row['end_ts'] < time() ) {
				continue;
			}
			$list[] = '<li>' . esc_html( wp_date( 'l, F j', (int) $row['start_ts'] ) . ', ' . wp_date( 'g:i a', (int) $row['start_ts'] ) . ' – ' . wp_date( 'g:i a', (int) $row['end_ts'] ) ) . '</li>';
		}
		return $list ? '<div class="fsbo-section"><h2>' . esc_html__( 'Open house', 'dos-fsbo-core' ) . '</h2><ul class="fsbo-openhouses">' . implode( '', $list ) . '</ul></div>' : '';
	}

	/**
	 * The message form. $held is a Zillow home, whose owner is not here to receive it: the same form and routes,
	 * with wording that says so and no phone field (nobody would see the number).
	 */
	public static function inquiry_form( $post, $held = false ) {
		$endpoint = esc_url( rest_url( Rest::NAMESPACE_V1 . '/listings/' . (int) $post->ID . '/inquiries' ) );
		$session  = esc_url( admin_url( 'admin-ajax.php?action=fsbo_session' ) );
		if ( $held ) {
			$html  = '<div class="fsbo-reach-card fsbo-contact" id="fsbo-contact"><h3>' . esc_html__( 'Leave a message here too', 'dos-fsbo-core' ) . '</h3>';
			/* translators: %d: number of days. */
			$html .= '<p class="fsbo-hint">' . esc_html( sprintf( __( 'The owner would see your name and message, never your email. We delete messages nobody has claimed after %d days, or sooner if the home leaves this site.', 'dos-fsbo-core' ), Held_Messages::KEEP_DAYS ) ) . '</p>';
			$html .= '<p class="fsbo-hint fsbo-guest-hint">' . esc_html__( 'The first time, we email you a 6-digit code to confirm it is you. No password.', 'dos-fsbo-core' ) . '</p>';
		} else {
			$html  = '<div class="fsbo-section fsbo-contact" id="fsbo-contact"><h2>' . esc_html__( 'Contact the owner', 'dos-fsbo-core' ) . '</h2>';
			$html .= '<p class="fsbo-hint fsbo-guest-hint">' . esc_html__( 'The first time, we email you a 6-digit code to confirm it is you. No password. Your email and phone number are never shown to the owner; they reply here and you get their answer by email.', 'dos-fsbo-core' ) . '</p>';
		}
		$html .= '<form class="fsbo-form" method="post" data-fsbo-inquiry="' . $endpoint . '" data-fsbo-contact="' . $session . '">';
		$html .= Security::honeypot_field();
		$html .= '<p class="fsbo-signed-in" hidden></p>';
		$html .= '<div class="fsbo-guest-fields">';
		$html .= '<p><label for="fsbo-inq-name">' . esc_html__( 'Your name', 'dos-fsbo-core' ) . '</label><input id="fsbo-inq-name" type="text" name="name" maxlength="100" autocomplete="name" required></p>';
		$html .= '<p><label for="fsbo-inq-email">' . esc_html__( 'Your email', 'dos-fsbo-core' ) . '</label><input id="fsbo-inq-email" type="email" name="email" autocomplete="email" required></p>';
		$html .= '</div>';
		$html .= '<div class="fsbo-message-fields">';
		$html .= $held ? '' : '<p><label for="fsbo-inq-phone">' . esc_html__( 'Phone (optional)', 'dos-fsbo-core' ) . '</label><input id="fsbo-inq-phone" type="tel" name="phone" maxlength="30" autocomplete="tel"></p>';
		$html .= '<p><label for="fsbo-inq-message">' . esc_html__( 'Message', 'dos-fsbo-core' ) . '</label><textarea id="fsbo-inq-message" name="message" rows="5" minlength="10" maxlength="2000"' . ( $held ? ' aria-describedby="fsbo-held-note"' : '' ) . ' required></textarea></p>';
		if ( $held ) {
			$html .= '<p class="fsbo-held-note" id="fsbo-held-note"><strong>' . esc_html__( "The owner won't get this message now.", 'dos-fsbo-core' ) . '</strong> ' . esc_html__( "They listed on Zillow and haven't joined this site. If they list the home here, we'll pass your message to them and email you.", 'dos-fsbo-core' ) . '</p>';
		}
		$html .= Security::turnstile_widget();
		$html .= '<p><button type="submit" class="fsbo-button fsbo-button-primary">' . esc_html( $held ? __( 'Save my message', 'dos-fsbo-core' ) : __( 'Send message', 'dos-fsbo-core' ) ) . '</button></p>';
		$html .= '</div>';
		$html .= '<div class="fsbo-code-step" hidden>';
		$html .= '<p><label for="fsbo-inq-code">' . esc_html__( '6-digit code from your email', 'dos-fsbo-core' ) . '</label><input id="fsbo-inq-code" class="fsbo-code-input" type="text" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6"></p>';
		$html .= '<p><button type="button" class="fsbo-button fsbo-button-primary fsbo-code-send">' . esc_html( $held ? __( 'Confirm and save', 'dos-fsbo-core' ) : __( 'Confirm and send', 'dos-fsbo-core' ) ) . '</button> <button type="button" class="fsbo-linkbutton fsbo-code-back">' . esc_html__( 'Use a different email', 'dos-fsbo-core' ) . '</button></p>';
		$html .= '</div>';
		$html .= '<p class="fsbo-form-status" role="status" aria-live="polite"></p></form></div>';
		return $html;
	}

	/** "Report this listing": a short form behind a disclosure, sent to the reports route. */
	public static function report_form( $post ) {
		$endpoint = esc_url( rest_url( Rest::NAMESPACE_V1 . '/listings/' . (int) $post->ID . '/reports' ) );
		$html  = '<details class="fsbo-report"><summary>' . esc_html__( 'Report this listing', 'dos-fsbo-core' ) . '</summary>';
		$html .= '<p class="fsbo-hint">' . esc_html__( 'Something wrong with this listing? Tell us and we will check it. Reports go to the site owner, not the seller.', 'dos-fsbo-core' ) . '</p>';
		$html .= '<form class="fsbo-form" method="post" data-fsbo-inquiry="' . $endpoint . '">';
		$html .= Security::honeypot_field();
		$html .= '<fieldset class="fsbo-report-reasons"><legend>' . esc_html__( 'What is wrong?', 'dos-fsbo-core' ) . '</legend>';
		foreach ( Repository::report_reasons() as $key => $label ) {
			$id    = 'fsbo-report-' . $key;
			$html .= '<label for="' . esc_attr( $id ) . '"><input type="radio" id="' . esc_attr( $id ) . '" name="reason" value="' . esc_attr( $key ) . '" required> ' . esc_html( $label ) . '</label>';
		}
		$html .= '</fieldset>';
		$html .= '<p><label for="fsbo-report-details">' . esc_html__( 'Details (optional, required for "Something else")', 'dos-fsbo-core' ) . '</label><textarea id="fsbo-report-details" name="details" rows="3" maxlength="1000"></textarea></p>';
		$html .= '<p><label for="fsbo-report-email">' . esc_html__( 'Your email (optional, only if you want to hear back)', 'dos-fsbo-core' ) . '</label><input id="fsbo-report-email" type="email" name="email" autocomplete="email"></p>';
		$html .= Security::turnstile_widget();
		$html .= '<p><button type="submit" class="fsbo-button">' . esc_html__( 'Send report', 'dos-fsbo-core' ) . '</button></p>';
		$html .= '<p class="fsbo-form-status" role="status" aria-live="polite"></p></form></details>';
		return $html;
	}

	/* ---------- Head: structured data, og:image ---------- */

	public static function head_tags() {
		if ( ! is_singular( Data_Model::POST_TYPE ) ) {
			return;
		}
		$post = get_queried_object();
		if ( ! $post || ! in_array( $post->post_status, Data_Model::live_statuses(), true ) ) {
			return;
		}

		// Zillow homes have no Offer markup, no photos and no seller: just an image and a description.
		if ( Zillow::is_zillow( $post ) ) {
			Zillow::head_tags( $post );
			return;
		}

		$ids    = Repository::photo_ids( $post->ID );
		$images = array();
		foreach ( $ids as $attachment_id ) {
			$src = wp_get_attachment_image_src( $attachment_id, 'fsbo_gallery' );
			if ( $src ) {
				$images[] = self::absolute_url( $src[0] );
			}
		}

		// Property facts only. Nothing about the seller.
		$data = array(
			'@context'    => 'https://schema.org',
			'@type'       => 'RealEstateListing',
			'name'        => wp_strip_all_tags( get_the_title( $post ) ),
			'url'         => get_permalink( $post ),
			'datePosted'  => get_post_time( 'c', true, $post ),
			'description' => wp_trim_words( wp_strip_all_tags( $post->post_content ), 60, '…' ),
			'address'     => array(
				'@type'           => 'PostalAddress',
				'streetAddress'   => trim( Repository::get_field( $post->ID, 'street' ) . ' ' . Repository::get_field( $post->ID, 'unit' ) ),
				'addressLocality' => (string) Repository::get_field( $post->ID, 'city' ),
				'addressRegion'   => (string) Repository::get_field( $post->ID, 'state' ),
				'postalCode'      => (string) Repository::get_field( $post->ID, 'zip' ),
				'addressCountry'  => 'US',
			),
			'offers'      => array(
				'@type'         => 'Offer',
				'price'         => (int) Repository::get_field( $post->ID, 'price' ),
				'priceCurrency' => 'USD',
				'availability'  => Data_Model::ST_CONTRACT === $post->post_status ? 'https://schema.org/LimitedAvailability' : 'https://schema.org/InStock',
			),
		);
		if ( $images ) {
			$data['image'] = $images;
		}
		echo '<script type="application/ld+json">' . wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP ) . "</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		if ( $ids && ! self::seo_plugin_active() ) {
			$og = wp_get_attachment_image_src( $ids[0], 'fsbo_og' );
			if ( $og ) {
				echo '<meta property="og:image" content="' . esc_url( self::absolute_url( $og[0] ) ) . '">' . "\n";
				echo '<meta property="og:image:width" content="' . (int) $og[1] . '">' . "\n";
				echo '<meta property="og:image:height" content="' . (int) $og[2] . '">' . "\n";
			}
		}
	}

	/**
	 * A root-relative or scheme-relative URL made absolute against the site's home origin.
	 * Absolute URLs (and anything else) come back unchanged.
	 */
	public static function absolute_url( $url ) {
		$url = (string) $url;
		if ( '' === $url ) {
			return '';
		}
		if ( 0 === strpos( $url, '//' ) ) {
			return set_url_scheme( $url );
		}
		if ( '/' !== $url[0] ) {
			return $url;
		}
		$home = wp_parse_url( home_url() );
		if ( empty( $home['host'] ) ) {
			return $url;
		}
		$scheme = isset( $home['scheme'] ) ? $home['scheme'] : ( is_ssl() ? 'https' : 'http' );
		$port   = isset( $home['port'] ) ? ':' . (int) $home['port'] : '';
		return $scheme . '://' . $home['host'] . $port . $url;
	}

	/** Filter for wp_get_attachment_image_src: make the URL absolute. */
	public static function absolute_image_src( $image ) {
		if ( is_array( $image ) && isset( $image[0] ) && is_string( $image[0] ) ) {
			$image[0] = self::absolute_url( $image[0] );
		}
		return $image;
	}

	public static function seo_plugin_active() {
		$active = defined( 'WPSEO_VERSION' ) || defined( 'RANK_MATH_VERSION' ) || defined( 'AIOSEO_VERSION' ) || defined( 'SEOPRESS_VERSION' );
		return (bool) apply_filters( 'fsbo_seo_plugin_active', $active );
	}

	/* ---------- Hidden listings ---------- */

	/**
	 * A listing that is sold, expired, paused, rejected or removed never 404s: its URL
	 * goes to the city page (or the home page when it has none).
	 */
	public static function redirect_hidden() {
		if ( ! is_404() ) {
			return;
		}
		$slug = sanitize_title( (string) get_query_var( Data_Model::POST_TYPE ) );
		if ( '' === $slug ) {
			return;
		}
		$found = get_posts(
			array(
				'post_type'      => Data_Model::POST_TYPE,
				'post_status'    => Data_Model::hidden_statuses(),
				'post_name__in'  => array( $slug, $slug . '__trashed' ),
				'posts_per_page' => 1,
				'no_found_rows'  => true,
			)
		);
		if ( ! $found ) {
			// WordPress empties the trash after a while; the owner listing remembers the slug it replaced.
			$owner = get_posts(
				array(
					'post_type'      => Data_Model::POST_TYPE,
					'post_status'    => Data_Model::live_statuses(),
					'meta_key'       => Zillow::REPLACED_SLUG, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value'     => $slug, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					'posts_per_page' => 1,
					'no_found_rows'  => true,
				)
			);
			if ( $owner ) {
				wp_safe_redirect( get_permalink( $owner[0] ), 301 );
				exit;
			}
			return;
		}
		// A Zillow home replaced by an owner listing at the same address goes to that listing, when it is live and still at that address.
		if ( 'trash' === $found[0]->post_status ) {
			$owner_id = (int) get_post_meta( $found[0]->ID, Zillow::SUPERSEDED, true );
			$owner    = $owner_id ? get_post( $owner_id ) : null;
			$key      = (string) get_post_meta( $found[0]->ID, Fields::ADDR_KEY_META, true );
			if ( $owner && Data_Model::POST_TYPE === $owner->post_type && in_array( $owner->post_status, Data_Model::live_statuses(), true ) && '' !== $key && (string) get_post_meta( $owner->ID, Fields::ADDR_KEY_META, true ) === $key ) {
				wp_safe_redirect( get_permalink( $owner ), 301 );
				exit;
			}
		}
		// Sold and removed listings are gone for good (301). Paused, expired and rejected ones can come back (302).
		$permanent = in_array( $found[0]->post_status, array( Data_Model::ST_SOLD, 'trash' ), true );
		wp_safe_redirect( self::city_page_url( $found[0] ), $permanent ? 301 : 302 );
		exit;
	}

	/** The published page tagged with the same city term as the listing. */
	public static function city_page_url( $listing ) {
		$page_id = self::city_page_id( $listing );
		return $page_id ? get_permalink( $page_id ) : home_url( '/' );
	}

	/** ID of the published page tagged with the listing's city term, or 0. */
	public static function city_page_id( $listing ) {
		static $memo = array();
		$terms = wp_get_object_terms( $listing->ID, Data_Model::TAXONOMY, array( 'fields' => 'ids' ) );
		if ( ! is_wp_error( $terms ) && $terms ) {
			$key = implode( ',', $terms );
			if ( isset( $memo[ $key ] ) ) {
				return $memo[ $key ];
			}
			$pages = get_posts(
				array(
					'post_type'      => 'page',
					'post_status'    => 'publish',
					'posts_per_page' => 1,
					'no_found_rows'  => true,
					'fields'         => 'ids',
					'tax_query'      => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
						array(
							'taxonomy' => Data_Model::TAXONOMY,
							'terms'    => $terms,
						),
					),
				)
			);
			$memo[ $key ] = $pages ? (int) $pages[0] : 0;
			return $memo[ $key ];
		}
		return 0;
	}
}
