<?php 
/**
 * Cache Status tab view (settings page fragment).
 *
 * Rendered by FASTPIXEL_Tab_Cache_Status (inc/backend/controllers/tabs/cache-status.php)
 * via FASTPIXEL_UI_Tab::show_view(), which includes this file inside the
 * tab object; $this refers to the tab controller instance.
 *
 * Delegates every byte of markup to the controller's get_view_html()
 * method, which already returns pre-escaped HTML for the cache-status
 * dashboard (posts table, purge/warm actions and cache stats).
 *
 * Expected in scope:
 *   $this - FASTPIXEL_Tab_Cache_Status providing get_view_html().
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;
echo $this->get_view_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
