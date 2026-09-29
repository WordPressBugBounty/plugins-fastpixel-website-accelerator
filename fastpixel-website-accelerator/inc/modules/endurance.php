<?php
/**
 * Endurance Page Cache (Bluehost/EIG hosts) integration module.
 *
 * Bluehost / Endurance-managed hosting ships the mu-plugin "Endurance Page Cache" that
 * layers its own page cache above WordPress. When FastPixel warms or purges a URL we
 * must (a) cooperate with EPC's per-URL purge so it does not serve stale HTML, and
 * (b) inject an epc_nocache query parameter into cache-warming requests so EPC skips
 * caching FastPixel's own back-end requests. This module also mirrors its own enabled
 * state into fastpixel_enabled_modules whenever the config is saved and EPC is present.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

use Endurance_Page_Cache;
defined('ABSPATH') || exit;


if (!class_exists('FASTPIXEL\FASTPIXEL_Module_Endurance')) {
    /**
     * FastPixel module integrating with the Endurance_Page_Cache mu-plugin.
     *
     * Extends FASTPIXEL_Module and is self-instantiated at the bottom of the file
     * (init() runs via the parent constructor at require time).
     *
     * Detection: class_exists('Endurance_Page_Cache') on every callback that
     * touches EPC. The module hooks unconditionally into
     * fastpixel/settings/config/save so the enabled-modules list stays in sync,
     * but only registers the EPC-facing filters/actions when $this->enabled.
     *
     * Hooks registered:
     *  - action fastpixel/settings/config/save   -> save_fastpixel_config()
     *  - action fastpixel/cachefiles/saved       -> reset_page_cache() (enabled only)
     *  - filter epc_exempt_uri_contains          -> add_exempt_param() (enabled only)
     *  - filter fastpixel_cache_url_before_request -> add_nocache_to_url() (enabled only)
     */
    class FASTPIXEL_Module_Endurance extends FASTPIXEL_Module
    {

        /**
         * Forwards to FASTPIXEL_Module::__construct(), which sets $enabled and runs init().
         */
        public function __construct() {
            parent::__construct();
        }

        /**
         * Registers the config-sync hook always, and the EPC-facing hooks only when enabled.
         *
         * @return void
         */
        public function init() {
            add_action('fastpixel/settings/config/save', [$this, 'save_fastpixel_config'], 10, 1);
            //early init and api init only if module is enabled        
            if ($this->enabled) {
                $this->api_init();
                $this->early_init();
            }
        }

        /**
         * Registers the post-cache-save listener that mirrors FastPixel writes into EPC.
         *
         * @return void
         */
        public function api_init() {
            add_action('fastpixel/cachefiles/saved', [$this, 'reset_page_cache'], 10, 1);
        }

        /**
         * Registers filters that (a) mark the epc_nocache query var as EPC-exempt and
         * (b) append that query var to every URL FastPixel is about to fetch, so EPC
         * bypasses caching FastPixel's cache-warming requests.
         *
         * @return void
         */
        public function early_init() {
            add_filter('epc_exempt_uri_contains', [$this, 'add_exempt_param'], 11, 1);
            add_filter('fastpixel_cache_url_before_request', [$this, 'add_nocache_to_url'], 10, 1);
        }

        /**
         * Tells Endurance Page Cache to purge its own copy of a URL that FastPixel
         * has just (re)cached.
         *
         * Resolves the URL to a post ID; when a post is matched or when the URL is
         * the site home, EPC's purge_request() is called with the permalink/home URL.
         *
         * @param string|false $cached_url Absolute URL FastPixel just cached, or false.
         * @return void
         */
        public function reset_page_cache($cached_url = false) {
            if (!$cached_url || !class_exists('Endurance_Page_Cache')) {
                return;
            }
            $epc = new Endurance_Page_Cache();
            // Purge post if post_id is matched by URL
            $post_id = url_to_postid($cached_url);
            if ($post_id) {
                $permalink = get_permalink($post_id);
                $epc->purge_request($permalink);
            } else 
            // Purge post if it is homepage and post_id wasn't matched
            if (rtrim($cached_url, '/') == rtrim(home_url(), '/')) {
                $epc->purge_request(home_url());
            }
        }

        /**
         * Triggers a full EPC purge. Not wired to any hook in init(); callable directly
         * or from external code that instantiates this module.
         *
         * @return void
         */
        public function purge_all()
        {
            if (!class_exists('Endurance_Page_Cache')) {
                return;
            }
            $epc = new Endurance_Page_Cache();
            $epc->purge_all();
        }

        /**
         * Keeps fastpixel_enabled_modules in sync with the presence of EPC.
         *
         * When the config is saved and Endurance_Page_Cache is loaded, this module's
         * FQCN is added to the enabled list; otherwise it is removed.
         *
         * @param FASTPIXEL_Config_Model $config_instance Config model passed by the hook.
         * @return void
         */
        public function save_fastpixel_config($config_instance) {
            $class_name = get_class($this);
            $enabled = $config_instance->get_option('fastpixel_enabled_modules');
            if (class_exists('Endurance_Page_Cache')) {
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
         * Appends the epc_nocache query parameter so EPC ignores the request.
         *
         * @param string $input_url URL to rewrite.
         * @return string|void Rewritten URL, or void when the input is empty.
         */
        public function add_nocache_to_url($input_url) {
            if (empty($input_url)) {
                return;
            }
            $url = new FASTPIXEL_Url($input_url);
            $url->add_query_param('epc_nocache');
            return $url->get_url();
        }

        /**
         * Registers epc_nocache in EPC's list of URI substrings that skip the cache.
         *
         * @param string[] $input Existing EPC exempt-uri substrings.
         * @return string[] Same list with epc_nocache appended.
         */
        public function add_exempt_param($input)
        {
            $input[] = 'epc_nocache';
            return $input;
        }
    }
    new FASTPIXEL_Module_Endurance();
}
