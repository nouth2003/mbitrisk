<?php

declare(strict_types=1);

/**
 * P6.6 — lifecycle sync unit tests.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_lifecycle_sync_test.php
 */

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/ce_lifecycle_sync.php';
require_once dirname(__DIR__) . '/includes/ce_risk_scoring.php';
require_once dirname(__DIR__) . '/includes/ce_compute_ce.php';

function assert_true(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

function assert_eq_array(array $expected, array $actual, string $label): void
{
    sort($expected);
    sort($actual);
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL {$label}: expected " . json_encode($expected) . ', got ' . json_encode($actual) . "\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

assert_true(function_exists('ce_lifecycle_sync_enabled'), 'lifecycle module loaded');
assert_true(function_exists('ce_recalculate_full'), 'ce_recalculate_full exists');
assert_true(function_exists('ce_lifecycle_build_target_control_rows'), 'build target exists');

$current = [
    ['control_id' => 1, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.5],
];
$mitigation = [
    ['control_id' => 2, 'effectiveness_likelihood' => 0.3, 'effectiveness_impact' => 0.2],
];

if (!function_exists('ce_p5_merge_target_controls')) {
    require_once dirname(__DIR__) . '/includes/ce_risk_controls_engine.php';
}

$merged = ce_p5_merge_target_controls($current, $mitigation, false, true);
assert_true(count($merged) === 2, 'merge yields current + mitigation controls');

$ce_merged = ce_lifecycle_compute_layer_ce($merged);
$ce_current = ce_lifecycle_compute_layer_ce($current);
assert_true($ce_merged['l'] >= $ce_current['l'] || $ce_merged['i'] >= $ce_current['i'], 'target CE at least improves one axis vs current-only');

$lock_open = ce_lifecycle_enforce_edit_lock(0);
assert_true($lock_open['allow_current'] && $lock_open['allow_mitigation'], 'default lock allows both layers');

$invalid = ce_recalculate_full(0);
assert_true(empty($invalid['ok']), 'invalid risk rejected');

echo "All ce_lifecycle_sync_test checks passed.\n";
