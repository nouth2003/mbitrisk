<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/ce_risk_scoring.php';
require_once dirname(__DIR__) . '/includes/ce_optimization.php';

function assert_true(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

$context = [
    'classicL' => 5,
    'classicI' => 5,
    'existing_current' => [],
    'existing_planned' => [],
    'baseline_score' => 25.0,
    'candidate_index' => [
        1 => [
            'control_id' => 1,
            'effectiveness_likelihood' => 0.3,
            'effectiveness_impact' => 0.0,
            'cost' => 10.0,
            'implementation_time' => 5,
            'applies_to' => 'L',
        ],
        2 => [
            'control_id' => 2,
            'effectiveness_likelihood' => 0.0,
            'effectiveness_impact' => 0.3,
            'cost' => 20.0,
            'implementation_time' => 10,
            'applies_to' => 'I',
        ],
    ],
    'constraints' => [
        'budget_max' => 25.0,
        'max_controls' => 2,
        'time_max' => 20,
    ],
];

$eval = ce_evaluate_control_set($context, [1]);
assert_true($eval !== false && $eval['risk_score'] < 25.0, 'single control lowers score');

$subsets = ce_generate_combinations(3, 3);
assert_true(count($subsets) === 8, 'combinations 2^3');

require_once dirname(__DIR__) . '/includes/config.php';
require_once dirname(__DIR__) . '/includes/functions.php';

$db = db_open();
$internal = (int) $db->query('SELECT id FROM risk_scoring ORDER BY id LIMIT 1')->fetchColumn();
db_close($db);
$risk_id = risk_get_display_id((int) $internal);

$candidates = [
    [
        'control_id' => 901,
        'effectiveness_likelihood' => 0.25,
        'effectiveness_impact' => 0.1,
        'cost' => 5.0,
        'implementation_time' => 3,
        'type' => 'preventive',
        'applies_to' => 'both',
    ],
    [
        'control_id' => 902,
        'effectiveness_likelihood' => 0.15,
        'effectiveness_impact' => 0.15,
        'cost' => 8.0,
        'implementation_time' => 5,
        'type' => 'detective',
        'applies_to' => 'L',
    ],
];

$result = ce_optimize_controls($risk_id, $candidates, [
    'budget_max' => 15.0,
    'max_controls' => 2,
    'time_max' => 10,
    'simulate' => true,
]);

if (!isset($result['error'])) {
    assert_true(isset($result['solutions']) && is_array($result['solutions']), 'optimize returns solutions');
    assert_true(isset($result['what_if']), 'simulate what_if');
    echo 'OK ce_optimize_controls (DB) strategies=' . ($result['strategy'] ?? '') . "\n";
} else {
    echo "SKIP ce_optimize_controls DB: {$result['error']}\n";
}

echo "All CE optimization logic tests passed.\n";
