<?php
/**
 * Integrations tab view (settings page fragment).
 *
 * Rendered by FASTPIXEL_Tab_Integrations
 * (inc/backend/controllers/tabs/integrations.php) via
 * FASTPIXEL_UI_Tab::show_view(); $this is the tab controller instance.
 *
 * Renders the standard Settings API scaffolding for the third-party
 * integrations tab: notices, nonce/option hidden fields, the sections
 * registered under FASTPIXEL_TEXTDOMAIN . '-integrations' and the
 * shared FastPixel save-button markup.
 *
 * Expected in scope:
 *   $this               - FASTPIXEL_Tab_Integrations instance.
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
do_settings_sections(FASTPIXEL_TEXTDOMAIN . '-integrations');
$this->be_functions->print_save_button();
