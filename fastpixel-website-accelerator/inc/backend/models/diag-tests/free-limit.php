<?php
/**
 * Diagnostics test: free-tier pageview limit reached.
 *
 * When the `fastpixel_free_limit_reached` option is truthy, adds a
 * dismissible error notice pointing to the pricing page.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Diag_Test_Free_Limit')) {
    /**
     * Concrete diagnostics test for the free-tier limit banner.
     */
    class FASTPIXEL_Diag_Test_Free_Limit extends FASTPIXEL_Diag_Test
    {
        /**
         * @var int
         */
        protected $order_id = 20;

        /**
         * @var string
         */
        protected $name = 'Free Limit Reached';

        /**
         * @var bool
         */
        protected $activation_check = true;

        /**
         * @var bool
         */
        protected $display_notifications = true;

        /**
         * @var bool
         */
        protected $visible_on_diagnostics_page = false;

        /**
         * Constructor.
         */
        public function __construct()
        {
            parent::__construct();
        }

        /**
         * Reads fastpixel_free_limit_reached; when truthy adds a dismissible
         * error notice linking to the pricing page.
         *
         * @return void
         */
        public function test()
        {
            if (function_exists('get_option')) {
                $functions = FASTPIXEL_Functions::get_instance();
                $free_limit_reached = $functions->get_option('fastpixel_free_limit_reached');
                if ($free_limit_reached) {
                    /* translators: $1 displays 2 br tags(nothing to translate), $2 is link to pricing page ("pricing page" text should be translated separately) */
                    $this->add_notification_message(sprintf(esc_html__('Unfortunately, you have reached your pageviews limit. FastPixel is no longer optimizing new pages:-( %1$s Please check our %2$s or increase the pageviews limit for this domain if your plan allows it.', 'fastpixel-website-accelerator'), '<br/>', '<a href="' . esc_url(FASTPIXEL_Functions::utm_link('https://fastpixel.io/pricing/', 'plugin_notice_free_limit')) . '" target="_blank">' . esc_html__('pricing page', 'fastpixel-website-accelerator') .'</a>' ), 'error', true, 'diag-free-limit');
                }
            }        
        }

        /**
         * @return bool Always true; this diag doesn't gate activation.
         */
        public function activation_test()
        {
            return true;
        }

        /**
         * @return void Populates $name with the localized label.
         */
        public function l10n_name()
        {
            $this->name = esc_html__('Free Limit Reached', 'fastpixel-website-accelerator');
        }
    }
    new FASTPIXEL_Diag_Test_Free_Limit();
}
