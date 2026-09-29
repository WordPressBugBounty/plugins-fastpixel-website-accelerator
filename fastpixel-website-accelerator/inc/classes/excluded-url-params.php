<?php
/**
 * Excludes the current request from cache serving/generation when its query
 * string contains a parameter (with optional value) that is known to render a
 * dynamic view - search results, page-builder previews, WooCommerce cart
 * actions, etc.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Excluded_Url_Params')) {
    /**
     * Query-parameter based cache exclusion rule.
     *
     * Compares the current request's raw query string (taken from
     * $url->get_original_url() so it survives any "Ignore Unregistered
     * Parameters" normalization) against the merged list of
     * $default_excluded_params and the user-supplied
     * "fastpixel_params_exclusions" option.
     *
     * A default entry may have an empty expected value (presence match, e.g.
     * "elementor-preview") or a specific value (equality match, e.g.
     * "action=elementor"). User entries follow the same "key" or "key=value"
     * grammar. Comparisons are case-insensitive on the value only; keys are
     * compared verbatim.
     *
     * Singleton via get_instance(); constructor also assigns self::$instance.
     *
     * Hooks registered:
     *  - fastpixel/init/excluded                    (priority 14)
     *  - fastpixel/is_cache_request_allowed/excluded (priority 14)
     *  - fastpixel/rest-api/excluded                (priority 14)
     *
     * The file self-instantiates a single instance at the bottom on include.
     */
    class FASTPIXEL_Excluded_Url_Params
    {
        /** @var self|null Shared singleton instance. */
        public static $instance;
        /** @var FASTPIXEL_Functions Helper wrapper around WordPress option / sanitization APIs. */
        protected $functions;
        /** @var FASTPIXEL_Config_Model Cache-friendly option store used before WP is loaded. */
        protected $config;
        /**
         * Baseline query-parameter exclusions active out of the box.
         *
         * Format: [param_name => expected_value|'']. An empty value means
         * "presence check only"; a non-empty value means "exact value match"
         * (compared case-insensitively).
         *
         * @var array<string, string>
         */
        protected $default_excluded_params = [
            's'                   => '', // WordPress search
            'action'              => 'elementor', // Elementor
            'elementor-preview'   => '', // Elementor
            'bricks'              => '', // Bricks plugin
            'brizy-edit-iframe'   => '', // Brizy plugin
            'builder'             => '', // Fusion Builder
            'ct_builder'          => '', // Oxygen
            'et_fb'               => '', // Divi
            'fb-edit'             => '', // Fusion Builder
            'fl_builder'          => '', // Beaver Builder
            'preview'             => '', // Blockeditor & Gutenberg
            'tb-preview'          => '', // Themify
            'tve'                 => '', // Thrive
            'uxb_iframe'          => '', // Flatsome UX Builder
            'vc_action'           => '', // WP Bakery
            'vc_editable'         => '', // WP Bakery
            'vcv-action'          => '', // WP Bakery
            'wyp_mode'            => '', // Yellowpencil plugin
            'wyp_page_type'       => '', // Yellowpencil plugin
            'zionbuilder-preview' => '', // Zion Builder plugin
            '_wp-find-template'   => '', // default wp/gutenberg function
            'add-to-cart'         => '', // shopping
            'add_to_cart'         => '', // shopping
            'tagverify'           => '', // site kit by google
            'wc-ajax'             => '', // WooCommerce
            'bfwkey'              => '',
            'wpml-app'            => '', // WPML app
            'sucurianticache'     => '', // Sucuri WAF cache-buster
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
            add_filter('fastpixel/init/excluded', [$this, 'is_excluded'], 14, 2);
            add_filter('fastpixel/is_cache_request_allowed/excluded', [$this, 'is_excluded'], 14, 2);
            add_filter('fastpixel/rest-api/excluded', [$this, 'is_excluded'], 14, 2);
        }

        /**
         * Returns the shared singleton instance, creating it if needed.
         *
         * @return self
         */
        public static function get_instance()
        {
            if (empty(self::$instance)) {
                self::$instance = new FASTPIXEL_Excluded_Url_Params();
            }
            return self::$instance;
        }

        /**
         * Filter callback that returns true when the current request's query
         * string contains a parameter (with optional expected value) listed
         * in the merged default+user exclusion table.
         *
         * The query string is read from the ORIGINAL request URL so a value
         * that has been stripped by "Ignore Unregistered Parameters" is
         * still evaluated here.
         *
         * @param bool          $excluded Current exclusion status; short-circuits when already true.
         * @param FASTPIXEL_Url $url      URL wrapper for the current request.
         * @return bool True when a monitored query parameter matches, false otherwise.
         */
        public function is_excluded($excluded, $url) {
            if ($excluded == true) {
                return $excluded;
            }
            /**
             * checking excluded urls by params
             */
            // start with default excluded params
            $excluded_params = $this->default_excluded_params;
            // merge in user-defined excluded params, regardless of whether params are stripped for cache key
            if (function_exists('get_option')) {
                $raw_excluded_params = $this->functions->get_option('fastpixel_params_exclusions');
                $excluded_params_exploded = explode(chr(13), trim((string) $raw_excluded_params));
            } else {
                $raw_excluded_params = $this->config->get_option('fastpixel_params_exclusions');
                $excluded_params_exploded = explode(" ", trim((string) $raw_excluded_params));
            }
            $user_excluded_params = [];
            foreach ($excluded_params_exploded as $value) {
                $value = trim($value);
                if ($value === '') {
                    continue;
                }
                $exploded_param = explode('=', $value, 2);
                $key = ltrim($exploded_param[0], "\r\n");
                if ($key === '') {
                    continue;
                }
                if (!empty($exploded_param[1])) {
                    $user_excluded_params[$key] = $exploded_param[1];
                } else {
                    $user_excluded_params[$key] = '';
                }
            }
            if (!empty($user_excluded_params)) {
                $excluded_params = array_merge($excluded_params, $user_excluded_params);
            }
            $excluded_params_keys = array_keys($excluded_params);
            //checking params on the original request url, $url query may be already
            //filtered by "Ignore Unregistered Parameters" option and excluded params would not be visible
            // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- none available before WordPress is loaded.
            $raw_query = parse_url((string) $url->get_original_url(), PHP_URL_QUERY); //phpcs:ignore
            if ($raw_query) {
                //parsing request params
                parse_str($raw_query, $parsed_request_params);
                //checking url params with excluded keys
                foreach ($parsed_request_params as $key => $value) {
                    //check if key is present in excluded array
                    if (in_array($key, $excluded_params_keys)) {
                        //check for excluded value,
                        //if value is present and it matches then set exclusion to true, otherwise set exclusion to true
                        if (!empty($excluded_params[$key])) {
                            if (strtolower($excluded_params[$key]) == strtolower($value)) {
                                return true;
                            } else {
                                continue;
                            }
                        } else {
                            return true;
                        }
                    }
                }
            }
            return false;
        }
    }
    new FASTPIXEL_Excluded_Url_Params();
}
