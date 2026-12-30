<?php
/**
 * Plugin Name: Useful Media Library
 * Description: Shows where every file in the Media Library is used, who can see it, and which files are duplicates. Replaces a file everywhere in one go, with undo.
 * Version: 0.1.0
 * Author: Miles
 * Requires at least: 6.5
 * Requires PHP: 8.0
 * License: GPL-2.0-or-later
 * Text Domain: useful-media-library
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'UML_VERSION', '0.1.0' );
define( 'UML_DB', '1' );
define( 'UML_FILE', __FILE__ );
define( 'UML_DIR', __DIR__ );

require UML_DIR . '/inc/class-uml-settings.php';
require UML_DIR . '/inc/class-uml-refs.php';
require UML_DIR . '/inc/class-uml-index.php';
require UML_DIR . '/inc/class-uml-report.php';
require UML_DIR . '/inc/class-uml-replace.php';
require UML_DIR . '/inc/class-uml-rest.php';
require UML_DIR . '/inc/class-uml-admin.php';

UML_Settings::register();
UML_Index::register();
UML_Rest::register();
UML_Admin::register();

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require UML_DIR . '/inc/class-uml-cli.php';
	WP_CLI::add_command( 'uml', 'UML_Cli' );
}

register_activation_hook( __FILE__, array( 'UML_Index', 'install' ) );
register_deactivation_hook( __FILE__, array( 'UML_Index', 'unschedule' ) );
