<?php
/**
 * Raw database reader for the SQL dump. Everything the dump reads (schema and rows) must come
 * from the database itself, never through $wpdb's `query` filter or a db.php drop-in: a plugin
 * that rewrites queries there (PublishPress Cart's Studiocart compatibility mode rewrites
 * `wp_ncs_*` table and column names to `wp_ppcart_*`) makes SHOW CREATE TABLE describe one table
 * while SELECT * returns another table's rows, and the dump then fails to import.
 *
 * Connection order:
 *   1. A dedicated mysqli connection opened from DB_HOST/DB_USER/DB_PASSWORD/DB_NAME the same way
 *      wpdb::db_connect() opens its own.
 *   2. $wpdb's own mysqli handle, queried directly (skips the filter and any drop-in wrapper).
 *   3. $wpdb itself with every `query` filter callback removed until close().
 *
 * @package SandyWP\Cloner
 */

namespace SandyWP\Cloner;

defined( 'ABSPATH' ) || exit;

final class Raw_Db {

	const MODE_DEDICATED       = 'dedicated';
	const MODE_WPDB_HANDLE     = 'wpdb-handle';
	const MODE_WPDB_UNFILTERED = 'wpdb-unfiltered';

	/**
	 * @var \mysqli|null Null in MODE_WPDB_UNFILTERED.
	 */
	private $link;

	/**
	 * @var string One of the MODE_* constants.
	 */
	private $mode;

	/**
	 * @var \WP_Hook|null The `query` hook removed for MODE_WPDB_UNFILTERED, restored by close().
	 */
	private $query_hook;

	/**
	 * @var string|null Session time zone to restore on a connection we share with WordPress.
	 */
	private $saved_time_zone;

	/**
	 * @param \mysqli|null $link Connection, or null to query through an unfiltered $wpdb.
	 * @param string       $mode One of the MODE_* constants.
	 */
	private function __construct( $link, $mode ) {
		$this->link = $link;
		$this->mode = $mode;
	}

	/**
	 * Open the best available raw reader and pin its session to UTC, so TIMESTAMP columns are read
	 * (and, with the dump's `SET TIME_ZONE='+00:00'` header, written back) unchanged.
	 *
	 * @return self
	 */
	public static function open() {
		global $wpdb;
		$link = self::connect();
		if ( $link ) {
			$db = new self( $link, self::MODE_DEDICATED );
		} elseif ( isset( $wpdb->dbh ) && $wpdb->dbh instanceof \mysqli ) {
			$db = new self( $wpdb->dbh, self::MODE_WPDB_HANDLE );
		} else {
			$db = self::unfiltered_wpdb();
		}
		if ( self::MODE_DEDICATED !== $db->mode ) {
			$saved                 = $db->query_row( 'SELECT @@session.time_zone' );
			$db->saved_time_zone = isset( $saved[0] ) ? (string) $saved[0] : null;
		}
		$db->query( "SET time_zone = '+00:00'" );
		return $db;
	}

	/**
	 * @return \mysqli|null A dedicated connection to the WordPress database, or null.
	 */
	private static function connect() {
		global $wpdb;
		if ( ! function_exists( 'mysqli_init' ) || ! defined( 'DB_HOST' ) || ! defined( 'DB_USER' ) || ! defined( 'DB_PASSWORD' ) || ! defined( 'DB_NAME' ) || ! method_exists( $wpdb, 'parse_db_host' ) ) {
			return null;
		}
		$host      = DB_HOST;
		$port      = null;
		$socket    = null;
		$is_ipv6   = false;
		$host_data = $wpdb->parse_db_host( DB_HOST );
		if ( $host_data ) {
			list( $host, $port, $socket, $is_ipv6 ) = $host_data;
		}
		// Same as wpdb::db_connect(): mysqlnd wants an IPv6 address in brackets.
		if ( $is_ipv6 && extension_loaded( 'mysqlnd' ) ) {
			$host = "[$host]";
		}
		$flags = defined( 'MYSQL_CLIENT_FLAGS' ) ? MYSQL_CLIENT_FLAGS : 0;
		try {
			// Bypassing $wpdb is the point of this class. WordPress turns mysqli exceptions off too;
			// errors are checked by return value below.
			mysqli_report( MYSQLI_REPORT_OFF ); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_report -- see above.
			$link = mysqli_init(); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_init -- see above.
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a failed connect falls back to $wpdb's handle; the warning is noise.
			if ( ! $link || ! @$link->real_connect( $host, DB_USER, DB_PASSWORD, DB_NAME, $port, $socket, $flags ) ) {
				return null;
			}
		} catch ( \Throwable $e ) {
			return null;
		}
		// Read with the charset WordPress's own connection uses, so the bytes match what the site sees.
		$charset = ! empty( $wpdb->charset ) ? (string) $wpdb->charset : 'utf8mb4';
		if ( ! $link->set_charset( $charset ) && ! $link->set_charset( 'utf8' ) ) {
			$link->close();
			return null;
		}
		return $link;
	}

	/**
	 * Last resort: $wpdb with every `query` filter callback removed until close(). That also removes
	 * wpdb's own placeholder-escape filter, so callers must never pass $wpdb->prepare() output here.
	 *
	 * @return self
	 */
	private static function unfiltered_wpdb() {
		global $wp_filter;
		$db = new self( null, self::MODE_WPDB_UNFILTERED );
		if ( isset( $wp_filter['query'] ) ) {
			$db->query_hook = $wp_filter['query'];
			unset( $wp_filter['query'] );
		}
		return $db;
	}

	/**
	 * @return string One of the MODE_* constants.
	 */
	public function mode() {
		return $this->mode;
	}

	/**
	 * Run a query.
	 *
	 * @param string $sql SQL whose values were escaped with escape().
	 * @return array|null Null on error, else `fields` (each with `name` and `orgtable`) and `rows`
	 *                    (positional arrays aligned with `fields`; NULL columns are null).
	 */
	public function query( $sql ) {
		if ( null === $this->link ) {
			return $this->query_wpdb( $sql );
		}
		$result = $this->link->query( $sql );
		if ( ! $result instanceof \mysqli_result ) {
			return $result ? array( 'fields' => array(), 'rows' => array() ) : null;
		}
		$fields = array();
		foreach ( $result->fetch_fields() as $field ) {
			$fields[] = array(
				'name'     => (string) $field->name,
				'orgtable' => (string) $field->orgtable,
			);
		}
		$rows = array();
		for ( $row = $result->fetch_row(); $row; $row = $result->fetch_row() ) {
			$rows[] = $row;
		}
		$result->free();
		return array(
			'fields' => $fields,
			'rows'   => $rows,
		);
	}

	/**
	 * @param string $sql SQL whose values were escaped with escape().
	 * @return array|null The same shape as query().
	 */
	private function query_wpdb( $sql ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- export read; values escaped by escape().
		$rows = $wpdb->get_results( $sql, ARRAY_N );
		if ( '' !== (string) $wpdb->last_error ) {
			return null;
		}
		$names  = (array) $wpdb->get_col_info( 'name' );
		$tables = (array) $wpdb->get_col_info( 'orgtable' );
		$fields = array();
		foreach ( $names as $i => $name ) {
			$fields[] = array(
				'name'     => (string) $name,
				'orgtable' => isset( $tables[ $i ] ) ? (string) $tables[ $i ] : '',
			);
		}
		return array(
			'fields' => $fields,
			'rows'   => is_array( $rows ) ? $rows : array(),
		);
	}

	/**
	 * @param string $sql SQL whose values were escaped with escape().
	 * @return array[] Positional rows; empty on error.
	 */
	public function query_rows( $sql ) {
		$result = $this->query( $sql );
		return $result ? $result['rows'] : array();
	}

	/**
	 * @param string $sql SQL whose values were escaped with escape().
	 * @return array|null First positional row, or null.
	 */
	public function query_row( $sql ) {
		$rows = $this->query_rows( $sql );
		return $rows ? $rows[0] : null;
	}

	/**
	 * Escape a value for use inside a single-quoted SQL string literal.
	 *
	 * @param string $value Raw value.
	 * @return string Escaped value (without quotes).
	 */
	public function escape( $value ) {
		global $wpdb;
		if ( null !== $this->link ) {
			return $this->link->real_escape_string( (string) $value );
		}
		// esc_sql() swaps "%" for wpdb's placeholder token, which only the (now removed) `query`
		// filter would turn back into "%".
		return $wpdb->remove_placeholder_escape( esc_sql( (string) $value ) );
	}

	/**
	 * Release the reader: close our own connection, or restore what we changed on WordPress's.
	 */
	public function close() {
		global $wp_filter;
		if ( null !== $this->saved_time_zone ) {
			$this->query( "SET time_zone = '" . $this->escape( $this->saved_time_zone ) . "'" );
			$this->saved_time_zone = null;
		}
		if ( self::MODE_DEDICATED === $this->mode && null !== $this->link ) {
			$this->link->close();
			$this->link = null;
		}
		if ( null !== $this->query_hook ) {
			$wp_filter['query'] = $this->query_hook; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restoring the hook removed in unfiltered_wpdb().
			$this->query_hook   = null;
		}
	}
}
