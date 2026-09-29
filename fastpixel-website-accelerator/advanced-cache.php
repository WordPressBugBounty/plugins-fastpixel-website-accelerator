<?php
/**
 * FastPixel Website Accelerator - advanced-cache.php template.
 *
 * This file is a TEMPLATE, not a standalone PHP script. FASTPIXEL_Functions::update_ac_file()
 * (see inc/functions.php) reads its contents, substitutes every token below via str_replace(),
 * and writes the result to wp-content/advanced-cache.php where WordPress loads it early during
 * the request lifecycle (before plugins) when WP_CACHE is true.
 *
 * Token list (all baked at install/settings-save time):
 *   - FASTPIXEL_PLUGIN_DIR       absolute path to the plugin directory
 *   - FASTPIXEL_TEXTDOMAIN       plugin text domain (also cache subdirectory name)
 *   - FASTPIXEL_LOGGED_IN_COOKIE current LOGGED_IN_COOKIE value (or empty string)
 *   - FASTPIXEL_API_HOST         API host for cache generation requests
 *   - FASTPIXEL_REST_URL         site REST URL passed through by the baker
 *   - FASTPIXEL_DEBUG            baked as a raw literal (unquoted token, FALSE by default)
 *   - FASTPIXEL_USE_SK           baked as a raw literal (unquoted token, TRUE/FALSE)
 *   - FASTPIXEL_CACHE_DIR        absolute cache directory path
 *
 * Runtime behaviour once baked:
 *   1. Sets FASTPIXEL_ADVANCED_CACHE so the main plugin can detect it was loaded from here.
 *   2. Defines the plugin constants (guarding so the main plugin can win on double-load).
 *   3. On the front-end only (non-admin), pulls in the minimal FASTPIXEL classes needed to
 *      serve a cached page and instantiates FASTPIXEL_Cache to attempt cache delivery.
 *
 * Self-cleanup contract: if the plugin has been deleted but this drop-in still exists,
 * fastpixel.php detects that FASTPIXEL_ADVANCED_CACHE is defined while inc/autoload.php is
 * missing and calls wp_delete_file() on the wp-content/advanced-cache.php drop-in (see the
 * early-return block in fastpixel.php that runs when FASTPIXEL_ADVANCED_CACHE is defined
 * and inc/autoload.php is absent).
 *
 * IMPORTANT: do not add double-percent TOKEN shapes to comments here - update_ac_file() would
 * substitute them at bake time.
 *
 * @package FASTPIXEL
 */

defined( 'ABSPATH' ) or die( 'no jokes please' );
define('FASTPIXEL_ADVANCED_CACHE', TRUE);

if(!defined('FASTPIXEL_PLUGIN_DIR')){
    define('FASTPIXEL_PLUGIN_DIR', '%%FASTPIXEL_PLUGIN_DIR%%');
    define('FASTPIXEL_TEXTDOMAIN', '%%FASTPIXEL_TEXTDOMAIN%%');
    define('FASTPIXEL_LOGGED_IN_COOKIE', '%%FASTPIXEL_LOGGED_IN_COOKIE%%');
    if (!defined('FASTPIXEL_API_HOST')) define('FASTPIXEL_API_HOST', '%%FASTPIXEL_API_HOST%%');
    define('FASTPIXEL_REST_URL', '%%FASTPIXEL_REST_URL%%');
    if (!defined('FASTPIXEL_DEBUG'))    define('FASTPIXEL_DEBUG', '%%FASTPIXEL_DEBUG%%');
    define('FASTPIXEL_USE_SK', '%%FASTPIXEL_USE_SK%%');
    define('FASTPIXEL_CACHE_DIR', '%%FASTPIXEL_CACHE_DIR%%');
    if (!is_admin() && file_exists(FASTPIXEL_PLUGIN_DIR)) {
        $includes = [
            'FASTPIXEL\FASTPIXEL_Debug'        => 'debug.php',
            'FASTPIXEL\FASTPIXEL_Functions'    => 'functions.php',
            'FASTPIXEL\FASTPIXEL_Url'          => 'url.php',
            'FASTPIXEL\FASTPIXEL_Config_Model' => 'config-model.php',
            'FASTPIXEL\FASTPIXEL_Diag_Test'    => 'backend/models/diag.php',
            'FASTPIXEL\FASTPIXEL_Diag'         => 'backend/controllers/diag.php',
            'FASTPIXEL\FASTPIXEL_Cache'        => 'cache.php',
        ];
        foreach ($includes as $class_name => $class_path) {
            if (!class_exists($class_name) && file_exists(FASTPIXEL_PLUGIN_DIR . '/inc/' . $class_path)) {
                require_once(FASTPIXEL_PLUGIN_DIR . '/inc/' . $class_path);
            }
        }
        if (class_exists('FASTPIXEL\FASTPIXEL_Cache')) {
            $fastpixel_cache = FASTPIXEL\FASTPIXEL_Cache::get_instance();
        }
    }
}
