<?php
/**
 * Builds the SandyWP `.sandywp` archive: a gzip tarball of database.sql + files.zip +
 * manifest.json. SandyWP lays down clean WordPress core and a fresh wp-config on its side,
 * so only wp-content and the database travel.
 *
 * Packaging is the slow part of a clone, so the builder:
 *   - stores already-compressed media instead of re-DEFLATing it (CPU win), and
 *   - always drops junk that never belongs in a sandbox (caches, backup-plugin folders,
 *     VCS dirs, dependency folders, logs, DB transients), and
 *   - honours opt-in excludes from the user (media, revisions, spam, inactive themes/plugins).
 *
 * @package SandyWP\Cloner
 */

namespace SandyWP\Cloner;

defined( 'ABSPATH' ) || exit;

class Archive_Builder {

	/**
	 * Paths (relative to wp-content) never shipped: cache drop-ins that point at the source
	 * host's backend, and SandyWP's own infrastructure (which the sandbox provides itself).
	 */
	const EXCLUDE = array(
		'object-cache.php',
		'advanced-cache.php',
		'plugins/sandywp-cloner',
		'plugins/sandywp-helper.php',
		'mu-plugins/sandywp-helper.php',
		// WP Engine's nightly database snapshot. The clone dumps the database itself, and the
		// host makes this file unreadable to PHP anyway.
		'mysql.sql',
	);

	/**
	 * Path segments dropped wherever they appear (version control + dependency folders).
	 */
	const SKIP_SEGMENTS = array( '.git', '.svn', '.hg', 'node_modules' );

	/**
	 * Root-of-wp-content directories that hold backup-plugin output (often many GB).
	 */
	const BACKUP_ROOTS = array( 'backups-dup-lite', 'backups-dup-pro', 'wp-snapshots', 'ai1wm-backups' );

	/**
	 * Extensions stored (not compressed) in the zip already-compressed payloads where
	 * DEFLATE only burns CPU for ~0% gain.
	 */
	const STORE_EXTENSIONS = array(
		'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'ico', 'heic',
		'mp4', 'm4v', 'mov', 'avi', 'mkv', 'webm', 'flv', 'wmv',
		'mp3', 'm4a', 'aac', 'ogg', 'oga', 'wav', 'flac',
		'pdf',
		'zip', 'gz', 'tgz', 'bz2', 'xz', 'rar', '7z',
		'woff', 'woff2',
	);

	/**
	 * Tables whose ROW CONTENTS are dropped from the clone (schema is kept) high-volume
	 * audit / activity / analytics / security logs a sandbox never needs. Matched on the table
	 * name with the site prefix removed, case-insensitive. Same rationale as dropping transients:
	 * these are regenerated history, not site content, and are often the bulk of a large DB.
	 */
	const SKIP_TABLE_DATA = array(
		'wsal_metadata',          // WP Activity Log / WP Security Audit Log (Melapress).
		'wsal_occurrences',
		'actionscheduler_logs',   // Action Scheduler logs (the actions table is kept).
		'redirection_logs',       // Redirection plugin.
		'redirection_404',
		'statistics_visitor',     // WP Statistics analytics history.
		'statistics_visit',
		'statistics_useronline',
		'statistics_pages',
		'statistics_historical',
		'statistics_search',
		'statistics_exclusions',
		'wfhits',                 // Wordfence traffic / event logs (config is kept).
		'wflivetraffichuman',
		'wfsecurityevents',
		'wfblockediplog',
		'wfnotifications',
		'wftrafficrates',
		'wfknownfilelist',
		'aiowps_audit_log',       // All In One WP Security logs.
		'aiowps_events',
		'aiowps_failed_logins',
		'aiowps_login_activity',
		'aiowps_login_lockdown',
		'aiowps_permanent_block',
		'simple_history',         // Simple History.
		'simple_history_contexts',
		'popularpostssummary',    // WordPress Popular Posts.
		'popularpostsdata',
		'wffilemods',             // Wordfence file-change scan results (config kept).
		'wfstatus',               // Wordfence scan status / event log.
		'uap_api_log',            // Ultimate Affiliate Pro API call log.
		'uap_action_log_meta',    // Ultimate Affiliate Pro action-log meta.
		'uap_trigger_log_meta',   // Ultimate Affiliate Pro trigger-log meta.
		'mo_campaign_log',        // MiniOrange campaign log.
		'fastpasswp_auto_login_events', // FastPass auto-login event log.
	);

	/**
	 * Build the archive.
	 *
	 * @param array         $options       Optional exclusions: exclude_media, exclude_revisions,
	 *                                     exclude_spam_comments, exclude_inactive_themes,
	 *                                     exclude_inactive_plugins (booleans, default off = full clone).
	 * @param callable|null $should_cancel Probe returning true when the user has cancelled;
	 *                                     checked at intervals so a clone can be aborted mid-build.
	 * @return string Absolute path to the .tar.gz archive.
	 * @throws \RuntimeException On failure.
	 * @throws Cancelled On cancellation.
	 */
	public function build( array $options = array(), $should_cancel = null ) {
		// Subdirectory multisite clones fine (one shared host; the dump's `<prefix>%` LIKE already
		// captures the network + per-blog tables). Subdomain networks are refused they need
		// wildcard DNS + per-subsite TLS the sandbox host cannot offer.
		if ( is_multisite() && is_subdomain_install() ) {
			throw new \RuntimeException( esc_html__( 'Subdomain multisite is not supported; only subdirectory networks can be cloned.', 'sandywp-cloner' ) );
		}

		$work = trailingslashit( get_temp_dir() ) . 'sandywp-cloner-' . wp_generate_password( 8, false );
		if ( ! wp_mkdir_p( $work ) ) {
			throw new \RuntimeException( esc_html__( 'Could not create a working directory.', 'sandywp-cloner' ) );
		}

		try {
			$sql_path = $work . '/database.sql';
			$this->dump_database( $sql_path, $options, $should_cancel );

			$files_zip = $work . '/files.zip';
			$this->zip_directory( WP_CONTENT_DIR, $files_zip, 'wp-content', $this->file_excludes( $options ), $should_cancel );

			$manifest_path = $work . '/manifest.json';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- small local control file, not a managed upload.
			file_put_contents( $manifest_path, wp_json_encode( $this->manifest() ) );

			$tar_path = $work . '/archive.tar';
			$archive  = new \PharData( $tar_path );
			$archive->addFile( $sql_path, 'database.sql' );
			$archive->addFile( $files_zip, 'files.zip' );
			$archive->addFile( $manifest_path, 'manifest.json' );
			$archive->compress( \Phar::GZ );
			unset( $archive );

			$gz_path = $work . '/archive.tar.gz';
			if ( ! file_exists( $gz_path ) ) {
				throw new \RuntimeException( esc_html__( 'Failed to compress the archive.', 'sandywp-cloner' ) );
			}

			foreach ( array( $sql_path, $files_zip, $manifest_path, $tar_path ) as $intermediate ) {
				wp_delete_file( $intermediate );
			}

			return $gz_path;
		} catch ( \Throwable $error ) {
			// On cancellation or failure, don't leave half-built archives behind.
			$this->cleanup_work( $work );
			throw $error;
		}
	}

	/**
	 * Throw Cancelled if the probe reports the user has cancelled.
	 *
	 * @param callable|null $should_cancel Cancellation probe.
	 * @throws Cancelled On cancellation.
	 */
	private function maybe_cancel( $should_cancel ) {
		if ( $should_cancel && call_user_func( $should_cancel ) ) {
			throw new Cancelled( 'canceled' );
		}
	}

	/**
	 * Delete a working directory and its (flat) contents.
	 *
	 * @param string $work Working directory path.
	 */
	private function cleanup_work( $work ) {
		if ( ! is_dir( $work ) ) {
			return;
		}
		foreach ( (array) glob( $work . '/*' ) as $file ) {
			if ( is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged -- removing our own temp dir.
		@rmdir( $work );
	}

	/**
	 * @return array The .sandywp manifest.
	 */
	private function manifest() {
		global $wpdb;
		return array(
			'formatVersion' => 1,
			// For multisite, capture the NETWORK home + base prefix, not the current blog's the
			// cloner may run from any subsite, and the restore rewrites every subsite off this one
			// shared host. On single-site network_home_url() === home_url() and base_prefix === prefix.
			'sourceUrl'     => is_multisite() ? network_home_url() : home_url(),
			'tablePrefix'   => $wpdb->base_prefix,
			'wpVersion'     => get_bloginfo( 'version' ),
			'phpVersion'    => PHP_VERSION,
			'generator'     => 'sandywp-cloner/' . SANDYWP_CLONER_VERSION,
			'createdAt'     => gmdate( 'c' ),
			'multisite'     => is_multisite(),
			// Lets the restore distinguish subdirectory (supported) from subdomain networks.
			'subdomainInstall' => is_multisite() ? is_subdomain_install() : false,
		);
	}

	/**
	 * Portable SQL dump (no shell / mysqldump dependency) of every table carrying this
	 * site's prefix. Direct queries are required to read raw schema and rows for export.
	 *
	 * @param string        $path          Output file path.
	 * @param array         $options       Row-level exclusions (see build()).
	 * @param callable|null $should_cancel Cancellation probe.
	 * @throws \RuntimeException On failure.
	 * @throws Cancelled On cancellation.
	 */
	private function dump_database( $path, array $options, $should_cancel = null ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming a potentially large dump to disk.
		$handle = fopen( $path, 'w' );
		if ( ! $handle ) {
			throw new \RuntimeException( esc_html__( 'Could not open the database dump for writing.', 'sandywp-cloner' ) );
		}
		try {
			$this->dump_database_to(
				function ( $sql ) use ( $handle ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- writing to our own export stream.
					fwrite( $handle, $sql );
				},
				$options,
				$should_cancel
			);
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closing our own export stream.
			fclose( $handle );
		}
	}

	/**
	 * Produce the same portable SQL dump as dump_database() but emit it to a callback instead of
	 * a file, so the Phase 2/3 streamed import can pipe it through gzip into the database.sql.gz
	 * object without ever staging the whole dump. Identical bytes either way.
	 *
	 * @param callable      $emit          function( string $sql ): void
	 * @param array         $options       Row-level exclusions (see build()).
	 * @param callable|null $should_cancel Cancellation probe.
	 * @throws \RuntimeException When rows read back do not match the table being dumped.
	 * @throws Cancelled On cancellation.
	 */
	public function dump_database_to( callable $emit, array $options, $should_cancel = null ) {
		$db = Raw_Db::open();
		try {
			$this->dump_with( $db, $emit, $options, $should_cancel );
		} finally {
			$db->close();
		}
	}

	/**
	 * Body of dump_database_to(). Every read goes through $db, never $wpdb, so a `query` filter or
	 * db.php drop-in that rewrites queries cannot make the schema and the rows disagree.
	 *
	 * @param Raw_Db        $db            Raw reader.
	 * @param callable      $emit          function( string $sql ): void
	 * @param array         $options       Row-level exclusions (see build()).
	 * @param callable|null $should_cancel Cancellation probe.
	 * @throws \RuntimeException When rows read back do not match the table being dumped.
	 * @throws Cancelled On cancellation.
	 */
	private function dump_with( Raw_Db $db, callable $emit, array $options, $should_cancel ) {
		global $wpdb;

		// Pin a permissive sql_mode for the import session, exactly as mysqldump does. The worker's
		// MariaDB runs the strict default (STRICT_TRANS_TABLES,…); without this it rejects values a
		// laxer source had stored empty strings in numeric columns, out-of-range integers, zero or
		// invalid dates and aborts the whole streamed import on the first offending row, because a
		// single failed statement breaks the `mariadb` stdin pipe. NO_AUTO_VALUE_ON_ZERO also keeps an
		// explicit 0 in an AUTO_INCREMENT primary key from being renumbered. Restored at the tail.
		//
		// TIME_ZONE matches the reader's UTC session (Raw_Db::open), so TIMESTAMP values round-trip.
		//
		// autocommit=0 + per-batch COMMIT (below) so the worker's MariaDB fsyncs once per batch,
		// not once per row a row-by-row autocommit import of large tables is disk-bound.
		$emit(
			"SET NAMES utf8mb4;\n"
			. "SET TIME_ZONE='+00:00';\n"
			. "SET @OLD_SQL_MODE=@@SQL_MODE;\n"
			. "SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n"
			. "SET FOREIGN_KEY_CHECKS=0;\nSET UNIQUE_CHECKS=0;\nSET autocommit=0;\n"
		);

		// base_prefix (not prefix) so a multisite dump captures the network + ALL per-blog tables
		// (wp_blogs, wp_site, wp_sitemeta, wp_2_*, …) no matter which blog the cloner runs from. On
		// single-site base_prefix === prefix, so this is a no-op there.
		$like = $db->escape( $wpdb->esc_like( $wpdb->base_prefix ) . '%' );
		// SHOW FULL TABLES (not SHOW TABLES) so VIEWs can be told apart from base tables by
		// Table_type. A view must be created AFTER every table it selects from, or the import dies
		// with "Table … doesn't exist" the moment the alphabetical order puts the view first
		// (mysqldump solves this with placeholder tables; we simply emit views last).
		$tables = array();
		$views  = array();
		foreach ( $db->query_rows( "SHOW FULL TABLES LIKE '{$like}'" ) as $row ) {
			if ( ! isset( $row[0] ) ) {
				continue;
			}
			if ( isset( $row[1] ) && 'VIEW' === strtoupper( (string) $row[1] ) ) {
				$views[] = $row[0];
			} else {
				$tables[] = $row[0];
			}
		}

		foreach ( $tables as $table ) {
			$this->maybe_cancel( $should_cancel );
			// $table comes straight from SHOW TABLES a real DB identifier, never user input.
			// Guard anyway: a backtick is the only character that could break out of the
			// `…`-quoted interpolation below, and no real table name contains one.
			if ( ! is_string( $table ) || '' === $table || false !== strpos( $table, '`' ) ) {
				continue;
			}
			$create = $db->query_row( "SHOW CREATE TABLE `{$table}`" );
			if ( ! $create || ! isset( $create[1] ) ) {
				continue;
			}
			$emit( "\nDROP TABLE IF EXISTS `{$table}`;\n" . $create[1] . ";\n" );

			// Drop the row contents of high-volume log/audit/analytics tables (schema kept) a
			// sandbox never needs that history, same rationale as transients.
			$suffix = strtolower( substr( $table, strlen( $wpdb->base_prefix ) ) );
			if ( in_array( $suffix, self::SKIP_TABLE_DATA, true ) ) {
				continue;
			}

			// The columns SHOW CREATE TABLE just described; every page of rows must match them.
			$columns = array_map(
				static function ( $row ) {
					return (string) $row[0];
				},
				$db->query_rows( "SHOW COLUMNS FROM `{$table}`" )
			);

			// Page through the table emitting multi-row INSERTs, COMMITting once per page so the
			// worker's MariaDB fsyncs once per batch (not per row). Prefer KEYSET (seek) paging
			// over LIMIT/OFFSET: OFFSET makes the DB re-scan and throw away every preceding row on
			// each page O(n²) across a table, which pins the source DB CPU on million-row tables
			// (postmeta/usermeta) and is the dominant cost of a large clone. Seeking on the primary
			// key reads only the next page each time (O(n) total). Tables with a composite primary
			// key (or none) fall back to OFFSET; those are small here, so the quadratic cost is moot.
			$filters = $this->row_filter( $db, $table, $options );
			$key     = $this->keyset_column( $db, $table );
			$limit   = 500;

			if ( null !== $key ) {
				$cursor = null;
				do {
					$this->maybe_cancel( $should_cancel );
					$clauses = $filters;
					if ( null !== $cursor ) {
						$clauses[] = "`{$key}` > '" . $db->escape( $cursor ) . "'";
					}
					$where = $clauses ? ' WHERE ' . implode( ' AND ', $clauses ) : '';
					$page  = $this->read_page( $db, $table, $columns, "SELECT * FROM `{$table}`{$where} ORDER BY `{$key}` ASC LIMIT {$limit}" );
					$count = count( $page['rows'] );
					$this->emit_insert_batches( $db, $emit, $table, $page );
					$emit( "COMMIT;\n" );
					if ( $count > 0 ) {
						// Advance the cursor to the last (highest-key) row of this page.
						$cursor = $page['rows'][ $count - 1 ][ array_search( $key, $columns, true ) ];
					}
				} while ( $count === $limit );
			} else {
				$offset = 0;
				do {
					$this->maybe_cancel( $should_cancel );
					$where = $filters ? ' WHERE ' . implode( ' AND ', $filters ) : '';
					$page  = $this->read_page( $db, $table, $columns, "SELECT * FROM `{$table}`{$where} LIMIT {$limit} OFFSET {$offset}" );
					$count = count( $page['rows'] );
					$this->emit_insert_batches( $db, $emit, $table, $page );
					$emit( "COMMIT;\n" );
					$offset += $limit;
				} while ( $count === $limit );
			}
		}

		// Views last: every base table they read now exists. DEFINER is stripped so the view is
		// owned by whoever runs the import the source's DB user does not exist on the sandbox, and
		// a DEFINER pointing at a missing account makes the CREATE (or later use) fail.
		foreach ( $views as $view ) {
			$this->maybe_cancel( $should_cancel );
			// Same identifier guard as the table loop: a real, backtick-free name from SHOW FULL TABLES.
			if ( ! is_string( $view ) || '' === $view || false !== strpos( $view, '`' ) ) {
				continue;
			}
			$create_view = $db->query_row( "SHOW CREATE VIEW `{$view}`" );
			if ( ! $create_view || ! isset( $create_view[1] ) ) {
				continue;
			}
			// Matches both a backtick-quoted DEFINER (`user`@`host`, which may hold spaces) and the
			// bare form; the quoted alternative allows the doubled-backtick escape.
			$sql = preg_replace(
				'/\sDEFINER\s*=\s*(?:`(?:[^`]|``)*`|[^\s@]+)@(?:`(?:[^`]|``)*`|[^\s]+)\s/i',
				' ',
				(string) $create_view[1],
				1
			);
			// A stale base table of the same name would block CREATE VIEW, and DROP TABLE does not
			// remove a view drop both shapes before recreating.
			$emit( "\nDROP TABLE IF EXISTS `{$view}`;\nDROP VIEW IF EXISTS `{$view}`;\n" . $sql . ";\n" );
		}

		$emit( "\nCOMMIT;\nSET UNIQUE_CHECKS=1;\nSET FOREIGN_KEY_CHECKS=1;\nSET SQL_MODE=@OLD_SQL_MODE;\n" );
	}

	/**
	 * Read one page of a table's rows and refuse it unless it really came from that table with
	 * exactly the columns its CREATE TABLE has. A query rewriter that swaps table or column names
	 * would otherwise produce a dump that fails to import, or silently fills the table with another
	 * table's rows.
	 *
	 * @param Raw_Db   $db      Raw reader.
	 * @param string   $table   Table being dumped.
	 * @param string[] $columns The table's columns, from SHOW COLUMNS.
	 * @param string   $sql     The page's SELECT.
	 * @return array Raw_Db::query() result; no rows if the query failed.
	 * @throws \RuntimeException When the rows do not belong to $table.
	 */
	private function read_page( Raw_Db $db, $table, array $columns, $sql ) {
		$page = $db->query( $sql );
		if ( ! $page ) {
			return array(
				'fields' => array(),
				'rows'   => array(),
			);
		}
		if ( $page['rows'] ) {
			$this->assert_rows_match_table( $table, $columns, $page['fields'] );
		}
		return $page;
	}

	/**
	 * @param string   $table   Table being dumped.
	 * @param string[] $columns The table's columns, from SHOW COLUMNS.
	 * @param array[]  $fields  Result fields (`name`, `orgtable`).
	 * @throws \RuntimeException When the fields are not exactly $table's columns.
	 */
	private function assert_rows_match_table( $table, array $columns, array $fields ) {
		$names       = array_column( $fields, 'name' );
		$from_tables = array_values( array_unique( array_filter( array_column( $fields, 'orgtable' ), 'strlen' ) ) );
		$wrong_table = array_filter(
			$from_tables,
			static function ( $orgtable ) use ( $table ) {
				return 0 !== strcasecmp( $orgtable, $table );
			}
		);
		if ( $names === $columns && ! $wrong_table ) {
			return;
		}
		throw new \RuntimeException(
			sprintf(
				/* translators: 1: table name, 2: table it was read from, 3: columns read, 4: columns the table has. */
				esc_html__( 'Table %1$s: rows were read back from %2$s with columns [%3$s], but the table has columns [%4$s]. A plugin or db.php drop-in is rewriting database queries, so the export was stopped instead of writing a database that would not import. Deactivate the plugin that rewrites queries (for example a compatibility mode) and try again.', 'sandywp-cloner' ),
				esc_html( $table ),
				esc_html( $from_tables ? implode( ', ', $from_tables ) : $table ),
				esc_html( implode( ', ', $names ) ),
				esc_html( implode( ', ', $columns ) )
			)
		);
	}

	/**
	 * Build the WHERE clause for a table's row export. Transients are always dropped;
	 * revisions and spam/trashed comments are dropped when the user opted in.
	 *
	 * @param Raw_Db $db      Raw reader (escapes the LIKE patterns).
	 * @param string $table   Fully-qualified table name.
	 * @param array  $options Row-level exclusions (see build()).
	 * @return string[] Zero or more SQL clause strings (no leading WHERE); combined with AND by
	 *                  the caller, which also appends the keyset cursor predicate.
	 */
	private function row_filter( Raw_Db $db, $table, array $options ) {
		global $wpdb;
		$clauses = array();

		if ( $table === $wpdb->options ) {
			// Transients are regenerated on the sandbox never worth shipping. Not $wpdb->prepare():
			// its "%" placeholder token is only undone by $wpdb's own `query` filter.
			$clauses[] = "option_name NOT LIKE '" . $db->escape( $wpdb->esc_like( '_transient_' ) . '%' ) . "'";
			$clauses[] = "option_name NOT LIKE '" . $db->escape( $wpdb->esc_like( '_site_transient_' ) . '%' ) . "'";
		}
		if ( ! empty( $options['exclude_revisions'] ) && $table === $wpdb->posts ) {
			$clauses[] = "post_type <> 'revision'";
		}
		if ( ! empty( $options['exclude_spam_comments'] ) && $table === $wpdb->comments ) {
			$clauses[] = "comment_approved NOT IN ('spam', 'trash')";
		}

		return $clauses;
	}

	/**
	 * The table's primary-key column iff it is a SINGLE column usable as a keyset (seek)
	 * pagination cursor. Returns null for a composite primary key or none, so the caller falls
	 * back to OFFSET paging. Read from SHOW KEYS, so the value is a real column identifier.
	 *
	 * @param Raw_Db $db    Raw reader.
	 * @param string $table Fully-qualified table name.
	 * @return string|null Primary-key column name, or null.
	 */
	private function keyset_column( Raw_Db $db, $table ) {
		$keys = $db->query_rows( "SHOW KEYS FROM `{$table}` WHERE Key_name = 'PRIMARY'" );
		if ( count( $keys ) !== 1 ) {
			return null;
		}
		// SHOW KEYS columns: Table, Non_unique, Key_name, Seq_in_index, Column_name, ...
		$column = isset( $keys[0][4] ) ? (string) $keys[0][4] : '';
		// Same backtick guard as the table name: the column is interpolated into `…`-quoted SQL by
		// the caller, so reject anything that could break out of the quotes (real column names
		// never contain a backtick).
		if ( '' === $column || false !== strpos( $column, '`' ) ) {
			return null;
		}
		return $column;
	}

	/**
	 * Emit a page of rows as one or more multi-row INSERTs, each kept under ~512 KB so it stays
	 * within max_allowed_packet. The column list comes from the page's own result metadata.
	 *
	 * @param Raw_Db   $db    Raw reader (escapes values).
	 * @param callable $emit  function( string $sql ): void
	 * @param string   $table Table name (identifier).
	 * @param array    $page  Raw_Db::query() result.
	 */
	private function emit_insert_batches( Raw_Db $db, callable $emit, $table, array $page ) {
		if ( ! $page['rows'] ) {
			return;
		}
		$columns_sql = '`' . implode( '`,`', array_column( $page['fields'], 'name' ) ) . '`';
		$batch       = '';
		foreach ( $page['rows'] as $row ) {
			$values = array();
			foreach ( $row as $value ) {
				$values[] = $this->sql_value( $db, $value );
			}
			$tuple = '(' . implode( ',', $values ) . ')';
			if ( '' !== $batch && strlen( $batch ) + strlen( $tuple ) + 1 > 524288 ) {
				$emit( "INSERT INTO `{$table}` ({$columns_sql}) VALUES {$batch};\n" );
				$batch = '';
			}
			$batch .= ( '' === $batch ? '' : ',' ) . $tuple;
		}
		if ( '' !== $batch ) {
			$emit( "INSERT INTO `{$table}` ({$columns_sql}) VALUES {$batch};\n" );
		}
	}

	/**
	 * Render a column value as a SQL literal for the dump. Binary / non-UTF-8 values are
	 * written as hex literals (0x…) the same approach as `mysqldump --hex-blob` because
	 * quoting raw binary as a utf8mb4 string corrupts it and can overflow the column
	 * ("Data too long"). Text and NULL keep their normal forms.
	 *
	 * @param Raw_Db      $db    Raw reader (escapes the value).
	 * @param string|null $value Raw column value.
	 * @return string SQL literal.
	 */
	private function sql_value( Raw_Db $db, $value ) {
		if ( null === $value ) {
			return 'NULL';
		}
		if ( '' !== $value && ! $this->is_utf8( $value ) ) {
			return '0x' . bin2hex( $value );
		}
		return "'" . $db->escape( $value ) . "'";
	}

	/**
	 * @param string $value Raw bytes.
	 * @return bool Whether the value is valid UTF-8 (and therefore safe to quote).
	 */
	private function is_utf8( $value ) {
		if ( function_exists( 'mb_check_encoding' ) ) {
			return mb_check_encoding( $value, 'UTF-8' );
		}
		return (bool) preg_match( '//u', $value );
	}

	/**
	 * Compose the list of paths (relative to wp-content) to skip, from the always-excluded
	 * set plus the user's opt-in file exclusions.
	 *
	 * @param array $options File-level exclusions (see build()).
	 * @return string[] Relative paths (exact files or directories).
	 */
	private function file_excludes( array $options ) {
		$paths = self::EXCLUDE;

		if ( ! empty( $options['exclude_media'] ) ) {
			$uploads = $this->uploads_rel();
			if ( '' !== $uploads ) {
				$paths[] = $uploads;
			}
		}
		if ( ! empty( $options['exclude_inactive_themes'] ) ) {
			$paths = array_merge( $paths, $this->inactive_theme_paths() );
		}
		if ( ! empty( $options['exclude_inactive_plugins'] ) ) {
			$paths = array_merge( $paths, $this->inactive_plugin_paths() );
		}

		return array_values( array_unique( $paths ) );
	}

	/**
	 * The uploads directory relative to wp-content (handles a customised uploads path).
	 *
	 * @return string e.g. "uploads"; '' if uploads lives outside wp-content (not shipped).
	 */
	private function uploads_rel() {
		$upload  = wp_get_upload_dir();
		$basedir = isset( $upload['basedir'] ) ? wp_normalize_path( $upload['basedir'] ) : '';
		$content = wp_normalize_path( rtrim( WP_CONTENT_DIR, '/' ) );

		if ( '' !== $basedir && 0 === strpos( $basedir, $content . '/' ) ) {
			return ltrim( substr( $basedir, strlen( $content ) ), '/' );
		}
		return 'uploads';
	}

	/**
	 * Theme directories to skip every theme except the active one and its parent.
	 *
	 * @return string[] e.g. ["themes/twentytwentyone"].
	 */
	private function inactive_theme_paths() {
		$keep = array_filter( array_unique( array( get_template(), get_stylesheet() ) ) );
		$dir  = wp_normalize_path( rtrim( get_theme_root(), '/' ) );
		return $this->inactive_children( $dir, 'themes', $keep, array() );
	}

	/**
	 * Plugin directories/files to skip everything not in active_plugins (or network-active).
	 * Deactivated plugins aren't loaded, so their files are safe to drop while inactive.
	 *
	 * @return string[] e.g. ["plugins/akismet", "plugins/hello.php"].
	 */
	private function inactive_plugin_paths() {
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}

		$keep_dirs  = array();
		$keep_files = array();
		foreach ( $active as $plugin ) {
			if ( false !== strpos( $plugin, '/' ) ) {
				$parts        = explode( '/', $plugin );
				$keep_dirs[]  = $parts[0];
			} else {
				$keep_files[] = $plugin;
			}
		}

		$dir = defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : ( WP_CONTENT_DIR . '/plugins' );
		$dir = wp_normalize_path( rtrim( $dir, '/' ) );
		return $this->inactive_children( $dir, 'plugins', $keep_dirs, $keep_files );
	}

	/**
	 * List immediate children of $dir to exclude, keeping the named dirs/files.
	 *
	 * @param string   $dir        Absolute directory to scan.
	 * @param string   $prefix     Relative prefix for results (e.g. "plugins").
	 * @param string[] $keep_dirs  Directory names to keep.
	 * @param string[] $keep_files File names to keep (single-file plugins).
	 * @return string[] Relative paths to exclude.
	 */
	private function inactive_children( $dir, $prefix, array $keep_dirs, array $keep_files ) {
		if ( ! is_dir( $dir ) ) {
			return array();
		}

		$paths = array();
		foreach ( (array) scandir( $dir ) as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$full = $dir . '/' . $entry;
			if ( is_dir( $full ) ) {
				if ( ! in_array( $entry, $keep_dirs, true ) ) {
					$paths[] = $prefix . '/' . $entry;
				}
			} elseif ( '.php' === strtolower( substr( $entry, -4 ) ) && ! in_array( $entry, $keep_files, true ) ) {
				$paths[] = $prefix . '/' . $entry;
			}
		}
		return $paths;
	}

	/**
	 * Walk every wp-content file that belongs in the clone the same prune/skip rules as the
	 * v1 zip calling $visit( string $archive_name, string $absolute_path ) for each file.
	 * Directories are not reported (tar recreates parent dirs from the file paths). Used by the
	 * streamed (Phase 2/3) producer to feed files into tar chunks without building a zip.
	 *
	 * @param array         $options       File-level exclusions (see build()).
	 * @param callable      $visit         function( string $archive_name, string $absolute_path ): void
	 * @param callable|null $should_cancel Cancellation probe.
	 * @throws Cancelled On cancellation.
	 */
	public function walk_content_files( array $options, callable $visit, $should_cancel = null ) {
		$skip_paths = $this->file_excludes( $options );
		$source_dir = wp_normalize_path( rtrim( WP_CONTENT_DIR, '/' ) );

		$iterator = $this->content_iterator( $source_dir, $skip_paths );

		$seen = 0;
		foreach ( $iterator as $item ) {
			if ( 0 === ( ++$seen % 300 ) ) {
				$this->maybe_cancel( $should_cancel );
			}
			if ( $item->isDir() ) {
				continue;
			}
			$relative = ltrim( substr( wp_normalize_path( $item->getPathname() ), strlen( $source_dir ) ), '/' );
			if ( '' === $relative ) {
				continue;
			}
			call_user_func( $visit, 'wp-content/' . $relative, $item->getPathname() );
		}
	}

	/**
	 * Sum the bytes of every file that walk_content_files() would ship. A cheap (stat-only,
	 * no content read) pre-pass so the streamed producer can show a real, moving progress bar
	 * (bytes uploaded / total) instead of a single static percentage.
	 *
	 * @param array         $options       File-level exclusions (see build()).
	 * @param callable|null $should_cancel Cancellation probe.
	 * @return int Total bytes.
	 */
	public function total_content_bytes( array $options, $should_cancel = null ) {
		$total = 0;
		$this->walk_content_files(
			$options,
			function ( $name, $abs ) use ( &$total ) {
				$total += (int) filesize( $abs );
			},
			$should_cancel
		);
		return $total;
	}

	/**
	 * Estimate the database payload size from information_schema (data_length of this site's
	 * tables). Approximate the SQL dump differs from on-disk size but good enough to weight
	 * the DB's share of the progress bar.
	 *
	 * @return int Estimated bytes.
	 */
	public function estimate_database_bytes() {
		global $wpdb;
		// base_prefix so the estimate spans the whole network (see dump_database_to).
		$like = $wpdb->esc_like( $wpdb->base_prefix ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- sizing estimate for progress.
		$bytes = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COALESCE(SUM(data_length),0) FROM information_schema.TABLES WHERE table_schema = DATABASE() AND table_name LIKE %s',
				$like
			)
		);
		return (int) $bytes;
	}

	/**
	 * Recursively zip a directory, storing entries under $prefix. Excluded directories are
	 * pruned (never descended into) so skipping a large uploads tree costs nothing; symlinks
	 * are skipped; already-compressed files are stored rather than re-DEFLATed.
	 *
	 * @param string        $source_dir    Absolute directory to zip.
	 * @param string        $zip_path      Output zip path.
	 * @param string        $prefix        Entry prefix (e.g. "wp-content").
	 * @param string[]      $skip_paths    Relative paths (files or directories) to skip.
	 * @param callable|null $should_cancel Cancellation probe.
	 * @throws \RuntimeException On failure.
	 * @throws Cancelled On cancellation.
	 */
	private function zip_directory( $source_dir, $zip_path, $prefix, array $skip_paths, $should_cancel = null ) {
		$zip = new \ZipArchive();
		if ( true !== $zip->open( $zip_path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) ) {
			throw new \RuntimeException( esc_html__( 'Could not create the files archive.', 'sandywp-cloner' ) );
		}

		$source_dir = wp_normalize_path( rtrim( $source_dir, '/' ) );
		$prefix     = '' === $prefix ? '' : trim( $prefix, '/' ) . '/';
		$can_store  = method_exists( $zip, 'setCompressionName' );

		$iterator = $this->content_iterator( $source_dir, $skip_paths );

		$seen = 0;
		foreach ( $iterator as $item ) {
			if ( 0 === ( ++$seen % 300 ) ) {
				$this->maybe_cancel( $should_cancel );
			}
			$relative = ltrim( substr( wp_normalize_path( $item->getPathname() ), strlen( $source_dir ) ), '/' );
			if ( '' === $relative ) {
				continue;
			}
			$entry = $prefix . $relative;
			if ( $item->isDir() ) {
				$zip->addEmptyDir( $entry );
			} else {
				$zip->addFile( $item->getPathname(), $entry );
				if ( $can_store && $this->is_incompressible( $relative ) ) {
					$zip->setCompressionName( $entry, \ZipArchive::CM_STORE );
				}
			}
		}

		if ( ! $zip->close() ) {
			throw new \RuntimeException( esc_html__( 'Could not finalize the files archive.', 'sandywp-cloner' ) );
		}
	}

	/**
	 * Iterate $source_dir depth-first (directories before their children), pruning skipped
	 * paths so an excluded tree is never descended into. Symlinks are dropped, and so is
	 * anything PHP cannot read: managed hosts leave root-owned files in wp-content (WP Engine's
	 * nightly `mysql.sql` snapshot, for one), and one unreadable file must not abort the clone.
	 *
	 * @param string   $source_dir Absolute directory (normalized, no trailing slash).
	 * @param string[] $skip_paths Relative paths (files or directories) to skip.
	 * @return \RecursiveIteratorIterator
	 */
	private function content_iterator( $source_dir, array $skip_paths ) {
		$filter = new \RecursiveCallbackFilterIterator(
			new \RecursiveDirectoryIterator( $source_dir, \FilesystemIterator::SKIP_DOTS ),
			function ( $current ) use ( $source_dir, $skip_paths ) {
				if ( $current->isLink() || ! $current->isReadable() ) {
					return false;
				}
				$relative = ltrim( substr( wp_normalize_path( $current->getPathname() ), strlen( $source_dir ) ), '/' );
				return '' === $relative ? true : ! $this->should_skip( $relative, $skip_paths );
			}
		);
		return new \RecursiveIteratorIterator( $filter, \RecursiveIteratorIterator::SELF_FIRST );
	}

	/**
	 * Whether a wp-content-relative path should be left out of the archive.
	 *
	 * @param string   $relative   Path relative to wp-content (forward slashes).
	 * @param string[] $skip_paths Explicit files/dirs to skip.
	 * @return bool
	 */
	private function should_skip( $relative, array $skip_paths ) {
		foreach ( $skip_paths as $skip ) {
			if ( $relative === $skip || 0 === strpos( $relative, $skip . '/' ) ) {
				return true;
			}
		}

		$segments = explode( '/', $relative );

		foreach ( $segments as $segment ) {
			if ( in_array( $segment, self::SKIP_SEGMENTS, true ) ) {
				return true;
			}
		}

		$basename = $segments[ count( $segments ) - 1 ];
		if ( '.log' === strtolower( substr( $basename, -4 ) ) ) {
			return true;
		}

		if ( in_array( strtolower( $segments[0] ), self::BACKUP_ROOTS, true ) ) {
			return true;
		}

		// Backup-plugin output and regenerable caches directly under wp-content/ (UpdraftPlus's
		// default working dir is wp-content/updraft) and nested under uploads/. The count>=2 guard
		// means we only prune directories, never a stray file at the wp-content root.
		$count = count( $segments );
		if ( $count >= 2 && $this->is_scratch_dir( $segments[0] ) ) {
			return true;
		}
		if ( $count >= 2 && 'uploads' === $segments[0] && $this->is_scratch_dir( $segments[1] ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Whether a wp-content subdirectory name is disposable backup-plugin output or a regenerable
	 * cache (UpdraftPlus, BackWPup, BackupBuddy, WP core upgrades, page/object caches). These are
	 * scratch a sandbox never needs, and their files churn while a backup runs.
	 *
	 * @param string $name Directory name.
	 * @return bool
	 */
	private function is_scratch_dir( $name ) {
		$name = strtolower( $name );
		return 'cache' === $name
			|| 'upgrade' === $name
			|| 0 === strpos( $name, 'updraft' )
			|| 0 === strpos( $name, 'backwpup' )
			|| 0 === strpos( $name, 'backupbuddy' )
			|| false !== strpos( $name, 'backup' );
	}

	/**
	 * Whether a file is already compressed (store it rather than waste CPU re-DEFLATing).
	 *
	 * @param string $relative File path.
	 * @return bool
	 */
	private function is_incompressible( $relative ) {
		$dot = strrpos( $relative, '.' );
		if ( false === $dot ) {
			return false;
		}
		return in_array( strtolower( substr( $relative, $dot + 1 ) ), self::STORE_EXTENSIONS, true );
	}
}
