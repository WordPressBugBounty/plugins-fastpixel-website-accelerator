<?php
/**
 * FastPixel shared helpers: file I/O, options, drop-in template rendering, vary-cache
 * bookkeeping, mobile detection and cache metadata management.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;
use Exception;

if (!class_exists('FASTPIXEL\FASTPIXEL_Functions')) {
    /**
     * Singleton providing every low-level helper the frontend cache pipeline and admin UI
     * need to talk to wp-config.php, WP_Filesystem, the cache directory tree, WordPress
     * options (site or blog scoped), and the two %%TOKEN%%-templated drop-ins
     * (advanced-cache.php, object-cache.php).
     *
     * Self-instantiates at the bottom of this file. Construction resolves the wp-config.php
     * path, reads the WP_CACHE constant, sets template + drop-in destinations, ensures the
     * cache directory tree exists, and hooks 'updated_option' so a siteurl/home change
     * re-bakes advanced-cache.php.
     */
    class FASTPIXEL_Functions
    {
        /** @var bool Verbose debug logging flag (currently always false). */
        protected $debug = false;
        /** @var self|null Singleton reference. */
        protected static $instance;
        /** @var string Absolute path to the advanced-cache.php template inside the plugin. */
        protected $ac_sample;
        /** @var string Absolute destination path for the wp-content/advanced-cache.php drop-in. */
        protected $ac_file;
        /** @var string Absolute path to the object-cache.php template inside the plugin. */
        protected $oc_sample;
        /** @var string Absolute destination path for the wp-content/object-cache.php drop-in. */
        protected $oc_file;
        /** @var string Backup path used to preserve a foreign object-cache.php before overwrite. */
        protected $oc_backup;
        /** @var string Most recent error message produced by the object-cache sync/write paths. */
        protected $object_cache_last_error = '';
        /** @var bool Whether the WP_CACHE constant was defined and truthy at bootstrap. */
        protected $wp_cache_status;
        /** @var string Absolute path to the active wp-config.php. */
        protected $wp_config_path;
        /** Name of the WordPress constant that turns advanced-cache.php on. */
        const FASTPIXEL_CACHE_VAR_NAME = 'WP_CACHE';
        /** Marker string used to detect our own object-cache.php drop-in. */
        const FASTPIXEL_OC_MARKER = 'FastPixel Object Cache';
        /** @var string Regex that locates the WP_CACHE define() line in wp-config.php. */
        protected $match_regexp = '/(\s*?)define\(\s*?[\'|"]' . self::FASTPIXEL_CACHE_VAR_NAME . '[\'|"]\s*?,\s*?(true|false)[^\)]*?\)\s*?;/im';
        /** @var string Absolute cache directory (typically wp-content/cache/fastpixel-website-accelerator/fastpixel-website-accelerator). */
        protected $cache_dir;

        /**
         * Locates wp-config.php, reads WP_CACHE, initializes template + drop-in paths,
         * ensures the cache directory tree exists, and hooks siteurl/home update
         * detection so the advanced-cache.php drop-in is regenerated on URL changes.
         *
         * @throws \Exception When wp-config.php cannot be found in the usual locations.
         */
        public function __construct()
        {
            self::$instance = $this;
            add_action('init', [$this, 'disable_emojis']);

            //initializing required vars
            //setting config path on init - " * WP is hardcoded to look in its own directory or one directory up for wp-config.php."
            if (file_exists(ABSPATH . 'wp-config.php')) {
                $this->wp_config_path = ABSPATH . 'wp-config.php';
            } elseif (file_exists(dirname(ABSPATH) . DIRECTORY_SEPARATOR . 'wp-config.php')) {
                $this->wp_config_path = dirname(ABSPATH) . DIRECTORY_SEPARATOR . 'wp-config.php';
            } else {
                throw new \Exception("Can't find config file");
            }
            $this->wp_cache_status = defined(self::FASTPIXEL_CACHE_VAR_NAME) ? constant(self::FASTPIXEL_CACHE_VAR_NAME) : false;
            $this->ac_sample       = FASTPIXEL_PLUGIN_DIR . DIRECTORY_SEPARATOR . 'advanced-cache.php';
            $this->ac_file         = WP_CONTENT_DIR . DIRECTORY_SEPARATOR . 'advanced-cache.php';
            $this->oc_sample       = FASTPIXEL_PLUGIN_DIR . DIRECTORY_SEPARATOR . 'object-cache.php';
            $this->oc_file         = WP_CONTENT_DIR . DIRECTORY_SEPARATOR . 'object-cache.php';
            $this->oc_backup       = FASTPIXEL_PLUGIN_DIR . DIRECTORY_SEPARATOR . 'runtime' . DIRECTORY_SEPARATOR . 'object-cache.php.fastpixel.bak';
            $this->cache_dir       = FASTPIXEL_CACHE_DIR . DIRECTORY_SEPARATOR . FASTPIXEL_TEXTDOMAIN;
            //automatically create cache dir
            if (!file_exists(FASTPIXEL_CACHE_DIR)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- none available before WordPress is loaded.
                @mkdir(FASTPIXEL_CACHE_DIR); //phpcs:ignore
            }
            if (!file_exists($this->cache_dir) && file_exists(FASTPIXEL_CACHE_DIR)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- none available before WordPress is loaded.
                @mkdir($this->cache_dir); //phpcs:ignore
            }
            add_action('updated_option', [$this, 'on_site_url_options_changed'], 10, 3);
        }

        /**
         * Regenerates advanced-cache.php when WordPress Site Address or Home URL changes
         * (migration, HTTP→HTTPS, staging→production) so the baked FASTPIXEL_REST_URL stays in sync
         *
         * @param string $option    Option name.
         * @param mixed  $old_value Previous value.
         * @param mixed  $value     New value.
         */
        public function on_site_url_options_changed($option, $old_value, $value): void
        {
            if (($option !== 'siteurl' && $option !== 'home') || $old_value === $value) {
                return;
            }
            if (!function_exists('get_rest_url')) {
                return;
            }
            $this->update_ac_file();
        }

        /**
         * REST postback URL for FastPixel (purge/update callbacks). Always reflects the current site URL.
         * The FASTPIXEL_REST_URL constant in advanced-cache.php is written once; after URL changes it can be stale,
         * so runtime code must use this method instead of the constant when validating or sending postbackUrl
         */
        public function get_rest_callback_url(): string
        {
            if (!function_exists('get_rest_url')) {
                return defined('FASTPIXEL_REST_URL') ? (string) FASTPIXEL_REST_URL : '';
            }
            $current = get_rest_url(get_current_blog_id(), FASTPIXEL_TEXTDOMAIN . '/v1/update');
            if (defined('FASTPIXEL_REST_URL') && FASTPIXEL_REST_URL !== '') {
                $baked_host = wp_parse_url((string) FASTPIXEL_REST_URL, PHP_URL_HOST);
                $current_host = wp_parse_url($current, PHP_URL_HOST);
                if ($baked_host !== null && $current_host !== null && $baked_host !== $current_host) {
                    $this->maybe_sync_advanced_cache_rest_url_if_stale();
                }
            }
            return $current;
        }

        /**
         * Writes advanced-cache.php with the current REST URL when the drop-in embeds an outdated host
         */
        private function maybe_sync_advanced_cache_rest_url_if_stale(): void
        {
            if (!function_exists('get_transient') || !function_exists('set_transient')) {
                $this->update_ac_file();
                return;
            }
            if (get_transient('fastpixel_ac_rest_sync')) {
                return;
            }
            set_transient('fastpixel_ac_rest_sync', 1, 60);
            $this->update_ac_file();
        }

        /**
         * @return self
         */
        public static function get_instance()
        {
            if (empty(self::$instance)) {
                self::$instance = new FASTPIXEL_Functions();
            }
            return self::$instance;
        }

        /** @return string Absolute FastPixel cache directory. */
        public function get_cache_dir()
        {
            return $this->cache_dir;
        }

        /** @return string Absolute path to the wp-config.php the plugin will edit. */
        public function get_wp_config_path() {
            return $this->wp_config_path;
        }

        /** @return string Regex used to detect the WP_CACHE define() in wp-config.php. */
        public function get_match_regexp()
        {
            return $this->match_regexp;
        }

        /**
         * Resolves an option value with graceful fallback: prefers get_option()/get_site_option()
         * when available, otherwise reads the value from FASTPIXEL_Config_Model.
         *
         * @param string $option_name
         * @param mixed  $default     Returned when the option is unset in both stores.
         * @return mixed
         */
        protected function get_cached_option_value($option_name, $default = false)
        {
            $is_multisite = function_exists('is_multisite') && is_multisite();
            if (($is_multisite && function_exists('get_site_option')) || function_exists('get_option')) {
                return $this->get_option($option_name, $default);
            }
            if (class_exists('FASTPIXEL\FASTPIXEL_Config_Model')) {
                $config = FASTPIXEL_Config_Model::get_instance();
                $value = $config->get_option($option_name);
                if ($value !== false) {
                    return $value;
                }
            }
            return $default;
        }

        /**
         * Enforces the wire format for vary-cache keys: 64 lowercased hex characters.
         *
         * @param mixed $vary_key Candidate value (any scalar).
         * @return string Normalized lowercase hex string, or '' when invalid.
         */
        public function validate_vary_key($vary_key): string
        {
            if (!is_scalar($vary_key)) {
                return '';
            }
            $vary_key = trim((string) $vary_key);
            if ($vary_key === '') {
                return '';
            }
            if (preg_match('/^[a-fA-F0-9]{64}$/', $vary_key)) {
                return strtolower($vary_key);
            }
            return '';
        }

        /**
         * @param mixed $vary_key
         * @return string Directory name like "_vary_<key>", or '' when the key is invalid.
         */
        public function get_vary_cache_directory_name($vary_key): string
        {
            $vary_key = $this->validate_vary_key($vary_key);
            if ($vary_key === '') {
                return '';
            }
            return '_vary_' . $vary_key;
        }

        /**
         * Reverse of get_vary_cache_directory_name().
         *
         * @param mixed $entry Directory name (must be a string starting with "_vary_").
         * @return string Extracted key when the entry is a well-formed vary directory, otherwise ''.
         */
        //reverse of get_vary_cache_directory_name(), '' when the entry is not a vary directory
        public function get_vary_key_from_directory_name($entry): string
        {
            if (!is_string($entry) || strpos($entry, '_vary_') !== 0) {
                return '';
            }
            return $this->validate_vary_key(substr($entry, strlen('_vary_')));
        }

        /** @return bool True when the fastpixel_mobile_cache option is enabled. */
        public function has_mobile_cache_configuration(): bool
        {
            return (bool) $this->get_cached_option_value('fastpixel_mobile_cache', false);
        }

        /**
         * Sniffs $_SERVER for the well-known mobile indicators (Sec-CH-UA-Mobile first,
         * then User-Agent needles). Runs early from advanced-cache.php so it deliberately
         * reads $_SERVER raw to keep the serve and enqueue paths in agreement.
         *
         * @return bool True when mobile-cache is enabled AND the request looks mobile.
         */
        public function is_mobile_request(): bool
        {
            if (!$this->has_mobile_cache_configuration()) {
                return false;
            }
            //read raw, sanitize_text_field is not available yet on the serve path and would make the
            //two paths disagree. we only strpos against fixed needles and return a bool
            if (isset($_SERVER['HTTP_SEC_CH_UA_MOBILE'])) {
                return '?1' === (string) $_SERVER['HTTP_SEC_CH_UA_MOBILE']; //phpcs:ignore WordPress.Security.ValidatedSanitizedInput
            }
            if (empty($_SERVER['HTTP_USER_AGENT'])) {
                return false;
            }
            $user_agent = (string) $_SERVER['HTTP_USER_AGENT']; //phpcs:ignore WordPress.Security.ValidatedSanitizedInput
            foreach (['Mobile', 'Android', 'Silk/', 'Kindle', 'BlackBerry', 'Opera Mini', 'Opera Mobi'] as $needle) {
                if (strpos($user_agent, $needle) !== false) {
                    return true;
                }
            }
            return false;
        }

        /**
         * Builds the on-disk relative path for a cache entry.
         *
         * Layout: <url-path>/_mobile/_vary_<key> (device dir always precedes vary dir).
         *
         * @param string|FASTPIXEL_Url $url       URL to key (strings are wrapped in FASTPIXEL_Url).
         * @param string               $vary_key  Optional validated vary key.
         * @param bool                 $is_mobile Include the _mobile segment.
         * @return string Relative path, trimmed of separators, ready to append to cache_dir.
         */
        //path is <url-path>/_mobile/_vary_<key>, device before vary key
        public function get_cache_relative_path($url, $vary_key = '', $is_mobile = false): string
        {
            if (!is_a($url, 'FASTPIXEL\FASTPIXEL_Url')) {
                $url = new FASTPIXEL_Url($url);
            }
            $path = rtrim($url->get_url_path(), DIRECTORY_SEPARATOR);
            if ($is_mobile) {
                $path .= DIRECTORY_SEPARATOR . '_mobile';
            }
            $vary_dir = $this->get_vary_cache_directory_name($vary_key);
            if ($vary_dir !== '') {
                $path .= DIRECTORY_SEPARATOR . $vary_dir;
            }
            return trim($path, DIRECTORY_SEPARATOR);
        }

        /**
         * @return bool True when fastpixel_vary_cache is enabled AND at least one cookie name
         *              is configured under fastpixel_vary_cache_cookies.
         */
        public function has_vary_cache_configuration(): bool
        {
            $vary_cache_enabled = (bool) $this->get_cached_option_value('fastpixel_vary_cache', false);
            if (!$vary_cache_enabled) {
                return false;
            }

            $vary_cache_cookies_raw = $this->get_cached_option_value('fastpixel_vary_cache_cookies', '');
            if (!is_string($vary_cache_cookies_raw) || trim($vary_cache_cookies_raw) === '') {
                return false;
            }

            return true;
        }

        /**
         * Parses the fastpixel_vary_cache_cookies textarea into a sorted, de-duplicated list
         * of cookie names. Returns [] when vary cache is not configured.
         *
         * @return string[]
         */
        public function get_configured_vary_cache_cookie_names(): array
        {
            if (!$this->has_vary_cache_configuration()) {
                return [];
            }

            $vary_cache_cookies_raw = $this->get_cached_option_value('fastpixel_vary_cache_cookies', '');
            $rows = $this->split_lines($vary_cache_cookies_raw);
            if (!is_array($rows)) {
                return [];
            }

            $cookie_names = [];
            foreach ($rows as $row) {
                $cookie_name = trim((string) $row);
                if ($cookie_name === '') {
                    continue;
                }
                $cookie_names[$cookie_name] = $cookie_name;
            }

            ksort($cookie_names);
            return array_values($cookie_names);
        }

        /**
         * Reads the request's $_COOKIE values for every configured vary cookie name.
         *
         * @param bool $include_missing When true, missing/blank cookies are added as null so the
         *                              vary key hash reflects "cookie absent" instead of "cookie
         *                              value = ''".
         * @return array<string,string|null> Sorted map of cookie name → value (or null).
         */
        public function get_current_vary_cache_cookies(bool $include_missing = false): array
        {
            $cookie_names = $this->get_configured_vary_cache_cookie_names();
            if (empty($cookie_names)) {
                return [];
            }

            $cookies = [];
            foreach ($cookie_names as $cookie_name) {
                if (!isset($_COOKIE[$cookie_name]) || !is_scalar($_COOKIE[$cookie_name])) {
                    if ($include_missing) {
                        $cookies[$cookie_name] = null;
                    }
                    continue;
                }

                $cookie_value = function_exists('wp_unslash')
                    ? wp_unslash($_COOKIE[$cookie_name])
                    : $_COOKIE[$cookie_name];

                if ((string) $cookie_value === '') {
                    if ($include_missing) {
                        $cookies[$cookie_name] = null;
                    }
                    continue;
                }

                $cookies[$cookie_name] = (string) $cookie_value;
            }

            ksort($cookies);
            return $cookies;
        }

        /**
         * @return array<string,null> Sorted map of every configured vary cookie name → null.
         *                            Used as a template payload where the values are unknown.
         */
        public function get_empty_vary_cache_cookies(): array
        {
            $cookies = [];
            foreach ($this->get_configured_vary_cache_cookie_names() as $cookie_name) {
                $cookies[$cookie_name] = null;
            }
            ksort($cookies);
            return $cookies;
        }

        /**
         * Computes a stable sha256 hash of the JSON-encoded cookie map. Always returns
         * 64 hex characters (empty input hashes to a well-known value).
         *
         * @param array $cookies Cookie name → value map (order-independent).
         * @return string 64-character lowercase hex sha256 digest.
         */
        public function build_vary_cache_key(array $cookies): string
        {
            ksort($cookies);
            if (function_exists('wp_json_encode')) {
                $encoded = wp_json_encode($cookies);
            } else {
                $encoded = json_encode($cookies);
            }
            return hash('sha256', is_string($encoded) ? $encoded : '');
        }

        /**
         * @return string sha256 vary key for the current request's cookies, or '' when vary
         *                cache is not configured.
         */
        public function get_current_vary_cache_key(): string
        {
            if (!$this->has_vary_cache_configuration()) {
                return '';
            }
            return $this->build_vary_cache_key($this->get_current_vary_cache_cookies(true));
        }

        /**
         * Enumerates every _vary_<key> directory that already has a cached copy for $url.
         *
         * @param string|FASTPIXEL_Url $url
         * @param bool                 $is_mobile Scope to mobile variants only.
         * @return array<int,array{key:string,cookies:array,html_created_time:mixed,need_cache:mixed}>
         */
        public function get_vary_cache_variants($url, $is_mobile = false): array
        {
            if (empty($url)) {
                return [];
            }

            $base_relative_path = $this->get_cache_relative_path($url, '', $is_mobile);
            $base_path = $this->get_cache_dir();
            if ($base_relative_path !== '') {
                $base_path .= DIRECTORY_SEPARATOR . rtrim($base_relative_path, DIRECTORY_SEPARATOR);
            }

            if (!@is_dir($base_path) || !@is_readable($base_path)) {
                return [];
            }

            $entries = @scandir($base_path);
            if (!is_array($entries)) {
                return [];
            }

            $variants = [];
            foreach ($entries as $entry) {
                $vary_key = $this->get_vary_key_from_directory_name($entry);
                if ($vary_key === '') {
                    continue;
                }

                $status = $this->check_post_cache_status($url, $vary_key, $is_mobile);
                if (empty($status['have_cache'])) {
                    continue;
                }

                $meta = [];
                $meta_file = $base_path . DIRECTORY_SEPARATOR . $entry . DIRECTORY_SEPARATOR . 'meta';
                if (@file_exists($meta_file) && @is_readable($meta_file)) {
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- cache metadata is stored on disk.
                    $loaded_meta = json_decode(file_get_contents($meta_file), true); //phpcs:ignore
                    if (is_array($loaded_meta)) {
                        $meta = $loaded_meta;
                    }
                }

                $variants[] = [
                    'key'               => $vary_key,
                    'cookies'           => isset($meta['vary_cache']['cookies']) && is_array($meta['vary_cache']['cookies']) ? $meta['vary_cache']['cookies'] : [],
                    'html_created_time' => $status['html_created_time'],
                    'need_cache'        => $status['need_cache'],
                ];
            }

            return $variants;
        }

        /**
         * Scans response headers for X-FastPixel-Vary-Key. Accepts three shapes: map keyed
         * by name, list of {name,value} pairs, or a raw "Header: value" string.
         *
         * @param mixed $headers Header collection from the optimizer callback.
         * @return string Extracted validated key or '' when not found.
         */
        protected function get_vary_key_from_headers($headers): string
        {
            if (!is_array($headers)) {
                return '';
            }

            foreach ($headers as $header_name => $header_value) {
                if (is_string($header_name) && strtolower($header_name) === 'x-fastpixel-vary-key') {
                    return $this->validate_vary_key($header_value);
                }
                if (is_array($header_value)) {
                    if (!empty($header_value['name']) && strtolower((string) $header_value['name']) === 'x-fastpixel-vary-key') {
                        return $this->validate_vary_key($header_value['value'] ?? '');
                    }
                    continue;
                }
                if (is_string($header_value) && preg_match('/^x-fastpixel-vary-key\s*:\s*(.+)$/i', $header_value, $matches)) {
                    return $this->validate_vary_key($matches[1]);
                }
            }

            return '';
        }

        /**
         * Extracts the vary-cache key that identifies the variant this optimizer callback
         * belongs to. Attempts, in order: top-level varyKey/vary_key/VaryKey fields,
         * settings.VaryCache.{varyKey,key}, X-FastPixel-Vary-Key header, echoed body JSON,
         * then infer_vary_key_from_pending_request().
         *
         * @param array $parameters Optimizer callback body.
         * @param bool  $is_mobile  Used only by the pending-request fallback lookup.
         * @return string Validated vary key or '' when unresolvable.
         */
        public function extract_vary_key_from_response(array $parameters, $is_mobile = false): string
        {
            $candidates = [
                $parameters['varyKey'] ?? null,
                $parameters['vary_key'] ?? null,
                $parameters['VaryKey'] ?? null,
                $parameters['settings']['VaryCache']['varyKey'] ?? null,
                $parameters['settings']['VaryCache']['key'] ?? null,
            ];

            foreach ($candidates as $candidate) {
                $vary_key = $this->validate_vary_key($candidate);
                if ($vary_key !== '') {
                    return $vary_key;
                }
            }

            if (!empty($parameters['headers'])) {
                $vary_key_from_headers = $this->get_vary_key_from_headers($parameters['headers']);
                if ($vary_key_from_headers !== '') {
                    return $vary_key_from_headers;
                }
            }

            //the service echoes the original enqueue request back under 'body' (a JSON string); the varyKey
            //we sent lives there even when it is not surfaced as a top-level field on the postback params.
            if (!empty($parameters['body']) && is_string($parameters['body'])) {
                $body = json_decode($parameters['body'], true);
                if (is_array($body)) {
                    $body_candidates = [
                        $body['varyKey'] ?? null,
                        $body['settings']['VaryCache']['varyKey'] ?? null,
                        $body['settings']['VaryCache']['key'] ?? null,
                    ];
                    foreach ($body_candidates as $candidate) {
                        $vary_key = $this->validate_vary_key($candidate);
                        if ($vary_key !== '') {
                            return $vary_key;
                        }
                    }
                }
            }

            //the service does not always echo the varyKey back in the postback; recover it from the
            //pending variant we recorded for this URL at enqueue time so the postback still lands in
            //the correct _vary_ directory instead of being dropped by the save gate
            if (!empty($parameters['url'])) {
                $pending_vary_key = $this->infer_vary_key_from_pending_request($parameters['url'], $is_mobile);
                if ($pending_vary_key !== '') {
                    return $pending_vary_key;
                }
            }

            return '';
        }

        /**
         * Absolute cache directory for a URL (optionally for a specific device/vary variant).
         */
        public function get_cache_path($url, $vary_key = '', $is_mobile = false): string
        {
            $relative_path = $this->get_cache_relative_path($url, $vary_key, $is_mobile);
            if ($relative_path === '') {
                return $this->get_cache_dir();
            }
            return $this->get_cache_dir() . DIRECTORY_SEPARATOR . $relative_path;
        }

        /**
         * When the service omits the varyKey from the postback, recover it from the single pending
         * variant recorded at enqueue time. Returns '' when vary cache is off or it cannot be resolved
         * unambiguously (0 or >1 pending variants).
         *
         * @param string|FASTPIXEL_Url $url
         * @param bool                 $is_mobile Restrict lookup to mobile variants.
         * @return string
         */
        public function infer_vary_key_from_pending_request($url, $is_mobile = false): string
        {
            if (!$this->has_vary_cache_configuration()) {
                return '';
            }
            if (!is_a($url, 'FASTPIXEL\FASTPIXEL_Url')) {
                $url = new FASTPIXEL_Url($url);
            }
            return $this->get_pending_vary_key_from_cache_path($this->get_cache_path($url, '', $is_mobile));
        }

        /**
         * Scans a URL's base cache path for _vary_ variants that were requested (enqueued) but not yet
         * fulfilled (no index.html/error.json newer than cache_request_time). Returns the key only when
         * exactly one such pending variant exists, otherwise '' to avoid guessing the wrong variant.
         *
         * @param string $base_path Absolute directory to scan.
         * @return string
         */
        protected function get_pending_vary_key_from_cache_path($base_path): string
        {
            if (!is_string($base_path) || $base_path === '' || !is_dir($base_path)) {
                return '';
            }

            $entries = @scandir($base_path);
            if (!is_array($entries)) {
                return '';
            }

            $pending_candidates = [];
            foreach ($entries as $entry) {
                $vary_key = $this->get_vary_key_from_directory_name($entry);
                if ($vary_key === '') {
                    continue;
                }

                $variant_path = $base_path . DIRECTORY_SEPARATOR . $entry;
                if (!is_dir($variant_path)) {
                    continue;
                }

                $meta_path = $variant_path . DIRECTORY_SEPARATOR . 'meta';
                if (!@file_exists($meta_path) || !@is_readable($meta_path)) {
                    continue;
                }

                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- early cache bootstrap compatibility.
                $meta = json_decode(file_get_contents($meta_path), true); //phpcs:ignore
                if (!is_array($meta)) {
                    continue;
                }

                $cache_request_time = isset($meta['cache_request_time']) ? (int) $meta['cache_request_time'] : 0;
                if ($cache_request_time <= 0) {
                    continue;
                }

                $index_path = $variant_path . DIRECTORY_SEPARATOR . 'index.html';
                $error_path = $variant_path . DIRECTORY_SEPARATOR . 'error.json';
                $index_time = @file_exists($index_path) ? (int) @filemtime($index_path) : 0;
                $error_time = @file_exists($error_path) ? (int) @filemtime($error_path) : 0;
                if (max($index_time, $error_time) >= $cache_request_time) {
                    continue;
                }

                $pending_candidates[$vary_key] = $cache_request_time;
            }

            if (count($pending_candidates) !== 1) {
                return '';
            }

            return (string) array_key_first($pending_candidates);
        }

        /**
         * Recursively deletes the cached artifacts (index.html, index_local.html, headers.json,
         * style.css, meta) for $path and all its param/_mobile/_vary_ subdirectories, then
         * removes now-empty directories. Uses raw PHP filesystem functions because this can
         * be invoked from advanced-cache.php before WordPress is loaded.
         *
         * @param string $path  Relative path under the cache directory (host/path/... style).
         * @param int    $depth Recursion depth; capped at 3 (param dir → _mobile → _vary_).
         * @return bool True when the path was found and processed, false otherwise.
         */
        /*
         * this function uses default php functions(unlink, rmdir, fopen, fclose, file_get_contents, file_put_contents etc...)
         * because this function is used early in advanced-cache.php and native WP functions(WP_Filesystem) are not available
         */
        public function delete_cached_files($path, $depth = 0)
        {
            //deepest nesting we create is param dir, then _mobile, then _vary_
            if ($depth > 3) {
                return false;
            }
            //checking if path is a dir and it exists, return if not
            $unlink_path = $this->get_cache_dir() . DIRECTORY_SEPARATOR . rtrim($path, DIRECTORY_SEPARATOR);
            if (!file_exists($unlink_path) || 
                !is_dir($unlink_path)) {
                return false;
            }
            if ($this->debug) {
                FASTPIXEL_Debug::log('deleting cached files for $path', $path);
            }
            $files = ['index.html', 'index_local.html', 'headers.json', 'style.css', 'meta'];
            foreach ($files as $file) {
                $unlink_file = $unlink_path . DIRECTORY_SEPARATOR . $file;
                if (file_exists($unlink_file)) {
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- none available before WordPress is loaded.
                    @unlink($unlink_file); //phpcs:ignore
                }
            }
            //need to check for params directories
            if ($this->debug) {
                FASTPIXEL_Debug::log('deleting cached params directoris for $path', $path);
            }
            if (is_dir($unlink_path)) {
                $objects = scandir($unlink_path);
                foreach ($objects as $object) {
                    //if param directory is found, recursing because _mobile holds _vary_ dirs
                    if (is_dir($unlink_path . DIRECTORY_SEPARATOR . $object) && preg_match('/^_/', $object)) {
                        $this->delete_cached_files(rtrim($path, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $object, $depth + 1);
                    }
                }
            }
            //removing unnecessary directories
            if ($this->dir_is_empty($unlink_path)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- none available before WordPress is loaded.
                @rmdir($unlink_path); //phpcs:ignore
            }
            return true;
        }

        /**
         * @param string $dir Directory to inspect.
         * @return bool True when the directory exists and contains only '.'/'..'. False when it
         *              is missing or has at least one real entry.
         */
        /*
         * this function uses default php functions(unlink, rmdir, fopen, fclose, opendir, closedir, readdir etc...)
         * because they are used early in advanced-cache.php and native WP functions are not available
         */
        public function dir_is_empty($dir)
        {
            if (!file_exists($dir)) {
                return false;
            }
            $handle = opendir($dir);
            if ($handle === false) {
                return false;
            }
            while (false !== ($entry = readdir($handle))) {
                if ($entry != "." && $entry != "..") {
                    closedir($handle);
                    return false;
                }
            }
            closedir($handle);
            return true;
        }

        /**
         * Returns a status snapshot for a cached URL: presence of cached / local files, needs
         * cache rebuild, global vs local invalidation times, last request/access times, and
         * any recorded error. Used from advanced-cache.php so all filesystem calls are raw.
         *
         * When the vary-cache feature is on but $vary_key is empty, the base directory files
         * are intentionally ignored and the aggregate status of the _vary_ children is
         * consulted via get_vary_cache_aggregate_status().
         *
         * @param string $post_url  URL under inspection.
         * @param string $vary_key  Optional vary key, validated internally.
         * @param bool   $is_mobile Look at the mobile variant.
         * @return array|false Associative status array, or false when $post_url is empty.
         */
        /*
         * this function uses default php functions(unlink, rmdir, fopen, fclose, file_get_contents, file_put_contents etc...)
         * because this function is used early in advanced-cache.php and native WP functions(WP_Filesystem) are not available
         */
        public function check_post_cache_status($post_url, $vary_key = '', $is_mobile = false)
        {
            if (empty($post_url)) {
                return false;
            } else {
                $url = new FASTPIXEL_Url($post_url);
            }
            $normalized_vary_key = $this->validate_vary_key($vary_key);
            $resolved_relative_path = $this->get_cache_relative_path($url, $normalized_vary_key, $is_mobile);
            $resolved_path = $this->get_cache_dir();
            if ($resolved_relative_path !== '') {
                $resolved_path .= DIRECTORY_SEPARATOR . rtrim($resolved_relative_path, DIRECTORY_SEPARATOR);
            }
            $data = [
                'have_cache'               => false,
                'have_local_cache'         => false,
                'need_cache'               => false,
                'html_created_time'        => false,
                'local_html_created_time'  => false,
                'global_invalidation_time' => false,
                'local_invalidation_time'  => false,
                'last_cache_request_time'  => false,
                'last_access_time'         => false,
                'error'                    => false,
                'error_time'               => false,
                'resolved_relative_path'   => $resolved_relative_path,
                'resolved_cache_dir'       => $resolved_path,
                'vary_key'                 => $normalized_vary_key,
            ];
            $path = $resolved_path . DIRECTORY_SEPARATOR . 'index.html';
            $meta_file = $resolved_path . DIRECTORY_SEPARATOR . 'meta';
            //When vary cache is active, the base (non-variant) cache files must be ignored: every visitor
            //is served from a _vary_<key> variant (build_vary_cache_key always returns a hash, so the base
            //path is never a serve target), and a leftover base index.html would otherwise report a false
            //"cached" status. For the base query the variant aggregate below is the sole source of truth.
            $ignore_base_cache_files = $normalized_vary_key === '' && $this->has_vary_cache_configuration();
            //checking for file and its create time
            $html_created_time = false;
            if (!$ignore_base_cache_files && @file_exists($path) && @is_readable($path)) {
                $data['html_created_time'] = $html_created_time = filemtime($path);
                $data['have_cache'] = true;
            }
            $local_path = $resolved_path . DIRECTORY_SEPARATOR . 'index_local.html';
            if (!$ignore_base_cache_files && @file_exists($local_path) && @is_readable($local_path)) {
                $data['have_local_cache'] = true;
                $data['local_html_created_time'] = filemtime($local_path);
            }

            //getting global invalidation time
            $global_invalidation_time = false;
            $global_invalidated_path = $this->get_cache_dir() . DIRECTORY_SEPARATOR . 'invalidated';
            if (@file_exists($global_invalidated_path) && @is_readable($global_invalidated_path)) {
                $data['global_invalidation_time'] = $global_invalidation_time = filemtime($global_invalidated_path);
            }
            //initializing $meta variable to avoid notices
            $meta = [
                'invalidated_time' => 0,
                'cache_request_time' => 0,
                'last_access_time' => 0
            ];
            //checking for local invalidation time and cache request time
            if (@file_exists($meta_file) && @is_readable($meta_file)) {
                //can't use native WP functions because file is included early in advanced-cache.php
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- none available before WordPress is loaded.
                $meta = json_decode(file_get_contents($meta_file), true); //phpcs:ignore
                if (empty($meta)) { //duplicate initialization in case file was broken or json_decode returned null
                    $meta = [
                        'invalidated_time'   => 0,
                        'cache_request_time' => 0,
                        'last_access_time' => 0
                    ];
                }
                $data['local_invalidation_time'] = $meta['invalidated_time'];
                $data['last_cache_request_time'] = $meta['cache_request_time'];
                $data['last_access_time'] = !empty($meta['last_access_time']) ? (int) $meta['last_access_time'] : 0;
            } else {
                //require cache when file is not present
                $data['need_cache'] = true;
            }

            // compare global invalidation time with local
            if ($global_invalidation_time > $meta['invalidated_time']) {
                //compare html file created time with global invalidation
                if ($html_created_time < $global_invalidation_time) {
                    $data['need_cache'] = true;
                }
            } else {
                //compare html file created time with local invalidation
                if ($html_created_time < $meta['invalidated_time']) {
                    $data['need_cache'] = true;
                }
            }

            //checking for error file
            $error_path = $resolved_path . DIRECTORY_SEPARATOR . 'error.json';
            if (@file_exists($error_path) && @is_readable($error_path)) {
                //can't use native WP functions because file is included early in advanced-cache.php
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- none available before WordPress is loaded.
                $error = file_get_contents($error_path); //phpcs:ignore
                $decoded_error = json_decode($error, true);
                if (isset($decoded_error['error']) && !empty($decoded_error['error'])) {
                    $data['error'] = $decoded_error['error'];
                    $data['error_time'] = filemtime($error_path);
                }
            }
            if ($normalized_vary_key === '' && !$data['have_cache']) {
                $vary_cache_status = $this->get_vary_cache_aggregate_status($url, $is_mobile);
                if (!empty($vary_cache_status['have_cache'])) {
                    $data = array_merge($data, $vary_cache_status);
                }
            }
            return $data;
        }

        /**
         * Aggregates per-variant statuses so the "base" query for a URL still reports something
         * useful when vary cache is on and only the _vary_<key> directories carry files.
         *
         * @param string|FASTPIXEL_Url $url
         * @param bool                 $is_mobile
         * @return array Merged status keys (have_cache, need_cache, html_created_time, etc.).
         */
        protected function get_vary_cache_aggregate_status($url, $is_mobile = false): array
        {
            $base_path = $this->get_cache_dir() . DIRECTORY_SEPARATOR . rtrim($this->get_cache_relative_path($url, '', $is_mobile), DIRECTORY_SEPARATOR);
            $post_url = is_a($url, 'FASTPIXEL\FASTPIXEL_Url') ? $url->get_url() : $url;
            if (!@is_dir($base_path) || !@is_readable($base_path)) {
                return ['have_cache' => false];
            }

            $entries = @scandir($base_path);
            if (!is_array($entries)) {
                return ['have_cache' => false];
            }

            $aggregate = [
                'have_cache'              => false,
                'need_cache'              => true,
                'html_created_time'       => false,
                'last_cache_request_time' => false,
                'last_access_time'        => false,
                'error'                   => false,
                'error_time'              => false,
            ];
            foreach ($entries as $entry) {
                $vary_key = $this->get_vary_key_from_directory_name($entry);
                if ($vary_key === '') {
                    continue;
                }

                $status = $this->check_post_cache_status($post_url, $vary_key, $is_mobile);
                if (empty($status['have_cache'])) {
                    continue;
                }

                $aggregate['have_cache'] = true;
                $aggregate['need_cache'] = $aggregate['need_cache'] && !empty($status['need_cache']);
                foreach (['html_created_time', 'last_cache_request_time', 'last_access_time'] as $time_key) {
                    if (!empty($status[$time_key]) && $status[$time_key] > $aggregate[$time_key]) {
                        $aggregate[$time_key] = $status[$time_key];
                    }
                }
            }

            return $aggregate;
        }

        /**
         * Reads, updates and rewrites the meta file for a cached URL variant.
         *
         * Concurrency-hardened: mkdir failures are tolerated when another request created the
         * directory, and the meta write is retried after re-creating the directory if a
         * parallel purge removed it between the mkdir check and the write.
         *
         * @param string     $path        Relative cache path (host/path/.../_mobile/_vary_<key>).
         * @param bool       $invalidated When true, record time() as invalidated_time.
         * @param bool       $requested   When true, record time() as cache_request_time.
         * @param bool       $accessed    When true, record time() as last_access_time (throttled to
         *                                once an hour).
         * @param array|null $vary_cache  Optional {key,cookies} pair to persist as the authoritative
         *                                (request-sourced) vary cache metadata.
         * @return false|void False on unrecoverable I/O failure or empty $path; otherwise void.
         */
        /*
         * this function uses default php functions(unlink, rmdir, fopen, fclose, file_get_contents, file_put_contents etc...)
         * because this function is used early in advanced-cache.php and native WP functions(WP_Filesystem) are not available
         */
        public function update_post_cache($path, $invalidated = true, $requested = false, $accessed = false, $vary_cache = null)
        {
            if (empty($path)) {
                return false;
            }
            $path = rtrim($path, DIRECTORY_SEPARATOR); //removing trailing slash
            $cache_dir = $this->get_cache_dir();
            $meta = ['invalidated_time' => false, 'cache_request_time' => false, 'last_access_time' => 0];
            if (file_exists($cache_dir . DIRECTORY_SEPARATOR . $path . DIRECTORY_SEPARATOR . 'meta')) {
                $loaded_meta = json_decode(file_get_contents($cache_dir . DIRECTORY_SEPARATOR . $path . DIRECTORY_SEPARATOR . 'meta'), true);
                if (empty($loaded_meta)) {
                    $loaded_meta = [];
                }
                //can't use native WP functions because file is included early in advanced-cache.php
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- none available before WordPress is loaded.
                $meta = array_merge($meta, $loaded_meta); //phpcs:ignore
            }
            if ($invalidated) {
                $meta['invalidated_time'] = time();
            }
            if ($requested) {
                $meta['cache_request_time'] = time();
            }
            //the frontend (where the vary key is generated from the live $_COOKIE) is the source of
            //truth for this variant's cookie values; persist and mark them as request-sourced
            if (is_array($vary_cache) && !empty($vary_cache['key'])) {
                $meta['vary_cache'] = [
                    'key'     => $vary_cache['key'],
                    'cookies' => isset($vary_cache['cookies']) && is_array($vary_cache['cookies']) ? $vary_cache['cookies'] : [],
                    'source'  => 'request',
                ];
            }
            if ($accessed && (empty($meta['last_access_time']) || ((int) $meta['last_access_time'] < (time() - 3600)))) {
                $meta['last_access_time'] = time();
            }
            $meta_dir = $cache_dir . DIRECTORY_SEPARATOR . $path;
            //creating the directory tree in a concurrency safe way: a parallel request may create
            //the same directory between the check and the call, so a failed mkdir is only fatal
            //when the directory still does not exist afterwards
            if (!is_dir($meta_dir)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- none available before WordPress is loaded.
                if (!@mkdir($meta_dir, 0777, true) && !is_dir($meta_dir)) { //phpcs:ignore
                    // Can not create dir!
                    return false;
                }
            }
            if (function_exists('wp_json_encode')) {
                $encoded_meta = wp_json_encode($meta);
            } else {
                $encoded_meta = json_encode($meta);
            }
            //a parallel purge or cleanup may remove the directory between the check above and this
            //write, recreating it once and retrying keeps the meta update instead of a php warning
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- none available before WordPress is loaded.
            if (@file_put_contents($meta_dir . DIRECTORY_SEPARATOR . 'meta', $encoded_meta) === false) { //phpcs:ignore
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- none available before WordPress is loaded.
                @mkdir($meta_dir, 0777, true); //phpcs:ignore
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- none available before WordPress is loaded.
                if (@file_put_contents($meta_dir . DIRECTORY_SEPARATOR . 'meta', $encoded_meta) === false) { //phpcs:ignore
                    if ($this->debug) {
                        FASTPIXEL_Debug::log('update_post_cache: unable to write meta file, directory is not writable or was removed', $meta_dir);
                    }
                    return false;
                }
            }
        }

        /**
         * Fan-out helper: invalidates the base cache entry AND every _mobile/_vary_ variant
         * beneath it.
         *
         * @param string $path
         * @param bool   $invalidated
         * @param bool   $requested
         * @param bool   $accessed
         * @return false|void Return value from the base update_post_cache() call (or false on empty $path).
         */
        //update_post_cache writes one meta file, so invalidating a url needs every variant below it
        public function update_post_cache_variants($path, $invalidated = true, $requested = false, $accessed = false)
        {
            if (empty($path)) {
                return false;
            }
            $path = trim($path, DIRECTORY_SEPARATOR);
            $result = $this->update_post_cache($path, $invalidated, $requested, $accessed);
            foreach ($this->get_cache_variant_relative_paths($path) as $variant_path) {
                $this->update_post_cache($variant_path, $invalidated, $requested, $accessed);
            }
            return $result;
        }

        /**
         * Recursively lists relative paths of every _mobile / _vary_ subdirectory beneath
         * $relative_path. Ignores param directories (those represent different URLs, not
         * variants of the same URL).
         *
         * @param string $relative_path Path relative to the cache dir root.
         * @param int    $depth         Guarded at 1 to keep the tree shallow.
         * @return string[]
         */
        //other versions of the same page, param dirs are a different url so we skip them
        protected function get_cache_variant_relative_paths($relative_path, $depth = 0): array
        {
            if ($depth > 1) {
                return [];
            }
            $base_path = $this->get_cache_dir() . DIRECTORY_SEPARATOR . $relative_path;
            if (!@is_dir($base_path) || !@is_readable($base_path)) {
                return [];
            }
            $entries = @scandir($base_path);
            if (!is_array($entries)) {
                return [];
            }
            $paths = [];
            foreach ($entries as $entry) {
                if ($entry !== '_mobile' && $this->get_vary_key_from_directory_name($entry) === '') {
                    continue;
                }
                if (!@is_dir($base_path . DIRECTORY_SEPARATOR . $entry)) {
                    continue;
                }
                $variant_path = $relative_path . DIRECTORY_SEPARATOR . $entry;
                $paths[] = $variant_path;
                $paths = array_merge($paths, $this->get_cache_variant_relative_paths($variant_path, $depth + 1));
            }
            return $paths;
        }

        /**
         * tiny_mce_plugins filter that removes the wpemoji TinyMCE plugin.
         *
         * @param array|mixed $plugins Existing TinyMCE plugins list.
         * @return array
         */
        public function disable_emojis_tinymce($plugins)
        {
            if (is_array($plugins)) {
                return array_diff($plugins, array('wpemoji'));
            } else {
                return array();
            }
        }

        /**
         * init callback that removes the WordPress emoji script/style hooks so cached pages
         * stay slim. Also installs the disable_emojis_tinymce filter.
         *
         * @return void
         */
        public function disable_emojis()
        {

            if (function_exists('print_emoji_detection_script')) {
                remove_action('wp_head', 'print_emoji_detection_script', 7);
            }
            if (function_exists('print_emoji_detection_script')) {
                remove_action('admin_print_scripts', 'print_emoji_detection_script');
            }
            if (function_exists('print_emoji_styles')) {
                remove_action('wp_print_styles', 'print_emoji_styles');
            }
            if (function_exists('print_emoji_styles')) {
                remove_action('admin_print_styles', 'print_emoji_styles');
            }
            if (function_exists('wp_staticize_emoji')) {
                remove_filter('the_content_feed', 'wp_staticize_emoji');
            }
            if (function_exists('wp_staticize_emoji')) {
                remove_filter('comment_text_rss', 'wp_staticize_emoji');
            }
            if (function_exists('wp_staticize_emoji_for_email')) {
                remove_filter('wp_mail', 'wp_staticize_emoji_for_email');
            }
            add_filter('tiny_mce_plugins', [$this, 'disable_emojis_tinymce']);
        }

        /**
         * Bakes the advanced-cache.php drop-in from advanced-cache.php in the plugin dir by
         * replacing every %%TOKEN%% (plugin dir, textdomain, logged-in cookie, REST URL,
         * API host, debug flag, use_sk flag, cache dir) with the current values, then writes
         * wp-content/advanced-cache.php via WP_Filesystem.
         *
         * Special case: WPML replaces WordPress' rest_url with language-prefixed URLs; the
         * language-switch hooks are temporarily removed so the baked REST URL is the raw
         * host route.
         *
         * @param string|false $rest_url Explicit REST URL to bake; when false the current
         *                               language-neutral get_rest_url() is used.
         * @return bool True when the file was written, false otherwise.
         */
        public function update_ac_file($rest_url = false)
        {
            //initializing filesystem
            global $wp_filesystem;
            if (empty($wp_filesystem) && file_exists(ABSPATH . '/wp-admin/includes/file.php')) {
                require_once ABSPATH . '/wp-admin/includes/file.php';
                WP_Filesystem();
            }
            if (file_exists($this->ac_sample)) {
                //check for specific case when WP_HOME is defined in wp-config.php and it is set to $_SERVER['SERVER_NAME']
                if (defined('WP_HOME') && empty(preg_replace('/https?:\/\//i', '', WP_HOME)) ) {
                    return false;
                }
                if (empty($rest_url)) {
                    //here we need to check for WPML and if present then remove folder urls
                    if (defined('ICL_SITEPRESS_VERSION')) {
                        global $wp_filter;
                        if (isset($wp_filter['rest_url']) && !empty($wp_filter['rest_url'])) {
                            foreach ($wp_filter['rest_url'] as $priority => $functions) {
                                // Loop through each function attached to the hook
                                if (!empty($functions) && is_array($functions)) {
                                    foreach ($functions as $function) {
                                        // Process function information
                                        if (isset($function['function'][0]) && is_object($function['function'][0]) && strpos(get_class($function['function'][0]), 'WPML_URL_Converter') >= 0)  {
                                            //checking wpml object for its function that remove hook and calling it
                                            if (method_exists($function['function'][0], 'remove_hooks') ) { 
                                                $function['function'][0]->remove_hooks(); 
                                            }
                                        }
                                    }
                                }
                            }
                        }
                    }
                    $rest_url = get_rest_url(get_current_blog_id(), FASTPIXEL_TEXTDOMAIN . '/v1/update');
                }
                $advanced_cache_contents = $wp_filesystem->get_contents($this->ac_sample);
                $advanced_cache_contents = str_replace("%%FASTPIXEL_PLUGIN_DIR%%", FASTPIXEL_PLUGIN_DIR, $advanced_cache_contents);
                $advanced_cache_contents = str_replace("%%FASTPIXEL_TEXTDOMAIN%%", FASTPIXEL_TEXTDOMAIN, $advanced_cache_contents);
                $advanced_cache_contents = str_replace("%%FASTPIXEL_LOGGED_IN_COOKIE%%", (defined("LOGGED_IN_COOKIE") ? LOGGED_IN_COOKIE : ""), $advanced_cache_contents);
                $advanced_cache_contents = str_replace("%%FASTPIXEL_REST_URL%%", $rest_url, $advanced_cache_contents);
                $advanced_cache_contents = str_replace("%%FASTPIXEL_API_HOST%%", FASTPIXEL_API_HOST, $advanced_cache_contents);
                $advanced_cache_contents = str_replace("'%%FASTPIXEL_DEBUG%%'", ((defined("FASTPIXEL_DEBUG") && FASTPIXEL_DEBUG) ? FASTPIXEL_DEBUG : 'FALSE'), $advanced_cache_contents);
                $advanced_cache_contents = str_replace("'%%FASTPIXEL_USE_SK%%'", ((defined("FASTPIXEL_USE_SK") && FASTPIXEL_USE_SK) ? 'TRUE' : 'FALSE'), $advanced_cache_contents);
                $advanced_cache_contents = str_replace("%%FASTPIXEL_CACHE_DIR%%", FASTPIXEL_CACHE_DIR , $advanced_cache_contents);
                return $wp_filesystem->put_contents($this->ac_file, $advanced_cache_contents);
            }
            return false;
        }

        /**
         * Bakes and writes the object-cache.php drop-in.
         *
         * Preserves a foreign (non-FastPixel) object-cache.php by copying it to the plugin's
         * runtime backup slot before overwriting, so it can be restored on deactivate.
         *
         * @param array $settings Optional overrides for the fastpixel_object_cache_* options.
         * @return bool True on success; on failure the reason is in get_object_cache_last_error().
         */
        public function update_oc_file(array $settings = [])
        {
            $this->object_cache_last_error = '';
            global $wp_filesystem;

            if (!$this->init_wp_filesystem()) {
                $this->object_cache_last_error = 'WP_Filesystem initialization failed.';
                return false;
            }

            if (!$wp_filesystem->exists($this->oc_sample)) {
                $this->object_cache_last_error = 'Object cache template not found.';
                return false;
            }

            $template = $wp_filesystem->get_contents($this->oc_sample);
            if ($template === false || $template === '') {
                $this->object_cache_last_error = 'Object cache template is not readable.';
                return false;
            }

            if ($wp_filesystem->exists($this->oc_file)) {
                $current_content = $wp_filesystem->get_contents($this->oc_file);
                $is_foreign = !$this->is_fastpixel_object_cache_content((string) $current_content);
                if ($is_foreign && !$wp_filesystem->exists($this->oc_backup)) {
                    if (!$this->ensure_oc_backup_directory_exists()) {
                        $this->object_cache_last_error = 'Unable to create plugin backup directory.';
                        return false;
                    }
                    $backup_ok = $wp_filesystem->copy($this->oc_file, $this->oc_backup, true);
                    if (!$backup_ok) {
                        $this->object_cache_last_error = 'Unable to create object-cache backup.';
                        return false;
                    }
                }
            }

            $normalized = $this->normalize_object_cache_dropin_settings($settings);
            $dropin_content = $this->render_object_cache_dropin_template($template, $normalized);

            if (!$wp_filesystem->put_contents($this->oc_file, $dropin_content)) {
                $this->object_cache_last_error = 'Unable to write wp-content/object-cache.php.';
                return false;
            }

            return true;
        }

        /**
         * Enables (writes) or disables (removes/restores) the object-cache drop-in based on
         * the fastpixel_object_cache_enabled option or the settings array.
         *
         * @param array $settings
         * @return bool True on success; on failure see get_object_cache_last_error().
         */
        public function sync_object_cache_dropin(array $settings = [])
        {
            $enabled = array_key_exists('enabled', $settings)
                ? $this->normalize_object_cache_bool($settings['enabled'], false)
                : (bool) $this->get_option('fastpixel_object_cache_enabled', false);

            if (!$enabled) {
                return $this->disable_object_cache_dropin();
            }

            return $this->update_oc_file($settings);
        }
        /**
         * Removes the FastPixel object-cache.php drop-in, restoring the foreign backup when
         * one exists so any prior object cache implementation resumes.
         *
         * @return bool True on success; on failure see get_object_cache_last_error().
         */
        public function disable_object_cache_dropin()
        {
            $this->object_cache_last_error = '';
            global $wp_filesystem;

            if (!$this->init_wp_filesystem()) {
                $this->object_cache_last_error = 'WP_Filesystem initialization failed.';
                return false;
            }

            $backup_exists = $wp_filesystem->exists($this->oc_backup);
            $dropin_exists = $wp_filesystem->exists($this->oc_file);
            $dropin_is_ours = false;

            if ($dropin_exists) {
                $dropin_content = $wp_filesystem->get_contents($this->oc_file);
                $dropin_is_ours = $this->is_fastpixel_object_cache_content((string) $dropin_content);
            }

            if ($backup_exists && (!$dropin_exists || $dropin_is_ours)) {
                if (!$wp_filesystem->copy($this->oc_backup, $this->oc_file, true)) {
                    $this->object_cache_last_error = 'Unable to restore object-cache backup.';
                    return false;
                }
                $wp_filesystem->delete($this->oc_backup);
                return true;
            }

            if ($dropin_exists && $dropin_is_ours) {
                if (!$wp_filesystem->delete($this->oc_file)) {
                    $this->object_cache_last_error = 'Unable to remove FastPixel object-cache drop-in.';
                    return false;
                }
            }

            return true;
        }

        /** @return string Absolute path to wp-content/object-cache.php. */
        public function get_oc_file_path()
        {
            return $this->oc_file;
        }

        /** @return string Absolute path to the object-cache.php template inside the plugin. */
        public function get_oc_template_path()
        {
            return $this->oc_sample;
        }

        /** @return string Absolute path to the foreign object-cache.php backup slot. */
        public function get_oc_backup_path()
        {
            return $this->oc_backup;
        }

        /** @return string Most recent object-cache error message, '' when the last op succeeded. */
        public function get_object_cache_last_error()
        {
            return (string) $this->object_cache_last_error;
        }

        /** @return string Absolute path to wp-content/advanced-cache.php. */
        public function get_ac_file_path()
        {
            return $this->ac_file;
        }

        /** @return string Absolute path to wp-config.php. Duplicate of get_wp_config_path(). */
        public function get_config_path()
        {
            return $this->wp_config_path;
        }

        /** @return bool The value of the WP_CACHE constant read at construction. */
        public function get_wp_cache_status()
        {
            return $this->wp_cache_status;
        }

        /**
         * Lazily boots WP_Filesystem so subsequent calls can use $wp_filesystem.
         *
         * @return bool True when $wp_filesystem is available.
         */
        protected function init_wp_filesystem()
        {
            global $wp_filesystem;
            if (empty($wp_filesystem) && file_exists(ABSPATH . '/wp-admin/includes/file.php')) {
                require_once ABSPATH . '/wp-admin/includes/file.php';
                WP_Filesystem();
            }
            return !empty($wp_filesystem);
        }

        /**
         * Ensures the plugin's runtime/ backup directory exists so a foreign object-cache.php
         * can be backed up before we overwrite it.
         *
         * @return bool True when the directory exists after the call.
         */
        protected function ensure_oc_backup_directory_exists()
        {
            global $wp_filesystem;
            $backup_dir = dirname($this->oc_backup);
            if ($wp_filesystem->exists($backup_dir)) {
                return true;
            }
            return (bool) $wp_filesystem->mkdir($backup_dir);
        }

        /**
         * @param mixed $content Full file contents.
         * @return bool True when the contents contain FASTPIXEL_OC_MARKER (i.e. it's our drop-in).
         */
        protected function is_fastpixel_object_cache_content($content)
        {
            if (!is_string($content) || $content === '') {
                return false;
            }
            return strpos($content, self::FASTPIXEL_OC_MARKER) !== false;
        }

        /**
         * Expands every %%FASTPIXEL_OC_*%% token in the object-cache template. Two-pass:
         * quoted tokens (port/dbid/persistent/ttl/etc.) are replaced with raw PHP literals,
         * then string tokens (method/host/username/password/key_salt) are escaped for a
         * single-quoted PHP literal (backslashes and quotes).
         *
         * @param string $template Raw template contents from get_oc_template_path().
         * @param array  $settings Normalized settings coming out of normalize_object_cache_dropin_settings().
         * @return string Fully baked drop-in source ready to write to wp-content/object-cache.php.
         */
        protected function render_object_cache_dropin_template($template, array $settings)
        {
            $global_groups = $this->normalize_object_cache_group_list($settings['global_groups'] ?? []);
            $non_persistent_groups = $this->normalize_object_cache_group_list($settings['non_persistent_groups'] ?? []);

            $raw_replacements = [
                "'%%FASTPIXEL_OC_PORT%%'" => (string) (int) $settings['port'],
                "'%%FASTPIXEL_OC_DBID%%'" => (string) (int) $settings['dbid'],
                "'%%FASTPIXEL_OC_PERSISTENT%%'" => $settings['persistent'] ? 'true' : 'false',
                "'%%FASTPIXEL_OC_TTL%%'" => (string) (int) $settings['default_ttl'],
                "'%%FASTPIXEL_OC_CACHE_WP_ADMIN%%'" => $settings['cache_wp_admin'] ? 'true' : 'false',
                "'%%FASTPIXEL_OC_STORE_TRANSIENTS%%'" => $settings['store_transients'] ? 'true' : 'false',
                "'%%FASTPIXEL_OC_GLOBAL_GROUPS%%'" => var_export($global_groups, true),
                "'%%FASTPIXEL_OC_NON_PERSISTENT_GROUPS%%'" => var_export($non_persistent_groups, true),
            ];

            $template = str_replace(array_keys($raw_replacements), array_values($raw_replacements), $template);

            //the tokens sit inside single quotes: escape \ as well as ', or a value ending in \ breaks the drop-in
            $replacements = [
                '%%FASTPIXEL_OC_METHOD%%' => addcslashes((string) $settings['method'], "\\'"),
                '%%FASTPIXEL_OC_HOST%%' => addcslashes((string) $settings['host'], "\\'"),
                '%%FASTPIXEL_OC_USERNAME%%' => addcslashes((string) $settings['username'], "\\'"),
                '%%FASTPIXEL_OC_PASSWORD%%' => addcslashes((string) $settings['password'], "\\'"),
                '%%FASTPIXEL_OC_KEY_SALT%%' => addcslashes((string) $settings['key_salt'], "\\'"),
            ];

            return str_replace(array_keys($replacements), array_values($replacements), $template);
        }

        /**
         * Resolves the fastpixel_object_cache_* options / passed overrides into a fully
         * validated, type-cast settings array ready for render_object_cache_dropin_template().
         *
         * Applies port/host defaults (redis 6379, memcached 11211, unix socket → port 0) and
         * derives a per-site WP_CACHE_KEY_SALT when the site does not provide one.
         *
         * @param array $settings Optional overrides for the fastpixel_object_cache_* options.
         * @return array Normalized settings.
         */
        protected function normalize_object_cache_dropin_settings(array $settings = [])
        {
            $raw = [
                'method' => array_key_exists('method', $settings) ? $settings['method'] : $this->get_option('fastpixel_object_cache_method', 'redis'),
                'host' => array_key_exists('host', $settings) ? $settings['host'] : $this->get_option('fastpixel_object_cache_host', '127.0.0.1'),
                'port' => array_key_exists('port', $settings) ? $settings['port'] : $this->get_option('fastpixel_object_cache_port', ''),
                'username' => array_key_exists('username', $settings) ? $settings['username'] : $this->get_option('fastpixel_object_cache_username', ''),
                'password' => array_key_exists('password', $settings) ? $settings['password'] : $this->get_option('fastpixel_object_cache_password', ''),
                'dbid' => array_key_exists('dbid', $settings) ? $settings['dbid'] : $this->get_option('fastpixel_object_cache_dbid', 0),
                'persistent' => array_key_exists('persistent', $settings) ? $settings['persistent'] : $this->get_option('fastpixel_object_cache_persistent', true),
                'default_ttl' => array_key_exists('default_ttl', $settings)
                    ? $settings['default_ttl']
                    : (array_key_exists('default_lifetime', $settings)
                        ? $settings['default_lifetime']
                        : $this->get_option('fastpixel_object_cache_default_lifetime', 360)),
                'cache_wp_admin' => array_key_exists('cache_wp_admin', $settings) ? $settings['cache_wp_admin'] : $this->get_option('fastpixel_object_cache_cache_wp_admin', true),
                'store_transients' => array_key_exists('store_transients', $settings) ? $settings['store_transients'] : $this->get_option('fastpixel_object_cache_store_transients', true),
                'global_groups' => array_key_exists('global_groups', $settings) ? $settings['global_groups'] : $this->get_option('fastpixel_object_cache_global_groups', $this->get_default_object_cache_global_groups()),
                'non_persistent_groups' => array_key_exists('non_persistent_groups', $settings)
                    ? $settings['non_persistent_groups']
                    : (array_key_exists('do_not_cache', $settings)
                        ? $settings['do_not_cache']
                        : $this->get_option('fastpixel_object_cache_do_not_cache', $this->get_default_object_cache_non_persistent_groups())),
                'key_salt' => defined('WP_CACHE_KEY_SALT') ? WP_CACHE_KEY_SALT : '',
            ];

            $normalized = [];
            $normalized['method'] = $this->normalize_object_cache_method($raw['method']);
            $normalized['host'] = $this->normalize_object_cache_string($raw['host'], '127.0.0.1');
            $normalized['port'] = $this->normalize_object_cache_int($raw['port'], 0);
            $normalized['username'] = $this->normalize_object_cache_string($raw['username'], '');
            $normalized['password'] = $this->normalize_object_cache_string($raw['password'], '');
            $normalized['dbid'] = max(0, $this->normalize_object_cache_int($raw['dbid'], 0));
            $normalized['persistent'] = $this->normalize_object_cache_bool($raw['persistent'], true);
            $normalized['default_ttl'] = max(0, $this->normalize_object_cache_int($raw['default_ttl'], 360));
            $normalized['cache_wp_admin'] = $this->normalize_object_cache_bool($raw['cache_wp_admin'], true);
            $normalized['store_transients'] = $this->normalize_object_cache_bool($raw['store_transients'], true);
            $normalized['global_groups'] = $this->normalize_object_cache_group_list($raw['global_groups']);
            $normalized['non_persistent_groups'] = $this->normalize_object_cache_group_list($raw['non_persistent_groups']);
	    // generate generate key_salt is mandatory. Redis uses a guard for flushing db without keysalt.
            $normalized['key_salt'] = $this->normalize_object_cache_string($raw['key_salt'], '');
            if ($normalized['key_salt'] === '') {
                $normalized['key_salt'] = $this->build_default_object_cache_key_salt();
            }

            if ($normalized['host'] === '') {
                $normalized['host'] = '127.0.0.1';
            }
            if ($normalized['port'] <= 0) {
                $normalized['port'] = $normalized['method'] === 'memcached' ? 11211 : 6379;
            }
            if (strpos($normalized['host'], '/') === 0 || strpos($normalized['host'], 'unix://') === 0) {
                $normalized['port'] = 0;
            }

            return $normalized;
        }

        /**
         * Normalizes an object-cache method name to one of 'redis'/'memcached'/'disabled'.
         * "memcache" is aliased to "memcached"; unknown values default to redis.
         *
         * @param mixed $method
         * @return string
         */
        protected function normalize_object_cache_method($method)
        {
            $method = strtolower($this->normalize_object_cache_string($method, 'redis'));
            if ($method === 'memcache') {
                $method = 'memcached';
            }
            if (in_array($method, ['disabled', 'none', 'off', '0', 'false'], true)) {
                return 'disabled';
            }
            if (!in_array($method, ['redis', 'memcached'], true)) {
                $method = 'redis';
            }
            return $method;
        }

        /**
         * @return string[] Default WordPress cache groups treated as global (shared across
         *                  network sites) when the site has not supplied its own list.
         */
        protected function get_default_object_cache_global_groups()
        {
            return [
                'users',
                'userlogins',
                'useremail',
                'userslugs',
                'usermeta',
                'user_meta',
                'site-transient',
                'site-options',
                'site-lookup',
                'site-details',
                'blog-lookup',
                'blog-details',
                'blog-id-cache',
                'rss',
                'global-posts',
                'global-cache-test',
            ];
        }

        /**
         * @return string[] Default cache groups that should never be persisted to Redis/Memcached
         *                  (comments, counts, plugins, wc_session_id) — chatty and volatile.
         */
        protected function get_default_object_cache_non_persistent_groups()
        {
            return [
                'comment',
                'counts',
                'plugins',
                'wc_session_id',
            ];
        }

        /**
         * Normalizes any accepted shape (array, comma/newline string, JSON, PHP array()
         * literal) into a deduplicated, sanitized string[] of group names.
         *
         * @param mixed $value
         * @return string[]
         */
        protected function normalize_object_cache_group_list($value)
        {
            if (is_string($value)) {
                $value = $this->parse_object_cache_group_string($value);
            }
            if (!is_array($value)) {
                return [];
            }
            $list = array_values(array_filter(array_map([$this, 'sanitize_object_cache_group_name'], $value)));
            return array_values(array_unique($list));
        }

        /**
         * Parses a group-list string. Recognizes JSON arrays ([...]), var_export()-style
         * PHP arrays (array(...)), and plain comma/newline-separated lists.
         *
         * @param mixed $value
         * @return array
         */
        protected function parse_object_cache_group_string($value)
        {
            $value = trim((string) $value);
            if ($value === '') {
                return [];
            }

            if ($value[0] === '[') {
                $decoded = json_decode($value, true);
                if (is_array($decoded)) {
                    return $decoded;
                }
            }

            if (preg_match('/^\s*array\s*\(/i', $value)) {
                preg_match_all("/=>\s*'((?:\\\\.|[^'])*)'/", $value, $matches);
                if (!empty($matches[1])) {
                    return array_map('stripcslashes', $matches[1]);
                }
            }

            return preg_split("/[\r\n,]+/", $value);
        }

        /**
         * Sanitizes a single cache group name: colons are replaced with dashes and every
         * non [A-Za-z0-9_-] character is stripped.
         *
         * @param mixed $value
         * @return string
         */
        protected function sanitize_object_cache_group_name($value)
        {
            if (!is_scalar($value)) {
                return '';
            }

            $sanitized = str_replace(':', '-', trim((string) $value));
            $sanitized = preg_replace('/[^A-Za-z0-9_-]/', '', $sanitized);
            return is_string($sanitized) ? $sanitized : '';
        }

        /**
         * Coerces mixed truthy/falsy values into a strict bool. String forms
         * '1'/'true'/'yes'/'on' (case-insensitive) count as true, everything else falls back.
         *
         * @param mixed $value
         * @param bool  $default
         * @return bool
         */
        protected function normalize_object_cache_bool($value, $default = false)
        {
            if (is_bool($value)) {
                return $value;
            }
            if (is_numeric($value)) {
                return ((int) $value) === 1;
            }
            if (is_string($value)) {
                return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
            }
            return (bool) $default;
        }

        /**
         * @param mixed  $value
         * @param string $default
         * @return string Trimmed string, or the default when $value is non-scalar.
         */
        protected function normalize_object_cache_string($value, $default = '')
        {
            if (!is_scalar($value)) {
                return (string) $default;
            }
            return trim((string) $value);
        }

        /**
         * @param mixed $value
         * @param int   $default
         * @return int Integer coerced from $value, or the default when non-numeric/empty/null.
         */
        protected function normalize_object_cache_int($value, $default = 0)
        {
            if ($value === '' || $value === null) {
                return (int) $default;
            }
            if (is_numeric($value)) {
                return (int) $value;
            }
            return (int) $default;
        }

	/*
		Generate a keysalt as 'stable source'.

		We do not use a constant key such as 'fastpixel' to avoid collisions in the same Redis DB
		* */
        /**
         * Derives a per-site key salt from network_home_url()/home_url()/ABSPATH so multiple
         * FastPixel installs sharing a Redis DB never collide.
         *
         * @return string 'fastpixel-<12-hex-chars>'.
         */
        protected function build_default_object_cache_key_salt()
        {
            $seed = '';
            if (function_exists('is_multisite') && is_multisite() && function_exists('network_home_url')) {
                $seed = trim((string) network_home_url('/')); // more general for multisites
            } elseif (function_exists('home_url')) {
                $seed = trim((string) home_url('/'));
            }

	    // fallback
            if ($seed === '') {
                $seed = ABSPATH;
            }

            return 'fastpixel-' . substr(sha1($seed), 0, 12);
        }

        /**
         * Tells whether wp-config.php still defines WP_CACHE as true.
         *
         * @return bool False when it is false, missing, or wp-config.php cannot be read.
         */
        public function is_wp_cache_enabled_in_config(): bool
        {
            if (empty($this->wp_config_path) || !$this->init_wp_filesystem()) {
                return false;
            }
            global $wp_filesystem;
            $wp_config_content = $wp_filesystem->get_contents($this->wp_config_path);
            if (!is_string($wp_config_content) || !preg_match($this->match_regexp, $wp_config_content, $matches)) {
                return false;
            }
            return filter_var($matches[2], FILTER_VALIDATE_BOOLEAN);
        }

        /**
         * Flips (or inserts) the WP_CACHE define() in wp-config.php.
         *
         * When WP_CACHE already exists, its value is replaced when it disagrees with $var_value.
         * When missing, a new define() is inserted immediately before the require_once for
         * wp-settings.php. Writes are skipped when the file is not writable.
         *
         * @param bool $var_value True to enable WP_CACHE, false to disable/remove.
         * @return bool True when the file was rewritten, false otherwise (already correct or
         *              not writable).
         */
        public function update_config_file(bool $var_value)
        {
            if (empty($this->wp_config_path)) {
                return false;
            }
            //initializing filesystem
            global $wp_filesystem;
            if (empty($wp_filesystem) && file_exists(ABSPATH . '/wp-admin/includes/file.php')) {
                require_once ABSPATH . '/wp-admin/includes/file.php';
                WP_Filesystem();
            }
            if (!$wp_filesystem->is_file($this->wp_config_path) || !$wp_filesystem->is_writable($this->wp_config_path)) {
                return false;
            }
            $wp_config_content = $wp_filesystem->get_contents($this->wp_config_path);
            preg_match_all($this->match_regexp, $wp_config_content, $matches);
            $need_save = false;
            $var_value_str = $var_value == true ? 'true' : 'false';
            //checking if entry already exists
            if (!empty($matches[0][0]) && !empty($matches[2][0])) {
                //entry exists, checking status
                if (filter_var($matches[2][0], FILTER_VALIDATE_BOOLEAN) != $var_value) {
                    //need to update status
                    $wp_config_content_replaced = preg_replace($this->match_regexp, "$1define(\"" . self::FASTPIXEL_CACHE_VAR_NAME . "\", " . $var_value_str . ");", $wp_config_content);
                    $need_save = true;
                }
            } else {
                //need to add if not exist and if value equals to true
                if ($var_value == true) {
                    $wp_config_content_replaced = preg_replace('/(require_once\s*\(?\s*ABSPATH\s*\.\s*[\'|"]wp-settings.php[\'|"]\s*\)?\s*;)/i', "define(\"" . self::FASTPIXEL_CACHE_VAR_NAME . "\", " . $var_value_str . ");\r\n$1", $wp_config_content);
                    $need_save = true;
                }
            }
            if ($need_save) {
                $wp_filesystem->put_contents($this->wp_config_path, $wp_config_content_replaced);
                return true;
            }
            return false;
        }

        /**
         * Ensures the full cache directory chain for $url exists on disk (creating each
         * segment via WP_Filesystem when missing) and returns the leaf path.
         *
         * @param string|FASTPIXEL_Url $url
         * @param string               $vary_key
         * @param bool                 $is_mobile
         * @return string|false Absolute path to the leaf directory, false on failure.
         */
        public function check_path($url, $vary_key = '', $is_mobile = false) {
            //initializing filesystem
            global $wp_filesystem;
            if (empty($wp_filesystem) && file_exists(ABSPATH . '/wp-admin/includes/file.php')) {
                require_once ABSPATH . '/wp-admin/includes/file.php';
                WP_Filesystem();
            }
            $cache_dir = $this->get_cache_dir();
            // Make sure we can read/write files to cache dir parent
            if (!$wp_filesystem->exists(dirname($cache_dir))) {
                if (!$wp_filesystem->mkdir(dirname($cache_dir))) {
                    // Can not cache!
                    return false;
                }
            }
            // Make sure we can read/write files to cache dir
            if (!$wp_filesystem->exists($cache_dir)) {
                if (!$wp_filesystem->mkdir($cache_dir)) {
                    // Can not cache!
                    return false;
                }
            }
            if (!is_a($url, 'FASTPIXEL\FASTPIXEL_Url')) {
                $url = new FASTPIXEL_Url($url);
            }
            $dirs = explode(DIRECTORY_SEPARATOR, $this->get_cache_relative_path($url, $vary_key, $is_mobile));
            $path = $cache_dir;
            foreach ($dirs as $dir) {
                if (!empty($dir)) {
                    $path .= DIRECTORY_SEPARATOR . $dir;
                    if (!$wp_filesystem->exists($path)) {
                        if (!$wp_filesystem->mkdir($path)) {
                            // Can not cache!
                            return false;
                        }
                    }
                }
            }
            return $path;
        }
        /**
         * Writes or deletes the error.json file that records the last optimizer error for
         * a URL/variant.
         *
         * @param string|FASTPIXEL_Url $url
         * @param string               $action    'add' to write $data, 'delete' to remove.
         * @param array                $data      Payload for 'add'.
         * @param string               $vary_key  Optional variant key.
         * @param bool                 $is_mobile
         * @return bool True on success (also when the file was already absent for 'delete'),
         *              false when the destination path cannot be resolved.
         */
        public function error_file($url, $action = 'add', $data = [], $vary_key = '', $is_mobile = false) {
            //initializing filesystem
            global $wp_filesystem;
            if (empty($wp_filesystem) && file_exists(ABSPATH . '/wp-admin/includes/file.php')) {
                require_once ABSPATH . '/wp-admin/includes/file.php';
                WP_Filesystem();
            }
            $path = $this->check_path($url, $vary_key, $is_mobile);
            if (!$path) {
                return false;
            }
            $error_path = $path . DIRECTORY_SEPARATOR. 'error.json';
            switch ($action) {
                case 'add':
                    $wp_filesystem->put_contents($error_path, wp_json_encode($data));
                    break;
                case 'delete':
                    if ($wp_filesystem->exists($error_path)) {
                        wp_delete_file($error_path);
                    }
                    break;
            }
            return true;
        }

        /**
         * Writes $content to a temp file, verifies the on-disk size matches the expected
         * byte count (retrying via clearstatcache to survive filesystem stat lag), optionally
         * sets the mtime, then rename()s it into place. Guarantees readers never see a
         * partially written cache file.
         *
         * @param string   $target_path         Final destination path.
         * @param string   $content             File contents.
         * @param int|null $modified_time       Optional mtime to touch on the temp file.
         * @param int      $max_size_checks     Number of stat retries before giving up.
         * @param int      $size_check_sleep_us Microseconds to sleep between stat retries.
         * @return bool True when the swap completed and the file is visible at $target_path.
         */
        public function atomic_write_file($target_path, $content, $modified_time = null, $max_size_checks = 5, $size_check_sleep_us = 20000)
        {
            if (!is_string($target_path) || $target_path === '') {
                return false;
            }
            $tmp_path = $target_path . '.part.' . uniqid('', true);
            $expected_size = strlen((string) $content);

            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- required for atomic file write with LOCK_EX.
            $written = @file_put_contents($tmp_path, $content, LOCK_EX);
            if ($written === false || (int) $written !== $expected_size) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_unlink -- cleanup temporary file.
                @unlink($tmp_path);
                return false;
            }

            $actual_size = false;
            for ($i = 0; $i < $max_size_checks; $i++) {
                clearstatcache(true, $tmp_path);
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_filesize -- validating written bytes before publish.
                $actual_size = @filesize($tmp_path);
                if ($actual_size !== false && (int) $actual_size === $expected_size) {
                    break;
                }
                if ($i < ($max_size_checks - 1)) {
                    usleep($size_check_sleep_us);
                }
            }
            if ($actual_size === false || (int) $actual_size !== $expected_size) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_unlink -- cleanup temporary file on size mismatch.
                @unlink($tmp_path);
                return false;
            }

            if ($modified_time !== null) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- preserve modified time for cache age checks.
                @touch($tmp_path, (int) $modified_time);
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rename -- atomic swap to avoid serving partially written files.
            if (!@rename($tmp_path, $target_path)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_unlink -- cleanup temporary file on rename failure.
                @unlink($tmp_path);
                return false;
            }
            clearstatcache(true, $target_path);
            return true;
        }

        /**
         * Reads a WordPress option, transparently routing to site options on multisite.
         * Returns false when the appropriate get_option/get_site_option function is not
         * available (i.e. WP not loaded yet).
         *
         * @param string $option_name
         * @param mixed  $default
         * @return mixed
         */
        public function get_option($option_name, $default = false)
        {
            if (is_multisite()) {
                if (function_exists('get_site_option')) {
                    return get_site_option($option_name, $default);
                } else {
                    return false;
                }
            }
            if (function_exists('get_option')) {
                return get_option($option_name, $default);
            } else {
                return false;
            }
        }
        /**
         * Pushes the current fastpixel_exclusions option into the config model and writes
         * config.json so advanced-cache.php sees the fresh list before WP is loaded.
         *
         * @return void
         */
        public function sync_exclusions_to_config()
        {
            $config = FASTPIXEL_Config_Model::get_instance();
            $config->set_option('fastpixel_exclusions', sanitize_text_field($this->get_option('fastpixel_exclusions')));
            $config->save_file();
        }
        /**
         * Writes a WordPress option, routing to update_site_option on multisite.
         *
         * @param string    $option_name
         * @param mixed     $option_value
         * @param bool|null $autoload     Passed through to update_option (non-multisite only).
         * @return bool
         */
        public function update_option($option_name, $option_value, $autoload = null)
        {
            if (is_multisite()) {
                if (function_exists('update_site_option')) {
                    return update_site_option($option_name, $option_value);
                } else {
                    return false;
                }
            }
            if (function_exists('update_option')) {
                return update_option($option_name, $option_value, $autoload);
            } else {
                return false;
            }
        }
        /**
         * Deletes a WordPress option, routing to delete_site_option on multisite.
         *
         * @param string $option_name
         * @return bool
         */
        public function delete_option($option_name)
        {
            if (is_multisite()) {
                if (function_exists('delete_site_option')) {
                    return delete_site_option($option_name);
                } else {
                    return false;
                }
            }
            if (function_exists('delete_option')) {
                return delete_option($option_name);
            } else {
                return false;
            }
        }

        /**
         * Cheap sniff test: is the buffer a complete HTML document worth caching?
         *
         * @param string $buffer
         * @return bool True when the buffer contains a closing </html> or </body> tag.
         */
        public function valid_html($buffer)
        {
            if (empty($buffer)) {
                return false;
            }
            if (stripos($buffer, '</html>') !== false || stripos($buffer, '</body>') !== false) {
                return true;
            }
            return false;
        }

        /**
         * Passthrough wrapper for esc_url() that returns the URL unchanged when WordPress
         * is not yet loaded.
         *
         * @param string $url
         * @return string
         */
        public function esc_url($url) {
            if (function_exists('esc_url')) {
                return esc_url($url);
            }
            return $url;
        }

        /**
         * Passthrough wrapper for sanitize_text_field() that returns the raw value when
         * WordPress is not yet loaded.
         *
         * @param string $field
         * @return string
         */
        public function sanitize_text_field($field) {
            if (function_exists('sanitize_text_field')) {
                return sanitize_text_field($field);
            }
            return $field;
        }

        /**
         * Splits a textarea value into trimmed, non-empty lines, accepting \r\n, \r and \n endings.
         *
         * @param mixed $raw
         * @return string[]
         */
        public function split_lines($raw): array
        {
            if (!is_string($raw)) {
                return [];
            }
            $lines = array_map('trim', preg_split('/\r\n|\r|\n/', $raw));
            return array_values(array_filter($lines, function ($line) {
                return $line !== '';
            }));
        }

        /**
         * Login detection that works before WordPress is loaded (advanced-cache.php path):
         * checks the FASTPIXEL_LOGGED_IN_COOKIE / LOGGED_IN_COOKIE cookies, then any
         * cookie starting with wordpress_logged_in_.
         *
         * @return bool
         */
        public function user_is_logged_in()
        {
            if (function_exists('is_user_logged_in')) {
                return is_user_logged_in();
            }
            $login_cookies = array(defined('FASTPIXEL_LOGGED_IN_COOKIE') ? FASTPIXEL_LOGGED_IN_COOKIE : (defined('LOGGED_IN_COOKIE') ? LOGGED_IN_COOKIE : ''));
            foreach ($login_cookies as $l_cookie) {
                if (!empty($_COOKIE[$l_cookie])) {
                    return true;
                }
            }
            $logged = false;
            foreach ($_COOKIE as $key => $value) {
                if (strpos($key, "wordpress_logged_in_") !== false) {
                    $logged = true;
                }
            }
            return $logged;
        }

        /**
         * Adds UTM tracking parameters to a link pointing to the FastPixel website.
         *
         * @param string $url      Target url, it can already have a query string and/or a fragment.
         * @param string $campaign utm_campaign value, naming the place inside the plugin where the link is displayed.
         * @return string
         */
        public static function utm_link($url, $campaign)
        {
            return add_query_arg([
                'utm_source'   => 'plugin',
                'utm_medium'   => 'fastpixel',
                'utm_campaign' => $campaign,
            ], $url);
        }
    }

    new FASTPIXEL_Functions();
}
