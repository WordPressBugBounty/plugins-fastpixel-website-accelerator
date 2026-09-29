<?php
/**
 * WPML compatibility for the "Always Purge URL(s)" processing.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_WPML_Backend')) {
    /**
     * Prepends the base home URL to always-purge URLs on WPML sites so
     * WPML's language-aware URL rewriter does not confuse the language
     * segment with the URL's own path.
     *
     * Self-instantiates at require time (bottom of file). Hooks (only
     * when ICL_SITEPRESS_VERSION is defined):
     *  - `fastpixel/backend/always_purge_url` (priority 14) — modify()
     *    rewrites the URL when its detected language code differs from
     *    the original entry.
     */
    class FASTPIXEL_WPML_Backend
    {
        /** @var bool Verbose logging switch (unused). */
        protected $debug = false;
        /** @var self|null Singleton instance. */
        public static $instance;
        /** @var FASTPIXEL_Functions Options accessor. */
        protected $functions;
        /** @var array Active WPML languages keyed by code. */
        protected $languages = [];
        /** @var string Pre-built '|'-separated language-code regex fragment. */
        protected $languages_string = '';
        /** @var string Site home URL (trailing slash trimmed). */
        protected $home_url = '';

        /**
         * On `plugins_loaded`, if WPML is present, pull the active
         * languages, precompute the regex fragment and register the
         * always-purge filter.
         */
        public function __construct()
        {
            self::$instance = $this;
            //initializing functions and config
            $this->functions = FASTPIXEL_Functions::get_instance();
            add_action('plugins_loaded', function () {
                if (defined('ICL_SITEPRESS_VERSION')) {
                    add_filter('fastpixel/backend/always_purge_url', [$this, 'modify'], 14, 2);
                    $this->languages = apply_filters('wpml_active_languages', []);
                    if (!empty($this->languages)) {
                        $this->languages_string = implode('|', array_keys($this->languages));
                        //getting home url
                        $home = get_option('home');
                        //removing trailing slash
                        if (!empty($home) && preg_match('/\/$/', $home)) {
                            $home = substr($home, 0, -1);
                        }
                        $this->home_url = $home;
                    }
                }
            });
        }

        /**
         * @return self Singleton accessor.
         */
        public static function get_instance()
        {
            if (empty(self::$instance)) {
                self::$instance = new FASTPIXEL_WPML_Backend();
            }
            return self::$instance;
        }

        /**
         * `fastpixel/backend/always_purge_url` filter callback: compare the
         * WPML-generated URL's language code to the original entry's, and
         * fall back to `home_url + original_url` when they diverge (or when
         * the input path has no explicit language segment).
         *
         * @param string $url     WPML-rewritten URL.
         * @param array  $options {@type string $original_url}
         * @return string
         */
        public function modify($url, $options)
        {
            if (empty($this->home_url) || empty($this->languages_string)) {
                return $url;
            }
            //getting url language code
            preg_match('/' . preg_quote($this->home_url, '/') . '\/('.$this->languages_string.')\/.*/i', $url, $matches);
            $language_code = !empty($matches[1]) ? $matches[1] : false;
            //getting original language code
            preg_match('/\/('.$this->languages_string.')\/.*/i', $options['original_url'], $matches);
            $original_language_code = !empty($matches[1]) ? $matches[1] : false;
            //checking if string starts from slash and checking if it contains language code
            if (!empty($language_code) && !empty($original_language_code) && $language_code != $original_language_code) {
                $url = $this->home_url . $options['original_url'];
            } else if (!empty($language_code) && empty($original_language_code)) {
                $url = $this->home_url . $options['original_url'];
            }
            return $url;
        }
    }
    new FASTPIXEL_WPML_Backend();
}
