<?php
/**
 * City pages in the homepage's design.
 *
 * It rearranges what the city page already says, when the page is shown. Every figure, sentence,
 * heading and link comes from the saved page (template v2, docs/revnm-styles/city-template-v2.js),
 * after the plugins that change it on the way out: the price chart (DoS REVNM Styles, 20), the news
 * box (DoS Market News, 20), the heading and picture (DoS Market Images, 21), the market speed
 * label (25) and the address box (30). No page is edited, so switching this off brings the old look back.
 *
 * About 3,000 pages go through here, and not every one can be looked at. So the new page is checked
 * against the old one each time (kept()), and a page that would lose a number or a link is shown
 * the old way instead.
 *
 * It can run on a list of trial cities first (Tools → REVNM Members).
 *
 * @package DOS_REVNM_Members
 */

namespace REVNM_Members;

defined( 'ABSPATH' ) || exit;

final class City_Page {

	const PREVIEW = 'revnm_city_page';
	const PANEL   = '<div class="revnm-city revnm-city--v2">';
	const H2      = '<h2 class="revnm-h2">';
	const TRIAL   = array( 'seattle-wa', 'kent-wa', 'kennewick-wa', 'houston-tx', 'jackson-wy' );

	/** True while this class asks for the page's picture itself. */
	private static $reading = false;

	public static function hooks() {
		add_filter( 'the_content', array( __CLASS__, 'content' ), 99 );
		add_filter( 'body_class', array( __CLASS__, 'body_class' ) );
		add_filter( 'post_thumbnail_id', array( __CLASS__, 'no_banner' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ), 21 );
	}

	/** '' (off), 'trial' or 'all'. */
	public static function mode() {
		$o = get_option( Admin::OPTION, array() );
		$m = is_array( $o ) && isset( $o['city_pages'] ) ? $o['city_pages'] : '';
		return in_array( $m, array( 'trial', 'all' ), true ) ? $m : '';
	}

	/** The slugs that get the new page in trial mode. */
	public static function trial() {
		$o = get_option( Admin::OPTION, array() );
		return is_array( $o ) && isset( $o['city_trial'] ) && is_array( $o['city_trial'] ) ? $o['city_trial'] : self::TRIAL;
	}

	/** Slugs or addresses, separated by spaces, commas or lines, as they are saved. */
	public static function slugs( $text ) {
		$out = array();
		foreach ( preg_split( '/[\s,]+/', strtolower( (string) $text ), -1, PREG_SPLIT_NO_EMPTY ) as $word ) {
			$slug = basename( rtrim( $word, '/' ) );
			if ( preg_match( '/^[a-z0-9-]+-[a-z]{2}$/', $slug ) ) {
				$out[ $slug ] = $slug;
			}
		}
		return array_values( $out );
	}

	/** Whether the page being shown gets the new look: by its setting, or for an editor who asks to see it. */
	private static function on() {
		$page = is_page() ? get_queried_object() : null;
		if ( ! $page || empty( $page->post_name ) || false === strpos( $page->post_content, 'revnm-city--v2' ) ) {
			return false;
		}
		$mode = self::mode();
		return 'all' === $mode || ( 'trial' === $mode && in_array( $page->post_name, self::trial(), true ) )
			|| ( isset( $_GET[ self::PREVIEW ] ) && current_user_can( 'edit_pages' ) ); // phpcs:ignore WordPress.Security.NonceVerification -- only shows a page.
	}

	public static function preview_url( $slug ) {
		return add_query_arg( self::PREVIEW, '1', home_url( '/' . $slug . '/' ) );
	}

	public static function body_class( $classes ) {
		if ( self::on() ) {
			$classes[] = 'revnm-front';
		}
		return $classes;
	}

	public static function enqueue() {
		if ( ! self::on() ) {
			return;
		}
		// Without DoS Accounts there is no address box, and nothing registers its styles.
		wp_enqueue_style( 'revnm-home', plugins_url( 'assets/home.css', PLUGIN_FILE ), wp_style_is( 'revnm-door', 'registered' ) ? array( 'revnm-door' ) : array(), VERSION );
		wp_enqueue_style( 'revnm-place', plugins_url( 'assets/place.css', PLUGIN_FILE ), array( 'revnm-home' ), VERSION );
	}

	/** The theme prints the page's picture as a banner above the content. The new layout has it beside the heading instead. */
	public static function no_banner( $id ) {
		return ! self::$reading && in_the_loop() && is_main_query() && get_the_ID() === get_queried_object_id() && self::on() ? 0 : $id;
	}

	public static function content( $content ) {
		if ( ! in_the_loop() || ! is_main_query() || get_the_ID() !== get_queried_object_id() || ! self::on() ) {
			return $content;
		}
		self::$reading = true;
		$art           = get_the_post_thumbnail_url( null, 'full' );
		self::$reading = false;
		$new = self::rebuild( $content, $art ? $art : plugins_url( 'assets/home-hero.webp', PLUGIN_FILE ) );
		return null === $new ? $content : $new;
	}

	/* ---------- Reading the old page (no WordPress needed from here on) ---------- */

	/**
	 * The page in the new design, or null when this can't read it or would lose something.
	 *
	 * @param string $art The picture to use when the content brings none.
	 */
	public static function rebuild( $content, $art = '' ) {
		$p = self::read( $content );
		if ( ! $p ) {
			return null;
		}
		$html = $p['before'] . '<div class="rm-home rm-place rm-city">' . self::hero( $p, $art ) . self::glance( $p ) . self::panels( $p ) . self::others( $p ) . self::nearby( $p ) . self::census( $p ) . self::answers( $p ) . '</div>' . $p['after'];
		return self::kept( $content, $html ) ? $html : null;
	}

	/** The old page's parts, or null when it isn't laid out as expected. */
	public static function read( $content ) {
		$at = strpos( $content, self::PANEL );
		if ( false === $at || ! preg_match( '#<p class="revnm-note revnm-method">(.*?)</p>\s*</div>#s', $content, $method, PREG_OFFSET_CAPTURE, $at ) ) {
			return null;
		}
		$p     = array( 'method' => $method[1][0], 'art' => '', 'news' => '', 'notes' => array(), 'door' => '', 'stats' => array(), 'sections' => array() );
		$panel = substr( $content, $at + strlen( self::PANEL ), $method[0][1] - $at - strlen( self::PANEL ) );
		$take  = static function ( $re, &$from ) {
			if ( ! preg_match( $re, $from, $m, PREG_OFFSET_CAPTURE ) ) {
				return null;
			}
			$from = substr_replace( $from, '', $m[0][1], strlen( $m[0][0] ) );
			return $m[1][0];
		};

		$p['before'] = substr( $content, 0, $at );
		$figure      = $take( '#<figure class="revnm-hero">(.*?)</figure>#s', $p['before'] );
		if ( null !== $figure && preg_match( '#\ssrc="([^"]+)"#', $figure, $src ) ) {
			$p['art'] = html_entity_decode( $src[1], ENT_QUOTES, 'UTF-8' );
		}
		$p['after'] = substr( $content, $method[0][1] + strlen( $method[0][0] ) );
		$p['news']  = (string) $take( '#<section class="revnm-news"[^>]*>(.*?)</section>#s', $p['after'] );

		// The city's rank and its region's roundup sit under Nearby cities, or under whatever comes last without it.
		while ( null !== ( $note = $take( '#<p class="revnm-note">((?:(?!</p>).)*(?:cities on this site\.|More on the region:)(?:(?!</p>).)*)</p>#s', $panel ) ) ) {
			$p['notes'][] = $note;
		}

		$parts = explode( self::H2, $panel );
		$head  = array_shift( $parts );
		$door  = strpos( $head, '<div class="rm-door revnm-track"' );
		if ( false !== $door ) {
			$p['door'] = substr( $head, $door );
			$head      = substr( $head, 0, $door );
		}
		$p['crumbs'] = $take( '#<nav class="revnm-crumbs"[^>]*>(.*?)</nav>#s', $head );
		$p['h1']     = $take( '#<h1[^>]*>(.*?)</h1>#s', $head );
		$p['when']   = $take( '#<div class="revnm-kicker">(.*?)</div>#s', $head );
		$p['notice'] = (string) $take( '#<div class="revnm-notice">(.*?)</div>#s', $head );
		$p['answer'] = $take( '#<p class="revnm-lede revnm-answer">(.*?)</p>#s', $head );
		$p['stats']  = self::stats( $head );
		if ( null === $p['crumbs'] || null === $p['h1'] || null === $p['when'] || null === $p['answer'] || ! $p['stats'] ) {
			return null;
		}
		$last       = preg_match( '#<span>([^<]+)</span>\s*$#', $p['crumbs'], $m ) ? $m[1] : '';
		$p['city']  = $last;
		$p['state'] = preg_match_all( '#<a [^>]*>([^<]+)</a>#', $p['crumbs'], $m ) ? end( $m[1] ) : '';
		if ( '' === $last ) {
			return null;
		}
		foreach ( $parts as $part ) {
			$cut = strpos( $part, '</h2>' );
			if ( false === $cut ) {
				return null;
			}
			$title = substr( $part, 0, $cut );
			$key   = self::kind( $title );
			$body  = trim( substr( $part, $cut + 5 ) );
			if ( isset( $p['sections'][ $key ] ) ) {
				$key .= count( $p['sections'] );
			}
			$p['sections'][ $key ] = array( $title, $body );
		}
		return $p;
	}

	/** Which section a heading opens. An unknown one keeps its own look, between the figures and Nearby cities. */
	private static function kind( $title ) {
		foreach ( array(
			'stands'  => '/^What stands out in /',
			'chart'   => '/^Median (sale|asking) price by month$/',
			'speed'   => '/^How fast .+ homes are /',
			'types'   => '/^By home type/',
			'zips'    => '/ prices by ZIP code$/',
			'bands'   => '/^Where (sales|listings) fall by price$/',
			'beds'    => '/^Prices by number of bedrooms$/',
			'age'     => '/^Newer homes and older homes$/',
			'nearby'  => '/^Nearby cities$/',
			'census'  => '/^Housing in .+ at a glance$/',
			'faq'     => '/^Questions about /',
		) as $key => $re ) {
			if ( preg_match( $re, $title ) ) {
				return $key;
			}
		}
		return 'other';
	}

	/** Label => value. */
	private static function stats( $html ) {
		preg_match_all( '#<span class="revnm-stat__label">(.*?)</span>\s*<span class="revnm-stat__value">(.*?)</span>#s', $html, $m );
		return $m[1] ? array_combine( $m[1], $m[2] ) : array();
	}

	/** The first table: array( heads, rows ), cells as HTML. Null when a row doesn't match the heads. */
	private static function cells( $html ) {
		if ( ! preg_match( '#<table[^>]*>(.*?)</table>#s', $html, $t ) || ! preg_match_all( '#<th[^>]*>(.*?)</th>#s', $t[1], $heads ) ) {
			return null;
		}
		$rows = array();
		foreach ( array_slice( explode( '<tr', $t[1] ), 1 ) as $tr ) {
			if ( preg_match_all( '#<td[^>]*>(.*?)</td>#s', $tr, $td ) ) {
				if ( count( $td[1] ) !== count( $heads[1] ) ) {
					return null;
				}
				$rows[] = array( 'self' => false !== strpos( $tr, 'revnm-row--self' ) ) + array_combine( $heads[1], array_map( 'trim', $td[1] ) );
			}
		}
		return $rows ? array( $heads[1], $rows ) : null;
	}

	/** Whether every number and every link of the old page is still in the new one. */
	public static function kept( $old, $new ) {
		$facts = static function ( $html ) {
			preg_match_all( '#\shref="([^"]*)"#', $html, $links );
			$text = html_entity_decode( preg_replace( '#<[^>]*>#', ' ', preg_replace( '#<(script|style)\b.*?</\1>#s', ' ', $html ) ), ENT_QUOTES, 'UTF-8' );
			preg_match_all( '/\$?\d[\d,.]*\d[KM%]?|\$?\d[KM%]?/', $text, $n );
			return array_unique( array_merge( $links[1], $n[0] ) );
		};
		return ! array_diff( $facts( $old ), $facts( $new ) );
	}

	/* ---------- The new page. Text from the old page is already escaped and is printed as it was ---------- */

	private static function band( $html, $kind = '' ) {
		return '<section class="rm-home__band' . ( $kind ? ' rm-home__band--' . $kind : '' ) . '"><div class="rm-home__wrap">' . $html . '</div></section>';
	}

	private static function hero( array $p, $art ) {
		return '<section class="rm-home__hero"><div class="rm-home__art" style="background-image:url(' . esc_url( $p['art'] ? $p['art'] : $art ) . ')"></div><div class="rm-home__wrap">'
			. '<nav class="rm-place__crumbs" aria-label="Breadcrumb">' . $p['crumbs'] . '</nav><h1>' . $p['h1'] . '</h1><p class="rm-place__when">' . $p['when'] . '</p>'
			. ( $p['notice'] ? '<div class="revnm-notice">' . $p['notice'] . '</div>' : '' )
			. '<p class="rm-home__lead">' . $p['answer'] . '</p>' . $p['door'] . '</div></section>';
	}

	private static function card( $label, $big, $small = '', $extra = '' ) {
		return '<div class="rm-home__card"><p class="rm-home__kicker">' . $label . '</p><div class="rm-home__city"><p class="rm-home__big">' . $big . '</p>' . $extra . '</div>' . ( '' !== $small ? '<p class="rm-home__small">' . $small . '</p>' : '' ) . '</div>';
	}

	private static function cards( array $cards ) {
		return '<div class="rm-place__cards rm-place__cards--' . min( 5, count( $cards ) ) . '">' . implode( '', $cards ) . '</div>';
	}

	private static function glance( array $p ) {
		$s     = $p['stats'];
		$sold  = isset( $s['Median sale price'] );
		$speed = isset( $p['sections']['speed'] ) ? $p['sections']['speed'][1] : '';
		$word  = preg_match( '#<span class="revnm-speed__word">(.*?)</span>#s', $speed, $m ) ? $m[1] : '';
		$n     = preg_match_all( '#<div class="revnm-bars__value">([\d,]+)</div>#', $speed, $m ) === 3 ? $m[1] : array();
		$bars  = '';
		$most  = $n ? max( array_map( array( __CLASS__, 'int' ), $n ) ) : 0;
		foreach ( $most ? $n : array() as $v ) {
			$bars .= '<i style="height:' . max( 4, (int) round( 40 * self::int( $v ) / $most ) ) . 'px"></i>';
		}
		$bars = $bars ? '<div class="rm-home__bars" aria-hidden="true">' . $bars . '</div>' : '';

		$small = array(
			'Median sale price'    => 'Half sold for more, half for less',
			'Median asking price'  => 'Half are listed for more, half for less',
			'Price per sq ft'      => $sold ? 'Median, all homes sold' : 'Median, all homes listed',
			'Sold, last 30 days'   => $n ? 'Against ' . $n[1] . ' in the 30 days before' : 'Closed sales',
			'Listed now'           => 'Homes for sale',
			'Median days to close' => 'From listing to closing',
			'Median days listed'   => 'Time on the market so far',
		);
		$cards = array();
		foreach ( array_merge( array_intersect_key( $s, $small ), array_diff_key( $s, $small ) ) as $label => $value ) {
			if ( 'n/a' === $value ) {
				continue;
			}
			$count = in_array( $label, array( 'Sold, last 30 days', 'Listed now' ), true );
			// The page says "at least 3,000" when the source stopped counting there.
			$cut     = $count && false !== strpos( $p['answer'], 'at least ' . $value . ' ' ) ? '+' : '';
			$cards[] = array( array_search( $label, array_keys( $small ), true ), self::card( $label, $value . $cut, isset( $small[ $label ] ) ? $small[ $label ] : '', $count ? $bars : '' ) );
		}
		sort( $cards );
		$cards = array_column( $cards, 1 );
		if ( $word ) {
			$cards[] = self::card( 'Market speed', $word, $p['state'] ? 'Compared with the rest of ' . $p['state'] : '' );
		}
		$html = '<h2>' . $p['city'] . ' at a glance</h2><p class="rm-home__sub">' . ( $sold ? 'The last 30 days.' : 'Homes on the market when this page was updated.' ) . '</p>' . self::cards( $cards );
		if ( isset( $p['sections']['stands'] ) ) {
			list( $title, $body ) = $p['sections']['stands'];
			$html .= '<h2 class="rm-place__h2">' . $title . '</h2>' . preg_replace( array( '#<ul class="revnm-findings">#', '#<li class="revnm-finding [^"]*">#' ), array( '<ul class="rm-place__facts">', '<li>' ), $body );
		}
		return self::band( $html, 'blue' );
	}

	public static function int( $v ) {
		return (int) preg_replace( '/\D/', '', $v );
	}

	/** The figures, two to a row. When they are an odd number, one of them takes a whole row. */
	private static function panels( array $p ) {
		$have = array_values( array_intersect( array( 'chart', 'speed', 'types', 'zips', 'bands', 'beds', 'age' ), array_keys( $p['sections'] ) ) );
		if ( ! $have ) {
			return '';
		}
		$wide = '';
		if ( count( $have ) % 2 ) {
			$types = array_search( 'types', $have, true );
			$wide  = false !== $types && 0 === $types % 2 ? 'types' : end( $have );
		}
		$html = '';
		foreach ( $have as $key ) {
			list( $title, $body ) = $p['sections'][ $key ];
			if ( 'types' === $key ) {
				$body = self::types( $body );
			} elseif ( 'zips' === $key || 'beds' === $key ) {
				$body = self::table( $body );
			}
			$html .= '<div class="rm-place__panel rm-place__panel--' . $key . ( $wide === $key ? ' rm-place__panel--wide' : '' ) . '"><h2>' . $title . '</h2>' . $body . '</div>';
		}
		return self::band( '<div class="rm-place__half">' . $html . '</div>' );
	}

	/** One card for each home type. Left as it was when there is anything this can't read. */
	private static function types( $body ) {
		$html = '';
		foreach ( array_slice( preg_split( '#<div class="revnm-seg(?: revnm-seg--[a-z]+)?">#', $body ), 1 ) as $seg ) {
			if ( ! preg_match( '#<div class="revnm-seg__head">(?:\s*<svg.*?</svg>)?\s*(.*?)</div>#s', $seg, $name ) ) {
				return $body;
			}
			$html .= '<div class="rm-home__card"><h3>' . $name[1] . '</h3>';
			$t     = self::cells( $seg );
			if ( ! $t ) {
				if ( ! preg_match( '#<div class="revnm-seg__empty">(.*?)</div>#s', $seg, $empty ) ) {
					return $body;
				}
				$html .= '<p class="rm-home__small">' . $empty[1] . '</p></div>';
				continue;
			}
			$row = $t[1][0];
			$say = array();
			foreach ( array(
				'Sold'          => '%s sold',
				'Listed'        => '%s listed',
				'Per sq ft'     => '%s per sq ft',
				'Median size'   => 'median size %s',
				'Days to close' => '%s days to close',
				'Days listed'   => '%s days listed',
			) as $head => $words ) {
				if ( isset( $row[ $head ] ) && 'n/a' !== $row[ $head ] ) {
					$say[] = '<span>' . sprintf( '1' === $row[ $head ] ? str_replace( ' days', ' day', $words ) : $words, $row[ $head ] ) . '</span>';
				}
			}
			if ( ! isset( $row['Median'] ) ) {
				return $body;
			}
			$html .= '<p class="rm-home__small">Median ' . ( isset( $row['Listed'] ) ? 'asking' : 'sale' ) . ' price</p><p class="rm-home__big">' . $row['Median'] . '</p><p class="rm-home__small rm-place__dots">' . implode( ' ', $say ) . '</p></div>';
		}
		return $html ? '<div class="rm-place__types">' . $html . '</div>' : $body;
	}

	/** A table with the price first and the number of homes last. */
	private static function table( $body ) {
		$t = self::cells( $body );
		if ( ! $t ) {
			return $body;
		}
		$heads = $t[0];
		$first = array_shift( $heads );
		$order = array_values( array_intersect( array( 'Median', 'Per sq ft', 'Median size' ), $heads ) );
		$order = array_merge( array( $first ), $order, array_values( array_diff( $heads, $order ) ) );
		$html  = '';
		foreach ( $order as $h ) {
			$html .= '<th scope="col">' . $h . '</th>';
		}
		$html = '<thead><tr>' . $html . '</tr></thead><tbody>';
		foreach ( $t[1] as $row ) {
			$html .= '<tr>';
			foreach ( $order as $h ) {
				$html .= 'Median' === $h ? '<td><b>' . $row[ $h ] . '</b></td>' : '<td>' . $row[ $h ] . '</td>';
			}
			$html .= '</tr>';
		}
		$new = '<table class="rm-place__table">' . $html . '</tbody></table>';
		return preg_replace_callback(
			'#(?:<div class="revnm-table-wrap">\s*)?<table[^>]*>.*?</table>(?:\s*</div>)?#s',
			static function () use ( $new ) {
				return $new;
			},
			$body,
			1
		);
	}

	/** Local market notes, and any section added to the template after this was written. */
	private static function others( array $p ) {
		$html = '';
		foreach ( $p['sections'] as $key => $s ) {
			if ( ! in_array( $key, array( 'stands', 'chart', 'speed', 'types', 'zips', 'bands', 'beds', 'age', 'nearby', 'census', 'faq' ), true ) ) {
				$html .= self::band( '<h2>' . $s[0] . '</h2><div class="rm-place__own">' . $s[1] . '</div>', 'flush' );
			}
		}
		return $html;
	}

	private static function nearby( array $p ) {
		$notes = $p['notes'] ? '<p class="rm-home__more">' . implode( '<br>', $p['notes'] ) . '</p>' : '';
		if ( ! isset( $p['sections']['nearby'] ) ) {
			return $notes ? self::band( $notes, 'flush' ) : '';
		}
		list( $title, $body ) = $p['sections']['nearby'];
		$t     = self::cells( $body );
		$cards = '';
		$all   = $t && array( 'City', 'Distance', 'Median', 'Per sq ft' ) === $t[0];
		foreach ( $all ? $t[1] : array() as $r ) {
			if ( $r['self'] ) {
				continue; // The city itself: its numbers are at the top of the page.
			}
			if ( ! preg_match( '#^<a href="([^"]+)">(.*?)</a>$#s', $r['City'], $a ) ) {
				$all = false;
				break;
			}
			$cards .= '<a class="rm-home__card" href="' . $a[1] . '"><h3>' . $a[2] . '</h3><p class="rm-home__big">' . str_replace( ' (asking)', ' <small>(asking)</small>', $r['Median'] ) . '</p><p class="rm-home__small">' . ( 'n/a' === $r['Per sq ft'] ? '' : $r['Per sq ft'] . ' per sq ft<br>' ) . $r['Distance'] . ' away</p></a>';
		}
		$sub = 'Median ' . ( isset( $p['stats']['Median sale price'] ) ? 'sale ' : '' ) . 'prices, as of each city’s own update.';
		return self::band( '<h2>' . $title . '</h2>' . ( $all && $cards ? '<p class="rm-home__sub">' . $sub . '</p><div class="rm-place__cards rm-place__cards--5">' . $cards . '</div>' : $body ) . $notes, 'sand' );
	}

	private static function census( array $p ) {
		if ( ! isset( $p['sections']['census'] ) ) {
			return '';
		}
		list( $title, $body ) = $p['sections']['census'];
		$source = preg_match( '#<p class="revnm-note">(.*?)</p>#s', $body, $m ) ? '<p class="rm-home__sub">' . $m[1] . '</p>' : '';
		$cards  = array();
		foreach ( self::stats( $body ) as $label => $value ) {
			$cards[] = self::card( $label, $value );
		}
		return self::band( '<h2>' . $title . '</h2>' . ( $cards ? $source . self::cards( $cards ) : $body ), isset( $p['sections']['nearby'] ) ? '' : 'flush' );
	}

	private static function answers( array $p ) {
		$faq = isset( $p['sections']['faq'] ) ? '<div><h2>' . $p['sections']['faq'][0] . '</h2>' . preg_replace( array( '#^<div class="revnm-faq">(.*)</div>$#s', '#<details class="revnm-faq__item">#' ), array( '$1', '<details>' ), $p['sections']['faq'][1] ) . '</div>' : '';
		$how = '<p>' . $p['method'] . '</p>';
		if ( ! $p['news'] ) {
			return self::band( '<div class="rm-home__two">' . $faq . '<div class="rm-home__more rm-place__how"><h2>How these numbers work</h2>' . $how . '</div></div>', 'flush' );
		}
		return self::band( '<div class="rm-home__two">' . $faq . '<div class="rm-place__news">' . self::news( $p['news'] ) . '</div></div><div class="rm-home__more rm-home__fine">' . $how . '</div>', 'flush' );
	}

	/** The news box without its own colors, each summary folded under its headline. */
	private static function news( $html ) {
		$html = preg_replace( '#(<[a-z0-9]+[^>]*?) style="[^"]*"#', '$1', $html );
		return preg_replace_callback(
			'#(<article>\s*<h3>.*?</h3>\s*<p>.*?</p>)(.*?)</article>#s',
			static function ( $m ) {
				return $m[1] . ( '' === trim( $m[2] ) ? '' : '<details><summary>Summary</summary><div>' . $m[2] . '</div></details>' ) . '</article>';
			},
			$html
		);
	}
}
