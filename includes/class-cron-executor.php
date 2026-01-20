<?php
/**
 * Cron Executor
 * Handles the actual execution of WordPress cron events
 */

if (!defined('ABSPATH')) {
    exit;
}

class RCB_Cron_Executor {

    private $lock_manager;
    private $diagnostics;

    public function __construct($lock_manager, $diagnostics) {
        $this->lock_manager = $lock_manager;
        $this->diagnostics = $diagnostics;
    }

    /**
     * Execute cron via WP-CLI
     *
     * @param array $args Command arguments
     * @param array $assoc_args Command flags
     */
    public function execute_via_cli($args = array(), $assoc_args = array()) {
        if (!defined('WP_CLI') || !WP_CLI) {
            return;
        }

        $result = $this->execute();

        if (is_wp_error($result)) {
            WP_CLI::error($result->get_error_message());
        } else {
            WP_CLI::success(sprintf(
                'Cron executed successfully. Ran %d event(s) in %.2f seconds.',
                $result['events_run'],
                $result['duration']
            ));
        }
    }

    /**
     * Execute cron programmatically
     *
     * @return array|WP_Error Result data or error
     */
    public function execute() {
        // Check if already locked
        if ($this->lock_manager->is_locked()) {
            return new WP_Error(
                'cron_locked',
                'Cron execution is already in progress.'
            );
        }

        // Acquire lock
        if (!$this->lock_manager->acquire_lock()) {
            return new WP_Error(
                'lock_failed',
                'Failed to acquire execution lock.'
            );
        }

        $start_time = microtime(true);
        $events_run = 0;
        $error = null;

        try {
            // Set WordPress cron constant
            if (!defined('DOING_CRON')) {
                define('DOING_CRON', true);
            }

            // Check if there are any due events
            $crons = _get_cron_array();

            if (empty($crons)) {
                $this->lock_manager->release_lock();
                return array(
                    'events_run' => 0,
                    'duration' => microtime(true) - $start_time,
                    'message' => 'No events due'
                );
            }

            // Count due events
            $current_time = time();
            foreach ($crons as $timestamp => $cronhooks) {
                if ($timestamp > $current_time) {
                    break;
                }
                $events_run += count($cronhooks);
            }

            // Execute WordPress cron
            // This will process all due events
            spawn_cron();

            // Alternative if spawn_cron is disabled or doesn't work
            // We can call wp_cron() directly, but it's a private function
            // So we trigger it via do_action
            do_action('wp_cron');

            $duration = microtime(true) - $start_time;

            // Log success
            $this->diagnostics->log_execution(true, $duration, $events_run);

        } catch (Exception $e) {
            $error = $e->getMessage();
            $this->diagnostics->log_execution(false, 0, 0, $error);
        } catch (Error $e) {
            $error = $e->getMessage();
            $this->diagnostics->log_execution(false, 0, 0, $error);
        }

        // Always release lock
        $this->lock_manager->release_lock();

        if ($error) {
            return new WP_Error('execution_failed', $error);
        }

        return array(
            'events_run' => $events_run,
            'duration' => $duration,
            'message' => 'Success'
        );
    }

    /**
     * Check if there are overdue events
     *
     * @return int Number of overdue events
     */
    public function get_overdue_count() {
        $threshold = (int) get_option('rcb_overdue_threshold', 300);
        $crons = _get_cron_array();

        if (empty($crons)) {
            return 0;
        }

        $overdue_count = 0;
        $cutoff_time = time() - $threshold;

        foreach ($crons as $timestamp => $cronhooks) {
            if ($timestamp < $cutoff_time) {
                $overdue_count += count($cronhooks);
            }
        }

        return $overdue_count;
    }
}