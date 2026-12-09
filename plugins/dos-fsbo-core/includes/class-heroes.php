<?php
/**
 * Hero bands for the Account page and the blog index (0.22.0).
 *
 * Same look as the home page hero: a photo under a navy gradient, a white H1, a short line and pills
 * or buttons. The Account hero is printed by the [fsbo_account] shortcode and changes with the
 * visitor (logged out: list your home free; logged in: your account). The blog index is a theme
 * archive with no page content, so its hero is printed from a theme hook before the post grid.
 *
 * @package dos-fsbo-core
 */

namespace FSBO;

defined( 'ABSPATH' ) || exit;

final class Heroes {

	/** Printed once per request, whichever hook gets there first. */
	private static $blog_done = false;

	public static function hooks() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		// Themify prints this inside #content, before the loop wrapper.
		add_action( 'themify_content_start', array( __CLASS__, 'blog_hero' ) );
		// Fallback for templates without that hook; the CSS makes it span the whole grid.
		add_action( 'loop_start', array( __CLASS__, 'blog_hero_loop' ) );
	}

	public static function enqueue() {
		if ( self::is_blog_index() ) {
			wp_enqueue_style( 'fsbo-listings' );
		}
	}

	private static function is_blog_index() {
		return is_home() && ! is_front_page();
	}

	/** The option holding a hero's photo (a media library attachment ID), per band name (0.31.0). */
	const IMAGE_OPTIONS = array(
		'account' => 'fsbo_hero_account_image',
		'blog'    => 'fsbo_hero_blog_image',
	);

	/** The blog hero's heading and line (0.31.0). Empty means the built-in wording. */
	const BLOG_TITLE_OPTION = 'fsbo_blog_hero_title';
	const BLOG_TEXT_OPTION  = 'fsbo_blog_hero_text';

	/**
	 * The photo as CSS variables: a 1536 px image, and a 768 px one for phones. Each market sets its own
	 * photo (fsbo_hero_<name>_image, from tools/set_site_settings.py); without one the bundled photo in
	 * assets/heroes/ is used.
	 */
	private static function photo_style( $name ) {
		$id = isset( self::IMAGE_OPTIONS[ $name ] ) ? (int) get_option( self::IMAGE_OPTIONS[ $name ], 0 ) : 0;
		if ( $id > 0 && wp_attachment_is_image( $id ) ) {
			$big   = wp_get_attachment_image_url( $id, '1536x1536' );
			$small = wp_get_attachment_image_url( $id, 'medium_large' );
			if ( $big ) {
				return '--fsbo-hero-img:url(' . esc_url( $big ) . ');--fsbo-hero-img-sm:url(' . esc_url( $small ? $small : $big ) . ')';
			}
		}
		$base = plugins_url( 'assets/heroes/', PLUGIN_FILE );
		return '--fsbo-hero-img:url(' . esc_url( $base . $name . '-1536.webp' ) . ');--fsbo-hero-img-sm:url(' . esc_url( $base . $name . '-768.webp' ) . ')';
	}

	/** The blog hero's heading: the site's own (fsbo_blog_hero_title), else a plain one with the area name. */
	public static function blog_title() {
		$title = trim( (string) get_option( self::BLOG_TITLE_OPTION, '' ) );
		if ( '' !== $title ) {
			return $title;
		}
		$area = trim( (string) get_option( 'fsbo_service_area_name', '' ) );
		/* translators: %s: the site's area, e.g. "Orange County". */
		return '' !== $area ? sprintf( __( 'Selling Your Home by Owner in %s', 'dos-fsbo-core' ), $area ) : __( 'Selling Your Home by Owner', 'dos-fsbo-core' );
	}

	/** The blog hero's line: the site's own (fsbo_blog_hero_text), else a plain one with the area name. */
	public static function blog_text() {
		$text = trim( (string) get_option( self::BLOG_TEXT_OPTION, '' ) );
		if ( '' !== $text ) {
			return $text;
		}
		$area = trim( (string) get_option( 'fsbo_service_area_name', '' ) );
		return '' !== $area
			/* translators: %s: the site's area, e.g. "Orange County". */
			? sprintf( __( 'Plain-English posts on pricing, paperwork, showings and the %s market, written for people selling their own homes.', 'dos-fsbo-core' ), $area )
			: __( 'Plain-English posts on pricing, paperwork, showings and the local market, written for people selling their own homes.', 'dos-fsbo-core' );
	}

	/** Settings for the hero wording and photos, over REST for tools/set_site_settings.py and on the settings page. */
	public static function register_settings( $group ) {
		foreach ( array( self::BLOG_TITLE_OPTION, self::BLOG_TEXT_OPTION ) as $option ) {
			register_setting( $group, $option, array( 'type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field', 'show_in_rest' => true ) );
		}
		foreach ( self::IMAGE_OPTIONS as $option ) {
			register_setting( $group, $option, array( 'type' => 'integer', 'default' => 0, 'sanitize_callback' => 'absint', 'show_in_rest' => true ) );
		}
	}

	/**
	 * @param string $name    Photo name in assets/heroes/.
	 * @param string $tag     Heading tag (h1 normally; h2 where the theme already prints an h1).
	 * @param string $title   Heading text.
	 * @param string $text    Paragraph text.
	 * @param string $extra   Escaped HTML after the paragraph (pills or buttons).
	 */
	public static function band( $name, $tag, $title, $text, $extra = '' ) {
		return '<div class="fsbo-page-hero fsbo-page-hero-' . esc_attr( $name ) . '" style="' . esc_attr( self::photo_style( $name ) ) . '">'
			. '<' . $tag . ' class="fsbo-page-hero-title">' . esc_html( $title ) . '</' . $tag . '>'
			. '<p>' . esc_html( $text ) . '</p>' . $extra . '</div>';
	}

	private static function pills( array $items ) {
		return '<ul class="fsbo-page-hero-pills"><li>' . implode( '</li><li>', array_map( 'esc_html', $items ) ) . '</li></ul>';
	}

	private static function buttons( array $links ) {
		$html = '<p class="fsbo-page-hero-actions">';
		foreach ( $links as $i => $link ) {
			$html .= '<a class="fsbo-page-hero-btn' . ( 0 === $i ? ' is-primary' : '' ) . '" href="' . esc_url( $link[1] ) . '">' . esc_html( $link[0] ) . '</a>';
		}
		return $html . '</p>';
	}

	/** Account page: contextual to whether the visitor is logged in. */
	public static function account() {
		if ( is_user_logged_in() ) {
			$user = wp_get_current_user();
			$name = $user->display_name ? $user->display_name : $user->user_email;
			$dash = Lifecycle::page_url( 'dashboard' );
			return self::band(
				'account',
				'h1',
				__( 'Your Account', 'dos-fsbo-core' ),
				/* translators: %s: the seller's name. */
				sprintf( __( 'Signed in as %s. Change your email or password here, or go back to your listings.', 'dos-fsbo-core' ), $name ),
				self::buttons( array( array( __( 'Go to my listings', 'dos-fsbo-core' ), $dash ) ) )
			);
		}
		return self::band(
			'account',
			'h1',
			__( 'List Your Home for Sale by Owner, Free', 'dos-fsbo-core' ),
			__( 'Create a free seller account, add your home one step at a time, and buyers message you through the site. No agent and no listing fee.', 'dos-fsbo-core' ),
			self::pills( array( __( 'Free to list', 'dos-fsbo-core' ), __( 'Your email and phone stay private', 'dos-fsbo-core' ), __( 'Every listing reviewed', 'dos-fsbo-core' ) ) )
		);
	}

	public static function blog_html() {
		$links = array(
			array( __( 'Read the seller guides', 'dos-fsbo-core' ), home_url( '/seller-resources/' ) ),
			array( __( 'List your home free', 'dos-fsbo-core' ), Lifecycle::page_url( 'account' ) ),
		);
		return self::band(
			'blog',
			'h1',
			self::blog_title(),
			self::blog_text(),
			self::buttons( $links )
		);
	}

	public static function blog_hero() {
		if ( self::$blog_done || ! self::is_blog_index() || is_paged() ) {
			return;
		}
		self::$blog_done = true;
		echo self::blog_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in band().
	}

	public static function blog_hero_loop( $query ) {
		if ( $query instanceof \WP_Query && $query->is_main_query() && ! is_admin() ) {
			self::blog_hero();
		}
	}
}
