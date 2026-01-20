<?php
/**
 * Lock Manager
 * Handles concurrency control for cron execution
 */

if (!defined('ABSPATH')) {
    exit;
}

class RCB_Lock_Manager {

    const LOCK_OPTION = 'rcb_cron_lock';

    /**
     * Attempt to acquire execution lock
     *
     * @return bool True if lock acquired, false if already locked
     */
    public function acquire_lock() {
        $ttl = (int) get_option('rcb_lock_ttl', 60);
        $current_time = time();

        $lock = get_option(self::LOCK_OPTION);

        // Check if existing lock is valid
        if ($lock && is_array($lock)) {
            $expiry = isset($lock['expiry']) ? (int) $lock['expiry'] : 0;

            if ($expiry > $current_time) {
                // Lock is still valid
                return false;
            }
        }

        // Create new lock
        $new_lock = array(
            'timestamp' => $current_time,
            'expiry' => $current_time + $ttl,
            'pid' => function_exists('getmypid') ? getmypid() : null,
        );

        update_option(self::LOCK_OPTION, $new_lock, false);

        return true;
    }

    /**
     * Release the execution lock
     *
     * @return bool True if released, false otherwise
     */
    public function release_lock() {
        return delete_option(self::LOCK_OPTION);
    }

    /**
     * Check if cron is currently locked
     *
     * @return bool True if locked, false otherwise
     */
    public function is_locked() {
        $lock = get_option(self::LOCK_OPTION);

        if (!$lock || !is_array($lock)) {
            return false;
        }

        $expiry = isset($lock['expiry']) ? (int) $lock['expiry'] : 0;

        return $expiry > time();
    }

    /**
     * Get current lock information
     *
     * @return array|null Lock data or null if not locked
     */
    public function get_lock_info() {
        $lock = get_option(self::LOCK_OPTION);

        if (!$lock || !is_array($lock)) {
            return null;
        }

        $expiry = isset($lock['expiry']) ? (int) $lock['expiry'] : 0;

        if ($expiry <= time()) {
            // Lock expired
            return null;
        }

        return $lock;
    }

    /**
     * Force clear the lock (admin function)
     *
     * @return bool True if cleared
     */
    public function force_clear_lock() {
        return $this->release_lock();
    }
}