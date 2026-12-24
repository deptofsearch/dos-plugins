<?php
/**
 * DoS - Market Images: the Washington, Oregon and California roundup posts live on their state hubs.
 *
 * /washington-home-values-by-city/ and /washington/ compete for the same searches, and so do Oregon's
 * and California's. Department of Search LLC chose one URL per search (2026-12-15): the post 301s to the
 * hub, and the hub carries the roundup.
 *
 * The monthly n8n workflow keeps writing the roundup to the post. The hub shows that post's content at
 * display time, below its own city list, so the hub is always as fresh as the last run and nothing saved
 * on either page is overwritten.
 *
 * - Both halves need the post and the hub to be published. If either is missing, nothing redirects.
 * - The redirecting posts leave the core sitemap.
 * - The filter `dos_mi_state_roundups` (false) turns all of it off, and the posts are back as they were.
 */

defined( 'ABSPATH' ) || exit;

/** Hub page slug => roundup post slug. */
function dos_mi_state_roundup_map() {
	return array(
		'washington' => 'washington-home-values-by-city',
		'oregon'     => 'oregon-home-values-by-city',
		'california' => 'california-home-values-by-city',
	);
}

/** True unless turned off with the `dos_mi_state_roundups` filter. */
function dos_mi_state_roundups_enabled() {
	return (bool) apply_filters( 'dos_mi_state_roundups', true );
}

/** The published roundup post for a hub slug, or null. */
function dos_mi_state_roundup_post( $hub_slug ) {
	$map = dos_mi_state_roundup_map();
	if ( ! isset( $map[ $hub_slug ] ) ) {
		return null;
	}
	$post = get_page_by_path( $map[ $hub_slug ], OBJECT, 'post' );
	return ( $post && 'publish' === $post->post_status && '' === (string) $post->post_password ) ? $post : null;
}

/** Hub URL a roundup post slug should redirect to, or '' for nowhere. */
function dos_mi_state_roundup_target( $post_slug ) {
	$hub_slug = array_search( (string) $post_slug, dos_mi_state_roundup_map(), true );
	if ( false === $hub_slug ) {
		return '';
	}
	$hub = get_page_by_path( $hub_slug );
	return ( $hub && 'publish' === $hub->post_status ) ? (string) get_permalink( $hub ) : '';
}

/** 301 a roundup post to its hub. Previews still open, so the post can be checked before publishing. */
function dos_mi_state_roundup_redirect() {
	if ( ! dos_mi_state_roundups_enabled() || ! is_singular( 'post' ) || is_preview() ) {
		return;
	}
	$post = get_queried_object();
	$to   = ( $post && 'publish' === $post->post_status ) ? dos_mi_state_roundup_target( $post->post_name ) : '';
	if ( '' === $to ) {
		return;
	}
	wp_safe_redirect( $to, 301 );
	exit;
}
add_action( 'template_redirect', 'dos_mi_state_roundup_redirect', 1 );

/** The hub's content with its roundup added below, and a link to it on top. */
function dos_mi_state_roundup_append( $content, $hub_slug ) {
	if ( ! dos_mi_state_roundups_enabled() || false !== strpos( $content, 'id="market-report"' ) ) {
		return $content;
	}
	$post = dos_mi_state_roundup_post( $hub_slug );
	if ( ! $post || '' === trim( (string) $post->post_content ) ) {
		return $content;
	}
	$jump = '<p class="revnm-report-link"><a href="#market-report">Compare sale prices by city in this month&#8217;s market report</a></p>';
	return $jump . $content . '<section id="market-report">' . do_blocks( $post->post_content ) . '</section>';
}

// After wpautop and do_shortcode, so the roundup's own HTML is left as the workflow wrote it.
add_filter(
	'the_content',
	function ( $content ) {
		if ( ! is_page() || ! in_the_loop() || get_the_ID() !== get_queried_object_id() ) {
			return $content;
		}
		return dos_mi_state_roundup_append( $content, (string) get_post_field( 'post_name', get_the_ID() ) );
	},
	22
);

/** wp_sitemaps_posts_query_args: a URL that redirects does not belong in the sitemap. */
function dos_mi_state_roundup_sitemap_args( $args, $post_type = '' ) {
	if ( 'post' !== $post_type || ! is_array( $args ) || ! dos_mi_state_roundups_enabled() ) {
		return $args;
	}
	foreach ( dos_mi_state_roundup_map() as $hub_slug => $post_slug ) {
		$post = dos_mi_state_roundup_post( $hub_slug );
		if ( $post && '' !== dos_mi_state_roundup_target( $post_slug ) ) {
			$args['post__not_in'][] = (int) $post->ID; // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- three IDs at most.
		}
	}
	return $args;
}
add_filter( 'wp_sitemaps_posts_query_args', 'dos_mi_state_roundup_sitemap_args', 10, 2 );
