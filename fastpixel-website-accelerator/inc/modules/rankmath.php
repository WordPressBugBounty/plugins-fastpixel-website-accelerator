<?php
/**
 * Rank Math SEO integration module.
 *
 * Rank Math settings (e.g. Local SEO contact data) end up in the schema of every page, and its
 * per-page meta is often saved without a post save, so neither reached the cache before.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Module_RankMath')) {
    /**
     * Purges everything when Rank Math settings change, and a single page when its SEO meta changes.
     * Hooks are always registered; without Rank Math they never match anything.
     */
    class FASTPIXEL_Module_RankMath extends FASTPIXEL_Module
    {
        //pages to purge on shutdown, one purge each even when several meta keys change
        protected $queued_posts = [];
        protected $queued_terms = [];
        protected $purged_all = false;

        /**
         * Runs init() through the parent.
         */
        public function __construct() {
            parent::__construct();
        }

        /**
         * @return void
         */
        public function init() {
            //updated_option only fires when the value changed
            add_action('added_option', [$this, 'maybe_purge_all_on_option'], 10, 1);
            add_action('updated_option', [$this, 'maybe_purge_all_on_option'], 10, 1);
            foreach (['added', 'updated', 'deleted'] as $op) {
                add_action($op . '_post_meta', [$this, 'queue_post_purge'], 10, 3);
                add_action($op . '_term_meta', [$this, 'queue_term_purge'], 10, 3);
            }
            add_action('save_post', [$this, 'purge_all_on_schema_save'], 10, 2);
            add_action('shutdown', [$this, 'run_queued_purges'], 5);
        }

        /**
         * Options that change every page. Sitemap / Instant Indexing don't, so they're left out.
         *
         * @return string[]
         */
        public function get_purge_all_options() {
            return (array) apply_filters('fastpixel/rankmath/purge_all_options', [
                'rank-math-options-general',
                'rank-math-options-titles',
                'rank_math_modules',
            ]);
        }

        /**
         * Purges everything when an admin changes one of those options (not cron or upgrades).
         *
         * @param string $option
         * @return void
         */
        public function maybe_purge_all_on_option($option) {
            if (!is_string($option) || !in_array($option, $this->get_purge_all_options(), true)) {
                return;
            }
            if (!current_user_can('manage_options')) {
                return;
            }
            $this->purge_all();
        }

        /**
         * Queues the post when a user changes its Rank Math meta.
         *
         * @return void
         */
        public function queue_post_purge($meta_id, $object_id, $meta_key) {
            if (!$this->is_rank_math_key($meta_key) || empty($object_id)) {
                return;
            }
            if (!current_user_can('edit_post', (int) $object_id)) {
                return;
            }
            $this->queued_posts[(int) $object_id] = true;
        }

        /**
         * Queues the term when a user changes its Rank Math meta.
         *
         * @return void
         */
        public function queue_term_purge($meta_id, $object_id, $meta_key) {
            if (!$this->is_rank_math_key($meta_key) || empty($object_id)) {
                return;
            }
            if (!current_user_can('edit_term', (int) $object_id)) {
                return;
            }
            $this->queued_terms[(int) $object_id] = true;
        }

        /**
         * Purges everything when a published schema template (Pro) is saved, it can apply to many pages.
         *
         * @return void
         */
        public function purge_all_on_schema_save($post_id, $post) {
            if (!($post instanceof \WP_Post) || $post->post_status !== 'publish') {
                return;
            }
            if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
                return;
            }
            if ($post->post_type === 'rank_math_schema') {
                $this->purge_all();
            }
        }

        /**
         * Purges the queued pages by url, on shutdown so all the meta is saved first.
         *
         * @return void
         */
        public function run_queued_purges() {
            $posts = $this->queued_posts;
            $terms = $this->queued_terms;
            $this->queued_posts = [];
            $this->queued_terms = [];
            if ($this->purged_all) {
                return;
            }
            foreach (array_keys($posts) as $post_id) {
                if (get_post_status($post_id) !== 'publish') {
                    continue;
                }
                $permalink = get_permalink($post_id);
                if (!empty($permalink)) {
                    do_action('fastpixel/purge/url', $permalink);
                }
            }
            foreach (array_keys($terms) as $term_id) {
                $term = get_term($term_id);
                if (!($term instanceof \WP_Term)) {
                    continue;
                }
                $link = get_term_link($term);
                if (!empty($link) && !is_wp_error($link)) {
                    do_action('fastpixel/purge/url', $link);
                }
            }
        }

        /**
         * Rank Math meta keys, minus the ones it writes in the background (scores, analytics).
         *
         * @param mixed $meta_key
         * @return bool
         */
        protected function is_rank_math_key($meta_key) {
            if (!is_string($meta_key) || strpos($meta_key, 'rank_math_') !== 0) {
                return false;
            }
            $ignored = (array) apply_filters('fastpixel/rankmath/ignored_meta_keys', [
                'rank_math_seo_score',
                'rank_math_contentai_score',
                'rank_math_internal_links_processed',
                'rank_math_analytic_object_id',
            ]);
            return !in_array($meta_key, $ignored, true);
        }

        /**
         * Purges everything once per request and asks the API to cache the pages again,
         * like the Purge Cache button.
         *
         * @return void
         */
        protected function purge_all() {
            if ($this->purged_all || !class_exists('FASTPIXEL\FASTPIXEL_Backend_Cache')) {
                return;
            }
            $this->purged_all = true;
            if (FASTPIXEL_Backend_Cache::get_instance()->purge_all() && class_exists('FASTPIXEL\FASTPIXEL_Notices')) {
                FASTPIXEL_Notices::get_instance()->add_flash_notice(esc_html__('Cache cleared!', 'fastpixel-website-accelerator'), 'success', true);
            }
        }
    }
    new FASTPIXEL_Module_RankMath();
}
