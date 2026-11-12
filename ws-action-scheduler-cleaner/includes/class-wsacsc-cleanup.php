<?php
/**
 * Cleanup functions for WS Action Scheduler Cleaner
 *
 * @package WS_Action_Scheduler_Cleaner
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class WSACSC_Cleanup
 */
class WSACSC_Cleanup {

	/**
	 * Cache group for plugin cache operations.
	 */
	const CACHE_GROUP = 'wsacsc';

	/**
	 * Transient key of the job lock in versions before 1.3.2. Deactivation and uninstall delete it.
	 */
	const ACTIVE_JOB_KEY = 'wsacsc_active_job';

	/**
	 * Hook for background cleanup continuation.
	 */
	const CONTINUE_HOOK = 'wsacsc_continue_cleanup';

	/**
	 * Option name prefix of the stored cleanup progress.
	 */
	const PROGRESS_OPTION_PREFIX = 'wsacsc_cleanup_job_';

	/**
	 * Transient name prefix of the cleanup progress in versions before 1.3.2.
	 */
	const LEGACY_PROGRESS_TRANSIENT_PREFIX = 'wsacsc_cleanup_';

	/**
	 * Progress / lock TTL in seconds (45 minutes).
	 */
	const JOB_TTL = 2700;

	/**
	 * Seconds that a worker row stays valid after the planned end of its chunk.
	 *
	 * Covers the last batch and the pauses after the chunk deadline. If PHP stops a request,
	 * another process can resume the job after this time.
	 */
	const WORKER_TTL_MARGIN = 120;

	/**
	 * Track if hooks have been registered.
	 *
	 * @var bool
	 */
	private static $hooks_registered = false;

	/**
	 * Temporarily raise the PHP time limit and memory limit.
	 *
	 * The memory limit only goes up, through wp_raise_memory_limit(). The filter
	 * wsacsc_cleanup_memory_limit sets the target value (default 512M).
	 *
	 * @return array Original settings to restore later.
	 */
	private static function increase_php_limits(): array {
		$original_settings = array(
			'max_execution_time' => ini_get( 'max_execution_time' ),
		);

		wp_raise_memory_limit( 'wsacsc_cleanup' );
		wsacsc_set_time_limit( 0 );

		return $original_settings;
	}

	/**
	 * Restore the original PHP time limit.
	 *
	 * The memory limit is not lowered again. WordPress core does the same after
	 * wp_raise_memory_limit(), because a lower limit can stop the request.
	 *
	 * @param array $original_settings Original settings to restore.
	 */
	private static function restore_php_limits( array $original_settings ): void {
		if ( ! array_key_exists( 'max_execution_time', $original_settings ) ) {
			return;
		}

		$max_exec_time = $original_settings['max_execution_time'];
		if ( false === $max_exec_time || '' === $max_exec_time ) {
			wsacsc_set_time_limit( 30 );
		} else {
			wsacsc_set_time_limit( (int) $max_exec_time );
		}
	}

	/**
	 * Default memory limit for cleanup requests.
	 *
	 * @return string
	 */
	public static function filter_cleanup_memory_limit(): string {
		return '512M';
	}

	/**
	 * Initialize cleanup functionality.
	 */
	public static function init(): void {
		if ( self::$hooks_registered ) {
			return;
		}

		add_filter( 'cron_memory_limit', array( __CLASS__, 'filter_cron_memory_limit' ) );
		add_filter( 'wsacsc_cleanup_memory_limit', array( __CLASS__, 'filter_cleanup_memory_limit' ), 1 );

		if ( ! has_action( 'wsacsc_cleanup_logs', array( __CLASS__, 'cleanup_logs' ) ) ) {
			add_action( 'wsacsc_cleanup_logs', array( __CLASS__, 'cleanup_logs' ) );
		}

		if ( ! has_action( 'wsacsc_cleanup_actions', array( __CLASS__, 'cleanup_actions' ) ) ) {
			add_action( 'wsacsc_cleanup_actions', array( __CLASS__, 'cleanup_actions' ) );
		}

		add_action( self::CONTINUE_HOOK, array( __CLASS__, 'continue_cleanup' ), 10, 1 );

		self::$hooks_registered = true;
	}

	/**
	 * Chunk tuning for AJAX (faster) vs cron (gentler).
	 *
	 * The batch size is a maximum. Each job starts with smaller batches and adapts the size so
	 * that one DELETE statement takes about target_seconds. Fast servers reach the maximum,
	 * slow servers stay at smaller batches and hold row locks for a short time only.
	 *
	 * @param string $context 'ajax' or 'cron'.
	 * @return array{batch_size: int, max_seconds: int, sleep_us: int, target_seconds: float}
	 */
	public static function get_chunk_config( string $context ): array {
		if ( 'ajax' === $context ) {
			return array(
				'batch_size'     => max( 1, (int) apply_filters( 'wsacsc_ajax_cleanup_batch_size', 10000 ) ),
				'max_seconds'    => (int) apply_filters( 'wsacsc_ajax_cleanup_max_seconds', 5 ),
				'sleep_us'       => (int) apply_filters( 'wsacsc_ajax_cleanup_sleep_us', 5000 ),
				'target_seconds' => max( 0.05, (float) apply_filters( 'wsacsc_ajax_cleanup_target_batch_seconds', 1.0 ) ),
			);
		}

		return array(
			'batch_size'     => max( 1, (int) apply_filters( 'wsacsc_cron_cleanup_batch_size', 1000 ) ),
			'max_seconds'    => (int) apply_filters( 'wsacsc_cron_cleanup_max_seconds', 45 ),
			'sleep_us'       => (int) apply_filters( 'wsacsc_cron_cleanup_sleep_us', 25000 ),
			'target_seconds' => max( 0.05, (float) apply_filters( 'wsacsc_cron_cleanup_target_batch_seconds', 0.5 ) ),
		);
	}

	/**
	 * Option key for durable cleanup progress.
	 *
	 * @param string $cleanup_id Cleanup ID.
	 * @return string
	 */
	private static function progress_option_key( string $cleanup_id ): string {
		return self::PROGRESS_OPTION_PREFIX . sanitize_key( $cleanup_id );
	}

	/**
	 * Load cleanup progress.
	 *
	 * @param string $cleanup_id Cleanup ID.
	 * @return array<string, mixed>|false
	 */
	public static function load_progress( string $cleanup_id ) {
		$progress = get_option( self::progress_option_key( $cleanup_id ), false );
		if ( is_array( $progress ) && ! empty( $progress ) ) {
			return $progress;
		}

		return false;
	}

	/**
	 * Persist cleanup progress and extend the job lock.
	 *
	 * @param string               $cleanup_id Cleanup ID.
	 * @param array<string, mixed> $progress   Progress payload.
	 */
	public static function save_progress( string $cleanup_id, array $progress ): void {
		$progress['last_activity'] = time();
		update_option( self::progress_option_key( $cleanup_id ), $progress, false );
		WSACSC_Job_Lock::refresh( $cleanup_id, self::JOB_TTL );
	}

	/**
	 * Remove cleanup progress and continuation events.
	 *
	 * @param string $cleanup_id Cleanup ID.
	 */
	public static function delete_progress( string $cleanup_id ): void {
		delete_option( self::progress_option_key( $cleanup_id ) );
		// Versions before 1.3.2 also kept the progress in a transient.
		delete_transient( self::LEGACY_PROGRESS_TRANSIENT_PREFIX . $cleanup_id );
		wp_clear_scheduled_hook( self::CONTINUE_HOOK, array( $cleanup_id ) );
	}

	/**
	 * Delete all stored cleanup progress and the job lock.
	 *
	 * Used on deactivation and uninstall.
	 */
	public static function delete_all_jobs(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Find all progress rows and legacy progress transients of the plugin.
		$option_names = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT option_name FROM %i WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s',
				$wpdb->options,
				$wpdb->esc_like( self::PROGRESS_OPTION_PREFIX ) . '%',
				$wpdb->esc_like( '_transient_' . self::LEGACY_PROGRESS_TRANSIENT_PREFIX ) . '%',
				$wpdb->esc_like( '_transient_timeout_' . self::LEGACY_PROGRESS_TRANSIENT_PREFIX ) . '%'
			)
		);

		// delete_option() also clears the object cache entry of each row.
		foreach ( (array) $option_names as $option_name ) {
			delete_option( $option_name );
		}

		wp_unschedule_hook( self::CONTINUE_HOOK );
		delete_transient( self::ACTIVE_JOB_KEY );
		WSACSC_Job_Lock::delete();
	}

	/**
	 * Whether a manual (AJAX-driven) destructive job is active.
	 *
	 * @return bool
	 */
	public static function is_manual_job_active(): bool {
		return WSACSC_Job_Lock::is_manual_job_active();
	}

	/**
	 * Acquire the global job lock.
	 *
	 * @param string $cleanup_id Job ID.
	 * @param bool   $manual     True for admin-initiated jobs.
	 * @return bool True if lock acquired.
	 */
	public static function acquire_job_lock( string $cleanup_id, bool $manual = true ): bool {
		return WSACSC_Job_Lock::acquire( $cleanup_id, $manual, self::JOB_TTL );
	}

	/**
	 * Release the global job lock when it belongs to this job.
	 *
	 * @param string $cleanup_id Cleanup ID.
	 */
	public static function release_job_lock( string $cleanup_id ): void {
		WSACSC_Job_Lock::release( $cleanup_id );
	}

	/**
	 * Seconds between two chunks of a job.
	 *
	 * @return int
	 */
	public static function get_continuation_delay(): int {
		return max( 15, min( 120, (int) apply_filters( 'wsacsc_cleanup_continuation_delay', 30 ) ) );
	}

	/**
	 * Run chunks of a scheduled job. Under WP-CLI, keep running chunks in this process.
	 *
	 * Sites that run WP-Cron from a system cron job with WP-CLI (for example every 5 or 15
	 * minutes) would otherwise run only one chunk per cron run, so a large job could take many
	 * hours. WP-CLI has no web server timeout, so this process runs the next chunks itself, with
	 * the same pause between chunks as a WP-Cron continuation. The load on the database stays the
	 * same; only the waiting for the next cron run goes away. The process starts no new chunk after
	 * wsacsc_cron_cleanup_cli_max_seconds (default 600), so other due events of the same WP-CLI
	 * run wait about that long at most.
	 *
	 * @param string $cleanup_id  Cleanup job ID.
	 * @param string $context     'ajax' or 'cron'.
	 * @param int    $max_seconds Seconds of work per chunk. 0 uses the context default.
	 * @return array Result of the last chunk (see process_chunk()).
	 */
	private static function run_scheduled_chunks( string $cleanup_id, string $context, int $max_seconds = 0 ): array {
		$started = time();
		$result  = self::process_chunk( $cleanup_id, $context, $max_seconds );

		if ( ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return $result;
		}

		$budget = max( 0, (int) apply_filters( 'wsacsc_cron_cleanup_cli_max_seconds', 600 ) );

		while ( ! empty( $result['in_progress'] ) && empty( $result['blocked'] ) && empty( $result['error'] ) && time() - $started < $budget ) {
			sleep( self::get_continuation_delay() );
			$result = self::process_chunk( $cleanup_id, $context, $max_seconds );
		}

		return $result;
	}

	/**
	 * Schedule a single continuation event for an in-progress job.
	 *
	 * @param string $cleanup_id  Cleanup ID.
	 * @param int    $extra_delay Seconds to add to the continuation delay.
	 */
	public static function schedule_background_continuation( string $cleanup_id, int $extra_delay = 0 ): void {
		if ( ! apply_filters( 'wsacsc_cleanup_use_background_continuation', true ) ) {
			return;
		}

		$delay = self::get_continuation_delay() + max( 0, $extra_delay );

		if ( wp_next_scheduled( self::CONTINUE_HOOK, array( $cleanup_id ) ) ) {
			return;
		}

		$scheduled = wp_schedule_single_event( time() + $delay, self::CONTINUE_HOOK, array( $cleanup_id ), true );
		if ( is_wp_error( $scheduled ) ) {
			wsacsc_log( sprintf( 'Could not schedule the continuation of job %s: %s', $cleanup_id, $scheduled->get_error_message() ) );
		}
	}

	/**
	 * Background continuation handler.
	 *
	 * A job that a browser started continues in the browser while the admin page polls.
	 * The continuation only takes over when the job had no activity for a while, for example
	 * after the admin closed the page. A continuation runs chunks as long as a cron chunk.
	 *
	 * @param string $cleanup_id Cleanup ID.
	 */
	public static function continue_cleanup( string $cleanup_id ): void {
		$progress = self::load_progress( $cleanup_id );
		if ( false === $progress ) {
			self::release_job_lock( $cleanup_id );
			return;
		}

		$context = isset( $progress['context'] ) && 'cron' === $progress['context'] ? 'cron' : 'ajax';

		if ( 'ajax' === $context ) {
			$idle_after = self::get_chunk_config( 'ajax' )['max_seconds'] + 20;
			if ( (int) ( $progress['last_activity'] ?? 0 ) > time() - $idle_after ) {
				self::schedule_background_continuation( $cleanup_id );
				return;
			}
		}

		self::run_scheduled_chunks( $cleanup_id, $context, self::get_chunk_config( 'cron' )['max_seconds'] );
	}

	/**
	 * Count the rows that a job will delete, up to a limit.
	 *
	 * @param array<string, mixed> $progress Progress payload with table, where_clause and where_params.
	 * @return int Row count, or 0 if the count is above the limit or fails.
	 */
	private static function count_matching_rows( array $progress ): int {
		global $wpdb;

		$progress = wsacsc_validate_cleanup_progress( $progress );
		if ( false === $progress ) {
			return 0;
		}

		$limit = max( 1000, (int) apply_filters( 'wsacsc_exact_count_max_rows', 1000000 ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The where clause passed the allowlist in wsacsc_validate_cleanup_progress().
		$count = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM (SELECT 1 FROM %i WHERE {$progress['where_clause']} LIMIT %d) AS wsacsc_rows",
				array_merge( array( $progress['table'] ), $progress['where_params'], array( $limit + 1 ) )
			)
		);
		// phpcs:enable

		$count = (int) $count;

		return $count > $limit ? 0 : $count;
	}

	/**
	 * Run one DELETE batch.
	 *
	 * Selects the primary keys first and deletes by key. A DELETE with LIMIT and without
	 * ORDER BY is unsafe for statement-based replication. For the actions table, the log
	 * entries of the selected actions are deleted first, in bounded statements, as Action
	 * Scheduler also deletes them. If the deadline passes during the log deletion, the
	 * actions stay and the next batch selects them again.
	 *
	 * @param string $table        Table name. wsacsc_validate_cleanup_progress() allows only the two Action Scheduler tables.
	 * @param string $where_clause WHERE clause (no WHERE keyword) that passed wsacsc_validate_cleanup_progress().
	 * @param array  $where_params Prepared params.
	 * @param int    $batch_size   Max rows of $table in this batch.
	 * @param int    $deadline     Unix time after which the batch stops before deleting actions.
	 * @return array{selected: int, deleted: int}|false Rows selected and deleted from $table, or false on error.
	 */
	private static function execute_delete_batch( string $table, string $where_clause, array $where_params, int $batch_size, int $deadline ) {
		global $wpdb;

		$actions_table = $wpdb->prefix . 'actionscheduler_actions';
		$logs_table    = $wpdb->prefix . 'actionscheduler_logs';
		$primary_key   = ( $actions_table === $table ) ? 'action_id' : 'log_id';

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $where_clause passed the allowlist in wsacsc_validate_cleanup_progress(). Bulk maintenance of Action Scheduler tables.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT %i FROM %i WHERE {$where_clause} LIMIT %d",
				array_merge( array( $primary_key, $table ), $where_params, array( $batch_size ) )
			)
		);
		// phpcs:enable

		if ( '' !== $wpdb->last_error ) {
			return false;
		}

		$ids = array_values( array_filter( array_map( 'absint', $ids ) ) );
		if ( empty( $ids ) ) {
			return array(
				'selected' => 0,
				'deleted'  => 0,
			);
		}

		$id_placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Only %d placeholders are interpolated. Bulk maintenance of Action Scheduler tables.
		if ( $actions_table === $table ) {
			$log_limit = max( 1000, $batch_size * 3 );

			while ( true ) {
				$log_ids = $wpdb->get_col(
					$wpdb->prepare(
						"SELECT log_id FROM %i WHERE action_id IN ({$id_placeholders}) LIMIT %d",
						array_merge( array( $logs_table ), $ids, array( $log_limit ) )
					)
				);
				if ( '' !== $wpdb->last_error ) {
					return false;
				}

				$log_ids = array_values( array_filter( array_map( 'absint', $log_ids ) ) );
				if ( empty( $log_ids ) ) {
					break;
				}

				$deleted_logs = $wpdb->query(
					$wpdb->prepare(
						'DELETE FROM %i WHERE log_id IN (' . implode( ',', array_fill( 0, count( $log_ids ), '%d' ) ) . ')',
						array_merge( array( $logs_table ), $log_ids )
					)
				);
				if ( false === $deleted_logs ) {
					return false;
				}

				if ( count( $log_ids ) < $log_limit ) {
					break;
				}

				if ( time() >= $deadline ) {
					return array(
						'selected' => count( $ids ),
						'deleted'  => 0,
					);
				}
			}
		}

		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM %i WHERE %i IN ({$id_placeholders})",
				array_merge( array( $table, $primary_key ), $ids )
			)
		);
		// phpcs:enable

		if ( false === $deleted ) {
			return false;
		}

		return array(
			'selected' => count( $ids ),
			'deleted'  => (int) $deleted,
		);
	}

	/**
	 * Transient name of the completion marker of a job.
	 *
	 * @param string $cleanup_id Cleanup ID.
	 * @return string
	 */
	private static function done_key( string $cleanup_id ): string {
		return 'wsacsc_cleanup_done_' . sanitize_key( $cleanup_id );
	}

	/**
	 * Result of a job that finished in another process, if it finished recently.
	 *
	 * A browser that polls a job which a WP-Cron continuation finished uses this result.
	 *
	 * @param string $cleanup_id Cleanup ID.
	 * @return array{completed: bool, total_deleted: int, in_progress: bool, total_to_delete: int}|false
	 */
	public static function get_finished_result( string $cleanup_id ) {
		$total = get_transient( self::done_key( $cleanup_id ) );
		if ( false === $total ) {
			return false;
		}

		return array(
			'completed'       => true,
			'total_deleted'   => (int) $total,
			'in_progress'     => false,
			'total_to_delete' => (int) $total,
		);
	}

	/**
	 * Process deletions for one time-bounded chunk.
	 *
	 * Only one process runs a chunk of a job at a time. A second process (for example a
	 * WP-Cron continuation while the browser still polls) deletes nothing and reports the
	 * stored progress. A job is complete only when the select finds no matching rows.
	 *
	 * @param string $cleanup_id  Cleanup job ID.
	 * @param string $context     'ajax' or 'cron'.
	 * @param int    $max_seconds Seconds of work in this chunk. 0 uses the context default.
	 * @return array{completed: bool, total_deleted: int, in_progress: bool, total_to_delete: int, error?: bool, blocked?: bool} blocked: another job or process owned the job, so nothing was deleted.
	 */
	public static function process_chunk( string $cleanup_id, string $context = 'ajax', int $max_seconds = 0 ): array {
		global $wpdb;

		$original_settings = self::increase_php_limits();
		$worker            = '';
		$error             = array(
			'completed'       => true,
			'total_deleted'   => 0,
			'in_progress'     => false,
			'total_to_delete' => 0,
			'error'           => true,
		);

		try {
			$progress = self::load_progress( $cleanup_id );
			if ( false === $progress ) {
				$finished = self::get_finished_result( $cleanup_id );
				return false !== $finished ? $finished : $error;
			}

			$progress = wsacsc_validate_cleanup_progress( $progress );
			if ( false === $progress ) {
				self::delete_progress( $cleanup_id );
				self::release_job_lock( $cleanup_id );
				return $error;
			}

			$in_progress = array(
				'completed'       => false,
				'total_deleted'   => (int) ( $progress['total_deleted'] ?? 0 ),
				'in_progress'     => true,
				'total_to_delete' => (int) ( $progress['total_to_delete'] ?? 0 ),
			);

			if ( ! self::acquire_job_lock( $cleanup_id, 'ajax' === $context ) ) {
				self::schedule_background_continuation( $cleanup_id );
				$in_progress['blocked'] = true;
				return $in_progress;
			}

			$config      = self::get_chunk_config( $context );
			$max_seconds = $max_seconds > 0 ? $max_seconds : $config['max_seconds'];
			$deadline    = time() + max( 2, $max_seconds );

			$worker = WSACSC_Job_Lock::acquire_worker( $cleanup_id, max( 2, $max_seconds ) + self::WORKER_TTL_MARGIN );
			if ( '' === $worker ) {
				// Another process runs a chunk of this job right now.
				if ( 'ajax' !== $context ) {
					self::schedule_background_continuation( $cleanup_id );
				}
				$in_progress['blocked'] = true;
				return $in_progress;
			}

			// Safety net: if PHP stops this request (time limit, memory, server restart), this
			// continuation resumes the job after the worker row expires. Normally it is the
			// regular continuation after the chunk ends, or the job removes it when it completes.
			self::schedule_background_continuation( $cleanup_id, max( 2, $max_seconds ) );

			// Read the progress again: the previous worker may have saved it after the first read.
			$progress = wsacsc_validate_cleanup_progress( self::load_progress( $cleanup_id ) );
			if ( false === $progress ) {
				$finished = self::get_finished_result( $cleanup_id );
				return false !== $finished ? $finished : $error;
			}

			$progress['context']         = $context;
			$progress['total_deleted']   = (int) ( $progress['total_deleted'] ?? 0 );
			$progress['iterations']      = (int) ( $progress['iterations'] ?? 0 );
			$progress['total_to_delete'] = (int) ( $progress['total_to_delete'] ?? 0 );
			$progress['batch_size']      = max( 1, min( (int) $progress['batch_size'], $config['batch_size'] ) );
			$table                       = $progress['table'];

			while ( time() < $deadline ) {
				$started = microtime( true );
				$result  = self::execute_delete_batch(
					$table,
					$progress['where_clause'],
					$progress['where_params'],
					(int) $progress['batch_size'],
					$deadline
				);

				if ( false === $result ) {
					wsacsc_log( 'Chunk deletion failed. Error: ' . $wpdb->last_error );
					self::delete_progress( $cleanup_id );
					self::release_job_lock( $cleanup_id );
					$error['total_deleted'] = $progress['total_deleted'];
					return $error;
				}

				$elapsed                    = microtime( true ) - $started;
				$progress['total_deleted'] += $result['deleted'];
				++$progress['iterations'];

				if ( $result['deleted'] > 0 ) {
					WSACSC_Database::flush_table_size_cache();
				}

				if ( 0 === $result['selected'] ) {
					if ( 'cron' === $context ) {
						// OPTIMIZE TABLE can take longer than a chunk. Keep other workers out meanwhile.
						WSACSC_Job_Lock::refresh_worker( $worker, HOUR_IN_SECONDS );
						self::maybe_auto_optimize_table_after_scheduled_cleanup( $table );
					}

					set_transient( self::done_key( $cleanup_id ), $progress['total_deleted'], 10 * MINUTE_IN_SECONDS );
					self::delete_progress( $cleanup_id );
					self::release_job_lock( $cleanup_id );
					WSACSC_Database::flush_table_size_cache();

					return array(
						'completed'       => true,
						'total_deleted'   => $progress['total_deleted'],
						'in_progress'     => false,
						'total_to_delete' => $progress['total_to_delete'],
					);
				}

				// Adapt the batch size to the measured statement time.
				if ( $elapsed < $config['target_seconds'] / 2 && $result['selected'] >= (int) $progress['batch_size'] ) {
					$progress['batch_size'] = min( $config['batch_size'], (int) $progress['batch_size'] * 2 );
				} elseif ( $elapsed > $config['target_seconds'] * 2 ) {
					$progress['batch_size'] = max( 100, (int) ( $progress['batch_size'] / 2 ) );
				}

				self::save_progress( $cleanup_id, $progress );

				if ( $config['sleep_us'] > 0 ) {
					usleep( $config['sleep_us'] );
				}
			}

			self::save_progress( $cleanup_id, $progress );
			self::schedule_background_continuation( $cleanup_id );

			return array(
				'completed'       => false,
				'total_deleted'   => $progress['total_deleted'],
				'in_progress'     => true,
				'total_to_delete' => $progress['total_to_delete'],
			);
		} finally {
			WSACSC_Job_Lock::release_worker( $worker );
			self::restore_php_limits( $original_settings );
		}
	}

	/**
	 * Initialize progress for a new cleanup job.
	 *
	 * Counts the matching rows once, so that the progress can show "X of Y".
	 *
	 * @param string $cleanup_id   Cleanup ID.
	 * @param string $table        Table name.
	 * @param string $where_clause WHERE clause.
	 * @param array  $where_params Params.
	 * @param string $context      ajax or cron.
	 * @return array<string, mixed>
	 */
	public static function create_progress_job( string $cleanup_id, string $table, string $where_clause, array $where_params, string $context = 'ajax' ): array {
		$config = self::get_chunk_config( $context );

		$progress = array(
			'total_deleted'   => 0,
			'iterations'      => 0,
			'table'           => $table,
			'where_clause'    => $where_clause,
			'where_params'    => $where_params,
			'batch_size'      => min( $config['batch_size'], 1000 ),
			'context'         => $context,
			'start_time'      => time(),
			'total_to_delete' => 0,
		);

		$progress['total_to_delete'] = self::count_matching_rows( $progress );

		delete_transient( self::done_key( $cleanup_id ) );
		self::save_progress( $cleanup_id, $progress );

		return $progress;
	}

	/**
	 * Empty the logs table with TRUNCATE TABLE.
	 *
	 * Much faster than deleting rows and frees the disk space at once. The database user
	 * needs the DROP privilege. A short lock wait timeout keeps the site from waiting behind
	 * TRUNCATE when another transaction uses the table. The caller must hold the job lock.
	 *
	 * @return int|false Rows removed (up to the exact count limit), or false if TRUNCATE is off or failed.
	 */
	public static function truncate_logs_table() {
		global $wpdb;

		if ( ! apply_filters( 'wsacsc_clear_logs_use_truncate', true ) ) {
			return false;
		}

		$logs_table = $wpdb->prefix . 'actionscheduler_logs';
		$rows       = WSACSC_Database::count_rows_up_to( $logs_table, max( 1000, (int) apply_filters( 'wsacsc_exact_count_max_rows', 1000000 ) ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Table maintenance that no WordPress API covers.
		$old_timeout = (int) $wpdb->get_var( 'SELECT @@SESSION.lock_wait_timeout' );
		$wpdb->query( 'SET SESSION lock_wait_timeout = 5' );

		$suppress = $wpdb->suppress_errors( true );
		$result   = $wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $logs_table ) );
		$wpdb->suppress_errors( $suppress );
		$error = $wpdb->last_error;

		if ( $old_timeout > 0 ) {
			$wpdb->query( $wpdb->prepare( 'SET SESSION lock_wait_timeout = %d', $old_timeout ) );
		}
		// phpcs:enable

		if ( false === $result ) {
			wsacsc_log( 'TRUNCATE TABLE failed, deleting log entries in batches instead. Error: ' . $error );
			return false;
		}

		WSACSC_Database::flush_table_size_cache();

		return $rows;
	}

	/**
	 * Process a single batch of deletions for AJAX cleanup (legacy entry point).
	 *
	 * @param string $cleanup_id   Unique cleanup identifier.
	 * @param string $table        Table name.
	 * @param string $where_clause WHERE clause.
	 * @param array  $where_params WHERE parameters.
	 * @param int    $batch_size   Batch size (stored on job; capped by AJAX config).
	 * @return array Status array with 'completed', 'total_deleted', 'in_progress' keys.
	 */
	public static function process_ajax_batch( $cleanup_id, $table, $where_clause, $where_params = array(), $batch_size = 5000 ): array {
		$progress = self::load_progress( $cleanup_id );

		if ( false === $progress ) {
			$config = self::get_chunk_config( 'ajax' );
			$batch  = min( max( 1, (int) $batch_size ), $config['batch_size'] );
			self::create_progress_job( $cleanup_id, $table, $where_clause, $where_params, 'ajax' );
			$progress = self::load_progress( $cleanup_id );
			if ( is_array( $progress ) ) {
				$progress['batch_size'] = $batch;
				self::save_progress( $cleanup_id, $progress );
			}
		}

		return self::process_chunk( $cleanup_id, 'ajax' );
	}

	/**
	 * Run one cron retention cleanup chunk (may schedule continuation).
	 *
	 * A stored job that does not pass validation, for example a job from a version before
	 * 1.3.2, is replaced by a new job.
	 *
	 * @param string $cleanup_id   Stable cron job ID.
	 * @param string $table        Table name.
	 * @param string $where_clause WHERE clause.
	 * @param array  $where_params Params.
	 * @return int Rows deleted by the job so far.
	 */
	private static function run_cron_retention_chunk( string $cleanup_id, string $table, string $where_clause, array $where_params ): int {
		$progress = self::load_progress( $cleanup_id );

		if ( false === $progress || false === wsacsc_validate_cleanup_progress( $progress ) ) {
			self::create_progress_job( $cleanup_id, $table, $where_clause, $where_params, 'cron' );
		}

		$result = self::run_scheduled_chunks( $cleanup_id, 'cron' );

		return (int) $result['total_deleted'];
	}

	/**
	 * Raise WP-Cron memory when plugin cleanup hooks are due.
	 *
	 * @param int|string $limit Memory limit for the cron runner.
	 * @return int|string
	 */
	public static function filter_cron_memory_limit( $limit ) {
		if ( ! wp_doing_cron() ) {
			return $limit;
		}

		$ready_crons = wp_get_ready_cron_jobs();
		if ( ! is_array( $ready_crons ) ) {
			return $limit;
		}

		foreach ( $ready_crons as $cron_hooks ) {
			if ( ! is_array( $cron_hooks ) ) {
				continue;
			}
			if ( isset( $cron_hooks['wsacsc_cleanup_logs'] ) || isset( $cron_hooks['wsacsc_cleanup_actions'] ) || isset( $cron_hooks[ self::CONTINUE_HOOK ] ) ) {
				return '512M';
			}
		}

		return $limit;
	}

	/**
	 * Max remaining rows in a table before scheduled cleanup may run OPTIMIZE TABLE.
	 *
	 * @return int
	 */
	public static function get_scheduled_auto_optimize_max_rows(): int {
		$max_rows = (int) apply_filters( 'wsacsc_scheduled_auto_optimize_max_rows', 100000 );

		return max( 1000, $max_rows );
	}

	/**
	 * Seconds to wait after deletes finish before OPTIMIZE TABLE (scheduled cleanup only).
	 *
	 * @return int
	 */
	public static function get_scheduled_auto_optimize_delay_seconds(): int {
		$seconds = (int) apply_filters( 'wsacsc_scheduled_auto_optimize_delay_seconds', 5 );

		return max( 0, min( 60, $seconds ) );
	}

	/**
	 * Row count for an Action Scheduler table.
	 *
	 * @param string $table Full table name.
	 * @param int    $limit Maximum rows to count. 0 counts up to the auto-optimize limit plus 1.
	 * @return int Row count, at most the limit.
	 */
	public static function get_table_row_count( string $table, int $limit = 0 ): int {
		global $wpdb;

		$actions_table = $wpdb->prefix . 'actionscheduler_actions';
		$logs_table    = $wpdb->prefix . 'actionscheduler_logs';

		if ( ! in_array( $table, array( $actions_table, $logs_table ), true ) ) {
			return 0;
		}

		if ( $limit < 1 ) {
			$limit = self::get_scheduled_auto_optimize_max_rows() + 1;
		}

		return WSACSC_Database::count_rows_up_to( $table, $limit );
	}

	/**
	 * Run OPTIMIZE TABLE after scheduled retention cleanup when the table is small enough.
	 *
	 * Only called when a cron retention job has deleted all matching rows in this pass.
	 * Manual AJAX cleanup never auto-optimizes.
	 *
	 * @param string $table Full table name (actions or logs).
	 * @return void
	 */
	public static function maybe_auto_optimize_table_after_scheduled_cleanup( string $table ): void {
		global $wpdb;

		$actions_table = $wpdb->prefix . 'actionscheduler_actions';
		$logs_table    = $wpdb->prefix . 'actionscheduler_logs';

		if ( ! in_array( $table, array( $actions_table, $logs_table ), true ) ) {
			return;
		}

		$delay_seconds = self::get_scheduled_auto_optimize_delay_seconds();
		if ( $delay_seconds > 0 ) {
			sleep( $delay_seconds );
		}

		$max_rows  = self::get_scheduled_auto_optimize_max_rows();
		$row_count = self::get_table_row_count( $table, $max_rows + 1 );

		if ( $row_count > $max_rows ) {
			wsacsc_log( sprintf( 'Skipped auto OPTIMIZE for %s (more than %d rows).', $table, $max_rows ) );
			return;
		}

		if ( self::optimize_table( $table ) ) {
			wsacsc_log( sprintf( 'Auto-optimized %s after scheduled cleanup (%d rows).', $table, $row_count ) );
		}
	}

	/**
	 * Run OPTIMIZE TABLE on one Action Scheduler table.
	 *
	 * @param string $table Full table name (actions or logs).
	 * @return bool
	 */
	private static function optimize_table( string $table ): bool {
		global $wpdb;

		$original_settings = self::increase_php_limits();

		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Table existence must be current.
			$table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table;

			if ( ! $table_exists ) {
				wsacsc_log( sprintf( 'Table %s does not exist for optimization.', $table ) );
				return false;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Table maintenance that no WordPress API covers.
			$result = $wpdb->query( $wpdb->prepare( 'OPTIMIZE TABLE %i', $table ) );

			if ( false === $result ) {
				wsacsc_log( sprintf( 'Failed to optimize table %s. Error: %s', $table, $wpdb->last_error ) );
				return false;
			}

			return true;
		} finally {
			self::restore_php_limits( $original_settings );
		}
	}

	/**
	 * Optimize logs table.
	 *
	 * @return bool
	 */
	public static function optimize_logs_table(): bool {
		global $wpdb;

		return self::optimize_table( $wpdb->prefix . 'actionscheduler_logs' );
	}

	/**
	 * Optimize actions table.
	 *
	 * @return bool
	 */
	public static function optimize_actions_table(): bool {
		global $wpdb;

		return self::optimize_table( $wpdb->prefix . 'actionscheduler_actions' );
	}

	/**
	 * Cleanup logs (scheduled retention; chunked; auto-optimize when retention pass completes).
	 */
	public static function cleanup_logs(): void {
		global $wpdb;

		if ( ! WSACSC_Rebuild::recover() ) {
			return;
		}

		$retention_days_option = get_option( 'wsacsc_logs_retention', '30' );
		if ( '' === $retention_days_option || ! ctype_digit( (string) $retention_days_option ) ) {
			return;
		}

		if ( ! WSACSC_Database::check_tables_exist() ) {
			return;
		}

		$retention_where = wsacsc_build_logs_retention_where( (int) $retention_days_option );

		// A retention of 0 days empties the table. TRUNCATE does that at once.
		if ( '1=1' === $retention_where['where_clause'] && false === self::load_progress( 'cron_logs' ) && self::acquire_job_lock( 'cron_logs', false ) ) {
			$truncated = self::truncate_logs_table();
			self::release_job_lock( 'cron_logs' );
			if ( false !== $truncated ) {
				wsacsc_log( 'Emptied the logs table with TRUNCATE TABLE (' . $truncated . ' log entries).' );
				return;
			}
		}

		$total_deleted = self::run_cron_retention_chunk(
			'cron_logs',
			$wpdb->prefix . 'actionscheduler_logs',
			$retention_where['where_clause'],
			$retention_where['where_params']
		);

		if ( $total_deleted > 0 ) {
			wp_cache_delete( 'wsacsc_table_sizes', self::CACHE_GROUP );
			wsacsc_log( 'Cleaned up ' . $total_deleted . ' log entries (cron chunk).' );
		}
	}

	/**
	 * Cleanup actions (scheduled retention; chunked; auto-optimize when retention pass completes).
	 */
	public static function cleanup_actions(): void {
		global $wpdb;

		if ( ! WSACSC_Rebuild::recover() ) {
			return;
		}

		$retention_days_option = get_option( 'wsacsc_actions_retention', '30' );
		if ( '' === $retention_days_option || ! ctype_digit( (string) $retention_days_option ) ) {
			return;
		}
		$retention_days = absint( $retention_days_option );

		$selected_statuses_option = get_option( 'wsacsc_selected_statuses', array( 'complete', 'failed', 'canceled' ) );
		if ( ! is_array( $selected_statuses_option ) ) {
			$selected_statuses_option = array( 'complete', 'failed', 'canceled' );
		}
		$selected_statuses = array_map( 'sanitize_text_field', $selected_statuses_option );
		$selected_statuses = array_intersect( $selected_statuses, wsacsc_get_allowed_action_statuses() );

		if ( empty( $selected_statuses ) || ! WSACSC_Database::check_tables_exist() ) {
			return;
		}

		$retention_where = wsacsc_build_actions_retention_where( $selected_statuses, $retention_days );
		if ( empty( $retention_where['where_clause'] ) ) {
			return;
		}

		$total_deleted = self::run_cron_retention_chunk(
			'cron_actions',
			$wpdb->prefix . 'actionscheduler_actions',
			$retention_where['where_clause'],
			$retention_where['where_params']
		);

		if ( $total_deleted > 0 ) {
			wp_cache_delete( 'wsacsc_table_sizes', self::CACHE_GROUP );
			wsacsc_log( 'Cleaned up ' . $total_deleted . ' action entries (cron chunk).' );
		}
	}
}
