<?php
/**
 * "Purge all cache" admin-post action.
 *
 * Wipes the entire FastPixel page cache. Requires manage_options and a
 * valid `fastpixel_purge_cache` nonce; wp_die() on failure.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

use FASTPIXEL\FASTPIXEL_Backend_Cache;
use FASTPIXEL\FASTPIXEL_Notices;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Action_Fastpixel_Purge_Cache')) {
    /**
     * Concrete action model that clears the whole cache.
     */
    class FASTPIXEL_Action_Fastpixel_Purge_Cache extends FASTPIXEL_Action_Model {

        /**
         * @var FASTPIXEL_Backend_Cache
         */
        private $backend_cache;

        /**
         * @var FASTPIXEL_Notices
         */
        private $notices;

        /**
         * Constructor: resolves cache/notices singletons.
         *
         * @param string $action_name Nonce/action identifier.
         */
        public function __construct($action_name)
        {
            parent::__construct($action_name);
            $this->backend_cache = FASTPIXEL_Backend_Cache::get_instance();
            $this->notices = FASTPIXEL_Notices::get_instance();
        }

        /**
         * Checks caps + nonce, calls purge_all() and queues a success notice.
         *
         * @return void
         */
        public function do_action()
        {
            $cache_nonce = false;
            if (isset($_REQUEST['fastpixel_cache_nonce'])) {
                $cache_nonce = sanitize_text_field($_REQUEST['fastpixel_cache_nonce']);
            }
            if (!current_user_can('manage_options') || empty($cache_nonce) || !wp_verify_nonce($cache_nonce, 'fastpixel_purge_cache')) {
                wp_die(esc_html__('You need a higher permission level.', 'fastpixel-website-accelerator'));
            }
            if ($this->backend_cache->purge_all()) {
                $this->notices->add_flash_notice(esc_html__('Cache cleared!', 'fastpixel-website-accelerator'), 'success', true);
            }
            $this->add_redirect(wp_get_referer()); 
        }
    }
}
