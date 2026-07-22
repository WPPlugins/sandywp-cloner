<?php
/**
 * Main plugin object: loads translations and wires the components together.
 *
 * @package SandyWP\Cloner
 */

namespace SandyWP\Cloner;

defined( 'ABSPATH' ) || exit;

class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * @var Settings
	 */
	private $settings;

	/**
	 * Get the singleton instance.
	 *
	 * @return Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Wire up hooks. Safe to call once.
	 */
	public function boot() {
		$this->settings = new Settings();

		( new Admin_Page( $this->settings ) )->register();
		( new Ajax_Controller( $this->settings ) )->register();
		// Handles the OAuth redirect back from Main onto the admin page.
		( new Connect( $this->settings ) )->register();

		// The clone runs in the background on a scheduled cron event (options + run id args).
		add_action( Clone_Runner::HOOK, array( $this, 'run_clone' ), 10, 2 );
	}

	/**
	 * Cron callback: run the clone.
	 *
	 * @param array  $options Export exclusions passed through from the scheduled event.
	 * @param string $run_id  This run's id, for cancellation matching.
	 */
	public function run_clone( $options = array(), $run_id = '' ) {
		( new Clone_Runner( $this->settings ) )->run(
			is_array( $options ) ? $options : array(),
			is_string( $run_id ) ? $run_id : ''
		);
	}
}
