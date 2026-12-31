<?php

declare(strict_types=1);

/**
 * Phase 4 — Unified CE pipeline contracts (updated for Hardening lock).
 */

$root = dirname(__DIR__);
require_once $root . '/includes/ce_pipeline.php';
require_once $root . '/includes/ce_compute_ce.php';
require_once $root . '/includes/ce_risk_scoring_v2.php';

$failures = 0;

function p4_assert(bool $ok, string $msg): void
{
    global $failures;
    if ($ok) {
        echo "PASS {$msg}\n";

        return;
    }
    $failures++;
    echo "FAIL {$msg}\n";
}

function p4_near(float $expected, float $actual, string $msg, float $eps = 1e-6): void
{
    p4_assert(abs($expected - $actual) <= $eps, $msg . " (expected {$expected}, got {$actual})");
}

$controls = [
    ['control_id' => 1, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.4, 'de_l' => 0.99, 'de_i' => 0.99],
    ['control_id' => 2, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.0, 'ce_design_percent' => 100],
];

$pipe = compute_ce_pipeline(['controls' => $controls, 'stage' => 'current', 'dimension' => 'both']);
$via_compute_l = (float) ce_compute_ce($controls, 'likelihood', ['mode' => CE_COMPUTE_MODE_PRODUCT]);
$via_compute_i = (float) ce_compute_ce($controls, 'impact', ['mode' => CE_COMPUTE_MODE_PRODUCT]);
$via_v2_l = v2_aggregate_ce($controls, 'likelihood');
$via_v2_i = v2_aggregate_ce($controls, 'impact');
p4_near((float) $pipe['CE_L'], $via_compute_l, 'P4-01 entrypoints CE_L match (pipeline vs ce_compute_ce)');
p4_near((float) $pipe['CE_I'], $via_compute_i, 'P4-01 entrypoints CE_I match (pipeline vs ce_compute_ce)');
p4_near((float) $pipe['CE_L'], $via_v2_l, 'P4-01 entrypoints CE_L match (pipeline vs v2_aggregate_ce)');
p4_near((float) $pipe['CE_I'], $via_v2_i, 'P4-01 entrypoints CE_I match (pipeline vs v2_aggregate_ce)');
p4_assert(($pipe['meta']['aggregation_method'] ?? '') === CE_PIPELINE_AGGREGATION, 'P4-01 aggregation_method');
p4_assert(($pipe['meta']['ce_pipeline_version'] ?? '') === CE_PIPELINE_VERSION, 'P4-01 version tag');
p4_near(0.75, (float) $pipe['CE_L'], 'P4-01b CE_L product');
p4_near(0.4, (float) $pipe['CE_I'], 'P4-01b CE_I product');

$current_only = [
    ['control_id' => 1, 'effectiveness_likelihood' => 0.2, 'effectiveness_impact' => 0.2],
];
$planned_only = [
    ['control_id' => 9, 'effectiveness_likelihood' => 0.8, 'effectiveness_impact' => 0.8],
];
$stages = compute_ce_pipeline_stages($current_only, $planned_only);
p4_near(0.2, (float) $stages['CE_L_current'], 'P4-02 current CE_L independent');
// Future posture: current∪planned → 1-(1-0.2)*(1-0.8)=0.84
p4_near(0.84, (float) $stages['CE_L_target'], 'P4-02 target CE_L future-state union');
p4_assert((float) $stages['CE_L_current'] !== (float) $stages['CE_L_target'], 'P4-02 stages diverge');
p4_assert(!empty($stages['meta']['target_future_state']), 'P4-02 future-state flag');

$a = compute_ce_pipeline([
    'controls' => [
        ['control_id' => 1, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.5, 'de_l' => 0.0, 'de_i' => 0.0],
    ],
    'stage' => 'target',
]);
$b = compute_ce_pipeline([
    'controls' => [
        ['control_id' => 1, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.5, 'de_l' => 1.0, 'de_i' => 1.0],
    ],
    'stage' => 'target',
]);
p4_near((float) $a['CE_L'], (float) $b['CE_L'], 'P4-03 DE ignored on CE_L');
p4_near((float) $a['CE_I'], (float) $b['CE_I'], 'P4-03 DE ignored on CE_I');
p4_assert(($a['meta']['uses_de'] ?? true) === false, 'P4-03 meta.uses_de=false');

$sim = compute_ce_pipeline_simulation($planned_only);
$tgt = compute_ce_pipeline_target($planned_only);
p4_near((float) $tgt['CE_L'], (float) $sim['CE_L'], 'P4-04 simulation CE_L = target CE_L');
p4_near((float) $tgt['CE_I'], (float) $sim['CE_I'], 'P4-04 simulation CE_I = target CE_I');
p4_assert(isset($sim['explanation']) && is_array($sim['explanation']), 'P4-04 explanation present');

p4_assert($pipe['explanation'] !== [], 'P4-05 explanation non-empty');
p4_assert(isset($pipe['explanation'][0]['contribution']), 'P4-05 contribution field');
p4_assert(isset($pipe['explanation'][0]['rank']), 'P4-05 rank field');
p4_assert((int) $pipe['explanation'][0]['rank'] === 1, 'P4-05 top rank is 1');
p4_assert(isset($stages['target']['explanation'][0]['delta_contribution']), 'P4-05 delta_contribution');
p4_assert(isset($stages['target']['explanation'][0]['reason_code']), 'P4-05 reason_code');

$threw = false;
try {
    ce_compute_ce($controls, 'likelihood', ['mode' => CE_COMPUTE_MODE_UNION]);
} catch (LogicException $e) {
    $threw = true;
}
p4_assert($threw, 'P4-06 union mode always throws');

$threw2 = false;
try {
    ce_compute_ce_layered_total($controls, $controls, 'likelihood', 0.5, false);
} catch (LogicException $e) {
    $threw2 = true;
}
p4_assert($threw2, 'P4-06 layered_total throws under Phase 4 lock');

$mirror = compute_ce_pipeline_stages($current_only, []);
p4_near((float) $mirror['CE_L_current'], (float) $mirror['CE_L_target'], 'P4-07 empty planned mirrors CE_L');
p4_assert(!empty($mirror['meta']['planned_empty_mirrors_current']), 'P4-07 mirror flag');

echo $failures === 0 ? "\nAll Phase 4 CE pipeline tests passed.\n" : "\n{$failures} Phase 4 test(s) failed.\n";
exit($failures === 0 ? 0 : 1);
