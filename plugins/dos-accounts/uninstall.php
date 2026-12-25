<?php
/**
 * Uninstall: deletes the member accounts with everything they saved, both tables and the options.
 * Deactivating keeps all of it.
 *
 * @package DOS_Accounts
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

require_once ABSPATH . 'wp-admin/includes/user.php';

// Only accounts whose one role is the member role; a staff account that also has it just loses it.
foreach ( get_users( array( 'role' => 'dos_member' ) ) as $dos_accounts_user ) {
	if ( array( 'dos_member' ) === array_values( (array) $dos_accounts_user->roles ) && ! is_super_admin( $dos_accounts_user->ID ) ) {
		wp_delete_user( $dos_accounts_user->ID );
	} else {
		$dos_accounts_user->remove_role( 'dos_member' );
	}
}
remove_role( 'dos_member' );

// phpcs:disable WordPress.DB.DirectDatabaseQuery
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}dos_accounts_saved" );
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}dos_accounts_mail" );
// phpcs:enable

foreach ( array( 'dos_accounts', 'dos_accounts_db', 'dos_accounts_mail_stalled', 'dos_accounts_report_last', 'dos_accounts_closed' ) as $dos_accounts_option ) {
	delete_option( $dos_accounts_option );
}
foreach ( array( 'mail', 'seed', 'paused', 'last_visit', 'prev_visit' ) as $dos_accounts_key ) {
	delete_metadata( 'user', 0, 'dos_accounts_' . $dos_accounts_key, '', true );
}
delete_metadata( 'user', 0, 'dos_acct_from', '', true );
delete_metadata( 'user', 0, 'dos_acct_owner', '', true );
wp_clear_scheduled_hook( 'dos_accounts_send_batch' );
