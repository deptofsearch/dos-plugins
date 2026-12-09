<?php
/**
 * The seller's checklists, one engine for several guides:
 *  - "paperwork": the forms, disclosures and reports a seller in this market usually needs, each with
 *    who provides it and a link to where to get it (setting fsbo_paperwork; items are done or not).
 *  - "services": the pros a seller may need to line up (cleaner, painter, photographer, movers...),
 *    each with when to book and how to check a license (setting fsbo_services; items are not yet,
 *    booked or done).
 * Both use the same JSON shape below and the same dashboard page.
 *
 * The site hosts no paperwork. Every item points to an outside source (a state, county or city
 * office, or the professional who prepares it). The only thing stored is which items a seller has
 * checked off, in listing meta.
 *
 * The guide itself is site data, not code, so the plugin stays market-agnostic: the
 * fsbo_paperwork setting holds JSON shaped like
 *
 *   { "intro": "...", "disclaimer": "...", "who_label": "Who provides it", "links_label": "Where to find it",
 *     "article": { "label": "...", "url": "/a-post-slug/" },
 *     "sections": [ { "title": "...", "summary": "...", "color": "#1f4e79", "tint": "#eaf1f8", "items": [ {
 *       "id": "tds", "title": "...", "text": "...", "who": "...",
 *       "links": [ { "label": "...", "url": "https://..." } ],
 *       "when": { "built_before": 1978, "hoa": true, "property_types": ["condo"], "cities": ["Los Angeles"],
 *                 "features": ["Pool"] }
 *   } ] } ] }
 *
 * A section's "summary", "color" and "tint" (6-digit hex) are optional; the dashboard uses a default
 * palette when a color is missing and derives the tint from the color when only the color is given.
 *
 * "article" is optional: a longer read shown under the intro. A site path ("/slug/") is shown only
 * once the post or page it points to is published; an https URL is always shown.
 *
 * "when" is optional. Every condition in it must hold for the item to apply; an item whose
 * condition can't be checked yet (the seller hasn't entered the year built) is shown as "may apply".
 *
 * @package FSBO
 */

namespace FSBO;

defined( 'ABSPATH' ) || exit;

final class Paperwork {

	const OPTION    = 'fsbo_paperwork';
	const DONE_META = '_fsbo_paperwork_done';

	/**
	 * Each guide: its setting, the listing meta that holds a seller's progress, and the states an item
	 * can be in (besides "not yet"). Paperwork keeps its original meta, a plain list of done IDs.
	 */
	const GUIDES = array(
		'paperwork' => array(
			'option' => 'fsbo_paperwork',
			'meta'   => '_fsbo_paperwork_done',
			'states' => array( 'done' ),
			'name'   => 'Paperwork guide',
		),
		'services'  => array(
			'option' => 'fsbo_services',
			'meta'   => '_fsbo_services_state',
			'states' => array( 'booked', 'done' ),
			'name'   => 'Pros guide',
		),
	);

	const MAX_SECTIONS = 12;
	const MAX_ITEMS    = 40;
	const MAX_LINKS    = 4;

	public static function hooks() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/** Registered from Admin::register_area_settings() so it shares the FSBO settings group and REST exposure. */
	public static function register_setting( $group ) {
		foreach ( self::GUIDES as $key => $guide ) {
			register_setting(
				$group,
				$guide['option'],
				array(
					'type'              => 'string',
					'default'           => '',
					'sanitize_callback' => static function ( $value ) use ( $key ) {
						return self::sanitize_guide( $value, $key );
					},
					'show_in_rest'      => true,
				)
			);
		}
	}

	private static function key( $key ) {
		return isset( self::GUIDES[ $key ] ) ? $key : 'paperwork';
	}

	/** The guide as the dashboard uses it. Empty sections mean the tab is hidden. */
	public static function guide( $key = 'paperwork' ) {
		$raw = (string) get_option( self::GUIDES[ self::key( $key ) ]['option'], '' );
		$data = '' === $raw ? null : json_decode( $raw, true );
		return self::clean( is_array( $data ) ? $data : array() );
	}

	/** The guide for the dashboard: as guide(), with the article link resolved (or dropped if not live). */
	public static function for_dashboard( $key = 'paperwork' ) {
		$guide = self::guide( $key );
		$guide['article'] = self::live_article( $guide['article'] );
		return $guide;
	}

	/** An https link as is; a site path only when it resolves to a published post or page. */
	private static function live_article( $article ) {
		if ( ! $article ) {
			return null;
		}
		if ( 0 === strpos( $article['url'], 'https://' ) ) {
			return $article;
		}
		$post_id = url_to_postid( home_url( $article['url'] ) );
		if ( ! $post_id || 'publish' !== get_post_status( $post_id ) ) {
			return null;
		}
		return array( 'label' => $article['label'], 'url' => get_permalink( $post_id ) );
	}

	/** All item IDs in the guide. */
	public static function item_ids( $key = 'paperwork' ) {
		$ids = array();
		foreach ( self::guide( $key )['sections'] as $section ) {
			foreach ( $section['items'] as $item ) {
				$ids[] = $item['id'];
			}
		}
		return $ids;
	}

	/** Setting sanitizer: invalid JSON keeps the stored value, so a typo never wipes the guide. */
	public static function sanitize_option( $value ) {
		return self::sanitize_guide( $value, 'paperwork' );
	}

	public static function sanitize_guide( $value, $key ) {
		$guide = self::GUIDES[ self::key( $key ) ];
		// Already unslashed by both callers (options.php and the REST settings route). Unslashing again
		// would strip the backslashes JSON needs for escaped quotes and make valid JSON look invalid.
		$value = is_string( $value ) ? trim( $value ) : '';
		if ( '' === $value ) {
			return '';
		}
		$data = json_decode( $value, true );
		if ( ! is_array( $data ) ) {
			// add_settings_error() only exists on admin screens, not on REST requests.
			if ( function_exists( 'add_settings_error' ) ) {
				/* translators: %s: the guide's name, such as "Paperwork guide". */
				add_settings_error( $guide['option'], $guide['option'] . '_json', sprintf( __( 'The %s is not valid JSON, so the saved guide was kept.', 'dos-fsbo-core' ), $guide['name'] ) );
			}
			return (string) get_option( $guide['option'], '' );
		}
		return wp_json_encode( self::clean( $data ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT );
	}

	/** Keep only known keys, plain text, and https links. */
	public static function clean( array $data ) {
		$out = array(
			'intro'      => self::text( $data['intro'] ?? '', 600 ),
			'disclaimer' => self::text( $data['disclaimer'] ?? '', 600 ),
			'who_label'   => self::text( $data['who_label'] ?? '', 40 ),
			'links_label' => self::text( $data['links_label'] ?? '', 40 ),
			'article'    => self::clean_article( $data['article'] ?? null ),
			'sections'   => array(),
		);
		$seen = array();
		foreach ( array_slice( (array) ( $data['sections'] ?? array() ), 0, self::MAX_SECTIONS ) as $section ) {
			if ( ! is_array( $section ) ) {
				continue;
			}
			$items = array();
			foreach ( array_slice( (array) ( $section['items'] ?? array() ), 0, self::MAX_ITEMS ) as $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				$id    = sanitize_key( $item['id'] ?? '' );
				$title = self::text( $item['title'] ?? '', 140 );
				if ( '' === $id || '' === $title || isset( $seen[ $id ] ) ) {
					continue;
				}
				$seen[ $id ] = true;
				$links = array();
				foreach ( array_slice( (array) ( $item['links'] ?? array() ), 0, self::MAX_LINKS ) as $link ) {
					$url   = is_array( $link ) ? esc_url_raw( (string) ( $link['url'] ?? '' ), array( 'https' ) ) : '';
					$label = is_array( $link ) ? self::text( $link['label'] ?? '', 100 ) : '';
					if ( '' !== $url && '' !== $label ) {
						$links[] = array( 'label' => $label, 'url' => $url );
					}
				}
				$items[] = array(
					'id'    => $id,
					'title' => $title,
					'text'  => self::text( $item['text'] ?? '', 1200 ),
					'who'   => self::text( $item['who'] ?? '', 200 ),
					'links' => $links,
					'when'  => self::clean_when( $item['when'] ?? array() ),
					// Optional: a short line that also puts the item on the Overview to-do list when it applies (0.23.0).
					'alert' => self::text( $item['alert'] ?? '', 160 ),
				);
			}
			$title = self::text( $section['title'] ?? '', 100 );
			if ( $items && '' !== $title ) {
				$out['sections'][] = array(
					'title'   => $title,
					'summary' => self::text( $section['summary'] ?? '', 200 ),
					'color'   => self::hex( $section['color'] ?? '' ),
					'tint'    => self::hex( $section['tint'] ?? '' ),
					'items'   => $items,
				);
			}
		}
		return $out;
	}

	/** { label, url } where url is https or a site path like "/a-post-slug/"; null otherwise. */
	private static function clean_article( $article ) {
		if ( ! is_array( $article ) ) {
			return null;
		}
		$label = self::text( $article['label'] ?? '', 120 );
		$url   = trim( (string) ( $article['url'] ?? '' ) );
		if ( preg_match( '#^/[A-Za-z0-9/_-]*$#', $url ) && false === strpos( $url, '//' ) ) {
			$url = '/' . trim( $url, '/' ) . ( '/' === $url ? '' : '/' );
		} else {
			$url = esc_url_raw( $url, array( 'https' ) );
		}
		return ( '' !== $label && '' !== $url ) ? array( 'label' => $label, 'url' => $url ) : null;
	}

	private static function clean_when( $when ) {
		$out = new \stdClass();
		if ( ! is_array( $when ) ) {
			return $out;
		}
		if ( isset( $when['built_before'] ) && absint( $when['built_before'] ) ) {
			$out->built_before = absint( $when['built_before'] );
		}
		if ( isset( $when['hoa'] ) ) {
			$out->hoa = (bool) $when['hoa'];
		}
		if ( ! empty( $when['property_types'] ) && is_array( $when['property_types'] ) ) {
			$types = array_values( array_intersect( array_map( 'sanitize_key', $when['property_types'] ), array_keys( Fields::PROPERTY_TYPES ) ) );
			if ( $types ) {
				$out->property_types = $types;
			}
		}
		if ( ! empty( $when['features'] ) && is_array( $when['features'] ) ) {
			$features = array_values( array_filter( array_map( array( __CLASS__, 'city_key' ), $when['features'] ) ) );
			if ( $features ) {
				$out->features = $features;
			}
		}
		if ( ! empty( $when['cities'] ) && is_array( $when['cities'] ) ) {
			$cities = array_values( array_filter( array_map( array( __CLASS__, 'city_key' ), $when['cities'] ) ) );
			if ( $cities ) {
				$out->cities = $cities;
			}
		}
		return $out;
	}

	/** A 6-digit hex color such as #1f4e79, or '' when it isn't one. */
	private static function hex( $value ) {
		$value = strtolower( trim( is_scalar( $value ) ? (string) $value : '' ) );
		return preg_match( '/^#[0-9a-f]{6}$/', $value ) ? $value : '';
	}

	/** Cities (and feature names) compare without case or extra spaces. The dashboard applies the same rule. */
	public static function city_key( $name ) {
		return strtolower( preg_replace( '/\s+/', ' ', trim( (string) $name ) ) );
	}

	private static function text( $value, $max ) {
		$value = sanitize_text_field( is_scalar( $value ) ? (string) $value : '' );
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max ) : substr( $value, 0, $max );
	}

	/* ---------- A seller's progress ---------- */

	/** Paperwork's done IDs (kept for the original /paperwork route). */
	public static function done( $post_id ) {
		return array_keys( self::states( $post_id, 'paperwork' ) );
	}

	/** Item ID => state ("booked", "done") for one listing. Items no longer in the guide are dropped. */
	public static function states( $post_id, $key ) {
		$key   = self::key( $key );
		$guide = self::GUIDES[ $key ];
		$raw   = get_post_meta( (int) $post_id, $guide['meta'], true );
		$ids   = array_flip( self::item_ids( $key ) );
		$out   = array();
		if ( ! is_array( $raw ) ) {
			return $out;
		}
		if ( 'paperwork' === $key ) {
			foreach ( $raw as $id ) {
				if ( is_string( $id ) && isset( $ids[ $id ] ) ) {
					$out[ $id ] = 'done';
				}
			}
			return $out;
		}
		foreach ( $raw as $id => $state ) {
			if ( isset( $ids[ $id ] ) && in_array( $state, $guide['states'], true ) ) {
				$out[ $id ] = $state;
			}
		}
		return $out;
	}

	/** Sets one item's state ('' clears it) and returns the listing's states. */
	public static function set_state( $post_id, $key, $item, $state ) {
		$key    = self::key( $key );
		$guide  = self::GUIDES[ $key ];
		$states = self::states( $post_id, $key );
		if ( '' === $state ) {
			unset( $states[ $item ] );
		} else {
			$states[ $item ] = $state;
		}
		update_post_meta( (int) $post_id, $guide['meta'], 'paperwork' === $key ? array_keys( $states ) : $states );
		return $states;
	}

	public static function register_routes() {
		$item = array(
			'type'     => 'string',
			'required' => true,
		);
		// The original Paperwork route: { item, done }.
		register_rest_route(
			Rest::NAMESPACE_V1,
			'/my/listings/(?P<id>\d+)/paperwork',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'rest_read' ),
					'permission_callback' => array( Rest::class, 'is_owner' ),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'rest_mark' ),
					'permission_callback' => array( Rest::class, 'is_owner' ),
					'args'                => array(
						'item' => $item,
						'done' => array(
							'type'     => 'boolean',
							'required' => true,
						),
					),
				),
			)
		);
		// Any guide: { item, state } where state is '' or one of the guide's states.
		register_rest_route(
			Rest::NAMESPACE_V1,
			'/my/listings/(?P<id>\d+)/checklist/(?P<guide>' . implode( '|', array_keys( self::GUIDES ) ) . ')',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'rest_states' ),
					'permission_callback' => array( Rest::class, 'is_owner' ),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'rest_set_state' ),
					'permission_callback' => array( Rest::class, 'is_owner' ),
					'args'                => array(
						'item'  => $item,
						'state' => array(
							'type'     => 'string',
							'required' => true,
						),
					),
				),
			)
		);
	}

	public static function rest_read( \WP_REST_Request $request ) {
		return rest_ensure_response( array( 'done' => self::done( (int) $request['id'] ) ) );
	}

	public static function rest_mark( \WP_REST_Request $request ) {
		$item = sanitize_key( (string) $request['item'] );
		if ( ! in_array( $item, self::item_ids( 'paperwork' ), true ) ) {
			return self::unknown_item();
		}
		$states = self::set_state( (int) $request['id'], 'paperwork', $item, $request['done'] ? 'done' : '' );
		return rest_ensure_response( array( 'done' => array_keys( $states ) ) );
	}

	public static function rest_states( \WP_REST_Request $request ) {
		return rest_ensure_response( array( 'states' => (object) self::states( (int) $request['id'], (string) $request['guide'] ) ) );
	}

	public static function rest_set_state( \WP_REST_Request $request ) {
		$key   = self::key( (string) $request['guide'] );
		$item  = sanitize_key( (string) $request['item'] );
		$state = (string) $request['state'];
		if ( ! in_array( $item, self::item_ids( $key ), true ) ) {
			return self::unknown_item();
		}
		if ( '' !== $state && ! in_array( $state, self::GUIDES[ $key ]['states'], true ) ) {
			return new \WP_Error( 'fsbo_bad_state', __( 'That status is not one this checklist uses.', 'dos-fsbo-core' ), array( 'status' => 400 ) );
		}
		return rest_ensure_response( array( 'states' => (object) self::set_state( (int) $request['id'], $key, $item, $state ) ) );
	}

	private static function unknown_item() {
		return new \WP_Error( 'fsbo_unknown_item', __( 'That checklist item no longer exists. Reload the page.', 'dos-fsbo-core' ), array( 'status' => 400 ) );
	}
}
