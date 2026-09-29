<?php
/**
 * FastPixel cached page server.
 *
 * Reads the pre-optimized HTML file (index.html) or the local fallback
 * (index_local.html) produced by {@see FASTPIXEL_Local_Cache} for the current
 * request and streams it to the browser from within advanced-cache.php,
 * before WordPress fully bootstraps.
 *
 * @package FASTPIXEL
 */

namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Cache_Files')) {
    /**
     * Serves cached HTML pages from disk during early advanced-cache.php execution.
     *
     * Singleton (see {@see self::get_instance()}) and self-instantiated at the
     * bottom of this file, so simply requiring the file registers the instance.
     *
     * Responsibilities:
     * - Resolve the current URL to its cache directory ({@see serve()}).
     * - Prefer the optimized cache (`index.html`) served with header
     *   `X-FastPixel-Cache: HIT`; fall back to the local buffer copy
     *   (`index_local.html`) served with `X-FastPixel-Local-Cache: HIT`.
     * - Emit `304 Not Modified` responses when the browser's
     *   `If-Modified-Since` header matches the file mtime.
     * - Invalidate cache files older than the WordPress nonce lifetime
     *   (30 days minus 24 h grace) so pages regenerate with a fresh nonce.
     * - Support "serve stale" mode: return the previous cache while a new
     *   version is being generated.
     * - For logged-in users with "display cached for logged" enabled, defer to
     *   {@see display_optimized_for_logged()} which injects the admin bar into
     *   the cached HTML at `template_redirect`.
     * - Handle the WordPress shutdown flow: kill the request early once a
     *   cache has been served, and remove the outbound cache-request hook so
     *   no new request is fired when one is not needed.
     *
     * Side effects: calls {@see header()}, echoes content directly, and calls
     * {@see exit()} in several code paths. Also fires actions
     * `fastpixel/cachefiles/exists` and adds hooks on `template_redirect`
     * and `wp`.
     */
    class FASTPIXEL_Cache_Files
    {
        /** @var self|null Singleton instance. */
        public static $instance;

        /** @var bool True when the FASTPIXEL_DEBUG FLAG_FRONT bit is set. */
        protected $debug = false;
        /** @var FASTPIXEL_Functions */
        protected $functions;
        /** @var FASTPIXEL_Config_Model */
        protected $config;
        /** @var int Minimum seconds between re-issuing a cache-generation request for the same URL. */
        protected $request_wait_time = 300;
        /** @var string Absolute path to the FastPixel cache directory. */
        protected $cache_dir;
        /** @var FASTPIXEL_Url The URL object for the current request. */
        protected $url;
        /** @var string Relative path derived from the URL used as the cache subdirectory. */
        protected $url_path;
        /** @var string Vary-cache key for the current visitor (e.g. cookies-based). */
        protected $vary_key = '';
        /** @var bool True when the current request is detected as mobile. */
        protected $is_mobile = false;
        /** @var string Cache subdirectory actually resolved (may include mobile / vary suffixes). */
        protected $resolved_relative_path;
        /** @var string Absolute path to the optimized index.html file. */
        protected $html_path;
        /** @var string Absolute path to the local-buffer index_local.html fallback. */
        protected $local_html_path;
        /** @var string Absolute path to the sidecar index.json file. */
        protected $json_path;
        /** @var string Absolute path to the extra-headers headers.json file. */
        protected $header_path;
        /** @var string Absolute path to the meta file used by the queue/optimizer. */
        protected $meta_path;
        /** @var FASTPIXEL_Stats|null Statistics recorder (optional). */
        protected $stats;

        /** @var array<string,mixed>|null Cache status snapshot returned by FASTPIXEL_Functions::check_post_cache_status(). */
        protected $page_cache_status;
        /** @var bool Whether stale cache should be served while a fresh one is regenerated. */
        protected $serve_stale;
        /** @var bool True after the optimized cache file was successfully served. */
        protected $cache_exists = false;
        /** @var bool True after the local-buffer fallback was successfully served. */
        protected $local_cache_exists = false;
        /** @var bool True when the cache is being served to a logged-in user (admin bar injected via template_redirect). */
        protected $display_for_logged = false;
        /** @var int|null WordPress nonce lifetime in seconds (should be 30 days when {@see FASTPIXEL_Nonces} extends it). */
        protected $nonce_life_time; //should be 30 days
        /** @var string Buffered page contents to echo. */
        protected $page_content = '';
        /** @var array<int,array{header:string,replace?:bool,response_code?:int}> Headers queued for output. */
        protected $headers = [];
        /** @var bool True when the client advertised gzip support via Accept-Encoding. */
        protected $gzip = false;

        /**
         * Wires up dependencies and reads the FASTPIXEL_DEBUG / gzip flags.
         *
         * @return void
         */
        public function __construct() {
            self::$instance = $this;
            //initializing functions and config
            $this->functions = FASTPIXEL_Functions::get_instance();
            $this->config    = FASTPIXEL_Config_Model::get_instance();
            $this->serve_stale = $this->config->get_option('fastpixel_serve_stale');
            $this->debug = defined('FASTPIXEL_DEBUG') && (FASTPIXEL_DEBUG & FASTPIXEL_Debug::FLAG_FRONT);
            $this->gzip = substr_count($_SERVER['HTTP_ACCEPT_ENCODING']??'', 'gzip') ? true : false;
        }

        /**
         * Singleton accessor.
         *
         * @return self
         */
        public static function get_instance()
        {
            if (empty(self::$instance)) {
                self::$instance = new FASTPIXEL_Cache_Files();
            }
            return self::$instance;
        }

        /**
         * Attempts to serve a cached HTML file for the given URL.
         *
         * Resolves the cache paths, decides between optimized and local cache,
         * emits the required response headers, echoes the HTML content, fires
         * the `fastpixel/cachefiles/exists` action and then hands off to
         * {@see handle_wordpress_shutdown()} to short-circuit the rest of the
         * WordPress load when a cache was served.
         *
         * @param FASTPIXEL_Url $url URL object for the current request.
         * @return bool|void False if `$url` is not a FASTPIXEL_Url or the URL
         *                   path is empty; otherwise no return value.
         */
        public function serve($url) {
            if (is_a($url, 'FASTPIXEL\FASTPIXEL_Url')) {
                $this->url             = $url;
                $this->cache_dir       = $this->functions->get_cache_dir();
                $this->url_path        = $this->url->get_url_path();
                $this->vary_key        = $this->functions->get_current_vary_cache_key();
                $this->is_mobile       = $this->functions->is_mobile_request();
                if (empty($this->nonce_life_time)) {
                    $this->nonce_life_time = FASTPIXEL_Nonces::get_instance()->get_lifetime();
                }

                // Initialize stats if class exists
                if (class_exists('FASTPIXEL\FASTPIXEL_Stats')) {
                    $this->stats = FASTPIXEL_Stats::get_instance();
                }
            } else {
                return false;
            }
            if ($this->debug) {
                FASTPIXEL_DEBUG::log('Class FASTPIXEL_Cache_Files: Checking for cached page', [
                    'url_path' => $this->url_path,
                    'vary_key' => $this->vary_key,
                    'is_mobile' => $this->is_mobile,
                ]);
            }
            //no need to continue if path is empty
            if (empty($this->url_path)) {
                if ($this->debug) {
                    FASTPIXEL_DEBUG::log('Class FASTPIXEL_Cache_Files: Checking for cached page, url_path is empty', $this->url_path);
                }
                return false;
            }
            //getting page cache status
            $this->page_cache_status = $this->functions->check_post_cache_status($this->url->get_url(), $this->vary_key, $this->is_mobile);
            $this->resolved_relative_path = $this->page_cache_status['resolved_relative_path'];
            $resolved_path = $this->cache_dir . DIRECTORY_SEPARATOR . $this->resolved_relative_path;
            $this->html_path       = $resolved_path . DIRECTORY_SEPARATOR . 'index.html';
            $this->local_html_path = $resolved_path . DIRECTORY_SEPARATOR . 'index_local.html';
            $this->json_path       = $resolved_path . DIRECTORY_SEPARATOR . 'index.json';
            $this->header_path     = $resolved_path . DIRECTORY_SEPARATOR . 'headers.json';
            $this->meta_path       = $resolved_path . DIRECTORY_SEPARATOR . 'meta';
            //updating meta depends on parent's data for paginated pages or pages with params
            if (preg_match('/page\/\d+/', $this->url->get_url()) || strpos($this->url->get_url(), '?') > 0) {
                if (preg_match('/page\/\d+/', $this->url->get_url())) {
                    $parent_url = preg_replace('/page.+$/i', '', $this->url->get_url());
                } else {
                    $stripped_parent_url = new FASTPIXEL_Url($this->url->get_url(), true);
                    $parent_url = $stripped_parent_url->get_url();
                }
                $parent_meta = $this->functions->check_post_cache_status($parent_url, $this->vary_key, $this->is_mobile);
                if ((isset($this->page_cache_status['have_cache']) && $this->page_cache_status['have_cache'])
                    && (!empty($parent_meta['local_invalidation_time']) && $parent_meta['local_invalidation_time'] > $this->page_cache_status['local_invalidation_time']) 
                    && $this->page_cache_status['html_created_time'] < $parent_meta['local_invalidation_time']
                ) {
                    $this->page_cache_status['need_cache'] = true;
                    $this->page_cache_status['local_invalidation_time'] = $parent_meta['local_invalidation_time'];
                }
            }
            if ($this->debug) {
                $debug_array = [
                    'serve_stale'              => $this->config->get_option('fastpixel_serve_stale'),
                    'have_cache'               => $this->page_cache_status['have_cache'],
                    'have_local_cache'         => $this->page_cache_status['have_local_cache'],
                    'need_cache'               => $this->page_cache_status['need_cache'],
                    'html_created_time'        => gmdate('Y-m-d H:i:s', $this->page_cache_status['html_created_time']) . ' -> ' . $this->page_cache_status['html_created_time'],
                    'local_html_created_time'  => gmdate('Y-m-d H:i:s', $this->page_cache_status['local_html_created_time']) . ' -> ' . $this->page_cache_status['local_html_created_time'],
                    'global_invalidation_time' => gmdate('Y-m-d H:i:s', $this->page_cache_status['global_invalidation_time']) . ' -> ' . $this->page_cache_status['global_invalidation_time'],
                    'local_invalidation_time'  => gmdate('Y-m-d H:i:s', $this->page_cache_status['local_invalidation_time']) . ' -> ' . $this->page_cache_status['local_invalidation_time'],
                    'last_cache_request_time'  => gmdate('Y-m-d H:i:s', $this->page_cache_status['last_cache_request_time']) . ' -> ' . $this->page_cache_status['last_cache_request_time'],
                    'last_access_time'         => gmdate('Y-m-d H:i:s', (int) $this->page_cache_status['last_access_time']) . ' -> ' . $this->page_cache_status['last_access_time'],
                    'error'                    => $this->page_cache_status['error'],
                    'error_time'               => $this->page_cache_status['error_time'],
                    'vary_key'                 => $this->vary_key,
                    'resolved_relative_path'   => $this->resolved_relative_path,
                ];
                // FASTPIXEL_DEBUG::log('Class FASTPIXEL_Cache_Files: Page cache status', $debug_array);
            }
            //checking for index.html and getting its content for output
            if (!$this->return_optimized()) {
                //checking for index_local.html and getting its content for output
                $this->return_local();
            }
            //headers should have format ['header' => 'X-FastPixel-Cache: HIT', 'replace' => true, 'response_code' => 200) )
            //sending headers
            if (!$this->cache_exists) {
                //keep proxies and the edge from storing it until the optimized version is ready
                $this->headers[] = ['header' => 'Cache-Control: no-cache'];
            }
            //getting extra headers which can be set by modules or classes
            $headers = apply_filters('fastpixel/headers', $this->headers, [
                'cache_exists' => $this->cache_exists,
                'local_cache_exists' => $this->local_cache_exists,
            ]);
            if (!empty($headers)) {
                foreach ($headers as $row) {
                    if (empty($row['header'])) {
                        continue;
                    }
                    header($row['header'], !empty($row['replace']) ? $row['replace'] : true, !empty($row['response_code']) ? $row['response_code'] : 0);
                }
            }
            if (!empty($this->page_content)) {
                //printing content, no need to escape because html file was read and output directly
                echo $this->page_content; // phpcs:ignore
            }
            //running action after cache files checked and returned if exists
            do_action('fastpixel/cachefiles/exists', ['cache_exists' => $this->cache_exists, 'local_cache_exists' => $this->local_cache_exists]);
            //handling wordpress shutdown
            $this->handle_wordpress_shutdown();
        }

        /**
         * Tries to serve the optimized index.html for the current URL.
         *
         * Adds `X-FastPixel-Cache: MISS` and records a stats miss when there
         * is no cache or when serve_stale is disabled and the cache has been
         * marked as needing regeneration. Otherwise defers to
         * {@see handle_cache_file()}.
         *
         * @return bool True on cache hit, false on miss.
         */
        protected function return_optimized()
        {
            //serve_stale is used to return old cached version while new cache was requested
            //if serve_stale is disabled and we have "invalidated" file then return "wordpress" or "local" page
            //else serve cached version if exists
            if (!$this->page_cache_status['have_cache'] ||
                ($this->serve_stale == false && $this->page_cache_status['need_cache'])) { //no need to return cached page if serve_stale is disabled and page cache is reset
                if ($this->debug) {
                    FASTPIXEL_DEBUG::log('Class FASTPIXEL_Cache_Files: Can\'t return optimized page', [
                        'have_cache'  => $this->page_cache_status['have_cache'],
                        'need_cache'  => $this->page_cache_status['need_cache'],
                        'serve_stale' => $this->serve_stale
                    ]);
                }
                // this is to prevent caching on a reverse proxy until we have an optimized page
                $this->headers[] = ['header' => 'X-FastPixel-Cache: MISS']; //return miss header if no cached page exists

                // Record cache miss
                if ($this->stats) {
                    $this->stats->record_miss();
                }

                return false;
            }
            return $this->handle_cache_file();
        }

        /**
         * Tries to serve the local-buffer index_local.html fallback.
         *
         * Returns false when there is no local cache, when the local file is
         * older than any invalidation timestamp, or when the visitor is a
         * logged-in user and `fastpixel_display_cached_for_logged` is
         * disabled. Otherwise defers to {@see handle_cache_file()}.
         *
         * @return bool True on cache hit, false on miss.
         */
        protected function return_local()
        {
            if (!$this->page_cache_status['have_local_cache']
                || $this->page_cache_status['global_invalidation_time'] > $this->page_cache_status['local_html_created_time']
                || $this->page_cache_status['local_invalidation_time'] > $this->page_cache_status['local_html_created_time']) {
                if ($this->debug) {
                    FASTPIXEL_DEBUG::log('Class FASTPIXEL_Cache_Files: Can\'t return local page', [
                        'have_local_cache'         => $this->page_cache_status['have_cache'],
                        'global_invalidation_time' => gmdate('Y-m-d H:i:s', $this->page_cache_status['global_invalidation_time']) . ' -> ' . $this->page_cache_status['global_invalidation_time'],
                        'local_invalidation_time'  => gmdate('Y-m-d H:i:s', $this->page_cache_status['local_invalidation_time']) . ' -> ' . $this->page_cache_status['local_invalidation_time'],
                        'local_html_created_time'  => gmdate('Y-m-d H:i:s', $this->page_cache_status['local_html_created_time']) . ' -> ' . $this->page_cache_status['local_html_created_time']
                    ]);
                }
                return false;
            }
            //if display_for_logged is enabled and user is logged in then don't serve local
            if ($this->config->get_option('fastpixel_display_cached_for_logged') && $this->functions->user_is_logged_in()) {
                return false;
            }
            return $this->handle_cache_file(true);
        }

        /**
         * Reads a resolved cache HTML file, validates it, sets the response
         * headers (X-FastPixel-Cache, Age, Content-Encoding), populates
         * {@see $page_content}, and updates the cache metadata / stats.
         *
         * Also handles:
         * - Path traversal check (realpath must be inside cache dir).
         * - `304 Not Modified` short-circuit via `If-Modified-Since`.
         * - Nonce lifetime auto-invalidation for optimized cache older than
         *   29 days (grace period), fully expiring at 30 days.
         * - `X-FastPixel-Cache: EXPIRED` when serve_stale is on and the
         *   cache is marked as needing regeneration.
         * - Logged-in delivery: schedules
         *   {@see display_optimized_for_logged()} on `template_redirect`.
         *
         * @param bool $local True to load the local-buffer copy instead of the optimized cache.
         * @return bool True when the cache file was accepted and processed.
         */
        protected function handle_cache_file($local = false) {
            if ($local) {
                $path = $this->local_html_path;
            } else {
                $path = $this->html_path;
            }
            if ($this->debug) {
                FASTPIXEL_DEBUG::log('Class FASTPIXEL_Cache_Files: handling ' . ($local ? 'local ' : '') . 'cached file(s), $path', $path);
            }
            $rp_path = realpath($path);
            $rp_cachedir = realpath($this->functions->get_cache_dir());
            //validations with debug
            if (empty($path) || empty($rp_path) || @!file_exists($path) || @!is_readable($path) || strpos($rp_path, $rp_cachedir) !== 0) {
                if ($this->debug) {
                    FASTPIXEL_Debug::log('Class FASTPIXEL_Cache_Files: Can\'t serve html file',
                        [
                            'path' => $path,
                            'realpath' => $rp_path,
                            'file_exists' => @file_exists($path),
                            'is_readable' => @is_readable($path),
                            'is_inside_cache_folder' => strpos($rp_path, $rp_cachedir) !== false
                        ]
                    );
                }
                return false;
            }

            $modified_time = (int) @filemtime($path);
            //extra check if file is older than 29 days, resetting it because of nonce life
            if ($local == false && !empty($this->nonce_life_time)) {
                if (($modified_time + ($this->nonce_life_time - 3600 * 24)) < time()) { //requesting new cache when 29 days passed
                    //if during 24 hours we didn't get new cache then we invalidate it, we need it to refresh pages with nonces
                    if (($modified_time + $this->nonce_life_time) < time()) {
                        //invalidating cache
                        $this->functions->update_post_cache($this->page_cache_status['resolved_relative_path'], true);
                    }
                    $this->page_cache_status['need_cache'] = true; //setting need_cache to true to request new cache
                    return false;
                }
            }
            if (!empty($modified_time) && !empty($_SERVER['HTTP_IF_MODIFIED_SINCE']) && strtotime($this->functions->sanitize_text_field($_SERVER['HTTP_IF_MODIFIED_SINCE'])) === $modified_time) {
                $valid_protocols = ['HTTP/1.0', 'HTTP/1.1', 'HTTP/2.0', 'HTTP/3'];
                $raw_protocol = isset($_SERVER['SERVER_PROTOCOL']) ? $this->functions->sanitize_text_field($_SERVER['SERVER_PROTOCOL']) : '';
                $protocol = strtoupper($raw_protocol);
                if (!in_array($protocol, $valid_protocols)) {
                    $protocol = $valid_protocols[1]; // use HTTP/1.1 as default protocol
                }
                header($protocol . ' 304 Not Modified', true, 304);
                exit;
            }
            //TODO: check if we need to read extra headers from file
            if (@file_exists($this->header_path) && @is_readable($this->header_path)) {
                /*
                 * can't use here wordpress native functions(WP_Filesystem) because this function fires early in advanced-cache.php
                 */
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- none available before WordPress is loaded..
                $headers = json_decode(@file_get_contents($this->header_path)) ?: []; //phpcs:ignore
            }
            if ($this->gzip && function_exists('gzencode') && ini_get('zlib.output_compression') == 0) {
                $this->headers[] = ['header' => 'Content-Encoding: gzip'];
            }
            if (!empty($this->vary_key)) {
                $this->headers[] = ['header' => 'X-FastPixel-Vary-Key: ' . $this->vary_key];
            }
            if ($local) {
                $this->headers[] = ['header' => 'X-FastPixel-Local-Cache: HIT'];
            } else {
                //if serve_stale is enabled and page is stale then return EXPIRED header
                if ($this->serve_stale == true && $this->page_cache_status['need_cache']) {
                    $this->headers[] = ['header' => 'X-FastPixel-Cache:EXPIRED'];
                } else {
                    $this->headers[] = ['header' => 'X-FastPixel-Cache:HIT'];
                }
            }
            $this->headers[] = ['header' => 'Age: ' . (time() - $modified_time)];
            $this->headers[] = ['header' => 'X-Fastpixel-Age: ' . (time() - $modified_time)];
            if ($local == false && $this->config->get_option('fastpixel_display_cached_for_logged') && $this->functions->user_is_logged_in()) {
                $this->display_for_logged = true;
                //registering hook that will display cached page before page rendering should begin
                add_action('template_redirect', [$this, 'display_optimized_for_logged'], 999);
            } else {
                /*
                * displaying .html file, generated by our service
                * no need to escape output, escape functions are not available in advanced-cache.php
                */
                ob_start();
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- direct file output to the browser.
                $this->page_content = file_get_contents($path); // phpcs:ignore
                if ($local) {
                    $this->page_content .= '<!-- Served by FastPixel.io -->';
                } else {
                    $this->page_content .= '<!-- Optimized and served by FastPixel.io -->';
                }
                if ($this->gzip && function_exists('gzencode') && ini_get('zlib.output_compression') == 0) {
                    $this->page_content = gzencode($this->page_content);
                }
            }
            if ($local) {
                $this->local_cache_exists = true;
            } else {
                // Record cache hit
                if ($this->stats) {
                    $this->stats->record_hit();
                }
                $this->functions->update_post_cache($this->resolved_relative_path, false, false, true);
                $this->cache_exists = true;
            }
            return true;
        }

        /**
         * `template_redirect` callback that streams the optimized cache to
         * logged-in users with the admin bar (and any enqueued styles/scripts)
         * injected before `</body>`.
         *
         * Fires actions `fastpixel/loggeduser/adminbar/beforerender` and
         * `fastpixel/loggeduser/adminbar/afterrender` around the admin-bar
         * render. Ends the request via {@see exit()}.
         *
         * @return void
         */
        public function display_optimized_for_logged()
        {
            global $wp_styles, $wp_scripts;
            ob_start();
            $post_id = get_the_ID();
            do_action('fastpixel/loggeduser/adminbar/beforerender', $post_id);
            foreach ($wp_styles->queue as $handle) {
                wp_print_styles($handle);
            }
            foreach ($wp_scripts->queue as $handle) {
                wp_print_scripts($handle);
            }
            wp_admin_bar_render();
            do_action('fastpixel/loggeduser/adminbar/afterrender', $post_id);
            $admin_bar_output = ob_get_clean();
            ob_start(function ($buffer) use ($admin_bar_output) {
                $regex = '/<\s*\/\s*body/s';
                $buffer = preg_replace($regex, $admin_bar_output . '</body', $buffer);
                $buffer .= '<!-- Optimized and served by FastPixel.io -->';
                if ($this->gzip && function_exists('gzencode') && ini_get('zlib.output_compression') == 0) {
                    $buffer = gzencode($buffer);
                }
                return $buffer;
            });
            /*
             * displaying .html file, generated by our service
             * no need to escape output, escape functions are not available in advanced-cache.php
             */
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- direct file output to the browser.
            if (@file_exists($this->html_path) && @is_readable($this->html_path)) {
                readfile($this->html_path); // phpcs:ignore
            }
            ob_get_flush();
            exit;
        }

        /**
         * Decides how to terminate the current WordPress request after a
         * cache has been served.
         *
         * Three branches:
         * - If `display_for_logged` is set, only remove the outbound cache
         *   request hook (the admin-bar renderer still needs WordPress).
         * - If a cache was served AND the cache needs to be regenerated AND
         *   enough time has passed since the last request (or run_cron is
         *   set), allow WordPress to run up to the `wp` hook so that the
         *   outbound API request can be issued, then exit.
         * - Otherwise flush output and exit immediately, removing the
         *   outbound cache-request hook.
         *
         * @return void
         */
        protected function handle_wordpress_shutdown() {
            //handle shutdown at the right hook to be able do cache request
            $fastpixel_cache = FASTPIXEL_Cache::get_instance();
            if ($this->display_for_logged == false) {
                if ($this->cache_exists || $this->local_cache_exists) {
                    $run_cron = apply_filters('fastpixel/cache_files/run_cron', false);
                    if (($this->page_cache_status['need_cache'] //checking if we need cache request
                        && (!$this->page_cache_status['last_cache_request_time'] //when never requested
                        || (time() > ($this->page_cache_status['last_cache_request_time'] + $this->request_wait_time)) //when time spent more than $request_wait_time
                    )) || $run_cron) {
                        add_action('wp', function () {
                            if ($this->debug) {
                                FASTPIXEL_Debug::log('Class FASTPIXEL_Cache_files: stopping wordpress on wp hook');
                            }
                            //stopping wordpress, all required functions should be already loaded
                            exit();
                        });
                        //if it done for cron then we don't need to do request
                        if ($run_cron) {
                            remove_action('fastpixel/shutdown', [$fastpixel_cache, 'request_page_cache'], 20);
                        }
                    } else {
                        if ($this->debug) {
                            FASTPIXEL_Debug::log('Class FASTPIXEL_Cache_files: stopping wordpress and removing request');
                        }
                        @ob_end_flush();
                        flush();
                        //removing default hook which do cache request
                        remove_action('fastpixel/shutdown', [$fastpixel_cache, 'request_page_cache'], 20);
                        exit();
                    }
                }
            } else {
                //removing default hook which do cache request
                remove_action('fastpixel/shutdown', [$fastpixel_cache, 'request_page_cache'], 20);
                if ($this->debug) {
                    FASTPIXEL_Debug::log('Class FASTPIXEL_Cache_files: display_for_logged is true, no need to stop wordpress, page cache request removed');
                }
            }
        }
    }
    new FASTPIXEL_Cache_Files();
}
