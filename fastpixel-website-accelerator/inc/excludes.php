<?php
/**
 * Registry of URL cache-exclusion rules.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Excludes')) {
    /**
     * Singleton controller aggregating every FASTPIXEL_Exclude rule.
     *
     * Rules self-register via add_test() from inc/classes/.
     * The singleton is warmed at the bottom of this file via get_instance().
     */
    class FASTPIXEL_Excludes {
        /** @var self|null Singleton reference. */
        public static $instance;
        /** @var FASTPIXEL_Exclude[] List of exclusion rule instances to consult. */
        protected $tests = [];

        /**
         * Registers the singleton. Protected so the registry can only be built
         * through get_instance() - a second `new` would otherwise replace
         * self::$instance and silently drop every rule already registered.
         */
        protected function __construct() {
            self::$instance = $this;
        }

        /**
         * @return self
         */
        public static function get_instance() {
            if (empty(self::$instance)) {
                self::$instance = new self();
            }
            return self::$instance;
        }

        /**
         * Adds a rule instance to the list of tests evaluated by check_is_exclusion().
         *
         * @param FASTPIXEL_Exclude $test Exclusion rule.
         */
        public function add_test($test) {
            $this->tests[] = $test;
        }

        /**
         * Runs every registered rule against $url; short-circuits on the first match.
         *
         * @param string|FASTPIXEL_Url $url URL to test (string is wrapped in a new FASTPIXEL_Url).
         * @return bool True when at least one rule excludes the URL, false otherwise.
         */
        public function check_is_exclusion($url) {
            if (empty($url)) {
                return false;
            }
            $url = new FASTPIXEL_Url($url);
            foreach ($this->tests as $test) {
                $test_result = $test->check_is_exclusion($url);
                if ($test_result) {
                    return true;
                }
            }
            return false;
        }
    }
    FASTPIXEL_Excludes::get_instance();
}
