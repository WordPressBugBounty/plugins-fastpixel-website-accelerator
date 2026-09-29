<?php
/**
 * WPDiscuz integration module.
 *
 * WPDiscuz is a third-party WordPress comments plugin that fires the
 * wpdiscuz_clean_post_cache action every time a rendered post changes: new
 * comment, comment edit, inline comment, vote, rating, or social login. These
 * events typically arrive over admin-ajax as anonymous visitors, so FastPixel
 * cannot rely on its object-level purge (which requires edit_post capability).
 * This module maps the WPDiscuz action to FastPixel's capability-less URL-based
 * purge (fastpixel/purge/url) and keeps the enabled-modules list in sync with
 * WPDiscuz's presence.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Module_WPDiscuz')) {
    /**
     * FastPixel module bridging WPDiscuz comment events to FastPixel's URL purge.
     *
     * Extends FASTPIXEL_Module and is self-instantiated at the bottom of the file.
     * WPDiscuz detection uses constant WPDISCUZ_DIR_PATH or class WpdiscuzCore
     * and is only consulted inside save_fastpixel_config(); the purge listener
     * itself is registered unconditionally because only WPDiscuz ever fires
     * wpdiscuz_clean_post_cache (so the listener is a no-op when WPDiscuz is
     * absent, and this avoids load-order races on $this->enabled).
     *
     * Hooks registered:
     *  - action fastpixel/settings/config/save -> save_fastpixel_config()
     *  - action wpdiscuz_clean_post_cache      -> purge_post_cache()
     */
    class FASTPIXEL_Module_WPDiscuz extends FASTPIXEL_Module
    {
        /**
         * Forwards to FASTPIXEL_Module::__construct(), which sets $enabled and runs init().
         */
        public function __construct() {
            parent::__construct();
        }

        /**
         * Registers the config-sync and WPDiscuz purge listeners.
         *
         * @return void
         */
        public function init() {
            //keep the module en/disabled state in sync with WPDiscuz presence (shown in enabled modules)
            add_action('fastpixel/settings/config/save', [$this, 'save_fastpixel_config'], 10, 1);

            /*
             * WPDiscuz fires "wpdiscuz_clean_post_cache" for every event that changes the rendered
             * page: new comment, comment edit, inline comment, vote, rating and social login. It runs
             * over admin-ajax (often as a logged-out visitor), so we purge by URL via the public
             * "fastpixel/purge/url" action which - unlike the post-object purge - has no edit_post
             * capability check and therefore works for anonymous commenters.
             *
             * Registered unconditionally: only WPDiscuz ever fires this action, so the listener is a
             * no-op when WPDiscuz is absent, and this avoids any plugin load-order race with $this->enabled.
             */
            add_action('wpdiscuz_clean_post_cache', [$this, 'purge_post_cache'], 10, 2);
        }

        /**
         * Resolves the post permalink and triggers a URL-based FastPixel purge.
         *
         * Callback for the wpdiscuz_clean_post_cache action. Emits the public
         * fastpixel/purge/url action (rather than the post-object purge) so it
         * succeeds for anonymous commenters who have no edit_post capability.
         *
         * @param int|string $post_id Post ID supplied by WPDiscuz.
         * @param string     $reason  Free-form reason string from WPDiscuz (unused).
         * @return void
         */
        public function purge_post_cache($post_id, $reason = '') {
            if (empty($post_id) || !is_numeric($post_id)) {
                return;
            }
            $permalink = get_permalink((int) $post_id);
            if (empty($permalink)) {
                return;
            }
            do_action('fastpixel/purge/url', $permalink);
        }

        /**
         * Keeps fastpixel_enabled_modules in sync with the presence of WPDiscuz.
         *
         * Adds this module's FQCN to the enabled list when WPDiscuz is loaded
         * (WPDISCUZ_DIR_PATH constant or WpdiscuzCore class), removes it otherwise.
         * The final array is re-indexed via array_values() to keep the JSON list
         * a proper zero-indexed sequence.
         *
         * @param FASTPIXEL_Config_Model $config_instance Config model passed by the hook.
         * @return void
         */
        public function save_fastpixel_config($config_instance) {
            if (empty($config_instance)) {
                return;
            }
            $class_name = get_class($this);
            $enabled = $config_instance->get_option('fastpixel_enabled_modules');
            if (!is_array($enabled)) {
                $enabled = [];
            }
            if (defined('WPDISCUZ_DIR_PATH') || class_exists('WpdiscuzCore')) {
                if (!in_array($class_name, $enabled)) {
                    $enabled[] = $class_name;
                }
            } else {
                if (in_array($class_name, $enabled)) {
                    $key = array_search($class_name, $enabled);
                    unset($enabled[$key]);
                }
            }
            $config_instance->set_option('fastpixel_enabled_modules', array_values($enabled));
        }
    }
    new FASTPIXEL_Module_WPDiscuz();
}
