<?php
/**
 * FastPixel API response handler.
 *
 * Interprets the HTTP status and JSON body returned by the FastPixel
 * service so {@see FASTPIXEL_Request} can decide whether the request
 * succeeded, hit the free-tier limit, or needs to be marked as errored
 * for a specific URL.
 *
 * @package FASTPIXEL
 */

namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Response_Handler')) {
    /**
     * Static-ish singleton that classifies FastPixel API responses.
     *
     * Singleton (see {@see self::get_instance()}). Not self-instantiated;
     * {@see FASTPIXEL_Request::do_request()} resolves the instance on
     * demand.
     *
     * Side effects for known responses:
     * - 200 with body `status = "queued"`: clears the
     *   `fastpixel_free_limit_reached` option and dismisses the
     *   `diag-free-limit` admin notice.
     * - 429: sets `fastpixel_free_limit_reached` to true.
     * - Any body carrying an `error` field: writes an error sidecar
     *   through {@see FASTPIXEL_Functions::error_file()} for the URL.
     */
    class FASTPIXEL_Response_Handler
    {
        /** @var self|null Singleton instance. */
        public static $instance;
        /** @var bool Debug flag (compile-time). */
        protected static $debug_response_handler = false;

        /**
         * Singleton accessor.
         *
         * @return self
         */
        public static function get_instance()
        {
            if (empty(self::$instance)) {
                self::$instance = new FASTPIXEL_Response_Handler();
            }
            return self::$instance;
        }

        /**
         * Classifies the FastPixel API response.
         *
         * @param int|false    $http_code     HTTP status code from wp_remote_post.
         * @param string|false $response_body Raw JSON body.
         * @param string|false $url           URL that was being cached (for error-sidecar writes).
         * @return bool True only for the "queued" success case; false for every other outcome.
         */
        public function handle_default_api_response($http_code = false, $response_body = false, $url = false) {
            if (self::$debug_response_handler) {
                FASTPIXEL_DEBUG::log('Class Response Handler: "$http_code"', $http_code);
                FASTPIXEL_DEBUG::log('Class Response Handler: "$response_body"', $response_body);
                FASTPIXEL_DEBUG::log('Class Response Handler: "$url"', $url);
            }
            if (empty($http_code)) {
                return false;
            }
            $functions = FASTPIXEL_Functions::get_instance();
            $body = json_decode($response_body, true);
            //checking if response is OK
            if ($http_code == 200) {
                //checking response body for 'queued' status
                if (isset($body['status']) && $body['status'] == 'queued') {
                    //removing limit reached message if it was set
                    $free_limit_reached = $functions->get_option('fastpixel_free_limit_reached');
                    if ($free_limit_reached) {
                        $functions->update_option('fastpixel_free_limit_reached', false);
                    }
                    FASTPIXEL_Notices::get_instance()->remove_flash_notice('diag-free-limit');
                    FASTPIXEL_DEBUG::log('Pageviews status: available (request queued successfully)');
                    return true;
                } else {
                    if (self::$debug_response_handler) {
                        FASTPIXEL_DEBUG::log('Default Handle Api Response: "Queued" is not present in response');
                    }
                }
            } else {
                //handling limit error
                if ($http_code == 429) {
                    $functions->update_option('fastpixel_free_limit_reached', true);
                    FASTPIXEL_DEBUG::log('Pageviews status: exhausted (API returned 429)');
                    if (self::$debug_response_handler) {
                        FASTPIXEL_DEBUG::log('Default Handle Api Response: FREE LIMIT REACHED response recieved');
                    }
                    return false;
                }
                //handling error response, temporary disabling
                if (isset($body['error']) && !empty($body['error'])) {
                    if (!empty($url)) {
                        if ($functions->error_file($url, 'add', $body)) {
                            return false;
                        }
                    }
                    if (self::$debug_response_handler) {
                        FASTPIXEL_DEBUG::log('Default Handle Api Response: Error', $body['error']);
                    }
                }
            }
            return false;
        }
    }
}
