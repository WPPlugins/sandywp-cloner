<?php
/**
 * Plugin Name:       SandyWP Cloner
 * Plugin URI:        https://sandywp.com/cloner
 * Description:       Clone this WordPress site into a fresh SandyWP sandbox database, themes, plugins and media in one click. Runs in the background with a live status screen.
 * Version:           4.8.1
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            SandyWP
 * Author URI:        https://sandywp.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       sandywp-cloner
 * Domain Path:       /languages
 *
 * @package SandyWP\Cloner
 */

namespace SandyWP\Cloner;

defined( 'ABSPATH' ) || exit;

define( 'SANDYWP_CLONER_VERSION', '4.8.1' );
define( 'SANDYWP_CLONER_FILE', __FILE__ );
define( 'SANDYWP_CLONER_DIR', plugin_dir_path( __FILE__ ) );
define( 'SANDYWP_CLONER_URL', plugin_dir_url( __FILE__ ) );

require_once SANDYWP_CLONER_DIR . 'includes/class-autoloader.php';
Autoloader::register();

// Boot the plugin once WordPress is ready.
add_action( 'plugins_loaded', static function () {
	Plugin::instance()->boot();
} );

// Clear the scheduled clone job + transient on deactivation.
register_deactivation_hook( __FILE__, static function () {
	wp_clear_scheduled_hook( Clone_Runner::HOOK );
	delete_transient( Status_Store::KEY );
} );
