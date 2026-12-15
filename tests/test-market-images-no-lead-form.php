<?php
/**
 * Market Images 1.8.2: the WPForms lead form is taken out of REVNM page content when it is shown.
 * The fixture is the real saved content of /kennewick-wa/ (page 104) on 2026-12-15, as Process City
 * and the styles re-render wrote it. Loads only includes/no-lead-form.php, with its own stubs.
 */

define( 'ABSPATH', '/tmp/' );
$GLOBALS['filters'] = array();
$GLOBALS['hooks']   = array();
function add_filter( $hook, $cb, $prio = 10 ) { $GLOBALS['hooks'][ $hook ][] = array( $cb, $prio ); }
function apply_filters( $hook, $value ) { return isset( $GLOBALS['filters'][ $hook ] ) ? $GLOBALS['filters'][ $hook ]( $value ) : $value; }

require dirname( __DIR__ ) . '/plugins/dos-market-images/includes/no-lead-form.php';

$pass = 0; $fail = 0;
function check( $label, $cond, $detail = '' ) {
	global $pass, $fail;
	if ( $cond ) { $pass++; echo "  PASS  $label\n"; } else { $fail++; echo "  FAIL  $label  $detail\n"; }
}

$page = file_get_contents( __DIR__ . '/fixtures-legacy/revnm-kennewick-wa-content.html' );
check( 'fixture has the form', false !== strpos( $page, '[wpforms id="6585"' ) );
check( 'hooked to the_content before shortcodes run', in_array( array( 'dos_mi_strip_lead_form', 8 ), $GLOBALS['hooks']['the_content'] ?? array(), true ) );

$out = dos_mi_strip_lead_form( $page );
check( 'no wpforms left anywhere', false === stripos( $out, 'wpforms' ) );
check( 'the CTA box is gone', false === strpos( $out, 'revnm-cta' ) );
check( 'the outro no longer points at a form', false === strpos( $out, 'use the form below' ) );
check( 'the outro paragraph itself stays', false !== strpos( $out, 'A per-square-foot estimate is only a starting point.' ) );
check( 'the city wrapper still closes', substr_count( $out, '<div' ) === substr_count( $out, '</div>' ), substr_count( $out, '<div' ) . ' vs ' . substr_count( $out, '</div>' ) );
check( 'the market data is untouched', false !== strpos( $out, 'Market Snapshot' ) && false !== strpos( $out, 'revnm-seg--condo' ) );

$plain = '<p>No form here.</p>';
check( 'content without wpforms is returned as is', $plain === dos_mi_strip_lead_form( $plain ) );
check( 'a stray shortcode elsewhere is removed', '<p>Hi </p>' === dos_mi_strip_lead_form( '<p>Hi [wpforms id="12" title="false"]</p>' ) );

$v2 = '<div class="revnm-city revnm-city--v2"><p class="revnm-note">x</p><div class="revnm-cta"><div class="revnm-cta__title">T</div><div class="revnm-cta__sub">S</div><div>[wpforms id="6585" title="false"]</div></div></div>';
check( 'the same CTA shape from template v2 is removed', '<div class="revnm-city revnm-city--v2"><p class="revnm-note">x</p></div>' === dos_mi_strip_lead_form( $v2 ) );

$GLOBALS['filters']['dos_mi_strip_lead_form'] = function () { return false; };
check( 'dos_mi_strip_lead_form off: content unchanged', $page === dos_mi_strip_lead_form( $page ) );

echo "\n$pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );
