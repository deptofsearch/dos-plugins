<?php
/**
 * FSBO Core 0.35.0 "Your competition": the pure parts of the weekly ZIP watch. Cleaning posted rows (no
 * address, photo or link survives), price-cut detection, "like yours", the facts-only view, and the email.
 */

namespace {
	define( 'ABSPATH', __DIR__ );
	define( 'DAY_IN_SECONDS', 86400 );
	define( 'WEEK_IN_SECONDS', 604800 );
	define( 'MINUTE_IN_SECONDS', 60 );

	$GLOBALS['pass'] = 0;
	$GLOBALS['fail'] = 0;
	function check( $label, $ok ) {
		echo ( $ok ? '  PASS  ' : '  FAIL  ' ) . $label . "\n";
		$GLOBALS[ $ok ? 'pass' : 'fail' ]++;
	}
}

namespace FSBO {
	require dirname( __DIR__ ) . '/plugins/dos-fsbo-core/includes/class-competition.php';

	echo "--- zips and weeks ---\n";
	check( 'zip cleaned', '91342' === Competition::clean_zip( ' 91342-1234' ) && '' === Competition::clean_zip( '913' ) );
	check( 'week starts Monday', '2026-12-21' === Competition::week_of( strtotime( '2026-12-24 15:00:00 UTC' ) ) && '2026-12-21' === Competition::week_of( strtotime( '2026-12-21 00:00:01 UTC' ) ) );

	echo "--- cleaning a posted row ---\n";
	$row = Competition::clean_row( array( 'zpid' => '19876543', 'price' => '725000', 'beds' => 3, 'baths' => 2.25, 'sqft' => 1450, 'ptype' => 'SINGLE_FAMILY', 'byOwner' => true, 'listedAt' => '2026-11-30T08:00:00Z', 'street' => '1 Secret St', 'photo' => 'https://x/y.jpg', 'url' => 'https://zillow.com/x' ) );
	check( 'keeps the facts', $row && 3 === $row['beds'] && 2.5 === $row['baths'] && 1450 === $row['sqft'] && 725000 === $row['price'] && 1 === $row['by_owner'] && '2026-11-30' === $row['listed_at'] && 'single_family' === $row['ptype'] );
	check( 'drops street, photo and link', ! isset( $row['street'] ) && ! isset( $row['photo'] ) && ! isset( $row['url'] ) );
	check( 'no zpid or no price is skipped', null === Competition::clean_row( array( 'price' => 500000 ) ) && null === Competition::clean_row( array( 'zpid' => '1', 'price' => 0 ) ) );
	$sparse = Competition::clean_row( array( 'zpid' => '5', 'price' => 400000, 'beds' => '', 'sqft' => -3, 'listedAt' => 'soon' ) );
	check( 'missing facts are null', null === $sparse['beds'] && null === $sparse['sqft'] && null === $sparse['listed_at'] && 0 === $sparse['by_owner'] );

	echo "--- price cuts ---\n";
	$old  = (object) array( 'price' => 800000, 'cuts' => 0 );
	$cut  = Competition::changes( $old, array_merge( $row, array( 'price' => 776000 ) ), '2026-12-21 10:00:00' );
	check( 'a lower price is a cut', 1 === $cut['cuts'] && 3.0 === $cut['last_cut_pct'] && '2026-12-21 10:00:00' === $cut['last_cut_at'] && 776000 === $cut['price'] );
	$up = Competition::changes( $old, array_merge( $row, array( 'price' => 820000 ) ), '2026-12-21 10:00:00' );
	check( 'a higher price is not', ! isset( $up['cuts'] ) && 820000 === $up['price'] && null === $up['gone_at'] );

	echo "--- like yours ---\n";
	$mine = array( 'ptype' => 'single_family', 'beds' => 3, 'sqft' => 1500 );
	check( 'same kind, close beds and size', Competition::is_similar( array( 'ptype' => 'single_family', 'beds' => 4, 'sqft' => 1800 ), $mine ) );
	check( 'condo vs house is not', ! Competition::is_similar( array( 'ptype' => 'condo', 'beds' => 3, 'sqft' => 1500 ), $mine ) );
	check( 'two beds off is not', ! Competition::is_similar( array( 'ptype' => 'single_family', 'beds' => 5, 'sqft' => 1500 ), $mine ) );
	check( 'much bigger is not', ! Competition::is_similar( array( 'ptype' => 'single_family', 'beds' => 3, 'sqft' => 2100 ), $mine ) );
	check( 'unknown facts are not held against it', Competition::is_similar( array( 'ptype' => '', 'beds' => null, 'sqft' => null ), $mine ) );

	echo "--- the view ---\n";
	$now  = strtotime( '2026-12-21 12:00:00 UTC' );
	$home = array( 'zpid' => '9', 'beds' => 3, 'baths' => '2.0', 'sqft' => 1450, 'price' => 725000, 'by_owner' => 1, 'baseline' => 0, 'cuts' => 1, 'last_cut_pct' => '2.5', 'last_cut_at' => '2026-12-20 09:00:00', 'listed_at' => '2026-11-21', 'first_seen' => '2026-12-18 09:00:00', 'street' => '1 Secret St' );
	$v    = Competition::home_view( $home, $now );
	check( 'facts, $/sq ft and days listed', 500 === $v['ppsf'] && 30 === $v['daysListed'] && $v['byOwner'] && 2.5 === $v['cutPct'] );
	check( 'new this week unless it was in the first check', $v['isNew'] && ! Competition::home_view( array_merge( $home, array( 'baseline' => 1 ) ), $now )['isNew'] );
	check( 'no zpid or street in the view', ! isset( $v['zpid'] ) && ! isset( $v['street'] ) );
	check( 'facts text', '3 bd, 2 ba, 1,450 sq ft' === Competition::facts_text( $v ) && 'A home' === Competition::facts_text( array( 'beds' => null, 'baths' => null, 'sqft' => null ) ) );
	check( 'median', 2 === Competition::median( array( 3, 1, 2 ) ) && 2.5 === Competition::median( array( 4, 1, 2, 3 ) ) && null === Competition::median( array() ) );

	echo "--- the weekly email ---\n";
	check( 'nothing new, no email', array() === Competition::digest_lines( '91342', array(), array(), 8, 'https://x/dashboard/' ) );
	$lines = implode( "\n", Competition::digest_lines( '91342', array( $v ), array( array_merge( $v, array( 'price' => 699000, 'cutPct' => 3.0, 'byOwner' => false ) ) ), 8, 'https://x/dashboard/' ) );
	check( 'counts, new home and cut', false !== strpos( $lines, 'there are 8 homes for sale like yours' ) && false !== strpos( $lines, '- 3 bd, 2 ba, 1,450 sq ft at $725,000 (for sale by owner)' ) && false !== strpos( $lines, 'now $699,000, down 3%' ) );
	check( 'links the dashboard, says how to stop', false !== strpos( $lines, 'https://x/dashboard/' ) && false !== strpos( $lines, 'turn these emails off' ) );
	check( 'no street or link to the home', false === strpos( $lines, 'Secret' ) && false === strpos( $lines, 'zillow' ) );

	$cut  = array_merge( $v, array( 'price' => 699000, 'cutPct' => 3.0, 'byOwner' => false ) );
	$html = Competition::digest_html( '91342', array( $v ), array( $cut ), 8, 'https://x/dashboard/', 'FSBO <LA>', 'https://x/' );
	check( 'html: nothing new, no html', '' === Competition::digest_html( '91342', array(), array(), 8, 'https://x/dashboard/', 'S', 'https://x/' ) );
	check( 'html: heading, counts, rows, tags and button', false !== strpos( $html, 'Your competition in 91342 this week' ) && false !== strpos( $html, '>8</div>' ) && false !== strpos( $html, '3 bd, 2 ba, 1,450 sq ft' ) && false !== strpos( $html, '$725,000' ) && false !== strpos( $html, 'By owner' ) && false !== strpos( $html, 'Down 3%' ) && false !== strpos( $html, 'href="https://x/dashboard/"' ) );
	check( 'html: site name escaped, no street or outside link', false !== strpos( $html, 'FSBO &lt;LA&gt;' ) && false === strpos( $html, 'Secret' ) && false === strpos( $html, 'zillow' ) );
	file_put_contents( sys_get_temp_dir() . '/fsbo-competition-email.html', $html );

	echo "\n{$GLOBALS['pass']} passed, {$GLOBALS['fail']} failed\n";
	exit( $GLOBALS['fail'] ? 1 : 0 );
}
