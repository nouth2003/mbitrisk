<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/risk_strategy_guard.php';
require_once dirname(__DIR__) . '/includes/risk_treatment_audit.php';

function assert_true($cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

// Strict mode: before_write must not strip forbidden keys
$payload = [
    'treatment_strategy' => RISK_TREATMENT_ACCEPT,
    'ce_planned' => [['control_id' => 1]],
    'target_likelihood' => 3,
    'target_impact' => 3,
];
$guard = strategy_guard_before_write(2930, $payload, STRATEGY_GUARD_CONTEXT_FULL);
assert_true($guard['valid'] === false, 'strict mode rejects accept+controls');

// Import context may sanitize only when strict off — with strict on, still rejects invalid
$import_guard = strategy_guard_before_write(2930, $payload, STRATEGY_GUARD_CONTEXT_IMPORT);
assert_true($import_guard['valid'] === false, 'import context still validates');

// Permission matrix structure
assert_true(function_exists('strategy_guard_validate_strategy_permission'), 'permission validator exists');

// Metrics collector
$metrics = risk_treatment_metrics_collect();
assert_true(isset($metrics['risks_by_strategy']), 'metrics has strategy breakdown');
assert_true(isset($metrics['invalid_states_remaining']), 'metrics has invalid state count');

// Deprecated API logger
log_deprecated_api_usage('saveTargetRisk');
assert_true(strategy_guard_metrics_snapshot()['deprecated_api_saveTargetRisk'] >= 1, 'deprecated api counter');

// Audit helper
audit_log_treatment_event(2930, TREATMENT_AUDIT_BLOCKED_TARGET_LI, [
    'reason' => 'test block',
    'new' => ['L' => 5, 'I' => 5],
]);

echo "All risk_treatment_governance tests passed.\n";
