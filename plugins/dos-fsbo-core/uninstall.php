<?php
/**
 * Uninstall. Data is kept unless the site owner opted in to deleting it.
 *
 * @package FSBO
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( ! get_option( 'fsbo_delete_data_on_uninstall' ) ) {
	return;
}

global $wpdb;

remove_role( 'fsbo_seller' );
$administrator = get_role( 'administrator' );
if ( $administrator ) {
	foreach ( array( 'edit_fsbo_listing', 'read_fsbo_listing', 'delete_fsbo_listing', 'edit_fsbo_listings', 'edit_others_fsbo_listings', 'publish_fsbo_listings', 'read_private_fsbo_listings', 'delete_fsbo_listings', 'delete_private_fsbo_listings', 'delete_published_fsbo_listings', 'delete_others_fsbo_listings', 'edit_private_fsbo_listings', 'edit_published_fsbo_listings' ) as $cap ) {
		$administrator->remove_cap( $cap );
	}
}

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.DirectQuery
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}fsbo_messages, {$wpdb->prefix}fsbo_threads, {$wpdb->prefix}fsbo_activity, {$wpdb->prefix}fsbo_alert_subs, {$wpdb->prefix}fsbo_agent_matches, {$wpdb->prefix}fsbo_zip_listings, {$wpdb->prefix}fsbo_zip_weeks, {$wpdb->prefix}fsbo_zip_sold, {$wpdb->prefix}fsbo_quiz_leads, {$wpdb->prefix}fsbo_quiz_stats" );

foreach ( array( 'fsbo_from_email', 'fsbo_turnstile_site_key', 'fsbo_turnstile_secret', 'fsbo_listing_days', 'fsbo_page_dashboard', 'fsbo_page_account', 'fsbo_page_thread', 'fsbo_db_version', 'fsbo_version', 'fsbo_delete_data_on_uninstall', 'fsbo_zillow_enabled', 'fsbo_zillow_city_limit', 'fsbo_zillow_messages', 'fsbo_agent_email', 'fsbo_agent_webhook', 'fsbo_agent_nudge_days', 'fsbo_placeholder_image', 'fsbo_addr_key_backfilled', 'fsbo_twins_resolved_0111', 'fsbo_zillow_lookup_url', 'fsbo_zillow_lookup_secret', 'fsbo_alerts_enabled', 'fsbo_mailing_address', 'fsbo_alerts_on_city_pages', 'fsbo_alerts_baselined', 'fsbo_alerts_secret', 'fsbo_watch_secret', 'fsbo_watch_log', 'fsbo_watch_blocked', 'fsbo_watch_exempt', 'fsbo_banner_enabled', 'fsbo_price_stops_gen', 'fsbo_alerts_day', 'fsbo_value_url', 'fsbo_value_secret', 'fsbo_page_home_value', 'fsbo_paperwork', 'fsbo_services', 'fsbo_contact_email', 'fsbo_contact_log', 'fsbo_card_fallback_image', 'fsbo_tile_count_pages', 'fsbo_sold_checked', 'fsbo_quiz_links', 'fsbo_page_quiz', 'fsbo_page_quiz_timing', 'fsbo_page_quiz_price', 'fsbo_page_quiz_ready', 'fsbo_page_quiz_buyer', 'fsbo_page_quiz_offer', 'fsbo_page_quiz_disclosures', 'fsbo_page_quiz_closing', 'fsbo_page_quizzes', 'fsbo_page_market_speed', 'fsbo_quizzes_shown' ) as $option ) {
	delete_option( $option );
}
delete_post_meta_by_key( '_fsbo_paperwork_done' );
delete_post_meta_by_key( '_fsbo_services_state' );
foreach ( array( '_fsbo_agent_requests', '_fsbo_agent_lock', '_fsbo_agent_snooze_until', '_fsbo_agent_dismissed', '_fsbo_market_event', '_fsbo_market_hidden', '_fsbo_show_activity', '_fsbo_first_live_ts', '_fsbo_superseded_by', '_fsbo_addr_key', '_fsbo_replaced_slug', '_fsbo_twin_zillow_url', '_fsbo_hide_zillow_link', '_fsbo_zillow_owner_check', '_fsbo_zillow_verified_ts', '_fsbo_zillow_imported_ts', '_fsbo_owner_cma', '_fsbo_first_live', '_fsbo_paused_reason', '_fsbo_paused_match', '_fsbo_agent_listed', '_fsbo_agent_30_mail' ) as $meta_key ) {
	delete_post_meta_by_key( $meta_key );
}
// The later market-check emails' marks are named by their day, which a setting moves.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE '\\_fsbo\\_agent\\_mail\\_%'" );
delete_metadata( 'user', 0, '_fsbo_agent_seller_requests', '', true );
delete_metadata( 'user', 0, '_fsbo_agent_lock', '', true );
delete_metadata( 'user', 0, '_fsbo_news_cities', '', true );
wp_unschedule_hook( 'fsbo_agent_request_retry' );
wp_unschedule_hook( 'fsbo_agent_seller_request_retry' );
delete_transient( 'fsbo_zillow_owner_counts' );
// Home value visits (fsbo_val_<id>) and cached address lookups (fsbo_val_addr_<hash>).
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_fsbo\\_val\\_%' OR option_name LIKE '\\_transient\\_timeout\\_fsbo\\_val\\_%'" );
wp_clear_scheduled_hook( 'fsbo_daily' );
wp_clear_scheduled_hook( 'fsbo_alerts_digest' );
wp_clear_scheduled_hook( 'fsbo_alerts_digest_more' );
