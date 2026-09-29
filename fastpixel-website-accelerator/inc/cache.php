<?php
/**
 * FastPixel frontend cache controller.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Cache')) {
    /**
     * Frontend request pipeline: decides whether to serve a cached page early and,
     * on shutdown, whether to enqueue the current page for optimization via the
     * FastPixel service.
     *
     * Singleton (self-instantiates at the bottom of this file). Construction defines
     * FASTPIXEL_REST_URL (on init hook) and FASTPIXEL_API_URL, includes the modules and
     * classes subtrees, fires fastpixel/init/early, then calls init() which registers
     * the shutdown handler and (if the request qualifies) serves the cached file.
     */
    class FASTPIXEL_Cache
    {
        /** @var self|null Singleton reference. */
        protected static $instance;

        /** @var bool True when FASTPIXEL_DEBUG has FLAG_FRONT set (verbose frontend logs). */
        protected $debug = false;
        /** @var FASTPIXEL_Config_Model Config model singleton. */
        protected $config;
        /** @var FASTPIXEL_Functions Functions helper singleton. */
        protected $functions;
        /** @var string Cache directory root. */
        protected $cache_dir;
        /** @var FASTPIXEL_Url Wrapped current request URL. */
        protected $url;
        /** @var string Unused legacy property (kept for BC). */
        protected $url_path;
        /** @var string Unused legacy property (kept for BC). */
        protected $html_path;
        /** @var string Unused legacy property (kept for BC). */
        protected $json_path;
        /** @var string Unused legacy property (kept for BC). */
        protected $header_path;
        /** @var string Unused legacy property (kept for BC). */
        protected $meta_path;
        /** @var bool True when the request has ?fastpixeldebug in the query. */
        protected $debug_mode = false;
        /** @var mixed Unused legacy output buffer slot. */
        protected $buffer;
        /** @var string|false Value of the HTTP_X_QUEUE_MODE header if present, false otherwise. */
        protected $x_queue_mode = false;


        /**
         * Wires the config/functions singletons, loads modules and classes, defines
         * FASTPIXEL_REST_URL / FASTPIXEL_API_URL, fires fastpixel/init/early, and calls init().
         *
         * @return false|void False when the required helper classes are not loaded, otherwise void.
         */
        public function __construct() {
            self::$instance  = $this;
            //checking for classes to avoid breakdown
            if (!class_exists('FASTPIXEL\FASTPIXEL_Debug') || !class_exists('FASTPIXEL\FASTPIXEL_Url') ||
                !class_exists('FASTPIXEL\FASTPIXEL_Functions') || !class_exists('FASTPIXEL\FASTPIXEL_Config_Model')) {
                return false;
            }
            $this->debug = defined('FASTPIXEL_DEBUG') && (FASTPIXEL_DEBUG & FASTPIXEL_Debug::FLAG_FRONT);
            $this->functions = FASTPIXEL_Functions::get_instance();
            $this->config    = FASTPIXEL_Config_Model::get_instance();
            
            //loading modules (need them in advanced-cache.php)
            $this->load_modules();
            if ($this->debug) {
                FASTPIXEL_Debug::log('Class FASTPIXEL_Cache: Modules loaded');
            }

            // define FASTPIXEL_REST_URL for backend; sync stale drop-in after site URL changes (see FASTPIXEL_Functions::get_rest_callback_url).
            add_action('init', function () {
                if (!function_exists('get_rest_url')) {
                    return;
                }
                $functions = FASTPIXEL_Functions::get_instance();
                $url = $functions->get_rest_callback_url();
                if (!defined('FASTPIXEL_REST_URL')) {
                    define('FASTPIXEL_REST_URL', $url);
                }
            }, 0);
            if (!defined('FASTPIXEL_API_URL')) {
                define('FASTPIXEL_API_URL', FASTPIXEL_API_HOST . '/api/v1/enqueue');
            }
            //loading classes
            $this->load_classes(FASTPIXEL_PLUGIN_DIR . '/inc/classes/');

            do_action('fastpixel/init/early');

            //running initialization to check for cached page and return it early if exists
            $this->init();
        }

        /**
         * Registers the shutdown handler, parses the request URL, runs the pre-serve gates
         * (user-agent, method/context, exclusion filter), then serves the cached file if
         * one exists and matches. When it does, FASTPIXEL_Cache_Files::serve() may terminate.
         *
         * @return void
         */
        public function init() {
            //registering shutdown callback function
            register_shutdown_function([$this, 'on_shutdown']);

            //initializing url
            $this->url = new FASTPIXEL_Url();
            if ($this->debug) FASTPIXEL_Debug::log('Class FASTPIXEL_Cache: URL ' . $this->url->get_original_url());

            if (!$this->check_request_agent()) {
                if ($this->debug) FASTPIXEL_Debug::log('Class FASTPIXEL_Cache: NO AGENT');
                return;
            }
            if (!$this->check_request()) {
                if ($this->debug) FASTPIXEL_Debug::log('Class FASTPIXEL_Cache: IMPROPER REQUEST');
                return;
            }
            $this->check_request_headers();

            do_action('fastpixel/init');

            //registering cache request on shutdown
            add_action('fastpixel/shutdown', [$this, 'request_page_cache'], 20);
            //registering function that detect canonical redirect
            add_filter('redirect_canonical', [$this, 'check_redirect_canonical'], 10, 2);
            //returning cached file if it exists
            $cached_files = FASTPIXEL_Cache_Files::get_instance();
            $cached_files->serve($this->url);
        }

        /**
         * @return self
         */
        public static function get_instance() {
            if (empty(self::$instance)) {
                self::$instance = new FASTPIXEL_Cache();
            }
            return self::$instance;
        }

        /**
         * Rejects requests originating from the FastPixel worker itself (which sends a
         * "FastPixel" user-agent) to avoid infinite loops.
         *
         * @return bool True when the request may proceed, false when it belongs to the worker.
         */
        protected function check_request_agent() {
            /** 
            * To avoid loops, otherwise request from service will also trigger it
            */
            if (isset($_SERVER['HTTP_USER_AGENT']) && !empty($_SERVER['HTTP_USER_AGENT']) && 
            (strpos($this->functions->sanitize_text_field($_SERVER['HTTP_USER_AGENT']), 'FastPixel') !== false)
            ) {
                //need to check if this is required
                return false;
            }
            return true;
        }

        /**
         * Applies every serve-time gate: GET-only, no REST/CLI/CRON/AJAX/XHR contexts, no admin,
         * no ?fastpixeldisable, requires a host, blocks REST/wp-includes URLs, requires index.php
         * as the SCRIPT_NAME, and finally the fastpixel/init/excluded filter.
         *
         * Sets $this->debug_mode when the request query contains "fastpixeldebug".
         *
         * @return bool True when the request qualifies for serving from cache.
         */
        protected function check_request() {
            /**
            * if fastpixeldebug query is present set it for later usage
            */
            if (isset($_SERVER['QUERY_STRING']) &&
                strpos($this->functions->sanitize_text_field($_SERVER['QUERY_STRING']), 'fastpixeldebug') !== false) {
                $this->debug_mode = true;
            }
            /**
            * Don't ever cache non-GET requests.
            */
            if (!isset($_SERVER['REQUEST_METHOD']) || 'GET' !== $this->functions->sanitize_text_field($_SERVER['REQUEST_METHOD'])) {
                return false;
            }
            /**
            * No need to activate this class in wordpress cli or cron or ajax or rest request 
            */
            if ((defined('REST_REQUEST') && REST_REQUEST) ||
                defined('WP_CLI') || 
                defined('DOING_CRON') || 
                defined('DOING_AJAX') ||
                (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && 
                strtolower($this->functions->sanitize_text_field($_SERVER['HTTP_X_REQUESTED_WITH'])) == 'xmlhttprequest')
            ) {
                return false;
            }
            /*
             * don't ever cache Admin requests
             */
            if (is_admin()) {
                return false;
            }
            /**
             * don't cache request with nocache query
             */
            if (isset($_SERVER['QUERY_STRING']) && strpos($this->functions->sanitize_text_field($_SERVER['QUERY_STRING']), 'fastpixeldisable') !== false) {
                return false;
            }
            /**
            * getting request url
            */
            $requested_url = $this->url;
            /**
             * check if url have domain
             */
            if (empty($requested_url->get_host())) {
                return false;
            }
            /**
            * no need to activate class on api request or if wp-includes is present in the url
            */
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- none available before WordPress is loaded.
            if (isset($_GET['rest_route']) || strpos($requested_url->get_url(), 'wp-json') > 0 || strpos($requested_url->get_url(), 'wp-includes') > 0) { //phpcs:ignore
                return false;
            }
            /**
            * run only for index.php
            */
            if (!preg_match('/index\.php/i', $this->functions->sanitize_text_field($_SERVER['SCRIPT_NAME']))) {
                return false;
            }
            /**
            * checking for excludes, no need to serve them
            */
            $is_excluded = apply_filters('fastpixel/init/excluded', false, $requested_url);
            if ($is_excluded) {
                header('X-FastPixel-Cache: BYPASS'); //return bypass header if page is excluded
                //This path returns before serve(), so the header pipeline never runs and nothing keeps
                //the edge from storing an excluded page. Only under Global Cache: an exclusion means
                //"do not optimize this", not "no CDN may cache this".
                $global_cache = $this->config ? $this->config->get_option('fastpixel_global_cache') : false;
                if (is_array($global_cache) && !empty($global_cache['enabled'])) {
                    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
                }
                if ($this->debug) {
                    FASTPIXEL_Debug::log('Class FASTPIXEL_Cache: excluded on init', $requested_url->get_url());
                }
                return false;
            }
            return true;
        }

        /**
         * Reads the HTTP_X_QUEUE_MODE header and stores it in $x_queue_mode so it can
         * be forwarded to the FastPixel worker on enqueue.
         *
         * @return void
         */
        protected function check_request_headers() {
            if (isset($_SERVER['HTTP_X_QUEUE_MODE']) && !empty($_SERVER['HTTP_X_QUEUE_MODE'])) {
                $this->x_queue_mode = $this->functions->sanitize_text_field($_SERVER['HTTP_X_QUEUE_MODE']);
            }
        }

        /**
         * Registered via register_shutdown_function; fires the fastpixel/shutdown action so
         * request_page_cache() (bound at priority 20) can enqueue the page for optimization.
         *
         * @return void
         */
        //function runs on register_shutdown_function
        public function on_shutdown() {
            if ($this->debug) {
                FASTPIXEL_Debug::log('Class FASTPIXEL_Cache: Shutdown');
            }
            do_action('fastpixel/shutdown');
        }

        /**
         * Second-tier gate applied at request_page_cache() time, after WordPress has fully
         * loaded. Rejects the request when diagnostics fail, on admin, when a user is
         * logged in, when required WP conditional functions are missing, on 404/search/
         * feed/password-protected/login pages, on REST_REQUEST (unless FASTPIXEL_SAVE_POST is
         * defined), on excluded post types, and finally through the
         * fastpixel/is_cache_request_allowed/excluded filter.
         *
         * @return bool True when the page is a valid candidate for optimization.
         */
        protected function is_cache_request_allowed() {
            global $post, $wp_query;
            if (!isset($wp_query)) {
                return false; // no need to do cache request if wp_query is not set
            }
            //Step 1: check if there are no Fastpixel errors.
            if ($this->debug && $this->debug_mode) {
                FASTPIXEL_Debug::log('Class FASTPIXEL_Cache: Basic Validation: Stopped. Debug request.');
                return false;
            }
            if (class_exists('FASTPIXEL\FASTPIXEL_Diag')) {
                $diag = FASTPIXEL_Diag::get_instance();
                if (!$diag->run_activation_tests()) {
                    if ($this->debug) {
                        FASTPIXEL_DEBUG::log('Class FASTPIXEL_Cache: Basic Validation: Stopped. Diagnostics errors');
                    }
                    return false;
                }
            }
            //Step 2: Check if it is not admin area
            if (is_admin()) {
                return false;
            }
            //Step 3: Check if user is logged in, do not cache pages when user is logged
            if (function_exists('is_user_logged_in') && is_user_logged_in()) {
                if ($this->debug) {
                    FASTPIXEL_DEBUG::log('Class FASTPIXEL_Cache: request_page_cache, stopping request for logged in user');
                }
                return false;
            }
            //if any of the functions is not available, do not allow cache request because we can't detect if page should be cached
            // and probably wordress is not loaded properly
            if (
                !function_exists('is_404')
                || !function_exists('is_search')
                || !function_exists('post_password_required')
                || !function_exists('is_feed')
                || !function_exists('is_login')
            ) {
                return false;
            }
            //Step 4: Check if page is 404, search, feed, password protected, or login page
            if (is_404() //do not cache 404 page
                || is_search() //do not cache search page
                || post_password_required() //do not cache password protected pages
                || is_feed() //do not cache feed
                || is_login() //do not cache login page
            ) {
                if ($this->debug) {
                    FASTPIXEL_DEBUG::log('Class FASTPIXEL_Cache: request_page_cache, Stopped, is 404 or search or feed or password protected page');
                }
                return false;
            }
            //TODO: check this
            // Extra check for rest request, don't run cache on API request
            if (defined('REST_REQUEST') && REST_REQUEST && !defined('FASTPIXEL_SAVE_POST')) {
                if ($this->debug) {
                    FASTPIXEL_DEBUG::log('Class FASTPIXEL_Cache: REST REQUEST', REST_REQUEST);
                }
                return false;
            }
            //Step 5: Check for excluded post types
            if (is_singular()) {
                //Do not cache not published posts
                if (!empty($post->post_status) && $post->post_status != 'publish') {
                    return false;
                }
                $fastpixel_excluded_post_types = $this->functions->get_option('fastpixel_excluded_post_types', []);
                $excluded_post_types = apply_filters('fastpixel/is_cache_request_allowed/excluded/post_types', $fastpixel_excluded_post_types);
                if (!empty($post->ID) && is_numeric($post->ID)) {
                    $post_type = get_post_type($post->ID);
                    if (in_array($post_type, $excluded_post_types)) {
                        if ($this->debug) {
                            FASTPIXEL_DEBUG::log('Class FASTPIXEL_Cache: request_page_cache, Stopped, post type is excluded from cache');
                        }
                        return false;
                    }
                }
            }
            //Step 6: check for pages that should be excluded from cache by different classes
            $is_excluded = apply_filters('fastpixel/is_cache_request_allowed/excluded', false, $this->url);
            if ($is_excluded) {
                if ($this->debug) {
                    FASTPIXEL_DEBUG::log('Class FASTPIXEL_Cache: Page is excluded from cache using filter.');
                }
                return false;
            }

            return true; //request allowed
        }

        /**
         * fastpixel/shutdown action handler (priority 20) that either enqueues the current
         * page for optimization with the FastPixel service or, when the page is disallowed,
         * cleans up stale cache files for that URL. On successful enqueue it also persists
         * the current vary-cache cookies + key to the meta file (only place both sides are
         * simultaneously available).
         *
         * @return bool True on successful enqueue, false when the request was skipped or the
         *              service call failed.
         */
        public function request_page_cache()
        {
            if (!$this->is_cache_request_allowed()) {
                //trying to delete only on outside requests, when users not logged in, no need to delete if we can't determine user is logged in
                if (function_exists('is_user_logged_in') && !is_user_logged_in()) {
                    if ($this->url->params_stripped()) {
                        $original_url = new FASTPIXEL_Url($this->url->get_original_url());
                        $url_for_deletion = $original_url->get_url_path();
                    } else {
                        $url_for_deletion = $this->url->get_url_path();
                    }
                    if ($this->debug) {
                        FASTPIXEL_DEBUG::log('Class FASTPIXEL_Cache: request not allowed, trying to delete cached if exists for path', $url_for_deletion);
                    }
                    $this->functions->delete_cached_files($url_for_deletion);
                }
                return false;
            }
            FASTPIXEL_Debug::log('[CACHE] request_page_cache: is_cache_request_allowed() returned TRUE, proceeding');

            do_action('fastpixel/shutdown/request/before', $this->url);

            //Doing Page Cache request
            $request = FASTPIXEL_Request::get_instance();
            $request_headers = ['x-queue-mode' => $this->x_queue_mode ? $this->x_queue_mode : 'push'];
            $is_mobile = $this->functions->is_mobile_request();
            FASTPIXEL_Debug::log('[CACHE] request_page_cache: calling cache_request() with headers', $request_headers);
            $requested = $request->cache_request($this->url->get_url(), $request_headers, $is_mobile);
            if ($requested) {
                //the frontend request is the only place where the vary key and the real
                //$_COOKIE values coexist, so persist them now as the source of truth for meta
                $vary_key = $this->functions->get_current_vary_cache_key();
                $vary_cache = '' !== $vary_key
                    ? ['key' => $vary_key, 'cookies' => $this->functions->get_current_vary_cache_cookies(true)]
                    : null;
                $this->functions->update_post_cache(
                    $this->functions->get_cache_relative_path($this->url, $vary_key, $is_mobile),
                    false,
                    true,
                    false,
                    $vary_cache
                );
                if ($this->debug) {
                    FASTPIXEL_DEBUG::log('Class FASTPIXEL_Cache: request_page_cache, Ended Successfully');
                }
                return true;
            } else {
                if ($this->debug) {
                    FASTPIXEL_DEBUG::log('Class FASTPIXEL_Cache: request_page_cache, Ended with error');
                }
                return false;
            }
        }

        // //function that check api endpoints
        // public function check_endpoints()
        // {
        //     $api_key = $this->functions->get_option('fastpixel_api_key');
        //     if (empty($api_key)) {
        //         return false;
        //     }
        //     if (file_exists(FASTPIXEL_PLUGIN_DIR . DIRECTORY_SEPARATOR . 'endpoint.php')) {
        //         $last_request_time = filemtime(FASTPIXEL_PLUGIN_DIR . DIRECTORY_SEPARATOR . 'endpoint.php');
        //         if (time() < $last_request_time + $this->request_wait_time) {
        //             if ($this->debug) {
        //                 FASTPIXEL_DEBUG::log('Class FASTPIXEL_Cache: Detect Endpoints: Skipping request, need to wait ' . $this->request_wait_time . ' seconds. ');
        //             }
        //             return false;
        //         }
        //     }
        //     $auth_api_key = base64_encode($api_key . ":");

        //     if (function_exists('wp_remote_post')) {
        //         $request_data = ['url' => get_home_url()];
        //         $request_headers = [
        //             'Content-Type'  => 'application/json'
        //         ];
        //         if (defined(FASTPIXEL_USE_SK) && FASTPIXEL_USE_SK) {
        //             $request_data['siteKey'] = $auth_api_key;
        //         } else {
        //             $request_headers['Authorization'] = 'Basic ' . $auth_api_key;
        //         }
        //         $args = array(
        //             'timeout'     => 15,
        //             'sslverify'   => false,
        //             'data_format' => 'body',
        //             'headers'     => $request_headers,
        //             'body'        => wp_json_encode($request_data),
        //         );
        //         $response = wp_remote_post(FASTPIXEL_API_HOST.'/api/v1/detect_endpoints', $args);
        //         $notices = FASTPIXEL_Notices::get_instance();
        //         if (is_wp_error($response) || $response['response']['code'] != 200) {
        //             /* translators: %s is used for support link */
        //             $notices->add_flash_notice(sprintf(esc_html__('Automatic endpoint fix failed, please contact %s.', 'fastpixel-website-accelerator'), '<a href=\'https://fastpixel.io/#contact\'>' . esc_html__('support', 'fastpixel-website-accelerator') . '</a>'), 'error', true);
        //             return false;
        //         }
        //         $body = json_decode($response['body'], true);
        //         if (is_array($body) && !empty($body)) {
        //             $this->functions->update_ac_file($body[0]);
        //             $notices->add_flash_notice(esc_html__('Endpoint updated', 'fastpixel-website-accelerator'), 'success');
        //             return true;
        //         }
        //         /* translators: %s is used for support link */
        //         $notices->add_flash_notice(sprintf(esc_html__('Automatic endpoint fix failed, please contact %s.', 'fastpixel-website-accelerator'), '<a href=\'https://fastpixel.io/#contact\'>'. esc_html__('support', 'fastpixel-website-accelerator') . '</a>'), 'error', true);
        //         return false;
        //     }
        // }

        /**
         * Loads inc/module.php and then include_once every file in inc/modules/ so the
         * concrete FASTPIXEL_Module subclasses self-instantiate and register their hooks.
         * Failures during a module include are swallowed and logged when debug is on.
         *
         * @return false|void False when module.php is missing, otherwise void.
         */
        public function load_modules()
        {
            //checking if file exists before loading
            if (!class_exists('FASTPIXEL\FASTPIXEL_Module')
                && file_exists(FASTPIXEL_PLUGIN_DIR . DIRECTORY_SEPARATOR . 'inc' . DIRECTORY_SEPARATOR . 'module.php')) {
                include_once FASTPIXEL_PLUGIN_DIR . DIRECTORY_SEPARATOR . 'inc' . DIRECTORY_SEPARATOR . 'module.php';
            } else {
                return false;
            }
            //including modules
            if (class_exists('FASTPIXEL\FASTPIXEL_Module') && file_exists(FASTPIXEL_PLUGIN_DIR . DIRECTORY_SEPARATOR . 'inc' . DIRECTORY_SEPARATOR . 'modules')) {
                if ($handle = opendir(FASTPIXEL_PLUGIN_DIR . DIRECTORY_SEPARATOR . 'inc' . DIRECTORY_SEPARATOR . 'modules')) {
                    while (false !== ($entry = readdir($handle))) {
                        if (!in_array($entry, ['.', '..'])) {
                            try {
                                include_once FASTPIXEL_PLUGIN_DIR . DIRECTORY_SEPARATOR . 'inc' . DIRECTORY_SEPARATOR . 'modules' . DIRECTORY_SEPARATOR . $entry;
                            } catch (\Exception $e) {
                                if ($this->debug) {
                                    FASTPIXEL_DEBUG::log('Class FASTPIXEL_Cache: load_modules, Exception message -> ', $e->getMessage());
                                }
                            }
                        }
                    }
                    closedir($handle);
                }
            }
        }

        /**
         * include_once every file in $path so the classes there self-instantiate and
         * register their hooks. Failures are swallowed and logged when debug is on.
         *
         * @param string $path Absolute directory path to scan (must end with a separator).
         * @return void
         */
        protected function load_classes($path): void {
            //include classes
            if ($handle = opendir($path)) {
                while (false !== ($entry = readdir($handle))) {
                    if (!in_array($entry, ['.', '..'])) {
                        try {
                            include_once $path . $entry;
                        } catch (\Exception $e) {
                            if ($this->debug) {
                                FASTPIXEL_DEBUG::log('Class FASTPIXEL_Cache: load_classes, Error occure while including class -> ', $e->getMessage());
                            }
                        }
                    }
                }
                closedir($handle);
            }
        }

        /**
         * redirect_canonical filter: when WordPress is about to canonical-redirect the
         * request to a different URL, unregister our shutdown enqueue so we don't cache
         * the intermediate (about-to-be-redirected) response.
         *
         * @param string $redirected_url The URL WordPress plans to redirect to.
         * @param string $requested_url  The originally requested URL.
         * @return string Unmodified $redirected_url (filter passthrough).
         */
        public function check_redirect_canonical($redirected_url, $requested_url) {
            if ($redirected_url != $requested_url) {
                //removing action when redirected
                remove_action('fastpixel/shutdown', [$this, 'request_page_cache'], 20);
            }
            return $redirected_url;
        }

    }
    new FASTPIXEL_Cache();
}
