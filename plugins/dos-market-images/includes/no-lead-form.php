<?php
/**
 * DoS - Market Images: no WPForms lead form on REVNM pages (Department of Search LLC, 2026-12-15).
 *
 * Why: Department of Search LLC asked for the WPForms shortcode to come off every city page and any other page. It was on
 * 28,228 pages (all form 6585), written into each page's saved content by n8n Process City. Rewriting
 * that many pages through a rate-limited REST API takes days, and Process City put the form back on
 * every refresh, so the form is taken out here, when a page is shown. The saved content is cleaned
 * later, when each page is re-rendered on the new city template (which has no form).
 *
 * Removed, before shortcodes run (the_content priority 8, ahead of wpautop at 10 and do_shortcode at 11):
 * - the city page call-to-action box `<div class="revnm-cta">…[wpforms …]</div></div>`,
 * - the outro sentence that pointed at it ("… use the form below."),
 * - the per-form centring `<style>#wpforms-N …</style>` that Process City's Center Form Fields adds,
 * - any other `[wpforms …]` shortcode left in the content.
 *
 * WPForms itself and its saved entries are untouched (the subscribers are invited to the member
 * dashboard later, plan item D6). The filter `dos_mi_strip_lead_form` (false) turns this off.
 */

defined( 'ABSPATH' ) || exit;

/** Returns $content without the WPForms lead form and the markup that only existed for it. */
function dos_mi_strip_lead_form( $content ) {
	if ( ! is_string( $content ) || false === stripos( $content, 'wpforms' ) ) {
		return $content;
	}
	if ( ! apply_filters( 'dos_mi_strip_lead_form', true ) ) {
		return $content;
	}
	$out = preg_replace( '#<div class="revnm-cta">(?:(?!<div class="revnm-cta">).)*?\[wpforms[^\]]*\]\s*</div>\s*</div>#is', '', $content );
	$out = preg_replace( '#<style>\s*\#wpforms-\d+[^<]*</style>#i', '', $out );
	$out = preg_replace( '#\s*For in-depth analysis of [^<]{1,120}? home values and monthly updates, use the form below\.#', '', $out );
	$out = preg_replace( '#\[wpforms[^\]]*\]#i', '', $out );
	return null === $out ? $content : $out;
}
add_filter( 'the_content', 'dos_mi_strip_lead_form', 8 );
