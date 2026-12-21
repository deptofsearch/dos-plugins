<?php
/**
 * Plugin Name:       DoS Leads
 * Description:       Queues leads from this site and sends them, signed, to the Department of Search lead intake. Gives other plugins dos_lead(). Needs DOS_LEADS_SITE, DOS_LEADS_KEY and DOS_LEADS_URL in wp-config.php.
 * Version:           0.1.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            Department of Search
 * Plugin URI:        https://github.com/deptofsearch/dos-plugins
 * Update URI:        https://github.com/deptofsearch/dos-plugins
 * License:           GPL-2.0-or-later
 * Text Domain:       dos-leads
 *
 * @package DOS_Leads
 */

namespace DOS_Leads;

defined( 'ABSPATH' ) || exit;

const VERSION     = '0.1.0';
const PLUGIN_FILE = __FILE__;

require_once __DIR__ . '/includes/class-config.php';
require_once __DIR__ . '/includes/class-envelope.php';
require_once __DIR__ . '/includes/class-outbox.php';
require_once __DIR__ . '/includes/class-sender.php';
require_once __DIR__ . '/includes/class-schedule.php';
require_once __DIR__ . '/includes/class-admin.php';
require_once __DIR__ . '/includes/functions.php';

Outbox::hooks();
Schedule::hooks();
Admin::hooks();

// Not behind is_admin(): WP-Cron and the REST API run the update check too.
// Updater installs never fire the activation hook; the outbox's schema version
// check and the scheduler run on init instead.
require_once __DIR__ . '/includes/class-dos-github-updater.php';

( new \DOS_GitHub_Updater(
	array(
		'slug'        => 'dos-leads',
		'basename'    => plugin_basename( __FILE__ ),
		'version'     => VERSION,
		'name'        => 'DoS Leads',
		'description' => 'Queues leads and sends them, signed, to the lead intake, with retries.',
	)
) )->boot();

register_activation_hook( __FILE__, array( Schedule::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Schedule::class, 'deactivate' ) );
