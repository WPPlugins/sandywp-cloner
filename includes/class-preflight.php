<?php
/**
 * Pre-flight sizing for the clone: database size, files/media size, per-exclusion savings and a
 * rough time estimate. Powers the "Clone this site" manifest and the "Trim the clone" live deltas.
 *
 * Everything here is an ESTIMATE and is labelled with "~" in the UI. Directory scans are bounded by
 * a hard wall-clock budget so a multi-GB uploads library can't time the request out a partial
 * scan just returns a slightly-low number (still useful to size the clone). The whole payload is
 * cached in a transient (default 10 min) so repeat page loads are instant.
 *
 * @package SandyWP\Cloner
 */

namespace SandyWP\Cloner;

defined( 'ABSPATH' ) || exit;

class Preflight {

	const CACHE_KEY = 'sandywp_cloner_preflight';
	const CACHE_TTL = 600; // 10 minutes.

	/**
	 * Wall-clock budget for the whole scan. Directory walks stop early once this is spent and the
	 * partial totals are returned (flagged approximate). Keeps the AJAX request well under PHP's
	 * default max_execution_time even on a huge media library.
	 */
	const TIME_BUDGET_SECONDS = 8.0;

	/**
	 * When the scan runs out of budget mid-directory. Surfaced so the UI can show a "~" and know the
	 * numbers are a floor, not exact.
	 *
	 * @var bool
	 */
	private $truncated = false;

	/**
	 * @var float Monotonic deadline for the scan.
	 */
	private $deadline = 0.0;

	/**
	 * Return the pre-flight payload, from cache when fresh.
	 *
	 * @param bool $force Recompute even if a cached value exists.
	 * @return array{
	 *   dbBytes:int, filesBytes:int, totalBytes:int, estimateSeconds:int, approximate:bool,
	 *   deltas:array<string,int>, generatedAt:int
	 * }
	 */
	public function get( $force = false ) {
		if ( ! $force ) {
			$cached = get_transient( self::CACHE_KEY );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}
		$payload = $this->compute();
		set_transient( self::CACHE_KEY, $payload, self::CACHE_TTL );
		return $payload;
	}

	/**
	 * Drop the cached payload (e.g. after a clone so the next open recomputes).
	 */
	public static function forget() {
		delete_transient( self::CACHE_KEY );
	}

	/**
	 * Compute the payload fresh.
	 *
	 * @return array
	 */
	private function compute() {
		$this->truncated = false;
		$this->deadline  = microtime( true ) + self::TIME_BUDGET_SECONDS;

		$builder = new Archive_Builder();
		$db      = (int) $builder->estimate_database_bytes();

		$uploads_dir  = $this->uploads_basedir();
		$media        = '' !== $uploads_dir ? $this->dir_size( $uploads_dir ) : 0;
		$content_dir  = wp_normalize_path( rtrim( WP_CONTENT_DIR, '/' ) );
		$files        = $this->dir_size( $content_dir );

		$inactive_themes  = $this->inactive_theme_bytes();
		$inactive_plugins = $this->inactive_plugin_bytes();

		// Revisions / spam+trash comments: estimate from row counts × a rough average row size,
		// since a full byte accounting would mean serializing every row. Deliberately coarse.
		$revisions = $this->estimate_rows_bytes( $this->revision_count(), 12 * 1024 );
		$spam      = $this->estimate_rows_bytes( $this->spam_trash_comment_count(), 1024 );

		$total = $db + $files;

		// Deltas keyed to the five Trim checkboxes. Media = uploads size (its own subtree of files).
		$deltas = array(
			'exclude_media'            => $media,
			'exclude_revisions'        => $revisions,
			'exclude_spam_comments'    => $spam,
			'exclude_inactive_themes'  => $inactive_themes,
			'exclude_inactive_plugins' => $inactive_plugins,
		);

		return array(
			'dbBytes'         => $db,
			'filesBytes'      => $files,
			'totalBytes'      => $total,
			'estimateSeconds' => $this->estimate_seconds( $total ),
			'approximate'     => $this->truncated,
			'deltas'          => $deltas,
			'generatedAt'     => time(),
		);
	}

	/**
	 * Uploads base directory (absolute), or '' if it can't be determined.
	 *
	 * @return string
	 */
	private function uploads_basedir() {
		$upload = wp_get_upload_dir();
		return isset( $upload['basedir'] ) ? wp_normalize_path( $upload['basedir'] ) : '';
	}

	/**
	 * Sum the byte size of a directory tree, stat-only (no content read), bounded by the scan
	 * deadline. Symlinks are skipped (mirrors the archive builder). On running out of budget it
	 * stops and marks the result truncated.
	 *
	 * @param string $dir Absolute directory.
	 * @return int Bytes seen before the walk finished or ran out of budget.
	 */
	private function dir_size( $dir ) {
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return 0;
		}
		$total = 0;
		$seen  = 0;
		try {
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
				\RecursiveIteratorIterator::LEAVES_ONLY
			);
			foreach ( $iterator as $item ) {
				// Check the clock every 200 files so a giant tree can bail without stat-ing all of it.
				if ( 0 === ( ++$seen % 200 ) && microtime( true ) > $this->deadline ) {
					$this->truncated = true;
					break;
				}
				if ( $item->isLink() || ! $item->isFile() ) {
					continue;
				}
				$total += (int) $item->getSize();
			}
		} catch ( \Throwable $error ) {
			// Unreadable subtree return what we have rather than failing the whole preflight.
			$this->truncated = true;
		}
		return $total;
	}

	/**
	 * Total bytes of every theme except the active theme and its parent.
	 *
	 * @return int
	 */
	private function inactive_theme_bytes() {
		$keep  = array_filter( array_unique( array( get_template(), get_stylesheet() ) ) );
		$dir   = wp_normalize_path( rtrim( get_theme_root(), '/' ) );
		return $this->sum_inactive_children( $dir, $keep, array() );
	}

	/**
	 * Total bytes of every plugin not currently active (or network-active).
	 *
	 * @return int
	 */
	private function inactive_plugin_bytes() {
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$keep_dirs  = array();
		$keep_files = array();
		foreach ( $active as $plugin ) {
			if ( false !== strpos( $plugin, '/' ) ) {
				$parts       = explode( '/', $plugin );
				$keep_dirs[] = $parts[0];
			} else {
				$keep_files[] = $plugin;
			}
		}
		$dir = defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : ( WP_CONTENT_DIR . '/plugins' );
		$dir = wp_normalize_path( rtrim( $dir, '/' ) );
		return $this->sum_inactive_children( $dir, $keep_dirs, $keep_files );
	}

	/**
	 * Sum sizes of the immediate children of $dir that are NOT kept (mirrors
	 * Archive_Builder::inactive_children but accumulates bytes instead of paths).
	 *
	 * @param string   $dir        Absolute directory.
	 * @param string[] $keep_dirs  Directory names to keep.
	 * @param string[] $keep_files File names to keep (single-file plugins).
	 * @return int
	 */
	private function sum_inactive_children( $dir, array $keep_dirs, array $keep_files ) {
		if ( ! is_dir( $dir ) ) {
			return 0;
		}
		$total = 0;
		foreach ( (array) scandir( $dir ) as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$full = $dir . '/' . $entry;
			if ( is_dir( $full ) ) {
				if ( ! in_array( $entry, $keep_dirs, true ) ) {
					$total += $this->dir_size( $full );
				}
			} elseif ( '.php' === strtolower( substr( $entry, -4 ) ) && ! in_array( $entry, $keep_files, true ) ) {
				$total += (int) filesize( $full );
			}
			if ( microtime( true ) > $this->deadline ) {
				$this->truncated = true;
				break;
			}
		}
		return $total;
	}

	/**
	 * Number of post revisions.
	 *
	 * @return int
	 */
	private function revision_count() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- sizing estimate.
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'revision'" );
	}

	/**
	 * Number of spam or trashed comments.
	 *
	 * @return int
	 */
	private function spam_trash_comment_count() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- sizing estimate.
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_approved IN ('spam','trash')" );
	}

	/**
	 * Rough bytes for N rows at an average row size.
	 *
	 * @param int $rows          Row count.
	 * @param int $avg_row_bytes Assumed average serialized row size.
	 * @return int
	 */
	private function estimate_rows_bytes( $rows, $avg_row_bytes ) {
		return max( 0, (int) $rows ) * (int) $avg_row_bytes;
	}

	/**
	 * Very rough clone-time estimate from the total payload size. Assumes a modest sustained
	 * throughput for package+upload+restore combined; floored at ~1 minute. Labelled "~" in the UI.
	 *
	 * @param int $total_bytes Total payload bytes.
	 * @return int Seconds.
	 */
	private function estimate_seconds( $total_bytes ) {
		$mb            = $total_bytes / ( 1024 * 1024 );
		$seconds_per_mb = 0.55; // package + upload + restore, conservative.
		$base          = 45;    // fixed create/restore overhead.
		return (int) max( 60, round( $base + ( $mb * $seconds_per_mb ) ) );
	}
}
