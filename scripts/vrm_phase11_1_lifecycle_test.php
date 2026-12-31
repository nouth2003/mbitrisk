<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Phase 11.1 — Owner→TL→Reviewer lifecycle ENUM / constants tests.
 *
 * docker exec mbrisk-web php /var/www/simplerisk/scripts/vrm_phase11_1_lifecycle_test.php
 */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/../includes/config.php'));
require_once(realpath(__DIR__ . '/../includes/functions.php'));
require_once(realpath(__DIR__ . '/../includes/version.php'));
require_once(realpath(__DIR__ . '/../vrm/includes/vrm_assessment_lifecycle.php'));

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

echo "=== Phase 11.1 VRM Lifecycle Statuses ===\n";
echo 'APP_VERSION=' . APP_VERSION . PHP_EOL;

$mysqli = mysqli_connect(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int) DB_PORT);
if ($mysqli === false) {
    fwrite(STDERR, "DB connect failed\n");
    exit(1);
}
$pdo = db_open();

/** @var list<array{id:int,status:string}> $snapshot */
$snapshot = $pdo->query('SELECT id, status FROM vendor_risk_assessments ORDER BY id')
    ->fetchAll(PDO::FETCH_ASSOC);

$probeId = 0;
foreach ($snapshot as $row) {
    if ((string) ($row['status'] ?? '') === 'Draft' || (int) $row['id'] === 44) {
        $probeId = (int) $row['id'];
        break;
    }
}
if ($probeId <= 0 && $snapshot !== []) {
    $probeId = (int) $snapshot[0]['id'];
}

$probeOriginal = null;
foreach ($snapshot as $row) {
    if ((int) $row['id'] === $probeId) {
        $probeOriginal = (string) $row['status'];
        break;
    }
}

$cleanup = static function () use ($mysqli, $pdo, $probeId, $probeOriginal): void {
    if ($probeId > 0 && $probeOriginal !== null) {
        $st = $pdo->quote($probeOriginal);
        $pdo->exec("UPDATE vendor_risk_assessments SET status = {$st} WHERE id = {$probeId}");
    }
};

try {
    t('APP_VERSION >= 20260773-001', version_compare(APP_VERSION, '20260773-001', '>='), APP_VERSION);
    t('migration file exists', is_readable(realpath(__DIR__ . '/../database/migrations/047_vrm_owner_tl_reviewer_lifecycle.sql') ?: ''));

    t('ensure enum succeeds', vrm_ensure_assessment_lifecycle_status_enum());

    $col = $pdo->query("SHOW COLUMNS FROM vendor_risk_assessments LIKE 'status'")->fetch(PDO::FETCH_ASSOC);
    $type = (string) ($col['Type'] ?? '');
    t('ENUM type non-empty', $type !== '', $type);

    $newStatuses = [
        'ASSIGNED_TO_TEAM_LEADER',
        'IN_REVIEW',
        'PENDING_TEAM_LEADER_APPROVAL',
        'FINAL_APPROVED',
    ];
    foreach ($newStatuses as $st) {
        t("ENUM contains {$st}", stripos($type, "'" . $st . "'") !== false || stripos($type, $st) !== false);
    }

    $legacy = ['Draft', 'Submitted', 'Approved', 'Signed', 'Assigned', 'Under_Review', 'Pending_Approval', 'Rejected'];
    foreach ($legacy as $st) {
        t("ENUM retains {$st}", stripos($type, "'" . $st . "'") !== false || stripos($type, $st) !== false);
    }

    // Existing rows still load with their prior statuses (no forced rewrite).
    $broken = 0;
    foreach ($snapshot as $row) {
        $id = (int) $row['id'];
        $expected = (string) $row['status'];
        $cur = $pdo->query("SELECT status FROM vendor_risk_assessments WHERE id = {$id}")->fetchColumn();
        if ((string) $cur !== $expected) {
            $broken++;
        }
    }
    t('existing assessment statuses unchanged after enum expand', $broken === 0, "broken={$broken} total=" . count($snapshot));

    // Constants present
    t('constant ASSIGNED_TO_TEAM_LEADER', VRM_STATUS_ASSIGNED_TO_TEAM_LEADER === 'ASSIGNED_TO_TEAM_LEADER');
    t('constant IN_REVIEW', VRM_STATUS_IN_REVIEW === 'IN_REVIEW');
    t('constant PENDING_TEAM_LEADER_APPROVAL', VRM_STATUS_PENDING_TEAM_LEADER_APPROVAL === 'PENDING_TEAM_LEADER_APPROVAL');
    t('constant FINAL_APPROVED', VRM_STATUS_FINAL_APPROVED === 'FINAL_APPROVED');

    t(
        'all_statuses includes Phase 11 values',
        count(array_intersect($newStatuses, vrm_assessment_lifecycle_all_statuses())) === 4
    );

    t('FINAL_APPROVED is approved_or_later', vrm_assessment_is_approved_or_later(VRM_STATUS_FINAL_APPROVED));
    t('Approved still approved_or_later', vrm_assessment_is_approved_or_later(VRM_STATUS_APPROVED));
    t(
        'PENDING_TEAM_LEADER_APPROVAL is pending',
        vrm_assessment_is_pending_approval_status(VRM_STATUS_PENDING_TEAM_LEADER_APPROVAL)
    );
    t('Submitted still pending', vrm_assessment_is_pending_approval_status(VRM_STATUS_SUBMITTED));
    t('IN_REVIEW allows item edit flag', vrm_assessment_status_allows_item_edit(VRM_STATUS_IN_REVIEW));
    t('FINAL_APPROVED does not allow item edit', !vrm_assessment_status_allows_item_edit(VRM_STATUS_FINAL_APPROVED));

    if ($probeId > 0) {
        foreach ($newStatuses as $st) {
            $ok = vrm_assessment_set_status($mysqli, $probeId, $st, null);
            $read = (string) $pdo->query("SELECT status FROM vendor_risk_assessments WHERE id = {$probeId}")->fetchColumn();
            t("can write status {$st}", $ok && $read === $st, "read={$read}");
        }
        // Legacy write still works
        $okLegacy = vrm_assessment_set_status($mysqli, $probeId, VRM_STATUS_DRAFT, null);
        $readLegacy = (string) $pdo->query("SELECT status FROM vendor_risk_assessments WHERE id = {$probeId}")->fetchColumn();
        t('can write legacy Draft', $okLegacy && $readLegacy === 'Draft', "read={$readLegacy}");
    } else {
        t('probe assessment available', false, 'no vendor_risk_assessments rows');
    }
} catch (Throwable $e) {
    t('exception-free run', false, $e->getMessage());
} finally {
    $cleanup();
    mysqli_close($mysqli);
    db_close($pdo);
}

echo "=== RESULT: {$pass} PASS / {$fail} FAIL ===\n";
exit($fail > 0 ? 1 : 0);
