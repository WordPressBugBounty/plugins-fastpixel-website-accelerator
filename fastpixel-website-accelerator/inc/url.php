<?php
/**
 * URL wrapper used by the caching pipeline.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Url')) {
    /**
     * Parses and normalizes a request URL for cache-key generation.
     *
     * Not a singleton; construct one per URL. Applies four independent transformations
     * in this order: strip FastPixel control params (fastpixeldebug, fastpixeldisable,
     * nocache, epc_nocache), strip known ad/analytics tracking params, apply the
     * "ignore unregistered params" whitelist from the config model, and (optionally)
     * strip every query param entirely. The class runs early inside advanced-cache.php
     * so it cannot rely on native WP functions like wp_parse_url.
     */
    class FASTPIXEL_Url {

        /** @var bool When true, verbose logs are written via FASTPIXEL_Debug. */
        protected $debug = false;
        /** @var string[] Non-tracking control params always stripped from cache keys. */
        private $params_to_trim = [
            "fastpixeldebug",
            "fastpixeldisable",
            "nocache",
            "epc_nocache"
        ];
        /** @var string[] Advertising / analytics tracking params stripped from cache keys. */
        //some known tracking params list
        private $tracking_params = [
            // Google Analytics (utm_)
            "utm_source",
            "utm_medium",
            "utm_campaign",
            "utm_term",
            "utm_content",

            //Google Merchant
            "srsltid",

            //Google
            "_ga",

            // HubSpot (hsa_)
            "hsa_acc",
            "hsa_ad",
            "hsa_cam",
            "hsa_grp",
            "hsa_kw",
            "hsa_mt",
            "hsa_net",
            "hsa_src",
            "hsa_tgt",

            // Facebook (fb_)
            "fbclid",
            "fb_source",
            "fb_ref",
            "fb_action_ids",
            "fb_action_types",
            "fb_campaign_id",

            // Twitter (tw_)
            "tw_campaign_name",
            "tw_campaign_id",
            "tw_creator",
            "tw_keyword",
            "tw_matchtype",
            "tw_network",
            "tw_placement",
            "tw_targeting_criteria",

            // LinkedIn (li_)
            "li_campaign",
            "li_source",
            "li_medium",
            "li_content",
            "li_term",

            // Bing (msclkid)
            "msclkid",

            // Pinterest (referrer)
            "referrer",
            

            // Snapchat (sc_)
            "sc_aadid",
            "sc_adset",
            "sc_campaign",
            "sc_cid",
            "sc_content",
            "sc_country",
            "sc_creative",
            "sc_l",
            "sc_medium",
            "sc_publisher",
            "sc_segment",
            "sc_source",
            "sc_term",
            "sc_video_id",

            // TikTok (tt_)
            "tt_campaign",
            "tt_content_id",
            "tt_medium",
            "tt_source",
            "tt_term",
            "tt_video_id",

            // Amazon (amzn_)
            "amzn_bkgd",
            "amzn_bkmk",
            "amzn_brand",
            "amzn_comp",
            "amzn_osd",
            "amzn_pdr",
            "amzn_ref",
            "amzn_slot",
            "amzn_wdgt",

            // Matomo (pk_)
            "pk_campaign",
            "pk_kwd",
            "pk_keyword",
            "pk_medium",
            "pk_source",
            "pk_content",
            "pk_cid",
            "pk_cpn",
            "pk_adid",

            // Mailchimp (mc_)
            "mc_cid",
            "mc_eid",

            // Crazy Egg (ce_)
            "ce_creative",
            "ce_variant",
            "ce_experiment_id",
            "ce_experiment_variation_id",

            // Kissmetrics (k_)
            "k_vid",
            "k_key",
            "kme",
            "kmc",
            "kma",
            "kmw",

            // Adobe Analytics (cid)
            "cid",

            "wbraid",
            "gbraid",
            "gclid",
            "guid",
            "gad_source",
            "gad_campaign",
            "_gl",
            "epik",
            "vgo_ee",
            "zenid",
            "rltest",
            "rlrand",
            "dclid",
            "gclsrc"
        ];
        /** @var string Untouched input URL (or reconstructed request URL when none given). */
        private $original_url;
        /** @var string Rendered URL after query filtering, produced by clear_url(). */
        private $url;
        /** @var string|null Lowercased scheme (http/https). */
        private $scheme;
        /** @var int|string|null Port fragment when present. */
        private $port;
        /** @var string|null Lowercased host. */
        private $host;
        /** @var string Lowercased URL path, defaulting to '/'. */
        private $path;
        /** @var string|null Filtered query string, or null when stripped/empty. */
        private $query;
        /** @var string Filesystem-safe cache key path derived by generate_path(). */
        private $url_path;
        /** @var bool When true, drop the query string entirely from cache keys. */
        protected $strip_params;
        /** @var bool fastpixel_case_sensitive_urls option. */
        protected $case_sensitive = false;
        /** @var string|null Path with its case kept, only set when case-sensitive. */
        private $cased_path;

        /**
         * @param int|string|null $url          Post ID (numeric → get_permalink),
         *                                      absolute URL string, or null to derive from $_SERVER.
         * @param bool            $strip_params When true, query string is discarded before
         *                                      generate_path() and get_url() run.
         *
         * Resolution order: non-empty numeric id → get_permalink(); valid absolute URL string →
         * used as is; otherwise under WP_CLI → empty object (there is no HTTP request to read);
         * otherwise → get_data_from_request(). When the resolved URL is empty or not a string
         * (e.g. get_permalink() returned false for an unknown post) the object is left empty:
         * scheme/host/query/url_path stay null, get_url_path() returns '' (string cast).
         * Note that 0 / '0' / '' / relative paths fall through to the request branch outside WP-CLI,
         * so callers passing an unset post id get the CURRENT request URL back.
         *
         * FP#32 fixed (b76e4fc + d4ad79b): WP_CLI no longer short-circuits explicitly passed post ids
         * and URLs. Merging the two independent fixes left a second `defined('WP_CLI')` check inside
         * the final else branch that can never be true there (dead code, harmless).
         */
        public function __construct($url = null, $strip_params = false) {
            $this->strip_params = $strip_params;
            $this->case_sensitive = $this->is_case_sensitive();
            if (!empty($url) && is_numeric($url) && function_exists('get_permalink')) {
                $this->original_url = get_permalink($url);
                if ($this->debug) {
                    FASTPIXEL_DEBUG::log('Class FASTPIXEL_Url: Getting URL by $post_id', $this->original_url);
                }
            } else if (is_string($url) && !empty($url) && filter_var($url, FILTER_VALIDATE_URL)) {
                $this->original_url = $url;
            } else if (defined('WP_CLI')) {
                //under wp-cli there is no http request to read the url from, so an url can only come
                //from an explicit post id or url, leaving the object empty otherwise
                return;
            } else {
                //there is no http request to read the url from in cli context, explicitly
                //passed urls and post ids above are parsed normally
                if (defined('WP_CLI')) {
                    return;
                }
                $this->original_url = $this->get_data_from_request();
                if ($this->debug) {
                    FASTPIXEL_DEBUG::log('Class FASTPIXEL_Url: Getting URL from Request', $this->original_url);
                }
            }
            //get_permalink() returns false for unknown posts, nothing can be parsed out of that
            if (empty($this->original_url) || !is_string($this->original_url)) {
                return;
            }
            /*
             * can't use here wordpress native function wp_parse_url because this function fires early in advanced-cache.php
             */
            // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- none available before WordPress is loaded.
            $parts = parse_url($this->original_url); //phpcs:ignore
            $this->scheme = isset($parts["scheme"]) ? strtolower($parts["scheme"]) : null;
            $this->port = isset($parts["port"]) ? $parts["port"] : null;
            $this->host = isset($parts["host"]) ? strtolower($parts["host"]) : null;
            $this->path = isset($parts["path"]) ? strtolower($parts["path"]) : "/";
            if ($this->case_sensitive && isset($parts["path"])) {
                $this->cased_path = $this->lowercase_percent_encoding($parts["path"]);
            }
            $raw_query = isset($parts["query"]) ? $this->remove_tracking_params($parts["query"]) : null;
            if ($this->strip_params) {
                $this->query = null;
            } else {
                $this->query = $this->filter_query_params($raw_query);
            }
            $this->generate_path();
            $this->clear_url();
        }

        /**
         * Resolves the request host name, preferring HTTP_HOST, then WP_HOME, then SERVER_NAME.
         *
         * @return string Trimmed host name (no trailing slash), empty string on total failure.
         */
        protected function get_request_host_name() {
            $host_name = '';
            if (!empty($_SERVER['HTTP_HOST'])) {
                $host_name = $_SERVER['HTTP_HOST'];
            } else if (defined('WP_HOME')) {
                $host_name = parse_url(WP_HOME, PHP_URL_HOST);
            } else if (!empty($_SERVER['SERVER_NAME'])) {
                $host_name = $_SERVER['SERVER_NAME'];
            }
            return rtrim($host_name, '/');
        }

        /**
         * Normalizes a proto candidate (e.g. HTTP_X_FORWARDED_PROTO) to 'http'/'https'.
         * Handles comma-separated proxy lists by picking the first non-empty value.
         *
         * @param string|null         $proto_value Raw proto candidate value.
         * @param FASTPIXEL_Functions $functions   Sanitization helper.
         * @return string|null 'http' or 'https' when recognizable, null otherwise.
         */
        protected function normalize_proto($proto_value, $functions) {
            if (empty($proto_value)) {
                return null;
            }
            // Some proxies send a comma-separated list; take the first non-empty value.
            if (strpos($proto_value, ',') !== false) {
                $parts = explode(',', $proto_value);
                $proto_value = '';
                foreach ($parts as $part) {
                    $part = trim($part);
                    if (!empty($part)) {
                        $proto_value = $part;
                        break;
                    }
                }
            }
            $proto_value = strtolower($functions->sanitize_text_field($proto_value));
            if (in_array($proto_value, ['http', 'https'], true)) {
                return $proto_value;
            }
            return null;
        }

        /**
         * Reconstructs the request URL from $_SERVER when no explicit URL was passed to __construct().
         *
         * @return string Escaped URL like "<proto>://<host>/<request_uri>".
         */
        protected function get_data_from_request()
        {
            $functions = FASTPIXEL_Functions::get_instance();
            $proto_candidates = [
                isset($_SERVER['HTTP_X_FORWARDED_PROTO']) ? $_SERVER['HTTP_X_FORWARDED_PROTO'] : null,
                isset($_SERVER['REQUEST_SCHEME']) ? $_SERVER['REQUEST_SCHEME'] : null,
                isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] ? 'https' : 'http'
            ];
            $proto = 'http';
            foreach ($proto_candidates as $candidate) {
                $normalized = $this->normalize_proto($candidate, $functions);
                if ($normalized) {
                    $proto = $normalized;
                    break;
                }
            }
            return $functions->esc_url(
                $proto . '://' . $functions->sanitize_text_field($this->get_request_host_name()) . '/' . $functions->sanitize_text_field(ltrim(!empty($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '', '/'))
            );
        }
        /** @return bool fastpixel_case_sensitive_urls from config.json (off by default). */
        protected function is_case_sensitive() {
            if (!class_exists('FASTPIXEL\FASTPIXEL_Config_Model')) {
                return false;
            }
            return (bool) FASTPIXEL_Config_Model::get_instance()->get_option('fastpixel_case_sensitive_urls');
        }
        /**
         * Lowercases only percent-encoding hex, so '%C3%A4' and '%c3%a4' share one cache entry.
         *
         * @param string $path Raw path from parse_url().
         * @return string
         */
        protected function lowercase_percent_encoding($path) {
            return preg_replace_callback('/%[0-9A-Fa-f]{2}/', function ($matches) {
                return strtolower($matches[0]);
            }, (string) $path);
        }
        /** @return string Path used in the cache key and get_url(): cased when case-sensitive, else lowercased. */
        protected function get_key_path() {
            return $this->cased_path !== null ? $this->cased_path : $this->path;
        }
        /** @return string Lowercased URL path component (defaults to '/'). */
        public function get_path()
        {
            return $this->path;
        }
        /** @return string Cache-key path built by generate_path(), lowercased unless case-sensitive; '' for an empty (unresolved) object. */
        public function get_url_path() {
            return $this->case_sensitive ? (string) $this->url_path : strtolower((string) $this->url_path);
        }
        /**
         * Builds the filesystem-safe cache-key path: host + (port) + trimmed path + '/'
         * + '_' + underscore-escaped query when non-empty.
         *
         * @return void
         */
        private function generate_path() {
            $this->url_path = $this->host . 
            (!empty($this->port) ? $this->port : '') . 
            (!empty($this->get_key_path()) ? rtrim($this->get_key_path(), '/') : '') . '/' . 
            (!empty($this->query) ? '_' : '') . 
            (!empty($this->query) ? preg_replace('/[^a-zA-Z0-9]/', '_', $this->query) . '/' : '');
        }
        /** @return string Reassembled URL derived from current scheme/host/port/path/query. */
        public function get_url() {
            //temporary done dynamic url generation
            return $this->scheme . '://' . $this->host . (!empty($this->port) ? ':' . $this->port : '') . $this->get_key_path() . (!empty($this->query) ? '?' . $this->query : '');
        }
        /** @return string|null Lowercased host. */
        public function get_host() {
            return $this->host;
        }
        /** @return string|null Filtered query string, null when stripped/empty. */
        public function get_query() {
            return $this->query;
        }

        /**
         * Removes tracking params (UTM, fbclid, gclid, etc.) and FastPixel control params
         * (fastpixeldebug, fastpixeldisable, nocache, epc_nocache) from the query string.
         *
         * @param string $query_params Raw query string (no leading '?').
         * @return string Rebuilt query string with the disallowed keys removed.
         */
        public function remove_tracking_params($query_params) {
            parse_str($query_params, $params_array);
            ksort($params_array);
            foreach($params_array as $key => $value) {
                if (in_array(strtolower($key), $this->tracking_params)) {
                    unset($params_array[$key]);
                }
                if (in_array(strtolower($key), $this->params_to_trim)) {
                    unset($params_array[$key]);
                }
            }
            return $this->http_build_query($params_array);
        }

        /**
         * Applies the "Ignore Unregistered Parameters" whitelist from the config model.
         *
         * When the toggle is off the query is returned unchanged. When on with an empty
         * whitelist the query is dropped entirely and $strip_params is forced to true so
         * downstream consumers observe the strip. Otherwise, only keys in the whitelist
         * are kept.
         *
         * @param string|null $query_params Raw query string prior to whitelist filtering.
         * @return string|null Filtered query string, or null when nothing remains.
         */
        protected function filter_query_params($query_params) {
            if (empty($query_params)) {
                return null;
            }
            // when strip_params is true we never get here; this is only for the main URL path generation
            // Apply "Ignore Unregistered Parameters" and whitelist ("Registered Parameters") settings
            if (!class_exists('FASTPIXEL\FASTPIXEL_Config_Model')) {
                return $query_params;
            }
            $config = FASTPIXEL_Config_Model::get_instance();
            $ignore_unregistered = (bool) $config->get_option('fastpixel_exclude_all_params');
            // If not ignoring unregistered, keep all
            if (!$ignore_unregistered) {
                return $query_params;
            }
            // Ignore Unregistered ON: keep only registered params list (whitelist).
            $registered_list = $config->get_option('fastpixel_registered_params_list');
            if (!is_array($registered_list) || empty($registered_list)) {
                // No whitelist defined -> strip all params (equivalent to old "Disable All Parameters")
                $this->strip_params = true;
                return null;
            }
            parse_str($query_params, $params_array);
            if (empty($params_array)) {
                return null;
            }
            $filtered = [];
            foreach ($params_array as $key => $value) {
                if (in_array($key, $registered_list, true)) {
                    $filtered[$key] = $value;
                }
            }
            if (empty($filtered)) {
                return null;
            }
            return $this->http_build_query($filtered);
        }
        /**
         * Populates $this->url with a canonical form: original URL minus its query,
         * enforced trailing slash, then the filtered query string reappended.
         *
         * @return void
         */
        public function clear_url()
        {
            $url = preg_replace('/\?.*$/i', '', $this->original_url);
            $this->url = (rtrim($url, '/') . '/') . ($this->query ? '?' . $this->query : '');
        }

        /**
         * Adds a query parameter to the current query string when it is not already present.
         *
         * @param string $name  Parameter name; empty aborts.
         * @param mixed  $value Parameter value; null is coerced to '' (FP#34 fix)
         *                      so flag params survive http_build_query().
         * @return false|void False when $name is empty; otherwise updates $this->query in place.
         */
        public function add_query_param($name, $value = '') {
            if (empty($name)) {
                return false;
            }
            if (!empty($this->query)) {
                parse_str($this->query, $params_array);
            } else {
                $params_array = [];
            }
            if (!in_array($name, array_keys($params_array))) {
                // http_build_query drops null values, so a flag param would vanish
                $params_array[$name] = $value === null ? '' : $value;
            }
            $this->query = $this->http_build_query($params_array);
        }

        /**
         * Rebuilds a query string, urldecoded so plain ASCII keys stay readable.
         *
         * @param array $input_array Key/value pairs to serialize.
         * @return string URL-decoded query string, or '' when http_build_query is unavailable.
         */
        public function http_build_query($input_array) {
            if (function_exists('http_build_query')) {
                return urldecode(http_build_query($input_array));
            }
            return '';
        }

        /** @return bool True when query params were stripped for this URL. */
        public function params_stripped() {
            return $this->strip_params;
        }

        /** @return string The untouched input URL as received by __construct(). */
        public function get_original_url() {
            return $this->original_url;
        }
    }
}
