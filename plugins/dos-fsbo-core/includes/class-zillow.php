<?php
/**
 * Zillow homes: owner listings found on Zillow, shown as short-term filler until a city has
 * enough owner listings of its own.
 *
 * A Zillow home is an ordinary fsbo_listing post with source = zillow. It stores facts only
 * (address, location, price, beds, baths, sqft, lot, year built, type) plus our own market
 * analysis as JSON in _fsbo_cma. Nothing from Zillow is shown: no photos, no description, no
 * Zestimate. The card links to our analysis page, which has one button out to the listing and a form
 * for buyers (see Held_Messages).
 *
 * This class holds the import route, the visibility rules (sitewide switch and per-city limit),
 * the page and card output, the admin list additions and the sitemap/REST exclusions.
 *
 * @package FSBO
 */

namespace FSBO;

defined( 'ABSPATH' ) || exit;

final class Zillow {

	const CMA_META      = '_fsbo_cma';
	const SEEN_META     = '_fsbo_zillow_seen_ts';
	const SUPERSEDED    = '_fsbo_superseded_by';
	/** On the owner listing: slugs of the Zillow homes it replaced, so their URLs still 301 after the trash is emptied. */
	const REPLACED_SLUG = '_fsbo_replaced_slug';
	/** On the owner listing: the Zillow page of the home it replaced, and the seller's switch to hide the link to it. */
	const TWIN_URL      = '_fsbo_twin_zillow_url';
	const HIDE_LINK     = '_fsbo_hide_zillow_link';
	const RESOLVED_OPTION = 'fsbo_twins_resolved_0111';
	/** Owner-listing statuses that replace a Zillow home at the same address. */
	const BLOCKING      = array( 'publish', 'fsbo_under_contract', 'fsbo_paused', 'fsbo_sold' );
	const COUNTS_KEY    = 'fsbo_zillow_owner_counts';
	const MAX_BATCH     = 500;
	const DEFAULT_LIMIT = 3;

	public static function hooks() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'init', array( __CLASS__, 'maybe_resolve_twins' ), 21 );
		add_action( 'init', array( Repository::class, 'maybe_backfill_address_keys' ), 20 );
		add_action( 'wp_insert_post', array( __CLASS__, 'default_source' ), 10, 3 );
		add_action( 'template_redirect', array( __CLASS__, 'redirect_invisible' ), 1 );
		add_filter( 'wp_sitemaps_posts_query_args', array( __CLASS__, 'sitemap_args' ), 10, 2 );
		add_filter( 'rest_' . Data_Model::POST_TYPE . '_query', array( __CLASS__, 'rest_query' ) );
		add_filter( 'rest_post_search_query', array( __CLASS__, 'rest_query' ) );
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'rest_single' ), 10, 3 );
		add_action( 'pre_get_posts', array( __CLASS__, 'search_filter' ) );
		add_action( 'deleted_post', array( __CLASS__, 'on_deleted' ) );
		add_action( 'wp_head', array( __CLASS__, 'head_style' ), 20 );
		add_filter( 'body_class', array( __CLASS__, 'body_class' ) );
		foreach ( array( 'fsbo_zillow_enabled', 'fsbo_zillow_city_limit', Held_Messages::OPTION ) as $option ) {
			add_action( 'update_option_' . $option, array( __CLASS__, 'purge_all' ) );
			add_action( 'add_option_' . $option, array( __CLASS__, 'purge_all' ) );
		}

		if ( is_admin() ) {
			$type = Data_Model::POST_TYPE;
			add_filter( "manage_{$type}_posts_columns", array( __CLASS__, 'admin_columns' ), 20 );
			add_action( "manage_{$type}_posts_custom_column", array( __CLASS__, 'admin_column_value' ), 10, 2 );
			add_filter( "views_edit-{$type}", array( __CLASS__, 'admin_views' ), 20 );
			add_action( 'pre_get_posts', array( __CLASS__, 'admin_filter' ) );
		}
	}

	/* ---------- Identity ---------- */

	/** True for a Zillow home. A missing source means an owner listing. */
	public static function is_zillow( $post ) {
		$id = $post instanceof \WP_Post ? (int) $post->ID : (int) $post;
		return $id > 0 && 'zillow' === get_post_meta( $id, Fields::meta_key( 'source' ), true );
	}

	/* ---------- Owner listings replace their Zillow twin ---------- */

	/** True for an owner (not Zillow) listing in a status that takes over its Zillow twin. */
	public static function blocks_twin( $post ) {
		return $post && Data_Model::POST_TYPE === $post->post_type && in_array( $post->post_status, self::BLOCKING, true ) && ! self::is_zillow( $post );
	}

	/** ID of the owner listing at this address key that blocks a Zillow home, or 0. */
	public static function owner_twin( $addr_key ) {
		if ( '' === (string) $addr_key ) {
			return 0;
		}
		$ids = get_posts(
			array(
				'post_type'      => Data_Model::POST_TYPE,
				'post_status'    => self::BLOCKING,
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					'relation' => 'AND',
					array(
						'key'   => Fields::ADDR_KEY_META,
						'value' => $addr_key,
					),
					self::not_zillow_meta_query(),
				),
			)
		);
		return $ids ? (int) $ids[0] : 0;
	}

	/** ID of the live (published) Zillow home at this address key, or 0. */
	public static function home_at( $addr_key ) {
		if ( '' === (string) $addr_key ) {
			return 0;
		}
		$ids = get_posts(
			array(
				'post_type'      => Data_Model::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					'relation' => 'AND',
					array(
						'key'   => Fields::ADDR_KEY_META,
						'value' => $addr_key,
					),
					array(
						'key'   => Fields::meta_key( 'source' ),
						'value' => 'zillow',
					),
				),
			)
		);
		return $ids ? (int) $ids[0] : 0;
	}

	/** Zillow homes with the same address key: live ones, plus trashed ones this owner listing superseded. */
	public static function twins_of( $owner, $statuses = null ) {
		$key = (string) get_post_meta( $owner->ID, Fields::ADDR_KEY_META, true );
		if ( '' === $key ) {
			return array();
		}
		return get_posts(
			array(
				'post_type'      => Data_Model::POST_TYPE,
				'post_status'    => null === $statuses ? array_merge( array_keys( Data_Model::statuses() ), array( 'trash' ) ) : $statuses,
				'posts_per_page' => 20,
				'no_found_rows'  => true,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					'relation' => 'AND',
					array(
						'key'   => Fields::ADDR_KEY_META,
						'value' => $key,
					),
					array(
						'key'   => Fields::meta_key( 'source' ),
						'value' => 'zillow',
					),
				),
			)
		);
	}

	/** Only a zillow.com page is ever kept or linked. */
	public static function valid_zillow_url( $url ) {
		$url = esc_url_raw( (string) $url, array( 'https' ) );
		return 0 === strpos( $url, 'https://www.zillow.com/' ) ? $url : '';
	}

	/** Copy a replaced Zillow home's page onto the owner listing for the "Also listed on Zillow" link. The newest wins. */
	private static function remember_zillow_url( $owner_id, $twin_id ) {
		$url = self::valid_zillow_url( get_post_meta( $twin_id, Fields::meta_key( 'zillow_url' ), true ) );
		if ( '' !== $url ) {
			update_post_meta( $owner_id, self::TWIN_URL, $url );
		}
	}

	/** The link to show on an owner listing's page, or ''. */
	public static function twin_link( $post_id ) {
		if ( self::is_zillow( $post_id ) || get_post_meta( $post_id, self::HIDE_LINK, true ) ) {
			return '';
		}
		return self::valid_zillow_url( get_post_meta( $post_id, self::TWIN_URL, true ) );
	}

	/**
	 * One time (0.11.1): owner listings that were already live next to their Zillow twin before the address
	 * keys existed take over now, instead of waiting for the next import.
	 */
	public static function maybe_resolve_twins() {
		if ( get_option( self::RESOLVED_OPTION ) ) {
			return;
		}
		// The keys come first; the backfill is a no-op once it has run.
		Repository::maybe_backfill_address_keys();
		$ids   = get_posts(
			array(
				'post_type'      => Data_Model::POST_TYPE,
				'post_status'    => self::BLOCKING,
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_query'     => self::not_zillow_meta_query(), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			)
		);
		$count = 0;
		foreach ( $ids as $id ) {
			$count += self::supersede_twins( get_post( $id ), false );
		}
		update_option( self::RESOLVED_OPTION, 1 );
		if ( $count ) {
			self::purge_all();
		}
	}

	private static function remember_slug( $owner_id, $slug ) {
		if ( '' !== (string) $slug && ! in_array( $slug, (array) get_post_meta( $owner_id, self::REPLACED_SLUG ), true ) ) {
			add_post_meta( $owner_id, self::REPLACED_SLUG, $slug );
		}
	}

	/** An owner listing took the address: trash its live Zillow twins and remember who replaced them. */
	public static function supersede_twins( $owner, $purge = true ) {
		$count = 0;
		foreach ( self::twins_of( $owner, array( 'publish' ) ) as $twin ) {
			update_post_meta( $twin->ID, self::SUPERSEDED, (int) $owner->ID );
			self::remember_slug( $owner->ID, $twin->post_name );
			self::remember_zillow_url( $owner->ID, $twin->ID );
			if ( wp_trash_post( $twin->ID ) ) {
				++$count;
			}
		}
		if ( $count && $purge ) {
			self::purge_all();
		}
		// Messages buyers left on the Zillow home now have an owner to go to.
		Held_Messages::deliver( $owner );
		return $count;
	}

	/** Every other listing gets source = owner when it is first saved, so grid sorting has a clean key. */
	public static function default_source( $post_id, $post, $update ) {
		if ( $update || ! $post || Data_Model::POST_TYPE !== $post->post_type || metadata_exists( 'post', $post_id, Fields::meta_key( 'source' ) ) ) {
			return;
		}
		update_post_meta( $post_id, Fields::meta_key( 'source' ), 'owner' );
	}

	/** Meta query for "not a Zillow home": source is owner, or never set. */
	public static function not_zillow_meta_query() {
		return array(
			'relation' => 'OR',
			array(
				'key'     => Fields::meta_key( 'source' ),
				'value'   => 'zillow',
				'compare' => '!=',
			),
			array(
				'key'     => Fields::meta_key( 'source' ),
				'compare' => 'NOT EXISTS',
			),
		);
	}

	/**
	 * Grid meta query. Every listing is stamped with a source (new ones on save, old ones by the
	 * 0.9.0 upgrade), so one named clause sorts owner before zillow. With the switch off the clause
	 * itself leaves Zillow homes out, so no ID list is needed.
	 */
	public static function grid_meta_query() {
		$clause = array( 'key' => Fields::meta_key( 'source' ) );
		if ( self::enabled() ) {
			$clause['compare'] = 'EXISTS';
		} else {
			$clause['value']   = 'zillow';
			$clause['compare'] = '!=';
		}
		return array( 'src' => $clause );
	}

	/** Cache purge for hosts running LiteSpeed (a no-op elsewhere). */
	public static function purge_all() {
		do_action( 'litespeed_purge_all' );
	}

	/* ---------- Visibility ---------- */

	public static function enabled() {
		return (bool) get_option( 'fsbo_zillow_enabled', false );
	}

	public static function city_limit() {
		return max( 0, (int) get_option( 'fsbo_zillow_city_limit', self::DEFAULT_LIMIT ) );
	}

	/** Live owner listings per city term ID. Cached; cleared by Repository::on_status_change. */
	public static function owner_counts() {
		$cached = get_transient( self::COUNTS_KEY );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$counts = array();
		$ids    = get_posts(
			array(
				'post_type'      => Data_Model::POST_TYPE,
				'post_status'    => Data_Model::live_statuses(),
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_query'     => self::not_zillow_meta_query(), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			)
		);
		if ( $ids ) {
			$rows = wp_get_object_terms( $ids, Data_Model::TAXONOMY, array( 'fields' => 'all_with_object_id' ) );
			foreach ( is_wp_error( $rows ) ? array() : $rows as $row ) {
				$tid            = (int) $row->term_id;
				$counts[ $tid ] = ( isset( $counts[ $tid ] ) ? $counts[ $tid ] : 0 ) + 1;
			}
		}
		set_transient( self::COUNTS_KEY, $counts, DAY_IN_SECONDS );
		return $counts;
	}

	/** @var bool Whether the shutdown check for a changed set of full cities is already queued. */
	private static $watching = false;

	/** @var int[]|null hidden_ids() for this request. */
	private static $hidden = null;

	public static function clear_counts() {
		delete_transient( self::COUNTS_KEY );
		self::$hidden = null;
		if ( ! self::$watching ) {
			self::$watching = true;
			add_action( 'shutdown', array( __CLASS__, 'check_full_terms' ) );
		}
	}

	/** When the cities that reached the limit change, the cached grids are stale: purge. */
	public static function check_full_terms() {
		$full = array_map( 'intval', self::full_city_terms() );
		sort( $full );
		if ( get_option( 'fsbo_zillow_full_terms', array() ) !== $full ) {
			update_option( 'fsbo_zillow_full_terms', $full, false );
			self::purge_all();
		}
	}

	public static function on_deleted( $post_id ) {
		if ( Data_Model::POST_TYPE === get_post_type( $post_id ) ) {
			self::clear_counts();
		}
	}

	/** City term IDs that have reached the limit (empty when the limit is 0). */
	private static function full_city_terms() {
		$limit = self::city_limit();
		if ( $limit < 1 ) {
			return array();
		}
		return array_keys( array_filter( self::owner_counts(), static function ( $count ) use ( $limit ) {
			return $count >= $limit;
		} ) );
	}

	/** Whether the public may see this listing. Owner listings always pass. */
	public static function is_visible( $post ) {
		$post = $post instanceof \WP_Post ? $post : get_post( (int) $post );
		if ( ! $post || ! self::is_zillow( $post ) ) {
			return true;
		}
		if ( ! self::enabled() ) {
			return false;
		}
		$full = self::full_city_terms();
		if ( $full ) {
			$terms = wp_get_object_terms( $post->ID, Data_Model::TAXONOMY, array( 'fields' => 'ids' ) );
			if ( ! is_wp_error( $terms ) && array_intersect( array_map( 'intval', $terms ), $full ) ) {
				return false;
			}
		}
		return true;
	}

	/** IDs of live Zillow homes the public may not see right now. For post__not_in. */
	public static function hidden_ids() {
		if ( null !== self::$hidden ) {
			return self::$hidden;
		}
		$args = array(
			'post_type'      => Data_Model::POST_TYPE,
			'post_status'    => Data_Model::live_statuses(),
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				array(
					'key'   => Fields::meta_key( 'source' ),
					'value' => 'zillow',
				),
			),
		);
		if ( self::enabled() ) {
			$full = self::full_city_terms();
			if ( ! $full ) {
				self::$hidden = array();
				return self::$hidden;
			}
			$args['tax_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
				array(
					'taxonomy' => Data_Model::TAXONOMY,
					'field'    => 'term_id',
					'terms'    => $full,
				),
			);
		}
		self::$hidden = array_map( 'intval', get_posts( $args ) );
		return self::$hidden;
	}

	/** A Zillow home the public may not see goes to its city page (it may come back, so 302). */
	public static function redirect_invisible() {
		if ( ! is_singular( Data_Model::POST_TYPE ) ) {
			return;
		}
		$post = get_queried_object();
		if ( ! $post instanceof \WP_Post || ! in_array( $post->post_status, Data_Model::live_statuses(), true ) || self::is_visible( $post ) ) {
			return;
		}
		wp_safe_redirect( Public_Pages::city_page_url( $post ), 302 );
		exit;
	}

	/** Hidden Zillow homes stay out of the core sitemap. */
	public static function sitemap_args( $args, $post_type ) {
		if ( Data_Model::POST_TYPE !== $post_type ) {
			return $args;
		}
		$hidden = self::hidden_ids();
		if ( $hidden ) {
			$args['post__not_in'] = array_merge( isset( $args['post__not_in'] ) ? (array) $args['post__not_in'] : array(), $hidden ); // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in
		}
		return $args;
	}

	/** wp/v2 (listings and search) shows only what the pages would show, unless the caller is a moderator. */
	public static function rest_query( $args ) {
		if ( current_user_can( 'edit_others_fsbo_listings' ) ) {
			return $args;
		}
		$hidden = self::hidden_ids();
		if ( $hidden ) {
			$args['post__not_in'] = array_merge( isset( $args['post__not_in'] ) ? (array) $args['post__not_in'] : array(), $hidden ); // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in
			if ( ! empty( $args['post__in'] ) ) {
				$args['post__in'] = array_values( array_diff( array_map( 'intval', (array) $args['post__in'] ), $hidden ) );
				if ( ! $args['post__in'] ) {
					$args['post__in'] = array( 0 );
				}
			}
		}
		return $args;
	}

	/** GET /wp/v2/listings/<id> of a hidden Zillow home is a 404 for the public. */
	public static function rest_single( $result, $server, $request ) {
		if ( null !== $result || 'GET' !== $request->get_method() || ! preg_match( '#^/wp/v2/listings/(\d+)$#', $request->get_route(), $m ) || current_user_can( 'edit_others_fsbo_listings' ) ) {
			return $result;
		}
		$post = get_post( (int) $m[1] );
		if ( $post && Data_Model::POST_TYPE === $post->post_type && ! self::is_visible( $post ) ) {
			return new \WP_Error( 'rest_post_invalid_id', __( 'Invalid post ID.', 'dos-fsbo-core' ), array( 'status' => 404 ) );
		}
		return $result;
	}

	/** Hidden Zillow homes stay out of the site's front-end search. */
	public static function search_filter( $query ) {
		if ( is_admin() || ! $query->is_main_query() || ! $query->is_search() || current_user_can( 'edit_others_fsbo_listings' ) ) {
			return;
		}
		$hidden = self::hidden_ids();
		if ( $hidden ) {
			$query->set( 'post__not_in', array_merge( (array) $query->get( 'post__not_in' ), $hidden ) );
		}
	}

	/* ---------- Import route ---------- */

	public static function register_routes() {
		register_rest_route(
			Rest::NAMESPACE_V1,
			'/import/zillow',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'import' ),
				'permission_callback' => array( __CLASS__, 'can_import' ),
				'args'                => array(
					'complete' => array( 'type' => 'boolean', 'description' => 'True when the batch is the full current list: Zillow homes missing from it are removed.' ),
					'listings' => array( 'type' => 'array', 'required' => true, 'description' => 'Up to 500 homes: zpid, street, unit, city, state, zip, lat, lng, price, beds, baths, sqft, lot_sqft, year_built, ptype, cma.' ),
				),
			)
		);
	}

	public static function can_import() {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error( 'fsbo_not_logged_in', __( 'Log in to continue.', 'dos-fsbo-core' ), array( 'status' => 401 ) );
		}
		if ( ! current_user_can( 'edit_others_fsbo_listings' ) ) {
			return new \WP_Error( 'fsbo_forbidden', __( 'Only the site administrator can import listings.', 'dos-fsbo-core' ), array( 'status' => 403 ) );
		}
		return true;
	}

	/** Property type from Zillow's name to ours. */
	public static function map_type( $ptype ) {
		$key = preg_replace( '/[^a-z]/', '', strtolower( is_scalar( $ptype ) ? (string) $ptype : '' ) );
		$map = array(
			'singlefamily' => 'house',
			'condo'        => 'condo',
			'apartment'    => 'condo',
			'townhome'     => 'townhouse',
			'townhouse'    => 'townhouse',
			'multifamily'  => 'multi_family',
			'manufactured' => 'manufactured',
			'lot'          => 'land',
			'land'         => 'land',
		);
		return isset( $map[ $key ] ) ? $map[ $key ] : 'other';
	}

	public static function zillow_url( $zpid ) {
		return 'https://www.zillow.com/homedetails/' . $zpid . '_zpid/';
	}

	public static function import( \WP_REST_Request $request ) {
		$json     = $request->get_json_params();
		$json     = is_array( $json ) ? $json : (array) $request->get_body_params();
		$listings = isset( $json['listings'] ) ? $json['listings'] : null;
		if ( ! is_array( $listings ) ) {
			return new \WP_Error( 'fsbo_bad_import', __( 'Send a "listings" list.', 'dos-fsbo-core' ), array( 'status' => 400 ) );
		}
		if ( count( $listings ) > self::MAX_BATCH ) {
			/* translators: %d: maximum number of homes per request. */
			return new \WP_Error( 'fsbo_import_too_big', sprintf( __( 'Send at most %d homes per request.', 'dos-fsbo-core' ), self::MAX_BATCH ), array( 'status' => 400 ) );
		}
		$complete = ! empty( $json['complete'] ) && rest_sanitize_boolean( $json['complete'] );
		$force    = ! empty( $json['force'] ) && rest_sanitize_boolean( $json['force'] );

		$existing = self::zpid_map();
		$author   = get_current_user_id();
		$out      = array(
			'created' => 0,
			'updated' => 0,
			'removed' => 0,
			'skipped' => array(),
			'warnings' => array(),
			'superseded' => 0,
			'live'    => 0,
		);
		$in_batch = array();
		$done     = array();
		$trashed  = 0;

		foreach ( $listings as $row ) {
			$zpid = is_array( $row ) && isset( $row['zpid'] ) && is_scalar( $row['zpid'] ) ? trim( (string) $row['zpid'] ) : '';
			if ( '' === $zpid || ! ctype_digit( $zpid ) || strlen( $zpid ) > 20 ) {
				$out['skipped'][] = array( 'zpid' => $zpid, 'reason' => 'bad zpid' );
				continue;
			}
			$in_batch[ $zpid ] = true;
			if ( isset( $done[ $zpid ] ) ) {
				$out['skipped'][] = array( 'zpid' => $zpid, 'reason' => 'duplicate zpid in this request' );
				continue;
			}
			$result = self::import_one( $row, $zpid, isset( $existing[ $zpid ] ) ? $existing[ $zpid ] : 0, $author );
			if ( isset( $result['skip'] ) ) {
				$out['skipped'][] = array( 'zpid' => $zpid, 'reason' => $result['skip'] );
				// Listed with an agent: left out on purpose, so it is not "missing" from the feed either.
				if ( ! empty( $result['agent'] ) ) {
					unset( $in_batch[ $zpid ] );
					$done[ $zpid ] = true;
					continue;
				}
				// Narrowing the service area should remove homes that fall outside it; other bad data keeps the home.
				if ( ! empty( $result['area'] ) ) {
					unset( $in_batch[ $zpid ] );
				}
				// An owner listing here replaces the home: it is not "missing" from the feed, it is superseded.
				if ( ! empty( $result['superseded'] ) ) {
					unset( $in_batch[ $zpid ] );
					$done[ $zpid ] = true;
					++$out['superseded'];
					if ( ! empty( $result['trashed'] ) ) {
						++$trashed;
					}
				}
				continue;
			}
			$done[ $zpid ]    = true;
			$out[ $result['kind'] ]++;
			if ( ! empty( $result['note'] ) ) {
				$out['warnings'][] = array( 'zpid' => $zpid, 'reason' => $result['note'] );
			}
		}

		if ( $complete ) {
			$gone = $in_batch ? self::missing_ids( $in_batch ) : array();
			$live = self::live_count();
			if ( ! $in_batch ) {
				$out['complete_ignored'] = 'no valid zpid in the batch';
			} elseif ( ! $force && count( $gone ) * 2 > $live ) {
				$out['complete_ignored'] = sprintf( 'would remove %1$d of %2$d live Zillow homes; send "force": true to confirm', count( $gone ), $live );
			} else {
				foreach ( $gone as $id ) {
					if ( wp_trash_post( $id ) ) {
						++$out['removed'];
					}
				}
			}
		}
		if ( $out['created'] + $out['updated'] + $out['removed'] + $trashed > 0 ) {
			self::purge_all();
		}
		$out['live'] = self::live_count();
		return rest_ensure_response( $out );
	}

	/** zpid => post ID for every Zillow home in any status, trash included. */
	private static function zpid_map() {
		$ids = get_posts(
			array(
				'post_type'      => Data_Model::POST_TYPE,
				'post_status'    => array_merge( array_keys( Data_Model::statuses() ), array( 'trash' ) ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'orderby'        => 'ID',
				'order'          => 'DESC',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'     => Fields::meta_key( 'zpid' ),
						'compare' => 'EXISTS',
					),
				),
			)
		);
		update_postmeta_cache( $ids );
		$map = array();
		foreach ( $ids as $id ) {
			$map[ (string) get_post_meta( $id, Fields::meta_key( 'zpid' ), true ) ] = (int) $id;
		}
		return $map;
	}

	/**
	 * Create or update one home.
	 *
	 * @return array {kind: created|updated, note?: string} or {skip: reason}
	 */
	private static function import_one( $row, $zpid, $post_id, $author ) {
		// The agent listing watch took this home off the site: it stays off until the site owner brings it back.
		if ( Watch::is_blocked( $zpid ) || ( $post_id && get_post_meta( $post_id, Watch::LISTED_META, true ) ) ) {
			return array( 'skip' => 'listed with an agent', 'agent' => true );
		}
		$names = array( 'street', 'unit', 'city', 'state', 'zip', 'lat', 'lng', 'price', 'beds', 'baths', 'sqft', 'lot_sqft', 'year_built', 'property_type' );
		$input = array();
		foreach ( $names as $name ) {
			if ( isset( $row[ $name ] ) && '' !== $row[ $name ] && null !== $row[ $name ] ) {
				$input[ $name ] = $row[ $name ];
			}
		}
		// A zero in these means "not known" in a feed.
		foreach ( array( 'lat', 'lng', 'price', 'sqft', 'lot_sqft', 'year_built' ) as $name ) {
			if ( isset( $input[ $name ] ) && is_numeric( $input[ $name ] ) && 0.0 === (float) $input[ $name ] ) {
				unset( $input[ $name ] );
			}
		}
		$input['property_type'] = self::map_type( isset( $row['ptype'] ) ? $row['ptype'] : '' );

		$clean = Fields::sanitize_set( $input, $names );
		if ( $clean['errors'] ) {
			return array( 'skip' => 'invalid ' . implode( ', ', array_keys( $clean['errors'] ) ) );
		}
		$values = $clean['values'];
		foreach ( array( 'street', 'city', 'state' ) as $name ) {
			if ( empty( $values[ $name ] ) ) {
				return array( 'skip' => 'missing ' . $name );
			}
		}
		$area = Fields::service_area();
		if ( Fields::area_errors( $values ) || ( $area['zips'] && empty( $values['zip'] ) ) ) {
			return array( 'skip' => 'outside the service area', 'area' => true );
		}
		// An owner listing on this site at the same address replaces the Zillow home: skip it, and trash it if it is live.
		$twin = self::owner_twin( Fields::address_key( $values ) );
		if ( $twin ) {
			$trashed = false;
			if ( $post_id && 'trash' !== get_post_status( $post_id ) ) {
				update_post_meta( $post_id, self::SUPERSEDED, $twin );
				self::remember_slug( $twin, get_post_field( 'post_name', $post_id ) );
				self::remember_zillow_url( $twin, $post_id );
				$trashed = (bool) wp_trash_post( $post_id );
			}
			return array( 'skip' => 'owner listing on this site', 'superseded' => true, 'trashed' => $trashed );
		}
		// The feed is the truth: a field it no longer sends is cleared.
		foreach ( $names as $name ) {
			if ( ! isset( $values[ $name ] ) ) {
				$values[ $name ] = '';
			}
		}
		$values['source']     = 'zillow';
		$values['zpid']       = $zpid;
		$values['zillow_url'] = self::zillow_url( $zpid );
		$title                = $values['street'] . ', ' . $values['city'];

		$cma  = null;
		$note = '';
		if ( is_array( $row ) && array_key_exists( 'cma', $row ) && null !== $row['cma'] ) {
			$cma = Analysis::valid_cma( $row['cma'] );
			if ( null === $cma ) {
				$note = 'bad cma (home imported without a new analysis)';
			}
		}

		if ( $post_id ) {
			$post    = get_post( $post_id );
			// A draft with no import stamp is a new home an interrupted import never published.
			$stranded = 'draft' === $post->post_status && ! metadata_exists( 'post', $post_id, self::SEEN_META );
			$restore  = 'trash' === $post->post_status || $stranded;
			if ( 'trash' === $post->post_status ) {
				// WordPress brings a trashed post back as a draft; it is published again below.
				wp_untrash_post( $post_id );
			}
			// No owner listing blocks it any more (or never did): clear the old replacement mark.
			delete_post_meta( $post_id, self::SUPERSEDED );
			if ( $post->post_title !== $title ) {
				wp_update_post( array( 'ID' => $post_id, 'post_title' => $title ) );
			}
			Repository::save_fields( $post_id, $values );
			// A home an admin parked in some other status stays there. Only live and trashed ones are managed here.
			if ( $restore ) {
				wp_update_post( array( 'ID' => $post_id, 'post_status' => 'publish' ) );
			}
			$kind = 'updated';
		} else {
			$post_id = wp_insert_post(
				array(
					'post_type'    => Data_Model::POST_TYPE,
					'post_status'  => 'draft',
					'post_author'  => $author,
					'post_title'   => $title,
					'post_content' => '',
					'meta_input'   => array( Fields::meta_key( 'source' ) => 'zillow' ),
				),
				true
			);
			if ( is_wp_error( $post_id ) ) {
				return array( 'skip' => 'could not save: ' . $post_id->get_error_message() );
			}
			Repository::save_fields( $post_id, $values );
			// Published last, so the status hook sees the city and purges the right page.
			wp_update_post( array( 'ID' => $post_id, 'post_status' => 'publish' ) );
			$kind = 'created';
		}

		update_post_meta( $post_id, self::SEEN_META, time() );
		if ( null !== $cma ) {
			// Meta values are unslashed on the way in; JSON has backslashes of its own.
			update_post_meta( $post_id, self::CMA_META, wp_slash( wp_json_encode( $cma ) ) );
		}
		return array( 'kind' => $kind, 'note' => $note );
	}

	/** IDs of live Zillow homes whose zpid was not in the batch. */
	private static function missing_ids( array $in_batch ) {
		$gone = array();
		$ids  = get_posts(
			array(
				'post_type'      => Data_Model::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'   => Fields::meta_key( 'source' ),
						'value' => 'zillow',
					),
				),
			)
		);
		foreach ( $ids as $id ) {
			if ( ! isset( $in_batch[ (string) get_post_meta( $id, Fields::meta_key( 'zpid' ), true ) ] ) ) {
				$gone[] = (int) $id;
			}
		}
		return $gone;
	}

	public static function live_count() {
		$query = new \WP_Query(
			array(
				'post_type'      => Data_Model::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'   => Fields::meta_key( 'source' ),
						'value' => 'zillow',
					),
				),
			)
		);
		return (int) $query->found_posts;
	}

	/* ---------- The stored analysis ---------- */

	/** The decoded _fsbo_cma object, or null when it is missing or invalid. */
	public static function cma( $post_id ) {
		$raw  = get_post_meta( $post_id, self::CMA_META, true );
		$data = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : null;
		return Analysis::valid_cma( $data );
	}

	/** Round a price the way tools/cma/cma.js does: $10,000 steps from $1M, else $5,000. */
	public static function round_price( $value ) {
		$value = (float) $value;
		$step  = $value >= 1000000 ? 10000 : 5000;
		return (int) ( round( $value / $step ) * $step );
	}

	/** "3.2 a day" or "about 1 every 12 days". Ported from rateWords in tools/cma/cma.js. */
	public static function rate_words( $per_day ) {
		$per_day = (float) $per_day;
		if ( ! ( $per_day > 0 ) ) {
			return __( 'none', 'dos-fsbo-core' );
		}
		if ( $per_day >= 1 ) {
			/* translators: %s: number of homes per day, e.g. 3.2. */
			return sprintf( __( '%s a day', 'dos-fsbo-core' ), (string) ( round( $per_day * 10 ) / 10 ) );
		}
		$every = (int) round( 1 / $per_day );
		if ( $every <= 1 ) {
			return __( 'about 1 a day', 'dos-fsbo-core' );
		}
		/* translators: %d: number of days. */
		return sprintf( __( 'about 1 every %d days', 'dos-fsbo-core' ), $every );
	}

	/* ---------- Card ---------- */

	/** ID of the city page's featured image, else the fallback card image setting, else 0. Used by the card photo and og:image only. */
	public static function city_image_id( $post ) {
		$page  = Public_Pages::city_page_id( $post );
		$image = $page ? (int) get_post_thumbnail_id( $page ) : 0;
		if ( $image ) {
			return $image;
		}
		$fallback = (int) get_option( 'fsbo_card_fallback_image', 0 );
		if ( ! $fallback || ! wp_attachment_is_image( $fallback ) ) {
			return 0;
		}
		// A real image file, not just an attachment row that claims to be one.
		$path = get_attached_file( $fallback );
		return $path && is_readable( $path ) && wp_get_image_mime( $path ) ? $fallback : 0;
	}

	/** Photo area of a Zillow card: the city's image (or a plain panel), the badge and the type mark. */
	public static function card_photo_html( $post ) {
		$html  = '<span class="fsbo-card-photo">';
		$image = self::city_image_id( $post );
		if ( $image ) {
			$html .= wp_get_attachment_image( $image, 'fsbo_card', false, array_merge( array( 'alt' => '' ), Public_Pages::card_img_attrs() ) );
		}
		$html .= '<span class="fsbo-badge">' . esc_html__( 'Listed by owner on Zillow', 'dos-fsbo-core' ) . '</span>';
		$html .= self::type_mark( (string) Repository::get_field( $post->ID, 'property_type' ) );
		return $html . '</span>';
	}

	/** A small one-color house, condo, townhouse or multi-family icon. */
	private static function type_mark( $type ) {
		$icons = array(
			'house'        => array( __( 'House', 'dos-fsbo-core' ), 'M3 11l9-7 9 7M5 10v10h14V10M10 20v-5h4v5' ),
			'condo'        => array( __( 'Condo', 'dos-fsbo-core' ), 'M6 21V4h12v17M3 21h18M9 8h2M13 8h2M9 12h2M13 12h2M10 21v-4h4v4' ),
			'townhouse'    => array( __( 'Townhouse', 'dos-fsbo-core' ), 'M2 21V12l5-4 5 4v9M12 12l5-4 5 4v9M2 21h20M5 21v-4h3v4M16 21v-4h3v4' ),
			'multi_family' => array( __( 'Multi-family', 'dos-fsbo-core' ), 'M3 21V9l9-5 9 5v12M3 21h18M7 21v-5h3v5M14 21v-5h3v5M7 11h3M14 11h3' ),
			'manufactured' => array( __( 'House', 'dos-fsbo-core' ), 'M3 11l9-7 9 7M5 10v10h14V10M10 20v-5h4v5' ),
		);
		if ( ! isset( $icons[ $type ] ) ) {
			return '';
		}
		list( $label, $path ) = $icons[ $type ];
		return '<span class="fsbo-card-type"><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" role="img" aria-label="' . esc_attr( $label ) . '"><path d="' . esc_attr( $path ) . '"/></svg></span>';
	}

	/* ---------- Page ---------- */

	/** Facts the analysis rests on: "3 bd · 2 ba · 1,051 sq ft · built 1944 · lot 6,428 sq ft". */
	/**
	 * The home facts the estimate used, as chips: [before, number, after], e.g. ['', '2', 'beds'] or ['built', '1961', ''].
	 * Layout B (Department of Search LLC, 2026-12-05): easier to see than the one grey line they replaced.
	 */
	private static function facts_used( $id ) {
		$parts = array();
		$beds  = Repository::get_field( $id, 'beds' );
		if ( '' !== $beds ) {
			$parts[] = array( '', Public_Pages::number( $beds ), 1.0 === (float) $beds ? __( 'bed', 'dos-fsbo-core' ) : __( 'beds', 'dos-fsbo-core' ) );
		}
		$baths = Repository::get_field( $id, 'baths' );
		if ( '' !== $baths ) {
			$parts[] = array( '', Public_Pages::number( $baths ), 1.0 === (float) $baths ? __( 'bath', 'dos-fsbo-core' ) : __( 'baths', 'dos-fsbo-core' ) );
		}
		$sqft = Repository::get_field( $id, 'sqft' );
		if ( '' !== $sqft ) {
			$parts[] = array( '', number_format_i18n( (int) $sqft ), __( 'sq ft', 'dos-fsbo-core' ) );
		}
		$year = Repository::get_field( $id, 'year_built' );
		if ( '' !== $year ) {
			$parts[] = array( __( 'built', 'dos-fsbo-core' ), (string) (int) $year, '' );
		}
		$lot = Repository::get_field( $id, 'lot_sqft' );
		if ( '' !== $lot ) {
			$parts[] = array( __( 'lot', 'dos-fsbo-core' ), number_format_i18n( (int) $lot ), __( 'sq ft', 'dos-fsbo-core' ) );
		}
		return $parts;
	}

	private static function facts_html( array $parts ) {
		$html = '<div class="fsbo-az-facts"><span class="fsbo-az-facts-lead">' . esc_html__( 'Home facts used', 'dos-fsbo-core' ) . '</span>';
		foreach ( $parts as $part ) {
			$html .= '<span class="fsbo-az-fact">'
				. ( '' !== $part[0] ? '<span class="fsbo-az-fact-unit">' . esc_html( $part[0] ) . '</span> ' : '' )
				. '<b>' . esc_html( $part[1] ) . '</b>'
				. ( '' !== $part[2] ? ' <span class="fsbo-az-fact-unit">' . esc_html( $part[2] ) . '</span>' : '' )
				. '</span>';
		}
		return $html . '</div>';
	}

	/**
	 * The page's header: a house icon, "Home value analysis", the street address as the page's H1, and chips
	 * for the city, the ZIP and where the home is listed. The theme's own title and date are hidden on these
	 * pages (head_style()), so this is the only heading. The Zillow link stays near the bottom, after our
	 * own calls to action (Department of Search LLC, 2026-11-13).
	 */
	public static function head_html( $id ) {
		$street = trim( Repository::get_field( $id, 'street' ) . ' ' . Repository::get_field( $id, 'unit' ) );
		$title  = '' !== $street ? $street : Repository::address_text( $id );
		if ( '' === $title ) {
			$title = get_the_title( $id );
		}
		$place = implode( ', ', array_filter( array( (string) Repository::get_field( $id, 'city' ), (string) Repository::get_field( $id, 'state' ) ) ) );
		$zip   = (string) Repository::get_field( $id, 'zip' );
		$chips = array();
		if ( '' !== $place && '' !== $street ) {
			$chips[] = $place;
		}
		if ( '' !== $zip && '' !== $street ) {
			/* translators: %s: ZIP code. */
			$chips[] = sprintf( __( 'ZIP %s', 'dos-fsbo-core' ), $zip );
		}
		$chips[] = __( 'Listed by owner on Zillow', 'dos-fsbo-core' );

		$html  = '<header class="fsbo-az-head">';
		$html .= '<span class="fsbo-az-head-icon" aria-hidden="true"><svg width="30" height="30" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" focusable="false"><path d="M3 10.5 12 3l9 7.5"/><path d="M5 9.5V21h14V9.5"/><path d="M10 21v-6h4v6"/></svg></span>';
		$html .= '<div class="fsbo-az-head-main"><p class="fsbo-az-eyebrow">' . esc_html__( 'Home value analysis', 'dos-fsbo-core' ) . '</p>';
		$html .= '<h1 class="fsbo-az-title">' . esc_html( $title ) . '</h1><p class="fsbo-az-chips">';
		foreach ( $chips as $chip ) {
			$html .= '<span class="fsbo-az-chip">' . esc_html( $chip ) . '</span>';
		}
		return $html . '</p></div></header>';
	}

	/**
	 * In the head of a Zillow home's page: hide the theme's post title and date, which head_html() replaces.
	 * Printed here, not in listings.css, because that file is enqueued while the content renders and so loads
	 * in the footer, which would flash the old title first.
	 */
	public static function head_style() {
		if ( ! is_singular( Data_Model::POST_TYPE ) || ! self::is_zillow( get_queried_object_id() ) ) {
			return;
		}
		echo '<style id="fsbo-az-head-css">body.fsbo-zillow-page article.fsbo_listing .post-content>.post-title,body.fsbo-zillow-page article.fsbo_listing .post-content>.post-meta{display:none}</style>' . "\n";
	}

	/** Body class for a Zillow home's page, which head_style() keys on. */
	public static function body_class( $classes ) {
		if ( is_singular( Data_Model::POST_TYPE ) && self::is_zillow( get_queried_object_id() ) ) {
			$classes[] = 'fsbo-zillow-page';
		}
		return $classes;
	}

	/** The analysis page for a Zillow home. The asking price is never shown here. */
	public static function single_html( $post ) {
		$id   = $post->ID;
		$cma  = self::cma( $id );
		$city = (string) Repository::get_field( $id, 'city' );
		$url  = (string) Repository::get_field( $id, 'zillow_url' );

		$html  = '<div class="fsbo-single fsbo-single--zillow">';
		$html .= self::head_html( $id );
		$html .= '<p class="fsbo-az-lede"><span class="fsbo-az-lede-icon" aria-hidden="true">i</span><span>' . esc_html__( "This home is listed for sale by its owner on Zillow. This site isn't affiliated with the owner or with Zillow.", 'dos-fsbo-core' ) . '</span></p>';

		$reach = Held_Messages::section_html( $post, $url );
		if ( '' !== $reach ) {
			$html .= '<p class="fsbo-single-jump fsbo-az-jump"><a class="fsbo-button fsbo-button-primary" href="#fsbo-interested">' . esc_html__( 'Contact the owner', 'dos-fsbo-core' ) . '</a></p>';
		}

		if ( $cma ) {
			$html .= Analysis::value_html( $cma );
		}
		$facts = self::facts_used( $id );
		if ( $facts ) {
			$html .= self::facts_html( $facts );
		}
		if ( $cma ) {
			$html .= Analysis::speed_html( $cma, (string) Repository::get_field( $id, 'zip' ) );
			$html .= Analysis::comps_html( $cma );
		} else {
			$html .= '<p class="fsbo-az-wait">' . esc_html__( 'Our market analysis for this home is being prepared.', 'dos-fsbo-core' ) . '</p>';
		}

		$account = Lifecycle::page_url( 'account' );
		$html   .= '<div class="fsbo-az-ctas">';
		$html   .= self::cta_card(
			$account,
			'claim',
			__( 'Is this your home?', 'dos-fsbo-core' ),
			__( 'List it here free. Buyers message you through the site, so your email and phone number stay private.', 'dos-fsbo-core' ),
			__( 'List your home free', 'dos-fsbo-core' )
		);
		$html   .= self::cta_card(
			Value::enabled() ? Lifecycle::page_url( 'home_value' ) : $account,
			'analysis',
			__( 'Selling nearby?', 'dos-fsbo-core' ),
			Value::enabled()
				? __( 'See this same analysis for your home: a value range and how fast homes like it are selling. Free, no account needed.', 'dos-fsbo-core' )
				: __( "Create a free account and we'll run this same analysis for your home: a value range and how fast homes like it are selling.", 'dos-fsbo-core' ),
			__( 'Get my free analysis', 'dos-fsbo-core' )
		);
		$html   .= '</div>';

		$page = Public_Pages::city_page_id( $post );
		if ( $page && '' !== $city ) {
			$html .= '<p class="fsbo-az-city"><a class="fsbo-az-city-link" href="' . esc_url( get_permalink( $page ) ) . '">'
				. '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/></svg>'
				/* translators: %s: city name. */
				. '<span>' . esc_html( sprintf( __( 'See the %s market snapshot', 'dos-fsbo-core' ), $city ) ) . '</span>'
				. '<span aria-hidden="true">→</span></a></p>';
		}
		// Department of Search LLC, 2026-11-13: the Zillow link sits near the bottom, after our own calls to action.
		$html .= $reach;
		$html .= Analysis::disclaimer_html();
		$html .= Public_Pages::report_form( $post );
		return $html . '</div>';
	}

	/**
	 * A call-to-action card: icon, title, one line of why, and a button-style label.
	 * The whole card is the link. Colors come from the theme's link color (currentColor).
	 *
	 * @param string $url    Link target.
	 * @param string $kind   claim | analysis (picks the icon).
	 * @param string $title  Bold heading.
	 * @param string $text   Supporting sentence.
	 * @param string $button Button label.
	 */
	public static function cta_card( $url, $kind, $title, $text, $button ) {
		$icons = array(
			// A house with a key: list your own home.
			'claim'    => '<path d="M3 11l9-7 9 7"/><path d="M5 10v10h6"/><circle cx="16.5" cy="16.5" r="2.5"/><path d="M18.3 18.3L21 21M19.6 19.6l1-1"/>',
			// A rising chart: get the analysis.
			'analysis' => '<path d="M3 20h18"/><path d="M5 16l4-5 4 3 6-8"/><path d="M15 6h4v4"/>',
		);
		$icon = isset( $icons[ $kind ] ) ? $icons[ $kind ] : $icons['claim'];
		return '<a class="fsbo-az-cta fsbo-az-cta--' . esc_attr( $kind ) . '" href="' . esc_url( $url ) . '">'
			. '<span class="fsbo-az-cta-icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="22" height="22" focusable="false" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' . $icon . '</svg></span>'
			. '<span class="fsbo-az-cta-title">' . esc_html( $title ) . '</span>'
			. '<span class="fsbo-az-cta-text">' . esc_html( $text ) . '</span>'
			. '<span class="fsbo-az-cta-button"><span>' . esc_html( $button ) . ' <span aria-hidden="true">→</span></span></span>'
			. '</a>';
	}

	/* ---------- Head ---------- */

	/** Zillow homes get no Offer markup. Image and description only when no SEO plugin handles them. */
	public static function head_tags( $post ) {
		if ( Public_Pages::seo_plugin_active() ) {
			return;
		}
		$image = self::city_image_id( $post );
		$og    = $image ? wp_get_attachment_image_src( $image, 'fsbo_og' ) : false;
		if ( $og ) {
			echo '<meta property="og:image" content="' . esc_url( Public_Pages::absolute_url( $og[0] ) ) . '">' . "\n";
			echo '<meta property="og:image:width" content="' . (int) $og[1] . '">' . "\n";
			echo '<meta property="og:image:height" content="' . (int) $og[2] . '">' . "\n";
		}
		/* translators: 1: street address. 2: city. */
		$text = sprintf( __( 'Estimated value range and how fast similar homes are selling near %1$s, %2$s.', 'dos-fsbo-core' ), (string) Repository::get_field( $post->ID, 'street' ), (string) Repository::get_field( $post->ID, 'city' ) );
		echo '<meta name="description" content="' . esc_attr( mb_strimwidth( $text, 0, 158, '…' ) ) . '">' . "\n";
	}

	/* ---------- Admin ---------- */

	public static function admin_columns( $columns ) {
		$out = array();
		foreach ( $columns as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'fsbo_status' === $key ) {
				$out['fsbo_source'] = __( 'Source', 'dos-fsbo-core' );
			}
		}
		return $out;
	}

	public static function admin_column_value( $column, $post_id ) {
		if ( 'fsbo_source' === $column ) {
			echo esc_html( self::is_zillow( $post_id ) ? __( 'Zillow', 'dos-fsbo-core' ) : __( 'Owner', 'dos-fsbo-core' ) );
		}
	}

	public static function admin_views( $views ) {
		$query = new \WP_Query(
			array(
				'post_type'      => Data_Model::POST_TYPE,
				'post_status'    => array_keys( Data_Model::statuses() ),
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'   => Fields::meta_key( 'source' ),
						'value' => 'zillow',
					),
				),
			)
		);
		$count = (int) $query->found_posts;
		if ( ! $count ) {
			return $views;
		}
		$current = isset( $_GET['fsbo_source'] ) && 'zillow' === $_GET['fsbo_source']; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$url     = add_query_arg(
			array(
				'post_type'   => Data_Model::POST_TYPE,
				'fsbo_source' => 'zillow',
			),
			admin_url( 'edit.php' )
		);
		$views['fsbo_zillow'] = '<a href="' . esc_url( $url ) . '"' . ( $current ? ' class="current" aria-current="page"' : '' ) . '>' . esc_html__( 'Zillow', 'dos-fsbo-core' ) . ' <span class="count">(' . $count . ')</span></a>';
		return $views;
	}

	/** The "Zillow" view of the listings table. */
	public static function admin_filter( $query ) {
		if ( ! $query->is_main_query() || ! is_admin() || Data_Model::POST_TYPE !== $query->get( 'post_type' ) || ! isset( $_GET['fsbo_source'] ) || 'zillow' !== $_GET['fsbo_source'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$query->set(
			'meta_query',
			array(
				array(
					'key'   => Fields::meta_key( 'source' ),
					'value' => 'zillow',
				),
			)
		);
	}
}
