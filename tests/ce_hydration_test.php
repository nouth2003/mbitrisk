<?php

declare(strict_types=1);

/**
 * P6.4b — hydration tests.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_hydration_test.php
 */

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/ce_hydration.php';
require_once dirname(__DIR__) . '/includes/ce_compute_deferral.php';

function ch_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

$GLOBALS['ce_hydration_force'] = true;
$GLOBALS['ce_light_render'] = false;

ch_assert(ce_hydration_enabled(), 'hydration enabled with force');
ch_assert(!ce_hydration_should_skip_preload(), 'preload not skipped when light render off');

$GLOBALS['ce_light_render'] = true;
ch_assert(ce_light_render_is_active(), 'light render active');
ch_assert(ce_hydration_should_skip_preload(), 'preload skipped in light render');

ce_hydration_maybe_enable_light_render(2905, 'details', 'edittargetrisk');
ch_assert(ce_light_render_is_active(), 'light render enabled for edit target');

ce_hydration_maybe_enable_light_render(2905, 'overview', '');
ch_assert(!ce_light_render_is_active(), 'light render not enabled for overview template');

$GLOBALS['ce_light_render'] = true;
ce_active_tab_set('details', '');
ce_render_context_push('mitigation');
ch_assert(ce_hydration_should_defer_section('summary'), 'defer mitigation summary during light render');
ch_assert(ce_hydration_should_defer_section('controls'), 'defer mitigation controls during light render');
ch_assert(!ce_hydration_should_defer_section('summary', 'edit'), 'do not defer summary in edit mode');
ch_assert(!ce_hydration_should_defer_section('controls', 'edit'), 'do not defer controls in edit mode');
ch_assert(ce_hydration_should_defer_section('intelligence', 'edit'), 'defer intelligence in edit mode');
ch_assert(ce_hydration_should_defer_section('intelligence', 'view'), 'defer intelligence in view mode during light render');
$GLOBALS['ce_light_render'] = false;
ch_assert(!ce_hydration_should_defer_section('intelligence', 'view'), 'no intelligence defer without light render');
$GLOBALS['ce_light_render'] = true;
ce_render_context_pop();

ce_active_tab_set('details', 'editdetail');
ce_render_context_push('target_risk');
ch_assert(ce_hydration_should_defer_section('summary'), 'defer target_risk summary when editing details');
ch_assert(ce_hydration_should_defer_section('controls'), 'defer target_risk controls when editing details');
ce_render_context_pop();

ce_active_tab_set('target_risk', 'edittargetrisk');
ce_render_context_push('target_risk');
ch_assert(!ce_hydration_should_defer_section('summary', 'edit'), 'do not defer active target_risk summary in edit mode');
ce_render_context_pop();

ce_render_context_push('details');
ch_assert(!ce_hydration_should_defer_section('summary'), 'do not defer details summary');
ce_render_context_pop();

$merged = ce_hydration_merge_profiler_report(['warnings' => []]);
ch_assert(isset($merged['hydration']), 'profiler merge adds hydration stats');

ch_assert(function_exists('api_ce_hydrate_risk_scores'), 'hydrate scores API exists');
ch_assert(function_exists('api_ce_hydrate_panel'), 'hydrate panel API exists');
ch_assert(function_exists('simplerisk_reload_language'), 'session language reload helper exists');
ch_assert(function_exists('ce_hydration_mitigation_after_risk_flow_card_callback'), 'mitigation after-card callback exists');
$cb = ce_hydration_mitigation_after_risk_flow_card_callback(2905, 'view', []);
ch_assert(is_callable($cb), 'mitigation after-card callback is callable');

fwrite(STDOUT, "All CE hydration tests passed.\n");
