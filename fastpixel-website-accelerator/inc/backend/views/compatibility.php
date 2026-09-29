<?php
/**
 * Compatibility tab view (settings page fragment).
 *
 * Rendered by FASTPIXEL_Tab_Compatibility (inc/backend/controllers/tabs/compatibility.php)
 * via FASTPIXEL_UI_Tab::show_view(); $this is the tab controller instance.
 *
 * Emits the standard WordPress Settings API scaffolding for the
 * compatibility settings page: any queued admin notices, the nonce and
 * option-group hidden fields, the compatibility settings sections and
 * a native Save Settings submit button.
 *
 * Expected in scope:
 *   $this - FASTPIXEL_Tab_Compatibility instance.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit; 
// show error/update messages
settings_errors('fastpixel_messages');
settings_fields(FASTPIXEL_TEXTDOMAIN);
do_settings_sections(FASTPIXEL_TEXTDOMAIN . '-compatibility');
submit_button(esc_html__('Save Settings', 'fastpixel-website-accelerator'), 'primary', 'settings-submit');
