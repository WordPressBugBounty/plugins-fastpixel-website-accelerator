<?php
/**
 * Yoast SEO integration module.
 *
 * Yoast SEO strips unknown query parameters from permalinks (to avoid duplicate-
 * content bleed via canonical URLs) unless they appear on its
 * Yoast\WP\SEO\allowlist_permalink_vars allowlist. This module allowlists FastPixel's
 * own diagnostic query vars fastpixeldebug and fastpixeldisable so administrators
 * can append them to any front-end URL without Yoast redirecting them away.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Module_WP_SEO')) {
    /**
     * FastPixel module that registers FastPixel query vars on Yoast SEO's allowlist.
     *
     * Extends FASTPIXEL_Module and is self-instantiated at the bottom of the file.
     * The filter is registered unconditionally; if Yoast SEO is not installed the
     * filter simply never fires. There is no explicit Yoast detection.
     *
     * Hook registered:
     *  - filter Yoast\WP\SEO\allowlist_permalink_vars -> anonymous closure appending
     *    fastpixeldebug and fastpixeldisable to Yoast's permalink-var allowlist.
     */
    class FASTPIXEL_Module_WP_SEO extends FASTPIXEL_Module
    {

        /**
         * Forwards to FASTPIXEL_Module::__construct(), which sets $enabled and runs init().
         */
        public function __construct() {
            parent::__construct();
        }

        /**
         * Registers the Yoast SEO permalink-var allowlist filter.
         *
         * @return void
         */
        public function init() {
            add_filter('Yoast\WP\SEO\allowlist_permalink_vars', function ($vars) {
                $vars = array_merge($vars, ['fastpixeldebug', 'fastpixeldisable']);
                return $vars;
            }, 10, 1);
        }
    }
    new FASTPIXEL_Module_WP_SEO();
}
