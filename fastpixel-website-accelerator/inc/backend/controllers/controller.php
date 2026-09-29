<?php
/**
 * Backend controller base class.
 *
 * Provides shared plumbing (functions/notices singletons, capability check,
 * redirect helper) that concrete backend controllers extend.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Backend_Controller')) {
    /**
     * Base class for FastPixel backend controllers.
     *
     * Self-instantiates once at require time (see bottom of file) so the
     * singleton FASTPIXEL_Functions and FASTPIXEL_Notices dependencies are
     * warmed up early. Child controllers call parent::__construct() to
     * inherit the two protected dependencies.
     */
    class FASTPIXEL_Backend_Controller {

        /** @var FASTPIXEL_Functions Plugin functions/options singleton. */
        protected $functions;
        /** @var FASTPIXEL_Notices Admin flash-notice singleton. */
        protected $notices;

        /**
         * Wire the shared functions and notices singletons into the controller.
         */
        public function __construct()
        {
            $this->functions = FASTPIXEL_Functions::get_instance();
            $this->notices = FASTPIXEL_Notices::get_instance();
        }

        /**
         * Whether the current user can manage plugin options.
         *
         * @return bool True when the user has manage_options.
         */
        public function check_capabilities()
        {
            // check user capabilities
            if (!current_user_can('manage_options')) {
                return false;
            }
            return true;
        }

        /**
         * Redirect after handling a fastpixel-action request.
         *
         * When called with 'self' (or empty), rebuilds the settings URL and
         * strips the `fastpixel-action` query arg so the action does not fire
         * again on reload. Any other string is treated as the target URL.
         *
         * @param string $redirect Target URL or the sentinel 'self'.
         * @return void
         */
        protected function do_redirect($redirect = 'self')
        {
            if (empty($redirect) || $redirect == 'self') {
                $url = admin_url('admin.php?page=' . FASTPIXEL_TEXTDOMAIN . '-settings#cache-status');
                $url = remove_query_arg('fastpixel-action', $url); // has url
            } else {
                $url = $redirect;
            }
            wp_redirect(esc_url_raw($url));
            exit();
        }
    }
    new FASTPIXEL_Backend_Controller();
}
