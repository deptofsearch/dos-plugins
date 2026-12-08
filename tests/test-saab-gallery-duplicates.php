<?php
/**
 * DoS SAAB Gallery duplicates: which galleries may be the same place. Ryan confirms each merge; these checks keep the
 * suggestions to likely ones and keep separate locations apart.
 */

define( 'ABSPATH', __DIR__ . '/' );
function wp_json_encode( $d ) { return json_encode( $d ); }
function __( $s ) { return $s; }

require dirname( __DIR__ ) . '/plugins/dos-saab-gallery/includes/class-gallery.php';
require dirname( __DIR__ ) . '/plugins/dos-saab-gallery/includes/class-importer.php';
require dirname( __DIR__ ) . '/plugins/dos-saab-gallery/includes/class-duplicates.php';

use DOS_SAAB_Gallery\Duplicates;

$pass = 0;
$fail = 0;
function check( $label, $cond, $detail = '' ) {
	global $pass, $fail;
	if ( $cond ) { $pass++; echo "  PASS  $label\n"; }
	else { $fail++; echo "  FAIL  $label  $detail\n"; }
}

echo "Names\n";
check( 'short and full name', Duplicates::same_name( 'Island View', 'Island View Market & Deli' ) );
check( 'one long word starting the other', Duplicates::same_name( 'Fable', 'Fable Craft Bar' ) );
check( 'spaces ignored', Duplicates::same_name( 'El Fatcat', 'El Fat Cat' ) );
check( 'city suffix ignored', Duplicates::same_name( 'Cedars - Kennewick', 'Cedars' ) );
check( 'leading The ignored', Duplicates::same_name( 'The Chicken Shack', 'Chicken Shack' ) );
check( 'short word inside another name: no', ! Duplicates::same_name( 'The Pub', 'Ice Harbor Pub' ) );
check( 'long word not first: no', ! Duplicates::same_name( 'Graze', 'Downtown Graze' ) );
check( 'different places: no', ! Duplicates::same_name( 'Burger Ranch', 'Burger Barn' ) );

echo "\nPairs\n";
$g = array(
	array( 'id' => 1, 'title' => 'Island View', 'place' => '', 'rid' => 0, 'rcity' => '' ),
	array( 'id' => 9, 'title' => 'Island View Market & Deli', 'place' => '', 'rid' => 50, 'rcity' => 'Richland' ),
	array( 'id' => 2, 'title' => 'Burger Ranch', 'place' => '', 'rid' => 60, 'rcity' => 'Pasco' ),
	array( 'id' => 3, 'title' => 'Burger Ranch (Oregon Ave)', 'place' => '', 'rid' => 61, 'rcity' => 'Pasco' ),
	array( 'id' => 4, 'title' => 'The Dugout - Pasco', 'place' => 'Pasco', 'rid' => 0, 'rcity' => '' ),
	array( 'id' => 5, 'title' => 'The Dugout', 'place' => '', 'rid' => 70, 'rcity' => 'Richland' ),
	array( 'id' => 6, 'title' => 'Thai Elephant', 'place' => '', 'rid' => 80, 'rcity' => '' ),
	array( 'id' => 7, 'title' => 'Thai Elephant Restaurant', 'place' => '', 'rid' => 80, 'rcity' => '' ),
);
$p    = Duplicates::pairs( $g );
$keys = array_map( static fn( $x ) => $x['a'] . '-' . $x['b'], $p );
check( 'short album name and new full-name gallery', in_array( '1-9', $keys, true ), json_encode( $keys ) );
check( 'two restaurant pages: two places', ! in_array( '2-3', $keys, true ) );
check( 'different cities: two places', ! in_array( '4-5', $keys, true ) );
check( 'same restaurant page', in_array( '6-7', $keys, true ) );
check( 'nothing else', 2 === count( $p ), json_encode( $keys ) );
check( 'says why', 'both link the same restaurant page' === $p[1]['why'] );
check( '"not the same place" is remembered', 1 === count( Duplicates::pairs( $g, array( '1-9' ) ) ) );
check( 'pair key is order-free', Duplicates::pair_key( 9, 1 ) === '1-9' );

echo "\n$pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );
