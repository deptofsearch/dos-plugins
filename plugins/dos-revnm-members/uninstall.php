<?php
/**
 * Uninstall: drops the homes table, members' answers and the settings. City data and the accounts
 * themselves stay; DoS Accounts owns the accounts.
 *
 * @package DOS_REVNM_Members
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

// phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}revnm_tracked" );

foreach ( array( 'revnm_members', 'revnm_members_db', 'revnm_members_issue', 'revnm_members_lookup_url' ) as $revnm_members_option ) {
	delete_option( $revnm_members_option );
}
foreach ( array( 'revnm_answers', 'revnm_question_day', 'revnm_report_days', 'revnm_mail_dates', 'revnm_lookups', 'revnm_next_home', 'revnm_next_searches' ) as $revnm_members_key ) {
	delete_metadata( 'user', 0, $revnm_members_key, '', true );
}
wp_clear_scheduled_hook( 'revnm_members_daily' );
