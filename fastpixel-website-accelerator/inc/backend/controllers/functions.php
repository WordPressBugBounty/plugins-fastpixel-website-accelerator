<?php
/**
 * Shared backend helpers: cache-status rendering, vary-cache popup markup,
 * and reusable Settings-API field printers (checkbox / input / textarea /
 * asset-exclusion editor / horizontal radio selector / save button).
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Backend_Functions')) {
    /**
     * Utility singleton shared by every backend controller.
     *
     * Self-instantiates at require time (bottom of file), storing itself on
     * `self::$instance`. Exposes cache-status renderers used by the
     * cache-status admin table and reusable HTML printers used by the
     * settings tab callbacks.
     */
    class FASTPIXEL_Backend_Functions
    {
        /** @var self|null Singleton instance. */
        public static $instance;
        /** @var FASTPIXEL_Functions Options accessor. */
        protected $functions;
        /** @var mixed Legacy field, currently unused. */
        protected $excludes;
        /** @var bool Cached `fastpixel_serve_stale` option. */
        protected $serve_stale;

        /**
         * Cache the functions singleton and the serve-stale flag.
         */
        public function __construct()
        {
            self::$instance = $this;
            $this->functions = FASTPIXEL_Functions::get_instance();
            $this->serve_stale = $this->functions->get_option('fastpixel_serve_stale');
        }

        /**
         * @return self Singleton accessor.
         */
        public static function get_instance()
        {
            if (empty(self::$instance)) {
                self::$instance = new self();
            }
            return self::$instance;
        }

        /**
         * Compute the cache-status widget shown in every posts-list row
         * (status label + tooltip + optional device/vary-cache icons).
         *
         * @param string     $url  URL to check.
         * @param array|null $data Extra context (id, selected_of_type, etc).
         * @return array{status:string,status_display:string,html_created_time:int|string}
         */
        public function cache_status_display($url, $data = null)
        {
            $cache_status = [
                'status' => '',
                'status_display' => '',
                'html_created_time' => ''
            ];
            $check_result = $this->functions->check_post_cache_status($url);
            //return early if check failed
            if ($check_result == false) {
                return $cache_status;
            }
            if (empty($data['url'])) { 
                if (!is_array($data)) {
                    $data = [
                        'url' => $url
                    ];
                } else {
                    $data['url'] = $url;
                }
            }
            $excluded = apply_filters('fastpixel/backend_functions/cache_status_display/excluded', false, $data);
            if ($excluded) {
                $cache_status['status_display'] = '<span class="have-popup"><strong>' . esc_html__('Excluded', 'fastpixel-website-accelerator') . '</strong></span>';
                $cache_status['status_display'] .= '<span class="have-popup dashicons dashicons-editor-help"></span>';
                $cache_status['status_display'] .= '<div class="pop-up">' . esc_html__('URL is excluded or has dynamic content.', 'fastpixel-website-accelerator') . '</div>';
                $cache_status['status'] = 'excluded';
                return $cache_status;
            }

            $cache_status['html_created_time'] = $check_result['html_created_time'];
            //checking page status
            if ($check_result['error'] != false && $check_result['error_time'] > $check_result['last_cache_request_time']) {
                $cache_status['status_display'] = '<span class="have-popup error"><strong>' . esc_html__('Error', 'fastpixel-website-accelerator') . '</strong></span>';
                $cache_status['status_display'] .= '<span class="have-popup dashicons dashicons-editor-help" tabindex="0" role="button" aria-label="' . esc_attr__('Error details', 'fastpixel-website-accelerator') . '"></span>';
                $cache_status['status'] = 'error';
                /* translators: %s should be an error text */
                $cache_status['status_display'] .= '<div class="pop-up fastpixel-error-popup">' . sprintf(esc_html__('Error: %s', 'fastpixel-website-accelerator'), $check_result['error']) . '</div>';
            } else {
                if ($check_result['have_cache'] && !$check_result['need_cache']) {
                    $cache_status['status_display'] = '<span class="have-popup cached"><strong>' . esc_html__('Cached', 'fastpixel-website-accelerator') . '</strong></span>';
                    $cache_status['status'] = 'cached';
                    /* translators: %s should be a date string */
                    $cache_status['status_display'] .= '<div class="pop-up">' . sprintf(esc_html__('Cached at: %s', 'fastpixel-website-accelerator'), gmdate('Y-m-d H:i:s', $check_result['html_created_time'])) . '</div>';
                } else if ($check_result['have_cache'] && $check_result['need_cache'] && $this->serve_stale) {
                    $cache_status['status_display'] = '<div class="stale-container"><span class="have-popup cached invalidated"><strong>' . esc_html__('Stale', 'fastpixel-website-accelerator') . '</strong></span><span class="stale-loader"></span></div>';
                    $cache_status['status'] = 'stale';
                    /* translators: %s should be a date string */
                    $cache_status['status_display'] .= '<div class="pop-up">' . sprintf(esc_html__('Cached at: %s', 'fastpixel-website-accelerator'), gmdate('Y-m-d H:i:s', $check_result['html_created_time'])) . '<br/>' .
                        /* translators: %s should be a date string */
                        sprintf(esc_html__('Cache requested at: %s', 'fastpixel-website-accelerator'), gmdate('Y-m-d H:i:s', $check_result['last_cache_request_time'])) . '</div>';
                } else {
                    if ($check_result['last_cache_request_time'] && ($check_result['have_cache'] == false || $check_result['last_cache_request_time'] > $check_result['html_created_time'])) {
                        $cache_status['status_display'] = '<div class="queued-container"><span class="have-popup queued">' . esc_html__('Queued', 'fastpixel-website-accelerator') . '</span><span class="queued-loader"></span></div>';
                        $cache_status['status'] = 'queued';
                        /* translators: %s should be a date string */
                        $cache_status['status_display'] .= '<div class="pop-up">' . 
                            /* translators: %s is used to display date and time when page cache was requested */
                            sprintf(esc_html__('Cache requested at: %s', 'fastpixel-website-accelerator'), gmdate('Y-m-d H:i:s', $check_result['last_cache_request_time'])) . 
                            /* translators: */
                            ( $check_result['error'] != false ? '<br/>' . sprintf(esc_html__('Last Error: %s', 'fastpixel-website-accelerator'), $check_result['error']) : '' ) .
                        '</div>';
                    } else {
                        $cache_status['status_display'] = '<span class="not-cached">' . esc_html__('Not Cached', 'fastpixel-website-accelerator') . '</span>';
                        $cache_status['status_display'] .= '<span class="have-popup dashicons dashicons-editor-help"></span>';
                        $cache_status['status_display'] .= '<div class="pop-up">' . esc_html__('To make efficient use of your website\'s resources, pages are processed and cached as they are visited by external visitors. You can manually force a page to be processed by clicking "Cache Now."', 'fastpixel-website-accelerator') . '</div>';
                        $cache_status['status'] = 'not-cached';
                    }
                }
            }
            $cache_status['status_display'] .= $this->get_cache_details_markup($url, $cache_status['status']);
            return $cache_status;
        }

        /**
         * Extra widget printed after the status label for a cached row:
         * the vary-cache popup when Vary Cache is on, or the
         * desktop/mobile device icons otherwise. Non-cached rows get an
         * empty string.
         *
         * @param string $url
         * @param string $status
         * @return string
         */
        //what the status column gets besides the status text: vary popup, device icons, or nothing
        protected function get_cache_details_markup($url, $status = ''): string
        {
            //only the green Cached status gets details, the rest is told by the status text
            if ($status !== 'cached') {
                return '';
            }
            if ($this->is_vary_cache_active()) {
                return $this->render_vary_cache_popup($this->get_cache_variant_rows($url));
            }
            //cached means desktop html is on disk
            $mobile_cached = !empty($this->functions->check_post_cache_status($url, '', true)['have_cache']);
            return $this->render_device_icons(true, $mobile_cached);
        }

        /**
         * Merge the desktop and mobile vary-cache variant lists into a
         * single per-key structure used by the popup.
         *
         * @param string $url
         * @return array
         */
        //the lists hold cached variants only, so being in one means cached on that device
        protected function get_cache_variant_rows($url): array
        {
            $mobile_variants = $this->functions->has_mobile_cache_configuration()
                ? $this->functions->get_vary_cache_variants($url, true)
                : [];
            $rows = [];
            foreach ($this->functions->get_vary_cache_variants($url) as $variant) {
                $rows[$variant['key']] = [
                    'cookies' => $variant['cookies'],
                    'stale'   => !empty($variant['need_cache']),
                    'desktop' => true,
                    'mobile'  => false,
                ];
            }
            foreach ($mobile_variants as $variant) {
                if (!isset($rows[$variant['key']])) {
                    $rows[$variant['key']] = [
                        'cookies' => $variant['cookies'],
                        'stale'   => !empty($variant['need_cache']),
                        'desktop' => false,
                    ];
                }
                $rows[$variant['key']]['mobile'] = true;
            }
            return array_values($rows);
        }

        /**
         * Build the tooltip icon + popup HTML that lists every vary-cache
         * variant for the URL.
         *
         * @param array $rows
         * @return string
         */
        protected function render_vary_cache_popup(array $rows): string
        {
            if (empty($rows)) {
                return '';
            }
            $content = '<strong>' . esc_html__('Vary cache variants', 'fastpixel-website-accelerator') . '</strong>';
            $content .= '<ul class="fastpixel-vary-cache-variants">';
            foreach ($rows as $row) {
                $content .= $this->render_vary_cache_variant($row);
            }
            $content .= '</ul>';

            return '<span class="have-popup dashicons dashicons-randomize fastpixel-vary-cache-icon" tabindex="0" role="button" aria-label="' .
                esc_attr__('Vary cache variants', 'fastpixel-website-accelerator') . '"></span>' .
                '<div class="pop-up fastpixel-vary-cache-popup">' . $content . '</div>';
        }

        /**
         * Render a single vary-cache variant row inside the popup list
         * (cookies JSON block + desktop/mobile icons + optional "stale" tag).
         *
         * @param array $row
         * @return string
         */
        protected function render_vary_cache_variant(array $row): string
        {
            $cookies_json = wp_json_encode($row['cookies'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (!is_string($cookies_json) || $cookies_json === '') {
                $cookies_json = '{}';
            }
            //variants are separated by a divider instead of a title, so the icons sit next to the cookies block
            $stale = !empty($row['stale'])
                ? '<span class="fastpixel-vary-cache-variant-stale">' . esc_html__('stale', 'fastpixel-website-accelerator') . '</span>'
                : '';
            $body = '<div class="fastpixel-vary-cache-variant-body">' . $stale .
                $this->get_vary_cache_cookies_json_markup($cookies_json) . '</div>';
            return '<li>' . $body . $this->render_device_icons($row['desktop'], $row['mobile']) . '</li>';
        }

        /**
         * Render the desktop/mobile status icons pair used when Mobile
         * Cache is enabled. Returns an empty string when mobile cache is off.
         *
         * @param bool $desktop_cached
         * @param bool $mobile_cached
         * @return string
         */
        protected function render_device_icons($desktop_cached, $mobile_cached): string
        {
            if (!$this->functions->has_mobile_cache_configuration()) {
                return '';
            }
            $devices = [
                ['dashicons-desktop', $desktop_cached, esc_attr__('Desktop Cached', 'fastpixel-website-accelerator'), esc_attr__('Desktop Not Cached', 'fastpixel-website-accelerator')],
                ['dashicons-smartphone', $mobile_cached, esc_attr__('Mobile Cached', 'fastpixel-website-accelerator'), esc_attr__('Mobile Not Cached', 'fastpixel-website-accelerator')],
            ];
            $markup = '<span class="fastpixel-vary-cache-devices">';
            foreach ($devices as $device) {
                list($icon, $cached, $cached_label, $empty_label) = $device;
                $label = $cached ? $cached_label : $empty_label;
                $markup .= '<span class="fastpixel-vary-cache-device' . ($cached ? ' is-cached' : '') .
                    '" tabindex="0" role="img" aria-label="' . $label . '">' .
                    '<span class="dashicons ' . $icon . '" aria-hidden="true"></span>' .
                    '<span class="fastpixel-vary-cache-device-tooltip" role="tooltip">' . $label . '</span>' .
                '</span>';
            }
            return $markup . '</span>';
        }

        /**
         * Render the cookies JSON block inside a vary-cache variant row,
         * with a preview + expandable popout when the JSON exceeds 180 chars.
         *
         * @param string $cookies_json
         * @return string
         */
        protected function get_vary_cache_cookies_json_markup(string $cookies_json): string
        {
            $max_length = 180;
            $json_length = function_exists('mb_strlen') ? mb_strlen($cookies_json) : strlen($cookies_json);
            if ($json_length <= $max_length) {
                return '<pre><code>' . esc_html($cookies_json) . '</code></pre>';
            }

            $preview = (function_exists('mb_substr') ? mb_substr($cookies_json, 0, $max_length) : substr($cookies_json, 0, $max_length)) . '...';
            return '<div class="fastpixel-vary-cache-json-preview" tabindex="0"><pre><code>' . esc_html($preview) . '</code></pre>'
                . '<div class="fastpixel-vary-cache-json-popout" role="tooltip"><pre><code>' . esc_html($cookies_json) . '</code></pre></div></div>';
        }

        /**
         * @return string|false Home URL, using the WPML-aware filter when
         *                      SitePress is loaded.
         */
        public function get_home_url() {
            if (function_exists('get_home_url')) {
                if (defined('ICL_SITEPRESS_VERSION')) { //WPML is installed, need to use it for getting home url
                    return apply_filters('wpml_home_url', get_home_url());
                } else {
                    return get_home_url();
                }
            }
            return false;
        }

        /**
         * @return bool Whether the `fastpixel_vary_cache` option is enabled.
         */
        public function is_vary_cache_active(): bool
        {
            return (bool) $this->functions->get_option('fastpixel_vary_cache', false);
        }

        /**
         * Build a list of paginated page URLs for the current query base,
         * mirroring the arguments accepted by paginate_links().
         *
         * @param array $args Same keys as core paginate_links() (uses
         *                    `base`, `format`, `total`).
         * @return array List of page URLs, one per page.
         */
        //TODO: Check if we need to display paginated urls
        public function paginate_links($args) {
            global $wp_rewrite;

            // Setting up default values based on the current URL.
            $pagenum_link = html_entity_decode($args['base']);
            $url_parts = explode('?', $pagenum_link);

            // Append the format placeholder to the base URL.
            $pagenum_link = trailingslashit($url_parts[0]) . '%_%';

            // URL base depends on permalink settings.
            $format = $wp_rewrite->using_index_permalinks() && !strpos($pagenum_link, 'index.php') ? 'index.php/' : '';
            $format .= $wp_rewrite->using_permalinks() ? user_trailingslashit(rtrim($wp_rewrite->pagination_base, '/') . '/%#%', 'paged') : '?paged=%#%';

            $args['base']   = $pagenum_link; // http://example.com/all_posts.php%_% : %_% is replaced by format (below).
            $args['format'] = $format; // ?page=%#% : %#% is replaced by the page number.

            $total = (int) $args['total'];
            $page_links = array();

            for ($n = 1; $n <= $total; $n++):
                $link = str_replace('%_%', 1 == $n ? '' : $args['format'], $args['base']);
                $link = str_replace('%#%', $n, $link);
                $page_links[] = $link;
            endfor;

            return $page_links;
        }

        /**
         * Render a labeled checkbox with the FastPixel switch styling.
         *
         * @param array $args    Field defaults (field_name, checked,
         *                       label, switch_class, data, disabled,
         *                       description).
         * @param bool  $display Echo when true, return the string otherwise.
         * @return string|false|null String when !$display, false on missing
         *                           field_name, null when echoing.
         */
        public function print_checkbox($args = [], $display = false)
        {
            $defaults = array(
                'field_name'   => '',
                'checked'      => false,
                'label'        => '',
                'switch_class' => false,
                'data'         => [],
                'disabled'     => false,
                'description'  => ''
            );

            $args = wp_parse_args($args, $defaults);
            $switch_class = ($args['switch_class'] !== false) ? 'class="' . $args['switch_class'] . '"' : '';
            $checked = checked($args['checked'], true, false);
            $field_name = esc_attr($args['field_name']);
            $label = $args['label'];
            $description = $args['description'];
            $data = implode(' ', $args['data']);
            $disabled = $args['disabled'];
            $disabled = (true === $disabled) ? 'disabled' : '';
            if (empty($field_name)) {
                return false;
            }
            $switch = sprintf('<switch %1$s>
            <label>
                <input type="checkbox" class="fastpixel-switch" id="%2$s" name="%2$s" value="1" %3$s %4$s %5$s>
                <div class="the_switch">&nbsp;</div>
                %6$s
            </label>
            </switch>
            <span class="fastpixel-switch-description fastpixel-setting-description">%7$s</span>', $switch_class, $field_name, $checked, $disabled, $data, $label, $description);
            $output = '<setting id="' . $field_name . '-container" class="switch"><content>' . $switch . '</content></setting>';
            if ($display) {
                echo $output; //phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            } else {
                return $output;
            }
        }

        /**
         * Render a labeled `<input>` (defaults to type=text) with the
         * FastPixel styling.
         *
         * @param array $args    Field defaults (type, field_name,
         *                       field_value, label, class, data, disabled,
         *                       description, error).
         * @param bool  $display Echo when true, return the string otherwise.
         * @return string|false|null
         */
        public function print_input($args = [], $display = false)
        {
            $defaults = array(
                'type'        => 'text',
                'field_name'  => '',
                'field_value' => '',
                'label'       => '',
                'class'       => 'fastpixel-input',
                'data'        => [],
                'disabled'    => false,
                'description' => '',
                'error'       => ''
            );

            $args = wp_parse_args($args, $defaults);
            $error = !empty($args['error']) ? $args['error'] : '';
            $args['class'] .= !empty($args['error']) ? ' fastpixel-input-error' : '';
            $type = $args['type'];
            $class = ($args['class'] !== false) ? 'class="' . $args['class'] . '"' : '';
            $field_value = $args['field_value'];
            $field_name = esc_attr($args['field_name']);
            $label = $args['label'];
            $description = $args['description'];
            $data = implode(' ', $args['data']);
            $disabled = (!empty($args['disabled']) && true == $args['disabled']) ? 'disabled' : '';
            if (empty($field_name)) {
                return false;
            }

            $output = sprintf('<setting id="%4$s-container" class="fastpixel-input-setting"><content>
            <span class="fastpixel-input-row">
            <label class="fastpixel-input-label">%1$s</label>
            <input type="%2$s" %3$s name="%4$s" %5$s %6$s value="%7$s" />
            <span class="fastpixel-error-text">%9$s</span>
            </span>
            <span class="fastpixel-input-description fastpixel-setting-description">%8$s</span>
            </content></setting>', $label, $type, $class, $field_name, $disabled, $data, $field_value, $description, $error);
            if ($display) {
                echo $output; //phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            } else {
                return $output;
            }
        }

        /**
         * Render a labeled `<textarea>` with the FastPixel styling.
         *
         * @param array $args    Field defaults (field_name, field_value,
         *                       label, class, placeholder, data, disabled,
         *                       description, error).
         * @param bool  $display Echo when true, return the string otherwise.
         * @return string|false|null
         */
        public function print_textarea($args = [], $display = false)
        {
            $defaults = array(
                'field_name'  => '',
                'field_value' => '',
                'label'       => '',
                'class'       => 'fastpixel-textarea',
                'placeholder' => '',
                'data'        => [],
                'disabled'    => false,
                'description' => '',
                'error'       => ''
            );

            $args = wp_parse_args($args, $defaults);
            $class = ($args['class'] !== false) ? 'class="' . $args['class'] . '"' : '';
            $field_value = !empty($args['field_value']) ? $args['field_value'] : '';
            $error = !empty($args['error']) ? $args['error'] : '';
            $field_name = esc_attr($args['field_name']);
            $label = $args['label'];
            $description = $args['description'];
            $data = implode(' ', $args['data']);
            $disabled = (!empty($args['disabled']) && true == $args['disabled']) ? 'disabled' : '';
            $placeholder = ($args['placeholder'] !== '') ? 'placeholder="' . esc_attr($args['placeholder']) . '"' : '';
            if (empty($field_name)) {
                return false;
            }

            $textarea = sprintf('<label class="fastpixel-textarea-label">%1$s</label>
            <textarea %2$s name="%3$s" %4$s %5$s %6$s>%7$s</textarea>
            <span class="fastpixel-textarea-description fastpixel-setting-description">%8$s</span>
            <span class="fastpixel-textarea-error-text">%9$s</span>', $label, $class, $field_name, $disabled, $data, $placeholder, esc_textarea($field_value), $description, esc_html($error));
            $output = '<setting id="' . $field_name . '-container" class="fastpixel-textarea-setting"><content>' . $textarea . '</content></setting>';
            if ($display) {
                echo $output; //phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            } else {
                return $output;
            }
        }

        /**
         * Render the JSON-backed asset exclusions editor (URL / regex rows
         * with optional exclude/nodelay behaviour). Used by the CSS and JS
         * tabs; the frontend JS reads/writes the hidden JSON field.
         *
         * @param array $args    Field defaults; `allow_regex`,
         *                       `allow_nodelay`, `show_behavior`, and the
         *                       various *_label overrides control the UI.
         * @param bool  $display Echo when true, return the string otherwise.
         * @return string|false|null
         */
        public function print_asset_exclusions($args = [], $display = false)
        {
            $defaults = [
                'field_name'       => '',
                'field_value'      => '[]',
                'label'            => '',
                'description'      => '',
                'placeholder'      => '',
                'data'             => [],
                'allow_regex'      => true,
                'allow_nodelay'    => true,
                'show_behavior'    => true,
                'strings_label'    => esc_html__('URL', 'fastpixel-website-accelerator'),
                'regex_label'      => esc_html__('RegExp', 'fastpixel-website-accelerator'),
                'nodelay_label'    => esc_html__('nodelay', 'fastpixel-website-accelerator'),
                'exclude_label'    => esc_html__('exclude', 'fastpixel-website-accelerator'),
                'add_label'        => esc_html__('Add', 'fastpixel-website-accelerator'),
                'rules_label'      => esc_html__('rules', 'fastpixel-website-accelerator'),
            ];

            $args = wp_parse_args($args, $defaults);
            if (empty($args['field_name'])) {
                return false;
            }

            $field_name = esc_attr($args['field_name']);
            $placeholder = esc_attr($args['placeholder']);
            $data = implode(' ', $args['data']);
            $regex_option = $args['allow_regex'] ? sprintf(
                '<option value="regex">%s</option>',
                esc_html($args['regex_label'])
            ) : '';
            $behavior_options = sprintf(
                '<option value="exclude">%s</option>',
                esc_html($args['exclude_label'])
            );
            if ($args['allow_nodelay']) {
                $behavior_options = sprintf(
                    '<option value="nodelay">%s</option>%s',
                    esc_html($args['nodelay_label']),
                    $behavior_options
                );
            }
            $behavior_field = '';
            if ($args['show_behavior']) {
                $behavior_field = sprintf(
                    '<select class="fastpixel-select" data-fastpixel-exclusion-behavior>%s</select>',
                    $behavior_options
                );
            } else {
                $behavior_field = '<input type="hidden" value="exclude" data-fastpixel-exclusion-behavior>';
            }
            $meta_class = $args['show_behavior'] ? '' : ' fastpixel-asset-exclusions-meta-hidden';

            $output = sprintf(
                '<setting id="%1$s-container" class="fastpixel-asset-exclusions-setting"><content>
                    <label class="fastpixel-textarea-label">%2$s</label>
                    <div class="fastpixel-asset-exclusions"
                        data-fastpixel-asset-exclusions
                        data-allow-regex="%3$s"
                        data-allow-nodelay="%4$s"
                        data-rules-label="%5$s"
                        %16$s>
                        <input type="hidden" name="%1$s" value="%6$s" data-fastpixel-exclusion-rules>
                        <div class="fastpixel-asset-exclusions-list" data-fastpixel-exclusion-list></div>
                        <div class="fastpixel-asset-exclusions-meta%15$s">
                            <span class="fastpixel-exclusion-legend fastpixel-exclusion-legend-nodelay">%7$s</span>
                            <span class="fastpixel-exclusion-legend fastpixel-exclusion-legend-exclude">%8$s</span>
                            <span class="fastpixel-exclusion-count" data-fastpixel-exclusion-count></span>
                        </div>
                        <div class="fastpixel-asset-exclusions-add">
                            <select class="fastpixel-select" data-fastpixel-exclusion-type>
                                <option value="url">%9$s</option>
                                %10$s
                            </select>
                            <input type="text" class="fastpixel-input" placeholder="%11$s" data-fastpixel-exclusion-pattern>
                            %12$s
                            <button type="button" class="button fastpixel-exclusion-add-button" data-fastpixel-exclusion-add>+ %13$s</button>
                        </div>
                    </div>
                    <span class="fastpixel-textarea-description fastpixel-setting-description">%14$s</span>
                </content></setting>',
                $field_name,
                $args['label'],
                $args['allow_regex'] ? '1' : '0',
                $args['allow_nodelay'] ? '1' : '0',
                esc_attr($args['rules_label']),
                esc_attr($args['field_value']),
                esc_html($args['nodelay_label']),
                esc_html($args['exclude_label']),
                esc_html($args['strings_label']),
                $regex_option,
                $placeholder,
                $behavior_field,
                esc_html($args['add_label']),
                $args['description'],
                $meta_class,
                $data
            );

            if ($display) {
                echo $output; //phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            } else {
                return $output;
            }
        }

        /**
         * Sanitize a JSON string (or already-decoded array) of asset
         * exclusion rules into a de-duplicated list of
         * `{type,value,behavior}` entries.
         *
         * @param mixed $raw_rules     Incoming JSON string or array.
         * @param bool  $allow_nodelay Whether the `nodelay` behaviour is
         *                             allowed (JS tab yes, CSS tab no).
         * @return array
         */
        public function sanitize_asset_exclusion_rules($raw_rules, $allow_nodelay = true)
        {
            $decoded = is_string($raw_rules) ? json_decode($raw_rules, true) : $raw_rules;
            if (!is_array($decoded)) {
                return [];
            }

            $rules = [];
            $seen = [];
            foreach ($decoded as $rule) {
                if (!is_array($rule)) {
                    continue;
                }
                $type = isset($rule['type']) ? sanitize_key($rule['type']) : 'url';
                if (!in_array($type, ['url', 'regex'], true)) {
                    $type = 'url';
                }
                $behavior = isset($rule['behavior']) ? sanitize_key($rule['behavior']) : 'exclude';
                if ($behavior !== 'exclude' && (!$allow_nodelay || $behavior !== 'nodelay')) {
                    $behavior = 'exclude';
                }
                $value = isset($rule['value']) ? trim(sanitize_text_field($rule['value'])) : '';
                if ($value === '') {
                    continue;
                }
                $key = $type . "\n" . $behavior . "\n" . $value;
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $rules[] = [
                    'type'     => $type,
                    'value'    => $value,
                    'behavior' => $behavior,
                ];
            }

            return $rules;
        }

        /**
         * Render a horizontal radio-style selector (used by the
         * JavaScript/Images/Object Cache method fields).
         *
         * @param array $args    Field defaults (field_name, field_values,
         *                       selected, label, class, data, disabled,
         *                       description, value_descriptions).
         * @param bool  $display Echo when true, return the string otherwise.
         * @return string|false|null
         */
        public function print_horizontal_selector($args = [], $display = false) {
            $defaults = array(
                'field_name'   => '',
                'field_values' => [],
                'selected'     => false,
                'label'        => '',
                'class'        => 'fastpixel-horizontal-selector',
                'data'         => [],
                'disabled'     => false,
                'description'  => '',
            );
            $args = wp_parse_args($args, $defaults);
            $field_name = esc_attr($args['field_name']);
            $class = ($args['class'] !== false) ? 'class="' . $args['class'] . '"' : '';
            $field_values = !empty($args['field_values']) ? $args['field_values'] : [];
            $selected = !empty($args['selected']) ? $args['selected'] : false;
            $value_descriptions = !empty($args['value_descriptions']) ? $args['value_descriptions'] : [];
            $label = $args['label'];
            $description = $args['description'];
            $data = implode(' ', $args['data']);
            if (empty($field_name)) {
                return false;
            }

            $radio_buttons = '';
            foreach ($field_values as $value => $radio_label) {
                $checked = '';
                if ($value == $selected) {
                    $checked = 'checked';
                }
                $radio_buttons .= sprintf('<label class="fastpixel-horizontal-selector-label"><input type="radio" class="fastpixel-horizontal-selector-radio" name="%1$s" value="%2$s" %3$s><span>%4$s</span></label>', $field_name, $value, $checked, $radio_label);
            }
            $descriptions = '';
            if (!empty($value_descriptions)) {
                foreach($value_descriptions as $key => $value) {
                    $descriptions .= sprintf('<p class="fastpixel-horizontal-selector-settings-description fastpixel-setting-description fastpixel-desc-hidden" data-value="%1$s">%2$s</p>', $key, $value);
                }
            } else {
                $descriptions = $description;
            }
            $selector = sprintf('<content>
                    <name>%1$s</name>
                    <div class="fastpixel-horizontal-options">%2$s</div>
                <info>
                %3$s
                </info>
                </content>', $label, $radio_buttons, $descriptions); //, $label, $class, $field_name, $data, $field_value, $description);
            $output = '<setting id="' . $field_name . '-container" class="fastpixel-horizontal-selector">' . $selector . '</setting>';
            if ($display) {
                echo $output; //phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            } else {
                return $output;
            }
        }

        /**
         * Echo the "Save Settings" submit button used by the settings tabs.
         *
         * @return void
         */
        public function print_save_button()
        {
            echo '<button class="save-button" name="settings-submit"><i class="fastpixel-icon save"></i>' . esc_html__('Save Settings', 'fastpixel-website-accelerator') . '</button>';
        }
    }

    new FASTPIXEL_Backend_Functions();
}
