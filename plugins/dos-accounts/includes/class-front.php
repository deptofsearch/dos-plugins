<?php
/**
 * The account page ([dos_account]), the sign-in form, and the header menu.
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
		add_filter( 'wp_nav_menu_args', array( __CLASS__, 'menu_args' ) );
		add_action( 'wp_head', array( __CLASS__, 'mark_member' ), 1 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_menu' ) );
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
			// Worth asking who it is. Only a request saved: the session answer decides, so a cached copy does no harm.
			'wpLogin'   => is_user_logged_in(),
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

	/**
	 * Before anything draws, so a cached page never shows a member the signed-out version first. The
	 * class only picks what is shown; every call still checks the real sign-in.
	 */
	public static function mark_member() {
		echo '<script>if(/(?:^|; )' . esc_js( Members::HINT_COOKIE ) . '=1/.test(document.cookie)){document.documentElement.classList.add("dos-member")}</script>' . "\n";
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

	/* ---------- Header menu ---------- */

	/**
	 * What the header says. A site's own plugin fills this with the dos_accounts_menu filter; the
	 * settings page wins where the owner typed something.
	 *
	 *   label        the member's menu
	 *   button       the sign-up button for visitors, '' for none
	 *   tab          the tab the button opens
	 *   phone_before a CSS selector: under it, on small screens, the button also stands in the header,
	 *                since the menu itself is folded away there. '' for no phone button.
	 *   phone_beside a CSS selector for the logo, which narrows to make room for that button
	 *   phone_label  the member's version of that phone button
	 */
	private static function menu_words() {
		$words = (array) apply_filters( 'dos_accounts_menu', array() ) + array(
			'label'        => __( 'My account', 'dos-accounts' ),
			'button'       => '',
			'tab'          => '',
			'phone_before' => '',
			'phone_beside' => '',
			'phone_label'  => '',
		);
		foreach ( array( 'label' => 'menu_label', 'button' => 'menu_button' ) as $word => $setting ) {
			$typed = (string) Settings::get( $setting );
			if ( '' !== $typed ) {
				$words[ $word ] = $typed;
			}
		}
		return $words;
	}

	/**
	 * Themify themes keep a finished menu for a month, filed under its arguments, so a menu saved before
	 * ours was switched on would go on showing without it. A mark that changes with our part of the menu
	 * makes them build it again.
	 */
	public static function menu_args( $args ) {
		if ( self::menu_on() && isset( $args['theme_location'] ) && $args['theme_location'] === (string) Settings::get( 'menu_location' ) ) {
			$args['dos_accounts'] = md5( self::menu_item( '', (object) $args ) );
		}
		return $args;
	}

	private static function menu_on() {
		return '' !== (string) Settings::get( 'menu_location' ) && Settings::get( 'page_id' ) && 'publish' === get_post_status( (int) Settings::get( 'page_id' ) );
	}

	public static function enqueue_menu() {
		if ( ! self::menu_on() ) {
			return;
		}
		$words = self::menu_words();
		wp_enqueue_style( 'dos-accounts-menu', plugins_url( 'assets/menu.css', PLUGIN_FILE ), array(), VERSION );
		wp_enqueue_script( 'dos-accounts-menu', plugins_url( 'assets/menu.js', PLUGIN_FILE ), array(), VERSION, true );
		wp_add_inline_script(
			'dos-accounts-menu',
			'window.DosAccountsMenu=' . wp_json_encode(
				array(
					'ajax'   => admin_url( 'admin-ajax.php' ),
					'rest'   => esc_url_raw( rest_url() ),
					'before' => (string) $words['phone_before'],
					'beside' => (string) $words['phone_beside'],
				),
				JSON_HEX_TAG | JSON_HEX_AMP
			) . ';',
			'before'
		);
	}

	/**
	 * Both versions are in the page, and mark_member()'s class shows one of them. That way the header
	 * is right from the first paint, and a cached page works for everybody.
	 */
	public static function menu_item( $items, $args ) {
		if ( ! self::menu_on() || ! isset( $args->theme_location ) || $args->theme_location !== (string) Settings::get( 'menu_location' ) ) {
			return $items;
		}
		$words  = self::menu_words();
		$items .= '<li class="menu-item dos-acct-menu dos-acct-menu--out"><a rel="nofollow" href="' . esc_url( self::url() ) . '">' . esc_html__( 'Sign in', 'dos-accounts' ) . '</a></li>';
		if ( '' !== $words['button'] ) {
			$items .= '<li class="menu-item dos-acct-menu dos-acct-menu--out dos-acct-menu--cta"><a rel="nofollow" data-dos-from="header" href="' . esc_url( self::url( $words['tab'] ) ) . '"><span class="dos-acct-menu__btn">' . esc_html( $words['button'] ) . '</span></a></li>';
		}
		$links = '';
		foreach ( self::tabs() as $id => $tab ) {
			$links .= '<a rel="nofollow" href="' . esc_url( self::url( $id ) ) . '">' . esc_html( $tab['label'] ) . '</a>';
		}
		return $items . '<li class="menu-item dos-acct-menu dos-acct-menu--in"><a rel="nofollow" class="dos-acct-menu__open" aria-expanded="false" aria-controls="dos-acct-menu-list" href="' . esc_url( self::url() ) . '"><span class="dos-acct-menu__btn">' . esc_html( $words['label'] ) . '</span></a>'
			. '<div class="dos-acct-menu__list" id="dos-acct-menu-list">' . $links . '<button type="button" data-dos-signout>' . esc_html__( 'Sign out', 'dos-accounts' ) . '</button></div>'
			. ( '' !== $words['phone_label'] ? '<a rel="nofollow" hidden class="dos-acct-menu__phone" href="' . esc_url( self::url( $words['tab'] ) ) . '">' . esc_html( $words['phone_label'] ) . '</a>' : '' ) . '</li>';
	}
}
