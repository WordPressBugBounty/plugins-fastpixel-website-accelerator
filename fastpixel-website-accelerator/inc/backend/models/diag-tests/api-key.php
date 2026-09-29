<?php
/**
 * Diagnostics test: FastPixel API key is present in options.
 *
 * When the `fastpixel_api_key` option is missing, adds a warning banner
 * with links to the settings page and to the support contact form.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Diag_Test_API_KEY')) {
    /**
     * Concrete diagnostics test for the fastpixel_api_key option.
     */
    class FASTPIXEL_Diag_Test_API_KEY extends FASTPIXEL_Diag_Test
    {
        /**
         * @var int
         */
        protected $order_id = 21;

        /**
         * @var string
         */
        protected $name = 'API KEY';

        /**
         * @var bool
         */
        protected $activation_check = false;

        /**
         * @var bool
         */
        protected $display_notifications = true;

        /**
         * Hidden on the diagnostics tab; only produces notice banners.
         *
         * @var bool
         */
        protected $visible_on_diagnostics_page = false;

        /**
         * Constructor.
         */
        public function __construct()
        {
            parent::__construct();
        }

        /**
         * Reads fastpixel_api_key and, when missing, adds a notification
         * message with links to settings and contact.
         *
         * @return void
         */
        public function test()
        {
            if (function_exists('get_option')) {
                $functions = FASTPIXEL_Functions::get_instance();
                $api_key = $functions->get_option('fastpixel_api_key', false);
                if (!$api_key) {
                    /* translators: %s is used to display contact us link, no need to translate */
                    $this->add_notification_message(sprintf(esc_html__('API Key is missing, please set it up in FastPixel\'s %s. Otherwise please %s to assist you.', 'fastpixel-website-accelerator'), 
                        '<a href="admin.php?page=fastpixel-website-accelerator-settings">' . esc_html__('Settings', 'fastpixel-website-accelerator') . '</a>',
                        '<a href="' . esc_url(FASTPIXEL_Functions::utm_link('https://fastpixel.io/#contact', 'plugin_notice_api_key')) . '">' . esc_html__('contact us', 'fastpixel-website-accelerator') . '</a>'), 'error', false);
                }
            }        
        }

        /**
         * @return void Populates $name with the localized label.
         */
        public function l10n_name()
        {
            $this->name = esc_html__('API KEY', 'fastpixel-website-accelerator');
        }
    }
    new FASTPIXEL_Diag_Test_API_KEY();
}
