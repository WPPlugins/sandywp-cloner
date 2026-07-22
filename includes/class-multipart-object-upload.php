<?php
/**
 * A streaming sink for one Phase 2/3 import object (database.sql.gz, files-NNN.tar, or
 * manifest.json). Bytes are fed in incrementally via write(); the sink lazily creates the
 * object's multipart upload server-side on first use, buffers up to the server-issued part
 * size, PUTs each full part straight to its presigned object-storage URL, and seals the object
 * on finish(). Nothing larger than one part is ever held in memory, so the source host's peak
 * footprint stays at ~one part regardless of site size.
 *
 * @package SandyWP\Cloner
 */

namespace SandyWP\Cloner;

defined( 'ABSPATH' ) || exit;

class Multipart_Object_Upload {

	const MIN_PART_BYTES     = 5242880;  // S3 multipart minimum (except the final part).
	const DEFAULT_PART_BYTES = 67108864; // Fallback if the server doesn't return a part size.

	// 16 MiB: the connector's part size, so CONCURRENCY in flight (~64 MiB) stays modest while
	// giving fine-grained parallelism. Caps the server-issued size, still >= min.
	const PARALLEL_PART_BYTES = 16777216;

	// Parts PUT to object storage at once (hides latency / saturates the source uplink the main
	// throughput lever).
	const CONCURRENCY = 4;

	/**
	 * @var Api_Client
	 */
	private $api;

	/**
	 * @var string API path base for this import.
	 */
	private $base;

	/**
	 * @var string Object name (e.g. "database.sql.gz").
	 */
	private $object;

	/**
	 * @var callable|null Cancellation probe.
	 */
	private $should_cancel;

	/**
	 * @var int Part size in bytes (from the server's init response).
	 */
	private $part_size = self::DEFAULT_PART_BYTES;

	/**
	 * @var bool Whether this object's multipart upload has been created server-side.
	 */
	private $initialized = false;

	/**
	 * @var string Pending bytes not yet large enough to form a full part.
	 */
	private $buffer = '';

	/**
	 * @var int Number of parts uploaded so far.
	 */
	private $part_number = 0;

	/**
	 * @var int Total bytes accepted via write().
	 */
	private $total = 0;

	/**
	 * @var array Full parts queued for the next parallel flush: [ ['number'=>int,'body'=>string], ... ].
	 */
	private $pending = array();

	/**
	 * @param Api_Client    $api           API client.
	 * @param string        $import_id     Import id.
	 * @param string        $object        Object name under the import prefix.
	 * @param callable|null $should_cancel Cancellation probe.
	 */
	public function __construct( Api_Client $api, $import_id, $object, $should_cancel = null ) {
		$this->api           = $api;
		$this->base          = '/api/app/imports/' . rawurlencode( $import_id );
		$this->object        = $object;
		$this->should_cancel = $should_cancel;
	}

	/**
	 * Accept bytes, flushing full parts to object storage as the buffer fills.
	 *
	 * @param string $data Bytes.
	 * @throws Cancelled On cancellation.
	 * @throws \RuntimeException On upload failure.
	 */
	public function write( $data ) {
		if ( '' === $data ) {
			return;
		}
		$this->ensure_initialized();
		$this->total  += strlen( $data );
		$this->buffer .= $data;
		while ( strlen( $this->buffer ) >= $this->part_size ) {
			$part         = substr( $this->buffer, 0, $this->part_size );
			$this->buffer = substr( $this->buffer, $this->part_size );
			$this->queue_part( $part );
		}
	}

	/**
	 * Flush the trailing partial part and seal the object.
	 *
	 * @return int Total bytes uploaded for this object.
	 * @throws \RuntimeException On failure.
	 */
	public function finish() {
		$this->ensure_initialized();
		// Queue the trailing partial part (and guarantee at least one part for an empty object),
		// then flush whatever's left in parallel.
		if ( '' !== $this->buffer || ( 0 === $this->part_number && empty( $this->pending ) ) ) {
			$this->queue_part( $this->buffer );
			$this->buffer = '';
		}
		$this->flush_pending();

		$this->api->request(
			$this->api->url( $this->base . '/multipart/complete' ),
			array(
				'method'  => 'POST',
				'timeout' => 120,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode( array( 'object' => $this->object ) ),
			),
			'Complete ' . $this->object
		);

		return $this->total;
	}

	/**
	 * @return int Total bytes accepted so far.
	 */
	public function total_bytes() {
		return $this->total;
	}

	/**
	 * Create this object's multipart upload server-side (idempotent) and learn the part size.
	 * Called lazily so every object DB, each files chunk, the manifest is initialized before
	 * its first part is presigned (otherwise the server has no uploadId and rejects with 409).
	 *
	 * @throws \RuntimeException If object storage is unavailable.
	 */
	private function ensure_initialized() {
		if ( $this->initialized ) {
			return;
		}
		$init = Api_Client::json(
			$this->api->request(
				$this->api->url( $this->base . '/multipart/init' ),
				array(
					'method'  => 'POST',
					'timeout' => 60,
					'headers' => array( 'Content-Type' => 'application/json' ),
					'body'    => wp_json_encode( array( 'object' => $this->object ) ),
				),
				'Init ' . $this->object
			)
		);
		$mode = is_array( $init ) && isset( $init['mode'] ) ? $init['mode'] : '';
		if ( 's3' !== $mode ) {
			throw new \RuntimeException(
				sprintf(
					/* translators: %s: object name. */
					esc_html__( 'Object storage is not available to upload %s.', 'sandywp-cloner' ),
					esc_html( $this->object )
				)
			);
		}
		// Cap the connector's part size so CONCURRENCY parts in flight stay near one default part
		// of memory, and use finer parts for better parallelism. Still >= the S3 minimum.
		$server          = isset( $init['partSizeBytes'] ) ? (int) $init['partSizeBytes'] : self::DEFAULT_PART_BYTES;
		$this->part_size = max( self::MIN_PART_BYTES, min( $server, self::PARALLEL_PART_BYTES ) );
		$this->initialized = true;
	}

	/**
	 * Queue a full part; once CONCURRENCY parts are queued, flush them in parallel.
	 *
	 * @param string $body Part bytes.
	 * @throws Cancelled On cancellation.
	 * @throws \RuntimeException On failure.
	 */
	private function queue_part( $body ) {
		++$this->part_number;
		$this->pending[] = array(
			'number' => $this->part_number,
			'body'   => $body,
		);
		if ( count( $this->pending ) >= self::CONCURRENCY ) {
			$this->flush_pending();
		}
	}

	/**
	 * Presign each queued part (sequential, small, retried) then PUT them all to object storage
	 * in parallel. Part numbers are independent, so concurrent PUTs to distinct numbers are safe.
	 *
	 * @throws Cancelled On cancellation.
	 * @throws \RuntimeException On failure.
	 */
	private function flush_pending() {
		if ( empty( $this->pending ) ) {
			return;
		}
		if ( $this->should_cancel && call_user_func( $this->should_cancel ) ) {
			throw new Cancelled( 'canceled' );
		}
		$puts = array();
		foreach ( $this->pending as $part ) {
			$puts[] = array(
				'url'  => $this->presign_part( $part['number'] ),
				'body' => $part['body'],
			);
		}
		$this->api->put_presigned_parallel( $puts, 'Upload parts of ' . $this->object );
		$this->pending = array();
	}

	/**
	 * Get a presigned PUT URL for one part number.
	 *
	 * @param int $number Part number.
	 * @return string Presigned URL.
	 * @throws \RuntimeException On failure.
	 */
	private function presign_part( $number ) {
		$presign = Api_Client::json(
			$this->api->request(
				$this->api->url( $this->base . '/multipart/part' ),
				array(
					'method'  => 'POST',
					'timeout' => 60,
					'headers' => array( 'Content-Type' => 'application/json' ),
					'body'    => wp_json_encode(
						array(
							'partNumber' => $number,
							'object'     => $this->object,
						)
					),
				),
				'Presign part ' . $number . ' of ' . $this->object
			)
		);
		$url = is_array( $presign ) && isset( $presign['url'] ) ? $presign['url'] : '';
		if ( '' === $url ) {
			throw new \RuntimeException( esc_html__( 'SandyWP did not return a presigned upload URL.', 'sandywp-cloner' ) );
		}
		return $url;
	}
}
