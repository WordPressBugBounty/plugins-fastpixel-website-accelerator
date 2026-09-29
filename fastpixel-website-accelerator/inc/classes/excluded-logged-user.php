<?php
/**
 * Excludes logged-in visitors from the cached page pipeline when the
 * "display cached pages for logged users" option is disabled.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Excluded_Logged_User')) {
    /**
     * Logged-in user based cache exclusion rule.
     *
     * Returns true when the visitor is currently authenticated (via
     * FASTPIXEL_Functions::user_is_logged_in()) AND the
     * "fastpixel_display_cached_for_logged" option is unchecked. When the
     * option is enabled, logged-in visitors continue to receive cached pages.
     *
     * Singleton via get_instance(); constructor also assigns self::$instance.
     *
     * Hooks registered:
     *  - fastpixel/init/excluded                    (priority 12)
     *  - fastpixel/is_cache_request_allowed/excluded (priority 12)
     *
     * The file self-instantiates a single instance at the bottom on include.
     */
    class FASTPIXEL_Excluded_Logged_User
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
         * Registers the exclusion filters and captures the singleton reference.
         */
        public function __construct()
        {
            self::$instance = $this;
            //initializing functions and config
            $this->functions = FASTPIXEL_Functions::get_instance();
            $this->config = FASTPIXEL_Config_Model::get_instance();
            add_filter('fastpixel/init/excluded', [$this, 'is_excluded'], 12, 2);
            add_filter('fastpixel/is_cache_request_allowed/excluded', [$this, 'is_excluded'], 12, 2);
        }

        /**
         * Returns the shared singleton instance, creating it if needed.
         *
         * @return self
         */
        public static function get_instance()
        {
            if (empty(self::$instance)) {
                self::$instance = new FASTPIXEL_Excluded_Logged_User();
            }
            return self::$instance;
        }

        /**
         * Filter callback that returns true for authenticated visitors when
         * caching for logged-in users is disabled by the site owner.
         *
         * @param bool          $excluded Current exclusion status; short-circuits when already true.
         * @param FASTPIXEL_Url $url      URL wrapper for the current request (unused).
         * @return bool True when the visitor is logged in and the option denies cached delivery.
         */
        public function is_excluded($excluded, $url) {
            if ($excluded == true) {
                return $excluded;
            }
            /**
             * do not serve cached pages for logged in users if enabled
             */
            if ($this->functions->user_is_logged_in() && !$this->config->get_option('fastpixel_display_cached_for_logged')) {
                return true;
            }
            return false;
        }
    }
    new FASTPIXEL_Excluded_Logged_User();
}
