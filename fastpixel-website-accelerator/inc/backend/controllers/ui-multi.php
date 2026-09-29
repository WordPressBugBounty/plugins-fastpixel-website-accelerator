<?php
/**
 * Multisite backend UI controller.
 *
 * Registers the FastPixel admin menu, network-admin menu, and admin-bar
 * node for a multisite WordPress install. Instantiated by
 * inc/backend/controllers/ui.php on the `init` action when is_multisite() is true.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

if (!class_exists('FASTPIXEL\FASTPIXEL_UI_Multi')) {
    /**
     * Admin-menu and admin-bar wiring for multisite installs.
     *
     * Extends the abstract FASTPIXEL_UI base. Uses the inherited
     * self::$instance property to expose a singleton via get_instance().
     * Hooks:
     *  - `admin_bar_menu` (priority 90) — top-bar FastPixel node.
     *  - `admin_menu` — per-site admin menu.
     *  - `network_admin_menu` — network admin menu (requires manage_network).
     */
    class FASTPIXEL_UI_Multi extends FASTPIXEL_UI
    {
        /**
         * Wire admin-menu, network-admin-menu, and admin-bar hooks and record
         * the singleton instance on the inherited $instance property.
         */
        public function __construct()
        {
            parent::__construct();
            self::$instance = $this;
            add_action('admin_bar_menu', [$this, 'admin_bar'], 90);
            add_action('admin_menu', [$this, 'admin_menu']);
            add_action('network_admin_menu', [$this, 'network_admin_menu']);
        }

        /**
         * Return the multisite UI singleton, creating it on first access.
         *
         * @return FASTPIXEL_UI_Multi
         */
        public static function get_instance()
        {
            if (empty(self::$instance)) {
                self::$instance = new FASTPIXEL_UI_Multi();
            }
            return self::$instance;
        }

        /**
         * Register the per-site FastPixel top-level menu and Dashboard submenu.
         *
         * When FASTPIXEL_LEFT_MENU_PURGE is defined and truthy, also adds a
         * nonced Purge All Cache submenu link.
         *
         * @return void
         */
        public function admin_menu()
        {
            add_menu_page(FASTPIXEL_NAME, FASTPIXEL_NAME, 'manage_options', FASTPIXEL_TEXTDOMAIN . '-settings', [$this, 'settings_page'], ($this->icon_url ? $this->icon_url : ''), 99);
            add_submenu_page(FASTPIXEL_TEXTDOMAIN . '-settings', esc_html__('Dashboard', 'fastpixel-website-accelerator'), esc_html__('Dashboard', 'fastpixel-website-accelerator'), 'manage_options', FASTPIXEL_TEXTDOMAIN . '-settings', [$this, 'settings_page'], 1);

            //we can display purge all button in left menu if client needs it and define it in wp-config
            if (defined('FASTPIXEL_LEFT_MENU_PURGE') && FASTPIXEL_LEFT_MENU_PURGE) {
                add_submenu_page(FASTPIXEL_TEXTDOMAIN . '-settings', esc_html__('Purge All Cache', 'fastpixel-website-accelerator'), esc_html__('Purge All Cache', 'fastpixel-website-accelerator'), 'manage_options', esc_url(wp_nonce_url(admin_url('admin.php?page=' . FASTPIXEL_TEXTDOMAIN . '-settings&fastpixel-action=fastpixel_purge_cache'), 'fastpixel_purge_cache', 'fastpixel_cache_nonce')), null, 2);
            }
        }

        /**
         * Register the Network Admin FastPixel top-level menu.
         *
         * Requires the manage_network capability.
         *
         * @return void
         */
        public function network_admin_menu()
        {
            add_menu_page(FASTPIXEL_NAME, FASTPIXEL_NAME, 'manage_network', FASTPIXEL_TEXTDOMAIN . '-settings', [$this, 'settings_page'], ($this->icon_url ? $this->icon_url : null), 99);
        }

        /**
         * Render the FastPixel node (and children) in the WordPress admin bar
         * for multisite. Adds the brand node, an optional Settings link (only
         * for users with manage_network when not on the network admin), the
         * inherited single-item purge button, and a nonced Purge All Cache link.
         *
         * @return void
         */
        public function admin_bar()
        {
            if (!$this->check_capabilities()) {
                return;
            }
            global $wp_admin_bar;
            $wp_admin_bar->add_node([
                'id'    => 'fastpixel-top-' . FASTPIXEL_TEXTDOMAIN . '-menu',
                'href'  => esc_url(admin_url('admin.php?page=' . FASTPIXEL_TEXTDOMAIN . '-settings')),
                'title' => ($this->get_icon() ? $this->get_icon() : '') . '<span class="fastpixel-text">' . esc_html__('FastPixel Cache', 'fastpixel-website-accelerator') . '</span>',
                'meta'  => ['title' => esc_html__('FastPixel Cache', 'fastpixel-website-accelerator')]
            ]);
            //we can add status link when not in network admin
            /* - deactivated by AI version TODO check
            if (!is_network_admin() && $this->check_network_capabilities()) {
                $wp_admin_bar->add_node([
                    'id'     => 'fastpixel-top-' . FASTPIXEL_TEXTDOMAIN . '-status',
                    'parent' => 'fastpixel-top-' . FASTPIXEL_TEXTDOMAIN . '-menu',
                    'href'   => esc_url(admin_url('admin.php?page=' . FASTPIXEL_TEXTDOMAIN)),
                    'title'  => esc_html__('Cache Status', 'fastpixel-website-accelerator'),
                ]);
            }
            */
            if ($this->check_network_capabilities()) {
                $wp_admin_bar->add_node([
                    'id'     => 'fastpixel-top-' . FASTPIXEL_TEXTDOMAIN . '-settings',
                    'parent' => 'fastpixel-top-' . FASTPIXEL_TEXTDOMAIN . '-menu',
                    'href'   => esc_url(network_admin_url('admin.php?page=' . FASTPIXEL_TEXTDOMAIN . '-settings')),
                    'title'  => esc_html__('Settings', 'fastpixel-website-accelerator'),
                ]);
            }
            $this->admin_bar_purge_button($wp_admin_bar); //there can be button for purge single post/page/taxonomy/author/archive
            $wp_admin_bar->add_node([
                'id'     => 'fastpixel-top-' . FASTPIXEL_TEXTDOMAIN . '-purge-cache',
                'parent' => 'fastpixel-top-' . FASTPIXEL_TEXTDOMAIN . '-menu',
                'href'   => esc_url(wp_nonce_url(admin_url('admin.php?page=' . FASTPIXEL_TEXTDOMAIN . '-settings&amp;fastpixel-action=fastpixel_purge_cache'), 'fastpixel_purge_cache', 'fastpixel_cache_nonce')) . '#cache-status',
                'title'  => esc_html__('Purge All Cache', 'fastpixel-website-accelerator'),
            ]);
        }

        /**
         * Whether the current user can manage the network.
         *
         * @return bool True when the user has manage_network.
         */
        protected function check_network_capabilities()
        {
            // check user capabilities
            if (!current_user_can('manage_network')) {
                return false;
            }
            return true;
        }
    }
}
