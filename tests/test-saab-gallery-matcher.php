<?php
/**
 * DoS SAAB Gallery matcher: which gallery a Media Library photo goes in, from its title, file name and the reviews
 * that use it. Never from what is in the picture.
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );
function wp_json_encode( $d ) { return json_encode( $d ); }
function __( $s ) { return $s; }

require dirname( __DIR__ ) . '/plugins/dos-saab-gallery/includes/class-gallery.php';
require dirname( __DIR__ ) . '/plugins/dos-saab-gallery/includes/class-importer.php';
require dirname( __DIR__ ) . '/plugins/dos-saab-gallery/includes/class-matcher.php';
require dirname( __DIR__ ) . '/plugins/dos-saab-gallery/includes/class-placer.php';

use DOS_SAAB_Gallery\Matcher;

$pass = 0;
$fail = 0;
function check( $label, $cond, $detail = '' ) {
	global $pass, $fail;
	if ( $cond ) { $pass++; echo "  PASS  $label\n"; }
	else { $fail++; echo "  FAIL  $label  $detail\n"; }
}

$idx = Matcher::index(
	array(
		'r:1'  => array( '3 Eyed Fish', '3 Eyed Fish Wine Bar' ),
		'r:2'  => array( 'El Fat Cat' ),
		'g:3'  => array( 'Cold Diggers - Moses Lake' ),
		'r:4'  => array( 'Fable' ),
		'r:5'  => array( 'J. Bookwalter Winery & Richland Tasting Room' ),
		'r:6'  => array( 'Fiction @ J. Bookwalter' ),
		'r:7'  => array( 'Inca Peruvian Cuisine' ),
		'r:8'  => array( 'Graze' ),
		'r:9'  => array( 'Burger Ranch' ),
		'r:10' => array( 'Burger Barn' ),
		'r:11' => array( 'Burger Hut' ),
		'r:12' => array( 'Burger Den' ),
		'r:13' => array( 'Burger Bus' ),
		'r:14' => array( 'Zips Drive In' ),
	)
);

echo "Noise\n";
check( 'camera name', Matcher::is_noise( 'IMG_6149' ) );
check( 'camera name with copy number', Matcher::is_noise( 'IMG_2889 (1)' ) );
check( 'phone UUID', Matcher::is_noise( '3F2504E0-4F89-11D3-9A0C-0305E82C3301' ) );
check( 'bare digits', Matcher::is_noise( '20230412_181512' ) );
check( 'a real title is not noise', ! Matcher::is_noise( 'Fried Pickles at 3 Eyed Fish' ) );

echo "\nPieces\n";
check( 'venue after " at "', Matcher::venue_phrase( 'Fried Pickles at 3 Eyed Fish' ) === '3 Eyed Fish' );
check( 'venue drops ", City"', Matcher::venue_phrase( 'Chicken bowl at Fable, Richland' ) === 'Fable' );
check( 'venue drops " - City"', Matcher::venue_phrase( 'Burger at Burger Ranch - Pasco' ) === 'Burger Ranch' );
check( 'no " at ": no venue', Matcher::venue_phrase( 'inca' ) === '' );
check( '"at" inside a word is not " at "', Matcher::venue_phrase( 'Oatmeal' ) === '' );
check( 'file name cleaned', Matcher::from_filename( 'el-fatcat-tacos-scaled-1.jpg' ) === 'el fatcat tacos' );
check( 'file name edit suffix', Matcher::from_filename( 'zips-e1690000000.jpg' ) === 'zips' );

echo "\nCandidates\n";
check( 'spaces ignored', Matcher::candidates( 'el fatcat', $idx ) === array( 'r:2' ) );
check( 'place suffix ignored', Matcher::candidates( 'Cold Diggers', $idx ) === array( 'g:3' ) );
check( 'name in fuller page name', Matcher::candidates( 'inca', $idx ) === array( 'r:7' ) );
check( 'two pages: both', Matcher::candidates( 'Bookwalter', $idx ) === array( 'r:5', 'r:6' ) );
check( 'one-word target as first word', Matcher::candidates( 'Fable Bacon Smash', $idx ) === array( 'r:4' ) );
check( 'short one-word target never claims by first word', Matcher::candidates( 'zips burger', $idx ) === array() );
check( 'one-word target not first word', Matcher::candidates( 'grazed short rib', $idx ) === array() );
check( 'generic word: too many, none', Matcher::candidates( 'burger', $idx ) === array() );

echo "\nDecisions\n";
$d = Matcher::decide( 'Fried Pickles at 3 Eyed Fish', 'x.jpg', array(), $idx );
check( 'title venue places', 'place' === $d['action'] && array( 'r:1' ) === $d['targets'], json_encode( $d ) );
$d = Matcher::decide( 'Cold Diggers – Moses Lake', 'x.jpg', array(), $idx );
check( 'en dash city title places', 'place' === $d['action'] && array( 'g:3' ) === $d['targets'], json_encode( $d ) );
$d = Matcher::decide( 'IMG_6149', 'el-fatcat-2.jpg', array(), $idx );
check( 'noise title falls back to file name', 'place' === $d['action'] && array( 'r:2' ) === $d['targets'], json_encode( $d ) );
$d = Matcher::decide( 'IMG_6149', 'IMG_6149.jpg', array(), $idx );
check( 'nothing to go on: none', 'none' === $d['action'] );
$d = Matcher::decide( 'Bookwalter', 'b.jpg', array(), $idx );
check( 'two fits: ask', 'ask' === $d['action'] && 2 === count( $d['targets'] ), json_encode( $d ) );
$d = Matcher::decide( 'IMG_1', 'IMG_1.jpg', array( 'Inca Peruvian Cuisine' ), $idx );
check( 'review use alone places', 'place' === $d['action'] && array( 'r:7' ) === $d['targets'], json_encode( $d ) );
$d = Matcher::decide( 'Bookwalter', 'b.jpg', array( 'Fiction @ J. Bookwalter' ), $idx );
check( 'review use settles an unclear title', 'place' === $d['action'] && array( 'r:6' ) === $d['targets'], json_encode( $d ) );
$d = Matcher::decide( 'Fried Pickles at 3 Eyed Fish', 'x.jpg', array( 'Fable' ), $idx );
check( 'review and title disagree: ask', 'ask' === $d['action'] && array( 'r:4', 'r:1' ) === $d['targets'], json_encode( $d ) );
$d = Matcher::decide( 'IMG_1', 'IMG_1.jpg', array( 'Fable', 'Graze' ), $idx );
check( 'photo in two restaurants\' reviews: ask', 'ask' === $d['action'] && 2 === count( $d['targets'] ), json_encode( $d ) );
check( 'ask says why', '' !== $d['why'] );

echo "\nScan guard\n";
use DOS_SAAB_Gallery\Placer;
$now = 1000000;
check( 'no dry run: no real scan', ! Placer::live_allowed( null, $now ) );
check( 'finished dry run today: real scan', Placer::live_allowed( array( 'live' => false, 'finished' => $now - 3600 ), $now ) );
check( 'unfinished dry run: no', ! Placer::live_allowed( array( 'live' => false, 'finished' => 0 ), $now ) );
check( 'old dry run: no', ! Placer::live_allowed( array( 'live' => false, 'finished' => $now - 90000 ), $now ) );
check( 'last run was real: dry run again first', ! Placer::live_allowed( array( 'live' => true, 'finished' => $now - 60 ), $now ) );

echo "\n$pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );
