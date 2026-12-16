<?php
/**
 * Plugin Name: DoS Market News
 * Description: "Recent housing news" box for Real Estate Values Near Me city pages. News items live in post meta (revnm_news), so n8n re-renders of page content never wipe them. Pushed over REST (revnm/v1/news); shown by a the_content filter for items under 60 days old. Settings under Tools → DoS Market News.
 * Plugin URI: https://github.com/deptofsearch/dos-plugins
 * Version: 0.2.0
 * Author: Department of Search
 * Text Domain: dos-market-news
 * Update URI: https://github.com/deptofsearch/dos-plugins
 * Requires at least: 5.8
 * Requires PHP: 7.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'DOS_MARKET_NEWS_VERSION', '0.2.0' );
define( 'DOS_MARKET_NEWS_META', 'revnm_news' );
define( 'DOS_MARKET_NEWS_META_UPDATED', 'revnm_news_updated' );
define( 'DOS_MARKET_NEWS_OPTION', 'revnm_news_enabled' );
define( 'DOS_MARKET_NEWS_MAX_ITEMS', 5 );
define( 'DOS_MARKET_NEWS_MAX_AGE_DAYS', 60 );
define( 'DOS_MARKET_NEWS_MAX_BATCH', 50 );

// Not behind is_admin(): WP-Cron and the REST API run the update check too.
require_once __DIR__ . '/includes/class-dos-github-updater.php';

( new DOS_GitHub_Updater(
	array(
		'slug'        => 'dos-market-news',
		'basename'    => plugin_basename( __FILE__ ),
		'version'     => DOS_MARKET_NEWS_VERSION,
		'name'        => 'DoS Market News',
		'description' => 'Real Estate Values Near Me: the recent housing news box on city pages.',
	)
) )->boot();

/* ------------------------------------------------------------------ *
 * Sanitizing
 * ------------------------------------------------------------------ */

function dos_market_news_cut( $text, $max ) {
	$text = sanitize_text_field( (string) $text );
	if ( function_exists( 'mb_substr' ) ) {
		return trim( mb_substr( $text, 0, $max ) );
	}
	return trim( substr( $text, 0, $max ) );
}

function dos_market_news_valid_date( $date ) {
	if ( ! is_string( $date ) || ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m ) ) {
		return false;
	}
	return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
}

/**
 * True when the URL is http(s) and on this site's host.
 */
function dos_market_news_same_site( $url ) {
	$host = wp_parse_url( $url, PHP_URL_HOST );
	$home = wp_parse_url( home_url(), PHP_URL_HOST );
	if ( ! $host || ! $home ) {
		return false;
	}
	$strip = function ( $h ) {
		return preg_replace( '/^www\./', '', strtolower( $h ) );
	};
	return $strip( $host ) === $strip( $home );
}

/**
 * Cleans a list of raw items. Items missing title, a valid http(s) url or a valid
 * YYYY-MM-DD publishedAt are dropped. Capped at 5.
 */
function dos_market_news_sanitize_items( $items ) {
	$out = array();
	if ( ! is_array( $items ) ) {
		return $out;
	}
	foreach ( $items as $raw ) {
		if ( ! is_array( $raw ) ) {
			continue;
		}
		$title = dos_market_news_cut( isset( $raw['title'] ) ? $raw['title'] : '', 200 );
		$url   = esc_url_raw( isset( $raw['url'] ) ? trim( (string) $raw['url'] ) : '', array( 'http', 'https' ) );
		$date  = isset( $raw['publishedAt'] ) ? trim( (string) $raw['publishedAt'] ) : '';
		if ( '' === $title || '' === $url || ! dos_market_news_valid_date( $date ) ) {
			continue;
		}
		$item = array(
			'title'       => $title,
			'url'         => $url,
			'source'      => dos_market_news_cut( isset( $raw['source'] ) ? $raw['source'] : '', 100 ),
			'publishedAt' => $date,
			'summary'     => dos_market_news_cut( isset( $raw['summary'] ) ? $raw['summary'] : '', 400 ),
			'impact'      => dos_market_news_cut( isset( $raw['impact'] ) ? $raw['impact'] : '', 160 ),
		);
		if ( ! empty( $raw['roundupUrl'] ) ) {
			$ru = esc_url_raw( trim( (string) $raw['roundupUrl'] ), array( 'http', 'https' ) );
			if ( '' !== $ru && dos_market_news_same_site( $ru ) ) {
				$item['roundupUrl']   = $ru;
				$item['roundupTitle'] = dos_market_news_cut( isset( $raw['roundupTitle'] ) ? $raw['roundupTitle'] : '', 160 );
			}
		}
		$out[] = $item;
		if ( count( $out ) >= DOS_MARKET_NEWS_MAX_ITEMS ) {
			break;
		}
	}
	return $out;
}

/**
 * Stores items for a page. Returns the saved list. Empty list clears the items.
 */
function dos_market_news_save( $page_id, $items ) {
	$clean = dos_market_news_sanitize_items( $items );
	if ( $clean ) {
		update_post_meta( $page_id, DOS_MARKET_NEWS_META, $clean );
	} else {
		delete_post_meta( $page_id, DOS_MARKET_NEWS_META );
	}
	update_post_meta( $page_id, DOS_MARKET_NEWS_META_UPDATED, gmdate( 'c' ) );
	return $clean;
}

/* ------------------------------------------------------------------ *
 * REST
 * ------------------------------------------------------------------ */

/**
 * Null when allowed, otherwise an error string.
 */
function dos_market_news_page_error( $page_id ) {
	$page_id = (int) $page_id;
	if ( $page_id <= 0 ) {
		return 'pageId is required';
	}
	$post = get_post( $page_id );
	if ( ! $post || 'page' !== $post->post_type ) {
		return 'pageId is not a page';
	}
	if ( ! current_user_can( 'edit_post', $page_id ) ) {
		return 'not allowed to edit this page';
	}
	return null;
}

function dos_market_news_rest_permission( WP_REST_Request $request ) {
	$err = dos_market_news_page_error( $request->get_param( 'pageId' ) );
	if ( null === $err ) {
		return true;
	}
	if ( ! is_user_logged_in() ) {
		return new WP_Error( 'rest_forbidden', 'Authentication required.', array( 'status' => 401 ) );
	}
	return new WP_Error( 'rest_forbidden', $err, array( 'status' => 403 ) );
}

add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'revnm/v1',
			'/news',
			array(
				array(
					'methods'             => 'POST',
					'permission_callback' => 'dos_market_news_rest_permission',
					'callback'            => function ( WP_REST_Request $request ) {
						$page_id = (int) $request->get_param( 'pageId' );
						$items   = $request->get_param( 'items' );
						if ( ! is_array( $items ) ) {
							return new WP_Error( 'bad_items', 'items must be an array', array( 'status' => 400 ) );
						}
						$saved = dos_market_news_save( $page_id, $items );
						return array(
							'ok'      => true,
							'pageId'  => $page_id,
							'saved'   => count( $saved ),
							'dropped' => max( 0, count( $items ) - count( $saved ) ),
							'updated' => get_post_meta( $page_id, DOS_MARKET_NEWS_META_UPDATED, true ),
						);
					},
				),
				array(
					'methods'             => 'GET',
					'permission_callback' => 'dos_market_news_rest_permission',
					'callback'            => function ( WP_REST_Request $request ) {
						$page_id = (int) $request->get_param( 'pageId' );
						$items   = get_post_meta( $page_id, DOS_MARKET_NEWS_META, true );
						return array(
							'pageId'  => $page_id,
							'items'   => is_array( $items ) ? array_values( $items ) : array(),
							'updated' => (string) get_post_meta( $page_id, DOS_MARKET_NEWS_META_UPDATED, true ),
						);
					},
				),
			)
		);

		register_rest_route(
			'revnm/v1',
			'/news/batch',
			array(
				'methods'             => 'POST',
				'permission_callback' => function () {
					if ( ! is_user_logged_in() ) {
						return new WP_Error( 'rest_forbidden', 'Authentication required.', array( 'status' => 401 ) );
					}
					return current_user_can( 'edit_pages' ); // per-page check happens in the callback
				},
				'callback'            => function ( WP_REST_Request $request ) {
					$pages = $request->get_param( 'pages' );
					if ( ! is_array( $pages ) ) {
						return new WP_Error( 'bad_pages', 'pages must be an array', array( 'status' => 400 ) );
					}
					if ( count( $pages ) > DOS_MARKET_NEWS_MAX_BATCH ) {
						return new WP_Error( 'too_many', 'max ' . DOS_MARKET_NEWS_MAX_BATCH . ' pages per call', array( 'status' => 400 ) );
					}
					$results = array();
					$ok      = 0;
					foreach ( $pages as $entry ) {
						$page_id = is_array( $entry ) && isset( $entry['pageId'] ) ? (int) $entry['pageId'] : 0;
						$items   = is_array( $entry ) && isset( $entry['items'] ) ? $entry['items'] : null;
						$err     = dos_market_news_page_error( $page_id );
						if ( null === $err && ! is_array( $items ) ) {
							$err = 'items must be an array';
						}
						if ( null !== $err ) {
							$results[] = array( 'pageId' => $page_id, 'ok' => false, 'error' => $err );
							continue;
						}
						$saved     = dos_market_news_save( $page_id, $items );
						$results[] = array( 'pageId' => $page_id, 'ok' => true, 'saved' => count( $saved ) );
						$ok++;
					}
					return array(
						'ok'      => $ok,
						'failed'  => count( $results ) - $ok,
						'results' => $results,
					);
				},
			)
		);
	}
);

/* ------------------------------------------------------------------ *
 * Rendering
 * ------------------------------------------------------------------ */

function dos_market_news_enabled() {
	return (bool) get_option( DOS_MARKET_NEWS_OPTION, 1 );
}

/**
 * Items for a page that are within the last 60 days, newest first, max 5.
 */
function dos_market_news_fresh_items( $page_id ) {
	$items = get_post_meta( $page_id, DOS_MARKET_NEWS_META, true );
	if ( ! is_array( $items ) ) {
		return array();
	}
	$cutoff = gmdate( 'Y-m-d', time() - DOS_MARKET_NEWS_MAX_AGE_DAYS * DAY_IN_SECONDS );
	$today  = gmdate( 'Y-m-d', time() + DAY_IN_SECONDS ); // tolerate timezone skew, not far-future dates
	$fresh  = array();
	foreach ( $items as $item ) {
		if ( ! is_array( $item ) || empty( $item['title'] ) || empty( $item['url'] ) || empty( $item['publishedAt'] ) ) {
			continue;
		}
		if ( $item['publishedAt'] < $cutoff || $item['publishedAt'] > $today ) {
			continue;
		}
		$fresh[] = $item;
	}
	usort(
		$fresh,
		function ( $a, $b ) {
			return strcmp( $b['publishedAt'], $a['publishedAt'] );
		}
	);
	return array_slice( $fresh, 0, DOS_MARKET_NEWS_MAX_ITEMS );
}

function dos_market_news_box( $items ) {
	$h = '<section class="revnm-news" style="margin:32px 0;padding:20px;background:#fafafa;border:1px solid #e5e7eb;border-radius:12px;color:#1f2937;line-height:1.5;box-sizing:border-box;max-width:100%">';
	$h .= '<h2 style="margin:0 0 16px;font-size:24px;line-height:1.25;color:#1f2937">' . esc_html__( 'Recent housing news', 'dos-market-news' ) . '</h2>';

	foreach ( $items as $item ) {
		$ts   = strtotime( $item['publishedAt'] . ' 12:00:00 UTC' );
		$date = $ts ? gmdate( 'M j, Y', $ts ) : $item['publishedAt'];
		$meta = ( ! empty( $item['source'] ) ? $item['source'] . ' · ' : '' ) . $date;

		$h .= '<article style="margin:0 0 14px;padding:16px;background:#ffffff;border:1px solid #e5e7eb;border-radius:10px">';
		$h .= '<h3 style="margin:0 0 4px;font-size:16px;line-height:1.35"><a href="' . esc_url( $item['url'] ) . '" target="_blank" rel="nofollow noopener" style="color:#2563eb;text-decoration:none">' . esc_html( $item['title'] ) . '</a></h3>';
		$h .= '<p style="margin:0 0 8px;font-size:12px;color:#6b7280">' . esc_html( $meta ) . '</p>';
		if ( ! empty( $item['summary'] ) ) {
			$h .= '<p style="margin:0 0 10px;font-size:14px;color:#4b5563">' . esc_html( $item['summary'] ) . '</p>';
		}
		if ( ! empty( $item['impact'] ) ) {
			$h .= '<p style="margin:0 0 10px;padding:10px 12px;font-size:14px;color:#1f2937;background:#eff6ff;border-radius:10px"><strong>' . esc_html__( 'What it could change:', 'dos-market-news' ) . '</strong> ' . esc_html( $item['impact'] ) . '</p>';
		}
		if ( ! empty( $item['roundupUrl'] ) && dos_market_news_same_site( $item['roundupUrl'] ) ) {
			$label = ! empty( $item['roundupTitle'] ) ? $item['roundupTitle'] : __( 'area roundup', 'dos-market-news' );
			$h    .= '<p style="margin:0;font-size:14px"><a href="' . esc_url( $item['roundupUrl'] ) . '" style="color:#2563eb">' . esc_html( sprintf( /* translators: %s: roundup title */ __( 'Read the full %s', 'dos-market-news' ), $label ) ) . '</a></p>';
		}
		$h .= '</article>';
	}

	$h .= '<p style="margin:4px 0 0;font-size:12px;color:#6b7280">' . esc_html__( 'Summaries are written by realestatevaluesnearme.com from public news reports. Follow the source link for the full story.', 'dos-market-news' ) . '</p>';
	$h .= '</section>';
	return $h;
}

add_filter(
	'the_content',
	function ( $content ) {
		if ( ! is_singular( 'page' ) || ! is_main_query() || ! in_the_loop() || ! dos_market_news_enabled() ) {
			return $content;
		}
		$items = dos_market_news_fresh_items( get_the_ID() );
		if ( ! $items ) {
			return $content;
		}
		return $content . dos_market_news_box( $items );
	},
	20
);

/* ------------------------------------------------------------------ *
 * Admin: Tools → DoS Market News
 * ------------------------------------------------------------------ */

add_action(
	'admin_menu',
	function () {
		add_management_page( 'DoS Market News', 'DoS Market News', 'manage_options', 'dos-market-news', 'dos_market_news_admin_page' );
	}
);

function dos_market_news_page_count() {
	global $wpdb;
	return (int) $wpdb->get_var(
		$wpdb->prepare( "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key = %s", DOS_MARKET_NEWS_META )
	);
}

add_action(
	'admin_init',
	function () {
		if ( ! isset( $_POST['dos_market_news_action'] ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		check_admin_referer( 'dos_market_news_admin' );
		$action = sanitize_key( wp_unslash( $_POST['dos_market_news_action'] ) );
		$notice = '';
		if ( 'save' === $action ) {
			update_option( DOS_MARKET_NEWS_OPTION, empty( $_POST['enabled'] ) ? 0 : 1 );
			$notice = 'saved';
		} elseif ( 'clear' === $action ) {
			delete_post_meta_by_key( DOS_MARKET_NEWS_META );
			delete_post_meta_by_key( DOS_MARKET_NEWS_META_UPDATED );
			$notice = 'cleared';
		}
		wp_safe_redirect( add_query_arg( array( 'page' => 'dos-market-news', 'dmn' => $notice ), admin_url( 'tools.php' ) ) );
		exit;
	}
);

function dos_market_news_admin_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$notice = isset( $_GET['dmn'] ) ? sanitize_key( wp_unslash( $_GET['dmn'] ) ) : '';
	?>
	<div class="wrap">
		<h1>DoS Market News</h1>
		<?php if ( 'saved' === $notice ) : ?>
			<div class="notice notice-success is-dismissible"><p>Settings saved.</p></div>
		<?php elseif ( 'cleared' === $notice ) : ?>
			<div class="notice notice-success is-dismissible"><p>All news cleared from every page.</p></div>
		<?php endif; ?>

		<p>Pages with news stored: <strong><?php echo esc_html( number_format_i18n( dos_market_news_page_count() ) ); ?></strong></p>

		<form method="post">
			<?php wp_nonce_field( 'dos_market_news_admin' ); ?>
			<input type="hidden" name="dos_market_news_action" value="save">
			<p><label><input type="checkbox" name="enabled" value="1" <?php checked( dos_market_news_enabled() ); ?>> Show the "Recent housing news" box on city pages</label></p>
			<?php submit_button( 'Save', 'primary', 'submit', false ); ?>
		</form>

		<hr>
		<h2>Clear all news</h2>
		<p>Deletes the stored news from every page. The pipeline can push it again.</p>
		<form method="post" onsubmit="return confirm('Delete stored news from all pages?');">
			<?php wp_nonce_field( 'dos_market_news_admin' ); ?>
			<input type="hidden" name="dos_market_news_action" value="clear">
			<?php submit_button( 'Clear all news', 'delete', 'submit', false ); ?>
		</form>
	</div>
	<?php
}
