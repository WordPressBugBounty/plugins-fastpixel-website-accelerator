<?php
/**
 * Statistics settings tab (placeholder).
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Tab_Statistics')) {
    /**
     * "Statistics" tab in the FastPixel settings screen.
     *
     * Placeholder tab that currently registers no settings and returns an
     * empty settings array. Self-instantiates at require time.
     */
    class FASTPIXEL_Tab_Statistics extends FASTPIXEL_UI_Tab
    {
        /** @var string Display name (localized in constructor). */
        protected $name = 'Statistics';
        /** @var string Tab slug used in URLs. */
        protected $slug = 'statistics';
        /** @var int Order of the tab in the sidebar. */
        protected $order = 12;

        /** Localize the label. */
        public function __construct() {
            parent::__construct();
            $this->name = esc_html__('Statistics', 'fastpixel-website-accelerator');
        }

        /**
         * No-op — the tab does not register any fields yet.
         *
         * @return void
         */
        public function settings() {
            if (!$this->check_capabilities()) {
                return;
            }
        }

        /**
         * Return the list of setting keys exposed by this tab.
         *
         * @return array Empty for now.
         */
        public function get_settings()
        {
            return [];
        }
    }
    new FASTPIXEL_Tab_Statistics();
}
