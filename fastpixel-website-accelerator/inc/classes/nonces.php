<?php
/**
 * FastPixel WordPress nonce lifetime extender.
 *
 * Cached HTML pages contain nonces that would otherwise expire in 24 hours;
 * this class extends their validity window to 30 days for anonymous
 * front-end requests so that cached pages remain usable for the full cache
 * lifetime handled in {@see FASTPIXEL_Cache_Files::handle_cache_file()}.
 *
 * @package FASTPIXEL
 */

namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Nonces')) {
    /**
     * Extends the WP `nonce_life` filter to 30 days for anonymous front-end
     * requests.
     *
     * Singleton (see {@see self::get_instance()}) and self-instantiated at
     * the bottom of this file. On construction it hooks `nonce_life` at
     * priority 99999 and returns the default value when the visitor is
     * logged in or the referrer indicates a wp-admin origin.
     */
    class FASTPIXEL_Nonces
    {
        /** @var self|null Singleton instance. */
        public static $instance;
        /** @var FASTPIXEL_Functions */
        protected $functions;
        /** @var int Extended nonce lifetime in seconds (30 days). */
        protected $life_time = 3600 * 24 * 30;

        /**
         * Wires the `nonce_life` filter that extends the default WordPress
         * lifetime for anonymous front-end requests.
         *
         * @return void
         */
        public function __construct()
        {
            self::$instance = $this;
            $this->functions = FASTPIXEL_Functions::get_instance();
            //setting nonce life time to 30 days
            add_filter('nonce_life', function ($time, $action) {
                $referer = empty($_SERVER["HTTP_REFERER"]) ? '' : $_SERVER["HTTP_REFERER"];
                if ($this->functions->user_is_logged_in() || preg_match('/wp-admin/', $referer)) {
                    return $time;
                }
                return $this->life_time;
            }, 99999, 2);
        }

        /**
         * Singleton accessor.
         *
         * @return self
         */
        public static function get_instance()
        {
            if (empty(self::$instance)) {
                self::$instance = new FASTPIXEL_Nonces();
            }
            return self::$instance;
        }

        /**
         * Returns the extended nonce lifetime.
         *
         * @return int Seconds (30 days).
         */
        public function get_lifetime() {
            return $this->life_time;
        }
    }
    new FASTPIXEL_Nonces();
}
