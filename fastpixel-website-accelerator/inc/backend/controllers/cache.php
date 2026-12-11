<?php
/**
 * Backend cache-management controller: hooks WordPress content lifecycle
 * events, exposes the purge/delete admin-post + AJAX endpoints, and drives
 * the FASTPIXEL_Request client to (re-)fetch pages after invalidation.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;
use FASTPIXEL\FASTPIXEL_Config_Model;

if (!class_exists('FASTPIXEL\FASTPIXEL_Backend_Cache')) {
    /**
     * FastPixel cache orchestrator.
     *
     * Extends FASTPIXEL_Backend_Controller and self-instantiates once at
     * require time (bottom of file). Wires a long list of WordPress hooks
     * that invalidate or re-request cached pages when content changes:
     *  - Post lifecycle: save_post, wp_insert_post, draft_to_publish,
     *    pending_to_publish, future_to_publish, wp_trash_post,
     *    pre_post_update.
     *  - Comment lifecycle: comment_post, transition_comment_status.
     *  - Term lifecycle: created_term, edit_terms, edited_terms, delete_term.
     *  - Structural changes: permalink_structure_changed, activated_plugin,
     *    deactivated_plugin, after_switch_theme, upgrader_process_complete,
     *    wp_update_nav_menu, update_option_(sidebars_widgets|category_base|
     *    tag_base|show_on_front|page_on_front|page_for_posts|
     *    wpb_js_custom_css), add_link/edit_link/delete_link, customize_save.
     *  - Own hooks it emits: fastpixel/post/*, fastpixel/term/*,
     *    fastpixel/backend/purged/*, fastpixel/purge_all.
     *  - Own hooks it consumes: fastpixel/purge/(all|single|url),
     *    fastpixel/shutdown.
     *  - Admin endpoints: admin_post_fastpixel_admin_(purge_cache|
     *    delete_cached|toggle_exclusion), wp_ajax_fastpixel_(purge_cache|
     *    cache_statuses|delete_cached_files),
     *    admin_post_fastpixel_plugin_update_notice.
     *  - When plugins or the theme change, plugins_changed() decides what to
     *    do based on the "Clear cache on other plugins update" setting.
     *
     * External behaviour: delegates every re-cache HTTP call to
     * FASTPIXEL_Request (which talks to the FastPixel edge API). Does not
     * make its own outbound HTTP requests.
     */
    class FASTPIXEL_Backend_Cache extends FASTPIXEL_Backend_Controller
    {
        /** @var bool Global debug flag; when true, verbose lines land in FASTPIXEL_DEBUG::log. */
        protected $debug = false;
        /** @var self|null Singleton instance. */
        protected static $instance;
        /** @var string Cache directory path. */
        protected $cache_dir;
        /** @var FASTPIXEL_Config_Model Config accessor used before options are available. */
        protected $config;
        /** @var int Debounce window (seconds) that swallows repeat purge requests for the same URL. */
        protected $time_to_wait = 5; //need this option to avoid multiple page cache requests
        /** @var bool Cached `fastpixel_serve_stale` flag. */
        protected $serve_stale = false;
        /** @var FASTPIXEL_Backend_Functions Shared helpers (cache-status HTML, etc). */
        protected $be_functions;
        /** @var array<int,bool> Idempotency guard: post ids already purged in this request, so each post is purged once. */
        protected $purged_objects_cache = [];
        /** @var bool When true, always_purge_urls() runs on fastpixel/shutdown. */
        protected $run_purge_for_custom_urls = false;

        /**
         * Wire the huge set of content-lifecycle hooks, admin endpoints and
         * own action bindings described in the class docblock.
         */
        public function __construct()
        {
            parent::__construct();

            self::$instance = $this;
            $this->config = FASTPIXEL_Config_Model::get_instance();
            $this->cache_dir = $this->functions->get_cache_dir();
            $this->be_functions = FASTPIXEL_Backend_Functions::get_instance();


            $this->serve_stale = function_exists('get_option') ? (bool) $this->functions->get_option('fastpixel_serve_stale') : (bool) $this->config->get_option('serve_stale');

            //cache functions only for backend
            add_action('save_post', function ($post_id, $post, $update) {
                if ($this->debug) {
                    FASTPIXEL_DEBUG::log('Class FASTPIXEL_Backend_Cache: ACTION save_post');
                }
                if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
                    return;
                }
                if (isset($_REQUEST['fastpixel-nonce']) && !empty($_REQUEST['fastpixel-nonce']) ) {
                    if (!wp_verify_nonce(sanitize_key($_REQUEST['fastpixel-nonce']), 'fastpixel_edit_post')) {
                        return;
                    }
                }
                //need this check for admin posts/pages listing page to avoid cache request
                $action = isset($_GET['action']) && !empty($_GET['action']) ? sanitize_text_field($_GET['action']) : false;
                if ($action && $action == 'untrash') {
                    return;
                }
                if ($post->post_status == 'publish') {
                    if (!defined('FASTPIXEL_SAVE_POST')) {
                        define('FASTPIXEL_SAVE_POST', true);
                    }
                    $this->purge_post_object_once($post_id);
                    do_action('fastpixel/post/published', $post_id); //own hook
                }
            }, 10, 3);
            add_action('wp_insert_post', function ($post_id, $post, $update) {
                if ($this->debug) {
                    FASTPIXEL_DEBUG::log('Class FASTPIXEL_Backend_Cache: ACTION wp_insert_post');
                }
                if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
                    return;
                }
                if (isset($_REQUEST['fastpixel-nonce']) && !empty($_REQUEST['fastpixel-nonce'])) {
                    if (!wp_verify_nonce(sanitize_key($_REQUEST['fastpixel-nonce']), 'fastpixel_edit_post')) {
                        return;
                    }
                }
                //need this check for admin posts/pages listing page to avoid cache request
                $action = isset($_GET['action']) && !empty($_GET['action']) ? sanitize_text_field($_GET['action']) : false;
                if ($action && $action == 'untrash') {
                    return;
                }
                if ($post->post_status == 'publish') {
                    $this->purge_post_object_once($post_id);
                    do_action('fastpixel/post/inserted', $post_id); //own hook
                }
            }, 10, 3);
            add_action('draft_to_publish', function ($post) {
                if ($this->debug) {
                    FASTPIXEL_DEBUG::log('Class FASTPIXEL_Backend_Cache: ACTION draft_to_publish');
                }
                if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
                    return;
                }
                if (!empty($post) && $post->post_status == 'publish') {
                    $this->purge_post_object_once($post->ID);
                    do_action('fastpixel/post/draft_to_publish', $post->ID); //own hook
                }
            }, 10, 1);
            add_action('pending_to_publish', function ($post) {
                if ($this->debug) {
                    FASTPIXEL_DEBUG::log('Class FASTPIXEL_Backend_Cache: ACTION pending_to_publish');
                }
                if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
                    return;
                }
                if (!empty($post)) {
                    $this->purge_post_object_once($post->ID);
                    do_action('fastpixel/post/pending_to_publish', $post->ID); //own hook
                }
            }, 10, 1);
            add_action('future_to_publish', function ($post) {
                if ($this->debug) {
                    FASTPIXEL_DEBUG::log('Class FASTPIXEL_Backend_Cache: ACTION future_to_publish');
                }
                if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
                    return;
                }
                if (!empty($post)) {
                    $this->purge_post_object_once($post->ID);
                    do_action('fastpixel/post/future_to_publish', $post->ID); //own hook
                }
            }, 10, 1);

            add_action('wp_trash_post', function ($post_id, $old_status = '') {
                if ($this->debug) {
                    FASTPIXEL_DEBUG::log('Class FASTPIXEL_Backend_Cache: ACTION wp_trash_post');
                }
                if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
                    return;
                }
                if (!empty($post_id)) {
                    $post = get_post($post_id);
                    if (preg_match('/__trashed/i', $post->post_name)) {
                        $post->post_name = preg_replace('/__trashed/i', '', $post->post_name);
                        $url = new FASTPIXEL_Url(get_the_permalink($post));
                        $this->delete_url_cache($url);
                    } else {
                        $this->delete_url_cache(new FASTPIXEL_Url($post_id));
                    }
                    do_action('fastpixel/post/trashed', $post_id); //own hook
                }
            }, 10, 2);

            add_action('transition_comment_status', function ($new_status, $old_status, $comment) {
                $this->purge_post_object_once($comment->comment_post_ID);
                do_action('fastpixel/comment/transition_status', $new_status, $old_status, $comment); //own hook
            }, 10, 3);
            add_action('comment_post', function ($comment_id, $comment_approved, $commentdata) {
                if ($comment_approved == 1) {
                    $comment = get_comment($comment_id);
                    $this->purge_post_object_once($comment->comment_post_ID);
                    do_action('fastpixel/comment/approved', $comment->comment_post_ID, $comment_approved, $commentdata); //own hook
                }
            }, 10, 3);
            add_action('admin_post_fastpixel_admin_purge_cache', [$this, 'admin_purge_cache']);
            add_action('admin_post_fastpixel_admin_delete_cached', [$this, 'admin_delete_cached_files']);
            add_action('admin_post_fastpixel_admin_toggle_exclusion', [$this, 'admin_toggle_exclusion']);
            //taxonomy functions
            add_action('created_term', function ($term, $taxonomy, $args) {
                do_action('fastpixel/term/created', $term, $taxonomy, $args); //own hook
            }, 10, 3);
            add_action('edit_terms', function ($term_id, $taxonomy, $args) {
                if ($this->debug) {
                    FASTPIXEL_DEBUG::log('Class FASTPIXEL_Backend_Cache: ACTION edit_terms');
                }
                $current_term = get_term($term_id);
                if ($current_term->slug != $args['slug']) {
                    $url = new FASTPIXEL_Url(get_term_link($current_term));
                    $this->delete_url_cache($url);
                    do_action('fastpixel/term/edit', $term_id, $taxonomy, $args); //own hook
                }}, 10, 3);
            add_action('delete_term', function ($term_id, $taxonomy, $args, $deleted_term) {
                if ($this->debug) {
                    FASTPIXEL_DEBUG::log('Class FASTPIXEL_Backend_Cache: ACTION delete_term');
                }
                if (!empty($deleted_term)) {
                    $url = new FASTPIXEL_Url(get_term_link($deleted_term));
                    $this->delete_url_cache($url);
                    do_action('fastpixel/term/deleted', $term_id, $taxonomy, $args, $deleted_term); //own hook
                }
            }, 11, 4);
            add_action('edited_terms', function ($term_id, $taxonomy, $args) {
                if ($this->debug) {
                    FASTPIXEL_DEBUG::log('Class FASTPIXEL_Backend_Cache: ACTION edited_terms');
                }
                $term = get_term($term_id);
                //according docs there should be already updated term, but it is not, in this case we update slug manually
                if ($args['slug'] != $term->slug) {
                    $term->slug = $args['slug'];
                }
                $url = new FASTPIXEL_Url(get_term_link($term));
                $this->functions->update_post_cache_variants($url->get_url_path(), true);
                do_action('fastpixel/backend/purged/single/term', $url->get_url());
                do_action('fastpixel/terms/edited', $term_id, $taxonomy, $args); //own hook
            }, 10, 3);

            add_action('permalink_structure_changed', [$this, 'permalinks_change'], 10, 2);

            //moved this action outside is_admin validation to get old terms that needs to be reset, because is_admin fires after 'pre_post_update'
            //this is required in case gutenberg editor is used
            add_action('pre_post_update', function ($post_id, $data) {
                if ($this->debug) {
                    FASTPIXEL_DEBUG::log('Class FASTPIXEL_Backend_Cache: ACTION pre_post_update');
                }
                //need this to avoid duplicate execution for post type "post" which use gutenberg
                //TODO: more accurate validation
                if ($data['post_type'] == 'post' && function_exists('use_block_editor_for_post') && !use_block_editor_for_post($post_id)) {
                    return;
                }
                $post = get_post($post_id);
                //do actions when post status changed
                if ($post->post_status != $data['post_status']) {
                    if ($post->post_status == 'publish' && $data['post_status'] != 'trash') {
                        //resetting/removing cache when post is "unpublished"
                        $url = new FASTPIXEL_Url( (int)$post_id);
                        $this->delete_url_cache($url);
                        do_action('fastpixel/pre_post_update/unpublished', $post_id); //own hook
                    }
                    //if post was published and still have publish status then we need to check slug, it can be changed too
                    if ($post->post_status == 'publish' && $post->post_status == $data['post_status'] && $post->post_name != $data['post_name']) {
                        $url = new FASTPIXEL_Url( (int)$post_id);
                        $this->delete_url_cache($url);
                        do_action('fastpixel/pre_post_update/published', $post_id); //own hook
                    }
                    //trashed posts served separately because their name contains word "__trashed" already
                    if ($data['post_status'] == 'trash' && $post->post_status == 'publish') {
                        $post->post_name = preg_replace('/__trashed/i', '', $post->post_name);
                        $url = new FASTPIXEL_Url(get_the_permalink($post));
                        $this->delete_url_cache($url);
                        do_action('fastpixel/pre_post_update/trashed', $post_id); //own hook for trashed post
                    }
                    //resetting archives and taxonomies pages
                    $this->admin_purge_archives($post_id);
                    $this->admin_purge_taxonomies($post_id);
                }
                //need to check if post slug changed
                if ($post->post_name != $data['post_name']) {
                    //need to delete old cached slug
                    if ($this->debug) {
                        FASTPIXEL_Debug::log('PRE_POST_UPDATE: Slug changed. Old post slug that should be removed', get_the_permalink($post));
                    }
                    $url = new FASTPIXEL_Url(get_the_permalink($post));
                    $this->delete_url_cache($url);
                    do_action('fastpixel/pre_post_update/slug_changed', $post_id); //own hook
                }
                //need to check if post parent changed
                if ($post->post_parent != $data['post_parent']) {
                    //need to delete old cached slug
                    if ($this->debug) {
                        FASTPIXEL_Debug::log('PRE_POST_UPDATE: Parent changed. Old post slug that should be removed', get_the_permalink($post));
                    }
                    $url = new FASTPIXEL_Url(get_the_permalink($post));
                    $this->delete_url_cache($url);
                    do_action('fastpixel/pre_post_update/parent_changed', $post_id); //own hook
                }
            }, 10, 2);

            add_action('wp_ajax_fastpixel_purge_cache', [$this, 'admin_ajax_purge_cache']);
            add_action('wp_ajax_fastpixel_cache_statuses', [$this, 'admin_ajax_cache_statuses']);
            add_action('wp_ajax_fastpixel_delete_cached_files', [$this, 'admin_ajax_delete_cached_files']);

            /*
             * added nonce to the edit form, not works with gutenberg editor 
             */
            add_action('edit_page_form', [$this, 'post_nonce_field']);
            add_action('edit_form_advanced', [$this, 'post_nonce_field']);
            /*
             * reset archives when post is created, updated, edited, deleted (added in aa625fa);
             * the homepage is purged through the Always Purge URL(s) list ('/')
             */
            add_action('fastpixel/post/published', [$this, 'admin_purge_archives'], 10, 1);
            add_action('fastpixel/post/inserted', [$this, 'admin_purge_archives'], 10, 1);
            add_action('fastpixel/post/draft_to_publish', [$this, 'admin_purge_archives'], 10, 1);
            add_action('fastpixel/post/pending_to_publish', [$this, 'admin_purge_archives'], 10, 1);
            add_action('fastpixel/post/future_to_publish', [$this, 'admin_purge_archives'], 10, 1);
            add_action('fastpixel/post/trashed', [$this, 'admin_purge_archives'], 10, 1);
            /*
             * reset cache status when plugins are activated, deactivated, upgraded, theme is changed or upgraded
             */
            add_action('activated_plugin', function(string $plugin, bool $network_wide) {
                if ($plugin === plugin_basename(FASTPIXEL_PLUGIN_FILE)) {
                    return;
                }
                $this->plugins_changed();
            }, 10, 2);
            add_action('deactivated_plugin', function (string $plugin, bool $network_wide) {
                if ($plugin === plugin_basename(FASTPIXEL_PLUGIN_FILE)) {
                    return;
                }
                $this->plugins_changed();
            }, 10, 2);
            add_action('after_switch_theme', function(string $old_name, \WP_Theme $old_theme)
            {
                $this->plugins_changed();
            }, 10, 2);
            add_action('upgrader_process_complete', [$this, 'check_upgraded'], 10, 2);
            add_action('admin_post_fastpixel_plugin_update_notice', [$this, 'admin_plugin_update_notice']);
            add_action('admin_notices', [$this, 'refresh_plugin_update_notice'], 9);
            add_action('network_admin_notices', [$this, 'refresh_plugin_update_notice'], 9);
            add_action('admin_enqueue_scripts', [$this, 'localize_plugin_update_confirmations'], 20);
            /*
             * Different update hooks
             */
            add_action('wp_update_nav_menu', function(int $menu_id, array $menu_data = []) {
                $this->purge_all_with_message_no_request();
            }, 10, 2);  // When a custom menu is update.
            add_action('update_option_sidebars_widgets', function($old_value, $value, string $option) {
                $this->purge_all_with_message_no_request();
            }, 10, 3);  // When you change the order of widgets.
            add_action('update_option_category_base', function ($old_value, $value, string $option) {
                $this->purge_all_with_message_no_request();
            }, 10, 3);  // When category permalink is updated.
            add_action('update_option_tag_base', function ($old_value, $value, string $option) {
                $this->purge_all_with_message_no_request();
            }, 10, 3);  // When tag permalink is updated.
            add_action('update_option_show_on_front', function ($old_value, $value, string $option) {
                $this->purge_all_with_message_no_request();
            }, 10, 3);  // When "Your homepage displays" setting is changed.
            add_action('update_option_page_on_front', function ($old_value, $value, string $option) {
                $this->purge_all_with_message_no_request();
            }, 10, 3);  // When the static front page is changed.
            add_action('update_option_page_for_posts', function ($old_value, $value, string $option) {
                $this->purge_all_with_message_no_request();
            }, 10, 3);  // When the posts page is changed.
            add_action('update_option_wpb_js_custom_css', function ($old_value, $value, string $option) {
                $this->purge_all_with_message_no_request();
            }, 10, 3);  // When WPBakery custom CSS is updated, it affects all pages.
            add_action('add_link', function (int $link_id) {
                $this->purge_all_with_message_no_request();
            }, 10, 1);  // When a link is added.
            add_action('edit_link', function (int $link_id) {
                $this->purge_all_with_message_no_request();
            }, 10, 1);  // When a link is updated.
            add_action('delete_link', function (int $link_id) {
                $this->purge_all_with_message_no_request();
            }, 10, 1);  // When a link is deleted.
            add_action('customize_save', function (\WP_Customize_Manager $manager) {
                $this->purge_all_with_message_no_request();
            }, 10, 1);  // When customizer is saved.

            //run purge for custom urls on shutdown callback
            add_action('fastpixel/shutdown', [$this, 'always_purge_urls'], 10);
            //enabling purge for custom urls on post actions
            add_action('fastpixel/post/published', [$this, 'run_purge_for_custom_urls'], 10);
            add_action('fastpixel/post/inserted', [$this, 'run_purge_for_custom_urls'], 10);
            add_action('fastpixel/post/draft_to_publish', [$this, 'run_purge_for_custom_urls'], 10);
            add_action('fastpixel/post/pending_to_publish', [$this, 'run_purge_for_custom_urls'], 10);
            add_action('fastpixel/post/future_to_publish', [$this, 'run_purge_for_custom_urls'], 10);
            add_action('fastpixel/post/trashed', [$this, 'run_purge_for_custom_urls'], 10);
            //TOOD: check if we need always purge on terms actions
            //enabling purge for custom urls on term actions
            add_action('fastpixel/term/created', [$this, 'run_purge_for_custom_urls'], 10);
            add_action('fastpixel/terms/edited', [$this, 'run_purge_for_custom_urls'], 10);
            add_action('fastpixel/term/deleted', [$this, 'run_purge_for_custom_urls'], 10);

            //public hooks for developers to trigger cache purge programmatically
            add_action('fastpixel/purge/all', [$this, 'purge_all']);
            add_action('fastpixel/purge/single', [$this, 'purge_cache_by_id']);
            add_action('fastpixel/purge/url', [$this, 'purge_cache_by_url']);
        }

        /**
         * @return self Singleton accessor.
         */
        public static function get_instance()
        {
            if (empty(self::$instance)) {
                self::$instance = new FASTPIXEL_Backend_Cache();
            }
            return self::$instance;
        }

        /**
         * Emit the `fastpixel-nonce` (action `fastpixel_edit_post`) field
         * used by the classic-editor post form to authorize save_post-time
         * cache purges.
         *
         * @return void
         */
        public function post_nonce_field() {
            wp_nonce_field('fastpixel_edit_post', 'fastpixel-nonce', false);
        }

        /**
         * Public entry point (also bound to `fastpixel/purge/single`):
         * purge cache for a WP_Post or WP_Term identified by id/type/etc.
         *
         * @param mixed $args Either a raw id or an args array with
         *                    keys `id`, `type`, `selected_of_type`.
         * @return bool
         */
        public function purge_cache_by_id($args = [])
        {
            if (!is_array($args)) {
                $args = ['id' => $args];
            }
            if (!empty($args['id']) && empty($args['type'])) {
                $post = get_post($args['id']);
                if ($post && $post instanceof \WP_Post) {
                    $args['type'] = 'posts';
                    if (empty($args['selected_of_type'])) {
                        $args['selected_of_type'] = $post->post_type;
                    }
                } else {
                    $term = get_term($args['id']);
                    if ($term && $term instanceof \WP_Term && !is_wp_error($term)) {
                        $args['type'] = 'taxonomies';
                        if (empty($args['selected_of_type'])) {
                            $args['selected_of_type'] = $term->taxonomy;
                        }
                    }
                }
            }
            //check if id and type is present
            if (empty($args['id']) || empty($args['type'])) {
                return false;
            }
            $object_for_purge = apply_filters('fastpixel/backend/purge/single/object', false, $args);
            //do not purge cache if object is empty
            if (empty($object_for_purge)) {
                return false;
            }
            $purged = false;
            if (class_exists('WP_Post') && $object_for_purge instanceof \WP_Post) {
                $purged = $this->purge_post_object($object_for_purge->ID, $args);
            }
            if (class_exists('WP_Term') && $object_for_purge instanceof \WP_Term) {
                $purged = $this->purge_term_object($object_for_purge->term_id, $args);
            }
            return $purged;
        }

        /**
         * Public entry point (also bound to `fastpixel/purge/url`):
         * invalidate a URL, delete any cached files when serve-stale is
         * off, then trigger a fresh cache request via FASTPIXEL_Request.
         *
         * @param mixed $args Either a URL string or an args array with `url`.
         * @return bool
         */
        public function purge_cache_by_url($args = []) {
            $purge_url = '';
            if (is_string($args)) {
                $purge_url = $args;
                $args = ['url' => $purge_url];
            } else if (is_array($args) && !empty($args['url'])) {
                $purge_url = $args['url'];
            } else if (!is_array($args)) {
                return false;
            }
            $purge_url = apply_filters('fastpixel/backend/purge/single/permalink', $purge_url, $args);
            if (empty($purge_url) && !empty($args['url'])) {
                $purge_url = $args['url'];
            }
            if (empty($purge_url)) {
                return false;
            }
            $url = new FASTPIXEL_Url($purge_url);
            $path = untrailingslashit($url->get_url_path());
            $args['url'] = $url->get_url();
            if ($this->debug) {
                FASTPIXEL_Debug::log('Class FASTPIXEL_Backend_Cache: purging cache by url: ', $url->get_url());
            }
            //Do not purge post if post is excluded
            $post_is_excluded = apply_filters('fastpixel/backend/purge/single/by_url/excluded', false, $args);
            if ($post_is_excluded) {
                if ($this->debug) {
                    FASTPIXEL_DEBUG::log('Class FASTPIXEL_Backend_Cache: purge_cache_by_url, post is excluded from cache', $url->get_url());
                }
                return false;
            }

            //delete cached files if serve stale is disabled(adding this to keep more free space and avoid serving cached pages)
            if (!$this->functions->get_option('fastpixel_serve_stale')) {
                $this->functions->delete_cached_files($path);
            }
            do_action('fastpixel/backend/purged/single/by_url', $url->get_url());
            //setting invalidation time
            $this->functions->update_post_cache_variants($path, true);
            //request page cache after invalidation
            if (class_exists('FASTPIXEL\FASTPIXEL_Request') && $request = FASTPIXEL_Request::get_instance()) {
                $requested = $request->purge_with_reason_request($url->get_url());
                if ($requested) {
                    $this->functions->update_post_cache($url->get_url_path(), false, true);
                    if ($this->debug) {
                        FASTPIXEL_DEBUG::log('Class FASTPIXEL_Backend_Cache: Action purge_cache_by_url, Success: cache request ended Successfully', $url->get_url());
                    }
                    return true;
                } else {
                    if ($this->debug) {
                        FASTPIXEL_DEBUG::log('Class FASTPIXEL_Backend_Cache: Action purge_cache_by_url, Error: cache request ended with error', $url->get_url());
                    }
                    return false;
                }
            } else {
                if ($this->debug) {
                    FASTPIXEL_DEBUG::log('Class FASTPIXEL_Backend_Cache: Action purge_cache_by_url, Error: Class FASTPIXEL_Request is not available on purge');
                }
            }
            return true;
        }

        /**
         * Purges a post only once per request, even if several save hooks fire for it.
         * Tracked per post, because Avada saves its elements before the page itself
         * and a single flag made the page skip its purge and never get queued.
         *
         * @param int $post_id
         * @return void
         */
        protected function purge_post_object_once($post_id) {
            $post_id = (int) $post_id;
            if (!empty($this->purged_objects_cache[$post_id])) {
                return;
            }
            $this->purged_objects_cache[$post_id] = true;
            $this->purge_post_object($post_id);
        }

        /**
         * Core post-purge routine used by the WordPress lifecycle hooks
         * and by purge_cache_by_id() for WP_Post objects.
         *
         * Guards against autosaves, revisions, unpublished posts,
         * users without edit_post capability (outside cron), excluded
         * post types and exclusion filters. Deletes cached files when
         * serve-stale is off, invalidates via update_post_cache_variants(),
         * then triggers a fresh cache request via FASTPIXEL_Request and
         * finally purges related taxonomy pages.
         *
         * @param int   $post_id
         * @param array $args
         * @return bool|null False when skipped or on failure, true on
         *                   successful re-request, null when the Request
         *                   client is unavailable.
         */
        protected function purge_post_object($post_id, $args = []) {
            if ($this->debug) {
                FASTPIXEL_DEBUG::log('Class FASTPIXEL_Backend_Cache: Action purge_post_object', ['post_id' => $post_id, 'args' => $args]);
            }
            if (empty($post_id) || !is_numeric($post_id)) {
                return false;
            }
            $post = get_post($post_id);
            // Do not purge the cache if it's an autosave or it is updating a revision.
            if ((defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) || 'revision' === $post->post_type) {
                return false;
            } elseif (in_array($post->post_status, ['draft', 'auto-draft', 'pending'])) { // Do not purge the cache if the user is editing an unpublished post.
                return false;
            } elseif (!current_user_can('edit_post', $post->ID) && (!defined('DOING_CRON') || !DOING_CRON)) { // Do not purge the cache if the user cannot edit the post.
                return false;
            }

            //Do not purge post if post type is excluded
            $fastpixel_excluded_post_types = $this->functions->get_option('fastpixel_excluded_post_types', []);
            $excluded_post_types = apply_filters('fastpixel/backend/purge/single/post/excluded_post_types', $fastpixel_excluded_post_types);
            $post_type = get_post_type($post->ID);
            if (in_array($post_type, $excluded_post_types)) {
                return false;
            }
            $url = new FASTPIXEL_Url( (int)$post->ID);
            $url = new FASTPIXEL_Url(apply_filters('fastpixel/purge_post_object/url', $url->get_url(), $args)); //creating new url after filters applied
            $path = untrailingslashit($url->get_url_path());
            $args['url'] = $url->get_url();
            //Do not purge post if post is excluded
            $post_is_excluded = apply_filters('fastpixel/backend/purge/single/post/is_excluded', false, $args);
            if ($post_is_excluded) {
                if ($this->debug) {
                    FASTPIXEL_DEBUG::log('Class FASTPIXEL_Backend_Cache: purge_post_object, post is excluded from cache', $url->get_url());
                }
                //TODO: check if we need to delete cached when post is excluded
                $this->functions->delete_cached_files($path);
                return false;
            }

            //need to check if request already was sent, because on post save much hooks are fired and each can trigger cache request
            $status = $this->functions->check_post_cache_status($url->get_url());
            if (time() <= ($this->time_to_wait + $status['last_cache_request_time'])) {
                return false;
            }
            //delete cached files if serve stale is disabled(adding this to keep more free space and avoid serving cached pages)
            if (!$this->functions->get_option('fastpixel_serve_stale')) {
                $this->functions->delete_cached_files($path);
            }
            do_action('fastpixel/backend/purged/single/post', $url->get_url());
            $this->functions->update_post_cache_variants($path, true);
            //request page cache after reset
            if (class_exists('FASTPIXEL\FASTPIXEL_Request') && $request = FASTPIXEL_Request::get_instance()) {
                $requested = $request->purge_with_reason_request($url->get_url());
                if ($requested) {
                    $this->functions->update_post_cache($url->get_url_path(), false, true);
                    if ($this->debug) {
                        FASTPIXEL_DEBUG::log('Class FASTPIXEL_Backend_Cache: Action purge_post_object, Success: cache request ended successfully', $url->get_url());
                    }
                    //purging categories/tags/taxonomies pages, skipping the path we just requested cache for
                    $this->admin_purge_taxonomies($post->ID, $path);
                    return true;
                } else {
                    if ($this->debug) {
                        FASTPIXEL_DEBUG::log('Class FASTPIXEL_Backend_Cache: Action purge_post_object, Error: cache request ended with error', $url->get_url());
                    }
                    return false;
                }
            } else {
                if ($this->debug) {
                    FASTPIXEL_DEBUG::log('Class FASTPIXEL_Backend_Cache: Action purge_post_object, Error: Class FASTPIXEL_CACHE is not available');
                }
            }
        }

        /**
         * Core term-purge routine used by purge_cache_by_id() for WP_Term
         * objects. Applies exclusion filters, optionally deletes cached
         * files, invalidates the term URL and triggers a fresh cache
         * request via FASTPIXEL_Request.
         *
         * @param int   $term_id
         * @param array $args
         * @return bool|null
         */
        protected function purge_term_object($term_id, $args = []) {
            //return false if term is empty
            if (empty($term_id) || !is_numeric($term_id)) {
                return false;
            }
            $term = get_term($term_id);
            $term_link = get_term_link($term);
            if (!empty($term_link)) {
                $url = new FASTPIXEL_Url($term_link);
                $url = new FASTPIXEL_Url(apply_filters('fastpixel/purge_term_object/url', $url->get_url(), $args)); //creating new url after filters applied
                $path = untrailingslashit($url->get_url_path());
                $args['url'] = $url->get_url();
                // Do not purge term if it is excluded
                $term_is_excluded = apply_filters('fastpixel/backend/purge/single/term/is_excluded', false, $args);
                if ($term_is_excluded) {
                    if ($this->debug) {
                        FASTPIXEL_DEBUG::log('Class FASTPIXEL_Backend_Cache: Action purge_term_object, Warning: term is excluded from cache', $url->get_url());
                    }
                    //TODO: check if we need to delete cached when term is excluded
                    $this->functions->delete_cached_files($path);
                    return false;
                }
                // $status = $this->functions->check_post_cache_status($url->get_url());
                //delete cached files if serve stale is disabled(adding this to keep more free space and avoid serving cached pages)
                if (!$this->functions->get_option('fastpixel_serve_stale')) {
                    $this->functions->delete_cached_files($path);
                }
                do_action('fastpixel/backend/purged/single/term', $term_link);
                //setting invalidation time
                $this->functions->update_post_cache_variants($path, true);
                //request page cache after invalidation
                if (class_exists('FASTPIXEL\FASTPIXEL_Request') && $request = FASTPIXEL_Request::get_instance()) {
                    $requested = $request->purge_with_reason_request($url->get_url());
                    if ($requested) {
                        $this->functions->update_post_cache($url->get_url_path(), false, true);
                        if ($this->debug) {
                            FASTPIXEL_DEBUG::log('Class FASTPIXEL_Backend_Cache: Action purge_term_object, Success: cache request ended successfully', $url->get_url());
                        }
                        return true;
                    } else {
                        if ($this->debug) {
                            FASTPIXEL_DEBUG::log('Class FASTPIXEL_Backend_Cache: Action purge_term_object, Error: cache request ended with error', $url->get_url());
                        }
                        return false;
                    }
                } else {
                    if ($this->debug) {
                        FASTPIXEL_DEBUG::log('Class FASTPIXEL_Backend_Cache: Action purge_term_object, Error: Class FASTPIXEL_Request is not available');
                    }
                }
                return true;
            }
        }

        /**
         * Purge every cached page.
         *
         * Writes an `invalidated` sentinel file inside the cache directory,
         * then — unless the `fastpixel/purge_all/do_request` filter is
         * short-circuited — asks FASTPIXEL_Request to invalidate everything
         * on the FastPixel edge and probe the pageview status. When
         * serve-stale is off (and `fastpixel/purge_all/clear_cache_folder`
         * allows it), the cache directory tree is removed on
         * `fastpixel/shutdown`.
         *
         * @return bool
         */
        public function purge_all()
        {
            //initializing filesystem
            global $wp_filesystem;
            if (empty($wp_filesystem)) {
                require_once ABSPATH . '/wp-admin/includes/file.php';
                WP_Filesystem();
            }
            if (file_exists($this->functions->get_cache_dir())) {
                $wp_filesystem->put_contents($this->functions->get_cache_dir() . DIRECTORY_SEPARATOR . 'invalidated', json_encode(['time' => gmdate('Y-m-d H:i:s', time())]));
            } else {
                if ($this->debug) {
                    FASTPIXEL_DEBUG::log('Class FASTPIXEL_Backend_Cache: ACTION purge_all, Error: Can\'t purge cache, cache directory not exists');
                }
                return false;
            }
            $do_request = apply_filters('fastpixel/purge_all/do_request', true);
            if ($this->debug) {
                FASTPIXEL_DEBUG::log('Class FASTPIXEL_Backend_Cache: ACTION purge_all, $do_request:', $do_request);
            }
            //request page cache after reset
            if ($do_request) {
                if (class_exists('FASTPIXEL\FASTPIXEL_Request')) {
                    if ($this->debug) {
                        FASTPIXEL_DEBUG::log('Class FASTPIXEL_Backend_Cache: ACTION purge_all, Requesting Purge All API');
                    }

                    $request = FASTPIXEL_Request::get_instance();
                    $request->purge_all_request();
                    $request->probe_pageviews_status();
                } else {
                    if ($this->debug) {
                        FASTPIXEL_DEBUG::log('Class FASTPIXEL_Backend_Cache: ACTION purge_all, Error: Class FASTPIXEL_CACHE is not available in "purge all" action');
                    }
                }
            }
            if (function_exists('wp_cache_flush')) {
                wp_cache_flush();
            }
            do_action('fastpixel/purge_all');
            //remove cache folder if serve_stale is disabled
            $clear_folder = apply_filters('fastpixel/purge_all/clear_cache_folder', true);
            if ($this->debug) {
                FASTPIXEL_DEBUG::log('Class FASTPIXEL_Backend_Cache: ACTION purge_all, clear cache directory', $clear_folder);
                FASTPIXEL_DEBUG::log('Class FASTPIXEL_Backend_Cache: ACTION purge_all, serve stale', $this->serve_stale);
            }
            if (($clear_folder && !$this->serve_stale)) {
                add_action('fastpixel/shutdown', function () {
                    if ($this->debug) {
                        FASTPIXEL_DEBUG::log('Class FASTPIXEL_Backend_Cache: ACTION purge_all, removing cache folder on fastpixel/shutdown');
                    }
                    global $wp_filesystem;
                    if (empty($wp_filesystem)) {
                        require_once ABSPATH . '/wp-admin/includes/file.php';
                        WP_Filesystem();
                    }
                    $home_url = new FASTPIXEL_Url(get_home_url());
                    $cache_dir = $this->functions->get_cache_dir() . DIRECTORY_SEPARATOR . $home_url->get_url_path();
                    if (file_exists($cache_dir)) {
                        $wp_filesystem->rmdir($cache_dir, true);
                    } else {
                        if ($this->debug) {
                            FASTPIXEL_DEBUG::log('Class FASTPIXEL_Backend_Cache: ACTION purge_all, Error: Directory not exists', $cache_dir);
                        }
                        return false;
                    }
                });
            }
            return true;
        }

        /**
         * `admin_post_fastpixel_admin_purge_cache` handler (and AJAX
         * variant via admin_ajax_purge_cache()). Validates the
         * `cache_status_nonce` nonce and required id/type/selected_of_type
         * parameters, then dispatches to purge_cache_by_url() or
         * purge_cache_by_id() based on the
         * `fastpixel/backend/purge/single/reset_type` filter.
         *
         * @param bool $ajax When true, echoes a JSON payload and calls
         *                   wp_die(); when false, redirects.
         * @return void
         */
        public function admin_purge_cache($ajax = false)
        {
            if (!isset($_REQUEST['nonce']) || !wp_verify_nonce(sanitize_text_field($_REQUEST['nonce']), 'cache_status_nonce')) {
                if ($ajax) {
                    echo wp_json_encode(['status' => 'error', 'statusText' => esc_html__('Can\'t run action, wrong nonce provided', 'fastpixel-website-accelerator')]);
                    wp_die();
                } else {
                    $this->notices->add_flash_notice(esc_html__('Can\'t run action, wrong nonce provided', 'fastpixel-website-accelerator'), 'error', false);
                    wp_redirect(wp_get_referer());
                }
            }
            $id = sanitize_text_field($_REQUEST['id']);
            $type = sanitize_text_field($_REQUEST['type']);
            $selected_of_type = sanitize_text_field($_REQUEST['selected_of_type']);
            if (empty($id) || !is_numeric($id) || empty($type) || empty($selected_of_type)) {
                if ($ajax) {
                } else {
                    $this->notices->add_flash_notice(esc_html__('ID or Type is wrong or empty', 'fastpixel-website-accelerator'), 'error', false);
                    wp_redirect(wp_get_referer());
                }
            }
            $extra_params = [];
            if (!empty($_REQUEST['extra_params']) && is_array($_REQUEST['extra_params'])) {
                foreach ($_REQUEST['extra_params'] as $key => $value) {
                    $extra_params[$key] = sanitize_text_field($value);
                }
            }
            $args = ['id' => $id, 'type' => $type, 'selected_of_type' => $selected_of_type, 'extra_params' => $extra_params];
            //handling purge without ajax           
            $cache_reset_type = apply_filters('fastpixel/backend/purge/single/reset_type', 'url', $args);
            $permalink_to_reset = apply_filters('fastpixel/backend/purge/single/permalink', '', $args);
            if (empty($permalink_to_reset)) {
                if ($ajax) {
                    echo wp_json_encode(['status' => 'error', 'statusText' => esc_html__('Error occured, can\'t get cache url', 'fastpixel-website-accelerator')]);
                    wp_die();
                } else {
                    $this->notices->add_flash_notice(esc_html__('ID or Type is wrong or empty', 'fastpixel-website-accelerator'), 'error', false);
                    wp_redirect(wp_get_referer());
                }
            }
            $status = $this->functions->check_post_cache_status($permalink_to_reset);
            $this->functions->error_file($permalink_to_reset, 'delete');
            $cache_requested = false;
            if ($cache_reset_type == 'url') {
                $cache_requested = $this->purge_cache_by_url($args);
            } else {
                $cache_requested = $this->purge_cache_by_id($args);
            }
            $status = $this->functions->check_post_cache_status($permalink_to_reset);
            if ($cache_requested) {
                $post_title = apply_filters('fastpixel/backend/purge/single/title', '', $args);
                $status_text = $status['have_cache'] && !$status['need_cache'] ?
                /* translators: status purged */
                esc_html__('purged.', 'fastpixel-website-accelerator') :
                /* translators: status requested */
                esc_html__('requested.', 'fastpixel-website-accelerator');
                if ($ajax) {
                    $post_status = $this->be_functions->cache_status_display($permalink_to_reset, $args);
                    echo wp_json_encode([
                        'id'         => $id,
                        'status'     => 'success',
                        /* translators: %1 used to display post name, %2 should display text "purged" or "requested"(texts are translated separately) */
                        'statusText' => sprintf(esc_html__('Cache for %1$s has been %2$s', 'fastpixel-website-accelerator'), esc_html($post_title), esc_html($status_text)),
                        'item'       => $post_status
                    ]);
                    wp_die();
                } else {
                    /* translators: %1 post name, %2 action name (purged or requested) */
                    $this->notices->add_flash_notice(sprintf(esc_html__('Cache for %1$s has been %2$s', 'fastpixel-website-accelerator'), esc_html($post_title), esc_html($status_text)), 'success');
                    wp_redirect(wp_get_referer());
                }
            } 
            $status_message = esc_html__('Error occured while requesting cache', 'fastpixel-website-accelerator');
            $post_status = $this->be_functions->cache_status_display($permalink_to_reset, $args);
            if (empty($post_status['status']) || $post_status['status'] !== 'error') {
                $this->functions->error_file($permalink_to_reset, 'add', ['error' => $status_message]);
                $post_status = $this->be_functions->cache_status_display($permalink_to_reset, $args);
            }
            if ($ajax) {
                echo wp_json_encode([
                    'id'         => $id,
                    'status'     => 'error',
                    'statusText' => $status_message,
                    'item'       => $post_status
                ]);
                wp_die();
            }
            $this->notices->add_flash_notice($status_message, 'success');
            wp_redirect(wp_get_referer());
        }

        /**
         * `wp_ajax_fastpixel_purge_cache` — thin AJAX wrapper around
         * admin_purge_cache().
         *
         * @return void
         */
        public function admin_ajax_purge_cache()
        {
            $this->admin_purge_cache(true);
        }

        /**
         * `wp_ajax_fastpixel_cache_statuses` handler used by the posts
         * table to refresh statuses in-place. Validates the
         * `cache_status_nonce` nonce and delegates status lookup to the
         * `fastpixel/status_page/get_statuses` filter chain.
         *
         * @return void JSON response.
         */
        public function admin_ajax_cache_statuses() {
            if (!isset($_POST['nonce']) || !wp_verify_nonce(sanitize_text_field($_POST['nonce']), 'cache_status_nonce')) {
                echo wp_json_encode(['status' => 'error', 'code' => 'invalid_nonce', 'statusText' => esc_html__('Your session has expired. Please refresh the page.', 'fastpixel-website-accelerator')]);
                wp_die();
            }
            if (!isset($_POST['ids']) || empty($_POST['ids'])) {
                echo wp_json_encode(['status' => 'error', 'statusText' => esc_html__('Post IDs is wrong or empty', 'fastpixel-website-accelerator')]);
                wp_die();
            }
            if (!isset($_POST['type']) || empty($_POST['type'])) {
                echo wp_json_encode(['status' => 'error', 'statusText' => esc_html__('Object Type is wrong or empty', 'fastpixel-website-accelerator')]);
                wp_die();
            }
            if (!isset($_POST['selected_of_type']) || empty($_POST['selected_of_type'])) {
                echo wp_json_encode(['status' => 'error', 'statusText' => esc_html__('Post Type is wrong or empty', 'fastpixel-website-accelerator')]);
                wp_die();
            }
            $extra_params = [];
            if (!empty($_REQUEST['extra_params']) && is_array($_REQUEST['extra_params'])) {
                foreach ($_REQUEST['extra_params'] as $key => $value) {
                    $extra_params[$key] = sanitize_text_field($value);
                }
            }
            $type = sanitize_text_field($_POST['type']);
            $selected_of_type = sanitize_text_field($_POST['selected_of_type']);
            $post_ids = [];
            foreach ($_POST['ids'] as $id) {
                $post_ids[] = sanitize_key($id);
            }
            $statuses = ['status' => 'success', 'items' => []];
            $items = apply_filters('fastpixel/status_page/get_statuses', [], ['type' => $type, 'selected_of_type' => $selected_of_type, 'ids' => $post_ids, 'extra_params' => $extra_params]);
            if (!empty($items)) {
                $statuses['items'] = $items;
            }
            echo wp_json_encode($statuses);
            wp_die();
        }

        /**
         * `wp_ajax_fastpixel_delete_cached_files` — thin AJAX wrapper
         * around admin_delete_cached_files().
         *
         * @return void
         */
        public function admin_ajax_delete_cached_files()
        {
            $this->admin_delete_cached_files(true);
        }

        /**
         * Turn any URL into the trailing-slash path form used inside the
         * `fastpixel_exclusions` option.
         *
         * @param string $url
         * @return string
         */
        protected function normalize_exclusion_path($url)
        {
            $url_obj = new FASTPIXEL_Url($url);
            $path = $url_obj->get_path();
            if ($path !== '/') {
                $path = untrailingslashit($path) . '/';
            }
            return $path;
        }

        /**
         * @return string[] Normalized page-exclusion paths from
         *                  `fastpixel_exclusions`.
         */
        protected function get_exclusions_list()
        {
            $exclusions = $this->functions->get_option('fastpixel_exclusions');
            $exclusions = is_string($exclusions) ? $this->functions->split_lines($exclusions) : [];
            $exclusions = array_filter(array_map(function ($item) {
                $item = trim(strtolower($item));
                if ($item === '/') {
                    return '/';
                }
                return !empty($item) ? $item : null;
            }, $exclusions));
            return $exclusions;
        }

        /**
         * Persist a page-exclusion list back to the `fastpixel_exclusions`
         * option and sync it into the advanced-cache config.
         *
         * @param string[] $list
         * @return void
         */
        protected function save_exclusions_list($list = [])
        {
            $list = array_unique(array_filter($list));
            $this->functions->update_option('fastpixel_exclusions', implode("\r\n", $list));
            $this->functions->sync_exclusions_to_config();
        }

        /**
         * `admin_post_fastpixel_admin_toggle_exclusion` handler used by the
         * per-row "Exclude / Remove exclusion" link on the cache-status
         * table. Requires manage_options and the `cache_status_nonce` nonce.
         *
         * @return void Always exits via wp_safe_redirect().
         */
        public function admin_toggle_exclusion()
        {
            if (!$this->check_capabilities()) {
                wp_die(esc_html__('You do not have sufficient permissions to access this page.', 'fastpixel-website-accelerator'));
            }
            if (!isset($_REQUEST['nonce']) || !wp_verify_nonce(sanitize_text_field($_REQUEST['nonce']), 'cache_status_nonce')) {
                $this->notices->add_flash_notice(esc_html__('Wrong request. Please try again.', 'fastpixel-website-accelerator'), 'error', false);
                wp_safe_redirect(wp_get_referer());
                exit;
            }
            $id = isset($_REQUEST['id']) ? sanitize_text_field($_REQUEST['id']) : '';
            $type = isset($_REQUEST['type']) ? sanitize_text_field($_REQUEST['type']) : '';
            $selected_of_type = isset($_REQUEST['selected_of_type']) ? sanitize_text_field($_REQUEST['selected_of_type']) : '';
            $toggle = isset($_REQUEST['toggle']) ? sanitize_key($_REQUEST['toggle']) : 'exclude';
            $current_url = isset($_REQUEST['current_url']) ? esc_url_raw(rawurldecode(wp_unslash($_REQUEST['current_url']))) : '';

            $redirect = isset($_REQUEST['redirect_to']) ? esc_url_raw(rawurldecode(wp_unslash($_REQUEST['redirect_to']))) : wp_get_referer();
            $fallback_redirect = admin_url('admin.php?page=' . FASTPIXEL_TEXTDOMAIN . '-settings#cache-status');
            $redirect = wp_validate_redirect($redirect, $fallback_redirect);
            if (strpos($redirect, FASTPIXEL_TEXTDOMAIN . '-settings') !== false && strpos($redirect, '#cache-status') === false) {
                $redirect .= '#cache-status';
            }

            $url = '';
            if (!empty($current_url)) {
                $url = $current_url;
            } else if (!empty($id) && !empty($type) && !empty($selected_of_type)) {
                if ($type == 'posts') {
                    if ($id == 'homepage') {
                        $url = home_url('/');
                    } else if (is_numeric($id)) {
                        $url = get_permalink($id);
                    }
                } else if ($type == 'taxonomies') {
                    if (is_numeric($id)) {
                        $term = get_term($id, $selected_of_type);
                        if ($term && !is_wp_error($term)) {
                            $url = get_term_link($term);
                        }
                    }
                }
            }

            if (empty($url) || is_wp_error($url)) {
                $this->notices->add_flash_notice(esc_html__('Unable to detect the page URL to toggle exclusion.', 'fastpixel-website-accelerator'), 'error', false);
                wp_safe_redirect($redirect);
                exit;
            }

            $path = $this->normalize_exclusion_path($url);
            $exclusions = $this->get_exclusions_list();

            $is_excluded = in_array($path, $exclusions, true);
            if ($toggle == 'exclude' && !$is_excluded) {
                $exclusions[] = $path;
                $this->save_exclusions_list($exclusions);
                $this->notices->add_flash_notice(esc_html__('Page excluded from cache.', 'fastpixel-website-accelerator'), 'success', false);
            } else if ($toggle == 'include' && $is_excluded) {
                $exclusions = array_values(array_diff($exclusions, [$path]));
                $this->save_exclusions_list($exclusions);
                $this->notices->add_flash_notice(esc_html__('Page will now be cached.', 'fastpixel-website-accelerator'), 'success', false);
            } else {
                $this->notices->add_flash_notice(esc_html__('No changes were needed.', 'fastpixel-website-accelerator'), 'notice', false);
            }

            wp_safe_redirect($redirect);
            exit;
        }

        /**
         * Invalidate the blog/archive page(s) impacted by the given post.
         *
         * When the post is a "post": invalidates the home URL when the
         * front page shows posts, otherwise invalidates the assigned blog
         * page. For other public post types with an archive, invalidates
         * the archive URL.
         *
         * Called from pre_post_update on status changes and, since aa625fa,
         * bound to every fastpixel/post/{published,inserted,draft_to_publish,
         * pending_to_publish,future_to_publish,trashed} action, so updating an
         * already published post also marks its archive stale. Invalidation
         * only (no rebuild request); a published post fires both `published`
         * and `inserted`, so the work runs twice per save (idempotent).
         *
         * @param int|null $post_id
         * @return void
         */
        public function admin_purge_archives($post_id = null) {
            if (empty($post_id) || !is_numeric($post_id)) {
                return;
            }
            $post_type = get_post_type($post_id);

            // test case - default wordpress installation
            if ($post_type === 'post') {
                if (get_option('show_on_front') === 'posts') {
                    $path = untrailingslashit(preg_replace('/https?:\/\//i', '', home_url()));
                    $this->functions->update_post_cache_variants($path, true);
                    do_action('fastpixel/backend/purged/single/by_url', home_url('/'));
                } else {
                    // if blog page is set then it needs to be reset
                    $blog_page_id = (int) get_option('page_for_posts');
                    //no posts page means there is no archive to reset
                    if ($blog_page_id <= 0) {
                        return;
                    }
                    $blog_url = new FASTPIXEL_Url($blog_page_id);
                    $this->functions->update_post_cache_variants($blog_url->get_url_path(), true);
                    do_action('fastpixel/backend/purged/single/by_url', $blog_url->get_url());
                }
            } else {
                $post_types = array_keys(get_post_types(['public' => true, 'has_archive' => true], 'object'));
                if ($post_type && in_array($post_type, $post_types)) {
                    $archive_url = get_post_type_archive_link($post_type);
                    if ($archive_url) {
                        $url = new FASTPIXEL_Url($archive_url);
                        $path = untrailingslashit($url->get_url_path());
                        $this->functions->update_post_cache_variants($path, true);
                        do_action('fastpixel/backend/purged/single/by_url', $url->get_url());
                    }
                }
            }
        }

        /**
         * Invalidate every public taxonomy archive that lists the post,
         * skipping internal Polylang taxonomies (which resolve to the
         * homepage) and, optionally, the caller-supplied `$skip_path`.
         *
         * @param int|null    $post_id
         * @param string|false $skip_path Path to skip (e.g. the URL the
         *                                caller has just re-cached).
         * @return void
         */
        public function admin_purge_taxonomies($post_id = null, $skip_path = false)
        {
            if (empty($post_id) || !is_numeric($post_id)) {
                return;
            }
            $taxonomies = get_post_taxonomies($post_id);
            if (!empty($taxonomies)) {
                foreach ($taxonomies as $taxonomy_name) {
                    $taxonomy = get_taxonomy($taxonomy_name);
                    //skipping internal taxonomies registered by Polylang (language, post_translations etc.),
                    //their term links resolve to the site/language homepage instead of a taxonomy archive,
                    //so purging them deletes the homepage meta (including cache_request_time written by the purge that called us)
                    if (!empty($taxonomy->_pll)) {
                        continue;
                    }
                    if ($taxonomy->public || $taxonomy->publicly_queryable) {
                        $terms = get_the_terms($post_id, $taxonomy_name);
                        if (!empty($terms)) {
                            foreach ($terms as $term) {
                                $term_link = get_term_link($term);
                                if (!empty($term_link) && !is_wp_error($term_link)) {
                                    $url = new FASTPIXEL_Url($term_link);
                                    $path = untrailingslashit($url->get_url_path());
                                    if ($skip_path !== false && $path === $skip_path) {
                                        continue;
                                    }
                                    //TODO: check if we need to delete cached files for taxonomies
                                    $this->delete_url_cache($url);
                                    $this->functions->update_post_cache_variants($path, true);
                                }
                            }
                        }
                    }
                }
            }
        }

        /**
         * Delete every cached file/folder for the URL wrapped in the
         * FASTPIXEL_Url object.
         *
         * @param FASTPIXEL_Url|null $url
         * @return bool|false
         */
        //function that delete cached files and folders when page is unpublished, deleted, renamed etc...
        public function delete_url_cache($url = null) {
            if (empty($url) || !is_object($url)) {
                return false;
            }
            $deleted = $this->functions->delete_cached_files($url->get_url_path());
            do_action('fastpixel/backend/purged/single/by_url', $url->get_url());
            return $deleted;
        }

        /**
         * `permalink_structure_changed` handler: rewrite advanced-cache.php
         * and purge everything when the activation-time diagnostic checks
         * still pass under the new rules.
         *
         * @param string $old Previous permalink structure.
         * @param string $new New permalink structure.
         * @return string $new (unchanged) for filter compatibility.
         */
        //update advanced-cache.php on rewrite rules change
        public function permalinks_change($old, $new)
        {
            $diag = FASTPIXEL_Diag::get_instance();
            //checking same activation test like on plugin activation
            if ($diag->run_activation_tests()) {
                $this->functions->update_ac_file();
                $this->purge_all_with_message_no_request();
            }
            return $new;
        }

        /**
         * `admin_post_fastpixel_admin_delete_cached` handler (and AJAX
         * variant). Validates `cache_status_nonce`, resolves the target
         * URL via the `fastpixel/backend/delete/single/permalink` filter
         * chain, and calls delete_url_cache() to remove the cached files.
         *
         * @param bool $ajax When true, echoes JSON and calls wp_die();
         *                   when false, redirects.
         * @return void
         */
        public function admin_delete_cached_files($ajax = false) {
            if (!isset($_REQUEST['nonce']) || !wp_verify_nonce(sanitize_text_field($_REQUEST['nonce']), 'cache_status_nonce')) {
                if ($ajax) {
                    echo wp_json_encode(['status' => 'error', 'statusText' => esc_html__('Can\'t run action, wrong nonce provided', 'fastpixel-website-accelerator')]);
                    wp_die();
                } else {
                    $this->notices->add_flash_notice(esc_html__('Can\'t run action, wrong nonce provided', 'fastpixel-website-accelerator'), 'error', false);
                    wp_redirect(wp_get_referer());
                }
            }
            $id = isset($_REQUEST['id']) ? sanitize_text_field($_REQUEST['id']) : false;
            $type = isset($_REQUEST['type']) ? sanitize_text_field($_REQUEST['type']) : false;
            $selected_of_type = isset($_REQUEST['selected_of_type']) ? sanitize_text_field($_REQUEST['selected_of_type']) : false;
            if (empty($id) || empty($type) || empty($selected_of_type)) {
                if ($ajax) {
                    echo wp_json_encode(['status' => 'error', 'statusText' => esc_html__('Cache files cannot be deleted, wrong ID or type', 'fastpixel-website-accelerator')]);
                    wp_die();
                } else {
                    $this->notices->add_flash_notice(esc_html__('Cache files cannot be deleted, wrong ID or type', 'fastpixel-website-accelerator'), 'error', false);
                    wp_redirect(wp_get_referer());
                }
            }
            $args = ['id' => $id, 'type' => $type, 'selected_of_type' => $selected_of_type];
            $permalink_to_reset = apply_filters('fastpixel/backend/delete/single/permalink', '', $args);
            if (empty($permalink_to_reset)) {
                if ($ajax) {
                    echo wp_json_encode(['status' => 'error', 'statusText' => esc_html__('Error occured, can\'t get url for deletion', 'fastpixel-website-accelerator')]);
                    wp_die();
                } else {
                    $this->notices->add_flash_notice(esc_html__('Error occured, can\'t get url for deletion', 'fastpixel-website-accelerator'), 'error', false);
                    wp_redirect(wp_get_referer());
                }
            }
            $url = new FASTPIXEL_Url($permalink_to_reset);
            if ($this->delete_url_cache($url)) {
                if ($ajax) {
                    $post_status = $this->be_functions->cache_status_display($url->get_url(), $args);
                    echo wp_json_encode([
                        'id'         => $id,
                        'status'     => 'success',
                        /* translators: %s used to display post name */
                        'statusText' => sprintf(esc_html__('Cached files deleted for %s.', 'fastpixel-website-accelerator'), esc_html($url->get_url())),
                        'item'       => $post_status
                    ]);
                    wp_die();
                } else {
                    /* translators: %1 should be a url*/
                    $this->notices->add_flash_notice(sprintf(esc_html__('Cached files deleted for %1$s', 'fastpixel-website-accelerator'), esc_url($url->get_url())), 'success', false);
                    wp_redirect(wp_get_referer());
                }
            }
            if ($ajax) {
                echo wp_json_encode(['status' => 'error', 'statusText' => esc_html__('Error occured while deleting', 'fastpixel-website-accelerator')]);
                wp_die();
            } else {
                $this->notices->add_flash_notice(sprintf(esc_html__('Error occured while deleting', 'fastpixel-website-accelerator'), esc_url($url->get_url())), 'success', false);
                wp_redirect(wp_get_referer());
            }
        }

        /**
         * `upgrader_process_complete` handler: after a plugin/theme update
         * that could affect the active site (skipping FastPixel itself),
         * let plugins_changed() decide what to do.
         *
         * @param \WP_Upgrader $upgrader
         * @param array        $extra
         * @return void
         */
        public function check_upgraded(\WP_Upgrader $upgrader, array $extra)
        {
            if ($this->debug) {
                FASTPIXEL_DEBUG::log('Class FASTPIXEL_Backend_Cache: Cheking on upgrade', ['extra' => $extra]);
            }
            if (empty($extra) || empty($extra['type']))
                return;
            $run_purge = false;
            if ($extra['type'] === 'plugin') {
                //single updates pass 'plugin', bulk and Plugins page (AJAX) updates pass 'plugins'
                $plugins = !empty($extra['plugins']) ? (array) $extra['plugins'] : (!empty($extra['plugin']) ? [$extra['plugin']] : []);
                foreach ($plugins as $plugin) {
                    //inactive plugins can't change the front-end, and FastPixel's own update is handled elsewhere
                    if ($plugin !== plugin_basename(FASTPIXEL_PLUGIN_FILE) && is_plugin_active($plugin)) {
                        $run_purge = true;
                    }
                }
            }
            if ($extra['type'] === 'theme') {
                $active_theme = get_stylesheet();
                $parent_theme = get_template();
                if ($this->debug) {
                    FASTPIXEL_DEBUG::log('Class FASTPIXEL_Backend_Cache: Cheking on upgrade', ['active_theme' => $active_theme, 'parent_theme' => $parent_theme]);
                }
                if (!empty($extra['action']) && $extra['action'] == 'update' && !empty($extra['themes']) && is_array($extra['themes'])) {
                    if (in_array($active_theme, $extra['themes']) || in_array($parent_theme, $extra['themes'])) {
                        $run_purge = true;
                    }
                }
            }
            if ($run_purge) {
                $this->plugins_changed();
            }
        }

        /**
         * What to do when other plugins change: 'clear', 'notify' or 'ignore'.
         * Sites that had FastPixel before this setting existed have no value
         * saved, so they keep clearing the cache like before. New installs
         * start with 'notify'.
         *
         * @return string
         */
        public function get_plugin_update_mode(): string
        {
            $mode = $this->functions->get_option('fastpixel_purge_on_plugin_update', 'clear');
            return in_array($mode, ['clear', 'notify', 'ignore'], true) ? $mode : 'clear';
        }

        /**
         * Called when a plugin is activated, deactivated or updated, or the
         * theme is switched or updated. Depending on the setting, we clear the
         * cache, ask the admin to do it, or leave it alone.
         *
         * @return void
         */
        public function plugins_changed()
        {
            $mode = $this->get_plugin_update_mode();
            if ($mode === 'clear') {
                $this->purge_all_with_message_no_request();
            } elseif ($mode === 'notify') {
                $this->add_plugin_update_notice();
            }
        }

        /**
         * Show the "a plugin changed, you may want to clear the cache" notice
         * with its four buttons. If it's already there, it gets replaced, so
         * it never shows up twice.
         *
         * The button links contain a nonce, and nonces expire after a day or
         * so. That's why refresh_plugin_update_notice() rebuilds the notice on
         * every admin page: the buttons keep working even if the notice sits
         * there for a week.
         *
         * @return void
         */
        public function add_plugin_update_notice()
        {
            $buttons = [
                'always_ignore' => __('Always Ignore', 'fastpixel-website-accelerator'),
                'ignore'        => __('Ignore This Time', 'fastpixel-website-accelerator'),
                'clear'         => __('Clear Cache', 'fastpixel-website-accelerator'),
                'always_clear'  => __('Always Clear Cache', 'fastpixel-website-accelerator'),
            ];
            $links = '';
            foreach ($buttons as $choice => $label) {
                $url = wp_nonce_url(admin_url('admin-post.php?action=fastpixel_plugin_update_notice&choice=' . $choice), 'fastpixel_plugin_update_notice');
                $links .= ' <a class="button' . ($choice === 'clear' ? ' button-primary' : '') . '" href="' . esc_url($url) . '">' . esc_html($label) . '</a>';
            }
            $message = esc_html__('A plugin or theme was activated/upgraded/deactivated. Please clear the FastPixel cache if it impacts the front-end pages.', 'fastpixel-website-accelerator');
            $this->notices->remove_flash_notice('plugin-update-purge');
            $this->notices->add_flash_notice($message . '<br/>' . $links, 'warning', true, 'plugin-update-purge');
        }

        /**
         * Runs on `admin_notices` just before the notices are printed. If the
         * "a plugin changed" notice is waiting, rebuild it so its buttons get
         * fresh nonces.
         *
         * @return void
         */
        public function refresh_plugin_update_notice()
        {
            if ($this->notices->has_flash_notice('plugin-update-purge')) {
                $this->add_plugin_update_notice();
            }
        }

        /**
         * Confirmation texts for the notice's "Always ..." buttons, keyed by choice.
         *
         * @return array<string, array{message: string, confirm: string}>
         */
        public function get_plugin_update_confirmations(): array
        {
            return [
                'always_ignore' => [
                    'message' => __('You will not see this notice again on future plugin updates. You can re-enable it at any time in the FastPixel settings.', 'fastpixel-website-accelerator')
                        . "\n\n"
                        . __('Also, you will still be able to manually clear the cache from the FastPixel plugin settings at any moment you need, including when a plugin update impacts your front-end.', 'fastpixel-website-accelerator'),
                    'confirm' => __('OK', 'fastpixel-website-accelerator'),
                ],
                'always_clear'  => [
                    'message' => __('Not recommended. Your cache will be automatically emptied after any plugin update, including the ones that do not impact the front-end. Your website performance will be impacted each time, until all the pages are re-optimized and cached.', 'fastpixel-website-accelerator'),
                    'confirm' => __('Accept', 'fastpixel-website-accelerator'),
                ],
            ];
        }

        /**
         * Pass the confirmation texts to notices.js.
         *
         * @return void
         */
        public function localize_plugin_update_confirmations()
        {
            if (!wp_script_is('fastpixel-notices', 'enqueued')) {
                return;
            }
            wp_localize_script('fastpixel-notices', 'fastpixel_plugin_update_confirm', [
                'choices' => $this->get_plugin_update_confirmations(),
                'cancel'  => __('Cancel', 'fastpixel-website-accelerator'),
            ]);
        }

        /**
         * Handles a click on one of the notice's buttons, then sends the admin
         * back to the page they were on. Any button closes the notice:
         *  - Always Ignore: switch the setting to 'ignore'.
         *  - Ignore This Time: nothing else.
         *  - Clear Cache: clear the cache.
         *  - Always Clear Cache: clear the cache and switch the setting to 'clear'.
         *
         * @return void
         */
        public function admin_plugin_update_notice()
        {
            if (!$this->check_capabilities()) {
                wp_die(esc_html__('Sorry, you are not allowed to do this.', 'fastpixel-website-accelerator'), 403);
            }
            check_admin_referer('fastpixel_plugin_update_notice');
            $choice = isset($_GET['choice']) ? sanitize_key($_GET['choice']) : '';
            $this->notices->remove_flash_notice('plugin-update-purge');
            if ($choice === 'always_ignore') {
                $this->functions->update_option('fastpixel_purge_on_plugin_update', 'ignore');
            } elseif ($choice === 'always_clear') {
                $this->functions->update_option('fastpixel_purge_on_plugin_update', 'clear');
            }
            if ($choice === 'clear' || $choice === 'always_clear') {
                $this->purge_all_with_message_no_request();
            }
            wp_safe_redirect(wp_get_referer() ?: admin_url());
            exit;
        }

        /**
         * Clear the entire cache without triggering fresh re-cache requests
         * and without deleting the on-disk cache folder (short-circuits
         * both fastpixel/purge_all/do_request and
         * fastpixel/purge_all/clear_cache_folder). Optionally posts a
         * success flash notice.
         *
         * @param bool   $display_message
         * @param string $message         Optional override for the notice body.
         * @return bool
         */
        public function purge_all_with_message_no_request(bool $display_message = true, string $message = '')
        {
            if ($this->debug) {
                FASTPIXEL_DEBUG::log('Class FASTPIXEL_Backend_Cache: Purging All Cache on Hook', current_filter());
            }
            //preventing request
            add_filter('fastpixel/purge_all/do_request', function () {
                return false; });
            //preventing folder removal if serve_stale is disabled, becuase it can take much time to remove it
            add_filter('fastpixel/purge_all/clear_cache_folder', function () {
                return false; });
            if ($this->purge_all()) {
                if ($display_message) {
                    if (empty($message)) {
                        $purge_message = __('Cache has been cleared!', 'fastpixel-website-accelerator');
                    } else {
                        $purge_message = $message;
                    }
                    $notices = FASTPIXEL_Notices::get_instance();
                    $notices->add_flash_notice($purge_message, 'success', false, 'purge-all-notice');
                }
                return true;
            }
            return false;
        }

        /**
         * Bound to the fastpixel/post/* and fastpixel/term/* actions: flip
         * the flag so always_purge_urls() runs on fastpixel/shutdown.
         *
         * @return void
         */
        public function run_purge_for_custom_urls() {
            $this->run_purge_for_custom_urls = true;
        }

        /**
         * `fastpixel/shutdown` handler that walks the
         * `fastpixel_always_purge_urls` option, resolves each entry to a
         * FASTPIXEL_Url (via the `fastpixel/backend/always_purge_url`
         * filter — WPML hooks in), deletes the cached file when
         * serve-stale is off and marks it stale.
         *
         * Since 6fdcf5e each entry is also re-requested through
         * FASTPIXEL_Request::cache_request() (one synchronous API call per
         * entry) and flagged as requested on success, mirroring
         * purge_post_object(). Only entries starting with '/' are used, and
         * entries already stale or not cached yet (need_cache) are skipped; the
         * list is split with FASTPIXEL_Functions::split_lines(). Runs only when
         * run_purge_for_custom_urls() flipped the flag during this request.
         *
         * @return void
         */
        public function always_purge_urls() {
            //getting urls to purge
            if ($this->run_purge_for_custom_urls) {
                $urls_setting = $this->functions->get_option('fastpixel_always_purge_urls', '/');
                $urls = $this->functions->split_lines($urls_setting);
                if (!empty($urls) && is_array($urls)) {
                    $request = class_exists('FASTPIXEL\\FASTPIXEL_Request') ? FASTPIXEL_Request::get_instance() : null;
                    //same reason for every url, computed once
                    $reason = $request ? $request->get_purge_reason() : '';
                    foreach($urls as $url) {
                        if (substr($url, 0, 1) != '/') {
                            continue;
                        }
                        $options = [
                            'original_url' => $url
                        ];
                        $full_url = new FASTPIXEL_Url(apply_filters('fastpixel/backend/always_purge_url', get_home_url(null, $url), $options));
                        //skip urls already stale or not cached yet, a visit requests them
                        $status = $this->functions->check_post_cache_status($full_url->get_url());
                        if (!empty($status['need_cache'])) {
                            continue;
                        }
                        //delete cached files if serve stale is disabled(adding this to keep more free space and avoid serving cached pages)
                        if (!$this->serve_stale) {
                            $this->functions->delete_cached_files($full_url->get_url_path());
                        }
                        $this->functions->update_post_cache_variants($full_url->get_url_path(), true);
                        do_action('fastpixel/backend/purged/single/by_url', $full_url->get_url());
                        //invalidating only marks the page stale, request the rebuild like purge_post_object does
                        if ($request) {
                            if ($request->purge_with_reason_request($full_url->get_url(), $reason)) {
                                $this->functions->update_post_cache($full_url->get_url_path(), false, true);
                            }
                        }
                    }
                }
            }
        }
    }
    new FASTPIXEL_Backend_Cache();
}
