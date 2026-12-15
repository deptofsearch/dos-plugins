<?php
/**
 * DoS - Market Images: which REVNM pages Google is asked to index, and 301s for the old city URLs.
 *
 * Why (2026-12-15): Google demoted realestatevaluesnearme.com site-wide on 2026-09-13 (impressions 40-80
 * a day to 0-4, average position about 25 to about 80, no manual action). The site had about 19,400
 * templated city pages, many built on a handful of sales, and about 970 near-identical "how X affects
 * Seattle home values" posts. Recovery means showing Google far fewer, better pages. City pages and
 * posts that fail the bar stay live for visitors and the city search, but get noindex, follow and leave
 * the core sitemap. The n8n pipeline decides which ones (10+ sales in 30 days and population 10,000+ for
 * cities) and sets the flag through revnm/v1/noindex, so a city comes back once it qualifies.
 *
 * - Meta `_revnm_noindex` = '1' on a page or post: noindex, follow, and not in wp-sitemap.
 * - POST revnm/v1/noindex {ids:[..], noindex:true|false, dry_run:true|false} sets or clears it in bulk.
 *   It writes post meta only, so the posts' modified dates do not change. dry_run defaults to true.
 * - GET revnm/v1/noindex returns the flagged IDs.
 * - 404s for the old /<city>-<st>-whats-my-home-worth/ URLs 301 to /<city>-<st>/ when that page is
 *   published, otherwise to the state hub (/washington/), otherwise /by-state/. A few one-off slugs are
 *   in dos_mi_old_slug_extra().
 *
 * The filter `dos_mi_index_control` (false) turns all of it off without a release: nothing is deleted,
 * the flags simply stop doing anything.
 */

defined( 'ABSPATH' ) || exit;

define( 'DOS_MI_NOINDEX_META', '_revnm_noindex' );

/** True unless turned off with the `dos_mi_index_control` filter. */
function dos_mi_index_control_enabled() {
	return (bool) apply_filters( 'dos_mi_index_control', true );
}

/** True when this post carries the noindex flag. */
function dos_mi_is_noindexed( $post_id ) {
	return '1' === (string) get_post_meta( (int) $post_id, DOS_MI_NOINDEX_META, true );
}

/** wp_robots: flagged pages and posts are noindex, follow, so links through them still count. */
function dos_mi_index_robots( $robots ) {
	if ( ! is_array( $robots ) || ! dos_mi_index_control_enabled() || ! is_singular() ) {
		return $robots;
	}
	if ( dos_mi_is_noindexed( get_queried_object_id() ) ) {
		unset( $robots['index'] );
		$robots['noindex'] = true;
		$robots['follow']  = true;
	}
	return $robots;
}
add_filter( 'wp_robots', 'dos_mi_index_robots', 20 );

/** wp_sitemaps_posts_query_args: leave flagged pages and posts out of the core sitemap. */
function dos_mi_index_sitemap_args( $args ) {
	if ( ! is_array( $args ) || ! dos_mi_index_control_enabled() ) {
		return $args;
	}
	$clause = array(
		'relation' => 'OR',
		array(
			'key'     => DOS_MI_NOINDEX_META,
			'compare' => 'NOT EXISTS',
		),
		array(
			'key'     => DOS_MI_NOINDEX_META,
			'value'   => '1',
			'compare' => '!=',
		),
	);
	$args['meta_query'] = isset( $args['meta_query'] ) && is_array( $args['meta_query'] )
		? array( 'relation' => 'AND', $args['meta_query'], $clause )
		: $clause;
	return $args;
}
add_filter( 'wp_sitemaps_posts_query_args', 'dos_mi_index_sitemap_args' );

/**
 * The bulk endpoint's work, without the REST plumbing. Returns what changed (or would change).
 *
 * @param array $ids     Post IDs.
 * @param bool  $noindex True sets the flag, false clears it.
 * @param bool  $dry_run True reports only.
 */
function dos_mi_noindex_apply( $ids, $noindex, $dry_run ) {
	$out = array(
		'dry_run'   => (bool) $dry_run,
		'noindex'   => (bool) $noindex,
		'changed'   => array(),
		'unchanged' => array(),
		'skipped'   => array(),
	);
	foreach ( array_unique( array_map( 'absint', (array) $ids ) ) as $id ) {
		$post = $id ? get_post( $id ) : null;
		if ( ! $post || ! in_array( $post->post_type, array( 'page', 'post' ), true ) ) {
			$out['skipped'][] = $id;
			continue;
		}
		if ( dos_mi_is_noindexed( $id ) === (bool) $noindex ) {
			$out['unchanged'][] = $id;
			continue;
		}
		$out['changed'][] = $id;
		if ( ! $dry_run ) {
			if ( $noindex ) {
				update_post_meta( $id, DOS_MI_NOINDEX_META, '1' );
			} else {
				delete_post_meta( $id, DOS_MI_NOINDEX_META );
			}
		}
	}
	$out['counts'] = array(
		'changed'   => count( $out['changed'] ),
		'unchanged' => count( $out['unchanged'] ),
		'skipped'   => count( $out['skipped'] ),
	);
	return $out;
}

/** POST revnm/v1/noindex. At most 500 IDs a call; dry_run unless the body says false. */
function dos_mi_rest_noindex_set( WP_REST_Request $req ) {
	$body = (array) $req->get_json_params();
	$ids  = isset( $body['ids'] ) ? (array) $body['ids'] : array();
	if ( count( $ids ) > 500 ) {
		return new WP_Error( 'dos_mi_too_many', 'At most 500 IDs per call.', array( 'status' => 400 ) );
	}
	$noindex = ! isset( $body['noindex'] ) || (bool) $body['noindex'];
	$dry_run = ! array_key_exists( 'dry_run', $body ) || false !== $body['dry_run'];
	return dos_mi_noindex_apply( $ids, $noindex, $dry_run );
}

/** GET revnm/v1/noindex: the flagged IDs. */
function dos_mi_rest_noindex_list() {
	global $wpdb;
	$ids = $wpdb->get_col(
		$wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = '1'", DOS_MI_NOINDEX_META )
	);
	$ids = array_map( 'intval', (array) $ids );
	return array(
		'count' => count( $ids ),
		'ids'   => $ids,
	);
}

add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'revnm/v1',
			'/noindex',
			array(
				array(
					'methods'             => 'GET',
					'permission_callback' => function () {
						return current_user_can( 'edit_others_posts' );
					},
					'callback'            => 'dos_mi_rest_noindex_list',
				),
				array(
					'methods'             => 'POST',
					'permission_callback' => function () {
						return current_user_can( 'edit_others_posts' );
					},
					'callback'            => 'dos_mi_rest_noindex_set',
				),
			)
		);
	}
);

/* ---------- 301s for the old city URLs ---------- */

/** Two-letter state code => state hub slug. */
function dos_mi_state_slugs() {
	return array(
		'al' => 'alabama', 'ak' => 'alaska', 'az' => 'arizona', 'ar' => 'arkansas', 'ca' => 'california',
		'co' => 'colorado', 'ct' => 'connecticut', 'de' => 'delaware', 'dc' => 'district-of-columbia',
		'fl' => 'florida', 'ga' => 'georgia', 'hi' => 'hawaii', 'id' => 'idaho', 'il' => 'illinois',
		'in' => 'indiana', 'ia' => 'iowa', 'ks' => 'kansas', 'ky' => 'kentucky', 'la' => 'louisiana',
		'me' => 'maine', 'md' => 'maryland', 'ma' => 'massachusetts', 'mi' => 'michigan', 'mn' => 'minnesota',
		'ms' => 'mississippi', 'mo' => 'missouri', 'mt' => 'montana', 'ne' => 'nebraska', 'nv' => 'nevada',
		'nh' => 'new-hampshire', 'nj' => 'new-jersey', 'nm' => 'new-mexico', 'ny' => 'new-york',
		'nc' => 'north-carolina', 'nd' => 'north-dakota', 'oh' => 'ohio', 'ok' => 'oklahoma', 'or' => 'oregon',
		'pa' => 'pennsylvania', 'ri' => 'rhode-island', 'sc' => 'south-carolina', 'sd' => 'south-dakota',
		'tn' => 'tennessee', 'tx' => 'texas', 'ut' => 'utah', 'vt' => 'vermont', 'va' => 'virginia',
		'wa' => 'washington', 'wv' => 'west-virginia', 'wi' => 'wisconsin', 'wy' => 'wyoming',
	);
}

/** One-off old slugs => the page slug they became. */
function dos_mi_old_slug_extra() {
	return array(
		'medina-wa-2' => 'medina-wa',
	);
}

/** Published page with this slug, or null. */
function dos_mi_published_page( $slug ) {
	$page = get_page_by_path( $slug );
	return ( $page && 'publish' === $page->post_status ) ? $page : null;
}

/**
 * Where an old single-segment slug should go, as a URL, or '' for nowhere.
 * Pure apart from the page lookups, so tests can call it directly.
 */
function dos_mi_old_slug_target( $slug ) {
	$slug  = strtolower( trim( (string) $slug, '/' ) );
	$extra = dos_mi_old_slug_extra();
	if ( isset( $extra[ $slug ] ) ) {
		$page = dos_mi_published_page( $extra[ $slug ] );
		return $page ? get_permalink( $page ) : '';
	}
	if ( ! preg_match( '/^([a-z0-9-]+)-([a-z]{2})-whats-my-home-worth$/', $slug, $m ) ) {
		return '';
	}
	$page = dos_mi_published_page( $m[1] . '-' . $m[2] );
	if ( $page ) {
		return get_permalink( $page );
	}
	$states = dos_mi_state_slugs();
	if ( isset( $states[ $m[2] ] ) ) {
		$hub = dos_mi_published_page( $states[ $m[2] ] );
		if ( $hub ) {
			return get_permalink( $hub );
		}
	}
	$all = dos_mi_published_page( 'by-state' );
	return $all ? get_permalink( $all ) : '';
}

/** The single path segment of this request, or '' when there are more (or none). */
function dos_mi_request_slug() {
	$path = '';
	if ( isset( $GLOBALS['wp'] ) && is_object( $GLOBALS['wp'] ) && isset( $GLOBALS['wp']->request ) && '' !== (string) $GLOBALS['wp']->request ) {
		$path = (string) $GLOBALS['wp']->request;
	} else {
		$path = (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- matched against a fixed pattern only.
	}
	$path = trim( $path, '/' );
	return ( '' === $path || false !== strpos( $path, '/' ) ) ? '' : $path;
}

/**
 * On a 404 for an old city URL, 301 to where it lives now.
 *
 * 1.8.1: runs on template_redirect (priority 1) and again from template_include, because on the live
 * site 1.8.0's template_redirect check never redirected: something on the stack marks the request 404
 * only after template_redirect. template_include is the last point before any output. Each 404 it sees
 * gets an X-DOS-Old-Slug header (redirect, nomatch or nested) so the live behaviour can be checked from
 * outside.
 */
function dos_mi_old_slug_redirect() {
	if ( ! dos_mi_index_control_enabled() || ! is_404() ) {
		return;
	}
	$slug = dos_mi_request_slug();
	if ( '' === $slug ) {
		dos_mi_old_slug_header( 'nested' );
		return;
	}
	$to = dos_mi_old_slug_target( $slug );
	if ( '' === $to ) {
		dos_mi_old_slug_header( 'nomatch' );
		return;
	}
	dos_mi_old_slug_header( 'redirect' );
	wp_safe_redirect( $to, 301 );
	exit;
}
add_action( 'template_redirect', 'dos_mi_old_slug_redirect', 1 );

/** template_include: the late second chance (see above). Returns the template untouched. */
function dos_mi_old_slug_late( $template ) {
	dos_mi_old_slug_redirect();
	return $template;
}
add_filter( 'template_include', 'dos_mi_old_slug_late', 1 );

function dos_mi_old_slug_header( $state ) {
	if ( ! headers_sent() ) {
		header( 'X-DOS-Old-Slug: ' . $state );
	}
}
