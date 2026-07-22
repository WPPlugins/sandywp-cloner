<?php
/**
 * Phase 2/3 streamed import producer. Instead of building one giant .tar.gz on disk and then
 * uploading it (the v1 path), this interleaves build and upload generating each object's
 * bytes and pushing them straight to object storage in parts so the source host's peak
 * footprint stays at ~one part regardless of site size:
 *
 *   database.sql.gz   per-table SQL dump → gzip on the fly → multipart object
 *   files-NNN.tar     wp-content walked → streaming tar (uncompressed), split into 256 MiB
 *                     chunks → one multipart object per chunk
 *   manifest.json     v2 manifest naming the above, uploaded last
 *
 * Then it calls finalize, which seals the import and starts the restore. Returns false from
 * produce() when object storage isn't configured server-side, so the caller falls back to the
 * v1 build-and-upload path.
 *
 * @package SandyWP\Cloner
 */

namespace SandyWP\Cloner;

defined( 'ABSPATH' ) || exit;

class Stream_Producer {

	/**
	 * Target size for each files-NNN.tar object. Files are packed into the current chunk until
	 * it passes this, then a new chunk starts (a single larger-than-target file gets its own
	 * chunk). Caps the source's transient footprint and gives chunk-granular retries.
	 */
	const FILES_CHUNK_TARGET = 268435456; // 256 MiB.

	const DB_OBJECT       = 'database.sql.gz';
	const MANIFEST_OBJECT = 'manifest.json';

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
	 * @var int Last reported upload percentage (throttles status writes to whole-percent changes).
	 */
	private $last_percent = -1;

	/**
	 * Monotonic timestamp of the first byte-progress report, for the transfer-speed estimate.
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
	 * Stream the whole clone to object storage as separate objects, then finalize.
	 *
	 * @param Archive_Builder $builder Reused for its DB dump + wp-content walk.
	 * @param array           $options Export exclusions (see Archive_Builder::build()).
	 * @return bool True if streamed; false if object storage isn't configured (caller falls back).
	 * @throws \RuntimeException On failure.
	 * @throws Cancelled On cancellation.
	 */
	public function produce( Archive_Builder $builder, array $options ) {
		// Subdirectory networks stream fine; subdomain networks are refused (wildcard DNS + per-
		// subsite TLS the sandbox host cannot offer). Mirrors Archive_Builder::build().
		if ( is_multisite() && is_subdomain_install() ) {
			throw new \RuntimeException( esc_html__( 'Subdomain multisite is not supported; only subdirectory networks can be cloned.', 'sandywp-cloner' ) );
		}

		// Init the database object first this also tells us whether object storage is on.
		$init = Api_Client::json( $this->init_object( self::DB_OBJECT ) );
		$mode = is_array( $init ) && isset( $init['mode'] ) ? $init['mode'] : 'local';
		if ( 's3' !== $mode ) {
			return false; // Object storage not configured; caller uses the v1 path.
		}

		// Size the work up front (cheap, stat-only) so the bar can climb by real bytes-uploaded
		// instead of sitting at one value while a multi-GB upload runs (looks frozen otherwise).
		$this->status->progress( 'uploading', 10, __( 'Preparing your site…', 'sandywp-cloner' ) );
		$files_total = $builder->total_content_bytes( $options, $this->should_cancel );
		$total       = max( 1, $builder->estimate_database_bytes() + $files_total );
		$uploaded    = 0;
		// Remember the total so the success screen + history can show the clone size.
		$this->status->set_clone_size( $total );

		// 1. database.sql.gz per-table dump → gzip → object.
		$db = new Multipart_Object_Upload( $this->api, $this->import_id, self::DB_OBJECT, $this->should_cancel );
		$gz = new Gzip_Stream(
			function ( $bytes ) use ( $db ) {
				$db->write( $bytes );
			}
		);
		$builder->dump_database_to(
			function ( $sql ) use ( $gz, &$uploaded, $total ) {
				$gz->write( $sql );
				$uploaded += strlen( $sql );
				$this->report( $uploaded, $total );
			},
			$options,
			$this->should_cancel
		);
		$gz->finish();
		$db->finish();

		// 2. files-NNN.tar wp-content walked into 256 MiB tar chunks.
		$files_objects = array();
		$file_count    = 0;
		$uncompressed  = 0;
		$chunk         = null; // current Multipart_Object_Upload
		$tar           = null; // current Tar_Stream_Writer

		$open_chunk = function () use ( &$chunk, &$tar, &$files_objects ) {
			$name            = sprintf( 'files-%03d.tar', count( $files_objects ) + 1 );
			$files_objects[] = $name;
			$chunk           = new Multipart_Object_Upload( $this->api, $this->import_id, $name, $this->should_cancel );
			$writer          = new Tar_Stream_Writer(
				function ( $bytes ) use ( $chunk ) {
					$chunk->write( $bytes );
				}
			);
			$tar = $writer;
		};
		$close_chunk = function () use ( &$chunk, &$tar ) {
			if ( null !== $tar ) {
				$tar->finish();
			}
			if ( null !== $chunk ) {
				$chunk->finish();
			}
			$chunk = null;
			$tar   = null;
		};

		$builder->walk_content_files(
			$options,
			function ( $archive_name, $abs_path ) use ( &$chunk, &$tar, &$file_count, &$uncompressed, &$uploaded, $total, $open_chunk, $close_chunk ) {
				if ( null === $chunk ) {
					$open_chunk();
				} elseif ( $tar->bytes_written() >= self::FILES_CHUNK_TARGET ) {
					$close_chunk();
					$open_chunk();
				}
				$tar->add_file( $archive_name, $abs_path );
				$size          = (int) filesize( $abs_path );
				++$file_count;
				$uncompressed += $size;
				$uploaded     += $size;
				$this->report( $uploaded, $total );
			},
			$this->should_cancel
		);
		$close_chunk();

		// A site with zero shippable files still needs a (empty) files object so the manifest's
		// files list is non-empty and the worker has a payload to stream.
		if ( empty( $files_objects ) ) {
			$open_chunk();
			$close_chunk();
		}

		// 3. manifest.json names the objects above; uploaded last so finalize can read it.
		global $wpdb;
		$manifest = array(
			'formatVersion' => 2,
			// Network home + base prefix for multisite (see Archive_Builder::manifest()); identical to
			// home_url()/prefix on single-site.
			'sourceUrl'     => is_multisite() ? network_home_url() : home_url(),
			'tablePrefix'   => $wpdb->base_prefix,
			'wpVersion'     => get_bloginfo( 'version' ),
			'phpVersion'    => PHP_VERSION,
			'generator'     => 'sandywp-cloner/' . SANDYWP_CLONER_VERSION,
			'createdAt'     => gmdate( 'c' ),
			'multisite'     => is_multisite(),
			// Subdirectory (supported) vs subdomain (rejected at finalize) network.
			'subdomainInstall' => is_multisite() ? is_subdomain_install() : false,
			'payload'       => array(
				'database' => array(
					'object'      => self::DB_OBJECT,
					'compression' => 'gzip',
				),
				'files'    => array(
					'objects'           => array_values( $files_objects ),
					'compression'       => 'none',
					'uncompressedBytes' => $uncompressed,
					'fileCount'         => $file_count,
				),
			),
		);
		$this->status->progress( 'uploading', 81, __( 'Writing manifest…', 'sandywp-cloner' ) );
		$manifest_upload = new Multipart_Object_Upload( $this->api, $this->import_id, self::MANIFEST_OBJECT, $this->should_cancel );
		$manifest_upload->write( wp_json_encode( $manifest ) );
		$manifest_upload->finish();

		// 4. Finalize validates the manifest, enforces the size cap, starts the restore.
		$this->status->progress( 'restoring', 82, __( 'Finalizing upload…', 'sandywp-cloner' ) );
		$this->api->request(
			$this->url( '/multipart/finalize' ),
			array(
				'method'  => 'POST',
				'timeout' => 120,
				'headers' => array( 'Content-Type' => 'application/json' ),
			),
			'Finalize import'
		);

		return true;
	}

	/**
	 * Best-effort abort of any in-flight streamed objects (so object storage isn't left with
	 * orphaned multipart uploads). The server also sweeps abandoned uploads, so failures here
	 * are ignored.
	 */
	public function abort() {
		try {
			$this->api->request(
				$this->url( '/multipart/abort' ),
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

	/**
	 * Update the progress bar from real bytes uploaded vs the total to upload. Throttled to
	 * whole-percent changes so it writes at most ~70 times across the whole upload. The bar runs
	 * 10–80% during upload; finalize + the restore poll carry it to 100%.
	 *
	 * @param int $uploaded Bytes uploaded so far (database SQL + files).
	 * @param int $total    Estimated total bytes to upload.
	 */
	private function report( $uploaded, $total ) {
		if ( 0.0 === $this->upload_started_at ) {
			$this->upload_started_at = microtime( true );
		}
		$percent = 10 + (int) floor( 70 * min( 1, $total > 0 ? $uploaded / $total : 0 ) );
		$percent = max( 10, min( 80, $percent ) );
		if ( $percent === $this->last_percent ) {
			return;
		}
		$this->last_percent = $percent;

		$elapsed   = max( 0.001, microtime( true ) - $this->upload_started_at );
		$speed     = (int) round( $uploaded / $elapsed );
		$remaining = max( 0, (int) $total - (int) $uploaded );
		$eta       = $speed > 0 ? (int) ceil( $remaining / $speed ) : 0;

		$this->status->progress(
			'uploading',
			$percent,
			sprintf(
				/* translators: 1: uploaded size, 2: total size. */
				__( 'Uploading… %1$s of %2$s', 'sandywp-cloner' ),
				size_format( $uploaded ),
				size_format( $total )
			),
			array(
				'bytesSent'  => (int) $uploaded,
				'bytesTotal' => (int) $total,
				'speed'      => $speed,
				'etaSeconds' => $eta,
			)
		);
	}

	/**
	 * POST multipart/init for one object.
	 *
	 * @param string $object Object name.
	 * @return array WP HTTP response.
	 */
	private function init_object( $object ) {
		return $this->api->request(
			$this->url( '/multipart/init' ),
			array(
				'method'  => 'POST',
				'timeout' => 60,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode( array( 'object' => $object ) ),
			),
			'Init ' . $object
		);
	}

	/**
	 * @param string $suffix Path suffix after the import base.
	 * @return string Full API URL.
	 */
	private function url( $suffix ) {
		return $this->api->url( '/api/app/imports/' . rawurlencode( $this->import_id ) . $suffix );
	}
}
