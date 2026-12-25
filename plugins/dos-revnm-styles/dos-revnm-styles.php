<?php
/**
 * Plugin Name: DoS - REVNM Styles
 * Plugin URI: https://github.com/deptofsearch/dos-plugins
 * Description: The Real Estate Values Near Me style guide in one place: the color tokens as CSS variables, the classes the n8n-rendered city pages, roundups and news boxes use instead of inline colors, and the site-wide decisions (one blue accent, Open Sans body text) applied over Themify Magazine.
 * Version: 0.4.1
 * Author: Department of Search
 * Text Domain: dos-revnm-styles
 * Update URI: https://github.com/deptofsearch/dos-plugins
 * Requires at least: 5.8
 * Requires PHP: 7.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'DOS_REVNM_STYLES_VERSION', '0.4.1' );
define( 'DOS_REVNM_STYLES_FILE', __FILE__ );

// Not behind is_admin(): WP-Cron and the REST API run the update check too.
require_once __DIR__ . '/includes/class-dos-github-updater.php';

( new DOS_GitHub_Updater(
	array(
		'slug'        => 'dos-revnm-styles',
		'basename'    => plugin_basename( __FILE__ ),
		'version'     => DOS_REVNM_STYLES_VERSION,
		'name'        => 'DoS - REVNM Styles',
		'description' => 'Real Estate Values Near Me: the style guide tokens, the city page classes, one blue accent and Open Sans body text.',
	)
) )->boot();

require_once __DIR__ . '/includes/styles.php';
require_once __DIR__ . '/includes/city-chart.php';

// Priority 20, after the theme's own stylesheet is queued. Order is not what wins, though: the
// overrides are scoped under body.revnm-styles, which out-ranks the theme's selectors and the
// inline styles other DoS plugins print in the footer.
add_action( 'wp_enqueue_scripts', 'dos_revnm_styles_enqueue', 20 );
add_filter( 'body_class', 'dos_revnm_styles_body_class' );
add_filter( 'the_content', 'dos_revnm_city_chart_content', 20 );
