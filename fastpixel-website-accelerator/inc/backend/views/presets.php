<?php
/**
 * Presets tab view (settings page fragment).
 *
 * Rendered by FASTPIXEL_Tab_Presets
 * (inc/backend/controllers/tabs/presets.php) via
 * FASTPIXEL_UI_Tab::show_view(); $this is the tab controller instance.
 *
 * Renders three static preset cards (Safe / Balanced / Fast) that
 * describe the bundled optimisation profiles. Each card exposes an
 * "Apply Preset" button tagged with a data-preset attribute; the
 * matching front-end JS handler POSTs the selected preset to the
 * server and swaps the button label to "Active" for whichever preset
 * the site is currently on.
 *
 * Expected in scope:
 *   $this - FASTPIXEL_Tab_Presets instance.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit; ?>
<p class="fastpixel-tab-description"><?php esc_html_e('Choose from three presets to optimize your website’s speed. The Fast option applies more advanced optimizations and may require additional testing on some site configurations.', 'fastpixel-website-accelerator'); ?></p>
<div class="fastpixel-presets-container">
    <div class="fastpixel-presets-box safe">
        <div class="box-title"><?php esc_html_e('Safe', 'fastpixel-website-accelerator'); ?><span><?php esc_html_e('(Active)', 'fastpixel-website-accelerator'); ?></span></div>
        <ul class="options-list">
            <li><?php esc_html_e('Optimized HTML & CSS', 'fastpixel-website-accelerator'); ?></li>
            <li><?php esc_html_e('CDN delivery', 'fastpixel-website-accelerator'); ?></li>
            <li><?php esc_html_e('DNS prefetching and preloading', 'fastpixel-website-accelerator'); ?></li>
            <li><?php esc_html_e('No JavaScript optimization is performed, the scripts run exactly as on the original page', 'fastpixel-website-accelerator'); ?></li>
            <li><?php esc_html_e('Lossless image SmartCompression with lazyloading: the resulting image is pixel-identical with the original image', 'fastpixel-website-accelerator'); ?></li>
            <li><?php esc_html_e('Font Optimization with safe fallback to original fonts', 'fastpixel-website-accelerator'); ?></li>
            <li><?php esc_html_e('Speculation Rules Disabled', 'fastpixel-website-accelerator'); ?></li>
        </ul>
        <button class="btn apply-preset" data-preset="safe"><span class="apply"><?php esc_html_e('Apply Preset', 'fastpixel-website-accelerator'); ?></span><span class="active"><?php esc_html_e('Active', 'fastpixel-website-accelerator'); ?></span></button>
    </div>
    <div class="fastpixel-presets-box basic">
        <div class="box-title"><?php esc_html_e('Balanced', 'fastpixel-website-accelerator'); ?><span><?php esc_html_e('(Active)', 'fastpixel-website-accelerator'); ?></span></div>
        <ul class="options-list">
            <li><?php esc_html_e('Optimized HTML & CSS', 'fastpixel-website-accelerator'); ?></li>
            <li><?php esc_html_e('CDN delivery', 'fastpixel-website-accelerator'); ?></li>
            <li><?php esc_html_e('DNS prefetching and preloading', 'fastpixel-website-accelerator'); ?></li>
            <li><?php esc_html_e('All scripts are optimized and run as on the original page', 'fastpixel-website-accelerator'); ?></li>
            <li><?php esc_html_e('Glossy image SmartCompression with lazyloading: creates images that are almost pixel-perfect identical with the originals', 'fastpixel-website-accelerator'); ?></li>
            <li><?php esc_html_e('Font Optimization with safe fallback to original fonts', 'fastpixel-website-accelerator'); ?></li>
            <li><?php esc_html_e('Moderate Speculation Rules', 'fastpixel-website-accelerator'); ?></li>
        </ul>
        <button class="btn apply-preset" data-preset="basic"><span class="apply"><?php esc_html_e('Apply Preset', 'fastpixel-website-accelerator'); ?></span><span class="active"><?php esc_html_e('Active', 'fastpixel-website-accelerator'); ?></span></button>
    </div>
    <div class="fastpixel-presets-box fast">
        <div class="box-title"><?php esc_html_e('Fast', 'fastpixel-website-accelerator'); ?><span><?php esc_html_e('(Active)', 'fastpixel-website-accelerator'); ?></span></div>
        <ul class="options-list">
            <li><?php esc_html_e('Optimized HTML & CSS', 'fastpixel-website-accelerator'); ?></li>
            <li><?php esc_html_e('CDN delivery', 'fastpixel-website-accelerator'); ?></li>
            <li><?php esc_html_e('DNS prefetching and preloading', 'fastpixel-website-accelerator'); ?></li>
            <li><?php esc_html_e('All scripts are optimized and delayed, except necessary scripts like GDPR', 'fastpixel-website-accelerator'); ?></li>
            <li><?php esc_html_e('Lossy image SmartCompression with lazyloading and adaptive resizing: offers the best compression rate', 'fastpixel-website-accelerator'); ?></li>
            <li><?php esc_html_e('Images cropped to reduce size and fit better', 'fastpixel-website-accelerator'); ?></li>
            <li><?php esc_html_e('Strong Font Optimization', 'fastpixel-website-accelerator'); ?></li>
            <li><?php esc_html_e('Eager Speculation Rules', 'fastpixel-website-accelerator'); ?></li>
        </ul>
        <button class="btn apply-preset" data-preset="fast"><span class="apply"><?php esc_html_e('Apply Preset', 'fastpixel-website-accelerator'); ?></span><span class="active"><?php esc_html_e('Active', 'fastpixel-website-accelerator'); ?></span></button>
    </div>
</div>
