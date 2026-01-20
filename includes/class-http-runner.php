<?php
/**
 * HTTP Runner
 * Handles HTTP-based cron execution with authentication
 */

if (!defined('ABSPATH')) {
    exit;
}

class RCB_HTTP_Runner {

    const TOKEN_OPTION = 'rcb_http_token_hash';
    const QUERY_VAR = 'rcb_exec';

    private $executor;

    public function __construct($executor) {
        $this->executor = $executor;
    }

    /**
     * Check and handle HTTP cron request
     * Called early in WordPress loading process
     */
    public function maybe_handle_request() {
        // Check if HTTP runner is enabled
        if (!$this->is_enabled()) {
            return;
        }

        // Check for our query var
        if (!isset($_GET[self::QUERY_VAR])) {
            return;
        }

        // Validate token
        $provided_token = isset($_GET['token']) ? $_GET['token'] : '';

        if (!$this->validate_token($provided_token)) {
            $this->send_response(403, 'Forbidden');
            exit;
        }

        // Execute cron
        $result = $this->executor->execute();

        if (is_wp_error($result)) {
            $this->send_response(409, $result->get_error_message());
            exit;
        }

        $this->send_response(200, 'OK', $result);
        exit;
    }

    /**
     * Check if HTTP runner is enabled
     *
     * @return bool
     */
    public function is_enabled() {
        return get_option('rcb_http_enabled') === '1';
    }

    /**
     * Generate a new authentication token
     *
     * @return string The plaintext token (to be shown once)
     */
    public function generate_token() {
        // Generate cryptographically secure random token
        $token = bin2hex(random_bytes(32));

        // Hash and store
        $hash = wp_hash_password($token);
        update_option(self::TOKEN_OPTION, $hash, false);

        return $token;
    }

    /**
     * Validate provided token against stored hash
     *
     * @param string $token Token to validate
     * @return bool True if valid
     */
    private function validate_token($token) {
        if (empty($token)) {
            return false;
        }

        $stored_hash = get_option(self::TOKEN_OPTION);

        if (!$stored_hash) {
            return false;
        }

        // Constant-time comparison using WordPress function
        return wp_check_password($token, $stored_hash);
    }

    /**
     * Check if a token is configured
     *
     * @return bool
     */
    public function has_token() {
        return !empty(get_option(self::TOKEN_OPTION));
    }

    /**
     * Get the HTTP endpoint URL
     *
     * @param string|null $token Optional token to include in URL
     * @return string
     */
    public function get_endpoint_url($token = null) {
        $url = add_query_arg(
            self::QUERY_VAR,
            '1',
            home_url('/')
        );

        if ($token) {
            $url = add_query_arg('token', $token, $url);
        }

        return $url;
    }

    /**
     * Send HTTP response and exit
     *
     * @param int $status HTTP status code
     * @param string $message Response message
     * @param array|null $data Optional additional data
     */
    private function send_response($status, $message, $data = null) {
        status_header($status);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Robots-Tag: noindex');

        $response = array(
            'status' => $status,
            'message' => $message,
        );

        if ($data !== null) {
            $response['data'] = $data;
        }

        echo json_encode($response);
    }

    /**
     * Get example cron commands
     *
     * @param string|null $token Optional token for HTTP examples
     * @return array Array of example commands
     */
    public function get_example_commands($token = null) {
        $examples = array();

        // WP-CLI example (preferred)
        $examples['wpcli'] = sprintf(
            '*/5 * * * * cd %s && wp real-cron run',
            ABSPATH
        );

        // HTTP examples (if enabled and token provided)
        if ($this->is_enabled() && $token) {
            $url = $this->get_endpoint_url($token);

            $examples['curl'] = sprintf(
                '*/5 * * * * curl -s "%s" > /dev/null 2>&1',
                $url
            );

            $examples['wget'] = sprintf(
                '*/5 * * * * wget -q -O /dev/null "%s" > /dev/null 2>&1',
                $url
            );
        }

        return $examples;
    }
}