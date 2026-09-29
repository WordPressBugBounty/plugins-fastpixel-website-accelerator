<?php
/**
 * "Generate advanced-cache.php" admin-post action.
 *
 * Rewrites wp-content/advanced-cache.php with the FastPixel add-on file
 * on demand. Dispatched via `fastpixel-action=fastpixel_generate_ac` and
 * protected by the `fastpixel_generate_ac` nonce.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Action_Fastpixel_Generate_Ac')) {
    /**
     * Concrete action model that regenerates the advanced-cache.php add-on.
     *
     * Extends FASTPIXEL_Action_Model; on completion always requests a
     * redirect back to the referring page.
     */
    class FASTPIXEL_Action_Fastpixel_Generate_Ac extends FASTPIXEL_Action_Model {

        /**
         * Constructor passes the action name up to the base class.
         *
         * @param string $action_name Nonce/action identifier.
         */
        public function __construct($action_name)
        {
            parent::__construct($action_name);
        }

        /**
         * Verifies the fastpixel-nonce request field and, on success, calls
         * FASTPIXEL_Functions::update_ac_file() to (re)write the drop-in.
         *
         * @return void
         */
        public function do_action()
        {
            //manual nonce validation
            $nonce = false;
            if (isset($_REQUEST['fastpixel-nonce'])) {
                $nonce = sanitize_key($_REQUEST['fastpixel-nonce']);
            }
            if (!empty($nonce) && wp_verify_nonce($nonce, 'fastpixel_generate_ac') ) {
                $functions = FASTPIXEL_Functions::get_instance();
                $result = $functions->update_ac_file();
                $notices = FASTPIXEL_Notices::get_instance();
                if ($result) {
                    $notices->add_flash_notice(esc_html__('The new FastPixel add-on file advanced-cache.php has been generated.', 'fastpixel-website-accelerator'), 'success');
                } else {
                    $notices->add_flash_notice(esc_html__('The advanced-cache.php add-on file cannot be created.', 'fastpixel-website-accelerator'), 'error');
                }
            }
            $this->add_redirect(wp_get_referer());
        }
    }
}
