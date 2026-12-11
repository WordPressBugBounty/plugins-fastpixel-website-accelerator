<?php
/**
 * FastPixel API request client.
 *
 * Wraps every outbound HTTPS call to the FastPixel service:
 * `/api/v1/enqueue` (default, invoked by {@see cache_request()} when the
 * class posts to `FASTPIXEL_API_URL`), `/api/v1/purge_all` (via
 * {@see purge_all_request()}) and `/api/v1/uninstall` (via
 * {@see feedback()}).
 *
 * Authentication uses HTTP Basic with `base64(api_key . ":")`, sent via
 * the `Authorization` header by default; when the `FASTPIXEL_USE_SK`
 * constant is truthy the encoded value is instead posted in the request
 * body as the `siteKey` field.
 *
 * @package FASTPIXEL
 */

namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Request')) {
    /**
     * FastPixel HTTP API client (singleton).
     *
     * Singleton (see {@see self::get_instance()}). Not self-instantiated;
     * callers must retrieve it via `get_instance()`. Uses `wp_remote_post`
     * for the actual transport and delegates response interpretation to
     * {@see FASTPIXEL_Response_Handler}.
     *
     * Notes:
     * - Reads the API key from the `fastpixel_api_key` option; each
     *   {@see cache_request()} refreshes it in case it was rotated
     *   (e.g. temp key promoted to real key mid-request).
     * - Retries once on an "this website is not secure" response, first
     *   flushing the object cache and sleeping `insecure_retry_delay`
     *   seconds.
     * - Multisite / `fastpixel_skip_url_match` skips the postback-domain
     *   sanity check that normally rejects requests where the reset URL
     *   host does not start with the REST callback host.
     */
    class FASTPIXEL_Request
    {
        /** @var self|null Singleton instance. */
        public static $instance;
        /** @var int Non-zero when FASTPIXEL_DEBUG has FLAG_REQUEST set; enables verbose request logging. */
        protected $debug_request = FASTPIXEL_DEBUG & FASTPIXEL_DEBUG::FLAG_REQUEST; //if enabled, request data should be logged
        /** @var bool When true, validation failures surface as admin notices. */
        protected $display_notices = false; //if enabled, admin notices should be added, TODO: check if this option is required
        /** @var FASTPIXEL_Functions */
        protected $functions; //variable to store functions class
        /** @var FASTPIXEL_Notices|null Only populated on admin requests. */
        protected $notices; //variable to store notices class
        /** @var int wp_remote_post timeout in seconds. */
        protected $connection_timeout = 5; //connection timeout variable
        /** @var int Seconds to wait before the single retry after an "insecure website" error. */
        protected $insecure_retry_delay = 3; //seconds to wait before one-time retry on insecure website error

        /** @var string Endpoint currently targeted (enqueue/purge_all/uninstall). */
        protected $api_url;
        /** @var string Raw FastPixel API key from options. */
        protected $api_key;
        /** @var string Base64 of "<api_key>:" used for HTTP Basic or as siteKey body param. */
        protected $auth_key;

        /** @var string URL to be cached / reset by the FastPixel service. */
        protected $reset_url; //url that should be cached/reset
        /** @var bool True when the request originates from a mobile visitor. */
        protected $is_mobile = false;
        /** @var array<string,mixed> Body payload for the API call. */
        protected $request_data = []; //data that is used in request
        /** @var string Purge reason for the request being sent, '' when it is not a purge. */
        protected $purge_reason = '';
        /** @var int Purges sent to the API during this PHP request. */
        protected $purge_count = 0;
        /** @var array<string,string> HTTP request headers merged into wp_remote_post args. */
        protected $headers = [
            'Content-Type' => 'application/json'
        ];


        /**
         * Loads the FASTPIXEL_Functions helper and, on admin, the notices
         * bag; then pulls the current API key from options and precomputes
         * {@see $auth_key}.
         *
         * @return void
         */
        public function __construct()
        {
            $this->functions = FASTPIXEL_Functions::get_instance(); //getting functions class
            //getting notices class only for admin
            if (is_admin()) {
                $this->notices   = FASTPIXEL_Notices::get_instance(); //getting notices class
            }
            
            //getting api key and encoding it
            $this->api_key  = $this->functions->get_option('fastpixel_api_key', ''); //api key
            // Only encode if API key exists (can be empty, temp key, or normal key)
            if (!empty($this->api_key)) {
                $this->auth_key = base64_encode($this->api_key . ":"); //encoded api key for later use
            } else {
                $this->auth_key = ''; //empty auth key if no API key
            }
        }

        /**
         * Singleton accessor.
         *
         * @return self
         */
        public static function get_instance()
        {
            if (empty(self::$instance)) {
                self::$instance = new FASTPIXEL_Request();
            }
            return self::$instance;
        }

        /**
         * Toggles emission of admin notices when validation fails.
         *
         * @param bool $display Enable/disable notices.
         * @return void
         */
        public function set_display_notices($display = false): void {
            $this->display_notices = $display;
        }

        /**
         * Builds the JSON body posted to `/api/v1/enqueue`.
         *
         * Assembles the postback URL, encoding preference, per-module
         * settings (scripts, styles, images, fonts), mobile flag,
         * two-phase-loading toggle, custom CSS, vary-cache configuration
         * and the plugin version.
         *
         * `enableTwoPhaseLoading` is always true (6009f0d): the feature is
         * experimental and has no visible setting, so the registered but
         * hidden `fastpixel_css_two_phase_loading` option is deliberately
         * NOT read here anymore (this supersedes the FP#10 fix).
         *
         * @return void
         */
        protected function prepare_request_params(): void {
            $this->request_data = [
                'url'         => $this->reset_url,
                'postbackUrl' => $this->functions->get_rest_callback_url(),
                'settings'    => [
                    'modules' => []
                ]
            ];
            if (function_exists('gzdecode')) {
                $this->request_data['acceptEncoding'] = 'gzip';
            }
            //getting javascript settings
            if (class_exists('FASTPIXEL\FASTPIXEL_Settings_Javascript')) {
                $script_settings = FASTPIXEL_Settings_Javascript::get_instance();
                $this->request_data['settings']['modules']['ScriptRewrite'] = $script_settings->get_module_settings();
                $this->request_data['settings']['modules']['StyleRewrite'] = $script_settings->get_style_module_settings();
            }
            //gettting images settings
            if (class_exists('FASTPIXEL\FASTPIXEL_Settings_Images')) {
                $images_settings = FASTPIXEL_Settings_Images::get_instance();
                $this->request_data['settings'] = array_merge($this->request_data['settings'], $images_settings->get_settings());
                $this->request_data['settings']['modules']['ImageRewrite'] = $images_settings->get_module_settings();
            }
            //getting fonts settings
            if (class_exists('FASTPIXEL\FASTPIXEL_Settings_Fonts')) {
                $fonts_settings = FASTPIXEL_Settings_Fonts::get_instance();
                $this->request_data['settings']['modules']['ReducedFonts'] = $fonts_settings->get_module_settings();
            }
            if ($this->functions->has_mobile_cache_configuration()) {
                $this->request_data['settings']['IsMobile'] = $this->is_mobile;
            }
            $custom_css = $this->functions->get_option('fastpixel_custom_css', '');
            // experimental and always on, there is no setting for it
            $this->request_data['settings']['enableTwoPhaseLoading'] = true;
            $this->request_data['settings']['customCSS'] = (string)$custom_css;
            $vary_cache_enabled = (bool) $this->functions->get_option('fastpixel_vary_cache', false);
            if ($vary_cache_enabled) {
                if (is_admin()) {
                    $vary_cache_cookies = $this->functions->get_empty_vary_cache_cookies();
                    $vary_cache_key = $this->functions->has_vary_cache_configuration()
                        ? $this->functions->build_vary_cache_key($vary_cache_cookies)
                        : '';
                } else {
                    $vary_cache_cookies = $this->functions->get_current_vary_cache_cookies(true);
                    $vary_cache_key = $this->functions->get_current_vary_cache_key();
                }
                $this->request_data['settings']['VaryCache'] = [
                    'cookies' => (object) $vary_cache_cookies,
                    'varyKey' => $vary_cache_key
                ];
            }

            //adding plugin version to all requests
            if (defined('FASTPIXEL_VERSION')) {
                $this->request_data['plugin_version'] = FASTPIXEL_VERSION;
            }
        }

        /**
         * Posts an enqueue request to `FASTPIXEL_API_URL` asking the
         * FastPixel service to (re)generate the cache for `$url`.
         *
         * The `$is_mobile` flag is explicit rather than sniffed because
         * admin and cron contexts have no visitor user agent to inspect.
         *
         * @param string|null           $url       Absolute URL to cache/reset.
         * @param array<string,string>  $headers   Extra request headers merged with defaults.
         * @param bool                  $is_mobile Whether the request should be treated as mobile.
         * @return bool True on a validated 200 API response; false otherwise.
         */
        //$is_mobile is passed in because admin and cron calls have no visitor user agent
        public function cache_request($url = null, $headers = [], $is_mobile = false): bool
        {
            FASTPIXEL_Debug::log('[REQUEST] cache_request: called with URL', $url);
            $this->is_mobile = (bool) $is_mobile;
            if (!empty($url) && filter_var($url, FILTER_VALIDATE_URL)) {
                $this->reset_url = $url;
            } else {
                FASTPIXEL_Debug::log('[REQUEST] cache_request: URL validation FAILED', $url);
                if ($this->display_notices) {
                    $this->notices->add_flash_notice('Url is empty', 'error');
                }
                return false;
            }
            // Refresh API key from DB in case it was updated (de ex: temp key generated)
            $this->api_key = $this->functions->get_option('fastpixel_api_key', '');
            FASTPIXEL_Debug::log('[REQUEST] cache_request: reloaded api_key', $this->api_key ? 'present (' . substr($this->api_key, 0, 10) . '...)' : 'EMPTY');
            if (!empty($this->api_key)) {
                $this->auth_key = base64_encode($this->api_key . ":");
            } else {
                $this->auth_key = '';
            }
            
            $this->api_url = FASTPIXEL_API_URL;
            if (!$this->validate()) {//initial validation
                FASTPIXEL_Debug::log('[REQUEST] cache_request: validate() FAILED');
                return false;
            }
            FASTPIXEL_Debug::log('[REQUEST] cache_request: validate() PASSED, proceeding with request');
            if (!empty($headers)) {
                $this->headers = array_merge($this->headers, $headers);
            }
            $this->prepare_request_params(); //preparing request data
            FASTPIXEL_Debug::log('[REQUEST] cache_request: calling do_request()');
            $result = $this->do_request();
            FASTPIXEL_Debug::log('[REQUEST] cache_request: do_request() returned', $result ? 'SUCCESS' : 'FAILED');
            return $result;
        }

        /**
         * Sends a low-cost enqueue request tagged
         * `X-FastPixel-Pageviews-Probe: 1` against the network/home URL
         * so the response handler can update the free-limit-reached flag
         * without doing any real work.
         *
         * @return bool True on a 200 queued response.
         */
        public function probe_pageviews_status(): bool
        {
            $probe_url = is_multisite() ? network_home_url('/') : home_url('/');
            FASTPIXEL_Debug::log('[REQUEST] probe_pageviews_status: probing URL', $probe_url);

            return $this->cache_request($probe_url, [
                'X-FastPixel-Pageviews-Probe' => '1',
            ]);
        }

        /**
         * Posts a purge-all request to `<FASTPIXEL_API_HOST>/api/v1/purge_all`
         * using the network/home URL as the site identifier. The payload is
         * rebuilt with only the url (FP#11 fix), so no data
         * from a prior request on the singleton can leak in. Bypasses
         * {@see validate()} and posts through {@see do_request()} directly.
         * Sends X-FastPixel-Purge-Reason (see get_purge_reason()).
         *
         * @return bool True on success.
         */
        public function purge_all_request(): bool
        {
            $this->api_url = FASTPIXEL_API_HOST . '/api/v1/purge_all';
            // the site url is what we purge, and do_request() reports the outcome against it
            $this->reset_url = is_multisite() ? network_home_url() : home_url();
            // only the url: the endpoint rejects the enqueue fields with a 400
            $this->request_data = ['url' => $this->reset_url];
            $this->purge_reason = $this->get_purge_reason();
            $result = $this->do_request();
            $this->purge_reason = '';
            return $result;
        }

        /**
         * cache_request() for a purged page, sending why it was purged in X-FastPixel-Purge-Reason.
         * Pass $reason from get_purge_reason() when re-caching many URLs at once; null computes it.
         *
         * @param string               $url       Absolute URL to re-cache.
         * @param string|null          $reason    Purge reason, null to compute it here.
         * @param array<string,string> $headers   Extra request headers, as for cache_request().
         * @param bool                 $is_mobile As for cache_request().
         * @return bool
         */
        public function purge_with_reason_request($url, $reason = null, $headers = [], $is_mobile = false): bool
        {
            $this->purge_reason = $reason === null ? $this->get_purge_reason() : (string) $reason;
            $result = $this->cache_request($url, $headers, $is_mobile);
            $this->purge_reason = '';
            return $result;
        }

        /**
         * Where the current purge came from: source, user, request action and path first, then
         * third-party plugins/themes in the call stack, the outermost FastPixel calls and the running
         * hooks. do_request() numbers it and cuts it to 256 characters, so the long chains go last.
         *
         * @return string
         */
        public function get_purge_reason(): string
        {
            global $wp_current_filter;
            $action = isset($_REQUEST['action']) && is_string($_REQUEST['action']) ? sanitize_key($_REQUEST['action']) : '';
            if (defined('WP_CLI') && WP_CLI) {
                $from = 'cli';
            } elseif (wp_doing_cron()) {
                $from = 'cron';
            } elseif (defined('REST_REQUEST') && REST_REQUEST) {
                $from = 'rest';
            } elseif (isset($_REQUEST['fastpixel-action']) || strpos($action, 'fastpixel') !== false) {
                $from = 'manual';
            } elseif (is_admin()) {
                $from = 'admin';
            } else {
                $from = 'front';
            }
            $by = [];
            $via = [];
            foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
                if (!empty($frame['file']) && preg_match('#/(?:plugins|mu-plugins|themes)/([^/]+)#', wp_normalize_path($frame['file']), $matches) && $matches[1] !== basename(FASTPIXEL_PLUGIN_DIR)) {
                    $by[] = $matches[1];
                }
                if (!empty($frame['class']) && strpos($frame['class'], 'FASTPIXEL\\FASTPIXEL_') === 0 && $frame['class'] !== __CLASS__ && strpos($frame['function'], '{closure}') === false) {
                    $via[] = str_replace('FASTPIXEL\\FASTPIXEL_', '', $frame['class']) . '::' . $frame['function'];
                }
            }
            $uri = isset($_SERVER['REQUEST_URI']) ? (string) strtok($_SERVER['REQUEST_URI'], '?') : '';
            $parts = [
                'from'   => $from,
                'user'   => get_current_user_id(),
                'action' => $action,
                'uri'    => substr($uri, 0, 128),
                'by'     => implode(',', array_unique($by)),
                'via'    => implode('>', array_slice(array_unique(array_reverse($via)), 0, 2)),
                'hook'   => implode('>', array_unique((array) $wp_current_filter)),
            ];
            $reason = [];
            foreach (array_filter($parts) as $key => $value) {
                $reason[] = $key . '=' . $value;
            }
            return implode(';', $reason);
        }


        /**
         * Executes the currently prepared HTTP POST against
         * {@see $api_url} using `wp_remote_post`.
         *
         * Sets HTTP Basic auth via the `Authorization` header unless the
         * `FASTPIXEL_USE_SK` constant is truthy, in which case the encoded
         * auth key is inserted into the request body as `siteKey`. On a
         * decoded "this website is not secure" response the method flushes
         * the WP object cache, sleeps `insecure_retry_delay` seconds and
         * retries once with `$allow_retry = false`.
         *
         * Success is defined by
         * {@see FASTPIXEL_Response_Handler::handle_default_api_response()}.
         *
         * @param bool $allow_retry False to disable the insecure-website retry.
         * @return bool
         */
        protected function do_request(bool $allow_retry = true): bool
        {
            //first we need to check for default wordpress CURL wrapper function and use it (required by CODEX)
            if (function_exists('wp_remote_post')) {
                FASTPIXEL_Debug::log('Sending request to FastPixel API', $this->api_url);
                if ($this->debug_request) {
                    FASTPIXEL_Debug::log('REQUEST Class: Starting request using wp_remote_post, $api_url', $this->api_url);
                }
                $args = array(
                    'timeout'     => $this->connection_timeout,
                    'sslverify'   => false,
                    'data_format' => 'body',
                    'headers'     => $this->headers,
                    'body'        => '', //initial body
                );
                if (defined('FASTPIXEL_USE_SK') && FASTPIXEL_USE_SK === true) {
                    if ($this->debug_request) {
                        FASTPIXEL_Debug::log('REQUEST Class: Using SiteKey');
                    }
                    $this->request_data['siteKey'] = $this->auth_key; //using post param
                } else {
                    $args['headers']['Authorization'] = 'Basic ' . $this->auth_key; //using default authentication method
                }
                if ($this->purge_reason !== '') {
                    //numbered per purge sent in this request, header safe: printable ascii only
                    $this->purge_count++;
                    $args['headers']['X-FastPixel-Purge-Reason'] = substr(preg_replace('/[^\x20-\x7E]/', '', 'n=' . $this->purge_count . ';' . $this->purge_reason), 0, 256);
                }
                $args['body'] = wp_json_encode($this->request_data); //adding body after adding siteKey
                if ($this->debug_request) {
                    FASTPIXEL_Debug::log('REQUEST Class: Request Params', $args);
                }
                $response = wp_remote_post($this->api_url, $args);
                // $response = ['response' => ['status' => 'OK']];
                if (is_wp_error($response)) {
                    if ($this->debug_request) {
                        FASTPIXEL_Debug::log('REQUEST Class: Response Error ', $response);
                    }
                    return false;
                }
                if ($allow_retry && $this->should_retry_after_insecure_website_error($response)) {
                    if ($this->debug_request) {
                        FASTPIXEL_Debug::log('REQUEST Class: Received "this website is not secure", flushing object cache and retrying once');
                    }
                    if (function_exists('wp_cache_flush')) {
                        wp_cache_flush();
                    }
                    if ($this->insecure_retry_delay > 0) {
                        sleep((int) $this->insecure_retry_delay);
                    }
                    return $this->do_request(false);
                }
                if ($this->debug_request) {
                    FASTPIXEL_Debug::log('REQUEST Class: Response', $response['response']);
                }
                //validating server response
                if (class_exists('FASTPIXEL\FASTPIXEL_Response_Handler')) { //checking for response handler class
                    $response_handler = FASTPIXEL_Response_Handler::get_instance();
                    if (!$response_handler->handle_default_api_response($response['response']['code'], $response['body'], $this->reset_url)) { 
                        return false;
                    }
                } else {
                    return false; //returning false if class not exists
                }
                return true;
            } else {
                if ($this->debug_request) {
                    FASTPIXEL_Debug::log('REQUEST Class: Error, wp_remote_post is not available', function_exists('wp_remote_post'));
                }
            }
            return false;
        }

        /**
         * Inspects a `wp_remote_post` response and returns true when the
         * body (raw or JSON-decoded across common fields) contains the
         * phrase "this website is not secure" (case-insensitive).
         *
         * @param mixed $response Raw wp_remote_post response.
         * @return bool
         */
        protected function should_retry_after_insecure_website_error($response): bool
        {
            if (!is_array($response)) {
                return false;
            }
            $response_body = isset($response['body']) && is_string($response['body']) ? $response['body'] : '';
            if ($response_body === '') {
                return false;
            }
            $messages = [$response_body];
            $decoded_body = json_decode($response_body, true);
            if (is_array($decoded_body)) {
                foreach (['error', 'message', 'body_response', 'Status'] as $key) {
                    if (!empty($decoded_body[$key]) && is_string($decoded_body[$key])) {
                        $messages[] = $decoded_body[$key];
                    }
                }
                if (!empty($decoded_body['errors']) && is_array($decoded_body['errors'])) {
                    foreach ($decoded_body['errors'] as $error_item) {
                        if (is_string($error_item) && !empty($error_item)) {
                            $messages[] = $error_item;
                        }
                    }
                }
            }
            $combined_message = strtolower(implode(' ', $messages));
            return strpos($combined_message, 'this website is not secure') !== false;
        }

        /**
         * Pre-flight checks that guard {@see cache_request()} before it
         * hands off to {@see do_request()}. Verifies:
         * - {@see $api_url} is populated;
         * - {@see $api_key} is populated (recomputing {@see $auth_key}
         *   when a race left it empty);
         * - {@see $reset_url} looks like a http(s) URL that is not a bare
         *   IPv4 host;
         * - a REST postback URL is available;
         * - unless `fastpixel_skip_url_match` is set or the site is a
         *   multisite, the reset URL host is a prefix of the REST
         *   callback host (so postbacks can reach the site).
         *
         * @return bool True when every check passes.
         */
        protected function validate(): bool
        {
            //validating if API url is present
            if (empty($this->api_url)) {
                if ($this->display_notices) {
                    $this->notices->add_flash_notice(__('FASTPIXEL_API_URL is not defined or is empty', 'fastpixel-website-accelerator'), 'error');
                }
                if ($this->debug_request) {
                    FASTPIXEL_DEBUG::log('REQUEST Class: Error, FASTPIXEL_API_URL is not defined or is empty');
                }
                return false;
            }
            if ($this->debug_request) {
                FASTPIXEL_DEBUG::log('REQUEST Class: $api_url', $this->api_url);
            }
            //validating if API key is present
            if (empty($this->api_key)) {
                if ($this->display_notices) {
                    $this->notices->add_flash_notice(__('Empty API KEY', 'fastpixel-website-accelerator'), 'error');
                }
                if ($this->debug_request) {
                    FASTPIXEL_DEBUG::log('REQUEST Class: Error, Empty API KEY ', $this->api_key);
                }
                return false;
            }
            
            // Ensure auth_key is set if api_key exists
            if (empty($this->auth_key) && !empty($this->api_key)) {
                $this->auth_key = base64_encode($this->api_key . ":");
            }
            //validating if reset_url have http or https
            if (empty($this->reset_url) || preg_match('/https?:\/\/\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}/i', $this->reset_url)) {
                if ($this->display_notices) {
                    $this->notices->add_flash_notice(__('Bad Reset Url', 'fastpixel-website-accelerator'), 'error');
                }
                if ($this->debug_request) {
                    FASTPIXEL_DEBUG::log('REQUEST Class: Error, Bad Reset Url', $this->reset_url);
                }
                return false;
            } 
            // else {
            //     if (!preg_match('/http/i', $this->reset_url)) {
            //         $this->reset_url = (is_ssl() ? 'https://' : 'http://') . $this->reset_url;
            //     }
            // }
            $callback_url = $this->functions->get_rest_callback_url();
            //validating if postback url(rest api) is defined
            if ($callback_url === '') {
                if ($this->display_notices) {
                    $this->notices->add_flash_notice(__('FASTPIXEL_REST_URL is not defined or is empty', 'fastpixel-website-accelerator'), 'error');
                }
                if ($this->debug_request) {
                    FASTPIXEL_DEBUG::log('REQUEST Class: Error, REST callback URL is empty');
                }
                return false;
            }

            //checking if wpml is installed and url format is different domain
            if ($this->functions->get_option('fastpixel_skip_url_match', false) || (function_exists('is_multisite') && is_multisite())) {
                if ($this->debug_request) {
                    FASTPIXEL_DEBUG::log('REQUEST Class: fastpixel_skip_url_match is set, skipping url match');
                }
                return true; 
            }

            //comparing reset url domain with rest domain
            $compare_reset_url_domain = wp_parse_url($this->reset_url, PHP_URL_HOST);
            $compare_rest_url_domain = wp_parse_url($callback_url, PHP_URL_HOST);
            if (!preg_match('/^' . $compare_rest_url_domain . '/i', $compare_reset_url_domain)) {
                if ($this->display_notices) {
                    $this->notices->add_flash_notice('Request url domain don\'t match postback domain, request stopped', 'error');
                }
                if ($this->debug_request) {
                    FASTPIXEL_DEBUG::log('REQUEST Class: Error, $reset_url not match REST callback URL, request stopped');
                    FASTPIXEL_DEBUG::log('REQUEST Class: Error, ' . var_export($compare_rest_url_domain, true) . ', ' . var_export($compare_reset_url_domain, true), ', ' . var_export($callback_url, true));
                }
                return false;
            }

            return true;
        }

        /**
         * Posts uninstall feedback to `<FASTPIXEL_API_HOST>/api/v1/uninstall`.
         *
         * When `$request_data['anonymous']` is explicitly `false`, includes
         * the admin user's email and name (or falls back to
         * `admin_email` alone if the user cannot be resolved).
         *
         * @param array<string,mixed> $request_data Feedback payload with
         *                                          `reason`, `details` and
         *                                          optional `anonymous`.
         * @return bool True on success.
         */
        public function feedback($request_data): bool
        {
            $this->api_url = FASTPIXEL_API_HOST . '/api/v1/uninstall';
            $this->request_data = [
                'site'   => get_home_url(),
                'reason' => isset($request_data['reason']) && !empty($request_data['reason']) ? $request_data['reason'] : '',
                'details' => isset($request_data['details']) && !empty($request_data['details']) ? $request_data['details'] : '',
            ];
            if (isset($request_data['anonymous']) && is_bool($request_data['anonymous']) && $request_data['anonymous'] == false) {
                $admin = get_user_by('email', get_bloginfo('admin_email'));
                if (is_a($admin, 'WP_User')) {
                    $this->request_data['data']['user']['email'] = $admin->user_email;
                    $this->request_data['data']['user']['first_name'] = $admin->first_name;
                    $this->request_data['data']['user']['last_name'] = $admin->last_name;
                } else {
                    $this->request_data['data']['user']['email'] = get_bloginfo('admin_email');
                }
            }
            return $this->do_request();
        }

    }
}
