<?php

declare(strict_types=1);

/**
 * P6.5 — incremental delta compute tests.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_incremental_compute_test.php
 */

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/ce_incremental_compute.php';
require_once dirname(__DIR__) . '/includes/ce_risk_scoring.php';

function cic_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

$GLOBALS['ce_incremental_compute_force'] = true;
ce_incremental_stats_reset();

cic_assert(ce_incremental_compute_enabled(), 'incremental compute enabled with force');
cic_assert(function_exists('ce_compute_delta'), 'ce_compute_delta exists');
cic_assert(function_exists('api_ce_delta_compute'), 'api_ce_delta_compute exists');

$affected_l = ce_incremental_detect_affected_dimensions(['ce_likelihood' => 50]);
cic_assert($affected_l === ['likelihood'], 'CE likelihood only affects likelihood');

$affected_i = ce_incremental_detect_affected_dimensions(['ce_impact' => 30]);
cic_assert($affected_i === ['impact'], 'CE impact only affects impact');

$affected_ctrl = ce_incremental_detect_affected_dimensions(['control_ids_added' => [12]]);
cic_assert($affected_ctrl === ['likelihood', 'impact'], 'control add affects both axes');

$merged = ce_incremental_merge_profiler_report(['warnings' => []]);
cic_assert(isset($merged['incremental_compute']), 'profiler merge adds incremental stats');

$test_risk_id = 2905;
$internal = get_internal_risk_id($test_risk_id);
if ($internal > 0) {
    ce_incremental_stats_reset();
    $baseline = ce_compute_delta($test_risk_id, ['ce_status' => 'current']);
    cic_assert(!empty($baseline['ok']), 'baseline delta compute succeeds for risk 2905');
    cic_assert(isset($baseline['delta']['likelihood']), 'baseline returns likelihood');
    cic_assert(isset($baseline['delta']['risk_score']), 'baseline returns risk_score');

    $compare = ce_incremental_compare_with_full($test_risk_id, ['ce_status' => 'current']);
    cic_assert(!empty($compare['match']), 'empty changes match full compute');

    $state = ce_get_cached_risk_state($test_risk_id);
    cic_assert(is_array($state) && !empty($state['controls']), 'cached risk state loads controls');

    $first_cid = 0;
    foreach ($state['controls']['current'] as $cid => $row) {
        $first_cid = (int) $cid;
        break;
    }
    if ($first_cid > 0) {
        $row = $state['controls']['current'][$first_cid];
        $eff_l = (float) ($row['effectiveness_likelihood'] ?? 0);
        $eff_i = (float) ($row['effectiveness_impact'] ?? 0);
        $unchanged = ce_compute_delta($test_risk_id, [
            'ce_status' => 'current',
            'controls' => [[
                'control_id' => $first_cid,
                'eff_l' => $eff_l,
                'eff_i' => $eff_i,
            ]],
        ]);
        cic_assert(!empty($unchanged['ok']), 'single control unchanged delta succeeds');
        $cmp2 = ce_incremental_compare_with_full($test_risk_id, [
            'ce_status' => 'current',
            'controls' => [[
                'control_id' => $first_cid,
                'eff_l' => $eff_l,
                'eff_i' => $eff_i,
            ]],
        ]);
        cic_assert(!empty($cmp2['match']), 'unchanged control row matches full compute');
    }

    $stats = ce_incremental_stats();
    cic_assert(($stats['delta_compute_calls'] ?? 0) >= 1, 'profiler records delta_compute_calls');
} else {
    fwrite(STDOUT, "SKIP: risk 2905 not available in this environment\n");
}

fwrite(STDOUT, "All CE incremental compute tests passed.\n");
