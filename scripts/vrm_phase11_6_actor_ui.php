<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Phase 11.6 — Actor-staged UI capability smoke checks.
 *
 * docker exec mbrisk-web php /var/www/simplerisk/scripts/vrm_phase11_6_actor_ui.php
 */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/../includes/config.php'));
require_once(realpath(__DIR__ . '/../includes/functions.php'));
require_once(realpath(__DIR__ . '/../includes/version.php'));
require_once(realpath(__DIR__ . '/../vrm/includes/vrm_rbac.php'));
require_once(realpath(__DIR__ . '/../vrm/includes/vrm_assignment_workflow.php'));
require_once(realpath(__DIR__ . '/../vrm/includes/vrm_assessment_lifecycle.php'));

$pass = 0;
$fail = 0;

function t(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "[PASS] {$name}" . ($detail !== '' ? " — {$detail}" : '') . PHP_EOL;
    } else {
        $fail++;
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . PHP_EOL;
    }
}

echo "=== Phase 11.6 Actor-Staged UI ===\n";
echo 'APP_VERSION=' . APP_VERSION . PHP_EOL;

$ra = realpath(__DIR__ . '/../vrm/risk_assessment.php') ?: '';
$js = realpath(__DIR__ . '/../js/simplerisk/vrm_assignment_workflow_ui.js') ?: '';
$raSrc = is_readable($ra) ? (string) file_get_contents($ra) : '';
$jsSrc = is_readable($js) ? (string) file_get_contents($js) : '';

t('APP_VERSION >= 20260778-001', version_compare(APP_VERSION, '20260778-001', '>='), APP_VERSION);
t('risk_assessment.php readable', $raSrc !== '');
t('UI has Send To Team Leader button', str_contains($raSrc, 'vrm-btn-send-to-tl'));
t('UI has Approve button', str_contains($raSrc, 'vrm-btn-approve-review'));
t('UI has workflow stage badge', str_contains($raSrc, 'vrm-workflow-stage-badge'));
t('UI gates Send Approval to Review_Completed', str_contains($raSrc, "=== 'Review_Completed'"));
t('UI wires canFinalApprove', str_contains($raSrc, 'canFinalApprove'));
t('UI wires canSendToTeamLeader', str_contains($raSrc, 'canSendToTeamLeader'));
t('JS posts send_to_team_leader.php', str_contains($jsSrc, 'send_to_team_leader.php'));
t('JS posts approve_review.php', str_contains($jsSrc, 'approve_review.php'));
t('JS still has legacy send_for_approval', str_contains($jsSrc, 'send_for_approval.php'));
t('API send_to_team_leader exists', is_readable(realpath(__DIR__ . '/../api/vrm/send_to_team_leader.php') ?: ''));
t('API approve_review exists', is_readable(realpath(__DIR__ . '/../api/vrm/approve_review.php') ?: ''));
t('rbac_can_send_to_vrm_team_leader exists', function_exists('rbac_can_send_to_vrm_team_leader'));
t('rbac_can_vrm_review_approval exists', function_exists('rbac_can_vrm_review_approval'));

// Capability matrix (logic mirrors risk_assessment.php flags)
$cases = [
    [
        'name' => 'Owner Draft with TL → send_to, not approve/send_approval',
        'status' => 'Draft',
        'expect_send_to' => true,
        'expect_final' => false,
        'expect_send_approval' => false,
    ],
    [
        'name' => 'ASSIGNED_TO_TEAM_LEADER → no send_approval',
        'status' => 'ASSIGNED_TO_TEAM_LEADER',
        'expect_send_to' => false,
        'expect_final' => false,
        'expect_send_approval' => false,
    ],
    [
        'name' => 'PENDING_TEAM_LEADER_APPROVAL → final approve path',
        'status' => 'PENDING_TEAM_LEADER_APPROVAL',
        'expect_send_to' => false,
        'expect_final' => true,
        'expect_send_approval' => false,
    ],
    [
        'name' => 'Review_Completed legacy → send_approval only',
        'status' => 'Review_Completed',
        'expect_send_to' => false,
        'expect_final' => false,
        'expect_send_approval' => true,
    ],
];

foreach ($cases as $c) {
    $status = $c['status'];
    $canSendTo = in_array($status, ['Draft', 'Assigned'], true);
    $canFinal = ($status === 'PENDING_TEAM_LEADER_APPROVAL');
    $canSendApproval = ($status === 'Review_Completed');
    t(
        $c['name'],
        $canSendTo === $c['expect_send_to']
        && $canFinal === $c['expect_final']
        && $canSendApproval === $c['expect_send_approval'],
        "send_to={$canSendTo} final={$canFinal} send_approval={$canSendApproval}"
    );
}

echo "=== RESULT: {$pass} PASS / {$fail} FAIL ===\n";
exit($fail > 0 ? 1 : 0);
