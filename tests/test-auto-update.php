<?php
/**
 * DoS plugins opt themselves into WordPress auto-updates, so a release reaches
 * every site without a click on each. This pins the rules: only the plugin's
 * own update is touched, DOS_AUTO_UPDATE false hands the choice back to
 * WordPress, and the dos_auto_update filter can say no per plugin. Runs both
 * as the shared updater (instance) and as the Toolkit's (static).
 *
 * DOS_AUTO_UPDATE is a constant and cannot be undefined, so the opt-out cases
 * run in a child process.
 */

define( 'ABSPATH', '/tmp/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'DOS_TOOLKIT_BASENAME', 'dos-toolkit/dos-toolkit.php' );

$GLOBALS['filters'] = array();
function __( $s, $d = '' ) { return $s; }
function add_filter() {}
function add_action() {}
function apply_filters( $tag, $value, ...$args ) {
	return isset( $GLOBALS['filters'][ $tag ] ) ? call_user_func( $GLOBALS['filters'][ $tag ], $value, ...$args ) : $value;
}

$root = dirname( __DIR__ );
require $root . '/shared/class-dos-github-updater.php';
require $root . '/plugins/dos-toolkit/includes/class-dos-updater.php';

$pass = 0;
$fail = 0;
function check( $label, $cond ) {
	global $pass, $fail;
	if ( $cond ) { $pass++; echo "  PASS  $label\n"; }
	else { $fail++; echo "  FAIL  $label\n"; }
}

$shared = new DOS_GitHub_Updater( array(
	'slug'     => 'dos-city-search',
	'basename' => 'dos-city-search/dos-city-search.php',
	'version'  => '2.0.1',
) );

$deciders = array(
	'shared'  => function ( $u, $i ) use ( $shared ) { return $shared->auto_update( $u, $i ); },
	'toolkit' => function ( $u, $i ) { return DOS_Updater::auto_update( $u, $i ); },
);
$own = array(
	'shared'  => (object) array( 'plugin' => 'dos-city-search/dos-city-search.php' ),
	'toolkit' => (object) array( 'plugin' => 'dos-toolkit/dos-toolkit.php' ),
);
$other = (object) array( 'plugin' => 'akismet/akismet.php' );

$mode = $argv[1] ?? 'default';

if ( 'optout' === $mode ) {
	define( 'DOS_AUTO_UPDATE', false );
	foreach ( $deciders as $name => $decide ) {
		check( "$name: DOS_AUTO_UPDATE false keeps core's false", false === $decide( false, $own[ $name ] ) );
		check( "$name: DOS_AUTO_UPDATE false keeps core's true (the site toggle)", true === $decide( true, $own[ $name ] ) );
		check( "$name: DOS_AUTO_UPDATE false keeps core's null", null === $decide( null, $own[ $name ] ) );
	}
} else {
	foreach ( $deciders as $name => $decide ) {
		check( "$name: own plugin auto-updates by default", true === $decide( false, $own[ $name ] ) );
		check( "$name: own plugin auto-updates when core says null", true === $decide( null, $own[ $name ] ) );
		check( "$name: another plugin's answer is left alone (false)", false === $decide( false, $other ) );
		check( "$name: another plugin's answer is left alone (true)", true === $decide( true, $other ) );
		check( "$name: a malformed item is left alone", null === $decide( null, 'nope' ) );
	}

	$GLOBALS['filters']['dos_auto_update'] = function ( $default, $slug ) { return 'dos-city-search' !== $slug; };
	check( 'shared: dos_auto_update filter can say no for one slug', false === $deciders['shared']( true, $own['shared'] ) );
	check( 'toolkit: dos_auto_update filter leaves other slugs on', true === $deciders['toolkit']( false, $own['toolkit'] ) );
	unset( $GLOBALS['filters']['dos_auto_update'] );

	// The opt-out cases, in a fresh process where the constant is defined.
	$out  = array();
	$code = 0;
	exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' optout', $out, $code );
	echo implode( "\n", $out ) . "\n";
	check( 'opt-out run passed', 0 === $code );
}

echo "$pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );
