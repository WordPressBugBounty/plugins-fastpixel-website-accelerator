<?php
/**
 * Base model for FastPixel settings page tabs.
 *
 * Concrete tabs (see inc/backend/controllers/tabs/*.php) extend this
 * abstract class, register their WordPress Settings API entries in
 * settings(), and provide a corresponding template in
 * inc/backend/views/<slug>.php. Tabs self-register with the singleton
 * FASTPIXEL_UI controller through the constructor.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

if (!class_exists('FASTPIXEL\FASTPIXEL_UI_Tab')) {
    /**
     * Abstract base class for a settings tab.
     */
    abstract class FASTPIXEL_UI_Tab
    {
        /**
         * Whether the tab is enabled in the current environment.
         *
         * @var bool
         */
        protected $enabled = true;

        /**
         * Sort order used by FASTPIXEL_UI to order tabs.
         *
         * @var int
         */
        protected $order = 0;

        /**
         * Localized tab label.
         *
         * @var string
         */
        protected $name;

        /**
         * Tab slug, used as anchor and to locate the view template.
         *
         * @var string
         */
        protected $slug;

        /**
         * Shared FASTPIXEL_Functions helper.
         *
         * @var FASTPIXEL_Functions
         */
        protected $functions;

        /**
         * Shared FASTPIXEL_Backend_Functions helper.
         *
         * @var FASTPIXEL_Backend_Functions
         */
        protected $be_functions;

        /**
         * Constructor: registers Settings API entries via settings() and
         * attaches the tab to the FASTPIXEL_UI singleton.
         */
        public function __construct() {
            $this->functions = FASTPIXEL_Functions::get_instance();
            $this->be_functions = FASTPIXEL_Backend_Functions::get_instance();
            //registering tab settings
            $this->settings();
            //adding tab to UI
            $ui = FASTPIXEL_UI::get_instance();
            $ui->add_tab($this);
        }

        /**
         * @return void Marks the tab as enabled.
         */
        public function enable() {
            $this->enabled = true;
        }

        /**
         * @return void Marks the tab as disabled.
         */
        public function disable() {
            $this->enabled = false;
        }

        /**
         * @return bool Whether the tab is currently enabled.
         */
        public function is_enabled() {
            return $this->enabled;
        }

        /**
         * @return int Sort order for tab rendering.
         */
        public function get_order() {
            return $this->order;
        }

        /**
         * @return string Localized tab name.
         */
        public function get_name() {
            return $this->name;
        }

        /**
         * @return string Tab slug (used as anchor and template file name).
         */
        public function get_slug() {
            return $this->slug;
        }

        /**
         * @return string Absolute admin URL that opens this tab.
         */
        public function get_link() {
            if (!is_multisite()) {
                return esc_url(admin_url('admin.php?page=' . FASTPIXEL_TEXTDOMAIN . '-settings#' . $this->slug));
            } else {
                return esc_url(network_admin_url('admin.php?page=' . FASTPIXEL_TEXTDOMAIN . '-settings#' . $this->slug));
            }
        }

        /**
         * Register WordPress Settings API sections/fields for this tab.
         *
         * @return void
         */
        abstract public function settings();

        /**
         * Includes the PHP template for the tab, if it exists.
         *
         * Templates live in inc/backend/views/<slug>.php where <slug> uses
         * hyphens instead of underscores.
         *
         * @return void
         */
        public function view() {
            $slug = str_replace('_', '-', $this->slug);
            if (file_exists(FASTPIXEL_PLUGIN_DIR . DIRECTORY_SEPARATOR . 'inc' . DIRECTORY_SEPARATOR . 'backend' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . $slug . '.php')) {
                include_once FASTPIXEL_PLUGIN_DIR . DIRECTORY_SEPARATOR . 'inc' . DIRECTORY_SEPARATOR . 'backend' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . $slug . '.php';
            }
        }

        /**
         * @return bool True if the current user has 'manage_options'.
         */
        protected function check_capabilities()
        {
            // check user capabilities
            if (!current_user_can('manage_options')) {
                return false;
            }
            return true;
        }

        /**
         * Validates settings save request
         * Checks POST method, AJAX, onboarding actions, action type, and nonce
         * 
         * @param bool $require_save_action Whether to require 'save_settings' action (default: true)
         * @return bool True if validation passes, false otherwise
         */
        protected function validate_settings_save_request($require_save_action = true)
        {
            if (sanitize_text_field($_SERVER['REQUEST_METHOD']) !== 'POST' || (defined('DOING_AJAX') && DOING_AJAX)) {
                return false;
            }
            // skip nonce check for onboarding actions - check this BEFORE any nonce verification
            $action = isset($_POST['fastpixel-action']) ? sanitize_key($_POST['fastpixel-action']) : '';
            if ($action === 'validate_key') {
                return false;
            }
            // check if this is a settings save action (if required)
            if ($require_save_action) {
                if (empty($_POST['fastpixel-action']) || sanitize_key($_POST['fastpixel-action']) != 'save_settings') {
                    return false;
                }
            }
            // use wp_verify_nonce instead of check_admin_referer to avoid wp_die() on failure
            if (!isset($_POST['fastpixel-nonce']) || !wp_verify_nonce(sanitize_key($_POST['fastpixel-nonce']), 'fastpixel-settings')) {
                return false;
            }
            return true;
        }
    }
}
