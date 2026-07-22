<?php
/**
 * Incremental gzip compressor: feed it bytes, it emits gzip-framed output to a sink. Used to
 * compress the SQL dump on the fly into the database.sql.gz import object without ever holding
 * the whole dump (compressed or not) in memory or on disk. SQL compresses ~5–10×, so gzipping
 * the (smaller) database stream is worth the source CPU; the files payload stays uncompressed
 * because media is already compressed.
 *
 * @package SandyWP\Cloner
 */

namespace SandyWP\Cloner;

defined( 'ABSPATH' ) || exit;

class Gzip_Stream {

	/**
	 * @var \DeflateContext|resource
	 */
	private $ctx;

	/**
	 * @var callable Receives gzip-framed byte chunks.
	 */
	private $sink;

	/**
	 * @param callable $sink  function( string $bytes ): void
	 * @param int      $level Compression level 0–9.
	 */
	public function __construct( callable $sink, $level = 6 ) {
		$this->sink = $sink;
		$this->ctx  = deflate_init( ZLIB_ENCODING_GZIP, array( 'level' => $level ) );
	}

	/**
	 * Compress and emit a chunk.
	 *
	 * @param string $data Raw bytes.
	 */
	public function write( $data ) {
		if ( '' === $data ) {
			return;
		}
		$out = deflate_add( $this->ctx, $data, ZLIB_NO_FLUSH );
		if ( '' !== $out ) {
			call_user_func( $this->sink, $out );
		}
	}

	/**
	 * Flush the final gzip frame (trailer). Call exactly once.
	 */
	public function finish() {
		$out = deflate_add( $this->ctx, '', ZLIB_FINISH );
		if ( '' !== $out ) {
			call_user_func( $this->sink, $out );
		}
	}
}
