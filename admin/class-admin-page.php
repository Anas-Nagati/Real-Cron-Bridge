<?php
/**
 * Admin Page
 * Settings and status interface
 */

if (!defined('ABSPATH')) {
    exit;
}

class RCB_Admin_Page {

    private $diagnostics;

    public function __construct($diagnostics) {
        $this->diagnostics = $diagnostics;

        add_action('admin_menu', array($this, 'add_menu_page'));
        add_action('admin_init', array($this, 'register_settings'));
        add_action('admin_post_rcb_regenerate_token', array($this, 'handle_regenerate_token'));
        add_action('admin_post_rcb_clear_stats', array($this, 'handle_clear_stats'));
        add_action('admin_post_rcb_force_unlock', array($this, 'handle_force_unlock'));
    }

    public function add_menu_page() {
        add_management_page(
            'Real Cron Bridge',
            'Real Cron Bridge',
            'manage_options',
            'real-cron-bridge',
            array($this, 'render_page')
        );
    }

    public function register_settings() {
        register_setting('rcb_settings', 'rcb_http_enabled');
        register_setting('rcb_settings', 'rcb_lock_ttl');
        register_setting('rcb_settings', 'rcb_overdue_threshold');
    }

    public function render_page() {
        if (!current_user_can('manage_options')) {
            return;
        }

        $plugin = Real_Cron_Bridge::instance();
        $executor = $plugin->get_executor();
        $http_runner = new RCB_HTTP_Runner($executor);
        $lock_manager = new RCB_Lock_Manager();

        $stats = $this->diagnostics->get_stats();
        $status = $this->diagnostics->get_status_summary();
        $errors = $this->diagnostics->get_errors();
        $overdue_count = $executor->get_overdue_count();
        $lock_info = $lock_manager->get_lock_info();

        ?>
        <div class="wrap">
            <h1>Real Cron Bridge</h1>

            <?php $this->render_wp_cron_status(); ?>

            <h2>Cron Status</h2>
            <table class="widefat">
                <tr>
                    <th>Last Successful Run</th>
                    <td><?php echo esc_html($status['last_run']); ?></td>
                </tr>
                <tr>
                    <th>Last Failure</th>
                    <td><?php echo esc_html($status['last_failure']); ?></td>
                </tr>
                <tr>
                    <th>Total Executions</th>
                    <td><?php echo esc_html($status['total_runs']); ?></td>
                </tr>
                <tr>
                    <th>Average Duration</th>
                    <td><?php echo esc_html($status['avg_duration']); ?></td>
                </tr>
                <tr>
                    <th>Overdue Events</th>
                    <td><?php echo esc_html($overdue_count); ?></td>
                </tr>
                <tr>
                    <th>Lock Status</th>
                    <td>
                        <?php if ($lock_info): ?>
                            <span style="color: orange;">⚠ Locked (expires in <?php
                                echo esc_html(human_time_diff($lock_info['expiry'], time()));
                                ?>)</span>
                            <form method="post" action="<?php echo admin_url('admin-post.php'); ?>" style="display: inline;">
                                <input type="hidden" name="action" value="rcb_force_unlock">
                                <?php wp_nonce_field('rcb_force_unlock'); ?>
                                <button type="submit" class="button button-small">Force Unlock</button>
                            </form>
                        <?php else: ?>
                            <span style="color: green;">✓ Unlocked</span>
                        <?php endif; ?>
                    </td>
                </tr>
                <tr>
                    <th>Health Status</th>
                    <td><?php echo $this->render_health_badge($status['status']); ?></td>
                </tr>
            </table>

            <?php if (!empty($errors)): ?>
                <h2>Recent Errors</h2>
                <table class="widefat striped">
                    <thead>
                    <tr>
                        <th>Time</th>
                        <th>Error</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($errors as $error): ?>
                        <tr>
                            <td><?php echo esc_html(human_time_diff($error['timestamp']) . ' ago'); ?></td>
                            <td><code><?php echo esc_html($error['message']); ?></code></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>

            <form method="post" action="options.php">
                <?php settings_fields('rcb_settings'); ?>

                <h2>Settings</h2>
                <table class="form-table">
                    <tr>
                        <th>Lock TTL (seconds)</th>
                        <td>
                            <input type="number" name="rcb_lock_ttl" value="<?php echo esc_attr(get_option('rcb_lock_ttl', 60)); ?>" min="30" max="300">
                            <p class="description">Maximum time a lock can be held before auto-expiring</p>
                        </td>
                    </tr>
                    <tr>
                        <th>Overdue Threshold (seconds)</th>
                        <td>
                            <input type="number" name="rcb_overdue_threshold" value="<?php echo esc_attr(get_option('rcb_overdue_threshold', 300)); ?>" min="60">
                            <p class="description">Events older than this are considered overdue</p>
                        </td>
                    </tr>
                    <tr>
                        <th>Enable HTTP Runner</th>
                        <td>
                            <label>
                                <input type="checkbox" name="rcb_http_enabled" value="1" <?php checked(get_option('rcb_http_enabled'), '1'); ?>>
                                Allow cron execution via HTTP endpoint (less secure than WP-CLI)
                            </label>
                        </td>
                    </tr>
                </table>

                <?php submit_button(); ?>
            </form>

            <?php if (get_option('rcb_http_enabled') === '1'): ?>
                <h2>HTTP Authentication</h2>
                <?php $this->render_http_token_section($http_runner); ?>
            <?php endif; ?>

            <h2>Cron Commands</h2>
            <?php $this->render_cron_commands($http_runner); ?>

            <h2>Actions</h2>
            <form method="post" action="<?php echo admin_url('admin-post.php'); ?>">
                <input type="hidden" name="action" value="rcb_clear_stats">
                <?php wp_nonce_field('rcb_clear_stats'); ?>
                <button type="submit" class="button">Clear Statistics</button>
            </form>
        </div>
        <?php
    }

    private function render_wp_cron_status() {
        $wp_cron_disabled = defined('DISABLE_WP_CRON') && DISABLE_WP_CRON;

        if ($wp_cron_disabled): ?>
            <div class="notice notice-success">
                <p><strong>✓ WP-Cron is disabled.</strong> External cron execution is required and active.</p>
            </div>
        <?php else: ?>
            <div class="notice notice-warning">
                <p><strong>⚠ WP-Cron is enabled.</strong> Real cron is not enforced. Add the following to wp-config.php:</p>
                <code>define('DISABLE_WP_CRON', true);</code>
            </div>
        <?php endif;
    }

    private function render_health_badge($status) {
        $badges = array(
            'healthy' => '<span style="color: green; font-weight: bold;">✓ Healthy</span>',
            'warning' => '<span style="color: orange; font-weight: bold;">⚠ Warning</span>',
            'error' => '<span style="color: red; font-weight: bold;">✗ Error</span>',
            'unknown' => '<span style="color: gray;">? Unknown</span>',
        );

        return isset($badges[$status]) ? $badges[$status] : $badges['unknown'];
    }

    private function render_http_token_section($http_runner) {
        if ($http_runner->has_token()): ?>
            <p>A secure token is configured. To regenerate it (this will invalidate the current token):</p>
            <form method="post" action="<?php echo admin_url('admin-post.php'); ?>">
                <input type="hidden" name="action" value="rcb_regenerate_token">
                <?php wp_nonce_field('rcb_regenerate_token'); ?>
                <button type="submit" class="button button-secondary">Regenerate Token</button>
            </form>
        <?php else: ?>
            <p><strong>No token configured.</strong> Generate one to enable HTTP execution:</p>
            <form method="post" action="<?php echo admin_url('admin-post.php'); ?>">
                <input type="hidden" name="action" value="rcb_regenerate_token">
                <?php wp_nonce_field('rcb_regenerate_token'); ?>
                <button type="submit" class="button button-primary">Generate Token</button>
            </form>
        <?php endif;
    }

    private function render_cron_commands($http_runner) {
        $token = get_transient('rcb_new_token');
        $examples = $http_runner->get_example_commands($token);

        echo '<p>Add one of these commands to your system crontab to run every 5 minutes:</p>';

        if (isset($examples['wpcli'])): ?>
            <h3>WP-CLI (Recommended)</h3>
            <pre><?php echo esc_html($examples['wpcli']); ?></pre>
        <?php endif;

        if (get_option('rcb_http_enabled') === '1'):
            if ($token): ?>
                <h3>HTTP (curl)</h3>
                <pre><?php echo esc_html($examples['curl']); ?></pre>
                <h3>HTTP (wget)</h3>
                <pre><?php echo esc_html($examples['wget']); ?></pre>
                <p><em>Note: This token will only be shown once. Save it now.</em></p>
            <?php else: ?>
                <p><em>Generate a token above to see HTTP examples.</em></p>
            <?php endif;
        endif;
    }

    public function handle_regenerate_token() {
        check_admin_referer('rcb_regenerate_token');

        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }

        $plugin = Real_Cron_Bridge::instance();
        $executor = $plugin->get_executor();
        $http_runner = new RCB_HTTP_Runner($executor);

        $token = $http_runner->generate_token();

        // Store token temporarily so we can display it once
        set_transient('rcb_new_token', $token, 300);

        wp_redirect(add_query_arg('page', 'real-cron-bridge', admin_url('tools.php')));
        exit;
    }

    public function handle_clear_stats() {
        check_admin_referer('rcb_clear_stats');

        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }

        $this->diagnostics->clear_stats();

        wp_redirect(add_query_arg('page', 'real-cron-bridge', admin_url('tools.php')));
        exit;
    }

    public function handle_force_unlock() {
        check_admin_referer('rcb_force_unlock');

        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }

        $lock_manager = new RCB_Lock_Manager();
        $lock_manager->force_clear_lock();

        wp_redirect(add_query_arg('page', 'real-cron-bridge', admin_url('tools.php')));
        exit;
    }
}