<?php
/**
 * Plugin Name:       DoS For Sale By Owner Core
 * Description:       For-sale-by-owner listings: seller accounts and dashboard, photo uploads, moderation, public listing pages and city grids, and a showings and offers log, optional listing-agent requests, and buyer-to-seller messaging through the site. Market-agnostic: no market names, cities, or brand strings live in this code.
 * Version:           0.51.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            Department of Search
 * Plugin URI:        https://github.com/deptofsearch/dos-plugins
 * Update URI:        https://github.com/deptofsearch/dos-plugins
 * License:           GPL-2.0-or-later
 * Text Domain:       dos-fsbo-core
 *
 * @package FSBO
 */

namespace FSBO;

defined( 'ABSPATH' ) || exit;

const VERSION     = '0.51.0';
const PLUGIN_FILE = __FILE__;

require_once __DIR__ . '/includes/class-fields.php';
require_once __DIR__ . '/includes/class-data-model.php';
require_once __DIR__ . '/includes/class-roles.php';
require_once __DIR__ . '/includes/class-security.php';
require_once __DIR__ . '/includes/class-mailer.php';
require_once __DIR__ . '/includes/class-repository.php';
require_once __DIR__ . '/includes/class-photos.php';
require_once __DIR__ . '/includes/class-activity.php';
require_once __DIR__ . '/includes/class-messages.php';
require_once __DIR__ . '/includes/class-held-messages.php';
require_once __DIR__ . '/includes/class-agent-requests.php';
require_once __DIR__ . '/includes/class-accounts.php';
require_once __DIR__ . '/includes/class-contact.php';
require_once __DIR__ . '/includes/class-buyers.php';
require_once __DIR__ . '/includes/class-guide-fields.php';
require_once __DIR__ . '/includes/class-proceeds.php';
require_once __DIR__ . '/includes/class-dashboard.php';
require_once __DIR__ . '/includes/class-paperwork.php';
require_once __DIR__ . '/includes/class-rest.php';
require_once __DIR__ . '/includes/class-public.php';
require_once __DIR__ . '/includes/class-browse.php';
require_once __DIR__ . '/includes/class-market-speed.php';
require_once __DIR__ . '/includes/class-admin.php';
require_once __DIR__ . '/includes/class-review-page.php';
require_once __DIR__ . '/includes/class-lifecycle.php';
require_once __DIR__ . '/includes/class-analysis.php';
require_once __DIR__ . '/includes/class-value.php';
require_once __DIR__ . '/includes/class-alerts.php';
require_once __DIR__ . '/includes/class-banner.php';
require_once __DIR__ . '/includes/class-heroes.php';
require_once __DIR__ . '/includes/class-popular.php';
require_once __DIR__ . '/includes/class-watch.php';
require_once __DIR__ . '/includes/class-competition.php';
require_once __DIR__ . '/includes/class-zillow.php';
require_once __DIR__ . '/includes/class-zillow-import.php';
require_once __DIR__ . '/includes/class-quiz-library.php';
require_once __DIR__ . '/includes/class-quiz.php';
require_once __DIR__ . '/includes/class-quiz-stats.php';
require_once __DIR__ . '/includes/class-nav.php';

Data_Model::hooks();
Roles::hooks();
Security::hooks();
Repository::hooks();
Photos::hooks();
Messages::hooks();
Held_Messages::hooks();
Agent_Requests::hooks();
Accounts::hooks();
Contact::hooks();
Buyers::hooks();
Guide_Fields::hooks();
Proceeds::hooks();
Dashboard::hooks();
Paperwork::hooks();
Rest::hooks();
Public_Pages::hooks();
Browse::hooks();
Market_Speed::hooks();
Admin::hooks();
Review_Page::hooks();
Lifecycle::hooks();
Zillow::hooks();
Zillow_Import::hooks();
Value::hooks();
Alerts::hooks();
Banner::hooks();
Heroes::hooks();
Popular::hooks();
Watch::hooks();
Competition::hooks();
Quiz::hooks();
Quiz_Stats::hooks();
Nav::hooks();

// Not behind is_admin(): WP-Cron and the REST API run the update check too.
// Updater installs never fire the activation hook; Lifecycle's version check
// runs the upgrade steps instead.
require_once __DIR__ . '/includes/class-dos-github-updater.php';

( new \DOS_GitHub_Updater(
	array(
		'slug'        => 'dos-fsbo-core',
		'basename'    => plugin_basename( __FILE__ ),
		'version'     => VERSION,
		'name'        => 'DoS For Sale By Owner Core',
		'description' => 'For-sale-by-owner listings: seller accounts and dashboard, photo uploads, moderation, public listing pages and city grids, showings and offers, and buyer-to-seller messaging.',
	)
) )->boot();

register_activation_hook( __FILE__, array( Lifecycle::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Lifecycle::class, 'deactivate' ) );
