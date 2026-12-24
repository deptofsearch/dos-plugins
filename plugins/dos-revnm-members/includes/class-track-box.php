<?php
/**
 * "Track {City} home values": the sign-up box on city pages, added when the page is shown so no
 * page has to be re-rendered. Off until it is switched on under Tools → REVNM Members.
 *
 * The box is the same for every visitor, so cached pages can carry it.
 *
 * @package DOS_REVNM_Members
 */

namespace REVNM_Members;

defined( 'ABSPATH' ) || exit;

final class Track_Box {

	public static function hooks() {
		add_filter( 'the_content', array( __CLASS__, 'insert' ), 30 );
		add_shortcode( 'revnm_track_city', array( __CLASS__, 'shortcode' ) );
		add_action( 'dos_accounts_signed_in', array( __CLASS__, 'signed_in' ), 10, 2 );
	}

	private static function ready() {
		return function_exists( 'dos_accounts_sign_in_form' ) && dos_accounts_url() !== home_url( '/' );
	}

	public static function box( $page_id ) {
		$city = City_Data::city( $page_id, true );
		if ( ! $city || ! self::ready() ) {
			return '';
		}
		return '<div class="revnm-cta revnm-track"><p class="revnm-cta__title">' . esc_html( sprintf( 'Track %s home values', $city['city'] ) ) . '</p>'
			. '<p class="revnm-cta__sub">Free: your home’s value range, how fast similar homes sell, and one email a month when the numbers change.</p>'
			. str_replace(
				'class="dos-acct-form"',
				'class="dos-acct-form dos-acct-form--on-accent"',
				dos_accounts_sign_in_form(
					array(
						'signed_in' => 'Open my home values',
						'context'   => array( 'revnm_city' => $city['id'] ),
						'redirect'  => add_query_arg( 'city', $city['id'], dos_accounts_url() ) . '#overview',
					)
				)
			) . '</div>';
	}

	public static function shortcode() {
		return self::box( get_the_ID() );
	}

	/** Under the headline numbers (before the first section) on a v2 city page, else at the end. */
	public static function insert( $content ) {
		if ( ! Admin::setting( 'track_box' ) || ! is_page() || ! in_the_loop() || ! is_main_query() || get_the_ID() !== get_queried_object_id() || false !== strpos( $content, 'revnm-track' ) ) {
			return $content;
		}
		$box = self::box( get_the_ID() );
		if ( '' === $box ) {
			return $content;
		}
		$at = strpos( $content, '<h2 class="revnm-h2">' );
		return false === $at ? $content . $box : substr( $content, 0, $at ) . $box . substr( $content, $at );
	}

	/** Signing in from a city page follows that city. At the limit, the sign-in still works. */
	public static function signed_in( $user_id, $context ) {
		if ( ! empty( $context['revnm_city'] ) ) {
			Homes::follow( $user_id, (int) $context['revnm_city'] );
		}
	}
}
