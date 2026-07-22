<?php
/**
 * Self-contained diagnostics: checks WP-Cron health and the loopback HTTP connection
 * so a user stuck on "Queued" can diagnose and fix the problem without server access.
 *
 * @package SandyWP\Cloner
 */

namespace SandyWP\Cloner;

defined( 'ABSPATH' ) || exit;

class Diagnostics {

	/**
	 * Run all checks and return the full diagnostic payload.
	 *
	 * @return array{checks:array,can_force:bool,log:string[]}
	 */
	public function run() {
		$checks = array(
			$this->check_cron_disabled(),
			$this->check_loopback(),
			$this->check_event_scheduled(),
			$this->check_current_status(),
		);

		$status    = ( new Status_Store() )->get();
		$event     = Clone_Runner::find_scheduled_event();
		$can_force = 'queued' === $status['state'] && false !== $event;

		return array(
			'checks'    => $checks,
			'can_force' => $can_force,
			'log'       => $this->format_log( ( new Status_Store() )->get_log() ),
		);
	}

	/**
	 * @return array{id:string,label:string,pass:bool|null,detail:string}
	 */
	private function check_cron_disabled() {
		$disabled = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		return array(
			'id'     => 'cron_disabled',
			'label'  => __( 'WP-Cron', 'sandywp-cloner' ),
			'pass'   => ! $disabled,
			'detail' => $disabled
				? __( 'DISABLE_WP_CRON is true in wp-config.php cron events never fire automatically. Use "Force run" below to bypass it.', 'sandywp-cloner' )
				: __( 'Enabled.', 'sandywp-cloner' ),
		);
	}

	/**
	 * @return array{id:string,label:string,pass:bool|null,detail:string}
	 */
	private function check_loopback() {
		$url      = site_url( 'wp-cron.php?doing_wp_cron=1' );
		$response = wp_remote_post(
			$url,
			array(
				'timeout'   => 10,
				'blocking'  => true,
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core WordPress filter, not a plugin-owned hook.
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'id'     => 'loopback',
				'label'  => __( 'Loopback HTTP', 'sandywp-cloner' ),
				'pass'   => false,
				'detail' => sprintf(
					/* translators: %s: WP_Error message */
					__( 'Failed: %s the server cannot reach itself, so WP-Cron can\'t fire. Use "Force run" below to bypass it.', 'sandywp-cloner' ),
					$response->get_error_message()
				),
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$pass = $code >= 200 && $code < 400;
		return array(
			'id'     => 'loopback',
			'label'  => __( 'Loopback HTTP', 'sandywp-cloner' ),
			'pass'   => $pass,
			'detail' => $pass
				/* translators: %d: HTTP status code */
				? sprintf( __( 'OK (HTTP %d) the server can reach itself.', 'sandywp-cloner' ), $code )
				/* translators: %d: HTTP status code */
				: sprintf( __( 'HTTP %d loopback may be blocked. Use "Force run" below to bypass it.', 'sandywp-cloner' ), $code ),
		);
	}

	/**
	 * @return array{id:string,label:string,pass:bool|null,detail:string}
	 */
	private function check_event_scheduled() {
		$event = Clone_Runner::find_scheduled_event();

		if ( false === $event ) {
			return array(
				'id'     => 'event',
				'label'  => __( 'Clone event', 'sandywp-cloner' ),
				'pass'   => null,
				'detail' => __( 'No pending cron event found either it has already run, or no clone has been started.', 'sandywp-cloner' ),
			);
		}

		$age_seconds = time() - $event->timestamp;
		$overdue     = $age_seconds > 60;
		return array(
			'id'     => 'event',
			'label'  => __( 'Clone event', 'sandywp-cloner' ),
			'pass'   => ! $overdue,
			'detail' => $overdue
				? sprintf(
					/* translators: %s: human-readable time difference */
					__( 'Was due %s ago and has not run WP-Cron is not firing it. Use "Force run" below.', 'sandywp-cloner' ),
					human_time_diff( $event->timestamp )
				)
				: __( 'Scheduled and waiting WP-Cron should pick it up within seconds.', 'sandywp-cloner' ),
		);
	}

	/**
	 * @return array{id:string,label:string,pass:bool|null,detail:string}
	 */
	private function check_current_status() {
		$status = ( new Status_Store() )->get();
		return array(
			'id'     => 'status',
			'label'  => __( 'Current status', 'sandywp-cloner' ),
			'pass'   => null,
			'detail' => sprintf(
				/* translators: 1: state slug, 2: percent integer, 3: human message */
				__( 'State: %1$s · %2$d%% · %3$s', 'sandywp-cloner' ),
				esc_html( $status['state'] ),
				(int) $status['percent'],
				esc_html( $status['message'] )
			),
		);
	}

	/**
	 * Format the stored log entries as plain-text lines.
	 *
	 * @param array $entries Raw entries from Status_Store::get_log().
	 * @return string[]
	 */
	private function format_log( array $entries ) {
		$lines = array();
		foreach ( $entries as $entry ) {
			$lines[] = sprintf( '[%s] %s', date_i18n( 'H:i:s', $entry[0] ), $entry[1] );
		}
		return $lines;
	}
}
