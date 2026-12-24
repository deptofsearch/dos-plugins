<?php
/**
 * DoS - Market Images: keeps realestatevaluesnearme.com brand only. The site must not name an individual.
 *
 * 1. Accounts aren't listed in public: no users sitemap, and /wp/v2/users answers only signed-in users.
 *    Off switch: add_filter( 'dos_mi_hide_accounts', '__return_false' ).
 *
 * 2. POST revnm/v1/media-prefix swaps a filename prefix on uploaded images, for generated images that
 *    arrived with their creator's name in front. The prefixes are parameters and are never written here,
 *    because this file is publicly readable on the site.
 *
 *    The old and new prefix must be the same length. Theme builder data and widgets are stored as
 *    serialized PHP, which records string lengths, so an equal-length swap is safe to do directly in SQL.
 *    Swapping the two prefixes in a second run undoes the first.
 *
 *    Steps, each a dry run unless dry_run is literally false:
 *    - files:    renames up to `limit` attachments' files after ID `after`. Old addresses 301 to the new
 *                ones from the first rename on, so no image is ever missing.
 *    - database: replaces the prefix in one table for the ID range `min` to `max`. Refuses to run while
 *                any file is still to be renamed.
 *    - finish:   clears the object cache.
 */

defined( 'ABSPATH' ) || exit;

define( 'DOS_MI_PREFIXES', 'dos_mi_media_prefixes' );

/* ---------- 1. accounts ---------- */

function dos_mi_hide_accounts() {
	return (bool) apply_filters( 'dos_mi_hide_accounts', true );
}

function dos_mi_no_users_sitemap( $provider, $name ) {
	return ( 'users' === $name && dos_mi_hide_accounts() ) ? false : $provider;
}
add_filter( 'wp_sitemaps_add_provider', 'dos_mi_no_users_sitemap', 10, 2 );

function dos_mi_no_public_users_route( $endpoints ) {
	if ( is_user_logged_in() || ! dos_mi_hide_accounts() ) {
		return $endpoints;
	}
	foreach ( array_keys( $endpoints ) as $route ) {
		if ( 0 === strpos( $route, '/wp/v2/users' ) ) {
			unset( $endpoints[ $route ] );
		}
	}
	return $endpoints;
}
add_filter( 'rest_endpoints', 'dos_mi_no_public_users_route' );

/* ---------- 2. filename prefix ---------- */

/** An error message, or '' when the pair is usable. */
function dos_mi_prefix_problem( $from, $to ) {
	foreach ( array( $from, $to ) as $p ) {
		if ( ! preg_match( '/^[A-Za-z0-9_-]{8,40}$/', $p ) ) {
			return 'Prefixes must be 8 to 40 letters, digits, hyphens or underscores.';
		}
	}
	if ( strlen( $from ) !== strlen( $to ) ) {
		return 'Both prefixes must be the same length.';
	}
	return strtolower( $from ) === strtolower( $to ) ? 'The prefixes are the same.' : '';
}

/** Attachments whose file starts with $from: ID => path relative to uploads. */
function dos_mi_prefix_attachments( $from, $after = 0, $limit = 0 ) {
	global $wpdb;
	$sql  = "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value LIKE %s AND post_id > %d ORDER BY post_id";
	$rows = $wpdb->get_results( $wpdb->prepare( $sql, '%' . $wpdb->esc_like( $from ) . '%', $after ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	$out  = array();
	foreach ( (array) $rows as $r ) {
		if ( 0 === strpos( wp_basename( $r['meta_value'] ), $from ) ) {
			$out[ (int) $r['post_id'] ] = $r['meta_value'];
		}
	}
	return $limit ? array_slice( $out, 0, $limit, true ) : $out;
}

/** Every file on disk that belongs to one upload: the original, its sizes and copies in other formats. */
function dos_mi_prefix_files( $dir, $name ) {
	$stem  = preg_replace( '/(-scaled)?\.[A-Za-z0-9]+$/', '', $name );
	$match = '/^' . preg_quote( $stem, '/' ) . '(-scaled|-rotated|-e\d+)?(-\d+x\d+)?(\.[A-Za-z0-9]+)+$/';
	$out   = array();
	foreach ( (array) @scandir( $dir ) as $f ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a missing folder is reported as no files.
		if ( is_string( $f ) && preg_match( $match, $f ) ) {
			$out[] = $f;
		}
	}
	return $out;
}

/** Remember the pair, so old addresses redirect. Undoing a rename drops the pair it undoes. */
function dos_mi_prefix_remember( $from, $to ) {
	$pairs = array();
	foreach ( (array) get_option( DOS_MI_PREFIXES, array() ) as $p ) {
		if ( is_array( $p ) && 2 === count( $p ) && $p[0] !== $from && $p[0] !== $to ) {
			$pairs[] = $p;
		}
	}
	$pairs[] = array( $from, $to );
	update_option( DOS_MI_PREFIXES, $pairs, false );
}

function dos_mi_prefix_step_files( $from, $to, $after, $limit, $dry_run ) {
	$base = wp_get_upload_dir()['basedir'];
	$out  = array( 'attachments' => 0, 'files' => 0, 'missing' => array(), 'errors' => array(), 'next' => 0 );
	$jobs = dos_mi_prefix_attachments( $from, $after, $limit );
	if ( ! $dry_run && $jobs ) {
		dos_mi_prefix_remember( $from, $to );
	}
	foreach ( $jobs as $id => $rel ) {
		$dir         = $base . '/' . dirname( $rel );
		$files       = dos_mi_prefix_files( $dir, wp_basename( $rel ) );
		$out['next'] = $id;
		++$out['attachments'];
		if ( ! $files ) {
			// Already renamed by an earlier run, or genuinely gone.
			if ( ! file_exists( $dir . '/' . $to . substr( wp_basename( $rel ), strlen( $from ) ) ) ) {
				$out['missing'][] = $id;
			}
			continue;
		}
		foreach ( $files as $f ) {
			$new = $dir . '/' . $to . substr( $f, strlen( $from ) );
			if ( file_exists( $new ) ) {
				$out['errors'][] = "$id: target exists for $f";
				continue;
			}
			if ( ! $dry_run && ! rename( $dir . '/' . $f, $new ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
				$out['errors'][] = "$id: could not rename $f";
				continue;
			}
			++$out['files'];
		}
	}
	return $out;
}

/** Table => ID column and the columns that can hold a filename. */
function dos_mi_prefix_tables() {
	global $wpdb;
	return array(
		'posts'    => array( $wpdb->posts, 'ID', array( 'post_content', 'post_excerpt', 'post_title', 'guid', 'post_name' ) ),
		'postmeta' => array( $wpdb->postmeta, 'meta_id', array( 'meta_value' ) ),
		'termmeta' => array( $wpdb->termmeta, 'meta_id', array( 'meta_value' ) ),
		'options'  => array( $wpdb->options, 'option_id', array( 'option_value' ) ),
	);
}

function dos_mi_prefix_step_database( $from, $to, $table, $min, $max, $dry_run ) {
	global $wpdb;
	list( $name, $key, $cols ) = dos_mi_prefix_tables()[ $table ];
	$out                       = array( 'table' => $table, 'rows' => array(), 'errors' => array() );
	foreach ( $cols as $col ) {
		// Slugs are lowercase copies of the filename.
		$a     = 'post_name' === $col ? strtolower( $from ) : $from;
		$b     = 'post_name' === $col ? strtolower( $to ) : $to;
		$where = $wpdb->prepare( "$key BETWEEN %d AND %d AND $col LIKE %s", $min, $max, '%' . $wpdb->esc_like( $a ) . '%' ); // phpcs:ignore WordPress.DB.PreparedSQL -- names come from dos_mi_prefix_tables().
		if ( 'options' === $table ) {
			$where .= $wpdb->prepare( ' AND option_name <> %s', DOS_MI_PREFIXES );
		}
		if ( $dry_run ) {
			$n = $wpdb->get_var( "SELECT COUNT(*) FROM $name WHERE $where" ); // phpcs:ignore WordPress.DB.PreparedSQL
		} else {
			$n = $wpdb->query( $wpdb->prepare( "UPDATE $name SET $col = REPLACE( $col, %s, %s ) WHERE ", $a, $b ) . $where ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
		if ( false === $n || null === $n ) {
			$out['errors'][] = "$col: " . $wpdb->last_error;
			continue;
		}
		$out['rows'][ $col ] = (int) $n;
	}
	return $out;
}

/** True when every attachment that still carries $from in the database has its file renamed. */
function dos_mi_prefix_files_done( $from, $to ) {
	$base = wp_get_upload_dir()['basedir'];
	foreach ( dos_mi_prefix_attachments( $from ) as $rel ) {
		if ( file_exists( $base . '/' . $rel ) ) {
			return false;
		}
	}
	return true;
}

function dos_mi_rest_media_prefix( WP_REST_Request $req ) {
	global $wpdb;
	$b       = (array) $req->get_json_params();
	$from    = isset( $b['from'] ) ? (string) $b['from'] : '';
	$to      = isset( $b['to'] ) ? (string) $b['to'] : '';
	$step    = isset( $b['step'] ) ? (string) $b['step'] : '';
	$dry_run = ! array_key_exists( 'dry_run', $b ) || false !== $b['dry_run'];
	$problem = dos_mi_prefix_problem( $from, $to );
	if ( $problem ) {
		return new WP_Error( 'dos_mi_prefix', $problem, array( 'status' => 400 ) );
	}
	if ( 'files' === $step ) {
		$limit = min( 100, max( 1, isset( $b['limit'] ) ? absint( $b['limit'] ) : 50 ) );
		$out   = dos_mi_prefix_step_files( $from, $to, isset( $b['after'] ) ? absint( $b['after'] ) : 0, $limit, $dry_run );
	} elseif ( 'database' === $step ) {
		$table = isset( $b['table'] ) ? (string) $b['table'] : '';
		if ( ! isset( dos_mi_prefix_tables()[ $table ], $b['min'], $b['max'] ) ) {
			return new WP_Error( 'dos_mi_prefix', 'Unknown table, or no ID range.', array( 'status' => 400 ) );
		}
		if ( ! $dry_run && ! dos_mi_prefix_files_done( $from, $to ) ) {
			return new WP_Error( 'dos_mi_prefix', 'Rename the files first.', array( 'status' => 409 ) );
		}
		$out = dos_mi_prefix_step_database( $from, $to, $table, absint( $b['min'] ), absint( $b['max'] ), $dry_run );
	} elseif ( 'finish' === $step ) {
		$out = array( 'left' => count( dos_mi_prefix_attachments( $from ) ), 'max' => array() );
		foreach ( dos_mi_prefix_tables() as $t => $d ) {
			$out['max'][ $t ] = (int) $wpdb->get_var( "SELECT MAX({$d[1]}) FROM {$d[0]}" ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
		if ( ! $dry_run ) {
			wp_cache_flush();
		}
	} else {
		return new WP_Error( 'dos_mi_prefix', 'step must be files, database or finish.', array( 'status' => 400 ) );
	}
	return array( 'step' => $step, 'dry_run' => $dry_run ) + $out;
}

add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'revnm/v1',
			'/media-prefix',
			array(
				'methods'             => 'POST',
				'permission_callback' => function () {
					return current_user_can( 'manage_options' );
				},
				'callback'            => 'dos_mi_rest_media_prefix',
			)
		);
	}
);

/** The new address for a renamed upload's old address, or ''. */
function dos_mi_prefix_target( $path ) {
	$up   = wp_get_upload_dir();
	$root = (string) wp_parse_url( $up['baseurl'], PHP_URL_PATH ) . '/';
	$path = rawurldecode( (string) $path );
	if ( 0 !== strpos( $path, $root ) || false !== strpos( $path, '..' ) ) {
		return '';
	}
	$rel  = substr( $path, strlen( $root ) );
	$name = wp_basename( $rel );
	foreach ( (array) get_option( DOS_MI_PREFIXES, array() ) as $p ) {
		if ( is_array( $p ) && 2 === count( $p ) && 0 === strpos( $name, $p[0] ) ) {
			$new = dirname( $rel ) . '/' . $p[1] . substr( $name, strlen( $p[0] ) );
			return is_file( $up['basedir'] . '/' . $new ) ? $up['baseurl'] . '/' . $new : '';
		}
	}
	return '';
}

/** On a 404 for a renamed upload, 301 to its new address. Runs twice for the reason given in index-control.php. */
function dos_mi_prefix_redirect() {
	if ( ! is_404() ) {
		return;
	}
	$to = dos_mi_prefix_target( wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- only ever compared with stored prefixes and an existing file.
	if ( '' === $to ) {
		return;
	}
	wp_safe_redirect( $to, 301 );
	exit;
}
add_action( 'template_redirect', 'dos_mi_prefix_redirect', 1 );

function dos_mi_prefix_redirect_late( $template ) {
	dos_mi_prefix_redirect();
	return $template;
}
add_filter( 'template_include', 'dos_mi_prefix_redirect_late', 1 );
