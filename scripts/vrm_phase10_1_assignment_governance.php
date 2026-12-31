<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Phase 10.1 — Assignment governance security/regression tests.
 *
 * docker exec mbrisk-web php /var/www/simplerisk/scripts/vrm_phase10_1_assignment_governance.php
 */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/../includes/config.php'));
require_once(realpath(__DIR__ . '/../includes/functions.php'));
require_once(realpath(__DIR__ . '/../includes/version.php'));
require_once(realpath(__DIR__ . '/../vrm/includes/vrm_rbac.php'));
require_once(realpath(__DIR__ . '/../vrm/includes/vrm_assignment_workflow.php'));
require_once(realpath(__DIR__ . '/../vrm/includes/vrm_audit.php'));

$ASSESSMENT_ID = 44;
$ADMIN_ID = 9;
$TL_A = 109;
$TL_B = 117; // in-team non-admin (can be assigned as TL)
$OUTSIDE = 119; // no team membership
$VIEWER = 117;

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

echo "=== Phase 10.1 Assignment Governance ===\n";
echo 'APP_VERSION=' . APP_VERSION . PHP_EOL;

$mysqli = mysqli_connect(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int) DB_PORT);
$pdo = db_open();

$snap = $pdo->query("SELECT status, current_version_no FROM vendor_risk_assessments WHERE id={$ASSESSMENT_ID}")
    ->fetch(PDO::FETCH_ASSOC);

$cleanup = static function () use ($mysqli, $pdo, $ASSESSMENT_ID, $snap): void {
    mysqli_query(
        $mysqli,
        "DELETE FROM vrm_assessment_assignments
         WHERE assessment_id = {$ASSESSMENT_ID} AND notes LIKE 'P101-%'"
    );
    mysqli_query(
        $mysqli,
        "DELETE FROM vrm_assessment_assignment_history
         WHERE assessment_id = {$ASSESSMENT_ID}
           AND created_at >= (NOW() - INTERVAL 1 HOUR)"
    );
    mysqli_query(
        $mysqli,
        "DELETE FROM audit_logs
         WHERE entity_type='vrm_assessment' AND entity_id={$ASSESSMENT_ID}
           AND created_at >= (NOW() - INTERVAL 1 HOUR)
           AND action_type IN (
             'VRM_TEAM_LEADER_ASSIGNED','VRM_REVIEWER_ASSIGNED',
             'VRM_TEAM_LEADER_REASSIGNED','VRM_REVIEWER_REASSIGNED',
             'VRM_ASSIGNMENT_REASSIGN_DENIED'
           )"
    );
    $status = $pdo->quote((string) ($snap['status'] ?? 'Draft'));
    $ver = (int) ($snap['current_version_no'] ?? 1);
    $pdo->exec(
        "UPDATE vendor_risk_assessments
         SET status={$status}, current_version_no={$ver},
             team_lead_approved_by=NULL, team_lead_approved_at=NULL,
             submitted_by=NULL, submitted_at=NULL, rejection_reason=NULL
         WHERE id={$ASSESSMENT_ID}"
    );
};

try {
    t('history table ready', vrm_assignment_history_table_ready($mysqli));

    mysqli_query(
        $mysqli,
        "UPDATE vendor_risk_assessments SET status='Draft' WHERE id={$ASSESSMENT_ID}"
    );
    mysqli_query(
        $mysqli,
        "UPDATE vrm_assessment_assignments
         SET status='COMPLETED', completed_at=CURRENT_TIMESTAMP, notes=CONCAT(COALESCE(notes,''),' | P101-clear')
         WHERE assessment_id={$ASSESSMENT_ID}
           AND status IN ('ASSIGNED','ACCEPTED','IN_PROGRESS')"
    );

    // Initial TL
    $a1 = vrm_assign_team_leader($mysqli, $ASSESSMENT_ID, $TL_A, $ADMIN_ID, 'P101-tl-a');
    t('assign TL A', !empty($a1['success']), $a1['error'] ?? 'ok');

    // Reassign TL A → TL B (in-team)
    $a2 = vrm_assign_team_leader($mysqli, $ASSESSMENT_ID, $TL_B, $ADMIN_ID, 'P101-tl-reassign');
    t('reassign TL A→B without overwrite', !empty($a2['success']), $a2['error'] ?? 'ok');

    $histTl = (int) $pdo->query(
        "SELECT COUNT(*) FROM vrm_assessment_assignment_history
         WHERE assessment_id={$ASSESSMENT_ID} AND assignment_type='TEAM_LEADER'
           AND old_user_id={$TL_A} AND new_user_id={$TL_B}"
    )->fetchColumn();
    t('history row for TL reassignment', $histTl >= 1, 'rows=' . $histTl);

    $auditTl = (int) $pdo->query(
        "SELECT COUNT(*) FROM audit_logs
         WHERE entity_id={$ASSESSMENT_ID}
           AND action_type='VRM_TEAM_LEADER_REASSIGNED'
           AND created_at >= (NOW() - INTERVAL 1 HOUR)"
    )->fetchColumn();
    t('audit VRM_TEAM_LEADER_REASSIGNED', $auditTl >= 1, 'count=' . $auditTl);

    // Old TL assignment still exists as COMPLETED (history preserved in assignments table)
    $oldTlKept = (int) $pdo->query(
        "SELECT COUNT(*) FROM vrm_assessment_assignments
         WHERE assessment_id={$ASSESSMENT_ID}
           AND assigned_role='TEAM_LEADER'
           AND assigned_user_id={$TL_A}
           AND status='COMPLETED'"
    )->fetchColumn();
    t('old TL assignment retained as COMPLETED', $oldTlKept >= 1, 'count=' . $oldTlKept);

    // Active TL after reassignment is TL_B (Phase 11.2: only TL may assign reviewers).
    $activeTlActor = $TL_B;

    // Cross-team reviewer assign → 403
    $cross = vrm_assign_reviewer($mysqli, $ASSESSMENT_ID, $OUTSIDE, $activeTlActor, 'P101-cross');
    t(
        'cross-team reviewer assignment → 403',
        empty($cross['success']) && (int) ($cross['code'] ?? 0) === 403,
        'code=' . ($cross['code'] ?? '?') . ' err=' . ($cross['error'] ?? '')
    );

    // Assign in-team reviewer then reassign (actor = active TEAM_LEADER)
    $r1 = vrm_assign_reviewer($mysqli, $ASSESSMENT_ID, $TL_B, $activeTlActor, 'P101-rev-a');
    // Need a second in-team user as new reviewer — use TL_A (109) who is in team
    $r2 = vrm_assign_reviewer($mysqli, $ASSESSMENT_ID, $TL_A, $activeTlActor, 'P101-rev-reassign');
    t('reviewer reassignment', !empty($r1['success']) && !empty($r2['success']), ($r2['error'] ?? 'ok'));

    $histRev = (int) $pdo->query(
        "SELECT COUNT(*) FROM vrm_assessment_assignment_history
         WHERE assessment_id={$ASSESSMENT_ID} AND assignment_type='REVIEWER'
           AND old_user_id={$TL_B} AND new_user_id={$TL_A}"
    )->fetchColumn();
    t('history row for reviewer reassignment', $histRev >= 1, 'rows=' . $histRev);

    $auditRev = (int) $pdo->query(
        "SELECT COUNT(*) FROM audit_logs
         WHERE entity_id={$ASSESSMENT_ID}
           AND action_type='VRM_REVIEWER_REASSIGNED'
           AND created_at >= (NOW() - INTERVAL 1 HOUR)"
    )->fetchColumn();
    t('audit VRM_REVIEWER_REASSIGNED', $auditRev >= 1, 'count=' . $auditRev);

    // Unauthorized reassignment → audit denied
    // Viewer 117 is currently not active TL (TL is 117 wait - we reassigned TL to 117!)
    // Use a user with no rights: pick 121 if non-admin - still may have teams.
    // Force: complete active TL so 117 is not TL, then 117 tries to reassign reviewer.
    mysqli_query(
        $mysqli,
        "UPDATE vrm_assessment_assignments
         SET status='COMPLETED', completed_at=CURRENT_TIMESTAMP
         WHERE assessment_id={$ASSESSMENT_ID} AND assigned_role='TEAM_LEADER'
           AND status IN ('ASSIGNED','ACCEPTED','IN_PROGRESS')"
    );
    $denied = vrm_assign_reviewer($mysqli, $ASSESSMENT_ID, $TL_B, $VIEWER, 'P101-unauth');
    // VIEWER may still be admin? 117 is non-admin. Without TL assignment should 403.
    $deniedOk = empty($denied['success']) && (int) ($denied['code'] ?? 0) === 403;
    t('unauthorized reassignment → 403', $deniedOk, 'code=' . ($denied['code'] ?? '?') . ' err=' . ($denied['error'] ?? ''));

    $auditDenied = (int) $pdo->query(
        "SELECT COUNT(*) FROM audit_logs
         WHERE entity_id={$ASSESSMENT_ID}
           AND action_type IN ('VRM_ASSIGNMENT_REASSIGN_DENIED','VRM_ASSIGN_REVIEWER_DENIED')
           AND created_at >= (NOW() - INTERVAL 1 HOUR)"
    )->fetchColumn();
    t('unauthorized reassignment audited', $auditDenied >= 1, 'count=' . $auditDenied);

    echo "\n=== SUMMARY ===\n";
    echo "PASS={$pass} FAIL={$fail}\n";
} catch (Throwable $e) {
    echo '[ERROR] ' . $e->getMessage() . PHP_EOL;
    $fail++;
} finally {
    $cleanup();
    mysqli_close($mysqli);
    db_close($pdo);
}

exit($fail > 0 ? 1 : 0);
