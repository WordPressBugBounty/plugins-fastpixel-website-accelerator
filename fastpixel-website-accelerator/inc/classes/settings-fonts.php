<?php
/**
 * FastPixel fonts-module settings adapter.
 *
 * Translates the `fastpixel_fonts_soft` option into the `ReducedFonts`
 * module payload consumed by the FastPixel API request.
 *
 * @package FASTPIXEL
 */

namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Settings_Fonts')) {
    /**
     * Fonts settings provider (singleton).
     *
     * Singleton (see {@see self::get_instance()}). Not self-instantiated;
     * {@see FASTPIXEL_Request::prepare_request_params()} lazy-loads it.
     * If `FASTPIXEL_Functions` is not available at construction time the
     * instance stays disabled and {@see get_module_settings()} returns an
     * empty array.
     */
    class FASTPIXEL_Settings_Fonts
    {
        /** @var self|null Singleton instance. */
        public static $instance;
        /** @var bool True once dependencies are resolved. */
        protected $enabled = false;
        /** @var FASTPIXEL_Functions */
        protected $functions;

        /**
         * Loads the Functions helper and marks the instance enabled.
         *
         * @return void
         */
        public function __construct()
        {
            if (!class_exists('FASTPIXEL\FASTPIXEL_Functions')) {
                return; //stop early if class not exists
            }
            $this->enabled = true;
            $this->functions = FASTPIXEL_Functions::get_instance();
        }

        /**
         * Singleton accessor.
         *
         * @return self
         */
        public static function get_instance()
        {
            if (empty(self::$instance)) {
                self::$instance = new FASTPIXEL_Settings_Fonts();
            }
            return self::$instance;
        }

        /**
         * Returns the `ReducedFonts` module payload for the API request.
         *
         * When `fastpixel_fonts_soft` is truthy, sets `settings.soft = true`
         * to request the soft-mode font handling.
         *
         * @return array<string,mixed> Empty when the class is not enabled.
         */
        public function get_module_settings(): array {
            if ($this->enabled == true) {
                //fonts params
                $settings['settings'] = [
                    'soft' => false, //default value
                ];
                $force_soft_fonts = $this->functions->get_option('fastpixel_fonts_soft', false); // true/false, default false
                if ($force_soft_fonts) {
                    $settings['settings']['soft'] = true;
                }
                return $settings;
            }
            return [];
        }
    }
}
