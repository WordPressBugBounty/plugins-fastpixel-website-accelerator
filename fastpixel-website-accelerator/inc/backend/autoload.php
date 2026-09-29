<?php
/**
 * Manual autoloader/bootstrap for the FastPixel back-end (wp-admin) layer.
 *
 * Loads back-end PHP files in a fixed, dependency-ordered sequence and then
 * scans two directories for pluggable extensions. There is NO composer / PSR-4
 * autoload in play here; every file is include_once'd explicitly.
 *
 * Load sequence:
 *  1. Fixed list of "model" files (api-key, action, diag, ui-tab, ui, posts-ui)
 *     require_once'd in listing order via file_exists() + include_once.
 *  2. All files inside inc/backend/models/actions/ discovered with
 *     opendir()/readdir(); the "." and ".." entries are skipped, every other
 *     entry is include_once'd unconditionally (no file-extension filter). Each
 *     include is wrapped in try/catch and any Exception is logged via
 *     FASTPIXEL\FASTPIXEL_Debug::log() so a broken action file cannot abort
 *     the whole boot sequence. (Note: include_once itself raises E_WARNING on
 *     missing files rather than throwing, so the try/catch only catches
 *     exceptions raised during file execution.)
 *  3. Fixed list of "controller" files (functions, notices, controller,
 *     actions, three ui-* files, cache, diag) loaded the same way as step 1.
 *  4. All files inside inc/backend/controllers/classes/ discovered with the
 *     same opendir()/readdir() pattern as step 2, again wrapped in try/catch
 *     with FASTPIXEL_Debug::log() as the error sink.
 *
 * Directory handles are closed with closedir() at the end of each scan.
 *
 * @package FASTPIXEL
 */
defined('ABSPATH') || exit;

//include models
$models = array(
    FASTPIXEL_PLUGIN_DIR . '/inc/backend/models/api-key.php',
    FASTPIXEL_PLUGIN_DIR . '/inc/backend/models/action.php',
    FASTPIXEL_PLUGIN_DIR . '/inc/backend/models/diag.php',
    FASTPIXEL_PLUGIN_DIR . '/inc/backend/models/ui-tab.php',
    FASTPIXEL_PLUGIN_DIR . '/inc/backend/models/ui.php',
    
    //include posts table model
    FASTPIXEL_PLUGIN_DIR . '/inc/backend/models/posts-ui.php'
);
foreach($models as $model) {
    if (file_exists($model)) {
        include_once $model;
    }
}

//include action models
if ($handle = opendir(FASTPIXEL_PLUGIN_DIR . '/inc/backend/models/actions/')) {
    while (false !== ($entry = readdir($handle))) {
        if (!in_array($entry, ['.', '..'])) {
            try {
                include_once FASTPIXEL_PLUGIN_DIR . '/inc/backend/models/actions/' . $entry;
            } catch(Exception $e) {
                FASTPIXEL\FASTPIXEL_Debug::log('Error occure while including action model -> ' . $e->getMessage());
            }
        }
    }
    closedir($handle);
}

//include controllers
$controllers = array(
    FASTPIXEL_PLUGIN_DIR . '/inc/backend/controllers/functions.php',
    FASTPIXEL_PLUGIN_DIR . '/inc/backend/controllers/notices.php',
    FASTPIXEL_PLUGIN_DIR . '/inc/backend/controllers/controller.php',
    FASTPIXEL_PLUGIN_DIR . '/inc/backend/controllers/actions.php',
    //ui controllers
    FASTPIXEL_PLUGIN_DIR . '/inc/backend/controllers/ui-single.php',
    FASTPIXEL_PLUGIN_DIR . '/inc/backend/controllers/ui-multi.php',
    FASTPIXEL_PLUGIN_DIR . '/inc/backend/controllers/ui.php',

    FASTPIXEL_PLUGIN_DIR . '/inc/backend/controllers/cache.php',
    FASTPIXEL_PLUGIN_DIR . '/inc/backend/controllers/diag.php'
);
foreach ($controllers as $controller) {
    if (file_exists($controller)) {
        include_once $controller;
    }
}

//include classes
if ($handle = opendir(FASTPIXEL_PLUGIN_DIR . '/inc/backend/controllers/classes/')) {
    while (false !== ($entry = readdir($handle))) {
        if (!in_array($entry, ['.', '..'])) {
            try {
                include_once FASTPIXEL_PLUGIN_DIR . '/inc/backend/controllers/classes/' . $entry;
            } catch(Exception $e) {
                FASTPIXEL\FASTPIXEL_Debug::log('Error occure while including class -> ' . $e->getMessage());
            }
        }
    }
    closedir($handle);
}
