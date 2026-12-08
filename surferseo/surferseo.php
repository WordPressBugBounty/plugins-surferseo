<?php
/**
 * Plugin Name: Surfer – WordPress Plugin
 * Plugin URI: https://wordpress.org/plugins/surferseo/
 * Description: Create content that ranks with Surfer in WordPress
 * Version: 1.8.2.776
 * Author: Surfer
 * Author URI: https://surferseo.com
 * License: GPLv2 or later
 * License URI: http://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: surferseo
 * Requires at least: 6.0
 * Test up to: 7.1
 * Requires PHP: 7.4
 *
 * @package SurferSEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'SURFER_VERSION' ) ) {
	define( 'SURFER_VERSION', '1.8.2.776' );
}

if ( ! defined( 'SURFER_PLUGIN_FILE' ) ) {
	define( 'SURFER_PLUGIN_FILE', __FILE__ );
}

use SurferSEO\Surferseo;

if ( ! class_exists( 'Surferseo' ) ) {
	require_once __DIR__ . '/includes/class-surferseo.php';
	$surferseo = Surferseo::get_instance();
}


if ( ! ( function_exists( 'Surfer' ) ) ) {
	/**
	 * Returns the main instance of Surferseo
	 *
	 * @return Surferseo
	 */
	function Surfer() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.FunctionNameInvalid
		return Surferseo::get_instance();
	}
}

register_uninstall_hook( __FILE__, 'surferseo_uninstall_hook' );

/**
 * Clears after uninstall.
 */
function surferseo_uninstall_hook() {
	wp_cache_flush();

	// Let Surfer revoke the key on its side, then remove it here, like disconnecting does.
	if ( false !== get_option( 'wpsurfer_api_access_key', false ) ) {
		Surfer()->get_surfer()->make_surfer_request( '/disconnect', array() );
	}
	delete_option( 'wpsurfer_api_access_key' );
	delete_option( 'surfer_connection_details' );
	// Older versions also kept a copy of the key in the module settings.
	Surfer()->get_surfer_settings()->delete_option( 'content-importer', 'wpsurfer_api_access_key' );

	delete_option( 'surfer_notification_dismissals' );

	delete_transient( 'surfer_tracking_first_enabled' );
	delete_transient( 'surfer_gsc_weekly_report_email_sent' );
	delete_option( 'surfer_connection_token' );

	// Clear crons.
	wp_clear_scheduled_hook( 'surfer_gather_available_locations' );
	wp_clear_scheduled_hook( 'surfer_gather_posts_traffic' );
	wp_clear_scheduled_hook( 'surfer_gather_position_monitor_data' );
	wp_clear_scheduled_hook( 'surfer_gather_drop_monitor_data' );
	wp_clear_scheduled_hook( 'surfer_process_image_queue' );

	// Background image import.
	delete_option( 'surfer_image_download_queue' );
	delete_option( 'surfer_lock_image_queue_run' );
	delete_option( 'surfer_lock_image_queue' );
}
