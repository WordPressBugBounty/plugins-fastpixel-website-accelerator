<?php
/**
 * Diagnostics test: permalink_structure is not 'plain'.
 *
 * FastPixel cannot generate correct cache files with plain query-string
 * permalinks. On multisite the test is skipped and hidden from the
 * diagnostics tab.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Diag_Test_Wp_Permalinks')) {
    /**
     * Concrete diagnostics test for the permalink structure.
     */
    class FASTPIXEL_Diag_Test_Wp_Permalinks extends FASTPIXEL_Diag_Test
    {
        /**
         * @var int
         */
        protected $order_id = 14;

        /**
         * @var string
         */
        protected $name = 'WordPress Permalinks';

        /**
         * Constructor.
         */
        public function __construct()
        {
            parent::__construct();
        }

        /**
         * Passes when a non-plain permalink structure is configured. On
         * multisite: auto-passes and hides itself from the diagnostics tab.
         *
         * @return void
         */
        public function test() {
            if (is_multisite()) {
                $this->passed = true;
                $this->visible_on_diagnostics_page = false;
                return;
            }
            $structure = get_option('permalink_structure');
            if (empty($structure)) {
                $this->add_notification_message(esc_html__('FastPixel does not work properly because of the \'plain\' permalinks. Please choose a permalinks structure other than \'plain\'.', 'fastpixel-website-accelerator'), 'error');
                return;
            }
            $this->passed = true;
        }

        /**
         * @return void Populates $name with the localized label.
         */
        public function l10n_name()
        {
            $this->name = esc_html__('WordPress Permalinks', 'fastpixel-website-accelerator');
        }
    }
    new FASTPIXEL_Diag_Test_Wp_Permalinks();
}
