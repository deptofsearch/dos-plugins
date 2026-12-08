<?php
/**
 * Plugin Name: DoS SAAB Gallery
 * Plugin URI:  https://github.com/deptofsearch/dos-plugins
 * Description: shotandabeer.com photo galleries: a gallery per restaurant, a searchable gallery index, a light lightbox, an importer that brings the FooGallery album over at the same URLs, and autofill that puts Media Library photos in the right gallery from their titles, file names and reviews. Off by default; switching it off hands the pages back to FooGallery.
 * Version:     0.3.0
 * Requires at least: 6.6
 * Requires PHP: 8.1
 * Author:      Department of Search
 * License:     GPL-2.0-or-later
 * Text Domain: dos-saab-gallery
 * Update URI:  https://github.com/deptofsearch/dos-plugins
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'DOS_SAAB_GALLERY_VERSION', '0.3.0' );
define( 'DOS_SAAB_GALLERY_FILE', __FILE__ );
define( 'DOS_SAAB_GALLERY_URL', plugin_dir_url( __FILE__ ) );

// Not behind is_admin(): WP-Cron and the REST API run the update check too.
require_once __DIR__ . '/includes/class-dos-github-updater.php';
require_once __DIR__ . '/includes/class-gallery.php';
require_once __DIR__ . '/includes/class-render.php';
require_once __DIR__ . '/includes/class-importer.php';
require_once __DIR__ . '/includes/class-matcher.php';
require_once __DIR__ . '/includes/class-placer.php';
require_once __DIR__ . '/includes/class-decisions.php';
require_once __DIR__ . '/includes/class-duplicates.php';
require_once __DIR__ . '/includes/class-shortcodes.php';
require_once __DIR__ . '/includes/class-lightbox.php';
require_once __DIR__ . '/includes/class-admin.php';

( new DOS_GitHub_Updater(
	array(
		'slug'        => 'dos-saab-gallery',
		'basename'    => plugin_basename( __FILE__ ),
		'version'     => DOS_SAAB_GALLERY_VERSION,
		'name'        => 'DoS SAAB Gallery',
		'description' => 'shotandabeer.com photo galleries, gallery index, lightbox and the FooGallery importer.',
	)
) )->boot();

DOS_SAAB_Gallery\Gallery::hooks();
DOS_SAAB_Gallery\Render::hooks();
DOS_SAAB_Gallery\Shortcodes::hooks();
DOS_SAAB_Gallery\Lightbox::hooks();
DOS_SAAB_Gallery\Admin::hooks();
DOS_SAAB_Gallery\Placer::hooks();
DOS_SAAB_Gallery\Decisions::hooks();
DOS_SAAB_Gallery\Duplicates::hooks();

register_activation_hook( __FILE__, array( 'DOS_SAAB_Gallery\Gallery', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'DOS_SAAB_Gallery\Gallery', 'deactivate' ) );
