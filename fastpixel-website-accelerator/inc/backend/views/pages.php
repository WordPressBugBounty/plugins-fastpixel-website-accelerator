<?php
/**
 * General "Pages" settings tab view (settings page fragment).
 *
 * Rendered by FASTPIXEL_Tab_Settings
 * (inc/backend/controllers/tabs/settings.php) via
 * FASTPIXEL_UI_Tab::show_view(); $this is the tab controller instance.
 *
 * Unlike the other tabs this fragment calls do_settings_sections()
 * with the bare FASTPIXEL_TEXTDOMAIN slug (no '-<tab>' suffix) so it
 * receives the primary "General" section fields registered against the
 * root options page.
 *
 * Expected in scope:
 *   $this               - FASTPIXEL_Tab_Settings instance.
 *   $this->be_functions - FASTPIXEL_Backend_Functions helper for
 *                         print_save_button().
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit; 
// show error/update messages
settings_errors('fastpixel_messages');
settings_fields(FASTPIXEL_TEXTDOMAIN);
do_settings_sections(FASTPIXEL_TEXTDOMAIN);
$this->be_functions->print_save_button();
