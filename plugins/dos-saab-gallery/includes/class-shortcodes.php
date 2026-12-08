<?php
/**
 * [saab_gallery] for new posts, and [foogallery id="…"] for old ones once FooGallery is gone.
 *
 * At least two September 2017 reviews embed a FooGallery with its shortcode. Removing FooGallery would leave the raw
 * shortcode text on those pages. While this plugin is switched on and FooGallery no longer registers the shortcode,
 * this one answers it, finding the gallery imported from that FooGallery ID.
 *
 * @package DOS_SAAB_Gallery
 */

namespace DOS_SAAB_Gallery;

defined( 'ABSPATH' ) || exit;

final class Shortcodes {

	public static function hooks() {
		add_action( 'init', array( __CLASS__, 'register' ), 30 );
	}

	public static function register() {
		add_shortcode( 'saab_gallery', array( __CLASS__, 'saab_gallery' ) );
		if ( Gallery::is_on() && ! shortcode_exists( 'foogallery' ) ) {
			add_shortcode( 'foogallery', array( __CLASS__, 'foogallery' ) );
		}
	}

	/** [saab_gallery id="123"] or [saab_gallery slug="bookwalter" limit="12"]. */
	public static function saab_gallery( $atts ) {
		$atts = shortcode_atts(
			array(
				'id'    => 0,
				'slug'  => '',
				'limit' => 12,
			),
			$atts,
			'saab_gallery'
		);
		$post = null;
		if ( $atts['id'] ) {
			$post = get_post( (int) $atts['id'] );
		} elseif ( $atts['slug'] ) {
			$post = get_page_by_path( sanitize_title( $atts['slug'] ), OBJECT, Gallery::POST_TYPE );
		}
		return self::embed( $post, (int) $atts['limit'] );
	}

	public static function foogallery( $atts ) {
		$atts = shortcode_atts( array( 'id' => 0 ), $atts, 'foogallery' );
		// A FooGallery that was never in the album imports as a draft (no page of its own), but the post that
		// embeds it is public and showed its photos before, so it still shows them here.
		return self::embed( Gallery::by_foo_id( (int) $atts['id'] ), 0, true );
	}

	/** A grid of the gallery's photos inside a post, with the lightbox, and a link to the full gallery. */
	public static function embed( $post, $limit, $allow_draft = false ) {
		$statuses = $allow_draft ? array( 'publish', 'draft' ) : array( 'publish' );
		if ( ! $post || Gallery::POST_TYPE !== $post->post_type || ! in_array( $post->post_status, $statuses, true ) ) {
			return '';
		}
		$photos = Render::photos( $post->ID );
		if ( ! $photos ) {
			return '';
		}
		$shown = $limit > 0 ? array_slice( $photos, 0, $limit ) : $photos;

		wp_enqueue_style( 'dos-saab-gallery', DOS_SAAB_GALLERY_URL . 'assets/gallery.css', array(), DOS_SAAB_GALLERY_VERSION );
		wp_enqueue_script( 'dos-saab-gallery', DOS_SAAB_GALLERY_URL . 'assets/gallery.js', array(), DOS_SAAB_GALLERY_VERSION, true );

		$html = '<div class="saab-g saab-g-embed"><ul class="saab-g-grid" data-saab-lightbox-group="' . esc_attr( $post->post_name ) . '">';
		foreach ( $shown as $p ) {
			$html .= '<li class="saab-g-item"><a href="' . esc_url( $p['full'] ) . '" data-saab-lightbox data-w="' . esc_attr( (string) $p['width'] ) . '" data-h="' . esc_attr( (string) $p['height'] ) . '">'
				. Render::img( $p ) . '</a></li>';
		}
		$html .= '</ul>';
		if ( count( $photos ) > count( $shown ) && Gallery::is_on() && 'publish' === $post->post_status ) {
			$html .= '<p class="saab-g-embed-more"><a href="' . esc_url( get_permalink( $post ) ) . '">'
				/* translators: %d: number of photos */
				. esc_html( sprintf( __( 'See all %d photos', 'dos-saab-gallery' ), count( $photos ) ) ) . '</a></p>';
		}
		return $html . '</div>';
	}
}
