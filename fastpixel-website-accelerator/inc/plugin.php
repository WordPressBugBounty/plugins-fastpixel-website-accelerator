<?php
/**
 * FastPixel main plugin controller: activation, deactivation, upgrade wiring.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Plugin')) {
    /**
     * Wires activation/deactivation hooks, keeps the advanced-cache.php drop-in in sync with
     * the plugin version, and forwards ObjectCache save events to the sync helper. Not a
     * singleton (autoload flow instantiates once, from inc/autoload.php). On admin/CLI runs
     * it also registers register_activation_hook / register_deactivation_hook.
     */
    class FASTPIXEL_Plugin
    {
        /**
         * Plugin versions whose upgrade path requires a full cache purge_all().
         *
         * @var string[]
         */
        private const VERSIONS_REQUIRE_PURGE = [
            // Add versions here that require a purge on upgrade.
            '1.0.0',
        ];
        /** @var FASTPIXEL_Config_Model Cache configuration singleton. */
        private $cache_config;
        /** @var FASTPIXEL_Functions Functions helper singleton. */
        protected $functions;

        /**
         * Wires config/functions singletons, activation hooks on admin/CLI, plugin upgrade
         * clean-up + regeneration for advanced-cache.php, and the object-cache sync bridge.
         */
        public function __construct()
        {
            $this->cache_config = FASTPIXEL_Config_Model::get_instance();
            $this->functions = FASTPIXEL_Functions::get_instance();

            if (is_admin() || defined('WP_CLI')) {
                $this->admin_init();
            }
            //if the plugin version has changed, delete as soon as possible the advanced-cache.php file and regenerate it on init.
            add_action('plugins_loaded', [$this, 'maybe_cleanup_ac_file']);
            add_action('plugins_loaded', [$this, 'maybe_add_homepage_to_purge_urls']);
            add_action('init', [$this, 'maybe_regenerate_ac_file']);
            add_action('fastpixel/objectcache/after_save', [$this, 'sync_object_cache_dropin'], 20, 1);
            add_action('wp_ajax_fastpixel_deactivate_plugin_feedback', [$this, 'feedback']);
        }

        /**
         * Registers activation/deactivation hooks. Called only from admin or WP-CLI context.
         *
         * @return void
         */
        public function admin_init()
        {
            //registering activate/deactivate plugin hooks
            register_activation_hook(FASTPIXEL_PLUGIN_FILE, [$this, 'activate']);
            register_deactivation_hook(FASTPIXEL_PLUGIN_FILE, [$this, 'deactivate']);
        }

        /**
         * Plugin activation callback.
         *
         * Rejects per-blog activation on multisite, probes pageviews status, runs the diag
         * suite, writes advanced-cache.php + wp-config.php's WP_CACHE, ensures the cache
         * directory tree exists, seeds "fresh install" defaults (the "Fast" preset), redirects
         * new users to onboarding, saves the config file, schedules the cache cleanup job,
         * conditionally triggers purge_all on flagged upgrade versions, and records the
         * current plugin version.
         *
         * @return void
         */
        public function activate()
        {
            $default_cache_limit_gb = (float) FASTPIXEL_DEFAULT_CACHE_LIMIT_GB;
            if (is_multisite() && get_current_blog_id() > 1) {
                wp_die(esc_html__('Only network activation allowed', 'fastpixel-website-accelerator'));
            }
            if (class_exists('FASTPIXEL\FASTPIXEL_Request')) {
                FASTPIXEL_Request::get_instance()->probe_pageviews_status();
            }
            $diag = FASTPIXEL_Diag::get_instance();
            if ($diag->run_activation_tests() && !defined('WP_CLI')) {
                $file_updated = $this->functions->update_ac_file();
                if ($file_updated && !$this->functions->get_wp_cache_status()) {
                    $this->functions->update_config_file(true);
                }
            }
            if ((bool) $this->functions->get_option('fastpixel_object_cache_enabled', false)) {
                $this->functions->sync_object_cache_dropin();
            }
            //creating cache dir if not exists to avoid later errors
            $cache_dir = rtrim(WP_CONTENT_DIR, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR;
            //creating plugins cache dir
            if (!file_exists($cache_dir . FASTPIXEL_TEXTDOMAIN)) {
                wp_mkdir_p($cache_dir . FASTPIXEL_TEXTDOMAIN);
            }
            //initializing filesystem
            global $wp_filesystem;
            if (empty($wp_filesystem)) {
                require_once ABSPATH . '/wp-admin/includes/file.php';
                WP_Filesystem();
            }
            //creating index.php for safety
            if (!file_exists($cache_dir . 'index.php')) {
                if (!$wp_filesystem->put_contents($cache_dir . 'index.php', '<?php'.chr(13).'//silence is golden')) {
                    FASTPIXEL_DEBUG::log('Error while putting empty index.php into cache directory');
                }
            }
            //checking if there was already installed plugin
            $api_key = $this->functions->get_option('fastpixel_api_key');
            $js_optimization_option = $this->functions->get_option('fastpixel_javascript_optimization', null);
            $is_fresh_install = ($js_optimization_option === null);

            //automatically enable default preset (Fast)
            if ($is_fresh_install) {
                $default_options = [
                    'fastpixel_serve_stale'             => false,
                    'fastpixel_expired_cleanup'         => false,
                    'fastpixel_expired_cleanup_limit_gb' => $default_cache_limit_gb,
                    'fastpixel_exclusions'              => implode("\r\n", ['/checkout', '/cart', '/my-account']),
                    'fastpixel_cookie_exclusions'       => implode("\r\n", []),
                    'fastpixel_javascript_optimization' => 2, //for fast preset
                    'fastpixel_javascript_exclude_gdpr' => true, //for basic preset
                    'fastpixel_cache_lifetime'          => 1,
                    'fastpixel_images_optimization'     => 1, //for fast preset
                    'fastpixel_images_crop'             => true, //for fast preset
                    'fastpixel_fonts_soft'              => false, //for fast preset
                    'fastpixel_exclude_all_params'      => true,
                    'fastpixel_params_exclusions'       => implode("\r\n", ['mailpoet_router']),
                    'fastpixel_speculation_rules'       => true,
                    'fastpixel_speculation_mode'        => 'prerender',
                    'fastpixel_speculation_eagerness'   => 'eager',
                    'fastpixel_purge_on_plugin_update'  => 'notify', //existing sites keep 'clear'
                ];
                foreach($default_options as $option_name => $option_value) {
                    $this->functions->update_option($option_name, $option_value);
                    $this->cache_config->set_option($option_name, $option_value);
                }
            }

            if (empty($api_key)) {
                // Set transient to redirect to onboarding page on next admin page load
                if (!defined('WP_CLI')) {
                    set_transient('fastpixel_redirect_to_onboarding', true, 30);
                }
            }
            //updating config always
            $this->cache_config->save_file();
            if (class_exists('FASTPIXEL\FASTPIXEL_Cache_Cleanup')) {
                FASTPIXEL_Cache_Cleanup::get_instance()->maybe_schedule();
            }

            //run purge_all only for specific upgrade versions
            if ($this->should_purge_on_upgrade()) {
                $be_cache = FASTPIXEL_Backend_Cache::get_instance();
                $be_cache->purge_all();
            }
            $this->functions->update_option('fastpixel_plugin_version', FASTPIXEL_VERSION);
        }

        /**
         * Plugin deactivation callback.
         *
         * Optionally clears the cache directory (when ?fastpixel-delete-cached-files=1 or
         * ?fastpixel-action=delete_cached_files is present; see delete_cache_dir(), a failure
         * there does not stop the rest of the teardown) and the FastPixel options
         * (?fastpixel-delete-options=1), removes advanced-cache.php, disables the
         * object-cache drop-in, flips WP_CACHE off in wp-config.php, and clears the
         * cache cleanup cron schedule. The cache directory is cleared last, so a slow
         * deletion cannot keep the drop-in active.
         *
         * @return void
         */
        public function deactivate()
        {
            $ac_file = $this->functions->get_ac_file_path();
            if (file_exists($ac_file)) {
                wp_delete_file($ac_file);
                clearstatcache(true, $ac_file);
                if (file_exists($ac_file)) {
                    FASTPIXEL_Debug::error('Deactivate: advanced-cache.php could not be deleted', $ac_file);
                }
            }
            if (!$this->functions->disable_object_cache_dropin()) {
                FASTPIXEL_Debug::error('Deactivate: object-cache.php drop-in could not be disabled', $this->functions->get_object_cache_last_error());
            }
            //disabling WP_CACHE on deactivate
            $this->functions->update_config_file(false);
            if ($this->functions->is_wp_cache_enabled_in_config()) {
                FASTPIXEL_Debug::error('Deactivate: WP_CACHE could not be turned off in wp-config.php', $this->functions->get_wp_config_path());
            }
            if (class_exists('FASTPIXEL\FASTPIXEL_Cache_Cleanup')) {
                FASTPIXEL_Cache_Cleanup::clear_schedule();
            }

            if (class_exists('FASTPIXEL\FASTPIXEL_Request')) {
                FASTPIXEL_Request::get_instance()->probe_pageviews_status();
            }

            if ($this->should_delete_options_on_deactivate()) {
                $this->delete_fastpixel_options();
            }

            //checking if user want to delete cached files
            if ($this->should_delete_cached_files_on_deactivate()) {
                $this->delete_cache_dir();
            }
        }

        /**
         * Recursively deletes the cache directory through WP_Filesystem, for deactivate().
         *
         * Sets up $wp_filesystem first, since it isn't ready yet on deactivation.
         * Failures are logged, not fatal, so deactivate() still finishes its cleanup.
         *
         * @return bool True when the cache directory was deleted (or did not exist).
         */
        private function delete_cache_dir(): bool
        {
            global $wp_filesystem;
            $cache_dir = $this->functions->get_cache_dir();
            if (empty($wp_filesystem)) {
                require_once ABSPATH . 'wp-admin/includes/file.php';
                // false when the transport could not connect (e.g. FTP without credentials):
                // $wp_filesystem is then set but unusable
                if (!WP_Filesystem()) {
                    FASTPIXEL_Debug::log('Deactivate: WP_Filesystem initialization failed, cache directory not deleted', $cache_dir);
                    return false;
                }
            }
            if (!$wp_filesystem->rmdir($cache_dir, true)) {
                FASTPIXEL_Debug::log('Deactivate: cache directory could not be deleted', $cache_dir);
                return false;
            }
            return true;
        }

        /**
         * fastpixel/objectcache/after_save handler that keeps wp-content/object-cache.php in
         * sync with the saved settings and logs the sync error surface on failure.
         *
         * @param array $object_cache_data Payload passed by the objectcache save action; non-arrays default to [].
         * @return void
         */
        public function sync_object_cache_dropin($object_cache_data = [])
        {
            $payload = is_array($object_cache_data) ? $object_cache_data : [];
            $result = $this->functions->sync_object_cache_dropin($payload);
            if (!$result && class_exists('FASTPIXEL\FASTPIXEL_Debug')) {
                FASTPIXEL_Debug::log('Object cache drop-in sync failed.', [
                    'error' => $this->functions->get_object_cache_last_error(),
                    'enabled' => $payload['enabled'] ?? null,
                ]);
            }
        }

        /**
         * wp_ajax_fastpixel_deactivate_plugin_feedback handler.
         *
         * Verifies the deactivate-plugin nonce, forwards the {reason, details, anonymous}
         * payload to FASTPIXEL_Request::feedback() and prints a JSON status envelope.
         * Ends the request via wp_die() in both branches.
         *
         * @return void
         */
        public function feedback() {
            check_ajax_referer('fastpixel_deactivate_plugin', 'security');
            $reason = isset($_POST['reason']) && !empty($_POST['reason']) ? sanitize_text_field($_POST['reason']) : '';
            $details = isset($_POST['details']) && !empty($_POST['details']) ? sanitize_text_field($_POST['details']) : '';
            $anonymous = isset($_POST['anonymous']) ? (bool) sanitize_text_field($_POST['anonymous']) : null;
            if (!empty($reason) && class_exists('FASTPIXEL\FASTPIXEL_Request')) {
                $request_data =[
                    'reason' => $reason,
                    'details' => $details,
                    'anonymous' => $anonymous
                ];
                $request = new FASTPIXEL_Request();
                $result = $request->feedback($request_data);
                echo json_encode(['status' => $result]);
                wp_die();
            }
            echo json_encode(['status' => true]);
            wp_die();
        }

        /**
         * plugins_loaded hook: deletes the stale advanced-cache.php when the stored plugin
         * version does not match FASTPIXEL_VERSION so init can regenerate it fresh.
         *
         * @return void
         */
        public function maybe_cleanup_ac_file()
        {
            $stored_version = $this->functions->get_option('fastpixel_plugin_version');
            if ($stored_version !== FASTPIXEL_VERSION) {
                $ac_path = $this->functions->get_ac_file_path();
                if ($ac_path && file_exists($ac_path)) {
                    wp_delete_file($ac_path);
                }
            }
        }

        /**
         * plugins_loaded hook: on upgrade from 2.2.0 or older, where the homepage was purged on
         * its own, prepends '/' to a saved Always Purge URL(s) list. Unsaved lists default to '/'.
         *
         * @return void
         */
        public function maybe_add_homepage_to_purge_urls()
        {
            $stored_version = $this->functions->get_option('fastpixel_plugin_version');
            if ($stored_version === FASTPIXEL_VERSION || !version_compare((string) $stored_version, '2.2.0', '<=')) {
                return;
            }
            $urls = $this->functions->get_option('fastpixel_always_purge_urls');
            if ($urls !== false && !in_array('/', $this->functions->split_lines($urls), true)) {
                $this->functions->update_option('fastpixel_always_purge_urls', trim("/\r\n" . $urls));
            }
        }

        /**
         * init hook: on version mismatch, runs the diag suite and rewrites advanced-cache.php,
         * bumping the stored fastpixel_plugin_version on success.
         *
         * @return void
         */
        public function maybe_regenerate_ac_file()
        {
            $stored_version = $this->functions->get_option('fastpixel_plugin_version');
            if ($stored_version === FASTPIXEL_VERSION) {
                return;
            }
            $diag = FASTPIXEL_Diag::get_instance();
            if ($diag->run_activation_tests()) {
                $file_updated = $this->functions->update_ac_file();
                if ($file_updated) {
                    $this->functions->update_option('fastpixel_plugin_version', FASTPIXEL_VERSION);
                    return;
                }
                FASTPIXEL_Debug::log('Advanced cache file could not be regenerated during init');
            } else {
                FASTPIXEL_Debug::log('Activation tests failed; advanced cache file not regenerated during init');
            }
        }

        /**
         * @return bool True when the current FASTPIXEL_VERSION is in VERSIONS_REQUIRE_PURGE.
         */
        private function should_purge_on_upgrade(): bool
        {
            return in_array(FASTPIXEL_VERSION, self::VERSIONS_REQUIRE_PURGE, true);
        }

        /**
         * @return bool True when deactivation was triggered with the "delete cached files" opt-in.
         */
        private function should_delete_cached_files_on_deactivate(): bool
        {
            if (isset($_GET['fastpixel-delete-cached-files'])) {
                return (bool) absint($_GET['fastpixel-delete-cached-files']);
            }

            return isset($_GET['fastpixel-action']) && sanitize_text_field($_GET['fastpixel-action']) === 'delete_cached_files';
        }

        /**
         * @return bool True when deactivation was triggered with the "delete options" opt-in.
         */
        private function should_delete_options_on_deactivate(): bool
        {
            return isset($_GET['fastpixel-delete-options']) && (bool) absint($_GET['fastpixel-delete-options']);
        }

        /**
         * Bulk-deletes every fastpixel_* option and matching transients from the options
         * (and, on multisite, sitemeta) table using LIKE queries with ESCAPE.
         *
         * @return void
         */
        private function delete_fastpixel_options(): void
        {
            global $wpdb;

            if (!isset($wpdb)) {
                return;
            }

            $option_patterns = [
                'fastpixel\\_%',
                '\\_transient\\_fastpixel\\_%',
                '\\_transient\\_timeout\\_fastpixel\\_%',
            ];

            $blog_ids = [0];
            if (is_multisite() && function_exists('get_sites')) {
                $blog_ids = get_sites(['fields' => 'ids', 'number' => 0]);
            }

            foreach ($blog_ids as $blog_id) {
                if ($blog_id) {
                    switch_to_blog($blog_id);
                }
                foreach ($option_patterns as $pattern) {
                    $wpdb->query(
                        $wpdb->prepare(
                            "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s ESCAPE '\\\\'",
                            $pattern
                        )
                    );
                }
                if ($blog_id) {
                    restore_current_blog();
                }
            }

            if (is_multisite() && isset($wpdb->sitemeta)) {
                $site_patterns = [
                    'fastpixel\\_%',
                    '\\_site\\_transient\\_fastpixel\\_%',
                    '\\_site\\_transient\\_timeout\\_fastpixel\\_%',
                ];

                foreach ($site_patterns as $pattern) {
                    $wpdb->query(
                        $wpdb->prepare(
                            "DELETE FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s ESCAPE '\\\\'",
                            $pattern
                        )
                    );
                }
            }
        }
    }
    new FASTPIXEL_Plugin();
}
