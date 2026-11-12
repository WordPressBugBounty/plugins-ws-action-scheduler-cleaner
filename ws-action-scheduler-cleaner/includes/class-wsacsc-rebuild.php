<?php
/**
 * Fast clearing of large Action Scheduler tables for WS Action Scheduler Cleaner
 *
 * @package WS_Action_Scheduler_Cleaner
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class WSACSC_Rebuild
 *
 * Deleting millions of actions row by row is slow, because Action Scheduler keeps about ten
 * indexes on its actions table and every deleted row changes each of them. When a manual clear
 * removes almost all rows, it is much faster to keep the few remaining rows and empty the tables:
 *
 * 1. Copy the rows to keep into two keep tables (actions and their log entries).
 * 2. Empty the actions and logs tables with TRUNCATE TABLE.
 * 3. Copy the kept rows back with their original IDs, and keep the ID counters.
 *
 * All steps run under LOCK TABLES, so Action Scheduler waits for a short time and loses no
 * writes. The lock time depends only on the number of kept rows, which is limited. A step
 * marker in a third table records how far the rebuild got. If PHP stops during the rebuild,
 * recover() restores the kept rows on the next admin request or cleanup.
 *
 * If a step fails before the tables are emptied, nothing changed and the caller falls back
 * to deleting in batches.
 */
class WSACSC_Rebuild {

	/**
	 * Option that is set while a rebuild may need recovery.
	 */
	const PENDING_OPTION = 'wsacsc_rebuild_pending';

	/**
	 * Marker step: kept rows are copied, the tables are not emptied yet.
	 */
	const STEP_COPIED = 'copied';

	/**
	 * Marker step: the tables may be empty. Recovery must copy the kept rows back.
	 */
	const STEP_TRUNCATING = 'truncating';

	/**
	 * Marker step: kept rows are back in the tables.
	 */
	const STEP_RESTORED = 'restored';

	/**
	 * Names of the work tables.
	 *
	 * @return array{actions: string, logs: string, keep_actions: string, keep_logs: string, marker: string}
	 */
	public static function tables(): array {
		global $wpdb;

		return array(
			'actions'      => $wpdb->prefix . 'actionscheduler_actions',
			'logs'         => $wpdb->prefix . 'actionscheduler_logs',
			'keep_actions' => $wpdb->prefix . 'wsacsc_keep_actions',
			'keep_logs'    => $wpdb->prefix . 'wsacsc_keep_logs',
			'marker'       => $wpdb->prefix . 'wsacsc_keep_marker',
		);
	}

	/**
	 * Smallest number of rows to delete for which the rebuild is used.
	 *
	 * Smaller clears are fast enough row by row and do not lock the tables.
	 *
	 * @return int
	 */
	public static function get_min_rows(): int {
		return max( 1, (int) apply_filters( 'wsacsc_rebuild_min_rows', 100000 ) );
	}

	/**
	 * Largest number of kept actions for which the rebuild is used.
	 *
	 * The lock time grows with the kept rows. With 23,000 kept actions and 45,000 kept log
	 * entries, Action Scheduler waited 2.1 seconds on a test server. The default keeps the
	 * wait at about one second there, and a few seconds on slow shared hosting.
	 *
	 * @return int
	 */
	public static function get_max_kept_actions(): int {
		return max( 0, (int) apply_filters( 'wsacsc_rebuild_max_kept_actions', 10000 ) );
	}

	/**
	 * Largest number of kept log entries for which the rebuild is used.
	 *
	 * @return int
	 */
	public static function get_max_kept_logs(): int {
		return max( 0, (int) apply_filters( 'wsacsc_rebuild_max_kept_logs', 40000 ) );
	}

	/**
	 * Clear actions with the given statuses, and their log entries, by rebuilding the tables.
	 *
	 * The caller must hold the job lock.
	 *
	 * @param string[] $statuses Allowed finished statuses to delete.
	 * @return array{used: bool, deleted?: int, error?: bool} used false: the caller deletes in batches.
	 */
	public static function clear_actions( array $statuses ): array {
		global $wpdb;

		$not_used = array( 'used' => false );

		if ( ! self::recover() ) {
			// Kept rows of an interrupted rebuild are not back yet. Do not delete anything.
			return array(
				'used'  => true,
				'error' => true,
			);
		}

		$statuses = array_values( array_intersect( $statuses, wsacsc_get_allowed_action_statuses() ) );
		if ( empty( $statuses ) || ! apply_filters( 'wsacsc_clear_actions_use_rebuild', true ) ) {
			return $not_used;
		}

		$t            = self::tables();
		$placeholders = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Only %s placeholders are interpolated. Table names come from tables().
		$to_delete = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM (SELECT 1 FROM %i WHERE status IN ({$placeholders}) LIMIT %d) AS wsacsc_rows",
				array_merge( array( $t['actions'] ), $statuses, array( self::get_min_rows() ) )
			)
		);
		if ( $to_delete < self::get_min_rows() ) {
			return $not_used;
		}

		$kept_actions = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM (SELECT 1 FROM %i WHERE status NOT IN ({$placeholders}) LIMIT %d) AS wsacsc_rows",
				array_merge( array( $t['actions'] ), $statuses, array( self::get_max_kept_actions() + 1 ) )
			)
		);
		if ( $kept_actions > self::get_max_kept_actions() ) {
			return $not_used;
		}

		$kept_logs = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM (SELECT 1 FROM %i WHERE action_id IN (SELECT action_id FROM %i WHERE status NOT IN ({$placeholders})) LIMIT %d) AS wsacsc_rows",
				array_merge( array( $t['logs'], $t['actions'] ), $statuses, array( self::get_max_kept_logs() + 1 ) )
			)
		);
		if ( $kept_logs > self::get_max_kept_logs() ) {
			return $not_used;
		}

		$rows_before = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $t['actions'] ) );
		// phpcs:enable

		if ( ! self::create_work_tables() ) {
			self::drop_work_tables();
			return $not_used;
		}

		update_option( self::PENDING_OPTION, time(), true );

		$result = self::run_locked_rebuild( $statuses );

		if ( true === $result ) {
			delete_option( self::PENDING_OPTION );
			WSACSC_Database::flush_table_size_cache();
			wsacsc_log( sprintf( 'Cleared actions by rebuilding the tables: kept %d actions and %d log entries.', $kept_actions, $kept_logs ) );

			return array(
				'used'    => true,
				'deleted' => max( 0, $rows_before - $kept_actions ),
			);
		}

		if ( 'fallback' === $result ) {
			self::drop_work_tables();
			delete_option( self::PENDING_OPTION );
			return $not_used;
		}

		// The kept rows could not be restored. recover() retries on the next admin request.
		return array(
			'used'  => true,
			'error' => true,
		);
	}

	/**
	 * Create the empty keep tables and the step marker table.
	 *
	 * @return bool
	 */
	private static function create_work_tables(): bool {
		global $wpdb;

		$t = self::tables();
		self::drop_work_tables();

		$suppress = $wpdb->suppress_errors( true );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Work tables of the rebuild.
		$ok = false !== $wpdb->query( $wpdb->prepare( 'CREATE TABLE %i LIKE %i', $t['keep_actions'], $t['actions'] ) )
			&& false !== $wpdb->query( $wpdb->prepare( 'CREATE TABLE %i LIKE %i', $t['keep_logs'], $t['logs'] ) )
			&& false !== $wpdb->query( $wpdb->prepare( 'CREATE TABLE %i (step VARCHAR(20) NOT NULL) ENGINE=InnoDB', $t['marker'] ) )
			&& false !== $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (step) VALUES (%s)', $t['marker'], self::STEP_COPIED ) )
			// TRUNCATE needs the DROP privilege. Test it on an empty work table before any row is copied.
			&& false !== $wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $t['keep_logs'] ) );
		// phpcs:enable
		$wpdb->suppress_errors( $suppress );

		if ( ! $ok ) {
			wsacsc_log( 'Could not create the rebuild work tables. Deleting in batches instead. Error: ' . $wpdb->last_error );
		}

		return $ok;
	}

	/**
	 * Drop the work tables if they exist.
	 */
	public static function drop_work_tables(): void {
		global $wpdb;

		$t        = self::tables();
		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Work tables of the rebuild.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i, %i, %i', $t['keep_actions'], $t['keep_logs'], $t['marker'] ) );
		$wpdb->suppress_errors( $suppress );
	}

	/**
	 * Run the rebuild under LOCK TABLES.
	 *
	 * While the tables are locked, this connection may only use the locked tables. So this
	 * method calls no WordPress function that reads options or other tables.
	 *
	 * @param string[] $statuses Statuses to delete.
	 * @return true|string True on success, 'fallback' if nothing changed, 'error' if the kept rows still need recovery.
	 */
	private static function run_locked_rebuild( array $statuses ) {
		global $wpdb;

		$t            = self::tables();
		$placeholders = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		$suppress     = $wpdb->suppress_errors( true );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Table maintenance that no WordPress API covers. Only %s placeholders are interpolated.
		$old_timeout = (int) $wpdb->get_var( 'SELECT @@SESSION.lock_wait_timeout' );
		$wpdb->query( 'SET SESSION lock_wait_timeout = 5' );

		$locked = false !== $wpdb->query(
			$wpdb->prepare(
				'LOCK TABLES %i WRITE, %i WRITE, %i WRITE, %i WRITE, %i WRITE',
				$t['actions'],
				$t['logs'],
				$t['keep_actions'],
				$t['keep_logs'],
				$t['marker']
			)
		);

		try {
			if ( ! $locked ) {
				wsacsc_log( 'LOCK TABLES failed. Deleting in batches instead. Error: ' . $wpdb->last_error );
				return 'fallback';
			}

			$next_action_id = 1 + (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(action_id) FROM %i', $t['actions'] ) );
			$next_log_id    = 1 + (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(log_id) FROM %i', $t['logs'] ) );

			$copied = false !== $wpdb->query(
				$wpdb->prepare(
					"INSERT INTO %i SELECT * FROM %i WHERE status NOT IN ({$placeholders})",
					array_merge( array( $t['keep_actions'], $t['actions'] ), $statuses )
				)
			);
			$copied = $copied && false !== $wpdb->query(
				$wpdb->prepare(
					'INSERT INTO %i SELECT * FROM %i WHERE action_id IN (SELECT action_id FROM %i)',
					$t['keep_logs'],
					$t['logs'],
					$t['keep_actions']
				)
			);
			if ( ! $copied ) {
				wsacsc_log( 'Copying the kept rows failed. Deleting in batches instead. Error: ' . $wpdb->last_error );
				return 'fallback';
			}

			// From here on, recovery must copy the kept rows back if this request stops.
			if ( false === $wpdb->query( $wpdb->prepare( 'UPDATE %i SET step = %s', $t['marker'], self::STEP_TRUNCATING ) ) ) {
				return 'fallback';
			}

			$emptied = false !== $wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $t['actions'] ) );
			// Keep the ID counter, so that new actions never reuse the ID of a deleted or kept action.
			$emptied = $emptied && false !== $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i AUTO_INCREMENT = %d', $t['actions'], $next_action_id ) );
			$emptied = $emptied && false !== $wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $t['logs'] ) );
			$emptied = $emptied && false !== $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i AUTO_INCREMENT = %d', $t['logs'], $next_log_id ) );
			if ( ! $emptied ) {
				wsacsc_log( 'Emptying the tables failed. Restoring the kept rows. Error: ' . $wpdb->last_error );
			}

			if ( ! self::copy_back() ) {
				wsacsc_log( 'Copying the kept rows back failed. The plugin retries on the next admin request. Error: ' . $wpdb->last_error );
				return 'error';
			}

			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET step = %s', $t['marker'], self::STEP_RESTORED ) );
			$wpdb->query( $wpdb->prepare( 'DROP TABLE %i, %i, %i', $t['keep_actions'], $t['keep_logs'], $t['marker'] ) );

			return $emptied ? true : 'fallback';
		} finally {
			if ( $locked ) {
				$wpdb->query( 'UNLOCK TABLES' );
			}
			if ( $old_timeout > 0 ) {
				$wpdb->query( $wpdb->prepare( 'SET SESSION lock_wait_timeout = %d', $old_timeout ) );
			}
			$wpdb->suppress_errors( $suppress );
		}
		// phpcs:enable
	}

	/**
	 * Copy the kept rows from the keep tables back into the Action Scheduler tables.
	 *
	 * INSERT IGNORE skips rows that are still there, so the copy is safe to repeat.
	 *
	 * @return bool
	 */
	private static function copy_back(): bool {
		global $wpdb;

		$t = self::tables();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Table maintenance that no WordPress API covers.
		$ok = false !== $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i SELECT * FROM %i', $t['actions'], $t['keep_actions'] ) )
			&& false !== $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i SELECT * FROM %i', $t['logs'], $t['keep_logs'] ) );
		// phpcs:enable

		return $ok;
	}

	/**
	 * Finish an interrupted rebuild.
	 *
	 * If the marker says that the tables may be empty, the kept rows are copied back. Then the
	 * work tables are dropped. Costs one option read when no rebuild is pending.
	 *
	 * @return bool True if no rebuild needs recovery any more.
	 */
	public static function recover(): bool {
		global $wpdb;

		if ( false === get_option( self::PENDING_OPTION, false ) ) {
			return true;
		}

		$t        = self::tables();
		$suppress = $wpdb->suppress_errors( true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The marker must come from the database.
		$step = $wpdb->get_var( $wpdb->prepare( 'SELECT step FROM %i LIMIT 1', $t['marker'] ) );
		$wpdb->suppress_errors( $suppress );

		if ( self::STEP_TRUNCATING === $step ) {
			if ( ! self::copy_back() ) {
				wsacsc_log( 'Recovery of an interrupted rebuild failed. Error: ' . $wpdb->last_error );
				return false;
			}
			wsacsc_log( 'Recovered the kept rows of an interrupted rebuild.' );
		}

		self::drop_work_tables();
		delete_option( self::PENDING_OPTION );

		return true;
	}
}
