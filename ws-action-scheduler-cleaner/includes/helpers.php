<?php
/**
 * Shared helpers for WS Action Scheduler Cleaner
 *
 * @package WS_Action_Scheduler_Cleaner
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Whether plugin diagnostic messages should be written to the error log.
 *
 * @return bool
 */
function wsacsc_should_log(): bool {
	if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
		return true;
	}

	return wp_is_development_mode( 'plugin' );
}

/**
 * Write a diagnostic message to the PHP error log when logging is on.
 *
 * @param string $message Message without the plugin name prefix.
 */
function wsacsc_log( string $message ): void {
	if ( ! wsacsc_should_log() ) {
		return;
	}

	// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Diagnostic output only when WP_DEBUG or plugin development mode is on.
	error_log( 'WS Action Scheduler Cleaner: ' . $message );
}

/**
 * Set the PHP time limit when the host allows it.
 *
 * @param int $seconds Seconds. 0 means no limit.
 */
function wsacsc_set_time_limit( int $seconds ): void {
	if ( ! function_exists( 'set_time_limit' ) ) {
		return;
	}

	$disabled_functions = array_map( 'trim', explode( ',', (string) ini_get( 'disable_functions' ) ) );
	if ( in_array( 'set_time_limit', $disabled_functions, true ) ) {
		return;
	}

	set_time_limit( max( 0, $seconds ) );
}

/**
 * Cutoff in UTC for a retention period.
 *
 * The cutoff is calculated in PHP so that it does not depend on the time zone of the
 * database session, and so that it stays the same for all chunks of one job.
 *
 * @param int $retention_days Retention in days (1 to 365).
 * @return string Date and time in the format Y-m-d H:i:s (UTC).
 */
function wsacsc_get_retention_cutoff_gmt( int $retention_days ): string {
	return gmdate( 'Y-m-d H:i:s', time() - ( $retention_days * DAY_IN_SECONDS ) );
}

/**
 * Whether a value is a valid retention cutoff.
 *
 * @param mixed $value Value from stored progress data.
 * @return bool True for a UTC date in the format Y-m-d H:i:s that is not in the future and not older than 366 days.
 */
function wsacsc_is_valid_retention_cutoff( $value ): bool {
	if ( ! is_string( $value ) ) {
		return false;
	}

	$date = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $value, new DateTimeZone( 'UTC' ) );
	if ( false === $date || $date->format( 'Y-m-d H:i:s' ) !== $value ) {
		return false;
	}

	$timestamp = $date->getTimestamp();

	return $timestamp <= time() && $timestamp >= time() - ( 366 * DAY_IN_SECONDS );
}

/**
 * Action statuses allowed for cleanup operations.
 *
 * @return string[]
 */
function wsacsc_get_allowed_action_statuses(): array {
	return array( 'complete', 'failed', 'canceled' );
}

/**
 * Allowed date columns for actions retention cleanup (SQL identifier whitelist).
 *
 * @return string[]
 */
function wsacsc_get_allowed_actions_retention_date_columns(): array {
	return array( 'completed_date_gmt', 'last_attempt_gmt', 'scheduled_date_gmt' );
}

/**
 * Date column used for scheduled actions retention cleanup.
 *
 * Prefers completion/last-attempt time to match Action Scheduler's built-in cleaner.
 *
 * @return string One of completed_date_gmt, last_attempt_gmt, scheduled_date_gmt.
 */
function wsacsc_get_actions_retention_date_column(): string {
	static $cached_column = null;

	if ( null !== $cached_column ) {
		return $cached_column;
	}

	$preferred     = array( 'completed_date_gmt', 'last_attempt_gmt', 'scheduled_date_gmt' );
	$cached_column = 'scheduled_date_gmt';

	if ( ! WSACSC_Database::check_tables_exist() ) {
		return $cached_column;
	}

	global $wpdb;

	$actions_table = $wpdb->prefix . 'actionscheduler_actions';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Table structure of Action Scheduler. The result is cached in a static variable.
	$columns_result  = $wpdb->get_results( $wpdb->prepare( 'DESC %i', $actions_table ) );
	$columns         = is_array( $columns_result ) ? wp_list_pluck( $columns_result, 'Field' ) : array();
	$allowed_columns = wsacsc_get_allowed_actions_retention_date_columns();

	foreach ( $preferred as $column ) {
		if ( in_array( $column, $columns, true ) && in_array( $column, $allowed_columns, true ) ) {
			$cached_column = $column;
			break;
		}
	}

	return $cached_column;
}

/**
 * Build WHERE clause and parameters for scheduled actions retention cleanup.
 *
 * @param string[] $selected_statuses Status slugs to delete.
 * @param int      $retention_days    Retention in days (0 = all matching statuses).
 * @return array{where_clause: string, where_params: array} Empty where_clause if invalid.
 */
function wsacsc_build_actions_retention_where( array $selected_statuses, int $retention_days ): array {
	$allowed_statuses  = wsacsc_get_allowed_action_statuses();
	$selected_statuses = array_values( array_intersect( $selected_statuses, $allowed_statuses ) );

	if ( empty( $selected_statuses ) ) {
		return array(
			'where_clause' => '',
			'where_params' => array(),
		);
	}

	$placeholders = implode( ',', array_fill( 0, count( $selected_statuses ), '%s' ) );

	if ( 0 === $retention_days ) {
		return array(
			'where_clause' => 'status IN (' . $placeholders . ')',
			'where_params' => $selected_statuses,
		);
	}

	$date_column = wsacsc_get_actions_retention_date_column();

	return array(
		'where_clause' => 'status IN (' . $placeholders . ') AND `' . $date_column . '` < %s',
		'where_params' => array_merge( $selected_statuses, array( wsacsc_get_retention_cutoff_gmt( $retention_days ) ) ),
	);
}

/**
 * Build WHERE clause and parameters for scheduled logs retention cleanup.
 *
 * @param int $retention_days Retention in days (0 = all log entries).
 * @return array{where_clause: string, where_params: array}
 */
function wsacsc_build_logs_retention_where( int $retention_days ): array {
	if ( 0 === $retention_days ) {
		return array(
			'where_clause' => '1=1',
			'where_params' => array(),
		);
	}

	return array(
		'where_clause' => '`log_date_gmt` < %s',
		'where_params' => array( wsacsc_get_retention_cutoff_gmt( $retention_days ) ),
	);
}

/**
 * Validate cleanup progress payload stored in a transient.
 *
 * @param mixed $progress Progress array from transient.
 * @return array|false Sanitized progress array or false if invalid.
 */
function wsacsc_validate_cleanup_progress( $progress ) {
	global $wpdb;

	if ( ! is_array( $progress ) ) {
		return false;
	}

	$required_keys = array( 'table', 'where_clause', 'where_params', 'batch_size' );
	foreach ( $required_keys as $key ) {
		if ( ! array_key_exists( $key, $progress ) ) {
			return false;
		}
	}

	$actions_table = $wpdb->prefix . 'actionscheduler_actions';
	$logs_table    = $wpdb->prefix . 'actionscheduler_logs';
	$table         = $progress['table'];

	if ( ! in_array( $table, array( $actions_table, $logs_table ), true ) ) {
		return false;
	}

	$where_clause = $progress['where_clause'];
	if ( ! is_string( $where_clause ) ) {
		return false;
	}

	$where_params = $progress['where_params'];
	if ( ! is_array( $where_params ) ) {
		return false;
	}

	$allowed_statuses = wsacsc_get_allowed_action_statuses();

	if ( '1=1' === $where_clause ) {
		if ( $logs_table !== $table || ! empty( $where_params ) ) {
			return false;
		}
	} elseif ( '`log_date_gmt` < %s' === $where_clause ) {
		if ( $logs_table !== $table || 1 !== count( $where_params ) ) {
			return false;
		}
		if ( ! wsacsc_is_valid_retention_cutoff( $where_params[0] ) ) {
			return false;
		}
	} elseif ( preg_match( '/^status IN \((%s(?:,\s*%s)*)\)$/', $where_clause ) ) {
		if ( $actions_table !== $table ) {
			return false;
		}

		$placeholder_count = substr_count( $where_clause, '%s' );
		if ( count( $where_params ) !== $placeholder_count ) {
			return false;
		}

		foreach ( $where_params as $param ) {
			if ( ! is_string( $param ) || ! in_array( $param, $allowed_statuses, true ) ) {
				return false;
			}
		}
	} elseif ( preg_match( '/^status IN \((%s(?:,\s*%s)*)\) AND `(completed_date_gmt|last_attempt_gmt|scheduled_date_gmt)` < %s$/', $where_clause, $matches ) ) {
		if ( $actions_table !== $table ) {
			return false;
		}

		if ( ! in_array( $matches[2], wsacsc_get_allowed_actions_retention_date_columns(), true ) ) {
			return false;
		}

		$status_placeholder_count = substr_count( $matches[1], '%s' );
		if ( count( $where_params ) !== $status_placeholder_count + 1 ) {
			return false;
		}

		if ( ! wsacsc_is_valid_retention_cutoff( $where_params[ count( $where_params ) - 1 ] ) ) {
			return false;
		}

		foreach ( array_slice( $where_params, 0, -1 ) as $param ) {
			if ( ! is_string( $param ) || ! in_array( $param, $allowed_statuses, true ) ) {
				return false;
			}
		}
	} else {
		return false;
	}

	$batch_size = absint( $progress['batch_size'] );
	if ( $batch_size < 1 || $batch_size > 50000 ) {
		return false;
	}

	$progress['batch_size'] = $batch_size;

	if ( isset( $progress['total_deleted'] ) ) {
		$progress['total_deleted'] = max( 0, (int) $progress['total_deleted'] );
	}

	if ( isset( $progress['total_to_delete'] ) ) {
		$progress['total_to_delete'] = max( 0, (int) $progress['total_to_delete'] );
	}

	if ( isset( $progress['context'] ) && ! in_array( $progress['context'], array( 'ajax', 'cron' ), true ) ) {
		return false;
	}

	return $progress;
}

/**
 * Format in-progress cleanup message with rows deleted.
 *
 * @param int $total_deleted   Rows deleted so far.
 * @param int $total_to_delete Rows the job counted at its start, or 0 if unknown.
 * @return string
 */
function wsacsc_format_cleanup_progress_message( int $total_deleted, int $total_to_delete = 0 ): string {
	if ( $total_to_delete > 0 && $total_deleted < $total_to_delete ) {
		return sprintf(
			/* translators: 1: rows deleted so far, 2: rows to delete in total, 3: percentage done. */
			__( 'Clearing in progress… %1$s of %2$s rows deleted (%3$d%%).', 'ws-action-scheduler-cleaner' ),
			number_format_i18n( $total_deleted ),
			number_format_i18n( $total_to_delete ),
			(int) floor( $total_deleted / $total_to_delete * 100 )
		);
	}

	if ( $total_deleted <= 0 ) {
		return __( 'Clearing in progress...', 'ws-action-scheduler-cleaner' );
	}

	return sprintf(
		/* translators: %s: number of rows deleted so far. */
		__( 'Clearing in progress… %s rows deleted so far.', 'ws-action-scheduler-cleaner' ),
		number_format_i18n( $total_deleted )
	);
}
