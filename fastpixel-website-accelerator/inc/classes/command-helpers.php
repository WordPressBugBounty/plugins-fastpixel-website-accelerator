<?php
namespace FASTPIXEL;

defined('ABSPATH') || exit;

/**
 * Helpers shared by the WP-CLI commands (inc/classes/cli.php) and the abilities
 * (inc/classes/abilities.php).
 *
 * Both take a page from the user (a URL, a path, a slug or a post / term ID) and work on the
 * same data: the user defined page exclusions and the cache directory. The rules for reading
 * that input live here once, so `wp fastpixel exclude /checkout/` and the
 * `fastpixel/add-exclusion` ability always store the same entry.
 *
 * Static methods only, the class keeps no state. Loaded with the rest of inc/classes/ by
 * FASTPIXEL_Cache::load_classes(); the callers only use it at run time, so the load order
 * inside the directory doesn't matter.
 *
 * @package FASTPIXEL
 */
if (!class_exists('FASTPIXEL\FASTPIXEL_Command_Helpers')) {
    class FASTPIXEL_Command_Helpers
    {
        /**
         * @return string[] Non-empty, trimmed lines of the fastpixel_exclusions option (stripslashes'd;
         *                  \r\n, \r and \n are all accepted as separators).
         */
        public static function get_exclusion_lines()
        {
            $raw = (string) FASTPIXEL_Functions::get_instance()->get_option('fastpixel_exclusions', '');
            $lines = FASTPIXEL_Functions::get_instance()->split_lines(stripslashes($raw));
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
         * Saves the exclusion list: the option gets the \r\n-joined lines through
         * sanitize_textarea_field(), one entry per line like the settings screen textarea.
         * config.json, which advanced-cache.php reads before WordPress loads, is updated right
         * away through FASTPIXEL_Functions::sync_exclusions_to_config().
         *
         * @param string[] $lines
         * @return void
         */
        public static function save_exclusion_lines($lines)
        {
            $functions = FASTPIXEL_Functions::get_instance();
            $functions->update_option('fastpixel_exclusions', sanitize_textarea_field(implode("\r\n", $lines)));
            $functions->sync_exclusions_to_config();
        }

        /**
         * Turns user input into an exclusion entry:
         *  - http(s) URL                -> its path ('/' when empty; query string dropped)
         *  - starts with '/' or has '*' -> used as given with exactly one leading slash
         *  - otherwise (slug)           -> path of the permalink of the public post/page found by
         *                                  get_page_by_path(); when none, '/<slug>/'
         *
         * @param string    $input
         * @param bool|null $slug_not_found Set to true when the input was a slug without matching
         *                                  content (so the caller can warn), false otherwise.
         * @return string Full URL path, which is what FASTPIXEL_Excluded_Urls matches against.
         */
        public static function normalize_exclusion_path($input, &$slug_not_found = null)
        {
            $slug_not_found = false;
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
            $slug_not_found = true;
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
        public static function paths_match($a, $b)
        {
            $normalize = function ($path) {
                $path = strtolower(trim((string) $path));
                return $path !== '/' ? rtrim($path, '/') : '/';
            };
            return $normalize($a) === $normalize($b);
        }

        /**
         * Builds an absolute URL from a stored exclusion path. The path already carries the home
         * path, so only the scheme, host and port of home_url() are put in front of it (prepending
         * the whole home_url() would double the home path on a subdirectory install).
         *
         * @param string $path Full URL path, leading slash included.
         * @return string
         */
        public static function path_to_url($path)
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
        public static function normalize_full_url($input)
        {
            $input = trim((string) $input);
            if (preg_match('/^https?:\/\//i', $input)) {
                return $input;
            }
            return rtrim(home_url(), '/') . '/' . ltrim($input, '/');
        }

        /**
         * Resolves an id to a URL: post permalink first (any post status), then term link. Ids are
         * ambiguous across the two tables, an id that exists as both always resolves to the post.
         *
         * @param int|string $id
         * @return string|false False for ids <= 0 or when neither a post nor a term exists.
         */
        public static function get_object_permalink($id)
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
         * Walks the cache directory, best effort (unreadable entries are skipped).
         *
         * `pages` counts every index.html, so _mobile / _vary_ variants and query-param
         * directories each count as a page (it is a count of cached files, not of distinct
         * URLs) and stale pages are included.
         *
         * @return array{cache_dir:string,exists:bool,pages:int,size:int} size in bytes.
         */
        public static function get_cache_summary()
        {
            $cache_dir = FASTPIXEL_Functions::get_instance()->get_cache_dir();
            $exists = is_dir($cache_dir);
            $size = 0;
            $pages = 0;
            if ($exists) {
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
            return [
                'cache_dir' => $cache_dir,
                'exists'    => $exists,
                'pages'     => $pages,
                'size'      => (int) $size,
            ];
        }
    }
}
