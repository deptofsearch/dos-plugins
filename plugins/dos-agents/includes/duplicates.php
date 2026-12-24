<?php
/**
 * Places that were given two city pages: the second address redirects to the one kept.
 *
 * Ten places were live twice in December 2026, under a plain name and a "Township" name (Brick and Brick
 * Township, NJ) or under a misspelling (Westchester, OH). The two pages of a pair compete with each other in
 * search and list the same place twice on the homepage and the state hub.
 *
 * The page with more agents is kept; when both have the same number, the plain name is kept. Nothing is written:
 * the duplicate pages stay published with their content and agents. `dos_agents_duplicates` (an empty array)
 * brings all ten back without a release, and removing one line here brings one back.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Duplicate page slug => array( its page ID, the slug of the page kept ). */
function dos_agents_duplicates() {
	return (array) apply_filters(
		'dos_agents_duplicates',
		array(
			'in-hamilton-nj'              => array( 28222, 'in-hamilton-township-nj' ),
			'in-westchester-oh'           => array( 63640, 'in-west-chester-oh' ),
			'in-macomb-township-mi'       => array( 63481, 'in-macomb-mi' ),
			'in-brick-township-nj'        => array( 101493, 'in-brick-nj' ),
			'in-cranberry-pa'             => array( 25992, 'in-cranberry-township-pa' ),
			'in-chesterfield-township-mi' => array( 63469, 'in-chesterfield-mi' ),
			'in-grove-oh'                 => array( 63618, 'in-grove-city-oh' ),
			'in-monroe-nj'                => array( 101505, 'in-monroe-township-nj' ),
			'in-manalapan-township-nj'    => array( 63528, 'in-manalapan-nj' ),
			'in-wall-township-nj'         => array( 63546, 'in-wall-nj' ),
		)
	);
}

/** The published page a duplicate gives way to, or null when $slug is not a duplicate or that page is not live. */
function dos_agents_duplicate_target( $slug ) {
	$dups = dos_agents_duplicates();
	$slug = (string) $slug;
	if ( ! isset( $dups[ $slug ][1] ) || isset( $dups[ $dups[ $slug ][1] ] ) ) {
		return null; // Not a duplicate, or a chain, which could loop.
	}
	$page = get_page_by_path( $dups[ $slug ][1], OBJECT, 'page' );
	return $page instanceof WP_Post && 'publish' === $page->post_status ? $page : null;
}

/** template_redirect: a duplicate city page sends the visitor to the page kept. */
function dos_agents_duplicate_redirect() {
	if ( ! is_page() ) {
		return;
	}
	$post = get_queried_object();
	if ( ! $post instanceof WP_Post ) {
		return;
	}
	$target = dos_agents_duplicate_target( $post->post_name );
	if ( null === $target ) {
		return;
	}
	wp_safe_redirect( get_permalink( $target ), 301 );
	exit;
}

/** Drops the duplicates from the city index as it is read; the stored index keeps them. Keys are city slugs. */
function dos_agents_duplicates_drop( array $index ) {
	foreach ( array_keys( dos_agents_duplicates() ) as $page_slug ) {
		$slug = dos_agents_city_slug_from_page( $page_slug );
		if ( isset( $index[ $slug ] ) && null !== dos_agents_duplicate_target( $page_slug ) ) {
			unset( $index[ $slug ] );
		}
	}
	return $index;
}

/** wp_sitemaps_posts_query_args: a redirecting address does not belong in the sitemap. */
function dos_agents_duplicates_sitemap_args( $args, $post_type ) {
	if ( 'page' !== $post_type ) {
		return $args;
	}
	$ids = array();
	foreach ( dos_agents_duplicates() as $slug => $dup ) {
		if ( null !== dos_agents_duplicate_target( $slug ) ) {
			$ids[] = (int) $dup[0];
		}
	}
	if ( $ids ) {
		$args['post__not_in'] = array_merge( isset( $args['post__not_in'] ) ? (array) $args['post__not_in'] : array(), $ids );
	}
	return $args;
}
