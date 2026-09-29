<?php
/**
 * Diagnostics test: Batcache (WordPress.com) is not active in advanced-cache.php.
 *
 * Batcache is incompatible with FastPixel's page-caching drop-in.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Diag_Test_WP_Dot_Com')) {
    /**
     * Concrete diagnostics test that detects Batcache environments.
     */
    class FASTPIXEL_Diag_Test_WP_Dot_Com extends FASTPIXEL_Diag_Test
    {
        /**
         * @var int
         */
        protected $order_id = 99;

        /**
         * @var string
         */
        protected $name = 'Batcache';

        /**
         * @var bool
         */
        protected $activation_check = false;

        /**
         * @var bool
         */
        protected $display_notifications = true;

        /**
         * @var bool
         */
        protected $visible_on_diagnostics_page = false;


        /**
         * Constructor.
         */
        public function __construct() {
            parent::__construct();
        }

        /**
         * Adds an error notice when advanced-cache.php declares/uses the
         * batcache class.
         *
         * @return void
         */
        public function test() {
            if (file_exists(WP_CONTENT_DIR . DIRECTORY_SEPARATOR . 'advanced-cache.php')) {
                $ac_content = file_get_contents(WP_CONTENT_DIR . DIRECTORY_SEPARATOR . 'advanced-cache.php');
                if (class_exists('batcache') || preg_match('/class\s+batcache/s', $ac_content)) {
                    $this->add_notification_message(sprintf(esc_html__('Seems that FastPixel is not compatible with current environment.', 'fastpixel-website-accelerator')), 'error');
                    return;
                } 
            } 
            $this->passed = true;
        }

        /**
         * Activation-time variant: blocks activation on wordpress.com when
         * Batcache is loaded and our 0fastpixel.php MU shim is missing/empty.
         *
         * @return bool True to allow activation.
         */
        public function activation_test() {
            if (defined('WPMU_PLUGIN_DIR') && (!file_exists(WPMU_PLUGIN_DIR . DIRECTORY_SEPARATOR . '0fastpixel.php') ||
                strlen(file_get_contents(WPMU_PLUGIN_DIR . DIRECTORY_SEPARATOR . '0fastpixel.php')) == 0) &&
                class_exists('batcache')) { //for wordpress.com
                return false;
            }
            return true;
        }

        /**
         * @return void Populates $name with the localized label.
         */
        public function l10n_name()
        {
            $this->name = esc_html__('Batcache', 'fastpixel-website-accelerator');
        }
    }
    new FASTPIXEL_Diag_Test_WP_Dot_Com();
}
