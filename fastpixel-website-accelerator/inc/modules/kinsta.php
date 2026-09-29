<?php
/**
 * Kinsta hosting integration module.
 *
 * Kinsta ships the mu-plugin Kinsta\KMP which manages full-page and CDN cache at the
 * server level and exposes a global $kinsta_muplugin object. This module coordinates
 * FastPixel with Kinsta's cache by:
 *  - appending a nocache query parameter to every URL FastPixel is about to fetch
 *    (so Kinsta serves fresh HTML into the FastPixel cache);
 *  - forwarding FastPixel per-URL saves to Kinsta's own purge API;
 *  - suppressing FastPixel's default purge-all HTTP request and delegating to
 *    Kinsta's purge_complete_site_cache();
 *  - hiding Kinsta's own admin-bar cache menu and re-labelling FastPixel's purge
 *    button so the site owner sees a single "Purge Kinsta and FastPixel Cache" entry
 *    plus a dedicated Kinsta site-cache link.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Module_Kinsta')) {
    /**
     * FastPixel module integrating with the Kinsta\KMP mu-plugin.
     *
     * Extends FASTPIXEL_Module and is self-instantiated at the bottom of the file.
     * Detection is via class Kinsta\KMP plus the $kinsta_muplugin global. Most hooks
     * are only registered when $this->enabled; the config-sync hook runs regardless.
     *
     * Hooks registered when enabled:
     *  - filter fastpixel_cache_url_before_request -> add_nocache_to_url()
     *  - filter fastpixel/purge_all/do_request    -> returns false (suppresses default request)
     *  - action fastpixel/purge_all               -> purge_all()
     *  - action admin_bar_menu (priority 101)     -> update_admin_bar_menu()
     *  - action fastpixel/init/early              -> early_init()
     *  - action rest_api_init                     -> api_init()
     * Always: action fastpixel/settings/config/save -> save_fastpixel_config().
     */
    class FASTPIXEL_Module_Kinsta extends FASTPIXEL_Module
    {

        /**
         * Forwards to FASTPIXEL_Module::__construct(), which sets $enabled and runs init().
         */
        public function __construct() {
            parent::__construct();
        }

        /**
         * Runs on the fastpixel/init/early action. Adds the nocache query-var filter
         * and the URL exclusion filter that hides Kinsta's clear-cache-all endpoint
         * from FastPixel's crawler.
         *
         * @return void
         */
        public function early_init() {
            add_filter('fastpixel_cache_url_before_request', [$this, 'add_nocache_to_url'], 10, 1);
            add_filter('fastpixel_exclude_url', [$this, 'blacklisted_urls'], 10, 1);
        }

        /**
         * Registers config-sync unconditionally, then Kinsta-facing hooks when enabled.
         *
         * @return void
         */
        public function init() {
            add_action('fastpixel/settings/config/save', [$this, 'save_fastpixel_config'], 10, 1);

            //early init and api init only if module is enabled        
            if ($this->enabled) {
                add_filter('fastpixel_cache_url_before_request', [$this, 'add_nocache_to_url'], 10, 1);
                add_filter('fastpixel/purge_all/do_request', function ($request) { return false; }, 10, 1);
                add_action('fastpixel/purge_all', [$this, 'purge_all'], 10);
                add_action('admin_bar_menu', [$this, 'update_admin_bar_menu'], 101);

                add_action('fastpixel/init/early', [$this, 'early_init'], 10);
                add_action('rest_api_init', [$this, 'api_init'], 10);
            }
        }

        /**
         * Runs on rest_api_init. Re-registers the nocache URL filter and hooks the
         * per-URL cache-saved event to Kinsta's purge API.
         *
         * @return void
         */
        public function api_init() {
            add_filter('fastpixel_cache_url_before_request', [$this, 'add_nocache_to_url'], 10, 1);
            add_action('fastpixel/cachefiles/saved', [$this, 'reset_page_cache'], 10, 1);
        }

        /**
         * Forwards a per-URL FastPixel cache save to Kinsta's purge API.
         *
         * If the URL maps to a post, calls the Kinsta purge routine by post id;
         * otherwise sends a manual purge request against the immediate_path endpoint
         * with the scheme-stripped URL, choosing between single|home_page and
         * group|singular_post depending on whether the URL is the site home.
         *
         * @param string|false $cached_url Absolute URL FastPixel has just cached.
         * @return void
         */
        public function reset_page_cache($cached_url = false) {
            if (!$cached_url) {
                return;
            }
            global $kinsta_muplugin;
            if (empty($kinsta_muplugin) || !is_object($kinsta_muplugin) || get_class($kinsta_muplugin) != 'Kinsta\KMP') {
                return;
            }
            $post_id = url_to_postid($cached_url);
            if ($post_id > 0) {
                $kinsta_muplugin->kinsta_cache_purge->initiate_purge($post_id);
            } else {
                $input_url = new FASTPIXEL_Url($cached_url);
                $home_url  = new FASTPIXEL_Url(home_url());
                $reset_url = preg_replace('/https?:\/\//i', '', $input_url->get_url());
                if ($input_url->get_url() == $home_url->get_url()) {
                    $kinsta_muplugin->kinsta_cache_purge->send_cache_purge_request($kinsta_muplugin->kinsta_cache->config['immediate_path'], ['single|home_page' => $reset_url]);
                } else {
                    $kinsta_muplugin->kinsta_cache_purge->send_cache_purge_request($kinsta_muplugin->kinsta_cache->config['immediate_path'], ['group|singular_post' => $reset_url]);
                }
            }
        }

        /**
         * Keeps fastpixel_enabled_modules in sync with the presence of Kinsta\KMP.
         *
         * When the config is saved and Kinsta is loaded, this module's FQCN is added
         * to the enabled list; otherwise it is removed.
         *
         * @param FASTPIXEL_Config_Model $config_instance Config model passed by the hook.
         * @return void
         */
        public function save_fastpixel_config($config_instance) {
            $class_name = get_class($this);
            $enabled = $config_instance->get_option('fastpixel_enabled_modules');
            if (class_exists('Kinsta\KMP') && !empty($config_instance)) {
                if (!in_array($class_name, $enabled)) {
                    $enabled[] = $class_name;
                }
            } else {
                if (in_array($class_name, $enabled)) {
                    $key = array_search($class_name, $enabled);
                    unset($enabled[$key]);
                }
            }
            $config_instance->set_option('fastpixel_enabled_modules', $enabled);
        }

        /**
         * Appends Kinsta's nocache query parameter so its edge/page cache is bypassed
         * for FastPixel's cache-warming request.
         *
         * @param string $input_url URL to rewrite.
         * @return string|void Rewritten URL, or void when the input is empty.
         */
        public function add_nocache_to_url($input_url) {
            if (empty($input_url)) {
                return;
            }
            $url = new FASTPIXEL_Url($input_url);
            $url->add_query_param('nocache');
            return $url->get_url();
        }

        /**
         * Delegates FastPixel's purge_all action to Kinsta's site-wide cache purge.
         *
         * @return void
         */
        public function purge_all()
        {
            global $kinsta_muplugin;
            if (empty($kinsta_muplugin) || !is_object($kinsta_muplugin) || get_class($kinsta_muplugin) != 'Kinsta\KMP') {
                return;
            }
            $kinsta_muplugin->kinsta_cache_purge->purge_complete_site_cache();
        }

        /**
         * Prevents FastPixel from crawling Kinsta's clear-cache endpoint.
         *
         * @param string[] $urls Existing URL substrings excluded from FastPixel caching.
         * @return string[] Same list with the Kinsta endpoint appended.
         */
        public function blacklisted_urls($urls) {
            $urls[] = '/kinsta-clear-cache-all';
            return $urls;
        }

        /**
         * Rewrites the WordPress admin bar so a single FastPixel entry drives both caches.
         *
         * Removes Kinsta's own kinsta-cache and kinsta-cache-full-page nodes, clones
         * FastPixel's purge-cache node with a "Purge Kinsta and FastPixel Cache" label,
         * and adds a child node linking to Kinsta's clear-site-cache admin URL.
         *
         * @return void
         */
        public function update_admin_bar_menu() {
            global $wp_admin_bar;
            $wp_admin_bar->remove_node('kinsta-cache');
            $wp_admin_bar->remove_node('kinsta-cache-full-page');
            //getting menu node and remove it
            $cache_node_id = 'fastpixel-top-' . FASTPIXEL_TEXTDOMAIN . '-purge-cache';
            $cache_node = $wp_admin_bar->get_node($cache_node_id);
            $wp_admin_bar->remove_node($cache_node_id);
            //replacing cache button text and adding new node
            if (is_object($cache_node)) {
                $cache_vars = get_object_vars($cache_node);
                $cache_vars['id'] = 'fastpixel-top-' . FASTPIXEL_TEXTDOMAIN . '-purge-cache';
                $cache_vars['title'] = esc_html__('Purge Kinsta and FastPixel Cache', 'fastpixel-website-accelerator');
                $wp_admin_bar->add_node($cache_vars);
            }
            //adding kinsta clear site cache into fastpixel menu
            $clear_kinsta_cache_vars = [
                'id'     => 'fastpixel-kinsta-cache-full-page',
                'parent' => 'fastpixel-top-' . FASTPIXEL_TEXTDOMAIN . '-menu',
                'href'   => esc_url(wp_nonce_url(admin_url('admin.php?page=kinsta-tools&clear-cache=kinsta-clear-site-cache' ), 'kinsta-clear-cache-admin-bar', 'kinsta_nonce')),
                'title'  => esc_html__('Purge Kinsta Site Cache', 'fastpixel-website-accelerator'),
            ];
            $wp_admin_bar->add_node($clear_kinsta_cache_vars);
        }
    }
    new FASTPIXEL_Module_Kinsta();
}
