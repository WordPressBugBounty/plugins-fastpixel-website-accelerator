<?php
/**
 * Diagnostics test: PHP runtime is newer than 5.6.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Diag_Test_Php_Version')) {
    /**
     * Concrete diagnostics test for the PHP version.
     */
    class FASTPIXEL_Diag_Test_Php_Version extends FASTPIXEL_Diag_Test
    {
        /**
         * @var int
         */
        protected $order_id = 12;

        /**
         * @var string
         */
        protected $name = 'PHP Version';

        /**
         * Constructor.
         */
        public function __construct()
        {
            parent::__construct();
        }

        /**
         * Marks the test passed when PHP_VERSION is strictly greater than 5.6.
         *
         * @return void
         */
        public function test() {
            if (defined('PHP_VERSION') && version_compare(PHP_VERSION, 5.6, '>')) {
                $this->passed = true;
            }
        }

        /**
         * @return void Populates $name with the localized label.
         */
        public function l10n_name()
        {
            $this->name = esc_html__('PHP Version', 'fastpixel-website-accelerator');
        }
    }
    new FASTPIXEL_Diag_Test_Php_Version();
}
