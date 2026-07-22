<?php
/**
 * Removes everything SandyWP Cloner stored when the plugin is deleted.
 *
 * @package SandyWP\Cloner
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'sandywp_cloner_base_url' );
delete_option( 'sandywp_cloner_api_token' );
delete_option( 'sandywp_cloner_run_secret' ); // legacy (pre-4.0) option.
delete_transient( 'sandywp_cloner_status' );
wp_clear_scheduled_hook( 'sandywp_cloner_run_clone' );
