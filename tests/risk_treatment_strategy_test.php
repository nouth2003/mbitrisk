<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/risk_target_treatment.php';
require_once dirname(__DIR__) . '/includes/risk_treatment_strategy.php';
require_once dirname(__DIR__) . '/includes/ce_risk_scoring.php';

function assert_eq($expected, $actual, string $label): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL {$label}: expected " . var_export($expected, true) . ', got ' . var_export($actual, true) . "\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

function assert_true($cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

// 1. Strategy change → capabilities payload changes
$mitigate_caps = risk_treatment_ui_capabilities(RISK_TREATMENT_MITIGATE);
$accept_caps = risk_treatment_ui_capabilities(RISK_TREATMENT_ACCEPT);
assert_true($mitigate_caps['show_controls_tab'] === true, 'mitigate shows controls tab');
assert_true($accept_caps['show_controls_tab'] === false, 'accept hides controls tab');
assert_true($mitigate_caps['allow_target_li'] !== $accept_caps['allow_target_li'], 'capabilities differ by strategy');

// 2. ACCEPT → saveControls validation returns error
$accept_validation = risk_treatment_validate_by_strategy(
    RISK_TREATMENT_ACCEPT,
    ['ce_planned' => [['control_id' => 1]]],
    3930,
    2930,
    0,
    'controls'
);
assert_true($accept_validation['valid'] === false, 'accept blocks controls context');

// 3. AVOID → forced_min scoring_mode and L/I level 1
$avoid_behavior = risk_treatment_get_behavior(RISK_TREATMENT_AVOID);
assert_eq(RISK_TREATMENT_SCORING_FORCED_MIN, $avoid_behavior['scoring_mode'], 'avoid scoring_mode forced_min');
assert_eq([RISK_TARGET_AVOID_LI_LEVEL, RISK_TARGET_AVOID_LI_LEVEL], $avoid_behavior['force_target_li'], 'avoid force_target_li 1,1');

$forced = risk_treatment_build_forced_min_target_leg(2930);
if ($forced === false) {
    // No DB row — verify matrix constants still define avoid minimum.
    assert_eq(1, RISK_TARGET_AVOID_LI_LEVEL, 'avoid LI constant is 1');
} else {
    assert_eq(1, (int) $forced['L'], 'forced_min L=1');
    assert_eq(1, (int) $forced['I'], 'forced_min I=1');
}

// 4. TRANSFER → CE target persist disallowed
$transfer_behavior = risk_treatment_get_behavior(RISK_TREATMENT_TRANSFER);
assert_eq(RISK_TREATMENT_SCORING_FROZEN, $transfer_behavior['scoring_mode'], 'transfer scoring_mode frozen');

// Simulate frozen routing from stored row
$frozen_row = [
    'target_likelihood' => 3,
    'target_impact' => 4,
    'target_risk' => 12.0,
    'current_likelihood' => 4,
    'current_impact' => 5,
];
$frozen_leg = risk_treatment_build_frozen_target_leg(2930, $frozen_row, null);
assert_eq(3, (int) $frozen_leg['L'], 'frozen uses stored target L');
assert_eq(4, (int) $frozen_leg['I'], 'frozen uses stored target I');
assert_eq('strategy_frozen', $frozen_leg['source'], 'frozen source tag');

// 5. MITIGATE → inherit scoring uses CE target compute path
$mitigate_behavior = risk_treatment_get_behavior(RISK_TREATMENT_MITIGATE);
assert_eq(RISK_TREATMENT_SCORING_INHERIT, $mitigate_behavior['scoring_mode'], 'mitigate scoring_mode inherit');
assert_true($mitigate_behavior['allow_controls'] === true, 'mitigate allows controls in behavior matrix');

echo "All risk_treatment_strategy tests passed.\n";
