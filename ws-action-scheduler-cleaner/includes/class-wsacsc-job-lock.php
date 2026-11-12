<?php
/**
 * Global lock for destructive jobs of WS Action Scheduler Cleaner
 *
 * @package WS_Action_Scheduler_Cleaner
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class WSACSC_Job_Lock
 *
 * One options row holds the lock for all cleanup, optimize, and index jobs.
 * The row value is "<expiry>|<manual>|<job_id>". The class reads and writes the row
 * with direct queries and never through get_option(), so the object cache cannot
 * return an old value. INSERT IGNORE and conditional UPDATE statements make each
 * change atomic.
 */
class WSACSC_Job_Lock {

	/**
	 * Option name of the lock row.
	 */
	const OPTION = 'wsacsc_job_lock';

	/**
	 * Option name of the worker row.
	 *
	 * The job lock says which job may run. The worker row says which process runs a chunk
	 * of that job right now, so that a browser request and a WP-Cron continuation never
	 * delete rows of the same job at the same time.
	 */
	const WORKER_OPTION = 'wsacsc_job_worker';

	/**
	 * Read the lock row from the database.
	 *
	 * @return array{raw: string, expiry: int, manual: bool, job_id: string}|null Null if no lock row exists.
	 */
	public static function read(): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The lock row must come from the database.
		$raw = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::OPTION ) );
		if ( ! is_string( $raw ) ) {
			return null;
		}

		$parts = explode( '|', $raw, 3 );
		if ( 3 !== count( $parts ) ) {
			// A damaged value counts as an expired lock.
			$parts = array( '0', '0', '' );
		}

		return array(
			'raw'    => $raw,
			'expiry' => (int) $parts[0],
			'manual' => '1' === $parts[1],
			'job_id' => $parts[2],
		);
	}

	/**
	 * Get the lock for a job.
	 *
	 * The call is re-entrant: the job that owns the lock gets it again with a new expiry.
	 *
	 * @param string $job_id Job ID.
	 * @param bool   $manual True for jobs that an administrator started.
	 * @param int    $ttl    Seconds until the lock expires.
	 * @return bool True if the job owns the lock.
	 */
	public static function acquire( string $job_id, bool $manual, int $ttl ): bool {
		global $wpdb;

		$value = self::build_value( $job_id, $manual, $ttl );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic insert of the lock row.
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $wpdb->options, self::OPTION, $value ) );
		if ( 1 === $inserted ) {
			return true;
		}

		$current = self::read();
		if ( null === $current ) {
			// The owner released the lock between the two queries. Try once more.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic insert of the lock row.
			$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $wpdb->options, self::OPTION, $value ) );
			return 1 === $inserted;
		}

		if ( $current['job_id'] !== $job_id && $current['expiry'] > time() ) {
			return false;
		}

		return self::replace( $current['raw'], $value );
	}

	/**
	 * Extend the lock of a job that owns it.
	 *
	 * @param string $job_id Job ID.
	 * @param int    $ttl    Seconds until the lock expires.
	 * @return bool True if the job owns the lock after the call.
	 */
	public static function refresh( string $job_id, int $ttl ): bool {
		$current = self::read();
		if ( null === $current || $current['job_id'] !== $job_id ) {
			return false;
		}

		return self::replace( $current['raw'], self::build_value( $job_id, $current['manual'], $ttl ) );
	}

	/**
	 * Release the lock if the job owns it.
	 *
	 * @param string $job_id Job ID.
	 */
	public static function release( string $job_id ): void {
		global $wpdb;

		$current = self::read();
		if ( null === $current || $current['job_id'] !== $job_id ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Delete only the row value that this job owns.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND option_value = %s', $wpdb->options, self::OPTION, $current['raw'] ) );
	}

	/**
	 * Whether a job that an administrator started owns a lock that is not expired.
	 *
	 * @return bool
	 */
	public static function is_manual_job_active(): bool {
		$current = self::read();

		return null !== $current && $current['manual'] && $current['expiry'] > time();
	}

	/**
	 * Delete the lock row and the worker row regardless of their owners.
	 *
	 * Used only on deactivation and uninstall.
	 */
	public static function delete(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The lock rows are never cached.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name IN (%s, %s)', $wpdb->options, self::OPTION, self::WORKER_OPTION ) );
	}

	/**
	 * Become the only process that runs a chunk of a job.
	 *
	 * The row value is "<expiry>|<token>|<job_id>". An expired row, for example from a
	 * request that PHP stopped, is taken over.
	 *
	 * @param string $job_id Job ID.
	 * @param int    $ttl    Seconds until the worker row expires. Must exceed the chunk run time.
	 * @return string Worker token, or an empty string if another process runs a chunk.
	 */
	public static function acquire_worker( string $job_id, int $ttl ): string {
		global $wpdb;

		$token = wp_generate_password( 12, false );
		$value = ( time() + max( 1, $ttl ) ) . '|' . $token . '|' . $job_id;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic insert of the worker row.
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $wpdb->options, self::WORKER_OPTION, $value ) );
		if ( 1 === $inserted ) {
			return $token;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The worker row must come from the database.
		$current = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::WORKER_OPTION ) );
		if ( ! is_string( $current ) || (int) strtok( $current, '|' ) > time() ) {
			return '';
		}

		return self::replace_row( self::WORKER_OPTION, $current, $value ) ? $token : '';
	}

	/**
	 * Extend the worker row if the token owns it.
	 *
	 * @param string $token Token from acquire_worker().
	 * @param int    $ttl   Seconds from now until the worker row expires.
	 * @return bool True if the token owns the worker row after the call.
	 */
	public static function refresh_worker( string $token, int $ttl ): bool {
		global $wpdb;

		if ( '' === $token ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The worker row must come from the database.
		$current = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::WORKER_OPTION ) );
		if ( ! is_string( $current ) ) {
			return false;
		}

		$parts = explode( '|', $current, 3 );
		if ( 3 !== count( $parts ) || $parts[1] !== $token ) {
			return false;
		}

		return self::replace_row( self::WORKER_OPTION, $current, ( time() + max( 1, $ttl ) ) . '|' . $token . '|' . $parts[2] );
	}

	/**
	 * Release the worker row if the token owns it.
	 *
	 * @param string $token Token from acquire_worker().
	 */
	public static function release_worker( string $token ): void {
		global $wpdb;

		if ( '' === $token ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Delete only the worker row of this token.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND option_value LIKE %s', $wpdb->options, self::WORKER_OPTION, '%|' . $wpdb->esc_like( $token ) . '|%' ) );
	}

	/**
	 * Build the stored lock value.
	 *
	 * @param string $job_id Job ID.
	 * @param bool   $manual True for jobs that an administrator started.
	 * @param int    $ttl    Seconds until the lock expires.
	 * @return string
	 */
	private static function build_value( string $job_id, bool $manual, int $ttl ): string {
		return ( time() + max( 1, $ttl ) ) . '|' . ( $manual ? '1' : '0' ) . '|' . $job_id;
	}

	/**
	 * Replace the lock value only if it did not change since it was read.
	 *
	 * @param string $old_value Value that was read.
	 * @param string $new_value New value.
	 * @return bool True if the row changed.
	 */
	private static function replace( string $old_value, string $new_value ): bool {
		return self::replace_row( self::OPTION, $old_value, $new_value );
	}

	/**
	 * Replace the value of a lock row only if it did not change since it was read.
	 *
	 * @param string $option    Option name of the row.
	 * @param string $old_value Value that was read.
	 * @param string $new_value New value.
	 * @return bool True if the row has the new value.
	 */
	private static function replace_row( string $option, string $old_value, string $new_value ): bool {
		global $wpdb;

		// MySQL reports 0 affected rows for an UPDATE that writes the same value.
		if ( $old_value === $new_value ) {
			return true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional update keeps the change atomic.
		$updated = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s', $wpdb->options, $new_value, $option, $old_value ) );

		return 1 === $updated;
	}
}
