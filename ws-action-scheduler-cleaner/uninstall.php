<?php
/**
 * Uninstall script for WS Action Scheduler Cleaner
 *
 * This file is called by WordPress when the plugin is uninstalled.
 * It performs comprehensive cleanup including cron hook deletion.
 *
 * @package WS_Action_Scheduler_Cleaner
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Remove all plugin data: indexes, cron events, jobs, locks, options, and cache entries.
 *
 * The code runs in a function so that it defines no global variables.
 */
function wsacsc_uninstall(): void {
	$plugin_dir = plugin_dir_path( __FILE__ );

	foreach ( array( 'helpers.php', 'class-wsacsc-database.php', 'class-wsacsc-job-lock.php', 'class-wsacsc-rebuild.php', 'class-wsacsc-cleanup.php', 'class-wsacsc-scheduler.php' ) as $file ) {
		if ( file_exists( $plugin_dir . 'includes/' . $file ) ) {
			require_once $plugin_dir . 'includes/' . $file;
		}
	}

	// Put back the kept rows of an interrupted fast clear before anything else.
	if ( class_exists( 'WSACSC_Rebuild' ) && WSACSC_Rebuild::recover() ) {
		WSACSC_Rebuild::drop_work_tables();
	}

	if ( class_exists( 'WSACSC_Database' ) ) {
		WSACSC_Database::drop_plugin_indexes();
	}

	$hook_names = array( 'wsacsc_cleanup_logs', 'wsacsc_cleanup_actions' );

	if ( class_exists( 'WSACSC_Scheduler' ) ) {
		WSACSC_Scheduler::winningsolutions_force_clear_cron_hooks( $hook_names );
	} else {
		foreach ( $hook_names as $hook_name ) {
			wp_unschedule_hook( $hook_name );
		}
	}

	foreach ( $hook_names as $hook_name ) {
		if ( false !== wp_next_scheduled( $hook_name ) && function_exists( 'wsacsc_log' ) ) {
			wsacsc_log( sprintf( 'Warning - Hook %s still exists after cleanup attempt', $hook_name ) );
		}
	}

	wp_unschedule_hook( 'wsacsc_maintain_indexes' );

	if ( class_exists( 'WSACSC_Cleanup' ) ) {
		WSACSC_Cleanup::delete_all_jobs();
	}

	$plugin_options = array(
		'wsacsc_logs_retention',
		'wsacsc_actions_retention',
		'wsacsc_selected_statuses',
		'wsacsc_actions_schedule_interval',
		'wsacsc_logs_schedule_interval',
		'wsacsc_actions_schedule_time',
		'wsacsc_logs_schedule_time',
		'wsacsc_migration_v2_done',
		'wsacsc_db_version',
		'wsacsc_schedule_state',
		'wsacsc_schedule_lock',
		'wsacsc_schedule_revision',
	);

	foreach ( $plugin_options as $option ) {
		delete_option( $option );
	}

	wp_cache_delete( 'wsacsc_tables_exist', 'wsacsc' );
	wp_cache_delete( 'wsacsc_table_sizes', 'wsacsc' );
}

wsacsc_uninstall();
