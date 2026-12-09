<?php
/**
 * Custom fields for the seller guides (pages) and news posts, registered for REST so the content
 * pipeline can write them. The dashboard reads fsbo_topic and fsbo_stages from the guide pages and
 * fsbo_seller_note from the news posts.
 *
 * @package FSBO
 */

namespace FSBO;

defined( 'ABSPATH' ) || exit;

final class Guide_Fields {

	/** Listing stages a guide can be tied to. */
	const STAGES = array( 'draft', 'review', 'live', 'contract', 'sold' );

	public static function hooks() {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_filter( 'rest_prepare_page', array( __CLASS__, 'hide_private_note' ), 10, 2 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_table_style' ) );
	}

	/**
	 * Guide styles (tables in <div class="fsbo-table">, the amber attorney notice <p class="fsbo-guide-notice">).
	 * Load them only on pages that use one of those classes; 0.15.4 added the notice check, since the hub
	 * and some guides have the notice but no table.
	 */
	public static function enqueue_table_style() {
		if ( ! is_singular() ) {
			return;
		}
		$post = get_queried_object();
		if ( $post instanceof \WP_Post && preg_match( '/class="(?:fsbo-table|fsbo-guide-notice)/', $post->post_content ) ) {
			wp_enqueue_style( 'fsbo-guides', plugins_url( 'assets/guides.css', PLUGIN_FILE ), array( 'fsbo-fonts' ), VERSION );
		}
	}

	public static function register() {
		if ( ! post_type_supports( 'page', 'custom-fields' ) ) {
			add_post_type_support( 'page', 'custom-fields' );
		}
		$auth = static function ( $allowed, $meta_key, $post_id ) {
			return $post_id ? current_user_can( 'edit_post', $post_id ) : current_user_can( 'edit_pages' );
		};
		$base = array(
			'single'        => true,
			'show_in_rest'  => true,
			'auth_callback' => $auth,
		);
		register_post_meta( 'page', 'fsbo_topic', array_merge( $base, array( 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ) ) );
		register_post_meta( 'page', 'fsbo_stages', array_merge( $base, array( 'type' => 'string', 'sanitize_callback' => array( __CLASS__, 'sanitize_stages' ) ) ) );
		register_post_meta( 'page', 'fsbo_attorney_review', array_merge( $base, array( 'type' => 'boolean', 'sanitize_callback' => 'rest_sanitize_boolean' ) ) );
		register_post_meta( 'page', 'fsbo_review_note', array_merge( $base, array( 'type' => 'string', 'sanitize_callback' => 'sanitize_textarea_field' ) ) );
		register_post_meta( 'post', 'fsbo_seller_note', array_merge( $base, array( 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ) ) );
		// Where a news post belongs on the dashboard's Real estate news page: national, state, county or city.
		// City posts also carry the fsbo_city term(s) they're about. Anything else is stored as ''.
		register_post_meta(
			'post',
			'fsbo_news_scope',
			array_merge(
				$base,
				array(
					'type'              => 'string',
					'sanitize_callback' => static function ( $value ) {
						$value = strtolower( trim( (string) $value ) );
						return in_array( $value, Dashboard::NEWS_SCOPES, true ) ? $value : '';
					},
				)
			)
		);
	}

	/** A comma list of the allowed stages, in the order given, duplicates and anything else dropped. */
	public static function sanitize_stages( $value ) {
		$parts = preg_split( '/[\s,;|]+/', strtolower( (string) $value ), -1, PREG_SPLIT_NO_EMPTY );
		$out   = array();
		foreach ( $parts as $part ) {
			if ( in_array( $part, self::STAGES, true ) && ! in_array( $part, $out, true ) ) {
				$out[] = $part;
			}
		}
		return implode( ',', $out );
	}

	/** The review note is for editors. A published page is public over REST, so strip it for everyone else. */
	public static function hide_private_note( $response, $post ) {
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			$data = $response->get_data();
			if ( isset( $data['meta']['fsbo_review_note'] ) ) {
				unset( $data['meta']['fsbo_review_note'] );
				$response->set_data( $data );
			}
		}
		return $response;
	}
}
