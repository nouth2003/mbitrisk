<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Phase 10.5 — Assessment SLA tests.
 *
 * docker exec mbrisk-web php /var/www/simplerisk/scripts/vrm_phase10_5_assessment_sla.php
 */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/../includes/config.php'));
require_once(realpath(__DIR__ . '/../includes/functions.php'));
require_once(realpath(__DIR__ . '/../includes/version.php'));
require_once(realpath(__DIR__ . '/../vrm/includes/vrm_assessment_sla.php'));
require_once(realpath(__DIR__ . '/../vrm/includes/vrm_assignment_workflow.php'));

$ASSESSMENT_ID = 44;
$ADMIN_ID = 9;
$TL_ID = 109;
$REVIEWER_ID = 117;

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

echo "=== Phase 10.5 Assessment SLA ===\n";
echo 'APP_VERSION=' . APP_VERSION . PHP_EOL;

$mysqli = mysqli_connect(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int) DB_PORT);
$pdo = db_open();

$snap = $pdo->query("SELECT status, current_version_no FROM vendor_risk_assessments WHERE id={$ASSESSMENT_ID}")
    ->fetch(PDO::FETCH_ASSOC);

$cleanup = static function () use ($mysqli, $pdo, $ASSESSMENT_ID, $snap): void {
    mysqli_query($mysqli, "DELETE FROM vrm_assessment_sla WHERE assessment_id = {$ASSESSMENT_ID}");
    mysqli_query(
        $mysqli,
        "UPDATE vrm_assessment_assignments
         SET status='COMPLETED', completed_at=CURRENT_TIMESTAMP, notes=CONCAT(COALESCE(notes,''),' | P105-clear')
         WHERE assessment_id={$ASSESSMENT_ID}
           AND status IN ('ASSIGNED','ACCEPTED','IN_PROGRESS')"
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
    t('sla table ready', vrm_sla_table_ready($mysqli));
    t('APP_VERSION >= 20260770-001', version_compare(APP_VERSION, '20260770-001', '>='), APP_VERSION);

    mysqli_query($mysqli, "DELETE FROM vrm_assessment_sla WHERE assessment_id = {$ASSESSMENT_ID}");
    mysqli_query(
        $mysqli,
        "UPDATE vendor_risk_assessments SET status='Draft' WHERE id={$ASSESSMENT_ID}"
    );
    mysqli_query(
        $mysqli,
        "UPDATE vrm_assessment_assignments
         SET status='COMPLETED', completed_at=CURRENT_TIMESTAMP
         WHERE assessment_id={$ASSESSMENT_ID}
           AND status IN ('ASSIGNED','ACCEPTED','IN_PROGRESS')"
    );

    $tl = vrm_assign_team_leader($mysqli, $ASSESSMENT_ID, $TL_ID, $ADMIN_ID, 'P105-tl');
    t('assign TL success', !empty($tl['success']), json_encode($tl['error'] ?? ''));
    $sla = vrm_sla_get($mysqli, $ASSESSMENT_ID);
    t('assignment_due_date set', is_array($sla) && !empty($sla['assignment_due_date']), json_encode($sla));

    $rev = vrm_assign_reviewer($mysqli, $ASSESSMENT_ID, $REVIEWER_ID, $TL_ID, 'P105-rev');
    t('assign reviewer success', !empty($rev['success']), json_encode($rev['error'] ?? ''));
    $sla = vrm_sla_get($mysqli, $ASSESSMENT_ID);
    t('review_due_date set', is_array($sla) && !empty($sla['review_due_date']));

    // Force assigned_at in the past so duration > 0
    mysqli_query(
        $mysqli,
        "UPDATE vrm_assessment_assignments
         SET assigned_at = DATE_SUB(NOW(), INTERVAL 2 HOUR)
         WHERE assessment_id={$ASSESSMENT_ID} AND assigned_role='REVIEWER'
         ORDER BY id DESC LIMIT 1"
    );

    $start = vrm_start_review($mysqli, $ASSESSMENT_ID, $REVIEWER_ID, 'P105-start');
    t('start review', !empty($start['success']), json_encode($start['error'] ?? ''));
    $done = vrm_complete_review($mysqli, $ASSESSMENT_ID, $REVIEWER_ID, 'P105-done');
    t('complete review', !empty($done['success']), json_encode($done['error'] ?? ''));
    $sla = vrm_sla_get($mysqli, $ASSESSMENT_ID);
    t(
        'review_duration calculated',
        is_array($sla) && (int) ($sla['review_duration_seconds'] ?? 0) >= 60,
        'sec=' . (int) ($sla['review_duration_seconds'] ?? 0)
    );

    // Mark items complete enough / force Pending via submit may fail — set SLA approval path directly + submit if possible
    mysqli_query(
        $mysqli,
        "UPDATE vendor_risk_assessments
         SET status='Review_Completed', submitted_by=NULL, submitted_at=NULL
         WHERE id={$ASSESSMENT_ID}"
    );
    // Simulate send-for-approval SLA hook
    vrm_sla_on_sent_for_approval($mysqli, $ASSESSMENT_ID);
    $sla = vrm_sla_get($mysqli, $ASSESSMENT_ID);
    t('approval_due_date set', is_array($sla) && !empty($sla['approval_due_date']));

    mysqli_query(
        $mysqli,
        "UPDATE vendor_risk_assessments
         SET status='Pending_Approval', submitted_by={$ADMIN_ID},
             submitted_at=DATE_SUB(NOW(), INTERVAL 90 MINUTE)
         WHERE id={$ASSESSMENT_ID}"
    );
    vrm_sla_on_approval_completed($mysqli, $ASSESSMENT_ID);
    $sla = vrm_sla_get($mysqli, $ASSESSMENT_ID);
    t('completed_at set', is_array($sla) && !empty($sla['completed_at']));
    t(
        'approval_duration calculated',
        is_array($sla) && (int) ($sla['approval_duration_seconds'] ?? 0) >= 60,
        'sec=' . (int) ($sla['approval_duration_seconds'] ?? 0)
    );

    $metrics = vrm_sla_dashboard_metrics($mysqli);
    t('metrics has avg review key', array_key_exists('average_review_time_seconds', $metrics));
    t('metrics has avg approval key', array_key_exists('average_approval_time_seconds', $metrics));
    t('metrics has overdue count', array_key_exists('overdue_assessment_count', $metrics));
    t('metrics tracked_count >= 1', (int) ($metrics['tracked_count'] ?? 0) >= 1, json_encode($metrics));

    // Overdue detection: open SLA with past review due
    mysqli_query(
        $mysqli,
        "UPDATE vrm_assessment_sla
         SET completed_at=NULL, approval_due_date=NULL,
             review_due_date=DATE_SUB(NOW(), INTERVAL 1 DAY)
         WHERE assessment_id={$ASSESSMENT_ID}"
    );
    mysqli_query(
        $mysqli,
        "UPDATE vendor_risk_assessments SET status='Under_Review' WHERE id={$ASSESSMENT_ID}"
    );
    $sla = vrm_sla_get($mysqli, $ASSESSMENT_ID);
    t('overdue flagged for past review due', vrm_sla_is_overdue($sla, 'Under_Review'));
} catch (Throwable $e) {
    t('exception-free run', false, $e->getMessage());
} finally {
    $cleanup();
    mysqli_close($mysqli);
    db_close($pdo);
}

echo "=== RESULT: {$pass} PASS / {$fail} FAIL ===\n";
exit($fail > 0 ? 1 : 0);
