<?php
/**
 * Elementor integration module.
 *
 * Handles two Elementor-specific concerns for FastPixel:
 *  - full site cache purge when the Elementor "Kit" (Site Settings: global colors, fonts,
 *    custom CSS) is saved, because Kit changes affect every page and would otherwise
 *    leave stale cached HTML.
 *  - re-registration of Elementor front-end scripts and the Elementor admin bar node
 *    when FastPixel renders its own logged-in admin bar during a cached-page rebuild
 *    (the fastpixel/loggeduser/adminbar/beforerender hook).
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Module_Elementor')) {
    /**
     * FastPixel module that integrates with the Elementor page builder plugin.
     *
     * Extends FASTPIXEL_Module and is self-instantiated at the bottom of this file
     * (so init() runs at require time via the parent constructor).
     *
     * Elementor is detected lazily inside the callbacks via class_exists() /
     * method_exists() checks on the Elementor\* namespace, so this module registers
     * its hooks unconditionally and safely no-ops when Elementor is absent.
     *
     * Hooks registered in init():
     *  - action elementor/document/after_save   -> purge_cache_on_kit_save() (priority 10, 2 args)
     *  - action fastpixel/loggeduser/adminbar/beforerender -> inline closure that
     *    re-runs Elementor's frontend script registration and re-adds the Elementor
     *    admin-bar node for the current post.
     */
    class FASTPIXEL_Module_Elementor extends FASTPIXEL_Module
    {

        /**
         * Forwards to FASTPIXEL_Module::__construct(), which reads the enabled flag
         * and immediately invokes init().
         */
        public function __construct() {
            parent::__construct();
        }

        /**
         * Registers the Elementor-related WordPress and FastPixel hooks.
         *
         * @return void
         */
        public function init() {
            //full cache purge when the Elementor Kit (Site Settings: global colors, fonts, custom CSS) is saved,
            //because Kit changes affect the styling of every page while not triggering per-post save hooks
            add_action('elementor/document/after_save', [$this, 'purge_cache_on_kit_save'], 10, 2);
            add_action('fastpixel/loggeduser/adminbar/beforerender', function ($post_id = null) {
                if (empty($post_id)) {
                    return false;
                }
                if (class_exists('Elementor\Frontend') && method_exists('Elementor\Frontend', 'instance')) {
                    $frontend = \Elementor\Frontend::instance();
                    if (method_exists($frontend, 'register_scripts')) {
                        $frontend->register_scripts();
                    }
                    $document = null;
                    if (class_exists('Elementor\Plugin') && method_exists('Elementor\Plugin', 'instance')) {
                        $plugin = \Elementor\Plugin::instance();
                        if (isset($plugin->documents) && !empty($plugin->documents) && method_exists($plugin->documents, 'get_doc_for_frontend')) {
                            $document = $plugin->documents->get_doc_for_frontend($post_id);
                            if (!$document || (!method_exists($document, 'is_built_with_elementor')) || !$document->is_built_with_elementor()) {
                                return false;
                            }
                        }
                    }
                    if (class_exists('Elementor\Modules\AdminBar\Module') && method_exists('Elementor\Modules\AdminBar\Module', 'instance')) {
                        $elementor_admin_bar = \Elementor\Modules\AdminBar\Module::instance();
                        if ($document && method_exists($elementor_admin_bar, 'add_document_to_admin_bar')) {
                            $elementor_admin_bar->add_document_to_admin_bar($document, false);
                        }
                        if (method_exists($elementor_admin_bar, 'enqueue_scripts')) {
                            $elementor_admin_bar->enqueue_scripts();
                        }
                    }
                }
            });
        }

        /**
         * Purges the entire FastPixel cache when the active Elementor Kit is saved.
         *
         * Callback for the elementor/document/after_save action. Filters out non-Kit
         * documents (regular pages/posts) and inactive/draft Kits, then calls
         * FASTPIXEL_Backend_Cache::purge_all_with_message_no_request() to drop every
         * cached page without triggering an HTTP purge request.
         *
         * @param \Elementor\Core\Base\Document $document Elementor document that was saved.
         * @param array                          $data     Raw save payload (unused).
         * @return void
         */
        public function purge_cache_on_kit_save($document, $data) {
            //checking that the saved document is the Kit (Site Settings), not a regular page/post
            if (!class_exists('Elementor\Core\Kits\Documents\Kit')) {
                return;
            }
            $is_kit = $document instanceof \Elementor\Core\Kits\Documents\Kit
                || (method_exists($document, 'get_type') && $document->get_type() === 'kit');
            if (!$is_kit) {
                return;
            }
            //purging only when the active Kit is saved, drafts/inactive kits do not affect the site
            if (class_exists('Elementor\Plugin') && method_exists('Elementor\Plugin', 'instance')) {
                $plugin = \Elementor\Plugin::instance();
                if (isset($plugin->kits_manager) && method_exists($plugin->kits_manager, 'get_active_id')
                    && method_exists($document, 'get_id')
                    && $document->get_id() != $plugin->kits_manager->get_active_id()) {
                    return;
                }
            }
            if (class_exists('FASTPIXEL\FASTPIXEL_Backend_Cache')) {
                $backend_cache = FASTPIXEL_Backend_Cache::get_instance();
                $backend_cache->purge_all_with_message_no_request();
            }
        }
    }
    new FASTPIXEL_Module_Elementor();
}
