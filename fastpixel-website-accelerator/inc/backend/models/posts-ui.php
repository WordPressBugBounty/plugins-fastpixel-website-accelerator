<?php
/**
 * WP_List_Table-based cache status table for the Cache Status admin tab.
 *
 * Renders a paginated list of posts/pages/taxonomies with their cache
 * status. Handles bulk actions (purge, request-cache, exclude, include)
 * against FASTPIXEL_Backend_Cache. Bulk actions call `exit` after issuing
 * a redirect, matching WordPress list-table conventions.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

use WP_Query;
defined('ABSPATH') || exit;

if (!class_exists('WP_List_Table')) {
    require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

if (!class_exists('FASTPIXEL\FASTPIXEL_Posts_Table')) {
    /**
     * Cache Status list table.
     *
     * Extends WordPress core WP_List_Table. Data is supplied by the
     * `fastpixel/status_page/posts_list` filter so different post-type
     * providers can plug in without extending this class.
     */
    class FASTPIXEL_Posts_Table extends \WP_List_Table
    {
        /**
         * Selected post type filter (sanitized ?ptype= query arg).
         *
         * @var string
         */
        protected $selected_post_type;

        /**
         * Current sort direction ('asc'|'desc').
         *
         * @var string
         */
        protected $posts_order = 'asc';

        /**
         * Current sort column ('ID').
         *
         * @var string
         */
        protected $posts_orderby = 'ID';

        /**
         * Shared FASTPIXEL_Functions helper.
         *
         * @var FASTPIXEL_Functions
         */
        protected $functions;

        /**
         * Cached `fastpixel_serve_stale` option value.
         *
         * @var mixed
         */
        protected $serve_stale;

        /**
         * Nonce used by row actions (cache_status_nonce).
         *
         * @var string
         */
        protected $nonce;

        /**
         * Shared FASTPIXEL_Backend_Functions helper.
         *
         * @var FASTPIXEL_Backend_Functions
         */
        protected $be_functions;

        /**
         * Free-text search query (?s=).
         *
         * @var string|null
         */
        protected $search;

        /**
         * Constructor: reads request state, generates the row-action nonce,
         * and dispatches any bulk action present in the request.
         */
        public function __construct() {
            parent::__construct();

            $this->functions    = FASTPIXEL_Functions::get_instance();
            $this->be_functions = FASTPIXEL_Backend_Functions::get_instance();
            $this->serve_stale  = $this->functions->get_option('fastpixel_serve_stale');
            $this->selected_post_type = apply_filters('fastpixel/status_page/default_post_type', '');

            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- wordpress page is accessed without any nonces.
            if (isset($_GET['ptype'])) { 
                $this->selected_post_type = sanitize_key($_GET['ptype']); //phpcs:ignore
            }
            //need to run selected post type actions
            do_action('fastpixel/status_page/selected_post_type', $this->selected_post_type);

            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- wordpress page is accessed without any nonces.
            if (isset($_REQUEST['order']) ) {
                $order = sanitize_key($_REQUEST['order']); //phpcs:ignore
                if (is_string($order) && in_array(strtolower($order), array('asc', 'desc'))) {
                    $this->posts_order = $order;
                }
            }
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- wordpress page is accessed without any nonces.
            if (isset($_REQUEST['orderby'])) {
                $orderby = sanitize_key($_REQUEST['orderby']); //phpcs:ignore
                if (is_string($orderby) && in_array(strtolower($orderby), array('id'))) {
                    if ($orderby == 'id') {
                        $orderby = 'ID';
                    }
                    $this->posts_orderby = $orderby;
                }
            }
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- wordpress page is accessed without any nonces.
            if (isset($_REQUEST['s'])) {
                $search = sanitize_text_field($_REQUEST['s']); //phpcs:ignore
                if (is_string($search)) {
                    $this->search = $search;
                }
            }
            $this->nonce = wp_create_nonce('cache_status_nonce');
            $this->process_bulk_action();
        }

        /**
         * @return array<string, string> Column id => header label.
         */
        public function get_columns()
        {
            return [
                'cb'             => '<input type="checkbox" />',
                'ID'             => esc_html__('ID', 'fastpixel-website-accelerator'),
                'post_title'     => esc_html__('Title', 'fastpixel-website-accelerator'),
                'url'            => esc_html__('URL', 'fastpixel-website-accelerator'),
                'cache_status'   => esc_html__('Cache Status', 'fastpixel-website-accelerator')
            ];
        }

        /**
         * @return string Column id used as the primary column for row actions.
         */
        protected function get_default_primary_column_name()
        {
            return 'post_title';
        }

        /**
         * Renders the URL column, appending the row-action links.
         *
         * @param array $item Row data.
         * @return string HTML for the URL cell.
         */
        // Adding action links to column
        protected function column_url($item)
        {
            $actions = $this->row_actions(apply_filters('fastpixel/status_page/row_actions', [], $item));
            $text = apply_filters('fastpixel/status_page/column_url', $item['url'], $item);
            return sprintf('%1$s %2$s', esc_html($text), $actions);
        }

        /**
         * WP_List_Table hook: resolves query args, fetches rows via the
         * `fastpixel/status_page/posts_list` filter, and sets pagination.
         *
         * @return void
         */
        public function prepare_items()
        {
            $columns = $this->get_columns();
            $hidden = array();
            $sortable = $this->get_sortable_columns();
            $primary = $this->get_default_primary_column_name();
            $this->_column_headers = array($columns, $hidden, $sortable, $primary);

            $fastpixel_per_page = $this->get_items_per_page('fastpixel_per_page', 20);
            $per_page = apply_filters('fastpixel/status_page/posts_per_page', $fastpixel_per_page);
            $current_page = $this->get_pagenum();
            $args = array(
                'post_type'      => $this->selected_post_type,
                'posts_per_page' => $per_page,
                'paged'          => $current_page,
                'current_page'   => $current_page
            );
            if ($this->posts_order && in_array(strtolower($this->posts_order), array('asc', 'desc'))) {
                $args['order'] = $this->posts_order;
            }
            if ($this->posts_orderby && in_array(strtolower($this->posts_orderby), array('id'))) {
                $args['orderby'] = $this->posts_orderby;
            }
            if (!empty($this->search)) {
                $args['s'] = $this->search;
            }
            $this->items = $this->get_table_data($args);
            $total_items = apply_filters('fastpixel/status_page/total_items', 1);
            $total_pages = apply_filters('fastpixel/status_page/total_pages', 1);
            $this->set_pagination_args(
                array(
                    'total_items' => $total_items,
                    'per_page'    => $per_page,
                    'total_pages' => $total_pages // use ceil to round up
                )
            );
        }

        /**
         * @param array $args WP_Query-style args to pass through the filter.
         * @return array Rows for the table (empty unless a provider hooks in).
         */
        protected function get_table_data($args)
        {
            return apply_filters('fastpixel/status_page/posts_list', [], $args);
        }

        /**
         * Default cell renderer for columns without a dedicated method.
         *
         * @param array  $item        Row data.
         * @param string $column_name Column id.
         * @return string Cell HTML/text.
         */
        public function column_default($item, $column_name)
        {
            switch ($column_name) {
                case 'ID':
                    if ($item['ID'] == 'homepage') {
                        return '';
                    }
                    return $item['ID'];
                case 'post_title':
                case 'url':
                case 'cache_status':
                default:
                    return $item[$column_name];
            }
        }

        /**
         * @return array<string, array> Sortable columns definition.
         */
        protected function get_sortable_columns()
        {
            return [
                'ID' => ['id', false, 'id', esc_html__('asc'), 'asc'],
            ];
        }

        /**
         * Renders the top/bottom table nav row (search box, bulk actions,
         * extra filters, pagination) inside a wrapping form.
         *
         * @param string $which 'top' or 'bottom'.
         * @return void Echoes HTML.
         */
        protected function display_tablenav($which)
        {
            $output = '';
            if ($which == 'top') {
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- wordpress page is accessed without any nonces, no data is posted.
                $order = isset($_GET['order']) ? sanitize_key($_GET['order']) : false; //phpcs:ignore
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- wordpress page is accessed without any nonces, no data is posted.
                $orderby = isset($_GET['orderby']) ? sanitize_key($_GET['orderby']) : false; //phpcs:ignore
                $output .= '<form method="get" action="' . esc_url(admin_url('admin.php')) . '">';
            } 
            $output .= $this->display_search($which); 
            $output .=  '<div class="tablenav ' . esc_attr($which) . '">
            <input type="hidden" name="page" value="' . esc_html(FASTPIXEL_TEXTDOMAIN . '-settings') . '" />
            <input type="hidden" name="tab" value="cache-status" />
            ' . (isset($orderby) && $orderby ? '<input type="hidden" name="orderby" value="' . esc_html($orderby) . '" />' : '')
            . (isset($order) && $order ? '<input type="hidden" name="order" value="' . esc_html($order) . '" />' : ''); 
            if ($this->has_items()) {
                $output .= '<div class="alignleft actions bulkactions">';
                ob_start();
                $this->bulk_actions($which); 
                $output .= ob_get_clean();
                $output .= '</div>';
            }
            $output .= $this->extra_tablenav($which);
            ob_start();
            $this->pagination($which);
            $output .= ob_get_clean();
            $output .= '<br class="clear" /></div>';
            if ($which == 'bottom') {
                $output .= '</form>'; 
            }
            $output = apply_filters('fastpixel/status_page/tablenav', $output, $which);
            echo $output; // phpcs:ignore
        }

        /**
         * WP_List_Table extension point: returns extra HTML shown next to
         * the bulk actions. Currently only used on the top tablenav.
         *
         * @param string $which 'top' or 'bottom'.
         * @return string|void Extra HTML for the top nav, or void.
         */
        protected function extra_tablenav($which)
        {
            switch ($which) {
                case 'top':
                    return $this->display_posts_filter('posts_filter');
                    break;
                case 'bottom':
                    break;
                default:
                    break;
            }
        }

        /**
         * Builds the post-type <select> filter shown above the table.
         *
         * @param string|false $id Element identifier; when false returns null.
         * @return string|null HTML markup, or null when $id === false.
         */
        protected function display_posts_filter($id = false) {
            if ($id == false) {
                return;
            }
            $options = apply_filters('fastpixel/status_page/options', '', $this->selected_post_type);
            $output = '<div class="fastpixel-post-types-selector-container alignleft actions">';
            $output .= '<select name="ptype">'.$options.'</select>';
            $output .= apply_filters('fastpixel/status_page/extra_filters', '');
            $output .= '<input type="submit" value="' .esc_html__('Filter', 'fastpixel-website-accelerator') . '" class="fastpixel-post-types-submit-button button action"/>';
            $output .= '</div>';
            wp_kses($output, ['div' => ['class' => []], 'select' => ['name' =>[]], 'option' => ['value' => [], 'selected' => []], 'optgroup' => ['label' => []], 'input' => ['type' => [], 'value' => [], 'class' => []]]);
            $output = apply_filters('fastpixel/status_page/display_posts_filter', $output, ['id' => $id, 'selected_post_type' => $this->selected_post_type]);
            return $output;
        }

        /**
         * Renders the bulk-selection checkbox for a row.
         *
         * @param array $item Row data (must contain 'ID' and 'cachestatus').
         * @return string HTML for the checkbox, or '' for rows without an ID.
         */
        public function column_cb($item)
        {
            if (!empty($item['ID'])) {
                return sprintf('<input type="checkbox" name="rid[]" value="%1$s" data-status="%2$s"/>', esc_html($item['ID']), esc_html($item['cachestatus']));
            } else {
                return '';
            }
        }

        /**
         * @return array<string, string> Bulk action slug => localized label.
         */
        public function get_bulk_actions()
        {
            $action = array(
                'purge' => esc_html__('Purge Cache', 'fastpixel-website-accelerator'),
                'request' => esc_html__('Cache Pages', 'fastpixel-website-accelerator'),
                'exclude' => esc_html__('Exclude Pages', 'fastpixel-website-accelerator'),
                'include' => esc_html__('Include Pages', 'fastpixel-website-accelerator')
            );
            return $action;
        }

        /**
         * Loads the persisted exclusions list (`fastpixel_exclusions`
         * option) split into an array of trimmed lowercase entries.
         *
         * @return string[] Exclusion paths.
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
            return array_values($exclusions);
        }

        /**
         * Persists a de-duplicated exclusions list back to options and
         * syncs it to the config file.
         *
         * @param string[] $exclusions Exclusion paths.
         * @return void
         */
        protected function save_exclusions_list($exclusions = [])
        {
            $exclusions = array_values(array_unique(array_filter($exclusions)));
            $this->functions->update_option('fastpixel_exclusions', implode("\r\n", $exclusions));
            $this->functions->sync_exclusions_to_config();
        }

        /**
         * Resolves a list of row ids to their normalized URL paths for use
         * with the exclusions list. Paths are lowercased and trailing-slashed.
         *
         * @param array          $rids           Row ids to resolve.
         * @param string|false   $statuses_type  Type flag passed to filters.
         * @return string[] Unique, non-empty paths.
         */
        protected function get_bulk_action_paths($rids = [], $statuses_type = false)
        {
            $paths = [];
            foreach ($rids as $rid) {
                $filter_args = ['id' => $rid, 'selected_of_type' => $this->selected_post_type, 'type' => $statuses_type];
                $permalink_to_reset = apply_filters('fastpixel/backend/bulk/purge_single', '', $filter_args);
                if (!empty($permalink_to_reset) && !is_wp_error($permalink_to_reset)) {
                    $url_obj = new FASTPIXEL_Url($permalink_to_reset);
                    $path = $url_obj->get_path();
                    if ($path !== '/') {
                        $path = untrailingslashit($path) . '/';
                    }
                    if (!empty($path)) {
                        $paths[] = strtolower($path);
                    }
                }
            }
            return array_values(array_unique(array_filter($paths)));
        }

        /**
         * Dispatches the current bulk action.
         *
         * Supported actions: purge, request, exclude, include. In every
         * branch (including "no rows selected") this method issues a
         * wp_redirect() followed by exit, so it never returns when an
         * action is being processed.
         *
         * @return void
         */
        public function process_bulk_action()
        {
            // If the reset bulk action is triggered
            $action = $this->current_action();
            $supported_actions = ['purge', 'request', 'exclude', 'include'];
            $rids = [];
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- wordpress page is accessed without any nonces, no data is posted.
            if (isset($_GET['rid']) && is_array($_GET['rid']) && count($_GET['rid']) > 0) {
                foreach ($_GET['rid'] as $rid) { //phpcs:ignore
                    $rids[] = sanitize_key($rid);
                }
            }
            if (in_array($action, $supported_actions, true)) {
                $args = array(
                    'page'    => FASTPIXEL_TEXTDOMAIN . '-settings',
                    'paged'   => $this->get_pagenum(), 
                    'ptype'   => $this->selected_post_type,
                    'order'   => $this->posts_order,
                    'orderby' => $this->posts_orderby,
                    's'       => $this->search
                );
                if (empty($rids)) {
                    wp_redirect(esc_url_raw(add_query_arg($args, admin_url('admin.php'))) . '#cache-status');
                    exit;
                }
                $notices = FASTPIXEL_Notices::get_instance();
                $statuses_type = apply_filters('fastpixel/backend/bulk/type', false, ['selected_of_type' => $this->selected_post_type]);
                if ($action == 'exclude' || $action == 'include') {
                    $exclusions = $this->get_exclusions_list();
                    $target_paths = $this->get_bulk_action_paths($rids, $statuses_type);
                    $before_count = count($exclusions);
                    if ($action == 'exclude') {
                        $exclusions = array_values(array_unique(array_merge($exclusions, $target_paths)));
                        $r_count = count($exclusions) - $before_count;
                    } else {
                        $exclusions = array_values(array_diff($exclusions, $target_paths));
                        $r_count = $before_count - count($exclusions);
                    }
                    if ($r_count > 0) {
                        $this->save_exclusions_list($exclusions);
                        $post_type_name = apply_filters('fastpixel/backend/bulk/post_type_name', '', ['selected_of_type' => $this->selected_post_type, 'count' => $r_count]);
                        if ($action == 'exclude') {
                            /* translators: %1 should be a posts count, %2 post type name */
                            $notices->add_flash_notice(sprintf(esc_html__('Excluded %1$d %2$s from cache', 'fastpixel-website-accelerator'), esc_html($r_count), esc_html($post_type_name)), 'success', false);
                        } else {
                            /* translators: %1 should be a posts count, %2 post type name */
                            $notices->add_flash_notice(sprintf(esc_html__('Included %1$d %2$s in cache', 'fastpixel-website-accelerator'), esc_html($r_count), esc_html($post_type_name)), 'success', false);
                        }
                    } else {
                        $notices->add_flash_notice(esc_html__('No changes were needed.', 'fastpixel-website-accelerator'), 'notice', false);
                    }
                    wp_redirect(esc_url_raw(add_query_arg($args, admin_url('admin.php'))) . '#cache-status');
                    exit;
                }
                $k = 20;
                if (count($rids) <= $k) {
                    $k = count($rids);
                } else {
                    $notices->add_flash_notice(esc_html__('Max 20 posts can be sent per one request', 'fastpixel-website-accelerator'), 'notice', false);
                }
                // loop over the array of IDs and request page cache
                $be_cache = FASTPIXEL_Backend_Cache::get_instance();
                $r_count = 0;
                for ($i = 0; $i < $k; $i++) {
                    $filter_args = ['id' => $rids[$i], 'selected_of_type' => $this->selected_post_type, 'type' => $statuses_type];
                    //handling post purge
                    $cache_reset_type = apply_filters('fastpixel/backend/bulk/reset_type', 'url', $filter_args);
                    $cache_requested = false;
                    if ($cache_reset_type == 'url') {
                        $permalink_to_reset = apply_filters('fastpixel/backend/bulk/purge_single', '', $filter_args);
                        if (!empty($permalink_to_reset)) {
                            $filter_args['url'] = $permalink_to_reset;
                            $cache_requested = $be_cache->purge_cache_by_url($filter_args);
                        }
                    } else {
                        $filter_args['post_id'] = $rids[$i];
                        $cache_requested = $be_cache->purge_cache_by_id($filter_args);
                    }
                    if ($cache_requested) {
                        $r_count++;
                    }
                }
                $filter_args['count'] = $r_count;
                $post_type_name = apply_filters('fastpixel/backend/bulk/post_type_name', '', $filter_args);
                
                /* translators: %1 should be a posts count, %2 post type name */
                $notices->add_flash_notice(sprintf(esc_html__('Cache has been purged for %1$d %2$s', 'fastpixel-website-accelerator'), esc_html($r_count), esc_html($post_type_name)), 'success', false);
                wp_redirect(esc_url_raw(add_query_arg($args, admin_url('admin.php'))) . '#cache-status');
                exit;
            }
        }

        /**
         * Renders the search input for post-type providers that opt in
         * via the `fastpixel/status_page/display_search` filter.
         *
         * @param string $which 'top' or 'bottom'.
         * @return string HTML (empty when search is disabled).
         */
        protected function display_search($which = 'top') {
            $output = '';
            //preventing search field display for non-post types lists
            $display_search = apply_filters('fastpixel/status_page/display_search', false);
            if ($display_search) {
                $post_type_name = apply_filters('fastpixel/status_page/search/post_type_name', __('Posts', 'fastpixel-website-accelerator'), $this->selected_post_type);
                switch ($which) {
                    case 'top':
                        /* translators: %s is used to display Post type */
                        $search_text = sprintf(esc_html__('Search %s', 'fastpixel-website-accelerator'), esc_html($post_type_name));
                        $output .= '<p class="search-box"><label class="-reader-text" for="post-search-input">' . $search_text . ':</label>';
                        $output .= '<input type="search" id="post-search-input" name="s" value="' . (!empty($this->search) ? esc_attr($this->search) : '') .'"/>
                            <input type="submit" id="search-submit" class="button" value="' . $search_text . '"></p>';
                        break;
                    case 'bottom':
                        break;
                    default:
                        break;
                }
            }
            $output = apply_filters('fastpixel/status_page/display_search_html', $output, $which);
            return $output;
        }
    }
}
