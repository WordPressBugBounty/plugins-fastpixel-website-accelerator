<?php
/**
 * Abstract base for cache-exclusion rules loaded from inc/excludes/.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Exclude')) {
    /**
     * Base class for URL exclusion rules.
     *
     * Each concrete subclass registers itself with the FASTPIXEL_Excludes singleton
     * during construction, so instantiating a subclass is enough to enable the rule.
     * Not a singleton itself.
     */
    abstract class FASTPIXEL_Exclude
    {

        /**
         * Auto-registers this rule with FASTPIXEL_Excludes so check_is_exclusion() is invoked
         * every time the excludes controller is consulted.
         */
        public function __construct()
        {
            $excludes_controller = FASTPIXEL_Excludes::get_instance();
            $excludes_controller->add_test($this);
        }

        /**
         * @param FASTPIXEL_Url $url URL under test.
         * @return bool True when the URL matches this rule and must be excluded from caching.
         */
        abstract public function check_is_exclusion($url);
    }
}
