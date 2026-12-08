<?php
/**
 * The lightbox for photos inside posts, replacing FooBox.
 *
 * Gallery pages and [saab_gallery] embeds always get the lightbox. This class adds it to ordinary posts: any link in
 * the post body that points straight at an image file opens in the lightbox instead of loading the bare file.
 *
 * It stays off while FooBox is active, because both would grab the same clicks and open two viewers. The settings
 * page says so when that is why it is not running.
 *
 * @package DOS_SAAB_Gallery
 */

namespace DOS_SAAB_Gallery;

defined( 'ABSPATH' ) || exit;

final class Lightbox {

	public static function hooks() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ), 20 );
	}

	public static function foobox_active() {
		foreach ( (array) get_option( 'active_plugins', array() ) as $plugin ) {
			if ( 0 === strpos( (string) $plugin, 'foobox-image-lightbox/' ) || 0 === strpos( (string) $plugin, 'foobox-image-lightbox-premium/' ) ) {
				return true;
			}
		}
		return false;
	}

	public static function wanted() {
		return (bool) Gallery::settings()['lightbox'] && ! self::foobox_active();
	}

	public static function enqueue() {
		if ( ! self::wanted() || ! is_singular( array( 'post', 'page' ) ) || Render::is_index() ) {
			return;
		}
		wp_enqueue_style( 'dos-saab-gallery', DOS_SAAB_GALLERY_URL . 'assets/gallery.css', array(), DOS_SAAB_GALLERY_VERSION );
		wp_enqueue_script( 'dos-saab-gallery', DOS_SAAB_GALLERY_URL . 'assets/gallery.js', array(), DOS_SAAB_GALLERY_VERSION, true );
		// Tells gallery.js to also pick up image links in the post body.
		wp_add_inline_script( 'dos-saab-gallery', 'window.saabGalleryContent = true;', 'before' );
	}
}
