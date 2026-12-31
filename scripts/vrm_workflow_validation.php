<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * VRM Phase 12.1 workflow validation harness (VrmWorkflowService).
 *
 * Expected:
 *   Draft → ASSIGNED_TO_TEAM_LEADER → IN_REVIEW → REVIEW_IN_PROGRESS
 *     → PENDING_TEAM_LEADER_APPROVAL → FINAL_APPROVED → REVIEW_IN_PROGRESS (reopen)
 *
 * Usage:
 *   docker exec mbrisk-web php /var/www/simplerisk/scripts/vrm_workflow_validation.php
 */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/../includes/config.php'));
require_once(realpath(__DIR__ . '/../includes/functions.php'));
require_once(realpath(__DIR__ . '/../includes/version.php'));
require_once(realpath(__DIR__ . '/../vrm/includes/vrm_rbac.php'));
require_once(realpath(__DIR__ . '/../vrm/includes/vrm_assignment_workflow.php'));
require_once(realpath(__DIR__ . '/../vrm/includes/vrm_assessment_lifecycle.php'));
require_once(realpath(__DIR__ . '/../vrm/includes/vrm_assessment_versioning.php'));
require_once(realpath(__DIR__ . '/../vrm/includes/vrm_audit.php'));
require_once(realpath(__DIR__ . '/../vrm/lib/VrmWorkflowService.php'));

$OWNER = 9;
$TL = 109;
$REVIEWER = 101;

$pass = 0;
$fail = 0;

function t(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo '[PASS] ' . $name . ($detail !== '' ? " — {$detail}" : '') . PHP_EOL;
    } else {
        $fail++;
        echo '[FAIL] ' . $name . ($detail !== '' ? " — {$detail}" : '') . PHP_EOL;
    }
}

function status_of(mysqli $db, int $id): string
{
    $stmt = mysqli_prepare($db, 'SELECT status FROM vendor_risk_assessments WHERE id = ? LIMIT 1');
    mysqli_stmt_bind_param($stmt, 'i', $id);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    mysqli_stmt_close($stmt);

    return (string) ($row['status'] ?? '');
}

function ctx_of(mysqli $db, int $id): array
{
    return vrm_assessment_load_context($db, $id) ?? ['id' => $id];
}

function log_count(mysqli $db, int $aid, string $action): int
{
    $stmt = mysqli_prepare(
        $db,
        'SELECT COUNT(*) AS c FROM vrm_workflow_logs
         WHERE assessment_id = ? AND action = ? AND to_status IS NOT NULL'
    );
    if ($stmt === false) {
        return 0;
    }
    mysqli_stmt_bind_param($stmt, 'is', $aid, $action);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $c = (int) (mysqli_fetch_assoc($res)['c'] ?? 0);
    mysqli_stmt_close($stmt);

    return $c;
}

echo "=== VRM Workflow Validation (VrmWorkflowService) ===\n";
echo 'APP_VERSION=' . APP_VERSION . PHP_EOL;

$db = mysqli_connect(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int) DB_PORT);
if (!$db) {
    fwrite(STDERR, "DB connect failed\n");
    exit(1);
}

vrm_ensure_assessment_lifecycle_status_enum();
$logsReady = VrmWorkflowService::ensureLogsTable($db);
$qLogs = mysqli_query($db, "SHOW TABLES LIKE 'vrm_workflow_logs'");
t('vrm_workflow_logs table ready', $logsReady && $qLogs && mysqli_num_rows($qLogs) > 0);

// --- Step 1: ENUM ---
$col = mysqli_fetch_assoc(mysqli_query($db, "SHOW COLUMNS FROM vendor_risk_assessments LIKE 'status'"));
$type = (string) ($col['Type'] ?? '');
$required = [
    'Draft',
    'ASSIGNED_TO_TEAM_LEADER',
    'IN_REVIEW',
    'REVIEW_IN_PROGRESS',
    'PENDING_TEAM_LEADER_APPROVAL',
    'FINAL_APPROVED',
];
foreach ($required as $st) {
    t('ENUM has ' . $st, strpos($type, "'" . $st . "'") !== false, $type);
}

// Create disposable assessment
$vendorId = 0;
$vr = mysqli_query($db, 'SELECT id FROM vendors ORDER BY id ASC LIMIT 1');
if ($vr && ($row = mysqli_fetch_assoc($vr))) {
    $vendorId = (int) $row['id'];
}
if ($vendorId <= 0) {
    fwrite(STDERR, "No vendor fixture\n");
    exit(1);
}

$name = 'WFVAL-' . gmdate('YmdHis');
$ins = mysqli_prepare(
    $db,
    "INSERT INTO vendor_risk_assessments (vendor_id, assessment_name, assessment_year, status, requested_by, created_at, updated_at)
     VALUES (?, ?, YEAR(CURDATE()), 'Draft', ?, NOW(), NOW())"
);
mysqli_stmt_bind_param($ins, 'isi', $vendorId, $name, $OWNER);
mysqli_stmt_execute($ins);
$aid = (int) mysqli_insert_id($db);
mysqli_stmt_close($ins);
t('Fixture assessment created', $aid > 0, 'id=' . $aid);

$cleanup = static function () use ($db, $aid): void {
    if ($aid <= 0) {
        return;
    }
    mysqli_query($db, "DELETE FROM vrm_workflow_logs WHERE assessment_id={$aid}");
    mysqli_query($db, "DELETE FROM vrm_approval_steps WHERE assessment_id={$aid}");
    mysqli_query($db, "DELETE FROM vrm_assessment_assignments WHERE assessment_id={$aid}");
    mysqli_query($db, "DELETE FROM vrm_assessment_versions WHERE assessment_id={$aid}");
    mysqli_query($db, "DELETE FROM vendor_risk_items WHERE assessment_id={$aid}");
    mysqli_query($db, "DELETE FROM audit_logs WHERE entity_type='vrm_assessment' AND entity_id={$aid}");
    mysqli_query($db, "DELETE FROM vendor_risk_assessments WHERE id={$aid}");
};

try {
    // Fixture risk item — Assign Team Leader requires at least one risk row.
    $riskIns = mysqli_prepare(
        $db,
        "INSERT INTO vendor_risk_items
            (assessment_id, title, description, inherent_impact, inherent_likelihood,
             current_impact, current_likelihood, residual_impact, residual_likelihood, status)
         VALUES (?, 'WFVAL risk', 'Workflow validation fixture', 1, 1, 1, 1, 1, 1, 'Open')"
    );
    mysqli_stmt_bind_param($riskIns, 'i', $aid);
    mysqli_stmt_execute($riskIns);
    mysqli_stmt_close($riskIns);
    t('Fixture risk item', vrm_assessment_risk_item_count($db, $aid) > 0, 'count=' . vrm_assessment_risk_item_count($db, $aid));

    // 1. Owner assign TL → ASSIGNED_TO_TEAM_LEADER
    $r = VrmWorkflowService::transition($db, ctx_of($db, $aid), 'assign_team_leader', $OWNER, [
        'user_id' => $TL,
        'notes' => 'wfval-tl',
    ]);
    t('1 Owner assign TL', !empty($r['success']), json_encode($r['error'] ?? null));
    t('1 status ASSIGNED_TO_TEAM_LEADER', status_of($db, $aid) === 'ASSIGNED_TO_TEAM_LEADER', status_of($db, $aid));
    t('1 workflow log assign_team_leader', log_count($db, $aid, 'assign_team_leader') > 0);

    // 2. Owner assign reviewer → 403
    $r = VrmWorkflowService::transition($db, ctx_of($db, $aid), 'assign_reviewer', $OWNER, [
        'user_id' => $REVIEWER,
        'notes' => 'wfval-owner-rev',
    ]);
    t('2 Owner assign reviewer → 403', empty($r['success']) && (int) ($r['code'] ?? 0) === 403, json_encode($r));

    // 3. Owner approve → 403
    $r = VrmWorkflowService::transition($db, ctx_of($db, $aid), 'approve', $OWNER, [
        'comment' => 'wfval-owner-appr',
    ]);
    t('3 Owner approve → 403', empty($r['success']) && (int) ($r['code'] ?? 0) === 403, json_encode($r));

    // Send to TL → IN_REVIEW (hard guarantee)
    $r = VrmWorkflowService::transition($db, ctx_of($db, $aid), 'send_to_team_leader', $OWNER, [
        'notes' => 'wfval-send',
    ]);
    t('Send to TL', !empty($r['success']), json_encode($r['error'] ?? null));
    t('Send status IN_REVIEW', status_of($db, $aid) === 'IN_REVIEW', status_of($db, $aid));
    t('Send to_status field IN_REVIEW', ($r['to_status'] ?? '') === 'IN_REVIEW', json_encode($r));
    t('workflow log send_to_team_leader', log_count($db, $aid, 'send_to_team_leader') > 0);

    // Allowed actions for TL at IN_REVIEW includes assign_reviewer
    $allowedTl = VrmWorkflowService::allowedActions($db, ctx_of($db, $aid), $TL);
    t('TL allowed assign_reviewer at IN_REVIEW', in_array('assign_reviewer', $allowedTl, true), json_encode($allowedTl));

    // 4. TL assign reviewer → REVIEW_IN_PROGRESS
    $r = VrmWorkflowService::transition($db, ctx_of($db, $aid), 'assign_reviewer', $TL, [
        'user_id' => $REVIEWER,
        'notes' => 'wfval-rev',
    ]);
    t('4 TL assign reviewer', !empty($r['success']), json_encode($r['error'] ?? null));
    t('4 status REVIEW_IN_PROGRESS', status_of($db, $aid) === 'REVIEW_IN_PROGRESS', status_of($db, $aid));
    t('workflow log assign_reviewer', log_count($db, $aid, 'assign_reviewer') > 0);

    // Start (helper; not a state-machine primary action)
    $r = vrm_start_review($db, $aid, $REVIEWER, 'wfval-start');
    t('Reviewer start', !empty($r['success']), json_encode($r['error'] ?? null));

    // 5. Reviewer submit → PENDING_TEAM_LEADER_APPROVAL
    $r = VrmWorkflowService::transition($db, ctx_of($db, $aid), 'submit_review', $REVIEWER, [
        'notes' => 'wfval-submit',
    ]);
    t('5 Reviewer submit', !empty($r['success']), json_encode($r['error'] ?? null));
    t('5 status PENDING_TEAM_LEADER_APPROVAL', status_of($db, $aid) === 'PENDING_TEAM_LEADER_APPROVAL', status_of($db, $aid));
    t('workflow log submit_review', log_count($db, $aid, 'submit_review') > 0);

    // 6. Reviewer approve → 403
    $r = VrmWorkflowService::transition($db, ctx_of($db, $aid), 'approve', $REVIEWER, [
        'comment' => 'wfval-rev-appr',
    ]);
    t('6 Reviewer approve → 403', empty($r['success']) && (int) ($r['code'] ?? 0) === 403, json_encode($r));

    // 7. TL approve → FINAL_APPROVED
    $r = VrmWorkflowService::transition($db, ctx_of($db, $aid), 'approve', $TL, [
        'comment' => 'wfval-tl-appr',
    ]);
    t('7 TL approve', !empty($r['success']), json_encode($r['error'] ?? null));
    t('7 status FINAL_APPROVED', status_of($db, $aid) === 'FINAL_APPROVED', status_of($db, $aid));
    t('workflow log approve', log_count($db, $aid, 'approve') > 0);

    $editOk = vrm_assessment_status_allows_item_edit('FINAL_APPROVED');
    t('10 Edit after FINAL without reopen → BLOCK', $editOk === false);

    $ctx = ctx_of($db, $aid);
    t('Owner reopen RBAC denied', !rbac_can_reopen_vrm_assessment($OWNER, $ctx));

    // Wrong-status send after FINAL → 400
    $r = VrmWorkflowService::transition($db, $ctx, 'send_to_team_leader', $OWNER, []);
    t('Send after FINAL → 400', empty($r['success']) && (int) ($r['code'] ?? 0) === 400, json_encode($r));

    // 8. TL reopen → REVIEW_IN_PROGRESS
    $r = VrmWorkflowService::transition($db, ctx_of($db, $aid), 'reopen', $TL, [
        'notes' => 'wfval-reopen',
    ]);
    t('8 TL reopen', !empty($r['success']), json_encode($r['error'] ?? null));
    t('8 status REVIEW_IN_PROGRESS', status_of($db, $aid) === 'REVIEW_IN_PROGRESS', status_of($db, $aid));
    t('workflow log reopen', log_count($db, $aid, 'reopen') > 0);

    $tlActive = vrm_get_active_assignment($db, $aid, 'TEAM_LEADER');
    $revActive = vrm_get_active_assignment($db, $aid, 'REVIEWER');
    t('8 TL assignment remains active', $tlActive !== null && (int) ($tlActive['assigned_user_id'] ?? 0) === $TL);
    t('8 Reviewer assignment remains active', $revActive !== null && (int) ($revActive['assigned_user_id'] ?? 0) === $REVIEWER);

    t('9 Reviewer edit after reopen allowed', vrm_assessment_status_allows_item_edit(status_of($db, $aid)));

    $audits = [
        'VRM_TEAM_LEADER_ASSIGNED',
        'VRM_SENT_TO_TEAM_LEADER',
        'VRM_REVIEWER_ASSIGNED',
        'VRM_REVIEW_SUBMITTED',
        'VRM_FINAL_APPROVED',
        'VRM_TEAM_LEADER_APPROVED',
        'VRM_ASSESSMENT_FINALIZED',
        'VRM_ASSESSMENT_REOPENED',
    ];
    foreach ($audits as $a) {
        $q = mysqli_query(
            $db,
            "SELECT COUNT(*) c FROM audit_logs
             WHERE entity_type='vrm_assessment' AND entity_id={$aid} AND action_type='" . mysqli_real_escape_string($db, $a) . "'"
        );
        $c = (int) (mysqli_fetch_assoc($q)['c'] ?? 0);
        t('Audit ' . $a, $c > 0, 'count=' . $c);
    }
} finally {
    $cleanup();
}

echo PHP_EOL . "Result: {$pass} passed, {$fail} failed" . PHP_EOL;
exit($fail > 0 ? 1 : 0);
