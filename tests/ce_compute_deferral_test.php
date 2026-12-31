<?php

declare(strict_types=1);

/**
 * P6.4 — compute deferral tests.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_compute_deferral_test.php
 */

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/ce_compute_deferral.php';

function cd_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

$GLOBALS['ce_compute_deferral_force'] = true;
ce_deferral_reset();

cd_assert(ce_active_tab_from_request('edittargetrisk', 'details') === 'target_risk', 'edittargetrisk maps to target_risk');
cd_assert(ce_active_tab_from_request('editmitigation', 'details') === 'mitigation', 'editmitigation maps to mitigation');
cd_assert(ce_active_tab_from_request('', 'score-overview') === 'scoring', 'score-overview maps to scoring');

ce_compute_deferral_bootstrap('edittargetrisk', 'details');
cd_assert(ce_is_tab_active('target_risk'), 'bootstrap sets active tab');

ce_render_context_push('mitigation');
cd_assert(ce_should_defer_risk_scores(), 'defer risk scores on inactive mitigation pane');
ce_render_context_pop();

ce_render_context_push('target_risk');
cd_assert(!ce_should_defer_risk_scores(), 'compute risk scores on active target pane');
cd_assert(!ce_should_defer_hybrid_scoring(), 'compute hybrid on active target pane');
cd_assert(!ce_should_defer_control_compute(), 'compute control percent on active target pane');
ce_render_context_pop();

ce_render_context_push('details');
cd_assert(ce_should_defer_risk_scores(), 'defer risk scores on details when target active');
cd_assert(ce_should_defer_control_compute(), 'defer control percent on details pane');
ce_render_context_pop();

$merged = ce_deferral_merge_profiler_report(['warnings' => []]);
cd_assert(isset($merged['deferred']['active_tab']), 'profiler merge adds deferred stats');

cd_assert(ce_render_context() === null, 'empty render stack');

fwrite(STDOUT, "All CE compute deferral tests passed.\n");
