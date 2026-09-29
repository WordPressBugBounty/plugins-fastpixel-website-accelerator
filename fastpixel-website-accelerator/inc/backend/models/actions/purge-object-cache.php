<?php
/**
 * "Purge object cache" admin-post action.
 *
 * Calls wp_cache_flush() to clear the WordPress object cache. Requires
 * manage_options and a valid `fastpixel_purge_object_cache` nonce; on
 * failure wp_die() is called.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

use FASTPIXEL\FASTPIXEL_Notices;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Action_Fastpixel_Purge_Object_Cache')) {
    /**
     * Concrete action model that flushes the object cache.
     */
    class FASTPIXEL_Action_Fastpixel_Purge_Object_Cache extends FASTPIXEL_Action_Model {

        /**
         * @var FASTPIXEL_Notices
         */
        private $notices;

        /**
         * Constructor: resolves the notices singleton.
         *
         * @param string $action_name Nonce/action identifier.
         */
        public function __construct($action_name)
        {
            parent::__construct($action_name);
            $this->notices = FASTPIXEL_Notices::get_instance();
        }

        /**
         * Checks caps + nonce, flushes the object cache, and queues a
         * success/failure notice before redirecting to the object-cache tab.
         *
         * wp_cache_flush() returning null is treated as success (some
         * back-ends return void).
         *
         * @return void
         */
        public function do_action()
        {
            $cache_nonce = isset($_REQUEST['fastpixel_cache_nonce']) ? sanitize_text_field(wp_unslash($_REQUEST['fastpixel_cache_nonce'])) : false;
            if (!current_user_can('manage_options') || empty($cache_nonce) || !wp_verify_nonce($cache_nonce, 'fastpixel_purge_object_cache')) {
                wp_die(esc_html__('You need a higher permission level.', 'fastpixel-website-accelerator'));
            }

            $flushed = false;
            if (function_exists('wp_cache_flush')) {
                $result = wp_cache_flush();
                $flushed = ($result === null) ? true : (bool) $result;
            }

            if ($flushed) {
                $this->notices->add_flash_notice(esc_html__('Object cache cleared!', 'fastpixel-website-accelerator'), 'success', true);
            } else {
                $this->notices->add_flash_notice(esc_html__('Object cache could not be cleared.', 'fastpixel-website-accelerator'), 'error', true);
            }

            $this->add_redirect(admin_url('admin.php?page=' . FASTPIXEL_TEXTDOMAIN . '-settings#object-cache'));
        }
    }
}
