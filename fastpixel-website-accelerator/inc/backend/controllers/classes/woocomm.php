<?php
/**
 * WooCommerce compatibility for cache exclusions and product-purge routines.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_WooCommerce_Compatibility')) {
    /**
     * Adds Woo-specific settings (exclude products / categories / tags),
     * purges product/shop/homepage cache on stock or product changes, and
     * excludes cart/checkout/account/thank-you/product-category/product-tag
     * URLs from caching.
     *
     * Only instantiated on `plugins_loaded` when the `WooCommerce` class is
     * loaded. Hooks:
     *  - `woocommerce_thankyou` (priority 0) — flag the current request as
     *    a thank-you page so it is bypassed.
     *  - `woocommerce_product_set_stock`, `woocommerce_variation_set_stock`
     *    — purge product / parent-product + shop + homepage.
     *  - `wc_scheduled_sales` (priority 5 + 15) — capture affected product
     *    ids before Woo processes them, then purge them after.
     *  - `woocommerce_new_product`, `woocommerce_update_product`,
     *    `woocommerce_delete_product` (admin only) — purge cache accordingly.
     *  - `woocommerce_product_object_updated_props` — purge when props change.
     *  - `fastpixel/post/trashed` — purge trashed products.
     *  - `fastpixel/backend_functions/cache_status_display/excluded` (10 + 11)
     *  - `fastpixel/settings_tab/init_settings` + `_save_options`
     *  - `fastpixel/settings_tab/purge_all` — signal purge-all when the
     *    "exclude all" checkboxes change.
     *  - `fastpixel/settings_tab/disabled_post_types` — hide 'product' from
     *    the exclusion picker.
     *  - `fastpixel/admin_bar/purge_this_button_exclude` (15)
     *  - `fastpixel/backend/purge/single/(post|term)/is_excluded` (10)
     *  - `fastpixel/backend/posts_statuses/init/excluded_post_types`
     *  - `fastpixel/is_cache_request_allowed/excluded[/post_types]` (frontend).
     */
    class FASTPIXEL_WooCommerce_Compatibility {
        /** @var FASTPIXEL_Functions Options accessor. */
        protected $functions;
        /** @var bool `fastpixel_woocommerce_exclude_products` snapshot. */
        protected $exclude_all_products = false;
        /** @var bool `fastpixel_woocommerce_exclude_categories` snapshot. */
        protected $exclude_all_categories = false;
        /** @var bool `fastpixel_woocommerce_exclude_tags` snapshot. */
        protected $exclude_all_tags = false;
        /** @var bool Whether the settings save should trigger a full purge. */
        protected $purge_all = false;
        /** @var FASTPIXEL_Backend_Functions Shared helpers (form printers). */
        protected $be_functions;

        /** @var int|false Cart page id. */
        protected $cart_page_id;
        /** @var int|false Checkout page id. */
        protected $checkout_page_id;
        /** @var int|false My-account page id. */
        protected $account_page_id;
        /** @var bool True on the WooCommerce Thank You page (bypass cache). */
        protected $is_thanks_page = false;
        /** @var int[] Product ids captured before Woo processes scheduled sales. */
        protected $scheduled_sale_product_ids = [];

        /**
         * Snapshot the Woo options and page ids, then register the many
         * hooks described in the class docblock.
         */
        public function __construct() {
            $this->functions              = FASTPIXEL_Functions::get_instance();
            $this->be_functions           = FASTPIXEL_Backend_Functions::get_instance();
            $this->exclude_all_products   = (bool) $this->functions->get_option('fastpixel_woocommerce_exclude_products', false);
            $this->exclude_all_categories = (bool) $this->functions->get_option('fastpixel_woocommerce_exclude_categories', false);
            $this->exclude_all_tags       = (bool) $this->functions->get_option('fastpixel_woocommerce_exclude_tags', false);
            $this->cart_page_id           = get_option('woocommerce_cart_page_id');
            $this->checkout_page_id       = get_option('woocommerce_checkout_page_id');
            $this->account_page_id        = get_option('woocommerce_myaccount_page_id');
            add_action('woocommerce_thankyou', function () {
                $this->is_thanks_page = true;
            }, 0, 1);
            //purge product page cache when stock quantity changes (e.g. after purchase)
            add_action('woocommerce_product_set_stock', [$this, 'purge_cache_on_stock_change'], 10, 1);
            add_action('woocommerce_variation_set_stock', [$this, 'purge_cache_on_stock_change'], 10, 1);
            //purge product page cache when scheduled sale price starts or ends via cron
            //priority 5 runs before WooCommerce processes sales (default priority 10) to capture affected product IDs
            add_action('wc_scheduled_sales', [$this, 'capture_scheduled_sale_products'], 5);
            //priority 15 runs after WooCommerce has processed the sales to purge the cached pages
            add_action('wc_scheduled_sales', [$this, 'purge_cache_on_scheduled_sales'], 15);
            if (is_admin()) {
                add_action('woocommerce_new_product', [$this, 'purge_cache'], 10, 2); //resetting cache on product creation
                add_action('woocommerce_update_product', [$this, 'purge_cache'], 10, 2);
                add_action('woocommerce_product_object_updated_props', [$this, 'purge_cache_product_object_updated_props'], 10, 2);
                add_action('woocommerce_delete_product', [$this, 'purge_cache_on_delete'], 10, 1); //resetting cache on product deletion
                add_action('fastpixel/post/trashed', [$this, 'purge_cache_on_trash'], 10, 1); //resetting cache on product trash

                add_filter('fastpixel/backend_functions/cache_status_display/excluded', [$this, 'status_page_check_products_excluded'], 10, 2);
                add_filter('fastpixel/backend_functions/cache_status_display/excluded', [$this, 'status_page_check_taxonomies_excluded'], 11, 2);
                add_action('fastpixel/settings_tab/save_options', [$this, 'save_options']);
                add_action('fastpixel/settings_tab/init_settings', function () {
                    $this->register_settings();
                });
                add_filter('fastpixel/settings_tab/purge_all', [$this, 'get_purge_all_status']);
                add_filter('fastpixel/settings_tab/disabled_post_types', [$this, 'backend_remove_from_post_types_selector'], 10, 1);
            }
            add_filter('fastpixel/admin_bar/purge_this_button_exclude', [$this, 'admin_bar_purge_this_button_exclude'], 15, 2);
            add_filter('fastpixel/backend/purge/single/post/is_excluded', [$this, 'backend_purge_post_check_is_excluded'], 10, 2);
            add_filter('fastpixel/backend/purge/single/term/is_excluded', [$this, 'backend_purge_term_check_is_excluded'], 10, 2);
            add_action('fastpixel/backend/posts_statuses/init/excluded_post_types', [$this, 'check_product_type_is_excluded'], 10, 1);
            //frontend request
            add_filter('fastpixel/is_cache_request_allowed/excluded', [$this, 'check_is_excluded'], 10, 2);
            add_action('fastpixel/is_cache_request_allowed/excluded/post_types', [$this, 'check_product_type_is_excluded'], 10, 1);
        }

        /**
         * `woocommerce_new_product` / `woocommerce_update_product`
         * callback: purge the product page and, when relevant, the shop
         * page and homepage.
         *
         * @param int    $id
         * @param object $product
         * @return void
         */
        public function purge_cache($id, $product): void
        {
            if (class_exists('FASTPIXEL\FASTPIXEL_Backend_Cache')) {
                $cache = FASTPIXEL_Backend_Cache::get_instance();
                $cache->purge_cache_by_id($id); //doing cache request
                $shop_page_id = get_option('woocommerce_shop_page_id');
                if (!empty($shop_page_id)) {
                    $cache->purge_cache_by_id($shop_page_id); //doing cache request for shop page
                }
                //purge homepage in case the product is displayed there
                $front_page_id = get_option('page_on_front');
                if (!empty($front_page_id)) {
                    $cache->purge_cache_by_id($front_page_id);
                } else {
                    $cache->purge_cache_by_url(home_url('/'));
                }
            }
        }

        /**
         * `woocommerce_product_set_stock` / `woocommerce_variation_set_stock`
         * callback: purge the product page (parent for variations) plus the
         * shop page and homepage. Uses purge_cache_by_url() so it works even
         * during frontend purchases when the current user lacks edit_post.
         *
         * @param object $product
         * @return void
         */
        public function purge_cache_on_stock_change($product): void
        {
            if (class_exists('FASTPIXEL\FASTPIXEL_Backend_Cache')) {
                $cache = FASTPIXEL_Backend_Cache::get_instance();
                //using purge_cache_by_url to bypass capability checks that block purges during frontend purchases
                //for variations, purge the parent product page
                if ($product->is_type('variation')) {
                    $parent_id = $product->get_parent_id();
                    if (!empty($parent_id)) {
                        $cache->purge_cache_by_url(get_permalink($parent_id));
                    }
                } else {
                    $cache->purge_cache_by_url(get_permalink($product->get_id()));
                }
                $shop_page_id = get_option('woocommerce_shop_page_id');
                if (!empty($shop_page_id)) {
                    $cache->purge_cache_by_url(get_permalink($shop_page_id));
                }
                //purge homepage in case the product is displayed there
                $cache->purge_cache_by_url(home_url('/'));
            }
        }

        /**
         * `wc_scheduled_sales` (priority 5) callback: snapshot the product
         * ids whose scheduled sale is starting or ending before WooCommerce
         * clears their sale-date meta.
         *
         * @return void
         */
        public function capture_scheduled_sale_products(): void
        {
            //capture product IDs before WooCommerce processes and clears their sale dates
            $data_store = \WC_Data_Store::load('product');
            $starting_sales = $data_store->get_starting_sales();
            $ending_sales   = $data_store->get_ending_sales();
            $this->scheduled_sale_product_ids = array_unique(array_merge($starting_sales, $ending_sales));
        }

        /**
         * `wc_scheduled_sales` (priority 15) callback: purge the cache for
         * every product id captured by capture_scheduled_sale_products(),
         * plus the shop page and homepage.
         *
         * @return void
         */
        public function purge_cache_on_scheduled_sales(): void
        {
            if (empty($this->scheduled_sale_product_ids)) {
                return;
            }
            if (class_exists('FASTPIXEL\FASTPIXEL_Backend_Cache')) {
                $cache = FASTPIXEL_Backend_Cache::get_instance();
                foreach ($this->scheduled_sale_product_ids as $product_id) {
                    $cache->purge_cache_by_url(get_permalink($product_id));
                }
                $shop_page_id = get_option('woocommerce_shop_page_id');
                if (!empty($shop_page_id)) {
                    $cache->purge_cache_by_url(get_permalink($shop_page_id));
                }
                //purge homepage in case the product is displayed there
                $cache->purge_cache_by_url(home_url('/'));
            }
            $this->scheduled_sale_product_ids = [];
        }

        /**
         * `woocommerce_product_object_updated_props` callback: run
         * purge_cache() whenever any product prop changes.
         *
         * @param object $product
         * @param mixed  $propertie Ignored.
         * @return void
         */
        public function purge_cache_product_object_updated_props($product, $propertie) {
            if ($product) {
                $this->purge_cache($product->get_id(), $product);
            }
        }

        /**
         * `woocommerce_delete_product` callback: delete every cached file
         * for the removed product and re-cache the shop page.
         *
         * @param int    $id
         * @param object $product
         * @return void
         */
        public function purge_cache_on_delete($id, $product): void
        {
            $url = new FASTPIXEL_Url( (int) $id);
            $path = untrailingslashit($url->get_url_path());
            $this->functions->delete_cached_files($path); //removing cached files for product page
            if (class_exists('FASTPIXEL\FASTPIXEL_Backend_Cache')) {
                $shop_page_id = get_option('woocommerce_shop_page_id');
                if (!empty($shop_page_id)) {
                    FASTPIXEL_Backend_Cache::get_instance()->purge_cache_by_id($shop_page_id); //doing cache request for shop page
                }
            }
        }

        /**
         * `fastpixel/post/trashed` callback: remove the cached file for a
         * trashed product (name un-trashified back to the original slug)
         * and re-cache the shop page.
         *
         * @param int $id
         * @return void
         */
        public function purge_cache_on_trash($id): void
        {
            $post = get_post($id);
            if ($post->post_type == 'product') {
                //removing cache for trashed product
                if (preg_match('/__trashed/i', $post->post_name)) {
                    $post->post_name = preg_replace('/__trashed/i', '', $post->post_name);
                }
                $url = new FASTPIXEL_Url(get_the_permalink($post));
                $path = untrailingslashit($url->get_url_path());
                $this->functions->delete_cached_files($path);
                if (class_exists('FASTPIXEL\FASTPIXEL_Backend_Cache')) {
                    $shop_page_id = get_option('woocommerce_shop_page_id');
                    if (!empty($shop_page_id)) {
                        FASTPIXEL_Backend_Cache::get_instance()->purge_cache_by_id($shop_page_id); //doing cache request for shop page
                    }
                }
            }
        }

        /**
         * Register the three Woo exclusion options and their Settings API
         * fields inside a dedicated "WooCommerce" section on the Pages tab.
         *
         * @return void
         */
        protected function register_settings() {
            register_setting(FASTPIXEL_TEXTDOMAIN . '-settings', 'fastpixel_woocommerce_exclude_products', ['type' => 'string', 'sanitize_callback' => [$this, 'sanitize_fastpixel_woocommerce_exclude_products_cb']]);
            register_setting(FASTPIXEL_TEXTDOMAIN . '-settings', 'fastpixel_woocommerce_exclude_categories', ['type' => 'string', 'sanitize_callback' => [$this, 'sanitize_fastpixel_woocommerce_exclude_categories_cb']]);
            register_setting(FASTPIXEL_TEXTDOMAIN . '-settings', 'fastpixel_woocommerce_exclude_tags', ['type' => 'string', 'sanitize_callback' => [$this, 'sanitize_fastpixel_woocommerce_exclude_tags_cb']]);

            // Register a new section in the "settings" page.
            add_settings_section(
                'fastpixel_woocommerce_settings_section',
                __('WooCommerce', 'fastpixel-website-accelerator'),
                null,
                FASTPIXEL_TEXTDOMAIN,
                [
                    'before_section' => '<div class="fastpixel-woocommerce-settings-section">',
                    'after_section'  => '</div>'
                ]
            );
            $field_title = esc_html__('Exclude All Products', 'fastpixel-website-accelerator');
            add_settings_field(
                'fastpixel_woocommerce_exclude_products',
                $field_title,
                [$this, 'fastpixel_woocommerce_exclude_products_callback'],
                FASTPIXEL_TEXTDOMAIN,
                'fastpixel_woocommerce_settings_section',
                [
                    'class' => 'fastpixel-settings-form-row',
                    'label' => $field_title
                ]
            );
            $field_title = esc_html__('Exclude All Categories', 'fastpixel-website-accelerator');
            add_settings_field(
                'fastpixel_woocommerce_exclude_categories',
                $field_title,
                [$this, 'fastpixel_woocommerce_exclude_categories_callback'],
                FASTPIXEL_TEXTDOMAIN,
                'fastpixel_woocommerce_settings_section',
                [
                    'class' => 'fastpixel-settings-form-row',
                    'label' => $field_title
                ]
            );
            $field_title = esc_html__('Exclude All Tags', 'fastpixel-website-accelerator');
            add_settings_field(
                'fastpixel_woocommerce_exclude_tags',
                $field_title,
                [$this, 'fastpixel_woocommerce_exclude_tags_callback'],
                FASTPIXEL_TEXTDOMAIN,
                'fastpixel_woocommerce_settings_section',
                [
                    'class' => 'fastpixel-settings-form-row',
                    'label' => $field_title
                ]
            );
        }

        /**
         * Render the "Exclude All Products" checkbox.
         *
         * @param array $args
         * @return void
         */
        public function fastpixel_woocommerce_exclude_products_callback($args) {
            // Get the value of the setting we've registered with register_setting()
            $exclude_products = $this->functions->get_option('fastpixel_woocommerce_exclude_products');
            $this->be_functions->print_checkbox([
                'field_name'  => 'fastpixel_woocommerce_exclude_products',
                'checked'     => $exclude_products,
                'label'       => $args['label'],
                'description' => esc_html__('Exclude all WooCommerce products from cache.', 'fastpixel-website-accelerator')
            ], true);
        }

        /**
         * Render the "Exclude All Categories" checkbox.
         *
         * @param array $args
         * @return void
         */
        public function fastpixel_woocommerce_exclude_categories_callback($args) {
            // Get the value of the setting we've registered with register_setting()
            $exclude_categories = $this->functions->get_option('fastpixel_woocommerce_exclude_categories');
            $this->be_functions->print_checkbox([
                'field_name'  => 'fastpixel_woocommerce_exclude_categories',
                'checked'     => $exclude_categories,
                'label'       => $args['label'],
                'description' => esc_html__('Exclude all WooCommerce categories from cache.', 'fastpixel-website-accelerator')
            ], true);
        }

        /**
         * Render the "Exclude All Tags" checkbox.
         *
         * @param array $args
         * @return void
         */
        public function fastpixel_woocommerce_exclude_tags_callback($args)
        {
            // Get the value of the setting we've registered with register_setting()
            $exclude_tags = $this->functions->get_option('fastpixel_woocommerce_exclude_tags');
            $this->be_functions->print_checkbox([
                'field_name'  => 'fastpixel_woocommerce_exclude_tags',
                'checked'     => $exclude_tags,
                'label'       => $args['label'],
                'description' => esc_html__('Exclude all WooCommerce tags from cache.', 'fastpixel-website-accelerator')
            ], true);
        }

        /**
         * Persist the three Woo exclusion options from a validated POST.
         *
         * @return false|null False when the request cannot be validated.
         */
        public function save_options()
        {
            if (sanitize_text_field($_SERVER['REQUEST_METHOD']) !== 'POST' || (defined('DOING_AJAX') && DOING_AJAX) ||
                check_admin_referer('fastpixel-settings', 'fastpixel-nonce') == false ||
                empty($_POST['fastpixel-action']) || sanitize_key($_POST['fastpixel-action']) != 'save_settings'
            ) {
                return false;
            }
            $fastpixel_woocommerce_exclude_products = !empty($_POST['fastpixel_woocommerce_exclude_products']) && 1 == sanitize_text_field($_POST['fastpixel_woocommerce_exclude_products']) ? 1 : 0;
            $this->functions->update_option('fastpixel_woocommerce_exclude_products', (bool) $fastpixel_woocommerce_exclude_products);
            $fastpixel_woocommerce_exclude_categories = !empty($_POST['fastpixel_woocommerce_exclude_categories']) && 1 == sanitize_text_field($_POST['fastpixel_woocommerce_exclude_categories']) ? 1 : 0;
            $this->functions->update_option('fastpixel_woocommerce_exclude_categories', (bool) $fastpixel_woocommerce_exclude_categories);
            $fastpixel_woocommerce_exclude_tags = !empty($_POST['fastpixel_woocommerce_exclude_tags']) && 1 == sanitize_text_field($_POST['fastpixel_woocommerce_exclude_tags']) ? 1 : 0;
            $this->functions->update_option('fastpixel_woocommerce_exclude_tags', (bool) $fastpixel_woocommerce_exclude_tags);
        }

        /**
         * `fastpixel/is_cache_request_allowed/excluded` callback: exclude
         * cart/checkout/order-received/my-account URLs (and the thank-you
         * page) from being cached on the frontend.
         *
         * @param bool          $status
         * @param FASTPIXEL_Url $url
         * @return bool
         */
        //function to check if woocommerce cart/checkout/product/category/tag is excluded
        public function check_is_excluded($status, $url)
        {
            if ($this->check_product_category_is_excluded($status, $url)) {
                return true;
            }
            if ($this->check_product_tag_is_excluded($status, $url)) {
                return true;
            }
            if ($this->is_thanks_page) {
                return true;
            }
            $home_url = home_url();
            $current_url = preg_replace('/\?.*/i', '', $url->get_url());
            //checking for woocommerce
            if (function_exists('wc_get_cart_url')) {
                //comparing with cart url
                if (wc_get_cart_url() != $home_url && wc_get_cart_url() == $current_url) {
                    return true;
                }
            }
            if (function_exists('wc_get_checkout_url')) {
                //comparing with checkout url
                if (wc_get_checkout_url() != $home_url && wc_get_checkout_url() == $current_url) {
                    return true;
                }
            }
            //extra check for order confirmation page
            if (function_exists('wc_get_endpoint_url')) {
                //comparing with new order url
                $order_received_url = wc_get_endpoint_url('order-received', null, wc_get_checkout_url());
                if ($order_received_url != $home_url && strpos($current_url, $order_received_url) !== false) {
                    return true;
                }
            }
            if (function_exists('wc_get_page_id')) {
                //comparing with my-account url
                $my_account_url = get_permalink(wc_get_page_id('myaccount'));
                if ($my_account_url && $my_account_url != $home_url && $my_account_url == $current_url) {
                    return true;
                }
            }
            if (function_exists('is_account_page')) {
                //comparing with account url
                if (is_account_page()) {
                    return true;
                }
            }
            return false;
        }

        /**
         * `fastpixel/backend_functions/cache_status_display/excluded`
         * callback (priority 10): mark product rows as excluded when
         * exclude-all-products is on, and cart/checkout/my-account pages
         * as excluded.
         *
         * @param bool  $status
         * @param array $args
         * @return bool
         */
        public function status_page_check_products_excluded($status, $args) {
            if ($status) {
                return $status;
            }
            if (((!empty($args['selected_of_type']) && $args['selected_of_type'] == 'product') || //for cache status page
                 (!empty($args['post_type']) && $args['post_type'] == 'product'))  //for top admin bar
                && $this->exclude_all_products) {
                $status = true;
            }
            if (((!empty($args['selected_of_type']) && $args['selected_of_type'] == 'page') || //for cache status page
                 (!empty($args['post_type']) && $args['post_type'] == 'page')) ) { //for top admin bar
                if (!empty($args['id']) &&
                    ($args['id'] == $this->cart_page_id ||
                    $args['id'] == $this->checkout_page_id ||
                    $args['id'] == $this->account_page_id)) {
                    $status = true;
                }
            }

            return $status;
        }

        /**
         * `fastpixel/backend_functions/cache_status_display/excluded`
         * callback (priority 11): mark product_cat/product_tag term rows
         * as excluded when the matching "exclude all" toggle is on.
         *
         * @param bool  $status
         * @param array $args
         * @return bool
         */
        public function status_page_check_taxonomies_excluded($status, $args)
        {
            if ($status) {
                return $status;
            }
            if (!empty($args['taxonomy'])) {
                if ($args['taxonomy'] == 'product_cat' && $this->exclude_all_categories) { //for cache status page and categories
                    $status = true;
                } else if ($args['taxonomy'] == 'product_tag' && $this->exclude_all_tags) { //for cache status page and tags
                    $status = true;
                }
            }

            return $status;
        }

        /**
         * `fastpixel/backend/posts_statuses/init/excluded_post_types` /
         * `fastpixel/is_cache_request_allowed/excluded/post_types`
         * callback: add 'product' to the excluded post types when the
         * global toggle is on.
         *
         * @param string[] $post_types
         * @return string[]
         */
        public function check_product_type_is_excluded($post_types) {
            if ($this->exclude_all_products) {
                $post_types[] = 'product';
            }
            return $post_types;
        }

        /**
         * @param bool          $status
         * @param FASTPIXEL_Url $url
         * @return bool True when the current request is a product_cat
         *              archive and exclude-all-categories is on.
         */
        protected function check_product_category_is_excluded($status, $url)
        {
            if ($status) {
                return $status;
            }
            if (is_tax('product_cat') && $this->exclude_all_categories) {
                $status = true;
            }
            return $status;
        }

        /**
         * @param bool          $status
         * @param FASTPIXEL_Url $url
         * @return bool True when the current request is a product_tag
         *              archive and exclude-all-tags is on.
         */
        protected function check_product_tag_is_excluded($status, $url)
        {
            if ($status) {
                return $status;
            }
            if (is_tax('product_tag') && $this->exclude_all_tags) {
                $status = true;
            }
            return $status;
        }

        /**
         * `fastpixel/admin_bar/purge_this_button_exclude` callback:
         * exclude the admin-bar single-purge button on products / Woo
         * taxonomies when the matching global toggle is on.
         *
         * @param bool  $status
         * @param array $args
         * @return bool
         */
        public function admin_bar_purge_this_button_exclude($status, $args) {
            if ($status) {
                return $status;
            }
            if (empty($args['post_type'])) {
                return false;
            }
            if ($args['post_type'] == 'product') {
                return $this->status_page_check_products_excluded($status, $args);
            } else if ($args['post_type'] == 'taxonomy') {
                $term = get_term($args['id']);
                if ($term->taxonomy == 'product_cat' && $this->exclude_all_categories) {
                    return true;
                } else if ($term->taxonomy == 'product_tag' && $this->exclude_all_tags) {
                    return true;
                }
            }
            return false;
        }

        /**
         * Flip $purge_all when exclude-all-products changes so the global
         * settings save triggers a full cache purge.
         *
         * @param mixed $value
         * @return mixed
         */
        public function sanitize_fastpixel_woocommerce_exclude_products_cb($value) {
            $old_value = $this->functions->get_option('fastpixel_woocommerce_exclude_products');
            if ($value != $old_value) {
                $this->purge_all = true;
            }
            return $value;
        }

        /**
         * Flip $purge_all when exclude-all-categories changes.
         *
         * @param mixed $value
         * @return mixed
         */
        public function sanitize_fastpixel_woocommerce_exclude_categories_cb($value)
        {
            $old_value = $this->functions->get_option('fastpixel_woocommerce_exclude_categories');
            if ($value != $old_value) {
                $this->purge_all = true;
            }
            return $value;
        }

        /**
         * Flip $purge_all when exclude-all-tags changes.
         *
         * @param mixed $value
         * @return mixed
         */
        public function sanitize_fastpixel_woocommerce_exclude_tags_cb($value)
        {
            $old_value = $this->functions->get_option('fastpixel_woocommerce_exclude_tags');
            if ($value != $old_value) {
                $this->purge_all = true;
            }
            return $value;
        }

        /**
         * `fastpixel/settings_tab/purge_all` callback that ORs the local
         * $purge_all flag into the aggregated purge-all decision.
         *
         * @param bool $status
         * @return bool
         */
        public function get_purge_all_status($status) {
            if ($status == true) {
                return $status;
            }
            return $this->purge_all;
        }

        /**
         * `fastpixel/settings_tab/disabled_post_types` callback: hide
         * 'product' from the Post Type Exclusions picker (it is managed by
         * the dedicated Woo checkbox instead).
         *
         * @param string[] $post_types
         * @return string[]
         */
        public function backend_remove_from_post_types_selector($post_types) {
            $post_types[] = 'product';
            return $post_types;
        }

        /**
         * `fastpixel/backend/purge/single/post/is_excluded` callback:
         * flag products as excluded when the global toggle is on, and
         * cart/checkout/my-account pages as always excluded.
         *
         * @param bool  $status
         * @param array $args
         * @return bool
         */
        public function backend_purge_post_check_is_excluded($status, $args) {
            if ($status) {
                return $status;
            }
            if (!empty($args['id'])) {
                if ($this->exclude_all_products && $args['selected_of_type'] == 'product') {
                    $status = true;
                } else if ($args['selected_of_type'] == 'page') {
                    if ($args['id'] == $this->cart_page_id ||
                        $args['id'] == $this->checkout_page_id ||
                        $args['id'] == $this->account_page_id) {
                        $status = true;
                    }
                }
            }
            return $status;
        }

        /**
         * `fastpixel/backend/purge/single/term/is_excluded` callback: flag
         * product_cat / product_tag rows as excluded when the matching
         * "exclude all" toggle is on.
         *
         * @param bool  $status
         * @param array $args
         * @return bool
         */
        public function backend_purge_term_check_is_excluded($status, $args)
        {
            if ($status) {
                return $status;
            }
            if (!empty($args['type']) && $args['type'] == 'taxonomies') {
                if (!empty($args['selected_of_type']) && $args['selected_of_type'] == 'product_cat' && $this->exclude_all_categories) {
                    $status = true;
                }
                if (!empty($args['selected_of_type']) && $args['selected_of_type'] == 'product_tag' && $this->exclude_all_tags) {
                    $status = true;
                }
            }
            return $status;
        }
    }

    add_action('plugins_loaded', function () {
        if (class_exists('WooCommerce')) { //initializing only when woocommerce class is present
            new FASTPIXEL_WooCommerce_Compatibility();
        }
    });
}
