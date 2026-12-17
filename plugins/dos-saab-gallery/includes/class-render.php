<?php
/**
 * Gallery pages and the gallery index: templates, image markup, alt text, title and schema.
 *
 * Templates are swapped with template_include, as DoS Shot and a Beer Home does, because Themify builds pages in ways a
 * the_content filter does not always reach. The theme's header and footer still come from get_header() / get_footer().
 *
 * Meta description, canonical and og:image come from the SAAB Toolkit's SEO module, which already handles any singular
 * page: it reads the gallery's excerpt and featured image, both of which the importer fills.
 *
 * Alt text. The reviewer's rule: food details come only from what they say, never guessed from the photo. So a photo's alt text
 * is the alt text already saved on the attachment (their words) when there is one, and otherwise only the restaurant, the
 * city and the photo's place in the gallery. Nothing here looks at the image.
 *
 * @package DOS_SAAB_Gallery
 */

namespace DOS_SAAB_Gallery;

defined( 'ABSPATH' ) || exit;

final class Render {

	const PREVIEW_ARG = 'saab_gallery_preview';

	public static function hooks() {
		// Late, so a theme or Builder template swap at the default priority has already run and is overridden.
		add_filter( 'template_include', array( __CLASS__, 'template' ), PHP_INT_MAX - 10 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_filter( 'document_title_parts', array( __CLASS__, 'title_parts' ) );
		add_action( 'wp_head', array( __CLASS__, 'schema' ), 20 );
		add_filter( 'body_class', array( __CLASS__, 'body_class' ) );
		add_action( 'template_redirect', array( __CLASS__, 'nocache_preview' ), 1 );
	}

	/* ---------------------------------------------------------------- which page is this */

	public static function is_single() {
		return ! is_admin() && is_singular( Gallery::POST_TYPE ) && Gallery::can_view();
	}

	/** The Photo Galleries page, while switched on or while an admin previews it with ?saab_gallery_preview=1. */
	public static function is_index() {
		$page_id = (int) Gallery::settings()['page_id'];
		if ( is_admin() || ! $page_id || ! is_page( $page_id ) ) {
			return false;
		}
		if ( Gallery::is_on() ) {
			return true;
		}
		return isset( $_GET[ self::PREVIEW_ARG ] ) && current_user_can( 'edit_posts' ); // phpcs:ignore WordPress.Security.NonceVerification
	}

	public static function preview_url() {
		$page_id = (int) Gallery::settings()['page_id'];
		return $page_id ? add_query_arg( self::PREVIEW_ARG, '1', get_permalink( $page_id ) ) : '';
	}

	public static function nocache_preview() {
		if ( isset( $_GET[ self::PREVIEW_ARG ] ) && self::is_index() && ! Gallery::is_on() ) { // phpcs:ignore WordPress.Security.NonceVerification
			nocache_headers();
		}
	}

	public static function template( $template ) {
		$dir = dirname( DOS_SAAB_GALLERY_FILE ) . '/templates/';
		if ( self::is_single() ) {
			return $dir . 'single.php';
		}
		if ( self::is_index() ) {
			return $dir . 'index.php';
		}
		return $template;
	}

	public static function body_class( $classes ) {
		if ( self::is_single() || self::is_index() ) {
			$classes[] = 'saab-gallery-page';
		}
		return $classes;
	}

	public static function enqueue() {
		if ( ! self::is_single() && ! self::is_index() ) {
			return;
		}
		wp_enqueue_style( 'dos-saab-gallery', DOS_SAAB_GALLERY_URL . 'assets/gallery.css', array(), DOS_SAAB_GALLERY_VERSION );
		wp_enqueue_script( 'dos-saab-gallery', DOS_SAAB_GALLERY_URL . 'assets/gallery.js', array(), DOS_SAAB_GALLERY_VERSION, true );
	}

	/** "Bookwalter photos" instead of FooGallery's "Photo Galleries" on every gallery page. */
	public static function title_parts( $parts ) {
		if ( self::is_single() ) {
			$post = get_queried_object();
			if ( $post ) {
				$city           = Gallery::city( $post->ID );
				$name           = Gallery::display_name( $post->post_title );
				$parts['title'] = $city
					/* translators: 1: restaurant, 2: city */
					? sprintf( __( '%1$s photos, %2$s', 'dos-saab-gallery' ), $name, $city )
					/* translators: %s: restaurant */
					: sprintf( __( '%s photos', 'dos-saab-gallery' ), $name );
			}
		}
		return $parts;
	}

	/* ---------------------------------------------------------------- photos */

	/**
	 * Alt text for one photo. The attachment's own alt text when it has one that says more than the file name,
	 * otherwise "Restaurant, City: photo 3 of 12".
	 */
	public static function alt( $attachment_id, $name, $city, $n, $total ) {
		$own = trim( (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) );
		if ( '' !== $own && ! self::is_filename_like( $own, $name ) ) {
			return $own;
		}
		return self::fallback_alt( $name, $city, $n, $total );
	}

	public static function fallback_alt( $name, $city, $n, $total ) {
		$where = $city ? $name . ', ' . $city : $name;
		/* translators: 1: restaurant and city, 2: photo number, 3: photo count */
		return sprintf( __( '%1$s: photo %2$d of %3$d', 'dos-saab-gallery' ), $where, $n, $total );
	}

	/** "Bookwalter-10", "IMG_2041" or the bare restaurant name say nothing a reader needs. */
	public static function is_filename_like( $alt, $name ) {
		$a = strtolower( trim( $alt ) );
		$n = strtolower( trim( (string) $name ) );
		if ( preg_match( '/^(img|dsc|pxl|photo|image)?[\s_-]*\d+$/i', $a ) ) {
			return true;
		}
		$stripped = trim( (string) preg_replace( '/[\s_-]*\d+$/', '', $a ) );
		return $stripped === $n || str_replace( array( '-', '_' ), ' ', $stripped ) === $n;
	}

	/**
	 * Photos of a gallery as the templates and the lightbox need them. Attachments that no longer exist are dropped,
	 * so the count always matches what shows.
	 */
	public static function photos( $post_id ) {
		$name  = Gallery::display_name( get_the_title( $post_id ) );
		$city  = Gallery::city( $post_id );
		$all   = Gallery::ids( $post_id );
		// One query for every attachment and one for their meta, not two per photo (Eatz has 333).
		if ( $all && function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $all, false, true );
		}
		$ids   = array_values(
			array_filter(
				$all,
				static function ( $id ) {
					return (bool) wp_get_attachment_image_src( $id, 'full' );
				}
			)
		);
		$total = count( $ids );
		$out   = array();
		foreach ( $ids as $i => $id ) {
			$full  = wp_get_attachment_image_src( $id, 'full' );
			$out[] = array(
				'id'     => $id,
				'n'      => $i + 1,
				'alt'    => self::alt( $id, $name, $city, $i + 1, $total ),
				'full'   => $full[0],
				'width'  => (int) $full[1],
				'height' => (int) $full[2],
			);
		}
		return $out;
	}

	/** Grid image: WordPress's own sizes and srcset, lazy, no FooGallery 150px cache copy. */
	public static function img( $photo, $eager = false ) {
		return wp_get_attachment_image(
			$photo['id'],
			'medium_large',
			false,
			array(
				'alt'      => $photo['alt'],
				'loading'  => $eager ? 'eager' : 'lazy',
				'decoding' => 'async',
				'sizes'    => '(max-width: 600px) 50vw, (max-width: 1100px) 33vw, 360px',
				'class'    => 'saab-g-img',
			)
		);
	}

	/* ---------------------------------------------------------------- index cards */

	/** Everything a card on the index needs, for every published gallery with photos. */
	public static function cards() {
		$cards = array();
		foreach ( Gallery::all() as $g ) {
			$count = count( Gallery::ids( $g->ID ) );
			if ( ! $count ) {
				continue;
			}
			$city     = Gallery::city( $g->ID );
			$cuisines = array();
			if ( taxonomy_exists( 'saab_cuisine' ) ) {
				$terms = get_the_terms( $g->ID, 'saab_cuisine' );
				foreach ( is_array( $terms ) ? $terms : array() as $t ) {
					$cuisines[] = $t->name;
				}
			}
			$cards[] = array(
				'id'       => $g->ID,
				'name'     => Gallery::display_name( $g->post_title ),
				'url'      => get_permalink( $g ),
				'cover'    => Gallery::cover( $g->ID ),
				'count'    => $count,
				'city'     => $city,
				'away'     => ! Gallery::is_home_city( $city ),
				'cuisines' => $cuisines,
			);
		}
		return $cards;
	}

	/** Filter options from the cards: home cities first by count, then "Out of town"; cuisines by name. */
	public static function filters( array $cards ) {
		$cities   = array();
		$cuisines = array();
		$away     = 0;
		foreach ( $cards as $c ) {
			if ( $c['away'] ) {
				++$away;
			} elseif ( '' !== $c['city'] ) {
				$cities[ $c['city'] ] = ( $cities[ $c['city'] ] ?? 0 ) + 1;
			}
			foreach ( $c['cuisines'] as $cu ) {
				$cuisines[ $cu ] = true;
			}
		}
		arsort( $cities );
		$cuisines = array_keys( $cuisines );
		sort( $cuisines );
		return array(
			'cities'   => $cities,
			'away'     => $away,
			'cuisines' => $cuisines,
		);
	}

	/* ---------------------------------------------------------------- schema */

	/** ImageGallery on a gallery page, tied to the restaurant page when there is one. */
	public static function schema() {
		if ( ! self::is_single() ) {
			return;
		}
		$post = get_queried_object();
		if ( ! $post ) {
			return;
		}
		$data = self::schema_data( $post->ID );
		echo '<script type="application/ld+json">' . wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput
	}

	public static function schema_data( $post_id ) {
		$name   = Gallery::display_name( get_the_title( $post_id ) );
		$photos = self::photos( $post_id );
		$data   = array(
			'@context'      => 'https://schema.org',
			'@type'         => 'ImageGallery',
			'name'          => $name . ' photos',
			'url'           => get_permalink( $post_id ),
			'numberOfItems' => count( $photos ),
			'image'         => array(),
		);
		$r = Gallery::restaurant( $post_id );
		if ( $r ) {
			$data['about'] = array(
				'@type' => 'Restaurant',
				'name'  => get_the_title( $r ),
				'url'   => get_permalink( $r ),
			);
		}
		// The first 30 are plenty for search engines; the page itself lists every photo.
		foreach ( array_slice( $photos, 0, 30 ) as $p ) {
			$data['image'][] = array(
				'@type'      => 'ImageObject',
				'contentUrl' => $p['full'],
				'width'      => $p['width'],
				'height'     => $p['height'],
				'caption'    => $p['alt'],
			);
		}
		return $data;
	}
}
