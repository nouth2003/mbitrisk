<?php

declare(strict_types=1);

/**
 * Control lifecycle separation: current (mitigation_to_controls + status=current)
 * vs planned/target (risk_control_effectiveness status=planned only).
 */

require_once dirname(__DIR__) . '/includes/ce_risk_scoring_ui.php';

function assert_true(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

function assert_eq_array(array $a, array $b, string $label): void
{
    sort($a);
    sort($b);
    if ($a !== $b) {
        fwrite(STDERR, 'FAIL ' . $label . ' (got ' . json_encode($a) . ', expected ' . json_encode($b) . ")\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

// CASE 1: Planned resolver falls back to CSV when no internal risk id (no DB)
$fallback = ce_ui_resolve_planned_control_ids(0, '10,20,10');
assert_eq_array($fallback, [10, 20], 'CASE 1: planned resolver CSV fallback');

// CASE 2: Planned CSV helper
$csv = ce_ui_planned_controls_csv(0, '5,7');
assert_true($csv === '5,7', 'CASE 2: planned controls CSV from fallback');

// CASE 3: Parse helper isolates numeric IDs
$parsed = ce_ui_parse_control_ids('3,0,8,3');
assert_eq_array($parsed, [3, 8], 'CASE 3: parse control ids dedupes');

// CASE 4–5: merged rows call governance when control_id > 0 (no DB); resolver paths verified above
assert_eq_array(ce_ui_resolve_planned_control_ids(0, '42,99'), [42, 99], 'CASE 4: planned IDs from CSV not mitigation link');
assert_eq_array(ce_ui_resolve_control_ids('11,12', 0), [11, 12], 'CASE 5: current IDs from mitigation CSV');

echo "All control separation tests passed.\n";
