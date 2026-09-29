<?php
/**
 * Diagnostics test: presence and validity of wp-content/advanced-cache.php.
 *
 * Verifies the drop-in belongs to FastPixel (contains the
 * FASTPIXEL_ADVANCED_CACHE marker and references FASTPIXEL_Config_Model)
 * and rewrites it if not. Extends FASTPIXEL_Diag_Test and self-registers
 * on file include.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Diag_Test_Ac_File')) {
    /**
     * Concrete diagnostics test for the advanced-cache.php drop-in.
     */
    class FASTPIXEL_Diag_Test_Ac_File extends FASTPIXEL_Diag_Test
    {
        /**
         * @var int
         */
        protected $order_id = 10;

        /**
         * @var string
         */
        protected $name = 'Advanced Cache File';

        /**
         * Whether the diag also runs at plugin-activation time.
         *
         * @var bool
         */
        protected $activation_check = true;

        /**
         * @var bool
         */
        protected $display_notifications = true;

        /**
         * @var FASTPIXEL_Functions
         */
        protected $functions;

        /**
         * Constructor: registers with the diag controller and stores the
         * functions singleton.
         */
        public function __construct() {
            parent::__construct();
            $this->functions = FASTPIXEL_Functions::get_instance();
        }

        /**
         * Verifies advanced-cache.php exists and contains both the
         * FASTPIXEL_ADVANCED_CACHE marker and FASTPIXEL_Config_Model.
         * Rewrites the file otherwise.
         *
         * @return void
         */
        public function test() {
            $generate_ac_file_url = esc_url(admin_url('admin.php?page=' . FASTPIXEL_TEXTDOMAIN . '-settings&fastpixel-action=fastpixel_generate_ac&fastpixel-nonce=' . wp_create_nonce('fastpixel_generate_ac')));
            if (file_exists(WP_CONTENT_DIR . DIRECTORY_SEPARATOR . 'advanced-cache.php')) {
                $ac_content = file_get_contents(WP_CONTENT_DIR . DIRECTORY_SEPARATOR . 'advanced-cache.php');
                if (preg_match('/FASTPIXEL_ADVANCED_CACHE/s', $ac_content) && preg_match('/FASTPIXEL_Config_Model/s', $ac_content)) {
                    $this->passed = true;
                } else if (preg_match('/FASTPIXEL_ADVANCED_CACHE/s', $ac_content) && !preg_match('/FASTPIXEL_Config_Model/s', $ac_content)) {
                    /* replacing advanced-cache */
                    $this->functions->update_ac_file();
                } else {
                    /* replacing advanced-cache */
                    $this->functions->update_ac_file();
                }
            } else {
                /* adding advanced-cache */
                $this->functions->update_ac_file();
            }
        }

        /**
         * Activation-time variant: allow activation when the drop-in is
         * missing, empty, or already belongs to FastPixel.
         *
         * @return bool True to allow activation.
         */
        public function activation_test() {
            if (!file_exists(WP_CONTENT_DIR . DIRECTORY_SEPARATOR . 'advanced-cache.php') || strlen(file_get_contents(WP_CONTENT_DIR . DIRECTORY_SEPARATOR . 'advanced-cache.php')) == 0) {
                return true;
            } else {
                $ac_content = file_get_contents(WP_CONTENT_DIR . DIRECTORY_SEPARATOR . 'advanced-cache.php');
                if (preg_match('/FASTPIXEL_ADVANCED_CACHE/s', $ac_content)) {
                    return true;
                } else {
                    return false;
                }
            }
            return true;
        }

        /**
         * @return void Populates $name with the localized label.
         */
        public function l10n_name() {
            $this->name = esc_html__('Advanced Cache File', 'fastpixel-website-accelerator');
        }
    }
    new FASTPIXEL_Diag_Test_Ac_File();
}
