<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Phase 11.2 — Only active TEAM_LEADER may assign reviewers.
 *
 * docker exec mbrisk-web php /var/www/simplerisk/scripts/vrm_phase11_2_assign_reviewer_ownership.php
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
$TL_USER = 109;
$REVIEWER_USER = 117;
$OUTSIDE = 119;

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

echo "=== Phase 11.2 Assign Reviewer Ownership ===\n";
echo 'APP_VERSION=' . APP_VERSION . PHP_EOL;

$mysqli = mysqli_connect(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int) DB_PORT);
$pdo = db_open();

$snap = $pdo->query("SELECT status, current_version_no, requested_by FROM vendor_risk_assessments WHERE id={$ASSESSMENT_ID}")
    ->fetch(PDO::FETCH_ASSOC);

$cleanup = static function () use ($mysqli, $pdo, $ASSESSMENT_ID, $snap): void {
    mysqli_query(
        $mysqli,
        "DELETE FROM vrm_assessment_assignments
         WHERE assessment_id = {$ASSESSMENT_ID} AND notes LIKE 'P112-%'"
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
           AND action_type = 'VRM_ASSIGN_REVIEWER_DENIED'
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
    t('APP_VERSION >= 20260774-001', version_compare(APP_VERSION, '20260774-001', '>='), APP_VERSION);
    t('vrm_can_assign_reviewer exists', function_exists('vrm_can_assign_reviewer'));

    mysqli_query($mysqli, "UPDATE vendor_risk_assessments SET status='Draft' WHERE id={$ASSESSMENT_ID}");
    mysqli_query(
        $mysqli,
        "UPDATE vrm_assessment_assignments
         SET status='COMPLETED', completed_at=CURRENT_TIMESTAMP, notes=CONCAT(COALESCE(notes,''),' | P112-clear')
         WHERE assessment_id={$ASSESSMENT_ID}
           AND status IN ('ASSIGNED','ACCEPTED','IN_PROGRESS')"
    );

    $ctx = vrm_assessment_load_context($mysqli, $ASSESSMENT_ID);
    t('context loaded', $ctx !== null);

    // Owner / admin without TL assignment cannot assign reviewer
    $ownerId = (int) ($ctx['requested_by'] ?? 0);
    if ($ownerId <= 0) {
        $ownerId = $ADMIN_ID;
    }

    $ownerGate = vrm_can_assign_reviewer($mysqli, $ownerId, $ctx, $REVIEWER_USER);
    t(
        'Owner cannot assign reviewer (gate)',
        empty($ownerGate['success']) && (int) ($ownerGate['code'] ?? 0) === 403,
        json_encode($ownerGate)
    );

    $adminAttempt = vrm_assign_reviewer($mysqli, $ASSESSMENT_ID, $REVIEWER_USER, $ADMIN_ID, 'P112-admin');
    t(
        'Admin without TL assignment → 403',
        empty($adminAttempt['success']) && (int) ($adminAttempt['code'] ?? 0) === 403,
        'code=' . ($adminAttempt['code'] ?? '?') . ' err=' . ($adminAttempt['error'] ?? '')
    );

    $deniedAudit = (int) $pdo->query(
        "SELECT COUNT(*) FROM audit_logs
         WHERE entity_id={$ASSESSMENT_ID}
           AND action_type='VRM_ASSIGN_REVIEWER_DENIED'
           AND created_at >= (NOW() - INTERVAL 10 MINUTE)"
    )->fetchColumn();
    t('VRM_ASSIGN_REVIEWER_DENIED audited', $deniedAudit >= 1, 'count=' . $deniedAudit);

    // Assign TL then TL assigns reviewer
    $tl = vrm_assign_team_leader($mysqli, $ASSESSMENT_ID, $TL_USER, $ADMIN_ID, 'P112-tl');
    t('fixture assign TL', !empty($tl['success']), $tl['error'] ?? 'ok');
    $ctx = vrm_assessment_load_context($mysqli, $ASSESSMENT_ID);

    t('rbac_can_assign_vrm_reviewer for TL', rbac_can_assign_vrm_reviewer($TL_USER, $ctx) === true);
    t('rbac_can_assign_vrm_reviewer for owner', rbac_can_assign_vrm_reviewer($ownerId, $ctx) === false
        || $ownerId === $TL_USER);

    $tlGate = vrm_can_assign_reviewer($mysqli, $TL_USER, $ctx, $REVIEWER_USER);
    t('TL can assign reviewer (gate)', !empty($tlGate['success']), json_encode($tlGate));

    $okAssign = vrm_assign_reviewer($mysqli, $ASSESSMENT_ID, $REVIEWER_USER, $TL_USER, 'P112-rev');
    t(
        'TL assigns in-team reviewer → PASS',
        !empty($okAssign['success']),
        $okAssign['error'] ?? 'ok'
    );

    $cross = vrm_assign_reviewer($mysqli, $ASSESSMENT_ID, $OUTSIDE, $TL_USER, 'P112-cross');
    t(
        'TL assigns cross-team reviewer → 403',
        empty($cross['success']) && (int) ($cross['code'] ?? 0) === 403,
        'code=' . ($cross['code'] ?? '?') . ' err=' . ($cross['error'] ?? '')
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
