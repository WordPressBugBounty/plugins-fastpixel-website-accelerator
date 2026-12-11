<?php
/**
 * FastPixel JavaScript/CSS-module settings adapter.
 *
 * Translates the JavaScript optimization mode, GDPR/exclusion rules and
 * CSS exclusion rules stored in options into the `ScriptRewrite` and
 * `StyleRewrite` module payloads sent to the FastPixel API.
 *
 * @package FASTPIXEL
 */

namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Settings_Javascript')) {
    /**
     * JavaScript/CSS settings provider (singleton).
     *
     * Singleton (see {@see self::get_instance()}). Not self-instantiated;
     * {@see FASTPIXEL_Request::prepare_request_params()} lazy-loads it.
     * If `FASTPIXEL_Functions` is not available at construction time the
     * instance stays disabled and both public getters return empty
     * arrays.
     */
    class FASTPIXEL_Settings_Javascript
    {
        /** @var self|null Singleton instance. */
        public static $instance;
        /** @var bool True once dependencies are resolved. */
        protected $enabled = false;
        /** @var FASTPIXEL_Functions */
        protected $functions;

        /**
         * Loads the Functions helper and marks the instance enabled.
         *
         * @return void
         */
        public function __construct()
        {
            if (!class_exists('FASTPIXEL\FASTPIXEL_Functions')) {
                return; //stop early if class not exists
            }
            $this->enabled = true;
            $this->functions = FASTPIXEL_Functions::get_instance();
        }

        /**
         * Singleton accessor.
         *
         * @return self
         */
        public static function get_instance()
        {
            if (empty(self::$instance)) {
                self::$instance = new FASTPIXEL_Settings_Javascript();
            }
            return self::$instance;
        }

        /**
         * Returns the `ScriptRewrite` module payload.
         *
         * Uses `fastpixel_javascript_optimization` (1 = optimize,
         * 2 = delay critical, 3 = do not optimize) to decide whether the
         * module is enabled and to set the `rdelay` window (`0` for
         * optimize, one day in ms for delay critical).
         *
         * Also merges user-defined exclusion/nodelay rules
         * ({@see get_asset_exclusion_settings()}) and honours the GDPR
         * exclusion toggle.
         *
         * @return array<string,mixed> Empty when the class is not enabled.
         */
        public function get_module_settings(): array {
            if ($this->enabled == true) {
                // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- data is not connected to wordpress query.
                $scriptrewrite = [
                    // false to disable rewrite completely
                    // do not include wp-meteor in the page disabled
                    'enabled'  => false,
                    'settings' => [
                        // optional
                        'exclude'              => [ //phpcs:ignore
                            // optional
                            'strings' => [],
                            // optional, ["string1", "string2"]
                            'regexps' => [],
                            // optional, [{type => "RegExp", source => "domain\\.com"}, flags =>  "i"}, {type => "RegExp", source => "domain2\\.com"}, flags =>  "i"}]
                        ],
                        'nodelay'              => [
                            'strings' => [],
                            'regexps' => [],
                        ],
                        'eventHandlersRewrite' => false, // this is to match wp-meteor:0.1.39 to fpo-javascript-rewrite:0.1.40
                        'rdelay'               => 0,
                        'excludeGDPR'          => true,
                    ],
                    'injectBootstrapScripts' => true //inject js on server side
                ];
                //1 => 'optimize', 2 => 'delaycritical', 3 => 'donotoptimize'
                $js_optimize = $this->functions->get_option('fastpixel_javascript_optimization', 1); //default value is 1 "optiomize"
                if (in_array($js_optimize, [1, 2])) {
                    $scriptrewrite['enabled'] = true;
                    if ($js_optimize == 1) {
                        $scriptrewrite['settings']['rdelay'] = 0; // for "optimize"
                    } else {
                        $scriptrewrite['settings']['rdelay'] = 86400 * 1000; //for "delay critical"
                    }
                    $rules = $this->get_asset_exclusion_settings('fastpixel_javascript_exclusion_rules', true, true, 'javascript');
                    $scriptrewrite['settings']['exclude'] = $rules['exclude'];
                    $scriptrewrite['settings']['nodelay'] = $rules['nodelay'];
                    $exclude_gdpr = $this->functions->get_option('fastpixel_javascript_exclude_gdpr', 1); //by default GDPR scripts should be excluded from optimization or delay
                    $scriptrewrite['settings']['excludeGDPR'] = $exclude_gdpr ? true : false;
                }
                return $scriptrewrite;
            }
            return [];
        }

        /**
         * Returns the `StyleRewrite` module payload consisting only of the
         * combined exclusion list drawn from `fastpixel_css_exclusion_rules`.
         *
         * @return array<string,mixed> Empty when the class is not enabled.
         */
        public function get_style_module_settings(): array {
            if ($this->enabled == true) {
                $rules = $this->get_asset_exclusion_settings('fastpixel_css_exclusion_rules', false, false, 'css');
                return [
                    'enabled'  => true,
                    'settings' => [
                        'exclude' => $rules['exclude'],
                    ],
                ];
            }
            return [];
        }

        /**
         * Normalises the exclusion-rules array stored in `$option_name`
         * into the `exclude` / `nodelay` structure the API expects.
         *
         * Each stored rule is either a plain string or a regex (based on
         * `rule['type']`); rules opted into no-delay behaviour go into the
         * `nodelay` bucket instead of `exclude` when `$allow_nodelay` is
         * true. Regexes are wrapped by {@see format_regexp()}.
         *
         * When `$pull_legacy` is true and no rules exist, falls back to
         * {@see get_legacy_javascript_exclusions()}. Finally, the
         * `exclude` bucket is exposed to the `fastpixel/asset_exclusions`
         * filter (used by auto-exclusions modules).
         *
         * @param string $option_name    Name of the option holding a JSON-encoded rules array.
         * @param bool   $allow_nodelay  Whether to honour `behavior = nodelay`.
         * @param bool   $pull_legacy    Whether to fall back to the legacy plain-text options.
         * @param string $context        Context passed to the `fastpixel/asset_exclusions` filter (e.g. `javascript`, `css`).
         * @return array{exclude:array,nodelay:array}
         */
        protected function get_asset_exclusion_settings($option_name, $allow_nodelay = true, $pull_legacy = false, $context = 'javascript'): array {
            $settings = [
                'exclude' => [
                    'strings' => [],
                    'regexps' => [],
                ],
                'nodelay' => [
                    'strings' => [],
                    'regexps' => [],
                ],
            ];
            $raw_rules = $this->functions->get_option($option_name, '');
            $rules = is_string($raw_rules) ? json_decode($raw_rules, true) : $raw_rules;
            if (!is_array($rules)) {
                return $settings;
            }

            foreach ($rules as $rule) {
                if (!is_array($rule)) {
                    continue;
                }
                $value = isset($rule['value']) ? trim($rule['value']) : '';
                if ($value === '') {
                    continue;
                }
                $type = isset($rule['type']) && $rule['type'] === 'regex' ? 'regexps' : 'strings';
                $behavior = isset($rule['behavior']) && $allow_nodelay && $rule['behavior'] === 'nodelay' ? 'nodelay' : 'exclude';
                if ($type === 'regexps') {
                    $settings[$behavior][$type][] = $this->format_regexp($value);
                } else {
                    $settings[$behavior][$type][] = $value;
                }
            }

            if (
                $pull_legacy
                && empty($settings['exclude']['strings'])
                && empty($settings['exclude']['regexps'])
                && empty($settings['nodelay']['strings'])
                && empty($settings['nodelay']['regexps'])
            ) {
                $settings['exclude'] = $this->get_legacy_javascript_exclusions();
            }

            //auto-exclusions: applied transparently for detected plugins, never stored in or shown in the exclusions UI
            $settings['exclude'] = apply_filters('fastpixel/asset_exclusions', $settings['exclude'], $context);

            return $settings;
        }

        /**
         * Reads the pre-2.x newline-separated exclusion options
         * (`fastpixel_javascript_excludes` for strings,
         * `fastpixel_javascript_excludes_regexp` for regexes) and returns
         * them in the `{strings, regexps}` structure used elsewhere.
         *
         * @return array{strings:array<int,string>,regexps:array<int,object>}
         */
        protected function get_legacy_javascript_exclusions(): array {
            $exclude = [
                'strings' => [],
                'regexps' => [],
            ];
            $js_excludes = $this->functions->get_option('fastpixel_javascript_excludes', ''); //getting excludes from DB
            $js_excludes_array = $this->functions->split_lines($js_excludes); //parsing excludes into array
            foreach($js_excludes_array as $entry) {
                $entry = trim(stripslashes($entry));
                if ($entry !== '') {
                    $exclude['strings'][] = $entry;
                }
            }
            $js_excludes_regexp = $this->functions->get_option('fastpixel_javascript_excludes_regexp', ''); //getting regexp excludes from DB
            $js_excludes_regexp_array = $this->functions->split_lines($js_excludes_regexp); //parsing regexp excludes into array
            if (!empty($js_excludes_regexp)) {
                foreach ($js_excludes_regexp_array as $regexp_exclude) {
                    $regexp_exclude = trim(stripslashes($regexp_exclude));
                    if ($regexp_exclude !== '') {
                        $exclude['regexps'][] = $this->format_regexp($regexp_exclude); //adding excludes to request options
                    }
                }
            }

            return $exclude;
        }

        /**
         * Wraps a regex source string in the `{type, source, flags}`
         * object literal expected by the FastPixel API.
         *
         * @param string $source Raw regex source.
         * @return object
         */
        protected function format_regexp($source) {
            return (object) ['type' => 'RegExp', 'source' => $source, 'flags' => 'i'];
        }
    }
}
