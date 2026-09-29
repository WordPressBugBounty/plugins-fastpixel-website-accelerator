<?php
/**
 * Diagnostics test: cache-cleanup cron has run in the last 2 days.
 *
 * When the Cache Size Limit ("fastpixel_expired_cleanup") is enabled but
 * neither `fastpixel_cache_cleanup_last_run` nor
 * `fastpixel_cache_cleanup_enabled_at` has changed within the grace
 * period, adds a dismissible warning notice.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Diag_Test_Cache_Cleanup_Stale')) {
    /**
     * Concrete diagnostics test that flags a stalled cache-cleanup cron.
     */
    class FASTPIXEL_Diag_Test_Cache_Cleanup_Stale extends FASTPIXEL_Diag_Test
    {
        /**
         * @var int
         */
        protected $order_id = 22;

        /**
         * @var string
         */
        protected $name = 'Cache Cleanup Cron Stale';

        /**
         * Only produces a banner; hidden from the diagnostics tab.
         *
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
        protected $config;

        /**
         * Grace period after which the cron is considered stale (2 days).
         *
         * @var int
         */
        protected const STALE_GRACE_PERIOD = 2 * DAY_IN_SECONDS;

        /**
         * Constructor: resolves the functions and config-file singletons.
         */
        public function __construct()
        {
            parent::__construct();
            $this->functions = FASTPIXEL_Functions::get_instance();
            $this->config = FASTPIXEL_Config_Model::get_instance();
        }

        /**
         * Emits a dismissible warning notice when the cron reference
         * timestamp is older than STALE_GRACE_PERIOD.
         *
         * @return void
         */
        public function test()
        {
            if (!$this->config->get_option('fastpixel_expired_cleanup')) {
                return;
            }

            $last_run = (int) $this->functions->get_option('fastpixel_cache_cleanup_last_run', 0);
            $reference_time = $last_run ?: (int) $this->functions->get_option('fastpixel_cache_cleanup_enabled_at', 0);
            if (!$reference_time || (time() - $reference_time) < self::STALE_GRACE_PERIOD) {
                return;
            }

            $message = esc_html__('Cache cleanup has not run in the last 2 days. Please make sure a cron mechanism (WP-Cron or a real system cron job calling wp-cron.php) is active on this site so the Cache Size Limit can run automatically.', 'fastpixel-website-accelerator');
            $this->add_notification_message($message, 'warning', true, 'diag-cache-cleanup-stale');
        }

        /**
         * @return void Populates $name with the localized label.
         */
        public function l10n_name()
        {
            $this->name = esc_html__('Cache Cleanup Cron Stale', 'fastpixel-website-accelerator');
        }
    }
    new FASTPIXEL_Diag_Test_Cache_Cleanup_Stale();
}
