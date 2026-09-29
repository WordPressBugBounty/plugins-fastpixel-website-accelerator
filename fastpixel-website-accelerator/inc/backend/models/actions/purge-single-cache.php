<?php
/**
 * "Purge single item cache" admin-post action.
 *
 * Purges the cache entry for one URL: the homepage, a taxonomy term, an
 * author archive, a post-type archive, or a specific post/page identified
 * by numeric id. Requires manage_options and the `fastpixel_purge_cache`
 * nonce; wp_die() on failure.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

use FASTPIXEL\FASTPIXEL_Backend_Cache;
use FASTPIXEL\FASTPIXEL_Notices;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Action_Fastpixel_Purge_Single_Cache')) {
    /**
     * Concrete action model that purges a single URL from the cache.
     */
    class FASTPIXEL_Action_Fastpixel_Purge_Single_Cache extends FASTPIXEL_Action_Model {

        /**
         * @var FASTPIXEL_Backend_Cache
         */
        private $backend_cache;

        /**
         * @var FASTPIXEL_Notices
         */
        private $notices;

        /**
         * Constructor: resolves cache/notices singletons.
         *
         * @param string $action_name Nonce/action identifier.
         */
        public function __construct($action_name)
        {
            parent::__construct($action_name);
            $this->backend_cache = FASTPIXEL_Backend_Cache::get_instance();
            $this->notices = FASTPIXEL_Notices::get_instance();
        }

        /**
         * Reads purge_id / purge_type from the request, resolves the
         * corresponding URL and dispatches to FASTPIXEL_Backend_Cache.
         *
         * Supported purge_type values: 'taxonomy', 'author', 'archive',
         * and a fallback branch that treats purge_type as a post type slug.
         *
         * @return void
         */
        public function do_action()
        {
            $cache_nonce = isset($_REQUEST['fastpixel_cache_nonce']) ? sanitize_text_field($_REQUEST['fastpixel_cache_nonce']) : false;
            if (!current_user_can('manage_options') || empty($cache_nonce) || !wp_verify_nonce($cache_nonce, 'fastpixel_purge_cache')) {
                wp_die(esc_html__('You need a higher permission level.', 'fastpixel-website-accelerator'));
            }
            $purge_id = isset($_REQUEST['purge_id']) ? sanitize_text_field($_REQUEST['purge_id']) : false;
            $purge_type = isset($_REQUEST['purge_type']) ? sanitize_text_field($_REQUEST['purge_type']) : false;
            if ($purge_id == 'homepage') {
                $this->backend_cache->purge_cache_by_url([
                    'id'               => 'homepage',
                    'type'             => 'posts',
                    'selected_of_type' => 'page',
                    'url'              => get_home_url()
                ]);
            } else if (!empty($purge_type)) {
                switch ($purge_type) {
                    case 'taxonomy':
                        $term = get_term($purge_id);
                        if ($term && !is_wp_error($term)) {
                            $this->backend_cache->purge_cache_by_url([
                                'id'               => $term->term_id,
                                'type'             => 'taxonomies',
                                'selected_of_type' => $term->taxonomy,
                                'url'              => get_term_link($term)
                            ]);
                        }
                        break;
                    case 'author':
                        $author_link = get_author_posts_url($purge_id);
                        $this->backend_cache->purge_cache_by_url([
                            'id'   => $purge_id,
                            'type' => 'author',
                            'url'  => $author_link
                        ]);
                        break;
                    case 'archive':
                        $archive_link = get_post_type_archive_link($purge_id);
                        $this->backend_cache->purge_cache_by_url([
                            'id'   => $purge_id,
                            'type' => 'archive',
                            'url'  => $archive_link
                        ]);
                        break;
                    default:
                        $this->backend_cache->purge_cache_by_id([
                            'id'               => $purge_id,
                            'type'             => 'posts',
                            'selected_of_type' => $purge_type
                        ]);
                        break;
                }
            }
            $this->add_redirect(wp_get_referer()); 
        }
    }
}
