<?php
/**
 * Uninstall: drops the outbox and the plugin's options.
 *
 * @package DOS_Leads
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.DirectQuery
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}dos_lead_outbox" );

foreach ( array( 'dos_leads_db_version', 'dos_leads_last_run', 'dos_leads_scheduled_at', 'dos_leads_failed_mail', 'dos_leads_admin_check' ) as $option ) {
	delete_option( $option );
}
delete_transient( 'dos_leads_install_wait' );
wp_clear_scheduled_hook( 'dos_leads_send' );
wp_clear_scheduled_hook( 'dos_leads_daily' );
