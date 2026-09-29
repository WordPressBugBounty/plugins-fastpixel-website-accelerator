<?php
/**
 * Single-site backend UI controller.
 *
 * Registers the FastPixel admin menu entries and admin-bar node for a
 * non-multisite WordPress install. Instantiated by inc/backend/controllers/ui.php
 * on the `init` action when is_multisite() is false.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

if (!class_exists('FASTPIXEL\FASTPIXEL_UI_Single')) {
    /**
     * Admin-menu and admin-bar wiring for single-site installs.
     *
     * Extends the abstract FASTPIXEL_UI base and hooks:
     *  - `admin_bar_menu` (priority 90) — top-bar FastPixel node with settings
     *    and Purge All Cache links (plus an optional single-purge button
     *    injected by the parent's admin_bar_purge_button()).
     *  - `admin_menu` — adds the top-level FastPixel menu and Dashboard submenu.
     *
     * If the FASTPIXEL_LEFT_MENU_PURGE constant is defined and truthy, an
     * additional "Purge All Cache" submenu link (nonced) is added.
     */
    class FASTPIXEL_UI_Single extends FASTPIXEL_UI
    {

        /**
         * Register the admin-menu and admin-bar hooks.
         */
        public function __construct()
        {
            parent::__construct();
            add_action('admin_bar_menu', [$this, 'admin_bar'], 90);
            add_action('admin_menu', [$this, 'admin_menu']);
        }

        /**
         * Register the FastPixel top-level admin menu and its Dashboard submenu.
         *
         * When FASTPIXEL_LEFT_MENU_PURGE is defined and truthy, also adds a
         * nonced Purge All Cache submenu link.
         *
         * @return void
         */
        public function admin_menu()
        {
            if (!$this->check_capabilities()) {
                return;
            }
            add_menu_page(FASTPIXEL_NAME, FASTPIXEL_NAME, 'manage_options', FASTPIXEL_TEXTDOMAIN . '-settings', [$this, 'settings_page'], ($this->icon_url ? $this->icon_url : ''), 99);
            add_submenu_page(FASTPIXEL_TEXTDOMAIN . '-settings', esc_html__('Dashboard', 'fastpixel-website-accelerator'), esc_html__('Dashboard', 'fastpixel-website-accelerator'), 'manage_options', FASTPIXEL_TEXTDOMAIN . '-settings', [$this, 'settings_page'], 1);
            //we can display purge all button in left menu if client needs it and define it in wp-config
            if (defined('FASTPIXEL_LEFT_MENU_PURGE') && FASTPIXEL_LEFT_MENU_PURGE) {
                add_submenu_page(FASTPIXEL_TEXTDOMAIN . '-settings', esc_html__('Purge All Cache', 'fastpixel-website-accelerator'), esc_html__('Purge All Cache', 'fastpixel-website-accelerator'), 'manage_options', esc_url(wp_nonce_url(admin_url('admin.php?page=' . FASTPIXEL_TEXTDOMAIN . '-settings&fastpixel-action=fastpixel_purge_cache'), 'fastpixel_purge_cache', 'fastpixel_cache_nonce')), null, 3);
            }
        }

        /**
         * Render the FastPixel node (and children) in the WordPress admin bar.
         *
         * Adds the parent brand node, a Settings link, an optional single-item
         * purge button (via admin_bar_purge_button() inherited from the parent),
         * and a nonced Purge All Cache link.
         *
         * @return void
         */
        public function admin_bar()
        {
            if (!$this->check_capabilities()) {
                return;
            }
            global $wp_admin_bar;
            $wp_admin_bar->add_menu([
                'id'    => 'fastpixel-top-' . FASTPIXEL_TEXTDOMAIN . '-menu',
                'href'  => esc_url(admin_url('admin.php?page=' . FASTPIXEL_TEXTDOMAIN . '-settings')),
                'title' => ($this->get_icon() ? $this->get_icon() : '') . '<span class="fastpixel-text">' . esc_html__('FastPixel Cache', 'fastpixel-website-accelerator') . '</span>',
                'meta'  => ['title' => esc_html__('FastPixel Cache', 'fastpixel-website-accelerator')],
            ]);
            $wp_admin_bar->add_node([
                'id'     => 'fastpixel-top-' . FASTPIXEL_TEXTDOMAIN . '-settings',
                'parent' => 'fastpixel-top-' . FASTPIXEL_TEXTDOMAIN . '-menu',
                'href'   => esc_url(admin_url('admin.php?page=' . FASTPIXEL_TEXTDOMAIN . '-settings')),
                'title'  => esc_html__('Settings', 'fastpixel-website-accelerator'),
            ]);
            $this->admin_bar_purge_button($wp_admin_bar); //there can be button for purge single post/page/taxonomy/author/archive
            $wp_admin_bar->add_node([
                'id'     => 'fastpixel-top-' . FASTPIXEL_TEXTDOMAIN . '-purge-cache',
                'parent' => 'fastpixel-top-' . FASTPIXEL_TEXTDOMAIN . '-menu',
                'href'   => esc_url(wp_nonce_url(admin_url('admin.php?page=' . FASTPIXEL_TEXTDOMAIN . '-settings&fastpixel-action=fastpixel_purge_cache'), 'fastpixel_purge_cache', 'fastpixel_cache_nonce')) . '#cache-status',
                'title'  => esc_html__('Purge All Cache', 'fastpixel-website-accelerator'),
            ]);
        }
    }
}
