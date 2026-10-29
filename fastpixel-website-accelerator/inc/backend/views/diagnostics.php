<?php
/**
 * Diagnostics tab view (settings page fragment).
 *
 * Rendered by FASTPIXEL_Tab_Diag (inc/backend/controllers/tabs/diagnostics.php)
 * via FASTPIXEL_UI_Tab::show_view(); $this is the tab controller
 * instance, and $this->diag is the FASTPIXEL_Diag singleton exposing
 * get_tests_results().
 *
 * Iterates FASTPIXEL_Diag::get_tests_results() to render one row (or
 * one grouped sub-table for array-style tests) per registered
 * diagnostic; the row is styled passed/failed based on the test result.
 * A last row shows the cache hit ratio from FASTPIXEL_Stats::get_stats().
 * A second table lists plugins detected by
 * FASTPIXEL_Auto_Exclusions::get_active_integrations() so the site
 * owner can see which special integrations are currently applied.
 *
 * Expected in scope:
 *   $this       - FASTPIXEL_Tab_Diag instance.
 *   $this->diag - FASTPIXEL_Diag singleton with get_tests_results().
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;
$allowed_tags = [
    'a' => [
        'href' => [], 
        'class' => [], 
        'data-plugin-file' => [], 
        'data-plugin-id' => []
    ],
    'b' => [], 
    'br' => [], 
    'strong' => [
        'class' => []
    ], 
    'span' => [
        'class' => []
    ], 
    'div' => [
        'id' => []
    ]
];
$tests_results = $this->diag->get_tests_results();
if (!empty($tests_results) && is_array($tests_results)) : ?>
<div class="fastpixel-diagnostics-container">
    <table class="fastpixel-table wp-list-table widefat fixed striped table-view-list">
        <thead>
            <tr>
                <th><?php esc_html_e('Verified', 'fastpixel-website-accelerator'); ?></th>
                <th><?php esc_html_e('Status', 'fastpixel-website-accelerator'); ?></th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($tests_results as $test_result) :
            if ($test_result['array_result'] && is_array($test_result['display'])) : 
                //need to get column names
                $column_names = $test_result['display']['column_names'];
                $tests = $test_result['display']['rows'];
                $description = $test_result['display']['description'];
                ?>
                <tr><td>
                    <?php echo wp_kses($test_result['name'], $allowed_tags); ?>
                </td><td>
                    <?php if (empty($tests)) : ?> 
                    <strong class="passed"><?php esc_html_e('None', 'fastpixel-website-accelerator'); ?></strong>
                    <?php else: 
                        echo '&nbsp;'; 
                    endif; ?>
                </td></tr>
                <?php if (!empty($tests) && is_array($tests)) : ?>
                    <tr>
                        <td colspan="2">
                            <p>
                            <?php echo !empty($description) ? wp_kses($description, ['p' => [], 'br' => []]) : ''; ?>
                            </p>
                            <table class="wp-list-table widefat fixed striped table-view-list">
                                <thead>
                                    <tr>
                                        <th><?php echo esc_attr($column_names[0]); ?></th>
                                        <th><?php echo esc_attr($column_names[1]); ?></th>
                                    </tr>
                                </thead>
                                <?php foreach ($tests as $key => $pass) : ?>
                                    <tr class="plugin-status-row <?php echo esc_attr($pass['status'] == true ? 'passed' : 'failed'); ?>">
                                        <td><?php echo wp_kses($key, $allowed_tags); ?></td>
                                        <td><?php echo wp_kses($pass['display_status'], $allowed_tags); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </table>
                        </td>
                    </tr>
                <?php endif;
            else : ?>
                <tr class="<?php echo esc_attr($test_result['status'] == true ? 'passed' : 'failed'); ?>">
                    <td><?php echo wp_kses($test_result['name'], $allowed_tags); ?></td>
                    <td>
                    <?php if (is_bool($test_result['display'])) : ?>
                        <strong class="<?php echo esc_attr($test_result['status'] == true ? 'passed' : 'failed'); ?>"><?php echo $test_result['status'] == true ? esc_html__('OK', 'fastpixel-website-accelerator') : esc_html__('FAILED', 'fastpixel-website-accelerator'); ?></strong>
                    <?php else :
                        echo wp_kses($test_result['display'], $allowed_tags);
                    endif; ?>
                    </td>
                </tr>
            <?php endif;
        endforeach;
        $stats = FASTPIXEL_Stats::get_instance()->get_stats(); ?>
            <tr>
                <td><?php esc_html_e('Cache Hit Ratio', 'fastpixel-website-accelerator'); ?></td>
                <td><?php
                    /* translators: 1: hit ratio percentage, 2: cache hits, 3: cache misses, 4: total requests */
                    echo esc_html(sprintf(__('%1$s%% (%2$s hits, %3$s misses, %4$s requests)', 'fastpixel-website-accelerator'), $stats['hit_ratio'], number_format_i18n($stats['hits']), number_format_i18n($stats['misses']), number_format_i18n($stats['total'])));
                ?></td>
            </tr>
        </tbody>
        <tfoot></tfoot>
    </table>
</div>
<?php endif;
$active_integrations = FASTPIXEL_Auto_Exclusions::get_instance()->get_active_integrations();
if (!empty($active_integrations)) : ?>
<div class="fastpixel-diagnostics-container fastpixel-active-integrations">
    <table class="fastpixel-table wp-list-table widefat fixed striped table-view-list">
        <thead>
            <tr>
                <th colspan="2"><?php esc_html_e('Active Integrations', 'fastpixel-website-accelerator'); ?></th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td colspan="2">
                    <p><?php esc_html_e('Plugins that were detected and have special integrations. These integrations may include automatic exclusions or compatibility fixes that are applied automatically to help ensure everything works correctly.', 'fastpixel-website-accelerator'); ?></p>
                </td>
            </tr>
            <?php foreach ($active_integrations as $integration) : ?>
            <tr class="plugin-status-row passed">
                <td><?php echo esc_html($integration); ?></td>
                <td><strong class="passed"><?php esc_html_e('Active', 'fastpixel-website-accelerator'); ?></strong></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
        <tfoot></tfoot>
    </table>
</div>
<?php endif;
