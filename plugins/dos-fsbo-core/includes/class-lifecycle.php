<?php
/**
 * Activation, deactivation, page creation and the daily expiry of old listings.
 *
 * @package FSBO
 */

namespace FSBO;

defined( 'ABSPATH' ) || exit;

final class Lifecycle {

	const CRON_HOOK = 'fsbo_daily';
	const BATCH     = 100;

	public static function hooks() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'expire_listings' ) );
		add_action( self::CRON_HOOK, array( Activity::class, 'purge_public_counts' ), 20 );
		add_action( 'init', array( __CLASS__, 'maybe_upgrade' ), 5 );
		add_action( 'template_redirect', array( __CLASS__, 'keep_private_pages_out_of_cache' ), 1 );
		add_filter( 'wp_sitemaps_posts_query_args', array( __CLASS__, 'sitemap_skip_private_pages' ), 10, 2 );
	}

	/** Pages search engines can't use: the dashboard and thread need a login or a secret link; home value is noindex. */
	const NOINDEX_PAGES = array( 'dashboard', 'thread', 'home_value' );

	/** Keep the noindex pages out of the core sitemap, so Search Console never sees a submitted-but-noindex URL (0.22.2). */
	public static function sitemap_skip_private_pages( $args, $post_type ) {
		if ( 'page' !== $post_type ) {
			return $args;
		}
		$ids = array();
		foreach ( self::NOINDEX_PAGES as $key ) {
			$id = (int) get_option( 'fsbo_page_' . $key );
			if ( $id ) {
				$ids[] = $id;
			}
		}
		if ( $ids ) {
			$args['post__not_in'] = array_merge( isset( $args['post__not_in'] ) ? (array) $args['post__not_in'] : array(), $ids ); // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in
		}
		return $args;
	}

	/**
	 * The account, dashboard and thread pages hold nonces and per-person content, so no page cache may store them.
	 * So does any page carrying the [fsbo_contact] shortcode: its form nonce would go stale in a cached copy.
	 * Listing pages stay cacheable: the inquiry route needs no nonce.
	 */
	public static function keep_private_pages_out_of_cache() {
		$id = (int) get_queried_object_id();
		if ( ! $id || ! is_singular( 'page' ) ) {
			return;
		}
		$private = false;
		foreach ( array( 'dashboard', 'account', 'thread', 'home_value' ) as $key ) {
			if ( $id === (int) get_option( 'fsbo_page_' . $key ) ) {
				$private = $key;
			}
		}
		if ( ! $private ) {
			$post = get_post( $id );
			if ( $post && has_shortcode( (string) $post->post_content, 'fsbo_contact' ) ) {
				$private = 'contact';
			}
		}
		if ( ! $private ) {
			return;
		}
		nocache_headers();
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		do_action( 'litespeed_control_set_nocache', 'fsbo' );

		// Out of search results: the home value page holds a visitor's address in its form and query; the dashboard
		// shows search engines only a login prompt; a thread is private to a buyer and seller (0.22.2).
		if ( in_array( $private, self::NOINDEX_PAGES, true ) ) {
			add_filter( 'wp_robots', 'wp_robots_no_robots' );
			header( 'X-Robots-Tag: noindex' );
		}
		// The thread link carries the buyer's secret; keep it out of Referer headers sent to other sites.
		if ( in_array( $private, array( 'thread', 'home_value' ), true ) ) {
			header( 'Referrer-Policy: same-origin' );
			add_action(
				'wp_head',
				static function () {
					echo '<meta name="referrer" content="same-origin">' . "\n";
				},
				1
			);
		}
	}

	/** Pages the plugin needs: option key suffix => title, slug, shortcode. */
	private static function pages() {
		return array(
			'dashboard' => array( __( 'Seller Dashboard', 'dos-fsbo-core' ), 'seller-dashboard', '[fsbo_dashboard]' ),
			'account'   => array( __( 'Seller Account', 'dos-fsbo-core' ), 'seller-account', '[fsbo_account]' ),
			'thread'    => array( __( 'Message', 'dos-fsbo-core' ), 'message', '[fsbo_thread]' ),
			'home_value' => array( __( "What's My Home Worth?", 'dos-fsbo-core' ), 'home-value', '[fsbo_home_value]' ),
		) + Market_Speed::pages() + Quiz::pages();
	}

	public static function activate() {
		Data_Model::register();
		Roles::install();
		Messages::install_tables();
		self::create_pages();
		// Idempotent (it runs once per site): a plugin switched off and on over a new version is baselined too.
		Alerts::baseline();
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
		Alerts::ensure_scheduled();
		update_option( 'fsbo_version', VERSION );
		flush_rewrite_rules();
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
		Alerts::unschedule();
		wp_unschedule_hook( Agent_Requests::RETRY_HOOK );
		wp_unschedule_hook( Agent_Requests::SELLER_RETRY_HOOK );
		wp_unschedule_hook( Competition::DIGEST_HOOK );
		flush_rewrite_rules();
	}

	/** Re-run the idempotent setup when the plugin file is replaced by a newer zip. */
	public static function maybe_upgrade() {
		if ( get_option( 'fsbo_version' ) === VERSION ) {
			return;
		}
		Roles::install();
		self::stamp_owner_source();
		// 0.46.0: one page for all the quizzes, public if any page it replaces was.
		$public = Quiz::retire_pages();
		// 0.17.0: the home value page, 0.46.0: the quizzes page (only creates pages that don't exist yet).
		self::create_pages();
		if ( $public ) {
			wp_update_post( array( 'ID' => (int) get_option( 'fsbo_page_quizzes' ), 'post_status' => 'publish' ) );
		}
		// 0.47.0: the page's opening line moved into its shortcode.
		Quiz::refresh_page();
		// 0.18.0: listings already live are not "new" to the first digest.
		Alerts::baseline();
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
		update_option( 'fsbo_version', VERSION );
		flush_rewrite_rules();
	}

	/** 0.9.0: listings from before the Zillow import get source = owner, a clean key for grid sorting. */
	private static function stamp_owner_source() {
		$ids = get_posts(
			array(
				'post_type'      => Data_Model::POST_TYPE,
				'post_status'    => array_merge( array_keys( Data_Model::statuses() ), array( 'trash' ) ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'     => Fields::meta_key( 'source' ),
						'compare' => 'NOT EXISTS',
					),
				),
			)
		);
		foreach ( $ids as $id ) {
			update_post_meta( $id, Fields::meta_key( 'source' ), 'owner' );
		}
	}

	/** Draft pages holding the shortcodes. An editor publishes them when ready. */
	public static function create_pages() {
		foreach ( self::pages() as $key => $page ) {
			$existing = (int) get_option( 'fsbo_page_' . $key );
			if ( $existing && get_post( $existing ) && 'trash' !== get_post_status( $existing ) ) {
				continue;
			}
			$id = wp_insert_post(
				array(
					'post_type'    => 'page',
					'post_status'  => 'draft',
					'post_title'   => $page[0],
					'post_name'    => $page[1],
					'post_content' => $page[2],
				)
			);
			if ( $id && ! is_wp_error( $id ) ) {
				update_option( 'fsbo_page_' . $key, (int) $id );
			}
		}
	}

	/** URL of one of the plugin's pages, or the home page if it has been deleted. */
	/** The seller dashboard opened on one listing in the step-by-step builder. */
	public static function builder_url( $listing_id ) {
		return add_query_arg( 'listing', (int) $listing_id, self::page_url( 'dashboard' ) );
	}

	public static function page_url( $key ) {
		$id = (int) get_option( 'fsbo_page_' . $key );
		if ( $id && get_post( $id ) && 'trash' !== get_post_status( $id ) ) {
			$url = get_permalink( $id );
			if ( $url ) {
				return $url;
			}
		}
		return home_url( '/' );
	}

	/**
	 * Move live listings past their expiry to expired and tell the seller how to renew.
	 *
	 * @return int Number expired.
	 */
	public static function expire_listings() {
		$expired = 0;
		$seen    = array();
		do {
			$query = new \WP_Query(
				array(
					'post_type'              => Data_Model::POST_TYPE,
					'post_status'            => Data_Model::live_statuses(),
					// Guards against looping forever if an update silently fails.
					'post__not_in'           => $seen, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in
					'posts_per_page'         => self::BATCH,
					'no_found_rows'          => true,
					'update_post_term_cache' => false,
					'meta_query'             => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
						array(
							'key'     => Fields::meta_key( 'expires_ts' ),
							'value'   => time(),
							'compare' => '<',
							'type'    => 'NUMERIC',
						),
					),
				)
			);

			foreach ( $query->posts as $post ) {
				$seen[] = $post->ID;
				// Zillow homes carry no expiry and have no seller to email.
				if ( Zillow::is_zillow( $post ) ) {
					continue;
				}
				// The status hook purges the city page and the front page.
				wp_update_post(
					array(
						'ID'          => $post->ID,
						'post_status' => Data_Model::ST_EXPIRED,
					)
				);
				Mailer::seller_expired( get_post( $post->ID ) );
				++$expired;
			}
		} while ( count( $query->posts ) === self::BATCH );

		return $expired;
	}
}
