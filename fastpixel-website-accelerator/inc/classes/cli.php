<?php
namespace FASTPIXEL;

defined('ABSPATH') || exit;

/**
 * WP-CLI commands for FastPixel Website Accelerator.
 *
 * The file is picked up by the regular classes autoloader, the guard below makes it a
 * no-op everywhere except an actual WP-CLI session (including the early drop-in context).
 *
 * Loaded by FASTPIXEL_Cache::load_classes() (include_once of inc/classes/*), which runs from
 * the FASTPIXEL_Cache constructor both in advanced-cache.php and in the regular plugin boot;
 * the !class_exists() part of the guard keeps the commands from being registered twice.
 * Commands registered at the bottom of the file:
 *   wp fastpixel purge | status | delete-cached | diag | exclude
 *
 * The backend controllers the commands use (FASTPIXEL_Backend_Cache, FASTPIXEL_Diag) are only
 * resolved when a command runs; inc/backend/autoload.php loads them unconditionally (not only
 * in wp-admin), so they are available under WP-CLI.
 *
 * @package FASTPIXEL
 */
if (defined('WP_CLI') && WP_CLI && class_exists('WP_CLI') && !class_exists('FASTPIXEL\FASTPIXEL_CLI')) {
    /**
     * WP-CLI command handlers. One public method per sub-command (the method docblocks are the
     * WP-CLI help/synopsis, so they must keep the `## OPTIONS` / `## EXAMPLES` format), plus
     * protected helpers. \WP_CLI::error() exits, so code after an error() call only runs in tests
     * that stub WP_CLI.
     */
    class FASTPIXEL_CLI
    {
        /** @var FASTPIXEL_Functions */
        protected $functions;

        /**
         * Resolves the FASTPIXEL_Functions singleton.
         */
        public function __construct()
        {
            $this->functions = FASTPIXEL_Functions::get_instance();
        }

        /**
         * Purges the FastPixel cache and requests fresh optimization.
         *
         * ## OPTIONS
         *
         * [<url>]
         * : Purge a single page by its full URL.
         *
         * [--all]
         * : Purge the whole cache.
         *
         * [--post=<id>]
         * : Purge a single post, page or term by its ID.
         *
         * [--no-request]
         * : With --all: invalidate the cache without immediately requesting re-optimization.
         *
         * ## EXAMPLES
         *
         *     wp fastpixel purge --all
         *     wp fastpixel purge --all --no-request
         *     wp fastpixel purge https://example.com/sample-page/
         *     wp fastpixel purge --post=123
         */
        /*
         * Precedence: --all (with or without --no-request) > --post > <url> > usage error.
         *  - --all              FASTPIXEL_Backend_Cache::purge_all(); error when it returns false
         *                       (cache dir missing).
         *  - --all --no-request purge_all_with_message_no_request(false) (no API request, no folder
         *                       removal, no flash notice); error when it returns false.
         *  - --post=<id>        resolves a post permalink first, then a term link (ids are ambiguous
         *                       across the two tables: an id that exists as both always hits the post),
         *                       then purge_cache_by_url().
         *  - <url>              normalize_full_url() then purge_cache_by_url().
         * purge_cache_by_url() returns false both for an excluded URL and for a failed API request,
         * hence the combined error wording.
         */
        public function purge($args, $assoc_args)
        {
            $backend_cache = FASTPIXEL_Backend_Cache::get_instance();
            if (isset($assoc_args['all'])) {
                if (isset($assoc_args['no-request'])) {
                    if ($backend_cache->purge_all_with_message_no_request(false) === false) {
                        \WP_CLI::error('Unable to invalidate: the cache directory does not exist.');
                    }
                    \WP_CLI::success('Cache invalidated. Pages will be re-optimized when visited.');
                    return;
                }
                if ($backend_cache->purge_all() === false) {
                    \WP_CLI::error('Unable to purge: the cache directory does not exist.');
                }
                \WP_CLI::success('Cache purged. Pages are now being re-optimized - this may take a few minutes.');
                return;
            }
            if (!empty($assoc_args['post'])) {
                $permalink = $this->get_object_permalink($assoc_args['post']);
                if (empty($permalink)) {
                    \WP_CLI::error('No post, page or term found with ID ' . $assoc_args['post'] . '.');
                }
                if ($backend_cache->purge_cache_by_url($permalink) === false) {
                    \WP_CLI::error('Purge failed for ' . $permalink . ' (the page may be excluded from caching).');
                }
                \WP_CLI::success('Purged: ' . $permalink);
                return;
            }
            if (!empty($args[0])) {
                $url = $this->normalize_full_url($args[0]);
                if ($backend_cache->purge_cache_by_url($url) === false) {
                    \WP_CLI::error('Purge failed for ' . $url . ' (the page may be excluded from caching).');
                }
                \WP_CLI::success('Purged: ' . $url);
                return;
            }
            \WP_CLI::error('Please provide a URL, --post=<id> or --all.');
        }

        /**
         * Shows the FastPixel cache status, globally or for a single URL.
         *
         * ## OPTIONS
         *
         * [<url>]
         * : Show the cache status of this URL instead of the global summary.
         *
         * ## EXAMPLES
         *
         *     wp fastpixel status
         *     wp fastpixel status https://example.com/sample-page/
         */
        /*
         * With a URL: table built from FASTPIXEL_Functions::check_post_cache_status() for the base
         * (desktop, no vary key) variant: cached / needs_refresh / cached_at / invalidated_at /
         * last_requested_at (UTC) / last_error.
         * Without: api_key_set, cache_dir, cache_dir_exists, cached_pages, cache_size (size_format),
         * serve_stale, display_cached_for_logged. cached_pages counts every index.html under the
         * cache dir, so _mobile / _vary_ variants and query-param directories each count as a page
         * (it is a count of cached files, not of distinct URLs) and stale pages are included.
         */
        public function status($args, $assoc_args)
        {
            if (!empty($args[0])) {
                $url = $this->normalize_full_url($args[0]);
                $status = $this->functions->check_post_cache_status($url);
                if (!is_array($status)) {
                    \WP_CLI::error('Unable to read the cache status for ' . $url . '.');
                }
                $rows = [
                    ['field' => 'url', 'value' => $url],
                    ['field' => 'cached', 'value' => !empty($status['have_cache']) ? 'yes' : 'no'],
                    ['field' => 'needs_refresh', 'value' => !empty($status['need_cache']) ? 'yes' : 'no'],
                    ['field' => 'cached_at', 'value' => $this->format_time($status, 'html_created_time')],
                    ['field' => 'invalidated_at', 'value' => $this->format_time($status, 'local_invalidation_time')],
                    ['field' => 'last_requested_at', 'value' => $this->format_time($status, 'last_cache_request_time')],
                    ['field' => 'last_error', 'value' => !empty($status['error']) ? (string) $status['error'] : 'none'],
                ];
                \WP_CLI\Utils\format_items('table', $rows, ['field', 'value']);
                return;
            }
            $cache_dir = $this->functions->get_cache_dir();
            $size = 0;
            $pages = 0;
            if (is_dir($cache_dir)) {
                try {
                    $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($cache_dir, \FilesystemIterator::SKIP_DOTS));
                    foreach ($iterator as $file) {
                        if ($file->isFile()) {
                            $size += $file->getSize();
                            if ($file->getFilename() === 'index.html') {
                                $pages++;
                            }
                        }
                    }
                } catch (\Exception $e) {
                    //unreadable entries are skipped, the summary stays best effort
                }
            }
            $rows = [
                ['field' => 'api_key_set', 'value' => $this->functions->get_option('fastpixel_api_key') ? 'yes' : 'no'],
                ['field' => 'cache_dir', 'value' => $cache_dir],
                ['field' => 'cache_dir_exists', 'value' => is_dir($cache_dir) ? 'yes' : 'no'],
                ['field' => 'cached_pages', 'value' => (string) $pages],
                ['field' => 'cache_size', 'value' => size_format($size)],
                ['field' => 'serve_stale', 'value' => $this->functions->get_option('fastpixel_serve_stale') ? 'on' : 'off'],
                ['field' => 'display_cached_for_logged', 'value' => $this->functions->get_option('fastpixel_display_cached_for_logged') ? 'on' : 'off'],
            ];
            \WP_CLI\Utils\format_items('table', $rows, ['field', 'value']);
        }

        /**
         * Deletes cached files without requesting re-optimization.
         *
         * ## OPTIONS
         *
         * [<url>]
         * : Delete the cached files of this URL.
         *
         * [--all]
         * : Delete all cached files.
         *
         * ## EXAMPLES
         *
         *     wp fastpixel delete-cached https://example.com/sample-page/
         *     wp fastpixel delete-cached --all
         */
        /*
         * --all: removes every host folder recursively. Not delete_cached_files(), that one
         * clears a single page and would only reach the homepage.
         *
         * <url>: deletes the cached files of that page (+ its variants).
         */
        public function delete_cached($args, $assoc_args)
        {
            if (isset($assoc_args['all'])) {
                $cache_dir = $this->functions->get_cache_dir();
                if (!is_dir($cache_dir)) {
                    \WP_CLI::error('The cache directory does not exist.');
                }
                global $wp_filesystem;
                if (empty($wp_filesystem)) {
                    require_once ABSPATH . '/wp-admin/includes/file.php';
                    WP_Filesystem();
                }
                if (empty($wp_filesystem)) {
                    \WP_CLI::error('Could not initialize the filesystem.');
                }
                $failed = [];
                $entries = scandir($cache_dir);
                if (is_array($entries)) {
                    foreach ($entries as $entry) {
                        //only host folders are removed, the config and invalidation files are kept
                        if (!in_array($entry, ['.', '..']) && is_dir($cache_dir . DIRECTORY_SEPARATOR . $entry)) {
                            if (!$wp_filesystem->rmdir($cache_dir . DIRECTORY_SEPARATOR . $entry, true)) {
                                $failed[] = $entry;
                            }
                        }
                    }
                }
                if (!empty($failed)) {
                    \WP_CLI::error('Could not delete: ' . implode(', ', $failed));
                }
                \WP_CLI::success('All cached files have been deleted.');
                return;
            }
            if (empty($args[0])) {
                \WP_CLI::error('Please provide a URL or use --all.');
            }
            $url = new FASTPIXEL_Url($this->normalize_full_url($args[0]));
            $this->functions->delete_cached_files($url->get_url_path());
            \WP_CLI::success('Deleted cached files for: ' . $url->get_url());
        }

        /**
         * Runs the FastPixel setup diagnostics.
         *
         * ## EXAMPLES
         *
         *     wp fastpixel diag
         */
        /*
         * Runs FASTPIXEL_Diag::run_activation_tests() (only the tests flagged as activation checks).
         * On failure prints a non-exiting error and halts with exit status 1.
         */
        public function diag($args, $assoc_args)
        {
            if (!class_exists('FASTPIXEL\FASTPIXEL_Diag')) {
                \WP_CLI::error('The diagnostics component is not available.');
            }
            $diag = FASTPIXEL_Diag::get_instance();
            if ($diag->run_activation_tests()) {
                \WP_CLI::success('All diagnostic checks passed.');
                return;
            }
            \WP_CLI::error('One or more diagnostic checks failed. Open the FastPixel Diagnostics tab in wp-admin for details.', false);
            \WP_CLI::halt(1);
        }

        /**
         * Manages page exclusions: pages excluded from optimization and caching.
         *
         * ## OPTIONS
         *
         * [<page>]
         * : The page to exclude: a full URL, a path like /checkout/ (the * wildcard is supported) or a slug.
         *
         * [--remove]
         * : Remove the given page from the exclusions instead of adding it.
         *
         * [--list]
         * : Show the current user defined exclusions.
         *
         * [--yes]
         * : Skip the confirmation when excluding the homepage.
         *
         * ## EXAMPLES
         *
         *     wp fastpixel exclude /checkout/
         *     wp fastpixel exclude sample-page
         *     wp fastpixel exclude "/landing/*"
         *     wp fastpixel exclude /checkout/ --remove
         *     wp fastpixel exclude --list
         */
        /*
         * Works on the fastpixel_exclusions option (one entry per line, same store as the settings
         * screen). Entries are compared case-insensitively and ignoring a trailing slash
         * (paths_match()).
         *  - --list    prints the entries (or a "none" line).
         *  - --remove  drops matching entries, saves, then purge_cache_by_url() on the path so the
         *              page is re-optimized; warning (no save) when nothing matched.
         *  - add       warning when already present; confirmation prompt for "/" (skipped by --yes);
         *              saves, then deletes the cached files of a non-wildcard path (wildcards only
         *              warn that matching files are not removed).
         * Paths are stored as the full URL path (see normalize_exclusion_path()), which is also what
         * FASTPIXEL_Excluded_Urls matches against.
         * The follow-up actions build their URL with path_to_url(), not home_url(): a stored path
         * already contains the home path, so prepending home_url() would double it on a
         * subdirectory install. Wildcard entries are skipped on both sides, there is no single
         * page to delete or to request.
         */
        public function exclude($args, $assoc_args)
        {
            $current = $this->get_exclusion_lines();
            if (isset($assoc_args['list'])) {
                if (empty($current)) {
                    \WP_CLI::line('No user defined page exclusions.');
                    return;
                }
                foreach ($current as $line) {
                    \WP_CLI::line($line);
                }
                return;
            }
            if (empty($args[0])) {
                \WP_CLI::error('Please provide a URL, path or slug (or use --list).');
            }
            $path = $this->normalize_exclusion_path($args[0]);
            if (isset($assoc_args['remove'])) {
                $remaining = [];
                $found = false;
                foreach ($current as $line) {
                    if ($this->paths_match($line, $path)) {
                        $found = true;
                        continue;
                    }
                    $remaining[] = $line;
                }
                if (!$found) {
                    \WP_CLI::warning('"' . $path . '" is not in the exclusion list. Use --list to see the current entries.');
                    return;
                }
                $this->save_exclusion_lines($remaining);
                //requesting fresh optimization so the page becomes cached again
                if (strpos($path, '*') === false) {
                    FASTPIXEL_Backend_Cache::get_instance()->purge_cache_by_url($this->path_to_url($path));
                } else {
                    \WP_CLI::warning('Wildcard exclusion removed. Matching pages are optimized again when they are next visited.');
                }
                \WP_CLI::success('Removed exclusion: ' . $path);
                return;
            }
            //adding an exclusion
            foreach ($current as $line) {
                if ($this->paths_match($line, $path)) {
                    \WP_CLI::warning('"' . $path . '" is already excluded.');
                    return;
                }
            }
            if ($path === '/') {
                \WP_CLI::confirm('This will exclude the homepage from optimization and caching. Are you sure?', $assoc_args);
            }
            $current[] = $path;
            $this->save_exclusion_lines($current);
            //deleting existing cached files for the new exclusion, mirroring the settings screen behavior
            if (strpos($path, '*') === false) {
                $exclude_url = new FASTPIXEL_Url($this->path_to_url($path));
                $this->functions->delete_cached_files($exclude_url->get_url_path());
            } else {
                \WP_CLI::warning('Wildcard exclusion added. Already cached pages matching it will stop being served but their files are removed only when they expire.');
            }
            \WP_CLI::success('Excluded: ' . $path);
        }

        /*
         * Helpers
         */

        /**
         * @return string[] Non-empty, trimmed lines of the fastpixel_exclusions option (stripslashes'd;
         *                  \r\n, \r and \n are all accepted as separators).
         */
        protected function get_exclusion_lines()
        {
            $raw = (string) $this->functions->get_option('fastpixel_exclusions', '');
            $lines = preg_split('/\r\n|\r|\n/', stripslashes($raw));
            $result = [];
            if (is_array($lines)) {
                foreach ($lines as $line) {
                    $line = trim($line);
                    if ($line !== '') {
                        $result[] = $line;
                    }
                }
            }
            return $result;
        }

        /**
         * Persists the exclusion list: the option gets the \r\n-joined lines through
         * sanitize_textarea_field(); config.json (read by advanced-cache.php before WordPress loads)
         * gets the whitespace-collapsed sanitize_text_field() version and is saved immediately.
         * Same format as FASTPIXEL_Functions::sync_exclusions_to_config(), which could be reused here.
         *
         * @param string[] $lines
         * @return void
         */
        protected function save_exclusion_lines($lines)
        {
            //the option keeps one entry per line, same as the settings screen textarea
            $joined = implode("\r\n", $lines);
            $this->functions->update_option('fastpixel_exclusions', sanitize_textarea_field($joined));
            //the early serving path reads the exclusions from the config file before wordpress
            //loads, so it has to be kept in sync here, the admin screen does this on settings save
            if (class_exists('FASTPIXEL\FASTPIXEL_Config_Model')) {
                $config = FASTPIXEL_Config_Model::get_instance();
                //the config file stores the value whitespace collapsed, same as the admin save path
                $config->set_option('fastpixel_exclusions', sanitize_text_field($joined));
                $config->save_file();
            }
        }

        /**
         * Turns user input into an exclusion entry:
         *  - http(s) URL           -> its path ('/' when empty; query string dropped)
         *  - starts with '/' or has '*' -> used as given with exactly one leading slash
         *  - otherwise (slug)      -> path of the permalink of the public post/page found by
         *                             get_page_by_path(); when none, warns and falls back to '/<slug>/'
         *
         * @param string $input
         * @return string
         */
        protected function normalize_exclusion_path($input)
        {
            $input = trim((string) $input);
            //full url: keep only the path
            if (preg_match('/^https?:\/\//i', $input)) {
                $path = (string) wp_parse_url($input, PHP_URL_PATH);
                return $path !== '' ? $path : '/';
            }
            //path or wildcard pattern: used as given, with a leading slash enforced
            if (strpos($input, '/') === 0 || strpos($input, '*') !== false) {
                return '/' . ltrim($input, '/');
            }
            //slug: resolving to the real permalink when possible
            $post = get_page_by_path($input, OBJECT, array_values(get_post_types(['public' => true])));
            if ($post instanceof \WP_Post) {
                $permalink = get_permalink($post);
                if (!empty($permalink)) {
                    $path = (string) wp_parse_url($permalink, PHP_URL_PATH);
                    if ($path !== '') {
                        return $path;
                    }
                }
            }
            \WP_CLI::warning('No published content found for slug "' . $input . '", using the path /' . $input . '/ as given.');
            return '/' . trim($input, '/') . '/';
        }

        /**
         * Case-insensitive path equality ignoring surrounding whitespace and trailing slashes
         * ('/' stays '/').
         *
         * @param string $a
         * @param string $b
         * @return bool
         */
        protected function paths_match($a, $b)
        {
            $normalize = function ($path) {
                $path = strtolower(trim((string) $path));
                return $path !== '/' ? rtrim($path, '/') : '/';
            };
            return $normalize($a) === $normalize($b);
        }

        /**
         * Builds an absolute URL from a stored exclusion path. The path already carries the home
         * path, so only the scheme, host and port of home_url() are put in front of it.
         *
         * @param string $path Full URL path, leading slash included.
         * @return string
         */
        protected function path_to_url($path)
        {
            $home = home_url();
            $port = wp_parse_url($home, PHP_URL_PORT);
            return wp_parse_url($home, PHP_URL_SCHEME) . '://' . wp_parse_url($home, PHP_URL_HOST)
                . (empty($port) ? '' : ':' . $port) . '/' . ltrim($path, '/');
        }

        /**
         * @param string $input Full http(s) URL (returned trimmed, untouched) or a path/slug
         *                      (joined to home_url() with exactly one slash).
         * @return string
         */
        protected function normalize_full_url($input)
        {
            $input = trim((string) $input);
            if (preg_match('/^https?:\/\//i', $input)) {
                return $input;
            }
            return rtrim(home_url(), '/') . '/' . ltrim($input, '/');
        }

        /**
         * Resolves an id to a URL: post permalink first (any post status), then term link.
         *
         * @param int|string $id
         * @return string|false False for ids <= 0 or when neither a post nor a term exists.
         */
        protected function get_object_permalink($id)
        {
            $id = (int) $id;
            if ($id <= 0) {
                return false;
            }
            $post = get_post($id);
            if ($post instanceof \WP_Post) {
                return get_permalink($post);
            }
            $term = get_term($id);
            if ($term instanceof \WP_Term && !is_wp_error($term)) {
                $link = get_term_link($term);
                if (!is_wp_error($link)) {
                    return $link;
                }
            }
            return false;
        }

        /**
         * @param array  $status Result of check_post_cache_status().
         * @param string $key    Timestamp key to format.
         * @return string 'Y-m-d H:i:s UTC', or '-' when the value is empty / non-numeric.
         */
        protected function format_time($status, $key)
        {
            if (empty($status[$key]) || !is_numeric($status[$key])) {
                return '-';
            }
            return gmdate('Y-m-d H:i:s', (int) $status[$key]) . ' UTC';
        }
    }

    $fastpixel_cli = new FASTPIXEL_CLI();
    \WP_CLI::add_command('fastpixel purge', [$fastpixel_cli, 'purge']);
    \WP_CLI::add_command('fastpixel status', [$fastpixel_cli, 'status']);
    \WP_CLI::add_command('fastpixel delete-cached', [$fastpixel_cli, 'delete_cached']);
    \WP_CLI::add_command('fastpixel diag', [$fastpixel_cli, 'diag']);
    \WP_CLI::add_command('fastpixel exclude', [$fastpixel_cli, 'exclude']);
}
