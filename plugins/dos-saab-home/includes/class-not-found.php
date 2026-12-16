<?php
/**
 * The 404 page: while switched on, a missing address is drawn by this plugin's own template instead of the theme's
 * bare "404 Page not found."
 *
 * Three versions, picked at random on each request (or one fixed in the setting):
 *   plate  "Someone already ate this page." A drawn, licked-clean plate, search, and the newest reviews as cards.
 *   table  "Table 404. No such table." A server's ticket whose specials are the site's Best in Tri-Cities pages.
 *   both   The plate headline and search, the newest reviews, and the ticket beside them.
 *
 * The pick is made on the server. shotandabeer.com's page cache (WP-Optimize) and the host's proxy never store a
 * 404 (checked 2026-12-15: "Page type is not cacheable (search, 404 or password-protected)"), so every visitor gets
 * a fresh pick without any script. The response keeps its 404 status: only the page body changes.
 *
 * @package DOS_SAAB
 */

namespace DOS_SAAB;

defined( 'ABSPATH' ) || exit;

final class Not_Found {

	const OPTION   = 'saab_404';
	const VERSIONS = array( 'plate', 'table', 'both' );

	/** Newest reviews on the cards, and how many specials the ticket lists. */
	const REVIEWS  = 3;
	const SPECIALS = 8;

	/** The hub page and the pattern of its children's slugs (/best-burger-in-tri-cities/ and so on). */
	const BEST_HUB     = 'best-in-tri-cities';
	const BEST_PATTERN = '/^best-.+-in-tri-cities$/';

	/** This request's version, once picked, so the body class and the template agree. */
	private static $picked = null;

	public static function defaults() {
		return array(
			'on'      => false,
			'version' => 'rotate',
		);
	}

	public static function settings() {
		$s = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $s ) ? $s : array() );
	}

	public static function hooks() {
		add_filter( 'template_include', array( __CLASS__, 'template' ), PHP_INT_MAX - 10 );
		add_filter( 'body_class', array( __CLASS__, 'body_class' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/* ---------------------------------------------------------------- state of the request */

	/** The version an administrator forces with ?saab_404=plate|table|both, or ''. */
	private static function forced() {
		if ( ! isset( $_GET['saab_404'] ) || ! current_user_can( 'manage_options' ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return '';
		}
		$v = sanitize_key( wp_unslash( $_GET['saab_404'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		return in_array( $v, self::VERSIONS, true ) ? $v : 'rotate';
	}

	/** True when this request is a 404 and ours draws it: switched on, or an administrator previewing. */
	public static function active() {
		if ( is_admin() || ! did_action( 'wp' ) || ! is_404() || is_feed() ) {
			return false;
		}
		return self::settings()['on'] || '' !== self::forced();
	}

	/** The version this request shows. Rotate picks one of the three at random. */
	public static function version() {
		if ( null !== self::$picked ) {
			return self::$picked;
		}
		$want = self::forced();
		if ( '' === $want ) {
			$want = (string) self::settings()['version'];
		}
		self::$picked = in_array( $want, self::VERSIONS, true ) ? $want : self::VERSIONS[ wp_rand( 0, count( self::VERSIONS ) - 1 ) ];
		return self::$picked;
	}

	/** Forget the request's pick (tests make several requests in a row). */
	public static function reset() {
		self::$picked = null;
	}

	public static function preview_url( $version = '' ) {
		return add_query_arg( 'saab_404', $version ? $version : 'rotate', home_url( '/saab-404-preview/' ) );
	}

	public static function body_class( $classes ) {
		if ( self::active() ) {
			$classes[] = 'saab-404-on';
		}
		return $classes;
	}

	public static function enqueue() {
		if ( ! self::active() ) {
			return;
		}
		wp_enqueue_style( 'saab-404', DOS_SAAB_HOME_URL . 'assets/saab-404.css', array(), DOS_SAAB_HOME_VERSION );
	}

	public static function template( $template ) {
		if ( ! self::active() ) {
			return $template;
		}
		$ours = dirname( DOS_SAAB_HOME_FILE ) . '/templates/404.php';
		return is_readable( $ours ) ? $ours : $template;
	}

	/* ---------------------------------------------------------------- data */

	/**
	 * The newest published reviews: link, photo, date, restaurant and the dish part of the title.
	 *
	 * @return array[]
	 */
	public static function reviews( $n = self::REVIEWS ) {
		$posts = get_posts(
			array(
				'post_type'           => 'post',
				'post_status'         => 'publish',
				'posts_per_page'      => $n,
				'ignore_sticky_posts' => true,
				'no_found_rows'       => true,
			)
		);
		$out = array();
		foreach ( (array) $posts as $p ) {
			$parts = self::split_title( html_entity_decode( get_the_title( $p ), ENT_QUOTES, 'UTF-8' ) );
			$place = self::restaurant( $p->ID );
			$out[] = array(
				'url'   => get_permalink( $p ),
				'dish'  => $parts['dish'],
				'place' => '' !== $place ? $place : $parts['place'],
				'date'  => get_the_date( 'M j, Y', $p ),
				'img'   => get_the_post_thumbnail(
					$p,
					'medium_large',
					array(
						'class'    => 'saab-404-card__img',
						'alt'      => '',
						'loading'  => 'lazy',
						'decoding' => 'async',
						'sizes'    => '(max-width: 700px) 100vw, 360px',
					)
				),
			);
		}
		return $out;
	}

	/**
	 * "Beef Pho at Yummie Pho – November 20, 2026" → dish "Beef Pho", place "Yummie Pho". The date suffix goes (the
	 * card shows the post date); the last " at " splits dish from place. A title without " at " is all dish.
	 */
	public static function split_title( $title ) {
		$t = trim( preg_replace( '/\s+[–—-]\s+[A-Z][a-z]+ \d{1,2},? \d{4}\s*$/u', '', $title ) );
		$i = strrpos( $t, ' at ' );
		if ( false === $i ) {
			return array( 'dish' => $t, 'place' => '' );
		}
		return array( 'dish' => trim( substr( $t, 0, $i ) ), 'place' => trim( substr( $t, $i + 4 ) ) );
	}

	private static function restaurant( $post_id ) {
		if ( ! taxonomy_exists( 'saab_restaurant' ) ) {
			return '';
		}
		$t = get_the_terms( $post_id, 'saab_restaurant' );
		return ( $t && ! is_wp_error( $t ) ) ? html_entity_decode( $t[0]->name, ENT_QUOTES, 'UTF-8' ) : '';
	}

	/**
	 * Tonight's specials: published Best in Tri-Cities pages, shuffled, at most $n. Label is the title without
	 * " in Tri-Cities" ("Best Fish & Chips"). Links only: the ticket never names a winner, the page does.
	 *
	 * @return array[] each with label and url
	 */
	public static function specials( $n = self::SPECIALS ) {
		$pages = get_posts(
			array(
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'posts_per_page' => 100,
				'no_found_rows'  => true,
			)
		);
		$out = array();
		foreach ( (array) $pages as $p ) {
			if ( self::BEST_HUB === $p->post_name || ! preg_match( self::BEST_PATTERN, (string) $p->post_name ) ) {
				continue;
			}
			$label = html_entity_decode( get_the_title( $p ), ENT_QUOTES, 'UTF-8' );
			$label = trim( preg_replace( '/\s+in\s+(the\s+)?Tri-Cities\s*$/i', '', $label ) );
			$out[] = array(
				'label' => $label,
				'url'   => get_permalink( $p ),
			);
		}
		shuffle( $out );
		return array_slice( $out, 0, $n );
	}

	public static function best_hub_url() {
		$hub = get_page_by_path( self::BEST_HUB );
		return $hub ? get_permalink( $hub ) : home_url( '/' . self::BEST_HUB . '/' );
	}

	/* ---------------------------------------------------------------- markup */

	public static function render( $version = null ) {
		$v = $version ? $version : self::version();
		$o = '<div class="saab-404 saab-404--' . esc_attr( $v ) . '" data-version="' . esc_attr( $v ) . '">';
		if ( 'table' === $v ) {
			$o .= '<div class="saab-404__row saab-404__row--top">';
			$o .= '<div class="saab-404__intro">'
				. self::eyebrow( __( 'Error 404 · Page not found', 'dos-saab-home' ) )
				. '<h1 class="saab-404__title">' . esc_html__( 'Table 404. No such table.', 'dos-saab-home' ) . '</h1>'
				. '<p class="saab-404__lede">' . esc_html__( "We checked the floor plan twice. Whatever you were looking for got moved or never made it onto the menu. Grab a seat at one of tonight's specials instead.", 'dos-saab-home' ) . '</p>'
				. self::search_html( 'saab-404-q' )
				. self::home_link()
				. '</div>';
			$o .= '<div class="saab-404__side">' . self::ticket_html() . '</div>';
			$o .= '</div>';
		} else {
			$both = 'both' === $v;
			$o   .= '<div class="saab-404__row saab-404__row--hero">';
			$o   .= '<div class="saab-404__plate">' . self::plate_svg() . '</div>';
			$o   .= '<div class="saab-404__intro">'
				. self::eyebrow( $both ? __( 'Error 404 · Table 404 · No such table', 'dos-saab-home' ) : __( 'Error 404 · Page not found', 'dos-saab-home' ) )
				. '<h1 class="saab-404__title">' . esc_html__( 'Someone already ate this page.', 'dos-saab-home' ) . '</h1>'
				. '<p class="saab-404__lede">' . ( $both
					? esc_html__( "Nothing left but crumbs, and the server can't find your table either. Pull up a chair at something fresh.", 'dos-saab-home' )
					: esc_html__( "Nothing left but crumbs. The link might be old, or the page got cleared off the menu. The kitchen's still open, though.", 'dos-saab-home' ) ) . '</p>'
				. self::search_html( 'saab-404-q' )
				. ( $both ? '' : self::home_link() )
				. '</div></div>';
			if ( $both ) {
				$o .= '<div class="saab-404__row saab-404__row--split"><div class="saab-404__main">' . self::reviews_html() . self::home_link() . '</div>'
					. '<div class="saab-404__side">' . self::ticket_html() . '</div></div>';
			} else {
				$o .= self::reviews_html();
			}
		}
		return $o . '</div>';
	}

	private static function eyebrow( $text ) {
		return '<p class="saab-404__eyebrow">' . esc_html( $text ) . '</p>';
	}

	private static function home_link() {
		return '<a class="saab-404__btn saab-404__btn--ghost" href="' . esc_url( home_url( '/' ) ) . '">' . esc_html__( 'Back to the homepage', 'dos-saab-home' ) . '</a>';
	}

	private static function search_html( $id ) {
		return '<form class="saab-404__search" role="search" method="get" action="' . esc_url( home_url( '/' ) ) . '">'
			. '<label class="saab-404__label" for="' . esc_attr( $id ) . '">' . esc_html__( 'Look for something else', 'dos-saab-home' ) . '</label>'
			. '<span class="saab-404__searchrow"><input id="' . esc_attr( $id ) . '" class="saab-404__input" type="search" name="s" placeholder="' . esc_attr__( 'A restaurant, a dish, a city', 'dos-saab-home' ) . '">'
			. '<button type="submit" class="saab-404__btn">' . esc_html__( 'Search', 'dos-saab-home' ) . '</button></span>'
			. '</form>';
	}

	private static function reviews_html() {
		$reviews = self::reviews();
		if ( ! $reviews ) {
			return '';
		}
		$o  = '<section class="saab-404__served" aria-labelledby="saab-404-served"><div class="saab-404__head"><h2 id="saab-404-served" class="saab-404__h2">' . esc_html__( 'Just Served', 'dos-saab-home' ) . '</h2>';
		$pp = (int) get_option( 'page_for_posts' );
		if ( $pp ) {
			$o .= '<a class="saab-404__more" href="' . esc_url( get_permalink( $pp ) ) . '">' . esc_html__( 'All reviews', 'dos-saab-home' ) . '</a>';
		}
		$o .= '</div><p class="saab-404__note">' . esc_html__( 'The three newest reviews, still warm.', 'dos-saab-home' ) . '</p><ul class="saab-404__cards">';
		foreach ( $reviews as $r ) {
			$meta = array_filter( array( $r['date'], $r['place'] ) );
			$o   .= '<li><a class="saab-404-card" href="' . esc_url( $r['url'] ) . '">'
				. '<span class="saab-404-card__media">' . $r['img'] . '</span>'
				. '<span class="saab-404-card__text">'
				. ( $meta ? '<span class="saab-404-card__meta">' . esc_html( implode( ' · ', $meta ) ) . '</span>' : '' )
				. '<span class="saab-404-card__title">' . esc_html( $r['dish'] ) . '</span>'
				. '<span class="saab-404-card__go">' . esc_html__( 'Read the review', 'dos-saab-home' ) . '</span>'
				. '</span></a></li>';
		}
		return $o . '</ul></section>';
	}

	private static function ticket_html() {
		$o  = '<section class="saab-404-ticket" aria-labelledby="saab-404-ticket">';
		$o .= '<header class="saab-404-ticket__head"><h2 id="saab-404-ticket">' . esc_html__( 'Server Ticket', 'dos-saab-home' ) . '</h2><span>No. 000404</span></header>';
		$o .= '<div class="saab-404-ticket__body">';
		$o .= '<dl class="saab-404-ticket__facts">'
			. '<div><dt>' . esc_html__( 'Table', 'dos-saab-home' ) . '</dt><dd>404</dd></div>'
			. '<div><dt>' . esc_html__( 'Guests', 'dos-saab-home' ) . '</dt><dd>1</dd></div>'
			. '<div><dt>' . esc_html__( 'Server', 'dos-saab-home' ) . '</dt><dd>SAAB</dd></div></dl>';
		$o .= '<p class="saab-404-ticket__stamp">' . esc_html__( 'Table 404 – no such table', 'dos-saab-home' ) . '</p>';
		$specials = self::specials();
		if ( $specials ) {
			$o .= '<p class="saab-404-ticket__h">' . esc_html__( "Tonight's Specials", 'dos-saab-home' ) . '<span>' . esc_html__( 'From Best in Tri-Cities', 'dos-saab-home' ) . '</span></p><ul class="saab-404-ticket__list">';
			foreach ( $specials as $s ) {
				$o .= '<li><a href="' . esc_url( $s['url'] ) . '"><span class="saab-404-ticket__item">' . esc_html( $s['label'] ) . '</span><span class="saab-404-ticket__dots" aria-hidden="true"></span><span class="saab-404-ticket__pick">' . esc_html__( 'See the pick', 'dos-saab-home' ) . '</span></a></li>';
			}
			$o .= '</ul>';
		}
		$o .= '<a class="saab-404__btn" href="' . esc_url( self::best_hub_url() ) . '">' . esc_html__( 'See the whole list', 'dos-saab-home' ) . '</a>';
		$o .= '<p class="saab-404-ticket__foot">' . esc_html__( 'Thank you · Please seat yourself', 'dos-saab-home' ) . '</p>';
		return $o . '</div></section>';
	}

	/** A drawn plate, licked clean: crumbs and a smear, fork and knife. Decorative. */
	private static function plate_svg() {
		return '<svg class="saab-404__plate-svg" viewBox="0 0 400 400" aria-hidden="true" focusable="false">'
			. '<ellipse cx="200" cy="214" rx="176" ry="176" fill="#e2e2e2"/>'
			. '<circle cx="200" cy="204" r="176" fill="#ffffff" stroke="#cccccc" stroke-width="2"/>'
			. '<circle cx="200" cy="204" r="124" fill="none" stroke="#e9e9e9" stroke-width="2"/>'
			. '<path d="M128 236 C 160 200, 214 238, 262 196" fill="none" stroke="#e2d4b0" stroke-width="10" stroke-linecap="round" opacity=".8"/>'
			. '<path d="M150 170 C 176 158, 196 176, 222 166" fill="none" stroke="#eadfc4" stroke-width="6" stroke-linecap="round"/>'
			. '<g fill="#b89a5e"><circle cx="176" cy="210" r="3.2"/><circle cx="236" cy="184" r="2.8"/><circle cx="270" cy="250" r="2.4"/></g>'
			. '<g fill="#a07e3e"><circle cx="192" cy="222" r="2.2"/><circle cx="160" cy="246" r="1.8"/><circle cx="140" cy="200" r="1.6"/><circle cx="214" cy="248" r="3"/></g>'
			. '<g fill="#111111"><circle cx="250" cy="226" r="2"/><circle cx="226" cy="206" r="1.6"/></g>'
			. '<g transform="rotate(-38 200 204)"><rect x="300" y="196" width="88" height="14" rx="7" fill="#555555"/><rect x="232" y="199" width="72" height="8" rx="3" fill="#999999"/><rect x="210" y="194" width="26" height="3" rx="1.5" fill="#999999"/><rect x="210" y="200" width="26" height="3" rx="1.5" fill="#999999"/><rect x="210" y="206" width="26" height="3" rx="1.5" fill="#999999"/></g>'
			. '<g transform="rotate(-24 200 204)"><rect x="306" y="228" width="84" height="14" rx="7" fill="#555555"/><path d="M220 232 L 310 230 L 310 240 L 226 238 Z" fill="#999999"/></g>'
			. '</svg>';
	}
}
