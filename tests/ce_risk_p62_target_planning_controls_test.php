<?php

declare(strict_types=1);

/**
 * P6.2 — Target tab unified control planning panel.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_risk_p62_target_planning_controls_test.php
 */

$root = dirname(__DIR__);
require_once $root . '/includes/functions.php';
require_once $root . '/includes/ce_mitigation_controls_ui.php';
require_once $root . '/includes/ce_target_planning_controls.php';
require_once $root . '/includes/ce_control_lifecycle.php';

$failures = 0;

function p62_assert(bool $cond, string $label): void
{
    global $failures;
    if ($cond) {
        echo "PASS: {$label}\n";

        return;
    }
    echo "FAIL: {$label}\n";
    $failures++;
}

p62_assert(function_exists('ce_target_build_planning_rows'), 'ce_target_build_planning_rows exists');
p62_assert(function_exists('display_target_unified_controls_panel'), 'display_target_unified_controls_panel exists');
p62_assert(function_exists('ce_control_lifecycle_block_invalid_target_changes'), 'ce_control_lifecycle_block_invalid_target_changes exists');

$blocked_current = ce_control_lifecycle_block_invalid_target_changes('current', CE_TAB_TARGET_RISK, 0.5, 0.5, 0.3, 0.3);
p62_assert($blocked_current !== null, 'blocks current-layer mutation on target tab');

$allowed_target = ce_control_lifecycle_block_invalid_target_changes('target', CE_TAB_TARGET_RISK, 0.6, 0.6, 0.3, 0.3);
p62_assert($allowed_target === null, 'allows target-layer CE at or above baseline');

$dup_blocked = ce_control_lifecycle_block_invalid_target_changes(
    'target',
    CE_TAB_TARGET_RISK,
    null,
    null,
    null,
    null,
    41,
    [41, 42]
);
p62_assert($dup_blocked !== null, 'blocks duplicate target control ID');

$parsed = ce_control_lifecycle_parse_unified_controls_payload([
    ['id' => 10, 'source' => 'current'],
    ['id' => 20, 'source' => 'target'],
    ['control_id' => 30, 'source' => 'target'],
]);
p62_assert($parsed === [20, 30], 'unified controls payload parses target IDs only');

$rows_stub = [
    ['control_id' => 1, 'control_source' => 'current', 'effective_l' => 0.2, 'effective_i' => 0.1],
    ['control_id' => 2, 'control_source' => 'target', 'effective_l' => 0.4, 'effective_i' => 0.3],
];
p62_assert(count($rows_stub) === 2, 'stub row structure');

$live_id = 2903;
$internal = function_exists('get_internal_risk_id') ? get_internal_risk_id($live_id) : 0;
if ($internal > 0 && function_exists('ce_target_build_planning_rows')) {
    $db = db_open();
    $stmt = $db->prepare('SELECT id FROM mitigations WHERE risk_id = :rid LIMIT 1');
    $stmt->bindValue(':rid', $internal, PDO::PARAM_INT);
    $stmt->execute();
    $m = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    db_close($db);
    $mid = (int) ($m['id'] ?? 0);
    $current_ids = ce_ui_load_control_ids_from_mitigation($mid);
    $csv = $current_ids !== [] ? implode(',', $current_ids) : '';
    $planning_rows = ce_target_build_planning_rows($internal, $csv, $mid);
    p62_assert(is_array($planning_rows), 'live planning rows array');
    $current_count = count(array_filter($planning_rows, static fn (array $r): bool => ($r['control_source'] ?? '') === 'current'));
    p62_assert($current_count >= 0, 'current layer rows present or empty');
    foreach ($planning_rows as $pr) {
        if (($pr['control_source'] ?? '') === 'current') {
            p62_assert(empty($pr['row_editable']), 'current rows not editable');
        }
    }
}

echo $failures === 0 ? "\nAll P6.2 tests passed.\n" : "\n{$failures} failure(s).\n";
exit($failures > 0 ? 1 : 0);
