<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Phase 11.5 — TL final approve → FINAL_APPROVED / return → IN_REVIEW.
 *
 * docker exec mbrisk-web php /var/www/simplerisk/scripts/vrm_phase11_5_tl_final_approve.php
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
$ADMIN_ID = 9;
$TL_USER = 109;
$REVIEWER_USER = 117;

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

/**
 * Drive assessment to PENDING_TEAM_LEADER_APPROVAL via Phase 11 path.
 */
function p115_seed_pending_tl(mysqli $mysqli, $pdo, int $aid, int $admin, int $tl, int $reviewer, int $owner): void
{
    mysqli_query($mysqli, "UPDATE vendor_risk_assessments SET status='Draft' WHERE id={$aid}");
    mysqli_query(
        $mysqli,
        "UPDATE vrm_assessment_assignments
         SET status='COMPLETED', completed_at=CURRENT_TIMESTAMP
         WHERE assessment_id={$aid}
           AND status IN ('ASSIGNED','ACCEPTED','IN_PROGRESS')"
    );
    mysqli_query($mysqli, "DELETE FROM vrm_approval_steps WHERE assessment_id={$aid}");

    vrm_assign_team_leader($mysqli, $aid, $tl, $admin, 'P115-tl');
    vrm_send_to_team_leader($mysqli, $aid, $owner, 'P115-send');
    vrm_assign_reviewer($mysqli, $aid, $reviewer, $tl, 'P115-rev');
    vrm_start_review($mysqli, $aid, $reviewer, 'P115-start');
    vrm_complete_review($mysqli, $aid, $reviewer, 'P115-submit');
}

echo "=== Phase 11.5 TL Final Approve / Return ===\n";
echo 'APP_VERSION=' . APP_VERSION . PHP_EOL;

$mysqli = mysqli_connect(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int) DB_PORT);
$pdo = db_open();

$snap = $pdo->query(
    "SELECT status, current_version_no, requested_by FROM vendor_risk_assessments WHERE id={$ASSESSMENT_ID}"
)->fetch(PDO::FETCH_ASSOC);

$cleanup = static function () use ($mysqli, $pdo, $ASSESSMENT_ID, $snap): void {
    mysqli_query(
        $mysqli,
        "DELETE FROM vrm_assessment_assignments
         WHERE assessment_id = {$ASSESSMENT_ID} AND notes LIKE 'P115-%'"
    );
    mysqli_query(
        $mysqli,
        "DELETE FROM vrm_approval_steps
         WHERE assessment_id = {$ASSESSMENT_ID}
           AND created_at >= (NOW() - INTERVAL 1 HOUR)"
    );
    mysqli_query(
        $mysqli,
        "DELETE FROM audit_logs
         WHERE entity_type='vrm_assessment' AND entity_id={$ASSESSMENT_ID}
           AND action_type IN (
             'VRM_FINAL_APPROVED','VRM_REVIEW_RETURNED','VRM_REVIEW_SUBMITTED','VRM_SECURITY_DENIED'
           )
           AND created_at >= (NOW() - INTERVAL 1 HOUR)"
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
    t('APP_VERSION >= 20260777-001', version_compare(APP_VERSION, '20260777-001', '>='), APP_VERSION);
    t('API approve_review exists', is_readable(realpath(__DIR__ . '/../api/vrm/approve_review.php') ?: ''));
    t('vrm_team_leader_final_approve exists', function_exists('vrm_team_leader_final_approve'));
    t('vrm_team_leader_return_to_reviewer exists', function_exists('vrm_team_leader_return_to_reviewer'));
    t('VRM_FINAL_APPROVED audit const', VRM_AUDIT_ACTION_FINAL_APPROVED === 'VRM_FINAL_APPROVED');

    $ctx0 = vrm_assessment_load_context($mysqli, $ASSESSMENT_ID);
    $ownerId = (int) ($ctx0['requested_by'] ?? 0);
    if ($ownerId <= 0) {
        $pdo->exec("UPDATE vendor_risk_assessments SET requested_by={$ADMIN_ID} WHERE id={$ASSESSMENT_ID}");
        $ownerId = $ADMIN_ID;
    }

    // --- Return path ---
    p115_seed_pending_tl($mysqli, $pdo, $ASSESSMENT_ID, $ADMIN_ID, $TL_USER, $REVIEWER_USER, $ownerId);
    $st = (string) $pdo->query(
        "SELECT status FROM vendor_risk_assessments WHERE id={$ASSESSMENT_ID}"
    )->fetchColumn();
    t('fixture pending TL approval', $st === VRM_STATUS_PENDING_TEAM_LEADER_APPROVAL, $st);

    $ctx = vrm_assessment_load_context($mysqli, $ASSESSMENT_ID);
    t('rbac TL can review_approval', rbac_can_vrm_review_approval($TL_USER, $ctx) === true);
    t('rbac reviewer cannot review_approval', rbac_can_vrm_review_approval($REVIEWER_USER, $ctx) === false);
    t('rbac admin cannot review_approval', rbac_can_vrm_review_approval($ADMIN_ID, $ctx) === false);

    $denied = vrm_team_leader_final_approve($mysqli, $ASSESSMENT_ID, $REVIEWER_USER, 'P115-deny');
    t(
        'non-TL approve → 403',
        empty($denied['success']) && (int) ($denied['code'] ?? 0) === 403,
        'code=' . ($denied['code'] ?? '?')
    );

    $returned = vrm_team_leader_return_to_reviewer($mysqli, $ASSESSMENT_ID, $TL_USER, 'P115-return');
    t('TL return_to_reviewer → PASS', !empty($returned['success']), $returned['error'] ?? 'ok');

    $st = (string) $pdo->query(
        "SELECT status FROM vendor_risk_assessments WHERE id={$ASSESSMENT_ID}"
    )->fetchColumn();
    t('status IN_REVIEW after return', $st === VRM_STATUS_IN_REVIEW, $st);

    $revSt = (string) $pdo->query(
        "SELECT status FROM vrm_assessment_assignments
         WHERE assessment_id={$ASSESSMENT_ID} AND assigned_role='REVIEWER'
         ORDER BY id DESC LIMIT 1"
    )->fetchColumn();
    t('reviewer reopened IN_PROGRESS', $revSt === VRM_ASSIGN_STATUS_IN_PROGRESS, $revSt);

    $pendingSteps = (int) $pdo->query(
        "SELECT COUNT(*) FROM vrm_approval_steps
         WHERE assessment_id={$ASSESSMENT_ID} AND status='PENDING'"
    )->fetchColumn();
    t('no PENDING approval steps after return', $pendingSteps === 0, 'count=' . $pendingSteps);

    $ctxIn = vrm_assessment_load_context($mysqli, $ASSESSMENT_ID);
    t(
        'reviewer can edit after return',
        rbac_can_edit_vrm_assessment($REVIEWER_USER, $ctxIn) === true
    );

    $auditRet = (int) $pdo->query(
        "SELECT COUNT(*) FROM audit_logs
         WHERE entity_id={$ASSESSMENT_ID}
           AND action_type='VRM_REVIEW_RETURNED'
           AND created_at >= (NOW() - INTERVAL 10 MINUTE)"
    )->fetchColumn();
    t('audit VRM_REVIEW_RETURNED', $auditRet >= 1, 'count=' . $auditRet);

    // Re-submit then approve
    $done = vrm_complete_review($mysqli, $ASSESSMENT_ID, $REVIEWER_USER, 'P115-resubmit');
    t('reviewer re-submit after return', !empty($done['success']), $done['error'] ?? 'ok');
    $st = (string) $pdo->query(
        "SELECT status FROM vendor_risk_assessments WHERE id={$ASSESSMENT_ID}"
    )->fetchColumn();
    t('pending again after re-submit', $st === VRM_STATUS_PENDING_TEAM_LEADER_APPROVAL, $st);

    $approved = vrm_team_leader_final_approve($mysqli, $ASSESSMENT_ID, $TL_USER, 'P115-approve');
    t('TL final_approve → PASS', !empty($approved['success']), $approved['error'] ?? 'ok');

    $st = (string) $pdo->query(
        "SELECT status FROM vendor_risk_assessments WHERE id={$ASSESSMENT_ID}"
    )->fetchColumn();
    t('status FINAL_APPROVED', $st === VRM_STATUS_FINAL_APPROVED, $st);

    $stepSt = (string) $pdo->query(
        "SELECT status FROM vrm_approval_steps
         WHERE assessment_id={$ASSESSMENT_ID}
         ORDER BY step_order ASC, id DESC LIMIT 1"
    )->fetchColumn();
    t('approval step APPROVED', strtoupper($stepSt) === 'APPROVED', $stepSt);

    $tlApprovedBy = (int) $pdo->query(
        "SELECT COALESCE(team_lead_approved_by,0) FROM vendor_risk_assessments WHERE id={$ASSESSMENT_ID}"
    )->fetchColumn();
    t('team_lead_approved_by = TL', $tlApprovedBy === $TL_USER, 'uid=' . $tlApprovedBy);

    $auditAppr = (int) $pdo->query(
        "SELECT COUNT(*) FROM audit_logs
         WHERE entity_id={$ASSESSMENT_ID}
           AND action_type='VRM_FINAL_APPROVED'
           AND created_at >= (NOW() - INTERVAL 10 MINUTE)"
    )->fetchColumn();
    t('audit VRM_FINAL_APPROVED', $auditAppr >= 1, 'count=' . $auditAppr);

    $ctxFinal = vrm_assessment_load_context($mysqli, $ASSESSMENT_ID);
    t(
        'edit blocked after FINAL_APPROVED',
        rbac_can_edit_vrm_assessment($REVIEWER_USER, $ctxFinal) === false
        && vrm_assessment_is_approved_or_later(VRM_STATUS_FINAL_APPROVED)
    );

    // Wrong-status guard
    $again = vrm_team_leader_final_approve($mysqli, $ASSESSMENT_ID, $TL_USER, 'P115-again');
    t(
        'approve again from FINAL_APPROVED → 400',
        empty($again['success']) && (int) ($again['code'] ?? 0) === 400,
        'code=' . ($again['code'] ?? '?')
    );
} catch (Throwable $e) {
    t('exception-free run', false, $e->getMessage());
} finally {
    $cleanup();
    mysqli_close($mysqli);
    db_close($pdo);
}

echo "=== RESULT: {$pass} PASS / {$fail} FAIL ===\n";
exit($fail > 0 ? 1 : 0);
