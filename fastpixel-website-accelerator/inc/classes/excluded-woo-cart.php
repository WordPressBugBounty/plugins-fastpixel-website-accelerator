<?php
/**
 * Excludes a visitor from cached page delivery when they have an active
 * WooCommerce cart.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Excluded_Woo_Cart')) {
    /**
     * WooCommerce cart based cache exclusion rule.
     *
     * Returns true when the visitor's browser presents the
     * "woocommerce_items_in_cart" cookie with an integer value greater
     * than zero, which WooCommerce sets while the cart contains at least
     * one item. This guards against showing a stale empty-cart page to a
     * shopper who has just added a product.
     *
     * Singleton via get_instance(); constructor also assigns self::$instance.
     *
     * Hooks registered:
     *  - fastpixel/init/excluded (priority 11) - only the visitor gate is
     *    hooked; is_cache_request_allowed and rest-api are intentionally
     *    skipped because the optimizer request never carries the shopper
     *    cookie.
     *
     * The file self-instantiates a single instance at the bottom on include.
     */
    class FASTPIXEL_Excluded_Woo_Cart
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
         * Registers the exclusion filter and captures the singleton reference.
         */
        public function __construct()
        {
            self::$instance = $this;
            //initializing functions and config
            $this->functions = FASTPIXEL_Functions::get_instance();
            $this->config = FASTPIXEL_Config_Model::get_instance();
            add_filter('fastpixel/init/excluded', [$this, 'is_excluded'], 11, 2);
        }

        /**
         * Returns the shared singleton instance, creating it if needed.
         *
         * @return self
         */
        public static function get_instance()
        {
            if (empty(self::$instance)) {
                self::$instance = new FASTPIXEL_Excluded_Woo_Cart();
            }
            return self::$instance;
        }

        /**
         * Filter callback that returns true when the WooCommerce
         * "woocommerce_items_in_cart" cookie shows a positive integer,
         * indicating the visitor has items in their cart.
         *
         * @param bool          $excluded Current exclusion status; short-circuits when already true.
         * @param FASTPIXEL_Url $url      URL wrapper for the current request (unused).
         * @return bool True when the visitor has an active WooCommerce cart.
         */
        public function is_excluded($excluded, $url) {
            if ($excluded == true) {
                return $excluded;
            }
            /**
             * https://stackoverflow.com/questions/38546354/woocommerce-cookies-and-sessions-get-the-current-products-in-cart
             * also confirmed by aguidrevitch at https://outletdepanales.com/ on 23th Jan 2024
             */
            if (!empty($_COOKIE['woocommerce_items_in_cart']) && intval($_COOKIE['woocommerce_items_in_cart']) > 0) {
                return true;
            }
            return false;
        }
    }
    new FASTPIXEL_Excluded_Woo_Cart();
}
