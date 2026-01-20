<?php
/**
 * Diagnostics
 * Tracks and reports cron execution status
 */

if (!defined('ABSPATH')) {
    exit;
}

class RCB_Diagnostics {

    const STATS_OPTION = 'rcb_cron_stats';
    const ERRORS_OPTION = 'rcb_cron_errors';
    const MAX_ERRORS = 10;

    /**
     * Log a cron execution
     *
     * @param bool $success Whether execution succeeded
     * @param float $duration Execution duration in seconds
     * @param int $events_run Number of events executed
     * @param string|null $error Error message if failed
     */
    public function log_execution($success, $duration = 0, $events_run = 0, $error = null) {
        $stats = $this->get_stats();
        $timestamp = time();

        if ($success) {
            $stats['last_success'] = $timestamp;
            $stats['execution_count'] = isset($stats['execution_count']) ? $stats['execution_count'] + 1 : 1;

            // Update average duration
            if (isset($stats['avg_duration'])) {
                $total_duration = $stats['avg_duration'] * ($stats['execution_count'] - 1);
                $stats['avg_duration'] = ($total_duration + $duration) / $stats['execution_count'];
            } else {
                $stats['avg_duration'] = $duration;
            }

        } else {
            $stats['last_failure'] = $timestamp;
            $stats['last_error'] = $error;

            // Log to errors array
            $this->log_error($error, $timestamp);
        }

        update_option(self::STATS_OPTION, $stats, false);

        // Also log to debug.log if enabled
        if (defined('WP_DEBUG_LOG') && WP_DEBUG_LOG && !$success) {
            error_log(sprintf(
                '[Real Cron Bridge] Execution failed: %s',
                $error
            ));
        }
    }

    /**
     * Log an error to the errors array
     *
     * @param string $error Error message
     * @param int $timestamp Error timestamp
     */
    private function log_error($error, $timestamp) {
        $errors = get_option(self::ERRORS_OPTION, array());

        // Add new error
        array_unshift($errors, array(
            'timestamp' => $timestamp,
            'message' => $error
        ));

        // Keep only recent errors
        if (count($errors) > self::MAX_ERRORS) {
            $errors = array_slice($errors, 0, self::MAX_ERRORS);
        }

        update_option(self::ERRORS_OPTION, $errors, false);
    }

    /**
     * Get execution statistics
     *
     * @return array Statistics data
     */
    public function get_stats() {
        $defaults = array(
            'last_success' => null,
            'last_failure' => null,
            'last_error' => null,
            'execution_count' => 0,
            'avg_duration' => 0,
        );

        $stats = get_option(self::STATS_OPTION, array());

        return wp_parse_args($stats, $defaults);
    }

    /**
     * Get recent errors
     *
     * @return array Array of error entries
     */
    public function get_errors() {
        return get_option(self::ERRORS_OPTION, array());
    }

    /**
     * Clear all statistics and errors
     */
    public function clear_stats() {
        delete_option(self::STATS_OPTION);
        delete_option(self::ERRORS_OPTION);
    }

    /**
     * Get formatted status summary
     *
     * @return array Status summary
     */
    public function get_status_summary() {
        $stats = $this->get_stats();

        return array(
            'last_run' => $stats['last_success'] ?
                human_time_diff($stats['last_success']) . ' ago' :
                'Never',
            'last_failure' => $stats['last_failure'] ?
                human_time_diff($stats['last_failure']) . ' ago' :
                'None',
            'total_runs' => $stats['execution_count'],
            'avg_duration' => $stats['avg_duration'] > 0 ?
                number_format($stats['avg_duration'], 2) . 's' :
                'N/A',
            'status' => $this->get_health_status(),
        );
    }

    /**
     * Determine health status based on recent activity
     *
     * @return string Health status: healthy, warning, error
     */
    private function get_health_status() {
        $stats = $this->get_stats();

        // No runs yet
        if (!$stats['last_success'] && !$stats['last_failure']) {
            return 'unknown';
        }

        // Recent failure
        if ($stats['last_failure']) {
            $time_since_failure = time() - $stats['last_failure'];
            if ($time_since_failure < 3600) {
                return 'error';
            }
        }

        // No recent success
        if ($stats['last_success']) {
            $time_since_success = time() - $stats['last_success'];
            if ($time_since_success > 3600) {
                return 'warning';
            }
        }

        return 'healthy';
    }
}