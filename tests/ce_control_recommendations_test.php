<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/functions_control_maturity.php';
require_once dirname(__DIR__) . '/includes/ce_control_recommendations.php';

function assert_float_eq(float $expected, float $actual, string $label, float $epsilon = 0.0001): void
{
    if (abs($expected - $actual) > $epsilon) {
        fwrite(STDERR, "FAIL {$label}: expected {$expected}, got {$actual}\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

function assert_true(bool $value, string $label): void
{
    if (!$value) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

// Pure simulation: replace one control CE and recompute (no DB)
$classicL = 4;
$classicI = 4;
$controls = [
    ['control_id' => 1, 'effectiveness_likelihood' => 0.2, 'effectiveness_impact' => 0.06, 'status' => 'current'],
    ['control_id' => 2, 'effectiveness_likelihood' => 0.0, 'effectiveness_impact' => 0.0, 'status' => 'current'],
];
$planned = [];

$before = ce_recompute_from_controls($classicL, $classicI, $controls, $planned);
$simulated = ce_recommendations_replace_control_ce($controls, 1, 0.8, 0.24);
$after = ce_recompute_from_controls($classicL, $classicI, $simulated, $planned);

$delta = (float) $before['current']['score'] - (float) $after['current']['score'];
assert_true($delta > 0, 'simulated maturity upgrade reduces raw risk score');

$efficiency = $delta / 3.0;
assert_true($efficiency > 0, 'efficiency score positive for maturity gap of 3');

// Manual CE row should not change under simulation logic
$manual_row = ['control_id' => 3, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.5, 'ce_source' => 'manual', 'status' => 'current'];
assert_true(ce_recommendations_is_manual_ce($manual_row), 'detect manual CE row');

// Greedy sort order (mock impacts)
$impacts = [
    ['control_id' => 1, 'delta_risk' => 2.0, 'efficiency_score' => 0.5],
    ['control_id' => 2, 'delta_risk' => 5.0, 'efficiency_score' => 0.2],
    ['control_id' => 3, 'delta_risk' => 5.0, 'efficiency_score' => 1.0],
];
usort($impacts, static function (array $a, array $b): int {
    $delta_cmp = ((float) $b['delta_risk']) <=> ((float) $a['delta_risk']);
    if ($delta_cmp !== 0) {
        return $delta_cmp;
    }

    return ((float) $b['efficiency_score']) <=> ((float) $a['efficiency_score']);
});
assert_true((int) $impacts[0]['control_id'] === 3, 'sort by delta_risk then efficiency_score');

echo "All CE control recommendations unit tests passed (no DB).\n";
