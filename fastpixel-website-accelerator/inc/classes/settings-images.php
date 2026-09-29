<?php
/**
 * FastPixel images-module settings adapter.
 *
 * Translates the `fastpixel_images_optimization`, `fastpixel_images_crop`
 * and `fastpixel_force_image_dimensions` options into the
 * `imageQuality`/`cropImages`/`ImageRewrite` payload consumed by the
 * FastPixel API request.
 *
 * @package FASTPIXEL
 */

namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Settings_Images')) {
    /**
     * Images settings provider (singleton).
     *
     * Singleton (see {@see self::get_instance()}). Not self-instantiated;
     * {@see FASTPIXEL_Request::prepare_request_params()} lazy-loads it.
     * If `FASTPIXEL_Functions` is not available at construction time the
     * instance stays disabled and both getters return empty arrays.
     */
    class FASTPIXEL_Settings_Images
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
                self::$instance = new FASTPIXEL_Settings_Images();
            }
            return self::$instance;
        }

        /**
         * Returns the top-level `imageQuality`/`cropImages` payload merged
         * into `settings` by {@see FASTPIXEL_Request::prepare_request_params()}.
         *
         * `fastpixel_images_optimization` is expected to be 1 (lossy), 2
         * (glossy) or 3 (lossless); anything else falls back to lossy.
         *
         * @return array{imageQuality:string,cropImages:bool}|array{}
         */
        public function get_settings(): array {
            if ($this->enabled == true) {
                //images optimization
                $quality_params = array(1 => 'lossy', 2 => 'glossy', 3 => 'lossless');
                $images_optimization = $this->functions->get_option('fastpixel_images_optimization', 1); //default lossy
                $images_optimization = is_scalar($images_optimization) ? (int) $images_optimization : 0;
                //crop images
                $crop = $this->functions->get_option('fastpixel_images_crop', true); // true/false, default true
                $settings = [
                    'imageQuality' => isset($quality_params[$images_optimization]) ? $quality_params[$images_optimization] : $quality_params[1], //fallback to lossy on out-of-range values
                    'cropImages'   => (bool) $crop,
                ];
                return $settings;
            }
            return [];
        }

        /**
         * Returns the `ImageRewrite` module payload with
         * `forceImageDimensions` set from `fastpixel_force_image_dimensions`.
         *
         * @return array<string,mixed> Empty when the class is not enabled.
         */
        public function get_module_settings(): array {
            if ($this->enabled == true) {
                //force images width/height attributes
                $force_dimensions = $this->functions->get_option('fastpixel_force_image_dimensions', false); // true/false, default false
                return [
                    'enabled'  => true,
                    'settings' => [
                        'forceImageDimensions' => (bool) $force_dimensions
                    ]
                ];
            }
            return [];
        }
    }
}
