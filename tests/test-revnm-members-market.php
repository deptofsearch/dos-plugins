<?php
/**
 * DoS REVNM Members: the numbers and rules that need no database. Home value, market speed,
 * city names, stored-data cleaning, questions, stages, the home a member wants, CSV cells.
 */

namespace {
	define( 'ABSPATH', __DIR__ );
	define( 'DAY_IN_SECONDS', 86400 );
	function wp_strip_all_tags( $s ) { return strip_tags( $s ); }
	function wp_json_encode( $v ) { return json_encode( $v ); }
	$inc = dirname( __DIR__ ) . '/plugins/dos-revnm-members/includes/';
	foreach ( array( 'market', 'city-data', 'value', 'questions', 'next-home', 'lookup', 'link', 'admin', 'dashboard' ) as $f ) {
		require $inc . "class-$f.php";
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
	$raw  = static function ( $over = array() ) {
		return array_replace_recursive(
			array(
				'reportDate' => '2026-12-20',
				'mode'       => 'sold',
				'summary'    => array(
					'All'          => array( 'countSold' => 92, 'medianSalePrice' => 412000, 'medianPricePerSqFt' => 228, 'soldPerDay' => 3.1 ),
					'singleFamily' => array( 'countSold' => 80, 'medianSalePrice' => 430000, 'medianPricePerSqFt' => 230 ),
					'condoTownhome' => array( 'countSold' => 3, 'medianSalePrice' => 250000, 'medianPricePerSqFt' => 210 ),
				),
			),
			$over
		);
	};
	$snap = City_Data::clean_snapshot( $raw() );
	$row  = static function ( $ago, $zip = '99336', $sqft = 2000, $price = 400000, $days = 40, $type = 's' ) {
		return array( $zip, $type, $sqft, 3, gmdate( 'Y-m-d', strtotime( '2026-12-20 12:00 UTC' ) - $ago * 86400 ), $days, $price, $price );
	};

	// Home value: the range from adjusted sales, and what is kept of an answer.
	$is( 'even weights', Value::quantile( array( array( 300, 1 ), array( 100, 1 ), array( 200, 1 ) ), 0.5 ), 200.0 );
	$is( 'a heavy sale pulls the middle', Value::quantile( array( array( 100, 1 ), array( 200, 8 ), array( 300, 1 ) ), 0.15 ) > 100, true );
	$is( 'past the ends', array( Value::quantile( array( array( 100, 1 ) ), 0.15 ), Value::quantile( array( array( 100, 1 ), array( 200, 1 ) ), 0.99 ) ), array( 100, 200 ) );
	$is( 'close sales still get 10% each way', Value::range( 500000, array( array( 498000, 1 ), array( 500000, 1 ), array( 502000, 1 ) ) ), array( 'low' => 450000, 'high' => 550000 ) );
	$is( 'far ones no more than 20%', Value::range( 500000, array( array( 200000, 1 ), array( 500000, 1 ), array( 900000, 1 ) ) ), array( 'low' => 400000, 'high' => 600000 ) );
	$is( 'no usable weights', Value::range( 1500000, array( array( 1500000, 0 ) ) ), array( 'low' => 1350000, 'high' => 1650000 ) );
	$sale = static function ( $adjusted ) {
		return array( 'zpid' => '9', 'street' => '9 Secret St', 'city' => 'Kennewick', 'dist' => 0.4, 'soldDate' => '2026-10-02', 'price' => 400000, 'beds' => 3, 'baths' => 2, 'sqft' => 2000, 'yearBuilt' => 1990, 'adjusted' => $adjusted, 'weight' => 0.1 );
	};
	$got  = array(
		'found' => true, 'zip' => '99336', 'street' => '120 Example St', 'zestimate' => 1, 'beds' => 3, 'baths' => 2, 'sqft' => 2000, 'built' => 1990, 'lot' => null,
		'cma'   => array(
			'group'    => 'house',
			'estimate' => array( 'low' => 395000, 'mid' => 402000, 'high' => 410000, 'confidence' => 'Low', 'reasons' => array( 'comparable sales vary widely (range is 30% of the midpoint)', array( 1 ), 'some home facts are missing' ) ),
			'comps'    => array( $sale( 390000 ), $sale( 400000 ), $sale( 420000 ), array( 'price' => 'x' ), 'x' ),
			'speed'    => array(
				'label' => 'slow', 'monthsOfSupply' => 7.9, 'soldPerDay' => '<b>', 'inventoryTrend' => 'odd', 'specific' => false, 'basisLabel' => 'homes <i>like this</i>',
				'trend'       => array( 'enough' => true, 'direction' => 'cooling', 'newestPartial' => true, 'buckets' => array( array( 'sales' => 5 ), array( 'sales' => 8 ), array( 'sales' => 1 ) ) ),
				'competition' => array( 'enough' => true, 'count' => 9, 'priceQ1' => 450000, 'priceQ3' => 500000, 'list' => array( array( 'price' => 1, 'street' => '9 Secret St', 'zpid' => '9' ) ) ),
			),
		),
	);
	$v    = Value::clean( $got );
	$is( 'range, middle and count', array( $v['estimate']['low'], $v['estimate']['mid'], $v['estimate']['high'], $v['estimate']['count'] ), array( 360000, 400000, 440000, 3 ) );
	$is( 'reasons, without the other range\'s width', $v['estimate']['reasons'], array( 'comparable sales vary widely', 'some home facts are missing' ) );
	$is( 'no address, listing ID or feed estimate is kept', preg_match( '/secret|example|zpid|zestimate|weight/i', json_encode( $v ) ), 0 );
	$is( 'odd fields are empty', array( $v['speed']['soldPerDay'], $v['speed']['supply'], $v['speed']['basis'], $v['speed']['broad'] ), array( null, '', 'homes like this', true ) );
	$is( 'a drop still filling in is not cooling here either', $v['speed']['trend']['word'], 'steady' );
	$is( 'wide from 25% of the middle', array( Value::wide( array( 'low' => 480000, 'mid' => 580000, 'high' => 675000 ) ), Value::wide( array( 'low' => 450000, 'mid' => 500000, 'high' => 550000 ) ), Value::wide( null ) ), array( true, false, false ) );
	$is( 'below the asking prices', Value::placing( $v ), 'below' );
	$got['cma']['comps'] = array_slice( $got['cma']['comps'], 0, 2 );
	$v                   = Value::clean( $got );
	$is( 'two sales are not a range', array( $v['estimate'], $v['comps'], Value::placing( $v ) ), array( null, array(), '' ) );
	$is( 'nothing back', Value::clean( array( 'cma' => null ) )['estimate'], null );
	$is( 'only 15 sales kept', count( Value::clean( array( 'cma' => array( 'estimate' => array( 'mid' => 400000 ), 'comps' => array_fill( 0, 40, $sale( 400000 ) ) ) ) )['comps'] ), 15 );

	// Non-disclosure states: asking prices, and no claims about sales.
	$ask = City_Data::clean_snapshot( $raw( array( 'mode' => 'active' ) ) );
	$is( 'active mode never says sold or sales', preg_match( '/\b(sold|sales?)\b/i', Market::sentence( $ask, 'Boise' ) ), 0 );
	$is( 'active mode says asking', false !== strpos( Market::sentence( $ask, 'Boise' ), 'median asking price' ), true );
	$is( 'active mode has no speed', Market::speed( $ask, array_fill( 0, 30, $row( 5 ) ), 'Boise', '2026-12-24' ), null );

	// Speed.
	$rows = array_merge( array_fill( 0, 10, $row( 75, '99336', 2000, 400000, 60 ) ), array_fill( 0, 9, $row( 45, '99336', 2000, 400000, 55 ) ), array_fill( 0, 5, $row( 10, '99336', 2000, 400000, 60 ) ) );
	$s    = Market::speed( $snap, $rows, 'Kennewick', '2026-12-24' );
	$is( 'windows oldest first', $s['counts'], array( 10, 9, 5 ) );
	$is( 'fourteen sales have no direction', array( $s['heat'], $s['filling'] ), array( null, true ) );
	$wa    = array( 'name' => 'Washington', 'ratio' => 0.9 );
	$level = static function ( $before, $now, $state ) {
		$h = Market::heat( $before, $now, $state )['heat'];
		return $h ? $h['level'] : null;
	};
	$is( 'falling with the state is steady', $level( 1000, 900, $wa ), 0 );
	$is( 'levels', array( $level( 1000, 700, $wa ), $level( 1000, 820, $wa ), $level( 1000, 1000, $wa ), $level( 1000, 1100, $wa ) ), array( -2, -1, 1, 2 ) );
	$is( 'the same drop in a small city is chance', array( $level( 50, 35, $wa ), $level( 1000, 700, $wa ) ), array( 0, -2 ) );
	$is( 'too few, or no state to compare with', array( $level( 14, 15, $wa ), $level( 1000, 700, null ), $level( 0, 40, $wa ) ), array( null, null, null ) );
	$is( 'said plainly', Market::heat( 6000, 5100, $wa )['text'], 'Sales are down 15% from the 30 days before. Across the rest of Washington, they fell 10%.' );
	$is( 'why a gap can be steady', Market::heat( 100, 80, $wa )['text'], 'Sales are down 20% from the 30 days before. Across the rest of Washington, they fell 10%. That difference is within the normal ups and downs for this many sales.' );
	$is( 'level', Market::heat( 600, 600, array( 'name' => 'Ohio', 'ratio' => 1.0 ) )['text'], 'Sales are level with the 30 days before. Across the rest of Ohio, they held level.' );
	$peers = array();
	for ( $i = 1; $i <= 6; $i++ ) {
		$peers[] = array( $i, '2026-12-18', 100, 80 );
	}
	$is( 'the state leaves the city itself out', City_Data::ratio( array_merge( $peers, array( array( 9, '2026-12-24', 1000, 100 ) ) ), 9, '2026-12-24' ), 0.8 );
	$is( 'old numbers are another season', City_Data::ratio( $peers, 9, '2027-01-04' ), null );
	$is( 'four cities are not a state', City_Data::ratio( array_slice( $peers, 0, 4 ), 9, '2026-12-24' ), null );
	$is( 'rates', array( Market::rate( 2.73 ), Market::rate( 1.0 ), Market::rate( 0.5 ), Market::rate( 0.1 ) ), array( '2.7 homes sold a day', '1 home sold a day', '3.5 homes sold a week', '1 home sold every 10 days' ) );
	$is( 'cut-off pulls give no trend', Market::speed( array( 'capped' => true ) + $snap, $rows, 'K', '2026-12-24' ), null );
	$is( 'too few sales', Market::speed( $snap, array( $row( 1 ) ), 'K', '2026-12-24' )['heat'], null );
	$is( 'more sales but slower is mixed', Market::trend( array( 10, 10, 20 ), array( 30, 30, 60 ), false ), 'mixed' );
	$is( 'faster closings alone is rising', Market::trend( array( 10, 10, 10 ), array( 60, 50, 40 ), false ), 'rising' );

	// Wording.
	$is( 'possessive', 0 === strpos( Market::sentence( $snap, 'Dallas' ), "Dallas' median" ), true );

	// City pages.
	$is( 'city with a period', City_Data::parse( 'St. Paul MN Home Values: What&#8217;s My Home Worth', 'st-paul-mn' ), array( 'city' => 'St. Paul', 'state' => 'MN' ) );
	$is( 'About Me is not in Maine', City_Data::parse( 'About Me', 'about-me' ), null );
	$is( 'slug must end in a state', City_Data::parse( 'Kennewick WA Home Values', 'kennewick' ), null );

	// Stored data.
	$is( 'snapshot needs a real date', City_Data::clean_snapshot( $raw( array( 'reportDate' => '2026-02-30' ) ) ), null );
	$h = City_Data::merge_history( array( array( 'month' => '2026-10', 'median' => 1, 'ppsf' => 1, 'count' => 1 ) ), array( array( 'month' => '2026-10', 'medianSalePrice' => 5 ), array( 'month' => '2026-09', 'medianSalePrice' => 4 ), array( 'month' => '2026-13', 'medianSalePrice' => 9 ) ) );
	$is( 'history merges by month, in order', array_column( $h, 'median', 'month' ), array( '2026-09' => 4, '2026-10' => 5 ) );
	$is( 'rows are cleaned', City_Data::clean_rows( array( array( '9933x', 'z', '1,2', -1, '2026-12-01T00:00:00Z', 4, 5, 6 ), array( '99336', 's', 1, 1, 'soon', 1, 1, 1 ), 'x' ) ), array( array( '', 'o', 0, 0, '2026-12-01', 4, 5, 6 ) ) );

	// What the feed cut off or got wrong stays out.
	$zip = static function ( $name, $price, $count = 9 ) {
		return array( 'zip' => $name, 'count' => $count, 'medianPrice' => $price, 'medianPpsf' => 230, 'medianSqft' => 1800 );
	};
	$c = City_Data::clean_snapshot( $raw( array( 'zips' => array( $zip( '99336', 400000 ), $zip( '93560', 85000 ), $zip( '99337', 410000, 4 ), $zip( '<b>', 400000 ) ), 'beds' => array( array( 'beds' => '5+', 'count' => 7, 'medianPrice' => 600000 ) ) ) ) );
	$is( 'only ZIPs with a price that fits', array_column( $c['zips'], 'name' ), array( '99336' ) );
	$is( 'bedrooms', $c['beds'], array( array( 'name' => '5+', 'count' => 7, 'median' => 600000, 'ppsf' => 0, 'sqft' => 0 ) ) );
	$is( 'at most 12 ZIPs', count( City_Data::clean_snapshot( $raw( array( 'zips' => array_fill( 0, 30, $zip( '99336', 400000 ) ) ) ) )['zips'] ), 12 );
	$is( 'without the new fields', array( $snap['zips'], $snap['beds'], $snap['partial'] ), array( array(), array(), false ) );
	$partial = static function ( $over ) use ( $raw ) {
		return City_Data::clean_snapshot( $raw( $over ) )['partial'];
	};
	$is( 'cut off inside 30 days', array( $partial( array( 'coverageStart' => '2026-11-30' ) ), $partial( array( 'coverageStart' => '2026-11-20' ) ) ), array( true, false ) );
	$is( 'a full page of homes for sale', array( $partial( array( 'mode' => 'active', 'listings' => 3000 ) ), $partial( array( 'mode' => 'active', 'listings' => 300 ) ), $partial( array( 'listings' => 3000 ) ) ), array( true, false, false ) );
	$is( 'no change for a cut-off count', Market::change( array( 'partial' => true, 'summary' => array( 'All' => array( 'count' => 5 ) ), 'prev' => array( 'All' => array( 'count' => 9 ) ) ), 'count' ), null );
	$month = static function ( $m, $price, $source = 'pull' ) {
		return array( 'month' => $m, 'medianSalePrice' => $price, 'source' => $source );
	};
	$kept = City_Data::whole_months( array( $month( '2026-09', 400000, 'archive' ), $month( '2026-10', 400000 ), $month( '2026-11', 850 ), $month( '2026-12', 410000 ) ), $snap, '2026-10-17' );
	$is( 'part months and token prices are left out', array_column( $kept, 'month' ), array( '2026-09', '2026-12' ) );

	// Speed by price range.
	$group = static function ( $lo, $hi, $counts, $days = 40 ) {
		$b = array();
		foreach ( $counts as $n ) {
			$b[] = array( 'count' => $n, 'medianDays' => $days );
		}
		return array( 'lo' => $lo, 'hi' => $hi, 'count' => array_sum( $counts ), 'ppsf' => 230, 'medianDays' => $days, 'buckets' => $b );
	};
	$prices = array( 'days' => 90, 'all' => $group( 0, null, array( 20, 20, 30 ) ), 'ranges' => array( $group( 0, 350000, array( 10, 12, 20 ) ), $group( 350000, 450000, array( 1, 2, 1 ) ), $group( 450000, 2000000, array( 2, 2, 2 ) ), $group( 2000000, null, array( 0, 0, 0 ) ) ) );
	$c      = City_Data::clean_snapshot( $raw( array( 'prices' => $prices ) ) );
	$r      = Market::ranges( $c, 'Kennewick', '2026-12-24', $wa );
	$is( 'range names, without an empty top one', array_column( $r['groups'], 'name' ), array( 'All prices', '$0 to $350,000', '$350,000 to $450,000', '$450,000 to $2,000,000' ) );
	$is( 'pace over 90 days', $r['groups'][1]['perDay'], 0.467 );
$two    = City_Data::settle( array( 'mode' => 'sold', 'summary' => array( 'All' => array( 'count' => 516, 'perDay' => 17.2 ) ), 'prices' => array( 'all' => array( 'buckets' => array( array( 690, 0 ), array( 607, 0 ), array( 515, 0 ) ) ) ) ) );
$is( 'one count of the last 30 days', $two['summary']['All'], array( 'count' => 515, 'perDay' => 17.17 ) );
$is( 'no ranges, no change', City_Data::settle( array( 'mode' => 'sold', 'summary' => 1, 'prices' => null ) ), array( 'mode' => 'sold', 'summary' => 1, 'prices' => null ) );
$is( 'no snapshot', City_Data::settle( null ), null );
	$is( 'a busy range has a direction', $r['groups'][1]['speed']['heat']['level'], 2 );
	$is( 'four sales show only the count', array_slice( $r['groups'][2], 1 ), array( 'count' => 4, 'few' => true, 'perDay' => 0, 'days' => 0, 'ppsf' => 0, 'speed' => null ) );
	$is( 'six sales have a pace, no direction and no days', array( $r['groups'][3]['perDay'], $r['groups'][3]['days'], $r['groups'][3]['speed']['heat'] ), array( 0.067, 0, null ) );
	$is( 'no ranges for a cut-off city', Market::ranges( array( 'partial' => true ) + $c, 'K', '2026-12-24' ), null );
	$is( 'no ranges sent', array( $snap['prices'], Market::ranges( $snap, 'K', '2026-12-24' ) ), array( null, null ) );
	$prices['all']['count'] = 'x';
	$is( 'broken ranges are not kept', City_Data::clean_snapshot( $raw( array( 'prices' => $prices ) ) )['prices'], null );

	// Questions.
	$now = 1800000000;
	$fit = static function ( $answers, $homes = array(), $wants = false ) {
		return Questions::fitting( array_map( static function ( $a ) { return array( 'a' => $a ); }, $answers ), $homes, array(), $wants );
	};
	$is( 'someone new is asked two things', $fit( array() ), array( 'intent', 'own' ) );
	$is( 'a buyer is not asked about selling', array_intersect( $fit( array( 'intent' => 'buy', 'own' => 'rent' ) ), array( 'plans', 'timeline', 'priority', 'rebuy', 'updates', 'sell_first' ) ), array() );
	$is( 'describing a home brings the buying questions', in_array( 'move_when', $fit( array(), array(), true ), true ), true );
	$is( 'owners are not asked if it is their first', in_array( 'first', $fit( array( 'intent' => 'buy', 'own' => 'own' ) ), true ), false );
	$groups = array_unique( array_column( Questions::all(), 'group' ) );
	$is( 'every question is in a group that shows', array_diff( $groups, array_keys( Questions::GROUPS ) ), array() );
	$is( 'own first', Questions::next( array(), array( 'own', 'plans' ), $now, $now ), 'own' );
	$is( 'a skip waits 60 days', Questions::next( array( 'own' => array( 's' => 1, 'st' => $now - 59 * 86400 ) ), array( 'own' ), $now, $now ), null );
	$is( 'then comes back once', Questions::next( array( 'own' => array( 's' => 1, 'st' => $now - 61 * 86400 ) ), array( 'own' ), $now, $now ), 'own' );
	$is( 'two skips end it', Questions::next( array( 'own' => array( 's' => 2, 'st' => 0 ) ), array( 'own' ), $now, $now ), null );
	$is( 'renters are not asked about selling', in_array( 'plans', Questions::fitting( array( 'own' => array( 'a' => 'rent' ) ), array( 'home' ), array() ), true ), false );
	$text = strtolower( json_encode( Questions::all() ) );
	$is( 'nothing about protected classes', preg_match( '/\b(family|famil|child|kids|ages?\b|aged|race|religio|church|marri|disab|gender|sex|national)/', $text ), 0 );

	// My next home: what is kept, how it reads, and what one city's answer says.
	$home = Next_Home::clean( array( 'min' => 600000, 'max' => '450000', 'sqft_min' => 1812, 'sqft_max' => 'x', 'type' => array( 'condo', 'house', 'castle' ), 'beds' => 3, 'baths' => '9', 'built' => '2000', 'lot' => array(), 'must' => array( 'ac', 'garage', 'basement', 'hide55plus', 1 ) ) );
	$is( 'swapped prices, odd sizes and unknown details', $home, array( 'min' => 450000, 'max' => 600000, 'sqft_min' => 1800, 'sqft_max' => 0, 'type' => array( 'house', 'condo' ), 'beds' => '3', 'baths' => '', 'built' => '2000', 'lot' => '', 'must' => array( 'garage', 'ac' ) ) );
	$is( 'its price in words', array( Next_Home::budget( $home ), Next_Home::budget( array( 'min' => 0 ) + $home ), Next_Home::budget( array( 'max' => 0 ) + $home ), Next_Home::budget( Next_Home::clean( array() ) ) ), array( '$450,000 to $600,000', 'Up to $600,000', 'From $450,000', '' ) );
	$is( 'its details in words', Next_Home::details( $home ), array( 'House or Condo', '3 or more beds', '1,800 or more sq ft', 'Built 2000 or later', 'Garage', 'A/C' ) );
	$is( 'nothing filled in', Next_Home::details( Next_Home::clean( array() ) ), array( 'Any home type' ) );
	$is( 'a new price needs no new search', Next_Home::key( 7, $home ), Next_Home::key( '7', array( 'min' => 0, 'max' => 900000 ) + $home ) );
	$is( 'a new detail or city does', count( array_unique( array( Next_Home::key( 7, $home ), Next_Home::key( 8, $home ), Next_Home::key( 7, array( 'beds' => '4' ) + $home ) ) ) ), 3 );
	$is( 'no detail about age is offered', preg_match( '/55|senior|\\bage/i', json_encode( array( Next_Home::MUST, Next_Home::TYPES ) ) ), 0 );

	$steps = range( 300000, 700000, 20000 );
	$is( 'share under a price', array( Next_Home::under( $steps, 299999 ), Next_Home::under( $steps, 500000 ), Next_Home::under( $steps, 510000 ), Next_Home::under( $steps, 700000 ) ), array( 0, 50, 53, 100 ) );
	$is( 'equal steps do not divide by zero', Next_Home::under( array_merge( array_fill( 0, 11, 400000 ), array_fill( 0, 10, 500000 ) ), 400000 ), 50 );
	$sent = array(
		'found' => true,
		'sold'  => array( 'count' => 90, 'priced' => 88, 'steps' => $steps, 'ppsf' => 250, 'counts' => array( 35, 30, 25 ), 'days' => 0, 'street' => '9 Secret St' ),
		'sale'  => array( 'count' => 60, 'priced' => 60, 'steps' => array_map( static function ( $v ) { return $v + 50000; }, $steps ), 'ppsf' => 270, 'days' => 41 ),
	);
	$c    = Next_Home::card( Next_Home::clean_answer( $sent ), $home );
	$is( 'sold prices', array( $c['asking'], $c['low'], $c['median'], $c['high'], $c['from'], $c['under'], $c['buys'] ), array( false, 400000, 500000, 600000, 88, 75, 2400 ) );
	$is( 'speed and supply', array( $c['perDay'], $c['months'], $c['label'], $c['saleDays'], $c['counts'] ), array( 1.0, 2.0, 'fast', 41, array( 35, 30, 25 ) ) );
	$is( 'no top price, no share under it', Next_Home::card( Next_Home::clean_answer( $sent ), array( 'max' => 0 ) + $home )['under'], null );
	$sent['sold']['steps'] = array();
	$c                     = Next_Home::card( Next_Home::clean_answer( $sent ), $home );
	$is( 'no sale prices: asking prices, and it says so', array( $c['asking'], $c['median'], $c['from'] ), array( true, 550000, 60 ) );
	$none = array( 'count' => 0, 'priced' => 0, 'steps' => array(), 'ppsf' => 0, 'days' => 0, 'counts' => array() );
	$c    = Next_Home::card( Next_Home::clean_answer( array( 'found' => true, 'sold' => array( 'count' => 2 ) + $none, 'sale' => $none ) ), $home );
	$is( 'two sales are not a price or a speed', array( $c['median'], $c['perDay'], $c['label'], $c['counts'] ), array( 0, 0, '', array() ) );
	$is( 'a broken answer is no answer', array( Next_Home::clean_answer( null ), Next_Home::clean_answer( array( 'found' => true, 'sold' => $none ) ), Next_Home::clean_answer( array( 'message' => 'x' ) ) ), array( null, null, null ) );
	$is( 'nothing but the numbers is kept', false === strpos( json_encode( Next_Home::clean_answer( $sent ) ), 'Secret' ), true );

	// The homes for sale: what is kept, and which fit.
	$sale  = static function ( $id, $price, $over = array() ) {
		return $over + array( 'id' => $id, 'price' => $price, 'street' => '<b>1 Example St</b>', 'zip' => '99336', 'beds' => 3, 'baths' => 2.5, 'sqft' => 1900, 'built' => 1998, 'listed' => 1000 + $id, 'broker' => 'Example Realty', 'zestimate' => 5, 'photo' => 'x.jpg' );
	};
	$homes = Next_Home::clean_homes( array( 'sale' => array( 'homes' => array( $sale( 1, 500000 ), $sale( 2, 0 ), 'x', $sale( 3, 600000, array( 'street' => null, 'beds' => 'x' ) ), $sale( 4, 610000 ) ) ) ) );
	$is( 'homes without a price or broken ones are left out', array_column( $homes, 'id' ), array( 1, 3, 4 ) );
	$is( 'plain text, no photo and no feed estimate', array( $homes[0]['street'], $homes[1]['street'], $homes[1]['beds'], preg_match( '/zestimate|photo/', json_encode( $homes ) ) ), array( '1 Example St', '', 0, 0 ) );
	$g = Next_Home::gallery( $homes, $home, 1000 + 3 * 86400 );
	$is( 'only the price range, newest first', array( $g['count'], array_column( $g['list'], 'price' ), $g['list'][0]['days'] ), array( 2, array( 600000, 500000 ), 2 ) );
	$is( 'each links to its own page', $g['list'][1]['url'], 'https://www.zillow.com/homedetails/1_zpid/' );
	$is( 'no price range: all of them', Next_Home::gallery( $homes, Next_Home::clean( array() ), 5000 )['count'], 3 );
	$many = Next_Home::gallery( array_fill( 0, 60, $homes[0] ), $home, 5000 );
	$is( 'a long list is counted whole and sent in part', array( $many['count'], count( $many['list'] ) ), array( 60, 24 ) );
	// The poster on each card: the kind of home, and for a house its age. Never a guess at the kind.
	$art = static function ( $over, $wish = array() ) use ( $sale ) {
		$list = Next_Home::clean_homes( array( 'sale' => array( 'homes' => array_map( static function ( $o ) use ( $sale ) { return $sale( 9, 500000, $o ); }, $over ) ) ) );
		return array_column( Next_Home::gallery( $list, Next_Home::clean( $wish ), 5000 )['list'], 'poster' );
	};
	$is( 'a house by its age', $art( array( array( 'type' => 'house', 'built' => 1920 ), array( 'type' => 'house', 'built' => 1946 ), array( 'type' => 'house', 'built' => 2009 ), array( 'type' => 'house', 'built' => 2010 ) ) ), array( 'house-classic-1', 'house-midcentury-1', 'house-suburban-1', 'house-new-1' ) );
	$is( 'the drawings take turns', $art( array_fill( 0, 3, array( 'type' => 'condo' ) ) ), array( 'condo-1', 'condo-2', 'condo-1' ) );
	$is( 'no type: the one asked for, or no poster', array( $art( array( array( 'type' => 'boat' ) ), array( 'type' => array( 'townhome' ) ) ), $art( array( array() ), array( 'type' => array( 'house', 'condo' ) ) ) ), array( array( 'townhome-1' ), array( '' ) ) );
	$missing = array();
	foreach ( Next_Home::POSTERS as $kind => $n ) {
		for ( $i = 1; $i <= $n; $i++ ) {
			if ( ! is_file( __DIR__ . "/../plugins/dos-revnm-members/assets/posters/$kind-$i.webp" ) ) {
				$missing[] = "$kind-$i";
			}
		}
	}
	$is( 'every poster is in the plugin', $missing, array() );
	$is( 'no homes in the answer', Next_Home::clean_homes( array( 'found' => true ) ), array() );

	// Stages and CSV.
	$is( 'likely seller', Questions::stage( array( 'plans' => array( 'a' => 'soon' ) ), array( 'home' ), array(), 0 ), 'Likely seller' );
	$is( 'staying put is not a seller, however often they look', Questions::stage( array( 'plans' => array( 'a' => 'stay' ) ), array( 'home' ), array(), 9 ), 'Owner' );
	$is( 'formula cells are quoted', array( Admin::cell( '=1+1' ), Admin::cell( '-3' ), Admin::cell( 'Oak' ) ), array( "'=1+1", "'-3", 'Oak' ) );

	// Adding a home by address: the record that comes back has to be the home that was asked for.
	$ask = static function ( $over = array() ) {
		return $over + array( 'street' => '120 Example St', 'unit' => '', 'zip' => '99336' );
	};
	$rec = static function ( $over = array() ) {
		return $over + array( 'found' => true, 'street' => '120 Example St', 'zip' => '99336', 'homeType' => 'SINGLE_FAMILY', 'sqft' => 1850, 'beds' => 3, 'baths' => 2.5, 'built' => 1998 );
	};
	$is( 'units are compared without their words', array( Lookup::unit_key( 'Apt. 4-B' ), Lookup::unit_key( '#4b' ), Lookup::unit_key( 'Unit 4 B' ), Lookup::unit_key( '' ) ), array( '4B', '4B', '4B', '' ) );
	$is( 'unit read from the street', array( Lookup::unit_in( '120 Example St UNIT 15' ), Lookup::unit_in( '120 Example St # 4B' ), Lookup::unit_in( '120 Example St APT A' ), Lookup::unit_in( '120 Lotus Ave' ) ), array( '15', '4B', 'A', '' ) );
	$is( 'same home', Lookup::mismatch( $ask(), $rec() ), '' );
	$is( 'same unit', Lookup::mismatch( $ask( array( 'unit' => '15' ) ), $rec( array( 'street' => '120 Example St APT 15' ) ) ), '' );
	$is( 'other unit', Lookup::mismatch( $ask( array( 'unit' => '15' ) ), $rec( array( 'street' => '120 Example St APT 16' ) ) ), 'unit' );
	$is( 'unit left out', Lookup::mismatch( $ask(), $rec( array( 'street' => '120 Example St APT 16' ) ) ), 'unit' );
	$is( 'whole building', Lookup::mismatch( $ask(), $rec( array( 'homeType' => 'APARTMENT' ) ) ), 'unit' );
	$is( 'other ZIP', Lookup::mismatch( $ask(), $rec( array( 'zip' => '99337' ) ) ), 'none' );
	$is( 'other house number', Lookup::mismatch( $ask(), $rec( array( 'street' => '122 Example St' ) ) ), 'none' );
	$is( 'no record', Lookup::mismatch( $ask(), array( 'found' => false ) ), 'none' );
	$is( 'no ZIP in the link: the state has to match', array( Lookup::mismatch( $ask( array( 'zip' => '', 'state' => 'WA' ) ), $rec( array( 'state' => 'WA' ) ) ), Lookup::mismatch( $ask( array( 'zip' => '', 'state' => 'OR' ) ), $rec( array( 'state' => 'WA' ) ) ) ), array( '', 'none' ) );
	$is( 'facts', Lookup::facts( $rec() ), array( 'type' => 'house', 'sqft' => 1850, 'beds' => 3, 'baths' => 2.5, 'built' => 1998, 'zip' => '99336' ) );
	$is( 'odd facts are left empty', Lookup::facts( $rec( array( 'homeType' => 'TOWNHOUSE', 'sqft' => 12, 'beds' => null, 'baths' => 90, 'built' => 0 ) ) ), array( 'type' => 'condo', 'sqft' => 0, 'beds' => 0, 'baths' => 0.0, 'built' => 0, 'zip' => '99336' ) );
	$is( 'manufactured gets a note', '' !== Lookup::note( $rec( array( 'homeType' => 'MANUFACTURED' ) ) ), true );
	$is( '5 lookups a day', array( Lookup::over( array_fill( 0, 4, 1000000 ), 1000100 ), '' !== Lookup::over( array_fill( 0, 5, 1000000 ), 1000100 ), Lookup::over( array_fill( 0, 5, 1000000 ), 1000001 + 86400 ) ), array( '', true, '' ) );
	$is( '20 lookups in 30 days', '' !== Lookup::over( array_fill( 0, 20, 1000000 ), 1000001 + 86400 ), true );
	$is( 'the feed\'s estimate is never read', 0, preg_match( '/zestimate/i', file_get_contents( dirname( __DIR__ ) . '/plugins/dos-revnm-members/includes/class-lookup.php' ) ) );

	// Listing links and typed addresses.
	$url = static function ( $u ) {
		$a = Link::from_url( $u );
		return $a ? ( $a['zpid'] ? $a['zpid'] : $a['address'] ) . ( $a['unit'] ? ' [' . $a['unit'] . ']' : '' ) : null;
	};
	foreach ( array(
		'https://www.zillow.com/homedetails/120-Example-St-Kennewick-WA-99336/23456789_zpid/?utm_source=x' => '23456789',
		'https://www.zillow.com/homedetails/23456789_zpid/' => '23456789',
		'https://zillow.com.evil.example/homedetails/23456789_zpid/' => null,
		'https://www.redfin.com/WA/Kennewick/120-Example-St-99336/home/12345678' => '120 Example St, Kennewick, WA 99336',
		'https://www.redfin.com/WA/Seattle/500-Condo-Way-98101/unit-4B/home/123456' => '500 Condo Way unit 4B, Seattle, WA 98101 [4B]',
		'https://www.homes.com/property/120-example-st-kennewick-wa/abc12de3f4g5h/' => '120 example st kennewick, WA',
		'https://www.homes.com/property/500-condo-way-seattle-wa-unit-4b/abc12de3f4g5h/' => '500 condo way seattle UNIT 4b, WA [4b]',
		'https://www.realtor.com/realestateandhomes-detail/120-Example-St_Kennewick_WA_99336_M12345-67890' => '120 Example St Kennewick, WA 99336',
		'https://www.trulia.com/home/120-example-st-kennewick-wa-99336-12345678' => '120 example st kennewick, WA 99336',
		'https://www.remax.com/wa/kennewick/home-details/120-example-st-kennewick-wa-99336/4405/M00000/296' => '120 example st kennewick, WA 99336',
		'https://www.coldwellbanker.com/wa/kennewick/120-example-st/lid-P008000' => '120 example st, kennewick, WA',
		'https://local.example/property/163-297977-120-example-kennewick-WA-99336' => '120 example kennewick, WA 99336',
		'https://local.example/property-search/detail/479/293040/120-example-st-kennewick-wa-99336/' => '120 example st kennewick, WA 99336',
		'https://local.example/homes/120-Example-St/Kennewick/WA/99336/' => '120 Example St Kennewick, WA 99336',
		'https://local.example/listing/293040' => null,
		'https://www.redfin.com/city/9148/WA/Kennewick' => null,
		'https://www.zillow.com/kennewick-wa-99336/' => null,
	) as $u => $want ) {
		$is( $u, $url( $u ), $want );
	}
	$text = static function ( $t ) {
		$a = Link::from_text( $t );
		return $a ? $a['address'] . ( $a['unit'] ? ' [' . $a['unit'] . ']' : '' ) : null;
	};
	$is( 'typed in full', $text( '120 E. 1st Ave, Kennewick, wa 99336' ), '120 E 1st Ave Kennewick, WA 99336' );
	$is( 'typed with a unit', $text( '500 Condo Way #4B, Seattle, WA 98101-1234' ), '500 Condo Way unit 4B Seattle, WA 98101 [4B]' );
	$is( 'no state, no address', array( $text( '120 Example St' ), $text( 'Kennewick WA 99336' ), $text( '' ) ), array( null, null, null ) );
	$page = static function ( $h ) {
		$a = Link::from_html( $h );
		return $a ? $a['address'] : null;
	};
	$ld = static function ( $d ) {
		return '<script type="application/ld+json">' . json_encode( $d ) . '</script>';
	};
	$at = static function ( $s ) {
		return array( 'streetAddress' => $s, 'addressLocality' => 'Kennewick', 'addressRegion' => 'Washington', 'postalCode' => '99336' );
	};
	$is( 'structured data, not the brokerage\'s office', $page( $ld( array( '@graph' => array( array( '@type' => 'RealEstateAgent', 'address' => $at( '9 Office Rd' ) ), array( '@type' => 'SingleFamilyResidence', 'address' => $at( '120 Example St' ) ) ) ) ) ), '120 Example St Kennewick, WA 99336' );
	$is( 'title', $page( '<title>3 bed 2 bath home at 120 Example St, Kennewick, WA 99336 - MLS# 294856</title>' ), '120 Example St Kennewick, WA 99336' );
	$is( 'og:title', $page( '<title>Listing</title><meta content="120 Example St, Kennewick, WA 99336 | Homes" property="og:title">' ), '120 Example St Kennewick, WA 99336' );
	$is( 'a page without an address', $page( '<title>Homes for sale</title><p>120 Example St, Kennewick, WA 99336</p>' ), null );
	$is( 'public servers only', array_map( static function ( $ip ) {
		return Link::is_public( array( '93.184.216.34', $ip ) );
	}, array( '8.8.8.8', '127.0.0.1', '10.0.0.5', '172.16.0.1', '192.168.1.1', '169.254.169.254', '100.64.0.1', '0.0.0.0', '224.0.0.1', '::1' ) ), array( true, false, false, false, false, false, false, false, false, false ) );
	$is( 'an unknown host is not public', Link::is_public( array() ), false );
	$is( 'news titles lose the branding after a bar', array_map( array( 'REVNM_Members\\Dashboard', 'headline' ), array(
		'Area News: Supply Tops 5 Months and Rates Hold – Sam Example | The Example Team',
		'Building permits rise again - what buyers should know',
		'Permits | Example Herald',
	) ), array( 'Area News: Supply Tops 5 Months and Rates Hold', 'Building permits rise again - what buyers should know', 'Permits | Example Herald' ) );

	// The city page box: what changed in a followed city.
	$moved = static function ( $was, $now, $more = array() ) {
		return Dashboard::moved( $more + array( 'mode' => 'sold', 'summary' => array( 'All' => array( 'median' => $now ) ), 'prev' => array( 'date' => '2026-12-16', 'All' => array( 'median' => $was ) ) ), 'Kennewick' );
	};
	$is( 'down', $moved( 435000, 431000 ), 'Kennewick’s median sale price is down 1% since Dec 16.' );
	$is( 'up, asking', $moved( 400000, 420000, array( 'mode' => 'active' ) ), 'Kennewick’s median asking price is up 5% since Dec 16.' );
	$is( 'level', $moved( 431000, 431200 ), 'Kennewick’s median sale price is about the same since Dec 16.' );
	$is( 'nothing to compare', array( $moved( 0, 431000 ), $moved( 435000, 431000, array( 'partial' => true ) ), Dashboard::moved( null, 'Kennewick' ) ), array( '', '', '' ) );

	echo "$pass passed, $fail failed\n";
	exit( $fail > 0 ? 1 : 0 );
}
