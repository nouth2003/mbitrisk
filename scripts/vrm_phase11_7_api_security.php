<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Phase 11.7 — API security hardening + VRM_SECURITY_DENIED.
 *
 * docker exec mbrisk-web php /var/www/simplerisk/scripts/vrm_phase11_7_api_security.php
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
$OTHER_ASSESSMENT_ID = 43;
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

function p117_audit_count($pdo, int $aid, string $sinceSql = '(NOW() - INTERVAL 15 MINUTE)'): int
{
    return (int) $pdo->query(
        "SELECT COUNT(*) FROM audit_logs
         WHERE entity_id={$aid}
           AND action_type='VRM_SECURITY_DENIED'
           AND created_at >= {$sinceSql}"
    )->fetchColumn();
}

echo "=== Phase 11.7 API Security Hardening ===\n";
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
         WHERE assessment_id = {$ASSESSMENT_ID} AND notes LIKE 'P117-%'"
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
           AND action_type='VRM_SECURITY_DENIED'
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
    t('APP_VERSION >= 20260779-001', version_compare(APP_VERSION, '20260779-001', '>='), APP_VERSION);
    t('vrm_audit_security_denied exists', function_exists('vrm_audit_security_denied'));
    t(
        'SECURITY_DENIED in audit action types',
        in_array(VRM_AUDIT_ACTION_SECURITY_DENIED, vrm_assignment_audit_action_types(), true)
    );

    $apiDir = realpath(__DIR__ . '/../api/vrm') ?: '';
    $endpoints = [
        'send_to_team_leader.php',
        'approve_review.php',
        'submit_review.php',
        'start_review.php',
        'assign_reviewer.php',
        'return_review.php',
        'send_for_approval.php',
    ];
    $missingBootstrap = [];
    foreach ($endpoints as $ep) {
        $src = (string) @file_get_contents($apiDir . '/' . $ep);
        if ($src === '' || !str_contains($src, 'api_secure_init')) {
            $missingBootstrap[] = $ep;
        }
        if ($src !== '' && !preg_match('/\brbac_can_|\bvrm_can_assign_reviewer\b|\bvrm_actor_is_active_reviewer\b/', $src)) {
            $missingBootstrap[] = $ep . '(no rbac gate)';
        }
    }
    t('Phase 11 APIs have api_secure_init + rbac gate', $missingBootstrap === [], implode(',', $missingBootstrap));

    // Scan: no check_admin in api/vrm
    $legacyHits = [];
    foreach (glob($apiDir . '/*.php') ?: [] as $file) {
        $src = (string) file_get_contents($file);
        if (preg_match('/\bcheck_admin\s*\(|\bcheck_permission\s*\(/', $src)) {
            $legacyHits[] = basename($file);
        }
    }
    t('api/vrm has no check_admin/check_permission', $legacyHits === [], implode(',', $legacyHits));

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

    $before = p117_audit_count($pdo, $ASSESSMENT_ID);

    // Non-owner send_to → 403 + SECURITY_DENIED
    vrm_assign_team_leader($mysqli, $ASSESSMENT_ID, $TL_USER, $ADMIN_ID, 'P117-tl');
    $deniedSend = vrm_send_to_team_leader($mysqli, $ASSESSMENT_ID, $REVIEWER_USER, 'P117-deny-send');
    t(
        'non-owner send_to_team_leader → 403',
        empty($deniedSend['success']) && (int) ($deniedSend['code'] ?? 0) === 403,
        'code=' . ($deniedSend['code'] ?? '?')
    );
    $afterSend = p117_audit_count($pdo, $ASSESSMENT_ID);
    t('VRM_SECURITY_DENIED audited for send_to deny', $afterSend > $before, "before={$before} after={$afterSend}");

    // Owner send OK
    $sent = vrm_send_to_team_leader($mysqli, $ASSESSMENT_ID, $ownerId, 'P117-send');
    t('owner send_to_team_leader → PASS', !empty($sent['success']), $sent['error'] ?? 'ok');

    // send_for_approval blocked on Phase 11 status
    $blocked = vrm_submit_for_approval($mysqli, $ASSESSMENT_ID, $TL_USER, 'P117-legacy-block');
    t(
        'send_for_approval blocked on ASSIGNED_TO_TEAM_LEADER',
        empty($blocked['success']) && (int) ($blocked['code'] ?? 0) === 400,
        'code=' . ($blocked['code'] ?? '?') . ' err=' . ($blocked['error'] ?? '')
    );

    vrm_assign_reviewer($mysqli, $ASSESSMENT_ID, $REVIEWER_USER, $TL_USER, 'P117-rev');
    vrm_start_review($mysqli, $ASSESSMENT_ID, $REVIEWER_USER, 'P117-start');
    vrm_complete_review($mysqli, $ASSESSMENT_ID, $REVIEWER_USER, 'P117-submit');

    $st = (string) $pdo->query(
        "SELECT status FROM vendor_risk_assessments WHERE id={$ASSESSMENT_ID}"
    )->fetchColumn();
    t('fixture PENDING_TEAM_LEADER_APPROVAL', $st === VRM_STATUS_PENDING_TEAM_LEADER_APPROVAL, $st);

    $beforeAppr = p117_audit_count($pdo, $ASSESSMENT_ID);
    $denyApprove = vrm_team_leader_final_approve($mysqli, $ASSESSMENT_ID, $REVIEWER_USER, 'P117-deny-appr');
    t(
        'non-TL approve_review → 403',
        empty($denyApprove['success']) && (int) ($denyApprove['code'] ?? 0) === 403
    );
    $afterAppr = p117_audit_count($pdo, $ASSESSMENT_ID);
    t('VRM_SECURITY_DENIED audited for approve deny', $afterAppr > $beforeAppr);

    // Cross-assessment: reviewer cannot complete on other assessment
    $cross = vrm_complete_review($mysqli, $OTHER_ASSESSMENT_ID, $REVIEWER_USER, 'P117-cross');
    t(
        'cross-assessment submit_review → deny',
        empty($cross['success']) && in_array((int) ($cross['code'] ?? 0), [403, 404], true),
        'code=' . ($cross['code'] ?? '?')
    );

    // TL cannot start review without REVIEWER assignment
    $tlStart = vrm_start_review($mysqli, $ASSESSMENT_ID, $TL_USER, 'P117-tl-start');
    t(
        'TL start_review without reviewer assignment → deny',
        empty($tlStart['success']),
        'code=' . ($tlStart['code'] ?? '?')
    );

    // Dedup: calling helper twice with same key writes once
    $beforeDedup = p117_audit_count($pdo, $ASSESSMENT_ID);
    vrm_audit_security_denied($REVIEWER_USER, 'p117_dedup_test', $ASSESSMENT_ID, ['reason' => 'dedup']);
    vrm_audit_security_denied($REVIEWER_USER, 'p117_dedup_test', $ASSESSMENT_ID, ['reason' => 'dedup']);
    $afterDedup = p117_audit_count($pdo, $ASSESSMENT_ID);
    t('security_denied helper dedups per request', ($afterDedup - $beforeDedup) === 1, 'delta=' . ($afterDedup - $beforeDedup));

    // Happy path still works
    $ok = vrm_team_leader_final_approve($mysqli, $ASSESSMENT_ID, $TL_USER, 'P117-approve');
    t('TL final approve still works', !empty($ok['success']), $ok['error'] ?? 'ok');
    $final = (string) $pdo->query(
        "SELECT status FROM vendor_risk_assessments WHERE id={$ASSESSMENT_ID}"
    )->fetchColumn();
    t('status FINAL_APPROVED', $final === VRM_STATUS_FINAL_APPROVED, $final);
} catch (Throwable $e) {
    t('exception-free run', false, $e->getMessage());
} finally {
    $cleanup();
    mysqli_close($mysqli);
    db_close($pdo);
}

echo "=== RESULT: {$pass} PASS / {$fail} FAIL ===\n";
exit($fail > 0 ? 1 : 0);
