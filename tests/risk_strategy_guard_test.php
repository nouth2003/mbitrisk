<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/risk_strategy_guard.php';

function assert_true($cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

// Guard blocks accept + controls payload
$accept_block = strategy_guard_validate_write(2930, [
    'treatment_strategy' => RISK_TREATMENT_ACCEPT,
    'ce_planned' => [['control_id' => 1]],
], STRATEGY_GUARD_CONTEXT_CONTROLS);
assert_true($accept_block['valid'] === false, 'accept blocks controls context');

$mitigate_caps = risk_treatment_get_behavior(RISK_TREATMENT_MITIGATE);
$accept_caps = risk_treatment_get_behavior(RISK_TREATMENT_ACCEPT);
assert_true($mitigate_caps['allow_controls'] && !$accept_caps['allow_controls'], 'behavior matrix controls gate');

// Sanitize strips controls for accept (import-only helper)
$sanitized = strategy_guard_sanitize_payload(2930, [
    'treatment_strategy' => RISK_TREATMENT_ACCEPT,
    'ce_planned' => [1],
    'target_likelihood' => 3,
], STRATEGY_GUARD_CONTEXT_IMPORT);
assert_true(!isset($sanitized['ce_planned']), 'sanitize removes controls for accept');
assert_true(!isset($sanitized['target_likelihood']), 'sanitize removes target_li for accept');

// Avoid forces min L/I in sanitize
$avoid_payload = strategy_guard_sanitize_payload(2930, [
    'treatment_strategy' => RISK_TREATMENT_AVOID,
    'target_likelihood' => 4,
    'target_impact' => 5,
], STRATEGY_GUARD_CONTEXT_TARGET);
assert_true((int) $avoid_payload['target_likelihood'] === 1, 'avoid forces L=1');
assert_true((int) $avoid_payload['target_impact'] === 1, 'avoid forces I=1');

// Target LI write guard for frozen strategy
$frozen = strategy_guard_before_target_li_write(2930, 3, 3);
assert_true(is_array($frozen) && array_key_exists('allowed', $frozen), 'target li guard returns shape');

// Scores assertion adds treatment metadata
$scores = strategy_guard_assert_scores_routed([
    'internal_id' => 2930,
    'risk_id' => 3930,
    'current' => ['L' => 4, 'I' => 3],
    'target' => ['L' => 3, 'I' => 3],
]);
assert_true(!empty($scores['treatment']['strategy']), 'scores annotated with treatment strategy');

echo "All risk_strategy_guard tests passed.\n";
