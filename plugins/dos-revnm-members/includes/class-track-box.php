<?php
/**
 * The home value box on city pages, added when the page is shown so no page has to be re-rendered.
 * Off until it is switched on under Tools → REVNM Members.
 *
 * Visitors are asked for their address, then their email. Members see their own home there, what
 * changed in the city, or a button to follow it. The box is the same in the page for everybody, so
 * cached pages can carry it: assets/door.js fills in the member's version.
 *
 * @package DOS_REVNM_Members
 */

namespace REVNM_Members;

defined( 'ABSPATH' ) || exit;

final class Track_Box {

	/** Where a sign-up can come from, as the admin page names it. The keys are what door.js and the header send. */
	const SOURCES = array(
		'header'       => 'Header button',
		'home_search'  => 'Homepage search',
		'home_own'     => 'Homepage, own a home',
		'home_buy'     => 'Homepage, want to buy',
		'state_own'    => 'State page, own a home',
		'state_buy'    => 'State page, want to buy',
		'city_address' => 'City page, address',
		'city_follow'  => 'City page, follow',
		'account'      => 'Account page',
	);

	public static function hooks() {
		add_filter( 'the_content', array( __CLASS__, 'insert' ), 30 );
		add_shortcode( 'revnm_track_city', array( __CLASS__, 'shortcode' ) );
		add_action( 'dos_accounts_signed_in', array( __CLASS__, 'signed_in' ), 10, 2 );
		add_filter( 'dos_accounts_menu', array( __CLASS__, 'menu' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'on_page' ), 20 );
		add_action( 'wp_footer', array( __CLASS__, 'carry' ) );
	}

	/** The header's words. #menu-icon is the theme's button for the folded menu. */
	public static function menu( $words ) {
		return array(
			'label'        => 'My home values',
			'button'       => 'Track my home',
			'tab'          => 'homes',
			'phone_before' => '#menu-icon',
			'phone_beside' => '#site-logo',
			'phone_label'  => 'My homes',
		) + (array) $words;
	}

	public static function ready() {
		// The box needs what DoS Accounts 0.3.0 added. The two plugins update on their own.
		return function_exists( 'dos_accounts_sign_in_form' ) && defined( '\DOS_Accounts\Members::FROM' ) && dos_accounts_url() !== home_url( '/' );
	}

	/** Also what members.js needs for its own address box, so the account page loads it too. */
	public static function register_assets() {
		wp_register_script( 'revnm-door', plugins_url( 'assets/door.js', PLUGIN_FILE ), array( 'dos-accounts' ), VERSION, true );
		wp_register_style( 'revnm-door', plugins_url( 'assets/door.css', PLUGIN_FILE ), array( 'dos-accounts' ), VERSION );
	}

	public static function enqueue() {
		// The form's own markup isn't used, but making one loads DoS Accounts' script with its settings.
		dos_accounts_sign_in_form();
		wp_enqueue_script( 'revnm-door' );
		wp_enqueue_style( 'revnm-door' );
		if ( Lookup::ready() && function_exists( 'dos_city_search_enqueue_address' ) && dos_city_search_google_on() ) {
			dos_city_search_enqueue_address();
		}
	}

	/** Styles in the head on a city page, so the box doesn't draw unstyled. */
	public static function on_page() {
		if ( Admin::setting( 'track_box' ) && is_page() && self::ready() && City_Data::city( get_queried_object_id(), true ) ) {
			self::enqueue();
		}
	}

	public static function box( $page_id ) {
		$city = City_Data::city( $page_id, true );
		if ( ! $city || ! self::ready() ) {
			return '';
		}
		self::enqueue();
		$data = array(
			'id'     => $city['id'],
			'city'   => $city['city'],
			'url'    => dos_accounts_url(),
			'lookup' => Lookup::ready(),
		);
		return '<div class="rm-door revnm-track" data-revnm-door="' . esc_attr( wp_json_encode( $data ) ) . '">'
			. '<div class="rm-door__out"><p class="rm-door__title">' . esc_html( sprintf( $data['lookup'] ? 'What’s your %s home worth?' : 'Follow %s home prices', $city['city'] ) ) . '</p>'
			. '<div class="rm-door__body"><p>Get a value range from similar homes that sold nearby, and see how fast they’re selling. Free.</p></div></div>'
			. '<div class="rm-door__in"><p class="rm-door__wait">Loading your numbers…</p></div></div>';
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

	/**
	 * An address picked in the homepage search goes along to the city page, in this tab only, so the
	 * box there can offer its value range. The search itself is DoS City Search's and is left alone.
	 */
	public static function carry() {
		if ( ! is_front_page() || ! Admin::setting( 'track_box' ) || ! self::ready() || ! Lookup::ready() ) {
			return;
		}
		echo '<script>document.addEventListener("dos-city-search:place",function(e){var d=e.detail;if(!d||!d.street||!d.place_id){return}try{sessionStorage.setItem("revnmAddress",JSON.stringify({place:d,label:d.street,from:"home_search",at:Date.now()}))}catch(x){}});</script>' . "\n";
	}

	/** Signing in from a city page follows that city. At the limit, the sign-in still works. */
	public static function signed_in( $user_id, $context ) {
		if ( ! empty( $context['revnm_city'] ) ) {
			Homes::follow( $user_id, (int) $context['revnm_city'] );
		}
	}

	/** Which button each member signed up from, most first: array( name => count ). */
	public static function sources() {
		global $wpdb;
		$out = array();
		if ( ! defined( '\DOS_Accounts\Members::FROM' ) ) {
			return $out;
		}
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT meta_value came_from, COUNT(*) n FROM {$wpdb->usermeta} WHERE meta_key=%s GROUP BY meta_value ORDER BY n DESC", \DOS_Accounts\Members::FROM ) ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$out[ self::source( $row->came_from ) ] = (int) $row->n;
		}
		return $out;
	}

	public static function source( $key ) {
		return isset( self::SOURCES[ $key ] ) ? self::SOURCES[ $key ] : (string) $key;
	}
}
