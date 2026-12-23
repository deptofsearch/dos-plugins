<?php
/**
 * Going from one home to the next: the previous / next bar at the top of a home's page and the "Next home" card
 * at the bottom, in the order of the grid the visitor came from.
 *
 * Home pages are cached, so the page itself always carries the site-wide order. assets/browse.js remembers which
 * grid a card was clicked in and asks the route below for that grid's order (and for any change since the page
 * was cached). Without script, the site-wide links still work.
 *
 * @package FSBO
 */

namespace FSBO;

defined( 'ABSPATH' ) || exit;

final class Browse {

	public static function hooks() {
		add_action( 'init', array( __CLASS__, 'register_assets' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	public static function register_assets() {
		wp_register_script( 'fsbo-browse', plugins_url( 'assets/browse.js', PLUGIN_FILE ), array(), VERSION, array( 'in_footer' => true ) );
	}

	public static function register_routes() {
		$int = array(
			'type'              => 'integer',
			'default'           => 0,
			'minimum'           => 0,
			'sanitize_callback' => 'absint',
		);
		$word = array(
			'type'              => 'string',
			'default'           => '',
			'sanitize_callback' => static function ( $value ) {
				return sanitize_key( (string) $value );
			},
		);
		register_rest_route(
			Rest::NAMESPACE_V1,
			'/listings/(?P<id>\d+)/browse',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'rest_browse' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'city' => array(
						'type'              => 'string',
						'default'           => '',
						// Not the bare function name: REST passes the request second, which sanitize_title() would return for ''.
						'sanitize_callback' => static function ( $value ) {
							return sanitize_title( (string) $value );
						},
					),
					'min'   => $int,
					'max'   => $int,
					// Set together when the visitor came from the market speed page.
					'speed' => $word,
					'sort'  => $word,
				),
			)
		);
	}

	/** Only what a public page already shows: the neighbours of a home the public can see. */
	public static function rest_browse( \WP_REST_Request $request ) {
		do_action( 'litespeed_control_set_nocache', 'fsbo' );
		$post = get_post( (int) $request['id'] );
		if ( ! $post || Data_Model::POST_TYPE !== $post->post_type || ! in_array( $post->post_status, Data_Model::live_statuses(), true ) || ! Zillow::is_visible( $post ) ) {
			return new \WP_Error( 'fsbo_not_found', __( 'Listing not found.', 'dos-fsbo-core' ), array( 'status' => 404 ) );
		}
		$place    = self::place( $post->ID, (string) $request['city'], (int) $request['min'], (int) $request['max'], (string) $request['speed'], (string) $request['sort'] );
		$response = rest_ensure_response(
			array(
				// False when the home is not in the asked-for list, so the site-wide order was used instead.
				'sameList' => $place['same_list'],
				'bar'      => self::bar_html( $place ),
				'next'     => self::next_html( $place ),
			)
		);
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/** IDs of a grid's homes, in the grid's order, across all its pages. */
	private static function ids( $slug, $min, $max, $speed = '', $sort = '' ) {
		if ( '' !== $speed || '' !== $sort ) {
			return Market_Speed::ids( $speed, $sort, $min, $max );
		}
		$args = Public_Pages::grid_args( $slug );
		if ( $min || $max ) {
			list( $min, $max ) = Public_Pages::price_bounds( Public_Pages::stops_for( $args, $slug ), $min, $max );
			$args = Public_Pages::with_price( $args, $min, $max );
		}
		$args['posts_per_page'] = -1;
		$args['fields']         = 'ids';
		$args['no_found_rows']  = true;
		return array_map( 'intval', ( new \WP_Query( $args ) )->posts );
	}

	/**
	 * Where a home sits in a list. A list that no longer holds it, or holds nothing else, gives way to the
	 * whole site's, so there is somewhere to go next.
	 *
	 * @return array prev, next (IDs or 0), position (0 when unknown), total, city (term or null), filtered, same_list.
	 */
	public static function place( $id, $slug = '', $min = 0, $max = 0, $speed = '', $sort = '' ) {
		$by_speed = '' !== $speed || '' !== $sort;
		$city = '' !== $slug ? get_term_by( 'slug', $slug, Data_Model::TAXONOMY ) : null;
		$ids  = array();
		$at   = false;
		$same = true;
		if ( '' === $slug || $city ) {
			$ids = self::ids( $slug, $min, $max, $speed, $sort );
			$at  = array_search( (int) $id, $ids, true );
		}
		if ( ( '' !== $slug || $min || $max || $by_speed ) && ( false === $at || count( $ids ) < 2 ) ) {
			$same     = false;
			$by_speed = false;
			$city = null;
			$min  = 0;
			$max  = 0;
			$ids  = self::ids( '', 0, 0 );
			$at   = array_search( (int) $id, $ids, true );
		}
		return array(
			'prev'      => false !== $at && $at > 0 ? $ids[ $at - 1 ] : 0,
			'next'      => false !== $at && isset( $ids[ $at + 1 ] ) ? $ids[ $at + 1 ] : 0,
			'position'  => false === $at ? 0 : $at + 1,
			'total'     => count( $ids ),
			'city'      => $city ? $city : null,
			'filtered'  => (bool) ( $min || $max || $by_speed ),
			'same_list' => $same,
		);
	}

	/** A home's page content with the bar above it and the next home below. */
	public static function wrap( $post, $html ) {
		$place = self::place( $post->ID );
		if ( $place['total'] < 2 || ! $place['position'] ) {
			return $html;
		}
		wp_enqueue_script( 'fsbo-browse' );
		$route = rest_url( Rest::NAMESPACE_V1 . '/listings/' . (int) $post->ID . '/browse' );
		return '<nav class="fsbo-browse" data-fsbo-browse="' . esc_url( $route ) . '" aria-label="' . esc_attr__( 'Browse homes', 'dos-fsbo-core' ) . '">' . self::bar_html( $place ) . '</nav>'
			. $html
			. '<section class="fsbo-browse-next" aria-label="' . esc_attr__( 'Next home', 'dos-fsbo-core' ) . '">' . self::next_html( $place ) . '</section>';
	}

	private static function step_html( $id, $dir ) {
		if ( ! $id ) {
			return '<span class="fsbo-browse-step fsbo-browse-step--none"></span>';
		}
		$next = 'next' === $dir;
		$addr = Repository::address_text( $id );
		$name = $next
			/* translators: %s: address. */
			? sprintf( __( 'Next home: %s', 'dos-fsbo-core' ), $addr )
			/* translators: %s: address. */
			: sprintf( __( 'Previous home: %s', 'dos-fsbo-core' ), $addr );
		$icon = '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="' . ( $next ? 'M9 5l7 7-7 7' : 'M15 5l-7 7 7 7' ) . '"/></svg>';
		$text = '<span>' . esc_html( $next ? __( 'Next', 'dos-fsbo-core' ) : __( 'Previous', 'dos-fsbo-core' ) ) . '</span>';
		return '<a class="fsbo-browse-step fsbo-browse-step--' . $dir . '" href="' . esc_url( get_permalink( $id ) ) . '" aria-label="' . esc_attr( $name ) . '" title="' . esc_attr( $addr ) . '">' . ( $next ? $text . $icon : $icon . $text ) . '</a>';
	}

	/** Link back to the list. browse.js points it at the exact page the visitor came from. */
	private static function back_html( array $place ) {
		if ( $place['filtered'] ) {
			$text = __( 'Back to your results', 'dos-fsbo-core' );
		} elseif ( $place['city'] ) {
			/* translators: %s: city or neighborhood name. */
			$text = sprintf( __( 'All %s homes', 'dos-fsbo-core' ), html_entity_decode( $place['city']->name, ENT_QUOTES, 'UTF-8' ) );
		} else {
			$text = __( 'All homes', 'dos-fsbo-core' );
		}
		return '<a class="fsbo-browse-back" data-fsbo-back href="' . esc_url( home_url( '/' ) ) . '">' . esc_html( $text ) . '</a>';
	}

	public static function bar_html( array $place ) {
		$where = $place['position']
			/* translators: 1: this home's place in the list. 2: number of homes in the list. */
			? sprintf( __( 'Home %1$s of %2$s', 'dos-fsbo-core' ), number_format_i18n( $place['position'] ), number_format_i18n( $place['total'] ) )
			: '';
		return self::step_html( $place['prev'], 'prev' )
			. '<span class="fsbo-browse-where"><span class="fsbo-browse-count">' . esc_html( $where ) . '</span>' . self::back_html( $place ) . '</span>'
			. self::step_html( $place['next'], 'next' );
	}

	public static function next_html( array $place ) {
		$post = $place['next'] ? get_post( $place['next'] ) : null;
		if ( ! $post ) {
			return '<p class="fsbo-browse-end">' . esc_html__( "That's the last home in this list.", 'dos-fsbo-core' ) . ' ' . self::back_html( $place ) . '</p>';
		}
		return '<h2>' . esc_html__( 'Next home', 'dos-fsbo-core' ) . '</h2><ul class="fsbo-browse-card">' . Public_Pages::card( $post ) . '</ul>';
	}
}
