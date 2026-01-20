<?php
/**
 * Plugin Name: Real Cron Bridge
 * Plugin URI: https://github.com/Anas-Nagati/Real-Cron-Bridge
 * Description: Replace WordPress pseudo-cron with deterministic execution via system cron
 * Version: 1.0.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: Anas Nagati
 * License: GPL v2 or later
 * Text Domain: real-cron-bridge
 */

if (!defined('ABSPATH')) {
    exit;
}

define('RCB_VERSION', '1.0.0');
define('RCB_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('RCB_PLUGIN_URL', plugin_dir_url(__FILE__));

class Real_Cron_Bridge {

    private static $instance = null;

    private $lock_manager;
    private $executor;
    private $diagnostics;
    private $http_runner;

    public static function instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        $this->load_dependencies();
        $this->init_components();
        $this->setup_hooks();
    }

    private function load_dependencies() {
        require_once RCB_PLUGIN_DIR . 'includes/class-lock-manager.php';
        require_once RCB_PLUGIN_DIR . 'includes/class-cron-executor.php';
        require_once RCB_PLUGIN_DIR . 'includes/class-diagnostics.php';
        require_once RCB_PLUGIN_DIR . 'includes/class-http-runner.php';

        if (is_admin()) {
            require_once RCB_PLUGIN_DIR . 'admin/class-admin-page.php';
        }
    }

    private function init_components() {
        $this->lock_manager = new RCB_Lock_Manager();
        $this->diagnostics = new RCB_Diagnostics();
        $this->executor = new RCB_Cron_Executor($this->lock_manager, $this->diagnostics);
        $this->http_runner = new RCB_HTTP_Runner($this->executor);

        if (is_admin()) {
            new RCB_Admin_Page($this->diagnostics);
        }
    }

    private function setup_hooks() {
        // Early HTTP endpoint check
        add_action('plugins_loaded', array($this->http_runner, 'maybe_handle_request'), 1);

        // WP-CLI command registration
        if (defined('WP_CLI') && WP_CLI) {
            $this->register_cli_command();
        }

        // Admin notices
        add_action('admin_notices', array($this, 'admin_notices'));
    }

    private function register_cli_command() {
        WP_CLI::add_command('real-cron run', array($this->executor, 'execute_via_cli'));
    }

    public function admin_notices() {
        if (!current_user_can('manage_options')) {
            return;
        }

        $wp_cron_disabled = defined('DISABLE_WP_CRON') && DISABLE_WP_CRON;

//        if (!$wp_cron_disabled) {
//            echo '<div class="notice notice-warning"><p>';
//            echo '<strong>Real Cron Bridge:</strong> WP-Cron is currently active. ';
//            echo 'External cron is not enforced. Add <code>define(\'DISABLE_WP_CRON\', true);</code> ';
//            echo 'to wp-config.php to enable real cron execution.';
//            echo '</p></div>';
//        }
    }

    public function get_executor() {
        return $this->executor;
    }

    public function get_diagnostics() {
        return $this->diagnostics;
    }
}

// Initialize plugin
function rcb_init() {
    return Real_Cron_Bridge::instance();
}

add_action('plugins_loaded', 'rcb_init');

// Activation hook
register_activation_hook(__FILE__, function() {
    // Set default options
    if (!get_option('rcb_http_enabled')) {
        update_option('rcb_http_enabled', '0');
    }
    if (!get_option('rcb_lock_ttl')) {
        update_option('rcb_lock_ttl', '60');
    }
    if (!get_option('rcb_overdue_threshold')) {
        update_option('rcb_overdue_threshold', '300');
    }
});

// Deactivation hook
register_deactivation_hook(__FILE__, function() {
    // Clear any active locks
    delete_option('rcb_cron_lock');
});