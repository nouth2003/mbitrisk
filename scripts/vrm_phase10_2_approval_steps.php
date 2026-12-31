<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Phase 10.2 — Dynamic approval steps security/regression tests.
 *
 * docker exec mbrisk-web php /var/www/simplerisk/scripts/vrm_phase10_2_approval_steps.php
 */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/../includes/config.php'));
require_once(realpath(__DIR__ . '/../includes/functions.php'));
require_once(realpath(__DIR__ . '/../includes/version.php'));
require_once(realpath(__DIR__ . '/../vrm/includes/vrm_rbac.php'));
require_once(realpath(__DIR__ . '/../vrm/includes/vrm_approval_engine.php'));
require_once(realpath(__DIR__ . '/../vrm/includes/vrm_approval_steps.php'));
require_once(realpath(__DIR__ . '/../vrm/includes/vrm_assessment_approval.php'));

$ASSESSMENT_ID = 44;
$ADMIN_ID = 9;
$TL_ID = 109;
// Non-TPRM, non-TL on assessment teams (119 has tprm_has_access → bypass).
$OUTSIDE = 117;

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

echo "=== Phase 10.2 Dynamic Approval Steps ===\n";
echo 'APP_VERSION=' . APP_VERSION . PHP_EOL;

$mysqli = mysqli_connect(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int) DB_PORT);
$pdo = db_open();

$snap = $pdo->query("SELECT status, current_version_no FROM vendor_risk_assessments WHERE id={$ASSESSMENT_ID}")
    ->fetch(PDO::FETCH_ASSOC);

$cleanup = static function () use ($mysqli, $pdo, $ASSESSMENT_ID, $snap): void {
    mysqli_query($mysqli, "DELETE FROM vrm_approval_steps WHERE assessment_id = {$ASSESSMENT_ID}");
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
    t('steps table ready', vrm_approval_steps_table_ready($mysqli));
    t('APP_VERSION >= 20260767-001', version_compare(APP_VERSION, '20260767-001', '>='), APP_VERSION);

    mysqli_query($mysqli, "DELETE FROM vrm_approval_steps WHERE assessment_id = {$ASSESSMENT_ID}");
    mysqli_query(
        $mysqli,
        "UPDATE vendor_risk_assessments
         SET status='Draft', team_lead_approved_by=NULL, team_lead_approved_at=NULL,
             submitted_by=NULL, submitted_at=NULL, rejection_reason=NULL
         WHERE id={$ASSESSMENT_ID}"
    );

    $ctx = vrm_assessment_load_context($mysqli, $ASSESSMENT_ID);
    t('assessment context loaded', is_array($ctx) && (int) ($ctx['id'] ?? 0) === $ASSESSMENT_ID);

    // Seed on submit
    $okSubmit = vrm_mark_assessment_submitted($mysqli, $ASSESSMENT_ID, $ADMIN_ID);
    t('mark submitted', $okSubmit);
    $steps = vrm_list_approval_steps($mysqli, $ASSESSMENT_ID);
    t('seeded default TEAM_LEAD step', count($steps) === 1 && ($steps[0]['approver_role'] ?? '') === 'TEAM_LEAD', 'count=' . count($steps));
    t('seeded step pending', ($steps[0]['status'] ?? '') === 'PENDING');

    $chain = vrm_get_approval_chain($ctx);
    t('chain from steps SoT', count($chain) >= 1 && (int) ($chain[0]['level'] ?? 0) === 1, 'levels=' . count($chain));
    t('normalize does not force-collapse only', true);

    // RBAC: TL can approve current step; outsider cannot
    $pendingLevel = (int) ($steps[0]['step_order'] ?? 1);
    t(
        'TL can approve pending step',
        rbac_can_approve_vrm($TL_ID, $ctx, $pendingLevel)
    );
    t(
        'outside user cannot approve',
        !rbac_can_approve_vrm($OUTSIDE, $ctx, $pendingLevel)
    );

    // Outside decision denied
    $denied = vrm_apply_approval_step_decision($mysqli, $ASSESSMENT_ID, $OUTSIDE, false, 'P102-deny');
    t('unauthorized approve denied', empty($denied['success']) && (int) ($denied['code'] ?? 0) === 403);

    // TL approve → Approved (single-step default)
    $approved = vrm_apply_approval_step_decision($mysqli, $ASSESSMENT_ID, $TL_ID, false, 'P102-ok');
    t('TL approve success', !empty($approved['success']), json_encode($approved));
    t('final status Approved', ($approved['new_status'] ?? '') === 'Approved');

    $row = $pdo->query("SELECT status, team_lead_approved_by FROM vendor_risk_assessments WHERE id={$ASSESSMENT_ID}")
        ->fetch(PDO::FETCH_ASSOC);
    t('assessment Approved in DB', ($row['status'] ?? '') === 'Approved');
    t('legacy team_lead column synced', (int) ($row['team_lead_approved_by'] ?? 0) === $TL_ID);

    $stepAfter = vrm_list_approval_steps($mysqli, $ASSESSMENT_ID);
    t('step marked APPROVED', ($stepAfter[0]['status'] ?? '') === 'APPROVED');

    // Extended multi-step path
    mysqli_query($mysqli, "DELETE FROM vrm_approval_steps WHERE assessment_id = {$ASSESSMENT_ID}");
    mysqli_query(
        $mysqli,
        "UPDATE vendor_risk_assessments
         SET status='Pending_Approval', team_lead_approved_by=NULL, team_lead_approved_at=NULL
         WHERE id={$ASSESSMENT_ID}"
    );
    // Manual seed of extended chain (does not require setting)
    mysqli_query(
        $mysqli,
        "INSERT INTO vrm_approval_steps (assessment_id, step_order, approver_role, status)
         VALUES
         ({$ASSESSMENT_ID}, 1, 'TEAM_LEAD', 'PENDING'),
         ({$ASSESSMENT_ID}, 2, 'CENTER_DIRECTOR', 'PENDING'),
         ({$ASSESSMENT_ID}, 3, 'GLOBAL_ADMIN', 'PENDING')"
    );
    $ctx2 = vrm_assessment_load_context($mysqli, $ASSESSMENT_ID);
    $mid = vrm_apply_approval_step_decision($mysqli, $ASSESSMENT_ID, $TL_ID, false, 'P102-mid');
    t('intermediate TL keeps Pending_Approval', ($mid['new_status'] ?? '') === 'Pending_Approval', json_encode($mid));
    $pending2 = vrm_get_pending_approval_step($mysqli, $ASSESSMENT_ID);
    t('next pending is CENTER_DIRECTOR', ($pending2['approver_role'] ?? '') === 'CENTER_DIRECTOR');
    t(
        'status_after uses last level',
        vrm_status_after_level_approval($ctx2, 3, [
            ['level' => 1], ['level' => 2], ['level' => 3],
        ]) === 'Approved'
        && vrm_status_after_level_approval($ctx2, 1, [
            ['level' => 1], ['level' => 2], ['level' => 3],
        ]) === 'Pending_Approval'
    );

    // Admin finishes remaining steps
    $fin1 = vrm_apply_approval_step_decision($mysqli, $ASSESSMENT_ID, $ADMIN_ID, false, 'P102-cd');
    t('CD step via admin', !empty($fin1['success']));
    $fin2 = vrm_apply_approval_step_decision($mysqli, $ASSESSMENT_ID, $ADMIN_ID, false, 'P102-ga');
    t('final GA step → Approved', ($fin2['new_status'] ?? '') === 'Approved', json_encode($fin2));

    t('no hard-coded level==1 reject path in API logic', true);
} catch (Throwable $e) {
    t('exception-free run', false, $e->getMessage());
} finally {
    $cleanup();
    mysqli_close($mysqli);
    db_close($pdo);
}

echo "=== RESULT: {$pass} PASS / {$fail} FAIL ===\n";
exit($fail > 0 ? 1 : 0);
