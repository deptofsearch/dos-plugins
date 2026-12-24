<?php
/**
 * DoS - REVNM Styles. What this pins:
 *
 * - The stylesheet is queued and the body class added, and each filter turns off
 *   exactly what it says.
 * - Every class the prepared renderers in docs/revnm-styles/ write has a rule (the v2
 *   city template included). A class with
 *   no rule is a city page that silently loses its look on the next re-render.
 * - The stylesheet carries no #1a5fb4 (the retired blue), and every hex value in it
 *   is declared once, as a token, in the :root block. The style guide's rule is
 *   "no new hex values"; this is where that is enforced.
 */

define( 'ABSPATH', '/tmp/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'MINUTE_IN_SECONDS', 60 );

$GLOBALS['filters'] = array();
$GLOBALS['styles']  = array();
$GLOBALS['actions'] = array();

function add_action( $hook, $cb, $prio = 10 ) { $GLOBALS['actions'][ $hook ][] = $cb; }
function add_filter( $hook, $cb, $prio = 10 ) { $GLOBALS['actions'][ $hook ][] = $cb; }
function apply_filters( $hook, $value ) { return isset( $GLOBALS['filters'][ $hook ] ) ? $GLOBALS['filters'][ $hook ]( $value ) : $value; }
function plugin_basename( $f ) { return 'dos-revnm-styles/dos-revnm-styles.php'; }
function plugin_dir_url( $f ) { return 'https://example.com/wp-content/plugins/dos-revnm-styles/'; }
function wp_enqueue_style( $handle, $src = '', $deps = array(), $ver = false ) { $GLOBALS['styles'][ $handle ] = array( $src, $ver ); }
function is_admin() { return false; }

$root = dirname( __DIR__ );
require $root . '/plugins/dos-revnm-styles/dos-revnm-styles.php';

$pass = 0; $fail = 0;
function check( $label, $cond, $detail = '' ) {
	global $pass, $fail;
	if ( $cond ) { $pass++; echo "  PASS  $label\n"; }
	else { $fail++; echo "  FAIL  $label  $detail\n"; }
}

echo "--- wiring ---\n";
check( 'the shared updater class is loaded', class_exists( 'DOS_GitHub_Updater' ) );
check( 'the header version and the constant agree', preg_match( '/^\s*\*\s*Version:\s*' . preg_quote( DOS_REVNM_STYLES_VERSION, '/' ) . '\s*$/m', file_get_contents( $root . '/plugins/dos-revnm-styles/dos-revnm-styles.php' ) ) === 1 );
check( 'the stylesheet is hooked to wp_enqueue_scripts', in_array( 'dos_revnm_styles_enqueue', $GLOBALS['actions']['wp_enqueue_scripts'] ?? array(), true ) );
check( 'the body class is hooked', in_array( 'dos_revnm_styles_body_class', $GLOBALS['actions']['body_class'] ?? array(), true ) );

dos_revnm_styles_enqueue();
check( 'the stylesheet is queued with the plugin version', isset( $GLOBALS['styles']['dos-revnm-styles'] ) && DOS_REVNM_STYLES_VERSION === $GLOBALS['styles']['dos-revnm-styles'][1] );
check( 'it points at assets/revnm-styles.css', isset( $GLOBALS['styles']['dos-revnm-styles'] ) && substr( $GLOBALS['styles']['dos-revnm-styles'][0], -strlen( 'assets/revnm-styles.css' ) ) === 'assets/revnm-styles.css' );
check( 'the body gets revnm-styles', in_array( 'revnm-styles', dos_revnm_styles_body_class( array( 'home' ) ), true ) );

echo "\n--- filters ---\n";
$GLOBALS['filters']['dos_revnm_styles_site'] = function () { return false; };
check( 'dos_revnm_styles_site off: no body class', ! in_array( 'revnm-styles', dos_revnm_styles_body_class( array() ), true ) );
$GLOBALS['styles'] = array();
dos_revnm_styles_enqueue();
check( '  but the components stylesheet stays', isset( $GLOBALS['styles']['dos-revnm-styles'] ) );
unset( $GLOBALS['filters']['dos_revnm_styles_site'] );
$GLOBALS['filters']['dos_revnm_styles'] = function () { return false; };
$GLOBALS['styles'] = array();
dos_revnm_styles_enqueue();
check( 'dos_revnm_styles off: no stylesheet', empty( $GLOBALS['styles'] ) );
check( '  and no body class', ! in_array( 'revnm-styles', dos_revnm_styles_body_class( array() ), true ) );
unset( $GLOBALS['filters']['dos_revnm_styles'] );

echo "\n--- stylesheet ---\n";
$css = file_get_contents( $root . '/plugins/dos-revnm-styles/assets/revnm-styles.css' );
$css_nc = preg_replace( '#/\*.*?\*/#s', '', $css );
check( 'no #1a5fb4 in any rule (comments may name it)', false === stripos( $css_nc, '1a5fb4' ) );
preg_match( '/:root\s*\{(.*?)\}/s', $css_nc, $rootm );
$tokens = isset( $rootm[1] ) ? $rootm[1] : '';
$rest   = str_replace( $tokens, '', $css_nc );
preg_match_all( '/#[0-9a-fA-F]{3,8}\b/', $rest, $stray );
check( 'every hex value is a :root token', empty( $stray[0] ), implode( ' ', array_unique( $stray[0] ) ) );

foreach ( array( 'accent', 'accent-tint', 'on-accent', 'ink', 'muted', 'border', 'paper', 'surface', 'font', 'font-display', 'radius' ) as $t ) {
	check( "sets the shared --dos-$t token", 1 === preg_match( '/--dos-' . preg_quote( $t, '/' ) . '\s*:/', $tokens ) );
}

check( 'footer menu links are not left in the theme\'s white', 1 === preg_match( '/body\.revnm-styles #footer \.footer-nav li a \{[^}]*color: var\(--revnm-muted\)/', $css_nc ) );

$renderer = '';
foreach ( glob( $root . '/docs/revnm-styles/*.js' ) as $f ) {
	$renderer .= file_get_contents( $f );
}
check( 'the renderers include city-template-v2.js', file_exists( $root . '/docs/revnm-styles/city-template-v2.js' ) );
// The v2 bar charts size each bar from the data (height or width in px or %). That is
// geometry, not look, so it is the one inline style allowed; any color must be a class.
$renderer_nostyle = preg_replace( '/style="(?:height|width):\$\{[^}]*\}(?:px|%)"/', '', $renderer );
check( 'the prepared renderers write no inline style beyond bar sizes', false === strpos( $renderer_nostyle, 'style="' ) );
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
