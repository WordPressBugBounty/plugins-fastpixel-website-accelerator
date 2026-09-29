<?php
/**
 * Speculation Rules (browser prerender/prefetch) module.
 *
 * Injects a <script type="speculationrules"> block into the front-end footer so
 * modern Chromium browsers will prerender or prefetch same-origin links, warming
 * the FastPixel cache visually before the user clicks. Excludes wp-login,
 * wp-admin, nonce-protected URLs, and asset directories (uploads/content/plugins/
 * templates/stylesheets), plus rel=nofollow and .no-prerender links. Defers to
 * the official "Speculation Rules" WordPress plugin: if SPECULATION_RULES_VERSION
 * is defined, this module disables itself and clears its own option.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Module_Speculation_Rules')) {
    /**
     * FastPixel module that emits a Speculation Rules JSON block into wp_footer.
     *
     * Extends FASTPIXEL_Module and is self-instantiated at the bottom of the file.
     * Settings come from the FASTPIXEL_Functions option store
     * (fastpixel_speculation_rules, fastpixel_speculation_mode,
     * fastpixel_speculation_eagerness) and are loaded on the WP init action so
     * they are available after get_option() is safe to call.
     *
     * Hook registered on WP init:
     *  - wp_footer -> add_speculation_rules() (only when enabled and the
     *    Speculation Rules plugin is NOT active)
     */
    class FASTPIXEL_Module_Speculation_Rules extends FASTPIXEL_Module
    {

        /** @var bool Whether the module is enabled via fastpixel_speculation_rules option. */
        protected $enabled = false;
        /** @var string Speculation mode key: 'prerender' or 'prefetch'. */
        protected $mode = 'prerender';
        /** @var string Speculation eagerness: 'conservative'|'moderate'|'eager'|'immediate'. */
        protected $eagerness = 'moderate';
        /** @var array<string,string> Base URL paths keyed by context name (home/site/uploads/content/plugins/template/stylesheet), used by prefix_path_pattern(). */
        protected $contexts = [];


        /**
         * Forwards to FASTPIXEL_Module::__construct(), which sets $enabled and runs init().
         */
        public function __construct()
        {
            parent::__construct();
        }

        /**
         * Defers option-loading to WordPress' init action, then wires wp_footer output.
         *
         * If the official Speculation Rules plugin is present (constant
         * SPECULATION_RULES_VERSION) FastPixel's own option is forced to false to
         * avoid emitting duplicate <script type="speculationrules"> tags.
         *
         * @return void
         */
        public function init()
        {
            add_action('init', function () {
                if (!class_exists('FASTPIXEL\FASTPIXEL_Functions')) {
                    return;
                }
                $functions = FASTPIXEL_Functions::get_instance();
                $this->enabled = (bool) $functions->get_option('fastpixel_speculation_rules', false);
                $this->mode = $functions->get_option('fastpixel_speculation_mode', 'prerender');
                $this->eagerness = $functions->get_option('fastpixel_speculation_eagerness', 'moderate');
                $this->contexts = $this->get_default_contexts();
                if ($this->enabled == true && !defined('SPECULATION_RULES_VERSION')) { //checking if speculation rules are enabled and there is no speculation rules plugin
                    //adding rules into page footer
                    add_action('wp_footer', [$this, 'add_speculation_rules']);
                }
                if (defined('SPECULATION_RULES_VERSION')) {
                    $functions->update_option('fastpixel_speculation_rules', (bool) false);
                }
            });
        }

        /**
         * Prints the assembled Speculation Rules payload as an inline script tag.
         *
         * Called on wp_footer. Uses wp_print_inline_script_tag so the tag survives
         * WordPress' script hardening and carries type="speculationrules".
         *
         * @return void
         */
        public function add_speculation_rules()
        {
            wp_print_inline_script_tag(
                (string) wp_json_encode($this->get_settings()),
                array('type' => 'speculationrules')
            );
        }

        /**
         * Builds the Speculation Rules array to be JSON-encoded into the footer tag.
         *
         * Assembles one rule scoped to same-site links, with excludes for wp-login,
         * wp-admin, nonce URLs, asset directories, rel=nofollow, and (in prerender
         * mode) the .no-prerender CSS class. Returns an empty array when the module
         * is not enabled.
         *
         * @return array<string,array<int,array<string,mixed>>> Payload keyed by mode.
         */
        protected function get_settings(): array
        {
            if ($this->enabled == true) {

                $rules = [
                    [
                        'source'    => 'document',
                        'where'     => [
                            'and' => [
                                [
                                    'href_matches' => $this->prefix_path_pattern('/*'), //Include URLs within the same site.
                                ],
                                [
                                    'not' => [
                                        'href_matches' => $this->get_excludes(), //Exclude WP login and admin URLs.
                                    ],
                                ],
                                [
                                    'not' => [
                                        'selector_matches' => 'a[rel~="nofollow"]', //Exclude rel=nofollow links, as plugins like WooCommerce use that on their add-to-cart links.
                                    ],
                                ],
                            ],
                        ],
                        'eagerness' => $this->eagerness, //TODO: check this item
                    ],
                ];
                //TODO check if we need different modes
                if ('prerender' === $this->mode) {
                    $rules[0]['where']['and'][] = array(
                        'not' => array(
                            'selector_matches' => '.no-prerender',
                        ),
                    );
                }
                return [$this->mode => $rules];
            }
            return [];
        }

        /**
         * Computes the site's base-path contexts used when prefixing URL patterns.
         *
         * Each entry is the URL path (with trailing slash) of a well-known WordPress
         * location, backslash-escaped for use inside a URL pattern.
         *
         * @return array<string,string> Map of context name to escaped path prefix.
         */
        protected function get_default_contexts(): array
        {
            return array(
                'home'       => $this->escape(trailingslashit( (string) wp_parse_url(\home_url('/'), PHP_URL_PATH))),
                'site'       => $this->escape(trailingslashit( (string) wp_parse_url(\site_url('/'), PHP_URL_PATH))),
                'uploads'    => $this->escape(trailingslashit( (string) wp_parse_url(\wp_upload_dir(null, false)['baseurl'], PHP_URL_PATH))),
                'content'    => $this->escape(trailingslashit( (string) wp_parse_url(\content_url(), PHP_URL_PATH))),
                'plugins'    => $this->escape(trailingslashit( (string) wp_parse_url(\plugins_url(), PHP_URL_PATH))),
                'template'   => function_exists('get_stylesheet_directory_uri') ? $this->escape(trailingslashit( (string) wp_parse_url(\get_stylesheet_directory_uri(), PHP_URL_PATH))) : '',
                'stylesheet' => function_exists('get_template_directory_uri') ? $this->escape(trailingslashit( (string) wp_parse_url(\get_template_directory_uri(), PHP_URL_PATH))) : '',
            );
        }

        /**
         * Builds the list of href_matches patterns the browser must NOT speculate on.
         *
         * Combines a fixed baseline (wp-login, wp-admin, nonce URLs, and the
         * uploads/content/plugins/template/stylesheet directories) with paths
         * contributed by the plsr_speculation_rules_href_exclude_paths filter (the
         * same filter the third-party Speculation Rules plugin uses, so integrations
         * such as WooCommerce that already hook into it work here too).
         *
         * @return string[] Deduplicated list of URL patterns to exclude.
         */
        protected function get_excludes(): array
        {
            $default_excluded_paths = [];
            foreach (['/wp-login.php' => 'site', '/wp-admin/*' => 'site', '/*\\?*(^|&)_wpnonce=*' => 'home', '/*' => ['uploads', 'content', 'plugins', 'template', 'stylesheet'],] as $path => $context) {
                if (is_array($context)) {
                    foreach ($context as $context_name) {
                        $default_excluded_paths[] = $this->prefix_path_pattern($path, $context_name);
                    }
                } else {
                    $default_excluded_paths[] = $this->prefix_path_pattern($path, $context);
                }
            }
            //getting excluded paths from filter used in 'spectacular rules' plugin, 
            //this filter is used by different plugins like woocommerce
            $excluded_paths = (array) apply_filters('plsr_speculation_rules_href_exclude_paths', array(), $this->mode);
            $excluded_paths = array_values(
                array_unique(
                    array_merge(
                        $default_excluded_paths,
                        array_map(
                            function (string $excluded_path): string {
                                return $this->prefix_path_pattern($excluded_path);
                            },
                            $excluded_paths
                        )
                    )
                )
            );
            return $excluded_paths;
        }

        /**
         * Prefixes a raw path pattern with the base path of a named context.
         *
         * If the context path contains :, ? or # (characters that would flip the URL
         * pattern parser into another state) the prefix is wrapped in {} grouping
         * braces. Any accidental duplicate context prefix on the incoming path is
         * stripped first so the returned pattern is not doubled.
         *
         * @param string $path_pattern Raw path pattern (e.g. "/wp-login.php" or "/*").
         * @param string $context      Context key (defaults to 'home'); unknown keys pass through unchanged.
         * @return string Context-prefixed path pattern ready to be placed inside href_matches.
         */
        protected function prefix_path_pattern(string $path_pattern, string $context = 'home'): string
        {
            if (!isset($this->contexts[$context])) {
                return $path_pattern;
            }

            // In the event that the context path contains a :, ? or # (which can cause the URL pattern parser to switch to another state, though only the latter 
            // two should be percent encoded anyway), we need to additionally enclose it in grouping braces. The final forward slash (trailingslashit ensures there is one) 
            // affects the meaning of the * wildcard, so is left outside the braces.
            $context_path = $this->contexts[$context];
            $escaped_context_path = $context_path;
            if (strcspn($context_path, ':?#') !== strlen($context_path)) {
                $escaped_context_path = '{' . substr($context_path, 0, -1) . '}/';
            }

            // If the path already starts with the context path (including '/'), remove it first since it is about to be added back.
            if (function_exists('str_starts_with') && str_starts_with($path_pattern, $context_path)) { //str_starts_with available only in php8
                $path_pattern = substr($path_pattern, strlen($context_path));
            } else if (substr($path_pattern, 0, strlen($context_path)) === $context_path) {
                $path_pattern = substr($path_pattern, strlen($context_path));
            }

            return $escaped_context_path . ltrim($path_pattern, '/');
        }

        /**
         * Escapes a string for use in a URL pattern component.
         *
         * Backslash-escapes the URL Pattern reserved characters + * ? : { } ( ) and \
         * so a literal path segment cannot accidentally be interpreted as a wildcard
         * or group boundary.
         *
         * @param string $str Raw string to escape.
         * @return string Escaped string safe to embed in a URL pattern.
         */
        protected function escape(string $str): string
        {
            return addcslashes($str, '+*?:{}()\\');
        }

    }
    new FASTPIXEL_Module_Speculation_Rules();
}
