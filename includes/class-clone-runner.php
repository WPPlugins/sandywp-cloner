<?php
/**
 * Orchestrates a clone end to end (build → create → upload → poll), updating the status
 * store as it goes. Runs in the background on a scheduled WP-Cron event so the admin page
 * never blocks.
 *
 * @package SandyWP\Cloner
 */

namespace SandyWP\Cloner;

defined( 'ABSPATH' ) || exit;

class Clone_Runner {

	const HOOK          = 'sandywp_cloner_run_clone';
	const POLL_ATTEMPTS = 200; // ~10 minutes at 3s.
	const POLL_INTERVAL = 3;

	/**
	 * @var Settings
	 */
	private $settings;

	/**
	 * @var Status_Store
	 */
	private $status;

	/**
	 * @param Settings $settings Connection settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
		$this->status   = new Status_Store();
	}

	/**
	 * Find the next scheduled clone event by scanning the cron array directly.
	 *
	 * wp_get_scheduled_event() matches on both hook name AND serialized args, so calling it
	 * without args silently misses events that were scheduled with args (which ours always are).
	 * This helper iterates _get_cron_array() and returns the first event for our hook regardless
	 * of what args it was registered with.
	 *
	 * @return object|false {timestamp, args[]} or false if nothing is queued.
	 */
	public static function find_scheduled_event() {
		$crons = _get_cron_array();
		if ( empty( $crons ) ) {
			return false;
		}
		foreach ( $crons as $timestamp => $cron ) {
			if ( isset( $cron[ self::HOOK ] ) ) {
				foreach ( $cron[ self::HOOK ] as $event ) {
					return (object) array(
						'timestamp' => $timestamp,
						'args'      => isset( $event['args'] ) ? $event['args'] : array(),
					);
				}
			}
		}
		return false;
	}

	/**
	 * Schedule the background clone and nudge cron to run it now.
	 *
	 * @param array  $options Export exclusions to carry into the background run (see
	 *                        Archive_Builder::build()).
	 * @param string $run_id  Run id minted by Status_Store::begin_run(), so cancellation can
	 *                        target this specific run. Both are passed as cron event args.
	 */
	public static function schedule( array $options = array(), $run_id = '' ) {
		// Run id makes each event unique; the AJAX is_running() check guards against overlap.
		wp_schedule_single_event( time(), self::HOOK, array( $options, $run_id ) );
		self::spawn_cron();
	}

	/**
	 * Trigger WP-Cron immediately via a non-blocking loopback (mirrors core spawn_cron()).
	 */
	private static function spawn_cron() {
		if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
			return;
		}
		$url = site_url( 'wp-cron.php?doing_wp_cron=' . sprintf( '%.22F', microtime( true ) ) );
		wp_remote_post(
			$url,
			array(
				'timeout'   => 0.01,
				'blocking'  => false,
				/** This filter is documented in wp-includes/class-wp-http-streams.php */
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core WordPress filter, not a plugin-owned hook.
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
			)
		);
	}

	/**
	 * Filter callback for wp_raise_memory_limit(): raise the ceiling for our clone context to 512M
	 * so a large archive build has headroom. Only takes effect when it exceeds both the host's
	 * current limit and WP_MAX_MEMORY_LIMIT wp_raise_memory_limit() never lowers a bigger limit.
	 *
	 * @return string Memory limit (e.g. "512M").
	 */
	public static function filter_clone_memory_limit() {
		return '512M';
	}

	/**
	 * Run the clone. Long-running; intended for the cron context.
	 *
	 * @param array  $options Export exclusions from the start request (see
	 *                        Archive_Builder::build()). Defaults to a full clone.
	 * @param string $run_id  This run's id; cancellation is matched against it.
	 */
	public function run( $options = array(), $run_id = '' ) {
		// phpcs:ignore WordPress.PHP.IniSet.Risky, Squiz.PHP.DiscouragedFunctions, WordPress.PHP.NoSilencedErrors.Discouraged -- a clone is a long operation; the @ swallows the warning hosts emit when set_time_limit() is disabled.
		@set_time_limit( 0 );
		ignore_user_abort( true );
		// Give the archive build headroom. wp_raise_memory_limit() is the WP-native path and only
		// ever RAISES the limit, so it won't shrink a host that already allows more than our target
		// (a raw ini_set( '512M' ) would). The per-context filter lifts its ceiling to 512M for us.
		add_filter( 'sandywp_cloner_clone_memory_limit', array( __CLASS__, 'filter_clone_memory_limit' ) );
		wp_raise_memory_limit( 'sandywp_cloner_clone' );
		remove_filter( 'sandywp_cloner_clone_memory_limit', array( __CLASS__, 'filter_clone_memory_limit' ) );

		$run_id        = is_string( $run_id ) ? $run_id : '';
		$status        = $this->status;
		$should_cancel = static function () use ( $status, $run_id ) {
			return $status->is_canceled( $run_id );
		};

		$api      = new Api_Client( $this->settings->base_url(), $this->settings->token() );
		$options  = is_array( $options ) ? $options : array();
		$builder  = new Archive_Builder();
		$archive  = null;
		$producer = null;

		try {
			$this->bail_if_canceled( $should_cancel );
			$this->status->log( sprintf( 'Run started (id: %s)', $run_id ) );

			$this->status->progress( 'creating', 8, __( 'Creating the import on SandyWP…', 'sandywp-cloner' ) );
			$import_id = $this->create_import( $api, $options );
			$this->status->set_import_id( $import_id );
			$this->status->log( sprintf( 'Import created (id: %s)', $import_id ) );

			// Prefer the streamed path: build each object and push it straight to object storage,
			// so a multi-GB site never lands on this host's disk. produce() returns false when
			// object storage isn't configured server-side; then we fall back to building the whole
			// .sandywp archive and uploading it (the v1 path).
			$this->bail_if_canceled( $should_cancel );
			$producer = new Stream_Producer( $api, $this->status, $import_id, $should_cancel );
			$streamed = $producer->produce( $builder, $options );

			if ( ! $streamed ) {
				$this->status->log( 'Object storage off; using the bundled-archive path.' );
				$this->status->progress( 'building', 10, __( 'Packaging your site (database + files)…', 'sandywp-cloner' ) );
				$archive = $builder->build( $options, $should_cancel );
				$size    = (int) filesize( $archive );
				$this->status->log( sprintf( 'Archive built: %s', size_format( $size ) ) );
				( new Uploader( $api, $this->status, $import_id, $should_cancel ) )->upload( $archive, $size );
				$this->discard_archive( $archive );
				$archive = null;
			}

			$this->status->log( 'Upload complete, waiting for sandbox restore…' );
			$this->report( $this->poll( $api, $import_id, $should_cancel ) );
		} catch ( Cancelled $cancelled ) {
			$this->status->log( 'Run cancelled by user.' );
			if ( $producer ) {
				$producer->abort();
			}
			$this->discard_archive( $archive );
			$this->status->reset();
		} catch ( \Throwable $error ) {
			// The debug log additionally carries the API's error code (Api_Error only) for
			// troubleshooting; the user-facing failed message stays the plain getMessage() so
			// classifyError() in admin.js can pattern-match it (e.g. the 'quota' bucket).
			$api_code = ( $error instanceof Api_Error && '' !== $error->code ) ? " [{$error->code}]" : '';
			$this->status->log( sprintf( 'Error: %s%s', $error->getMessage(), $api_code ) );
			if ( $producer ) {
				$producer->abort();
			}
			$this->discard_archive( $archive );
			$this->status->progress( 'failed', 0, $error->getMessage() );
		}
	}

	/**
	 * Delete the built archive and the (now-empty) working directory it lived in.
	 *
	 * @param string|null $archive Archive path.
	 */
	private function discard_archive( $archive ) {
		if ( ! is_string( $archive ) || ! file_exists( $archive ) ) {
			return;
		}
		$dir = dirname( $archive );
		wp_delete_file( $archive );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged -- removing our own emptied temp dir.
		@rmdir( $dir );
	}

	/**
	 * Throw Cancelled if the user has requested cancellation of this run.
	 *
	 * @param callable|null $should_cancel Cancellation probe.
	 * @throws Cancelled When cancellation has been requested.
	 */
	private function bail_if_canceled( $should_cancel ) {
		if ( $should_cancel && call_user_func( $should_cancel ) ) {
			throw new Cancelled( 'canceled' );
		}
	}

	/**
	 * @param Api_Client $api     API client.
	 * @param array      $options This run's export exclusions (see declared_size_bytes()),
	 *                            carried along so SandyWP's pre-upload quota check sees the size
	 *                            of the clone this run will actually produce, not the untrimmed one.
	 * @return string Import id.
	 * @throws Api_Error|\RuntimeException On failure (e.g. HTTP 402 when the estimated size
	 *                                     would put the sandbox over its storage quota).
	 */
	private function create_import( Api_Client $api, array $options = array() ) {
		$request_body = array( 'sourceUrl' => home_url() );
		$declared     = $this->declared_size_bytes( $options );
		if ( null !== $declared ) {
			$request_body['declaredSizeBytes'] = $declared;
		}

		$body = Api_Client::json(
			$api->request(
				$api->url( '/api/app/imports' ),
				array(
					'method'  => 'POST',
					'timeout' => 60,
					'headers' => array( 'Content-Type' => 'application/json' ),
					'body'    => wp_json_encode( $request_body ),
				),
				'Create import'
			)
		);
		$import_id = is_array( $body ) && isset( $body['importId'] ) ? $body['importId'] : '';
		if ( '' === $import_id ) {
			throw new \RuntimeException( esc_html__( 'SandyWP did not return an import id.', 'sandywp-cloner' ) );
		}
		return (string) $import_id;
	}

	/**
	 * Best-effort estimate of this run's incoming UNCOMPRESSED size, from Preflight's cached
	 * totalBytes (dbBytes + filesBytes) minus whichever Trim exclusions this run applied same
	 * $options that Archive_Builder::build() honors and Preflight's own `deltas` are keyed by, so
	 * e.g. a "Retry without media" run declares the trimmed size, not the original one. Lets
	 * SandyWP reject an over-quota clone before a single byte uploads (see create_import()).
	 *
	 * Deliberately swallows any Preflight failure and returns null (SandyWP then just skips its
	 * pre-check): a sizing ESTIMATE must never be the reason an otherwise-good clone can't start.
	 *
	 * @param array $options This run's export exclusions.
	 * @return int|null Estimated bytes, or null if it could not be computed.
	 */
	private function declared_size_bytes( array $options ) {
		try {
			$preflight = ( new Preflight() )->get();
		} catch ( \Throwable $error ) {
			return null;
		}
		$total  = isset( $preflight['totalBytes'] ) ? (int) $preflight['totalBytes'] : 0;
		$deltas = isset( $preflight['deltas'] ) && is_array( $preflight['deltas'] ) ? $preflight['deltas'] : array();
		foreach ( $deltas as $key => $bytes ) {
			if ( ! empty( $options[ $key ] ) ) {
				$total -= (int) $bytes;
			}
		}
		return max( 0, $total );
	}

	/**
	 * Poll the import until the sandbox is ready, failed, or we give up.
	 *
	 * @param Api_Client    $api           API client.
	 * @param string        $import_id     Import id.
	 * @param callable|null $should_cancel Cancellation probe.
	 * @return array{status:string,siteUrl?:string,magicLoginUrl?:string,failureReason?:string}
	 * @throws Cancelled When cancellation has been requested.
	 */
	private function poll( Api_Client $api, $import_id, $should_cancel = null ) {
		$url = $api->url( '/api/app/imports/' . rawurlencode( $import_id ) );

		for ( $attempt = 0; $attempt < self::POLL_ATTEMPTS; $attempt++ ) {
			$this->bail_if_canceled( $should_cancel );
			$body   = Api_Client::json(
				$api->request( $url, array( 'method' => 'GET', 'timeout' => 30 ), 'Check status' )
			);
			$record = is_array( $body ) && isset( $body['import'] ) ? $body['import'] : array();
			$state  = isset( $record['status'] ) ? $record['status'] : 'restoring';

			if ( 'ready' === $state ) {
				return array(
					'status'        => 'ready',
					'siteUrl'       => isset( $body['siteUrl'] ) ? $body['siteUrl'] : '',
					'magicLoginUrl' => isset( $body['magicLoginUrl'] ) ? $body['magicLoginUrl'] : '',
				);
			}
			if ( 'failed' === $state ) {
				return array(
					'status'        => 'failed',
					'failureReason' => isset( $record['failureReason'] ) ? $record['failureReason'] : '',
				);
			}

			// Surface the worker's live restore step (message + step/totalSteps) when Main returns a
			// `progress` object; otherwise fall back to the old gentle incrementing percent so this
			// keeps working against an older Main that doesn't include it.
			$progress = is_array( $body ) && isset( $body['progress'] ) && is_array( $body['progress'] ) ? $body['progress'] : array();
			$this->status->set_restore_progress( $progress, min( 98, 84 + $attempt ) );
			sleep( self::POLL_INTERVAL );
		}

		return array( 'status' => 'restoring' );
	}

	/**
	 * Write the terminal status (ready / failed / still restoring).
	 *
	 * @param array $result Poll result.
	 */
	private function report( array $result ) {
		$status = isset( $result['status'] ) ? $result['status'] : 'restoring';

		if ( 'ready' === $status && ! empty( $result['siteUrl'] ) ) {
			$this->status->mark_ready(
				$result['siteUrl'],
				! empty( $result['magicLoginUrl'] ) ? $result['magicLoginUrl'] : ''
			);
			return;
		}

		if ( 'failed' === $status ) {
			$reason = ! empty( $result['failureReason'] ) ? $result['failureReason'] : __( 'unknown error', 'sandywp-cloner' );
			/* translators: %s: failure reason. */
			$this->status->progress( 'failed', 0, sprintf( __( 'Import failed: %s', 'sandywp-cloner' ), $reason ) );
			return;
		}

		$this->status->progress( 'restoring', 95, __( 'Uploaded still restoring. Check your SandyWP dashboard shortly.', 'sandywp-cloner' ) );
	}
}
