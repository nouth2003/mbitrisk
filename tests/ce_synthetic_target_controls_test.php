<?php

declare(strict_types=1);

/**
 * Phase 5/6 — Synthetic target control math + idempotency contracts (no DB).
 */

$root = dirname(__DIR__);
require_once $root . '/includes/ce_target_li_migration.php';
require_once $root . '/includes/ce_pipeline.php';

const CE_SYNTHETIC_TARGET_EPS = 1e-6;

/**
 * @param array<int, array<string, mixed>> $current_controls
 * @return array{el: float, ei: float}
 */
function st_planned_effectiveness(float $ce_target_l, float $ce_target_i, array $current_controls): array
{
    $surv_l = ce_target_li_axis_survival_product($current_controls, 'likelihood');
    $surv_i = ce_target_li_axis_survival_product($current_controls, 'impact');

    return [
        'el' => ce_target_li_planned_incremental_ce($ce_target_l, $surv_l),
        'ei' => ce_target_li_planned_incremental_ce($ce_target_i, $surv_i),
    ];
}

/**
 * @param array<int, array<string, mixed>> $current_controls
 * @param array<int, array<string, mixed>> $planned_row
 */
function st_validate_pipeline(
    array $current_controls,
    array $planned_row,
    float $expected_l,
    float $expected_i,
    float $tolerance = 0.0001
): bool {
    $stages = compute_ce_pipeline_stages($current_controls, $planned_row);
    $got_l = (float) ($stages['CE_L_target'] ?? 0);
    $got_i = (float) ($stages['CE_I_target'] ?? 0);

    return abs($got_l - $expected_l) <= $tolerance && abs($got_i - $expected_i) <= $tolerance;
}

$failures = 0;

function st_assert(bool $ok, string $msg): void
{
    global $failures;
    if ($ok) {
        echo "PASS {$msg}\n";

        return;
    }
    $failures++;
    echo "FAIL {$msg}\n";
}

function st_near(float $expected, float $actual, string $msg, float $eps = 1e-4): void
{
    st_assert(abs($expected - $actual) <= $eps, $msg . " (expected {$expected}, got {$actual})");
}

$applied = st_planned_effectiveness(0.65, 0.40, []);
st_near(0.65, $applied['el'], 'ST-01 empty current → applied_L = CE_target_L');
st_near(0.40, $applied['ei'], 'ST-01 empty current → applied_I = CE_target_I');

$current = [
    ['control_id' => 10, 'effectiveness_likelihood' => 0.2, 'effectiveness_impact' => 0.3],
];
$applied2 = st_planned_effectiveness(0.65, 0.50, $current);
$planned_probe = [[
    'control_id' => 99,
    'effectiveness_likelihood' => $applied2['el'],
    'effectiveness_impact' => $applied2['ei'],
]];
st_assert(
    st_validate_pipeline($current, $planned_probe, 0.65, 0.50),
    'ST-02 pipeline target CE reproduces stored CE_target with current controls'
);

$stages = compute_ce_pipeline_stages($current, $planned_probe);
st_near(0.65, (float) ($stages['CE_L_target'] ?? 0), 'ST-03 CE_L_target via compute_ce_pipeline_stages');
st_near(0.50, (float) ($stages['CE_I_target'] ?? 0), 'ST-03 CE_I_target via compute_ce_pipeline_stages');

$surv_l = ce_target_li_axis_survival_product($current, 'likelihood');
$merged_ce_l = 1.0 - $surv_l * (1.0 - $applied2['el']);
st_near(0.65, $merged_ce_l, 'ST-04 manual survival product matches CE_target L');

echo $failures === 0 ? "All synthetic target control tests passed.\n" : "{$failures} test(s) failed.\n";
exit($failures === 0 ? 0 : 1);
