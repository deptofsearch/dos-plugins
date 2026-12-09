<?php
/**
 * Registers the listing post type, its statuses, the city taxonomy, image sizes and listing meta.
 *
 * @package FSBO
 */

namespace FSBO;

defined( 'ABSPATH' ) || exit;

final class Data_Model {

	const POST_TYPE = 'fsbo_listing';
	const TAXONOMY  = 'fsbo_city';

	const ST_AWAITING = 'fsbo_awaiting_payment';
	const ST_CONTRACT = 'fsbo_under_contract';
	const ST_PAUSED   = 'fsbo_paused';
	const ST_SOLD     = 'fsbo_sold';
	const ST_EXPIRED  = 'fsbo_expired';
	const ST_REJECTED = 'fsbo_rejected';

	public static function hooks() {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_action( 'after_setup_theme', array( __CLASS__, 'image_sizes' ) );
		add_filter( 'rest_prepare_' . self::POST_TYPE, array( __CLASS__, 'hide_author' ), 10, 2 );
	}

	/** Status slug => label, and whether the public can see listings in it. */
	public static function statuses() {
		return array(
			'draft'              => array( 'label' => __( 'Draft', 'dos-fsbo-core' ), 'public' => false ),
			'pending'            => array( 'label' => __( 'Pending review', 'dos-fsbo-core' ), 'public' => false ),
			'publish'            => array( 'label' => __( 'Live', 'dos-fsbo-core' ), 'public' => true ),
			self::ST_AWAITING    => array( 'label' => __( 'Awaiting payment', 'dos-fsbo-core' ), 'public' => false ),
			self::ST_CONTRACT    => array( 'label' => __( 'Under contract', 'dos-fsbo-core' ), 'public' => true ),
			self::ST_PAUSED      => array( 'label' => __( 'Paused', 'dos-fsbo-core' ), 'public' => false ),
			self::ST_SOLD        => array( 'label' => __( 'Sold', 'dos-fsbo-core' ), 'public' => false ),
			self::ST_EXPIRED     => array( 'label' => __( 'Expired', 'dos-fsbo-core' ), 'public' => false ),
			self::ST_REJECTED    => array( 'label' => __( 'Rejected', 'dos-fsbo-core' ), 'public' => false ),
		);
	}

	/** Statuses that count as "the public can see it". */
	public static function live_statuses() {
		return array( 'publish', self::ST_CONTRACT );
	}

	/** Statuses whose URL redirects to the city page instead of 404ing. */
	public static function hidden_statuses() {
		return array( self::ST_SOLD, self::ST_EXPIRED, self::ST_PAUSED, self::ST_REJECTED, 'trash' );
	}

	public static function register() {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'              => array(
					'name'          => __( 'FSBO Listings', 'dos-fsbo-core' ),
					'singular_name' => __( 'FSBO Listing', 'dos-fsbo-core' ),
					'all_items'     => __( 'All Listings', 'dos-fsbo-core' ),
					'edit_item'     => __( 'Edit Listing', 'dos-fsbo-core' ),
					'search_items'  => __( 'Search Listings', 'dos-fsbo-core' ),
					'not_found'     => __( 'No listings found.', 'dos-fsbo-core' ),
				),
				'public'              => true,
				'publicly_queryable'  => true,
				'exclude_from_search' => false,
				'show_ui'             => true,
				'show_in_menu'        => true,
				'show_in_rest'        => true,
				'rest_base'           => 'listings',
				'menu_icon'           => 'dashicons-admin-home',
				'supports'            => array( 'title', 'editor', 'thumbnail', 'author' ),
				'capability_type'     => array( 'fsbo_listing', 'fsbo_listings' ),
				'map_meta_cap'        => true,
				'has_archive'         => false,
				'rewrite'             => array(
					'slug'       => 'homes',
					'with_front' => false,
				),
			)
		);

		foreach ( self::statuses() as $slug => $info ) {
			if ( in_array( $slug, array( 'draft', 'pending', 'publish' ), true ) ) {
				continue;
			}
			register_post_status(
				$slug,
				array(
					'label'                     => $info['label'],
					'public'                    => $info['public'],
					'exclude_from_search'       => ! $info['public'],
					'show_in_admin_all_list'    => true,
					'show_in_admin_status_list' => true,
					/* translators: %s: number of listings. */
					'label_count'               => _n_noop( $info['label'] . ' <span class="count">(%s)</span>', $info['label'] . ' <span class="count">(%s)</span>', 'dos-fsbo-core' ),
				)
			);
		}

		register_taxonomy(
			self::TAXONOMY,
			array( self::POST_TYPE, 'page', 'post' ),
			array(
				'labels'            => array(
					'name'          => __( 'Cities', 'dos-fsbo-core' ),
					'singular_name' => __( 'City', 'dos-fsbo-core' ),
					'all_items'     => __( 'All Cities', 'dos-fsbo-core' ),
					'edit_item'     => __( 'Edit City', 'dos-fsbo-core' ),
					'add_new_item'  => __( 'Add New City', 'dos-fsbo-core' ),
					'search_items'  => __( 'Search Cities', 'dos-fsbo-core' ),
					'not_found'     => __( 'No cities found.', 'dos-fsbo-core' ),
				),
				// City landing pages are regular pages; no taxonomy archives.
				'public'            => false,
				'show_ui'           => true,
				'show_in_rest'      => true,
				'rest_base'         => 'cities',
				'hierarchical'      => false,
				'show_admin_column' => true,
				'show_tagcloud'     => false,
				'rewrite'           => false,
				'query_var'         => false,
				// Only editors of other people's listings manage cities; sellers never create terms.
				'capabilities'      => array(
					'manage_terms' => 'edit_others_fsbo_listings',
					'edit_terms'   => 'edit_others_fsbo_listings',
					'delete_terms' => 'edit_others_fsbo_listings',
					'assign_terms' => 'edit_others_fsbo_listings',
				),
			)
		);

		self::register_meta();
	}

	public static function image_sizes() {
		add_image_size( 'fsbo_card', 800, 600, true );
		add_image_size( 'fsbo_gallery', 1600, 9999, false );
		add_image_size( 'fsbo_og', 1200, 630, true );
	}

	/**
	 * Expose only public listing facts over wp/v2. System fields (reject reason, plan,
	 * payment and review timestamps) are never registered for REST.
	 */
	private static function register_meta() {
		foreach ( Fields::definitions() as $name => $def ) {
			$args = array(
				'type'              => self::meta_type( $def['type'] ),
				'description'       => $def['description'],
				'single'            => true,
				'show_in_rest'      => false,
				'sanitize_callback' => static function ( $value ) use ( $def ) {
					$clean = Fields::sanitize( $def, $value );
					return is_wp_error( $clean ) ? '' : $clean;
				},
				'auth_callback'     => static function ( $allowed, $meta_key, $post_id ) use ( $def ) {
					if ( ! $def['owner'] ) {
						return current_user_can( 'edit_others_fsbo_listings' );
					}
					return current_user_can( 'edit_post', $post_id );
				},
			);
			if ( $def['public'] ) {
				$args['show_in_rest'] = self::rest_schema( $def );
			}
			register_post_meta( self::POST_TYPE, Fields::meta_key( $name ), $args );
		}
	}

	private static function rest_schema( array $def ) {
		switch ( $def['type'] ) {
			case 'features':
				return array( 'schema' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ) );
			case 'ids':
				return array( 'schema' => array( 'type' => 'array', 'items' => array( 'type' => 'integer' ) ) );
			case 'feature_details':
				return array(
					'schema' => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'feature' => array( 'type' => 'string' ),
								'label'   => array( 'type' => 'string' ),
								'value'   => array( 'type' => 'string' ),
							),
						),
					),
				);
			case 'open_houses':
				return array(
					'schema' => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'start_ts' => array( 'type' => 'integer' ),
								'end_ts'   => array( 'type' => 'integer' ),
							),
						),
					),
				);
		}
		return true;
	}

	private static function meta_type( $field_type ) {
		switch ( $field_type ) {
			case 'int':
			case 'ts':
				return 'integer';
			case 'float':
			case 'lat':
			case 'lng':
				return 'number';
			case 'features':
			case 'feature_details':
			case 'open_houses':
			case 'ids':
				return 'array';
			default:
				return 'string';
		}
	}

	/** wp/v2 would otherwise print the seller's user ID. */
	public static function hide_author( $response, $post ) {
		$data = $response->get_data();
		if ( isset( $data['author'] ) && ! current_user_can( 'edit_others_fsbo_listings' ) ) {
			unset( $data['author'] );
			$response->set_data( $data );
		}
		return $response;
	}
}
