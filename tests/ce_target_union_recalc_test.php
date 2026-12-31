<?php

declare(strict_types=1);

/**
 * Target Risk — current∪planned union + cache coherence regression.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_target_union_recalc_test.php
 */

require_once dirname(__DIR__) . '/includes/config.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/ce_pipeline.php';
require_once dirname(__DIR__) . '/includes/ce_risk_scoring.php';
require_once dirname(__DIR__) . '/includes/ce_event_state_cache.php';
require_once dirname(__DIR__) . '/includes/ce_event_handlers.php';
require_once dirname(__DIR__) . '/includes/ce_incremental_state_update.php';

function tu_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

function tu_near(float $expected, float $actual, string $label, float $eps = 1e-4): void
{
    tu_assert(abs($expected - $actual) <= $eps, $label . " (expected {$expected}, got {$actual})");
}

// 1) Union aggregation: current 50% + planned 30% => 65%
$current = [
    ['control_id' => 100, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.5],
];
$planned = [
    ['control_id' => 200, 'effectiveness_likelihood' => 0.3, 'effectiveness_impact' => 0.3],
];
$stages = compute_ce_pipeline_stages($current, $planned);
tu_near(0.5, (float) $stages['CE_L_current'], 'current CE unchanged at 50%');
tu_near(0.65, (float) $stages['CE_L_target'], 'target CE union current+planned');
tu_assert(!empty($stages['meta']['target_future_state']), 'target_future_state flag set');

// 2) Remove last planned => target mirrors current
$empty_planned = compute_ce_pipeline_stages($current, []);
tu_near((float) $empty_planned['CE_L_current'], (float) $empty_planned['CE_L_target'], 'no planned mirrors current CE');
tu_assert(!empty($empty_planned['meta']['planned_empty_mirrors_current']), 'mirror flag when planned empty');

// 3) Target score from inherent L0/I0 (independent mode, not stacked on current L/I)
$target_leg = ce_build_target_leg_independent(5, 5, 0.65, 0.65, true);
tu_near(1.75, (float) ($target_leg['continuous_L'] ?? 0), 'continuous L = 5*(1-0.65)');
tu_assert((int) ($target_leg['L'] ?? 0) === 2, 'snap L to 2');
tu_assert((int) ($target_leg['score'] ?? 0) === 4, 'target score L*I = 4');

$current_leg = ce_build_leg(5, 5, 0.5, 0.5, true);
tu_assert((int) ($current_leg['score'] ?? 0) === 9, 'current score stays 9 with 50% CE');
tu_assert((int) ($current_leg['score'] ?? 0) !== (int) ($target_leg['score'] ?? 0), 'target differs from current');

// 4) Incremental hazard: product-add on synced union must NOT be SSOT (documents fixed bug)
$double = ce_apply_control_delta_event([
    'type' => 'ce.control.created',
    'axis' => 'both',
    'status' => 'planned',
    'ce_l' => 0.3,
    'ce_i' => 0.3,
], ['ce_current_l' => 0.5, 'ce_current_i' => 0.5, 'ce_target_l' => 0.65, 'ce_target_i' => 0.65]);
tu_near(0.755, (float) $double['ce_target_l'], 'incremental double-count hazard is 0.755');

// 5) Merge semantics: planned overrides same control_id in union
$overlap_current = [
    ['control_id' => 300, 'effectiveness_likelihood' => 0.4, 'effectiveness_impact' => 0.4],
];
$overlap_planned = [
    ['control_id' => 300, 'effectiveness_likelihood' => 0.6, 'effectiveness_impact' => 0.6],
];
$overlap_stages = compute_ce_pipeline_stages($overlap_current, $overlap_planned);
tu_near(0.6, (float) $overlap_stages['CE_L_target'], 'planned row wins over current for same control_id');

fwrite(STDOUT, "\nAll ce_target_union_recalc_test checks passed.\n");
