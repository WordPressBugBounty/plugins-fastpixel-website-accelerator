<?php
/**
 * Diagnostics settings tab.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Tab_Diag')) {
    /**
     * "Diagnostics" tab in the FastPixel settings screen.
     *
     * Reads the FASTPIXEL_Diag singleton and, if any diagnostic test failed,
     * appends an exclamation icon to the tab label. Self-instantiates at
     * require time.
     */
    class FASTPIXEL_Tab_Diag extends FASTPIXEL_UI_Tab
    {

        /** @var string Tab slug used in URLs. */
        protected $slug = 'diagnostics';
        /** @var int Order of the tab in the sidebar. */
        protected $order = 10;
        /** @var FASTPIXEL_Diag Diagnostics singleton used to render results. */
        protected $diag;

        /**
         * Localize the tab label, append the failure-icon HTML if any
         * diagnostic tests are failing, and store the Diag singleton.
         */
        public function __construct()
        {
            parent::__construct();
            $diag = FASTPIXEL_Diag::get_instance();
            $error_img = '';
            if ($diag->have_failed_tests()) {
                $error_img = '<img class="fastpixel-icon-diag-tab" src="' . esc_url(FASTPIXEL_PLUGIN_URL . 'icons/exclamation.png') . '" />';
            }
            $this->name = esc_html__('Diagnostics', 'fastpixel-website-accelerator') . $error_img;
            $this->diag = FASTPIXEL_Diag::get_instance();
        }

        /**
         * No settings fields are registered here; the diagnostics tab
         * renders its content via its view template.
         *
         * @return void
         */
        public function settings() {}
    }
    new FASTPIXEL_Tab_Diag();
}
