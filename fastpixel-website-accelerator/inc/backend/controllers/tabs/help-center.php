<?php
/**
 * Help Center settings tab.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Tab_Help_Center')) {
    /**
     * "Help Center" tab in the FastPixel settings screen.
     *
     * Static, presentational tab that lists documentation, support, feature
     * request, upgrade and chatbot links. Self-instantiates at require time.
     */
    class FASTPIXEL_Tab_Help_Center extends FASTPIXEL_UI_Tab
    {
        /** @var string Display name (localized in constructor). */
        protected $name = 'Help Center';
        /** @var string Tab slug used in URLs. */
        protected $slug = 'help_center';
        /** @var int Order of the tab in the sidebar. */
        protected $order = 11;

        /** Localize the tab label. */
        public function __construct() {
            parent::__construct();
            $this->name = esc_html__('Help Center', 'fastpixel-website-accelerator');
        }

        /**
         * The Help Center registers no settings fields.
         *
         * @return void
         */
        public function settings() {
            if (!$this->check_capabilities()) {
                return;
            }
        }

        /**
         * Build the array of help-center link cards (icon, title,
         * description, target URL, button label, optional row placement).
         *
         * @return array List of link definitions consumed by the view.
         */
        protected function get_links() {
            $links = [
                [
                    'icon'         => FASTPIXEL_PLUGIN_URL . 'icons/FastPixel-Happy.svg',
                    'title'        => __('FastPixel AI Agent', 'fastpixel-website-accelerator'),
                    'description'  => __('Our AI assistant is here to help you find answers quickly.', 'fastpixel-website-accelerator'),
                    'link'         => '#',
                    'button_title' => __('Try our chatbot', 'fastpixel-website-accelerator'),
                    'action'       => 'open_chat',
                    'row'          => 'top',
                ],
                [
                    'icon' => FASTPIXEL_PLUGIN_URL . 'icons/help.svg',
                    'title' => __('Knowledge Base', 'fastpixel-website-accelerator'),
                    'description' => __('Most customer questions are answered in our Knowledge Base.', 'fastpixel-website-accelerator'),
                    'link' => FASTPIXEL_Functions::utm_link('https://fastpixel.io/docs/', 'plugin_help_center'),
                    'row'  => 'top',
                ],
                [
                    'icon' => FASTPIXEL_PLUGIN_URL . 'icons/envelope.svg',
                    'title' => __('Get Support', 'fastpixel-website-accelerator'),
                    'description' => __('Contact us with any issues, bug reports, or questions.', 'fastpixel-website-accelerator'),
                    'link' => FASTPIXEL_Functions::utm_link('https://fastpixel.io/#contact', 'plugin_help_center'),
                    'button_title' => __('Contact Us', 'fastpixel-website-accelerator'),
                    'row'  => 'bottom',
                ],
                [
                    'icon'        => FASTPIXEL_PLUGIN_URL . 'icons/lightbulb.svg',
                    'title'       => __('Feature Request', 'fastpixel-website-accelerator'),
                    'description' => __('Is there a feature missing? Do you have suggestions for improving FastPixel?', 'fastpixel-website-accelerator'),
                    'link'        => 'mailto:support@fastpixel.io?subject=FastPixel Feature Request',
                    'row'         => 'bottom',
                ],
                [
                    'icon' => FASTPIXEL_PLUGIN_URL . 'icons/processing.svg',
                    'title' => __('Upgrade Plan', 'fastpixel-website-accelerator'),
                    'description' => __('Upgrade your plan to get more pageviews and priority caching for your website.', 'fastpixel-website-accelerator'),
                    'link' => FASTPIXEL_Functions::utm_link('https://fastpixel.io/pricing/', 'plugin_help_center'),
                    'row'  => 'bottom',
                ]
            ];
            return $links;
        }
        /**
         * Return the list of setting keys exposed by this tab.
         *
         * @return array Always empty — the Help Center has no options.
         */
        public function get_settings()
        {
            return [];
        }
    }
    new FASTPIXEL_Tab_Help_Center();
}
