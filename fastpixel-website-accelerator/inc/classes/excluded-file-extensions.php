<?php
/**
 * Excludes static-asset requests from the page cache pipeline based on file
 * extension (images, documents, fonts, CSS/JS, archives, audio/video, ...).
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Excluded_File_Extensions')) {
    /**
     * File extension based cache exclusion rule.
     *
     * Extracts the extension from the request URL basename with pathinfo()
     * and returns true when the extension matches the hard-coded
     * $excluded_file_extensions list. Extension matching is case-sensitive
     * (pathinfo() returns the literal suffix as it appears in the URL) and
     * only the final component after the last dot is considered.
     *
     * Singleton via get_instance(); constructor also assigns self::$instance.
     *
     * Hooks registered:
     *  - fastpixel/init/excluded                    (priority 10)
     *  - fastpixel/is_cache_request_allowed/excluded (priority 10)
     *  - fastpixel/rest-api/excluded                (priority 10)
     *
     * The file self-instantiates a single instance at the bottom on include.
     */
    class FASTPIXEL_Excluded_File_Extensions
    {
        /** @var bool When true, debug messages are emitted via FASTPIXEL_Debug. */
        protected $debug = false;
        /** @var self|null Shared singleton instance. */
        public static $instance;
        /** @var FASTPIXEL_Functions Helper wrapper around WordPress option / sanitization APIs. */
        protected $functions;
        /** @var FASTPIXEL_Config_Model Cache-friendly option store used before WP is loaded. */
        protected $config;
        /**
         * Extensions treated as static assets and therefore always excluded
         * from the page-cache pipeline. Grouped into images, documents,
         * fonts, styles, javascript, archives, audio/video and misc.
         *
         * @var string[]
         */
        protected $excluded_file_extensions = [
            //images
            'svg',
            'png',
            'ico',
            'jpeg',
            'jpg',
            'bmp',
            'gif',
            'webp',
            //documents
            'txt',
            'doc',
            'xml',
            'xsl',
            'pdf',
            //fonts
            'woff',
            'woff2',
            'otf',
            'ttf',
            'eof',
            //styles
            'css',
            //javascript
            'js',
            //archives
            'zip',
            'rar',
            'tar',
            'gz',
            '7z',
            //audio video
            'mp3',
            'mp4',
            'avi',
            'mov',
            'wmv',
            'flv',
            'swf',
            'webm',
            'm4v',
            'mkv',
            'm4a',
            'wav',
            'ogg',
            'flac',
            'aac',
            'wma',
            'aiff',
            'mpg',
            'mpeg',
            //other
            'json',
            'csv',
            'xls',
            'map'
        ];

        /**
         * Registers the exclusion filters and captures the singleton reference.
         */
        public function __construct()
        {
            self::$instance = $this;
            //initializing functions and config
            $this->functions = FASTPIXEL_Functions::get_instance();
            $this->config = FASTPIXEL_Config_Model::get_instance();
            add_filter('fastpixel/init/excluded', [$this, 'is_excluded'], 10, 2);
            add_filter('fastpixel/is_cache_request_allowed/excluded', [$this, 'is_excluded'], 10, 2);
            add_filter('fastpixel/rest-api/excluded', [$this, 'is_excluded'], 10, 2);
        }

        /**
         * Returns the shared singleton instance, creating it if needed.
         *
         * @return self
         */
        public static function get_instance()
        {
            if (empty(self::$instance)) {
                self::$instance = new FASTPIXEL_Excluded_File_Extensions();
            }
            return self::$instance;
        }

        /**
         * Filter callback that returns true when the URL basename has an
         * extension listed in $excluded_file_extensions.
         *
         * @param bool          $excluded Current exclusion status; short-circuits when already true.
         * @param FASTPIXEL_Url $url      URL wrapper for the current request.
         * @return bool True when the request targets a listed static asset extension.
         */
        public function is_excluded($excluded, $url) {
            if ($excluded == true) {
                return $excluded;
            }
            $file_extension = pathinfo(basename($url->get_url()), PATHINFO_EXTENSION);
            if (!empty($file_extension) && (in_array($file_extension, $this->excluded_file_extensions))) {
                return true;
            }
            return false;
        }
    }
    new FASTPIXEL_Excluded_File_Extensions();
}
