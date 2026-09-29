<?php
/**
 * CSS settings tab.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Tab_Css')) {
    /**
     * "CSS" tab in the FastPixel settings screen.
     *
     * Options handled here:
     *  - `fastpixel_css_two_phase_loading` (bool, hidden UI). Still registered
     *    and rendered by field_two_phase_loading_cb() when un-hidden, but the
     *    request payload ignores it since 6009f0d (always on), so the stored
     *    value currently has no effect.
     *  - `fastpixel_css_exclusion_rules` (JSON list of URL/regex exclusions).
     *  - `fastpixel_custom_css` (raw CSS appended to the critical CSS,
     *    validated for balanced braces and rejected if HTML tags are found).
     *
     * Self-instantiates at require time. Hooks:
     *  - `fastpixel/tabs/loaded` (priority 13) — save handler.
     *  - `fastpixel/settings_tab/purge_all` (priority 12) — signals when
     *    the exclusion rules change and a global purge is required.
     */
    class FASTPIXEL_Tab_Css extends FASTPIXEL_UI_Tab
    {
        /** @var string Tab slug used in URLs. */
        protected $slug = 'css';
        /** @var float Sort order (float so it can slot between integer tabs). */
        protected $order = 4.5;
        /** @var string|false Validation error code ('html' or 'braces') or false. */
        protected $custom_css_error = false;
        /** @var string|null Unsaved CSS retained for redisplay when validation fails. */
        protected $custom_css_value = null;
        /** @var bool Whether saving this tab should trigger a full cache purge. */
        protected $purge_all = false;

        /**
         * Localize the label and register the save/purge hooks.
         */
        public function __construct() {
            parent::__construct();
            $this->name = esc_html__('CSS', 'fastpixel-website-accelerator');
            add_action('fastpixel/tabs/loaded', [$this, 'save_options'], 13);
            add_filter('fastpixel/settings_tab/purge_all', [$this, 'get_purge_all_status'], 12, 1);
        }

        /**
         * Filter callback that ORs the tab's purge-all decision into the
         * global `fastpixel/settings_tab/purge_all` flag.
         *
         * @param bool $status Incoming filter value.
         * @return bool Effective purge-all decision.
         */
        public function get_purge_all_status($status)
        {
            if ($status == true) {
                return $status;
            }
            return $this->purge_all;
        }

        /**
         * Register CSS-related options and their Settings API fields.
         *
         * The two-phase loading field is currently hidden behind a local
         * `$show_two_phase_loading` flag.
         *
         * @return void
         */
        public function settings() {
            register_setting(FASTPIXEL_TEXTDOMAIN, 'fastpixel_css_two_phase_loading', [
                'type'    => 'boolean',
                'default' => true
            ]);
            register_setting(FASTPIXEL_TEXTDOMAIN, 'fastpixel_custom_css', [
                'type'              => 'string',
                'sanitize_callback' => [$this, 'sanitize_fastpixel_custom_css']
            ]);
            add_settings_section(
                'fastpixel_settings_section-css',
                '',
                false,
                FASTPIXEL_TEXTDOMAIN . '-css'
            );
            $show_two_phase_loading = false; // Hidden for now.
            if ($show_two_phase_loading) {
                $field_title = esc_html__('Two-phase loading', 'fastpixel-website-accelerator');
                add_settings_field(
                    'fastpixel_css_two_phase_loading',
                    $field_title,
                    [$this, 'field_two_phase_loading_cb'],
                    FASTPIXEL_TEXTDOMAIN . '-css',
                    'fastpixel_settings_section-css',
                    [
                        'class' => 'fastpixel-settings-form-row',
                        'label' => $field_title
                    ]
                );
            }
            $field_title = esc_html__('CSS Exclusions', 'fastpixel-website-accelerator');
            add_settings_field(
                'fastpixel_css_exclusion_rules',
                $field_title,
                [$this, 'field_css_exclusion_rules_cb'],
                FASTPIXEL_TEXTDOMAIN . '-css',
                'fastpixel_settings_section-css',
                [
                    'class' => 'fastpixel-settings-form-row',
                    'label' => $field_title
                ]
            );
            $field_title = esc_html__('Custom CSS', 'fastpixel-website-accelerator');
            add_settings_field(
                'fastpixel_custom_css',
                $field_title,
                [$this, 'field_custom_css_cb'],
                FASTPIXEL_TEXTDOMAIN . '-css',
                'fastpixel_settings_section-css',
                [
                    'class' => 'fastpixel-settings-form-row',
                    'label' => $field_title
                ]
            );
        }

        /**
         * Render the (currently hidden) two-phase loading checkbox.
         *
         * @param array $args Settings API args (uses `label`).
         * @return void
         */
        public function field_two_phase_loading_cb($args) {
            $enabled = $this->functions->get_option('fastpixel_css_two_phase_loading', true);
            $this->be_functions->print_checkbox([
                'field_name'  => 'fastpixel_css_two_phase_loading',
                'checked'     => $enabled,
                'label'       => $args['label'],
                'description' => esc_html__('Generate Critical CSS and load the CSS in two phases to reduce initial render time.', 'fastpixel-website-accelerator')
            ], true);
        }

        /**
         * Render the Custom CSS textarea, using the last unsaved value
         * (with error banner) when validation previously failed.
         *
         * @param array $args Settings API args (uses `label`).
         * @return void
         */
        public function field_custom_css_cb($args) {
            $custom_css = stripslashes($this->functions->get_option('fastpixel_custom_css'));
            if ($this->custom_css_value !== null) {
                $custom_css = $this->custom_css_value;
            }
            $description = esc_html__('Use this option to add custom CSS to the critical CSS generated by FastPixel, for example if you need to 
                improve the early display of dynamically rendered items such as menus. The added custom CSS should not contain HTML tags and be properly formatted. 
                Make sure you know what you are doing.', 'fastpixel-website-accelerator');
            $error_message = '';
            if ($this->custom_css_error) {
                $error_message = sprintf(
                    esc_html__('Settings not saved, CSS is not valid. Please %s.', 'fastpixel-website-accelerator'),
                    $this->custom_css_error === 'html' 
                        ? esc_html__('remove HTML tags', 'fastpixel-website-accelerator')
                        : esc_html__('check curly braces', 'fastpixel-website-accelerator')
                    );
            }
            $this->be_functions->print_textarea([
                'field_name'  => 'fastpixel_custom_css',
                'field_value' => $custom_css,
                'label'       => $args['label'],
                'placeholder' => ".example .menu .item { background-image: \"/img/bgmenu.jpg\" }\n.other-class { color: red }",
                'description' => $description,
                'error'       => $error_message
            ], true);
        }

        /**
         * Render the CSS exclusion-rules editor (URL / RegExp entries).
         *
         * @param array $args Settings API args (uses `label`).
         * @return void
         */
        public function field_css_exclusion_rules_cb($args) {
            $rules = $this->be_functions->sanitize_asset_exclusion_rules($this->functions->get_option('fastpixel_css_exclusion_rules', ''), false);
            $description = esc_html__('Stylesheets matching these rules will be excluded from CSS optimization. Use URL for simple text matches and RegExp only for advanced patterns.', 'fastpixel-website-accelerator');
            $this->be_functions->print_asset_exclusions([
                'field_name'    => 'fastpixel_css_exclusion_rules',
                'field_value'   => wp_json_encode($rules),
                'label'         => $args['label'],
                'placeholder'   => esc_html__('e.g. /wp-content/themes/my-theme/style.css', 'fastpixel-website-accelerator'),
                'description'   => $description,
                'allow_nodelay' => false,
                'show_behavior' => false,
            ], true);
        }

        /**
         * Sanitize callback for the custom CSS option.
         *
         * When validation fails, keeps the previously stored value; otherwise
         * runs sanitize_textarea_field() on the submission.
         *
         * @param string $value Incoming raw CSS.
         * @return string Value that will be persisted.
         */
        public function sanitize_fastpixel_custom_css($value) {
            $error = $this->validate_fastpixel_custom_css($value);
            if ($error !== '') {
                return $this->functions->get_option('fastpixel_custom_css');
            }
            $sanitized = sanitize_textarea_field($value);
            return $sanitized;
        }

        /**
         * Validate a custom-CSS submission.
         *
         * @param string $value Raw CSS text.
         * @return string 'html' when HTML tags are present, 'braces' when
         *                the block-braces are unbalanced, '' when valid.
         */
        protected function validate_fastpixel_custom_css($value) {
            if (preg_match('/<[^>]+>/', $value)) {
                return 'html';
            }
            if (!$this->has_balanced_braces($value)) {
                return 'braces';
            }
            return '';
        }

        /**
         * Whether the value contains balanced '{' / '}' characters.
         *
         * @param string $value Raw CSS text.
         * @return bool True when balanced.
         */
        protected function has_balanced_braces($value) {
            $depth = 0;
            $length = strlen($value);
            for ($i = 0; $i < $length; $i++) {
                $char = $value[$i];
                if ($char === '{') {
                    $depth++;
                } elseif ($char === '}') {
                    $depth--;
                    if ($depth < 0) {
                        return false;
                    }
                }
            }
            return $depth === 0;
        }

        /**
         * Persist the CSS options from a validated POST.
         *
         * Guards on: POST + non-AJAX + valid fastpixel-settings nonce +
         * fastpixel-action == save_settings. Flips `$purge_all` when the
         * exclusion rules change; keeps the unsaved custom CSS around when
         * validation fails so the user can correct it.
         *
         * @return void
         */
        public function save_options() {
            if (sanitize_text_field($_SERVER['REQUEST_METHOD']) !== 'POST' || (defined('DOING_AJAX') && DOING_AJAX) ||
                check_admin_referer('fastpixel-settings', 'fastpixel-nonce') == false ||
                empty($_POST['fastpixel-action']) || sanitize_key($_POST['fastpixel-action']) != 'save_settings') {
                return;
            }
            $two_phase = isset($_POST['fastpixel_css_two_phase_loading']) && 1 == sanitize_text_field($_POST['fastpixel_css_two_phase_loading']) ? 1 : 0;
            $this->functions->update_option('fastpixel_css_two_phase_loading', $two_phase);

            if (isset($_POST['fastpixel_css_exclusion_rules'])) {
                $rules = $this->be_functions->sanitize_asset_exclusion_rules(wp_unslash($_POST['fastpixel_css_exclusion_rules']), false);
                $old_rules = $this->be_functions->sanitize_asset_exclusion_rules($this->functions->get_option('fastpixel_css_exclusion_rules', ''), false);
                if ($rules != $old_rules) {
                    $this->purge_all = true;
                }
                $this->functions->update_option('fastpixel_css_exclusion_rules', wp_json_encode($rules));
            }

            if (isset($_POST['fastpixel_custom_css'])) {
                $raw_css = wp_unslash($_POST['fastpixel_custom_css']);
                $error = $this->validate_fastpixel_custom_css($raw_css);
                if ($error !== '') {
                    $this->custom_css_error = $error;
                    $this->custom_css_value = $raw_css;
                    return;
                }
                $custom_css = sanitize_textarea_field($raw_css);
                $this->functions->update_option('fastpixel_custom_css', $custom_css);
            }
        }
    }
    new FASTPIXEL_Tab_Css();
}
