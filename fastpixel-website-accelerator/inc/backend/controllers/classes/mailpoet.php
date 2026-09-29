<?php
/**
 * MailPoet compatibility shim.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Mailpoet_Backend')) {
    /**
     * Keeps the FastPixel admin-bar styles from being dequeued by MailPoet.
     *
     * Self-instantiates at require time (bottom of file). Hooks:
     *  - `mailpoet_conflict_resolver_whitelist_style` — add our 'fastpixel'
     *    style handle so MailPoet's admin-page style resolver keeps it.
     */
    class FASTPIXEL_Mailpoet_Backend
    {
        /** @var self|null Singleton instance. */
        public static $instance;

        /**
         * Register the MailPoet style-whitelist filter.
         */
        public function __construct()
        {
            self::$instance = $this;
            //mailpoet admin pages dequeue all styles that are not in their whitelist,
            //adding our assets to it so admin bar menu styles are not removed
            add_filter('mailpoet_conflict_resolver_whitelist_style', [$this, 'whitelist_styles']);
        }

        /**
         * @return self Singleton accessor.
         */
        public static function get_instance()
        {
            if (empty(self::$instance)) {
                self::$instance = new FASTPIXEL_Mailpoet_Backend();
            }
            return self::$instance;
        }

        /**
         * Add the 'fastpixel' handle to MailPoet's admin style whitelist.
         *
         * @param mixed $styles Incoming array (or non-array on some MailPoet
         *                      versions — the branch is a no-op then).
         * @return mixed
         */
        public function whitelist_styles($styles)
        {
            if (is_array($styles)) {
                $styles[] = 'fastpixel';
            }
            return $styles;
        }
    }
    new FASTPIXEL_Mailpoet_Backend();
}
