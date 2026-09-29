<?php
/**
 * FastPixel WPML front-end integration.
 *
 * Prevents WPML's browser-language redirect from firing on requests made
 * by the FastPixel caching bot (user-agent contains `FastPixel`), so the
 * cache generator always sees the intended URL rather than being bounced
 * to a translated variant.
 *
 * @package FASTPIXEL
 */

namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_WPML_Frontend')) {
    /**
     * Suppresses WPML's browser-redirect for FastPixel crawler requests.
     *
     * Singleton (see {@see self::get_instance()}) and self-instantiated at
     * the bottom of this file. Hooks `init` at priority 100 to inspect
     * the user agent and, when both `WPML_Browser_Redirect` and a
     * FastPixel user agent are present, filters
     * `wpml_enqueue_browser_redirect_language` to false.
     */
    class FASTPIXEL_WPML_Frontend
    {

        /** @var self|null Singleton instance. */
        public static $instance;

        /**
         * Registers the init hook.
         *
         * @return void
         */
        public function __construct()
        {
            self::$instance = $this;
            add_action('init', [$this, 'remove_wpml_browser_redirect'], 100);
        }

        /**
         * Singleton accessor.
         *
         * @return self
         */
        public static function get_instance()
        {
            if (empty(self::$instance)) {
                self::$instance = new FASTPIXEL_WPML_Frontend();
            }
            return self::$instance;
        }

        /**
         * `init` callback that disables WPML's browser-language redirect
         * when the request looks like it came from FastPixel's cache
         * generator (user-agent contains `FastPixel`) and the
         * `WPML_Browser_Redirect` class is loaded.
         *
         * @return void
         */
        public function remove_wpml_browser_redirect() {
            if (class_exists('WPML_Browser_Redirect')) {
                if (
                    isset($_SERVER['HTTP_USER_AGENT']) && !empty($_SERVER['HTTP_USER_AGENT']) &&
                    (strpos($_SERVER['HTTP_USER_AGENT'], 'FastPixel') !== false)
                ) {
                    add_filter('wpml_enqueue_browser_redirect_language', '__return_false', 99, 1);
                }
            } 
        }
    }
    new FASTPIXEL_WPML_Frontend();
}
