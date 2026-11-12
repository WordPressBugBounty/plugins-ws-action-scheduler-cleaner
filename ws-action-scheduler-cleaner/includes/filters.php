<?php
/**
 * Action Scheduler filters for WS Action Scheduler Cleaner
 *
 * @package WS_Action_Scheduler_Cleaner
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Initialize Action Scheduler filters
 */
function wsacsc_init_filters(): void {
	add_filter( 'action_scheduler_cleanup_batch_size', 'wsacsc_increase_cleanup_batch_size' );
	add_filter( 'action_scheduler_queue_runner_time_limit', 'wsacsc_increase_queue_runner_time_limit' );
	add_filter( 'action_scheduler_retention_period', 'wsacsc_change_retention_period' );
	add_filter( 'action_scheduler_default_cleaner_statuses', 'wsacsc_set_cleaner_statuses' );
	add_filter( 'action_scheduler_enable_failed_action_cleanup', 'wsacsc_filter_failed_action_cleanup' );
}

/**
 * Increase cleanup batch size to at least 50.
 *
 * @param int $batch_size Batch size from Action Scheduler or other code.
 * @return int
 */
function wsacsc_increase_cleanup_batch_size( $batch_size ): int {
	return max( (int) $batch_size, 50 );
}

/**
 * Increase queue runner time limit to at least 60 seconds.
 *
 * @param int $time_limit Time limit from Action Scheduler or other code.
 * @return int
 */
function wsacsc_increase_queue_runner_time_limit( $time_limit ): int {
	return max( (int) $time_limit, 60 );
}

/**
 * Check if plugin's scheduled cleanup is active
 *
 * @return bool True if plugin's scheduled cleanup is active
 */
function wsacsc_is_plugin_schedule_active(): bool {
	$actions_schedule_interval = get_option( 'wsacsc_actions_schedule_interval', '' );

	if ( ! empty( $actions_schedule_interval ) && ctype_digit( (string) $actions_schedule_interval ) ) {
		$interval = (int) $actions_schedule_interval;
		if ( $interval > 0 && $interval <= 365 ) {
			return true;
		}
	}

	return false;
}

/**
 * Retention period in seconds that keeps all actions from the Action Scheduler cleaner.
 *
 * Action Scheduler builds its cutoff with "<seconds> seconds ago". PHP_INT_MAX overflows
 * to a future date, so the cleaner deleted all finished actions in 1.3.1. 50 years stays
 * below the 32-bit integer limit and gives a cutoff before any Action Scheduler data.
 */
const WSACSC_DISABLED_RETENTION_PERIOD = 50 * YEAR_IN_SECONDS;

/**
 * Pass the actions retention period to Action Scheduler.
 *
 * When the plugin schedule is active, the Action Scheduler cleaner must delete nothing.
 * wsacsc_set_cleaner_statuses() returns an empty status list for this. Action Scheduler
 * before 3.6 has no status filter, and 3.6 to 3.9 replace an empty list with their
 * default statuses. So this function also returns a retention period that matches no action.
 *
 * @param int $default_retention_period Default retention period in seconds.
 * @return int Retention period in seconds.
 */
function wsacsc_change_retention_period( $default_retention_period ): int {
	if ( wsacsc_is_plugin_schedule_active() ) {
		return WSACSC_DISABLED_RETENTION_PERIOD;
	}

	$retention_days_option = get_option( 'wsacsc_actions_retention', '30' );
	if ( '' === $retention_days_option || ! ctype_digit( (string) $retention_days_option ) ) {
		return (int) $default_retention_period;
	}

	return absint( $retention_days_option ) * DAY_IN_SECONDS;
}

/**
 * Set cleaner statuses.
 *
 * An empty array turns off the Action Scheduler cleaner in Action Scheduler 4.0 and later.
 * Versions 3.6 to 3.9 use their default statuses instead, and earlier versions have no
 * status filter. For these, wsacsc_change_retention_period() returns a retention period
 * that matches no action.
 *
 * @param array $default_statuses Default statuses.
 * @return array
 */
function wsacsc_set_cleaner_statuses( $default_statuses ): array {
	if ( wsacsc_is_plugin_schedule_active() ) {
		return array();
	}

	$selected_statuses_option = get_option( 'wsacsc_selected_statuses', array( 'complete', 'failed', 'canceled' ) );
	if ( ! is_array( $selected_statuses_option ) ) {
		$selected_statuses_option = array( 'complete', 'failed', 'canceled' );
	}

	$selected_statuses = array_map( 'sanitize_text_field', $selected_statuses_option );
	$selected_statuses = array_intersect( $selected_statuses, wsacsc_get_allowed_action_statuses() );

	return ! empty( $selected_statuses ) ? array_values( $selected_statuses ) : (array) $default_statuses;
}

/**
 * Turn off the separate failed-action cleanup of Action Scheduler 4.0 and later
 * while the plugin schedule is active.
 *
 * @param bool $enabled Whether Action Scheduler purges failed actions.
 * @return bool
 */
function wsacsc_filter_failed_action_cleanup( $enabled ): bool {
	return wsacsc_is_plugin_schedule_active() ? false : (bool) $enabled;
}
