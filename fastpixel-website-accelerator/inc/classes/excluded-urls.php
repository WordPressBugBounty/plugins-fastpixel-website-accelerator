<?php
/**
 * Excludes the current request from the cache pipeline based on the URL
 * path itself: the user-editable URL exclusion list, trailing-slash policy
 * mismatches, and the WPML default-language homepage redirect case.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Excluded_Urls')) {
    /**
     * URL path based cache exclusion rule.
     *
     * Three independent filter callbacks share the class:
     *  - is_excluded(): merges $default_url_exclusions with the
     *    "fastpixel_exclusions" option (also filtered by
     *    "fastpixel_exclude_url"). Entries containing "*" are compiled into
     *    a case-insensitive regex against the request path; other entries
     *    are compared as exact strings after both sides are lower-cased and
     *    trailing slashes are trimmed (except for "/" itself).
     *  - is_excluded_by_trailing_slash(): honours the
     *    "fastpixel_force_trailing_slash" option, marking the request as
     *    excluded when the option and the path disagree on the trailing
     *    slash. Skipped on the home URL and on multisite installs.
     *  - is_excluded_by_wpml(): excludes the site root when WPML is set to
     *    use a directory for the default language so "/" can redirect to
     *    "/en/" instead of being served from cache.
     *
     * Two admin-side helpers reuse is_excluded() by wrapping raw URL
     * strings into a FASTPIXEL_Url before delegating: admin_check_is_excluded()
     * for cache status/purge UI and admin_bar_check_url_is_excluded() for
     * the admin bar "Purge this" button.
     *
     * Singleton via get_instance(); constructor also assigns self::$instance.
     *
     * Hooks registered:
     *  - fastpixel/init/excluded                                (priority 13, is_excluded)
     *  - fastpixel/is_cache_request_allowed/excluded            (priority 13, is_excluded)
     *  - fastpixel/init/excluded                                (priority 8,  is_excluded_by_trailing_slash)
     *  - fastpixel/init/excluded                                (priority 14, is_excluded_by_wpml)
     *  - fastpixel/backend_functions/cache_status_display/excluded (admin only, priority 13)
     *  - fastpixel/backend/purge/single/post/is_excluded           (admin only, priority 13)
     *  - fastpixel/backend/purge/single/term/is_excluded           (admin only, priority 13)
     *  - fastpixel/backend/purge/single/by_url/excluded            (admin only, priority 13)
     *  - fastpixel/admin_bar/purge_this_button_exclude            (priority 20)
     *  - fastpixel/rest-api/excluded                              (priority 13)
     *
     * The file self-instantiates a single instance at the bottom on include.
     */
    class FASTPIXEL_Excluded_Urls
    {
        /** @var bool When true, debug messages are emitted via FASTPIXEL_Debug. */
        protected $debug = false;
        /** @var self|null Shared singleton instance. */
        public static $instance;
        /** @var FASTPIXEL_Functions Helper wrapper around WordPress option / sanitization APIs. */
        protected $functions;
        /** @var FASTPIXEL_Config_Model Cache-friendly option store used before WP is loaded. */
        protected $config;
        /**
         * Baseline URL path exclusions active out of the box. Compared as
         * exact strings (case-insensitively, after trimming trailing slashes)
         * against $url->get_path().
         *
         * @var string[]
         */
        protected $default_url_exclusions = [
            '/robots.txt',
            '/.htaccess',
            '/favicon.ico',
        ];

        /**
         * Registers all URL-related exclusion filters and captures the
         * singleton reference. Admin-only filters are only bound when
         * is_admin() is true.
         */
        public function __construct()
        {
            self::$instance = $this;
            //initializing functions and config
            $this->functions = FASTPIXEL_Functions::get_instance();
            $this->config = FASTPIXEL_Config_Model::get_instance();
            add_filter('fastpixel/init/excluded', [$this, 'is_excluded'], 13, 2);
            add_filter('fastpixel/is_cache_request_allowed/excluded', [$this, 'is_excluded'], 13, 2);
            add_filter('fastpixel/init/excluded', [$this, 'is_excluded_by_trailing_slash'], 8, 2);
            add_filter('fastpixel/init/excluded', [$this, 'is_excluded_by_wpml'], 14, 2);
            if (is_admin()) {
                add_filter('fastpixel/backend_functions/cache_status_display/excluded', [$this, 'admin_check_is_excluded'], 13, 2);
                add_filter('fastpixel/backend/purge/single/post/is_excluded', [$this, 'admin_check_is_excluded'], 13, 2);
                add_filter('fastpixel/backend/purge/single/term/is_excluded', [$this, 'admin_check_is_excluded'], 13, 2);
                add_filter('fastpixel/backend/purge/single/by_url/excluded', [$this, 'admin_check_is_excluded'], 13, 2);
            }
            add_filter('fastpixel/admin_bar/purge_this_button_exclude', [$this, 'admin_bar_check_url_is_excluded'], 20, 2);
            add_filter('fastpixel/rest-api/excluded', [$this, 'is_excluded'], 13, 2);
        }

        /**
         * Returns the shared singleton instance, creating it if needed.
         *
         * @return self
         */
        public static function get_instance()
        {
            if (empty(self::$instance)) {
                self::$instance = new FASTPIXEL_Excluded_Urls();
            }
            return self::$instance;
        }

        /**
         * Filter callback that returns true when the current request path
         * matches an entry in the merged default+user URL exclusion list.
         *
         * Entries containing "*" are treated as wildcard patterns and
         * compiled to a case-insensitive regex; plain entries are compared
         * as exact strings after both sides are lower-cased and their
         * trailing slash removed (except "/").
         *
         * @param bool          $excluded Current exclusion status; short-circuits when already true.
         * @param FASTPIXEL_Url $url      URL wrapper for the current request.
         * @return bool True on a match, false otherwise.
         */
        public function is_excluded($excluded, $url) {
            if ($excluded == true) {
                return $excluded;
            }
            /**
             * checking excluded urls
             */
            if (function_exists('get_option')) {
                $user_url_exclusions = $this->functions->get_option('fastpixel_exclusions');
                $url_exclusions = explode(chr(13), $user_url_exclusions);
            } else {
                $user_url_exclusions = $this->config->get_option('fastpixel_exclusions');
                $url_exclusions = explode(" ", $user_url_exclusions);
            }
            $url_exclusions = array_merge($this->default_url_exclusions, $url_exclusions);
            $excluded_urls = array_filter(apply_filters('fastpixel_exclude_url', $url_exclusions));
            foreach ($excluded_urls as $excluded_url) {
                $excluded_url = trim($excluded_url);
                if (!empty($excluded_url)) {
                    //regular expression match, for now we wil support only *
                    if (preg_match('/\*/', $excluded_url)) {
                        $prepared_req_url = $url->get_path() != '/' ? strtolower(rtrim($url->get_path(), '/')) . '/' : '/';
                        $pattern = '/' . preg_replace('/\\\\?\*/i', '.*?', preg_quote($excluded_url, '/')) . '/';
                        if ($this->debug) {
                            FASTPIXEL_Debug::log('Excluded Urls regexp: url', $prepared_req_url);
                            FASTPIXEL_Debug::log('Excluded Urls regexp: pattern', $pattern);
                            FASTPIXEL_Debug::log('Excluded Urls regexp: match', preg_match($pattern, $prepared_req_url));
                        }
                        if (!empty($prepared_req_url) && preg_match($pattern, $prepared_req_url)) {
                            return true;
                        }
                    } else {
                        $prepared_exc_url = $excluded_url != '/' ? strtolower(rtrim($excluded_url, '/')) : '/';
                        $prepared_req_url = $url->get_path() != '/' ? strtolower(rtrim($url->get_path(), '/')) : '/';
                        if ($this->debug) {
                            FASTPIXEL_Debug::log('Excluded Urls direct: excluded_url', $prepared_exc_url);
                            FASTPIXEL_Debug::log('Excluded Urls direct: requested_url', $prepared_req_url);
                            FASTPIXEL_Debug::log('Excluded Urls direct: match', $prepared_req_url == $prepared_exc_url);
                        }
                        if (!empty($prepared_req_url) && $prepared_req_url == $prepared_exc_url) {
                            return true;
                        }
                    }
                }
            }
            return false;
        }

        /**
         * Admin filter callback that wraps a raw URL string in a
         * FASTPIXEL_Url and forwards it to is_excluded(). Used by the cache
         * status display and by the single post/term/URL purge paths.
         *
         * @param bool                $status Current exclusion status; short-circuits when already true.
         * @param array<string,mixed> $args   Filter args; must expose a "url" key.
         * @return bool True when the wrapped URL is excluded, otherwise the incoming status.
         */
        public function admin_check_is_excluded($status, $args) {
            if ($status) {
                return $status;
            }
            if (!empty($args['url'])) {
                $url = new FASTPIXEL_Url($args['url']);
                $status = $this->is_excluded($status, $url);
            }
            return $status; 
        }

        /**
         * Filter callback for the admin bar "Purge this" button. Wraps the
         * button's target URL in a FASTPIXEL_Url and delegates to
         * is_excluded(); returns false when no URL is supplied so the button
         * still renders in a safe state.
         *
         * @param bool                $status Current exclusion status; short-circuits when already true.
         * @param array<string,mixed> $args   Filter args; must expose a "url" key.
         * @return bool True when the URL is excluded, false when no URL was provided.
         */
        public function admin_bar_check_url_is_excluded($status, $args) {
            if ($status) {
                return $status;
            }
            if (empty($args['url'])) {
                return false;
            }
            $url = new FASTPIXEL_Url($args['url']);
            $status = $this->is_excluded($status, $url);
            return $status;
        }

        /**
         * Filter callback that enforces the site-wide trailing-slash
         * policy ("fastpixel_force_trailing_slash").
         *
         * Skipped on the site root (is_home()) and on multisite installs.
         * When the policy is "force trailing slash" and the request path
         * lacks one, or when the policy is "no trailing slash" and the path
         * has one, the request is marked as excluded so the browser is
         * redirected to the canonical form before the cache is engaged.
         *
         * @param bool          $excluded Current exclusion status; short-circuits when already true.
         * @param FASTPIXEL_Url $url      URL wrapper for the current request.
         * @return bool True when the request URL breaks the trailing-slash policy.
         */
        public function is_excluded_by_trailing_slash($excluded, $url) {
            if ($excluded == true) {
                return $excluded;
            }
            if (!$this->is_home()) {
                //temporary solution, if multisite then skip check
                if (is_multisite()) {
                    return $excluded;
                }
                $force = $this->config->get_option('fastpixel_force_trailing_slash');
                if ($force && !preg_match('/\/$/', $url->get_path())) { //case when we need to force trailing slash and url does not have it
                    return true;
                }
                if (!$force && preg_match('/\/$/', $url->get_path())) { //case when we need to force no trailing slash and url has it
                    return true;
                }
            }
            return false;
        }

        /**
         * Filter callback that excludes the site root when WPML is set to
         * serve the default language from a directory (e.g. "/en/"), so the
         * front-end can redirect "/" to the language directory before the
         * cache layer answers.
         *
         * @param bool          $excluded Current exclusion status; short-circuits when already true.
         * @param FASTPIXEL_Url $url      URL wrapper for the current request (unused).
         * @return bool True on the site root when the WPML directory option is on, false otherwise.
         */
        public function is_excluded_by_wpml($excluded, $url)
        {
            if ($excluded == true) {
                return $excluded;
            }
            /**
             * checking excluded urls
             */

            $use_directory = $this->config->get_option('fastpixel_wpml_use_directory_for_default_language');
            if ($use_directory && $this->is_home()) {
                return true; //we need to redirect homepage to directory, example / -> /en/
            }
            return false;
        }

        /**
         * True when the current REQUEST_URI is exactly "/". Used to skip
         * trailing-slash normalization on the home URL and to gate the WPML
         * default-language directory redirect.
         *
         * @return bool
         */
        protected function is_home()
        {
            if (!empty($_SERVER['REQUEST_URI']) && $_SERVER['REQUEST_URI'] == '/') {
                return true;
            }
            return false;
        }
    }
    new FASTPIXEL_Excluded_Urls();
}
