<?php
/**
 * The account page ([dos_account]), the sign-in form, and the header menu item.
 *
 * All of it is safe on cached pages: the HTML is the same for everybody, and the script asks who
 * is signed in after it loads.
 *
 * @package DOS_Accounts
 */

namespace DOS_Accounts;

defined( 'ABSPATH' ) || exit;

final class Front {

	const SHORTCODE = 'dos_account';

	private static $tabs = array();

	public static function hooks() {
		add_shortcode( self::SHORTCODE, array( __CLASS__, 'dashboard' ) );
		add_action( 'init', array( __CLASS__, 'register_assets' ) );
		add_action( 'template_redirect', array( __CLASS__, 'account_page_headers' ), 0 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_on_page' ) );
		add_filter( 'wp_robots', array( __CLASS__, 'robots' ), 30 );
		add_filter( 'wp_sitemaps_posts_query_args', array( __CLASS__, 'sitemap' ) );
		add_filter( 'wp_nav_menu_items', array( __CLASS__, 'menu_item' ), 10, 2 );
		add_action( 'wp_footer', array( __CLASS__, 'menu_script' ) );
	}

	public static function register_tab( $id, array $args ) {
		$id = sanitize_title( $id );
		if ( '' === $id || 'account' === $id ) {
			return;
		}
		self::$tabs[ $id ] = array(
			'label'   => isset( $args['label'] ) ? (string) $args['label'] : $id,
			'order'   => isset( $args['order'] ) ? (int) $args['order'] : 50,
			'scripts' => isset( $args['scripts'] ) ? (array) $args['scripts'] : array(),
			'styles'  => isset( $args['styles'] ) ? (array) $args['styles'] : array(),
		);
	}

	/** Registered tabs in order, with the built-in account tab last. */
	public static function tabs() {
		$tabs = self::$tabs;
		uasort(
			$tabs,
			static function ( $a, $b ) {
				return $a['order'] <=> $b['order'];
			}
		);
		$tabs['account'] = array(
			'label'   => __( 'Email and account', 'dos-accounts' ),
			'order'   => 1000,
			'scripts' => array(),
			'styles'  => array(),
		);
		return $tabs;
	}

	public static function url( $tab = '' ) {
		$page = (int) Settings::get( 'page_id' );
		$url  = $page && 'publish' === get_post_status( $page ) ? get_permalink( $page ) : home_url( '/' );
		return $url . ( '' !== $tab ? '#' . $tab : '' );
	}

	public static function register_assets() {
		wp_register_style( 'dos-accounts', plugins_url( 'assets/account.css', PLUGIN_FILE ), array(), VERSION );
		wp_register_script( 'dos-accounts', plugins_url( 'assets/account.js', PLUGIN_FILE ), array(), VERSION, true );
		wp_register_script( 'dos-accounts-turnstile', 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit', array(), null, true ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters
	}

	private static function enqueue() {
		static $done = false;
		if ( $done ) {
			return;
		}
		$done = true;
		if ( Security::turnstile_enabled() ) {
			wp_enqueue_script( 'dos-accounts-turnstile' );
		}
		wp_enqueue_style( 'dos-accounts' );
		wp_enqueue_script( 'dos-accounts' );
		wp_add_inline_script( 'dos-accounts', 'window.DosAccountsConfig=' . wp_json_encode( self::config(), JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
	}

	private static function config() {
		$tabs = array();
		foreach ( self::tabs() as $id => $tab ) {
			$tabs[] = array(
				'id'    => $id,
				'label' => $tab['label'],
			);
		}
		$consent = (string) Settings::get( 'consent' );
		return array(
			'rest'      => esc_url_raw( rest_url() ),
			'ajax'      => admin_url( 'admin-ajax.php' ),
			'page'      => self::url(),
			'site'      => Settings::site_name(),
			'privacy'   => get_privacy_policy_url(),
			'turnstile' => Security::turnstile_enabled() ? (string) Settings::get( 'turnstile_key' ) : '',
			'consent'   => '' !== $consent ? $consent : __( 'Your free account includes our email updates. You can turn them off at any time.', 'dos-accounts' ),
			'tabs'      => $tabs,
		);
	}

	private static function on_account_page() {
		$page = (int) Settings::get( 'page_id' );
		return $page > 0 && is_page( $page );
	}

	public static function account_page_headers() {
		if ( ! self::on_account_page() ) {
			return;
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		do_action( 'litespeed_control_set_nocache', 'member account page' );
		nocache_headers();
	}

	/** In the head on the account page, so it doesn't flash unstyled. */
	public static function enqueue_on_page() {
		if ( self::on_account_page() ) {
			self::enqueue_dashboard();
		}
	}

	private static function enqueue_dashboard() {
		self::enqueue();
		foreach ( self::tabs() as $tab ) {
			array_map( 'wp_enqueue_script', $tab['scripts'] );
			array_map( 'wp_enqueue_style', $tab['styles'] );
		}
	}

	public static function robots( $robots ) {
		if ( is_array( $robots ) && self::on_account_page() ) {
			$robots['noindex'] = true;
			$robots['follow']  = true;
			unset( $robots['index'] );
		}
		return $robots;
	}

	public static function sitemap( $args ) {
		$page = (int) Settings::get( 'page_id' );
		if ( $page > 0 && is_array( $args ) && isset( $args['post_type'] ) && 'page' === $args['post_type'] ) {
			$args['post__not_in']   = isset( $args['post__not_in'] ) ? (array) $args['post__not_in'] : array(); // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams
			$args['post__not_in'][] = $page;
		}
		return $args;
	}

	public static function dashboard() {
		self::enqueue_dashboard();
		return '<div class="dos-acct" data-dos-account><p class="dos-acct__loading">' . esc_html__( 'Loading your account…', 'dos-accounts' ) . '</p></div>'
			. '<noscript><p>' . esc_html__( 'Your account needs JavaScript. Please turn it on and reload the page.', 'dos-accounts' ) . '</p></noscript>';
	}

	/**
	 * @param array $args button, label, signed_in (link text for members), context (short strings),
	 *                    redirect (where to go afterwards; default the account page).
	 */
	public static function sign_in_form( array $args = array() ) {
		self::enqueue();
		$data = array(
			'button'   => isset( $args['button'] ) ? (string) $args['button'] : __( 'Send my code', 'dos-accounts' ),
			'label'    => isset( $args['label'] ) ? (string) $args['label'] : __( 'Email address', 'dos-accounts' ),
			'signedIn' => isset( $args['signed_in'] ) ? (string) $args['signed_in'] : __( 'Go to my account', 'dos-accounts' ),
			'context'  => isset( $args['context'] ) ? (array) $args['context'] : array(),
			'redirect' => isset( $args['redirect'] ) ? (string) $args['redirect'] : self::url(),
		);
		return '<div class="dos-acct-form" data-dos-signin="' . esc_attr( wp_json_encode( $data ) ) . '"><a class="dos-acct-btn" href="' . esc_url( self::url() ) . '">' . esc_html__( 'Sign in', 'dos-accounts' ) . '</a></div>';
	}

	/* ---------- Header item ---------- */

	public static function menu_item( $items, $args ) {
		$location = (string) Settings::get( 'menu_location' );
		if ( '' === $location || ! isset( $args->theme_location ) || $args->theme_location !== $location || ! Settings::get( 'page_id' ) ) {
			return $items;
		}
		$label = (string) Settings::get( 'menu_label' );
		return $items . '<li class="menu-item dos-acct-menu"><a href="' . esc_url( self::url() ) . '" data-in="' . esc_attr( '' !== $label ? $label : __( 'My account', 'dos-accounts' ) ) . '">' . esc_html__( 'Sign in', 'dos-accounts' ) . '</a></li>';
	}

	public static function menu_script() {
		if ( '' === (string) Settings::get( 'menu_location' ) ) {
			return;
		}
		echo '<script>if(/(?:^|; )' . esc_js( Members::HINT_COOKIE ) . '=1/.test(document.cookie)){document.querySelectorAll(".dos-acct-menu a[data-in]").forEach(function(a){a.textContent=a.getAttribute("data-in")})}</script>' . "\n";
	}
}
