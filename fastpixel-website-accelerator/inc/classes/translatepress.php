<?php
/**
 * Front-end integration shim for the TranslatePress multilingual plugin.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_TranslatePress_Front')) {
    /**
     * TranslatePress front-end compatibility layer.
     *
     * When TranslatePress is active (TRP_Translate_Press class present after
     * plugins_loaded), removes the FASTPIXEL_Local_Cache front-end buffer
     * capture and its shutdown save action, effectively disabling the local
     * page cache for TranslatePress-managed responses. Rationale: the local
     * cache would freeze one language variant per URL and defeat runtime
     * translation. See the TODO in the constructor: this is an interim
     * disable-all approach.
     *
     * Singleton via get_instance(); constructor also assigns self::$instance.
     * The file self-instantiates a single instance at the bottom on include.
     */
    class FASTPIXEL_TranslatePress_Front
    {
        /** @var self|null Shared singleton instance. */
        public static $instance;

        /**
         * Captures the singleton reference and schedules the TranslatePress
         * detection on plugins_loaded so the target class has a chance to
         * be declared before it is looked up.
         */
        public function __construct()
        {
            self::$instance = $this;
            //TODO: check if we need local cache for frontend, now we disable it for TranslatePress
            add_action('plugins_loaded', function () {
                if (class_exists('TRP_Translate_Press')) {
                    $local_cache = FASTPIXEL_Local_Cache::get_instance();
                    remove_action('fastpixel/shutdown', [$local_cache, 'get_buffer'], 10); //removing local cache buffer action
                    remove_action('fastpixel/shutdown/request/before', [$local_cache, 'save'], 10); //removing function that save buffer to file
                }
            });
        }

        /**
         * Returns the shared singleton instance, creating it if needed.
         *
         * @return self
         */
        public static function get_instance()
        {
            if (empty(self::$instance)) {
                self::$instance = new FASTPIXEL_TranslatePress_Front();
            }
            return self::$instance;
        }
    }
    new FASTPIXEL_TranslatePress_Front();
}
