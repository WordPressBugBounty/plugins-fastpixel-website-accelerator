<?php
/**
 * Pages / main settings tab.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Tab_Settings')) {
    /**
     * "Pages" tab (slug `pages`) — the primary settings tab.
     *
     * Registers a large set of options (serve stale, logged-in cache,
     * the display-only Global Cache card, cache-size limit + cron,
     * vary cache + cookies, mobile cache,
     * speculation rules + mode + eagerness, URL / cookie / user-agent /
     * parameter / post-type exclusions, always-purge URLs, clear cache on
     * other plugins update). Self-instantiates
     * at require time. Hooks:
     *  - `fastpixel/tabs/loaded` (priority 99) — the save handler runs last
     *    so per-field sanitize callbacks have already computed their
     *    purge-all decisions.
     *  - Fires `fastpixel/settings_tab/init_settings` and
     *    `fastpixel/settings_tab/save_options` extension points for other
     *    modules (WooCommerce, etc.).
     *  - Applies `fastpixel/settings_tab/purge_all` before deciding whether
     *    to trigger a global cache purge.
     */
    class FASTPIXEL_Tab_Settings extends FASTPIXEL_UI_Tab
    {
        /** @var string Display name (localized in constructor). */
        protected $name = 'Pages';
        /** @var string Tab slug used in URLs. */
        protected $slug = 'pages';
        /** @var int Order of the tab in the sidebar. */
        protected $order = 4;
        /** @var string Cache directory path (populated by the base class). */
        public $cache_dir;
        /** @var string Advanced-cache config filename (populated by the base class). */
        protected $config_file;
        /** @var string Current FastPixel API key. */
        protected $api_key;
        /** @var bool Whether saving this tab should trigger a full cache purge. */
        protected $purge_all = false;

        /**
         * Localize the tab label and hook the save handler at priority 99
         * so per-field sanitize callbacks fire first.
         */
        public function __construct() {
            parent::__construct();
            $this->name = esc_html__('Pages', 'fastpixel-website-accelerator');
            add_action('fastpixel/tabs/loaded', [$this, 'save_options'], 99);
        }

        /**
         * Register the full set of Settings API options and fields for the
         * Pages tab and fire `fastpixel/settings_tab/init_settings` so
         * external modules (e.g. WooCommerce) can add their own fields.
         *
         * @return void
         */
        public function settings() {
            if (!$this->check_capabilities()) {
                return;
            }

            // Register a new setting for "settings" page.
            register_setting(FASTPIXEL_TEXTDOMAIN, 'fastpixel_serve_stale', ['type' => 'boolean']);
            register_setting(FASTPIXEL_TEXTDOMAIN, 'fastpixel_display_cached_for_logged', ['type' => 'boolean']);
            register_setting(FASTPIXEL_TEXTDOMAIN, 'fastpixel_expired_cleanup', ['type' => 'boolean', 'default' => false]);
            register_setting(FASTPIXEL_TEXTDOMAIN, 'fastpixel_expired_cleanup_limit_gb', ['type' => 'string', 'sanitize_callback' => [$this, 'sanitize_cache_limit_gb'], 'default' => (float) FASTPIXEL_DEFAULT_CACHE_LIMIT_GB]);
            register_setting(FASTPIXEL_TEXTDOMAIN, 'fastpixel_speculation_rules', ['type' => 'boolean']);
            register_setting(FASTPIXEL_TEXTDOMAIN, 'fastpixel_speculation_mode', [
                'type'              => 'string',
                'sanitize_callback' => [$this, 'sanitize_fastpixel_speculation_mode'],
                'default'           => 'prerender'
            ]);
            register_setting(FASTPIXEL_TEXTDOMAIN, 'fastpixel_speculation_eagerness', [
                'type'              => 'string', 
                'sanitize_callback' => [$this, 'sanitize_fastpixel_speculation_eagerness'],
                'default'           => 'moderate'
            ]);
            register_setting(FASTPIXEL_TEXTDOMAIN, 'fastpixel_exclusions', ['type' => 'array']);
            register_setting(FASTPIXEL_TEXTDOMAIN, 'fastpixel_cookie_exclusions', ['type' => 'string']);
            register_setting(FASTPIXEL_TEXTDOMAIN, 'fastpixel_user_agent_exclusions', ['type' => 'string']);
            register_setting(FASTPIXEL_TEXTDOMAIN, 'fastpixel_exclude_all_params', ['type' => 'array']);
            register_setting(FASTPIXEL_TEXTDOMAIN, 'fastpixel_params_exclusions', ['type' => 'array']);
            register_setting(FASTPIXEL_TEXTDOMAIN, 'fastpixel_registered_params_custom', ['type' => 'string']);
            register_setting(FASTPIXEL_TEXTDOMAIN, 'fastpixel_excluded_post_types', ['type' => 'array', 'sanitize_callback' => [$this, 'sanitize_fastpixel_post_types_exclusion_cb']]);
            register_setting(FASTPIXEL_TEXTDOMAIN, 'fastpixel_always_purge_urls', ['type' => 'array']);
            register_setting(FASTPIXEL_TEXTDOMAIN, 'fastpixel_vary_cache', ['type' => 'boolean']);
            register_setting(FASTPIXEL_TEXTDOMAIN, 'fastpixel_vary_cache_cookies', ['type' => 'string']);
            register_setting(FASTPIXEL_TEXTDOMAIN, 'fastpixel_mobile_cache', ['type' => 'boolean']);
            register_setting(FASTPIXEL_TEXTDOMAIN, 'fastpixel_case_sensitive_urls', ['type' => 'boolean']);
            register_setting(FASTPIXEL_TEXTDOMAIN, 'fastpixel_purge_on_plugin_update', ['type' => 'string']);
            // Register a new section in the "settings" page.
            add_settings_section(
                'fastpixel_settings_section',
                '',
                false,
                FASTPIXEL_TEXTDOMAIN
            );
            $field_title = esc_html__('Serve Stale', 'fastpixel-website-accelerator');
            add_settings_field(
                'fastpixel_serve_stale',
                $field_title,
                [$this, 'field_serve_stale_cb'],
                FASTPIXEL_TEXTDOMAIN,
                'fastpixel_settings_section',
                [
                    'class' => 'fastpixel-settings-form-row',
                    'label' => $field_title
                ]
            );
            $field_title = esc_html__('Logged-in Users', 'fastpixel-website-accelerator');
            add_settings_field(
                'fastpixel_display_cached_for_logged',
                $field_title,
                [$this, 'fastpixel_display_cached_for_logged_cb'],
                FASTPIXEL_TEXTDOMAIN,
                'fastpixel_settings_section',
                [
                    'class' => 'fastpixel-settings-form-row',
                    'label' => $field_title
                ]
            );
            //status card only, Global Cache is configured in the FastPixel dashboard, nothing is saved here
            //not shown on Raidboxes, their customers don't manage Global Cache
            if (!defined('RB_DASHBOARD_BASE_URL')) {
                $field_title = esc_html__('Global Cache', 'fastpixel-website-accelerator');
                add_settings_field(
                    'fastpixel_global_cache',
                    $field_title,
                    [$this, 'field_global_cache_cb'],
                    FASTPIXEL_TEXTDOMAIN,
                    'fastpixel_settings_section',
                    [
                        'class' => 'fastpixel-settings-form-row',
                        'label' => $field_title
                    ]
                );
            }
            $field_title = esc_html__('Cache Size Limit', 'fastpixel-website-accelerator');
            add_settings_field(
                'fastpixel_expired_cleanup',
                $field_title,
                [$this, 'field_expired_cleanup_cb'],
                FASTPIXEL_TEXTDOMAIN,
                'fastpixel_settings_section',
                [
                    'class' => 'fastpixel-settings-form-row',
                    'label' => $field_title
                ]
            );
            $this->register_vary_cache_settings();
            $this->register_mobile_cache_settings();
            if (!defined('SPECULATION_RULES_VERSION')) { //displaying speculation rules fields only if speculation rules plugin is not installed/enabled
                $field_title = esc_html__('Speculation Rules', 'fastpixel-website-accelerator');
                add_settings_field(
                    'fastpixel_speculation_rules',
                    $field_title,
                    [$this, 'field_speculation_rules_cb'],
                    FASTPIXEL_TEXTDOMAIN,
                    'fastpixel_settings_section',
                    [
                        'class' => 'fastpixel-settings-form-row',
                        'label' => $field_title
                    ]
                );
                $field_title = esc_html__('Speculation Mode', 'fastpixel-website-accelerator');
                add_settings_field(
                    'fastpixel_speculation_mode',
                    $field_title,
                    [$this, 'field_speculation_mode_cb'],
                    FASTPIXEL_TEXTDOMAIN,
                    'fastpixel_settings_section',
                    [
                        'class' => 'fastpixel-settings-form-row',
                        'label' => $field_title
                    ]
                );
                $field_title = esc_html__('Speculation Eagerness', 'fastpixel-website-accelerator');
                add_settings_field(
                    'fastpixel_speculation_eagerness',
                    $field_title,
                    [$this, 'field_speculation_eagerness_cb'],
                    FASTPIXEL_TEXTDOMAIN,
                    'fastpixel_settings_section',
                    [
                        'class' => 'fastpixel-settings-form-row',
                        'label' => $field_title
                    ]
                );
            }
            $field_title = esc_html__('Page Exclusions', 'fastpixel-website-accelerator');
            add_settings_field(
                'fastpixel_exclusions',
                $field_title,
                [$this, 'field_exclusions_cb'],
                FASTPIXEL_TEXTDOMAIN,
                'fastpixel_settings_section',
                [
                    'class' => 'fastpixel-settings-form-row',
                    'label' => $field_title
                ]
            );
            $field_title = esc_html__('Cookie Exclusions', 'fastpixel-website-accelerator');
            add_settings_field(
                'fastpixel_cookie_exclusions',
                $field_title,
                [$this, 'field_cookie_exclusions_cb'],
                FASTPIXEL_TEXTDOMAIN,
                'fastpixel_settings_section',
                [
                    'class' => 'fastpixel-settings-form-row',
                    'label' => $field_title
                ]
            );
            $field_title = esc_html__('Parameter Exclusions', 'fastpixel-website-accelerator');
            add_settings_field(
                'fastpixel_params_exclusions',
                $field_title,
                [$this, 'field_params_exclusions_cb'],
                FASTPIXEL_TEXTDOMAIN,
                'fastpixel_settings_section',
                [
                    'class' => 'fastpixel-settings-form-row',
                    'label' => $field_title
                ]
            );
            $field_title = esc_html__('Ignore Unregistered Parameters', 'fastpixel-website-accelerator');
            add_settings_field(
                'fastpixel_exclude_all_params',
                $field_title,
                [$this, 'field_exclude_all_params_cb'],
                FASTPIXEL_TEXTDOMAIN,
                'fastpixel_settings_section',
                [
                    'class' => 'fastpixel-settings-form-row',
                    'label' => $field_title
                ]
            );
            $field_title = esc_html__('Case-sensitive URLs', 'fastpixel-website-accelerator');
            add_settings_field(
                'fastpixel_case_sensitive_urls',
                $field_title,
                [$this, 'field_case_sensitive_urls_cb'],
                FASTPIXEL_TEXTDOMAIN,
                'fastpixel_settings_section',
                [
                    'class' => 'fastpixel-settings-form-row',
                    'label' => $field_title
                ]
            );
            $field_title = esc_html__('Post Type Exclusions', 'fastpixel-website-accelerator');
            add_settings_field(
                'fastpixel_excluded_post_types',
                $field_title,
                [$this, 'field_exclude_post_types_cb'],
                FASTPIXEL_TEXTDOMAIN,
                'fastpixel_settings_section',
                [
                    'class' => 'fastpixel-settings-form-row',
                    'label' => $field_title
                ]
            );

            $field_title = esc_html__('User-agent Exclusions', 'fastpixel-website-accelerator');
            add_settings_field(
                'fastpixel_user_agent_exclusions',
                $field_title,
                [$this, 'field_user_agent_exclusions_cb'],
                FASTPIXEL_TEXTDOMAIN,
                'fastpixel_settings_section',
                [
                    'class' => 'fastpixel-settings-form-row',
                    'label' => $field_title
                ]
            );

            $field_title = esc_html__('Always Purge URL(s)', 'fastpixel-website-accelerator');
            add_settings_field(
                'fastpixel_always_purge_urls',
                $field_title,
                [$this, 'field_always_purge_urls_cb'],
                FASTPIXEL_TEXTDOMAIN,
                'fastpixel_settings_section',
                [
                    'class' => 'fastpixel-settings-form-row',
                    'label' => $field_title
                ]
            );

            $field_title = esc_html__('Clear cache on other plugins update and theme changes', 'fastpixel-website-accelerator');
            add_settings_field(
                'fastpixel_purge_on_plugin_update',
                $field_title,
                [$this, 'field_purge_on_plugin_update_cb'],
                FASTPIXEL_TEXTDOMAIN,
                'fastpixel_settings_section',
                [
                    'class' => 'fastpixel-settings-form-row',
                    'label' => $field_title
                ]
            );

            // Registering extra settings.
            do_action('fastpixel/settings_tab/init_settings');
        }

        /**
         * Render the "Serve Stale" checkbox for `fastpixel_serve_stale`.
         *
         * @param array $args Settings API args.
         * @return void
         */
        public function field_serve_stale_cb($args) {
            // Get the value of the setting we've registered with register_setting()
            $serve_stale = $this->functions->get_option('fastpixel_serve_stale', false);
            $this->be_functions->print_checkbox([
                'field_name'   => 'fastpixel_serve_stale',
                'checked'      => $serve_stale,
                'label'        => $args['label'],
                'description'  => esc_html__('Serve older cache while the new cache is being generated.', 'fastpixel-website-accelerator')
            ], true);
        }

        /**
         * Render the "Display cached pages for logged-in users" checkbox.
         *
         * @param array $args Settings API args.
         * @return void
         */
        public function fastpixel_display_cached_for_logged_cb($args) {
            // Get the value of the setting we've registered with register_setting()
            $enabled = $this->functions->get_option('fastpixel_display_cached_for_logged', false);
            $this->be_functions->print_checkbox([
                'field_name'  => 'fastpixel_display_cached_for_logged',
                'checked'     => $enabled,
                'label'       => $args['label'],
                'description' => esc_html__('Display cached pages for logged-in users.', 'fastpixel-website-accelerator')
            ], true);
        }

        /**
         * Render the Global Cache status card (no form field: it is set up and removed in the
         * FastPixel dashboard). See FASTPIXEL_Backend_Functions::get_global_cache_card_html().
         *
         * @param array $args Settings API args (unused).
         * @return void
         */
        public function field_global_cache_cb($args) {
            echo $this->be_functions->get_global_cache_card_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        }

        /**
         * Render the "Cache Size Limit" switch + GB input, plus an inline
         * WP-Cron-disabled warning when appropriate. Falls back to the
         * legacy `fastpixel_expired_cleanup_days` value when the GB option
         * is unset.
         *
         * @param array $args Settings API args (uses `label`).
         * @return void
         */
        public function field_expired_cleanup_cb($args)
        {
            $enabled = (bool) $this->functions->get_option('fastpixel_expired_cleanup', false);
            $cache_limit_gb = $this->functions->get_option('fastpixel_expired_cleanup_limit_gb', false);
            if ($cache_limit_gb === false) {
                $cache_limit_gb = $this->functions->get_option('fastpixel_expired_cleanup_days', (float) FASTPIXEL_DEFAULT_CACHE_LIMIT_GB);
            }
            $cache_limit_gb = $this->sanitize_cache_limit_gb($cache_limit_gb);
            $description = esc_html__('Choose the maximum cache size you want FastPixel to maintain. As the cache approaches this limit, cleanup becomes more aggressive, purging cache for the least recently accessed pages first.', 'fastpixel-website-accelerator');
            $cron_warning = '';
            if ($enabled && $this->is_wp_cron_disabled()) {
                $cron_warning = '<div class="fastpixel-cache-size-warning">' . esc_html__('WP-Cron is disabled on this site. The Cache Size Limit needs a cron to run automatically, so please make sure a real system cron job calling wp-cron.php is set up.', 'fastpixel-website-accelerator') . '</div>';
            }
            $checked = checked($enabled, true, false);
            $switch = sprintf('<switch>
            <label>
                <input type="checkbox" class="fastpixel-switch" id="fastpixel_expired_cleanup" name="fastpixel_expired_cleanup" value="1" %1$s>
                <div class="the_switch">&nbsp;</div>
                %2$s
            </label>
            </switch>',
                $checked,
                esc_html($args['label'])
            );
            $cache_limit_input = sprintf('<span class="fastpixel-input-row">
                <label class="fastpixel-input-label">%1$s</label>
                <input type="number" class="fastpixel-input small-text" step="any" name="fastpixel_expired_cleanup_limit_gb" value="%2$s" />
            </span>',
                esc_html__('Cache Limit (GB)', 'fastpixel-website-accelerator'),
                esc_attr($cache_limit_gb)
            );
            $output = '<setting id="fastpixel_expired_cleanup-container" class="switch"><content>' .
                $switch .
                '<span class="fastpixel-switch-description fastpixel-setting-description">' . $description . '</span>' .
                $cron_warning .
                '<div class="fastpixel-fadein-options"' . ($enabled ? '' : ' style="display:none"') . '>' . $cache_limit_input . '</div>' .
                '</content></setting>';
            echo $output; //phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        }

        /**
         * Register the Vary Cache Settings API field.
         *
         * @return void
         */
        protected function register_vary_cache_settings(): void
        {
            $field_title = esc_html__('Vary Cache', 'fastpixel-website-accelerator');
            add_settings_field(
                'fastpixel_vary_cache',
                $field_title,
                [$this, 'field_vary_cache_cb'],
                FASTPIXEL_TEXTDOMAIN,
                'fastpixel_settings_section',
                [
                    'class' => 'fastpixel-settings-form-row',
                    'label' => $field_title
                ]
            );
        }

        /**
         * Render the Vary Cache switch and the "Important Cookies" textarea.
         *
         * @param array $args Settings API args (uses `label`).
         * @return void
         */
        public function field_vary_cache_cb($args)
        {
            $vary_cache = $this->functions->get_option('fastpixel_vary_cache', false);
            $vary_cache_cookies = $this->functions->get_option('fastpixel_vary_cache_cookies', '');
            $checked = checked($vary_cache, true, false);
            $field_name = 'fastpixel_vary_cache';
            $label = $args['label'];

            $switch = sprintf('<switch>
            <label>
                <input type="checkbox" class="fastpixel-switch" id="%1$s" name="%1$s" value="1" %2$s>
                <div class="the_switch">&nbsp;</div>
                %3$s
            </label>
            </switch>
            <span class="fastpixel-switch-description fastpixel-setting-description">%4$s</span>',
                $field_name,
                $checked,
                $label,
                esc_html__('Save different cached versions of the same page depending on the cookie.', 'fastpixel-website-accelerator')
            );

            $cookies_field = $this->be_functions->print_textarea([
                'field_name'  => 'fastpixel_vary_cache_cookies',
                'field_value' => $vary_cache_cookies,
                'label'       => esc_html__('Important Cookies', 'fastpixel-website-accelerator'),
                'description' => sprintf(esc_html__('Add one cookie name per line. Adding a cookie is mandatory, otherwise Vary Cache will not work. Values are read dynamically from the current request. %1$s.', 'fastpixel-website-accelerator'), sprintf('<a href="' . esc_url(FASTPIXEL_Functions::utm_link('https://fastpixel.io/docs/what-is-vary-cache/', 'plugin_settings')) . '" target="_blank">%1$s</a>', esc_html__('Read More', 'fastpixel-website-accelerator'))),
                'placeholder' => "woocommerce_items_in_cart\nwp_woocommerce_session_",
                'disabled'    => !$vary_cache
            ], false);

            $output = '<setting id="' . $field_name . '-container" class="switch"><content>' .
                $switch .
                '<div class="fastpixel-fadein-options" ' . ($vary_cache ? '' : 'style="display:none"') . '>' .
                $cookies_field .
                '</div></content></setting>';

            echo $output; //phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        }

        /**
         * Register the Mobile Cache Settings API field.
         *
         * @return void
         */
        protected function register_mobile_cache_settings(): void
        {
            $field_title = esc_html__('Mobile Cache', 'fastpixel-website-accelerator');
            add_settings_field(
                'fastpixel_mobile_cache',
                $field_title,
                [$this, 'field_mobile_cache_cb'],
                FASTPIXEL_TEXTDOMAIN,
                'fastpixel_settings_section',
                [
                    'class' => 'fastpixel-settings-form-row',
                    'label' => $field_title
                ]
            );
        }

        /**
         * Render the Mobile Cache switch.
         *
         * @param array $args Settings API args (uses `label`).
         * @return void
         */
        public function field_mobile_cache_cb($args)
        {
            $mobile_cache = $this->functions->get_option('fastpixel_mobile_cache', false);
            $checked = checked($mobile_cache, true, false);
            $field_name = 'fastpixel_mobile_cache';

            $switch = sprintf('<switch>
            <label>
                <input type="checkbox" class="fastpixel-switch" id="%1$s" name="%1$s" value="1" %2$s>
                <div class="the_switch">&nbsp;</div>
                %3$s
            </label>
            </switch>
            <span class="fastpixel-switch-description fastpixel-setting-description">%4$s</span>',
                $field_name,
                $checked,
                $args['label'],
                sprintf(esc_html__('Creates separate optimized cache for mobile visitors. Each page is optimized for both desktop and mobile, so this feature doubles your pageview usage. %1$s.', 'fastpixel-website-accelerator'), sprintf('<a href="' . esc_url(FASTPIXEL_Functions::utm_link('https://fastpixel.io/docs/fastpixel-mobile-cache/', 'plugin_settings')) . '" target="_blank">%1$s</a>', esc_html__('Read More', 'fastpixel-website-accelerator')))
            );

            $output = '<setting id="' . $field_name . '-container" class="switch"><content>' . $switch . '</content></setting>';

            echo $output; //phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        }

        /**
         * Render the Case-sensitive URLs switch.
         *
         * @param array $args Settings API args (uses `label`).
         * @return void
         */
        public function field_case_sensitive_urls_cb($args)
        {
            $field_name = 'fastpixel_case_sensitive_urls';
            $switch = sprintf('<switch>
            <label>
                <input type="checkbox" class="fastpixel-switch" id="%1$s" name="%1$s" value="1" %2$s>
                <div class="the_switch">&nbsp;</div>
                %3$s
            </label>
            </switch>
            <span class="fastpixel-switch-description fastpixel-setting-description">%4$s</span>',
                $field_name,
                checked((bool) $this->functions->get_option($field_name, false), true, false),
                esc_html($args['label']),
                esc_html__('Treat URLs that differ only in letter case (e.g. /Page/ and /page/) as separate pages. Enable only if your site serves different content for them. Changing this clears the cache.', 'fastpixel-website-accelerator')
            );

            echo '<setting id="' . esc_attr($field_name) . '-container" class="switch"><content>' . $switch . '</content></setting>'; //phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        }

        /**
         * Persist the Case-sensitive URLs option; a change triggers a purge all, since cache keys change.
         *
         * @return void
         */
        protected function save_case_sensitive_urls_option(): void
        {
            $case_sensitive = isset($_POST['fastpixel_case_sensitive_urls']) && 1 == sanitize_text_field($_POST['fastpixel_case_sensitive_urls']) ? 1 : 0;
            if ($case_sensitive != (bool) $this->functions->get_option('fastpixel_case_sensitive_urls', false)) {
                $this->purge_all = true;
            }
            $this->functions->update_option('fastpixel_case_sensitive_urls', $case_sensitive);
        }

        /**
         * Persist the Mobile Cache option from POST.
         *
         * @return void
         */
        protected function save_mobile_cache_options(): void
        {
            $mobile_cache = isset($_POST['fastpixel_mobile_cache']) && 1 == sanitize_text_field($_POST['fastpixel_mobile_cache']) ? 1 : 0;
            $this->functions->update_option('fastpixel_mobile_cache', $mobile_cache);
        }

        /**
         * Persist the Vary Cache option and its cookies textarea. If the
         * switch is on but the cookies list is empty, force the switch off
         * and add a warning flash notice (an empty vary key is rejected by
         * the FastPixel cache server).
         *
         * @return void
         */
        protected function save_vary_cache_options(): void
        {
            $vary_cache = isset($_POST['fastpixel_vary_cache']) && 1 == sanitize_text_field($_POST['fastpixel_vary_cache']) ? 1 : 0;
            $cookies = isset($_POST['fastpixel_vary_cache_cookies']) ? sanitize_textarea_field($_POST['fastpixel_vary_cache_cookies']) : '';

            // The server rejects an empty vary key, so cookies are mandatory: auto-disable and warn.
            if ($vary_cache && trim($cookies) === '') {
                $vary_cache = 0;
                FASTPIXEL_Notices::get_instance()->add_flash_notice(
                    esc_html__('Vary Cache has been disabled because no cookies were provided. Adding at least one cookie is mandatory for Vary Cache to work.', 'fastpixel-website-accelerator'),
                    'warning',
                    false
                );
            }

            $this->functions->update_option('fastpixel_vary_cache', $vary_cache);
            $this->functions->update_option('fastpixel_vary_cache_cookies', $cookies);
        }

        /**
         * Sanitize the cache size limit input. Accepts comma or dot as the
         * decimal separator; falls back to FASTPIXEL_DEFAULT_CACHE_LIMIT_GB
         * when the input is not a positive number.
         *
         * @param mixed $value Incoming value.
         * @return float Sanitised GB limit.
         */
        public function sanitize_cache_limit_gb($value): float
        {
            if (is_string($value)) {
                $value = str_replace(',', '.', trim($value));
            }

            if (!is_numeric($value)) {
                return (float) FASTPIXEL_DEFAULT_CACHE_LIMIT_GB;
            }

            $value = (float) $value;
            if ($value <= 0) {
                return (float) FASTPIXEL_DEFAULT_CACHE_LIMIT_GB;
            }

            return $value;
        }

        /**
         * @return bool Whether WP-Cron is disabled via DISABLE_WP_CRON.
         */
        protected function is_wp_cron_disabled(): bool
        {
            return defined('DISABLE_WP_CRON') && DISABLE_WP_CRON;
        }

        /**
         * Render the Speculation Rules switch and the Mode/Eagerness radio
         * groups.
         *
         * @param array $args Settings API args.
         * @return false|void False if `$field_name` is empty (unreachable
         *                    given the hardcoded value).
         */
        public function field_speculation_rules_cb($args)
        {
            // Get the value of the setting we've registered with register_setting()
            $speculation_rules = $this->functions->get_option('fastpixel_speculation_rules');
            /* translators: %1$s used to display "a" tag, nothing to translate */
            $description = sprintf(esc_html__('Enable speculation rules. %1$s.', 'fastpixel-website-accelerator'), sprintf('<a href="' . esc_url(FASTPIXEL_Functions::utm_link('https://fastpixel.io/docs/what-are-the-speculation-rules/', 'plugin_settings')) . '" target="_blank">%1$s</a>', esc_html__('Read More', 'fastpixel-website-accelerator')));
            $checked = checked($speculation_rules, true, false);
            $field_name = 'fastpixel_speculation_rules';
            $label = $args['label'];
            $disabled = (!empty($args['disabled']) && true === $args['disabled']) ? 'disabled' : '';
            if (empty($field_name)) {
                return false;
            }
            $switch = sprintf('<switch>
            <label>
                <input type="checkbox" class="fastpixel-switch" id="%1$s" name="%1$s" value="1" %2$s %3$s>
                <div class="the_switch">&nbsp;</div>
                %4$s
            </label>
            </switch>
            <span class="fastpixel-switch-description fastpixel-setting-description">%5$s</span>', $field_name, $checked, $disabled, $label, $description);

            $speculation_mode = $this->functions->get_option('fastpixel_speculation_mode', 'prerender');
            $mode_html = '<h4 class="fastpixel-switch-option-subtitle fastpixel-setting-subsection-title">'. esc_html__('Speculation Mode', 'fastpixel-website-accelerator') .'</h4>';
            $mode_html .= '<div class="fastpixel-settings-radio"><input id="fastpixel_speculation_mode_prefetch" type="radio" name="fastpixel_speculation_mode" value="prefetch" ' . checked($speculation_mode, 'prefetch', false) . ' data-depends-on="fastpixel-speculation-rules"> <span class="fastpixel-field-desc">' . esc_html__('Prefetch', 'fastpixel-website-accelerator') . '</span></div>';
            $mode_html .= '<div class="fastpixel-settings-radio"><input id="fastpixel_speculation_mode_prerender" type="radio" name="fastpixel_speculation_mode" value="prerender" ' . checked($speculation_mode, 'prerender', false) . ' data-depends-on="fastpixel-speculation-rules"> <span class="fastpixel-field-desc">' . esc_html__('Prerender', 'fastpixel-website-accelerator') . '</span></div>';

            $speculation_eagerness = $this->functions->get_option('fastpixel_speculation_eagerness', 'moderate');
            $eagerness_html = '<h4 class="fastpixel-switch-option-subtitle fastpixel-setting-subsection-title">' . esc_html__('Speculation Eagerness', 'fastpixel-website-accelerator') . '</h4>';
            $eagerness_html .= '<div class="fastpixel-settings-radio"><input id="fastpixel_speculation_eagerness_conservative" type="radio" name="fastpixel_speculation_eagerness" value="conservative" ' . checked($speculation_eagerness, 'conservative', false) . 'data-depends-on="fastpixel-speculation-rules"> <span class="fastpixel-field-desc">' . esc_html__('Conservative', 'fastpixel-website-accelerator') . '</span></div>';
            $eagerness_html .= '<div class="fastpixel-settings-radio"><input id="fastpixel_speculation_eagerness_moderate" type="radio" name="fastpixel_speculation_eagerness" value="moderate" '. checked($speculation_eagerness, 'moderate', false) . ' data-depends-on="fastpixel-speculation-rules"> <span class="fastpixel-field-desc">' . esc_html__('Moderate', 'fastpixel-website-accelerator') . '</span></div>';
            $eagerness_html .= '<div class="fastpixel-settings-radio"><input id="fastpixel_speculation_eagerness_eager" type="radio" name="fastpixel_speculation_eagerness" value="eager" ' . checked($speculation_eagerness, 'eager', false) . ' data-depends-on="fastpixel-speculation-rules"> <span class="fastpixel-field-desc">' . esc_html__('Eager', 'fastpixel-website-accelerator') . '</span></div>';

            $output = '<setting id="' . $field_name . '-container" class="switch"><content>' . $switch . '<div class="fastpixel-fadein-options" ' . ($speculation_rules ? '' : 'style="display:none"') . '>'. $mode_html . $eagerness_html . '</div></content></setting>';
            echo $output; //phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        }

        /**
         * No-op — the speculation-mode radios are drawn inside
         * field_speculation_rules_cb() but this stub still needs to exist
         * because it is registered with add_settings_field().
         *
         * @param array $args
         * @return void
         */
        public function field_speculation_mode_cb($args)
        {
            return;
        }

        /**
         * No-op — the speculation-eagerness radios are drawn inside
         * field_speculation_rules_cb().
         *
         * @param array $args
         * @return void
         */
        public function field_speculation_eagerness_cb($args)
        {
            return;
        }

        /**
         * Render the Page Exclusions textarea.
         *
         * @param array $args Settings API args (uses `label`).
         * @return void
         */
        public function field_exclusions_cb($args) {
            // Get the value of the setting we've registered with register_setting()
            $exclusions = stripslashes($this->functions->get_option('fastpixel_exclusions'));
            /* translators: %1$s used to display "read more" link, %2$s for br tag, %3$s for new line example, nothing to translate */
            $description = sprintf(esc_html__('Each URL should be added on a new line and the * character can be used to exclude pages in bulk. %1$s. %2$sExamples: /checkout/%3$s', 'fastpixel-website-accelerator'), '<a href="' . esc_url(FASTPIXEL_Functions::utm_link('https://fastpixel.io/docs/fastpixel-exclusions/', 'plugin_settings')) . '" target="_blank">' . esc_html(__('Read More', 'fastpixel-website-accelerator')) . '</a>', '<br/>', '<br/><span class="fastpixel-page-excludes-example-2d-row">/page/*</span>');
            $this->be_functions->print_textarea([
                'field_name'  => 'fastpixel_exclusions',
                'field_value' => $exclusions,
                'label'       => $args['label'],
                'description' => $description
            ], true);
        }

        /**
         * Render the Cookie Exclusions textarea.
         *
         * @param array $args Settings API args (uses `label`).
         * @return void
         */
        public function field_cookie_exclusions_cb($args)
        {
            $cookie_exclusions = (string) $this->functions->get_option('fastpixel_cookie_exclusions', '');
            $description = esc_html__('Cookies that should bypass the cache for the current request. Add one cookie per line.', 'fastpixel-website-accelerator');
            $this->be_functions->print_textarea([
                'field_name'  => 'fastpixel_cookie_exclusions',
                'field_value' => $cookie_exclusions,
                'label'       => $args['label'],
                'description' => $description,
                'placeholder' => "woocommerce_items_in_cart\nwp_woocommerce_session_1"
            ], true);
        }

        /**
         * Render the User-agent Exclusions textarea.
         *
         * @param array $args Settings API args (uses `label`).
         * @return void
         */
        public function field_user_agent_exclusions_cb($args)
        {
            $user_agent_exclusions = (string) $this->functions->get_option('fastpixel_user_agent_exclusions', '');
            /* translators: %1$s is the "Read More" link, %2$s is a br tag */
            $description = sprintf(esc_html__('Visitors whose user agent matches one of these will not trigger page optimizations and they will not be served cached pages, helping reduce pageview usage. Each user agent should be added on a new line and the * character can be used as a wildcard. Most known crawlers and bots are excluded by default. %1$s.%2$sExample: SomeBot/1.0', 'fastpixel-website-accelerator'), '<a href="' . esc_url(FASTPIXEL_Functions::utm_link('https://fastpixel.io/docs/user-agent-exclusions/', 'plugin_settings')) . '" target="_blank">' . esc_html(__('Read More', 'fastpixel-website-accelerator')) . '</a>', '<br/>');
            $this->be_functions->print_textarea([
                'field_name'  => 'fastpixel_user_agent_exclusions',
                'field_value' => $user_agent_exclusions,
                'label'       => $args['label'],
                'description' => $description,
                'placeholder' => "SomeBot/1.0\n*PreviewBot*"
            ], true);
        }

        /**
         * Render the "Ignore Unregistered Parameters" switch and its
         * expandable list of registered query vars merged with any custom
         * parameters from `fastpixel_registered_params_custom`.
         *
         * @param array $args Settings API args (uses `label`).
         * @return void
         */
        public function field_exclude_all_params_cb($args)
        {
            // Get the value of the settings we've registered with register_setting()
            $enabled_ignore = $this->functions->get_option('fastpixel_exclude_all_params');
            $custom_params  = $this->functions->get_option('fastpixel_registered_params_custom', '');
            global $wp;
            $registered_params = [];
            if (isset($wp) && is_object($wp) && is_array($wp->query_vars)) {
                $registered_params = array_keys($wp->query_vars);
            }
            // Merge custom params into display list (whitelist view).
            if (!empty($custom_params) && is_string($custom_params)) {
                $lines = $this->functions->split_lines($custom_params);
                foreach ($lines as $line) {
                    $line = trim($line);
                    if ($line !== '' && !in_array($line, $registered_params, true)) {
                        $registered_params[] = $line;
                    }
                }
            }
            if (!empty($registered_params)) {
                sort($registered_params);
            }

            $ignore_description = esc_html__(
                'When enabled, the system serves cached pages while ignoring any unregistered request parameters. Pages are cached using URLs where only allowed parameters affect the cache key, reducing disk usage, lowering unnecessary pageviews, and improving the cache hit ratio',
                'fastpixel-website-accelerator'
            );

            ?>
            <setting id="fastpixel_exclude_all_params-container" class="switch">
                <content>
                    <switch>
                        <label>
                            <input type="checkbox"
                                   class="fastpixel-switch"
                                   id="fastpixel_exclude_all_params"
                                   name="fastpixel_exclude_all_params"
                                   value="1" <?php checked((bool) $enabled_ignore, true); ?>>
                            <div class="the_switch">&nbsp;</div>
                            <?php echo esc_html($args['label']); ?>
                        </label>
                    </switch>
                    <span class="fastpixel-switch-description">
                        <?php echo wp_kses_post($ignore_description); ?>
                    </span>

                    <div class="fastpixel-registered-params-group"<?php echo $enabled_ignore ? '' : ' style="display:none"'; ?>>
                        <?php
                        $custom_description = sprintf(
                            esc_html__(
                                'These registered query parameters are taken into account when caching the page. They are registered by the theme or various plugins. If any other query parameter which is not registered (so it doesn\'t appear here) modifies the contents of the page, you can manually add it here.
                                 %1$sExample: param_name=param_value, another_param_name%2$s%3$s',
                                'fastpixel-website-accelerator'
                            ),
                            '<br/>',
                            '<br/>',
                            '<span class="fastpixel-registered-params-example-indent">third_param_name</span>'
                        );
                        $this->be_functions->print_textarea([
                            'field_name'  => 'fastpixel_registered_params_custom',
                            'field_value' => $custom_params,
                            'label'       => esc_html__('Registered Parameters', 'fastpixel-website-accelerator'),
                            'description' => $custom_description,
                            'data'        => []
                        ], true);
                        ?>
                    </div>
                </content>
            </setting>
            <?php
        }

        /**
         * Render the Parameter Exclusions textarea.
         *
         * @param array $args Settings API args (uses `label`).
         * @return void
         */
        public function field_params_exclusions_cb($args) {
            // Get the value of the setting we've registered with register_setting()
            $params_exclusions = $this->functions->get_option('fastpixel_params_exclusions');
            /* translators: %s used to display "br" tag, nothing to translate */
            $description = sprintf(esc_html__('Request parameters that should exclude pages from caching. Each parameter should be added on a new line. %1$s.%2$sExample: param_name=param_value, another_param_name', 'fastpixel-website-accelerator'), '<a href="' . esc_url(FASTPIXEL_Functions::utm_link('https://fastpixel.io/docs/fastpixel-exclusions/', 'plugin_settings')) . '" target="_blank">' . esc_html(__('Read More', 'fastpixel-website-accelerator')) . '</a>', '<br/>');
            $this->be_functions->print_textarea([
                'field_name'  => 'fastpixel_params_exclusions',
                'field_value' => $params_exclusions,
                'label'       => $args['label'],
                'description' => $description,
                'data'        => []
            ], true);
        }

        /**
         * Render the Post Type Exclusions dual-list picker.
         *
         * Applies `fastpixel/settings_tab/disabled_post_types` (default:
         * `['attachment']`) to hide post types that should never be
         * exclusion targets.
         *
         * @param array $args Settings API args (uses `label`).
         * @return void
         */
        public function field_exclude_post_types_cb($args)
        {
            // Get the value of the setting we've registered with register_setting()
            $post_types = get_post_types(['public' => true], 'objects');
            $post_types_removed = apply_filters('fastpixel/settings_tab/disabled_post_types', ['attachment']);
            foreach($post_types as $post_type_name => $post_type) {
                if (in_array($post_type_name, $post_types_removed)) { //removing attachment
                    unset($post_types[$post_type_name]);
                }
            }
            $excluded = $this->functions->get_option('fastpixel_excluded_post_types', []);
            ?>
            <setting id="fastpixel_excluded_post_types-container" class="fastpixel-excluded-post-types-container">
                <content>
                    <name><?php echo esc_attr($args['label']); ?></name>
                    <div class="fastpixel-exclude-post-types-row">
                        <div class="fastpixel-exclude-post-types-column">
                            <p><?php esc_html_e('Post Types:', 'fastpixel-website-accelerator'); ?></p>
                            <select id="fastpixel_exclude_post_types_list" class="fastpixel-select" name="fastpixel_exclude_post_types_list" multiple>
                                <?php foreach($post_types as $post_type) :
                                    if (!in_array($post_type->name, $excluded)) : ?>
                                        <option value="<?php echo esc_html($post_type->name); ?>" <?php selected(in_array($post_type->name, []), true); ?>><?php echo esc_html($post_type->label); ?></option>
                                <?php   endif;
                                endforeach; ?>
                            </select>
                        </div>
                        <div class="fastpixel-exclude-post-types-column fastpixel-exclude-post-types-actions">
                            <p>&nbsp;</p>
                            <button id="fastpixel-exclude-post-types-move-right">>>></button>
                            <button id="fastpixel-exclude-post-types-move-left"><<<</button>
                        </div>
                        <div class="fastpixel-exclude-post-types-column">
                            <p><?php esc_html_e('Excluded Post Types:', 'fastpixel-website-accelerator'); ?></p>
                            <select id="fastpixel_excluded_post_types" class="fastpixel-select" name="fastpixel_excluded_post_types[]" multiple>
                                <?php foreach ($excluded as $post_type_name):
                                    foreach ($post_types as $post_type) :
                                        if ($post_type->name == $post_type_name) : ?>
                                            <option value="<?php echo esc_html($post_type->name); ?>" <?php selected(in_array($post_type->name, []), true); ?>><?php echo esc_html($post_type->label); ?></option>
                                <?php   endif;
                                    endforeach;
                                endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="fastpixel-textarea-description"><?php //esc_html_e('Post types excluded from cache.', 'fastpixel-website-accelerator'); ?></div>
                </content>
            </setting>
            <?php
        }

        /**
         * Render the Always Purge URL(s) textarea.
         *
         * @param array $args Settings API args (uses `label`).
         * @return void
         */
        public function field_always_purge_urls_cb($args)
        {
            // Get the value of the setting we've registered with register_setting()
            $urls = $this->functions->get_option('fastpixel_always_purge_urls', '/');
            $description = esc_html__('Page URLs that should always be purged and warmed up whenever posts are added, edited, or deleted. Each URL should be added on a new line.', 'fastpixel-website-accelerator');
            $description .= '<br/>';
            $description .= esc_html__('Example: /blog/', 'fastpixel-website-accelerator');
            $this->be_functions->print_textarea([
                'field_name'  => 'fastpixel_always_purge_urls',
                'field_value' => $urls,
                'label'       => $args['label'],
                'description' => $description,
                'data'        => []
            ], true);
        }

        /**
         * Show the Clear / Notify / Ignore choice for what happens when other
         * plugins change. The text under it follows the selected option.
         * The behaviour itself is in FASTPIXEL_Backend_Cache::plugins_changed().
         *
         * @param array $args Settings API args (uses `label`).
         * @return void
         */
        public function field_purge_on_plugin_update_cb($args)
        {
            $this->be_functions->print_horizontal_selector([
                'field_name'         => 'fastpixel_purge_on_plugin_update',
                'field_values'       => [
                    'clear'  => esc_html__('Clear', 'fastpixel-website-accelerator'),
                    'notify' => esc_html__('Notify', 'fastpixel-website-accelerator'),
                    'ignore' => esc_html__('Ignore', 'fastpixel-website-accelerator')
                ],
                'selected'           => FASTPIXEL_Backend_Cache::get_instance()->get_plugin_update_mode(),
                'label'              => $args['label'],
                'value_descriptions' => [
                    'clear'  => esc_html(FASTPIXEL_Backend_Cache::get_instance()->get_plugin_update_confirmations()['always_clear']['message']),
                    'notify' => esc_html__('Notify the admin that the cache should be cleared. Most flexible, the cache will not be cleared needlessly and fewer requests will be sent by our servers.', 'fastpixel-website-accelerator'),
                    'ignore' => esc_html__('Do not clear the cache when a plugin is updated. I will handle it myself.', 'fastpixel-website-accelerator')
                ]
            ], true);
        }

        /**
         * Persist every option registered by this tab from a validated POST,
         * then fire `fastpixel/settings_tab/save_options`, probe pageview
         * status, and — when the aggregated
         * `fastpixel/settings_tab/purge_all` filter is truthy — trigger a
         * full cache purge with a success notice. Also warns when the cache
         * size limit is enabled while WP-Cron is disabled.
         *
         * @return void
         */
        public function save_options() {
            if (!$this->validate_settings_save_request()) {
                return;
            }
            $stale = isset($_POST['fastpixel_serve_stale']) && 1 == sanitize_text_field($_POST['fastpixel_serve_stale']) ? 1 : 0;
            $this->functions->update_option('fastpixel_serve_stale', $stale);
            $dcflin = isset($_POST['fastpixel_display_cached_for_logged']) && 1 == sanitize_text_field($_POST['fastpixel_display_cached_for_logged']) ? 1 : 0;
            $this->functions->update_option('fastpixel_display_cached_for_logged', $dcflin);
            $previous_expired_cleanup = (bool) $this->functions->get_option('fastpixel_expired_cleanup', false);
            $expired_cleanup = isset($_POST['fastpixel_expired_cleanup']) && 1 == sanitize_text_field($_POST['fastpixel_expired_cleanup']) ? 1 : 0;
            $this->functions->update_option('fastpixel_expired_cleanup', $expired_cleanup);
            if ($expired_cleanup && !$previous_expired_cleanup) {
                $this->functions->update_option('fastpixel_cache_cleanup_enabled_at', time());
                $this->functions->delete_option('fastpixel_cache_cleanup_last_run');
            } elseif (!$expired_cleanup) {
                $this->functions->delete_option('fastpixel_cache_cleanup_enabled_at');
                $this->functions->delete_option('fastpixel_cache_cleanup_last_run');
            }
            $expired_cleanup_limit_gb = isset($_POST['fastpixel_expired_cleanup_limit_gb']) ? $this->sanitize_cache_limit_gb($_POST['fastpixel_expired_cleanup_limit_gb']) : (float) FASTPIXEL_DEFAULT_CACHE_LIMIT_GB;
            $this->functions->update_option('fastpixel_expired_cleanup_limit_gb', $expired_cleanup_limit_gb);
            $this->functions->delete_option('fastpixel_expired_cleanup_days');
            $this->save_vary_cache_options();
            $this->save_mobile_cache_options();
            $this->save_case_sensitive_urls_option();
            //speculation rules
            $sp_rules = isset($_POST['fastpixel_speculation_rules']) && 1 == sanitize_text_field($_POST['fastpixel_speculation_rules']) ? 1 : 0;
            $this->functions->update_option('fastpixel_speculation_rules', $sp_rules);
            $sp_mode = isset($_POST['fastpixel_speculation_mode']) ? sanitize_text_field($_POST['fastpixel_speculation_mode']) : '';
            $this->functions->update_option('fastpixel_speculation_mode', $sp_mode);
            $sp_eagerness = isset($_POST['fastpixel_speculation_eagerness']) ? sanitize_text_field($_POST['fastpixel_speculation_eagerness']) : '';
            $this->functions->update_option('fastpixel_speculation_eagerness', $sp_eagerness);
            //saving excludes and removing existing files if they exist
            $this->save_excludes();
            //saving purge urls
            $this->save_purge_urls();
            $exclude_all_params = isset($_POST['fastpixel_exclude_all_params']) && 1 == sanitize_text_field($_POST['fastpixel_exclude_all_params']) ? 1 : 0;
            $this->functions->update_option('fastpixel_exclude_all_params', $exclude_all_params);
            $this->functions->update_option('fastpixel_cookie_exclusions', sanitize_textarea_field($_POST['fastpixel_cookie_exclusions'] ?? ''));
            $this->functions->update_option('fastpixel_user_agent_exclusions', sanitize_textarea_field($_POST['fastpixel_user_agent_exclusions'] ?? ''));
            $registered_params_custom = isset($_POST['fastpixel_registered_params_custom']) ? sanitize_textarea_field($_POST['fastpixel_registered_params_custom']) : '';
            $this->functions->update_option('fastpixel_registered_params_custom', $registered_params_custom);
            $this->functions->update_option('fastpixel_params_exclusions', sanitize_textarea_field($_POST['fastpixel_params_exclusions']));
            $excluded_post_types = [];
            if (!empty($_POST['fastpixel_excluded_post_types']) && is_array($_POST['fastpixel_excluded_post_types'])) {
                foreach($_POST['fastpixel_excluded_post_types'] as $post_type) {
                    $excluded_post_types[] = sanitize_textarea_field($post_type);
                }
            }
            $this->functions->update_option('fastpixel_excluded_post_types', $excluded_post_types);
            if (isset($_POST['fastpixel_purge_on_plugin_update']) && in_array($_POST['fastpixel_purge_on_plugin_update'], ['clear', 'notify', 'ignore'], true)) {
                $this->functions->update_option('fastpixel_purge_on_plugin_update', sanitize_key($_POST['fastpixel_purge_on_plugin_update']));
            }
            do_action('fastpixel/settings_tab/save_options');
            if (class_exists('FASTPIXEL\FASTPIXEL_Request')) {
                FASTPIXEL_Request::get_instance()->probe_pageviews_status();
            }
            //displaying notice
            $notices = FASTPIXEL_Notices::get_instance();
            $purge_all = apply_filters('fastpixel/settings_tab/purge_all', $this->purge_all);
            $text_cleared = '';
            if ($purge_all) {
                $backend_cache = FASTPIXEL_Backend_Cache::get_instance();
                $backend_cache->purge_all();
                /* translators: for %1$s should be link to status page with text "here" which can be translated separately */
                $text_cleared = sprintf(esc_html__('Cache has been cleared! Pages are now being optimized and cached - this may take a few minutes. Check the status %1$s.', 'fastpixel-website-accelerator'), '<a href="' . admin_url('admin.php?page=' . FASTPIXEL_TEXTDOMAIN . '-settings#cache-status') . '">' . esc_html__('here', 'fastpixel-website-accelerator') . '</a>');
            }
            /* translators: for %1$s text is used which tells that cache was cleared and pages are being generated. This text is translated separately. */
            $notices->add_flash_notice(sprintf(esc_html__('Settings saved successfully. %1$s', 'fastpixel-website-accelerator'), $text_cleared), 'success', false);
            if ($expired_cleanup && $this->is_wp_cron_disabled()) {
                $notices->add_flash_notice(esc_html__('FastPixel Website Accelerator: Cache Size Limit is enabled, but WP-Cron is disabled. Please make sure a real system cron job calling wp-cron.php is set up for automatic cleanup to run.', 'fastpixel-website-accelerator'), 'warning', false);
            }
        }

        /**
         * Persist `fastpixel_exclusions`. When the value changes, delete
         * every already-cached file that matches an entry so the next
         * request is a miss.
         *
         * @return void
         */
        protected function save_excludes() {
            //added extra check to avoid pcp validation notice
            if (!$this->validate_settings_save_request(false)) {
                return;
            }
            //getting home url for proper url generation
            $home_url = rtrim(home_url(), '/');
            //getting old value
            $old_values = $this->functions->get_option('fastpixel_exclusions');
            //getting new(submitted) value
            $new_values = sanitize_textarea_field($_POST['fastpixel_exclusions']);
            //comparing values and saving only when differs
            if ($old_values != $new_values) {
                //updating value
                $this->functions->update_option('fastpixel_exclusions', sanitize_textarea_field($_POST['fastpixel_exclusions']));
                //checking if new value is string
                if (is_string($new_values)) {
                    //making array of values from string
                    $excludes = $this->functions->split_lines($new_values);
                    //deleting existing cache files for excludes
                    foreach($excludes as $exclude) {
                        $exclude_url = new FASTPIXEL_Url($home_url . $exclude);
                        if (!empty($exclude)) {
                            $this->functions->delete_cached_files($exclude_url->get_url_path());
                        }
                    }
                }
            }
        }

        /**
         * Persist `fastpixel_always_purge_urls` when it changes.
         *
         * @return void
         */
        protected function save_purge_urls()
        {
            //added extra check to avoid pcp validation notice
            if (!$this->validate_settings_save_request(false)) {
                return;
            }
            //getting old value
            $old_values = $this->functions->get_option('fastpixel_always_purge_urls', '/');
            //getting new(submitted) value
            $new_values = sanitize_textarea_field($_POST['fastpixel_always_purge_urls']);
            //comparing values and saving only when differs
            if ($old_values !== $new_values) {
                //updating value
                $this->functions->update_option('fastpixel_always_purge_urls', sanitize_textarea_field($_POST['fastpixel_always_purge_urls']));
            }
        }

        /**
         * Whitelist the speculation-mode option.
         *
         * @param mixed $value Incoming value.
         * @return string 'prefetch', 'prerender', or 'prerender' fallback.
         */
        public function sanitize_fastpixel_speculation_mode($value) {
            if (!in_array(sanitize_text_field($value), ['prefetch', 'prerender'])) {
                return 'prerender';
            }
            return $value;
        }

        /**
         * Whitelist the speculation-eagerness option.
         *
         * @param mixed $value Incoming value.
         * @return string 'conservative'/'moderate'/'eager' or 'moderate' fallback.
         */
        public function sanitize_fastpixel_speculation_eagerness($value)
        {
            if (!in_array(sanitize_text_field($value), ['conservative', 'moderate', 'eager'])) {
                return 'moderate';
            }
            return $value;
        }

        /**
         * Sanitize callback for `fastpixel_excluded_post_types`. Sets
         * `$purge_all` when the array of excluded types actually changes so
         * the wider settings save triggers a global cache purge.
         *
         * @param mixed $value Incoming value.
         * @return mixed The value unchanged.
         */
        public function sanitize_fastpixel_post_types_exclusion_cb($value)
        {
            $old_value = $this->functions->get_option('fastpixel_excluded_post_types');
            if (is_array($value) && is_array($old_value)) {
                if (count($value) != count($old_value)) {
                    $this->purge_all = true;
                } else {
                    $diff = array_diff($old_value, $value);
                    if (!empty($diff)) {
                        $this->purge_all = true;
                    }
                }
            }
            return $value;
        }
    }
    new FASTPIXEL_Tab_Settings();
}
