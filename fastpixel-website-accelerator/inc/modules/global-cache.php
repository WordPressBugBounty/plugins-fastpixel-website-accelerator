<?php
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Module_Global_Cache')) {
    /**
     * Makes an optimized page cacheable by the Global Cache configured in the FastPixel dashboard.
     *
     * - Global Cache is set up dashboard-side, the plugin only tells the edge how long it may keep a page
     * - here it stores that state and sets Cache-Control on the fastpixel/headers filter
     * - it matters for Cloudflare, which is pull-based and caches whatever the origin hands it
     *
     * The header is added on a fresh HIT only, and only for Cloudflare. Everything else goes out no-cache, for
     * any provider, so the edge bypasses
     * and the request reaches the origin, which is what gets the page optimized in the first place.
     */
    class FASTPIXEL_Module_Global_Cache extends FASTPIXEL_Module
    {
        const OPTION = 'fastpixel_global_cache';

        protected $debug = false;
        protected $functions;

        public function __construct() {
            $this->debug     = defined('FASTPIXEL_DEBUG') && (FASTPIXEL_DEBUG & FASTPIXEL_Debug::FLAG_FRONT);
            $this->functions = FASTPIXEL_Functions::get_instance();
            parent::__construct();
        }

        public function init() {
            //the module enables itself from the synced state, so this has to run whether or not it is
            //currently enabled - it is how it gets turned on in the first place
            add_action('fastpixel/settings/config/save', [$this, 'save_fastpixel_config'], 10, 1);
            add_action('fastpixel/global_cache/state', [$this, 'store_state'], 10, 1);

            if ($this->enabled) {
                add_filter('fastpixel/headers', [$this, 'add_cache_control'], 10, 2);
            }
        }

        /* ------------------------------------------------------------------ state */

        /**
         * @return array the last synced Global Cache state, empty when never synced
         */
        public static function get_state(): array {
            $state = FASTPIXEL_Config_Model::get_instance()->get_option(self::OPTION);
            return is_array($state) ? $state : [];
        }

        public static function is_active(): bool {
            $state = self::get_state();
            return !empty($state['enabled']);
        }

        /**
         * @return string the dashboard's provider ('cloudflare', or 'bunny' for FastPixel CDN), '' while not active or unknown
         */
        public static function get_provider(): string {
            $state = self::get_state();
            return !empty($state['enabled']) && !empty($state['provider']) ? (string) $state['provider'] : '';
        }

        /**
         * True when the dashboard purges the edge itself, which is what makes the plugin's own
         * Cloudflare integration stand down.
         */
        public static function is_purged_by_service(): bool {
            $state = self::get_state();
            return !empty($state['enabled']) && !empty($state['purged_by_service']);
        }

        /* ----------------------------------------------------------------- headers */

        /**
         * @param array $headers each entry is ['header' => string, 'replace' => bool, ...]
         * @param array $context ['cache_exists' => bool, 'local_cache_exists' => bool]
         * @return array
         */
        public function add_cache_control($headers, $context = []) {
            if (!$this->served_fresh_hit($headers, $context)) {
                //Not a fresh optimized page: a miss, the un-optimized local copy, or an expired page served
                //while a new version is built. None of those may be kept at the edge, so say so explicitly
                //rather than rely on every path having set its own directive.
                if ($this->is_active()) {
                    $headers[] = ['header' => 'Cache-Control: no-cache', 'replace' => true];
                }
                return $headers;
            }

            $value = $this->build_cache_control();
            if ($value === '') {
                return $headers;
            }

            //replace, so this wins over anything WordPress or a plugin put there first
            $headers[] = ['header' => 'Cache-Control: ' . $value, 'replace' => true];

            if ($this->debug) {
                FASTPIXEL_Debug::log('Class FASTPIXEL_Module_Global_Cache: sending Cache-Control', $value);
            }
            return $headers;
        }

        /**
         * True only for a fresh optimized page: cache_exists is also set when an expired page is served
         * stale, and pinning that for s-maxage would outlive the version replacing it.
         */
        protected function served_fresh_hit(array $headers, array $context): bool {
            if (empty($context['cache_exists'])) {
                return false;
            }
            foreach ($headers as $row) {
                if (!empty($row['header']) && preg_match('/^X-FastPixel-Cache:\s*HIT\s*$/i', $row['header'])) {
                    return true;
                }
            }
            return false;
        }

        /**
         * @return string the Cache-Control value, or '' when the dashboard has not supplied one
         */
        protected function build_cache_control(): string {
            //only Cloudflare takes its edge lifetime from these headers, other providers keep the one set dashboard-side
            if (self::get_provider() !== 'cloudflare') {
                return '';
            }
            $state = self::get_state();

            $s_maxage = isset($state['s_maxage']) ? (int) $state['s_maxage'] : 0;
            $max_age  = isset($state['max_age']) ? (int) $state['max_age'] : 0;
            $swr      = isset($state['stale_while_revalidate']) ? (int) $state['stale_while_revalidate'] : 0;

            //s-maxage is the whole point: without a shared-cache lifetime there is nothing to tell the
            //edge, and the provider is better off falling back to its own default
            if ($s_maxage <= 0) {
                return '';
            }

            $parts = ['public', 's-maxage=' . $s_maxage, 'max-age=' . max(0, $max_age)];
            if ($swr > 0) {
                $parts[] = 'stale-while-revalidate=' . $swr;
            }
            return implode(', ', $parts);
        }

        /* ------------------------------------------------------------------- state */

        /**
         * Normalises the dashboard response. Cache-Control values are kept only when it sent them: an
         * older dashboard answers with just {configured: bool}, which means "no header".
         * Writes to the current Config_Model instance, the same one the static readers use.
         */
        public function store_state($data): void {
            if (!is_array($data) || !array_key_exists('configured', $data)) {
                return;
            }
            $configured = !empty($data['configured']);
            $state = [
                'enabled'           => $configured,
                'provider'          => isset($data['provider']) ? (string) $data['provider'] : '',
                'purged_by_service' => $configured && !empty($data['purgedByService']),
                'synced_at'         => time(),
            ];

            $cc = isset($data['cacheControl']) && is_array($data['cacheControl']) ? $data['cacheControl'] : [];
            if ($configured && $cc) {
                $state['s_maxage']               = isset($cc['s_maxage']) ? (int) $cc['s_maxage'] : 0;
                $state['max_age']                = isset($cc['max_age']) ? (int) $cc['max_age'] : 0;
                $state['stale_while_revalidate'] = isset($cc['stale_while_revalidate']) ? (int) $cc['stale_while_revalidate'] : 0;
            }

            $previous = self::get_state();
            $config   = FASTPIXEL_Config_Model::get_instance();
            $config->set_option(self::OPTION, $state);
            //save_file() fires fastpixel/settings/config/save, which is where save_fastpixel_config()
            //below flips the module on or off to match what we just stored
            $config->save_file();

            if (($previous['enabled'] ?? false) !== $configured) {
                FASTPIXEL_Debug::log('[GLOBAL CACHE] state changed, enabled =', $configured ? 'yes' : 'no');
            }
        }

        /**
         * Enables the module when the dashboard says this site is behind a Global Cache, same
         * self-registration pattern as the host modules.
         */
        public function save_fastpixel_config($config_instance) {
            if (empty($config_instance)) {
                return;
            }
            $class_name = get_class($this);
            $enabled    = $config_instance->get_option('fastpixel_enabled_modules');
            if (!is_array($enabled)) {
                $enabled = [];
            }

            $state  = $config_instance->get_option(self::OPTION);
            $active = is_array($state) && !empty($state['enabled']);

            if ($active) {
                if (!in_array($class_name, $enabled)) {
                    $enabled[] = $class_name;
                }
            } else {
                $key = array_search($class_name, $enabled);
                if ($key !== false) {
                    unset($enabled[$key]);
                }
            }
            $config_instance->set_option('fastpixel_enabled_modules', array_values($enabled));
        }
    }
    new FASTPIXEL_Module_Global_Cache();
}
