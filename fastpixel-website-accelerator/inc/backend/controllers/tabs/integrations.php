<?php
/**
 * Integrations settings tab.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Tab_Integrations')) {
    /**
     * "Integrations" tab in the FastPixel settings screen.
     *
     * Self-instantiates at require time. Disabled by default; enabled by
     * external integrations (e.g. classes/cloudflare.php) via the
     * `fastpixel/integrations_tab/enabled` filter. Provides two extension
     * points that the integrations subscribe to:
     *  - `fastpixel/integrations_tab/init_settings`
     *  - `fastpixel/integrations_tab/save_options`
     */
    class FASTPIXEL_Tab_Integrations extends FASTPIXEL_UI_Tab
    {
        /** @var string Display name (localized in constructor). */
        protected $name = 'Integrations';
        /** @var string Tab slug used in URLs. */
        protected $slug = 'integrations';
        /** @var int Order of the tab in the sidebar. */
        protected $order = 9;
        /** @var bool Whether the tab is visible (toggled via filter). */
        protected $enabled = false;

        /**
         * Localize the tab label, run the visibility filter, and attempt to
         * persist settings if this request is a POST save.
         */
        public function __construct() {
            parent::__construct();
            $this->name = esc_html__('Integrations', 'fastpixel-website-accelerator');
            $this->enabled = apply_filters('fastpixel/integrations_tab/enabled', false);
            $this->save_options();
        }

        /**
         * Fire the extension action so integrations can register their
         * settings fields (e.g. Cloudflare zone id/API token).
         *
         * @return void
         */
        public function settings() {
            if (!$this->check_capabilities()) {
                return;
            }

            // Registering "integrations" settings.
            do_action('fastpixel/integrations_tab/init_settings');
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
            do_action('fastpixel/integrations_tab/save_options');
        }
    }
    new FASTPIXEL_Tab_Integrations();
}
