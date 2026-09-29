<?php
/**
 * Diagnostics test: WordPress version is >= 5.0.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Diag_Test_WP_Version')) {
    /**
     * Concrete diagnostics test for the WordPress version.
     */
    class FASTPIXEL_Diag_Test_WP_Version extends FASTPIXEL_Diag_Test
    {
        /**
         * @var int
         */
        protected $order_id = 15;

        /**
         * @var string
         */
        protected $name = 'Wordpress version';

        /**
         * Constructor.
         */
        public function __construct()
        {
            parent::__construct();
        }

        /**
         * Marks the test passed when get_bloginfo('version') cast to float
         * is >= 5.0. Note: this cast strips the patch component, so 5.10
         * compares as 5.1.
         *
         * @return void
         */
        public function test() {
            if ( (float)get_bloginfo('version') >= (float)5) {
                $this->passed = true;
                return;
            }
        }

        /**
         * @return void Populates $name with the localized label.
         */
        public function l10n_name()
        {
            $this->name = esc_html__('WordPress Version', 'fastpixel-website-accelerator');
        }
    }
    new FASTPIXEL_Diag_Test_WP_Version();
}
