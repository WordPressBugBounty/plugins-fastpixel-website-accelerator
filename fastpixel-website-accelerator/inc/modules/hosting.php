<?php
/**
 * Hosting platform page-cache sync module (15+ managed hosts + LiteSpeed).
 *
 * Loaded by FASTPIXEL_Cache::load_modules() (so it also exists inside the
 * advanced-cache.php drop-in context) and self-instantiated at the bottom of
 * the file. Unlike the Kinsta / Endurance modules it does NOT look at
 * fastpixel_enabled_modules: hooks are always registered and every purge
 * implementation is guarded on the platform's own API being present.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Module_Hosting')) {
    /**
     * Keeps the hosting platform's own page cache in sync with FastPixel.
     *
     * Many managed WordPress hosts run a server side cache (varnish, nginx, litespeed)
     * in front of the site. When FastPixel refreshes a page, the copy stored by the host
     * keeps being served until it expires, so visitors may still receive the outdated page.
     * This module detects the hosting platform at purge time and asks it to drop its copy:
     *  - on full cache purge ("fastpixel/purge_all")
     *  - when a new optimized page is saved ("fastpixel/cachefiles/saved")
     *
     * Detection is automatic, no settings are required. All purge calls are wrapped in
     * guards so a changed or missing platform interface can never break the site:
     * the worst case is the host cache expiring on its own, same as without this module.
     */
    class FASTPIXEL_Module_Hosting extends FASTPIXEL_Module
    {
        /** @var bool Logs detection + purge requests through FASTPIXEL_Debug when true (hardcoded off). */
        protected $debug = false;
        /** @var string|false|null Detected platform slug; null = not checked yet, false = no known platform. */
        protected $platform = null; //null = not checked yet, false = no known platform

        /**
         * Delegates to FASTPIXEL_Module::__construct(), which resolves $enabled
         * (unused by this module) and calls init() immediately.
         */
        public function __construct() {
            parent::__construct();
        }

        /**
         * Registers the two purge listeners. No platform detection happens here.
         *
         *  - `fastpixel/purge_all`          -> purge_platform_cache_all()
         *  - `fastpixel/cachefiles/saved`   -> purge_platform_cache_url() (1 arg: the saved URL,
         *                                      fired from the REST postback in rest-api.php)
         *
         * Note: `fastpixel/purge_all` is fired by FASTPIXEL_Backend_Cache::purge_all(), which is
         * also reached through purge_all_with_message_no_request() on menu / widget / customizer /
         * plugin (de)activation / theme switch events, so every one of those also purges the host cache.
         *
         * @return void
         */
        public function init() {
            //hooks are registered unconditionally, platform detection runs lazily on first purge,
            //this way frontend requests don't pay any detection cost
            add_action('fastpixel/purge_all', [$this, 'purge_platform_cache_all'], 10);
            add_action('fastpixel/cachefiles/saved', [$this, 'purge_platform_cache_url'], 10, 1);
        }

        /*
         * Platform detection
         */

        /**
         * Lazily detects the managed hosting platform and memoizes the result in $platform.
         *
         * First match wins, in this order (signal in brackets):
         *  wpengine (env IS_WPE / WPENGINE_ACCOUNT), spinupwp (env SPINUPWP_SITE),
         *  wpmudev ($_SERVER WPMUDEV_HOSTED), pantheon ($_ENV PANTHEON_ENVIRONMENT),
         *  gridpane (const RT_WP_NGINX_HELPER_CACHE_METHOD), godaddy (class \WPaaS\Plugin),
         *  pagely (class \PagelyCachePurge or $_SERVER HTTP_X_PAGELY_SSL),
         *  rocketnet (const ROCKET_SITE_ID or hostname contains onrocket.com),
         *  savvii ($_SERVER WARPDRIVE_API), cloudways ($_SERVER cw_allowed_ip or __FILE__ under /home/*cloudways*),
         *  vimexx (hostname contains zxcs or $_SERVER HTTP_X_ZXCS_VHOST), dreamhost (hostname starts with dp-),
         *  raidboxes (hostname starts with box- AND ABSPATH/rb-plugins exists),
         *  wpx (hostname ends with wpx.net / wpxhosting.com),
         *  siteground (hostname contains siteground or wp-config.php carries the SiteGround marker).
         *
         * Because the result is memoized, detection signals that change after the first purge in
         * the same request are ignored (tests reset $platform via Reflection).
         *
         * @return string|false Platform slug, or false when no known platform matched.
         */
        protected function get_platform() {
            if ($this->platform !== null) {
                return $this->platform;
            }
            $this->platform = false;
            $hostname = (string) gethostname();
            if (getenv('IS_WPE') || getenv('WPENGINE_ACCOUNT')) {
                $this->platform = 'wpengine';
            } elseif (getenv('SPINUPWP_SITE')) {
                $this->platform = 'spinupwp';
            } elseif (isset($_SERVER['WPMUDEV_HOSTED'])) {
                $this->platform = 'wpmudev';
            } elseif (isset($_ENV['PANTHEON_ENVIRONMENT'])) {
                $this->platform = 'pantheon';
            } elseif (defined('RT_WP_NGINX_HELPER_CACHE_METHOD')) {
                //the platform hardcodes the nginx helper cache settings in wp-config.php
                $this->platform = 'gridpane';
            } elseif (class_exists('\WPaaS\Plugin')) {
                $this->platform = 'godaddy';
            } elseif (class_exists('\PagelyCachePurge') || isset($_SERVER['HTTP_X_PAGELY_SSL'])) {
                $this->platform = 'pagely';
            } elseif (defined('ROCKET_SITE_ID') || strpos($hostname, 'onrocket.com') !== false) {
                $this->platform = 'rocketnet';
            } elseif (!empty($_SERVER['WARPDRIVE_API'])) {
                $this->platform = 'savvii';
            } elseif (array_key_exists('cw_allowed_ip', $_SERVER) || preg_match('~/home/.*?cloudways.*~', __FILE__)) {
                $this->platform = 'cloudways';
            } elseif (strpos($hostname, 'zxcs') !== false || !empty($_SERVER['HTTP_X_ZXCS_VHOST'])) {
                $this->platform = 'vimexx';
            } elseif (strpos($hostname, 'dp-') === 0) {
                $this->platform = 'dreamhost';
            } elseif (strpos($hostname, 'box-') === 0 && file_exists(trailingslashit(ABSPATH) . 'rb-plugins')) {
                $this->platform = 'raidboxes';
            } elseif (preg_match('/(wpx\.net|wpxhosting\.com)$/', $hostname)) {
                $this->platform = 'wpx';
            } elseif (strpos($hostname, 'siteground') !== false || $this->wpconfig_contains('SiteGround WordPress management system')) {
                $this->platform = 'siteground';
            }
            if ($this->debug && class_exists('FASTPIXEL\FASTPIXEL_Debug')) {
                FASTPIXEL_Debug::log('Module Hosting: detected platform', $this->platform ? $this->platform : 'none');
            }
            return $this->platform;
        }

        /**
         * True when the request is served by LiteSpeed: $_SERVER['X-LSCACHE'] is non-empty or
         * SERVER_SOFTWARE contains "litespeed" (case-insensitive). Not memoized.
         *
         * @return bool
         */
        //litespeed is a web server cache, it can be present on any hosting platform,
        //so it is checked independently from the platform detection above
        protected function is_litespeed() {
            if (!empty($_SERVER['X-LSCACHE'])) {
                return true;
            }
            return !empty($_SERVER['SERVER_SOFTWARE']) && stripos((string) $_SERVER['SERVER_SOFTWARE'], 'litespeed') !== false;
        }

        /**
         * Substring search for $marker in wp-config.php, looked up in ABSPATH and its parent
         * directory (the two locations WordPress itself supports). Read errors are suppressed.
         *
         * @param string $marker Literal text to find.
         * @return bool True when either readable wp-config.php contains the marker.
         */
        protected function wpconfig_contains($marker) {
            $locations = [ABSPATH . 'wp-config.php', dirname(ABSPATH) . DIRECTORY_SEPARATOR . 'wp-config.php'];
            foreach ($locations as $location) {
                if (@is_readable($location)) {
                    $contents = @file_get_contents($location); //phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
                    if (is_string($contents) && strpos($contents, $marker) !== false) {
                        return true;
                    }
                }
            }
            return false;
        }

        /*
         * Purge entry points
         */

        /**
         * `fastpixel/purge_all` listener: drops the whole host-side cache.
         *
         * Always sends the LiteSpeed "purge everything" header first (no-op unless LiteSpeed),
         * then dispatches on get_platform(). spinupwp / wpmudev / rocketnet call the platform
         * functions inline (guarded by function_exists / class_exists + method_exists); every other
         * platform delegates to its *_purge() helper with no URL. Unknown platform = no-op.
         *
         * @return void
         */
        public function purge_platform_cache_all() {
            $this->litespeed_purge();
            switch ($this->get_platform()) {
                case 'wpengine':
                    $this->wpengine_purge();
                    break;
                case 'spinupwp':
                    if (function_exists('spinupwp_purge_site')) {
                        spinupwp_purge_site();
                    }
                    break;
                case 'wpmudev':
                    if (function_exists('wpmudev_hosting_purge_static_cache')) {
                        wpmudev_hosting_purge_static_cache();
                    }
                    break;
                case 'pantheon':
                    $this->pantheon_purge();
                    break;
                case 'gridpane':
                    $this->gridpane_purge();
                    break;
                case 'godaddy':
                    $this->godaddy_purge();
                    break;
                case 'pagely':
                    $this->pagely_purge();
                    break;
                case 'rocketnet':
                    if (class_exists('\CDN_Clear_Cache_Hooks') && method_exists('\CDN_Clear_Cache_Hooks', 'purge_cache')) {
                        try {
                            \CDN_Clear_Cache_Hooks::purge_cache();
                        } catch (\Exception $e) {
                            $this->log_purge_error('rocketnet', $e);
                        }
                    }
                    break;
                case 'savvii':
                    $this->savvii_purge();
                    break;
                case 'cloudways':
                    $this->cloudways_purge();
                    break;
                case 'vimexx':
                    $this->vimexx_purge();
                    break;
                case 'dreamhost':
                    $this->dreamhost_purge();
                    break;
                case 'raidboxes':
                    $this->raidboxes_purge();
                    break;
                case 'wpx':
                    $this->wpx_purge();
                    break;
                case 'siteground':
                    $this->siteground_purge();
                    break;
            }
        }

        /**
         * `fastpixel/cachefiles/saved` listener: drops the host-side copy of one freshly optimized page.
         *
         * Bails on an empty / non-string URL. Sends the LiteSpeed single-path purge header, then
         * dispatches on get_platform() like purge_platform_cache_all() but with the URL. Raidboxes
         * is intentionally skipped (its only API clears the whole cache directory).
         *
         * @param string|false $url Absolute URL of the page whose cache files were just saved.
         * @return void
         */
        public function purge_platform_cache_url($url = false) {
            if (empty($url) || !is_string($url)) {
                return;
            }
            $this->litespeed_purge($url);
            switch ($this->get_platform()) {
                case 'wpengine':
                    $this->wpengine_purge($url);
                    break;
                case 'spinupwp':
                    if (function_exists('spinupwp_purge_url')) {
                        spinupwp_purge_url($url);
                    }
                    break;
                case 'wpmudev':
                    if (function_exists('wpmudev_hosting_purge_static_cache')) {
                        wpmudev_hosting_purge_static_cache($this->get_url_path($url));
                    }
                    break;
                case 'pantheon':
                    $this->pantheon_purge($url);
                    break;
                case 'gridpane':
                    $this->gridpane_purge($url);
                    break;
                case 'godaddy':
                    $this->godaddy_purge($url);
                    break;
                case 'pagely':
                    $this->pagely_purge($url);
                    break;
                case 'rocketnet':
                    if (class_exists('\CDN_Clear_Cache_Api') && method_exists('\CDN_Clear_Cache_Api', 'cache_api_call')) {
                        try {
                            \CDN_Clear_Cache_Api::cache_api_call([$this->get_url_path($url, true)], 'purge');
                        } catch (\Exception $e) {
                            $this->log_purge_error('rocketnet', $e);
                        }
                    }
                    break;
                case 'savvii':
                    $this->savvii_purge($url);
                    break;
                case 'cloudways':
                    $this->cloudways_purge($url);
                    break;
                case 'vimexx':
                    $this->vimexx_purge($url);
                    break;
                case 'dreamhost':
                    $this->dreamhost_purge($url);
                    break;
                case 'raidboxes':
                    //this platform only supports clearing its whole cache directory,
                    //doing that for every saved page would be too aggressive, so single
                    //page updates rely on the regular host cache expiration instead
                    break;
                case 'wpx':
                    $this->wpx_purge($url);
                    break;
                case 'siteground':
                    $this->siteground_purge($url);
                    break;
            }
        }

        /*
         * Platform specific purge implementations
         */

        /**
         * Emits `X-LiteSpeed-Purge: *` (no URL) or `X-LiteSpeed-Purge: <path[?query]>` on the
         * current response. No-op when not on LiteSpeed or when headers were already sent
         * (so it never reaches LiteSpeed from WP-CLI, where there is no response).
         *
         * @param string|false $url Absolute URL to purge, or false for everything.
         * @return void
         */
        //litespeed honors purge instructions sent as a response header on any request
        //that passes through the server, "*" drops everything, a path drops one entry
        protected function litespeed_purge($url = false) {
            if (!$this->is_litespeed() || headers_sent()) {
                return;
            }
            if ($url) {
                header('X-LiteSpeed-Purge: ' . $this->get_url_path($url, true), false);
            } else {
                header('X-LiteSpeed-Purge: *', false);
            }
        }

        /**
         * Pantheon edge purge: pantheon_wp_clear_edge_paths/_all (Advanced Page Cache plugin)
         * preferred, pantheon_clear_edge_paths/_all (platform runtime) as fallback. The path
         * includes the query string. Exceptions are logged, never rethrown.
         *
         * @param string|false $url Absolute URL, or false for the whole edge cache.
         * @return void
         */
        //the platform provides edge cache purge functions directly in its php runtime,
        //the *_wp_* wrappers come from the optional "Advanced Page Cache" plugin and are
        //preferred when present because they notify other listeners through their own hooks
        protected function pantheon_purge($url = false) {
            try {
                if ($url) {
                    $paths = [$this->get_url_path($url, true)];
                    if (function_exists('pantheon_wp_clear_edge_paths')) {
                        pantheon_wp_clear_edge_paths($paths);
                    } elseif (function_exists('pantheon_clear_edge_paths')) {
                        pantheon_clear_edge_paths($paths);
                    }
                } else {
                    if (function_exists('pantheon_wp_clear_edge_all')) {
                        pantheon_wp_clear_edge_all();
                    } elseif (function_exists('pantheon_clear_edge_all')) {
                        pantheon_clear_edge_all();
                    }
                }
            } catch (\Exception $e) {
                $this->log_purge_error('pantheon', $e);
            }
        }

        /**
         * GridPane purge through the preinstalled Nginx Helper: `$nginx_purger->purge_url($url)`
         * for one URL (only when the global purger object exposes purge_url), or the
         * `rt_nginx_helper_purge_all` action for everything.
         *
         * @param string|false $url Absolute URL, or false for everything.
         * @return void
         */
        //the platform preinstalls its own build of the nginx helper plugin and documents
        //these entry points for third party plugins, the helper routes the purge to
        //whichever page cache backend the site is using
        protected function gridpane_purge($url = false) {
            try {
                if ($url) {
                    global $nginx_purger;
                    if (isset($nginx_purger) && is_object($nginx_purger) && method_exists($nginx_purger, 'purge_url')) {
                        $nginx_purger->purge_url($url);
                    }
                } else {
                    do_action('rt_nginx_helper_purge_all');
                }
            } catch (\Exception $e) {
                $this->log_purge_error('gridpane', $e);
            }
        }

        /**
         * WP Engine purge via \WpeCommon (no-op when the class is missing).
         *
         * purge_varnish_cache() with no argument drops the whole domain, so it is used for
         * purge-all only; a single URL goes to wpengine_purge_url(). clear_cdn_cache() takes
         * no path either, so it stays here too.
         *
         * @param string|false $url Absolute URL, or false for everything.
         * @return void
         */
        protected function wpengine_purge($url = false) {
            if (!class_exists('\WpeCommon') || !method_exists('\WpeCommon', 'purge_varnish_cache')) {
                return;
            }
            if ($url) {
                $this->wpengine_purge_url($url);
                return;
            }
            try {
                \WpeCommon::purge_varnish_cache();
                //when the platform edge cache is active it needs to be cleared as well
                if (!empty($_SERVER['HTTP_X_EFPC_ENABLED']) && method_exists('\WpeCommon', 'clear_cdn_cache')) {
                    \WpeCommon::clear_cdn_cache();
                }
            } catch (\Exception $e) {
                $this->log_purge_error('wpengine', $e);
            }
        }

        /**
         * WP Engine purge for one saved URL.
         *
         * A post permalink uses purge_varnish_cache($post_id). Anything else has no per-URL
         * purge, so pass an identifier and narrow the paths through the filter that reads it,
         * the way WP Engine's own wpe-graphql-cache plugin does.
         *
         * @param string $url Absolute URL.
         * @return void
         */
        protected function wpengine_purge_url($url) {
            $path = $this->get_url_path($url, true);
            $post_id = url_to_postid($url);

            // 1. Scenario : post

            //url_to_postid() also matches a permalink with extra query args, and purging the post
            //would drop the clean URL instead of the saved one, so require an exact match

            if ($post_id > 0 && $this->paths_match($path, $this->get_url_path((string) get_permalink($post_id), true))) {
                try {
                    \WpeCommon::purge_varnish_cache($post_id);
                } catch (\Exception $e) {
                    $this->log_purge_error('wpengine', $e);
                }
                return;
            }

            // 2. Scenario : non-post

            $identifier = 'fastpixel:' . md5($url);
            $limit_paths = function ($paths, $purge_identifier = null) use ($path, $identifier) {
                //somebody else's purge keeps its own paths
                if ($purge_identifier !== null && $purge_identifier !== $identifier) {
                    return $paths;
                }
                return [preg_quote($path)];
            };

            add_filter('wpe_purge_varnish_cache_paths', $limit_paths, 10, 2);

            try {
                \WpeCommon::purge_varnish_cache($identifier, true);
            } catch (\Exception $e) {
                $this->log_purge_error('wpengine', $e);
            }

            remove_filter('wpe_purge_varnish_cache_paths', $limit_paths, 10);
        }

        /**
         * GoDaddy Managed WordPress purge: bumps the `gd_system_last_cache_flush` option, then
         * sends a BAN for the path ('/' when no URL) to the platform varnish VIP returned by
         * \WPaaS\Plugin::vip(), with the site Host header. No-op when the class / vip() method
         * is missing; returns before the request when vip() is empty (option already bumped).
         *
         * @param string|false $url Absolute URL, or false for everything.
         * @return void
         */
        protected function godaddy_purge($url = false) {
            if (!class_exists('\WPaaS\Plugin') || !method_exists('\WPaaS\Plugin', 'vip')) {
                return;
            }
            try {
                //the platform uses this option timestamp to track cache flushes
                update_option('gd_system_last_cache_flush', time());
                $endpoint = \WPaaS\Plugin::vip();
                if (empty($endpoint)) {
                    return;
                }
                $path = $url ? $this->get_url_path($url, true) : '/';
                $this->send_purge_request('http://' . $endpoint . $path, 'BAN', ['Host' => $this->get_site_host()]);
            } catch (\Exception $e) {
                $this->log_purge_error('godaddy', $e);
            }
        }

        /**
         * Pagely purge via a fresh \PagelyCachePurge instance: purgePath('<path>(.*)') for a URL
         * (query string dropped, regex suffix catches all its variants), purgeAll() otherwise.
         *
         * @param string|false $url Absolute URL, or false for everything.
         * @return void
         */
        protected function pagely_purge($url = false) {
            if (!class_exists('\PagelyCachePurge')) {
                return;
            }
            try {
                $purger = new \PagelyCachePurge();
                if ($url && method_exists($purger, 'purgePath')) {
                    $purger->purgePath($this->get_url_path($url) . '(.*)');
                } elseif (!$url && method_exists($purger, 'purgeAll')) {
                    $purger->purgeAll();
                }
            } catch (\Exception $e) {
                $this->log_purge_error('pagely', $e);
            }
        }

        /**
         * Savvii (Warpdrive) purge: PURGE request to <home_url>/purge with X-PURGE-HOST, plus
         * X-PURGE-PATH-REGEX '<path>.*' for a single URL (path is not regex-escaped).
         *
         * @param string|false $url Absolute URL, or false for everything.
         * @return void
         */
        protected function savvii_purge($url = false) {
            $headers = ['X-PURGE-HOST' => $this->get_site_host()];
            if ($url) {
                $headers['X-PURGE-PATH-REGEX'] = $this->get_url_path($url) . '.*';
            }
            $this->send_purge_request(trailingslashit(home_url()) . 'purge', 'PURGE', $headers);
        }

        /**
         * Cloudways purge: PURGE request to the local varnish (http://127.0.0.1:8080) with the
         * site Host header; target is '<path[?query]>' for one URL or '<home path>/.*' for all.
         *
         * BUG? (FP#39, re-scoped 2026-09-25) Cloudways' VCL ignores X-Purge-Method; the HTTP method
         * decides what is evicted: PURGE bans the WHOLE host whatever the path, URLPURGE evicts one
         * exact URL (ground truth: Breeze, Cloudways' own plugin, inc/cache/purge-varnish.php).
         * So the single-URL branch, fired for every saved page, wipes the site's entire varnish
         * cache. Port 8080 also bypasses Nginx, which adds the X-Real-IP the VCL requires. Breeze
         * targets <scheme>://127.0.0.1<path> with URLPURGE for one URL and PURGE for all. Adding an
         * X-Purge-Method header alone (branch fix/fp-39) changes nothing.
         *
         * @param string|false $url Absolute URL, or false for everything.
         * @return void
         */
        protected function cloudways_purge($url = false) {
            //the platform cache accepts purge requests on the local varnish port
            $path = $url ? $this->get_url_path($url, true) : trailingslashit($this->get_home_path()) . '.*';
            $this->send_purge_request('http://127.0.0.1:8080' . $path, 'PURGE', ['Host' => $this->get_site_host()]);
        }

        /**
         * Vimexx purge: PURGE request to the URL itself (or '<home>/?purgeAll') with
         * X-Purge-ZXCS: true and host-ZXCS: <site host>.
         *
         * @param string|false $url Absolute URL, or false for everything.
         * @return void
         */
        protected function vimexx_purge($url = false) {
            $target = $url ? $url : trailingslashit(home_url()) . '?purgeAll';
            $this->send_purge_request($target, 'PURGE', [
                'X-Purge-ZXCS' => 'true',
                'host-ZXCS'    => $this->get_site_host()
            ]);
        }

        /**
         * DreamHost (DreamPress) purge: PURGE request to https://<SERVER_ADDR><path> with the site
         * Host header and `x-purge-method`: 'default' for a query-less URL, 'regex' (path + '.*')
         * for a URL with a query string or for everything ('<home path>/.*'). No-op without SERVER_ADDR.
         *
         * @param string|false $url Absolute URL, or false for everything.
         * @return void
         */
        protected function dreamhost_purge($url = false) {
            if (empty($_SERVER['SERVER_ADDR'])) {
                return;
            }
            $server = sanitize_text_field($_SERVER['SERVER_ADDR']);
            $method = 'regex';
            if ($url) {
                $path = $this->get_url_path($url, true);
                if (strpos($path, '?') === false) {
                    $method = 'default';
                } else {
                    $path .= '.*';
                }
            } else {
                $path = trailingslashit($this->get_home_path()) . '.*';
            }
            $this->send_purge_request('https://' . $server . $path, 'PURGE', [
                'Host'           => $this->get_site_host(),
                'x-purge-method' => $method
            ]);
        }

        /**
         * WPX purge: PURGE request to the local edge varnish (http://127.0.0.1:6081) for
         * '<path>.*' (or '/.*'), with the site Host header. Only when wpx_edge_active().
         *
         * @param string|false $url Absolute URL, or false for everything.
         * @return void
         */
        protected function wpx_purge($url = false) {
            if (!$this->wpx_edge_active()) {
                return;
            }
            $path = $url ? $this->get_url_path($url) . '.*' : '/.*';
            $this->send_purge_request('http://127.0.0.1:6081' . $path, 'PURGE', ['Host' => $this->get_site_host()]);
        }

        /**
         * True when the site host resolves (gethostbyname, blocking DNS lookup) into the WPX
         * edge range 194.1.147.1-254. Memoized in a method-level static for the whole process.
         *
         * @return bool
         */
        //the platform edge cache only applies when the domain points at its ip range
        protected function wpx_edge_active() {
            static $active = null;
            if ($active !== null) {
                return $active;
            }
            $active = false;
            $host = $this->get_site_host();
            if (!empty($host)) {
                $ip = ip2long((string) gethostbyname($host));
                if ($ip !== false && $ip >= ip2long('194.1.147.1') && $ip <= ip2long('194.1.147.254')) {
                    $active = true;
                }
            }
            return $active;
        }

        /**
         * SiteGround purge through the Site Tools unix socket (/chroot/tmp/site-tools.sock):
         * writes one JSON `domain-all update flush_cache` command with the host (leading www.
         * stripped) and path, reads one response line, closes. Path is '<path>' ('<path>(.*)' when
         * the query contains '=') or '<home path>/(.*)' for everything. No-op without the socket.
         *
         * @param string|false $url Absolute URL, or false for everything.
         * @return void
         */
        protected function siteground_purge($url = false) {
            $socket_file = '/chroot/tmp/site-tools.sock';
            if (!file_exists($socket_file)) {
                return;
            }
            if ($url) {
                $path = $this->get_url_path($url);
                if (strpos((string) wp_parse_url($url, PHP_URL_QUERY), '=') !== false) {
                    $path .= '(.*)';
                }
            } else {
                $path = trailingslashit($this->get_home_path()) . '(.*)';
            }
            $host = preg_replace('/^www\./i', '', $this->get_site_host());
            try {
                $socket = @stream_socket_client('unix://' . $socket_file, $errno, $errstr, 3);
                if (!$socket) {
                    return;
                }
                $command = [
                    'api'      => 'domain-all',
                    'cmd'      => 'update',
                    'settings' => ['json' => 1],
                    'params'   => [
                        'flush_cache' => '1',
                        'id'          => $host,
                        'path'        => $path
                    ]
                ];
                fwrite($socket, wp_json_encode($command) . "\n");
                fgets($socket, 32 * 1024);
                fclose($socket);
            } catch (\Exception $e) {
                $this->log_purge_error('siteground', $e);
            }
        }

        /**
         * Raidboxes purge-all: recursively deletes WP_CONTENT_DIR/nginx_cache and
         * WP_CONTENT_DIR/gt-cache (including the folders themselves) via delete_directory().
         * Synchronous, so a large cache makes the triggering admin request slow.
         *
         * @return void
         */
        //this platform stores its page cache in known folders inside wp-content,
        //clearing means removing those folders, the host recreates them as needed
        protected function raidboxes_purge() {
            $directories = [
                WP_CONTENT_DIR . DIRECTORY_SEPARATOR . 'nginx_cache',
                WP_CONTENT_DIR . DIRECTORY_SEPARATOR . 'gt-cache'
            ];
            foreach ($directories as $directory) {
                $this->delete_directory($directory);
            }
        }

        /*
         * Helpers
         */

        /**
         * Fires a blocking wp_remote_request() with the given verb: no redirects, sslverify off,
         * `headers` only added when non-empty. The HTTP status code is not inspected.
         *
         * @param string $target  Absolute request URL.
         * @param string $method  HTTP verb (PURGE, BAN, ...).
         * @param array  $headers Request headers.
         * @param int    $timeout Seconds.
         * @return bool False when wp_remote_request is unavailable or returned WP_Error; true otherwise (any status).
         */
        protected function send_purge_request($target, $method = 'PURGE', $headers = [], $timeout = 3) {
            if (!function_exists('wp_remote_request')) {
                return false;
            }
            $args = [
                'method'      => $method,
                'timeout'     => $timeout,
                'redirection' => 0,
                'sslverify'   => false
            ];
            if (!empty($headers)) {
                $args['headers'] = $headers;
            }
            $response = wp_remote_request($target, $args);
            if ($this->debug && class_exists('FASTPIXEL\FASTPIXEL_Debug')) {
                FASTPIXEL_Debug::log('Module Hosting: purge request', [
                    'target' => $target,
                    'method' => $method,
                    'result' => is_wp_error($response) ? $response->get_error_message() : wp_remote_retrieve_response_code($response)
                ]);
            }
            return !is_wp_error($response);
        }

        /**
         * Two URL paths are the same when only a trailing slash differs.
         *
         * @param string $left
         * @param string $right
         * @return bool
         */
        protected function paths_match($left, $right) {
            return untrailingslashit($left) === untrailingslashit($right);
        }

        /**
         * @param string $url        Absolute URL.
         * @param bool   $with_query Append '?<query>' when the URL has one.
         * @return string URL path ('/' when empty), optionally with the query string.
         */
        protected function get_url_path($url, $with_query = false) {
            $path = (string) wp_parse_url($url, PHP_URL_PATH);
            if ($path === '') {
                $path = '/';
            }
            if ($with_query) {
                $query = wp_parse_url($url, PHP_URL_QUERY);
                if (!empty($query)) {
                    $path .= '?' . $query;
                }
            }
            return $path;
        }

        /** @return string Host of home_url(), falling back to the sanitized HTTP_HOST, or ''. */
        protected function get_site_host() {
            $host = wp_parse_url(home_url(), PHP_URL_HOST);
            if (!empty($host)) {
                return $host;
            }
            return !empty($_SERVER['HTTP_HOST']) ? sanitize_text_field($_SERVER['HTTP_HOST']) : '';
        }

        /** @return string Untrailingslashed path of home_url() ('' for a root install, '/blog' for a subdirectory one). */
        protected function get_home_path() {
            $path = (string) wp_parse_url(home_url(), PHP_URL_PATH);
            return $path !== '' ? untrailingslashit($path) : '';
        }

        /**
         * Recursively deletes $directory (contents and the folder itself) with suppressed errors.
         * Refuses anything whose realpath() is not strictly inside realpath(WP_CONTENT_DIR).
         * Symlinks found inside are unlinked, never followed.
         *
         * @param string $directory
         * @return bool Result of the final rmdir(); false when refused or not a directory.
         */
        protected function delete_directory($directory) {
            //extra guard, only folders inside wp-content may ever be removed
            $real = realpath($directory);
            $content_real = realpath(WP_CONTENT_DIR);
            if (empty($real) || empty($content_real) || strpos($real, $content_real) !== 0 || $real == $content_real) {
                return false;
            }
            if (!is_dir($real)) {
                return false;
            }
            $entries = @scandir($real);
            if (is_array($entries)) {
                foreach ($entries as $entry) {
                    if ($entry == '.' || $entry == '..') {
                        continue;
                    }
                    $entry_path = $real . DIRECTORY_SEPARATOR . $entry;
                    if (is_dir($entry_path) && !is_link($entry_path)) {
                        $this->delete_directory($entry_path);
                    } else {
                        @unlink($entry_path);
                    }
                }
            }
            return @rmdir($real);
        }

        /**
         * Debug-logs a swallowed purge exception (only when $debug is on).
         *
         * @param string     $platform Platform slug.
         * @param \Exception $e
         * @return void
         */
        protected function log_purge_error($platform, $e) {
            if ($this->debug && class_exists('FASTPIXEL\FASTPIXEL_Debug')) {
                FASTPIXEL_Debug::log('Module Hosting: purge error on ' . $platform, $e->getMessage());
            }
        }
    }
    new FASTPIXEL_Module_Hosting();
}
