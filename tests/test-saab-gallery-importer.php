<?php
/**
 * DoS SAAB Gallery importer: name matching, the plan it shows in the dry run, and the guard that keeps a live run
 * from going ahead on anything but a recent dry run of the same plan.
 */

define( 'ABSPATH', __DIR__ . '/' );
function wp_json_encode( $d ) { return json_encode( $d ); }
function __( $s ) { return $s; }

require dirname( __DIR__ ) . '/plugins/dos-saab-gallery/includes/class-gallery.php';
require dirname( __DIR__ ) . '/plugins/dos-saab-gallery/includes/class-importer.php';

use DOS_SAAB_Gallery\Importer;

$pass = 0;
$fail = 0;
function check( $label, $cond, $detail = '' ) {
	global $pass, $fail;
	if ( $cond ) { $pass++; echo "  PASS  $label\n"; }
	else { $fail++; echo "  FAIL  $label  $detail\n"; }
}

echo "Names\n";
check( 'apostrophes drop', Importer::normalize( "Andrae's Kitchen" ) === Importer::normalize( 'Andraes Kitchen' ) );
check( 'curly apostrophes drop', Importer::normalize( 'Andrae’s Kitchen' ) === 'andraes kitchen' );
check( '& matches and', Importer::normalize( 'Bacon & Eggs' ) === Importer::normalize( 'Bacon and Eggs' ) );
check( 'HTML entities decode', Importer::normalize( 'Bacon &amp; Eggs' ) === 'bacon and eggs' );
check( 'a leading "The" is ignored', Importer::normalize( 'The Alley Bistro' ) === Importer::normalize( 'Alley Bistro' ) );
check( 'case and punctuation ignored', Importer::normalize( 'PROOF!' ) === 'proof' );

check( 'place suffix splits off', Importer::split_place( 'Dicks Drive In - Seattle' ) === array( 'Dicks Drive In', 'Seattle' ) );
check( 'en dash too', Importer::split_place( 'Seastar – Bellevue' ) === array( 'Seastar', 'Bellevue' ) );
check( 'no suffix: whole name, no place', Importer::split_place( 'Bookwalter' ) === array( 'Bookwalter', '' ) );
check( 'a hyphen inside a word is not a suffix', Importer::split_place( 'Chick-fil-A' ) === array( 'Chick-fil-A', '' ) );

echo "\nPlan\n";
$foo = array(
	array( 'id' => 10, 'title' => 'Bookwalter', 'slug' => 'bookwalter', 'attachments' => array( 5, 6, 7 ), 'order' => 2 ),
	array( 'id' => 11, 'title' => "Andrae's Kitchen", 'slug' => 'andraes-kitchen', 'attachments' => array( '8', 9, 9 ), 'order' => 0 ),
	array( 'id' => 12, 'title' => 'Dicks Drive In - Seattle', 'slug' => 'dicks-drive-in-seattle', 'attachments' => array( 1 ), 'order' => 1 ),
	array( 'id' => 13, 'title' => 'Empty One', 'slug' => 'empty-one', 'attachments' => '', 'order' => null ),
	array( 'id' => 14, 'title' => 'Bin 20', 'slug' => 'bin-20', 'attachments' => array( 3, 4 ), 'order' => 3 ),
);
$restaurants = array(
	'bookwalter'      => 100,
	'andraes kitchen' => 101,
	'dicks drive in'  => 102,
	'bin 20'          => 103,
);
$existing = array( 14 => array( 'id' => 500, 'ids' => array( 3, 4 ) ), 10 => array( 'id' => 501, 'ids' => array( 5, 6 ) ) );

$plan = Importer::plan( $foo, $restaurants, $existing );
$by   = array();
foreach ( $plan as $row ) {
	$by[ $row['foo_id'] ] = $row;
}

check( 'album order kept', array_column( $plan, 'foo_id' ) === array( 11, 12, 10, 14, 13 ), json_encode( array_column( $plan, 'foo_id' ) ) );
check( 'new gallery: create', 'create' === $by[11]['action'] );
check( 'photo IDs become ints, duplicates dropped, order kept', array( 8, 9 ) === $by[11]['ids'] );
check( 'matched through the apostrophe', 101 === $by[11]['restaurant_id'] );
check( 'matched with the place suffix split off', 102 === $by[12]['restaurant_id'] && 'Seattle' === $by[12]['place'] );
check( 'same slug as FooGallery', 'dicks-drive-in-seattle' === $by[12]['slug'] );
check( 'already imported, same photos: same', 'same' === $by[14]['action'] );
check( 'already imported, photos changed: update', 'update' === $by[10]['action'] );
check( 'no photos: skip', 'skip' === $by[13]['action'] && 'no photos' === $by[13]['note'] );
check( 'not in an album: sorted last', 1000 === $by[13]['order'] );

$unmatched = Importer::plan( array( $foo[0] ), array(), array() );
check( 'no restaurant page: still created, with a note', 'create' === $unmatched[0]['action'] && 0 === $unmatched[0]['restaurant_id'] && '' !== $unmatched[0]['note'] );

$s = Importer::summary( $plan );
check( 'summary counts', 5 === $s['galleries'] && 2 === $s['create'] && 1 === $s['update'] && 1 === $s['same'] && 1 === $s['skip'], json_encode( $s ) );
check( 'summary photos exclude skipped', 2 + 1 + 3 + 2 === $s['photos'], (string) $s['photos'] );

echo "\nGuard\n";
$fp  = Importer::fingerprint( $plan );
$now = 1_800_000_000;
check( 'same plan, same fingerprint', $fp === Importer::fingerprint( Importer::plan( $foo, $restaurants, $existing ) ) );
$foo2                     = $foo;
$foo2[0]['attachments'][] = 99;
check( 'a photo added in FooGallery changes the fingerprint', $fp !== Importer::fingerprint( Importer::plan( $foo2, $restaurants, $existing ) ) );
check( 'a restaurant match changing changes it', $fp !== Importer::fingerprint( Importer::plan( $foo, array(), $existing ) ) );

check( 'no dry run: refused', ! Importer::live_allowed( null, $fp, $now ) );
check( 'empty receipt: refused', ! Importer::live_allowed( array(), $fp, $now ) );
check( 'fresh dry run of this plan: allowed', Importer::live_allowed( array( 'at' => $now - 600, 'fingerprint' => $fp ), $fp, $now ) );
check( 'dry run older than 24 hours: refused', ! Importer::live_allowed( array( 'at' => $now - 86401, 'fingerprint' => $fp ), $fp, $now ) );
check( 'dry run of a different plan: refused', ! Importer::live_allowed( array( 'at' => $now - 600, 'fingerprint' => md5( 'other' ) ), $fp, $now ) );
check( 'receipt without a fingerprint: refused', ! Importer::live_allowed( array( 'at' => $now - 600 ), $fp, $now ) );

echo "\nMatching restaurant pages (names as they were on the site, 2026-12-08)\n";
$pages = array(
	'J. Bookwalter Winery & Richland Tasting Room' => 1,
	'Fiction @ J. Bookwalter'                      => 2,
	'Bin No. 20 Wine Bar & Restaurant'             => 3,
	'Eatz Pizzeria'                                => 4,
	'Amon Eatz'                                    => 5,
	'Anthony’s at Columbia Point'                  => 6,
	'Atomic Ale Brewpub & Eatery'                  => 7,
	'Bangkok Thai Cuisine'                         => 8,
	'& Coffee'                                     => 9,
	'Coffee Cravings'                              => 10,
	'Cedars at Pier One'                           => 11,
);
$rmap  = array();
$names = array();
foreach ( $pages as $title => $id ) {
	$rmap[ Importer::normalize( $title ) ] = $id;
	$names[ $id ]                          = $title;
}
$m = function ( $n ) use ( $rmap, $names ) { return Importer::match( $n, $rmap, $names ); };
check( 'exact name wins', 10 === $m( 'Coffee Cravings' )[0] );
check( '"Bin 20" finds "Bin No. 20 Wine Bar & Restaurant"', 3 === $m( 'Bin 20' )[0] );
check( '"Eatz Pizzeria & Deli" finds "Eatz Pizzeria", not "Amon Eatz"', 4 === $m( 'Eatz Pizzeria & Deli' )[0] );
check( '"Anthony\'s" finds Anthony\'s at Columbia Point', 6 === $m( "Anthony's" )[0] );
check( '"Bangkok Thai" finds Bangkok Thai Cuisine', 8 === $m( 'Bangkok Thai' )[0] );
check( '"Cedars" finds Cedars at Pier One', 11 === $m( 'Cedars' )[0] );
$bw = $m( 'Bookwalter' );
check( '"Bookwalter" fits two pages: no link, both named for Ryan', 0 === $bw[0] && in_array( 'Fiction @ J. Bookwalter', $bw[1], true ) && 2 === count( $bw[1] ), json_encode( $bw ) );
check( '"Atomic Ale Brewery" (Brewery vs Brewpub) is not forced', 0 === $m( 'Atomic Ale Brewery' )[0] );
check( 'a one-word page ("& Coffee") never claims a longer name', 0 === $m( 'Coffee Shop Downtown' )[0] );
check( 'no match at all', array( 0, array() ) === $m( "Andrae's Kitchen" ) );

$p2 = Importer::plan(
	array(
		array( 'id' => 1, 'title' => 'Bookwalter', 'slug' => 'bookwalter', 'attachments' => array( 1 ), 'order' => 0 ),
		array( 'id' => 2, 'title' => 'Bin 20', 'slug' => 'bin-20', 'attachments' => array( 2 ), 'order' => null ),
	),
	$rmap,
	array(),
	$names
);
check( 'ambiguous match is named in the note', false !== strpos( $p2[0]['note'], 'pick the restaurant page' ) );
check( 'a gallery outside the album is flagged as a draft', false === $p2[1]['in_album'] && false !== strpos( $p2[1]['note'], 'draft' ) );
check( 'album galleries are not drafts', true === $p2[0]['in_album'] );

echo "\n$pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );
