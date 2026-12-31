<?php

declare(strict_types=1);

/**
 * Mandatory control lifecycle tests (CASE 1–7 from architecture spec).
 * Unit-level: routing, resolution, normalization — no DB required.
 */

require_once dirname(__DIR__) . '/includes/ce_control_lifecycle.php';
require_once dirname(__DIR__) . '/includes/ce_risk_scoring_ui.php';
require_once dirname(__DIR__) . '/includes/ce_risk_control_snapshot.php';

function assert_true(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

function assert_eq(string $a, string $b, string $label): void
{
    if ($a !== $b) {
        fwrite(STDERR, "FAIL {$label} (got {$a}, expected {$b})\n");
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

// --- Routing layer (enforces CASE 1–4 API paths) ---

assert_eq(
    ce_control_lifecycle_resolve_sync_path(CE_TAB_TARGET_RISK, CE_STATUS_PLANNED),
    CE_SYNC_PLANNED_TARGET,
    'CASE 1 routing: target delete → planned_target path (not mitigation)'
);

assert_eq(
    ce_control_lifecycle_resolve_sync_path(CE_TAB_MITIGATION, CE_STATUS_CURRENT),
    CE_SYNC_CURRENT_MITIGATION,
    'CASE 2 routing: mitigation delete → current_mitigation path'
);

assert_eq(
    ce_control_lifecycle_resolve_sync_path(CE_TAB_TARGET_RISK, CE_STATUS_CURRENT),
    CE_SYNC_FORBIDDEN_TARGET_CURRENT,
    'CASE 3 routing: target + current → forbidden'
);

assert_true(
    ce_control_lifecycle_forbidden_message(CE_SYNC_FORBIDDEN_TARGET_CURRENT) !== null,
    'CASE 3: forbidden message for target+current'
);

assert_eq(
    ce_control_lifecycle_resolve_sync_path(CE_TAB_MITIGATION, CE_STATUS_PLANNED),
    CE_SYNC_FORBIDDEN_MITIGATION_PLANNED,
    'CASE 4 routing: add target from mitigation tab → forbidden'
);

assert_eq(
    ce_control_lifecycle_resolve_sync_path(CE_TAB_TARGET_RISK, CE_STATUS_PLANNED),
    CE_SYNC_PLANNED_TARGET,
    'CASE 4 routing: add target from target tab → planned_target'
);

// --- Data resolution (planned independent of mitigation link) ---

$planned_ids = ce_ui_resolve_planned_control_ids(0, '100,200');
assert_eq_array($planned_ids, [100, 200], 'CASE 1 data: planned resolver independent fallback');

$current_ids = ce_ui_resolve_control_ids('11,12', 0);
assert_eq_array($current_ids, [11, 12], 'CASE 2 data: current resolver from mitigation CSV');

// --- Snapshot helpers (CASE 5–7 contract) ---

assert_true(ce_snapshot_normalize_ce_fraction(60) === 0.6, 'CASE 5: CE snapshot stores normalized fraction');
assert_true(ce_risk_current_controls_mutation_blocked(0) === null, 'CASE 6: no lock without risk id / cycle');
assert_true(function_exists('ce_risk_bump_approval_version'), 'CASE 7: approval_version bump function exists');
assert_true(function_exists('ce_risk_create_control_snapshots_for_risk'), 'CASE 5: snapshot insert function exists');

// --- ID parsing ---

assert_eq_array(
    ce_control_lifecycle_filter_control_ids(['5', '5', '9', '0']),
    [5, 9],
    'control id filter dedupes'
);

echo "All mandatory control lifecycle tests passed.\n";
