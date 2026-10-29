<?php
/**
 * Presets settings tab.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Tab_Presets')) {
    /**
     * "Presets" tab in the FastPixel settings screen.
     *
     * Provides three named preset bundles (`safe`, `basic`, `fast`) that map
     * to values for JavaScript, image, font, and speculation-rules options.
     * The presets are exposed to the frontend via
     * `wp_localize_script('fastpixel-backend', 'fastpixel_presets', ...)`.
     * Self-instantiates at require time.
     */
    class FASTPIXEL_Tab_Presets extends FASTPIXEL_UI_Tab
    {
        /** @var string Display name (localized in constructor). */
        protected $name = 'Presets';
        /** @var string Tab slug used in URLs. */
        protected $slug = 'presets';
        /** @var int Order of the tab in the sidebar. */
        protected $order = 3;

        /**
         * Localize the label and localize the presets/settings arrays onto
         * the `fastpixel-backend` script when on the FastPixel settings page.
         *
         * `$_GET['page']` is read here and not in the callback, because other
         * plugins can change it while `admin_enqueue_scripts` runs.
         */
        public function __construct() {
            parent::__construct();
            $this->name = esc_html__('Presets', 'fastpixel-website-accelerator');
            $page = isset($_GET['page']) ? sanitize_key($_GET['page']) : false;
            add_action('admin_enqueue_scripts', function () use ($page) {
                global $pagenow;
                if ($pagenow == 'admin.php' && $page && in_array($page, [FASTPIXEL_TEXTDOMAIN . '-settings'])) {
                    wp_localize_script('fastpixel-backend', 'fastpixel_preset_settings', $this->get_settings());
                    wp_localize_script('fastpixel-backend', 'fastpixel_presets', $this->get_presets());
                }
            });
        }

        /**
         * The Presets tab renders JS-driven cards; no Settings API fields.
         *
         * @return void
         */
        public function settings() {
            if (!$this->check_capabilities()) {
                return;
            }
        }

        /**
         * Return the option-value bundles for each preset.
         *
         * When the core "Speculation Rules" plugin is loaded (constant
         * `SPECULATION_RULES_VERSION`), the three speculation-rules fields
         * are stripped from every preset to avoid conflicts.
         *
         * @return array<string,array<string,mixed>> Keyed by preset slug.
         */
        public function get_presets() {
            $presets = [
                'safe' => [
                    'fastpixel_javascript_optimization' => 3,
                    'fastpixel_javascript_exclude_gdpr' => false,
                    'fastpixel_images_optimization'     => 3,
                    'fastpixel_images_crop'             => false,
                    'fastpixel_fonts_soft'              => true,
                    'fastpixel_speculation_rules'       => false,
                ],
                'basic' => [
                    'fastpixel_javascript_optimization' => 1,
                    'fastpixel_javascript_exclude_gdpr' => true,
                    'fastpixel_images_optimization'     => 2,
                    'fastpixel_images_crop'             => true,
                    'fastpixel_fonts_soft'              => true,
                    'fastpixel_speculation_rules'       => true,
                    'fastpixel_speculation_mode'        => 'prerender',
                    'fastpixel_speculation_eagerness'   => 'moderate',
                ],
                'fast' => [
                    'fastpixel_javascript_optimization' => 2,
                    'fastpixel_javascript_exclude_gdpr' => true,
                    'fastpixel_images_optimization'     => 1,
                    'fastpixel_images_crop'             => true,
                    'fastpixel_fonts_soft'              => false,
                    'fastpixel_speculation_rules'       => true,
                    'fastpixel_speculation_mode'        => 'prerender',
                    'fastpixel_speculation_eagerness'   => 'eager',
                ]
            ];
            //removing speculative loading fields if original plugin is enabled
            if (defined('SPECULATION_RULES_VERSION')) {
                foreach ($presets as &$preset) {
                    foreach(['fastpixel_speculation_rules', 'fastpixel_speculation_mode', 'fastpixel_speculation_eagerness'] as $field) {
                        if (isset($preset[$field])) {
                            unset($preset[$field]);
                        }
                    }
                }
            }
            return $presets;
        }
        /**
         * Return the list of option keys the presets can toggle.
         *
         * Used by the frontend to detect drift between the currently saved
         * settings and any preset.
         *
         * @return string[]
         */
        public function get_settings()
        {
            $functions = FASTPIXEL_Functions::get_instance();
            return [
                'fastpixel_javascript_optimization',
                'fastpixel_javascript_exclude_gdpr',
                'fastpixel_images_optimization',
                'fastpixel_images_crop',
                'fastpixel_fonts_soft',
            ];
        }
    }
    new FASTPIXEL_Tab_Presets();
}
