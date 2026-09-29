<?php
/**
 * FastPixel WP-Cron heartbeat monitor.
 *
 * Tracks how recently `DOING_CRON` was observed by writing a timestamp file
 * inside the cache directory, and enables an alternate cache-request path
 * (via `fastpixel/cache_files/run_cron`) when the heartbeat is stale.
 *
 * @package FASTPIXEL
 */

namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Cron_Jobs')) {
    /**
     * WP-Cron availability probe.
     *
     * Singleton (see {@see self::get_instance()}) and self-instantiated at
     * the bottom of this file. Behaviour depends on the request context:
     * - `DISABLE_WP_CRON` truthy: constructor exits early.
     * - `DOING_CRON` truthy: writes a fresh timestamp to
     *   `<cache-dir>/cron` via {@see update_timestamp()}.
     * - Otherwise: {@see check_timestamp()} reads the same file and, if
     *   more than 10 minutes have passed without a cron heartbeat, hooks
     *   `fastpixel/cache_files/run_cron` to return true so
     *   {@see FASTPIXEL_Cache_Files::handle_wordpress_shutdown()} triggers
     *   the outbound cache request via the front-end request instead of
     *   waiting for cron.
     */
    class FASTPIXEL_Cron_Jobs
    {
        /** @var bool Debug flag (compile-time). */
        protected $debug = false;
        /** @var self|null Singleton instance. */
        public static $instance;
        /** @var FASTPIXEL_Functions */
        protected $functions;
        /** @var FASTPIXEL_Config_Model */
        protected $config;
        /** @var string Absolute path to the `<cache-dir>/cron` timestamp file. */
        protected $cron_path;
        /** @var int Maximum seconds allowed between cron heartbeats before the front-end takes over (10 min). */
        protected $cron_wait_time = 60 * 10; // 10 mins

        /**
         * Sets up paths and, depending on the request context, either
         * refreshes the heartbeat file or checks whether the front-end
         * needs to take over the cache-request work.
         *
         * @return void
         */
        public function __construct() {
            self::$instance = $this;
            if (defined('DISABLE_WP_CRON') && DISABLE_WP_CRON) {
                return; // If WP Cron is disabled, do not proceed
            }
            //initializing functions and config
            $this->functions = FASTPIXEL_Functions::get_instance();
            $this->config    = FASTPIXEL_Config_Model::get_instance();
            $this->cron_path = $this->functions->get_cache_dir() . DIRECTORY_SEPARATOR . 'cron';

            if (defined('DOING_CRON') && DOING_CRON) {
                $this->update_timestamp();
            } else {
                $this->check_timestamp();
            }
        }

        /**
         * Singleton accessor.
         *
         * @return self
         */
        public static function get_instance()
        {
            if (empty(self::$instance)) {
                self::$instance = new FASTPIXEL_Cron_Jobs();
            }
            return self::$instance;
        }

        /**
         * Writes the current UTC time (as a JSON blob) to the heartbeat
         * file. No-op when the cache directory does not exist.
         *
         * @return false|null False when the cache directory is missing.
         */
        protected function update_timestamp() {
            if (!file_exists($this->functions->get_cache_dir())) {
                return false;
            }
            file_put_contents($this->cron_path, json_encode(['time' => gmdate('Y-m-d H:i:s', time())]));
        }

        /**
         * Compares the heartbeat file mtime against `cron_wait_time`. When
         * more than ten minutes have passed without a cron run, registers
         * a filter on `fastpixel/cache_files/run_cron` that returns true.
         *
         * @return void
         */
        protected function check_timestamp() {
            $filemtime = file_exists($this->cron_path) ? filemtime($this->cron_path) : 0;
            if (time() > ($filemtime + $this->cron_wait_time)) {
                add_filter('fastpixel/cache_files/run_cron', function () {
                    return true;
                });
            }
        }
    }
    new FASTPIXEL_Cron_Jobs();
}
