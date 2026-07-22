<?php
/**
 * The current clone's progress, stored in a transient so the admin page can poll it.
 *
 * @package SandyWP\Cloner
 */

namespace SandyWP\Cloner;

defined( 'ABSPATH' ) || exit;

class Status_Store {

	const KEY = 'sandywp_cloner_status';

	/**
	 * The id of the run currently scheduled/running. Lets cancellation target one specific
	 * run, so canceling run A can never abort a later run B.
	 */
	const RUN_KEY = 'sandywp_cloner_run';

	/**
	 * The id of the run a user has asked to cancel. Compared against the runner's own id.
	 */
	const CANCEL_KEY = 'sandywp_cloner_cancel';

	/**
	 * The SandyWP import id for the active run. Lets a cancel tell the server to abort the
	 * server-side import + restore job, not just the local build/upload.
	 */
	const IMPORT_KEY = 'sandywp_cloner_import';

	/**
	 * The clone's total payload size in bytes for the active run, captured during upload. Survives
	 * the terminal 'ready' status write (which replaces the payload) so the success screen and the
	 * history entry can show the size. Kept as its own transient rather than a status field.
	 */
	const SIZE_KEY = 'sandywp_cloner_size';

	/**
	 * Unix timestamp the active run started, for the success screen's elapsed-time readout.
	 */
	const START_KEY = 'sandywp_cloner_start';

	const ACTIVE_STATES = array( 'queued', 'building', 'creating', 'uploading', 'restoring' );

	/**
	 * Append-only debug log; keyed by run so entries never bleed across clones.
	 */
	const LOG_KEY = 'sandywp_cloner_log';

	/**
	 * @return array{state:string,percent:int,message:string}
	 */
	public function get() {
		$status = get_transient( self::KEY );
		if ( ! is_array( $status ) ) {
			return array(
				'state'   => 'idle',
				'percent' => 0,
				'message' => '',
			);
		}
		return $status;
	}

	/**
	 * @param array $status Status payload.
	 */
	public function set( array $status ) {
		set_transient( self::KEY, $status, HOUR_IN_SECONDS );
	}

	/**
	 * Update progress.
	 *
	 * @param string $state   Lifecycle state.
	 * @param int    $percent 0-100.
	 * @param string $message Human-readable message.
	 * @param array  $extra   Extra fields (e.g. siteUrl).
	 */
	public function progress( $state, $percent, $message, array $extra = array() ) {
		$this->set(
			array_merge(
				array(
					'state'   => $state,
					'percent' => (int) $percent,
					'message' => $message,
				),
				$extra
			)
		);
	}

	/**
	 * Write the terminal "ready" status, folding in the clone size + elapsed time and recording the
	 * clone in history. Shared by the background runner and the admin-poll reconciliation so the
	 * success payload is identical whichever path reaches "ready" first. Idempotent enough: history
	 * de-dupes on sandbox URL, so a double call won't add two rows.
	 *
	 * @param string $site_url        Sandbox public URL.
	 * @param string $magic_login_url One-time login URL (falls back to the site URL).
	 */
	public function mark_ready( $site_url, $magic_login_url = '' ) {
		$size    = $this->clone_size();
		$started = $this->run_started_at();
		$elapsed = $started > 0 ? max( 0, time() - $started ) : 0;

		$this->progress(
			'ready',
			100,
			__( 'Your sandbox is live.', 'sandywp-cloner' ),
			array(
				'siteUrl'         => $site_url,
				'magicLoginUrl'   => '' !== $magic_login_url ? $magic_login_url : $site_url,
				'sizeBytes'       => $size,
				'elapsedSeconds'  => $elapsed,
			)
		);
		History::record( $site_url, $size );
	}

	/**
	 * Fold a server-side restore `progress` object (from GET /api/app/imports/{id}) into the live
	 * status during the `restoring` state. Surfaces the real step message and, when the worker
	 * tagged step/totalSteps, a real percent (so the admin bar tracks the restore instead of the
	 * old fake incrementing number). Also stamps `restoreUpdatedAt` so the UI can show activity
	 * freshness (running vs stuck). Backward compatible: with no/partial progress it keeps a gentle
	 * fallback percent and just refreshes the heartbeat.
	 *
	 * @param array $progress   The server `progress` object: { message, step, totalSteps, updatedAt }.
	 *                          Any field may be missing against an older Main.
	 * @param int   $fallback   Percent to use when step/totalSteps are absent (the caller's gentle
	 *                          incrementing value), clamped to the restore band.
	 */
	public function set_restore_progress( array $progress, $fallback ) {
		$message = isset( $progress['message'] ) && is_string( $progress['message'] ) && '' !== $progress['message']
			? $progress['message']
			: __( 'Restoring your site on SandyWP…', 'sandywp-cloner' );

		$step  = isset( $progress['step'] ) && is_numeric( $progress['step'] ) ? (int) $progress['step'] : 0;
		$total = isset( $progress['totalSteps'] ) && is_numeric( $progress['totalSteps'] ) ? (int) $progress['totalSteps'] : 0;

		// A real percent when the worker numbered the step; otherwise the caller's fallback. Restore
		// is the tail of the whole clone, so map step progress into an 85–99% band the package +
		// upload phases already consumed the lower range, and we never show 100% until truly ready.
		if ( $step > 0 && $total > 0 ) {
			$ratio   = min( 1.0, max( 0.0, $step / $total ) );
			$percent = (int) round( 85 + ( $ratio * 14 ) );
		} else {
			$percent = (int) $fallback;
		}
		$percent = max( 85, min( 99, $percent ) );

		$extra = array(
			'restoreUpdatedAt' => time(),
		);
		if ( $step > 0 && $total > 0 ) {
			$extra['restoreStep']       = $step;
			$extra['restoreTotalSteps'] = $total;
		}

		$this->progress( 'restoring', $percent, $message, $extra );
	}

	/**
	 * @return bool True when a clone is currently in progress.
	 */
	public function is_running() {
		$status = $this->get();
		return in_array( isset( $status['state'] ) ? $status['state'] : 'idle', self::ACTIVE_STATES, true );
	}

	/**
	 * Mint a fresh run id and record it as the active run. Returns the id, which is carried
	 * into the background job so it can recognise a cancellation aimed at it.
	 *
	 * @return string
	 */
	public function begin_run() {
		$run_id = wp_generate_password( 12, false );
		set_transient( self::RUN_KEY, $run_id, 2 * HOUR_IN_SECONDS );
		set_transient( self::START_KEY, time(), 2 * HOUR_IN_SECONDS );
		return $run_id;
	}

	/**
	 * @return int Unix timestamp the active run started, or 0 if unknown.
	 */
	public function run_started_at() {
		$at = get_transient( self::START_KEY );
		return is_numeric( $at ) ? (int) $at : 0;
	}

	/**
	 * @return string The active run id, or '' if none.
	 */
	public function active_run() {
		$id = get_transient( self::RUN_KEY );
		return is_string( $id ) ? $id : '';
	}

	/**
	 * Flag the active run for cancellation.
	 *
	 * @return string The run id that was flagged, or '' if there was no active run.
	 */
	public function request_cancel() {
		$id = $this->active_run();
		if ( '' !== $id ) {
			set_transient( self::CANCEL_KEY, $id, HOUR_IN_SECONDS );
		}
		return $id;
	}

	/**
	 * @param string $run_id The runner's own id.
	 * @return bool True if cancellation was requested for this specific run.
	 */
	public function is_canceled( $run_id ) {
		return '' !== $run_id && get_transient( self::CANCEL_KEY ) === $run_id;
	}

	/**
	 * Record the SandyWP import id for the active run, so a cancel can abort it server-side.
	 *
	 * @param string $import_id Import id.
	 */
	public function set_import_id( $import_id ) {
		set_transient( self::IMPORT_KEY, (string) $import_id, 2 * HOUR_IN_SECONDS );
	}

	/**
	 * @return string The active run's SandyWP import id, or '' if none.
	 */
	public function import_id() {
		$id = get_transient( self::IMPORT_KEY );
		return is_string( $id ) ? $id : '';
	}

	/**
	 * Record the clone's total payload size (bytes) for the active run.
	 *
	 * @param int $bytes Total bytes.
	 */
	public function set_clone_size( $bytes ) {
		set_transient( self::SIZE_KEY, max( 0, (int) $bytes ), 2 * HOUR_IN_SECONDS );
	}

	/**
	 * @return int The active run's clone size in bytes, or 0 if unknown.
	 */
	public function clone_size() {
		$bytes = get_transient( self::SIZE_KEY );
		return is_numeric( $bytes ) ? (int) $bytes : 0;
	}

	/**
	 * Clear the live status back to idle and forget the active run. The cancel flag is left
	 * to expire on its own it is keyed to a run id, so it cannot affect a future run.
	 */
	public function reset() {
		delete_transient( self::KEY );
		delete_transient( self::RUN_KEY );
		delete_transient( self::LOG_KEY );
		delete_transient( self::IMPORT_KEY );
		delete_transient( self::SIZE_KEY );
		delete_transient( self::START_KEY );
	}

	/**
	 * Append a timestamped message to the debug log for the current run.
	 *
	 * @param string $message Human-readable log line.
	 */
	public function log( $message ) {
		$entries   = get_transient( self::LOG_KEY );
		$entries   = is_array( $entries ) ? $entries : array();
		$entries[] = array( time(), $message );
		if ( count( $entries ) > 100 ) {
			$entries = array_slice( $entries, -100 );
		}
		set_transient( self::LOG_KEY, $entries, 6 * HOUR_IN_SECONDS );
	}

	/**
	 * Return all stored log entries as [ [timestamp, message], ... ].
	 *
	 * @return array
	 */
	public function get_log() {
		$entries = get_transient( self::LOG_KEY );
		return is_array( $entries ) ? $entries : array();
	}
}
