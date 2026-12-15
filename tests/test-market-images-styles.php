<?php
/**
 * DoS - Market Images, the REVNM style layer (includes/styles.php, assets/revnm-styles.css).
 * What this pins:
 *
 * - The stylesheet is queued and the body class added, and each filter turns off
 *   exactly what it says.
 * - Every class the prepared Process City renderer writes has a rule. A class with
 *   no rule is a city page that silently loses its look on the next re-render.
 * - The stylesheet carries no #1a5fb4 (the retired blue), and every hex value in it
 *   is declared once, as a token, in the :root block. The style guide's rule is
 *   "no new hex values"; this is where that is enforced.
 */

define( 'ABSPATH', '/tmp/' );

$GLOBALS['filters'] = array();
$GLOBALS['styles']  = array();
$GLOBALS['actions'] = array();

function add_action( $hook, $cb, $prio = 10 ) { $GLOBALS['actions'][ $hook ][] = $cb; }
function add_filter( $hook, $cb, $prio = 10 ) { $GLOBALS['actions'][ $hook ][] = $cb; }
function apply_filters( $hook, $value ) { return isset( $GLOBALS['filters'][ $hook ] ) ? $GLOBALS['filters'][ $hook ]( $value ) : $value; }
function plugin_dir_url( $f ) { return 'https://example.com/wp-content/plugins/dos-market-images/'; }
function wp_enqueue_style( $handle, $src = '', $deps = array(), $ver = false ) { $GLOBALS['styles'][ $handle ] = array( $src, $ver ); }

$root = dirname( __DIR__ );
// The layer on its own: the rest of the plugin is covered by test-market-images.php.
define( 'DOS_MI_VERSION', '9.9.9' );
define( 'DOS_MI_FILE', $root . '/plugins/dos-market-images/dos-market-images.php' );
require $root . '/plugins/dos-market-images/includes/styles.php';
$main = file_get_contents( DOS_MI_FILE );

$pass = 0; $fail = 0;
function check( $label, $cond, $detail = '' ) {
	global $pass, $fail;
	if ( $cond ) { $pass++; echo "  PASS  $label\n"; }
	else { $fail++; echo "  FAIL  $label  $detail\n"; }
}

echo "--- wiring ---\n";
check( 'the plugin loads the layer', false !== strpos( $main, "require_once __DIR__ . '/includes/styles.php';" ) );
check( 'the stylesheet is hooked to wp_enqueue_scripts', false !== strpos( $main, "add_action( 'wp_enqueue_scripts', 'dos_mi_styles_enqueue', 20 );" ) );
check( 'the body class is hooked', false !== strpos( $main, "add_filter( 'body_class', 'dos_mi_styles_body_class' );" ) );

dos_mi_styles_enqueue();
$h = 'dos-mi-revnm-styles';
check( 'the stylesheet is queued with the plugin version', isset( $GLOBALS['styles'][ $h ] ) && DOS_MI_VERSION === $GLOBALS['styles'][ $h ][1] );
check( 'it points at assets/revnm-styles.css', isset( $GLOBALS['styles'][ $h ] ) && substr( $GLOBALS['styles'][ $h ][0], -strlen( 'assets/revnm-styles.css' ) ) === 'assets/revnm-styles.css' );
check( 'the body gets revnm-styles', in_array( 'revnm-styles', dos_mi_styles_body_class( array( 'home' ) ), true ) );

echo "\n--- filters ---\n";
$GLOBALS['filters']['dos_revnm_styles_site'] = function () { return false; };
check( 'dos_revnm_styles_site off: no body class', ! in_array( 'revnm-styles', dos_mi_styles_body_class( array() ), true ) );
$GLOBALS['styles'] = array();
dos_mi_styles_enqueue();
check( '  but the components stylesheet stays', isset( $GLOBALS['styles'][ $h ] ) );
unset( $GLOBALS['filters']['dos_revnm_styles_site'] );
$GLOBALS['filters']['dos_revnm_styles'] = function () { return false; };
$GLOBALS['styles'] = array();
dos_mi_styles_enqueue();
check( 'dos_revnm_styles off: no stylesheet', empty( $GLOBALS['styles'] ) );
check( '  and no body class', ! in_array( 'revnm-styles', dos_mi_styles_body_class( array() ), true ) );
unset( $GLOBALS['filters']['dos_revnm_styles'] );

echo "\n--- stylesheet ---\n";
$css = file_get_contents( $root . '/plugins/dos-market-images/assets/revnm-styles.css' );
$css_nc = preg_replace( '#/\*.*?\*/#s', '', $css );
check( 'no #1a5fb4 in any rule (comments may name it)', false === stripos( $css_nc, '1a5fb4' ) );
preg_match( '/:root\s*\{(.*?)\}/s', $css_nc, $rootm );
$tokens = isset( $rootm[1] ) ? $rootm[1] : '';
$rest   = str_replace( $tokens, '', $css_nc );
preg_match_all( '/#[0-9a-fA-F]{3,8}\b/', $rest, $stray );
check( 'every hex value is a :root token', empty( $stray[0] ), implode( ' ', array_unique( $stray[0] ) ) );

$renderer = file_get_contents( $root . '/docs/revnm-styles/process-city-render-page-html.js' ) . file_get_contents( $root . '/docs/revnm-styles/process-city-stale-data-notice.js' );
check( 'the prepared renderer writes no inline style', false === strpos( $renderer, 'style="' ) );
preg_match_all( '/class="([^"]*)"/', $renderer, $cm );
$classes = array();
foreach ( $cm[1] as $list ) {
	foreach ( preg_split( '/\s+/', $list ) as $c ) {
		if ( preg_match( '/^revnm-[a-z0-9_-]+$/', $c ) ) {
			$classes[ $c ] = true;
		}
	}
}
// The section variant is built as 'revnm-seg--' + variant.
if ( false !== strpos( $renderer, "'condo'" ) ) {
	$classes['revnm-seg--condo'] = true;
}
check( 'the renderer uses some classes', count( $classes ) > 15, (string) count( $classes ) );
foreach ( array_keys( $classes ) as $c ) {
	check( ".$c has a rule", 1 === preg_match( '/\.' . preg_quote( $c, '/' ) . '(?![a-z0-9_-])/', $css_nc ) );
}

echo "\n$pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );
