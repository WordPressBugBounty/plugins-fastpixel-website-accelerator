<?php
/**
 * Compatibility settings tab.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Tab_Compatibility')) {
    /**
     * "Compatibility" tab in the FastPixel settings screen.
     *
     * Extends the abstract FASTPIXEL_UI_Tab base and self-instantiates at
     * require time (bottom of file). The tab is disabled by default and is
     * only enabled if some plugin filters `fastpixel/compatibility_tab/enabled`
     * to true. It exposes two extension points:
     *  - action `fastpixel/compatibility_tab/init_settings` (register fields)
     *  - action `fastpixel/compatibility_tab/save_options` (persist fields)
     */
    class FASTPIXEL_Tab_Compatibility extends FASTPIXEL_UI_Tab
    {
        /** @var string Display name (localized in constructor). */
        protected $name = 'Compatibility';
        /** @var string Tab slug used in URLs. */
        protected $slug = 'compatibility';
        /** @var int Order of the tab in the sidebar. */
        protected $order = 8;
        /** @var bool Whether the tab is visible (toggled via filter). */
        protected $enabled = false;

        /**
         * Localize the label, allow other code to toggle visibility, and
         * attempt to persist settings if this is a POST save request.
         */
        public function __construct() {
            parent::__construct();
            $this->name = esc_html__('Compatibility', 'fastpixel-website-accelerator');
            $this->enabled = apply_filters('fastpixel/compatibility_tab/enabled', false);
            $this->save_options();
        }

        /**
         * Fire the extension action so external integrations can register
         * their compatibility settings fields.
         *
         * @return void
         */
        public function settings() {
            if (!$this->check_capabilities()) {
                return;
            }

            // Registering "Compatibility" settings.
            do_action('fastpixel/compatibility_tab/init_settings');
        }

        /**
         * Fire the save-options extension action after validating that this
         * is a legitimate FastPixel settings-save POST.
         *
         * @return bool|null False when the request cannot be validated.
         */
        protected function save_options() {
            if (!$this->validate_settings_save_request()) {
                return false;
            }
            do_action('fastpixel/compatibility_tab/save_options');
        }
    }
    new FASTPIXEL_Tab_Compatibility();
}


