<?php
/**
 * Diagnostics engine.
 *
 * Loads every FASTPIXEL_Diag_Test model file from
 * inc/backend/models/diag-tests, runs them on `admin_init`, collects the
 * pass/fail matrix for the Diagnostics tab and exposes any resulting
 * notifications to the notices controller.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

use Exception;
defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Diag')) {
    /**
     * Singleton that owns the FastPixel diagnostic tests lifecycle.
     *
     * Self-instantiates at require time (bottom of file). Hooks:
     *  - `admin_init` (priority 1) — run_tests().
     *  - `admin_init` — handles the `fastpixel_diag_action=autofixendpoint`
     *    request (nonce `fastpixel-autofixendpoint`) which asks the cache
     *    controller to re-detect its endpoints; a wrong nonce raises a
     *    flash notice.
     *  - `wp_ajax_fastpixel_deactivate_plugin` — nonced AJAX endpoint used
     *    by the Diagnostics UI to deactivate a conflicting plugin.
     *  - `deactivated_plugin` — companion callback that records whether the
     *    AJAX-triggered deactivation actually succeeded.
     */
    class FASTPIXEL_Diag
    {
        /** @var FASTPIXEL_Diag_Test[] Loaded test models, sorted by order id. */
        protected $tests = [];
        /** @var array Per-test result payloads produced by run_tests(). */
        protected $tests_results = [];
        /** @var array Aggregated notification messages surfaced to notices. */
        protected $notification_messages = [];
        /** @var bool Whether at least one test reported a failure. */
        protected $have_failed_tests = false;
        /** @var self|null Singleton instance. */
        public static $instance;

        /**
         * Load the test models, register the admin_init runners and the
         * autofix-endpoint / deactivate-plugin AJAX endpoints.
         */
        public function __construct()
        {
            self::$instance = $this;
            $this->load_tests_models();

            //running tests on admin_init hook to have all plugins loaded
            add_action('admin_init', [$this, 'run_tests'], 1);

            add_action('wp_ajax_fastpixel_deactivate_plugin', [$this, 'ajax_deactivate_plugin'], 0);
            add_action('deactivated_plugin', [$this, 'deactivated_plugin_hook'], 10, 2);

            add_action('admin_init', function () {
                if (isset($_REQUEST['fastpixel-nonce']) && wp_verify_nonce(sanitize_key($_REQUEST['fastpixel-nonce']), 'fastpixel-autofixendpoint')) {
                    if (isset($_GET['fastpixel_diag_action']) && sanitize_key($_GET['fastpixel_diag_action']) == 'autofixendpoint') {
                        $cache = FASTPIXEL_Cache::get_instance();
                        $cache->check_endpoints();
                        \wp_redirect(esc_url(\wp_get_referer()));
                        exit;
                    }
                } elseif (isset($_GET['fastpixel_diag_action']) && sanitize_key($_GET['fastpixel_diag_action']) == 'autofixendpoint' && 
                isset($_REQUEST['fastpixel-nonce']) && !wp_verify_nonce(sanitize_key($_REQUEST['fastpixel-nonce']), 'fastpixel-autofixendpoint')) {
                    $notices = FASTPIXEL_Notices::get_instance();
                    $notices->add_flash_notice(esc_html__('Automatic endpoint update failed, wrong nonce.', 'fastpixel-website-accelerator'), 'error', true);
                }
            });
        }

        /**
         * @return self Singleton accessor.
         */
        public static function get_instance()
        {
            if (empty(self::$instance)) {
                self::$instance = new FASTPIXEL_Diag();
            }
            return self::$instance;
        }

        /**
         * Include every file in inc/backend/models/diag-tests (which each
         * self-register via add_test_model()), swallowing any Exception
         * into the debug log, then sort the loaded tests by get_order_id().
         *
         * @return void
         */
        protected function load_tests_models()
        {
            if (file_exists(FASTPIXEL_PLUGIN_DIR . '/inc/backend/models/diag-tests') && is_dir(FASTPIXEL_PLUGIN_DIR . '/inc/backend/models/diag-tests')) {
                if ($handle = opendir(FASTPIXEL_PLUGIN_DIR . '/inc/backend/models/diag-tests')) {
                    while (false !== ($entry = readdir($handle))) {
                        if (!in_array($entry, ['.', '..'])) {
                            try {
                                include_once FASTPIXEL_PLUGIN_DIR . '/inc/backend/models/diag-tests/' . $entry;
                            } catch (Exception $e) {
                                FASTPIXEL_DEBUG::log('Exception message -> ', $e->getMessage());
                            }
                        }
                    }
                    closedir($handle);
                }
            }
            usort(
                $this->tests,
                function ($a, $b) {
                    return $a->get_order_id() > $b->get_order_id() ? 1 : ($a->get_order_id() == $b->get_order_id()? 0 : -1);
                }
            );
        }

        /**
         * Register a test model, called by each diag-tests file at include time.
         *
         * @param FASTPIXEL_Diag_Test $model
         * @return void
         */
        public function add_test_model(FASTPIXEL_Diag_Test $model)
        {
            $this->tests[] = $model;
        }

        /**
         * Execute every registered test, collecting results for tests that
         * opt into `display_on_diag_page()` and merging any notification
         * messages for the notices controller. Flips $have_failed_tests as
         * soon as one test reports status=false.
         *
         * @return void
         */
        public function run_tests()
        {
            foreach ($this->tests as $test) {
                $info = $test->get_information();
                if ($test->display_on_diag_page()) {
                    $this->tests_results[] = $info;
                    if ($info['status'] == false) {
                        $this->have_failed_tests = true;
                    }
                }
                if (!empty($info['notification_messages'])) {
                    $this->notification_messages = array_merge($this->notification_messages, $info['notification_messages']);
                }
            }
        }

        /**
         * Run each test's activation-time check (used by plugin activation
         * and by permalinks_change in FASTPIXEL_Backend_Cache).
         *
         * @return bool True when every test's activation_test() passes.
         */
        public function run_activation_tests()
        {
            foreach ($this->tests as $test) {
                if (!$test->activation_test()) {
                    return false;
                }
            }
            return true;
        }

        /**
         * @return array Results for the tests that opt into the diag page.
         */
        public function get_tests_results() {
            return $this->tests_results;
        }

        /**
         * @return array Notification messages collected during run_tests().
         */
        public function get_notification_messages()
        {
            return $this->notification_messages;
        }

        /**
         * AJAX endpoint (`wp_ajax_fastpixel_deactivate_plugin`) that
         * deactivates a plugin from the Diagnostics UI. Uses the
         * `fastpixel_deactivate_plugin`/`security` nonce and reports back
         * whether the deactivated_plugin hook was actually fired.
         *
         * @return void JSON response.
         */
        public function ajax_deactivate_plugin() {
            check_ajax_referer('fastpixel_deactivate_plugin', 'security');
            global $fastpixel_plugin, $fastpixel_plugin_deactivated;
            $fastpixel_plugin = sanitize_text_field($_POST['plugin_file']);
            $fastpixel_plugin_deactivated = false;
            deactivate_plugins($fastpixel_plugin, false, is_multisite());
            if ($fastpixel_plugin_deactivated) {
                wp_send_json_success(['deactivated' => true]);
            } else {
                wp_send_json_success(['deactivated' => false]);
            }
        }

        /**
         * `deactivated_plugin` hook companion for ajax_deactivate_plugin() —
         * flips the global $fastpixel_plugin_deactivated flag when the
         * plugin that was requested is actually deactivated.
         *
         * @param string $plugin          Plugin file basename that was deactivated.
         * @param bool   $network_plugins Whether it was a network-wide deactivation.
         * @return void
         */
        public function deactivated_plugin_hook($plugin, $network_plugins) {
            global $fastpixel_plugin, $fastpixel_plugin_deactivated;
            if (!empty($fastpixel_plugin) && $plugin == $fastpixel_plugin) {
                $fastpixel_plugin_deactivated = true;
            }
        }

        /**
         * @return bool True when at least one test failed on the last run.
         */
        public function have_failed_tests() {
            return $this->have_failed_tests;
        }
    }

    new FASTPIXEL_Diag();
}
