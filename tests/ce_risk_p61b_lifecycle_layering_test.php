<?php

declare(strict_types=1);

/**
 * P6.1b — Lifecycle-aware target CE layering (unit tests).
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_risk_p61b_lifecycle_layering_test.php
 */

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/ce_control_lifecycle.php';
require_once dirname(__DIR__) . '/includes/control_proposal_engine.php';
require_once dirname(__DIR__) . '/includes/ce_risk_target_planning.php';

function p61bl_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

p61bl_assert(ce_control_state_in_target_ce(CE_CONTROL_STATE_PLANNED), 'planned in target CE');
p61bl_assert(!ce_control_state_in_target_ce(CE_CONTROL_STATE_PROPOSAL), 'proposal excluded from target CE');
p61bl_assert(!ce_control_state_in_target_ce(CE_CONTROL_STATE_SUGGESTED), 'suggested excluded');
p61bl_assert(!ce_control_state_in_target_ce(CE_CONTROL_STATE_APPROVED), 'approved excluded unless config');
p61bl_assert(ce_control_state_in_current_ce(CE_CONTROL_STATE_ACTIVE), 'active in current CE');
p61bl_assert(!ce_control_state_in_current_ce(CE_CONTROL_STATE_PLANNED), 'planned not in current CE');

p61bl_assert(
    ce_proposal_control_state_from_status(CE_PROPOSAL_STATUS_PROPOSED) === CE_CONTROL_STATE_PROPOSAL,
    'proposed maps to proposal state'
);
p61bl_assert(
    ce_proposal_control_state_from_status(CE_PROPOSAL_STATUS_APPROVED) === CE_CONTROL_STATE_APPROVED,
    'approved maps to approved state'
);

$resolved_stub = [
    'ce_current_L' => 0.5,
    'ce_current_I' => 0.5,
    'ce_target_L' => 0.7,
    'ce_target_I' => 0.6,
    'target_only_controls' => [
        [
            'control_id' => 99,
            'short_name' => 'MFA',
            'control_state' => CE_CONTROL_STATE_PLANNED,
            'effectiveness_likelihood' => 0.6,
            'effectiveness_impact' => 0.0,
        ],
    ],
];

$scores_stub = [
    'audit' => ['CE_current_L' => 0.5, 'CE_current_I' => 0.5],
    'current' => ['score_display' => 9],
];

$explain = ce_target_planning_build_lifecycle_explain(0, $scores_stub, $resolved_stub, 9, 6, ['improvement']);
p61bl_assert(isset($explain['planned_controls_used'][0]['control_id']), 'lifecycle explain lists planned used');
p61bl_assert(($explain['target_risk'] ?? 0) === 6, 'lifecycle explain target_risk');
p61bl_assert(in_array('improvement', (array) ($explain['decision_flags'] ?? []), true), 'decision flags preserved');

$compare_invalid = ce_target_planning_compare(9, 12, 0.5, 0.5, 0.4, 0.4);
p61bl_assert(($compare_invalid['status'] ?? '') === 'invalid_degradation_blocked', 'degradation blocked comparison');

fwrite(STDOUT, "\nAll P6.1b lifecycle layering checks passed.\n");
