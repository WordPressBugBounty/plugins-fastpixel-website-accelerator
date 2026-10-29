<?php
/**
 * FastPixel REST API endpoints consumed by the FastPixel optimization worker.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

use WP_REST_Request;
use WP_REST_Response;
use WP_Error;
use Exception;
use phpseclib3\Crypt\RSA;
use phpseclib3\Crypt\PublicKeyLoader;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Rest_Api')) {
    /**
     * Registers /fastpixel-website-accelerator/v1/{update,version,gzip,diag,stats,stats/reset}
     * REST routes and processes optimizer callbacks that ship the cached HTML/headers/CSS.
     *
     * Singleton (self-instantiates at the bottom of the file). Only required during
     * rest_api_init because the routes are useless before then. Requests are authenticated
     * via a site key (Basic auth or JSON siteKey field) and a RSA signature verified with
     * $public_keys.
     */
    class FASTPIXEL_Rest_Api
    {
        /** @var bool True when FASTPIXEL_DEBUG is set (any value); toggles verbose logging. */
        protected $debug = false;
        /** @var FASTPIXEL_Functions Functions helper singleton. */
        public $functions;
        /** @var self|null Singleton reference. */
        public static $instance;
        /** @var \phpseclib3\Crypt\Common\PublicKey[] RSA public keys used to verify service signatures. */
        private $public_keys = [];

        /**
         * Registers every REST route and initializes the RSA public keys used to verify
         * incoming optimizer signatures.
         */
        public function __construct()
        {
            self::$instance = $this;
            $this->functions = FASTPIXEL_functions::get_instance();
            $this->debug = defined('FASTPIXEL_DEBUG') && FASTPIXEL_DEBUG !== false;
            register_rest_route(FASTPIXEL_TEXTDOMAIN . '/v1', '/update',
                array(
                    'methods'             => 'POST',
                    'callback'            => [$this, 'check_request'],
                    'permission_callback' => '__return_true',
                )
            );
            register_rest_route(FASTPIXEL_TEXTDOMAIN . '/v1', '/version', 
                array(
                    'methods'             => 'GET',
                    'callback'            => [$this, 'version'],
                    'permission_callback' => '__return_true',
                )
            );
            register_rest_route(
                FASTPIXEL_TEXTDOMAIN . '/v1', '/gzip',
                array(
                    'methods'             => 'POST',
                    'callback'            => [$this, 'check_gzip'],
                    'permission_callback' => '__return_true',
                )
            );
            register_rest_route(
                FASTPIXEL_TEXTDOMAIN . '/v1',
                '/diag',
                array(
                    'methods'             => 'POST',
                    'callback'            => [$this, 'diag'],
                    'permission_callback' => '__return_true',
                )
            );
            $this->public_keys = [
                // 20/12/2024
                PublicKeyLoader::loadPublicKey("-----BEGIN PUBLIC KEY-----
MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAm3fn2gQ0RFZbuJvExrPr
+UqXb5HxGljle0rxJyh+MZhFaoWcFXMuxyvLdJJ/fKhgR+22jxwAKVeekiSQi7TN
tUVVyJDwJzjAQixI7M2TSjd9xN+/e0hjPoaAKuSz53VnFkJYIZT4wqQY4mbgWUm2
ZnASLx+K208XZ9VcAFcvJGOfx1fG3f4NKA2M/4LdNgbg6+qCocoBHYxsZpknOpDo
fVWYu6nWfFrbpByLiDCIdC7JjQc99cM9AFe7RjfaMSqPx0Qyrw/HkxaeCMzzVj0N
cNYf7UGB8r71kAaNwQ727DRbVY54msbWqVVe/AtjQ8ZiTm7baPsLLzDMM1PQs/9x
gwIDAQAB
-----END PUBLIC KEY-----")
            ];

            //Statistics endpoints
            register_rest_route(FASTPIXEL_TEXTDOMAIN . '/v1', '/stats', [
                'methods'             => 'GET',
                'callback'            => [$this, 'get_stats'],
                'permission_callback' => function () { return current_user_can('manage_options'); }
            ]);

            register_rest_route(FASTPIXEL_TEXTDOMAIN . '/v1', '/stats/reset', [
                'methods'             => 'POST',
                'callback'            => [$this, 'reset_stats'],
                'permission_callback' => function () { return current_user_can('manage_options'); }
            ]);
        }

        /**
         * @return self
         */
        public static function get_instance()
        {
            if (empty(self::$instance)) {
                self::$instance = new FASTPIXEL_Rest_Api();
            }
            return self::$instance;
        }

        /**
         * Writes the optimized headers, CSS and HTML payload that the FastPixel service
         * posts back for the just-processed URL.
         *
         * Special-cases the /__fastpixel connectivity probe (acknowledges without gates),
         * applies the fastpixel/rest-api/excluded filter (deletes any stale cached files
         * for excluded URLs), decodes gzip+base64 payloads, resolves the vary-key and
         * device-specific directory, atomically writes headers.json, style.css and
         * index.html, clears any error.json for the URL, and rewrites the meta file
         * (preferring request-sourced vary cookies over service-supplied ones).
         *
         * @param array $parameters Optimizer callback body: {url, html, headers, css,
         *                          encoding, settings, isMobile, ...}.
         * @return WP_REST_Response 200 {status: ok} on success, 400 with the failure reason
         *                          in body_response ("Request data processing failed (save_file): ...").
         */
        protected function save_files($parameters) // $url, $html, $headers, $css
        {
            //internal /__fastpixel/ connectivity check: ack before any gate so it can't 400.
            if (strpos($parameters['url'], '/__fastpixel') !== false) {
                if ($this->debug) {
                    FASTPIXEL_Debug::log('REST API: skipping files save for /__fastpixel/ path');
                }
                return new WP_REST_Response(['status' => 'ok'], 200);
            }

            //exclusion check moved here to have less duplicate code
            $cache_dir = $this->functions->get_cache_dir();
            $url = new FASTPIXEL_Url($parameters['url']);
            $is_mobile = $this->functions->has_mobile_cache_configuration() && !empty($parameters['isMobile']);
            $vary_key = $this->functions->extract_vary_key_from_response($parameters, $is_mobile);
            $is_exclusion = apply_filters('fastpixel/rest-api/excluded', false, $url);
            if ($is_exclusion) {
                //trying to delete existing files if page is exclusion and for some reason cached page exists
                $this->functions->delete_cached_files($cache_dir . DIRECTORY_SEPARATOR . $url->get_url_path());
                if ($this->debug) {
                    FASTPIXEL_Debug::log('WP REST API RESPONSE 400: page is excluded from cache');
                }
                return new WP_REST_Response(['status' => 400, 'response' => 'Bad Request', 'body_response' => 'Request data processing failed (save_file): URL ' . $parameters['url'] . ' is excluded from cache, existing cached files were deleted'], 400);
            }

            if ($this->functions->has_vary_cache_configuration() && $vary_key === '') {
                if ($this->debug) {
                    FASTPIXEL_Debug::log('REST API: skipping vary cache save because varyKey could not be resolved safely');
                }
                return new WP_REST_Response(['status' => 400, 'response' => 'Bad Request', 'body_response' => 'Request data processing failed (save_file): vary cache is enabled but varyKey could not be resolved from the request data'], 400);
            }

            $path = $this->functions->check_path($parameters['url'], $vary_key, $is_mobile);
            if (!$path) {
                if ($this->debug) {
                    FASTPIXEL_Debug::log('REST API: skipping files save because no path returned');
                }
                return new WP_REST_Response(['status' => 400, 'response' => 'Bad Request', 'body_response' => 'Request data processing failed (save_file): cache directory for URL ' . $parameters['url'] . ' could not be resolved or created (check permissions of ' . $cache_dir . ')'], 400);
            }
            $modified_time = time(); // Make sure modified time is consistent.

            //initializing filesystem
            global $wp_filesystem;
            if (empty($wp_filesystem)) {
                require_once ABSPATH . '/wp-admin/includes/file.php';
                WP_Filesystem();
            }

            if (isset($parameters['encoding']) && !empty($parameters['encoding'])) {
                if ($parameters['encoding'] === 'gzip' && function_exists('gzdecode')) {
                    // Decode the base64-encoded gzipped HTML content.
                    $decoded = base64_decode($parameters['html']);
                    if ($decoded === false) {
                        if ($this->debug) {
                            FASTPIXEL_Debug::log('REST API: error occurred while base64 decoding gzipped HTML content');
                        }
                        return new WP_REST_Response(['status' => 400, 'response' => 'Bad Request', 'body_response' => 'Request data processing failed (save_file): html parameter is not valid base64 (encoding: gzip)'], 400);
                    }
                    $decompressed = gzdecode($decoded);
                    if ($decompressed === false) {
                        if ($this->debug) {
                            FASTPIXEL_Debug::log('REST API: error occurred while gzdecode decompressing HTML content');
                        }
                        return new WP_REST_Response(['status' => 400, 'response' => 'Bad Request', 'body_response' => 'Request data processing failed (save_file): html parameter could not be gzip-decompressed after base64 decoding (encoding: gzip)'], 400);
                    }
                    $parameters['html'] = $decompressed;
                }
            }

            // Save the response headers atomically.
            if (!$this->functions->atomic_write_file($path . DIRECTORY_SEPARATOR . 'headers.json', wp_json_encode(isset($parameters['headers']) ? $parameters['headers'] : null))){
                if ($this->debug) {
                    FASTPIXEL_Debug::log('REST API: error occured while putting headers file content to disk');
                }
            }
            if (isset($parameters['css']) && !empty($parameters['css'])) {
                if (!$this->functions->atomic_write_file($path . DIRECTORY_SEPARATOR . 'style.css', $parameters['css'])) {
                    if ($this->debug) {
                        FASTPIXEL_Debug::log('REST API: error occured while putting css file content to disk');
                    }
                }
            }
            // Save the response body atomically and LAST to prevent serving partially written cache files.
            if (!$this->functions->atomic_write_file($path . DIRECTORY_SEPARATOR . 'index.html', $parameters['html'], $modified_time)) {
                if ($this->debug) {
                    FASTPIXEL_Debug::log('REST API: error occured while putting HTML file content to disk');
                }
            }

            //need to remove error if it was stored
            $this->functions->error_file($parameters['url'], 'delete', [], $vary_key, $is_mobile);

            //keep cache metadata in sync with the optimized file we just saved
            $meta_file = $path . DIRECTORY_SEPARATOR . 'meta';
            $meta = ['invalidated_time' => false, 'cache_request_time' => $modified_time - 1, 'last_access_time' => $modified_time];
            if (file_exists($meta_file)) {
                $loaded_meta = json_decode($wp_filesystem->get_contents($meta_file), true);
                if (!empty($loaded_meta) && is_array($loaded_meta)) {
                    $meta = array_merge($meta, $loaded_meta);
                }
            }
            $meta['last_access_time'] = $modified_time;
            if ($vary_key !== '') {
                //the frontend already recorded the real cookie values for this variant when it generated
                //the key; prefer those request-sourced cookies and only fall back to whatever the
                //callback payload carries when the frontend didn't record them
                $existing_vary = isset($meta['vary_cache']) && is_array($meta['vary_cache']) ? $meta['vary_cache'] : [];
                if (!empty($existing_vary['source']) && $existing_vary['source'] === 'request' && !empty($existing_vary['cookies'])) {
                    $meta['vary_cache'] = [
                        'key'     => $vary_key,
                        'cookies' => $existing_vary['cookies'],
                        'source'  => 'request',
                    ];
                } else {
                    $meta['vary_cache'] = [
                        'key'     => $vary_key,
                        'cookies' => $this->get_vary_cache_meta_cookies($parameters),
                        'source'  => 'service',
                    ];
                }
            }
            if (!$wp_filesystem->put_contents($meta_file, wp_json_encode($meta))) {
                if ($this->debug) {
                    FASTPIXEL_Debug::log('REST API: error occured while saving meta file');
                }
            }

            do_action('fastpixel/cachefiles/saved', $parameters['url'], $vary_key, $is_mobile);
            return new WP_REST_Response(['status' => 'ok'], 200);
        }

        /**
         * Merges the vary-cache cookie names configured locally with the actual cookie values
         * received in the optimizer callback body, so meta reflects what the service saw.
         *
         * @param array $parameters Optimizer callback body.
         * @return array<string,string|null> Sorted cookie map (configured names first,
         *                                   plus any extra names the service reported).
         */
        protected function get_vary_cache_meta_cookies(array $parameters): array
        {
            $request_cookies = [];
            if (isset($parameters['settings']['VaryCache']['cookies'])) {
                $raw_cookies = $parameters['settings']['VaryCache']['cookies'];
                if (is_array($raw_cookies)) {
                    $request_cookies = $raw_cookies;
                } elseif (is_object($raw_cookies)) {
                    $request_cookies = get_object_vars($raw_cookies);
                }
            }

            $cookies = [];
            foreach ($this->functions->get_configured_vary_cache_cookie_names() as $cookie_name) {
                $cookies[$cookie_name] = array_key_exists($cookie_name, $request_cookies) ? $request_cookies[$cookie_name] : null;
            }

            foreach ($request_cookies as $cookie_name => $cookie_value) {
                $cookie_name = (string) $cookie_name;
                if ($cookie_name === '' || array_key_exists($cookie_name, $cookies)) {
                    continue;
                }
                $cookies[$cookie_name] = $cookie_value;
            }

            ksort($cookies);
            return $cookies;
        }

        /**
         * siteKey and the Basic Authorization header both carry base64("<api key>:"); the trailing colon is dropped.
         *
         * @param WP_REST_Request $request
         * @param array|null      $parameters Decoded JSON body.
         * @return string|null The key, or null when the request carries neither.
         */
        private function get_request_key(WP_REST_Request $request, $parameters)
        {
            if (!empty($parameters['siteKey']) && is_string($parameters['siteKey'])) {
                $encoded = $parameters['siteKey'];
            } else {
                $auth_header = $request->get_header('authorization');
                if (empty($auth_header)) {
                    return null;
                }
                $encoded = preg_replace('/Basic\s+/i', '', $auth_header);
            }
            return rtrim(base64_decode($encoded), ':');
        }

        /**
         * POST /v1/update callback. Authenticates the optimizer worker, validates the payload,
         * verifies the RSA signature over "timestamp:url" against $public_keys, and either
         * saves the returned files or records the reported error.
         *
         * @param WP_REST_Request $request
         * @return WP_REST_Response 200 on success, 401/403 on auth failure, 400 on bad payload,
         *                          415 when content-type is not JSON.
         * @throws \Exception Thrown inside the try{} block on invalid URL, caught locally.
         */
        public function check_request(WP_REST_Request $request)
        {
            if ($this->debug) {
                FASTPIXEL_DEBUG::log('WP REST API Request Received');
            }
            //getting request params first, added support for old WP
            if ((method_exists($request, 'is_json_content_type') && !$request->is_json_content_type()) ||
                $request->get_header('content_type') != 'application/json') {
                return new WP_REST_Response(['status' => 415, 'response' => 'Unsupported Media Type', 'body_response' => 'Unsupported Media Type'], 415);
            }
            $parameters = $request->get_json_params();
            if ($this->debug) {
                FASTPIXEL_DEBUG::log('WP REST API Params', $parameters);
            }
            //checking the authorization key (siteKey, then Authorization header)
            $request_key = $this->get_request_key($request, $parameters);
            $api_key = $this->functions->get_option('fastpixel_api_key');
            if (empty($request_key) || $request_key !== $api_key) {
                if ($this->debug) {
                    FASTPIXEL_DEBUG::log('WP REST API RESPONSE 401');
                }
                return new WP_REST_Response(['status' => 401, 'response' => 'Not Authorized'], 401);
            }
            if (empty($parameters['url'])) {
                if ($this->debug) {
                    FASTPIXEL_DEBUG::log('WP REST API RESPONSE 400: url parameter is missing');
                }
                return new WP_REST_Response(['status' => 400, 'response' => 'Bad Request', 'body_response' => 'url parameter is missing'], 400);
            }
            try {
                $url = wp_parse_url($parameters['url']);
                if (empty($url['scheme'])) {
                    throw new Exception("No scheme");
                }
                // TODO: temporarily disabled host check
                // if ($url['host'] !== $_SERVER['HTTP_HOST']) {
                //     throw new Exception("Invalid host");
                // }
            } catch (Exception $e) {
                if ($this->debug) {
                    FASTPIXEL_DEBUG::log('WP REST API RESPONSE 400: invalid url parameter');
                }
                return new WP_REST_Response(['status' => 400, 'response' => 'Bad Request', 'body_response' => 'invalid url parameter: ' . $e->getMessage()], 400);
            }
            if (empty($parameters['signature'])) {
                if ($this->debug) {
                    FASTPIXEL_DEBUG::log('WP REST API RESPONSE 400: signature parameter is missing');
                }
                return new WP_REST_Response(['status' => 400, 'response' => 'Bad Request', 'body_response' => 'signature parameter is missing'], 400);
            }
            if (empty($parameters['timestamp'])) {
                if ($this->debug) {
                    FASTPIXEL_DEBUG::log('WP REST API RESPONSE 400: timestamp parameter is missing');
                }
                return new WP_REST_Response(['status' => 400, 'response' => 'Bad Request', 'body_response' => 'timestamp parameter is missing'], 400);
            }
            if ($parameters['timestamp'] < time() - 60) {
                $error_message = 'Incoming timestamp ' . $parameters['timestamp'] . ' is too old, server time is ' . time();
                if ($this->debug) {
                    FASTPIXEL_DEBUG::log('WP REST API RESPONSE 400: ' . $error_message);
                }
                return new WP_REST_Response(['status' => 400, 'response' => 'Bad Request', 'body_response' => $error_message ], 400);
            }
            $signature = $parameters['timestamp'] . ':' . $parameters['url'];
            $public_key_matched = false;
            foreach ($this->public_keys as $public_key) {
                if ($public_key
                    ->withHash('sha256')
                    ->withPadding(RSA::SIGNATURE_PKCS1)
                    ->verify($signature, base64_decode($parameters['signature'])) === true
                ) {
                    $public_key_matched = true;
                    break;
                }
            }
            if (!$public_key_matched) {
                if ($this->debug) {
                    FASTPIXEL_DEBUG::log('WP REST API RESPONSE 401: invalid service signature');
                }
                $fastpixel_notices = FASTPIXEL_Notices::get_instance();
                $fastpixel_notices->add_flash_notice( __('Invalid signature. Please upgrade the plugin to the latest version.', 'fastpixel-web-accelerator'), 'error', true, 'invalid-signature-error');
                return new WP_REST_Response(['status' => 401, 'response' => 'Not Authorized', 'body_response' => 'Invalid signature'], 401);
            }
            //checking for error and writing error file if exists
            if (isset($parameters['error']) && !empty($parameters['error'])) {
                $error_is_mobile = $this->functions->has_mobile_cache_configuration() && !empty($parameters['isMobile']);
                $this->functions->error_file($parameters['url'], 'add', ['error' => $parameters['error']], '', $error_is_mobile);
                return new WP_REST_Response(['status' => 200, 'response' => 'ok', 'body_response' => 'Error saved'], 200);
            }
            if (empty($parameters['html'])) {
                if ($this->debug) {
                    FASTPIXEL_DEBUG::log('WP REST API RESPONSE 400: html parameter is missing');
                }
                return new WP_REST_Response(['status' => 400, 'response' => 'Bad Request', 'body_response' => 'html parameter is missing'], 400);
            }
            if ($this->debug) {
                FASTPIXEL_DEBUG::log('WP REST API RESPONSE 200 OK');
            }
            return $this->save_files($parameters);
        }

        /**
         * GET /v1/version. Reports FASTPIXEL_VERSION so the FastPixel service can detect
         * outdated plugins.
         *
         * @return WP_REST_Response
         */
        public function version() {
            return new WP_REST_Response(['version' => FASTPIXEL_VERSION], 200);
        }

        /**
         * POST /v1/gzip. Connectivity probe used to detect proxies that strip or corrupt
         * gzipped bodies; returns 200 when the body was decodable, 400 otherwise, with the
         * reason (empty body, invalid JSON / wrong Content-Type, empty payload) in body_response.
         *
         * @param WP_REST_Request $request
         * @return WP_REST_Response
         */
        public function check_gzip(WP_REST_Request $request) {
            $data = $request->get_json_params();
            if (!empty($data)) {
                return new WP_REST_Response(['status' => 'ok'], 200);
            }
            if ($request->get_body() === '') {
                return new WP_REST_Response(['status' => 400, 'response' => 'Bad Request', 'body_response' => 'Request data processing failed (gzip): request body is empty (a proxy may have stripped the gzipped body)'], 400);
            }
            if ($data === null) {
                return new WP_REST_Response(['status' => 400, 'response' => 'Bad Request', 'body_response' => 'Request data processing failed (gzip): request body is not valid JSON or Content-Type is not application/json (Content-Type: ' . $request->get_header('content-type') . ', Content-Encoding: ' . $request->get_header('content-encoding') . '; a proxy may have corrupted the gzipped body)'], 400);
            }
            return new WP_REST_Response(['status' => 400, 'response' => 'Bad Request', 'body_response' => 'Request data processing failed (gzip): decoded JSON payload is empty'], 400);
        }

        /**
         * POST /v1/diag. Authenticated diagnostics endpoint used by the FastPixel service
         * to inspect the site (multisite flag, active plugins list, FASTPIXEL_Diag results).
         * Authenticates like check_request(): siteKey or the Basic Authorization header.
         *
         * @param WP_REST_Request $request
         * @return WP_REST_Response
         */
        public function diag(WP_REST_Request $request) {
            //checking for authorization key
            if ((method_exists($request, 'is_json_content_type') && !$request->is_json_content_type()) ||
                $request->get_header('content_type') != 'application/json') {
                return new WP_REST_Response(['status' => 415, 'response' => 'Unsupported Media Type', 'body_response' => 'Unsupported Media Type'], 415);
            }
            $parameters = $request->get_json_params();
            //checking the authorization key (siteKey, then Authorization header)
            $request_key = $this->get_request_key($request, $parameters);
            $api_key = $this->functions->get_option('fastpixel_api_key');
            //maybe just after install and before onboarding this api point can be abused with a Authentication: Basic 0g== request header
            // which makes $request_key = ''. Protect with the empty() check.
            if (empty($request_key) || $request_key !== $api_key) {
                if ($this->debug) {
                    FASTPIXEL_DEBUG::log('REST DIAGNOSTICS REQUEST: RESPONSE 401');
                }
                return new WP_REST_Response(['status' => 401, 'response' => 'Not Authorized'], 401);
            }
            $data = [];
            //getting information
            if (function_exists('is_multisite')) {
                $data['multisite'] = is_multisite();
            } else {
                $data['multisite'] = 'Function "is_multisite" is not available';
            }
            if (function_exists('wp_get_active_and_valid_plugins')) {
                $plugins = wp_get_active_and_valid_plugins();
                foreach ($plugins as &$plugin) {
                    $plugin = basename(dirname($plugin)) . '/' . basename($plugin);
                }
                $data['active_plugins'] = $plugins;
            } else {
                $data['active_plugins'] = 'Function "wp_get_active_and_valid_plugins" not exists';
            }
            if (class_exists('FASTPIXEL\FASTPIXEL_Diag')) {
                $diag = FASTPIXEL_Diag::get_instance();
                $diag->run_tests();
                $tests = $diag->get_tests_results();
                foreach($tests as &$test) {
                    foreach($test as $key => $value) {
                        if (!in_array($key, ['name', 'status'])) {
                            unset($test[$key]);
                        }
                    }
                }
                $data['tests'] = $tests;
            }
            return new WP_REST_Response($data, 200);
        }

        /**
         * GET /v1/stats. Returns FASTPIXEL_Stats::get_stats() to authenticated dashboard
         * requests. Auth is a wp_rest nonce delivered via the X-WP-Nonce header.
         *
         * @return \WP_REST_Response
         */
        public function get_stats()
        {
            $nonce = isset($_SERVER['HTTP_X_WP_NONCE']) ? $_SERVER['HTTP_X_WP_NONCE'] : '';
            if (!wp_verify_nonce($nonce, 'wp_rest')) {
                wp_send_json_error([
                    'message' => __('Invalid nonce', 'fastpixel-website-accelerator')
                ]);
            }
            $statistics = FASTPIXEL_Stats::get_instance();
            return rest_ensure_response($statistics->get_stats());
        }

        /**
         * POST /v1/stats/reset. Zeroes FASTPIXEL_Stats counters (X-WP-Nonce authenticated).
         *
         * @return \WP_REST_Response
         */
        public function reset_stats()
        {
            $nonce = isset($_SERVER['HTTP_X_WP_NONCE']) ? $_SERVER['HTTP_X_WP_NONCE'] : '';
            if (!wp_verify_nonce($nonce, 'wp_rest')) {
                wp_send_json_error([
                    'message' => __('Invalid nonce', 'fastpixel-website-accelerator')
                ]);
            }
            $statistics = FASTPIXEL_Stats::get_instance();
            $result = $statistics->reset_stats();
            return rest_ensure_response(['success' => $result]);
        }

    }
    new FASTPIXEL_Rest_Api();
}
