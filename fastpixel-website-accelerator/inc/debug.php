<?php
/**
 * FastPixel debug logger.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || die('no jokes please');

if (!class_exists('FASTPIXEL\FASTPIXEL_Debug')) {
    //TODO this is a fix for upgrading from 1.1.0 to 1.2.0 when advanced-cache.php is not regenerated
    if( !defined('FASTPIXEL_CACHE_DIR')) {
        define('FASTPIXEL_CACHE_DIR', rtrim(WP_CONTENT_DIR, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . FASTPIXEL_TEXTDOMAIN);
    }

    /**
     * Static-facing logger that honours the FASTPIXEL_DEBUG bit flags.
     *
     * The two low bits of FASTPIXEL_DEBUG choose the destination (1 = system log,
     * 3 = FASTPIXEL_CACHE_DIR/fastpixel_log.txt), bit 4 (FLAG_FRONT) turns on
     * frontend-cache tracing, bit 8 (FLAG_REQUEST) turns on outbound request tracing.
     * Self-instantiates at the bottom so log() can be called statically anywhere.
     */
    class FASTPIXEL_Debug {
        /** Message type constant: send to PHP's system logger. */
        const DEST_SYSTEM = 1;
        /** Message type constant: append to $destination log file. */
        const DEST_FILE = 3;

        /** Bit mask that extracts the destination bits from FASTPIXEL_DEBUG. */
        const FLAGS_DESTINATION = 3;
        /** Bit flag: enable frontend cache logging. */
        const FLAG_FRONT = 4;
        /** Bit flag: enable outbound request logging. */
        const FLAG_REQUEST = 8;

        /** @var bool True when FASTPIXEL_DEBUG is defined and truthy. */
        public static $enabled = false;
        /** @var int error_log() message_type; 0 disables, 1 = syslog, 3 = file. */
        protected static $message_type = 0; //TODO make this switch to 3 if FASTPIXEL_DEBUG is properly set (flag)

        /** @var string Log file path when DEST_FILE mode is active. */
        protected static $destination = FASTPIXEL_CACHE_DIR . DIRECTORY_SEPARATOR . 'fastpixel_log.txt';

        /**
         * Initializes static state from the FASTPIXEL_DEBUG constant on first instantiation.
         */
        public function __construct() {
            if (defined('FASTPIXEL_DEBUG') && FASTPIXEL_DEBUG !== false) {
                self::$enabled = true;
                self::$message_type = FASTPIXEL_DEBUG & self::FLAGS_DESTINATION; //first two bits for destination
            }
        }

        /**
         * Writes a debug line via error_log() when logging is enabled.
         *
         * @param string|false $message Human-readable message; if empty/false the call is a no-op.
         * @param mixed        $object  Optional value to append (booleans render as True/False;
         *                              anything else is var_export()'d). Sentinel 'undefined' skips.
         * @return void
         */
        public static function log($message = false, $object = 'undefined'): void
        {
            if (!self::$enabled) {
                return;
            }
            if ($message) {
                $msg = $message;
                if (is_bool($object)) {
                    $msg .= ' -> ' . ($object == true ? 'True' : 'False');
                } else {
                    if ($object != 'undefined') {
                        $msg .= ' -> ' . var_export($object, true);
                    }
                }
                $destination = null;
                if (self::$message_type == self::DEST_FILE) {
                    $destination = self::$destination;
                }
                //echo('dadada2: ' . $destination . ' TYPE: ' . self::$message_type . ' MESSAGE: ' . $msg);
                error_log(sprintf(date('Y-m-d H:i:s') . " - FASTPIXEL OPTIMIZER: %s \r\n", $msg), self::$message_type, $destination);
            }
        }

        /**
         * Writes an error to the PHP error log, even when FASTPIXEL_DEBUG is off.
         *
         * @param string $message What went wrong.
         * @param mixed  $object  Optional value, appended like in log().
         * @return void
         */
        public static function error(string $message, $object = 'undefined'): void
        {
            if ($object !== 'undefined') {
                $message .= ' -> ' . var_export($object, true);
            }
            error_log('FASTPIXEL ERROR: ' . $message);
        }

        /**
         * Helper to rapidly inspect keys from $wp->query_vars.
         * Write to log only if FASTPIXEL_DEBUG is active.
         *
         * @return void
         */
        public static function log_query_vars_keys(): void
        {
            if (!self::$enabled) {
                return;
            }
            if (!function_exists('is_admin') || is_admin()) {
                return;
            }
            global $wp;
            if (!isset($wp) || !is_object($wp) || !is_array($wp->query_vars)) {
                self::log('WP query_vars not available');
                return;
            }
            $keys = array_keys($wp->query_vars);
            self::log('WP query_vars keys', $keys);
        }
    }
    new FASTPIXEL_Debug();
}
