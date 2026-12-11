<?php
/**
 * Page and Custom HTML widget fragments. Load instead of earlier versions.
 * Widget markers explicitly opt assigned widget content into public REST access.
 */
defined('ABSPATH') || exit;

final class Named_Page_Fragments {
    private const INDEX_OPTION = 'fpo_widget_fragment_index_v2';

    public static function init() {
        add_action('rest_api_init', [self::class, 'register_endpoint']);
        foreach (['added_option', 'updated_option', 'deleted_option'] as $hook) {
            add_action($hook, [self::class, 'widget_option_changed']);
        }
        add_action('after_switch_theme', [self::class, 'invalidate_widget_index']);
    }

    public static function register_endpoint() {
        foreach (['fragment' => 'can_read', 'widget-fragment' => 'can_read_widget'] as $route => $permission) {
            register_rest_route('page-fragments/v1', '/' . $route, [
                'methods' => 'GET',
                'callback' => [self::class, $route === 'fragment' ? 'get_fragment' : 'get_widget_fragment'],
                'permission_callback' => [self::class, $permission],
                'args' => [
                    'url' => ['required' => true, 'type' => 'string', 'maxLength' => 4096],
                    'name' => ['required' => true, 'type' => 'string', 'pattern' => '^[a-zA-Z0-9_-]{1,64}$'],
                ],
            ]);
        }
    }

    private static function validate_url($request) {
        $parts = wp_parse_url((string) $request['url']);
        $home = wp_parse_url(home_url('/'));
        if (!is_array($parts) || !is_array($home) ||
            empty($parts['host']) || empty($home['host']) ||
            !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) ||
            strtolower($parts['host']) !== strtolower($home['host']) ||
            isset($parts['user']) || isset($parts['pass'])) {
            return new WP_Error('invalid_page_url', 'Provide an absolute page URL belonging to this WordPress site.', ['status' => 400]);
        }
        return true;
    }

    private static function resolve_page($request) {
        $valid = self::validate_url($request);
        if (is_wp_error($valid)) {
            return $valid;
        }
        $page_id = url_to_postid((string) $request['url']);
        $page = $page_id ? get_post($page_id) : null;
        if (!$page || $page->post_type !== 'page' || $page->post_status !== 'publish' || $page->post_password !== '') {
            return new WP_Error('page_unavailable', 'The URL does not identify an available public page.', ['status' => 404]);
        }
        return $page;
    }

    public static function can_read($request) {
        $page = self::resolve_page($request);
        return is_wp_error($page) ? $page : true;
    }

    public static function can_read_widget($request) {
        $valid = self::validate_url($request);
        if (is_wp_error($valid)) {
            return $valid;
        }
        // Unlike page fragments, public opted-in widgets do not require a Page
        // post or a guessed archive query. URL is site context, not authorization.
        $widget = self::resolve_widget((string) $request['name']);
        return is_wp_error($widget) ? $widget : true;
    }

    public static function widget_option_changed($option) {
        if (in_array($option, ['widget_custom_html', 'sidebars_widgets'], true)) {
            self::invalidate_widget_index();
        }
    }

    public static function invalidate_widget_index() {
        delete_option(self::INDEX_OPTION);
    }

    private static function widget_sources() {
        global $wp_registered_widgets, $wp_registered_sidebars;
        $settings = get_option('widget_custom_html', []);
        $sources = [];
        foreach (wp_get_sidebars_widgets() as $sidebar => $ids) {
            if ($sidebar === 'wp_inactive_widgets' || !isset($wp_registered_sidebars[$sidebar]) || !is_array($ids)) {
                continue;
            }
            foreach ($ids as $id) {
                if (!preg_match('/^custom_html-([0-9]+)$/', $id, $match)) {
                    continue;
                }
                $number = (int) $match[1];
                $registered = $wp_registered_widgets[$id] ?? null;
                $callback = $registered['callback'] ?? null;
                if (!is_array($callback) || !($callback[0] instanceof WP_Widget_Custom_HTML) ||
                    !is_callable($callback) || !isset($settings[$number]) ||
                    !is_string($settings[$number]['content'] ?? null)) {
                    continue;
                }
                if (isset($sources[$id]) && $sources[$id]['sidebar'] !== $sidebar) {
                    return new WP_Error('ambiguous_widget_area', 'A fragment widget is assigned to multiple widget areas.', ['status' => 422]);
                }
                $sources[$id] = [
                    'sidebar' => $sidebar, 'number' => $number,
                    'content' => $settings[$number]['content'],
                ];
            }
        }
        return $sources;
    }

    private static function resolve_widget($name) {
        $sources = self::widget_sources();
        if (is_wp_error($sources)) {
            return $sources;
        }
        // Fingerprint also catches changed registration/assignments and avoids
        // persisting a stale rebuild if widget settings change concurrently.
        $fingerprint = hash('sha256', serialize($sources));
        $index = get_option(self::INDEX_OPTION);
        if (!is_array($index) || ($index['fingerprint'] ?? '') !== $fingerprint) {
            $fragments = [];
            foreach ($sources as $id => $source) {
                if (strpos($source['content'], 'fp-fragment-widget:') === false) {
                    continue;
                }
                $found = self::collect_fragments($source['content']);
                if (is_wp_error($found)) {
                    return $found;
                }
                foreach ($found as $key => $html) {
                    if (strpos($key, 'fp-fragment-widget:') !== 0) {
                        continue;
                    }
                    $fragment_name = substr($key, strlen('fp-fragment-widget:'));
                    $fragments[$fragment_name] = array_key_exists($fragment_name, $fragments)
                        ? null : $id;
                }
            }
            $index = ['fingerprint' => $fingerprint, 'fragments' => $fragments];
            update_option(self::INDEX_OPTION, $index, false);
        }
        if (!array_key_exists($name, $index['fragments'])) {
            return new WP_Error('fragment_missing', 'Fragment not found in eligible Custom HTML widgets.', ['status' => 404]);
        }
        $id = $index['fragments'][$name];
        if ($id === null) {
            return new WP_Error('duplicate_fragment', 'Widget fragment names must be unique across eligible widgets.', ['status' => 422]);
        }
        if (!isset($sources[$id])) {
            return new WP_Error('widget_unavailable', 'Fragment widget is no longer available.', ['status' => 404]);
        }
        return ['id' => $id] + $sources[$id];
    }

    /**
     * Parse actual comments for validation, then return original source bytes.
     */
    private static function collect_fragments($html) {
        if (!class_exists('DOMDocument')) {
            return new WP_Error('fragment_parser_unavailable', 'The PHP DOM extension is required.', ['status' => 500]);
        }
        $markers = [];
        $prefix = 'fpo-scan-' . bin2hex(random_bytes(12)) . '-';
        $indexed = '';
        $offset = 0;
        preg_match_all('/<!--([\s\S]*?)-->/', $html, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($matches as $match) {
            $text = trim($match[1][0]);
            if (!preg_match('/^fp-fragment(?:-widget)?:/', $text)) {
                continue;
            }
            $position = $match[0][1];
            $end = $position + strlen($match[0][0]);
            $indexed .= substr($html, $offset, $position - $offset) . '<!--' . $prefix . count($markers) . '-->';
            $markers[] = ['text' => $text, 'start' => $position, 'end' => $end];
            $offset = $end;
        }
        $indexed .= substr($html, $offset);
        $document = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        try {
            $loaded = $document->loadHTML(
                '<?xml encoding="UTF-8"><!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>' .
                $indexed . '</body></html>', LIBXML_NONET
            );
            $fatal = false;
            foreach (libxml_get_errors() as $error) {
                $fatal = $fatal || $error->level === LIBXML_ERR_FATAL;
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (!$loaded || $fatal) {
            return new WP_Error('fragment_parse_failed', 'Fragment HTML could not be parsed.', ['status' => 500]);
        }
        $xpath = new DOMXPath($document);
        $comments = $xpath->query(
            '//body//comment()[not(ancestor::template or ancestor::noscript or ancestor::script or ' .
            'ancestor::style or ancestor::textarea or ancestor::title or ancestor::xmp or ' .
            'ancestor::iframe or ancestor::noembed or ancestor::noframes)]'
        );
        $open = null;
        $fragments = [];
        foreach ($comments as $comment) {
            if (strpos($comment->data, $prefix) !== 0) {
                continue;
            }
            $marker = $markers[(int) substr($comment->data, strlen($prefix))];
            if (!preg_match(
                '/\A(fp-fragment(?:-widget)?):([a-zA-Z0-9_-]{1,64}):(start|end)(?::(fadein|clipping|wpforms-token))?(?:\s+(fallback|dynamic))?\z/',
                $marker['text'], $match
            )) {
                return new WP_Error('invalid_fragment_marker', 'Invalid fragment comment syntax.', ['status' => 422]);
            }
            $key = $match[1] . ':' . $match[2];
            if ($match[3] === 'start') {
                if ($open !== null) {
                    return new WP_Error('nested_fragment', 'Nested fragments are not supported.', ['status' => 422]);
                }
                if (array_key_exists($key, $fragments)) {
                    return new WP_Error('duplicate_fragment', 'Fragment names must be unique within their source type.', ['status' => 422]);
                }
                $open = ['key' => $key, 'node' => $comment, 'end' => $marker['end']];
                continue;
            }
            if (!empty($match[4])) {
                return new WP_Error('invalid_fragment_marker', 'Fragment options belong on the opening marker.', ['status' => 422]);
            }
            if ($open === null || $open['key'] !== $key || !$open['node']->parentNode->isSameNode($comment->parentNode)) {
                return new WP_Error('fragment_boundary_mismatch', 'Fragment boundaries must match and share a parent.', ['status' => 422]);
            }
            $fragments[$key] = substr($html, $open['end'], $marker['start'] - $open['end']);
            $open = null;
        }
        if ($open !== null) {
            return new WP_Error('fragment_end_missing', 'A fragment is missing its matching end marker.', ['status' => 422]);
        }
        return $fragments;
    }

    private static function extract_fragment($html, $name, $prefix = 'fp-fragment') {
        $fragments = self::collect_fragments($html);
        if (is_wp_error($fragments)) {
            return $fragments;
        }
        return $fragments[$prefix . ':' . $name] ??
            new WP_Error('fragment_missing', 'Fragment not found in rendered content.', ['status' => 404]);
    }

    private static function get_variation_css_chunks() {
        $chunks = wp_styles()->get_data('block-style-variation-styles', 'after');
        return is_array($chunks) ? array_values($chunks) : [];
    }

    private static function prepare_fragment_styles($html, $css) {
        $prefix = 'fpv-' . str_replace('-', '', wp_generate_uuid4());
        $map = [];
        $processor = new WP_HTML_Tag_Processor($html);
        while ($processor->next_tag()) {
            $classes = preg_split('/\s+/', trim((string) $processor->get_attribute('class')));
            foreach ($classes as $class) {
                if (preg_match('/^is-style-[a-zA-Z0-9_-]+--[0-9]+$/', $class)) {
                    $map[$class] = $prefix . '-' . $class;
                }
            }
        }
        foreach ($map as $old => $new) {
            if (!preg_match('/\.' . preg_quote($old, '/') . '(?![a-zA-Z0-9_-])/', $css)) {
                throw new RuntimeException('Required block variation CSS was not captured.');
            }
        }
        $processor = new WP_HTML_Tag_Processor($html);
        while ($processor->next_tag()) {
            foreach ($map as $old => $new) {
                if ($processor->has_class($old)) {
                    $processor->remove_class($old);
                    $processor->add_class($new);
                }
            }
        }
        preg_match_all('/\.(is-style-[a-zA-Z0-9_-]+--[0-9]+)(?![a-zA-Z0-9_-])/', $css, $matches);
        foreach ($matches[1] as $class) {
            $map[$class] = $prefix . '-' . $class;
        }
        $pattern = <<<'REGEX'
~("(?:\\.|[^"\\])*"|'(?:\\.|[^'\\])*'|/\*[\s\S]*?\*/)|\.([a-zA-Z_][a-zA-Z0-9_-]*)~
REGEX;
        $css = preg_replace_callback($pattern, static function ($match) use ($map) {
            if (!empty($match[1])) {
                return $match[0];
            }
            return isset($map[$match[2]]) ? '.' . $map[$match[2]] : $match[0];
        }, $css);
        if ($css === null) {
            throw new RuntimeException('CSS processing failed.');
        }
        return ['html' => $processor->get_updated_html(), 'css' => $css];
    }

    private static function render_widget($source) {
        global $wp_registered_widgets, $wp_registered_sidebars;
        $registered = $wp_registered_widgets[$source['id']];
        $args = $wp_registered_sidebars[$source['sidebar']];
        $args['widget_id'] = $source['id'];
        $args['widget_name'] = $registered['name'];
        $classes = '';
        foreach ((array) $registered['classname'] as $class) {
            $classes .= '_' . (is_object($class) ? get_class($class) : $class);
        }
        $args['before_widget'] = sprintf($args['before_widget'], $source['id'], ltrim($classes, '_'));
        $params = array_merge([$args], (array) $registered['params']);
        $params = apply_filters('dynamic_sidebar_params', $params);
        if (!is_array($params)) {
            throw new RuntimeException('Invalid widget rendering parameters.');
        }
        $widget = $registered['callback'][0];
        $saved_id = $widget->id;
        $saved_number = $widget->number;
        $level = ob_get_level();
        ob_start();
        try {
            do_action('dynamic_sidebar', $registered);
            // display_callback applies widget_display_callback and the Custom
            // HTML widget's normal content filters. No forced do_shortcode().
            call_user_func_array($registered['callback'], $params);
            return (string) ob_get_contents();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            $widget->id = $saved_id;
            $widget->number = $saved_number;
        }
    }

    public static function get_fragment($request) {
        $page = self::resolve_page($request);
        return is_wp_error($page) ? $page : self::respond($request, $page, null);
    }

    public static function get_widget_fragment($request) {
        $valid = self::validate_url($request);
        if (is_wp_error($valid)) {
            return $valid;
        }
        $source = self::resolve_widget((string) $request['name']);
        return is_wp_error($source) ? $source : self::respond($request, null, $source);
    }

    private static function respond($request, $page, $source) {
        $name = (string) $request['name'];
        $prefix = $source === null ? 'fp-fragment' : 'fp-fragment-widget';
        $keys = [
            'post', 'id', 'authordata', 'currentday', 'currentmonth',
            'page', 'pages', 'multipage', 'more', 'numpages', 'wp_query', 'wp_the_query',
        ];
        $saved = [];
        foreach ($keys as $key) {
            $saved[$key] = ['exists' => array_key_exists($key, $GLOBALS), 'value' => $GLOBALS[$key] ?? null];
        }
        $level = ob_get_level();
        ob_start();
        try {
            if ($page !== null) {
                $query = new WP_Query(['page_id' => $page->ID, 'post_type' => 'page', 'post_status' => 'publish']);
                if (!$query->have_posts()) {
                    return new WP_Error('page_unavailable', 'Page unavailable in rendering context.', ['status' => 404]);
                }
                $GLOBALS['wp_query'] = $query;
                $GLOBALS['wp_the_query'] = $query;
                $query->the_post();
            }
            $before = self::get_variation_css_chunks();
            $rendered = $source === null
                ? apply_filters('the_content', $page->post_content)
                : self::render_widget($source);
            $after = self::get_variation_css_chunks();
            if (array_slice($after, 0, count($before)) !== $before) {
                throw new RuntimeException('Unexpected variation stylesheet change.');
            }
            if ((string) ob_get_contents() !== '') {
                throw new RuntimeException('Unexpected output during fragment rendering.');
            }
            $html = self::extract_fragment($rendered, $name, $prefix);
            if (is_wp_error($html)) {
                return $html;
            }
            $payload = self::prepare_fragment_styles($html, implode("\n", $after));
        } catch (Throwable $error) {
            error_log(sprintf('[page-fragments] %s:%s: %s', $prefix, $name, $error->getMessage()));
            return new WP_Error('fragment_render_failed', 'Fragment rendering failed. Keep the cached content.', ['status' => 500]);
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            foreach ($saved as $key => $state) {
                if ($state['exists']) {
                    $GLOBALS[$key] = $state['value'];
                } else {
                    unset($GLOBALS[$key]);
                }
            }
        }
        return new WP_REST_Response(
            array_merge(['format' => 2, 'name' => $name],
                $source === null ? ['page_id' => $page->ID] : ['widget_id' => $source['id']], $payload),
            200,
            ['Cache-Control' => 'private, no-store, max-age=0', 'X-Content-Type-Options' => 'nosniff']
        );
    }
}

Named_Page_Fragments::init();
