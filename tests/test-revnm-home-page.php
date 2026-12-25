<?php
/**
 * DoS REVNM Members: what the new homepage reads out of the old one, and which cities it may show.
 */

namespace {
	define( 'ABSPATH', __DIR__ );
	function wp_strip_all_tags( $s ) { return strip_tags( $s ); }
	function wp_parse_url( $url, $part ) { return parse_url( $url, $part ); }
	require dirname( __DIR__ ) . '/plugins/dos-revnm-members/includes/class-home-page.php';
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

	$page = '<p><script type="application/ld+json">{"@type":"WebPage"}</script><script type="application/ld+json">{"@type":"FAQPage","mainEntity":[{"name":"How current?","acceptedAnswer":{"text":"Check the date."}},{"name":"No answer"}]}</script></p>'
		. '<section class="rv-sec"><h2>Popular</h2><li><a class="rv-mi-card" href="https://example.com/chicago-il/"><img src="a.webp" /><span class="rv-mi-label">Chicago, IL</span></a></li><li><a class="rv-mi-card" href="https://example.com/houston-tx/"><img src="b.webp" /><span class="rv-mi-label">Houston, TX</span></a></li></section>'
		. '<section class="rv-sec"><h2>What Counts?</h2><div class="rv-body"><p>One.</p><h3 class="rv-more">Size</h3><p class="rv-more">Two.</p></div><div class="rv-tp"><p>Related reading</p></div></section>'
		. '<section class="rv-sec"><h2>Frequently Asked Questions</h2><div class="rv-body"><p>Twice</p></div></section>';
	$is( 'questions with an answer', Home_Page::questions( $page ), array( 'How current?' => 'Check the date.' ) );
	$is( 'broken schema', Home_Page::questions( '<script type="application/ld+json">{oops</script>' ), array() );
	$is( 'explanations, without articles or the FAQ', Home_Page::explanations( $page ), array( 'What Counts?' => '<p>One.</p><h3>Size</h3><p>Two.</p>' ) );
	$got = Home_Page::pictured( $page );
	$is( 'pictured cities in order', array_keys( $got ), array( 'chicago-il', 'houston-tx' ) );
	$is( 'a pictured city', $got['chicago-il'], array( 'url' => 'https://example.com/chicago-il/', 'img' => '<img src="a.webp" />', 'name' => 'Chicago, IL' ) );
	$is( 'an empty page', array( Home_Page::pictured( '' ), Home_Page::explanations( '' ) ), array( array(), array() ) );

	$snap = static function ( $over = array(), $counts = array( 94, 102, 82 ) ) {
		return $over + array(
			'mode'    => 'sold',
			'partial' => false,
			'capped'  => false,
			'summary' => array( 'All' => array( 'median' => 431000, 'count' => 82 ) ),
			'buckets' => array_map( static function ( $n ) {
				return array( 'count' => $n );
			}, $counts ),
		);
	};
	$is( 'a whole count shows', Home_Page::shows( $snap() ), true );
	$is( 'asking prices do not', Home_Page::shows( $snap( array( 'mode' => 'active' ) ) ), false );
	$is( 'nor a cut-off count', array( Home_Page::shows( $snap( array( 'partial' => true ) ) ), Home_Page::shows( $snap( array( 'capped' => true ) ) ) ), array( false, false ) );
	$is( 'nor no data', (bool) Home_Page::shows( null ), false );
	$is( 'three windows', Home_Page::windows( $snap() ), array( 94, 102, 82 ) );
	$is( 'a first window still loading', Home_Page::windows( $snap( array(), array( 303, 703, 834 ) ) ), array() );
	$is( 'windows without token transfers', Home_Page::windows( $snap( array( 'prices' => array( 'all' => array( 'buckets' => array( array( 90, 40 ), array( 99, 40 ), array( 80, 40 ) ) ) ) ) ) ), array( 90, 99, 80 ) );
	$is( 'a missing window', Home_Page::windows( $snap( array(), array( 94, 102 ) ) ), array() );

	// City Search runs on the same site and answers one address under revnm/v1 itself.
	$routes = static function ( $plugin ) {
		$out = array();
		foreach ( glob( dirname( __DIR__ ) . "/plugins/$plugin/includes/*.php" ) as $file ) {
			preg_match_all( "#register_rest_route\(\s*'revnm/v1',\s*'([^']+)'#", file_get_contents( $file ), $m );
			$out = array_merge( $out, $m[1] );
		}
		return $out;
	};
	$is( 'both plugins\' addresses are found', array( in_array( '/city-names', $routes( 'dos-revnm-members' ), true ), $routes( 'dos-city-search' ) ), array( true, array( '/cities' ) ) );
	$is( 'no address is taken twice', array_values( array_intersect( $routes( 'dos-revnm-members' ), $routes( 'dos-city-search' ) ) ), array() );

	echo "home page: $pass passed, $fail failed\n";
	exit( $fail ? 1 : 0 );
}
