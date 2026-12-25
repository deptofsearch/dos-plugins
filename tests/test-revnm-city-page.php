<?php
/**
 * DoS REVNM Members: the city page rearranged into the homepage's design, with nothing lost on the way.
 */

namespace {
	define( 'ABSPATH', __DIR__ );
	function esc_url( $url ) {
		return htmlspecialchars( $url, ENT_QUOTES );
	}
	require dirname( __DIR__ ) . '/plugins/dos-revnm-members/includes/class-city-page.php';
}

namespace REVNM_Members {
	$pass = 0;
	$fail = 0;
	$is   = static function ( $name, $got, $want ) use ( &$pass, &$fail ) {
		if ( $got === $want ) {
			++$pass;
			return;
		}
		++$fail;
		echo "  FAIL  $name: got " . var_export( $got, true ) . ', want ' . var_export( $want, true ) . "\n";
	};
	$has  = static function ( $name, $html, $part, $want = true ) use ( $is ) {
		$is( $name, false !== strpos( (string) $html, $part ), $want );
	};

	/* A page as the template writes it (docs/revnm-styles/city-template-v2.js), after the other plugins' changes. */
	$stat  = static function ( $label, $value ) {
		return '<div class="revnm-stat"><span class="revnm-stat__label">' . $label . '</span><span class="revnm-stat__value">' . $value . "</span></div>\n";
	};
	$table = static function ( $heads, $rows ) {
		$html = '<tr><th>' . implode( '</th><th>', $heads ) . '</th></tr>';
		foreach ( $rows as $r ) {
			$html .= "\n<tr" . ( '–' === $r[1] ? ' class="revnm-row--self"' : '' ) . '><td>' . implode( "</td>\n<td>", $r ) . '</td></tr>';
		}
		return '<div class="revnm-table-wrap"><table class="revnm-table revnm-table--striped">' . $html . "</table></div>\n";
	};
	$h2    = static function ( $title, $body ) {
		return '<h2 class="revnm-h2">' . $title . "</h2>\n" . $body;
	};
	$bar   = static function ( $n, $label ) {
		return '<div class="revnm-bars__col"><div class="revnm-bars__value">' . $n . '</div><div class="revnm-bars__label">' . $label . '</div></div>';
	};
	$parts = array(
		'top'    => '<figure class="revnm-hero"><img width="1024" src="https://example.com/a.webp" alt="Illustration"></figure><div class="revnm-city revnm-city--v2">'
			. '<nav class="revnm-crumbs" aria-label="Breadcrumb"><a href="/">Home</a> › <a href="/washington/">Washington</a> › <span>Coeur d&#8217;Alene</span></nav><h1 class="revnm-h1" style="margin:0">Heading</h1>'
			. '<div class="revnm-kicker">Updated December 24, 2026 &middot; Sales data</div><p class="revnm-lede revnm-answer">Sold for a median of $769,975 across 516 sales.</p>'
			. '<div class="revnm-stats revnm-stats--row">' . $stat( 'Sold, last 30 days', '516' ) . $stat( 'Median sale price', '$769,975' ) . $stat( 'Price per sq ft', '$517' ) . $stat( 'Median days to close', 'n/a' ) . '</div>'
			. '<div class="rm-door revnm-track" data-revnm-door="{}"><div class="rm-door__out"><p>Box</p></div></div>',
		'stands' => $h2( 'What stands out in Coeur d&#8217;Alene', '<ul class="revnm-findings"><li class="revnm-finding revnm-finding--zip">ZIP code 98112 is highest.</li></ul>' ),
		'speed'  => $h2( 'How fast Coeur d&#8217;Alene homes are selling', '<div class="revnm-speed revnm-speed--cold"><span class="revnm-speed__word">↓ Cooling</span><div class="revnm-bars">' . $bar( '691', '90 to 61 days ago' ) . $bar( '609', '60 to 31 days ago' ) . $bar( '516', 'Last 30 days' ) . '</div></div>' ),
		'types'  => $h2( 'By home type, last 30 days', '<div class="revnm-seg"><div class="revnm-seg__head"><svg class="revnm-icon"><path d="M3 11"/></svg> Single family homes</div>' . $table( array( 'Sold', 'Median', 'Per sq ft', 'Median size', 'Days to close' ), array( array( '297', '$930,000', '$522', '1,960 sq ft', '1' ) ) ) . '</div><div class="revnm-seg revnm-seg--condo"><div class="revnm-seg__head"><svg></svg> Condos &amp; townhomes</div><div class="revnm-seg__empty">Too few sales.</div></div>' ),
		'zips'   => $h2( 'Coeur d&#8217;Alene home prices by ZIP code', '<p class="revnm-note">Last 90 days.</p>' . $table( array( 'ZIP', 'Sales', 'Median', 'Per sq ft', 'Median size' ), array( array( '98103', '168', '$899,975', '$552', '1,703 sq ft' ) ) ) ),
		'notes'  => $h2( 'Coeur d&#8217;Alene local market notes', '<div class="revnm-faq revnm-localnotes"><p>Rents fell 2.6%.</p></div>' ),
		'nearby' => $h2( 'Nearby cities', $table( array( 'City', 'Distance', 'Median', 'Per sq ft' ), array( array( 'Coeur d&#8217;Alene', '–', '$769,975', '$517' ), array( '<a href="/bellevue-wa/">Bellevue</a>', '9 mi', '$1,270,000 (asking)', '$609' ) ) ) ),
		'rank'   => '<p class="revnm-note">It ranks 22nd among 82 Washington cities on this site. <a href="/washington/">See all Washington cities</a>.</p><p class="revnm-note">More on the region: <a href="/puget-sound/">Puget Sound</a></p>',
		'census' => $h2( 'Housing in Coeur d&#8217;Alene at a glance', '<div class="revnm-stats revnm-stats--row">' . $stat( 'Owner occupied', '44%' ) . $stat( 'Median rent', '$2,030/mo' ) . '</div><p class="revnm-note">Source: Census 2020–2024.</p>' ),
		'faq'    => $h2( 'Questions about Coeur d&#8217;Alene home values', '<div class="revnm-faq"><details class="revnm-faq__item"><summary>What?</summary><p>$769,975.</p></details></div>' ),
		'end'    => '<p class="revnm-note revnm-method">Figures are medians. <a href="/methodology/">How we measure home values</a>.</p></div><p><script type="application/ld+json">{"@type":"FAQPage"}</script></p>',
		'news'   => '<section class="revnm-news" style="margin:32px 0"><h2 style="margin:0">Recent housing news</h2><article style="margin:0"><h3 style="margin:0"><a href="https://news.example/1" target="_blank" rel="nofollow noopener" style="color:#2563eb">A story</a></h3><p style="margin:0">news.example · Dec 7, 2026</p><p style="margin:0">Supply rose 29%.</p></article></section>',
	);
	$page = implode( "\n", $parts );
	$new  = City_Page::rebuild( $page );

	$is( 'the page is rebuilt', is_string( $new ), true );
	$is( 'balanced', substr_count( $new, '<div' ) - substr_count( $new, '</div>' ), 0 );
	$is( 'one main heading, in the old words', preg_match_all( '#<h1>Heading</h1>#', $new ), 1 );
	preg_match_all( '#<h2[^>]*>(.*?)</h2>#s', $page, $was );
	preg_match_all( '#<h2[^>]*>(.*?)</h2>#s', $new, $now );
	$is( 'every section heading is kept, in order', array_values( array_intersect( $now[1], $was[1] ) ), $was[1] );
	$has( 'its picture moves beside the heading', $new, 'background-image:url(https://example.com/a.webp)' );
	$has( 'and not above it', $new, 'revnm-hero', false );
	$has( 'the address box sits in the top section', strstr( $new, 'at a glance</h2>', true ), 'data-revnm-door="{}"' );
	$has( 'a figure that isn’t known gets no card', $new, 'Median days to close', false );
	$has( 'market speed gets one', $new, 'Compared with the rest of Washington' );
	$has( 'sales against the month before', $new, 'Against 609 in the 30 days before' );
	$has( 'home types', $new, '<span>297 sold</span> <span>$522 per sq ft</span> <span>median size 1,960 sq ft</span> <span>1 day to close</span>' );
	$has( 'a home type with too few sales says so', $new, '<h3>Condos &amp; townhomes</h3><p class="rm-home__small">Too few sales.</p>' );
	$has( 'tables put the price first and the count last', $new, '<td>98103</td><td><b>$899,975</b></td><td>$552</td><td>1,703 sq ft</td><td>168</td>' );
	$has( 'nearby cities are links', $new, '<a class="rm-home__card" href="/bellevue-wa/"><h3>Bellevue</h3>' );
	$has( 'an asking price nearby stays labeled', $new, '$1,270,000 <small>(asking)</small>' );
	$has( 'local market notes keep their text', $new, 'Rents fell 2.6%.' );
	$has( 'the city’s rank stays', $new, 'See all Washington cities' );
	$has( 'news keeps its links as they were', $new, 'href="https://news.example/1" target="_blank" rel="nofollow noopener"' );
	$has( 'news summaries are folded, not dropped', $new, '<summary>Summary</summary><div><p>Supply rose 29%.</p></div>' );
	$has( 'the schema is untouched', $new, '<script type="application/ld+json">{"@type":"FAQPage"}</script>' );

	$without = static function ( ...$keys ) use ( $parts ) {
		return City_Page::rebuild( implode( "\n", array_diff_key( $parts, array_flip( $keys ) ) ) );
	};
	$has( 'without news, the method is spelled out', $without( 'news' ), '<h2>How these numbers work</h2>' );
	$has( 'without nearby cities, the rank stays', $without( 'nearby', 'census' ), 'See all Washington cities' );
	$has( 'without the address box', $without( 'zips' ), 'rm-place__panel--types"' );
	$has( 'an odd figure takes the row', $new, 'rm-place__panel--zips rm-place__panel--wide' );

	/* A page this can't read, or would lose something from, stays as it is. */
	$is( 'any other page', City_Page::rebuild( '<p>Hello</p>' ), null );
	$is( 'no market data', City_Page::rebuild( str_replace( 'revnm-stat__label', 'x', $page ) ), null );
	$is( 'a number it has no place for', City_Page::rebuild( str_replace( '<div class="revnm-kicker">', '<p>New: 12,345 homes</p><div class="revnm-kicker">', $page ) ), null );
	$is( 'a link it has no place for', City_Page::rebuild( str_replace( '<div class="revnm-kicker">', '<a href="/new/">New</a><div class="revnm-kicker">', $page ) ), null );
	$has( 'a new kind of section is shown as it is', City_Page::rebuild( str_replace( $parts['notes'], $h2( 'Schools', '<p>12,345 pupils</p>' ), $page ) ), '<h2>Schools</h2><div class="rm-place__own"><p>12,345 pupils</p></div>' );
	$is( 'kept: a number inside another one doesn’t count', City_Page::kept( '<p>84 sold</p>', '<p>184 sold</p>' ), false );

	$asking = str_replace( array( 'Sold, last 30 days', 'Median sale price', 'across 516 sales' ), array( 'Listed now', 'Median asking price', 'with at least 516 homes' ), $page );
	$has( 'a count that was cut short', City_Page::rebuild( $asking ), '516+' );

	$is( 'trial cities as typed', City_Page::slugs( "Seattle-WA, https://example.com/kent-wa/\n\nkent-wa  <b> about" ), array( 'seattle-wa', 'kent-wa' ) );

	echo "revnm city page: $pass passed, $fail failed\n";
	exit( $fail ? 1 : 0 );
}
