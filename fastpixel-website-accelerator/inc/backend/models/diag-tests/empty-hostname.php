<?php
/**
 * Diagnostics test: the current HTTP request has a hostname to work with.
 *
 * Prefers HTTP_HOST, then WP_HOME's parsed host, then SERVER_NAME. Adds
 * an error notification when none of them is available.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Diag_Test_Empty_Hostname')) {
    /**
     * Concrete diagnostics test that detects missing hostnames.
     */
    class FASTPIXEL_Diag_Test_Empty_Hostname extends FASTPIXEL_Diag_Test
    {
        /**
         * @var int
         */
        protected $order_id = 40;

        /**
         * @var string
         */
        protected $name = 'Empty Hostname';

        /**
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
         * Resolves the current request hostname; adds an error notification
         * when none of HTTP_HOST / WP_HOME / SERVER_NAME is usable.
         *
         * @return void
         */
        public function test()
        {
            $host_name = '';
            if (!empty($_SERVER['HTTP_HOST'])) {
                $host_name = rtrim($_SERVER['HTTP_HOST'], '/');
            } else if (defined('WP_HOME')) {
                $host_name = rtrim(parse_url(WP_HOME, PHP_URL_HOST), '/');
            } else if (!empty($_SERVER['SERVER_NAME'])) {
                $host_name = rtrim($_SERVER['SERVER_NAME'], '/');
            }
            if (!empty($host_name)) {
                $this->passed = true;
            } else {
                $this->add_notification_message(esc_html__('Can\'t detect HOST name.', 'fastpixel-website-accelerator'), 'error');
            }
        }

        /**
         * @return void Populates $name with the localized label.
         */
        public function l10n_name()
        {
            $this->name = esc_html__('Empty Hostname', 'fastpixel-website-accelerator');
        }

    }
    new FASTPIXEL_Diag_Test_Empty_Hostname();
}
