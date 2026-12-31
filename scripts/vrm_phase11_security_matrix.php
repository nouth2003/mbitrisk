<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Phase 11 — End-to-end security / workflow matrix.
 *
 * Target flow:
 *   Owner → Assign TL → Send To TL → TL Assigns Reviewer → Reviewer Submits
 *   → PENDING_TEAM_LEADER_APPROVAL → TL Approve (FINAL_APPROVED) | Return (IN_REVIEW)
 *
 * docker exec mbrisk-web php /var/www/simplerisk/scripts/vrm_phase11_security_matrix.php
 */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/../includes/config.php'));
require_once(realpath(__DIR__ . '/../includes/functions.php'));
require_once(realpath(__DIR__ . '/../includes/version.php'));
require_once(realpath(__DIR__ . '/../vrm/includes/vrm_rbac.php'));
require_once(realpath(__DIR__ . '/../vrm/includes/vrm_assignment_workflow.php'));
require_once(realpath(__DIR__ . '/../vrm/includes/vrm_assessment_lifecycle.php'));
require_once(realpath(__DIR__ . '/../vrm/includes/vrm_approval_steps.php'));
require_once(realpath(__DIR__ . '/../vrm/includes/vrm_audit.php'));

$ASSESSMENT_ID = 44;
$OTHER_ASSESSMENT_ID = 43;
$ADMIN_ID = 9;
$TL_USER = 109;
$REVIEWER_USER = 117;
$OUTSIDE_USER = 0; // resolved at runtime (non-tprm, non-privileged)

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

function p11_status($pdo, int $aid): string
{
    return (string) $pdo->query(
        "SELECT status FROM vendor_risk_assessments WHERE id={$aid}"
    )->fetchColumn();
}

function p11_audit_count($pdo, int $aid, string $action): int
{
    $a = $pdo->quote($action);

    return (int) $pdo->query(
        "SELECT COUNT(*) FROM audit_logs
         WHERE entity_id={$aid}
           AND action_type={$a}
           AND created_at >= (NOW() - INTERVAL 30 MINUTE)"
    )->fetchColumn();
}

echo "=== VRM Phase 11 Security Matrix ===\n";
echo 'APP_VERSION=' . APP_VERSION . PHP_EOL;
echo "assessment={$ASSESSMENT_ID} admin={$ADMIN_ID} tl={$TL_USER} reviewer={$REVIEWER_USER}\n\n";

$mysqli = mysqli_connect(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int) DB_PORT);
$pdo = db_open();

$snap = $pdo->query(
    "SELECT status, current_version_no, requested_by, team_lead_approved_by, team_lead_approved_at
     FROM vendor_risk_assessments WHERE id={$ASSESSMENT_ID}"
)->fetch(PDO::FETCH_ASSOC);

$cleanup = static function () use ($mysqli, $pdo, $ASSESSMENT_ID, $snap): void {
    mysqli_query(
        $mysqli,
        "DELETE FROM vrm_assessment_assignments
         WHERE assessment_id = {$ASSESSMENT_ID} AND notes LIKE 'P11SEC-%'"
    );
    mysqli_query(
        $mysqli,
        "DELETE FROM vrm_approval_steps
         WHERE assessment_id = {$ASSESSMENT_ID}
           AND created_at >= (NOW() - INTERVAL 2 HOUR)"
    );
    mysqli_query(
        $mysqli,
        "DELETE FROM audit_logs
         WHERE entity_type='vrm_assessment' AND entity_id={$ASSESSMENT_ID}
           AND action_type IN (
             'VRM_SENT_TO_TEAM_LEADER','VRM_REVIEW_SUBMITTED','VRM_FINAL_APPROVED',
             'VRM_REVIEW_RETURNED','VRM_SECURITY_DENIED','VRM_ASSIGN_REVIEWER_DENIED'
           )
           AND created_at >= (NOW() - INTERVAL 2 HOUR)"
    );
    $status = $pdo->quote((string) ($snap['status'] ?? 'Draft'));
    $ver = (int) ($snap['current_version_no'] ?? 1);
    $pdo->exec(
        "UPDATE vendor_risk_assessments
         SET status={$status}, current_version_no={$ver},
             team_lead_approved_by=NULL, team_lead_approved_at=NULL
         WHERE id={$ASSESSMENT_ID}"
    );
};

try {
    t('APP_VERSION >= 20260780-001', version_compare(APP_VERSION, '20260780-001', '>='), APP_VERSION);

    mysqli_query($mysqli, "UPDATE vendor_risk_assessments SET status='Draft' WHERE id={$ASSESSMENT_ID}");
    mysqli_query(
        $mysqli,
        "UPDATE vrm_assessment_assignments
         SET status='COMPLETED', completed_at=CURRENT_TIMESTAMP
         WHERE assessment_id={$ASSESSMENT_ID}
           AND status IN ('ASSIGNED','ACCEPTED','IN_PROGRESS')"
    );
    mysqli_query($mysqli, "DELETE FROM vrm_approval_steps WHERE assessment_id={$ASSESSMENT_ID}");

    $ctx = vrm_assessment_load_context($mysqli, $ASSESSMENT_ID);
    $ownerId = (int) ($ctx['requested_by'] ?? 0);
    if ($ownerId <= 0) {
        $pdo->exec("UPDATE vendor_risk_assessments SET requested_by={$ADMIN_ID} WHERE id={$ASSESSMENT_ID}");
        $ownerId = $ADMIN_ID;
        $ctx = vrm_assessment_load_context($mysqli, $ASSESSMENT_ID);
    }

    $candidates = $pdo->query(
        'SELECT value FROM user WHERE enabled = 1 ORDER BY value DESC LIMIT 80'
    )->fetchAll(PDO::FETCH_COLUMN);
    foreach ($candidates as $uid) {
        $uid = (int) $uid;
        if (in_array($uid, [$ownerId, $ADMIN_ID, $TL_USER, $REVIEWER_USER], true)) {
            continue;
        }
        if (tprm_has_access($uid) || rbac_can($uid, 'system_admin') || rbac_can($uid, 'vrm.template.admin')) {
            continue;
        }
        if (rbac_can_send_to_vrm_team_leader($uid, $ctx) || rbac_can_assign_vrm_team_leader($uid, $ctx)) {
            continue;
        }
        $OUTSIDE_USER = $uid;
        break;
    }
    t('fixture outsider resolved', $OUTSIDE_USER > 0, 'uid=' . $OUTSIDE_USER);

    // --- Owner stage ---
    $ownerAssignRev = vrm_assign_reviewer($mysqli, $ASSESSMENT_ID, $REVIEWER_USER, $ownerId, 'P11SEC-owner-rev');
    t(
        'T1 Owner cannot assign reviewer',
        empty($ownerAssignRev['success']) && (int) ($ownerAssignRev['code'] ?? 0) === 403
    );

    $tl = vrm_assign_team_leader($mysqli, $ASSESSMENT_ID, $TL_USER, $ADMIN_ID, 'P11SEC-tl');
    t('T2 Assign Team Leader', !empty($tl['success']), $tl['error'] ?? 'ok');

    $outSend = $OUTSIDE_USER > 0
        ? vrm_send_to_team_leader($mysqli, $ASSESSMENT_ID, $OUTSIDE_USER, 'P11SEC-out-send')
        : ['success' => true, 'code' => 0];
    t(
        'T3 Outsider cannot send_to_team_leader',
        $OUTSIDE_USER > 0 && empty($outSend['success']) && (int) ($outSend['code'] ?? 0) === 403
    );

    $sent = vrm_send_to_team_leader($mysqli, $ASSESSMENT_ID, $ownerId, 'P11SEC-send');
    t('T4 Owner send_to_team_leader', !empty($sent['success']), $sent['error'] ?? 'ok');
    t(
        'T5 Status ASSIGNED_TO_TEAM_LEADER',
        p11_status($pdo, $ASSESSMENT_ID) === VRM_STATUS_ASSIGNED_TO_TEAM_LEADER,
        p11_status($pdo, $ASSESSMENT_ID)
    );
    t(
        'T6 Audit VRM_SENT_TO_TEAM_LEADER',
        p11_audit_count($pdo, $ASSESSMENT_ID, 'VRM_SENT_TO_TEAM_LEADER') >= 1
    );
    t(
        'T7 No approval steps after send_to_TL',
        (int) $pdo->query(
            "SELECT COUNT(*) FROM vrm_approval_steps WHERE assessment_id={$ASSESSMENT_ID}"
        )->fetchColumn() === 0
    );

    // --- TL stage ---
    $ctxTl = vrm_assessment_load_context($mysqli, $ASSESSMENT_ID);
    t('T8 TL can assign reviewer (RBAC)', rbac_can_assign_vrm_reviewer($TL_USER, $ctxTl) === true);
    t('T9 Owner cannot assign reviewer (RBAC)', rbac_can_assign_vrm_reviewer($ownerId, $ctxTl) === false);

    $cross = vrm_assign_reviewer($mysqli, $ASSESSMENT_ID, 119, $TL_USER, 'P11SEC-cross');
    t(
        'T10 TL cannot assign cross-team reviewer',
        empty($cross['success']) && (int) ($cross['code'] ?? 0) === 403,
        'code=' . ($cross['code'] ?? '?')
    );

    $rev = vrm_assign_reviewer($mysqli, $ASSESSMENT_ID, $REVIEWER_USER, $TL_USER, 'P11SEC-rev');
    t('T11 TL assigns in-team reviewer', !empty($rev['success']), $rev['error'] ?? 'ok');

    $earlyApprove = vrm_team_leader_final_approve($mysqli, $ASSESSMENT_ID, $TL_USER, 'P11SEC-early');
    t(
        'T12 TL cannot final-approve before review submit',
        empty($earlyApprove['success']) && (int) ($earlyApprove['code'] ?? 0) === 400
    );

    $legacySend = vrm_submit_for_approval($mysqli, $ASSESSMENT_ID, $TL_USER, 'P11SEC-legacy');
    t(
        'T13 send_for_approval blocked on Phase 11 status',
        empty($legacySend['success']) && (int) ($legacySend['code'] ?? 0) === 400
    );

    // --- Reviewer stage ---
    $tlStart = vrm_start_review($mysqli, $ASSESSMENT_ID, $TL_USER, 'P11SEC-tl-start');
    t('T14 TL cannot start review', empty($tlStart['success']));

    $crossStart = vrm_start_review($mysqli, $OTHER_ASSESSMENT_ID, $REVIEWER_USER, 'P11SEC-idor');
    t(
        'T15 Reviewer IDOR start on other assessment',
        empty($crossStart['success']) && (int) ($crossStart['code'] ?? 0) === 403
    );

    $started = vrm_start_review($mysqli, $ASSESSMENT_ID, $REVIEWER_USER, 'P11SEC-start');
    t('T16 Reviewer start_review', !empty($started['success']), $started['error'] ?? 'ok');
    t(
        'T17 Status IN_REVIEW',
        p11_status($pdo, $ASSESSMENT_ID) === VRM_STATUS_IN_REVIEW,
        p11_status($pdo, $ASSESSMENT_ID)
    );

    $ctxIn = vrm_assessment_load_context($mysqli, $ASSESSMENT_ID);
    t(
        'T18 Assigned reviewer can edit IN_REVIEW',
        rbac_can_edit_vrm_assessment($REVIEWER_USER, $ctxIn) === true
    );
    t(
        'T19 Outsider cannot edit IN_REVIEW',
        $OUTSIDE_USER > 0 && rbac_can_edit_vrm_assessment($OUTSIDE_USER, $ctxIn) === false
    );

    $done = vrm_complete_review($mysqli, $ASSESSMENT_ID, $REVIEWER_USER, 'P11SEC-submit');
    t('T20 Reviewer submit_review', !empty($done['success']), $done['error'] ?? 'ok');
    t(
        'T21 Status PENDING_TEAM_LEADER_APPROVAL',
        p11_status($pdo, $ASSESSMENT_ID) === VRM_STATUS_PENDING_TEAM_LEADER_APPROVAL,
        p11_status($pdo, $ASSESSMENT_ID)
    );
    t(
        'T22 Audit VRM_REVIEW_SUBMITTED',
        p11_audit_count($pdo, $ASSESSMENT_ID, 'VRM_REVIEW_SUBMITTED') >= 1
    );

    $step = $pdo->query(
        "SELECT approver_role, approver_user_id, status FROM vrm_approval_steps
         WHERE assessment_id={$ASSESSMENT_ID} ORDER BY step_order ASC LIMIT 1"
    )->fetch(PDO::FETCH_ASSOC);
    t(
        'T23 TEAM_LEAD PENDING step seeded',
        is_array($step)
        && strtoupper((string) ($step['approver_role'] ?? '')) === 'TEAM_LEAD'
        && strtoupper((string) ($step['status'] ?? '')) === 'PENDING'
        && (int) ($step['approver_user_id'] ?? 0) === $TL_USER
    );

    $ctxPend = vrm_assessment_load_context($mysqli, $ASSESSMENT_ID);
    t(
        'T24 Edit blocked while pending TL approval',
        rbac_can_edit_vrm_assessment($REVIEWER_USER, $ctxPend) === false
    );
    t(
        'T25 Reviewer cannot final-approve',
        rbac_can_vrm_review_approval($REVIEWER_USER, $ctxPend) === false
    );
    t(
        'T26 Admin cannot final-approve without TL assignment',
        rbac_can_vrm_review_approval($ADMIN_ID, $ctxPend) === false
    );

    // --- Return path ---
    $ret = vrm_team_leader_return_to_reviewer($mysqli, $ASSESSMENT_ID, $TL_USER, 'P11SEC-return');
    t('T27 TL return_to_reviewer', !empty($ret['success']), $ret['error'] ?? 'ok');
    t(
        'T28 Status IN_REVIEW after return',
        p11_status($pdo, $ASSESSMENT_ID) === VRM_STATUS_IN_REVIEW,
        p11_status($pdo, $ASSESSMENT_ID)
    );
    $revSt = (string) $pdo->query(
        "SELECT status FROM vrm_assessment_assignments
         WHERE assessment_id={$ASSESSMENT_ID} AND assigned_role='REVIEWER'
         ORDER BY id DESC LIMIT 1"
    )->fetchColumn();
    t('T29 Reviewer reopened IN_PROGRESS', $revSt === VRM_ASSIGN_STATUS_IN_PROGRESS, $revSt);
    t(
        'T30 Audit VRM_REVIEW_RETURNED',
        p11_audit_count($pdo, $ASSESSMENT_ID, 'VRM_REVIEW_RETURNED') >= 1
    );

    // --- Re-submit + Approve ---
    $resub = vrm_complete_review($mysqli, $ASSESSMENT_ID, $REVIEWER_USER, 'P11SEC-resub');
    t('T31 Reviewer re-submit', !empty($resub['success']), $resub['error'] ?? 'ok');

    $outAppr = $OUTSIDE_USER > 0
        ? vrm_team_leader_final_approve($mysqli, $ASSESSMENT_ID, $OUTSIDE_USER, 'P11SEC-out-appr')
        : ['success' => true, 'code' => 0];
    t(
        'T32 Outsider cannot final-approve',
        $OUTSIDE_USER > 0 && empty($outAppr['success']) && (int) ($outAppr['code'] ?? 0) === 403
    );
    t(
        'T33 VRM_SECURITY_DENIED present',
        p11_audit_count($pdo, $ASSESSMENT_ID, 'VRM_SECURITY_DENIED') >= 1
    );

    $appr = vrm_team_leader_final_approve($mysqli, $ASSESSMENT_ID, $TL_USER, 'P11SEC-approve');
    t('T34 TL final_approve', !empty($appr['success']), $appr['error'] ?? 'ok');
    t(
        'T35 Status FINAL_APPROVED',
        p11_status($pdo, $ASSESSMENT_ID) === VRM_STATUS_FINAL_APPROVED,
        p11_status($pdo, $ASSESSMENT_ID)
    );
    t(
        'T36 Audit VRM_FINAL_APPROVED',
        p11_audit_count($pdo, $ASSESSMENT_ID, 'VRM_FINAL_APPROVED') >= 1
    );

    $ctxFinal = vrm_assessment_load_context($mysqli, $ASSESSMENT_ID);
    t(
        'T37 Edit blocked after FINAL_APPROVED',
        rbac_can_edit_vrm_assessment($REVIEWER_USER, $ctxFinal) === false
        && vrm_assessment_is_approved_or_later(VRM_STATUS_FINAL_APPROVED)
    );

    $again = vrm_team_leader_final_approve($mysqli, $ASSESSMENT_ID, $TL_USER, 'P11SEC-again');
    t(
        'T38 Approve again → 400',
        empty($again['success']) && (int) ($again['code'] ?? 0) === 400
    );

    // --- API surface presence ---
    $apiRoot = realpath(__DIR__ . '/../api/vrm') ?: '';
    foreach ([
        'send_to_team_leader.php',
        'approve_review.php',
        'submit_review.php',
        'assign_reviewer.php',
        'return_review.php',
    ] as $ep) {
        t("API {$ep} exists", is_readable($apiRoot . '/' . $ep));
    }
} catch (Throwable $e) {
    t('exception-free run', false, $e->getMessage());
} finally {
    $cleanup();
    mysqli_close($mysqli);
    db_close($pdo);
}

echo "\n=== SUMMARY ===\n";
echo "PASS={$pass} FAIL={$fail} TOTAL=" . ($pass + $fail) . "\n";
exit($fail > 0 ? 1 : 0);
