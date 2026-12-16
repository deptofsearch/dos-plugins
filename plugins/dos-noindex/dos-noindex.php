<?php
/**
 * Plugin Name: DoS Noindex
 * Description: Reversible noindex for individual posts on Real Estate Values Near Me. Flagged posts get "noindex, follow" (meta robots + X-Robots-Tag) and drop out of the core sitemap; they stay published and reachable. Manage under Tools → Noindex. Deactivating the plugin removes every noindex at once.
 * Plugin URI: https://github.com/deptofsearch/dos-plugins
 * Version: 1.1.0
 * Author: Department of Search
 * Text Domain: dos-noindex
 * Update URI: https://github.com/deptofsearch/dos-plugins
 * Requires at least: 5.8
 * Requires PHP: 7.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'DOS_NOINDEX_VERSION', '1.1.0' );
define( 'DOS_NOINDEX_META', 'revnm_noindex' );

// Not behind is_admin(): WP-Cron and the REST API run the update check too.
require_once __DIR__ . '/includes/class-dos-github-updater.php';

( new DOS_GitHub_Updater(
	array(
		'slug'        => 'dos-noindex',
		'basename'    => plugin_basename( __FILE__ ),
		'version'     => DOS_NOINDEX_VERSION,
		'name'        => 'DoS Noindex',
		'description' => 'Real Estate Values Near Me: reversible noindex for individual posts.',
	)
) )->boot();

add_action( 'init', function () {
	register_post_meta( 'post', DOS_NOINDEX_META, array(
		'type'          => 'boolean',
		'single'        => true,
		'default'       => false,
		'show_in_rest'  => true,
		'auth_callback' => function () {
			return current_user_can( 'edit_posts' );
		},
	) );
} );

function dos_noindex_is_flagged( $post_id ) {
	return (bool) get_post_meta( $post_id, DOS_NOINDEX_META, true );
}

// Meta robots on the single post.
add_filter( 'wp_robots', function ( $robots ) {
	if ( is_singular( 'post' ) && dos_noindex_is_flagged( get_queried_object_id() ) ) {
		// Drop the "index" another filter adds, so the tag isn't "index, …, noindex".
		unset( $robots['index'], $robots['max-image-preview'], $robots['max-snippet'], $robots['max-video-preview'] );
		$robots['noindex'] = true;
		$robots['follow']  = true;
	}
	return $robots;
}, PHP_INT_MAX );

// Same signal as a header, so it holds even if a theme drops wp_head().
add_action( 'template_redirect', function () {
	if ( is_singular( 'post' ) && dos_noindex_is_flagged( get_queried_object_id() ) ) {
		header( 'X-Robots-Tag: noindex, follow', true );
	}
} );

// Leave flagged posts out of wp-sitemap-posts-post-*.xml.
add_filter( 'wp_sitemaps_posts_query_args', function ( $args, $post_type ) {
	if ( 'post' !== $post_type ) {
		return $args;
	}
	$args['meta_query'] = array(
		'relation' => 'OR',
		array( 'key' => DOS_NOINDEX_META, 'compare' => 'NOT EXISTS' ),
		array( 'key' => DOS_NOINDEX_META, 'value' => '1', 'compare' => '!=' ),
	);
	return $args;
}, 10, 2 );

function dos_noindex_flagged_ids() {
	return array_map( 'intval', get_posts( array(
		'post_type'      => 'post',
		'post_status'    => 'any',
		'posts_per_page' => -1,
		'fields'         => 'ids',
		'meta_key'       => DOS_NOINDEX_META,
		'meta_value'     => '1',
		'no_found_rows'  => true,
	) ) );
}

/*
 * Bulk REST route, admin-only:
 *   GET  /wp-json/revnm/v1/noindex            → { count, ids }
 *   POST /wp-json/revnm/v1/noindex {ids, noindex: true|false}
 */
add_action( 'rest_api_init', function () {
	register_rest_route( 'revnm/v1', '/noindex', array(
		array(
			'methods'             => 'GET',
			'permission_callback' => function () {
				return current_user_can( 'manage_options' );
			},
			'callback'            => function () {
				$ids = dos_noindex_flagged_ids();
				return array( 'count' => count( $ids ), 'ids' => $ids );
			},
		),
		array(
			'methods'             => 'POST',
			'permission_callback' => function () {
				return current_user_can( 'manage_options' );
			},
			'callback'            => function ( WP_REST_Request $req ) {
				$ids  = array_filter( array_map( 'intval', (array) $req->get_param( 'ids' ) ) );
				$flag = rest_sanitize_boolean( $req->get_param( 'noindex' ) );
				$done = array();
				$skip = array();
				foreach ( $ids as $id ) {
					if ( 'post' !== get_post_type( $id ) ) {
						$skip[] = $id;
						continue;
					}
					if ( $flag ) {
						update_post_meta( $id, DOS_NOINDEX_META, '1' );
					} else {
						delete_post_meta( $id, DOS_NOINDEX_META );
					}
					$done[] = $id;
				}
				return array( 'noindex' => $flag, 'updated' => count( $done ), 'skipped' => $skip, 'total_flagged' => count( dos_noindex_flagged_ids() ) );
			},
		),
	) );
} );

// Tools → Noindex: count, list, and a one-click undo.
add_action( 'admin_menu', function () {
	add_management_page( 'DoS Noindex', 'Noindex', 'manage_options', 'dos-noindex', 'dos_noindex_admin_page' );
} );

function dos_noindex_admin_page() {
	if ( isset( $_POST['dos_noindex_clear'] ) && check_admin_referer( 'dos_noindex_clear' ) ) {
		delete_post_meta_by_key( DOS_NOINDEX_META );
		echo '<div class="notice notice-success"><p>Noindex removed from every post.</p></div>';
	}
	$ids = dos_noindex_flagged_ids();
	echo '<div class="wrap"><h1>DoS Noindex</h1>';
	printf( '<p><strong>%d</strong> posts are set to <code>noindex, follow</code> and left out of the sitemap. They stay published.</p>', count( $ids ) );
	echo '<form method="post">';
	wp_nonce_field( 'dos_noindex_clear' );
	echo '<p><button class="button" name="dos_noindex_clear" value="1" onclick="return confirm(\'Remove noindex from all posts?\')">Remove noindex from all posts</button></p></form>';
	if ( $ids ) {
		echo '<details><summary>Show flagged posts</summary><ol>';
		foreach ( $ids as $id ) {
			printf( '<li><a href="%s">%s</a></li>', esc_url( get_edit_post_link( $id ) ), esc_html( get_the_title( $id ) ) );
		}
		echo '</ol></details>';
	}
	echo '</div>';
}
