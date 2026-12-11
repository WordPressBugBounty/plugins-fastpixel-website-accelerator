<?php
/**
 * Backend actions dispatcher plus onboarding + object-cache AJAX handlers.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Backend_Actions')) {
    /**
     * Dispatches `fastpixel-action` GET/POST requests to the matching
     * `FASTPIXEL_Action_<name>` class (found in inc/backend/models/actions)
     * and hosts the AJAX endpoints used by the onboarding flow and the
     * object-cache test-connection button.
     *
     * Self-instantiates at require time (bottom of file). Hooks:
     *  - `admin_init` — run_action() when a fastpixel-action is present.
     *  - `wp_ajax_fastpixel_request_new_key`, `_validate_key`, `_check_domain`
     *    — onboarding AJAX endpoints, all nonced with `fastpixel-onboarding`.
     *  - `wp_ajax_fastpixel_object_cache_test_connection` — nonced with
     *    `fastpixel-object-cache-test`, calls the Redis/Memcached PHP
     *    extensions directly.
     *  - `wp_ajax_fastpixel_global_cache_check_status` — nonced with
     *    `fastpixel-global-cache`, re-syncs the Global Cache state from the
     *    dashboard and returns the re-rendered Pages-tab card.
     *
     * External HTTP: POSTs to FASTPIXEL_DASHBOARD_HOST/free-sign-up-plugin
     * (default https://dash.fastpixel.io) for free signup and GETs
     * FASTPIXEL_DOMAIN_API_HOST/read-domain/{domain} to check whether the
     * current site is already associated with an account.
     */
    class FASTPIXEL_Backend_Actions extends FASTPIXEL_Backend_Controller
    {
        /** @var string|null Sanitized fastpixel-action name from the request. */
        private $action;

        /**
         * Capture the fastpixel-action request parameter and register the
         * `admin_init` dispatcher plus the four AJAX endpoints.
         */
        public function __construct()
        {
            parent::__construct();
            //checking if any fastpixel action requested
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- wordpress page is accessed without any nonces, no data is posted.
            $this->action = isset($_REQUEST['fastpixel-action']) ? sanitize_key(wp_unslash($_REQUEST['fastpixel-action'])) : null;
            //setting action name to variable
            if ($this->action) {
                //adding action run at later time
                add_action('admin_init', [$this, 'run_action']);
            }
            
            // AJAX handlers for onboarding
            add_action('wp_ajax_fastpixel_request_new_key', [$this, 'ajax_request_new_key']);
            add_action('wp_ajax_fastpixel_validate_key', [$this, 'ajax_validate_key']);
            add_action('wp_ajax_fastpixel_check_domain', [$this, 'ajax_check_domain']);
            add_action('wp_ajax_fastpixel_object_cache_test_connection', [$this, 'ajax_object_cache_test_connection']);
            add_action('wp_ajax_fastpixel_global_cache_check_status', [$this, 'ajax_global_cache_check_status']);
        }

        /**
         * `wp_ajax_fastpixel_global_cache_check_status` handler behind the "Check status" button
         * of the Global Cache card. Requires manage_options and the `fastpixel-global-cache` nonce,
         * calls the dashboard's get-associated-domain (which stores the Global Cache state and
         * rewrites config.json) and answers with the re-rendered card.
         *
         * @return void JSON response: {html} on success, {message} on failure.
         */
        public function ajax_global_cache_check_status()
        {
            if (!$this->check_capabilities()) {
                wp_send_json_error([
                    'message' => __('You do not have sufficient permissions to do this.', 'fastpixel-website-accelerator'),
                ], 403);
                return;
            }

            $nonce = isset($_POST['nonce']) ? sanitize_text_field(wp_unslash($_POST['nonce'])) : '';
            if ($nonce === '' || !wp_verify_nonce($nonce, 'fastpixel-global-cache')) {
                wp_send_json_error([
                    'message' => __('Security check failed.', 'fastpixel-website-accelerator'),
                ], 403);
                return;
            }

            $be_functions = FASTPIXEL_Backend_Functions::get_instance();
            $data = $be_functions->get_associated_domain_data();
            if (!is_array($data)) {
                wp_send_json_error([
                    'message' => __('Couldn\'t reach the FastPixel dashboard. Please try again in a moment.', 'fastpixel-website-accelerator'),
                ], 502);
                return;
            }

            $active = FASTPIXEL_Module_Global_Cache::is_active();
            $message = $active
                ? __('Global Cache is active.', 'fastpixel-website-accelerator')
                : __('Global Cache is not set up yet.', 'fastpixel-website-accelerator');

            wp_send_json_success([
                'html' => $be_functions->get_global_cache_card_html($message, true),
            ]);
        }

        /**
         * Instantiate the matching FASTPIXEL_Action_* class, invoke its
         * do_action(), then honour the returned status: surface any error
         * as a flash notice and optionally redirect.
         *
         * @return void
         */
        public function run_action()
        {
            //generating class name
            $class_name = 'FASTPIXEL\FASTPIXEL_Action_' . $this->action;
            //checking if class exists
            if (class_exists($class_name)) {
                //creating new class instance
                $action_class = new $class_name($this->action);
                //extra check if class have do_action method
                if (method_exists($action_class, 'do_action')) {
                    //running action
                    $action_class->do_action();
                    //getting action results
                    $status = $action_class->get_status();
                    //displaying error if set
                    if ($status['error']) {
                        $this->notices->add_flash_notice($status['message'], $status['message_type']);
                    }
                    //doing redirect if set
                    if ($status['do_redirect']) {
                        $this->do_redirect($status['redirect_to']);
                    }
                }
            }
        }

        /**
         * `wp_ajax_fastpixel_request_new_key` handler: free-signup POST that
         * builds a multipart/form-data body and posts it to
         * FASTPIXEL_DASHBOARD_HOST (or https://dash.fastpixel.io by default)
         * at `/free-sign-up-plugin`. On success stores the returned API key
         * via FASTPIXEL_Api_Key, clears the "skip onboarding" timestamp and
         * returns a redirect URL to the JS caller. On failure returns a rich
         * debug payload including the raw response body.
         *
         * Nonce: `fastpixel-onboarding`. Requires the tos=1 flag.
         *
         * @return void JSON response.
         */
        public function ajax_request_new_key()
        {
            // Enable error logging for debugging
            $debug_mode = defined('FASTPIXEL_DEBUG') && FASTPIXEL_DEBUG;
            $debug_info = array();

            // check nonce
            if (!isset($_POST['nonce']) || !wp_verify_nonce(sanitize_key($_POST['nonce']), 'fastpixel-onboarding')) {
                wp_send_json_error(['message' => esc_html__('Security check failed. Please try again.', 'fastpixel-website-accelerator')]);
                return;
            }

            // get email
            $email = isset($_POST['email']) ? sanitize_email($_POST['email']) : '';
            $debug_info['received_email'] = $email;
            
            // validate email
            if (empty($email) || !is_email($email)) {
                wp_send_json_error(['message' => esc_html__('Please provide a valid e-mail address.', 'fastpixel-website-accelerator')]);
                return;
            }

            // Terms of Service
            if (!isset($_POST['tos']) || $_POST['tos'] != '1') {
                wp_send_json_error(['message' => esc_html__('You must agree to the Terms of Service and Privacy Policy.', 'fastpixel-website-accelerator')]);
                return;
            }

            // prepare multipart form data for signup
            $dashboard_host = defined('FASTPIXEL_DASHBOARD_HOST') ? FASTPIXEL_DASHBOARD_HOST : 'https://dash.fastpixel.io';
            $signup_url = $dashboard_host . '/free-sign-up-plugin';
            $debug_info['signup_url'] = $signup_url;

            // Use same boundary format as browser
            $boundary = '----WebKitFormBoundary' . wp_generate_password(16, false);
            $body = '';
            
            // Add submit field
            $body .= '--' . $boundary . "\r\n";
            $body .= 'Content-Disposition: form-data; name="submit"' . "\r\n\r\n";
            $body .= 'submit' . "\r\n";
            
            // Add agreement field
            $body .= '--' . $boundary . "\r\n";
            $body .= 'Content-Disposition: form-data; name="agreement"' . "\r\n\r\n";
            $body .= '1' . "\r\n";
            
            // Add email field
            $body .= '--' . $boundary . "\r\n";
            $body .= 'Content-Disposition: form-data; name="email"' . "\r\n\r\n";
            $body .= $email . "\r\n";
            
            $body .= '--' . $boundary . "\r\n";
            $body .= 'Content-Disposition: form-data; name="domain"' . "\r\n\r\n";
            $body .= wp_parse_url(get_site_url(), PHP_URL_HOST) . "\r\n";

            // Close boundary
            $body .= '--' . $boundary . '--' . "\r\n";

            $debug_info['form_data'] = array(
                'submit' => 'submit',
                'agreement' => '1',
                'email' => $email
            );
            $debug_info['multipart_body_length'] = strlen($body);

            // Use wp_remote_post for proper WordPress compatibility
            $response = wp_remote_post($signup_url, array(
                'headers' => array(
                    'Accept' => 'application/json',
                    'Content-Type' => 'multipart/form-data; boundary=' . $boundary,
                    'Content-Length' => strlen($body),
                    // Use same origin/referer as dashboard expects (dev.fastpixel.io)
                    'Origin' => 'https://dev.fastpixel.io',
                    'Referer' => 'https://dev.fastpixel.io/free-sign-up-plugin',
                    'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Safari/537.36'
                ),
                'body' => $body,
                'timeout' => 30,
                'sslverify' => true,
                'redirection' => 5
            ));

            // Handle wp_remote_post errors
            if (is_wp_error($response)) {
                $error_message = $response->get_error_message();
                $debug_info['wp_error'] = $error_message;
                $debug_info['wp_error_code'] = $response->get_error_code();
                
                if ($debug_mode) {
                    FASTPIXEL_Debug::log('Free signup wp_remote_post error', $error_message);
                    FASTPIXEL_Debug::log('Free signup debug info', $debug_info);
                }
                wp_send_json_error([
                    'message' => esc_html__('Connection error. Please try again later.', 'fastpixel-website-accelerator'),
                    'debug' => $debug_mode ? $debug_info : null
                ]);
                return;
            }

            $response_code = wp_remote_retrieve_response_code($response);
            $response_body = wp_remote_retrieve_body($response);
            $debug_info['response_code'] = $response_code;
            $debug_info['response_body'] = $response_body;

            // Parse response
            $response_data = json_decode($response_body, true);
            $debug_info['response_data'] = $response_data;

            // Log response for debugging
            if ($debug_mode) {
                FASTPIXEL_Debug::log('Free signup response code', $response_code);
                FASTPIXEL_Debug::log('Free signup response body', $response_body);
                FASTPIXEL_Debug::log('Free signup response data', $response_data);
                FASTPIXEL_Debug::log('Free signup full debug info', $debug_info);
            }

            // Check for new format: Status="success" and Details contains API key
            // Or old format: success=true and APIKEY contains API key
            $is_success = false;
            $api_key_value = '';
            
            if ($response_code === 200) {
                // New format from /free-sign-up-plugin
                if (isset($response_data['Status']) && $response_data['Status'] === 'success' && !empty($response_data['Details'])) {
                    $is_success = true;
                    $api_key_value = $response_data['Details'];
                }
                // Old format (for backward compatibility)
                elseif (isset($response_data['success']) && $response_data['success'] === true && !empty($response_data['APIKEY'])) {
                    $is_success = true;
                    $api_key_value = $response_data['APIKEY'];
                }
            }
            
            if ($is_success) {
                // signup successful, save API key
                $api_key = sanitize_text_field($api_key_value);
                $api_key_model = FASTPIXEL_Api_Key::get_instance();
                $api_key_model->set_key($api_key);
                $api_key_model->save_key();
                
                // Clear skip timestamp when API key is saved
                $functions = FASTPIXEL_Functions::get_instance();
                $functions->update_option('fastpixel_skip_onboarding_timestamp', 0);

                $notices = FASTPIXEL_Notices::get_instance();
                $notices->add_flash_notice(esc_html__('Account created successfully! API Key has been saved.', 'fastpixel-website-accelerator'), 'success');

                // return success with redirect URL
                $redirect_url = admin_url('admin.php?page=' . FASTPIXEL_TEXTDOMAIN . '-settings');
                wp_send_json_success([
                    'message' => esc_html__('Account created successfully! API Key has been saved.', 'fastpixel-website-accelerator'),
                    'redirect_url' => $redirect_url
                ]);
            } else {
                // signup failed - detect specific error types
                $error_message = esc_html__('Signup failed. Please try again.', 'fastpixel-website-accelerator');
                
                // Check for error message in various response formats
                if (isset($response_data['message']) && !empty($response_data['message'])) {
                    $error_message = $response_data['message'];
                } elseif (isset($response_data['error']) && !empty($response_data['error'])) {
                    $error_message = $response_data['error'];
                } elseif (isset($response_data['Status']) && $response_data['Status'] !== 'success' && !empty($response_data['Status'])) {
                    $error_message = $response_data['Status'];
                }
                
                // Check if response indicates email already exists
                $response_text = strtolower($response_body);
                $error_text = strtolower($error_message);
                $email_exists_keywords = array('already exists', 'already registered', 'email already', 'duplicate email', 'account exists', 'user exists', 'email is already');
                
                foreach ($email_exists_keywords as $keyword) {
                    if (strpos($response_text, $keyword) !== false || strpos($error_text, $keyword) !== false) {
                        $error_message = esc_html__('An account with this email address already exists. Please use a different email or log in with your existing account.', 'fastpixel-website-accelerator');
                        break;
                    }
                }
                
                // Include ALL debug info in response for troubleshooting (always, not just in debug mode)
                $error_response = [
                    'message' => $error_message,
                    'response_code' => $response_code,
                    'response_body' => $response_body,
                    'response_data' => $response_data,
                    'signup_url' => $signup_url,
                    'form_data_sent' => $debug_info['form_data'],
                    'multipart_body_preview' => substr($body, 0, 500) . '...', // First 500 chars of multipart body
                ];
                
                // Add wp_error info
                if (isset($debug_info['wp_error'])) {
                    $error_response['wp_error'] = $debug_info['wp_error'];
                    $error_response['wp_error_code'] = $debug_info['wp_error_code'];
                }
                
                if ($debug_mode) {
                    $error_response['debug_info'] = $debug_info;
                }
                
                wp_send_json_error($error_response);
            }
        }

        /**
         * `wp_ajax_fastpixel_validate_key` handler: validates an existing
         * API key against the FastPixel dashboard (delegated to
         * FASTPIXEL_Action_Validate_Key::validate_api_key()) and, on
         * success, persists it via FASTPIXEL_Api_Key + clears the skip
         * timestamp.
         *
         * Nonce: `fastpixel-onboarding`.
         *
         * @return void JSON response.
         */
        public function ajax_validate_key()
        {
            // check nonce
            if (!isset($_POST['nonce']) || !wp_verify_nonce(sanitize_key($_POST['nonce']), 'fastpixel-onboarding')) {
                wp_send_json_error(['message' => esc_html__('Security check failed. Please try again.', 'fastpixel-website-accelerator')]);
                return;
            }

            // get API key
            $api_key = isset($_POST['api_key']) ? sanitize_text_field(wp_unslash($_POST['api_key'])) : '';
            
            // Validate API key
            $validation_result = FASTPIXEL_Action_Validate_Key::validate_api_key($api_key, wp_parse_url(get_site_url(), PHP_URL_HOST));

            if (!$validation_result['valid']) {
                wp_send_json_error([
                    'message' => $validation_result['error']
                ]);
                return;
            }

            // save API key
            $api_key_model = FASTPIXEL_Api_Key::get_instance();
            $api_key_model->set_key($api_key);
            $api_key_model->save_key();
            
            // Clear skip timestamp when API key is saved
            $functions = FASTPIXEL_Functions::get_instance();
            $functions->update_option('fastpixel_skip_onboarding_timestamp', 0);

            $notices = FASTPIXEL_Notices::get_instance();
            $notices->add_flash_notice(esc_html__('API Key validated and saved successfully!', 'fastpixel-website-accelerator'), 'success');

            // return success with redirect URL
            $redirect_url = admin_url('admin.php?page=' . FASTPIXEL_TEXTDOMAIN . '-settings');
            wp_send_json_success([
                'message' => esc_html__('API Key validated and saved successfully!', 'fastpixel-website-accelerator'),
                'redirect_url' => $redirect_url,
                'user' => $validation_result['user']
            ]);
        }

        /**
         * `wp_ajax_fastpixel_check_domain` handler: asks the FastPixel
         * domain-lookup service (FASTPIXEL_DOMAIN_API_HOST/read-domain/
         * {domain}) whether the current site's domain is already tied to a
         * FastPixel account. The detected domain and target URL run through
         * the `fastpixel/onboarding/domain_check_domain` and
         * `fastpixel/onboarding/domain_check_url` filters so tests / hosts
         * can override them.
         *
         * Nonce: `fastpixel-onboarding`.
         *
         * @return void JSON response with has_account / email / status /
         *              unlimited / domain / raw.
         */
        public function ajax_check_domain()
        {
            // check nonce
            if (!isset($_POST['nonce']) || !wp_verify_nonce(sanitize_key($_POST['nonce']), 'fastpixel-onboarding')) {
                wp_send_json_error(['message' => esc_html__('Security check failed. Please try again.', 'fastpixel-website-accelerator')]);
                return;
            }

            // Determine current site domain (host only)
            $home_url = home_url();
            $parsed   = wp_parse_url($home_url);
            $domain   = isset($parsed['host']) ? $parsed['host'] : '';

            if (empty($domain)) {
                wp_send_json_error(['message' => esc_html__('Could not determine site domain.', 'fastpixel-website-accelerator')]);
                return;
            }

            /**
             * Filter the domain used for FastPixel domain association check.
             *
             * @param string $domain The detected domain.
             */
            $domain = apply_filters('fastpixel/onboarding/domain_check_domain', $domain);

            $api_url  = rtrim(FASTPIXEL_DOMAIN_API_HOST, '/') . '/read-domain/' . rawurlencode($domain);

            /**
             * Filter the API URL used for FastPixel domain association check.
             *
             * @param string $api_url The API URL.
             * @param string $domain  The domain being checked.
             */
            $api_url = apply_filters('fastpixel/onboarding/domain_check_url', $api_url, $domain);

            $response = wp_remote_get(
                $api_url,
                [
                    'timeout' => 10,
                ]
            );

            if (is_wp_error($response)) {
                wp_send_json_error([
                    'message' => esc_html__('Could not contact FastPixel domain service.', 'fastpixel-website-accelerator'),
                ]);
                return;
            }

            $code = wp_remote_retrieve_response_code($response);
            $body = wp_remote_retrieve_body($response);

            if ($code < 200 || $code >= 300 || empty($body)) {
                wp_send_json_error([
                    'message' => esc_html__('Unexpected response from FastPixel domain service.', 'fastpixel-website-accelerator'),
                ]);
                return;
            }

            $data = json_decode($body, true);

            if (!is_array($data)) {
                wp_send_json_error([
                    'message' => esc_html__('Invalid response from FastPixel domain service.', 'fastpixel-website-accelerator'),
                ]);
                return;
            }

            $has_account = isset($data['HasAccount']) ? (bool) $data['HasAccount'] : false;
            $email       = isset($data['Email']) ? sanitize_email($data['Email']) : '';
            $status      = isset($data['Status']) ? $data['Status'] : null;
            $unlimited   = isset($data['Unlimited']) ? (bool) $data['Unlimited'] : false;
            $api_domain  = isset($data['Domain']) ? sanitize_text_field($data['Domain']) : $domain;

            wp_send_json_success([
                'has_account' => $has_account,
                'email'       => $email,
                'status'      => $status,
                'unlimited'   => $unlimited,
                'domain'      => $api_domain,
                'raw'         => $data,
            ]);
        }

        /**
         * `wp_ajax_fastpixel_object_cache_test_connection` handler used by
         * the Object Cache tab. Validates capability (manage_options) and
         * the `fastpixel-object-cache-test` nonce, checks that the chosen
         * PHP extension is loaded, then routes to test_redis_connection()
         * or test_memcached_connection() and reports back with a
         * human-readable success/error message.
         *
         * @return void JSON response.
         */
        public function ajax_object_cache_test_connection()
        {
            if (!$this->check_capabilities()) {
                wp_send_json_error([
                    'message' => esc_html__('You do not have sufficient permissions to do this.', 'fastpixel-website-accelerator'),
                ], 403);
                return;
            }

            $nonce = isset($_POST['nonce']) ? sanitize_text_field(wp_unslash($_POST['nonce'])) : '';
            if ($nonce === '' || !wp_verify_nonce($nonce, 'fastpixel-object-cache-test')) {
                wp_send_json_error([
                    'message' => esc_html__('Security check failed.', 'fastpixel-website-accelerator'),
                ], 403);
                return;
            }

            $method = $this->normalize_object_cache_method(
                sanitize_text_field(wp_unslash($_POST['method'] ?? 'disabled'))
            );
            if ($method === 'disabled') {
                wp_send_json_error([
                    'message' => esc_html__('Please select Redis or Memcached before testing.', 'fastpixel-website-accelerator'),
                ], 400);
                return;
            }

            if ($method === 'redis' && !class_exists('Redis')) {
                wp_send_json_error([
                    'message' => esc_html__('Redis PHP extension is not enabled', 'fastpixel-website-accelerator'),
                ], 400);
                return;
            }
            if ($method === 'memcached' && !class_exists('Memcached')) {
                wp_send_json_error([
                    'message' => esc_html__('Memcached PHP extension is not enabled', 'fastpixel-website-accelerator'),
                ], 400);
                return;
            }

            $settings = [
                'method' => $method,
                'host' => sanitize_text_field(wp_unslash($_POST['host'] ?? '')),
                'port' => sanitize_text_field(wp_unslash($_POST['port'] ?? '')),
                'username' => sanitize_text_field(wp_unslash($_POST['username'] ?? '')),
                'password' => preg_replace('/[\x00-\x1F\x7F]/', '', wp_unslash($_POST['password'] ?? '')), //same as the object cache tab saves it
                'dbid' => intval(wp_unslash($_POST['dbid'] ?? 0)),
                'persistent' => isset($_POST['persistent']) && intval(wp_unslash($_POST['persistent'])) === 1,
            ];

            $result = $method === 'redis'
                ? $this->test_redis_connection($settings)
                : $this->test_memcached_connection($settings);

            if (!empty($result['ok'])) {
                $server_label = $method === 'memcached'
                    ? esc_html__('Memcached server', 'fastpixel-website-accelerator')
                    : esc_html__('Redis server', 'fastpixel-website-accelerator');
                wp_send_json_success([
                    'message' => sprintf(
                        esc_html__('Successfully connected to the %s.', 'fastpixel-website-accelerator'),
                        $server_label
                    ),
                ]);
                return;
            }

            wp_send_json_error([
                'message' => !empty($result['message'])
                    ? (string) $result['message']
                    : esc_html__('Connection failed.', 'fastpixel-website-accelerator'),
            ], 400);
        }

        /**
         * Open a Redis connection with the supplied settings, optionally
         * authenticate, select the requested DB and PING it. All calls are
         * `@`-suppressed so the return values drive the result.
         *
         * @param array $settings Connection settings.
         * @return array{ok:bool,message:string}
         */
        private function test_redis_connection(array $settings)
        {
            if (!class_exists('Redis')) {
                return [
                    'ok' => false,
                    'message' => esc_html__('Failed (Redis extension disabled)', 'fastpixel-website-accelerator'),
                ];
            }

            $host = $this->normalize_string($settings['host'] ?? '127.0.0.1');
            if ($host === '') {
                return [
                    'ok' => false,
                    'message' => esc_html__('Failed (Redis host is empty)', 'fastpixel-website-accelerator'),
                ];
            }

            $is_socket = $this->is_unix_socket($host);
            if ($is_socket && strpos($host, 'unix://') === 0) {
                $host = substr($host, 7);
            }
            $port = $is_socket ? 0 : $this->normalize_int($settings['port'] ?? 6379, 6379);
            $persistent = !empty($settings['persistent']);
            $username = $this->normalize_string($settings['username'] ?? '');
            $password = $this->normalize_string($settings['password'] ?? '');
            $dbid = $this->normalize_int($settings['dbid'] ?? 0, 0);
            if ($dbid < 0) {
                $dbid = 0;
            }

            $client = null;
            try {
                $client = new \Redis();
                $timeout = 1;
                $connected = $persistent
                    ? @$client->pconnect($host, $port, $timeout, 'fastpixel_oc_status_' . md5($host . '|' . $port . '|' . $dbid))
                    : @$client->connect($host, $port, $timeout);
                if (!$connected) {
                    return [
                        'ok' => false,
                        'message' => esc_html__('Failed to connect to the Redis server.', 'fastpixel-website-accelerator'),
                    ];
                }

                if ($password !== '') {
                    $auth_ok = ($username !== '')
                        ? @$client->auth([$username, $password])
                        : @$client->auth($password);
                    if (!$auth_ok) {
                        return [
                            'ok' => false,
                            'message' => esc_html__('Failed (Redis authentication failed)', 'fastpixel-website-accelerator'),
                        ];
                    }
                }

                if ($dbid >= 0 && !@$client->select($dbid)) {
                    return [
                        'ok' => false,
                        'message' => esc_html__('Failed (Redis DB selection failed)', 'fastpixel-website-accelerator'),
                    ];
                }

                $pong = @$client->ping();
                if ($pong === false) {
                    return [
                        'ok' => false,
                        'message' => esc_html__('Failed (Redis ping failed)', 'fastpixel-website-accelerator'),
                    ];
                }

                return [
                    'ok' => true,
                    'message' => esc_html__('Passed', 'fastpixel-website-accelerator'),
                ];
            } catch (\Throwable $e) {
                $exception_message = (string) $e->getMessage();
                if (
                    $exception_message !== '' &&
                    (stripos($exception_message, 'protocol error') !== false || stripos($exception_message, 'reply type byte') !== false)
                ) {
                    return [
                        'ok' => false,
                        'message' => esc_html__('Failed to connect to the Redis server.', 'fastpixel-website-accelerator'),
                    ];
                }

                return [
                    'ok' => false,
                    'message' => sprintf(esc_html__('Failed (%s)', 'fastpixel-website-accelerator'), $exception_message),
                ];
            } finally {
                if (is_object($client) && method_exists($client, 'close')) {
                    try {
                        @$client->close();
                    } catch (\Throwable $e) {
                        // ignore close errors
                    }
                }
            }
        }

        /**
         * Open a Memcached connection with the supplied settings, optionally
         * set SASL credentials, add the server and verify at least one
         * non-placeholder version string.
         *
         * @param array $settings Connection settings.
         * @return array{ok:bool,message:string}
         */
        private function test_memcached_connection(array $settings)
        {
            if (!class_exists('Memcached')) {
                return [
                    'ok' => false,
                    'message' => esc_html__('Failed (Memcached extension disabled)', 'fastpixel-website-accelerator'),
                ];
            }

            $host = $this->normalize_string($settings['host'] ?? '127.0.0.1');
            if ($host === '') {
                return [
                    'ok' => false,
                    'message' => esc_html__('Failed (Memcached host is empty)', 'fastpixel-website-accelerator'),
                ];
            }

            $is_socket = $this->is_unix_socket($host);
            if ($is_socket && strpos($host, 'unix://') === 0) {
                $host = substr($host, 7);
            }
            $port = $is_socket ? 0 : $this->normalize_int($settings['port'] ?? 11211, 11211);
            $username = $this->normalize_string($settings['username'] ?? '');
            $password = $this->normalize_string($settings['password'] ?? '');

            $client = null;
            try {
                $client = new \Memcached();
                if (defined('Memcached::OPT_CONNECT_TIMEOUT')) {
                    $client->setOption(\Memcached::OPT_CONNECT_TIMEOUT, 800);
                }
                if (defined('Memcached::OPT_RETRY_TIMEOUT')) {
                    $client->setOption(\Memcached::OPT_RETRY_TIMEOUT, 1);
                }

                if (($username !== '' || $password !== '')) {
                    if (method_exists($client, 'setSaslAuthData') && defined('Memcached::OPT_BINARY_PROTOCOL')) {
                        $client->setOption(\Memcached::OPT_BINARY_PROTOCOL, true);
                        $client->setSaslAuthData($username, $password);
                    } else {
                        return [
                            'ok' => false,
                            'message' => esc_html__('Failed (Memcached SASL not supported)', 'fastpixel-website-accelerator'),
                        ];
                    }
                }

                if (!$client->addServer($host, $port)) {
                    return [
                        'ok' => false,
                        'message' => esc_html__('Failed (Memcached addServer failed)', 'fastpixel-website-accelerator'),
                    ];
                }

                $versions = $client->getVersion();
                if (empty($versions) || !is_array($versions)) {
                    return [
                        'ok' => false,
                        'message' => esc_html__('Failed to connect to the Memcached server.', 'fastpixel-website-accelerator'),
                    ];
                }

                $version_ok = false;
                foreach ($versions as $ver) {
                    if (is_string($ver) && $ver !== '' && $ver !== '255.255.255') {
                        $version_ok = true;
                        break;
                    }
                }
                if (!$version_ok) {
                    return [
                        'ok' => false,
                        'message' => esc_html__('Failed (Memcached server not responding)', 'fastpixel-website-accelerator'),
                    ];
                }

                return [
                    'ok' => true,
                    'message' => esc_html__('Passed', 'fastpixel-website-accelerator'),
                ];
            } catch (\Throwable $e) {
                return [
                    'ok' => false,
                    'message' => sprintf(esc_html__('Failed (%s)', 'fastpixel-website-accelerator'), $e->getMessage()),
                ];
            } finally {
                if (is_object($client) && method_exists($client, 'quit')) {
                    try {
                        @$client->quit();
                    } catch (\Throwable $e) {
                        // ignore quit errors
                    }
                }
            }
        }

        /**
         * Whitelist the caching method: 'redis', 'memcached' or 'disabled'.
         *
         * @param mixed $value Raw method string.
         * @return string
         */
        private function normalize_object_cache_method($value)
        {
            $method = strtolower($this->normalize_string($value));
            if ($method === 'memcache') {
                $method = 'memcached';
            }
            if (in_array($method, ['disabled', 'none', 'off', '0', 'false'], true)) {
                $method = 'disabled';
            }
            if (!in_array($method, ['disabled', 'redis', 'memcached'], true)) {
                $method = 'disabled';
            }
            return $method;
        }

        /**
         * @param mixed $value
         * @return string Trimmed string, or '' when non-scalar.
         */
        private function normalize_string($value)
        {
            if (!is_scalar($value)) {
                return '';
            }
            return trim((string) $value);
        }

        /**
         * @param mixed $value
         * @param int   $default Fallback when the value is not numeric.
         * @return int
         */
        private function normalize_int($value, $default = 0)
        {
            if ($value === '' || $value === null) {
                return (int) $default;
            }
            if (is_numeric($value)) {
                return (int) $value;
            }
            return (int) $default;
        }

        /**
         * @param mixed $host
         * @return bool True when the host looks like a UNIX socket path.
         */
        private function is_unix_socket($host)
        {
            return is_string($host) && ($host !== '') && (strpos($host, '/') === 0 || strpos($host, 'unix://') === 0);
        }
    }
    new FASTPIXEL_Backend_Actions();
}
