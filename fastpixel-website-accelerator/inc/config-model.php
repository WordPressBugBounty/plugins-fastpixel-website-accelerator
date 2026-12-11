<?php
/**
 * FastPixel cache configuration model backed by the on-disk config.json file.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Config_Model')) {
    /**
     * Singleton that owns the FastPixel option set used by the frontend cache pipeline.
     *
     * The config is persisted to <cache_dir>/config.json so advanced-cache.php can read it
     * before WordPress is fully loaded (native option APIs would not yet be available).
     * On admin requests, hooks itself to admin_init to pick up posted settings changes.
     */
    class FASTPIXEL_Config_Model {

        /** @var self|null Singleton reference. */
        public static $instance;
        /** @var array Option defaults, overlaid by whatever is loaded from config.json. */
        protected $options = [
            'fastpixel_serve_stale'                             => false,
            'fastpixel_display_cached_for_logged'               => false,
            'fastpixel_expired_cleanup'                         => false,
            'fastpixel_expired_cleanup_limit_gb'                => 10,
            'fastpixel_javascript_optimization'                 => 1, //1 => 'optimize', 2 => 'delaycritical', 3 => 'donotoptimize'
            'fastpixel_cache_lifetime'                          => 1, //1 => unlimited, 2 => 24H, 3 => 12H
            'fastpixel_enabled_modules'                         => [],
            //Global Cache state from the dashboard, here so advanced-cache.php can read it before WordPress
            'fastpixel_global_cache'                            => false,
            'fastpixel_exclusions'                              => false,
            'fastpixel_cookie_exclusions'                       => false,
            'fastpixel_user_agent_exclusions'                   => false,
            'fastpixel_exclude_all_params'                      => false,
            'fastpixel_params_exclusions'                       => 'mailpoet_router',
            'fastpixel_registered_params_custom'                => '',
            'fastpixel_registered_params_list'                  => [],
            'fastpixel_vary_cache'                              => false,
            'fastpixel_vary_cache_cookies'                      => '',
            'fastpixel_mobile_cache'                            => false,
            'fastpixel_force_trailing_slash'                    => true, //used in single site install, usually is set to true
            'fastpixel_case_sensitive_urls'                     => false,
            'fastpixel_wpml_use_directory_for_default_language' => false
        ];
        /** @var string Directory that hosts config.json (cache dir). */
        protected $config_dir;
        /** @var string Absolute path to config.json. */
        protected $config_file;
        /** @var FASTPIXEL_Functions FASTPIXEL_Functions instance. */
        protected $functions;
        /** @var string|false Cached API key value (unused in current code). */
        protected $api_key;

        /**
         * Loads config.json from disk, applies a one-time migration for the
         * legacy fastpixel_expired_cleanup_days key, and (on admin requests only)
         * hooks admin_init to persist posted settings via update_config().
         */
        public function __construct() {
            //creating instance
            if (!empty(self::$instance)) {
                return;
            }
            self::$instance = $this;
            //creating functions instance
            $this->functions = FASTPIXEL_Functions::get_instance();
            //setting config dir
            $this->config_dir = $this->functions->get_cache_dir();
            //setting config file
            $this->config_file =  $this->config_dir . DIRECTORY_SEPARATOR . 'config.json';

            //reading options from file if file exists
            if (file_exists($this->config_file)) {
                /*
                 * can't use here wordpress native functions(WP_Filesystem) because this function fires early in advanced-cache.php
                 */
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- none available before WordPress is loaded.
                $json = json_decode(file_get_contents($this->config_file), true); //phpcs:ignore
                if (is_array($json) && !array_key_exists('fastpixel_expired_cleanup_limit_gb', $json) && array_key_exists('fastpixel_expired_cleanup_days', $json)) {
                    $json['fastpixel_expired_cleanup_limit_gb'] = $json['fastpixel_expired_cleanup_days'];
                }
                $this->options = array_merge($this->options, ($json != null ? $json : []));
            }
            //function that create/update config file
            if (is_admin()) {
                add_action('admin_init', [$this, 'update_config']);
            }
        }

        /**
         * @return self
         */
        public static function get_instance() {
            if (empty(self::$instance)) {
                self::$instance = new FASTPIXEL_Config_Model();
            }
            return self::$instance;
        }

        /**
         * Serializes $this->options to <cache_dir>/config.json via WP_Filesystem.
         * Fires the fastpixel/settings/config/save action first so extensions can
         * mutate the model before the write.
         *
         * @return void
         */
        public function save_file() {
            do_action('fastpixel/settings/config/save', $this);
            if (!file_exists($this->config_dir)) {
                wp_mkdir_p($this->config_dir);
            }
            //initializing filesystem
            global $wp_filesystem;
            if (empty($wp_filesystem)) {
                require_once ABSPATH . '/wp-admin/includes/file.php';
                WP_Filesystem();
            }
            //saving config file
            if (!$wp_filesystem->put_contents($this->config_file, wp_json_encode($this->options))) {
                FASTPIXEL_DEBUG::log('Unable to save configuration file');
            }
        }

        /**
         * admin_init callback that applies a POSTed FastPixel settings form to $this->options.
         *
         * Verifies the fastpixel-settings nonce, then walks the whitelist of accepted option
         * names, sanitizes each value, applies via set_option(), refreshes the registered
         * params allow-list, syncs the trailing-slash option to permalink structure, and
         * writes the file.
         *
         * @return void
         */
        public function update_config() {
            //checking for post request and fastpixel-nonce
            if (isset($_SERVER['REQUEST_METHOD']) &&
                sanitize_text_field($_SERVER['REQUEST_METHOD']) == 'POST' &&
                isset($_POST['fastpixel-nonce'])) {
                if (wp_verify_nonce(sanitize_key($_POST['fastpixel-nonce']), 'fastpixel-settings')) {
                    $options = [
                        'fastpixel_serve_stale',
                        'fastpixel_display_cached_for_logged',
                        'fastpixel_expired_cleanup',
                        'fastpixel_expired_cleanup_limit_gb',
                        'fastpixel_javascript_optimization',
                        'fastpixel_cache_lifetime',
                        'fastpixel_exclusions',
                        'fastpixel_cookie_exclusions',
                        'fastpixel_user_agent_exclusions',
                        'fastpixel_params_exclusions',
                        'fastpixel_exclude_all_params',
                        'fastpixel_registered_params_custom',
                        'fastpixel_vary_cache',
                        'fastpixel_vary_cache_cookies',
                        'fastpixel_mobile_cache',
                        'fastpixel_case_sensitive_urls',
                    ];
                    foreach($options as $option_name) {
                        //validating checkboxes
                        if (in_array($option_name, [
                            'fastpixel_serve_stale',
                            'fastpixel_display_cached_for_logged',
                            'fastpixel_expired_cleanup',
                            'fastpixel_exclude_all_params',
                            'fastpixel_vary_cache',
                            'fastpixel_mobile_cache',
                            'fastpixel_case_sensitive_urls'
                        ])) {
                            if (isset($_POST[$option_name]) && $_POST[$option_name]) {
                                $value = true;
                            } else {
                                $value = false;
                            }
                            $r = $this->set_option($option_name, $value);
                        } else {
                            // other fields
                            if (isset($_POST[$option_name])) {
                                // textarea-like option: keep newlines so we can split per line
                                if (in_array($option_name, ['fastpixel_registered_params_custom', 'fastpixel_vary_cache_cookies', 'fastpixel_user_agent_exclusions'], true)) {
                                    $this->set_option($option_name, sanitize_textarea_field($_POST[$option_name]));
                                } else {
                                    $this->set_option($option_name, sanitize_text_field($_POST[$option_name]));
                                }
                            }
                        }
                    }
                    $this->update_registered_params_list();
                    $this->check_permalinks();
                }
                $this->save_file();
            }
        }

        /**
         * @param string $option_name
         * @return mixed The stored value, or false when the option is not registered.
         */
        public function get_option($option_name) {
            if (isset($this->options[$option_name])) {
                return $this->options[$option_name];
            }
            return false;
        }

        /**
         * Only assigns when $option_name is a known key (see the $options default set).
         *
         * @param string $option_name
         * @param mixed  $option_value
         * @return bool True when the option was updated, false when the key is unknown.
         */
        public function set_option($option_name, $option_value = false)
        {
            if (array_key_exists($option_name, $this->options)) {
                $this->options[$option_name] = $option_value;
                return true;
            }
            return false;
        }

        /**
         * Aligns fastpixel_force_trailing_slash with WordPress' permalink_structure
         * (has a trailing slash → force_trailing_slash true). No-op on multisite.
         *
         * @return false|void False when running under multisite (no update performed).
         */
        protected function check_permalinks() {
            //check permalinks
            if (function_exists('is_multisite') && is_multisite()) {
                return false;
            }
            $permalink_stucture = $this->functions->get_option('permalink_structure');
            if (preg_match('/\/$/', $permalink_stucture)) {
                $this->set_option('fastpixel_force_trailing_slash', true);
            } else {
                $this->set_option('fastpixel_force_trailing_slash', false);
            }
        }

        /**
         * Rebuilds the fastpixel_registered_params_list option by combining WordPress'
         * public_query_vars/query_vars with the free-form textarea input stored in
         * fastpixel_registered_params_custom (comma- or newline-separated,
         * "name" or "name=value" entries), then sorted, unique and stringified.
         *
         * Public since cee86af / d479d94 so FASTPIXEL_Diag_Test_Config::test() can rebuild
         * the list when config.json was written without a settings save. Only updates
         * $this->options; the caller is responsible for save_file().
         *
         * @return void
         */
        public function update_registered_params_list() {
            global $wp;

            $registered_params = [];

            // 1) Start from all registered/public query vars, not only current request vars.
            // in some dynamic requests, $wp->query_vars can be empty, while $wp->public_query_vars
            // still contains the allowlisted vars registered by WordPress/plugins/themes.
            if (isset($wp) && is_object($wp) && isset($wp->public_query_vars) && is_array($wp->public_query_vars)) {
                $registered_params = $wp->public_query_vars;
            } elseif (isset($wp) && is_object($wp) && isset($wp->query_vars) && is_array($wp->query_vars)) {
                $registered_params = array_keys($wp->query_vars);
            }

            // 2) put also the client input -> textarea "Registered Parameters".
            //   must accept "param_name" and also "param_name=param_value",
            //    also we support comma separated or new line separaed
            $custom_raw = isset($this->options['fastpixel_registered_params_custom']) ? (string) $this->options['fastpixel_registered_params_custom'] : '';
            if ($custom_raw !== '') {
                $lines = $this->functions->split_lines($custom_raw);
                foreach ($lines as $line) {
                    if ($line === '') {
                        continue;
                    }
                    // comma separated
                    $chunks = explode(',', $line);
                    foreach ($chunks as $chunk) {
                        $chunk = trim($chunk);
                        if ($chunk === '') {
                            continue;
                        }
                        // take also "param=val"
                        $parts = explode('=', $chunk, 2);
                        $param_name = trim($parts[0]);
                        if ($param_name === '') {
                            continue;
                        }
                        if (!in_array($param_name, $registered_params, true)) {
                            $registered_params[] = $param_name;
                        }
                    }
                }
            }

            $registered_params = array_map('strval', $registered_params);
            $registered_params = array_filter($registered_params, function ($param) {
                return $param !== '';
            });
            $registered_params = array_unique($registered_params);
            sort($registered_params);
            $this->set_option('fastpixel_registered_params_list', $registered_params);
        }
    }
}
