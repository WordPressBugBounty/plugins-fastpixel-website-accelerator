<?php
/**
 * CSS tab view (settings page fragment).
 *
 * Rendered by FASTPIXEL_Tab_Css (inc/backend/controllers/tabs/css.php) via
 * FASTPIXEL_UI_Tab::show_view(); $this is the tab controller instance.
 *
 * Renders the standard settings scaffolding for the CSS optimisation
 * tab: notices, nonce/option hidden fields, the section fields
 * registered under FASTPIXEL_TEXTDOMAIN . '-css' and the shared
 * FastPixel save-button markup.
 *
 * Expected in scope:
 *   $this               - FASTPIXEL_Tab_Css instance.
 *   $this->be_functions - FASTPIXEL_Backend_Functions helper singleton
 *                         used for print_save_button().
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit; 
// show error/update messages
settings_errors('fastpixel_messages');
settings_fields(FASTPIXEL_TEXTDOMAIN);
do_settings_sections(FASTPIXEL_TEXTDOMAIN . '-css');
$this->be_functions->print_save_button();
