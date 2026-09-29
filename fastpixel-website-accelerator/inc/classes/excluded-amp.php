<?php
/**
 * Excludes AMP endpoints and AMP validation requests from the page cache.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Exclude_Amp')) {
    /**
     * AMP exclusion rule.
     *
     * Marks a request as excluded when:
     *  - the AMP plugin reports the current request as an AMP endpoint
     *    (is_amp_endpoint()), or
     *  - the request path contains the "amp_validated_url" or "amp_validate"
     *    tokens produced by the AMP validation flow.
     *
     * Also injects the "amp_validated_url" post type into the list of post
     * types excluded from cache-request checks and single-post purges so AMP
     * validator posts are never cached or purged as normal content.
     *
     * Hooks registered (all in the constructor):
     *  - fastpixel/init/excluded                                       (priority 10)
     *  - fastpixel/is_cache_request_allowed/excluded                   (priority 10)
     *  - fastpixel/is_cache_request_allowed/excluded/post_types        (priority 10)
     *  - fastpixel/backend/purge/single/post/excluded_post_types       (priority 10)
     *
     * The file self-instantiates a single instance at the bottom on include.
     */
    class FASTPIXEL_Exclude_Amp {
        /**
         * Registers the exclusion filters.
         */
        public function __construct() {
            add_filter('fastpixel/init/excluded', [$this, 'check_is_exclusion'], 10, 2);
            add_filter('fastpixel/is_cache_request_allowed/excluded', [$this, 'check_is_exclusion'], 10, 2);
            add_filter('fastpixel/is_cache_request_allowed/excluded/post_types', [$this, 'exclude_post_type']);
            add_filter('fastpixel/backend/purge/single/post/excluded_post_types', [$this, 'exclude_post_type']);
        }

        /**
         * Filter callback that decides whether the current request is an AMP
         * endpoint or an AMP validation URL and therefore must bypass the
         * cache.
         *
         * @param bool             $status Current exclusion status; short-circuits when already true.
         * @param FASTPIXEL_Url    $url    URL wrapper for the current request.
         * @return bool|null True when the request is AMP-related, otherwise the incoming $status
         *                   or an implicit null when no rule matches.
         */
        public function check_is_exclusion($status, $url) {
            if ($status) {
                return $status;
            }
            if (\function_exists('is_amp_endpoint') && \is_amp_endpoint()) {
                return true;
            }
            //checking also path
            $request_url_path = $url->get_url_path();
            if (preg_match('/amp_validated_url/i', $request_url_path) ||
                preg_match('/amp_validate/i', $request_url_path)) {
                return true;
            }
            return false;
        }

        /**
         * Appends the AMP validator post type to a list of excluded post types.
         *
         * @param string[] $post_types Existing excluded post type slugs.
         * @return string[] The list with "amp_validated_url" appended.
         */
        public function exclude_post_type($post_types) {
            $post_types[] = 'amp_validated_url';
            return $post_types;
        }
    }
    new FASTPIXEL_Exclude_Amp();
}
