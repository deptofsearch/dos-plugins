<?php
/**
 * Popular places chips that only name places with homes to see (0.25.0).
 *
 *     [fsbo_popular_places places="los-angeles,long-beach,glendale" max="11"]
 *
 * `places` are city term slugs in the order to show them. A place is shown only when its city page
 * would show at least one home (owner listings plus the Zillow homes the grid lets through) and it
 * has a published city page. Open spots up to `max` go to other places with homes, most homes
 * first. With no place to show, the shortcode prints nothing.
 *
 * City tiles (0.26.0): a page can carry empty count slots,
 *     <span class="fsbo-tile-count" data-fsbo-city="burbank"></span>
 * and they are filled with that place's number of homes when the page is shown, so the home page and
 * Cities tiles say how many homes each place has without anyone clicking through. No plugin, no number.
 * Each row of tiles is then sorted most homes first (0.27.0), so the order follows listings as they come and go.
 *
 * @package dos-fsbo-core
 */

namespace FSBO;

defined( 'ABSPATH' ) || exit;

final class Popular {

	const COUNTS_KEY = 'fsbo_visible_city_counts';

	public static function hooks() {
		add_shortcode( 'fsbo_popular_places', array( __CLASS__, 'render' ) );
		add_action( 'fsbo_listing_visibility_changed', array( __CLASS__, 'clear' ) );
		add_action( 'update_option_fsbo_zillow_enabled', array( __CLASS__, 'clear' ) );
		add_action( 'update_option_fsbo_zillow_city_limit', array( __CLASS__, 'clear' ) );
		add_filter( 'the_content', array( __CLASS__, 'fill_tile_counts' ), 20 );
	}

	/** Fills every empty city count slot in the content with that place's number of homes. */
	public static function fill_tile_counts( $content ) {
		if ( false === strpos( (string) $content, 'data-fsbo-city=' ) ) {
			return $content;
		}
		$pattern = '#<span class="fsbo-tile-count" data-fsbo-city="([a-z0-9-]+)"></span>#';
		if ( ! preg_match_all( $pattern, $content, $m ) ) {
			return $content;
		}
		self::remember_page();
		$counts = self::visible_counts();
		$terms  = get_terms(
			array(
				'taxonomy'   => Data_Model::TAXONOMY,
				'slug'       => array_values( array_unique( $m[1] ) ),
				'hide_empty' => false,
			)
		);
		$ids = array();
		foreach ( is_wp_error( $terms ) ? array() : $terms as $term ) {
			$ids[ $term->slug ] = (int) $term->term_id;
		}
		$homes = array();
		foreach ( array_unique( $m[1] ) as $slug ) {
			$homes[ $slug ] = isset( $ids[ $slug ], $counts[ $ids[ $slug ] ] ) ? (int) $counts[ $ids[ $slug ] ] : 0;
		}
		$content = preg_replace_callback(
			$pattern,
			static function ( $hit ) use ( $homes ) {
				$n     = $homes[ $hit[1] ];
				$label = $n
					/* translators: %s: number of homes. */
					? sprintf( _n( '%s home for sale', '%s homes for sale', $n, 'dos-fsbo-core' ), number_format_i18n( $n ) )
					: __( 'No homes for sale right now', 'dos-fsbo-core' );
				return '<span class="fsbo-tile-count' . ( $n ? '' : ' is-zero' ) . '" data-fsbo-city="' . esc_attr( $hit[1] ) . '" role="img" aria-label="' . esc_attr( $label ) . '">' . esc_html( number_format_i18n( $n ) ) . '</span>';
			},
			$content
		);
		return self::sort_tiles( $content, $homes );
	}

	/**
	 * Each row of city tiles, most homes first (Department of Search LLC, 2026-12-03). Places with the same number keep
	 * the page's own order, so the zeros stay as the page lists them. A row holding anything but
	 * tiles is left alone.
	 *
	 * @param string           $content Page content with filled counts.
	 * @param array<string,int> $homes  Homes per city slug.
	 */
	private static function sort_tiles( $content, array $homes ) {
		return preg_replace_callback(
			'#(<ul class="fsbo-region">)(.*?)(</ul>)#s',
			static function ( $ul ) use ( $homes ) {
				if ( ! preg_match_all( '#<li>.*?</li>#s', $ul[2], $li ) || '' !== trim( preg_replace( '#<li>.*?</li>#s', '', $ul[2] ) ) ) {
					return $ul[0];
				}
				$rows = array();
				foreach ( $li[0] as $i => $item ) {
					$n      = preg_match( '#data-fsbo-city="([a-z0-9-]+)"#', $item, $c ) && isset( $homes[ $c[1] ] ) ? $homes[ $c[1] ] : 0;
					$rows[] = array( $n, $i, $item );
				}
				usort(
					$rows,
					static function ( $a, $b ) {
						return array( $b[0], $a[1] ) <=> array( $a[0], $b[1] );
					}
				);
				return $ul[1] . "\n" . implode( "\n", array_column( $rows, 2 ) ) . "\n" . $ul[3];
			},
			$content
		);
	}

	/** Pages whose tiles carry counts, so a cache purge reaches them when counts change. */
	const PAGES_OPTION = 'fsbo_tile_count_pages';

	public static function clear() {
		delete_transient( self::COUNTS_KEY );
		foreach ( (array) get_option( self::PAGES_OPTION, array() ) as $page_id ) {
			do_action( 'litespeed_purge_post', (int) $page_id );
		}
	}

	private static function remember_page() {
		$id = is_singular() ? (int) get_queried_object_id() : 0;
		if ( ! $id ) {
			return;
		}
		$pages = array_map( 'intval', (array) get_option( self::PAGES_OPTION, array() ) );
		if ( ! in_array( $id, $pages, true ) ) {
			$pages[] = $id;
			update_option( self::PAGES_OPTION, array_slice( $pages, -20 ), false );
		}
	}

	/**
	 * Homes a city page's grid would show, per city term ID. Same query as the grid (live statuses,
	 * the Zillow switch, hidden Zillow homes). Cached for a few minutes; cleared when a listing goes
	 * live or comes down.
	 *
	 * @return array<int,int>
	 */
	public static function visible_counts() {
		$cached = get_transient( self::COUNTS_KEY );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$args = array(
			'post_type'      => Data_Model::POST_TYPE,
			'post_status'    => Data_Model::live_statuses(),
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'meta_query'     => Zillow::grid_meta_query(), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		);
		$hidden = Zillow::enabled() ? Zillow::hidden_ids() : array();
		if ( $hidden ) {
			$args['post__not_in'] = $hidden; // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in
		}
		$counts = array();
		$ids    = get_posts( $args );
		if ( $ids ) {
			$rows = wp_get_object_terms( $ids, Data_Model::TAXONOMY, array( 'fields' => 'all_with_object_id' ) );
			foreach ( is_wp_error( $rows ) ? array() : $rows as $row ) {
				$tid            = (int) $row->term_id;
				$counts[ $tid ] = ( isset( $counts[ $tid ] ) ? $counts[ $tid ] : 0 ) + 1;
			}
		}
		set_transient( self::COUNTS_KEY, $counts, 10 * MINUTE_IN_SECONDS );
		return $counts;
	}

	/**
	 * Published city page per city term ID, in one query.
	 *
	 * @return array<int,int>
	 */
	private static function pages_by_term() {
		$pages = get_posts(
			array(
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'no_found_rows'  => true,
				'fields'         => 'ids',
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'tax_query'      => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
					array(
						'taxonomy' => Data_Model::TAXONOMY,
						'operator' => 'EXISTS',
					),
				),
			)
		);
		$map = array();
		if ( $pages ) {
			$rows = wp_get_object_terms( $pages, Data_Model::TAXONOMY, array( 'fields' => 'all_with_object_id' ) );
			foreach ( is_wp_error( $rows ) ? array() : $rows as $row ) {
				if ( ! isset( $map[ (int) $row->term_id ] ) ) {
					$map[ (int) $row->term_id ] = (int) $row->object_id;
				}
			}
		}
		return $map;
	}

	/**
	 * The places to show, as [term, page ID, homes] in display order.
	 *
	 * @param string[] $slugs Preferred places, in order.
	 * @param int      $max   Most places to show.
	 */
	public static function pick( array $slugs, $max ) {
		$counts = self::visible_counts();
		if ( ! $counts ) {
			return array();
		}
		$pages = self::pages_by_term();
		$out   = array();
		$seen  = array();
		foreach ( $slugs as $slug ) {
			$term = get_term_by( 'slug', $slug, Data_Model::TAXONOMY );
			if ( ! $term || isset( $seen[ $term->term_id ] ) || empty( $counts[ $term->term_id ] ) || empty( $pages[ $term->term_id ] ) ) {
				continue;
			}
			$seen[ $term->term_id ] = true;
			$out[]                  = array( $term, $pages[ $term->term_id ], (int) $counts[ $term->term_id ] );
		}
		if ( count( $out ) < $max ) {
			$rest = array();
			foreach ( $counts as $tid => $n ) {
				if ( $n > 0 && ! isset( $seen[ $tid ] ) && ! empty( $pages[ $tid ] ) ) {
					$rest[ $tid ] = $n;
				}
			}
			// Most homes first; ties by name, so the order is stable.
			$terms = $rest ? get_terms(
				array(
					'taxonomy'   => Data_Model::TAXONOMY,
					'include'    => array_keys( $rest ),
					'hide_empty' => false,
				)
			) : array();
			$terms = is_wp_error( $terms ) ? array() : $terms;
			usort(
				$terms,
				static function ( $a, $b ) use ( $rest ) {
					return array( $rest[ $b->term_id ], $a->name ) <=> array( $rest[ $a->term_id ], $b->name );
				}
			);
			foreach ( $terms as $term ) {
				if ( count( $out ) >= $max ) {
					break;
				}
				$out[] = array( $term, $pages[ $term->term_id ], (int) $rest[ $term->term_id ] );
			}
		}
		return array_slice( $out, 0, $max );
	}

	public static function render( $atts ) {
		$atts  = shortcode_atts(
			array(
				'places' => '',
				'max'    => 11,
			),
			$atts,
			'fsbo_popular_places'
		);
		$slugs = array_values( array_filter( array_map( 'sanitize_title', explode( ',', (string) $atts['places'] ) ) ) );
		$max   = max( 1, min( 40, (int) $atts['max'] ) );
		$items = self::pick( $slugs, $max );
		if ( ! $items ) {
			return '';
		}
		$html = '<ul class="fsbo-popular-places">';
		foreach ( $items as $item ) {
			list( $term, $page_id, $n ) = $item;
			$html .= '<li><a href="' . esc_url( get_permalink( $page_id ) ) . '" data-homes="' . (int) $n . '">' . esc_html( $term->name ) . '</a></li>';
		}
		return $html . '</ul>';
	}
}
