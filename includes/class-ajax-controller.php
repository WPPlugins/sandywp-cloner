<?php
/**
 * Admin-ajax endpoints: start a clone (schedules the background job) and poll its status.
 *
 * @package SandyWP\Cloner
 */

namespace SandyWP\Cloner;

defined( 'ABSPATH' ) || exit;

class Ajax_Controller {

	const NONCE = 'sandywp_cloner';

	/**
	 * Throttle flag (transient): at most one authoritative server status refresh every few
	 * seconds, since the admin page polls faster than that.
	 */
	const REFRESH_KEY = 'sandywp_cloner_status_refresh';

	/**
	 * @var Settings
	 */
	private $settings;

	/**
	 * @var Status_Store
	 */
	private $status;

	/**
	 * @var Connect
	 */
	private $connect;

	/**
	 * @param Settings $settings Connection settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
		$this->status   = new Status_Store();
		$this->connect  = new Connect( $settings );
	}

	/**
	 * Register the AJAX hooks (logged-in only).
	 */
	public function register() {
		add_action( 'wp_ajax_sandywp_cloner_start', array( $this, 'start' ) );
		add_action( 'wp_ajax_sandywp_cloner_save', array( $this, 'save' ) );
		add_action( 'wp_ajax_sandywp_cloner_status', array( $this, 'status' ) );
		add_action( 'wp_ajax_sandywp_cloner_cancel', array( $this, 'cancel' ) );
		add_action( 'wp_ajax_sandywp_cloner_reset', array( $this, 'reset' ) );
		add_action( 'wp_ajax_sandywp_cloner_diagnose', array( $this, 'diagnose' ) );
		add_action( 'wp_ajax_sandywp_cloner_force_run', array( $this, 'force_run' ) );
		// Connect flow + pre-flight sizing (added for the OAuth connect + redesign).
		add_action( 'wp_ajax_sandywp_cloner_connect_start', array( $this, 'connect_start' ) );
		add_action( 'wp_ajax_sandywp_cloner_disconnect', array( $this, 'disconnect' ) );
		add_action( 'wp_ajax_sandywp_cloner_validate_token', array( $this, 'validate_token' ) );
		add_action( 'wp_ajax_sandywp_cloner_preflight', array( $this, 'preflight' ) );
	}

	/**
	 * Begin the OAuth connect: return the Main authorize URL for the browser to navigate to. The
	 * PKCE verifier + state are stashed server-side by Connect::start_url().
	 */
	public function connect_start() {
		check_ajax_referer( self::NONCE );
		$this->require_cap();
		wp_send_json_success( array( 'url' => $this->connect->start_url() ) );
	}

	/**
	 * Disconnect: forget the stored token + account email so the page returns to first-run.
	 */
	public function disconnect() {
		check_ajax_referer( self::NONCE );
		$this->require_cap();

		if ( $this->status->is_running() ) {
			wp_send_json_error( array( 'message' => __( 'Finish or cancel the running clone before disconnecting.', 'sandywp-cloner' ) ), 409 );
		}
		$this->settings->disconnect();
		wp_send_json_success( array( 'disconnected' => true ) );
	}

	/**
	 * Inline validation for the manual-token fallback: ping SandyWP's identity endpoint with the
	 * pasted token and, on success, report the account email (and remember it). Does not persist the
	 * token saving still happens on Save/Clone so a typo can be corrected before committing.
	 */
	public function validate_token() {
		check_ajax_referer( self::NONCE );
		$this->require_cap();

		$token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';
		if ( '' === $token ) {
			wp_send_json_error( array( 'message' => __( 'Paste your API token first.', 'sandywp-cloner' ) ), 400 );
		}

		try {
			$api  = new Api_Client( $this->settings->base_url(), $token );
			$body = Api_Client::json(
				$api->request(
					$api->url( '/api/account/me' ),
					array( 'method' => 'GET', 'timeout' => 20 ),
					'Verify token'
				)
			);
		} catch ( \Throwable $error ) {
			wp_send_json_error( array( 'message' => __( 'That token was not accepted. Copy a fresh one from your SandyWP account.', 'sandywp-cloner' ) ), 400 );
		}

		$email = is_array( $body ) && isset( $body['email'] ) ? (string) $body['email'] : '';
		wp_send_json_success( array( 'email' => $email ) );
	}

	/**
	 * Return the pre-flight sizing manifest (DB size, files/media size, per-exclusion deltas, time
	 * estimate). Cached in a transient; pass force=1 to recompute.
	 */
	public function preflight() {
		check_ajax_referer( self::NONCE );
		$this->require_cap();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked above.
		$force = ! empty( $_POST['force'] );
		wp_send_json_success( ( new Preflight() )->get( $force ) );
	}

	/**
	 * Persist the API token (and base URL) without starting a clone. The base URL field is
	 * hidden in the UI and defaults to https://app.sandywp.com, so only the token is required.
	 */
	public function save() {
		check_ajax_referer( self::NONCE );
		$this->require_cap();

		$token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';
		if ( '' === $token ) {
			wp_send_json_error( array( 'message' => __( 'Paste your API token first.', 'sandywp-cloner' ) ), 400 );
		}

		$this->settings->save( $this->resolve_base_url(), $token );
		// The client passes the email it just validated (via validate_token) so the connected strip
		// can show it without another round-trip. Empty is fine the strip just omits it.
		$email = isset( $_POST['email'] ) ? sanitize_text_field( wp_unslash( $_POST['email'] ) ) : '';
		$this->settings->set_account_email( $email );
		Preflight::forget(); // a new/changed token may point at a different account.

		wp_send_json_success( array( 'saved' => true ) );
	}

	/**
	 * Validate, persist settings, and schedule the background clone.
	 */
	public function start() {
		check_ajax_referer( self::NONCE );
		$this->require_cap();

		if ( $this->status->is_running() ) {
			wp_send_json_error( array( 'message' => __( 'A clone is already running.', 'sandywp-cloner' ) ), 409 );
		}

		// The token is whatever is already stored set by the OAuth connect flow or by saving a
		// pasted token. Only the legacy paste path still sends one in the request; when it does we
		// persist it first. We must NOT require $_POST['token']: after an OAuth connect the browser
		// has no token to send, so reading it from the request would wrongly fail with "API token
		// is required" even though the site is connected.
		$posted_token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';
		if ( '' !== $posted_token ) {
			$this->settings->save( $this->resolve_base_url(), $posted_token );
		}
		if ( ! $this->settings->is_connected() ) {
			wp_send_json_error( array( 'message' => __( 'Connect to SandyWP before cloning.', 'sandywp-cloner' ) ), 400 );
		}

		$run_id = $this->status->begin_run();
		$this->status->progress( 'queued', 2, __( 'Queued…', 'sandywp-cloner' ) );
		Clone_Runner::schedule( $this->export_options(), $run_id );

		wp_send_json_success( array( 'started' => true ) );
	}

	/**
	 * Request cancellation of the running clone: flag the active run, drop any pending cron
	 * event, and reset the status so the page returns to the form. The background job (if it
	 * has already started) sees the flag at its next checkpoint and unwinds.
	 */
	public function cancel() {
		check_ajax_referer( self::NONCE );
		$this->require_cap();

		$this->status->request_cancel();
		wp_clear_scheduled_hook( Clone_Runner::HOOK );
		// Capture the server import id before reset() clears it, then tell SandyWP to abort the
		// server-side import + restore job local cancellation only stops the build/upload here.
		$import_id = $this->status->import_id();
		$this->status->reset();
		if ( '' !== $import_id ) {
			$this->cancel_remote_import( $import_id );
		}

		wp_send_json_success( array( 'canceled' => true ) );
	}

	/**
	 * Best-effort request to SandyWP to cancel the server-side import (aborts any in-flight
	 * upload, the restore job, and tears down a half-built sandbox). Failures are swallowed:
	 * the local clone is already stopped, so a remote-cancel error must not surface in the UI.
	 *
	 * @param string $import_id SandyWP import id.
	 */
	private function cancel_remote_import( $import_id ) {
		try {
			$api = new Api_Client( $this->settings->base_url(), $this->settings->token() );
			$api->request(
				$api->url( '/api/app/imports/' . rawurlencode( $import_id ) ),
				array(
					'method'  => 'DELETE',
					'timeout' => 30,
					'headers' => array( 'Content-Type' => 'application/json' ),
				),
				'Cancel import'
			);
		} catch ( \Throwable $ignored ) {
			// Intentionally ignored.
		}
	}

	/**
	 * Dismiss a finished run so the page returns to the form. Used by "Clone again" after a
	 * clone has succeeded or failed: it clears the stored status so a page refresh starts
	 * fresh instead of replaying the terminal screen. Unlike cancel() there is no running job
	 * to unwind, so no cancellation flag is raised and no cron event is dropped. Guard against
	 * a live run anyway so this can never silently orphan an in-progress clone.
	 */
	public function reset() {
		check_ajax_referer( self::NONCE );
		$this->require_cap();

		if ( $this->status->is_running() ) {
			wp_send_json_error( array( 'message' => __( 'A clone is still running.', 'sandywp-cloner' ) ), 409 );
		}

		$this->status->reset();

		wp_send_json_success( array( 'reset' => true ) );
	}

	/**
	 * Resolve the SandyWP base URL for save/start. The UI posts it from a hidden field, but it
	 * is optional: an empty value falls back to the stored setting, which itself defaults to
	 * https://app.sandywp.com. Callers verify the nonce before invoking this.
	 *
	 * @return string
	 */
	private function resolve_base_url() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked by the calling handler.
		$posted = isset( $_POST['base_url'] ) ? esc_url_raw( wp_unslash( $_POST['base_url'] ) ) : '';
		return '' !== $posted ? $posted : $this->settings->base_url();
	}

	/**
	 * Read the opt-in export exclusions from the start request (nonce already verified).
	 *
	 * @return array<string,bool>
	 */
	private function export_options() {
		$keys    = array(
			'exclude_media',
			'exclude_revisions',
			'exclude_spam_comments',
			'exclude_inactive_themes',
			'exclude_inactive_plugins',
		);
		$options = array();
		foreach ( $keys as $key ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce is verified in start() before this runs; value is only tested for truthiness ('0'/'' are falsy).
			$options[ $key ] = ! empty( $_POST[ $key ] );
		}
		return $options;
	}

	/**
	 * Return the current clone status.
	 */
	public function status() {
		check_ajax_referer( self::NONCE );
		$this->require_cap();
		$this->maybe_refresh_from_server();
		wp_send_json_success( $this->status->get() );
	}

	/**
	 * While a clone is mid-flight, fold SandyWP's authoritative import status into the local one
	 * so the UI converges to ready/failed even when the restore outlives the background poller.
	 *
	 * The background run (Clone_Runner::poll) only chases the server for ~10 minutes after the
	 * upload; a larger site's restore can take longer, which is what leaves the bar parked at
	 * "Uploaded still restoring" forever even though the sandbox already went live. The admin
	 * page polls this endpoint the whole time the state is non-terminal, so refreshing here
	 * (best-effort and throttled) updates the screen without depending on the cron process still
	 * being alive. The same GET also reconciles the server-side import record to its final state.
	 */
	private function maybe_refresh_from_server() {
		$status = $this->status->get();
		$state  = isset( $status['state'] ) ? $status['state'] : 'idle';
		// Terminal/idle states are final; only refresh while the server may still be working.
		if ( in_array( $state, array( 'ready', 'failed', 'idle' ), true ) ) {
			return;
		}
		$import_id = $this->status->import_id();
		if ( '' === $import_id ) {
			return; // No server-side import yet (still queuing/creating locally).
		}
		// Throttle to one round-trip every few seconds regardless of how fast the page polls.
		if ( false !== get_transient( self::REFRESH_KEY ) ) {
			return;
		}
		set_transient( self::REFRESH_KEY, 1, 5 );

		try {
			$api  = new Api_Client( $this->settings->base_url(), $this->settings->token() );
			$body = Api_Client::json(
				$api->request(
					$api->url( '/api/app/imports/' . rawurlencode( $import_id ) ),
					array( 'method' => 'GET', 'timeout' => 15 ),
					'Check status'
				)
			);
		} catch ( \Throwable $error ) {
			return; // Network / 4xx / cancel race keep the last status and try again next poll.
		}

		$record       = is_array( $body ) && isset( $body['import'] ) ? $body['import'] : array();
		$server_state = isset( $record['status'] ) ? $record['status'] : '';

		if ( 'ready' === $server_state && ! empty( $body['siteUrl'] ) ) {
			$this->status->mark_ready(
				$body['siteUrl'],
				! empty( $body['magicLoginUrl'] ) ? $body['magicLoginUrl'] : ''
			);
		} elseif ( 'failed' === $server_state ) {
			$reason = ! empty( $record['failureReason'] ) ? $record['failureReason'] : __( 'unknown error', 'sandywp-cloner' );
			/* translators: %s: failure reason. */
			$this->status->progress( 'failed', 0, sprintf( __( 'Import failed: %s', 'sandywp-cloner' ), $reason ) );
		} elseif ( 'restoring' === $server_state && 'restoring' === $state ) {
			// The restore is still running and, since a large restore can outlive the background
			// poller (Clone_Runner::poll), this refresh is what keeps the bar moving to completion.
			// Fold in the worker's live step (message + step/totalSteps) when Main returns a
			// `progress` object; a gentle fallback keeps the bar from freezing against an older Main.
			$progress = is_array( $body ) && isset( $body['progress'] ) && is_array( $body['progress'] ) ? $body['progress'] : array();
			$fallback = isset( $status['percent'] ) ? max( 85, (int) $status['percent'] ) : 90;
			$this->status->set_restore_progress( $progress, $fallback );
		}
		// Otherwise the server is still uploading leave the local bar untouched.
	}

	/**
	 * Run self-diagnostics (cron, loopback, event queue, log) and return the results.
	 * Safe to call at any time; does not modify any state.
	 */
	public function diagnose() {
		check_ajax_referer( self::NONCE );
		$this->require_cap();
		wp_send_json_success( ( new Diagnostics() )->run() );
	}

	/**
	 * Bypass WP-Cron and run the clone directly in this request.
	 *
	 * Useful when the server's loopback HTTP is broken or DISABLE_WP_CRON is set and a clone
	 * is stuck at "queued". The JSON response is flushed to the browser immediately so it does
	 * not time out waiting; the clone then runs in the background until the process finishes.
	 */
	public function force_run() {
		check_ajax_referer( self::NONCE );
		$this->require_cap();

		if ( 'queued' !== $this->status->get()['state'] ) {
			wp_send_json_error( array( 'message' => __( 'Force run is only available when the clone is stuck at "Queued". Cancel and start a new clone if the status is different.', 'sandywp-cloner' ) ), 400 );
		}

		$event   = Clone_Runner::find_scheduled_event();
		$options = ( $event && isset( $event->args[0] ) ) ? $event->args[0] : array();
		$run_id  = ( $event && isset( $event->args[1] ) ) ? $event->args[1] : $this->status->active_run();

		if ( false === $event && '' === $run_id ) {
			wp_send_json_error( array( 'message' => __( 'Clone event not found. Cancel and start a new clone.', 'sandywp-cloner' ) ), 404 );
		}

		// Remove the event using its exact timestamp+args so WP-Cron cannot also fire it later.
		// wp_clear_scheduled_hook() without args uses md5(serialize([])) which misses events
		// registered with args, so we unschedule directly by timestamp.
		if ( $event ) {
			wp_unschedule_event( $event->timestamp, Clone_Runner::HOOK, $event->args );
		}

		$this->status->log( 'Force run triggered via admin.' );

		// Send the JSON response and close the HTTP connection before the long-running work
		// starts this prevents browser / proxy timeouts during the clone.
		$json = wp_json_encode( array( 'success' => true, 'data' => array( 'started' => true ) ) );

		// Discard any buffered output from WordPress so only our payload is sent.
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		header( 'Content-Type: application/json; charset=' . get_option( 'blog_charset' ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Connection: close' );
		header( 'Content-Length: ' . strlen( $json ) );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON-encoded payload
		echo $json;
		flush();

		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		}

		ignore_user_abort( true );

		( new Clone_Runner( $this->settings ) )->run( $options, $run_id );

		exit;
	}

	/**
	 * Bail with 403 if the user lacks the capability.
	 */
	private function require_cap() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'sandywp-cloner' ) ), 403 );
		}
	}
}
