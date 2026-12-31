<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Phase 11.4 — Reviewer submit → PENDING_TEAM_LEADER_APPROVAL + TEAM_LEAD step.
 *
 * docker exec mbrisk-web php /var/www/simplerisk/scripts/vrm_phase11_4_reviewer_submit.php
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

echo "=== Phase 11.4 Reviewer Submit ===\n";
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
         WHERE assessment_id = {$ASSESSMENT_ID} AND notes LIKE 'P114-%'"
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
           AND action_type IN ('VRM_REVIEW_SUBMITTED','VRM_REVIEW_COMPLETED','VRM_REVIEW_STARTED')
           AND created_at >= (NOW() - INTERVAL 1 HOUR)"
    );
    $status = $pdo->quote((string) ($snap['status'] ?? 'Draft'));
    $ver = (int) ($snap['current_version_no'] ?? 1);
    $pdo->exec(
        "UPDATE vendor_risk_assessments
         SET status={$status}, current_version_no={$ver}
         WHERE id={$ASSESSMENT_ID}"
    );
};

try {
    t('APP_VERSION >= 20260776-001', version_compare(APP_VERSION, '20260776-001', '>='), APP_VERSION);
    t('API file exists', is_readable(realpath(__DIR__ . '/../api/vrm/submit_review.php') ?: ''));
    t('vrm_seed_team_leader_final_approval_step exists', function_exists('vrm_seed_team_leader_final_approval_step'));
    t('VRM_REVIEW_SUBMITTED constant', VRM_AUDIT_ACTION_REVIEW_SUBMITTED === 'VRM_REVIEW_SUBMITTED');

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

    $tl = vrm_assign_team_leader($mysqli, $ASSESSMENT_ID, $TL_USER, $ADMIN_ID, 'P114-tl');
    t('assign TL', !empty($tl['success']), $tl['error'] ?? 'ok');

    $sent = vrm_send_to_team_leader($mysqli, $ASSESSMENT_ID, $ownerId, 'P114-send');
    t('send_to_team_leader', !empty($sent['success']), $sent['error'] ?? 'ok');

    $rev = vrm_assign_reviewer($mysqli, $ASSESSMENT_ID, $REVIEWER_USER, $TL_USER, 'P114-rev');
    t('TL assign reviewer', !empty($rev['success']), $rev['error'] ?? 'ok');

    $started = vrm_start_review($mysqli, $ASSESSMENT_ID, $REVIEWER_USER, 'P114-start');
    t('reviewer start_review', !empty($started['success']), $started['error'] ?? 'ok');

    $status = (string) $pdo->query(
        "SELECT status FROM vendor_risk_assessments WHERE id={$ASSESSMENT_ID}"
    )->fetchColumn();
    t('status IN_REVIEW after start', $status === VRM_STATUS_IN_REVIEW, $status);

    $ctxInReview = vrm_assessment_load_context($mysqli, $ASSESSMENT_ID);
    t(
        'assigned reviewer can edit IN_REVIEW',
        rbac_can_edit_vrm_assessment($REVIEWER_USER, $ctxInReview) === true
    );

    $outsider = 0;
    $candidates = $pdo->query(
        'SELECT value FROM user WHERE enabled = 1 ORDER BY value DESC LIMIT 80'
    )->fetchAll(PDO::FETCH_COLUMN);
    foreach ($candidates as $uid) {
        $uid = (int) $uid;
        if (in_array($uid, [$REVIEWER_USER, $TL_USER, $ADMIN_ID, $ownerId], true)) {
            continue;
        }
        if (tprm_has_access($uid) || rbac_can($uid, 'system_admin') || rbac_can($uid, 'vrm.template.admin')) {
            continue;
        }
        if (rbac_can_review_vrm_assessment($uid, $ctxInReview)) {
            continue;
        }
        $outsider = $uid;
        break;
    }
    t('found non-privileged outsider', $outsider > 0, 'uid=' . $outsider);
    t(
        'non-reviewer cannot edit IN_REVIEW',
        $outsider > 0 && rbac_can_edit_vrm_assessment($outsider, $ctxInReview) === false
    );

    // TL is not the reviewer — complete_review must fail
    $tlComplete = vrm_complete_review($mysqli, $ASSESSMENT_ID, $TL_USER, 'P114-tl-complete');
    t(
        'non-reviewer complete → fail',
        empty($tlComplete['success']),
        'code=' . ($tlComplete['code'] ?? '?')
    );

    $verBefore = (int) $pdo->query(
        "SELECT current_version_no FROM vendor_risk_assessments WHERE id={$ASSESSMENT_ID}"
    )->fetchColumn();

    $done = vrm_complete_review($mysqli, $ASSESSMENT_ID, $REVIEWER_USER, 'P114-submit');
    t('reviewer complete_review → PASS', !empty($done['success']), $done['error'] ?? 'ok');

    $status = (string) $pdo->query(
        "SELECT status FROM vendor_risk_assessments WHERE id={$ASSESSMENT_ID}"
    )->fetchColumn();
    t(
        'status PENDING_TEAM_LEADER_APPROVAL',
        $status === VRM_STATUS_PENDING_TEAM_LEADER_APPROVAL,
        $status
    );

    $step = $pdo->query(
        "SELECT approver_role, approver_user_id, status, step_order
         FROM vrm_approval_steps
         WHERE assessment_id={$ASSESSMENT_ID}
         ORDER BY step_order ASC LIMIT 1"
    )->fetch(PDO::FETCH_ASSOC);
    t('TEAM_LEAD step created', is_array($step) && strtoupper((string) ($step['approver_role'] ?? '')) === 'TEAM_LEAD');
    t('step status PENDING', is_array($step) && strtoupper((string) ($step['status'] ?? '')) === 'PENDING');
    t(
        'step bound to TL user',
        is_array($step) && (int) ($step['approver_user_id'] ?? 0) === $TL_USER,
        'uid=' . ($step['approver_user_id'] ?? '?')
    );

    $audit = (int) $pdo->query(
        "SELECT COUNT(*) FROM audit_logs
         WHERE entity_id={$ASSESSMENT_ID}
           AND action_type='VRM_REVIEW_SUBMITTED'
           AND created_at >= (NOW() - INTERVAL 10 MINUTE)"
    )->fetchColumn();
    t('audit VRM_REVIEW_SUBMITTED', $audit >= 1, 'count=' . $audit);

    $verAfter = (int) $pdo->query(
        "SELECT current_version_no FROM vendor_risk_assessments WHERE id={$ASSESSMENT_ID}"
    )->fetchColumn();
    t('version snapshot advanced or kept', $verAfter >= $verBefore, "before={$verBefore} after={$verAfter}");

    $ctxPending = vrm_assessment_load_context($mysqli, $ASSESSMENT_ID);
    t(
        'edit blocked after PENDING_TEAM_LEADER_APPROVAL',
        rbac_can_edit_vrm_assessment($REVIEWER_USER, $ctxPending) === false
        && !vrm_assessment_status_allows_item_edit(VRM_STATUS_PENDING_TEAM_LEADER_APPROVAL)
    );

    // --- Legacy dual-path: Assigned → Under_Review → Review_Completed (no Phase 11 pending) ---
    mysqli_query(
        $mysqli,
        "UPDATE vrm_assessment_assignments
         SET status='COMPLETED', completed_at=CURRENT_TIMESTAMP
         WHERE assessment_id={$ASSESSMENT_ID}
           AND status IN ('ASSIGNED','ACCEPTED','IN_PROGRESS')"
    );
    mysqli_query($mysqli, "DELETE FROM vrm_approval_steps WHERE assessment_id={$ASSESSMENT_ID}");
    mysqli_query($mysqli, "UPDATE vendor_risk_assessments SET status='Draft' WHERE id={$ASSESSMENT_ID}");

    $tl2 = vrm_assign_team_leader($mysqli, $ASSESSMENT_ID, $TL_USER, $ADMIN_ID, 'P114-leg-tl');
    t('legacy fixture assign TL', !empty($tl2['success']), $tl2['error'] ?? 'ok');
    // Skip send_to_team_leader — leave Assigned after reviewer assign
    $rev2 = vrm_assign_reviewer($mysqli, $ASSESSMENT_ID, $REVIEWER_USER, $TL_USER, 'P114-leg-rev');
    t('legacy fixture assign reviewer', !empty($rev2['success']), $rev2['error'] ?? 'ok');

    $start2 = vrm_start_review($mysqli, $ASSESSMENT_ID, $REVIEWER_USER, 'P114-leg-start');
    t('legacy start_review', !empty($start2['success']), $start2['error'] ?? 'ok');
    $st2 = (string) $pdo->query(
        "SELECT status FROM vendor_risk_assessments WHERE id={$ASSESSMENT_ID}"
    )->fetchColumn();
    t('legacy status Under_Review', $st2 === VRM_STATUS_UNDER_REVIEW, $st2);

    $done2 = vrm_complete_review($mysqli, $ASSESSMENT_ID, $REVIEWER_USER, 'P114-leg-done');
    t('legacy complete_review', !empty($done2['success']), $done2['error'] ?? 'ok');
    $st3 = (string) $pdo->query(
        "SELECT status FROM vendor_risk_assessments WHERE id={$ASSESSMENT_ID}"
    )->fetchColumn();
    t('legacy status Review_Completed', $st3 === VRM_STATUS_REVIEW_COMPLETED, $st3);

    $legacySteps = (int) $pdo->query(
        "SELECT COUNT(*) FROM vrm_approval_steps WHERE assessment_id={$ASSESSMENT_ID}"
    )->fetchColumn();
    t('legacy path does not seed TL approval step', $legacySteps === 0, 'steps=' . $legacySteps);
} catch (Throwable $e) {
    t('exception-free run', false, $e->getMessage());
} finally {
    $cleanup();
    mysqli_close($mysqli);
    db_close($pdo);
}

echo "=== RESULT: {$pass} PASS / {$fail} FAIL ===\n";
exit($fail > 0 ? 1 : 0);
