<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Phase 11.3 — Owner send_to_team_leader tests.
 *
 * docker exec mbrisk-web php /var/www/simplerisk/scripts/vrm_phase11_3_send_to_team_leader.php
 */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/../includes/config.php'));
require_once(realpath(__DIR__ . '/../includes/functions.php'));
require_once(realpath(__DIR__ . '/../includes/version.php'));
require_once(realpath(__DIR__ . '/../vrm/includes/vrm_rbac.php'));
require_once(realpath(__DIR__ . '/../vrm/includes/vrm_assignment_workflow.php'));
require_once(realpath(__DIR__ . '/../vrm/includes/vrm_assessment_lifecycle.php'));
require_once(realpath(__DIR__ . '/../vrm/includes/vrm_audit.php'));
require_once(realpath(__DIR__ . '/../vrm/includes/vrm_approval_steps.php'));

$ASSESSMENT_ID = 44;
$ADMIN_ID = 9;
$TL_USER = 109;
$OUTSIDER = 0; // resolved at runtime: enabled user who cannot send_to_TL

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

echo "=== Phase 11.3 Send To Team Leader ===\n";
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
         WHERE assessment_id = {$ASSESSMENT_ID} AND notes LIKE 'P113-%'"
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
           AND action_type IN ('VRM_SENT_TO_TEAM_LEADER','VRM_SECURITY_DENIED')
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
    t('APP_VERSION >= 20260775-001', version_compare(APP_VERSION, '20260775-001', '>='), APP_VERSION);
    t('API file exists', is_readable(realpath(__DIR__ . '/../api/vrm/send_to_team_leader.php') ?: ''));
    t('vrm_send_to_team_leader exists', function_exists('vrm_send_to_team_leader'));

    mysqli_query($mysqli, "UPDATE vendor_risk_assessments SET status='Draft' WHERE id={$ASSESSMENT_ID}");
    mysqli_query(
        $mysqli,
        "UPDATE vrm_assessment_assignments
         SET status='COMPLETED', completed_at=CURRENT_TIMESTAMP
         WHERE assessment_id={$ASSESSMENT_ID}
           AND status IN ('ASSIGNED','ACCEPTED','IN_PROGRESS')"
    );

    $ctx = vrm_assessment_load_context($mysqli, $ASSESSMENT_ID);
    $ownerId = (int) ($ctx['requested_by'] ?? 0);
    if ($ownerId <= 0) {
        // Ensure owner for test: set requested_by to admin
        $pdo->exec("UPDATE vendor_risk_assessments SET requested_by={$ADMIN_ID} WHERE id={$ASSESSMENT_ID}");
        $ownerId = $ADMIN_ID;
        $ctx = vrm_assessment_load_context($mysqli, $ASSESSMENT_ID);
    }

    // Without TL assignment → 400
    $noTl = vrm_send_to_team_leader($mysqli, $ASSESSMENT_ID, $ownerId, 'P113-no-tl');
    t(
        'send without TL → 400',
        empty($noTl['success']) && (int) ($noTl['code'] ?? 0) === 400,
        'code=' . ($noTl['code'] ?? '?') . ' err=' . ($noTl['error'] ?? '')
    );

    $tl = vrm_assign_team_leader($mysqli, $ASSESSMENT_ID, $TL_USER, $ADMIN_ID, 'P113-tl');
    t('fixture assign TL', !empty($tl['success']), $tl['error'] ?? 'ok');
    $ctx = vrm_assessment_load_context($mysqli, $ASSESSMENT_ID);

    $notifAssign = (int) $pdo->query(
        "SELECT COUNT(*) FROM user_notifications
         WHERE user_id={$TL_USER}
           AND type='vrm_assignment'
           AND link LIKE '%id={$ASSESSMENT_ID}%'"
    )->fetchColumn();
    t('TL notified on assign', $notifAssign >= 1, 'count=' . $notifAssign);

    // Find a non-privileged actor (not owner/admin/tprm/assign-TL)
    $candidates = $pdo->query(
        'SELECT value FROM user WHERE enabled = 1 ORDER BY value DESC LIMIT 80'
    )->fetchAll(PDO::FETCH_COLUMN);
    foreach ($candidates as $uid) {
        $uid = (int) $uid;
        if ($uid === $ownerId || $uid === $ADMIN_ID || $uid === $TL_USER) {
            continue;
        }
        if (tprm_has_access($uid) || rbac_can($uid, 'system_admin')) {
            continue;
        }
        if (rbac_can_send_to_vrm_team_leader($uid, $ctx)) {
            continue;
        }
        $OUTSIDER = $uid;
        break;
    }
    t('found non-privileged outsider', $OUTSIDER > 0, 'uid=' . $OUTSIDER);

    $denied = ['success' => true, 'code' => 0];
    if ($OUTSIDER > 0) {
        $denied = vrm_send_to_team_leader($mysqli, $ASSESSMENT_ID, $OUTSIDER, 'P113-denied');
    }
    t(
        'non-owner send → 403',
        $OUTSIDER > 0 && empty($denied['success']) && (int) ($denied['code'] ?? 0) === 403,
        'code=' . ($denied['code'] ?? '?') . ' uid=' . $OUTSIDER
    );

    $stepsBefore = (int) $pdo->query(
        "SELECT COUNT(*) FROM vrm_approval_steps WHERE assessment_id={$ASSESSMENT_ID}"
    )->fetchColumn();

    $sent = vrm_send_to_team_leader($mysqli, $ASSESSMENT_ID, $ownerId, 'P113-send');
    t('owner send_to_team_leader → PASS', !empty($sent['success']), $sent['error'] ?? 'ok');

    $status = (string) $pdo->query(
        "SELECT status FROM vendor_risk_assessments WHERE id={$ASSESSMENT_ID}"
    )->fetchColumn();
    t('status is ASSIGNED_TO_TEAM_LEADER', $status === VRM_STATUS_ASSIGNED_TO_TEAM_LEADER, $status);

    $stepsAfter = (int) $pdo->query(
        "SELECT COUNT(*) FROM vrm_approval_steps WHERE assessment_id={$ASSESSMENT_ID}"
    )->fetchColumn();
    t('no approval steps created', $stepsAfter === $stepsBefore, "before={$stepsBefore} after={$stepsAfter}");

    $audit = (int) $pdo->query(
        "SELECT COUNT(*) FROM audit_logs
         WHERE entity_id={$ASSESSMENT_ID}
           AND action_type='VRM_SENT_TO_TEAM_LEADER'
           AND created_at >= (NOW() - INTERVAL 10 MINUTE)"
    )->fetchColumn();
    t('audit VRM_SENT_TO_TEAM_LEADER', $audit >= 1, 'count=' . $audit);

    // Idempotent / wrong-status guard
    $again = vrm_send_to_team_leader($mysqli, $ASSESSMENT_ID, $ownerId, 'P113-again');
    t(
        'second send from ASSIGNED_TO_TEAM_LEADER → 400',
        empty($again['success']) && (int) ($again['code'] ?? 0) === 400,
        'code=' . ($again['code'] ?? '?')
    );

    t(
        'rbac_can_send_to_vrm_team_leader for owner',
        rbac_can_send_to_vrm_team_leader($ownerId, $ctx) === true
    );
    t(
        'rbac_can_send_to_vrm_team_leader for outsider',
        rbac_can_send_to_vrm_team_leader($OUTSIDER, $ctx) === false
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
