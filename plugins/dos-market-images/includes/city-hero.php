<?php
/**
 * City page v2: a hero image above the page's data panel, added at display time.
 *
 * Department of Search LLC picked the "Cards" look for template v2 (2026-12-16), which opens with the place's WPA
 * poster. The page content stays as Process City writes it; this filter puts the image in front
 * of <div class="revnm-city revnm-city--v2"> on the way out:
 *
 * - the city's own image when Tools > Market Images has one for this page (and it isn't hidden),
 * - otherwise the state's image, found from the page's breadcrumb link (/washington/),
 * - nothing when the page has a featured image (the theme already prints it) or neither exists.
 *
 * Off switch without a release: add_filter( 'dos_mi_city_hero', '__return_false' ).
 * Styling (.revnm-hero) lives in DoS REVNM Styles 0.3.0.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The image item (city first, then state) for a v2 city page, or null.
 *
 * @param string $content Page content.
 * @param int    $page_id Page ID.
 */
function dos_mi_city_hero_item( $content, $page_id ) {
	$data = dos_mi_data();
	foreach ( $data['cities'] as $c ) {
		if ( ! empty( $c['page_id'] ) && (int) $c['page_id'] === (int) $page_id && empty( $c['hidden'] ) && ! empty( $c['attachment_id'] ) ) {
			return $c;
		}
	}
	if ( ! preg_match( '#<nav class="revnm-crumbs"[^>]*>.*?<a href="[^"]*?/([a-z0-9-]+)/">#s', $content, $m ) ) {
		return null;
	}
	foreach ( $data['states'] as $st ) {
		if ( isset( $st['slug'] ) && $st['slug'] === $m[1] && empty( $st['hidden'] ) && ! empty( $st['attachment_id'] ) ) {
			return $st;
		}
	}
	return null;
}

/**
 * Adds the hero in front of the v2 panel. Pure apart from the WordPress lookups, so tests can call it.
 *
 * @param string $content Page content.
 * @param int    $page_id Page ID.
 */
function dos_mi_city_hero( $content, $page_id ) {
	$at = strpos( $content, '<div class="revnm-city revnm-city--v2"' );
	if ( false === $at || false !== strpos( $content, 'class="revnm-hero"' ) ) {
		return $content;
	}
	if ( ! apply_filters( 'dos_mi_city_hero', true ) || has_post_thumbnail( $page_id ) ) {
		return $content;
	}
	$item = dos_mi_city_hero_item( $content, $page_id );
	if ( ! $item ) {
		return $content;
	}
	$label = isset( $item['label'] ) ? $item['label'] : '';
	$img   = dos_mi_img( (int) $item['attachment_id'], $label ? 'Illustration of ' . $label : '', '(max-width: 900px) 100vw, 848px' );
	if ( ! $img ) {
		return $content;
	}
	// Above the fold: load it right away.
	$img = str_replace( 'loading="lazy"', 'loading="eager" fetchpriority="high"', $img );
	return substr( $content, 0, $at ) . '<figure class="revnm-hero">' . $img . '</figure>' . substr( $content, $at );
}

add_filter(
	'the_content',
	function ( $content ) {
		static $done = false;
		if ( $done || ! in_the_loop() || ! is_page() ) {
			return $content;
		}
		$new = dos_mi_city_hero( $content, get_the_ID() );
		if ( $new !== $content ) {
			$done = true;
		}
		return $new;
	},
	21
);
