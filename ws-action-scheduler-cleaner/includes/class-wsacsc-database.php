<?php
/**
 * Database utilities for WS Action Scheduler Cleaner
 *
 * @package WS_Action_Scheduler_Cleaner
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class WSACSC_Database
 */
class WSACSC_Database {

	/**
	 * Cache group for plugin cache operations.
	 */
	const CACHE_GROUP = 'wsacsc';

	/**
	 * WP-Cron hook that runs the index maintenance.
	 */
	const INDEX_HOOK = 'wsacsc_maintain_indexes';

	/**
	 * Job lock ID of the index maintenance.
	 */
	const INDEX_JOB_ID = 'index_maintenance';

	/**
	 * Seconds before a new attempt when the index maintenance cannot run.
	 */
	const INDEX_RETRY_DELAY = 300;

	/**
	 * Check whether the Action Scheduler tables actually exist.
	 *
	 * @return bool
	 */
	public static function check_tables_exist(): bool {
		global $wpdb;
		$cache_key     = 'wsacsc_tables_exist';
		$cached_result = wp_cache_get( $cache_key, self::CACHE_GROUP );

		if ( false !== $cached_result ) {
			return (bool) $cached_result;
		}

		$actions_table = $wpdb->prefix . 'actionscheduler_actions';
		$logs_table    = $wpdb->prefix . 'actionscheduler_logs';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The result is cached below.
		$actions_exist = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $actions_table ) ) ) === $actions_table;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The result is cached below.
		$logs_exist = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $logs_table ) ) ) === $logs_table;

		$result = $actions_exist && $logs_exist;
		wp_cache_set( $cache_key, (int) $result, self::CACHE_GROUP, 3600 );

		return $result;
	}

	/**
	 * Check whether an index exists on a table.
	 *
	 * Uses SHOW INDEX because MySQL does not support IF [NOT] EXISTS on CREATE INDEX or DROP INDEX.
	 * Only MariaDB supports that syntax.
	 *
	 * @param string $table      Full table name, including the prefix.
	 * @param string $index_name Index name.
	 * @return bool True if the index exists. False if it does not exist or the query fails.
	 */
	public static function index_exists( string $table, string $index_name ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Index metadata must be current.
		$result = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $table, $index_name ) );

		return ! empty( $result );
	}

	/**
	 * Get all indexes of a table with their columns in index order.
	 *
	 * @param string $table Full table name, including the prefix.
	 * @return array<string, string[]> Index name => column names.
	 */
	public static function get_index_columns( string $table ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Index metadata must be current.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i', $table ), ARRAY_A );
		if ( ! is_array( $rows ) ) {
			return array();
		}

		$indexes = array();
		foreach ( $rows as $row ) {
			$indexes[ (string) $row['Key_name'] ][ (int) $row['Seq_in_index'] ] = (string) $row['Column_name'];
		}

		foreach ( $indexes as $name => $columns ) {
			ksort( $columns );
			$indexes[ $name ] = array_values( $columns );
		}

		return $indexes;
	}

	/**
	 * Names of all indexes that this plugin creates or created in earlier versions.
	 *
	 * @return string[]
	 */
	public static function get_plugin_index_names(): array {
		$names = array( 'as_status_scheduled', 'as_status_completed' );
		foreach ( wsacsc_get_allowed_actions_retention_date_columns() as $column ) {
			$names[] = 'wsacsc_status_' . $column;
		}

		return $names;
	}

	/**
	 * Create a two-column index if it does not exist yet.
	 *
	 * Works on MySQL and MariaDB.
	 *
	 * @param string $table      Full table name, including the prefix.
	 * @param string $index_name Index name.
	 * @param string $column_1   First column.
	 * @param string $column_2   Second column.
	 * @return bool True if the index exists after the call.
	 */
	public static function create_index_if_missing( string $table, string $index_name, string $column_1, string $column_2 ): bool {
		global $wpdb;

		if ( self::index_exists( $table, $index_name ) ) {
			return true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Index maintenance on the Action Scheduler table.
		return false !== $wpdb->query( $wpdb->prepare( 'CREATE INDEX %i ON %i (%i, %i)', $index_name, $table, $column_1, $column_2 ) );
	}

	/**
	 * Drop an index if it exists.
	 *
	 * Works on MySQL and MariaDB.
	 *
	 * @param string $table      Full table name, including the prefix.
	 * @param string $index_name Index name.
	 * @return bool True if the index does not exist after the call.
	 */
	public static function drop_index_if_exists( string $table, string $index_name ): bool {
		global $wpdb;

		if ( ! self::index_exists( $table, $index_name ) ) {
			return true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Index maintenance on the Action Scheduler table.
		return false !== $wpdb->query( $wpdb->prepare( 'DROP INDEX %i ON %i', $index_name, $table ) );
	}

	/**
	 * Drop all indexes that this plugin owns.
	 */
	public static function drop_plugin_indexes(): void {
		global $wpdb;

		if ( ! self::check_tables_exist() ) {
			return;
		}

		$actions_table = $wpdb->prefix . 'actionscheduler_actions';
		$indexes       = self::get_index_columns( $actions_table );

		foreach ( self::get_plugin_index_names() as $index_name ) {
			if ( isset( $indexes[ $index_name ] ) ) {
				self::drop_index_if_exists( $actions_table, $index_name );
			}
		}
	}

	/**
	 * Make sure that exactly one index covers the retention query, with no duplicate plugin index.
	 *
	 * The retention query filters on status and the retention date column. If Action Scheduler
	 * already has an index on these two columns, the plugin owns no index. Otherwise the plugin
	 * creates one index for them. All other plugin indexes are dropped.
	 *
	 * @return bool True if the indexes are in the correct state.
	 */
	public static function maintain_indexes(): bool {
		global $wpdb;

		if ( ! self::check_tables_exist() ) {
			return true;
		}

		$actions_table = $wpdb->prefix . 'actionscheduler_actions';
		$indexes       = self::get_index_columns( $actions_table );
		if ( empty( $indexes ) ) {
			return false;
		}

		$plugin_indexes = self::get_plugin_index_names();
		$column         = wsacsc_get_actions_retention_date_column();
		$wanted         = array( 'status', $column );
		$native_index   = '';

		foreach ( $indexes as $index_name => $columns ) {
			if ( ! in_array( $index_name, $plugin_indexes, true ) && array_slice( $columns, 0, 2 ) === $wanted ) {
				$native_index = $index_name;
				break;
			}
		}

		$keep = '';
		if ( '' === $native_index ) {
			$keep = 'wsacsc_status_' . $column;
			if ( 'scheduled_date_gmt' === $column && isset( $indexes['as_status_scheduled'] ) ) {
				$keep = 'as_status_scheduled';
			}

			if ( ! isset( $indexes[ $keep ] ) && ! self::create_index_if_missing( $actions_table, $keep, 'status', $column ) ) {
				wsacsc_log( sprintf( 'Could not create index %s. Error: %s', $keep, $wpdb->last_error ) );
				return false;
			}
		}

		$success = true;
		foreach ( $plugin_indexes as $index_name ) {
			if ( $index_name !== $keep && isset( $indexes[ $index_name ] ) && ! self::drop_index_if_exists( $actions_table, $index_name ) ) {
				wsacsc_log( sprintf( 'Could not drop index %s. Error: %s', $index_name, $wpdb->last_error ) );
				$success = false;
			}
		}

		return $success;
	}

	/**
	 * Schedule one run of the index maintenance.
	 *
	 * Index changes on a large table can take time, so they run in WP-Cron and not in the
	 * request that activated or updated the plugin.
	 *
	 * @param int $delay Seconds until the run.
	 */
	public static function schedule_index_maintenance( int $delay = 0 ): void {
		if ( false === wp_next_scheduled( self::INDEX_HOOK ) ) {
			wp_schedule_single_event( time() + max( 0, $delay ), self::INDEX_HOOK );
		}
	}

	/**
	 * WP-Cron callback for the index maintenance.
	 *
	 * Takes the job lock so that no cleanup deletes rows while an index changes.
	 */
	public static function run_index_maintenance(): void {
		if ( ! WSACSC_Job_Lock::acquire( self::INDEX_JOB_ID, false, 3600 ) ) {
			self::schedule_index_maintenance( self::INDEX_RETRY_DELAY );
			return;
		}

		try {
			wsacsc_set_time_limit( 0 );
			if ( ! self::maintain_indexes() ) {
				self::schedule_index_maintenance( self::INDEX_RETRY_DELAY );
			}
		} finally {
			WSACSC_Job_Lock::release( self::INDEX_JOB_ID );
		}
	}

	/**
	 * Count the rows of a table, but stop at a limit.
	 *
	 * A full COUNT(*) on a large InnoDB table reads the full table. This query stops after $limit rows.
	 *
	 * @param string $table Full table name, including the prefix.
	 * @param int    $limit Maximum number of rows to count.
	 * @return int Row count, at most $limit.
	 */
	public static function count_rows_up_to( string $table, int $limit ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Row count of an Action Scheduler table. Callers cache the result.
		$count = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM (SELECT 1 FROM %i LIMIT %d) AS wsacsc_rows', $table, max( 1, $limit ) ) );

		return max( 0, (int) $count );
	}

	/**
	 * Clear cached table size data.
	 */
	public static function flush_table_size_cache(): void {
		wp_cache_delete( 'wsacsc_table_sizes', self::CACHE_GROUP );
	}

	/**
	 * Get table size data.
	 *
	 * Counts are exact up to the limit of the filter wsacsc_exact_count_max_rows (default 1000000).
	 * For a larger table, the count is the estimate of the database server with a "~" prefix.
	 *
	 * @param bool $force_refresh When true, bypass object cache and re-query the database.
	 * @return array{actions_count: string, logs_count: string, actions_mb: string, logs_mb: string}
	 */
	public static function get_table_size_data( bool $force_refresh = false ): array {
		global $wpdb;
		$cache_key = 'wsacsc_table_sizes';

		if ( $force_refresh ) {
			self::flush_table_size_cache();
		}

		$cached_data = wp_cache_get( $cache_key, self::CACHE_GROUP );

		if ( false !== $cached_data && is_array( $cached_data ) ) {
			return $cached_data;
		}

		$actions_table = $wpdb->prefix . 'actionscheduler_actions';
		$logs_table    = $wpdb->prefix . 'actionscheduler_logs';

		self::disable_statistics_cache();

		// Aliases are necessary: MySQL 8 returns information_schema column names in uppercase.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The result is cached below.
		$stats_result = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT table_name AS wsacsc_table, table_rows AS wsacsc_rows, ROUND(((data_length + index_length) / 1024 / 1024), 2) AS wsacsc_size_mb
				FROM information_schema.TABLES
				WHERE table_schema = DATABASE() AND table_name IN (%s, %s)',
				$actions_table,
				$logs_table
			),
			ARRAY_A
		);

		$stats = array();
		if ( is_array( $stats_result ) ) {
			foreach ( $stats_result as $row ) {
				$stats[ (string) $row['wsacsc_table'] ] = $row;
			}
		}

		$data = array(
			'actions_count' => self::format_row_count( $actions_table, (int) ( $stats[ $actions_table ]['wsacsc_rows'] ?? 0 ) ),
			'logs_count'    => self::format_row_count( $logs_table, (int) ( $stats[ $logs_table ]['wsacsc_rows'] ?? 0 ) ),
			'actions_mb'    => number_format( (float) ( $stats[ $actions_table ]['wsacsc_size_mb'] ?? 0 ), 2 ),
			'logs_mb'       => number_format( (float) ( $stats[ $logs_table ]['wsacsc_size_mb'] ?? 0 ), 2 ),
		);

		wp_cache_set( $cache_key, $data, self::CACHE_GROUP, 300 );

		return $data;
	}

	/**
	 * Make information_schema return current table sizes in this database session.
	 *
	 * MySQL 8 caches table statistics in information_schema for up to 24 hours by default, so
	 * the sizes would not change after a clear. MariaDB has no such cache and no such variable,
	 * so the error there is expected and suppressed. Runs once per request.
	 */
	private static function disable_statistics_cache(): void {
		global $wpdb;
		static $done = false;

		if ( $done ) {
			return;
		}
		$done = true;

		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Session setting, no data.
		$wpdb->query( 'SET SESSION information_schema_stats_expiry = 0' );
		$wpdb->suppress_errors( $suppress );
	}

	/**
	 * Format the row count of a table for display.
	 *
	 * @param string $table         Full table name, including the prefix.
	 * @param int    $estimated_rows Row estimate from information_schema.
	 * @return string Exact count, or "~" and the estimate when the table is larger than the exact count limit.
	 */
	private static function format_row_count( string $table, int $estimated_rows ): string {
		$limit = max( 1000, (int) apply_filters( 'wsacsc_exact_count_max_rows', 1000000 ) );
		$count = self::count_rows_up_to( $table, $limit + 1 );

		if ( $count > $limit ) {
			return '~' . number_format( max( $count, $estimated_rows ) );
		}

		return number_format( $count );
	}
}
