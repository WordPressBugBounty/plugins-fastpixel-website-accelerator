<?php
/**
 * Fonts settings tab.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Tab_Fonts')) {
    /**
     * "Fonts" tab in the FastPixel settings screen.
     *
     * Exposes a single option: fastpixel_fonts_soft (boolean) — the
     * compatibility mode that also loads the original font when the
     * optimized one glitches. Self-instantiates at require time and hooks
     * `fastpixel/tabs/loaded` at priority 12 to persist the option on save.
     */
    class FASTPIXEL_Tab_Fonts extends FASTPIXEL_UI_Tab
    {

        /** @var string Tab slug used in URLs. */
        protected $slug = 'fonts';
        /** @var int Order of the tab in the sidebar. */
        protected $order = 7;

        /**
         * Localize the tab label and wire the save handler onto
         * `fastpixel/tabs/loaded` (priority 12).
         */
        public function __construct()
        {
            parent::__construct();
            $this->name = esc_html__('Fonts', 'fastpixel-website-accelerator');
            add_action('fastpixel/tabs/loaded', [$this, 'save_options'], 12);
        }

        /**
         * Register the `fastpixel_fonts_soft` setting and its Settings API field.
         *
         * @return void
         */
        public function settings()
        {
            register_setting(FASTPIXEL_TEXTDOMAIN, 'fastpixel_fonts_soft', ['type' => 'boolean']);
            add_settings_section(
                'fastpixel_settings_section-fonts',
                '',
                false,
                FASTPIXEL_TEXTDOMAIN . '-fonts'
            );
            $field_title = esc_html__('Compatibility Mode', 'fastpixel-website-accelerator');
            add_settings_field(
                'fastpixel_fonts_soft',
                $field_title,
                [$this, 'field_fonts_soft_cb'],
                FASTPIXEL_TEXTDOMAIN . '-fonts',
                'fastpixel_settings_section-fonts',
                [
                    'class' => 'fastpixel-settings-form-row',
                    'label' => $field_title
                ]
            );
        }

        /**
         * Render the compatibility-mode checkbox for `fastpixel_fonts_soft`.
         *
         * @param array $args Settings API args (uses `label`).
         * @return void
         */
        public function field_fonts_soft_cb($args) {
            // Get the value of the setting we've registered with register_setting()
            $soft = $this->functions->get_option('fastpixel_fonts_soft');
            $this->be_functions->print_checkbox([
                'field_name'  => 'fastpixel_fonts_soft',
                'checked'     => $soft,
                'label'       => $args['label'],
                'description' => esc_html__('Improve compatibility by also loading the original font in cases where the optimized fonts display glitches.', 'fastpixel-website-accelerator')
            ], true);
        }

        /**
         * Persist the `fastpixel_fonts_soft` option from a validated POST.
         *
         * @return void
         */
        public function save_options() {
            if (!$this->validate_settings_save_request()) {
                return;
            }
            $font_soft = isset($_POST['fastpixel_fonts_soft']) && 1 == sanitize_text_field($_POST['fastpixel_fonts_soft']) ? 1 : 0;
            $this->functions->update_option('fastpixel_fonts_soft', $font_soft);
        }
    }
    new FASTPIXEL_Tab_Fonts();
}
