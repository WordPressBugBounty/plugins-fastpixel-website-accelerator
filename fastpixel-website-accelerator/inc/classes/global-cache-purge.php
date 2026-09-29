<?php
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Global_Cache_Purge')) {
    /**
     * Keeps this site's Global Cache in sync with the dashboard: purges when its pages change, and
     * pushes the page exclusions as edge custom rules.
     *
     * The edge keeps what the origin served until told otherwise, and the plugin is the one place that
     * knows when a page changed, so it calls the dashboard's endpoints - no provider credentials here.
     *
     * A page is purged twice: when its local cache is invalidated, and again when the optimized html
     * arrives, since the first purge landed before the new version existed.
     *
     * Runs for whatever provider the dashboard reports (Cloudflare, Bunny).
     */
    class FASTPIXEL_Global_Cache_Purge
    {
        public static $instance;
        //keys already sent in this request: the edit flows fire several hooks for the same page
        protected $sent = [];

        public function __construct()
        {
            self::$instance = $this;
            //this file is also loaded from advanced-cache.php, before get_option() exists, so everything that
            //reads settings waits for the hooks below
            add_action('fastpixel/backend/purged/single/by_url', [$this, 'purge_url'], 20, 1);
            add_action('fastpixel/backend/purged/single/post', [$this, 'purge_url'], 20, 1);
            add_action('fastpixel/backend/purged/single/term', [$this, 'purge_url'], 20, 1);
            add_action('fastpixel/cachefiles/saved', [$this, 'purge_url'], 20, 1);
            add_action('fastpixel/purge_all', [$this, 'purge_zone'], 20);
            //after page exclusions are saved -> push them as edge custom rules
            add_action('fastpixel/settings_tab/save_options', [$this, 'sync_custom_rules'], 20);
        }

        public static function get_instance()
        {
            if (empty(self::$instance)) {
                self::$instance = new FASTPIXEL_Global_Cache_Purge();
            }
            return self::$instance;
        }

        /**
         * True when the synced Global Cache state says this site sits behind Bunny, or behind Cloudflare and the dashboard purges it.
         */
        public static function is_managed(): bool
        {
            if (!class_exists('FASTPIXEL\FASTPIXEL_Config_Model')) {
                return false;
            }
            $state = FASTPIXEL_Config_Model::get_instance()->get_option('fastpixel_global_cache');
            if (!is_array($state) || empty($state['enabled'])) {
                return false;
            }
            $provider = $state['provider'] ?? '';
            if ($provider === 'bunny') {
                return true;
            }
            if ($provider === 'cloudflare') {
                return !empty($state['purged_by_service']);
            }
            return false;
        }

        /**
         * @param string $url full url of the page that changed
         */
        public function purge_url($url): void
        {
            if (empty($url) || !is_string($url) || !self::is_managed()) {
                return;
            }
            $this->send('/api/purge-perma-cache-url', ['url' => $url], 'url:' . $url);
        }

        /**
         * Purge every page of this site at the edge (on purge all). The dashboard purges by hostname, never the
         * whole zone, which may serve other sites.
         */
        public function purge_zone(): void
        {
            if (!self::is_managed()) {
                return;
            }
            $this->send('/api/purge-perma-cache-zone', [], 'zone');
        }

        /**
         * Push the current page exclusions to the dashboard as edge custom rules.
         */
        public function sync_custom_rules(): void
        {
            if (!self::is_managed()) {
                return;
            }
            //exclusions are stored one per line
            $raw   = (string) FASTPIXEL_Functions::get_instance()->get_option('fastpixel_exclusions', '');
            $lines = array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $raw)));
            $this->send('/api/set-perma-cache-custom-rules', ['urls' => implode("\n", $lines)], 'custom-rules');
        }

        protected function send(string $path, array $payload, string $key): void
        {
            if (isset($this->sent[$key])) {
                return;
            }
            $this->sent[$key] = true;

            $api_key = (string) FASTPIXEL_Functions::get_instance()->get_option('fastpixel_api_key', '');
            if ($api_key === '' || !function_exists('wp_remote_post')) {
                FASTPIXEL_Debug::log('[GLOBAL CACHE] purge not sent (empty api key or wp_remote_post unavailable)', $path);
                return;
            }
            $payload = array_merge([
                'apikey' => $api_key,
                'domain' => (string) wp_parse_url(get_site_url(), PHP_URL_HOST),
            ], $payload);

            FASTPIXEL_Debug::log('[GLOBAL CACHE] calling ' . FASTPIXEL_DASHBOARD_HOST . $path, $payload['url'] ?? $payload['domain']);
            //non-blocking: a purge must never slow down a post save or the service callback
            wp_remote_post(FASTPIXEL_DASHBOARD_HOST . $path, [
                'timeout'  => 5,
                'blocking' => false,
                'headers'  => ['Content-Type' => 'application/json'],
                'body'     => wp_json_encode($payload),
            ]);
        }
    }
    new FASTPIXEL_Global_Cache_Purge();
}
