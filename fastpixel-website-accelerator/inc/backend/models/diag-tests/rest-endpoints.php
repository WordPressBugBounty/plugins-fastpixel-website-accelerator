<?php
/**
 * Diagnostics test: self-request the FastPixel REST postback endpoint.
 *
 * Only runs on the FastPixel settings page (to avoid firing on every
 * admin load). Uses wp_remote_post() with Basic Auth built from the
 * dashboard API key. A HTTP 400 response with body "url parameter is
 * missing" is treated as a green light (the endpoint is reachable but
 * the request was intentionally malformed).
 *
 * Note: the file's `new FASTPIXEL_Diag_Test_Rest_Endpoints()` call is
 * currently commented out — the test is not registered.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Diag_Test_Rest_Endpoints')) {
    /**
     * Concrete diagnostics test for the REST postback endpoint.
     */
    class FASTPIXEL_Diag_Test_Rest_Endpoints extends FASTPIXEL_Diag_Test
    {
        /**
         * @var int
         */
        protected $order_id = 17;

        /**
         * @var string
         */
        protected $name = 'Postback Endpoint';

        /**
         * @var string Cached REST callback URL.
         */
        protected $rest_url = '';

        /**
         * @var FASTPIXEL_Functions
         */
        protected $functions;

        /**
         * Constructor: resolves the functions singleton.
         */
        public function __construct()
        {
            parent::__construct();
            $this->functions = FASTPIXEL_Functions::get_instance();
        }

        /**
         * Sends a self-request to the postback endpoint and inspects the
         * response for the sentinel "url parameter is missing" 400.
         *
         * @return bool|void False on missing API key, void otherwise.
         */
        public function test() {
            global $pagenow;
            //doing request only on diagnostics page
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- wordpress admin page is accessed without any nonces, no data is posted.
            $page = isset($_GET['page']) ? sanitize_text_field($_GET['page']) : false; //phpcs:ignore
            if ($pagenow == 'admin.php' && $page && $page == FASTPIXEL_TEXTDOMAIN . '-settings') {
                $this->rest_url = $this->functions->get_rest_callback_url();
                FASTPIXEL_DEBUG::log('Endpoint test: doing self request using WP_REMOTE_POST');
                if (function_exists('wp_remote_post') && function_exists('get_option')) {
                    $api_key = $this->functions->get_option('fastpixel_api_key');
                    if (empty($api_key)) {
                        $this->passed = false;
                        return false;
                    }
                    $auth_api_key = base64_encode($api_key . ":");
                    //doing self api request
                    $request_data = [];
                    $request_headers = [
                        'Content-Type'  => 'application/json'
                    ];
                    if (defined('FASTPIXEL_USE_SK') && FASTPIXEL_USE_SK) {
                        $request_data['siteKey'] = $auth_api_key;
                    } else {
                        $request_headers['Authorization'] = 'Basic ' . $auth_api_key;
                    }
                    $args = array(
                        'timeout'     => 3,
                        'sslverify'   => false,
                        'data_format' => 'body',
                        'headers'     => $request_headers,
                        'body'        => wp_json_encode($request_data),
                    );
                    $response = wp_remote_post($this->rest_url, $args);
                    if (is_wp_error($response)) {
                        FASTPIXEL_DEBUG::log('Endpoint test: error message', $response->get_error_message());
                        $this->passed = false;
                        return;
                    } else {
                        $body = json_decode($response['body'], true);
                        FASTPIXEL_DEBUG::log('Endpoint test response body', $body);
                        if (isset($body['status']) && $body['status'] == 400 && isset($body['body_response']) && $body['body_response'] == 'url parameter is missing') {
                            $this->passed = true;
                            return;
                        }
                    }
                } else {
                    FASTPIXEL_DEBUG::log('Endpoint test: self request stopped');
                }
            } else {
                //setting to true when page is not diagnostics
                $this->passed = true;
            }
        }

        /**
         * Renders the endpoint status column: an "autofix" link when the
         * request failed but an API key is configured, an explanatory
         * message when the API key is missing, or true (green badge).
         *
         * @return string|bool HTML string, or true when the test passed.
         */
        public function get_display() {
            $api_key = $this->functions->get_option('fastpixel_api_key');
            if ($this->passed == false && !empty($api_key)) {
                $link = wp_nonce_url(admin_url('admin.php?page=' . FASTPIXEL_TEXTDOMAIN . '-settings&fastpixel_diag_action=autofixendpoint'), 'fastpixel-autofixendpoint', 'fastpixel-nonce');
                /* translators: %1$s is REST URL and %2$s is action URL (displayed as button) */
                return sprintf(esc_html__('Rest URL is not available, %s to fix it automatically.', 'fastpixel-website-accelerator'), sprintf('<a class="button" href="%1$s">' . esc_html__('Click Here', 'fastpixel-website-accelerator') . '</a>', esc_url($link)));
            } else if (empty($api_key)) {
                return esc_html__('Rest url is not available because API Key is empty.', 'fastpixel-website-accelerator');
            }
            return true; 
        }

        /**
         * @return void Sets $name to a localized label including the postback URL.
         */
        public function l10n_name()
        {
            $this->rest_url = $this->functions->get_rest_callback_url();
            /* translators: %s is used to display rest api endpoint url, nothing to translate */
            $this->name = sprintf(esc_html__('Postback Endpoint: %s', 'fastpixel-website-accelerator'), sprintf('<br/> <b>%1$s</b>', esc_url($this->rest_url)));
        }
    }
    //temporary disabled test
    // new FASTPIXEL_Diag_Test_Rest_Endpoints();
}
