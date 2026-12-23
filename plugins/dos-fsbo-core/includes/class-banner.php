<?php
/**
 * The sticky "It's free to list your home" bar at the bottom of public pages.
 *
 * Rendered hidden in the footer; assets/banner.js shows it unless the visitor closed it in the last 30 days
 * (remembered in localStorage) and keeps the page's last lines clear of it. Never shown in wp-admin, to people
 * who already sell here, on the plugin's own private pages, or on feeds, embeds, REST, AJAX and 404 pages.
 *
 * @package FSBO
 */

namespace FSBO;

defined( 'ABSPATH' ) || exit;

final class Banner {

	public static function hooks() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'wp_footer', array( __CLASS__, 'render' ), 5 );
	}

	public static function enabled() {
		return (bool) (int) get_option( 'fsbo_banner_enabled', 1 );
	}

	/** True when this request should carry the bar. */
	public static function should_show() {
		if ( ! self::enabled() || is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || is_feed() || is_embed() || is_404() || is_robots() || is_customize_preview() ) {
			return false;
		}
		// People who list homes here (sellers and staff) don't need to be asked.
		if ( is_user_logged_in() && current_user_can( 'edit_fsbo_listings' ) ) {
			return false;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['fsbo_alert'] ) ) {
			return false;
		}
		foreach ( array_merge( array( 'dashboard', 'account', 'thread', 'home_value' ), array_keys( Quiz::pages() ) ) as $key ) {
			$id = (int) get_option( 'fsbo_page_' . $key );
			if ( $id && is_page( $id ) ) {
				return false;
			}
		}
		return true;
	}

	public static function enqueue() {
		if ( ! self::should_show() ) {
			return;
		}
		$base = plugins_url( 'assets/', PLUGIN_FILE );
		wp_enqueue_style( 'fsbo-banner', $base . 'banner.css', array(), VERSION );
		wp_enqueue_script( 'fsbo-banner', $base . 'banner.js', array(), VERSION, array( 'in_footer' => true ) );
	}

	public static function render() {
		if ( ! self::should_show() ) {
			return;
		}
		$text   = (string) apply_filters( 'fsbo_banner_text', __( "It's free to list your home for sale by owner here.", 'dos-fsbo-core' ) );
		$button = (string) apply_filters( 'fsbo_banner_button', __( 'List my home free', 'dos-fsbo-core' ) );
		echo '<div class="fsbo-banner" role="region" aria-label="' . esc_attr__( 'List your home for free', 'dos-fsbo-core' ) . '" hidden>';
		echo '<div class="fsbo-banner-inner"><p class="fsbo-banner-text">' . esc_html( $text ) . '</p>';
		echo '<a class="fsbo-banner-button" href="' . esc_url( Lifecycle::page_url( 'account' ) ) . '">' . esc_html( $button ) . '</a>';
		echo '<button type="button" class="fsbo-banner-close" aria-label="' . esc_attr__( 'Close', 'dos-fsbo-core' ) . '"><span aria-hidden="true">&times;</span></button>';
		echo '</div></div>';
	}
}
