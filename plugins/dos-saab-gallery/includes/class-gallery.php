<?php
/**
 * The gallery post type, its settings, and how its pages are reached.
 *
 * One `saab_gallery` post per restaurant. Its photos are an ordered list of Media Library attachment IDs, so no image
 * file is copied, moved or re-cropped: the gallery only points at photos the site already has.
 *
 * URLs. FooGallery's album serves each gallery at /photo-galleries/gallery/<slug>/. While this plugin is switched on
 * it adds its own rule for that same address at the top of the rule list, so the gallery it imported under the same
 * slug answers instead. While it is off the rule is not there, FooGallery keeps answering, and a gallery post can only
 * be opened by an editor (as a preview, through ?saab_gallery=<slug>). Turning the switch either way flushes the
 * rewrite rules once, on the next request, after every plugin has registered its own.
 *
 * @package DOS_SAAB_Gallery
 */

namespace DOS_SAAB_Gallery;

defined( 'ABSPATH' ) || exit;

final class Gallery {

	const POST_TYPE = 'saab_gallery';
	const OPTION    = 'saab_gallery';

	/** Ordered attachment IDs, JSON-encoded. */
	const META_IDS = 'saab_gallery_ids';

	/** The saab_restaurant page this gallery belongs to (post ID). */
	const META_RESTAURANT = 'saab_gallery_restaurant';

	/** The FooGallery post this gallery was imported from: answers [foogallery id="…"] once FooGallery is gone. */
	const META_FOO_ID = 'saab_gallery_foo_id';

	/** Place name when no saab_city term fits, e.g. "Seattle" from "Dicks Drive In - Seattle". */
	const META_PLACE = 'saab_gallery_place';

	/** Set when the switch changes; the next request flushes the rewrite rules once and clears it. */
	const FLUSH_FLAG = 'saab_gallery_flush';

	/** Where gallery pages live, under the site root. FooGallery's album uses the same path. */
	const BASE = 'photo-galleries/gallery';

	/** Taxonomies the review posts already carry, shared with galleries so search and filters see them too. */
	const SHARED_TAXONOMIES = array( 'saab_city', 'saab_cuisine' );

	/** The Tri-Cities and their neighbours. Galleries anywhere else group under "Out of town" on the index. */
	const HOME_CITIES = array( 'kennewick', 'pasco', 'richland', 'west richland', 'benton city', 'burbank', 'finley', 'prosser' );

	public static function defaults() {
		return array(
			'on'       => false,
			'page_id'  => 0,
			'lightbox' => false,
			'per_page' => 48,
			'autofill' => false,
		);
	}

	public static function settings() {
		$s = get_option( self::OPTION, array() );
		$s = array_merge( self::defaults(), is_array( $s ) ? $s : array() );

		if ( ! $s['page_id'] && function_exists( 'get_page_by_path' ) ) {
			$page         = get_page_by_path( 'photo-galleries' );
			$s['page_id'] = $page ? (int) $page->ID : 0;
		}

		return $s;
	}

	public static function is_on() {
		return (bool) self::settings()['on'];
	}

	public static function hooks() {
		add_action( 'init', array( __CLASS__, 'register' ), 10 );
		add_action( 'init', array( __CLASS__, 'share_taxonomies' ), 20 );
		add_action( 'init', array( __CLASS__, 'maybe_flush' ), 1001 );
		add_filter( 'post_type_link', array( __CLASS__, 'permalink' ), 10, 2 );
		add_action( 'template_redirect', array( __CLASS__, 'gate' ), 0 );
		add_filter( 'wp_sitemaps_post_types', array( __CLASS__, 'sitemap_post_types' ), 20 );
	}

	public static function register() {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'              => array(
					'name'          => __( 'Photo galleries', 'dos-saab-gallery' ),
					'singular_name' => __( 'Photo gallery', 'dos-saab-gallery' ),
					'add_new_item'  => __( 'Add photo gallery', 'dos-saab-gallery' ),
					'edit_item'     => __( 'Edit photo gallery', 'dos-saab-gallery' ),
					'menu_name'     => __( 'Photo galleries', 'dos-saab-gallery' ),
				),
				'public'              => true,
				'publicly_queryable'  => true,
				'exclude_from_search' => true,
				'show_in_rest'        => true,
				'menu_icon'           => 'dashicons-format-gallery',
				'menu_position'       => 21,
				'has_archive'         => false,
				// Our own rule below, only while switched on: WordPress's default would claim /saab_gallery/<slug>/.
				'rewrite'             => false,
				'query_var'           => self::POST_TYPE,
				'supports'            => array( 'title', 'excerpt', 'thumbnail', 'page-attributes' ),
			)
		);

		foreach ( array( self::META_IDS => 'string', self::META_RESTAURANT => 'integer', self::META_FOO_ID => 'integer', self::META_PLACE => 'string' ) as $key => $type ) {
			register_post_meta(
				self::POST_TYPE,
				$key,
				array(
					'type'          => $type,
					'single'        => true,
					'show_in_rest'  => true,
					'auth_callback' => static function () {
						return current_user_can( 'edit_posts' );
					},
				)
			);
		}

		if ( self::is_on() ) {
			add_rewrite_rule( '^' . self::BASE . '/([^/]+)/?$', 'index.php?' . self::POST_TYPE . '=$matches[1]', 'top' );
		}
	}

	public static function share_taxonomies() {
		foreach ( self::SHARED_TAXONOMIES as $tax ) {
			if ( taxonomy_exists( $tax ) ) {
				register_taxonomy_for_object_type( $tax, self::POST_TYPE );
			}
		}
	}

	public static function maybe_flush() {
		if ( get_option( self::FLUSH_FLAG ) ) {
			delete_option( self::FLUSH_FLAG );
			flush_rewrite_rules( false );
		}
	}

	public static function request_flush() {
		update_option( self::FLUSH_FLAG, 1, false );
	}

	public static function activate() {
		self::request_flush();
	}

	public static function deactivate() {
		// Our rule is not registered once the plugin stops loading, so a flush hands the URLs back to FooGallery.
		flush_rewrite_rules( false );
	}

	/** While on: /photo-galleries/gallery/<slug>/. While off: the query-string form, which only editors can open. */
	public static function permalink( $link, $post ) {
		if ( ! $post || self::POST_TYPE !== $post->post_type ) {
			return $link;
		}
		return self::url_for( $post->post_name, self::is_on() );
	}

	public static function url_for( $slug, $pretty ) {
		if ( $pretty ) {
			return home_url( '/' . self::BASE . '/' . rawurlencode( $slug ) . '/' );
		}
		return add_query_arg( self::POST_TYPE, rawurlencode( $slug ), home_url( '/' ) );
	}

	/** A gallery page is public only while switched on; before that, editors can look and nobody else can. */
	public static function can_view() {
		return self::is_on() || current_user_can( 'edit_posts' );
	}

	public static function gate() {
		if ( ! is_singular( self::POST_TYPE ) ) {
			return;
		}
		if ( ! self::can_view() ) {
			global $wp_query;
			$wp_query->set_404();
			status_header( 404 );
			nocache_headers();
			return;
		}
		if ( ! self::is_on() ) {
			nocache_headers();
		}
	}

	/** Gallery URLs go into the sitemap only once they are the live ones. */
	public static function sitemap_post_types( $types ) {
		if ( ! self::is_on() ) {
			unset( $types[ self::POST_TYPE ] );
		}
		return $types;
	}

	/* ---------------------------------------------------------------- data */

	/** The gallery's attachment IDs, in order, as ints, without duplicates or zeros. */
	public static function ids( $post_id ) {
		return self::parse_ids( get_post_meta( $post_id, self::META_IDS, true ) );
	}

	/** Accepts a JSON array, a PHP array, or "12, 34 56": the meta box takes a typed list. */
	public static function parse_ids( $raw ) {
		if ( is_string( $raw ) ) {
			$decoded = json_decode( $raw, true );
			$raw     = is_array( $decoded ) ? $decoded : preg_split( '/[^0-9]+/', $raw );
		}
		$out = array();
		foreach ( (array) $raw as $id ) {
			$id = (int) $id;
			if ( $id > 0 && ! isset( $out[ $id ] ) ) {
				$out[ $id ] = $id;
			}
		}
		return array_values( $out );
	}

	public static function save_ids( $post_id, array $ids ) {
		update_post_meta( $post_id, self::META_IDS, wp_json_encode( self::parse_ids( $ids ) ) );
	}

	/** The restaurant page, if it still exists and is published. */
	public static function restaurant( $post_id ) {
		$rid = (int) get_post_meta( $post_id, self::META_RESTAURANT, true );
		if ( ! $rid ) {
			return null;
		}
		$r = get_post( $rid );
		return ( $r && 'publish' === $r->post_status ) ? $r : null;
	}

	/** Review posts linked from the restaurant page (saab_linked_posts, filled by the n8n syncs), newest first. */
	public static function reviews( $post_id ) {
		$r = self::restaurant( $post_id );
		if ( ! $r ) {
			return array();
		}
		$ids = json_decode( (string) get_post_meta( $r->ID, 'saab_linked_posts', true ), true );
		$out = array();
		foreach ( is_array( $ids ) ? $ids : array() as $id ) {
			$p = get_post( (int) $id );
			if ( $p && 'publish' === $p->post_status ) {
				$out[] = $p;
			}
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return strcmp( $b->post_date, $a->post_date );
			}
		);
		return $out;
	}

	/** City for display: the saab_city term, else the place name the importer kept, else ''. */
	public static function city( $post_id ) {
		if ( taxonomy_exists( 'saab_city' ) ) {
			$terms = get_the_terms( $post_id, 'saab_city' );
			if ( is_array( $terms ) && $terms ) {
				return $terms[0]->name;
			}
		}
		return (string) get_post_meta( $post_id, self::META_PLACE, true );
	}

	public static function is_home_city( $city ) {
		$city = strtolower( trim( (string) $city ) );
		return '' === $city || in_array( $city, self::HOME_CITIES, true );
	}

	/** Name shown on cards and in alt text: the title without a trailing " - City" the old album used. */
	public static function display_name( $title ) {
		return trim( (string) preg_replace( '/\s+[-–—]\s+[^-–—]+$/u', '', (string) $title ) ) ?: (string) $title;
	}

	/** The gallery's cover: its featured image, else its first photo. */
	public static function cover( $post_id ) {
		$thumb = (int) get_post_thumbnail_id( $post_id );
		if ( $thumb ) {
			return $thumb;
		}
		$ids = self::ids( $post_id );
		return $ids ? $ids[0] : 0;
	}

	/** Published galleries with at least one photo, in album order then by name. */
	public static function all() {
		return get_posts(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'orderby'        => array(
					'menu_order' => 'ASC',
					'title'      => 'ASC',
				),
				'no_found_rows'  => true,
			)
		);
	}

	public static function by_foo_id( $foo_id ) {
		$found = get_posts(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'meta_key'       => self::META_FOO_ID, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'     => (int) $foo_id, // phpcs:ignore WordPress.DB.SlowDBQuery
				'no_found_rows'  => true,
			)
		);
		if ( ( ! $found || 'trash' === $found[0]->post_status ) && class_exists( __NAMESPACE__ . '\\Duplicates' ) ) {
			// Merged into another gallery: an old [foogallery] embed shows that one.
			return Duplicates::merged_into( Duplicates::META_OLD_FOO, (int) $foo_id );
		}
		return $found ? $found[0] : null;
	}
}
