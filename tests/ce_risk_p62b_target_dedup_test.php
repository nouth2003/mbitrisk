<?php

declare(strict_types=1);

/**
 * P6.2b — Target control deduplication & selection guard.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_risk_p62b_target_dedup_test.php
 */

$root = dirname(__DIR__);
require_once $root . '/includes/functions.php';
require_once $root . '/includes/ce_control_lifecycle.php';
require_once $root . '/includes/ce_risk_controls_engine.php';

$failures = 0;

function p62b_assert(bool $cond, string $label): void
{
    global $failures;
    if ($cond) {
        echo "PASS: {$label}\n";

        return;
    }
    echo "FAIL: {$label}\n";
    $failures++;
}

p62b_assert(function_exists('ce_control_lifecycle_validate_target_control_ids'), 'validate_target_control_ids exists');
p62b_assert(function_exists('ce_p5_filter_target_only_rows'), 'ce_p5_filter_target_only_rows exists');

$dupes = ce_control_lifecycle_find_duplicate_target_controls([10, 20, 30], [5, 20, 40]);
p62b_assert($dupes === [20], 'finds duplicate target IDs');

$filtered = ce_control_lifecycle_filter_target_only_control_ids([10, 20, 30], [20, 40]);
p62b_assert($filtered === [10, 30], 'filters target-only IDs');

$block = ce_control_lifecycle_block_invalid_target_changes(
    'target',
    CE_TAB_TARGET_RISK,
    null,
    null,
    null,
    null,
    20,
    [10, 20, 30]
);
p62b_assert($block !== null, 'blocks duplicate control_id on target tab');

$allowed = ce_control_lifecycle_block_invalid_target_changes(
    'target',
    CE_TAB_TARGET_RISK,
    null,
    null,
    null,
    null,
    99,
    [10, 20, 30]
);
p62b_assert($allowed === null, 'allows non-duplicate control_id');

$current_rows = [
    ['control_id' => 1, 'effectiveness_likelihood' => 0.5],
    ['control_id' => 2, 'effectiveness_likelihood' => 0.3],
];
$target_rows = [
    ['control_id' => 2, 'effectiveness_likelihood' => 0.8],
    ['control_id' => 3, 'effectiveness_likelihood' => 0.6],
];
$filtered_rows = ce_p5_filter_target_only_rows($current_rows, $target_rows);
p62b_assert(count($filtered_rows) === 1, 'filter rows drops overlap');
p62b_assert((int) ($filtered_rows[0]['control_id'] ?? 0) === 3, 'keeps target-only row');

$merged = ce_p5_merge_target_controls($current_rows, $target_rows);
$merged_ids = array_map(static fn (array $r): int => (int) ($r['control_id'] ?? 0), $merged);
p62b_assert(count($merged) === 3, 'merge has current + target-only');
p62b_assert(in_array(3, $merged_ids, true), 'merged set includes target-only control');

echo $failures === 0 ? "\nAll P6.2b tests passed.\n" : "\n{$failures} failure(s).\n";
exit($failures > 0 ? 1 : 0);
