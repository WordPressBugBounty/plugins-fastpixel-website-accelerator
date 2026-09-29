<?php
/**
 * Diagnostics test: Apache + PHP-CGI/FPM setups have a .htaccess rule
 * that passes the HTTP Authorization header through to PHP.
 *
 * Only runs when FASTPIXEL_USE_SK is not set / falsey; otherwise the
 * authentication mechanism does not depend on the Authorization header.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Diag_Test_Web_Server')) {
    /**
     * Concrete diagnostics test that verifies the .htaccess auth rewrite.
     */
    class FASTPIXEL_Diag_Test_Web_Server extends FASTPIXEL_Diag_Test
    {
        /**
         * @var int
         */
        protected $order_id = 13;

        /**
         * @var string
         */
        protected $name = 'Web Server';

        /**
         * Constructor.
         */
        public function __construct()
        {
            parent::__construct();
        }

        /**
         * Passes when the environment doesn't require the Authorization
         * rewrite, or when .htaccess already contains
         * `RewriteRule ... [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]`.
         *
         * @return void
         */
        public function test() {
            if (!defined('FASTPIXEL_USE_SK') || FASTPIXEL_USE_SK == false) {
                if (preg_match('/apache/i', sanitize_text_field($_SERVER['SERVER_SOFTWARE'])) && preg_match('/cgi|fpm/i', php_sapi_name())) {
                    if (file_exists(ABSPATH . '.htaccess')) {
                        $htaccess = file_get_contents(ABSPATH . '.htaccess');
                        if (preg_match_all('/RewriteRule\s+[^\[]+\[E\=HTTP_AUTHORIZATION\:\%\{HTTP\:Authorization\}\]/i', $htaccess)) {
                            $this->passed = true;
                            return;
                        }
                    }
                    /* translators: $1 is link to php.net(nothing to translate), $2 is link to contact us page(nothing to translate) */
                    $this->add_notification_message(sprintf(esc_html__('FastPixel does not work: PHP runs in CGI mode and needs rewrite rules in .htaccess to pass Basic Authorization headers. Instructions can be found on %1$s. If you need further assistance please %2$s.', 'fastpixel-website-accelerator'), '<a href="https://www.php.net/manual/en/features.http-auth.php">php.net</a>', '<a href="' . esc_url(FASTPIXEL_Functions::utm_link('https://fastpixel.io/#contact', 'plugin_diagnostics')) . '"> ' . esc_html__('contact us', 'fastpixel-website-accelerator') . '</a>'));
                    $this->passed = false;
                    return;
                }
            }
            $this->passed = true;
        }

        /**
         * @return void Populates $name with the localized label.
         */
        public function l10n_name()
        {
            $this->name = esc_html__('Web Server', 'fastpixel-website-accelerator');
        }
    }
    new FASTPIXEL_Diag_Test_Web_Server();
}
