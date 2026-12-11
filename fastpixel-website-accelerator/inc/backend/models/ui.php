<?php
/**
 * FastPixel admin UI controller (abstract).
 *
 * Owns the plugin admin menu, settings and onboarding page rendering,
 * tab registration, deactivation popup, admin-bar entries, and the
 * "temp key / onboarding" decision flow. Concrete subclasses (see
 * inc/backend/controllers/ui.php) implement the admin_menu() / admin_bar()
 * hooks. The onboarding & settings-page redirect branches end in exit.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

if (!class_exists('FASTPIXEL\FASTPIXEL_UI')) {
    /**
     * Abstract UI controller with a singleton accessor.
     */
    abstract class FASTPIXEL_UI
    {

        /**
         * Singleton instance (assigned in the constructor).
         *
         * @var self|null
         */
        protected static $instance;

        /**
         * Registered settings tabs.
         *
         * @var FASTPIXEL_UI_Tab[]
         */
        protected $tabs = [];

        /**
         * URL to the top-level admin menu icon SVG.
         *
         * @var string|null
         */
        protected $icon_url;

        /**
         * Slug of the tab shown by default on the status page.
         *
         * @var string
         */
        protected $current_tab = 'cache-status';

        /**
         * wp_kses allowed-HTML map used when echoing the header block.
         *
         * @var array<string, array<string, array>>
         */
        protected $allowed_tags = [
            'article' => [
                'class' => []
            ],
            'header' => [
                'class' => []
            ],
            'menu' => [
                'id' => [],
                'class' => []
            ],
            'section' => [
                'id' => [],
                'class' => []
            ],
            'h1'  => [
                'class' => []
            ],
            'h2'  => [
                'class' => []
            ],
            'div' => [
                'class' => []
            ],
            'a'   => [
                'href'   => [],
                'target' => [],
                'class'  => [],
                'rel'    => []
            ],
            'img' => [
                'src' => []
            ],
            'i' => [
                'class' => []
            ],
            'name' => [],
            'span' => [
                'class' => []
            ],
            'svg' => [
                'class'       => [],
                'viewbox'     => [],
                'aria-hidden' => [],
                'focusable'   => []
            ],
            'path' => [
                'fill' => [],
                'd'    => []
            ]
        ];
        /**
         * Admin page slugs owned by the plugin (menu + settings pages).
         *
         * @var string[]
         */
        protected $pages = [
            FASTPIXEL_TEXTDOMAIN,
            FASTPIXEL_TEXTDOMAIN . '-settings'
        ];

        /**
         * Constructor: registers admin hooks and enqueues UI assets.
         *
         * Runs early enough to hook plugins.php action links and set up
         * the onboarding-redirect logic.
         *
         * `$_GET['page']` is read once, here, and the `admin_enqueue_scripts`
         * callback reuses that value: other plugins can change it while the
         * hook runs, and then backend.js is skipped and the tabs stay hidden.
         */
        public function __construct()
        {
            self::$instance = $this;
            if (!\is_user_logged_in()) {
                return;
            }
            if (file_exists(FASTPIXEL_PLUGIN_DIR . DIRECTORY_SEPARATOR . 'icons' . DIRECTORY_SEPARATOR . 'FastPixel-Happy.svg')) {
                $this->icon_url = esc_url(FASTPIXEL_PLUGIN_URL . 'icons/FastPixel-Happy.svg');
            }
            global $pagenow;
            if ($pagenow == 'plugins.php') {
                add_filter('plugin_action_links', [$this, 'plugin_action_links'], 10, 2);
                add_filter('plugin_action_links_' . plugin_basename(FASTPIXEL_PLUGIN_FILE), array($this, 'filter_action_links'));
                add_filter('network_admin_plugin_action_links_' . plugin_basename(FASTPIXEL_PLUGIN_FILE), array($this, 'filter_action_links'));
                add_action('admin_init', [$this, 'deactivation_popup']);
                add_action('admin_footer', function () {
                    echo '<div class="fastpixel-deactivate-form-bg"></div>';
                });
            }
            wp_enqueue_style('fastpixel_admin_menu_css', FASTPIXEL_PLUGIN_URL . 'inc/backend/assets/admin-menu.css?' . time(), [], FASTPIXEL_VERSION);
            // Check if we need to redirect to onboarding after activation
            add_action('admin_init', [$this, 'maybe_redirect_to_onboarding'], 1);
            //initializing tabs only when page is opened
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- wordpress page is accessed without any nonces, no data is posted.
            $page = isset($_GET['page']) ? sanitize_key($_GET['page']) : false;
            if ($pagenow == 'admin.php' && $page && in_array($page, $this->pages)) {
                wp_enqueue_style('fastpixel_admin_css', FASTPIXEL_PLUGIN_URL . 'inc/backend/assets/backend.css?' . time(), [], FASTPIXEL_VERSION);
                if ($page == FASTPIXEL_TEXTDOMAIN . '-settings') {
                    add_action('admin_init', [$this, 'init_tabs']);
                }
                add_action('load-toplevel_page_' . FASTPIXEL_TEXTDOMAIN, [$this, 'screen_options']);
                add_action('load-toplevel_page_' . FASTPIXEL_TEXTDOMAIN . '-settings', [$this, 'screen_options']);
                add_filter('set-screen-option', [$this, 'save_screen_options'], 10, 3);
            }
            //adding scripts only when page is opened
            //using $page from above, $_GET['page'] can be changed by other plugins during this hook
            add_action('admin_enqueue_scripts', function () use ($page) {
                // Load notices.js first so the branded notice center exists before backend.js uses it.
                wp_register_script('fastpixel-backend', FASTPIXEL_PLUGIN_URL . 'inc/backend/assets/backend.js?' . time(), array('jquery-ui-core', 'jquery-ui-tabs', 'fastpixel-notices'), FASTPIXEL_VERSION, false);
                wp_localize_script('fastpixel-backend', 'fastpixel_backend', [
                    'ajax_url'                 => admin_url('admin-ajax.php'),
                    'nonce'                    => wp_create_nonce('cache_status_nonce'),
                    'domain_check_nonce'       => wp_create_nonce('fastpixel-onboarding'),
                    'validate_key_nonce'       => wp_create_nonce('fastpixel-onboarding'),
                    'deactivate_plugin_nonce'  => wp_create_nonce("fastpixel_deactivate_plugin"),
                    'global_cache_nonce'       => wp_create_nonce('fastpixel-global-cache'),
                    'global_cache_error_text'  => __('Couldn\'t check the status. Please try again.', 'fastpixel-website-accelerator'),
                    'global_cache_checking_text' => __('Checking…', 'fastpixel-website-accelerator'),
                    'delete_cached_files_text' => esc_html__('Delete Cached Files', 'fastpixel-website-accelerator'),
                    'delete_cached_files_link' => sprintf('admin-post.php?action=%1$s&nonce=%2$s&post_id=', 'fastpixel_admin_delete_cached', wp_create_nonce('cache_status_nonce')),
                    'cache_now_text'           => esc_html__('Cache Now', 'fastpixel-website-accelerator'),
                    'purge_cache_text'         => esc_html__('Purge Cache', 'fastpixel-website-accelerator'),
                    'bulk_action_text'         => esc_html__('Please select a bulk action first.', 'fastpixel-website-accelerator'),
                    'bulk_select_text'         => esc_html__('Please select at least one item to perform this action on.', 'fastpixel-website-accelerator'),
                    'vary_cache_active'        => (bool) FASTPIXEL_Functions::get_instance()->get_option('fastpixel_vary_cache', false),
                    'vary_cache_disabled_text' => esc_html__('Vary cache active, front-end cookies are needed.', 'fastpixel-website-accelerator'),
                    'purge_post_link'          => sprintf('admin-post.php?action=%1$s&nonce=%2$s&post_id=', 'fastpixel_admin_purge_post_cache', wp_create_nonce('cache_status_nonce')),
                    'deactivate_plugin_text'   => esc_html__('DEACTIVATED', 'fastpixel-website-accelerator'),
                    'stats_url'                => rest_url(FASTPIXEL_TEXTDOMAIN . '/v1/stats'),
                    'stats_reset_url'          => rest_url(FASTPIXEL_TEXTDOMAIN . '/v1/stats/reset'),
                    'stats_nonce'              => wp_create_nonce('wp_rest'),
                    'api_key_empty_text'       => esc_html__('Please enter an API key.', 'fastpixel-website-accelerator'),
                    'api_key_error_text'       => esc_html__('That API key doesn\'t look right — we\'ll keep your current one active.', 'fastpixel-website-accelerator'),
                    'api_key_invalid_text'     => esc_html__('That API key doesn\'t look right — we\'ll keep your current one active.', 'fastpixel-website-accelerator'),
                ]);
                global $pagenow;
                if ($pagenow == 'admin.php' && $page && in_array($page, $this->pages)) {
                    //scripts for statistics page
                    if ($page == FASTPIXEL_TEXTDOMAIN . '-settings') {
                        wp_enqueue_script('chart-js', 'https://cdn.jsdelivr.net/npm/chart.js@3.7.1/dist/chart.min.js', [], '3.7.1', true);
                        $stats_instance = FASTPIXEL_Stats::get_instance();
                        $stats = $stats_instance->get_stats();
                        wp_localize_script('fastpixel-backend', 'fastpixel_backend_stats', [
                            'cache_hits_text'       => __('Cache Hits', 'fastpixel-website-accelerator'),
                            'cache_misses_text'     => __('Cache Misses', 'fastpixel-website-accelerator'),
                            'data' => $stats
                        ]);
                    }
                    wp_enqueue_script('fastpixel-chat-widget', FASTPIXEL_PLUGIN_URL . 'inc/backend/assets/chat-widget.js', [], FASTPIXEL_VERSION, false);
                    wp_enqueue_script('fastpixel-backend');
                }
                // check if onboarding is needed - i mean if API key is absent means that is first install, send to onboarding page
                // hosters can disable onboarding completely via constants.
                if (!$this->is_onboarding_disabled()) {
                    $functions = FASTPIXEL_Functions::get_instance();
                    $api_key = $functions->get_option('fastpixel_api_key', '');
                    
                    // Check if API key is temporary
                    $api_key_model = FASTPIXEL_Api_Key::get_instance();
                    $is_temp = $api_key_model->is_temp_key($api_key);
                    
                    // Load onboarding script if no API key or if temp key (to allow replacing it)
                    if ((empty($api_key) || $is_temp) && $page == FASTPIXEL_TEXTDOMAIN . '-settings') {
                        wp_enqueue_script('fastpixel-onboarding', FASTPIXEL_PLUGIN_URL . 'inc/backend/assets/onboarding.js', ['jquery'], FASTPIXEL_VERSION, true);
                        wp_localize_script('fastpixel-onboarding', 'fastpixel_onboarding', [
                            'ajax_url' => admin_url('admin-ajax.php'),
                            'nonce' => wp_create_nonce('fastpixel-onboarding'),
                            'settings_page' => FASTPIXEL_TEXTDOMAIN . '-settings',
                        ]);
                    }
                }
            });
        }

        /**
         * @return self|null Singleton instance (may be null before construct).
         */
        public static function get_instance()
        {
            return self::$instance;
        }

        /**
         * Whether onboarding is globally disabled by hoster constants.
         *
         * True when FASTPIXEL_DISABLE_ONBOARDING is defined+truthy, or
         * when RB_DASHBOARD_BASE_URL is defined (raidbox hosters).
         *
         * @return bool
         */
        private function is_onboarding_disabled()
        {
            if (defined('FASTPIXEL_DISABLE_ONBOARDING') && FASTPIXEL_DISABLE_ONBOARDING) {
                return true;
            }
            if (defined('RB_DASHBOARD_BASE_URL')) {
                return true;
            }
            return false;
        }

        /**
         * Feature flag: whether the "Remind me later" onboarding skip is
         * currently offered. Hard-coded to false while temporarily disabled.
         *
         * @return bool
         */
        private function is_onboarding_skip_enabled()
        {
            // teemporary disabled for some testing...
            // pt. restore old behavior after testing, switch this to true
            return false;
        }

        /**
         * Redirects the user to the settings/onboarding page after activation
         * when the `fastpixel_redirect_to_onboarding` transient is set and
         * onboarding is still applicable (no key, or expired temp key).
         *
         * Bound to `admin_init`, exits on redirect.
         *
         * @return void
         */
        public function maybe_redirect_to_onboarding()
        {
            // Allow hosters to completely disable onboarding via constants.
            if ($this->is_onboarding_disabled()) {
                return;
            }
            if (!get_transient('fastpixel_redirect_to_onboarding')) {
                return;
            }
            
            FASTPIXEL_Debug::log('[UI] maybe_redirect_to_onboarding: called');
            
            // check API key first
            $functions = FASTPIXEL_Functions::get_instance();
            $api_key = $functions->get_option('fastpixel_api_key', '');
            $api_key_model = FASTPIXEL_Api_Key::get_instance();
            $is_temp = $api_key_model->is_temp_key($api_key);
            
            // if there is a normal API key (not temp), no need to redirect
            if (!empty($api_key) && !$is_temp) {
                delete_transient('fastpixel_redirect_to_onboarding');
                return;
            }
            
            // If temp key is expired, clear it
            if ($is_temp) {
                $skip_timestamp = $functions->get_option('fastpixel_skip_onboarding_timestamp', 0);
                if ($api_key_model->is_temp_key_expired($skip_timestamp)) {
                    // Temp key expired - clear it
                    $functions->update_option('fastpixel_api_key', '');
                    $functions->update_option('fastpixel_skip_onboarding_timestamp', 0);
                    $api_key = '';
                } else {
                    // Temp key is valid - no need to redirect
                    delete_transient('fastpixel_redirect_to_onboarding');
                    return;
                }
            }
            
            // If no API key at all (empty or cleared), allow redirect to onboarding
            if (empty($api_key)) {
                // check if we're already on the settings page (to avoid redirect loops)
                global $pagenow;
                $page = isset($_GET['page']) ? sanitize_key($_GET['page']) : false;
                
                if ($pagenow == 'admin.php' && $page == FASTPIXEL_TEXTDOMAIN . '-settings') {
                    delete_transient('fastpixel_redirect_to_onboarding');
                    return;
                }
                // that's before redirect to avoid multiple redirects
                delete_transient('fastpixel_redirect_to_onboarding');
                
                // Redirect to settings page (which will show onboarding)
                $redirect_url = admin_url('admin.php?page=' . FASTPIXEL_TEXTDOMAIN . '-settings');
                wp_safe_redirect($redirect_url);
                exit;
            }
            
            // check if we're already on the settings page (to avoid redirect loops)
            global $pagenow;
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- just checking page, no data posted
            $page = isset($_GET['page']) ? sanitize_key($_GET['page']) : false;
            
            if ($pagenow == 'admin.php' && $page == FASTPIXEL_TEXTDOMAIN . '-settings') {
                delete_transient('fastpixel_redirect_to_onboarding');
                return;
            }
            
            // delete transient before redirect to avoid multiple redirects
            delete_transient('fastpixel_redirect_to_onboarding');
            
            // Redirect to settings page (which will show onboarding)
            $redirect_url = admin_url('admin.php?page=' . FASTPIXEL_TEXTDOMAIN . '-settings');
            wp_safe_redirect($redirect_url);
            exit;
        }


        /**
         * Loads every tab controller from inc/backend/controllers/tabs and
         * sorts the registered tabs by get_order().
         *
         * @return void
         */
        public function init_tabs()
        {
            if ($handle = opendir(FASTPIXEL_PLUGIN_DIR . DIRECTORY_SEPARATOR . 'inc' . DIRECTORY_SEPARATOR . 'backend' . DIRECTORY_SEPARATOR . 'controllers' . DIRECTORY_SEPARATOR . 'tabs')) {
                while (false !== ($entry = readdir($handle))) {
                    if (!in_array($entry, ['.', '..'])) {
                        try {
                            include_once FASTPIXEL_PLUGIN_DIR . DIRECTORY_SEPARATOR . 'inc' . DIRECTORY_SEPARATOR . 'backend' . DIRECTORY_SEPARATOR . 'controllers' . DIRECTORY_SEPARATOR . 'tabs' . DIRECTORY_SEPARATOR . $entry;
                        } catch (\Exception $e) {
                            FASTPIXEL_DEBUG::log('Exception message -> ', $e->getMessage());
                        }
                    }
                }
                closedir($handle);
            }
            usort(
                $this->tabs,
                function ($a, $b) {
                    return $a->get_order() > $b->get_order() ? 1 : ($a->get_order() == $b->get_order() ? 0 : -1);
                }
            );
            do_action('fastpixel/tabs/loaded');
        }

        /**
         * Registers a tab instance with the UI controller.
         *
         * @param FASTPIXEL_UI_Tab $tab Tab to add.
         * @return void
         */
        public function add_tab($tab)
        {
            $this->tabs[] = $tab;
        }

        /**
         * @return FASTPIXEL_UI_Tab[] All registered tabs (already sorted after init_tabs).
         */
        public function get_tabs()
        {
            return $this->tabs;
        }

        /**
         * Filter callback: prepends a "Settings" link to the plugin's row on
         * the plugins.php admin page.
         *
         * @param array  $plugin_actions Existing action links.
         * @param string $plugin_file    Plugin file being filtered.
         * @return array|void Merged actions, or void when capability check fails.
         */
        public function plugin_action_links($plugin_actions, $plugin_file)
        {
            if (!$this->check_capabilities()) {
                return;
            }
            if (defined('FASTPIXEL_PLUGIN_FILE') && strpos(FASTPIXEL_PLUGIN_FILE, $plugin_file)) {
                return array_merge(
                    array(
                        'settings' => '<a href="' . esc_url(\admin_url('admin.php?page=' . FASTPIXEL_TEXTDOMAIN . '-settings')) . '">' . esc_html__('Settings', 'fastpixel-website-accelerator') . '</a>',
                    ),
                    $plugin_actions
                );
            }
            return $plugin_actions;
        }

        /**
         * `admin_bar_menu` callback implemented by the concrete subclass.
         *
         * @return void
         */
        abstract public function admin_bar();

        /**
         * `admin_menu` callback implemented by the concrete subclass.
         *
         * @return void
         */
        abstract public function admin_menu();

        /**
         * @return string HTML for the admin-menu icon wrapper.
         */
        public function get_icon()
        {
            //width/height attributes keep icon size when our css is not loaded, some plugins remove third party styles on their pages
            return '<div class="fastpixel-top-menu-icon"><img src="' . $this->icon_url . '" width="30" height="30" /></div>';
        }

        /**
         * Builds the FastPixel-branded page header (logo, account button,
         * rate-us link, mobile menu toggle).
         *
         * @param string|false $page 'settings' to include the mobile menu toggle; false for status pages.
         * @return string HTML markup.
         */
        protected function header($page = false) {
            $header = '<header>';
            if ($page == 'settings') 
                $header .= '<div class="fastpixel-mobile-header-menu closed">
                    <span class="open"><img src="' . (FASTPIXEL_PLUGIN_URL) . 'icons/accordion.svg" class="icon"></span>
                    <span class="close"><img src="' . (FASTPIXEL_PLUGIN_URL) . 'icons/close.svg" class="icon"></span>
                </div>';

            $account_url   = FASTPIXEL_Functions::utm_link(FASTPIXEL_DASHBOARD_HOST . '/login', 'plugin_header');
            $button_label  = __('FastPixel Account', 'fastpixel-website-accelerator');
            $button_target = '_blank';
            $rate_us_url   = 'https://wordpress.org/support/plugin/fastpixel-website-accelerator/reviews/#new-post';
            $rate_us_label = __('Rate Us', 'fastpixel-website-accelerator');

            $dev_badge = '';
            if (defined('FASTPIXEL_API_HOST') && FASTPIXEL_API_HOST !== 'https://api.fastpixel.io') {
                $dev_badge = '<span class="fastpixel-dev-badge">DEV</span>';
            }
            $header .= '<h1><a class="fastpixel-logo-link" href="' . esc_url(FASTPIXEL_Functions::utm_link('https://fastpixel.io/', 'plugin_header')) . '" target="_blank" rel="noopener noreferrer"><img src="'.(FASTPIXEL_PLUGIN_URL).'icons/fastpixel-logo.png" class="icon"></a>' . $dev_badge . '</h1>
            <div class="top-buttons">
                <a class="header-button rate-us-button" href="' . esc_url($rate_us_url) . '" target="_blank" rel="noopener noreferrer"><svg class="rate-us-star" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path fill="currentColor" d="m12 17.275l-4.15 2.5q-.275.175-.575.15t-.525-.2t-.35-.437t-.05-.588l1.1-4.725L3.775 10.8q-.25-.225-.312-.513t.037-.562t.3-.45t.55-.225l4.85-.425l1.875-4.45q.125-.3.388-.45t.537-.15t.537.15t.388.45l1.875 4.45l4.85.425q.35.05.55.225t.3.45t.038.563t-.313.512l-3.675 3.175l1.1 4.725q.075.325-.05.588t-.35.437t-.525.2t-.575-.15z"/></svg><name>' . esc_html($rate_us_label) . '</name></a>
                <a class="header-button" href="' . esc_url($account_url) . '" target="' . esc_attr($button_target) . '"' . ('_blank' === $button_target ? ' rel="noopener noreferrer"' : '') . '>
                    <i class="fastpixel-icon user"></i><name>' . esc_html($button_label) . '</name>
                </a>
            </div>
            </header>';
            return $header;
        }

        /**
         * `load-toplevel_page_*` callback: registers the per-page screen
         * option for choosing rows-per-page.
         *
         * @return void
         */
        // add screen options
        public function screen_options()
        {
            $screen = get_current_screen();
            // get out of here if we are not on our settings page
            if (!is_object($screen) || !in_array($screen->id, ['toplevel_page_' . FASTPIXEL_TEXTDOMAIN, 'toplevel_page_' . FASTPIXEL_TEXTDOMAIN . '-settings'])) {
                return;
            }
            $args = array(
                'label'   => esc_html__('Number of items per page', 'fastpixel-website-accelerator'),
                'default' => 20,
                'option'  => 'fastpixel_per_page'
            );
            add_screen_option('per_page', $args);
        }

        /**
         * `set-screen-option` filter: casts fastpixel_per_page to int.
         *
         * @param mixed  $status Default filter result.
         * @param string $option Option name being saved.
         * @param mixed  $value  Requested value.
         * @return int|mixed Cast integer for our option, otherwise pass-through.
         */
        public function save_screen_options($status, $option, $value)
        {
            if ($option == 'fastpixel_per_page') {
                // Process and save the value as needed
                return (int) $value;
            }
            return $status;
        }

        /**
         * Renders the "Cache Status" top-level page: header + the tab whose
         * slug is 'cache-status'.
         *
         * @return void Echoes HTML.
         */
        public function status_page()
        {
            echo '<hr class="wp-header-end"><hr class="fastpixel-header-hr"><div class="wrap fastpixel-website-accelerator-wrap">';
            if ($this->check_capabilities()) {
                echo wp_kses($this->header(), $this->allowed_tags);
                foreach ($this->tabs as $tab) {
                    if (!in_array($tab->get_slug(), array('cache-status')) || !$tab->is_enabled()) {
                        continue;
                    }
                    $tab->view();
                }
            } else {
                echo '<h1>' . esc_html__('You do not have sufficient permissions to access this page.', 'fastpixel-website-accelerator') . '</h1>';
            }
            echo '</div>';
        }

        /**
         * Renders the main FastPixel settings page.
         *
         * First runs the onboarding/temp-key decision flow (which may exit
         * on redirect or call onboarding_page()) and then renders the
         * navigation menu + a single form wrapping every non-cache-status
         * tab.
         *
         * @return void Echoes HTML; may exit on redirect.
         */
        public function settings_page()
        {
            if (!$this->check_capabilities()) {
                return;
            }
            //trace settings_page decision flow
            $functions = FASTPIXEL_Functions::get_instance();
            $api_key = $functions->get_option('fastpixel_api_key', '');
            FASTPIXEL_Debug::log('[UI] settings_page: initial api_key', $api_key);

            // If onboarding is globally disabled (ex: by hosters), always show settings directly
            if (!$this->is_onboarding_disabled()) {
                //  is temp or normal?
                $api_key_model = FASTPIXEL_Api_Key::get_instance();
                $is_temp       = $api_key_model->is_temp_key($api_key);

                FASTPIXEL_Debug::log('[UI] settings_page: is_temp', $is_temp ? 'yes' : 'no');
                // allow forcing onboarding from header "Create account" button, even if inside skip window
                $force_onboarding = isset($_GET['force_onboarding']) && $_GET['force_onboarding'] === '1';
                
                if ($force_onboarding && (empty($api_key) || $is_temp)) {
                    FASTPIXEL_Debug::log('[UI] settings_page: force_onboarding triggered');
                    // if temp key exists, don't clear it yet - user might want to validate a real key
                    // Just show onboarding page
                    $this->onboarding_page();
                    return;
                }

                // Check if user clicked "Remind me later"
                // -- just checking URL parameter, no data posted
                $skip_onboarding_param = $this->is_onboarding_skip_enabled()
                    && isset($_GET['skip_onboarding'])
                    && $_GET['skip_onboarding'] === '1';
                $skip_timestamp        = (int) $functions->get_option('fastpixel_skip_onboarding_timestamp', 0);

                // DEBUG
                FASTPIXEL_Debug::log('[UI] settings_page: skip_onboarding_param', $skip_onboarding_param ? 'yes' : 'no');
                FASTPIXEL_Debug::log('[UI] settings_page: skip_timestamp', $skip_timestamp);

                // If skip parameter is present:
                // - and we already have a temp key -> just set timestamp (start 2 weeks window)
                // - and no API key at all (edge case) -> generate temp key and set timestamp
                if ($skip_onboarding_param) {
                    if ($is_temp) {
                        // Normal flow: temp key exists (generated on onboarding load), we only set timestamp once.
                        if ($skip_timestamp <= 0) {
                            $skip_timestamp = time();
                            $functions->update_option('fastpixel_skip_onboarding_timestamp', $skip_timestamp);
                        }
                        FASTPIXEL_Debug::log('[UI] settings_page: skip_onboarding with existing temp key, timestamp set', $skip_timestamp);
                        // Redirect to remove skip_onboarding parameter and show settings
                        $redirect_url = admin_url('admin.php?page=' . FASTPIXEL_TEXTDOMAIN . '-settings');
                        FASTPIXEL_Debug::log('[UI] settings_page: ABOUT TO REDIRECT to', $redirect_url);
                        // Ensure no output has been sent
                        if (!headers_sent()) {
                            wp_safe_redirect($redirect_url);
                            exit;
                        } else {
                            FASTPIXEL_Debug::log('[UI] settings_page: ERROR - headers already sent, cannot redirect!');
                            // Fallback: use JavaScript redirect
                            echo '<script>window.location.href = "' . esc_js($redirect_url) . '";</script>';
                            exit;
                        }
                    } elseif (empty($api_key)) {
                        // if "Remind me later": no API key yet → create temp key and set timestamp
                        $temp_key = $api_key_model->generate_temp_key();
                        $api_key_model->set_key($temp_key);
                        $api_key_model->save_key();
                        $skip_timestamp = time();
                        $functions->update_option('fastpixel_skip_onboarding_timestamp', $skip_timestamp);
                        FASTPIXEL_Debug::log('[UI] settings_page: skip_onboarding, generated temp key');
                        $redirect_url = admin_url('admin.php?page=' . FASTPIXEL_TEXTDOMAIN . '-settings');
                        if (!headers_sent()) {
                            wp_safe_redirect($redirect_url);
                            exit;
                        }
                        echo '<script>window.location.href = "' . esc_js($redirect_url) . '";</script>';
                        exit;
                    }
                }
                
                // Determine if we should show onboarding or settings
                $show_onboarding = false;
                
                FASTPIXEL_Debug::log('[UI] settings_page: BEFORE decision logic - api_key', $api_key);
                FASTPIXEL_Debug::log('[UI] settings_page: BEFORE decision logic - is_temp', $is_temp ? 'yes' : 'no');
                FASTPIXEL_Debug::log('[UI] settings_page: BEFORE decision logic - skip_timestamp', $skip_timestamp);
                
                if (empty($api_key)) {
                    // No API key at all - ALWAYS show onboarding (no conditions)
                    FASTPIXEL_Debug::log('[UI] settings_page: decision branch -> empty api_key, show onboarding');
                    $show_onboarding = true;
                } elseif ($is_temp) {
                    // Temp key exists - check if expired ONLY if we have a skip timestamp
                    FASTPIXEL_Debug::log('[UI] settings_page: decision branch -> temp key exists, checking expiration');
                    if ($skip_timestamp > 0 && $api_key_model->is_temp_key_expired($skip_timestamp)) {
                        // Temp key expired - clear it and FORCE onboarding (no skip option)
                        FASTPIXEL_Debug::log('[UI] settings_page: temp key EXPIRED, forcing onboarding');
                        $functions->update_option('fastpixel_api_key', '');
                        $functions->update_option('fastpixel_skip_onboarding_timestamp', 0);
                        $show_onboarding = true;
                    } else {
                        FASTPIXEL_Debug::log('[UI] settings_page: temp key VALID (not expired or no timestamp yet), showing settings');
                    }
                    // If temp key is valid (or skip not yet set), show settings.
                } else {
                    FASTPIXEL_Debug::log('[UI] settings_page: decision branch -> normal API key exists, showing settings');
                }
                // If normal API key exists, show settings (don't set show_onboarding to true)
                
                // Show onboarding if needed
                // DEBUG
                FASTPIXEL_Debug::log('[UI] settings_page: final decision show_onboarding', $show_onboarding ? 'yes' : 'no');

                if ($show_onboarding) {
                    $this->onboarding_page();
                    return;
                }
            }

            $page_tabs = [
                'cache-status',
                'presets',
                [
                    'group'    => 'settings',
                    'label'    => esc_html__('Settings', 'fastpixel-website-accelerator'),
                    'icon'     => 'settings',
                    'children' => [
                        ['slug' => 'pages', 'icon' => 'page'],
                        ['slug' => 'css', 'icon' => 'css'],
                        'javascript',
                        'images',
                        'fonts',
                        'compatibility',
                        ['slug' => 'object-cache', 'icon' => 'object-cache'],
                        'integrations'
                    ]
                ],
                'diagnostics',
                //Disabled for now, TODO enable later 'statistics',
                'help_center'
            ];

          FASTPIXEL_Debug::log('Rendering FastPixel settings page');
            echo '<hr class="wp-header-end"><hr class="fastpixel-header-hr"><div class="wrap fastpixel-website-accelerator-wrap">';
            echo wp_kses($this->header('settings'), $this->allowed_tags);
            echo '<article class="fastpixel-settings" id="fastpixel-tabs"><menu><ul>';
            $tab_map = [];
            foreach ($this->tabs as $tab) {
                if ($tab->is_enabled()) {
                    $tab_map[$tab->get_slug()] = $tab;
                }
            }
            $menu_items = [];
            $allowed_slugs = [];
            foreach ($page_tabs as $tab_entry) {
                if (is_array($tab_entry) && isset($tab_entry['children'])) {
                    $children = [];
                    foreach ($tab_entry['children'] as $child_entry) {
                        $child_slug = is_array($child_entry) ? ($child_entry['slug'] ?? null) : $child_entry;
                        if (!$child_slug || !isset($tab_map[$child_slug])) {
                            continue;
                        }
                        $child_tab = $tab_map[$child_slug];
                        $children[] = [
                            'tab'  => $child_tab,
                            'icon' => is_array($child_entry) && isset($child_entry['icon']) ? $child_entry['icon'] : strtolower($child_tab->get_slug())
                        ];
                        $allowed_slugs[] = $child_slug;
                    }
                    if ($children) {
                        $menu_items[] = [
                            'type'     => 'group',
                            'label'    => $tab_entry['label'] ?? '',
                            'icon'     => $tab_entry['icon'] ?? 'settings',
                            'children' => $children,
                        ];
                    }
                    continue;
                }
                if (is_string($tab_entry) && isset($tab_map[$tab_entry])) {
                    $menu_items[] = [
                        'type' => 'tab',
                        'tab'  => $tab_map[$tab_entry],
                    ];
                    $allowed_slugs[] = $tab_entry;
                }
            }
            foreach ($menu_items as $menu_item) {
                if ($menu_item['type'] === 'group') {
                    echo '<li class="fastpixel-settings-parent"><button type="button" class="fastpixel-settings-toggle" aria-expanded="true"><i class="fastpixel-icon ' . esc_attr($menu_item['icon']) . '"></i>' . wp_kses_post($menu_item['label']) . '<span class="fastpixel-settings-caret" aria-hidden="true"></span></button></li>';
                    foreach ($menu_item['children'] as $settings_tab) {
                        $child_tab = $settings_tab['tab'];
                        $child_slug = $child_tab->get_slug();
                        $icon_slug = $settings_tab['icon'];
                        echo '<li class="fastpixel-settings-child" data-slug="' . esc_attr($child_slug) . '"><a class="fastpixel-tab" href="#' . esc_attr($child_slug) . '"><i class="fastpixel-icon ' . esc_attr($icon_slug) . '"></i>' . wp_kses_post($child_tab->get_name()) . '</a></li>';
                    }
                    continue;
                }
                $tab = $menu_item['tab'];
                $slug = $tab->get_slug();
                echo '<li data-slug="' . esc_attr($slug) . '"><a class="fastpixel-tab" href="#' . esc_attr($slug) . '"><i class="fastpixel-icon '. esc_attr(strtolower($slug)) .'"></i>' . wp_kses_post($tab->get_name()) . '</a></li>';
            }
            echo '</ul><div class="upgrade-banner" hidden><div class="robo-container"><div class="robo-from-banner"><img src="' . esc_url(FASTPIXEL_PLUGIN_URL . 'icons/upgrade-banner-robot.svg') . '" alt="" width="56" height="56" /></div><h2>' . esc_html__('Need More Speed?', 'fastpixel-website-accelerator') . '</h2></div><div class="banner-line-container"><span class="spbr-icon ok" aria-hidden="true"></span><p>' . esc_html__('Unlimited CDN Traffic', 'fastpixel-website-accelerator') . '</p></div><div class="banner-line-container"><span class="spbr-icon ok" aria-hidden="true"></span><p>' . esc_html__('More Pageviews', 'fastpixel-website-accelerator') . '</p></div><div class="banner-line-container"><span class="spbr-icon ok" aria-hidden="true"></span><p>' . esc_html__('More Websites', 'fastpixel-website-accelerator') . '</p></div><div class="banner-line-container"><span class="spbr-icon ok" aria-hidden="true"></span><p>' . esc_html__('Priority Caching Speed', 'fastpixel-website-accelerator') . '</p></div><div class="banner-upgrade-button"><button type="button" class="button button-primary" id="upgrade" onclick="window.open(\'' . esc_url(FASTPIXEL_Functions::utm_link('https://fastpixel.io/af/5E9CDPW78', 'sidebar_banner_main')) . '\', \'_blank\');"><i class="shortpixel-icon cart" aria-hidden="true"><svg width="14" height="13" viewBox="0 0 14 13" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M0.25 1.0625C0.25 0.757812 0.484375 0.5 0.8125 0.5H1.86719C2.38281 0.5 2.85156 0.804688 3.0625 1.25H12.6953C13.3047 1.25 13.75 1.83594 13.5859 2.44531L12.625 6.00781C12.4375 6.75781 11.7578 7.25 11.0078 7.25H4.23438L4.375 7.92969C4.42188 8.1875 4.65625 8.375 4.91406 8.375H11.6875C11.9922 8.375 12.25 8.63281 12.25 8.9375C12.25 9.26562 11.9922 9.5 11.6875 9.5H4.91406C4.11719 9.5 3.41406 8.9375 3.27344 8.14062L2.05469 1.78906C2.03125 1.69531 1.96094 1.625 1.86719 1.625H0.8125C0.484375 1.625 0.25 1.39062 0.25 1.0625ZM3.25 11.375C3.25 10.9766 3.46094 10.625 3.8125 10.4141C4.14062 10.2031 4.58594 10.2031 4.9375 10.4141C5.26562 10.625 5.5 10.9766 5.5 11.375C5.5 11.7969 5.26562 12.1484 4.9375 12.3594C4.58594 12.5703 4.14062 12.5703 3.8125 12.3594C3.46094 12.1484 3.25 11.7969 3.25 11.375ZM11.125 10.25C11.5234 10.25 11.875 10.4844 12.0859 10.8125C12.2969 11.1641 12.2969 11.6094 12.0859 11.9375C11.875 12.2891 11.5234 12.5 11.125 12.5C10.7031 12.5 10.3516 12.2891 10.1406 11.9375C9.92969 11.6094 9.92969 11.1641 10.1406 10.8125C10.3516 10.4844 10.7031 10.25 11.125 10.25Z" fill="white"/></svg></i>' . esc_html__('Upgrade Now', 'fastpixel-website-accelerator') . '</button></div></div>';
            echo '</menu><section class="wrapper">';
            $form_open = false;
            foreach ($this->tabs as $tab) {
                $tab_slug = $tab->get_slug();
                if (!in_array($tab_slug, $allowed_slugs, true) || !$tab->is_enabled()) {
                    continue;
                }
                if ($tab_slug !== 'cache-status' && !$form_open) {
                    echo '<form id="fastpixel-settings-form" name="fastpixel-settings-form" method="post">';
                    wp_nonce_field('fastpixel-settings', 'fastpixel-nonce', false);
                    echo '<input type="hidden" name="fastpixel-action" value="save_settings" />';
                    $form_open = true;
                }
                echo '<section id="' . esc_attr($tab_slug) . '" class="fastpixel-options-tab"><settinglist><h2>' . $tab->get_name() . '</h2>'; //phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                $tab->view();
                echo '</settinglist></section>';
            }
            if ($form_open) {
                echo '</form>';
            }
            echo '</section></article></div>';
        }


        /**
         * Renders the FastPixel onboarding page (API key entry / temp key
         * generation) by including inc/backend/views/onboarding.php.
         *
         * @return void Echoes HTML.
         */
        public function onboarding_page()
        {
           // temp key is created only when the user explicitly clicks "Remind me later" (in settings_page).
            $functions = FASTPIXEL_Functions::get_instance();
            $api_key   = $functions->get_option('fastpixel_api_key', '');
            FASTPIXEL_Debug::log('[UI] onboarding_page: api_key', $api_key ? '(set)' : '(empty)');

            echo '<hr class="wp-header-end"><hr class="fastpixel-header-hr"><div class="wrap fastpixel-website-accelerator-wrap">';
            echo wp_kses($this->header('settings'), $this->allowed_tags);
            echo '<article class="fastpixel-settings" id="fastpixel-onboarding">';
            wp_nonce_field('fastpixel-onboarding', 'fastpixel-nonce', false);
            include FASTPIXEL_PLUGIN_DIR . DIRECTORY_SEPARATOR . 'inc' . DIRECTORY_SEPARATOR . 'backend' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'onboarding.php';
            echo '</article></div>';
        }

        /**
         * On the plugins.php screen, enqueues the deactivation-feedback
         * popup script and its localized strings/options.
         *
         * @return void
         */
        public function deactivation_popup()
        {
            global $pagenow;
            if (strcmp($pagenow, 'plugins.php') == 0) {
                add_action('admin_enqueue_scripts', function () {
                    wp_enqueue_style('fastpixel-popup', FASTPIXEL_PLUGIN_URL . 'inc/backend/assets/backend.css', [], FASTPIXEL_VERSION);
                    wp_enqueue_script('fastpixel-popup', FASTPIXEL_PLUGIN_URL . 'inc/backend/assets/popup.js', ['jquery'], FASTPIXEL_VERSION, false);
                    wp_localize_script('fastpixel-popup', 'fastpixel_popup', [
                        'nonce'              => wp_create_nonce('fastpixel_deactivate_plugin'),
                        'icon_url'           => esc_url(FASTPIXEL_PLUGIN_URL . 'icons/FastPixel-Happy.svg'),
                        'deactivate_link_id' => "#fastpixel-deactivate-link",
                        'form_container'     => '#fastpixel-deactivate-form-container',
                        'options'            => [
                            'temporary' => [
                                'text'              => esc_html__('Temporary deactivation', 'fastpixel-website-accelerator'),
                                'display_textarea'  => true,
                                'textarea_text'     => esc_html__('Waiting you back! Anything we should know?', 'fastpixel-website-accelerator'),
                            ],
                            'not-fast-enough' => [
                                'text'             => esc_html__('Doesn\'t help with the speed', 'fastpixel-website-accelerator'),
                                'display_textarea' => true,
                                'textarea_text'    => esc_html__('Please specify', 'fastpixel-website-accelerator')
                            ],
                            'site-broken-after-optimization' => [
                                'text' => esc_html__('Breaks the website', 'fastpixel-website-accelerator'),
                                'display_textarea' => true,
                                'textarea_text' => esc_html__('If possible, please describe issue', 'fastpixel-website-accelerator')
                            ],
                            'incompatibility' => [
                                'text'             => esc_html__('Incompatible with a plugin or theme', 'fastpixel-website-accelerator'),
                                'display_textarea' => true,
                                'textarea_text'    => esc_html__('With what plugin or theme is it incompatible ?', 'fastpixel-website-accelerator')
                            ],
                            'better-plugin' => [
                                'text' =>esc_html__('Found a better plugin', 'fastpixel-website-accelerator'),
                                'display_textarea' => true,
                                'textarea_text'    => esc_html__('Can you mention it ?', 'fastpixel-website-accelerator')
                            ],
                            'features' => [
                                'text'             => esc_html__('Missing feature', 'fastpixel-website-accelerator'),
                                'display_textarea' => true,
                                'textarea_text'    => esc_html__('How could we improve ?', 'fastpixel-website-accelerator')
                            ],
                            'other' => [
                                'text'             => esc_html__('Other', 'fastpixel-website-accelerator'),
                                'display_textarea' => true,
                                'textarea_text'    => esc_html__('Please specify', 'fastpixel-website-accelerator')
                            ],
                        ],
                        'translations'   => [
                            'title'                     => esc_html__('Sorry to see you go', 'fastpixel-website-accelerator'),
                            'main_text'                 => esc_html__('Before you deactivate the plugin, would you quickly give us your reason for doing so?', 'fastpixel-website-accelerator'),
                            'submitting_form'           => esc_html__('Submitting form', 'fastpixel-website-accelerator'),
                            'send_anonymous'            => esc_html__('Send anonymous', 'fastpixel-website-accelerator'),
                            'delete_cached_files'       => esc_html__('Delete cached files', 'fastpixel-webisite-accelerator'),
                            'delete_options'            => esc_html__('Delete the FastPixel options', 'fastpixel-website-accelerator'),
                            'btn_deactivate'            => esc_html__('Deactivate', 'fastpixel-webisite-accelerator'),
                            'btn_submit_and_deactivate' => esc_html__('Submit and Deactivate', 'fastpixel-webisite-accelerator'),
                        ],
                    ]);
                    if (is_multisite()) {
                        wp_localize_script('fastpixel-popup', 'fastpixel_popup_deactivation_links', [
                            'deactivate_link' => wp_nonce_url(network_admin_url('plugins.php?action=deactivate&plugin=' . plugin_basename(FASTPIXEL_PLUGIN_FILE)), 'deactivate-plugin_' . plugin_basename(FASTPIXEL_PLUGIN_FILE)),
                        ]);
                    } else {
                        wp_localize_script('fastpixel-popup', 'fastpixel_popup_deactivation_links', [
                            'deactivate_link' => wp_nonce_url(admin_url('plugins.php?action=deactivate&plugin=' . plugin_basename(FASTPIXEL_PLUGIN_FILE)), 'deactivate-plugin_' . plugin_basename(FASTPIXEL_PLUGIN_FILE)),
                        ]);
                    }
                });
            }
        }

        /**
         * @return bool True if the current user has 'manage_options'.
         */
        protected function check_capabilities() {
            // check user capabilities
            if (!current_user_can('manage_options')) {
                return false;
            }
            return true;
        }


        /**
         * `plugin_action_links_*` filter: wraps the "Deactivate" link so the
         * deactivation-feedback popup can intercept the click.
         *
         * @param array $links Existing action links (indexed by slug).
         * @return array|void Modified links, or void when capability check fails.
         */
        public function filter_action_links($links) {
            if (!$this->check_capabilities()) {
                return;
            }
            if (isset($links['deactivate'])) {
                $deactivation_link = $links['deactivate'];
                // Insert an onClick action to allow form before deactivating
                $deactivation_link = str_replace('<a ',
                '<div class="fastpixel-deactivate-form-wrapper" id="fastpixel-deactivate-form-container"></div><a id="fastpixel-deactivate-link" ',
                $deactivation_link
                );
                $links['deactivate'] = $deactivation_link;
            }
            return $links;
        }

        /**
         * Adds "Purge This Page Cache" (and exclude/include toggle) nodes
         * to the admin bar on the frontend for the currently viewed object
         * (homepage, taxonomy, author, archive or single/page).
         *
         * @param \WP_Admin_Bar $wp_admin_bar Admin bar instance.
         * @return void
         */
        protected function admin_bar_purge_button($wp_admin_bar) {
            if (!is_admin() && function_exists('is_user_logged_in') && is_user_logged_in() && !empty($wp_admin_bar)) {
                $page_on_front = get_option('page_on_front');
                $args = [];
                if (!$page_on_front && is_home()) {
                    $args = ['id' => 'homepage', 'post_type' => 'homepage', 'url' => home_url('/')];
                    $link = admin_url('admin.php?page=' . FASTPIXEL_TEXTDOMAIN . '-settings&fastpixel-action=fastpixel_purge_single_cache&purge_id=homepage');
                } else if (is_tag() || is_tax() || is_category()) {
                    $tax = get_term(get_queried_object());
                    if (isset($tax->term_id) && !empty($tax->term_id)) {
                        $args = ['id' => $tax->term_id, 'post_type' => 'taxonomy', 'url' => get_term_link($tax->term_id)];
                        $link = admin_url('admin.php?page=' . FASTPIXEL_TEXTDOMAIN . '-settings&fastpixel-action=fastpixel_purge_single_cache&purge_id=' . $tax->term_id . '&purge_type=taxonomy');
                    }
                } else if (is_author()) {
                    $author = get_queried_object();
                    if (isset($author->ID) && !empty($author->ID)) {
                        $args = ['id' => $author->ID, 'post_type' => 'author', 'url' => get_author_posts_url($author->ID)];
                        $link = admin_url('admin.php?page=' . FASTPIXEL_TEXTDOMAIN . '-settings&fastpixel-action=fastpixel_purge_single_cache&purge_id=' . $author->ID . '&purge_type=author');
                    }
                } else if (is_archive()) {
                    $archive = get_queried_object();
                    if (isset($archive->name) && !empty($archive->name)) {
                        $args = ['id' => $archive->name, 'post_type' => 'archive', 'url' => get_post_type_archive_link($archive->name)];
                        $link = admin_url('admin.php?page=' . FASTPIXEL_TEXTDOMAIN . '-settings&fastpixel-action=fastpixel_purge_single_cache&purge_id=' . $archive->name . '&purge_type=archive');
                    }
                } else if (is_single() || is_page()) {
                    global $post;
                    if (isset($post->ID) && !empty($post->ID) && is_numeric($post->ID)) {
                        $args = ['id' => $post->ID, 'post_type' => $post->post_type, 'url' => get_permalink($post->ID)];
                        $link = admin_url('admin.php?page=' . FASTPIXEL_TEXTDOMAIN . '-settings&fastpixel-action=fastpixel_purge_single_cache&purge_id=' . $post->ID . '&purge_type=' . $post->post_type);
                    }
                }
                $excluded = apply_filters('fastpixel/admin_bar/purge_this_button_exclude', false, $args);
                if (isset($link) && !empty($link)) {
                    $href = esc_url(wp_nonce_url($link, 'fastpixel_purge_cache', 'fastpixel_cache_nonce')) . '#cache-status';
                    $title = esc_html__('Purge This Page Cache', 'fastpixel-website-accelerator');
                    if ($excluded) {
                        $href = '#';
                        $title = esc_html__('Purge This Page Cache (Excluded)', 'fastpixel-website-accelerator');
                    }
                    $wp_admin_bar->add_node([
                        'id'     => 'fastpixel-top-' . FASTPIXEL_TEXTDOMAIN . '-purge-current-cache',
                        'parent' => 'fastpixel-top-' . FASTPIXEL_TEXTDOMAIN . '-menu',
                        'href'   => $href,
                        'title'  => $title,
                        'meta' => [
                            'class'  => $excluded ? 'fastpixel-excluded' : ''
                        ]
                    ]);
                    if (!empty($args['url'])) {
                        $toggle = $excluded ? 'include' : 'exclude';
                        $toggle_title = $excluded ? esc_html__('Remove Exclusion', 'fastpixel-website-accelerator') : esc_html__('Exclude This Page', 'fastpixel-website-accelerator');
                        $toggle_link = add_query_arg([
                            'action'      => 'fastpixel_admin_toggle_exclusion',
                            'current_url' => $args['url'],
                            'toggle'      => $toggle,
                            'redirect_to' => $args['url']
                        ], admin_url('admin-post.php'));
                        $toggle_link = wp_nonce_url($toggle_link, 'cache_status_nonce', 'nonce');
                        $wp_admin_bar->add_node([
                            'id'     => 'fastpixel-top-' . FASTPIXEL_TEXTDOMAIN . '-toggle-exclusion',
                            'parent' => 'fastpixel-top-' . FASTPIXEL_TEXTDOMAIN . '-menu',
                            'href'   => esc_url($toggle_link),
                            'title'  => $toggle_title,
                            'meta'   => [
                                'class' => $excluded ? 'fastpixel-excluded' : ''
                            ]
                        ]);
                    }
                }
            }
        }
    }
}
