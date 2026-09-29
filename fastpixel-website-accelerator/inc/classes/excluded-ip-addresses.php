<?php
/**
 * Excludes the current request from cache serving/generation when the client
 * IP appears in the plugin's IP blocklist.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Excluded_IP_Addresses')) {
    /**
     * IP-address based cache exclusion rule.
     *
     * Resolves the visitor IP from the request headers (HTTP_CLIENT_IP,
     * HTTP_X_FORWARDED_FOR - first entry, then REMOTE_ADDR) and returns
     * true when that IP matches the built-in $excluded_ip_addresses list
     * (currently the CookieYes scanner probes).
     *
     * Singleton via get_instance(); constructor also assigns self::$instance.
     * Only IPv4 addresses are supported (no CIDR / range matching, no IPv6).
     *
     * Hooks registered:
     *  - fastpixel/init/excluded                    (priority 9)
     *  - fastpixel/is_cache_request_allowed/excluded (priority 10)
     *
     * The file self-instantiates a single instance at the bottom on include.
     */
    class FASTPIXEL_Excluded_IP_Addresses
    {
        /** @var bool When true, debug messages are emitted via FASTPIXEL_Debug. */
        protected $debug = false;
        /** @var self|null Shared singleton instance. */
        public static $instance;
        /** @var FASTPIXEL_Functions Helper wrapper around WordPress option / sanitization APIs. */
        protected $functions;
        /** @var FASTPIXEL_Config_Model Cache-friendly option store used before WP is loaded. */
        protected $config;
        /** @var string|null IPv4 address resolved from the incoming request headers. */
        protected $current_request_ip;
        /**
         * Baseline IP blocklist. IPv4 only; matched as exact strings via in_array().
         *
         * @var string[]
         */
        protected $excluded_ip_addresses = [ //only IPv4 should be used for now
            '3.248.28.214', //cookieyes, from https://www.cookieyes.com/documentation/whitelisting-cookieyes-scanner/
            '54.77.122.154', //cookieyes, from https://www.cookieyes.com/documentation/whitelisting-cookieyes-scanner/
        ];

        /**
         * Registers the exclusion filters, resolves the client IP once, and
         * captures the singleton reference.
         */
        public function __construct()
        {
            self::$instance = $this;
            //initializing functions and config
            $this->functions = FASTPIXEL_Functions::get_instance();
            $this->config = FASTPIXEL_Config_Model::get_instance();
            add_filter('fastpixel/init/excluded', [$this, 'is_excluded'], 9, 2); //check on page request
            add_filter('fastpixel/is_cache_request_allowed/excluded', [$this, 'is_excluded'], 10, 2); //additional check on cache request
            $this->get_current_request_ip();
        }

        /**
         * Returns the shared singleton instance, creating it if needed.
         *
         * @return self
         */
        public static function get_instance()
        {
            if (empty(self::$instance)) {
                self::$instance = new self();
            }
            return self::$instance;
        }

        /**
         * Populates $current_request_ip from the first available header,
         * preferring HTTP_CLIENT_IP, then the first entry of
         * HTTP_X_FORWARDED_FOR, then REMOTE_ADDR.
         *
         * @return void
         */
        protected function get_current_request_ip() {
            if (!empty($_SERVER['HTTP_CLIENT_IP'])) {
                $this->current_request_ip = $_SERVER['HTTP_CLIENT_IP'];
            } elseif (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
                $ip_list = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
                $this->current_request_ip = trim(reset($ip_list));
            } elseif (!empty($_SERVER['REMOTE_ADDR'])) {
                $this->current_request_ip = $_SERVER['REMOTE_ADDR'];
            }
        }

        /**
         * Filter callback that returns true when the resolved client IP is
         * on the blocklist.
         *
         * @param bool          $excluded Current exclusion status; short-circuits when already true.
         * @param FASTPIXEL_Url $url      URL wrapper for the current request (unused).
         * @return bool True when the client IP is on the blocklist, otherwise the incoming status.
         */
        public function is_excluded($excluded, $url)
        {
            if ($excluded == true) {
                return $excluded;
            }
            if (in_array($this->current_request_ip, $this->excluded_ip_addresses)) {
                $excluded = true;
            }
            return $excluded;
        }
    }
    new FASTPIXEL_Excluded_IP_Addresses();
}
