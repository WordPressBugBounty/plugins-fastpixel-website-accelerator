<?php
/**
 * Diagnostics test: PHP cURL extension is available and >= 7.10.0.
 *
 * When curl_init() is missing entirely, adds an error notification.
 * When available but the version can't be read (or is too old), the test
 * is silently left as failed.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Diag_Test_Php_Curl')) {
    /**
     * Concrete diagnostics test for cURL availability + version.
     */
    class FASTPIXEL_Diag_Test_Php_Curl extends FASTPIXEL_Diag_Test
    {
        /**
         * @var int
         */
        protected $order_id = 11;

        /**
         * @var string
         */
        protected $name = 'PHP cURL';

        /**
         * Constructor.
         */
        public function __construct()
        {
            parent::__construct();
        }

        /**
         * Checks curl_init()/curl_version() availability and that libcurl
         * is >= 7.10.0.
         *
         * @return void
         */
        public function test() {
            if (function_exists('curl_init')) {
                if (function_exists('curl_version')) {
                    $version = curl_version();
                    if ($version['version'] >= '7.10.0') {
                        $this->passed = true;
                        return;
                    }
                }
            } else {
                $this->add_notification_message(esc_html__('FastPixel does not work because cURL is disabled. Please enable cURL.', 'fastpixel-website-accelerator'), 'error');
            }
        }

        /**
         * @return void Populates $name with the localized label.
         */
        public function l10n_name()
        {
            $this->name = esc_html__('PHP cURL', 'fastpixel-website-accelerator');
        }
    }
    new FASTPIXEL_Diag_Test_Php_Curl();
}
