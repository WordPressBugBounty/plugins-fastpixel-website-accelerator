<?php
/**
 * TranslatePress compatibility layer.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_TranslatePress_Backend')) {
    /**
     * Wires the TRP language list into FastPixel's cache-status filters so
     * status/purge operations run against the currently selected language.
     *
     * Self-instantiates at require time (bottom of file). Hooks (only when
     * TRP_Translate_Press is loaded):
     *  - `fastpixel/status_page/extra_filters` — inject language selector.
     *  - `fastpixel/status_page/permalink` — rewrite the URL per language.
     *  - `fastpixel/status_page/ajax/permalink` — same for AJAX status calls.
     *  - `fastpixel/status_page/extra_params` — expose the language to JS.
     *  - `fastpixel/backend/purge/single/permalink` (priority 12) — apply
     *    the language rewrite to backend purge-by-URL calls.
     *  - `fastpixel/purge_post_object/url` and `fastpixel/purge_term_object/url`
     *    (priority 12) — same for purge-by-id calls.
     */
    class FASTPIXEL_TranslatePress_Backend
    {
        /** @var bool Verbose logging switch (unused). */
        protected $debug = false;
        /** @var self|null Singleton instance. */
        public static $instance;
        /** @var FASTPIXEL_Functions Options accessor. */
        protected $functions;
        /** @var bool True once TRP is detected and this object has taken over the hooks. */
        protected $enabled = false;
        /** @var object|null The TRP singleton. */
        protected $trp;
        /** @var array Language name lookup keyed by language code. */
        protected $published_languages = [];
        /** @var string Currently selected language code. */
        protected $selected_language;
        /** @var object|null TRP URL converter component. */
        protected $url_converter;

        /**
         * On `plugins_loaded`, discover the TRP components, populate the
         * published-languages list + selected language (honouring an
         * optional `fastpixel_trp_language` request override) and wire the
         * cache-status/purge filters.
         */
        public function __construct()
        {
            self::$instance = $this;
            //initializing functions and config
            $this->functions = FASTPIXEL_Functions::get_instance();
        
            add_action('plugins_loaded', function () {
                if (class_exists('TRP_Translate_Press')) {
                    $this->enabled = true;
                    $this->trp = \TRP_Translate_Press::get_trp_instance();
                    if (method_exists($this->trp, 'get_component')) {
                        $trp_languages = $this->trp->get_component('languages');
                        $trp_settings = $this->trp->get_component('settings');
                        $this->url_converter = $this->trp->get_component('url_converter');
                        if (empty($trp_languages) || empty($trp_settings) || empty($this->url_converter)) {
                            return;
                        }
                        if (method_exists($trp_languages, 'get_language_names')) {
                            $this->published_languages = $trp_languages->get_language_names($trp_settings->get_settings()['publish-languages']);
                        }
                        if (method_exists($trp_settings, 'get_settings')) {
                            $this->selected_language = $trp_settings->get_settings()['default-language'];
                        }
                        if (empty($this->published_languages) || empty($this->selected_language)) {
                            return;
                        }
                        if (!empty($_REQUEST['fastpixel_trp_language'])) {
                            $this->selected_language = sanitize_text_field($_REQUEST['fastpixel_trp_language']); //phpcs:ignore
                        }
                        //adding language selector for status page
                        add_action('fastpixel/status_page/extra_filters', [$this, 'add_language_selector'], 10, 1);
                        //adding url conversion for status page
                        add_action('fastpixel/status_page/permalink', [$this, 'convert_url'], 10, 1);
                        //adding url conversion for status page when ajax status check
                        add_action('fastpixel/status_page/ajax/permalink', [$this, 'convert_url_ajax'], 10, 2);
                        //adding extra javascript params for status page
                        add_filter('fastpixel/status_page/extra_params', [$this, 'javascript_parameters'], 10, 1);

                        //adding url conversion for backend single purge by url
                        add_filter('fastpixel/backend/purge/single/permalink', [$this, 'purge_cache_by_url'], 12, 2);
                        //adding url conversion for backend single purge by id (post, term)
                        add_filter('fastpixel/purge_post_object/url', [$this, 'convert_url_ajax'], 12, 2);
                        add_filter('fastpixel/purge_term_object/url', [$this, 'convert_url_ajax'], 12, 2);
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
                self::$instance = new FASTPIXEL_TranslatePress_Backend();
            }
            return self::$instance;
        }

        /**
         * `fastpixel/status_page/extra_filters` callback that appends a
         * language `<select>` next to the post-type selector on the
         * cache-status admin page.
         *
         * @param string $html Existing filter markup.
         * @return string
         */
        public function add_language_selector($html)
        {
            if (!empty($this->trp)) {
                $selector_html = '<select name="fastpixel_trp_language" id="fastpixel_trp_language">';
                foreach ($this->published_languages as $code => $name) {
                    $selector_html .= '<option value="' . $code . '" ' . (strtolower($code) == strtolower($this->selected_language) ? 'selected="selected"' : '') . '>' . $name . '</option>';
                }
                $selector_html .= '</select>';
                $html .= $selector_html;
            }
            return $html;
        }

        /**
         * Rewrite a URL to the given TRP language (default: the currently
         * selected language) using the TRP url_converter component.
         *
         * @param string      $url
         * @param string|null $language
         * @return string
         */
        public function convert_url($url, $language = null)
        {
            if (empty($language)) {
                $language = $this->selected_language;
            }
            if (!empty($this->url_converter) && method_exists($this->url_converter, 'get_url_for_language')) {
                $url = $this->url_converter->get_url_for_language($language, $url, false);
            }
            return $url;
        }

        /**
         * Rewrite the URL when the incoming AJAX / status-page context
         * carries an `extra_params.fastpixel_trp_language` field.
         *
         * @param string $url
         * @param array  $data
         * @return string
         */
        public function convert_url_ajax($url, $data) {
            if (!empty($data['extra_params']['fastpixel_trp_language'])) {
                $url = $this->convert_url($url, $data['extra_params']['fastpixel_trp_language']);
            }
            return $url;
        }

        /**
         * `fastpixel/backend/purge/single/permalink` callback: same as
         * convert_url_ajax() but used from the backend purge path.
         *
         * @param string $url
         * @param array  $data
         * @return string
         */
        public function purge_cache_by_url($url, $data)
        {
            if (!empty($data['extra_params']['fastpixel_trp_language'])) {
                $url = $this->convert_url($url, $data['extra_params']['fastpixel_trp_language']);
            }
            return $url;
        }

        /**
         * `fastpixel/status_page/extra_params` callback that hands the
         * currently selected TRP language down to the JS side so the
         * status refresh requests include it.
         *
         * @param array $params
         * @return array
         */
        public function javascript_parameters($params) {
            $params = [
                'fastpixel_trp_language' => $this->selected_language,
            ];
            return $params;
        }
    }
    new FASTPIXEL_TranslatePress_Backend();
}
