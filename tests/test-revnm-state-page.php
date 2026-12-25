<?php
/**
 * DoS REVNM Members: what a state page reads out of the old one, and how the state is summed up.
 */

namespace {
	define( 'ABSPATH', __DIR__ );
	define( 'DAY_IN_SECONDS', 86400 );
	foreach ( array( 'market', 'city-data', 'home-page', 'state-page' ) as $part ) {
		require dirname( __DIR__ ) . "/plugins/dos-revnm-members/includes/class-$part.php";
	}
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

	$is( 'state addresses', array_map( array( State_Page::class, 'state_of' ), array( 'washington', 'new-york', 'district-of-columbia', 'about', 'seattle-wa' ) ), array( 'WA', 'NY', 'DC', '', '' ) );

	$a    = static function ( $slug, $name ) {
		return '<td><a href="https://example.com/' . $slug . '/">' . $name . '</a></td>';
	};
	$list = '<a href="https://example.com/yakima-wa/">Before the list</a><div class="rev-st" data-noun="cities">' . $a( 'seattle-wa', 'Seattle' ) . $a( 'coeur-dalene-wa', 'Coeur d&#8217;Alene' ) . $a( 'portland-or', 'Portland' );
	$page = $list . '<details class="rev-more">' . $a( 'addy-wa', 'Addy' ) . '</details></div><section id="market-report">' . $a( 'tacoma-wa', 'Tacoma' ) . '</section>';
	$got  = State_Page::listed( $page, 'WA' );
	$is( 'main cities, only this state\'s, not the roundup\'s', array_keys( $got['main'] ), array( 'seattle-wa', 'coeur-dalene-wa' ) );
	$is( 'names are decoded', $got['main']['coeur-dalene-wa'], array( 'name' => 'Coeur d’Alene', 'url' => 'https://example.com/coeur-dalene-wa/' ) );
	$is( 'smaller towns', array_keys( $got['small'] ), array( 'addy-wa' ) );
	$is( 'a list that was never split', array_map( 'count', State_Page::listed( $list, 'WA' ) ), array( 'main' => 2, 'small' => 0 ) );
	$is( 'any other page', State_Page::listed( '<p>Hello</p>', 'WA' ), array( 'main' => array(), 'small' => array() ) );

	$snap = static function ( $over = array(), $n = array( 110, 100, 90 ), $median = 400000 ) {
		return $over + array(
			'date'    => '2026-12-16',
			'mode'    => 'sold',
			'partial' => false,
			'capped'  => false,
			'summary' => array( 'All' => array( 'median' => $median, 'count' => $n[2], 'ppsf' => 250 ) ),
			'buckets' => array_map( static function ( $c ) {
				return array( 'count' => $c );
			}, $n ),
		);
	};
	$pace = static function () {
		return array( 'name' => 'Washington', 'ratio' => .9 );
	};
	$row  = State_Page::row( $snap(), $pace );
	$is( 'a city\'s line', $row, array( 'date' => '2026-12-16', 'asking' => false, 'median' => 400000, 'ppsf' => 250, 'count' => 90, 'cut' => false, 'n' => array( 110, 100, 90 ), 'level' => 0 ) );
	$is( 'heating up', State_Page::row( $snap( array(), array( 100, 100, 150 ) ), $pace )['level'], 2 );
	$is( 'no state to compare with, no label', State_Page::row( $snap(), static function () {
		return null;
	} )['level'], null );
	$is( 'no price, no line', array( State_Page::row( null, $pace ), State_Page::row( $snap( array(), array( 1, 1, 1 ), 0 ), $pace ) ), array( null, null ) );
	$cut = State_Page::row( $snap( array( 'partial' => true ) ), $pace );
	$is( 'a cut-off count has no trend', array( $cut['cut'], $cut['n'], $cut['level'] ), array( true, array(), null ) );
	$is( 'nor do asking prices', State_Page::row( $snap( array( 'mode' => 'active' ) ), $pace )['level'], null );
	$is( 'counts', array( State_Page::count( 3000, true ), State_Page::count( 516, false ), State_Page::count( 0, false ) ), array( '3,000+', '516', '' ) );

	$city = static function ( $name, $median, $n, $over = array() ) use ( $snap, $pace ) {
		return array( 'name' => $name ) + State_Page::row( $snap( $over, $n, $median ), $pace );
	};
	$rows = array(
		$city( 'Alpha', 300000, array( 100, 100, 90 ) ),
		$city( 'Bravo', 500000, array( 200, 200, 180 ) ),
		$city( 'Charlie', 400000, array( 100, 100, 150 ) ),
		$city( 'Delta', 90000, array( 5, 5, 4 ) ),
		$city( 'Echo', 700000, array( 100, 100, 50 ) ),
	);
	$rows = State_Page::by_count( $rows );
	$is( 'busiest first', array_values( array_column( $rows, 'name' ) ), array( 'Bravo', 'Charlie', 'Alpha', 'Echo', 'Delta' ) );
	$sum = State_Page::summary( $rows );
	$is( 'typical city', $sum['typical'], 400000 );
	$is( 'sales and their change', array( $sum['count'], $sum['change'], $sum['atleast'] ), array( 474, -6, false ) );
	$is( 'four sales don\'t make the lowest city', array( $sum['high']['name'], $sum['low']['name'] ), array( 'Echo', 'Alpha' ) );
	$is( 'up and down', array( array_values( $sum['up'] ), array_values( $sum['down'] ) ), array( array( 'Charlie' ), array( 'Echo' ) ) );
	$is( 'four cities are too few', State_Page::summary( array_slice( $rows, 0, 4 ) ), null );
	$is( 'no cities', State_Page::summary( array() ), null );

	$old   = $city( 'Foxtrot', 1000000, array( 900, 900, 900 ), array( 'date' => '2026-09-01' ) );
	$other = $city( 'Golf', 2000000, array( 0, 0, 800 ), array( 'mode' => 'active' ) );
	$more  = State_Page::summary( array_merge( $rows, array( $old, $other ) ) );
	$is( 'old numbers and asking prices stay out', array( $more['cities'], $more['count'], $more['high']['name'] ), array( 5, 474, 'Echo' ) );
	$big = $city( 'Hotel', 350000, array( 9, 9, 60 ), array( 'capped' => true ) );
	$is( 'a cut-off city leads', array_values( State_Page::by_count( array_merge( $rows, array( $big ) ) ) )[0]['name'], 'Hotel' );
	$with = State_Page::summary( array_merge( $rows, array( $big ) ) );
	$is( 'and makes the total "at least"', array( $with['atleast'], $with['count'] ), array( true, 534 ) );

	$ask = array();
	foreach ( array( 'A', 'B', 'C', 'D', 'E' ) as $i => $name ) {
		$ask[] = $city( $name, 300000 + $i * 1000, array( 0, 0, 40 + $i ), array( 'mode' => 'active' ) );
	}
	$listed = State_Page::summary( $ask );
	$is( 'an asking-price state', array( $listed['asking'], $listed['change'], $listed['up'] ), array( true, null, array() ) );
	$text = implode( ' ', State_Page::questions( 'Texas', $listed, $ask ) );
	$is( 'never says sale price', array( strpos( $text, 'sale price' ), strpos( $text, ' sold ' ), false !== strpos( $text, 'median asking price' ) ), array( false, false, true ) );

	$faq = State_Page::questions( 'Washington', $sum, $rows );
	$is( 'four questions', array_keys( $faq ), array( 'What’s my home worth in Washington?', 'Where are home values highest in Washington?', 'Which Washington cities are heating up?', 'How recent are these numbers?' ) );
	$is( 'highest cities', strpos( $faq['Where are home values highest in Washington?'], 'Echo ($700,000), Bravo ($500,000) and Charlie ($400,000) have the highest median sale prices' ), 0 );
	$is( 'names', array( State_Page::names( array( 'A' ) ), State_Page::names( array( 'A', 'B' ) ), State_Page::names( array( 'A', 'B', 'C', 'D' ) ), State_Page::names( array() ) ), array( 'A', 'A and B', 'A, B and C', '' ) );

	echo "state page: $pass passed, $fail failed\n";
	exit( $fail ? 1 : 0 );
}
