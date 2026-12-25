<?php
/**
 * The homepage, built around why someone came: they own a home, want to buy one, or follow a market.
 * Each tab leads to its own part of the dashboard.
 *
 * It takes the place of the page's content when the page is shown, and the page itself is not edited:
 * switching it off under Tools → REVNM Members brings the old homepage back as it was. The cities, the
 * questions and the longer explanations are read out of that page, so there is one place to edit them.
 *
 * Like the city box, the page is the same for everybody, so it can be cached. assets/home.js fills in
 * the forms and the member's own numbers.
 *
 * @package DOS_REVNM_Members
 */

namespace REVNM_Members;

defined( 'ABSPATH' ) || exit;

final class Home_Page {

	const PREVIEW = 'revnm_home';
	const CARDS   = 4;

	public static function hooks() {
		// After everything that adds to the page: the city pictures and the old search box come from other plugins.
		add_filter( 'the_content', array( __CLASS__, 'content' ), 99 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ), 20 );
		add_filter( 'body_class', array( __CLASS__, 'body_class' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/** On for everybody, or only for an editor who asks to see it first. */
	private static function on() {
		if ( ! is_front_page() || ! is_page() || ! Track_Box::ready() ) {
			return false;
		}
		return Admin::setting( 'home_page' ) || ( isset( $_GET[ self::PREVIEW ] ) && current_user_can( 'edit_pages' ) ); // phpcs:ignore WordPress.Security.NonceVerification -- only shows a page.
	}

	public static function preview_url() {
		return add_query_arg( self::PREVIEW, '1', home_url( '/' ) );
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
		self::assets();
	}

	/** The box of tabs and the page's look, which the state pages use too. */
	public static function assets() {
		Track_Box::enqueue();
		wp_enqueue_script( 'revnm-home', plugins_url( 'assets/home.js', PLUGIN_FILE ), array( 'dos-accounts', 'revnm-door' ), VERSION, true );
		wp_enqueue_style( 'revnm-home', plugins_url( 'assets/home.css', PLUGIN_FILE ), array( 'revnm-door' ), VERSION );
	}

	public static function routes() {
		register_rest_route(
			'revnm/v1',
			'/city-names', // City Search answers revnm/v1/cities, for pages saved before its 2.0.0.
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true', // Names and addresses of public pages.
				'callback'            => static function ( $req ) {
					$found = is_string( $req['q'] ) ? City_Data::search( substr( $req['q'], 0, 60 ), 8, is_string( $req['state'] ) ? $req['state'] : '' ) : array();
					$res   = new \WP_REST_Response( $found );
					$res->header( 'Cache-Control', 'public, max-age=3600' );
					return $res;
				},
			)
		);
	}

	/* ---------- What the page already holds (no WordPress needed) ---------- */

	/** The questions in the page's FAQ schema: array( question => answer ). */
	public static function questions( $content ) {
		$out = array();
		preg_match_all( '#<script[^>]*application/ld\+json[^>]*>(.*?)</script>#s', $content, $m );
		foreach ( $m[1] as $json ) {
			$data = json_decode( trim( $json ), true );
			if ( ! is_array( $data ) || ! isset( $data['@type'], $data['mainEntity'] ) || 'FAQPage' !== $data['@type'] ) {
				continue;
			}
			foreach ( (array) $data['mainEntity'] as $q ) {
				if ( isset( $q['name'], $q['acceptedAnswer']['text'] ) ) {
					$out[ (string) $q['name'] ] = (string) $q['acceptedAnswer']['text'];
				}
			}
		}
		return $out;
	}

	/** Its explanations: array( heading => the paragraphs, headings and lists under it ). The FAQ and the article cards are left out. */
	public static function explanations( $content ) {
		$out = array();
		foreach ( array_slice( explode( '<section', $content ), 1 ) as $section ) {
			if ( ! preg_match( '#<h2[^>]*>(.*?)</h2>#s', $section, $title ) || ! preg_match( '#<div class="rv-body">(.*?)</div>#s', $section, $body ) || false !== stripos( $title[1], 'Frequently Asked' ) ) {
				continue;
			}
			// The old page folds text away by class, and the new one folds the whole section.
			$out[ trim( wp_strip_all_tags( $title[1] ) ) ] = trim( preg_replace( '#<(p|h3|ul|li)\s[^>]*>#', '<$1>', $body[1] ) );
		}
		return $out;
	}

	/** The cities in its picture row, in order: array( slug => array( name, url, img ) ). */
	public static function pictured( $content ) {
		$out = array();
		preg_match_all( '#<a class="rv-mi-card" href="([^"]+)">\s*(<img[^>]*>).*?<span class="rv-mi-label">(.*?)</span>#s', $content, $m, PREG_SET_ORDER );
		foreach ( $m as $card ) {
			$slug = basename( (string) wp_parse_url( $card[1], PHP_URL_PATH ) );
			if ( '' !== $slug ) {
				$out[ $slug ] = array( 'url' => $card[1], 'img' => $card[2], 'name' => trim( wp_strip_all_tags( $card[3] ) ) );
			}
		}
		return $out;
	}

	/**
	 * Whether a city's count of sales can be shown as the whole city's: sold homes, not asking prices,
	 * and a count that wasn't cut short.
	 */
	public static function shows( $s ) {
		return $s && 'sold' === $s['mode'] && empty( $s['partial'] ) && empty( $s['capped'] ) && $s['summary']['All']['median'] > 0 && $s['summary']['All']['count'] > 0;
	}

	/** Sales in three 30-day windows, oldest first, or an empty list. A first window under half of the next one was probably still loading. */
	public static function windows( $s ) {
		// The price ranges' own counts leave out transfers at a token price, as the city's count does (City_Data::settle()).
		$own = $s && ! empty( $s['prices']['all']['buckets'] ) ? array_map( 'intval', array_column( $s['prices']['all']['buckets'], 0 ) ) : array();
		$n   = 3 === count( $own ) && $own[2] > 0 ? $own : ( $s && 3 === count( $s['buckets'] ) ? array_map( 'intval', array_column( $s['buckets'], 'count' ) ) : array() );
		return 3 === count( $n ) && min( $n ) > 0 && $n[0] * 2 >= $n[1] ? $n : array();
	}

	/* ---------- The page ---------- */

	public static function content( $content ) {
		if ( ! self::on() || ! in_the_loop() || ! is_main_query() || get_the_ID() !== get_queried_object_id() ) {
			return $content;
		}
		$pages    = self::pictured( $content );
		$cities   = self::cities( $pages );
		$schema   = preg_match_all( '#<script[^>]*application/ld\+json[^>]*>.*?</script>#s', $content, $m ) ? implode( '', $m[0] ) : '';
		$fine     = preg_match( '#<p class="rv-disclaimer">(.*?)</p>#s', $content, $f ) ? '<p class="rm-home__fine">' . wp_kses_post( $f[1] ) . '</p>' : '';
		return $schema . '<div class="rm-home">'
			. self::hero()
			. self::sample( $cities )
			. self::selling( $cities, $pages )
			. self::states()
			. self::guides()
			. self::answers( self::questions( $content ), self::explanations( $content ), $fine )
			. '</div>';
	}

	private static function hero() {
		return '<section class="rm-home__hero" ' . self::settings( 'home' ) . '><div class="rm-home__art" style="background-image:url(' . esc_url( plugins_url( 'assets/home-hero.webp', PLUGIN_FILE ) ) . ')"></div><div class="rm-home__wrap">'
			. '<div class="rm-home__out"><h1>What’s My Home Worth?</h1><p class="rm-home__lead">Real sale prices for cities across the country. Tell us what you’re here for and we’ll start there.</p>'
			. self::box( array( 'own' => 'I own a home', 'buy' => 'I want to buy', 'follow' => 'I follow a market' ), 'Which city?', 'Open its report now. Follow it there to see what changes.' ) . '</div>'
			. '<div class="rm-home__in" aria-live="polite"><p class="rm-home__hi">Welcome back</p><p class="rm-home__lead">Loading your numbers…</p></div>'
			. '</div></section>';
	}

	/**
	 * What assets/home.js needs, as an attribute for the element around the box.
	 *
	 * @param string $from  'home' or 'state': sign-ups are counted as home_own, state_own and so on.
	 * @param string $state Two letters. The city search then offers that state's cities only.
	 */
	public static function settings( $from, $state = '' ) {
		$cities = rest_url( 'revnm/v1/city-names' );
		$config = array(
			'url'    => dos_accounts_url(),
			'from'   => $from,
			'cities' => esc_url_raw( $state ? add_query_arg( 'state', $state, $cities ) : $cities ),
			'log'    => function_exists( 'dos_city_search_rest_lookup' ) ? esc_url_raw( rest_url( 'dos-city-search/v1/lookup' ) ) : '',
			'beds'   => self::choices( Next_Home::BEDS, 'beds' ),
			'baths'  => self::choices( Next_Home::BATHS, 'baths' ),
		);
		return 'data-revnm-home="' . esc_attr( wp_json_encode( $config ) ) . '"';
	}

	/** The box of tabs, in the order given: array( own, buy or follow => its label ). A tab whose lookups are off is left out. */
	public static function box( array $order, $which, $follow ) {
		$all  = array(
			'own'    => array( 'What is your address?', 'Get a value range from similar homes that sold nearby.', dos_accounts_url() . '#homes', 'See my home’s value', Lookup::ready() ),
			'buy'    => array( 'What kind of home, and where?', 'See what it costs in the cities you’re weighing.', dos_accounts_url() . '#next', 'Compare cities', Lookup::connected() ),
			'follow' => array( $which, $follow, self::state_list_url(), 'See the market', true ),
		);
		$list   = '';
		$panels = '';
		$first  = true;
		foreach ( $order as $id => $label ) {
			$t = $all[ $id ];
			if ( ! $t[4] ) {
				continue;
			}
			$list   .= '<button type="button" role="tab" id="rm-tab-' . $id . '" data-tab="' . $id . '" aria-controls="rm-panel-' . $id . '" aria-selected="' . ( $first ? 'true' : 'false' ) . '"' . ( $first ? '' : ' tabindex="-1"' ) . '>' . esc_html( $label ) . '</button>';
			$panels .= '<div role="tabpanel" id="rm-panel-' . $id . '" aria-labelledby="rm-tab-' . $id . '"' . ( $first ? '' : ' hidden' ) . '><h2>' . esc_html( $t[0] ) . '</h2><p>' . esc_html( $t[1] ) . '</p>'
				. '<div class="rm-home__form" data-form="' . $id . '"><a class="dos-acct-btn" href="' . esc_url( $t[2] ) . '">' . esc_html( $t[3] ) . '</a></div></div>';
			$first   = false;
		}
		return '<div class="rm-home__box rm-door"><div class="rm-home__tabs" role="tablist" aria-label="What brings you here?">' . $list . '</div>' . $panels . '</div>';
	}

	/** Lists, because a script puts number-like keys in its own order. */
	private static function choices( array $options, $word ) {
		$out = array();
		foreach ( $options as $value => $text ) {
			$out[] = array( (string) $value, 'Any' === $text ? 'Any ' . $word : $text . ' ' . $word );
		}
		return $out;
	}

	/** The pictured cities whose numbers can be shown, the first few of them. */
	private static function cities( array $pages ) {
		$out = array();
		foreach ( self::pages( array_keys( $pages ) ) as $slug => $id ) {
			$city = City_Data::city( $id, true );
			$s    = $city ? City_Data::snapshot( $id ) : null;
			if ( self::shows( $s ) ) {
				$out[ $slug ] = $city + array( 'img' => $pages[ $slug ]['img'], 'snap' => $s );
			}
			if ( count( $out ) >= self::CARDS ) {
				break;
			}
		}
		return $out;
	}

	/** Published top-level pages by slug, in the order asked: array( slug => id ). */
	public static function pages( array $slugs ) {
		global $wpdb;
		if ( ! $slugs ) {
			return array();
		}
		$in    = implode( ',', array_fill( 0, count( $slugs ), '%s' ) );
		$found = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_name FROM {$wpdb->posts} WHERE post_name IN ($in) AND post_type='page' AND post_status='publish' AND post_parent=0", $slugs ) ); // phpcs:ignore WordPress.DB
		$ids   = array_column( (array) $found, 'ID', 'post_name' );
		$out   = array();
		foreach ( $slugs as $slug ) {
			if ( isset( $ids[ $slug ] ) ) {
				$out[ $slug ] = (int) $ids[ $slug ];
			}
		}
		return $out;
	}

	private static function sample( array $cities ) {
		$html = '<section class="rm-home__band rm-home__band--blue"><div class="rm-home__wrap"><h2>What you get when you track a home</h2><p class="rm-home__sub">Free, and it updates as nearby homes sell.</p><div class="rm-home__three">'
			. '<div class="rm-home__card"><p class="rm-home__eg">Example</p><h3>What it’s worth</h3><p class="rm-home__kicker">Estimated value range</p><p class="rm-home__big">$480,000 – $575,000</p><p class="rm-home__small">From similar homes that sold nearby</p></div>'
			. '<div class="rm-home__card"><p class="rm-home__eg">Example</p><h3>How fast homes like it sell</h3><div class="rm-home__gauge" role="img" aria-label="4.2 months of supply, a balanced market"><b>4.2 months</b><i></i><i></i><i></i></div><div class="rm-home__scale" aria-hidden="true"><span>Fast</span><span>Balanced</span><span>Slow</span></div></div>';
		foreach ( $cities as $c ) {
			$n = self::windows( $c['snap'] );
			if ( ! $n ) {
				continue;
			}
			$bars = '';
			foreach ( $n as $v ) {
				$bars .= '<i style="height:' . max( 4, (int) round( 40 * $v / max( $n ) ) ) . 'px"></i>';
			}
			$html .= '<div class="rm-home__card"><h3>How your city is doing</h3><div class="rm-home__city"><div><p class="rm-home__kicker">' . esc_html( $c['name'] ) . '</p><p class="rm-home__big">' . esc_html( Market::money( $c['snap']['summary']['All']['median'] ) ) . '</p></div><div class="rm-home__bars" aria-hidden="true">' . $bars . '</div></div><p class="rm-home__small">'
				. esc_html( sprintf( 'Median sale price. %s, %s, then %s sales in the three 30-day periods to %s.', number_format( $n[0] ), number_format( $n[1] ), number_format( $n[2] ), Market::date( $c['snap']['date'] ) ) ) . '</p></div>';
			break;
		}
		return $html . '</div></div></section>';
	}

	private static function selling( array $cities, array $pages ) {
		if ( ! $pages ) {
			return '';
		}
		$cards = '';
		foreach ( $cities as $c ) {
			$all    = $c['snap']['summary']['All'];
			$cards .= '<a class="rm-home__place" href="' . esc_url( $c['url'] ) . '">' . $c['img'] . '<span class="rm-home__about"><strong>' . esc_html( $c['name'] ) . '</strong><span class="rm-home__small">Median sale price</span><b>' . esc_html( Market::money( $all['median'] ) ) . '</b><span class="rm-home__small">'
				. esc_html( sprintf( '%s sold in the 30 days to %s', number_format( $all['count'] ), Market::date( $c['snap']['date'], "M\u{00A0}j" ) ) ) . '</span></span></a>';
		}
		$more = array();
		foreach ( array_diff_key( $pages, $cities ) as $p ) {
			$more[] = '<a href="' . esc_url( $p['url'] ) . '">' . esc_html( $p['name'] ) . '</a>';
		}
		$every = self::state_list_url();
		return '<section class="rm-home__band"><div class="rm-home__wrap"><h2>What homes are selling for</h2><p class="rm-home__sub">Closed sales, from public records.</p>'
			. ( $cards ? '<div class="rm-home__places">' . $cards . '</div>' : '' )
			. '<p class="rm-home__more">' . ( $more ? ( $cards ? 'More cities: ' : '' ) . implode( ' · ', $more ) . ' · ' : '' ) . '<a href="' . esc_url( $every ) . '"><strong>See every market</strong></a></p></div></section>';
	}

	public static function state_list_url() {
		$page = self::pages( array( 'by-state' ) );
		return $page ? get_permalink( $page['by-state'] ) : home_url( '/' );
	}

	private static function states() {
		$names = array();
		foreach ( City_Data::STATES as $name ) {
			$names[ sanitize_title( $name ) ] = $name;
		}
		asort( $names );
		$links = '';
		foreach ( self::pages( array_keys( $names ) ) as $slug => $id ) {
			$links .= '<li><a href="' . esc_url( home_url( '/' . $slug . '/' ) ) . '">' . esc_html( $names[ $slug ] ) . '</a></li>';
		}
		return $links ? '<section class="rm-home__band rm-home__band--flush"><div class="rm-home__wrap"><h2>Find your city</h2><p class="rm-home__sub">Pick a state. Each city’s report shows recent sales, prices by ZIP code and how fast homes are selling.</p><ul class="rm-home__states">' . $links . '</ul></div></section>' : '';
	}

	public static function guides() {
		$guide = get_page_by_path( 'how-to-estimate-home-value', OBJECT, 'post' );
		$pages = self::pages( array( 'methodology', 'blog' ) );
		$items = array();
		if ( $guide && 'publish' === $guide->post_status ) {
			$items[] = array( get_permalink( $guide ), 'How to estimate your home’s value', 'Which sales to compare, and how far off a citywide number can be.' );
		}
		if ( isset( $pages['methodology'] ) ) {
			$items[] = array( get_permalink( $pages['methodology'] ), 'How we measure home values', 'Where the numbers come from, and what we leave out.' );
		}
		if ( isset( $pages['blog'] ) ) {
			$items[] = array( get_permalink( $pages['blog'] ), 'Housing news and guides', 'What’s changing in local markets, and what it means for prices.' );
		}
		$html = '';
		foreach ( $items as $i ) {
			$html .= '<a class="rm-home__guide" href="' . esc_url( $i[0] ) . '"><strong>' . esc_html( $i[1] ) . '</strong><span>' . esc_html( $i[2] ) . '</span></a>';
		}
		return $html ? '<section class="rm-home__band rm-home__band--sand"><div class="rm-home__wrap"><h2>Before you decide</h2><div class="rm-home__three">' . $html . '</div></div></section>' : '';
	}

	private static function answers( array $questions, array $explanations, $fine ) {
		$fold = static function ( $title, $body ) {
			return '<details><summary>' . esc_html( html_entity_decode( $title, ENT_QUOTES, 'UTF-8' ) ) . '</summary><div>' . wp_kses_post( $body ) . '</div></details>';
		};
		$html = '';
		foreach ( array( 'Common questions' => $questions, 'How home values work' => $explanations ) as $title => $list ) {
			$rows = '';
			foreach ( $list as $name => $body ) {
				$rows .= $fold( $name, $list === $questions ? '<p>' . esc_html( $body ) . '</p>' : $body );
			}
			$html .= $rows ? '<div><h2>' . $title . '</h2>' . $rows . '</div>' : '';
		}
		return $html || $fine ? '<section class="rm-home__band"><div class="rm-home__wrap"><div class="rm-home__two">' . $html . '</div>' . $fine . '</div></section>' : '';
	}

	/* ---------- A member's ---------- */

	/** What a signed-in member sees at the top: their home's range and their city, with what changed. */
	public static function mine( $user_id ) {
		$cities = Homes::cities( $user_id );
		$homes  = Homes::homes( $user_id );
		$lead   = City_Data::city( Dashboard::lead_city( $cities, $homes ) );
		$out    = array( 'home' => null, 'homes' => count( $homes ), 'city' => null, 'cities' => count( $cities ), 'next' => (bool) Next_Home::saved( $user_id ) );
		if ( $homes ) {
			$out['home'] = Dashboard::home_brief( $homes[0] );
		}
		if ( $lead ) {
			$s           = City_Data::snapshot( $lead['id'] );
			$all         = $s ? $s['summary']['All'] : null;
			$out['city'] = array(
				'name'   => $lead['name'],
				'url'    => $lead['url'],
				'asking' => $s && 'active' === $s['mode'],
				'median' => $all && $all['median'] > 0 ? Market::money( $all['median'] ) : '',
				'change' => Dashboard::moved( $s, $lead['city'] ),
				'sold'   => self::shows( $s ) ? number_format( $all['count'] ) . ' sold in the 30 days to ' . Market::date( $s['date'] ) : '',
			);
		}
		return $out;
	}
}
