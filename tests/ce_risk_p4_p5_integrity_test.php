<?php

declare(strict_types=1);

/**
 * P4/P5 — target integrity, non-degradation, locked controls, explain narrative.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_risk_p4_p5_integrity_test.php
 */

$root = dirname(__DIR__);
require_once $root . '/includes/functions.php';
require_once $root . '/includes/ce_risk_scoring.php';
require_once $root . '/includes/ce_risk_validation.php';
require_once $root . '/includes/ce_risk_explain.php';
require_once $root . '/includes/ce_risk_controls_engine.php';
require_once $root . '/includes/ce_target_policy.php';
require_once $root . '/includes/ce_pipeline.php';

$failures = 0;

function p4_assert(bool $cond, string $label): void
{
    global $failures;
    if ($cond) {
        echo "PASS: {$label}\n";

        return;
    }
    echo "FAIL: {$label}\n";
    $failures++;
}

ce_target_degradation_test_override(false);
ce_risk_validation_log_test_silent(true);

// P4-A: Floor when target score artificially low without CE improvement
$current = ce_build_leg(5, 5, 0.5, 0.5, true);
$bogus_target = $current;
$bogus_target['CE_total_L'] = 0.5;
$bogus_target['CE_total_I'] = 0.5;
$bogus_target['CE_L'] = 0.5;
$bogus_target['CE_I'] = 0.5;
$bogus_target['score'] = 1;
$bogus_target['score_display'] = 1.0;
$enforced = ce_risk_enforce_target_integrity(5, 5, $current, $bogus_target, 0.5, 0.5, false);
p4_assert(!empty($enforced['enforced']), 'P4-A integrity enforced on bogus lower target');
p4_assert((float) $enforced['target']['score'] >= (float) $current['score'] - 1e-9, 'P4-A floored target >= current score');

// P4-B: Valid improvement passes through
$improved = ce_build_leg(5, 5, 0.7, 0.7, true);
$ok = ce_risk_enforce_target_integrity(5, 5, $current, $improved, 0.5, 0.5, false);
p4_assert(empty($ok['enforced']), 'P4-B valid improvement not enforced');
p4_assert((float) $ok['target']['score'] < (float) $current['score'], 'P4-B improved target score lower');

// P4-C: P6.2b — overlapping target rows excluded; current baseline unchanged
$cur_rows = [['id' => 1, 'control_id' => 10, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.5]];
$weak_plan = [['control_id' => 10, 'effectiveness_likelihood' => 0.3, 'effectiveness_impact' => 0.3]];
$merged_locked = ce_p5_merge_target_controls($cur_rows, $weak_plan, true);
p4_assert(count($merged_locked) === 1, 'P4-C overlap excluded keeps current row only');
p4_assert((float) $merged_locked[0]['effectiveness_likelihood'] >= 0.5 - 1e-9, 'P4-C current CE unchanged');

// P4-E: target-only additional control; Target CE = future posture (current∪planned).
$extra_plan = [['control_id' => 11, 'effectiveness_likelihood' => 0.7, 'effectiveness_impact' => 0.7]];
$merged_nd = ce_p5_merge_target_controls($cur_rows, $extra_plan, false, false);
p4_assert(count($merged_nd) === 2, 'P4-E current + target-only rows');
p4_assert((float) $merged_nd[0]['effectiveness_likelihood'] >= 0.5 - 1e-9, 'P4-E current CE unchanged');
// Future posture: 1-(1-0.5)*(1-0.7)=0.85
$pipe_nd = compute_ce_pipeline_stages($cur_rows, $extra_plan);
$cur_leg = ce_build_leg(5, 5, 0.5, 0.5, true);
$tgt_leg = ce_build_leg(5, 5, (float) $pipe_nd['CE_L_target'], (float) $pipe_nd['CE_I_target'], true);
p4_assert(abs((float) $pipe_nd['CE_L_target'] - 0.85) < 1e-9, 'P4-E target CE from current∪planned');
p4_assert((float) $tgt_leg['score'] < (float) $cur_leg['score'], 'P4-E stronger future-state Target improves score');
$union_dead = false;
try {
    ce_p5_build_target_leg_union(5, 5, $cur_rows, $extra_plan, false, false);
} catch (LogicException $e) {
    $union_dead = true;
}
p4_assert($union_dead, 'P4-E legacy union target leg permanently rejected');

// P4-D: P6.2b — duplicate target control_id ignored (no double counting)
$dup = ce_p5_merge_target_controls(
    [['id' => 269, 'control_id' => 39, 'effectiveness_likelihood' => 0.5]],
    [['control_id' => 39, 'effectiveness_likelihood' => 0.9]],
    false
);
p4_assert(count($dup) === 1, 'P4-D overlap excluded single current row');
p4_assert(abs(ce_p5_aggregate_ce($dup, 'likelihood') - 0.5) < 0.001, 'P4-D current CE unchanged');

// P5-A: Explain narrative mentions non-improvement
$scores_stub = [
    'inherent' => ['L' => 5, 'I' => 5, 'score' => 25],
    'current' => ['L' => 3, 'I' => 3, 'score' => 9, 'CE_L' => 0.5, 'CE_I' => 0.5],
    'target' => ['L' => 3, 'I' => 3, 'score' => 9, 'CE_total_L' => 0.5, 'CE_total_I' => 0.5],
    'audit' => ['CE_current_L' => 0.5, 'CE_current_I' => 0.5, 'CE_target_L' => 0.5, 'CE_target_I' => 0.5, 'CE_incremental_L' => 0.0, 'CE_incremental_I' => 0.0],
    'explain' => ce_build_risk_calculation_explain([
        'inherent' => ['L' => 5, 'I' => 5, 'score' => 25],
        'current' => ['L' => 3, 'I' => 3, 'score' => 9],
        'target' => ['L' => 3, 'I' => 3, 'score' => 9, 'CE_total_L' => 0.5, 'CE_total_I' => 0.5, 'CE_incremental_L' => 0.0, 'CE_incremental_I' => 0.0],
        'audit' => ['CE_current_L' => 0.5, 'CE_current_I' => 0.5, 'CE_incremental_L' => 0.0, 'CE_incremental_I' => 0.0, 'CE_target_L' => 0.5, 'CE_target_I' => 0.5],
    ]),
    'appetite' => ['within_appetite' => true, 'gap' => -2],
];
$narr = ce_risk_build_explain_narrative($scores_stub);
p4_assert(str_contains((string) ($narr['narrative'] ?? ''), 'No valid improvement'), 'P5-A narrative notes no improvement');
p4_assert(str_contains((string) ($narr['narrative'] ?? ''), 'Within appetite'), 'P5-A appetite in narrative');

ce_target_degradation_test_override(null);
ce_risk_validation_log_test_silent(null);

echo $failures === 0 ? "\nAll P4/P5 integrity tests passed.\n" : "\n{$failures} test(s) failed.\n";
exit($failures > 0 ? 1 : 0);
