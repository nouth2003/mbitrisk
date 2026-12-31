<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Phase 9 — VRM Assignment Workflow security test matrix.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/scripts/vrm_phase9_security_matrix.php
 *
 * Uses disposable fixtures on assessment 44; restores state on exit.
 */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/../includes/config.php'));
require_once(realpath(__DIR__ . '/../includes/functions.php'));
require_once(realpath(__DIR__ . '/../vrm/includes/vrm_rbac.php'));
require_once(realpath(__DIR__ . '/../vrm/includes/vrm_assignment_workflow.php'));
require_once(realpath(__DIR__ . '/../vrm/includes/vrm_assessment_editable.php'));
require_once(realpath(__DIR__ . '/../vrm/includes/vrm_assessment_lifecycle.php'));
require_once(realpath(__DIR__ . '/../vrm/includes/vrm_assessment_versioning.php'));
require_once(realpath(__DIR__ . '/../vrm/includes/vrm_assessment_submit_rules.php'));
require_once(realpath(__DIR__ . '/../vrm/includes/vrm_audit.php'));

$ASSESSMENT_ID = 44;
$ADMIN_ID = 9;
$TEAM_LEAD_USER = 109;   // TEAM_LEAD on overlapping teams (also used as actor for assign)
$OUTSIDE_USER = 119;     // enabled user with no team membership (outside assessment teams)
$REVIEWER_USER = 117;    // non-admin, in assessment team scope via user_to_team
$VIEWER_USER = 117;

$results = [];
$pass = 0;
$fail = 0;

function p9_assert(string $name, bool $ok, string $detail = ''): void
{
    global $results, $pass, $fail;
    $results[] = [
        'name' => $name,
        'ok' => $ok,
        'detail' => $detail,
    ];
    if ($ok) {
        $pass++;
        echo "[PASS] {$name}" . ($detail !== '' ? " — {$detail}" : '') . PHP_EOL;
    } else {
        $fail++;
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . PHP_EOL;
    }
}

$mysqli = mysqli_connect(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int) DB_PORT);
if ($mysqli === false) {
    fwrite(STDERR, "DB connect failed\n");
    exit(1);
}

$pdo = db_open();

// Snapshot assessment + items for restore.
$snapAssessment = $pdo->query(
    "SELECT * FROM vendor_risk_assessments WHERE id = {$ASSESSMENT_ID}"
)->fetch(PDO::FETCH_ASSOC);
if (!$snapAssessment) {
    fwrite(STDERR, "Assessment {$ASSESSMENT_ID} missing\n");
    exit(1);
}
$snapItems = $pdo->query(
    "SELECT id, due_date, owner, control, mitigation FROM vendor_risk_items WHERE assessment_id = {$ASSESSMENT_ID}"
)->fetchAll(PDO::FETCH_ASSOC);

$fixtureAssignmentIds = [];
$auditMarker = 'P9SEC-' . gmdate('YmdHis');

$cleanup = function () use (
    $mysqli,
    $pdo,
    $ASSESSMENT_ID,
    $snapAssessment,
    $snapItems,
    &$fixtureAssignmentIds
): void {
    if ($fixtureAssignmentIds !== []) {
        $in = implode(',', array_map('intval', $fixtureAssignmentIds));
        mysqli_query($mysqli, "DELETE FROM vrm_assessment_assignments WHERE id IN ({$in})");
    }
    mysqli_query(
        $mysqli,
        "DELETE FROM vrm_assessment_assignments
         WHERE assessment_id = {$ASSESSMENT_ID}
           AND notes LIKE 'P9SEC-%'"
    );
    mysqli_query(
        $mysqli,
        "DELETE FROM vrm_assessment_versions
         WHERE assessment_id = {$ASSESSMENT_ID}
           AND created_at >= (NOW() - INTERVAL 1 HOUR)
           AND reason IN ('REVIEWER_EDIT','REVIEW_COMPLETED','APPROVED','REOPEN','INITIAL')"
    );
    mysqli_query(
        $mysqli,
        "DELETE FROM audit_logs
         WHERE entity_type = 'vrm_assessment'
           AND entity_id = {$ASSESSMENT_ID}
           AND created_at >= (NOW() - INTERVAL 1 HOUR)
           AND (
             action_type LIKE 'VRM_%'
             OR new_value LIKE '%P9SEC-%'
           )"
    );

    $status = $pdo->quote((string) $snapAssessment['status']);
    $ver = (int) ($snapAssessment['current_version_no'] ?? 1);
    $pdo->exec(
        "UPDATE vendor_risk_assessments SET
            status = {$status},
            current_version_no = {$ver},
            team_lead_approved_by = " . ($snapAssessment['team_lead_approved_by'] === null ? 'NULL' : (int) $snapAssessment['team_lead_approved_by']) . ",
            team_lead_approved_at = " . ($snapAssessment['team_lead_approved_at'] === null ? 'NULL' : $pdo->quote((string) $snapAssessment['team_lead_approved_at'])) . ",
            submitted_by = " . ($snapAssessment['submitted_by'] === null ? 'NULL' : (int) $snapAssessment['submitted_by']) . ",
            submitted_at = " . ($snapAssessment['submitted_at'] === null ? 'NULL' : $pdo->quote((string) $snapAssessment['submitted_at'])) . ",
            rejection_reason = " . ($snapAssessment['rejection_reason'] === null ? 'NULL' : $pdo->quote((string) $snapAssessment['rejection_reason'])) . "
         WHERE id = {$ASSESSMENT_ID}"
    );

    foreach ($snapItems as $item) {
        $id = (int) $item['id'];
        $due = $item['due_date'] === null ? 'NULL' : $pdo->quote((string) $item['due_date']);
        $owner = $item['owner'] === null ? 'NULL' : $pdo->quote((string) $item['owner']);
        $control = $item['control'] === null ? 'NULL' : $pdo->quote((string) $item['control']);
        $mitigation = $item['mitigation'] === null ? 'NULL' : $pdo->quote((string) $item['mitigation']);
        $pdo->exec(
            "UPDATE vendor_risk_items SET
                due_date = {$due},
                owner = {$owner},
                control = {$control},
                mitigation = {$mitigation}
             WHERE id = {$id}"
        );
    }
};

echo "=== VRM Phase 9 Security Matrix ===\n";
echo "assessment={$ASSESSMENT_ID} admin={$ADMIN_ID} tl={$TEAM_LEAD_USER} reviewer={$REVIEWER_USER} outside={$OUTSIDE_USER}\n\n";

try {
// Ensure baseline Draft
mysqli_query(
    $mysqli,
    "UPDATE vendor_risk_assessments
     SET status = 'Draft', current_version_no = 1,
         team_lead_approved_by = NULL, team_lead_approved_at = NULL,
         submitted_by = NULL, submitted_at = NULL, rejection_reason = NULL
     WHERE id = {$ASSESSMENT_ID}"
);
mysqli_query(
    $mysqli,
    "UPDATE vrm_assessment_assignments
     SET status = 'COMPLETED', completed_at = CURRENT_TIMESTAMP, notes = CONCAT(COALESCE(notes,''), ' | P9SEC-supersede')
     WHERE assessment_id = {$ASSESSMENT_ID}
       AND status IN ('ASSIGNED','ACCEPTED','IN_PROGRESS')"
);

$ctx = vrm_assessment_load_context($mysqli, $ASSESSMENT_ID);
if ($ctx === null) {
    throw new RuntimeException('Failed to load assessment context');
}

// ---------------------------------------------------------------------------
// Role capability smoke (GLOBAL_ADMIN / COORDINATOR-like / TEAM_LEAD / REVIEWER / VIEWER)
// ---------------------------------------------------------------------------
p9_assert(
    'ROLE GLOBAL_ADMIN can assign team leader',
    rbac_can_assign_vrm_team_leader($ADMIN_ID, $ctx) === true
);
p9_assert(
    'ROLE VIEWER cannot review without assignment',
    rbac_can_review_vrm_assessment($VIEWER_USER, $ctx) === false,
    'viewer=' . $VIEWER_USER
);

// Assign TL (109) via service
$tlAssign = vrm_assign_team_leader($mysqli, $ASSESSMENT_ID, $TEAM_LEAD_USER, $ADMIN_ID, $auditMarker . '-tl');
p9_assert('FIXTURE assign TEAM_LEADER', !empty($tlAssign['success']), $tlAssign['error'] ?? 'ok');
if (!empty($tlAssign['assignment_id'])) {
    $fixtureAssignmentIds[] = (int) $tlAssign['assignment_id'];
}
$ctx = vrm_assessment_load_context($mysqli, $ASSESSMENT_ID);

p9_assert(
    'ROLE TEAM_LEADER can assign reviewer',
    rbac_can_assign_vrm_reviewer($TEAM_LEAD_USER, $ctx) === true
);

// ---------------------------------------------------------------------------
// TEST 3 — Team leader assigns outside team → 403
// ---------------------------------------------------------------------------
$outside = vrm_assign_reviewer($mysqli, $ASSESSMENT_ID, $OUTSIDE_USER, $TEAM_LEAD_USER, $auditMarker . '-outside');
p9_assert(
    'TEST3 Team leader assigns outside team → 403',
    empty($outside['success']) && (int) ($outside['code'] ?? 0) === 403,
    'code=' . ($outside['code'] ?? '?') . ' err=' . ($outside['error'] ?? '')
);

// Assign in-team reviewer (117 now on team 5)
$revAssign = vrm_assign_reviewer($mysqli, $ASSESSMENT_ID, $REVIEWER_USER, $TEAM_LEAD_USER, $auditMarker . '-rev');
p9_assert('FIXTURE assign REVIEWER (same team)', !empty($revAssign['success']), $revAssign['error'] ?? 'ok');
if (!empty($revAssign['assignment_id'])) {
    $fixtureAssignmentIds[] = (int) $revAssign['assignment_id'];
}
$ctx = vrm_assessment_load_context($mysqli, $ASSESSMENT_ID);

p9_assert(
    'ROLE REVIEWER can review assigned assessment',
    rbac_can_review_vrm_assessment($REVIEWER_USER, $ctx) === true
);

// ---------------------------------------------------------------------------
// TEST 1 — Reviewer accesses another team's assessment → 403 / denied
// ---------------------------------------------------------------------------
$other = vrm_assessment_load_context($mysqli, 43);
$canReviewOther = $other ? rbac_can_review_vrm_assessment($REVIEWER_USER, $other) : false;
$startOther = $other
    ? vrm_start_review($mysqli, 43, $REVIEWER_USER, $auditMarker . '-other')
    : ['success' => false, 'code' => 404];
p9_assert(
    'TEST1 Reviewer accesses another assessment → denied/403',
    $canReviewOther === false
        && empty($startOther['success'])
        && in_array((int) ($startOther['code'] ?? 0), [403, 404], true),
    'rbac=' . ($canReviewOther ? 'allow' : 'deny')
        . ' start_code=' . ($startOther['code'] ?? '?')
        . ' err=' . ($startOther['error'] ?? '')
);

// ---------------------------------------------------------------------------
// TEST 2 — Reviewer edits non-assigned risk → 403 / blocked
// ---------------------------------------------------------------------------
// Close active reviewer assignment temporarily to simulate non-assigned.
mysqli_query(
    $mysqli,
    "UPDATE vrm_assessment_assignments
     SET status = 'COMPLETED', completed_at = CURRENT_TIMESTAMP
     WHERE assessment_id = {$ASSESSMENT_ID}
       AND assigned_role = 'REVIEWER'
       AND assigned_user_id = {$REVIEWER_USER}
       AND status IN ('ASSIGNED','ACCEPTED','IN_PROGRESS')"
);
$ctxUna = vrm_assessment_load_context($mysqli, $ASSESSMENT_ID);
mysqli_query(
    $mysqli,
    "UPDATE vendor_risk_assessments SET status = 'Under_Review' WHERE id = {$ASSESSMENT_ID}"
);
$ctxUna['status'] = 'Under_Review';
$canEditUna = rbac_can_edit_vrm_assessment($REVIEWER_USER, $ctxUna);
$guard = vrm_risk_items_assessment_edit_guard_message($mysqli, $ASSESSMENT_ID);
// Re-open reviewer assignment for later tests
$revAssign2 = vrm_assign_reviewer($mysqli, $ASSESSMENT_ID, $REVIEWER_USER, $TEAM_LEAD_USER, $auditMarker . '-rev2');
if (!empty($revAssign2['assignment_id'])) {
    $fixtureAssignmentIds[] = (int) $revAssign2['assignment_id'];
}
p9_assert(
    'TEST2 Reviewer edits non-assigned risk → BLOCK',
    $canEditUna === false,
    'edit_rbac=' . ($canEditUna ? 'allow' : 'deny') . ' guard=' . ($guard ?? 'null')
);

// ---------------------------------------------------------------------------
// TEST 4 — Completed review sent approval → PASS
// ---------------------------------------------------------------------------
mysqli_query($mysqli, "UPDATE vendor_risk_assessments SET status = 'Assigned' WHERE id = {$ASSESSMENT_ID}");
$start = vrm_start_review($mysqli, $ASSESSMENT_ID, $REVIEWER_USER, $auditMarker . '-start');
$complete = vrm_complete_review($mysqli, $ASSESSMENT_ID, $REVIEWER_USER, $auditMarker . '-complete');

// Satisfy submit completeness temporarily.
$pdo->exec(
    "UPDATE vendor_risk_items
     SET due_date = COALESCE(due_date, CURDATE()),
         owner = CASE
            WHEN owner IS NULL OR owner = '' THEN 'P9 Owner | Team: CIO | ETA: 30d'
            WHEN owner NOT LIKE '%Team:%' THEN CONCAT(owner, ' | Team: CIO | ETA: 30d')
            ELSE owner
         END,
         control = CASE WHEN control IS NULL OR control = '' THEN 'P9 control' ELSE control END,
         mitigation = CASE WHEN mitigation IS NULL OR mitigation = '' THEN 'P9 mitigation' ELSE mitigation END
     WHERE assessment_id = {$ASSESSMENT_ID}"
);
$chk = vrm_assessment_all_risk_items_complete_for_submit($mysqli, $ASSESSMENT_ID);
$send = ['success' => false, 'error' => 'precheck failed'];
if (!empty($chk['ok'])) {
    // Status may be Review_Completed after complete_review lifecycle.
    $send = vrm_submit_for_approval($mysqli, $ASSESSMENT_ID, $TEAM_LEAD_USER, $auditMarker . '-send');
}
$stAfter = mysqli_fetch_assoc(
    mysqli_query($mysqli, "SELECT status FROM vendor_risk_assessments WHERE id = {$ASSESSMENT_ID}")
);
p9_assert(
    'TEST4 Completed review sent approval → PASS',
    !empty($start['success'])
        && !empty($complete['success'])
        && !empty($chk['ok'])
        && !empty($send['success'])
        && in_array((string) ($stAfter['status'] ?? ''), ['Pending_Approval', 'Submitted'], true),
    'start=' . (!empty($start['success']) ? 'ok' : ($start['error'] ?? 'fail'))
        . ' complete=' . (!empty($complete['success']) ? 'ok' : ($complete['error'] ?? 'fail'))
        . ' items=' . (!empty($chk['ok']) ? 'ok' : ($chk['message'] ?? 'fail'))
        . ' send=' . (!empty($send['success']) ? 'ok' : ($send['error'] ?? 'fail'))
        . ' status=' . ($stAfter['status'] ?? '?')
);

// ---------------------------------------------------------------------------
// TEST 5 — Approved assessment edited → BLOCK
// ---------------------------------------------------------------------------
mysqli_query(
    $mysqli,
    "UPDATE vendor_risk_assessments SET status = 'Approved' WHERE id = {$ASSESSMENT_ID}"
);
$editableApproved = is_assessment_editable($mysqli, $ASSESSMENT_ID);
$ctxAppr = vrm_assessment_load_context($mysqli, $ASSESSMENT_ID);
$canEditApproved = rbac_can_edit_vrm_assessment($ADMIN_ID, $ctxAppr);
p9_assert(
    'TEST5 Approved assessment edited → BLOCK',
    $editableApproved === false && $canEditApproved === false,
    'is_editable=' . ($editableApproved ? '1' : '0') . ' rbac_edit=' . ($canEditApproved ? '1' : '0')
);

// ---------------------------------------------------------------------------
// TEST 6 — Signed assessment edited → BLOCK
// ---------------------------------------------------------------------------
mysqli_query(
    $mysqli,
    "UPDATE vendor_risk_assessments SET status = 'Signed' WHERE id = {$ASSESSMENT_ID}"
);
$editableSigned = is_assessment_editable($mysqli, $ASSESSMENT_ID);
$locked = vrm_assessment_is_locked_status('Signed');
$ctxSigned = vrm_assessment_load_context($mysqli, $ASSESSMENT_ID);
$canEditSigned = rbac_can_edit_vrm_assessment($ADMIN_ID, $ctxSigned);
p9_assert(
    'TEST6 Signed assessment edited → BLOCK',
    $editableSigned === false && $locked === true && $canEditSigned === false,
    'is_editable=' . ($editableSigned ? '1' : '0') . ' locked=1 rbac_edit=' . ($canEditSigned ? '1' : '0')
);

// ---------------------------------------------------------------------------
// TEST 7 — Audit records generated → PASS
// ---------------------------------------------------------------------------
$auditCount = (int) $pdo->query(
    "SELECT COUNT(*) FROM audit_logs
     WHERE entity_type = 'vrm_assessment'
       AND entity_id = {$ASSESSMENT_ID}
       AND created_at >= (NOW() - INTERVAL 1 HOUR)
       AND (
         action_type IN (
           'VRM_TEAM_LEADER_ASSIGNED','VRM_REVIEWER_ASSIGNED','VRM_REVIEW_STARTED',
           'VRM_REVIEW_COMPLETED','VRM_SENT_FOR_APPROVAL','VRM_ASSESSMENT_VERSION_CREATED'
         )
         OR new_value LIKE '%{$auditMarker}%'
       )"
)->fetchColumn();
p9_assert(
    'TEST7 Audit records generated → PASS',
    $auditCount >= 3,
    'count=' . $auditCount
);

// Extra: reopen denied on Signed
$reopenSigned = vrm_reopen_assessment($mysqli, $ASSESSMENT_ID, $ADMIN_ID, $auditMarker . '-reopen');
p9_assert(
    'EXTRA Signed reopen blocked',
    empty($reopenSigned['success']),
    $reopenSigned['error'] ?? 'blocked'
);

echo "\n=== SUMMARY ===\n";
echo "PASS={$pass} FAIL={$fail} TOTAL=" . ($pass + $fail) . "\n";
} catch (Throwable $e) {
    echo "[ERROR] " . $e->getMessage() . PHP_EOL;
    $fail++;
} finally {
    $cleanup();
    $restored = mysqli_fetch_assoc(
        mysqli_query($mysqli, "SELECT status, current_version_no FROM vendor_risk_assessments WHERE id = {$ASSESSMENT_ID}")
    );
    echo 'restored=' . json_encode($restored) . PHP_EOL;
    mysqli_close($mysqli);
    db_close($pdo);
}

exit($fail > 0 ? 1 : 0);
