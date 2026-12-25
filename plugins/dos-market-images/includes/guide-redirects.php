<?php
/**
 * DoS - Market Images: older posts that a guide replaces 301 to the guide.
 *
 * Many thin posts covered the same few Seattle topics. Each guide answers one topic properly, so the
 * older posts on it send readers, and any links they earned, to the guide. Department of Search LLC
 * approved the guides on 2026-12-24.
 *
 * - An old post redirects only while its guide is published. A guide scheduled for later switches its
 *   redirects on by itself when it goes live, and unpublishing it switches them off.
 * - The old posts are not changed. They leave the core sitemap while they redirect.
 * - The filter `dos_mi_guide_redirects` (false) turns all of it off.
 */

defined( 'ABSPATH' ) || exit;

/** Guide post slug => the older post slugs it replaces. */
function dos_mi_guide_map() {
	return array(
		'seattle-adu-home-value' => array(
			'how-removing-owner-occupancy-rules-impacts-adu-property-values-in-seattle',
			'how-adu-friendly-development-policies-can-influence-seattle-property-values',
			'how-adu-policy-may-influence-single-family-home-values-in-seattle',
			'how-adu-supply-may-influence-neighborhood-home-prices-in-seattle',
			'how-detached-adu-laws-are-shaping-backyard-property-potential-in-seattle',
		),
		'seattle-property-tax' => array(
			'how-property-tax-law-changes-may-impact-home-values-in-seattle',
			'how-property-tax-caps-can-influence-home-values-in-seattle',
			'how-property-tax-increases-may-influence-home-values-in-seattle',
			'how-effective-property-tax-rates-impact-home-prices-in-seattle',
			'how-property-tax-policy-affects-home-prices-in-seattle',
			'how-reassessment-caps-shape-homeowner-behavior-and-home-values-in-seattle',
			'how-rising-tax-burdens-impact-seller-pricing-strategies-in-seattle',
			'how-municipal-tax-increases-affect-housing-demand-in-seattle',
			'how-remodeling-triggers-reassessment-and-impacts-property-values-in-seattle',
			'how-overlapping-taxing-authorities-affect-home-affordability-in-seattle',
			'how-property-tax-deferrals-for-seniors-influence-seattle-home-values-and-supply',
			'how-property-tax-exemption-laws-impact-housing-demand-in-seattle',
			'how-installment-payment-options-for-property-taxes-may-influence-home-values-in-seattle',
		),
		'seattle-home-prices-entry-level-vs-high-end' => array(
			'how-income-shocks-affect-entry-level-home-prices-in-seattle',
			'how-luxury-vs-entry-level-inventory-absorption-impacts-home-values-in-seattle',
			'how-starter-home-supply-shapes-entry-level-home-prices-in-seattle',
			'how-transit-premiums-impact-luxury-mid-market-and-entry-level-homes-in-seattle',
		),
	);
}

/** True unless turned off with the `dos_mi_guide_redirects` filter. */
function dos_mi_guide_redirects_enabled() {
	return (bool) apply_filters( 'dos_mi_guide_redirects', true );
}

/** URL of a guide when it is published and open to visitors, else ''. */
function dos_mi_guide_url( $guide_slug ) {
	$post = get_page_by_path( $guide_slug, OBJECT, 'post' );
	return ( $post && 'publish' === $post->post_status && '' === (string) $post->post_password ) ? (string) get_permalink( $post ) : '';
}

/** Guide URL an old post slug should redirect to, or '' for nowhere. */
function dos_mi_guide_target( $post_slug ) {
	foreach ( dos_mi_guide_map() as $guide_slug => $old_slugs ) {
		if ( in_array( (string) $post_slug, $old_slugs, true ) ) {
			return dos_mi_guide_url( $guide_slug );
		}
	}
	return '';
}

/** 301 an old post to its guide. Previews still open. */
function dos_mi_guide_redirect() {
	if ( ! dos_mi_guide_redirects_enabled() || ! is_singular( 'post' ) || is_preview() ) {
		return;
	}
	$post = get_queried_object();
	$to   = $post ? dos_mi_guide_target( $post->post_name ) : '';
	if ( '' === $to ) {
		return;
	}
	wp_safe_redirect( $to, 301 );
	exit;
}
add_action( 'template_redirect', 'dos_mi_guide_redirect', 1 );

/** wp_sitemaps_posts_query_args: a URL that redirects does not belong in the sitemap. */
function dos_mi_guide_sitemap_args( $args, $post_type = '' ) {
	if ( 'post' !== $post_type || ! is_array( $args ) || ! dos_mi_guide_redirects_enabled() ) {
		return $args;
	}
	foreach ( dos_mi_guide_map() as $guide_slug => $old_slugs ) {
		if ( '' === dos_mi_guide_url( $guide_slug ) ) {
			continue;
		}
		foreach ( $old_slugs as $slug ) {
			$post = get_page_by_path( $slug, OBJECT, 'post' );
			if ( $post ) {
				$args['post__not_in'][] = (int) $post->ID; // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- about twenty IDs.
			}
		}
	}
	return $args;
}
add_filter( 'wp_sitemaps_posts_query_args', 'dos_mi_guide_sitemap_args', 10, 2 );
