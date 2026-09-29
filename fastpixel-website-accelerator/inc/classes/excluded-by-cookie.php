<?php
/**
 * Excludes the current request from cache serving/generation when a matching
 * cookie is present.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Excluded_By_Cookie')) {
    /**
     * Cookie-based cache exclusion rule.
     *
     * Marks a request as excluded when any cookie in the exclusion list is
     * present in $_COOKIE. Two sources are merged:
     *  - $default_cookies: baked-in cookies always monitored (currently the
     *    BuddyForms referral cookie). A value of null means "presence check
     *    only"; a scalar means "match exact value".
     *  - The "fastpixel_cookie_exclusions" option, a newline/whitespace
     *    separated list of cookie names (values on user-supplied entries are
     *    ignored on purpose, see get_excluded_cookies()).
     *
     * Singleton via get_instance(); the constructor also assigns
     * self::$instance so the "new self" at the bottom of the file registers
     * itself as the canonical instance.
     *
     * Hooks registered:
     *  - fastpixel/init/excluded                    (priority 11)
     *  - fastpixel/is_cache_request_allowed/excluded (priority 11)
     *  - fastpixel/rest-api/excluded                (priority 11)
     *
     * The file self-instantiates a single instance at the bottom on include.
     */
    class FASTPIXEL_Excluded_By_Cookie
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
         * Baseline cookie exclusions active out of the box.
         *
         * Format: [cookie_name => expected_value|null]. A null value means
         * "any presence of the cookie triggers the exclusion".
         *
         * @var array<string, string|null>
         */
        protected $default_cookies = [
            'bfw_ref_cookie_set' => null
        ];

        /**
         * Registers the exclusion filters and captures the singleton reference.
         */
        public function __construct()
        {
            self::$instance = $this;
            //initializing functions and config
            $this->functions = FASTPIXEL_Functions::get_instance();
            $this->config = FASTPIXEL_Config_Model::get_instance();
            add_filter('fastpixel/init/excluded', [$this, 'is_excluded'], 11, 2);
            add_filter('fastpixel/is_cache_request_allowed/excluded', [$this, 'is_excluded'], 11, 2);
            add_filter('fastpixel/rest-api/excluded', [$this, 'is_excluded'], 11, 2);
        }

        /**
         * Returns the shared singleton instance, creating it if needed.
         *
         * @return self
         */
        public static function get_instance()
        {
            if (empty(self::$instance)) {
                self::$instance = new FASTPIXEL_Excluded_By_Cookie();
            }
            return self::$instance;
        }

        /**
         * Filter callback that decides whether the current request must
         * bypass the cache because a monitored cookie is present.
         *
         * A cookie with a null expected value matches on mere presence.
         * A cookie with a non-null expected value matches only when
         * $_COOKIE holds the exact same string value.
         *
         * @param bool          $excluded Current exclusion status; short-circuits when already true.
         * @param FASTPIXEL_Url $url      URL wrapper for the current request (unused).
         * @return bool True when a monitored cookie matches, false otherwise.
         */
        public function is_excluded($excluded, $url) {
            if ($excluded == true) {
                return $excluded;
            }

            foreach ($this->get_excluded_cookies() as $cookie_name => $cookie_value) {
                if (!array_key_exists($cookie_name, $_COOKIE)) {
                    continue;
                }

                if ($cookie_value !== null && (string) $_COOKIE[$cookie_name] !== (string) $cookie_value) {
                    continue;
                }

                return true;
            }

            return false;
        }

        /**
         * Builds the merged cookie exclusion list.
         *
         * Reads the "fastpixel_cookie_exclusions" option (falling back to
         * FASTPIXEL_Config_Model when WordPress is not yet loaded), splits it
         * on newline/whitespace, and merges each entry into $default_cookies.
         * User-provided entries are always stored with a null expected value
         * (presence check only), even if the user typed "name=value".
         *
         * @return array<string, string|null> Map of cookie name to expected value (null = presence check).
         */
        protected function get_excluded_cookies(): array
        {
            if (function_exists('get_option')) {
                $raw_cookies = $this->functions->get_option('fastpixel_cookie_exclusions', '');
            } else {
                $raw_cookies = $this->config->get_option('fastpixel_cookie_exclusions');
            }

            $cookies = $this->default_cookies;
            $rows = preg_split('/[\r\n\s]+/', trim((string) $raw_cookies));
            if (!is_array($rows)) {
                return $cookies;
            }

            foreach ($rows as $row) {
                $row = trim((string) $row);
                if ($row === '') {
                    continue;
                }

                $parts = explode('=', $row, 2);
                $cookie_name = trim((string) $parts[0]);
                if ($cookie_name === '') {
                    continue;
                }

                // User-defined cookie exclusions are presence-based even if a value is provided.
                $cookies[$cookie_name] = null;
            }

            return $cookies;
        }
    }
    new FASTPIXEL_Excluded_By_Cookie();
}
