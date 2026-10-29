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
         * Passes when a non-plain permalink structure is configured,
         * otherwise adds a dismissible notice. On multisite: auto-passes
         * and hides itself from the diagnostics tab.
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
                $this->add_notification_message('<strong>' . esc_html__('Caching is currently inactive: your site uses \'plain\' permalinks.', 'fastpixel-website-accelerator') . '</strong> ' . sprintf(
                    esc_html__('Please %1$sgo to settings%2$s and choose any permalinks structure other than \'plain\'.', 'fastpixel-website-accelerator'),
                    '<a href="' . esc_url(admin_url('options-permalink.php')) . '">',
                    '</a>'
                ), 'error', true, 'diag-wp-permalinks');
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
