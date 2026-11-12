<?php
/**
 * Activation and deactivation hooks for WS Action Scheduler Cleaner
 *
 * @package WS_Action_Scheduler_Cleaner
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class WSACSC_Activation
 */
class WSACSC_Activation {

	/**
	 * Option that stores the plugin version and the Action Scheduler schema version
	 * of the last index maintenance.
	 */
	const DB_VERSION_OPTION = 'wsacsc_db_version';

	/**
	 * Option in which Action Scheduler stores the schema version of its actions table.
	 */
	const AS_SCHEMA_OPTION = 'schema-ActionScheduler_StoreSchema';

	/**
	 * Handle plugin activation.
	 */
	public static function activate(): void {
		if ( ! WSACSC_Database::check_tables_exist() ) {
			return;
		}

		WSACSC_Database::schedule_index_maintenance();
		update_option( self::DB_VERSION_OPTION, self::get_db_version(), true );

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Hook of Action Scheduler.
		$default_retention      = apply_filters( 'action_scheduler_retention_period', 30 * DAY_IN_SECONDS );
		$default_retention_days = min( 365, max( 0, (int) ( (int) $default_retention / DAY_IN_SECONDS ) ) );

		add_option( 'wsacsc_logs_retention', $default_retention_days );
		add_option( 'wsacsc_actions_retention', $default_retention_days );
		add_option( 'wsacsc_selected_statuses', array( 'complete', 'failed', 'canceled' ) );

		add_option( 'wsacsc_actions_schedule_interval', '', '', 'no' );
		add_option( 'wsacsc_logs_schedule_interval', '', '', 'no' );
		add_option( 'wsacsc_actions_schedule_time', '', '', 'no' );
		add_option( 'wsacsc_logs_schedule_time', '', '', 'no' );

		self::migrate_existing_settings();
	}

	/**
	 * Current database version string: plugin version and Action Scheduler schema version.
	 *
	 * @return string
	 */
	private static function get_db_version(): string {
		return WSACSC_VERSION . '|' . (string) get_option( self::AS_SCHEMA_OPTION, '' );
	}

	/**
	 * Schedule the index maintenance after a plugin update or an Action Scheduler schema update.
	 *
	 * Plugin updates do not run the activation hook, so this check runs on admin_init.
	 * It reads two options and writes nothing while both versions stay the same.
	 */
	public static function maybe_upgrade(): void {
		$db_version = self::get_db_version();
		if ( get_option( self::DB_VERSION_OPTION, '' ) === $db_version ) {
			return;
		}

		if ( ! WSACSC_Database::check_tables_exist() ) {
			return;
		}

		// The job lock of versions before 1.3.2 was a transient.
		delete_transient( WSACSC_Cleanup::ACTIVE_JOB_KEY );

		WSACSC_Database::schedule_index_maintenance();
		update_option( self::DB_VERSION_OPTION, $db_version, true );
	}

	/**
	 * Handle plugin deactivation.
	 */
	public static function deactivate(): void {
		WSACSC_Rebuild::recover();
		WSACSC_Database::drop_plugin_indexes();

		$hook_names = array( 'wsacsc_cleanup_logs', 'wsacsc_cleanup_actions' );
		WSACSC_Scheduler::winningsolutions_force_clear_cron_hooks( $hook_names );
		wp_unschedule_hook( WSACSC_Database::INDEX_HOOK );
		WSACSC_Cleanup::delete_all_jobs();

		$plugin_options = array(
			'wsacsc_logs_retention',
			'wsacsc_actions_retention',
			'wsacsc_selected_statuses',
			'wsacsc_actions_schedule_interval',
			'wsacsc_logs_schedule_interval',
			'wsacsc_actions_schedule_time',
			'wsacsc_logs_schedule_time',
			'wsacsc_migration_v2_done',
			self::DB_VERSION_OPTION,
			WSACSC_Scheduler::STATE_OPTION,
			WSACSC_Scheduler::LOCK_OPTION,
			// Last: deleting the schedule options above writes a new revision.
			WSACSC_Scheduler::REVISION_OPTION,
		);

		foreach ( $plugin_options as $option ) {
			delete_option( $option );
		}

		wp_cache_delete( 'wsacsc_tables_exist', 'wsacsc' );
		wp_cache_delete( 'wsacsc_table_sizes', 'wsacsc' );
	}

	/**
	 * Backup schedule options before migration
	 *
	 * @return bool True if backup was created
	 */
	private static function backup_schedule_options(): bool {
		$options_to_backup = array(
			'wsacsc_actions_schedule_interval',
			'wsacsc_logs_schedule_interval',
			'wsacsc_actions_schedule_time',
			'wsacsc_logs_schedule_time',
			'wsacsc_actions_retention',
			'wsacsc_logs_retention',
		);

		$backup = array();
		foreach ( $options_to_backup as $option_name ) {
			$backup[ $option_name ] = get_option( $option_name, '' );
		}

		return set_transient( 'wsacsc_migration_backup', $backup, HOUR_IN_SECONDS );
	}

	/**
	 * Restore schedule options from backup
	 *
	 * @return bool True if restore was successful
	 */
	private static function restore_schedule_options(): bool {
		$backup = get_transient( 'wsacsc_migration_backup' );
		if ( false === $backup || ! is_array( $backup ) ) {
			return false;
		}

		foreach ( $backup as $option_name => $value ) {
			update_option( $option_name, $value, 'no' );
		}

		delete_transient( 'wsacsc_migration_backup' );

		return true;
	}

	/**
	 * Detect and migrate old cron hook patterns
	 *
	 * Removes entries with unknown or invalid schedules from the plugin hooks.
	 * The scheduler removes them one by one through the public cron API, under its lock.
	 */
	private static function detect_old_cron_hooks(): void {
		if ( ! class_exists( 'WSACSC_Scheduler' ) ) {
			return;
		}

		WSACSC_Scheduler::winningsolutions_cleanup_broken_hooks( array( 'wsacsc_cleanup_logs', 'wsacsc_cleanup_actions' ) );
	}

	/**
	 * Get fallback value for schedule interval
	 *
	 * @param string $option_name Option name.
	 * @return string Fallback value
	 */
	private static function get_fallback_schedule_interval( $option_name ): string {
		if ( 'wsacsc_actions_schedule_interval' === $option_name ) {
			$retention = get_option( 'wsacsc_actions_retention', '' );
			if ( ! empty( $retention ) && ctype_digit( (string) $retention ) && (int) $retention > 0 ) {
				return (string) (int) $retention;
			}
		} elseif ( 'wsacsc_logs_schedule_interval' === $option_name ) {
			$retention = get_option( 'wsacsc_logs_retention', '' );
			if ( ! empty( $retention ) && ctype_digit( (string) $retention ) && (int) $retention > 0 ) {
				return (string) (int) $retention;
			}
		}

		return '';
	}

	/**
	 * Migrate existing settings to new structure
	 */
	public static function migrate_existing_settings(): void {
		$migration_done = get_option( 'wsacsc_migration_v2_done', false );
		if ( $migration_done ) {
			return;
		}

		$backup_created = self::backup_schedule_options();

		try {
			self::detect_old_cron_hooks();

			$actions_retention = get_option( 'wsacsc_actions_retention', '' );
			$logs_retention    = get_option( 'wsacsc_logs_retention', '30' );

			$actions_schedule_interval = get_option( 'wsacsc_actions_schedule_interval', '' );
			if ( '' === $actions_schedule_interval || ! ctype_digit( (string) $actions_schedule_interval ) ) {
				$actions_schedule_interval = self::get_fallback_schedule_interval( 'wsacsc_actions_schedule_interval' );
			}

			$logs_schedule_interval = get_option( 'wsacsc_logs_schedule_interval', '' );
			if ( '' === $logs_schedule_interval || ! ctype_digit( (string) $logs_schedule_interval ) ) {
				$logs_schedule_interval = self::get_fallback_schedule_interval( 'wsacsc_logs_schedule_interval' );
			}

			if ( ! empty( $actions_schedule_interval ) && ctype_digit( (string) $actions_schedule_interval ) && (int) $actions_schedule_interval > 0 ) {
				$actions_schedule_interval_int = (int) $actions_schedule_interval;
				if ( $actions_schedule_interval_int > 0 && $actions_schedule_interval_int <= 365 ) {
					update_option( 'wsacsc_actions_schedule_interval', $actions_schedule_interval_int, 'no' );
				} else {
					update_option( 'wsacsc_actions_schedule_interval', '', 'no' );
				}
			} else {
				update_option( 'wsacsc_actions_schedule_interval', '', 'no' );
			}

			if ( ! empty( $logs_schedule_interval ) && ctype_digit( (string) $logs_schedule_interval ) && (int) $logs_schedule_interval > 0 ) {
				$logs_schedule_interval_int = (int) $logs_schedule_interval;
				if ( $logs_schedule_interval_int > 0 && $logs_schedule_interval_int <= 365 ) {
					update_option( 'wsacsc_logs_schedule_interval', $logs_schedule_interval_int, 'no' );
				} else {
					update_option( 'wsacsc_logs_schedule_interval', '', 'no' );
				}
			} else {
				update_option( 'wsacsc_logs_schedule_interval', '', 'no' );
			}

			$actions_schedule_time = get_option( 'wsacsc_actions_schedule_time', '' );
			if ( '' !== $actions_schedule_time && ! preg_match( '/^([01]?[0-9]|2[0-3]):[0-5][0-9]$/', $actions_schedule_time ) ) {
				$actions_schedule_time = '';
			}
			update_option( 'wsacsc_actions_schedule_time', $actions_schedule_time, 'no' );

			$logs_schedule_time = get_option( 'wsacsc_logs_schedule_time', '' );
			if ( '' !== $logs_schedule_time && ! preg_match( '/^([01]?[0-9]|2[0-3]):[0-5][0-9]$/', $logs_schedule_time ) ) {
				$logs_schedule_time = '';
			}
			update_option( 'wsacsc_logs_schedule_time', $logs_schedule_time, 'no' );

			// The read-back below compares with the string values from the database, so drop the
			// typed values that update_option() cached for these four non-autoloaded options.
			wp_cache_delete( 'wsacsc_actions_schedule_interval', 'options' );
			wp_cache_delete( 'wsacsc_logs_schedule_interval', 'options' );
			wp_cache_delete( 'wsacsc_actions_schedule_time', 'options' );
			wp_cache_delete( 'wsacsc_logs_schedule_time', 'options' );

			$validation_passed      = true;
			$actions_interval_check = get_option( 'wsacsc_actions_schedule_interval', '' );
			$logs_interval_check    = get_option( 'wsacsc_logs_schedule_interval', '' );

			if ( '' !== $actions_schedule_interval && $actions_interval_check !== $actions_schedule_interval ) {
				$validation_passed = false;
			}

			if ( '' !== $logs_schedule_interval && $logs_interval_check !== $logs_schedule_interval ) {
				$validation_passed = false;
			}

			if ( ! $validation_passed && $backup_created ) {
				self::restore_schedule_options();
				wsacsc_log( 'Migration validation failed, restored from backup' );
				return;
			}

			update_option( 'wsacsc_migration_v2_done', true, 'no' );

			if ( class_exists( 'WSACSC_Scheduler' ) ) {
				WSACSC_Scheduler::maybe_schedule_cleanup();
			}

			if ( $backup_created ) {
				delete_transient( 'wsacsc_migration_backup' );
			}
		} catch ( Exception $e ) {
			wsacsc_log( sprintf( 'Migration error: %s', $e->getMessage() ) );

			if ( $backup_created ) {
				self::restore_schedule_options();
			}
		}
	}
}
