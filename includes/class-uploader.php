<?php
/**
 * Uploads the archive to SandyWP. Prefers direct-to-object-storage multipart (scales to
 * large sites, never touches the app's disk); falls back to the app chunked path when object
 * storage isn't configured server-side.
 *
 * @package SandyWP\Cloner
 */

namespace SandyWP\Cloner;

defined( 'ABSPATH' ) || exit;

class Uploader {

	const CHUNK_BYTES        = 5242880;  // 5 MiB chunks for the app fallback path.
	const READ_BYTES         = 8388608;  // 8 MiB read buffer when assembling a part.
	const DEFAULT_PART_BYTES = 67108864; // 64 MiB default multipart part size.
	const MIN_PART_BYTES     = 5242880;  // S3 multipart minimum (except the final part).

	/**
	 * @var Api_Client
	 */
	private $api;

	/**
	 * @var Status_Store
	 */
	private $status;

	/**
	 * @var string
	 */
	private $import_id;

	/**
	 * @var callable|null
	 */
	private $should_cancel;

	/**
	 * Monotonic timestamp the upload started, for the transfer-speed estimate.
	 *
	 * @var float
	 */
	private $upload_started_at = 0.0;

	/**
	 * @param Api_Client    $api           API client.
	 * @param Status_Store  $status        Progress store.
	 * @param string        $import_id     Import id.
	 * @param callable|null $should_cancel Cancellation probe.
	 */
	public function __construct( Api_Client $api, Status_Store $status, $import_id, $should_cancel = null ) {
		$this->api           = $api;
		$this->status        = $status;
		$this->import_id     = $import_id;
		$this->should_cancel = $should_cancel;
	}

	/**
	 * Upload the archive and finalize the import.
	 *
	 * @param string $archive_path Path to the .tar.gz.
	 * @param int    $size         Archive size in bytes.
	 * @throws \RuntimeException On failure.
	 */
	public function upload( $archive_path, $size ) {
		$this->upload_started_at = microtime( true );
		$this->status->set_clone_size( $size );
		$base = '/api/app/imports/' . rawurlencode( $this->import_id );

		$init = Api_Client::json(
			$this->api->request(
				$this->api->url( $base . '/multipart/init' ),
				array(
					'method'  => 'POST',
					'timeout' => 60,
					'headers' => array( 'Content-Type' => 'application/json' ),
				),
				'Init upload'
			)
		);
		$mode = is_array( $init ) && isset( $init['mode'] ) ? $init['mode'] : 'local';

		if ( 's3' === $mode ) {
			$part_size = isset( $init['partSizeBytes'] ) ? (int) $init['partSizeBytes'] : self::DEFAULT_PART_BYTES;
			$this->upload_multipart( $archive_path, $size, $part_size );
			$complete = $base . '/multipart/complete';
		} else {
			$this->upload_chunked( $archive_path, $size );
			$complete = $base . '/complete';
		}

		$this->status->progress( 'restoring', 82, __( 'Finalizing upload…', 'sandywp-cloner' ) );
		// Non-form Content-Type so the server's cross-origin (CSRF) form check doesn't reject this.
		$this->api->request(
			$this->api->url( $complete ),
			array(
				'method'  => 'POST',
				'timeout' => 120,
				'headers' => array( 'Content-Type' => 'application/json' ),
			),
			'Finalize import'
		);
	}

	/**
	 * Direct-to-object-storage multipart upload: each part is PUT straight to a presigned URL.
	 *
	 * @param string $archive_path Path to the archive.
	 * @param int    $size         Archive size.
	 * @param int    $part_size    Part size in bytes.
	 * @throws \RuntimeException On failure.
	 */
	private function upload_multipart( $archive_path, $size, $part_size ) {
		$part_size = max( self::MIN_PART_BYTES, $part_size );
		$handle    = $this->open( $archive_path );
		$base      = '/api/app/imports/' . rawurlencode( $this->import_id );

		$part_number = 0;
		$uploaded    = 0;

		while ( ! feof( $handle ) ) {
			if ( $this->canceled() ) {
				$this->close( $handle );
				$this->abort_multipart();
				throw new Cancelled( 'canceled' );
			}
			$part = '';
			while ( strlen( $part ) < $part_size && ! feof( $handle ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- streaming our own archive.
				$buffer = fread( $handle, min( self::READ_BYTES, $part_size - strlen( $part ) ) );
				if ( '' === $buffer || false === $buffer ) {
					break;
				}
				$part .= $buffer;
			}
			if ( '' === $part ) {
				break;
			}
			++$part_number;

			$presign = Api_Client::json(
				$this->api->request(
					$this->api->url( $base . '/multipart/part' ),
					array(
						'method'  => 'POST',
						'timeout' => 60,
						'headers' => array( 'Content-Type' => 'application/json' ),
						'body'    => wp_json_encode( array( 'partNumber' => $part_number ) ),
					),
					'Presign part ' . $part_number
				)
			);
			$part_url = is_array( $presign ) && isset( $presign['url'] ) ? $presign['url'] : '';
			if ( '' === $part_url ) {
				$this->close( $handle );
				throw new \RuntimeException( esc_html__( 'SandyWP did not return a presigned upload URL.', 'sandywp-cloner' ) );
			}

			$this->api->put_presigned( $part_url, $part, 'Upload part ' . $part_number );
			$uploaded += strlen( $part );
			$this->report_progress( $uploaded, $size );
		}

		$this->close( $handle );
	}

	/**
	 * App chunked upload fallback: append contiguous chunks at byte offsets.
	 *
	 * @param string $archive_path Path to the archive.
	 * @param int    $size         Archive size.
	 * @throws \RuntimeException On failure.
	 */
	private function upload_chunked( $archive_path, $size ) {
		$handle = $this->open( $archive_path );
		$url    = $this->api->url( '/api/app/imports/' . rawurlencode( $this->import_id ) . '/upload' );
		$offset = 0;

		while ( ! feof( $handle ) ) {
			if ( $this->canceled() ) {
				$this->close( $handle );
				throw new Cancelled( 'canceled' );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- streaming our own archive.
			$chunk = fread( $handle, self::CHUNK_BYTES );
			if ( '' === $chunk || false === $chunk ) {
				break;
			}
			$this->api->request(
				$url,
				array(
					'method'  => 'PUT',
					'timeout' => 120,
					'headers' => array(
						'x-sandywp-offset' => (string) $offset,
						'Content-Type'     => 'application/octet-stream',
					),
					'body'    => $chunk,
				),
				'Upload chunk'
			);
			$offset += strlen( $chunk );
			$this->report_progress( $offset, $size );
		}

		$this->close( $handle );
	}

	/**
	 * @param int $done  Bytes uploaded.
	 * @param int $total Total bytes.
	 */
	private function report_progress( $done, $total ) {
		$percent = $total > 0 ? 10 + (int) floor( 70 * ( $done / $total ) ) : 10;
		$this->status->progress(
			'uploading',
			min( 80, $percent ),
			sprintf(
				/* translators: 1: uploaded size, 2: total size. */
				__( 'Uploading… %1$s of %2$s', 'sandywp-cloner' ),
				size_format( $done ),
				size_format( $total )
			),
			$this->transfer_stats( $done, $total )
		);
	}

	/**
	 * Byte-level transfer stats for the staged progress UI: bytes sent/total, average speed (B/s)
	 * and an ETA in seconds. Average (not instantaneous) speed keeps the numbers steady enough to
	 * display; the UI formats them.
	 *
	 * @param int $done  Bytes uploaded so far.
	 * @param int $total Total bytes.
	 * @return array{bytesSent:int,bytesTotal:int,speed:int,etaSeconds:int}
	 */
	private function transfer_stats( $done, $total ) {
		$elapsed = max( 0.001, microtime( true ) - $this->upload_started_at );
		$speed   = (int) round( $done / $elapsed );
		$remaining = max( 0, (int) $total - (int) $done );
		$eta     = $speed > 0 ? (int) ceil( $remaining / $speed ) : 0;
		return array(
			'bytesSent'  => (int) $done,
			'bytesTotal' => (int) $total,
			'speed'      => $speed,
			'etaSeconds' => $eta,
		);
	}

	/**
	 * @param string $path File path.
	 * @return resource
	 * @throws \RuntimeException On failure.
	 */
	private function open( $path ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming our own archive.
		$handle = fopen( $path, 'rb' );
		if ( ! $handle ) {
			throw new \RuntimeException( esc_html__( 'Could not read the archive.', 'sandywp-cloner' ) );
		}
		return $handle;
	}

	/**
	 * @param resource $handle Open handle.
	 */
	private function close( $handle ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closing our own stream.
		fclose( $handle );
	}

	/**
	 * @return bool Whether the user has requested cancellation.
	 */
	private function canceled() {
		return $this->should_cancel && call_user_func( $this->should_cancel );
	}

	/**
	 * Best-effort abort of the in-flight multipart upload so object storage isn't left with
	 * orphaned parts. The server also sweeps abandoned uploads, so failures here are ignored.
	 */
	private function abort_multipart() {
		try {
			$this->api->request(
				$this->api->url( '/api/app/imports/' . rawurlencode( $this->import_id ) . '/multipart/abort' ),
				array(
					'method'  => 'POST',
					'timeout' => 30,
					'headers' => array( 'Content-Type' => 'application/json' ),
				),
				'Abort upload'
			);
		} catch ( \Throwable $ignored ) {
			// Intentionally ignored cancellation should not surface upload-abort errors.
		}
	}
}
