<?php

declare(strict_types=1);

/**
 * P6.5 — incremental scoring engine tests.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_incremental_scoring_test.php
 */

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/ce_incremental_compute.php';
require_once dirname(__DIR__) . '/includes/ce_incremental_scoring.php';

function cis_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

$GLOBALS['ce_incremental_scoring_force'] = true;
ce_incremental_scoring_stats_reset();

cis_assert(ce_incremental_scoring_enabled(), 'incremental scoring enabled with force');
cis_assert(function_exists('ce_incremental_detect_delta'), 'ce_incremental_detect_delta exists');
cis_assert(function_exists('api_ce_update_score'), 'api_ce_update_score exists');

$prev = [
    'risk_id' => 1,
    'ce_status' => 'current',
    'controls' => [[
        'control_id' => 10,
        'ce_l' => 50.0,
        'ce_i' => 40.0,
        'eff_l' => 30.0,
        'eff_i' => 20.0,
        'de_l' => 60.0,
        'de_i' => 50.0,
    ]],
];

$new_l = $prev;
$new_l['controls'][0]['ce_l'] = 55.0;
$delta_l = ce_incremental_detect_delta($prev, $new_l);
cis_assert(!empty($delta_l['likelihood_changed']), 'CE likelihood change detected');
cis_assert(empty($delta_l['impact_changed']), 'CE likelihood-only does not flag impact');
cis_assert(empty($delta_l['controls_changed']), 'CE likelihood-only does not flag controls');

$new_i = $prev;
$new_i['controls'][0]['ce_i'] = 45.0;
$delta_i = ce_incremental_detect_delta($prev, $new_i);
cis_assert(empty($delta_i['likelihood_changed']), 'CE impact-only does not flag likelihood');
cis_assert(!empty($delta_i['impact_changed']), 'CE impact change detected');

$new_ctrl = $prev;
$new_ctrl['controls'][] = [
    'control_id' => 11,
    'ce_l' => 10.0,
    'ce_i' => 10.0,
    'eff_l' => 5.0,
    'eff_i' => 5.0,
    'de_l' => 20.0,
    'de_i' => 20.0,
];
$delta_ctrl = ce_incremental_detect_delta($prev, $new_ctrl);
cis_assert(!empty($delta_ctrl['controls_changed']), 'control add detected');
cis_assert(!empty($delta_ctrl['likelihood_changed']), 'control add flags likelihood');
cis_assert(!empty($delta_ctrl['impact_changed']), 'control add flags impact');

$delta_noop = ce_incremental_detect_delta($prev, $prev);
cis_assert(ce_incremental_is_noop($delta_noop), 'identical state is noop');

$merged = ce_incremental_scoring_merge_profiler_report(['warnings' => []]);
cis_assert(isset($merged['incremental_scoring']), 'profiler merge adds incremental_scoring stats');

$test_risk_id = 2905;
$internal = get_internal_risk_id($test_risk_id);
if ($internal > 0) {
    ce_incremental_scoring_stats_reset();
    ce_score_cache_invalidate($test_risk_id);

    $bootstrap = ce_incremental_scoring_bootstrap_state($test_risk_id, 'current');
    cis_assert(!empty($bootstrap['controls']), 'bootstrap state loads controls for risk 2905');

    $baseline = ce_incremental_scoring_update($test_risk_id, [
        'ce_status' => 'current',
        'changes' => ['controls' => $bootstrap['controls']],
    ]);
    cis_assert(!empty($baseline['ok']), 'initial update-score succeeds');
    cis_assert(isset($baseline['summary']) || isset($baseline['delta']), 'initial update returns score payload');

    unset($GLOBALS['ce_incremental_scoring_last_ms'][$test_risk_id . ':current']);
    usleep(60000);

    $noop = ce_incremental_scoring_update($test_risk_id, [
        'ce_status' => 'current',
        'changes' => ['controls' => $bootstrap['controls']],
    ]);
    cis_assert(!empty($noop['ok']), 'repeat identical state succeeds');
    cis_assert(!empty($noop['noop']), 'repeat identical state is noop cache hit');

    $first_cid = (int) ($bootstrap['controls'][0]['control_id'] ?? 0);
    if ($first_cid > 0) {
        $row = $bootstrap['controls'][0];
        $changed_l = $bootstrap['controls'];
        $changed_l[0]['ce_l'] = (float) $row['ce_l'] + 1.0;

        $delta_l_only = ce_incremental_scoring_update($test_risk_id, [
            'ce_status' => 'current',
            'changes' => ['controls' => $changed_l],
        ]);
        cis_assert(!empty($delta_l_only['ok']), 'likelihood-only update succeeds');
        cis_assert(!empty($delta_l_only['selective']) || !empty($delta_l_only['delta']), 'likelihood-only returns selective or delta payload');

        $full = ce_compute_delta($test_risk_id, [
            'ce_status' => 'current',
            'controls' => [[
                'control_id' => $first_cid,
                'ce_l' => (float) $changed_l[0]['ce_l'],
                'ce_i' => (float) $row['ce_i'],
                'eff_l' => (float) $row['eff_l'],
                'eff_i' => (float) $row['eff_i'],
            ]],
        ]);
        cis_assert(!empty($full['ok']), 'full delta compute reference succeeds');
        if (!empty($delta_l_only['delta']['risk_score']) && !empty($full['delta']['risk_score'])) {
            cis_assert(
                abs((float) $delta_l_only['delta']['risk_score'] - (float) $full['delta']['risk_score']) < 0.01,
                'likelihood-only score matches full compute'
            );
        }
    }

    unset($GLOBALS['ce_incremental_scoring_last_ms'][$test_risk_id . ':current']);
    usleep(60000);

    $GLOBALS['ce_incremental_scoring_last_ms'][$test_risk_id . ':current'] = microtime(true) * 1000.0;
    $cascade = ce_incremental_scoring_update($test_risk_id, [
        'ce_status' => 'current',
        'changes' => ['controls' => $bootstrap['controls']],
    ]);
    cis_assert(!empty($cascade['ok']), 'rapid update succeeds');
    cis_assert(!empty($cascade['cascade_skip']), 'rapid update (<50ms) cascade skip');
}

fwrite(STDOUT, "All ce_incremental_scoring tests passed.\n");
