<?php
/**
 * The header menu's account item: a "Sign In" pill that reads "My Listings" for a signed-in seller.
 *
 * Pages are served from a page cache, so the HTML always says "Sign In" and never depends on who asked.
 * A small inline script relabels it from a cookie (`fsbo_in`) instead of calling the server on every page.
 * The cookie holds only "1", is set when WordPress sets the login cookie and removed when it is cleared,
 * and sync() keeps it in step for sellers who signed in before it existed or whose session ended.
 *
 * The item replaces any menu items that link to the account or dashboard page (the older
 * "My Listings" and "Register" items), so a site needs no menu edit when this ships.
 *
 * @package FSBO
 */

namespace FSBO;

defined( 'ABSPATH' ) || exit;

final class Nav {

	const COOKIE = 'fsbo_in';

	public static function hooks() {
		add_filter( 'wp_nav_menu_objects', array( __CLASS__, 'drop_old_items' ), 20, 2 );
		add_filter( 'wp_nav_menu_items', array( __CLASS__, 'menu_item' ), 20, 2 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'set_logged_in_cookie', array( __CLASS__, 'on_login_cookie' ), 10, 4 );
		add_action( 'clear_auth_cookie', array( __CLASS__, 'clear' ) );
		add_action( 'init', array( __CLASS__, 'sync' ), 20 );
	}

	/**
	 * Which menus get the item: a theme location or a menu_id. Themify themes print their main menu with
	 * theme_location and menu_id `main-nav`. Filter `fsbo_nav_menus` for another theme, or return an
	 * empty array to turn the item off (the old menu items then stay as they are).
	 */
	public static function targets() {
		return (array) apply_filters( 'fsbo_nav_menus', array( 'main-nav' ) );
	}

	/** True when a wp_nav_menu() call prints one of the target menus. */
	public static function is_target( $args ) {
		$targets = self::targets();
		if ( ! $targets || ! is_object( $args ) ) {
			return false;
		}
		$location = isset( $args->theme_location ) ? (string) $args->theme_location : '';
		$menu_id  = isset( $args->menu_id ) ? (string) $args->menu_id : '';
		return ( '' !== $location && in_array( $location, $targets, true ) ) || ( '' !== $menu_id && in_array( $menu_id, $targets, true ) );
	}

	/** Page IDs the pill stands in for: the account page and the seller dashboard. */
	private static function page_ids() {
		return array_filter( array( (int) get_option( 'fsbo_page_account' ), (int) get_option( 'fsbo_page_dashboard' ) ) );
	}

	/** True when the account page exists, so the pill has somewhere to go. */
	public static function ready() {
		$id = (int) get_option( 'fsbo_page_account' );
		return $id > 0 && 'publish' === get_post_status( $id );
	}

	/** Remove menu items that point at the account or dashboard page; the pill replaces them. */
	public static function drop_old_items( $items, $args ) {
		if ( ! self::ready() || ! self::is_target( $args ) ) {
			return $items;
		}
		$ids = self::page_ids();
		return array_values(
			array_filter(
				(array) $items,
				function ( $item ) use ( $ids ) {
					return ! ( is_object( $item ) && isset( $item->object, $item->object_id ) && 'page' === $item->object && in_array( (int) $item->object_id, $ids, true ) && empty( $item->menu_item_parent ) );
				}
			)
		);
	}

	/**
	 * The `<li>`. Always the signed-out label and link, and never marked current, so a cached menu is the same on
	 * every page and for everyone. Themify caches menu HTML and re-marks only its own items (by their page-ID
	 * class), so the script marks the pill current from `data-fsbo-paths` (the account and dashboard paths).
	 */
	public static function item_html() {
		$out     = add_query_arg( 'fsbo_tab', 'login', Lifecycle::page_url( 'account' ) );
		$dash_id = (int) get_option( 'fsbo_page_dashboard' );
		$in      = $dash_id > 0 && 'publish' === get_post_status( $dash_id ) ? Lifecycle::page_url( 'dashboard' ) : Lifecycle::page_url( 'account' );
		$paths   = array();
		foreach ( self::page_ids() as $id ) {
			if ( 'publish' === get_post_status( $id ) ) {
				$paths[] = trailingslashit( (string) wp_parse_url( get_permalink( $id ), PHP_URL_PATH ) );
			}
		}
		return sprintf(
			'<li class="menu-item fsbo-nav-account"><a href="%1$s" data-fsbo-nav data-href-in="%2$s" data-label-in="%3$s" data-fsbo-paths="%4$s">%5$s</a></li>',
			esc_url( $out ),
			esc_url( $in ),
			esc_attr__( 'My Listings', 'dos-fsbo-core' ),
			esc_attr( implode( ' ', array_unique( $paths ) ) ),
			esc_html__( 'Sign In', 'dos-fsbo-core' )
		);
	}

	public static function menu_item( $items, $args ) {
		if ( ! self::ready() || ! self::is_target( $args ) || false !== strpos( (string) $items, 'fsbo-nav-account' ) ) {
			return $items;
		}
		return $items . self::item_html();
	}

	/**
	 * The pill's style and the relabel script, inline so no page gets an extra request.
	 *
	 * Desktop: an outline pill in the site's call-to-action color, drawn behind the link so the link keeps the
	 * theme's padding and lines up with its neighbors. Hover, focus and the account pages fill it. The theme's
	 * hover/current box behind menu links is cleared on this item so only the pill shows. The doubled id outranks
	 * Themify's two-id "#mobile-menu #main-nav li.current-menu-item > a".
	 * Themify's phone menu (body.mobile_menu_active): plain text in the call-to-action color.
	 * Colors come only from the site's tokens (--fsbo-cta, --fsbo-cta-dark) plus #fff.
	 */
	public static function enqueue() {
		if ( ! self::ready() || ! self::targets() ) {
			return;
		}
		$c   = 'var(--fsbo-cta,#c2541f)';
		$sel = 'html body:not(.mobile_menu_active) #main-nav#main-nav li.fsbo-nav-account';
		$css = 'html body #main-nav#main-nav li.fsbo-nav-account>a{color:' . $c . ';font-weight:700}'
			. 'html body.mobile_menu_active #main-nav#main-nav li.fsbo-nav-account>a{color:var(--fsbo-sand,#fff)}'
			. $sel . ',' . $sel . ':hover{background:transparent}'
			. $sel . '>a{position:relative;isolation:isolate;margin-left:.4rem;color:#fff;background:transparent}'
			. $sel . '>a::before{content:"";position:absolute;z-index:-1;left:2px;right:2px;top:50%;height:2.6em;transform:translateY(-50%);border:2px solid ' . $c . ';border-radius:999px;background:' . $c . ';box-sizing:border-box;pointer-events:none;transition:background-color .15s,border-color .15s}'
			. $sel . '>a:is(:hover,:focus-visible,[aria-current]){color:#fff;background:transparent}'
			. $sel . '>a:is(:hover,:focus-visible,[aria-current])::before{background:var(--fsbo-cta-dark,#a3441a);border-color:var(--fsbo-cta-dark,#a3441a)}';
		wp_register_style( 'fsbo-nav', false, array(), VERSION );
		wp_enqueue_style( 'fsbo-nav' );
		wp_add_inline_style( 'fsbo-nav', $css );

		$js = '(function(){function run(){var here=location.pathname.replace(/\\/?$/,"/"),signedIn=/(?:^|;\\s*)' . self::COOKIE . '=1(?:;|$)/.test(document.cookie);'
			. 'document.querySelectorAll("a[data-fsbo-nav]").forEach(function(a){'
			. 'if((a.getAttribute("data-fsbo-paths")||"").split(" ").indexOf(here)>-1){a.setAttribute("aria-current","page");a.parentNode.classList.add("current-menu-item");}'
			. 'if(signedIn){a.textContent=a.getAttribute("data-label-in");a.setAttribute("href",a.getAttribute("data-href-in"));a.parentNode.classList.add("is-signed-in");}});}'
			. 'if(document.readyState==="loading"){document.addEventListener("DOMContentLoaded",run);}else{run();}})();';
		wp_register_script( 'fsbo-nav', false, array(), VERSION, array( 'in_footer' => true ) );
		wp_enqueue_script( 'fsbo-nav' );
		wp_add_inline_script( 'fsbo-nav', $js );
	}

	/** Runs when WordPress sets the login cookie (code sign-in included); `$expire` matches it. */
	public static function on_login_cookie( $cookie, $expire, $expiration, $user_id ) {
		if ( $user_id ) {
			self::set( (int) $expire );
		}
	}

	/** Keep the cookie in step with the login on any request PHP serves (cached pages don't reach here). */
	public static function sync() {
		$has = isset( $_COOKIE[ self::COOKIE ] );
		if ( is_user_logged_in() ) {
			if ( ! $has ) {
				self::set( 0 );
			}
		} elseif ( $has ) {
			self::clear();
		}
	}

	public static function set( $expire ) {
		self::write( '1', $expire );
		$_COOKIE[ self::COOKIE ] = '1';
	}

	public static function clear() {
		self::write( '', time() - YEAR_IN_SECONDS );
		unset( $_COOKIE[ self::COOKIE ] );
	}

	private static function write( $value, $expire ) {
		if ( headers_sent() ) {
			return;
		}
		setcookie(
			self::COOKIE,
			$value,
			array(
				'expires'  => (int) $expire,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => COOKIE_DOMAIN,
				'secure'   => is_ssl(),
				'httponly' => false, // The relabel script reads it; it holds only "1".
				'samesite' => 'Lax',
			)
		);
	}
}
