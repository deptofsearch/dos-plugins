<?php
/**
 * Plugin Name:       DoS REVNM Members
 * Description:       The free member dashboard for Real Estate Values Near Me: followed cities, home value ranges, market speed for similar homes, what the home they want costs in other cities and a monthly email. Runs on DoS Accounts.
 * Version:           0.20.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Requires Plugins:  dos-accounts
 * Author:            Department of Search
 * Plugin URI:        https://github.com/deptofsearch/dos-plugins
 * Update URI:        https://github.com/deptofsearch/dos-plugins
 * License:           GPL-2.0-or-later
 * Text Domain:       dos-revnm-members
 *
 * @package DOS_REVNM_Members
 */

namespace REVNM_Members;

defined( 'ABSPATH' ) || exit;

const VERSION     = '0.20.0';
const PLUGIN_FILE = __FILE__;

foreach ( array( 'market', 'city-data', 'city-speed', 'homes', 'value', 'lookup', 'link', 'questions', 'next-home', 'dashboard', 'track-box', 'home-page', 'state-page', 'city-page', 'monthly', 'admin' ) as $revnm_members_part ) {
	require_once __DIR__ . '/includes/class-' . $revnm_members_part . '.php';
}

// City data is accepted even while DoS Accounts is off, so the nightly refresh never sees an error.
City_Data::hooks();
City_Speed::hooks();
Homes::hooks();
Value::hooks();
Lookup::hooks();
Admin::hooks();
Dashboard::hooks();
Track_Box::hooks();
Home_Page::hooks();
State_Page::hooks();
City_Page::hooks();
Monthly::hooks();

// Not behind is_admin(): WP-Cron and the REST API run the update check too.
require_once __DIR__ . '/includes/class-dos-github-updater.php';

( new \DOS_GitHub_Updater(
	array(
		'slug'        => 'dos-revnm-members',
		'basename'    => plugin_basename( __FILE__ ),
		'version'     => VERSION,
		'name'        => 'DoS REVNM Members',
		'description' => 'Real Estate Values Near Me: the free member dashboard and monthly email. Runs on DoS Accounts.',
	)
) )->boot();

register_activation_hook( __FILE__, array( Homes::class, 'install' ) );
register_deactivation_hook( __FILE__, array( Monthly::class, 'unschedule' ) );
