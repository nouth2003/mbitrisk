<?php

declare(strict_types=1);

/**
 * P6.3 — Control Contribution Engine tests.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_risk_p63_contributions_test.php
 */

require_once dirname(__DIR__) . '/includes/ce_risk_contributions.php';

$failures = 0;

function p63_assert(bool $cond, string $label): void
{
    global $failures;
    if ($cond) {
        echo "PASS: {$label}\n";

        return;
    }
    echo "FAIL: {$label}\n";
    $failures++;
}

p63_assert(function_exists('ce_simulate_with_contributions'), 'ce_simulate_with_contributions exists');
p63_assert(function_exists('simulate_target_risk'), 'simulate_target_risk exists');

$current = [
    ['control_id' => 101, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.2, 'type' => 'preventive'],
    ['control_id' => 102, 'effectiveness_likelihood' => 0.1, 'effectiveness_impact' => 0.4, 'type' => 'detective'],
];
$planned = [
    ['control_id' => 103, 'effectiveness_likelihood' => 0.2, 'effectiveness_impact' => 0.3, 'type' => 'corrective'],
];

$scores_stub = [
    'inherent' => ['L' => 5, 'I' => 5],
    'audit' => [
        'CE_current_L' => 0.55,
        'CE_current_I' => 0.52,
        'CE_target_L' => 0.7,
        'CE_target_I' => 0.65,
    ],
];

$result = ce_simulate_with_contributions(5, 5, $current, $planned, $scores_stub);
p63_assert(isset($result['contributions']) && $result['contributions'] !== [], 'contributions non-empty');
p63_assert((int) ($result['risk'] ?? 0) >= 1, 'risk score returned');

$neg = false;
foreach ($result['contributions'] as $row) {
    if ((int) ($row['delta_risk'] ?? 0) < 0) {
        $neg = true;
    }
}
p63_assert(!$neg, 'no negative delta_risk');

$sum_current = (int) ($result['validation']['sum_current_delta'] ?? 0);
$expected_cur = (int) ($result['validation']['expected_current_reduction'] ?? 0);
p63_assert(abs($sum_current - $expected_cur) <= 3, 'sum current deltas approximates inherent→current');

$no_improve = ce_simulate_with_contributions(5, 5, $current, $planned, [
    'inherent' => ['L' => 5, 'I' => 5],
    'audit' => ['CE_current_L' => 0.5, 'CE_current_I' => 0.5, 'CE_target_L' => 0.5, 'CE_target_I' => 0.5],
]);
$all_zero_target = true;
foreach ($no_improve['contributions'] as $row) {
    if (($row['source'] ?? '') === 'target' && (int) ($row['delta_risk'] ?? 0) > 0) {
        $all_zero_target = false;
    }
}
p63_assert($all_zero_target, 'target controls zero when CE unchanged');
p63_assert(($no_improve['messaging']['case'] ?? '') === 'no_improvement', 'no improvement messaging');

$lines = ce_contribution_summary_lines($result['contributions']);
p63_assert($lines !== [], 'summary lines generated');

if ($failures > 0) {
    echo "\n{$failures} test(s) failed.\n";
    exit(1);
}

echo "\nAll P6.3 tests passed.\n";
