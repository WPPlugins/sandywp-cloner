<?php
/**
 * Streaming tar writer (USTAR + PAX extended headers) used by the Phase 2/3 streamed import.
 *
 * The connector cannot use PharData for the files payload: PharData's USTAR tar truncates names
 * at 100 chars (real wp-content trees blow past that), which is exactly why the v1 path zipped
 * instead. But a ZIP cannot be stream-extracted (its index lives at the end), so the streamed
 * worker needs a *tar* it can pipe through `tar -x`. This writer emits tar bytes incrementally
 * into a sink callback never materializing the archive on disk and uses a PAX `path=`
 * extended header for any entry whose name exceeds 100 bytes (or is non-ASCII), which GNU tar
 * on the worker reads natively.
 *
 * Verified against GNU tar round-trip in tests/test-tar-stream-writer.php.
 *
 * @package SandyWP\Cloner
 */

namespace SandyWP\Cloner;

defined( 'ABSPATH' ) || exit;

class Tar_Stream_Writer {

	const BLOCK = 512;

	/**
	 * @var callable Receives binary tar chunks as they are produced.
	 */
	private $sink;

	/**
	 * @var int Total bytes emitted so far (used to size files-NNN.tar chunks).
	 */
	private $bytes = 0;

	/**
	 * @param callable $sink function( string $bytes ): void
	 */
	public function __construct( callable $sink ) {
		$this->sink = $sink;
	}

	/**
	 * @return int Total tar bytes emitted so far.
	 */
	public function bytes_written() {
		return $this->bytes;
	}

	/**
	 * Append a regular file, streaming its contents in blocks (never loaded whole into memory).
	 *
	 * @param string $name    Archive entry name (forward slashes, relative).
	 * @param string $fs_path Absolute filesystem path to read.
	 * @throws \RuntimeException If the file cannot be read.
	 */
	public function add_file( $name, $fs_path ) {
		$size  = (int) filesize( $fs_path );
		$mtime = (int) filemtime( $fs_path );
		// phpcs:ignore Universal.Operators.DisallowShortTernary.Found -- deliberate: fileperms() returns false (or 0 perms) on failure, both of which should fall back to 0644.
		$mode = ( fileperms( $fs_path ) & 0777 ) ?: 0644;

		// Open before writing the header, so a failure never leaves a header without its body.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming our own archive payload.
		$handle = fopen( $fs_path, 'rb' );
		if ( ! $handle ) {
			throw new \RuntimeException( 'Could not read file for tar: ' . esc_html( $fs_path ) );
		}
		try {
			$this->write_header( $name, $size, '0', $mode, $mtime );
			$written = 0;
			while ( ! feof( $handle ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- streaming our own archive payload.
				$chunk = fread( $handle, 1048576 );
				if ( '' === $chunk || false === $chunk ) {
					break;
				}
				$this->emit( $chunk );
				$written += strlen( $chunk );
			}
			// If the file shrank mid-read, pad the body out to the declared size so the entry
			// stays well-formed (the header size is authoritative).
			if ( $written < $size ) {
				$this->emit( str_repeat( "\0", $size - $written ) );
			}
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closing our own stream.
			fclose( $handle );
		}

		$pad = ( self::BLOCK - ( $size % self::BLOCK ) ) % self::BLOCK;
		if ( $pad > 0 ) {
			$this->emit( str_repeat( "\0", $pad ) );
		}
	}

	/**
	 * Write the two zero blocks that mark end-of-archive. Call once per tar object.
	 */
	public function finish() {
		$this->emit( str_repeat( "\0", self::BLOCK * 2 ) );
	}

	/**
	 * Emit an entry header, prefixed with a PAX extended header when the name is too long for
	 * the 100-byte USTAR name field (or carries non-ASCII bytes).
	 *
	 * @param string $name     Entry name.
	 * @param int    $size     File size in bytes.
	 * @param string $typeflag Tar type flag ('0' = regular file).
	 * @param int    $mode     Permission bits.
	 * @param int    $mtime    Modification time.
	 */
	private function write_header( $name, $size, $typeflag, $mode, $mtime ) {
		// Use a PAX header once the name needs the full 100-byte USTAR field or more: a name of
		// exactly 100 bytes cannot be NUL-terminated in the field and would otherwise be
		// truncated to 99, silently dropping its last character (corrupting e.g. *.php names
		// whose full path lands on the 100-byte boundary). Non-ASCII also needs PAX.
		$needs_pax = strlen( $name ) >= 100 || preg_match( '/[^\x20-\x7e]/', $name );
		if ( $needs_pax ) {
			$this->write_pax_path( $name );
		}
		// The USTAR name field is a fallback; the PAX path record (when present) overrides it.
		$this->emit( $this->ustar_header( substr( $name, 0, 100 ), $size, $typeflag, $mode, $mtime ) );
	}

	/**
	 * Emit a PAX extended header carrying the full `path` for the entry that follows.
	 *
	 * @param string $name Full entry name.
	 */
	private function write_pax_path( $name ) {
		$record = $this->pax_record( 'path', $name );
		$size   = strlen( $record );
		$this->emit( $this->ustar_header( 'PaxHeader', $size, 'x', 0644, 0 ) );
		$this->emit( $record );
		$pad = ( self::BLOCK - ( $size % self::BLOCK ) ) % self::BLOCK;
		if ( $pad > 0 ) {
			$this->emit( str_repeat( "\0", $pad ) );
		}
	}

	/**
	 * Build one PAX record "<len> key=value\n", where <len> is the total record length
	 * including its own decimal digits (the classic self-referential length).
	 *
	 * @param string $key   Record key.
	 * @param string $value Record value.
	 * @return string
	 */
	private function pax_record( $key, $value ) {
		$content = ' ' . $key . '=' . $value . "\n";
		$length  = strlen( $content );
		$digits  = 1;
		// Solve length = digits(length) + strlen(content) for the total.
		while ( true ) {
			$total = $length + $digits;
			if ( strlen( (string) $total ) === $digits ) {
				return $total . $content;
			}
			++$digits;
		}
	}

	/**
	 * Build a 512-byte USTAR header block with a valid checksum.
	 *
	 * @param string $name     Entry name (≤100 bytes).
	 * @param int    $size     Body size.
	 * @param string $typeflag Type flag.
	 * @param int    $mode     Permission bits.
	 * @param int    $mtime    Modification time.
	 * @return string 512-byte header.
	 */
	private function ustar_header( $name, $size, $typeflag, $mode, $mtime ) {
		$header  = $this->str_field( $name, 100 );
		$header .= $this->octal_field( $mode & 0777, 8 );
		$header .= $this->octal_field( 0, 8 );   // uid
		$header .= $this->octal_field( 0, 8 );   // gid
		$header .= $this->numeric_field( $size, 12 );
		$header .= $this->octal_field( $mtime, 12 );
		$header .= '        ';                    // checksum placeholder: 8 spaces
		$header .= $typeflag;
		$header .= $this->str_field( '', 100 );  // linkname
		$header .= "ustar\0";                     // magic
		$header .= '00';                          // version
		$header .= $this->str_field( '', 32 );   // uname
		$header .= $this->str_field( '', 32 );   // gname
		$header .= $this->octal_field( 0, 8 );   // devmajor
		$header .= $this->octal_field( 0, 8 );   // devminor
		$header .= $this->str_field( '', 155 );  // prefix
		$header .= str_repeat( "\0", 12 );        // pad to 512

		$sum = 0;
		for ( $i = 0; $i < self::BLOCK; $i++ ) {
			$sum += ord( $header[ $i ] );
		}
		// Checksum field (offset 148, 8 bytes): 6 octal digits, NUL, space.
		$checksum = sprintf( "%06o\0 ", $sum );
		return substr( $header, 0, 148 ) . $checksum . substr( $header, 156 );
	}

	/**
	 * NUL-padded fixed-width string field.
	 *
	 * @param string $value Value.
	 * @param int    $len   Field width.
	 * @return string
	 */
	private function str_field( $value, $len ) {
		$value = (string) $value;
		if ( strlen( $value ) >= $len ) {
			$value = substr( $value, 0, $len - 1 );
		}
		return str_pad( $value, $len, "\0" );
	}

	/**
	 * Octal numeric field: (len-1) zero-padded octal digits + NUL.
	 *
	 * @param int $number Value.
	 * @param int $len    Field width.
	 * @return string
	 */
	private function octal_field( $number, $len ) {
		return sprintf( '%0' . ( $len - 1 ) . 'o', $number ) . "\0";
	}

	/**
	 * Numeric field that falls back to GNU base-256 encoding when the value overflows octal
	 * (a single file ≥ 8 GiB overflows the 11-octal-digit size field).
	 *
	 * @param int $number Value.
	 * @param int $len    Field width.
	 * @return string
	 */
	private function numeric_field( $number, $len ) {
		// Largest value representable in (len-1) octal digits.
		$octal_cap = 1 << ( 3 * ( $len - 1 ) );
		if ( $number < $octal_cap ) {
			return $this->octal_field( $number, $len );
		}
		// Base-256: high bit of the first byte set, big-endian magnitude in the rest.
		$bytes = '';
		$value = $number;
		for ( $i = 0; $i < $len - 1; $i++ ) {
			$bytes  = chr( $value & 0xff ) . $bytes;
			$value  = (int) ( $value / 256 );
		}
		return chr( 0x80 ) . $bytes;
	}

	/**
	 * Emit bytes to the sink and track the running total.
	 *
	 * @param string $data Bytes.
	 */
	private function emit( $data ) {
		$this->bytes += strlen( $data );
		call_user_func( $this->sink, $data );
	}
}
