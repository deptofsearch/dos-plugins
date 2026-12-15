<?php
/**
 * The Real Estate Values Near Me style layer (decided 2026-12-15). It lives in this plugin, the
 * site's own, rather than in a plugin of its own or in DoS Toolkit: the classes are specific to
 * REVNM's n8n pages, and the Toolkit carries no site names. Same arrangement as the brand layer in
 * DoS - Agents for Best Real Estate Agents Near Me.
 *
 * Two layers, in one stylesheet (assets/revnm-styles.css):
 *
 * 1. Components. The --revnm- tokens on :root and the .revnm- classes that n8n's Process City,
 *    the roundups and the news box write into page content in place of inline hex. Always on
 *    while the plugin is active, because the pages depend on them once they are re-rendered.
 * 2. Site overrides. The style guide decisions applied over Themify Magazine: Open Sans body text
 *    instead of Verdana, and #2563eb wherever the site still paints #1a5fb4. Scoped under
 *    body.revnm-styles, so the filter that removes that class takes them all away at once.
 *
 * Filters, so either can be turned off without a release:
 *   dos_revnm_styles       (false) no stylesheet at all.
 *   dos_revnm_styles_site  (false) components only; the theme keeps its own fonts and blue.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function dos_mi_styles_enabled() {
	return (bool) apply_filters( 'dos_revnm_styles', true );
}

function dos_mi_styles_site_enabled() {
	return dos_mi_styles_enabled() && (bool) apply_filters( 'dos_revnm_styles_site', true );
}

function dos_mi_styles_enqueue() {
	if ( ! dos_mi_styles_enabled() ) {
		return;
	}
	wp_enqueue_style(
		'dos-mi-revnm-styles',
		plugin_dir_url( DOS_MI_FILE ) . 'assets/revnm-styles.css',
		array(),
		DOS_MI_VERSION
	);
}

function dos_mi_styles_body_class( $classes ) {
	if ( dos_mi_styles_site_enabled() ) {
		$classes[] = 'revnm-styles';
	}
	return $classes;
}
