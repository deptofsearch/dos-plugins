<?php
/**
 * REVNM's brand layer. Each site keeps its styles in its own dos-<site>-styles plugin and fills in
 * the shared --dos- tokens there, so shared plugins carry no site's colors (Department of Search LLC's call,
 * 2026-12-15; docs/plugin-architecture.md).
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

function dos_revnm_styles_enabled() {
	return (bool) apply_filters( 'dos_revnm_styles', true );
}

function dos_revnm_styles_site_enabled() {
	return dos_revnm_styles_enabled() && (bool) apply_filters( 'dos_revnm_styles_site', true );
}

function dos_revnm_styles_enqueue() {
	if ( ! dos_revnm_styles_enabled() ) {
		return;
	}
	wp_enqueue_style(
		'dos-revnm-styles',
		plugin_dir_url( DOS_REVNM_STYLES_FILE ) . 'assets/revnm-styles.css',
		array(),
		DOS_REVNM_STYLES_VERSION
	);
}

function dos_revnm_styles_body_class( $classes ) {
	if ( dos_revnm_styles_site_enabled() ) {
		$classes[] = 'revnm-styles';
	}
	return $classes;
}
