<?php
/**
 * Removes the plugin's own tables and settings. Files and pages are never touched.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;
foreach ( array( 'uml_usage', 'uml_links', 'uml_files', 'uml_log' ) as $uml_t ) {
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}{$uml_t}" ); // phpcs:ignore WordPress.DB
}
foreach ( array( 'uml_state', 'uml_scan', 'uml_settings' ) as $uml_o ) {
	delete_option( $uml_o );
}
delete_transient( 'uml_fresh' );
wp_clear_scheduled_hook( 'uml_nightly' );
wp_clear_scheduled_hook( 'uml_tick' );
