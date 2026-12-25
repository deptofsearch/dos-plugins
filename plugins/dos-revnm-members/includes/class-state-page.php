<?php
/**
 * State pages in the homepage's design: what homes sell for in each of the state's cities.
 *
 * Until now a state page was a list of links, and only Washington, Oregon and California showed any
 * prices, from a monthly roundup. Here every state gets the same report, worked out from the numbers
 * its city pages already show.
 *
 * Like the homepage, it takes the place of the page's content when the page is shown, and the page
 * itself is not edited: switching it off under Tools → REVNM Members brings the old page back. The
 * cities, and which of them count as smaller towns, are read out of that page, so DoS Market Images
 * still decides what Google sees first.
 *
 * @package DOS_REVNM_Members
 */

namespace REVNM_Members;

defined( 'ABSPATH' ) || exit;

final class State_Page {

	const PREVIEW = 'revnm_state';
	const CACHE   = 'revnm_state_page_';
	const CARDS   = 4;
	const ROWS    = 12; // Shown before "Show all".
	const ENOUGH  = 5;  // Cities with numbers before the state as a whole is described.
	const SOLID   = 20; // Sales behind a median before it is called the state's highest or lowest.
	const STALE   = 60; // A city this many days behind the newest one is left out of the state's figures.

	/** True while this class asks for the poster itself. */
	private static $reading = false;

	public static function hooks() {
		// After DoS Market Images has split the list (21) and added a roundup (22).
		add_filter( 'the_content', array( __CLASS__, 'content' ), 99 );
		add_filter( 'body_class', array( __CLASS__, 'body_class' ) );
		add_filter( 'post_thumbnail_id', array( __CLASS__, 'no_banner' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ), 20 );
	}

	/** The two letters of the state page being shown, or ''. On for everybody, or only for an editor who asks to see it. */
	private static function on() {
		$page = is_page() ? get_queried_object() : null;
		if ( ! $page || empty( $page->post_name ) || $page->post_parent || ! Track_Box::ready() ) {
			return '';
		}
		if ( ! Admin::setting( 'state_pages' ) && ! ( isset( $_GET[ self::PREVIEW ] ) && current_user_can( 'edit_pages' ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- only shows a page.
			return '';
		}
		return self::state_of( $page->post_name );
	}

	/** 'new-york' => 'NY', or ''. */
	public static function state_of( $slug ) {
		foreach ( City_Data::STATES as $code => $name ) {
			if ( str_replace( ' ', '-', strtolower( $name ) ) === $slug ) {
				return $code;
			}
		}
		return '';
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
		Home_Page::assets();
		wp_enqueue_style( 'revnm-place', plugins_url( 'assets/place.css', PLUGIN_FILE ), array( 'revnm-home' ), VERSION );
		wp_enqueue_script( 'revnm-place', plugins_url( 'assets/place.js', PLUGIN_FILE ), array(), VERSION, true );
	}

	/** The theme prints the page's picture as a banner above the content. The new layout has it beside the heading instead. */
	public static function no_banner( $id ) {
		return ! self::$reading && in_the_loop() && is_main_query() && get_the_ID() === get_queried_object_id() && self::on() ? 0 : $id;
	}

	/* ---------- What the page and its cities hold (no WordPress needed) ---------- */

	/** The page's own links, in two lists: array( main => array( slug => array( name, url ) ), small => … ). */
	public static function listed( $content, $state ) {
		$out  = array( 'main' => array(), 'small' => array() );
		$from = strpos( $content, 'class="rev-st"' );
		if ( false === $from ) {
			return $out;
		}
		$end   = strpos( $content, 'id="market-report"', $from );
		$list  = false === $end ? substr( $content, $from ) : substr( $content, $from, $end - $from );
		$small = strpos( $list, 'class="rev-more"' );
		preg_match_all( '#<a href="([^"]*/([a-z0-9-]+-' . strtolower( $state ) . ')/?)"[^>]*>([^<]+)</a>#', $list, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
		foreach ( $m as $a ) {
			$out[ false !== $small && $a[0][1] > $small ? 'small' : 'main' ][ $a[2][0] ] = array(
				'name' => trim( html_entity_decode( $a[3][0], ENT_QUOTES, 'UTF-8' ) ),
				'url'  => html_entity_decode( $a[1][0], ENT_QUOTES, 'UTF-8' ),
			);
		}
		return $out;
	}

	/**
	 * One city's line, from its snapshot. Null without a price.
	 *
	 * @param callable $pace Gives City_Data::state_pace() for a date.
	 */
	public static function row( $s, $pace ) {
		if ( ! $s || $s['summary']['All']['median'] <= 0 ) {
			return null;
		}
		$all    = $s['summary']['All'];
		$asking = 'active' === $s['mode'];
		$cut    = ! empty( $s['partial'] ) || ! empty( $s['capped'] );
		$n      = $asking || $cut ? array() : Home_Page::windows( $s );
		$heat   = $n ? Market::heat( $n[1], $n[2], $pace( $s['date'] ) )['heat'] : null;
		return array(
			'date'   => $s['date'],
			'asking' => $asking,
			'median' => $all['median'],
			'ppsf'   => $all['ppsf'],
			'count'  => $all['count'],
			'cut'    => $cut, // The feed stopped early: the count is "at least".
			'n'      => $n,
			'level'  => $heat ? $heat['level'] : null,
		);
	}

	/** Busiest first. A count that was cut off belongs to one of the biggest cities, so those lead. */
	public static function by_count( array $rows ) {
		uasort(
			$rows,
			static function ( $a, $b ) {
				return array( $b['cut'], $b['count'], $a['name'] ) <=> array( $a['cut'], $a['count'], $b['name'] );
			}
		);
		return $rows;
	}

	/** Whether the state's prices are asking prices: most of its cities' are. */
	public static function asking( array $rows ) {
		return count( array_filter( array_column( $rows, 'asking' ) ) ) * 2 > count( $rows );
	}

	/**
	 * The state as a whole, or null when too few cities have numbers.
	 *
	 * @param array $rows By count, each with its name.
	 * @return array|null cities, typical, count, atleast, change (percent, or null), high and low (rows or null), up and down (names), from and to (dates).
	 */
	public static function summary( array $rows ) {
		$asking = self::asking( $rows );
		$newest = $rows ? strtotime( max( array_column( $rows, 'date' ) ) . ' UTC' ) : 0;
		$rows   = array_filter(
			$rows,
			static function ( $r ) use ( $asking, $newest ) {
				return $r['asking'] === $asking && $newest - strtotime( $r['date'] . ' UTC' ) <= self::STALE * DAY_IN_SECONDS;
			}
		);
		if ( count( $rows ) < self::ENOUGH ) {
			return null;
		}
		$solid = array_filter(
			$rows,
			static function ( $r ) {
				return $r['count'] >= self::SOLID;
			}
		);
		$price = array_column( $solid, 'median' );
		$solid = array_values( $solid );
		$names = static function ( $sign ) use ( $rows ) {
			return array_column(
				array_filter(
					$rows,
					static function ( $r ) use ( $sign ) {
						return null !== $r['level'] && $r['level'] * $sign > 0;
					}
				),
				'name'
			);
		};
		// The change is between the same cities' two months, so only cities with both count, and only if they are most of the sales.
		$both  = array_column( array_filter( $rows, static function ( $r ) {
			return (bool) $r['n'];
		} ), 'n' );
		$was   = array_sum( array_column( $both, 1 ) );
		$now   = array_sum( array_column( $both, 2 ) );
		$count = array_sum( array_column( $rows, 'count' ) );
		return array(
			'asking'  => $asking,
			'cities'  => count( $rows ),
			'typical' => (int) round( Market::median( array_column( $rows, 'median' ) ) ),
			'count'   => $count,
			'atleast' => in_array( true, array_column( $rows, 'cut' ), true ),
			'change'  => $was >= City_Data::PEER_SALES && $now >= $count * .8 ? (int) round( ( $now / $was - 1 ) * 100 ) : null,
			'windows' => array( array_sum( array_column( $both, 0 ) ), $was, $now ),
			'high'    => $price ? $solid[ array_search( max( $price ), $price, true ) ] : null,
			'low'     => count( $price ) > 1 ? $solid[ array_search( min( $price ), $price, true ) ] : null,
			'up'      => $names( 1 ),
			'down'    => $names( -1 ),
			'from'    => min( array_column( $rows, 'date' ) ),
			'to'      => max( array_column( $rows, 'date' ) ),
		);
	}

	/** "A, B and C" */
	public static function names( array $names, $most = 3 ) {
		$names = array_slice( array_values( $names ), 0, $most );
		$last  = array_pop( $names );
		return $names ? implode( ', ', $names ) . ' and ' . $last : (string) $last;
	}

	/** Questions people ask about a state, answered from its numbers. */
	public static function questions( $state, array $sum, array $rows ) {
		$price = $sum['asking'] ? 'median asking price' : 'median sale price';
		$out   = array();
		$line  = sprintf( 'It depends most on the city. Half of the %d %s cities with recent numbers have a %s above %s.', $sum['cities'], $state, $price, Market::money( $sum['typical'] ) );
		if ( $sum['low'] ) {
			$line .= sprintf( ' Where at least %d homes %s, they run from %s in %s to %s in %s.', self::SOLID, $sum['asking'] ? 'are for sale' : 'sold in 30 days', Market::money( $sum['low']['median'] ), $sum['low']['name'], Market::money( $sum['high']['median'] ), $sum['high']['name'] );
		}
		$out[ sprintf( 'What’s my home worth in %s?', $state ) ] = $line . ' Open your city for prices by ZIP code, size and bedrooms, or enter your address above for a range of its own.';

		$solid = array_filter(
			$rows,
			static function ( $r ) use ( $sum ) {
				return $r['asking'] === $sum['asking'] && $r['count'] >= self::SOLID && $r['date'] >= $sum['from'];
			}
		);
		array_multisort( array_column( $solid, 'median' ), SORT_DESC, $solid );
		if ( count( $solid ) >= 3 ) {
			$top = array_map(
				static function ( $r ) {
					return $r['name'] . ' (' . Market::money( $r['median'] ) . ')';
				},
				array_slice( $solid, 0, 3 )
			);
			$out[ sprintf( 'Where are home values highest in %s?', $state ) ] = sprintf( '%s have the highest %ss, among cities with at least %d homes %s.', self::names( $top ), $price, self::SOLID, $sum['asking'] ? 'for sale' : 'sold in 30 days' );
		}
		if ( $sum['up'] ) {
			$out[ sprintf( 'Which %s cities are heating up?', $state ) ] = sprintf( '%s. Their sales held up better than in the rest of the state over the last 30 days.', self::names( $sum['up'], 5 ) );
		}
		$out['How recent are these numbers?'] = sprintf( 'Each city is updated on its own schedule. The ones used here run from %s to %s, and each city’s page shows its own date.', Market::date( $sum['from'], 'F j, Y' ), Market::date( $sum['to'], 'F j, Y' ) );
		return $out;
	}

	/* ---------- Reading ---------- */

	/** Every city page's line in one state, by slug. Kept an hour, and dropped when a city's numbers arrive. */
	private static function rows( $state ) {
		global $wpdb;
		$rows = get_transient( self::CACHE . $state );
		if ( is_array( $rows ) ) {
			return $rows;
		}
		$found = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT p.ID id, p.post_name slug, m.meta_value v FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id=p.ID AND m.meta_key=%s WHERE p.post_type='page' AND p.post_parent=0 AND p.post_status='publish' AND p.post_name LIKE %s",
				City_Data::SNAPSHOT,
				'%' . $wpdb->esc_like( '-' . strtolower( $state ) )
			)
		);
		$rows  = array();
		foreach ( (array) $found as $f ) {
			$s   = json_decode( $f->v, true );
			$id  = (int) $f->id;
			$row = self::row(
				is_array( $s ) ? City_Data::settle( $s ) : null,
				static function ( $date ) use ( $id, $state ) {
					return City_Data::state_pace( $id, $state, $date );
				}
			);
			if ( $row ) {
				$rows[ $f->slug ] = $row;
			}
		}
		set_transient( self::CACHE . $state, $rows, HOUR_IN_SECONDS );
		return $rows;
	}

	/* ---------- The page ---------- */

	public static function content( $content ) {
		if ( ! in_the_loop() || ! is_main_query() || get_the_ID() !== get_queried_object_id() ) {
			return $content;
		}
		$state = self::on();
		$list  = $state ? self::listed( $content, $state ) : array( 'main' => array() );
		if ( ! $list['main'] ) {
			return $content; // Not a state page, or a list this can't read.
		}
		$name = City_Data::STATES[ $state ];
		$rows = array();
		foreach ( array_intersect_key( self::rows( $state ), $list['main'] ) as $slug => $row ) {
			$rows[ $slug ] = $row + $list['main'][ $slug ];
		}
		$rows = self::by_count( $rows );
		$sum  = self::summary( $rows );
		return '<div class="rm-home rm-place">'
			. self::hero( $state, $name, $rows, $sum )
			. ( $sum ? self::glance( $name, $sum ) . self::busiest( $name, $rows, $sum ) : '' )
			. self::table( $name, $rows, $list )
			. Home_Page::guides()
			. ( $sum ? self::answers( $name, $sum, $rows ) : '' )
			. '</div>' . self::schema( $name );
	}

	private static function hero( $state, $name, array $rows, $sum ) {
		self::$reading = true;
		$art           = get_the_post_thumbnail_url( null, 'full' );
		self::$reading = false;
		$dates         = array_column( $rows, 'date' );
		$when          = $dates ? 'Newest numbers ' . Market::date( max( $dates ), 'F j, Y' ) . ' · ' . ( self::asking( $rows ) ? 'Asking prices' : 'Sales data' ) : '';
		$lead          = $sum
			? sprintf( 'Half of the %s cities we track have a median %s price above %s. Find yours to see what homes there %s.', $name, $sum['asking'] ? 'asking' : 'sale', Market::money( $sum['typical'] ), $sum['asking'] ? 'are listed for' : 'sell for' )
			: 'Find your city to see prices by ZIP code, home type and size.';
		return '<section class="rm-home__hero" ' . Home_Page::settings( 'state', $state ) . '><div class="rm-home__art" style="background-image:url(' . esc_url( $art ? $art : plugins_url( 'assets/home-hero.webp', PLUGIN_FILE ) ) . ')"></div><div class="rm-home__wrap">'
			. '<nav class="rm-place__crumbs" aria-label="Breadcrumb"><a href="' . esc_url( home_url( '/' ) ) . '">Home</a> <span aria-hidden="true">›</span> <a href="' . esc_url( Home_Page::state_list_url() ) . '">States</a> <span aria-hidden="true">›</span> <span>' . esc_html( $name ) . '</span></nav>'
			. '<h1>' . esc_html( $name ) . ' home values by city</h1>' . ( $when ? '<p class="rm-place__when">' . esc_html( $when ) . '</p>' : '' ) . '<p class="rm-home__lead">' . esc_html( $lead ) . '</p>'
			. Home_Page::box( array( 'follow' => 'Find a city', 'own' => 'I own a home', 'buy' => 'I want to buy' ), sprintf( 'Which %s city?', $name ), 'See what homes cost there and how fast they’re moving.' )
			. '</div></section>';
	}

	private static function band( $title, $sub, $html, $kind = '' ) {
		return '<section class="rm-home__band' . ( $kind ? ' rm-home__band--' . $kind : '' ) . '"><div class="rm-home__wrap"><h2>' . esc_html( $title ) . '</h2><p class="rm-home__sub">' . esc_html( $sub ) . '</p>' . $html . '</div></section>';
	}

	private static function bars( array $n ) {
		$html = '';
		foreach ( $n && min( $n ) > 0 ? $n : array() as $v ) {
			$html .= '<i style="height:' . max( 4, (int) round( 40 * $v / max( $n ) ) ) . 'px"></i>';
		}
		return $html ? '<div class="rm-home__bars" aria-hidden="true">' . $html . '</div>' : '';
	}

	private static function card( $label, $big, $small, $extra = '' ) {
		return '<div class="rm-home__card"><p class="rm-home__kicker">' . esc_html( $label ) . '</p><div class="rm-home__city"><p class="rm-home__big">' . esc_html( $big ) . '</p>' . $extra . '</div><p class="rm-home__small">' . esc_html( $small ) . '</p></div>';
	}

	public static function count( $n, $cut ) {
		return $n ? number_format( $n ) . ( $cut ? '+' : '' ) : '';
	}

	private static function tag( $level ) {
		if ( null === $level ) {
			return '';
		}
		$arrow = array( '↓ ', '', '↑ ' )[ ( $level <=> 0 ) + 1 ];
		return '<span class="rm-place__tag' . ( $level ? ( $level > 0 ? ' rm-place__tag--hot' : ' rm-place__tag--cold' ) : '' ) . '">' . $arrow . esc_html( Market::HEAT[ $level ] ) . '</span>';
	}

	private static function glance( $name, array $sum ) {
		$price = ( $sum['asking'] ? 'Median asking price in ' : 'Median sale price in ' ) . '%s, among cities with ' . self::SOLID . ( $sum['asking'] ? ' or more homes for sale' : ' or more sales' );
		$moved = null === $sum['change'] ? '' : ( $sum['change'] ? sprintf( ', %s %d%% from the 30 days before', $sum['change'] > 0 ? 'up' : 'down', abs( $sum['change'] ) ) : ', level with the 30 days before' );
		$html  = self::card( 'Typical city', Market::money( $sum['typical'] ), 'Half of the cities have a higher median ' . ( $sum['asking'] ? 'asking' : 'sale' ) . ' price, half a lower one.' )
			. self::card( $sum['asking'] ? 'Homes for sale' : 'Homes sold', self::count( $sum['count'], $sum['atleast'] ), $sum['asking'] ? 'Listed when each city was last updated.' : 'In 30 days' . $moved . '.', '' !== $moved ? self::bars( $sum['windows'] ) : '' );
		if ( $sum['low'] ) {
			$html .= self::card( 'Highest', Market::money( $sum['high']['median'] ), sprintf( $price, $sum['high']['name'] ) ) . self::card( 'Lowest', Market::money( $sum['low']['median'] ), sprintf( $price, $sum['low']['name'] ) );
		}
		$facts = '';
		foreach ( array( array( 'Heating up', $sum['up'], 'held up better' ), array( 'Cooling', $sum['down'], 'held up worse' ) ) as $f ) {
			$facts .= $f[1] ? '<li><strong>' . $f[0] . ':</strong> ' . esc_html( self::names( $f[1] ) ) . '. Sales there ' . $f[2] . ' than in the rest of the state.</li>' : '';
		}
		return self::band( $name . ' at a glance', sprintf( $sum['asking'] ? 'Homes for sale in %d cities. Sale prices aren’t available for most cities here.' : 'Closed sales in %d cities, from public records.', $sum['cities'] ), '<div class="rm-place__four">' . $html . '</div>' . ( $facts ? '<ul class="rm-place__facts">' . $facts . '</ul>' : '' ), 'blue' );
	}

	private static function busiest( $name, array $rows, array $sum ) {
		$html = '';
		foreach ( array_slice( $rows, 0, self::CARDS ) as $r ) {
			$date  = Market::date( $r['date'], "M\u{00A0}j" );
			$html .= '<a class="rm-home__card" href="' . esc_url( $r['url'] ) . '"><h3>' . esc_html( $r['name'] ) . '</h3><p class="rm-home__small">Median ' . ( $r['asking'] ? 'asking' : 'sale' ) . ' price</p><div class="rm-home__city"><p class="rm-home__big">' . esc_html( Market::money( $r['median'] ) ) . '</p>' . self::bars( $r['n'] ) . '</div>'
				. '<p class="rm-home__small">' . esc_html( self::count( $r['count'], $r['cut'] ) . ( $r['asking'] ? ' for sale on ' : ' sold in the 30 days to ' ) . $date ) . '</p>' . self::tag( $r['level'] ) . '</a>';
		}
		return self::band( $sum['asking'] ? 'Where most homes are for sale' : 'Where most homes are selling', sprintf( 'The busiest markets in %s.', $name ), '<div class="rm-place__four">' . $html . '</div>' );
	}

	/** Every city, those with numbers first. All of them are in the page; assets/place.js folds, filters and sorts. */
	private static function table( $name, array $rows, array $list ) {
		$asking = self::asking( $rows );
		$speed  = ! $asking && array_filter( array_column( $rows, 'level' ), 'is_int' );
		$plain  = array_diff_key( $list['main'], $rows );
		$total  = count( $list['main'] );
		$html   = '';
		$i      = 0;
		foreach ( $rows + $plain as $slug => $r ) {
			$has   = isset( $r['median'] );
			$other = $has && $r['asking'] !== $asking ? ' <small>' . ( $r['asking'] ? 'asking' : 'sold' ) . '</small>' : '';
			$html .= '<tr data-n="' . $i++ . '" data-p="' . ( $has ? (int) $r['median'] : 0 ) . '"><td><a href="' . esc_url( $r['url'] ) . '">' . esc_html( $r['name'] ) . '</a></td>'
				. ( $has
					? '<td><b>' . esc_html( Market::money( $r['median'] ) ) . '</b>' . $other . '</td><td class="rm-place__wide">' . ( $r['ppsf'] ? esc_html( Market::money( $r['ppsf'] ) ) : '–' ) . '</td><td>' . ( $r['count'] ? esc_html( self::count( $r['count'], $r['cut'] ) ) : '–' ) . '</td>' . ( $speed ? '<td class="rm-place__wide">' . ( null === $r['level'] ? '–' : self::tag( $r['level'] ) ) . '</td>' : '' )
					: '<td>–</td><td class="rm-place__wide">–</td><td>–</td>' . ( $speed ? '<td class="rm-place__wide">–</td>' : '' ) )
				. '</tr>';
		}
		$head  = '<tr><th scope="col">City</th><th scope="col">Median ' . ( $asking ? 'asking' : 'sale' ) . ' price</th><th scope="col" class="rm-place__wide">Per sq ft</th><th scope="col">' . ( $asking ? 'For sale' : 'Sold, 30 days' ) . '</th>' . ( $speed ? '<th scope="col" class="rm-place__wide">Market speed</th>' : '' ) . '</tr>';
		$short = $total > self::ROWS;
		$tools = $total + count( $list['small'] ) > self::ROWS
			? '<div class="rm-place__tools" hidden><input type="search" placeholder="Filter cities" aria-label="Filter cities">' . ( $rows && $short ? '<div class="rm-place__sort" role="group" aria-label="Sort by"><button type="button" data-sort="n" aria-pressed="true">' . ( $asking ? 'Most for sale' : 'Most sales' ) . '</button><button type="button" data-sort="p" aria-pressed="false">Price</button><button type="button" data-sort="a" aria-pressed="false">A to Z</button></div>' : '' ) . '</div>'
			: '';
		$small = '';
		foreach ( $list['small'] as $c ) {
			$small .= '<li><a href="' . esc_url( $c['url'] ) . '">' . esc_html( $c['name'] ) . '</a></li>';
		}
		$body = $rows
			? '<table class="rm-place__table"><thead>' . $head . '</thead><tbody>' . $html . '</tbody></table>'
			: '<ul class="rm-home__states">' . implode( '', array_map( static function ( $c ) {
				return '<li><a href="' . esc_url( $c['url'] ) . '">' . esc_html( $c['name'] ) . '</a></li>';
			}, $list['main'] ) ) . '</ul>';
		return self::band(
			'Home values by city',
			'Pick a city for prices by ZIP code, home type and bedrooms.',
			'<div class="rm-place__cities" data-revnm-cities="' . self::ROWS . '">' . $tools . $body
				. ( $rows && $short ? '<p class="rm-place__more" hidden><button type="button">' . esc_html( sprintf( 'Show all %s cities', number_format( $total ) ) ) . '</button></p>' : '' )
				. '<p class="rm-place__none" role="status" hidden>No cities match that.</p>'
				. ( $small ? '<details class="rm-place__small"><summary>' . esc_html( sprintf( 'Smaller towns and quieter markets in %s (%s)', $name, number_format( count( $list['small'] ) ) ) ) . '</summary><ul class="rm-home__states">' . $small . '</ul></details>' : '' ) . '</div>',
			$rows ? 'flush' : ''
		);
	}

	private static function answers( $name, array $sum, array $rows ) {
		$html = '';
		foreach ( self::questions( $name, $sum, $rows ) as $q => $a ) {
			$html .= '<details><summary>' . esc_html( $q ) . '</summary><div><p>' . esc_html( $a ) . '</p></div></details>';
		}
		$how = $sum['asking']
			? 'Prices are what sellers are asking for homes on the market, because sale prices aren’t available for most of these cities. Homes often sell for more or less than they are listed for.'
			: 'Figures come from homes that closed in the 30 days before each city’s own update.';
		$how .= ' A “+” means our source stopped before the whole count, so there are at least that many. A dash means no recent figure. None of this is an appraisal of one home.';
		$link = Home_Page::pages( array( 'methodology' ) );
		return '<section class="rm-home__band"><div class="rm-home__wrap"><div class="rm-home__two"><div><h2>Common questions</h2>' . $html . '</div><div><h2>How these numbers work</h2><p>' . esc_html( $how ) . '</p>'
			. ( $link ? '<p class="rm-home__more"><a href="' . esc_url( get_permalink( $link['methodology'] ) ) . '">How we measure home values</a></p>' : '' ) . '</div></div></div></section>';
	}

	private static function schema( $name ) {
		$items = array();
		foreach ( array( 'Home' => home_url( '/' ), 'States' => Home_Page::state_list_url(), $name => get_permalink() ) as $label => $url ) {
			$items[] = array( '@type' => 'ListItem', 'position' => count( $items ) + 1, 'name' => $label, 'item' => $url );
		}
		return '<script type="application/ld+json">' . wp_json_encode( array( '@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => $items ), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG ) . '</script>';
	}
}
