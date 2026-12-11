<?php
/**
 * Diagnostics test: FastPixel config file mirrors the WordPress options.
 *
 * Walks a list of `fastpixel_*` options, checks whether the persisted
 * config-file value matches, and rewrites the config file when it does
 * not. Also syncs permalink trailing-slash preference and WPML default
 * language directory settings.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Diag_Test_Config')) {
    /**
     * Concrete diagnostics test that reconciles the config file with the DB.
     */
    class FASTPIXEL_Diag_Test_Config extends FASTPIXEL_Diag_Test
    {
        /**
         * @var int
         */
        protected $order_id = 10;

        /**
         * @var string
         */
        protected $name = 'Configuration File';

        /**
         * @var bool
         */
        protected $activation_check = false;

        /**
         * @var bool
         */
        protected $display_notifications = false;

        /**
         * @var bool
         */
        protected $visible_on_diagnostics_page = false;

        /**
         * @var FASTPIXEL_Functions
         */
        protected $functions;

        /**
         * @var FASTPIXEL_Config_Model
         */
        protected $config_file;

        /**
         * Constructor: resolves the functions and config-file singletons.
         */
        public function __construct() {
            parent::__construct();
            $this->functions = FASTPIXEL_Functions::get_instance();
            $this->config_file = FASTPIXEL_Config_Model::get_instance();
        }

        /**
         * Reconciles the FastPixel config file with database options and
         * saves it back to disk when anything was updated.
         *
         * The option list mirrors FASTPIXEL_Config_Model::update_config()
         * (the settings-save path), extended in cee86af with javascript
         * optimization, every exclusion list, exclude-all-params, registered
         * params, vary cache and mobile cache. String values are sanitized
         * exactly like the save path before the loose (!=) comparison:
         * sanitize_textarea_field() for registered params / vary cookies /
         * user-agent exclusions (newlines kept, readers split per line),
         * sanitize_text_field() for everything else (newlines collapsed to
         * spaces, readers split on whitespace). Without that, a DB value
         * with newlines would never equal its collapsed config copy and the
         * file would be rewritten on every diagnostics run.
         *
         * When config.json has no (or an empty) fastpixel_registered_params_list,
         * the list is rebuilt via update_registered_params_list(): an empty
         * allow-list makes the early serving path strip every query parameter.
         * Permalink trailing-slash and WPML directory flags are synced last;
         * save_file() runs once when anything changed.
         *
         * @return void
         */
        public function test() {
            $default_cache_limit_gb = (float) FASTPIXEL_DEFAULT_CACHE_LIMIT_GB;
            $this->passed = true;
            //checking if config file params match database params, if not then updating config to database params
            $options = [
                'fastpixel_serve_stale' => false,
                'fastpixel_display_cached_for_logged' => false,
                'fastpixel_expired_cleanup' => false,
                'fastpixel_expired_cleanup_limit_gb' => $default_cache_limit_gb,
                'fastpixel_cache_lifetime' => 1,
                'fastpixel_javascript_optimization' => 1,
                'fastpixel_exclusions' => false,
                'fastpixel_cookie_exclusions' => false,
                'fastpixel_user_agent_exclusions' => false,
                'fastpixel_exclude_all_params' => false,
                'fastpixel_params_exclusions' => 'mailpoet_router',
                'fastpixel_registered_params_custom' => '',
                'fastpixel_vary_cache' => false,
                'fastpixel_vary_cache_cookies' => '',
                'fastpixel_mobile_cache' => false,
                'fastpixel_case_sensitive_urls' => false
            ];
            //these keep their new lines, every other list must lose them because config.json readers split on spaces
            $textarea_options = ['fastpixel_registered_params_custom', 'fastpixel_vary_cache_cookies', 'fastpixel_user_agent_exclusions'];
            $modified = false;

            foreach ($options as $option_name => $default_value) {
                $option_value = $this->functions->get_option($option_name, $default_value);
                if (is_string($option_value)) {
                    $option_value = in_array($option_name, $textarea_options, true) ? sanitize_textarea_field($option_value) : sanitize_text_field($option_value);
                }
                if ($this->config_file->get_option($option_name) != $option_value) {
                    $this->config_file->set_option($option_name, $option_value);
                    $modified = true;
                }   
            }
            //an empty whitelist makes every parameter be stripped, rebuild it when the file was written without a settings save
            if (!$this->config_file->get_option('fastpixel_registered_params_list')) {
                $this->config_file->update_registered_params_list();
                $modified = true;
            }
            if ($this->check_permalinks()) {
                $modified = true;
            }
            if ($this->check_wpml()) {
                $modified = true;
            }
            if ($modified) {
                $this->config_file->save_file();
            }
        }

        /**
         * @return bool Always true; this diag doesn't gate activation.
         */
        public function activation_test() {
            return true;
        }

        /**
         * @return void Populates $name with the localized label.
         */
        public function l10n_name() {
            $this->name = esc_html__('Configuration File', 'fastpixel-website-accelerator');
        }

        /**
         * Syncs the config file's `fastpixel_force_trailing_slash` flag
         * with the current permalink structure. Skipped on multisite.
         *
         * @return bool True when the config value changed.
         */
        protected function check_permalinks() {
            //skip check when multisite
            if (function_exists('is_multisite') && is_multisite()) {
                return false;
            }
            //check permalinks
            $modified = false;
            $permalink_stucture = $this->functions->get_option('permalink_structure');
            if (preg_match('/\/$/', $permalink_stucture)) {
                if ($this->config_file->get_option('fastpixel_force_trailing_slash') != true) {
                    $this->config_file->set_option('fastpixel_force_trailing_slash', true);
                    $modified = true;
                }
            } else {
                if ($this->config_file->get_option('fastpixel_force_trailing_slash') != false) {
                    $this->config_file->set_option('fastpixel_force_trailing_slash', false);
                    $modified = true;
                }
            }
            return $modified;
        }

        /**
         * Syncs the `fastpixel_wpml_use_directory_for_default_language`
         * config flag with WPML's `directory_for_default_language` URL
         * setting. Skipped on multisite; when WPML is inactive, resets
         * the flag to false.
         *
         * @return bool True when the config value changed.
         */
        protected function check_wpml() {
            //probably WPML should not be used with multisite
            if (function_exists('is_multisite') && is_multisite()) {
                return false;
            }
            $force_redirect_for_default_language = $this->config_file->get_option('fastpixel_wpml_use_directory_for_default_language');
            //if wpml is enabled
            if (defined('ICL_SITEPRESS_VERSION')) {
                $settings = get_option('icl_sitepress_settings');
                $use_directory = false;
                if (!empty($settings['urls']['directory_for_default_language'])) {
                    $use_directory = $settings['urls']['directory_for_default_language'];
                }
                if ($use_directory == true && $force_redirect_for_default_language == false) {
                    $this->config_file->set_option('fastpixel_wpml_use_directory_for_default_language', true);
                    return true;
                } elseif ($use_directory == false && $force_redirect_for_default_language == true) {
                    $this->config_file->set_option('fastpixel_wpml_use_directory_for_default_language', false);
                    return true;
                }
                return false;
            } else {
                if ($force_redirect_for_default_language == true) {
                    $this->config_file->set_option('fastpixel_wpml_use_directory_for_default_language', false);
                    return true;
                }
                return false;
            }
        }
    }
    new FASTPIXEL_Diag_Test_Config();
}
