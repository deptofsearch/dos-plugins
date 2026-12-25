<?php
/**
 * Plugin Name:       DoS Accounts
 * Description:       Free visitor accounts for Department of Search sites: sign-in with an emailed 6-digit code, a dashboard other plugins add tabs to, saved items, member email with one-click unsubscribe, a weekly sign-up report for the owner, and privacy export and deletion.
 * Version:           0.5.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            Department of Search
 * Plugin URI:        https://github.com/deptofsearch/dos-plugins
 * Update URI:        https://github.com/deptofsearch/dos-plugins
 * License:           GPL-2.0-or-later
 * Text Domain:       dos-accounts
 *
 * @package DOS_Accounts
 */

namespace DOS_Accounts;

defined( 'ABSPATH' ) || exit;

const VERSION     = '0.5.0';
const PLUGIN_FILE = __FILE__;

foreach ( array( 'settings', 'security', 'store', 'members', 'codes', 'mailer', 'lists', 'digests', 'report', 'privacy', 'rest', 'front', 'admin' ) as $dos_accounts_part ) {
	require_once __DIR__ . '/includes/class-' . $dos_accounts_part . '.php';
}
require_once __DIR__ . '/includes/functions.php';

Store::hooks();
Members::hooks();
Lists::hooks();
Digests::hooks();
Report::hooks();
Privacy::hooks();
Rest::hooks();
Front::hooks();
Admin::hooks();
add_action( 'init', array( Settings::class, 'drop_bad_turnstile' ), 4 );

// Not behind is_admin(): WP-Cron and the REST API run the update check too.
// Updater installs never fire the activation hook, so the tables and the role are checked on init.
require_once __DIR__ . '/includes/class-dos-github-updater.php';

( new \DOS_GitHub_Updater(
	array(
		'slug'        => 'dos-accounts',
		'basename'    => plugin_basename( __FILE__ ),
		'version'     => VERSION,
		'name'        => 'DoS Accounts',
		'description' => 'Free visitor accounts: emailed sign-in codes, a dashboard with tabs, member email and privacy tools.',
	)
) )->boot();

register_activation_hook( __FILE__, array( Store::class, 'install' ) );
register_deactivation_hook( __FILE__, array( Digests::class, 'unschedule' ) );
