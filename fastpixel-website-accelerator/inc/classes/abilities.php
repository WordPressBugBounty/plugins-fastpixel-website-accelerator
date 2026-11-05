<?php
namespace FASTPIXEL;

defined('ABSPATH') || exit;

/**
 * FastPixel abilities for the WordPress Abilities API.
 *
 * What it does
 *   Describes the main FastPixel actions (check the cache, purge it, manage exclusions,
 *   run diagnostics) as WordPress "abilities". With the MCP Adapter plugin installed, AI
 *   assistants can then discover and use them as tools. The abilities are also available
 *   over REST, under `wp-abilities/v1`.
 *
 * Requirements
 *   - WordPress 6.9 or newer, where the Abilities API is part of core (or an older
 *     WordPress with the Abilities API plugin installed).
 *   - On older WordPress versions there is no Abilities API, so nothing gets registered
 *     and the plugin works exactly as before.
 *   - The MCP Adapter plugin, if the abilities should be reachable by AI clients. Every
 *     ability is marked `mcp.public`, so the adapter's default server picks it up.
 *
 * Who can use them
 *   Only users with `manage_options`, the same users who can open the FastPixel settings.
 *
 * The abilities (category `fastpixel`)
 *   fastpixel/get-cache-status       overall cache summary and hit/miss stats   (read only)
 *   fastpixel/get-page-cache-status  cache status of a single page               (read only)
 *   fastpixel/purge-cache            purge one page, post or term, or everything
 *   fastpixel/list-exclusions        pages excluded from caching                 (read only)
 *   fastpixel/add-exclusion          exclude a page from optimization and caching
 *   fastpixel/remove-exclusion       remove a page exclusion
 *   fastpixel/run-diagnostics        run the setup diagnostics                   (read only)
 *
 * Good to know
 *   - The abilities do the same as the `wp fastpixel` commands (inc/classes/cli.php) and
 *     call the same backend methods. Reading the user input (URLs, paths, slugs, post IDs)
 *     and the exclusion list is shared with the CLI through FASTPIXEL_Command_Helpers
 *     (inc/classes/command-helpers.php), so both always behave the same.
 *   - This file is loaded automatically with the rest of inc/classes/ by
 *     FASTPIXEL_Cache::load_classes().
 *
 * @package FASTPIXEL
 */
if (!class_exists('FASTPIXEL\FASTPIXEL_Abilities')) {
    /**
     * Registers the abilities and implements their execute callbacks. The callbacks return a
     * plain array matching the ability's output schema, or a \WP_Error.
     */
    class FASTPIXEL_Abilities
    {
        /** @var self|null Singleton instance. */
        public static $instance;

        /** @var FASTPIXEL_Functions */
        protected $functions;

        /**
         * Hooks the category and ability registration into the Abilities API init actions.
         */
        public function __construct()
        {
            self::$instance = $this;
            $this->functions = FASTPIXEL_Functions::get_instance();
            add_action('wp_abilities_api_categories_init', [$this, 'register_category']);
            add_action('wp_abilities_api_init', [$this, 'register_abilities']);
        }

        /**
         * @return self Singleton accessor.
         */
        public static function get_instance()
        {
            if (empty(self::$instance)) {
                self::$instance = new FASTPIXEL_Abilities();
            }
            return self::$instance;
        }

        /**
         * `wp_abilities_api_categories_init` callback: registers the `fastpixel` category.
         *
         * @return void
         */
        public function register_category()
        {
            if (!function_exists('wp_register_ability_category')) {
                return;
            }
            wp_register_ability_category('fastpixel', [
                'label'       => esc_html__('FastPixel', 'fastpixel-website-accelerator'),
                'description' => esc_html__('Page cache and optimization management for FastPixel Website Accelerator.', 'fastpixel-website-accelerator'),
            ]);
        }

        /**
         * `wp_abilities_api_init` callback: registers every ability returned by get_abilities().
         *
         * @return void
         */
        public function register_abilities()
        {
            if (!function_exists('wp_register_ability')) {
                return;
            }
            foreach ($this->get_abilities() as $name => $args) {
                wp_register_ability($name, $args);
            }
        }

        /**
         * Permission callback shared by all abilities.
         *
         * @return bool True when the current user can manage options.
         */
        public function check_permission()
        {
            return current_user_can('manage_options');
        }

        /**
         * Ability definitions keyed by ability name.
         *
         * Each one gets the `fastpixel` category, check_permission() and a `meta` block with
         * `show_in_rest`, the given annotations and `mcp.public`. The `fastpixel/abilities/mcp_public`
         * filter (bool, ability name) can hide single abilities from the MCP Adapter.
         *
         * @return array<string,array>
         */
        public function get_abilities()
        {
            $url_property = [
                'type'        => 'string',
                'description' => __('Full URL of the page, or a path relative to the site home (e.g. /sample-page/).', 'fastpixel-website-accelerator'),
            ];
            $page_property = [
                'type'        => 'string',
                'description' => __('The page: a full URL, a path like /checkout/ (the * wildcard is supported) or a post slug.', 'fastpixel-website-accelerator'),
            ];
            $exclusions_output = [
                'type'       => 'object',
                'properties' => [
                    'exclusions' => ['type' => 'array', 'items' => ['type' => 'string']],
                ],
            ];
            $exclusion_change_output = [
                'type'       => 'object',
                'properties' => [
                    'path'       => ['type' => 'string'],
                    'changed'    => ['type' => 'boolean'],
                    'message'    => ['type' => 'string'],
                    'exclusions' => ['type' => 'array', 'items' => ['type' => 'string']],
                ],
            ];
            $time_property = [
                'type'        => ['string', 'null'],
                'description' => __('UTC time in ISO 8601 format, null when unknown.', 'fastpixel-website-accelerator'),
            ];

            $abilities = [
                'fastpixel/get-cache-status'      => [
                    'label'            => __('Get FastPixel cache status', 'fastpixel-website-accelerator'),
                    'description'      => __('Returns a summary of the FastPixel page cache: whether the API key is set, number of cached pages, cache size, cache hit/miss statistics and the main cache settings.', 'fastpixel-website-accelerator'),
                    'output_schema'    => [
                        'type'       => 'object',
                        'properties' => [
                            'api_key_set'               => ['type' => 'boolean'],
                            'cache_dir_exists'          => ['type' => 'boolean'],
                            'cached_pages'              => ['type' => 'integer', 'description' => __('Number of cached files, each mobile / vary / query variant counts separately.', 'fastpixel-website-accelerator')],
                            'cache_size_bytes'          => ['type' => 'integer'],
                            'cache_size'                => ['type' => 'string'],
                            'serve_stale'               => ['type' => 'boolean'],
                            'display_cached_for_logged' => ['type' => 'boolean'],
                            'hits'                      => ['type' => 'integer'],
                            'misses'                    => ['type' => 'integer'],
                            'hit_ratio'                 => ['type' => 'number', 'description' => __('Cache hit ratio in percent.', 'fastpixel-website-accelerator')],
                        ],
                    ],
                    'execute_callback' => [$this, 'get_cache_status'],
                    'annotations'      => ['readonly' => true, 'destructive' => false, 'idempotent' => true],
                ],
                'fastpixel/get-page-cache-status' => [
                    'label'            => __('Get FastPixel page cache status', 'fastpixel-website-accelerator'),
                    'description'      => __('Returns the cache status of a single page (desktop version): whether it is cached, whether it needs a refresh, the relevant timestamps and the last optimization error.', 'fastpixel-website-accelerator'),
                    'input_schema'     => [
                        'type'                 => 'object',
                        'properties'           => ['url' => $url_property],
                        'required'             => ['url'],
                        'additionalProperties' => false,
                    ],
                    'output_schema'    => [
                        'type'       => 'object',
                        'properties' => [
                            'url'               => ['type' => 'string'],
                            'cached'            => ['type' => 'boolean'],
                            'needs_refresh'     => ['type' => 'boolean'],
                            'cached_at'         => $time_property,
                            'invalidated_at'    => $time_property,
                            'last_requested_at' => $time_property,
                            'last_error'        => ['type' => ['string', 'null']],
                        ],
                    ],
                    'execute_callback' => [$this, 'get_page_cache_status'],
                    'annotations'      => ['readonly' => true, 'destructive' => false, 'idempotent' => true],
                ],
                'fastpixel/purge-cache'           => [
                    'label'            => __('Purge FastPixel cache', 'fastpixel-website-accelerator'),
                    'description'      => __('Purges the FastPixel cache of one page (by URL or by post / term ID) or of the whole site, and requests fresh optimization. Provide exactly one of url, post_id or all.', 'fastpixel-website-accelerator'),
                    'input_schema'     => [
                        'type'                 => 'object',
                        'properties'           => [
                            'url'                  => $url_property,
                            'post_id'              => ['type' => 'integer', 'minimum' => 1, 'description' => __('ID of a post, page or term to purge.', 'fastpixel-website-accelerator')],
                            'all'                  => ['type' => 'boolean', 'description' => __('Purge the whole cache.', 'fastpixel-website-accelerator')],
                            'request_optimization' => ['type' => 'boolean', 'default' => true, 'description' => __('Only with all: when false, the cache is invalidated and pages are re-optimized when they are next visited.', 'fastpixel-website-accelerator')],
                        ],
                        'additionalProperties' => false,
                    ],
                    'output_schema'    => [
                        'type'       => 'object',
                        'properties' => [
                            'scope'   => ['type' => 'string', 'enum' => ['all', 'page']],
                            'url'     => ['type' => ['string', 'null']],
                            'message' => ['type' => 'string'],
                        ],
                    ],
                    'execute_callback' => [$this, 'purge_cache'],
                    'annotations'      => ['readonly' => false, 'destructive' => false, 'idempotent' => true],
                ],
                'fastpixel/list-exclusions'       => [
                    'label'            => __('List FastPixel page exclusions', 'fastpixel-website-accelerator'),
                    'description'      => __('Returns the user defined pages excluded from FastPixel optimization and caching (paths, * wildcards allowed).', 'fastpixel-website-accelerator'),
                    'output_schema'    => $exclusions_output,
                    'execute_callback' => [$this, 'list_exclusions'],
                    'annotations'      => ['readonly' => true, 'destructive' => false, 'idempotent' => true],
                ],
                'fastpixel/add-exclusion'         => [
                    'label'            => __('Add a FastPixel page exclusion', 'fastpixel-website-accelerator'),
                    'description'      => __('Excludes a page from FastPixel optimization and caching and deletes its cached files. Excluding the homepage requires confirm_homepage.', 'fastpixel-website-accelerator'),
                    'input_schema'     => [
                        'type'                 => 'object',
                        'properties'           => [
                            'page'             => $page_property,
                            'confirm_homepage' => ['type' => 'boolean', 'default' => false, 'description' => __('Must be true to exclude the homepage.', 'fastpixel-website-accelerator')],
                        ],
                        'required'             => ['page'],
                        'additionalProperties' => false,
                    ],
                    'output_schema'    => $exclusion_change_output,
                    'execute_callback' => [$this, 'add_exclusion'],
                    'annotations'      => ['readonly' => false, 'destructive' => false, 'idempotent' => true],
                ],
                'fastpixel/remove-exclusion'      => [
                    'label'            => __('Remove a FastPixel page exclusion', 'fastpixel-website-accelerator'),
                    'description'      => __('Removes a page from the FastPixel exclusions and requests fresh optimization for it.', 'fastpixel-website-accelerator'),
                    'input_schema'     => [
                        'type'                 => 'object',
                        'properties'           => ['page' => $page_property],
                        'required'             => ['page'],
                        'additionalProperties' => false,
                    ],
                    'output_schema'    => $exclusion_change_output,
                    'execute_callback' => [$this, 'remove_exclusion'],
                    'annotations'      => ['readonly' => false, 'destructive' => false, 'idempotent' => true],
                ],
                'fastpixel/run-diagnostics'       => [
                    'label'            => __('Run FastPixel diagnostics', 'fastpixel-website-accelerator'),
                    'description'      => __('Runs the FastPixel setup diagnostics (drop-in, wp-config, REST endpoints, API key, conflicting plugins, ...) and returns the result of every check.', 'fastpixel-website-accelerator'),
                    'output_schema'    => [
                        'type'       => 'object',
                        'properties' => [
                            'passed' => ['type' => 'boolean'],
                            'tests'  => [
                                'type'  => 'array',
                                'items' => [
                                    'type'       => 'object',
                                    'properties' => [
                                        'name'     => ['type' => 'string'],
                                        'passed'   => ['type' => 'boolean'],
                                        'messages' => ['type' => 'array', 'items' => ['type' => 'string']],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    'execute_callback' => [$this, 'run_diagnostics'],
                    'annotations'      => ['readonly' => true, 'destructive' => false, 'idempotent' => true],
                ],
            ];

            foreach ($abilities as $name => $args) {
                $annotations = $args['annotations'];
                unset($args['annotations']);
                $args['category'] = 'fastpixel';
                $args['permission_callback'] = [$this, 'check_permission'];
                $args['meta'] = [
                    'show_in_rest' => true,
                    'annotations'  => $annotations,
                    'mcp'          => [
                        'public' => (bool) apply_filters('fastpixel/abilities/mcp_public', true, $name),
                        'type'   => 'tool',
                    ],
                ];
                $abilities[$name] = $args;
            }
            return $abilities;
        }

        /*
         * Execute callbacks
         */

        /**
         * fastpixel/get-cache-status: FASTPIXEL_Command_Helpers::get_cache_summary() (the same
         * numbers as `wp fastpixel status`), the main cache settings and the hit/miss stats.
         *
         * @return array
         */
        public function get_cache_status()
        {
            $summary = FASTPIXEL_Command_Helpers::get_cache_summary();
            $stats = ['hits' => 0, 'misses' => 0, 'hit_ratio' => 0];
            if (class_exists('FASTPIXEL\FASTPIXEL_Stats')) {
                $stats = array_merge($stats, (array) FASTPIXEL_Stats::get_instance()->get_stats());
            }
            return [
                'api_key_set'               => (bool) $this->functions->get_option('fastpixel_api_key'),
                'cache_dir_exists'          => $summary['exists'],
                'cached_pages'              => $summary['pages'],
                'cache_size_bytes'          => $summary['size'],
                'cache_size'                => (string) size_format($summary['size']),
                'serve_stale'               => (bool) $this->functions->get_option('fastpixel_serve_stale'),
                'display_cached_for_logged' => (bool) $this->functions->get_option('fastpixel_display_cached_for_logged'),
                'hits'                      => (int) $stats['hits'],
                'misses'                    => (int) $stats['misses'],
                'hit_ratio'                 => (float) $stats['hit_ratio'],
            ];
        }

        /**
         * fastpixel/get-page-cache-status: check_post_cache_status() of the base (desktop, no vary
         * key) variant.
         *
         * @param array $input `url` (full URL or path).
         * @return array|\WP_Error
         */
        public function get_page_cache_status($input = [])
        {
            $input = (array) $input;
            if (empty($input['url']) || !is_string($input['url'])) {
                return new \WP_Error('fastpixel_missing_url', __('Please provide a URL.', 'fastpixel-website-accelerator'));
            }
            $url = FASTPIXEL_Command_Helpers::normalize_full_url($input['url']);
            $status = $this->functions->check_post_cache_status($url);
            if (!is_array($status)) {
                return new \WP_Error('fastpixel_status_unavailable', __('Unable to read the cache status of this URL.', 'fastpixel-website-accelerator'));
            }
            return [
                'url'               => $url,
                'cached'            => !empty($status['have_cache']),
                'needs_refresh'     => !empty($status['need_cache']),
                'cached_at'         => $this->format_time($status, 'html_created_time'),
                'invalidated_at'    => $this->format_time($status, 'local_invalidation_time'),
                'last_requested_at' => $this->format_time($status, 'last_cache_request_time'),
                'last_error'        => !empty($status['error']) ? (string) $status['error'] : null,
            ];
        }

        /**
         * fastpixel/purge-cache. Exactly one of all / post_id / url is accepted:
         *  - all: FASTPIXEL_Backend_Cache::purge_all(), or with request_optimization=false
         *         purge_all_with_message_no_request(false); both return false when the cache
         *         dir is missing.
         *  - post_id: post permalink first, then term link, then purge_cache_by_url().
         *  - url: normalize_full_url() then purge_cache_by_url(), which returns false both for
         *         an excluded URL and for a failed API request.
         *
         * @param array $input
         * @return array|\WP_Error
         */
        public function purge_cache($input = [])
        {
            $input = (array) $input;
            $all = !empty($input['all']);
            $post_id = isset($input['post_id']) ? (int) $input['post_id'] : 0;
            $url = isset($input['url']) && is_string($input['url']) ? trim($input['url']) : '';
            if ((int) $all + (int) ($post_id > 0) + (int) ($url !== '') !== 1) {
                return new \WP_Error('fastpixel_invalid_purge_target', __('Provide exactly one of url, post_id or all.', 'fastpixel-website-accelerator'));
            }
            if (!class_exists('FASTPIXEL\FASTPIXEL_Backend_Cache')) {
                return new \WP_Error('fastpixel_unavailable', __('The FastPixel cache component is not available.', 'fastpixel-website-accelerator'));
            }
            $backend_cache = FASTPIXEL_Backend_Cache::get_instance();
            if ($all) {
                if (isset($input['request_optimization']) && $input['request_optimization'] === false) {
                    if ($backend_cache->purge_all_with_message_no_request(false) === false) {
                        return new \WP_Error('fastpixel_purge_failed', __('Unable to invalidate: the cache directory does not exist.', 'fastpixel-website-accelerator'));
                    }
                    return ['scope' => 'all', 'url' => null, 'message' => __('Cache invalidated. Pages will be re-optimized when visited.', 'fastpixel-website-accelerator')];
                }
                if ($backend_cache->purge_all() === false) {
                    return new \WP_Error('fastpixel_purge_failed', __('Unable to purge: the cache directory does not exist.', 'fastpixel-website-accelerator'));
                }
                return ['scope' => 'all', 'url' => null, 'message' => __('Cache purged. Pages are now being re-optimized, this may take a few minutes.', 'fastpixel-website-accelerator')];
            }
            if ($post_id > 0) {
                $url = FASTPIXEL_Command_Helpers::get_object_permalink($post_id);
                if (empty($url)) {
                    /* translators: %d: post or term ID */
                    return new \WP_Error('fastpixel_object_not_found', sprintf(__('No post, page or term found with ID %d.', 'fastpixel-website-accelerator'), $post_id));
                }
            } else {
                $url = FASTPIXEL_Command_Helpers::normalize_full_url($url);
            }
            if ($backend_cache->purge_cache_by_url($url) === false) {
                /* translators: %s: page URL */
                return new \WP_Error('fastpixel_purge_failed', sprintf(__('Purge failed for %s (the page may be excluded from caching).', 'fastpixel-website-accelerator'), $url));
            }
            /* translators: %s: page URL */
            return ['scope' => 'page', 'url' => $url, 'message' => sprintf(__('Purged: %s', 'fastpixel-website-accelerator'), $url)];
        }

        /**
         * fastpixel/list-exclusions.
         *
         * @return array
         */
        public function list_exclusions()
        {
            return ['exclusions' => FASTPIXEL_Command_Helpers::get_exclusion_lines()];
        }

        /**
         * fastpixel/add-exclusion. Same behaviour as `wp fastpixel exclude <page>`: no change when
         * the path is already excluded, the homepage needs confirm_homepage, and the cached files
         * of a non-wildcard path are deleted after saving.
         *
         * @param array $input `page`, optional `confirm_homepage`.
         * @return array|\WP_Error
         */
        public function add_exclusion($input = [])
        {
            $input = (array) $input;
            if (empty($input['page']) || !is_string($input['page']) || trim($input['page']) === '') {
                return new \WP_Error('fastpixel_missing_page', __('Please provide a URL, path or slug.', 'fastpixel-website-accelerator'));
            }
            $path = FASTPIXEL_Command_Helpers::normalize_exclusion_path($input['page']);
            $current = FASTPIXEL_Command_Helpers::get_exclusion_lines();
            foreach ($current as $line) {
                if (FASTPIXEL_Command_Helpers::paths_match($line, $path)) {
                    /* translators: %s: page path */
                    return $this->exclusion_result($path, false, sprintf(__('"%s" is already excluded.', 'fastpixel-website-accelerator'), $path), $current);
                }
            }
            if ($path === '/' && empty($input['confirm_homepage'])) {
                return new \WP_Error('fastpixel_confirm_homepage', __('Excluding the homepage disables optimization and caching for it. Call again with confirm_homepage set to true to proceed.', 'fastpixel-website-accelerator'));
            }
            $current[] = $path;
            FASTPIXEL_Command_Helpers::save_exclusion_lines($current);
            if (strpos($path, '*') === false) {
                $exclude_url = new FASTPIXEL_Url(FASTPIXEL_Command_Helpers::path_to_url($path));
                $this->functions->delete_cached_files($exclude_url->get_url_path());
                /* translators: %s: page path */
                $message = sprintf(__('Excluded: %s', 'fastpixel-website-accelerator'), $path);
            } else {
                /* translators: %s: page path */
                $message = sprintf(__('Excluded: %s. Already cached pages matching the wildcard stop being served, their files are removed when they expire.', 'fastpixel-website-accelerator'), $path);
            }
            return $this->exclusion_result($path, true, $message, $current);
        }

        /**
         * fastpixel/remove-exclusion. Drops every matching entry, saves, then requests fresh
         * optimization of a non-wildcard path through purge_cache_by_url().
         *
         * @param array $input `page`.
         * @return array|\WP_Error
         */
        public function remove_exclusion($input = [])
        {
            $input = (array) $input;
            if (empty($input['page']) || !is_string($input['page']) || trim($input['page']) === '') {
                return new \WP_Error('fastpixel_missing_page', __('Please provide a URL, path or slug.', 'fastpixel-website-accelerator'));
            }
            $path = FASTPIXEL_Command_Helpers::normalize_exclusion_path($input['page']);
            $current = FASTPIXEL_Command_Helpers::get_exclusion_lines();
            $remaining = [];
            foreach ($current as $line) {
                if (!FASTPIXEL_Command_Helpers::paths_match($line, $path)) {
                    $remaining[] = $line;
                }
            }
            if (count($remaining) === count($current)) {
                /* translators: %s: page path */
                return $this->exclusion_result($path, false, sprintf(__('"%s" is not in the exclusion list.', 'fastpixel-website-accelerator'), $path), $current);
            }
            FASTPIXEL_Command_Helpers::save_exclusion_lines($remaining);
            if (strpos($path, '*') === false) {
                if (class_exists('FASTPIXEL\FASTPIXEL_Backend_Cache')) {
                    FASTPIXEL_Backend_Cache::get_instance()->purge_cache_by_url(FASTPIXEL_Command_Helpers::path_to_url($path));
                }
                /* translators: %s: page path */
                $message = sprintf(__('Removed exclusion: %s', 'fastpixel-website-accelerator'), $path);
            } else {
                /* translators: %s: page path */
                $message = sprintf(__('Removed exclusion: %s. Matching pages are optimized again when they are next visited.', 'fastpixel-website-accelerator'), $path);
            }
            return $this->exclusion_result($path, true, $message, $remaining);
        }

        /**
         * fastpixel/run-diagnostics. Runs the tests shown on the Diagnostics tab
         * (FASTPIXEL_Diag::run_tests(), only when they did not already run in this request, as
         * every run appends to the results) and returns name / status / plain text messages.
         *
         * @return array|\WP_Error
         */
        public function run_diagnostics()
        {
            if (!class_exists('FASTPIXEL\FASTPIXEL_Diag')) {
                return new \WP_Error('fastpixel_unavailable', __('The diagnostics component is not available.', 'fastpixel-website-accelerator'));
            }
            $diag = FASTPIXEL_Diag::get_instance();
            if (empty($diag->get_tests_results())) {
                $diag->run_tests();
            }
            $tests = [];
            $passed = true;
            foreach ((array) $diag->get_tests_results() as $result) {
                $messages = [];
                if (!empty($result['notification_messages']) && is_array($result['notification_messages'])) {
                    foreach ($result['notification_messages'] as $message) {
                        if (is_string($message)) {
                            $messages[] = trim(wp_strip_all_tags($message));
                        }
                    }
                }
                $test_passed = !empty($result['status']);
                $passed = $passed && $test_passed;
                $tests[] = [
                    'name'     => isset($result['name']) ? (string) $result['name'] : '',
                    'passed'   => $test_passed,
                    'messages' => array_values(array_filter($messages, 'strlen')),
                ];
            }
            return ['passed' => $passed, 'tests' => $tests];
        }

        /*
         * Helpers (reading the user input is done by FASTPIXEL_Command_Helpers)
         */

        /**
         * @param string   $path
         * @param bool     $changed
         * @param string   $message
         * @param string[] $exclusions
         * @return array Output of the add / remove exclusion abilities.
         */
        protected function exclusion_result($path, $changed, $message, $exclusions)
        {
            return [
                'path'       => $path,
                'changed'    => $changed,
                'message'    => $message,
                'exclusions' => array_values($exclusions),
            ];
        }

        /**
         * @param array  $status Result of check_post_cache_status().
         * @param string $key
         * @return string|null ISO 8601 UTC time, null when the value is empty / non-numeric.
         */
        protected function format_time($status, $key)
        {
            if (empty($status[$key]) || !is_numeric($status[$key])) {
                return null;
            }
            return gmdate('c', (int) $status[$key]);
        }
    }

    new FASTPIXEL_Abilities();
}
