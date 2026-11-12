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
	 * Cache group for plugin cache operations
	 */
	const CACHE_GROUP = 'wsacsc';

	/**
	 * Check whether the Action Scheduler tables actually exist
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

		$actions_exist_query = $wpdb->prepare( 'SHOW TABLES LIKE %s', $actions_table );
		$actions_exist       = $wpdb->get_var( $actions_exist_query ) === $actions_table;

		$logs_exist_query = $wpdb->prepare( 'SHOW TABLES LIKE %s', $logs_table );
		$logs_exist       = $wpdb->get_var( $logs_exist_query ) === $logs_table;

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

		$query  = $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $table, $index_name );
		$result = $wpdb->get_results( $query );

		return ! empty( $result );
	}

	/**
	 * Create an index if it does not exist yet.
	 *
	 * Works on MySQL and MariaDB. A concurrent request can create the same index between
	 * the check and the CREATE INDEX statement. In that case the query fails and returns false.
	 *
	 * @param string   $table      Full table name, including the prefix.
	 * @param string   $index_name Index name.
	 * @param string[] $columns    Column names in index order.
	 * @return bool True if the index exists after the call.
	 */
	public static function create_index_if_missing( string $table, string $index_name, array $columns ): bool {
		global $wpdb;

		if ( empty( $columns ) ) {
			return false;
		}

		if ( self::index_exists( $table, $index_name ) ) {
			return true;
		}

		$column_placeholders = implode( ', ', array_fill( 0, count( $columns ), '%i' ) );
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only %i placeholders are interpolated.
		$query = $wpdb->prepare( "CREATE INDEX %i ON %i ({$column_placeholders})", $index_name, $table, ...array_values( $columns ) );

		return false !== $wpdb->query( $query );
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

		$query = $wpdb->prepare( 'DROP INDEX %i ON %i', $index_name, $table );

		return false !== $wpdb->query( $query );
	}

	/**
	 * Clear cached table size data.
	 */
	public static function flush_table_size_cache(): void {
		wp_cache_delete( 'wsacsc_table_sizes', self::CACHE_GROUP );
	}

	/**
	 * Get table size data
	 *
	 * @param bool $force_refresh When true, bypass object cache and re-query the database.
	 * @return array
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

		$actions_count_query = $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $actions_table );
		$actions_count       = $wpdb->get_var( $actions_count_query );

		$logs_count_query = $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $logs_table );
		$logs_count       = $wpdb->get_var( $logs_count_query );

		$table_sizes_query  = $wpdb->prepare(
			'SELECT table_name, ROUND(((data_length + index_length) / 1024 / 1024), 2) as size_mb
            FROM information_schema.TABLES 
            WHERE table_schema = %s AND table_name IN (%s, %s)',
			DB_NAME,
			$actions_table,
			$logs_table
		);
		$table_sizes_result = $wpdb->get_results( $table_sizes_query, ARRAY_A );

		$sizes = array();
		if ( is_array( $table_sizes_result ) ) {
			$sizes = array_column( $table_sizes_result, 'size_mb', 'table_name' );
		}

		$data = array(
			'actions_count' => number_format( (int) ( $actions_count ?? 0 ) ),
			'logs_count'    => number_format( (int) ( $logs_count ?? 0 ) ),
			'actions_mb'    => number_format( (float) ( $sizes[ $actions_table ] ?? 0 ), 2 ),
			'logs_mb'       => number_format( (float) ( $sizes[ $logs_table ] ?? 0 ), 2 ),
		);

		wp_cache_set( $cache_key, $data, self::CACHE_GROUP, 300 );

		return $data;
	}
}
