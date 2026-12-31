<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Phase 10.3 — Version integrity (SHA-256) tests.
 *
 * docker exec mbrisk-web php /var/www/simplerisk/scripts/vrm_phase10_3_version_integrity.php
 */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/../includes/config.php'));
require_once(realpath(__DIR__ . '/../includes/functions.php'));
require_once(realpath(__DIR__ . '/../includes/version.php'));
require_once(realpath(__DIR__ . '/../vrm/includes/vrm_assessment_versioning.php'));
require_once(realpath(__DIR__ . '/../vrm/includes/vrm_audit.php'));

$ASSESSMENT_ID = 44;
$ADMIN_ID = 9;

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

echo "=== Phase 10.3 Version Integrity ===\n";
echo 'APP_VERSION=' . APP_VERSION . PHP_EOL;

$mysqli = mysqli_connect(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int) DB_PORT);
$pdo = db_open();

$snap = $pdo->query("SELECT status, current_version_no FROM vendor_risk_assessments WHERE id={$ASSESSMENT_ID}")
    ->fetch(PDO::FETCH_ASSOC);

$cleanup = static function () use ($mysqli, $pdo, $ASSESSMENT_ID, $snap): void {
    mysqli_query(
        $mysqli,
        "DELETE FROM vrm_assessment_versions
         WHERE assessment_id = {$ASSESSMENT_ID}
           AND reason IN ('INITIAL','APPROVED','REVIEWER_EDIT')
           AND created_at >= (NOW() - INTERVAL 1 HOUR)"
    );
    mysqli_query(
        $mysqli,
        "DELETE FROM audit_logs
         WHERE entity_type='vrm_assessment' AND entity_id={$ASSESSMENT_ID}
           AND action_type='VRM_VERSION_INTEGRITY_FAILURE'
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
    t('versions table ready', vrm_assessment_versions_table_ready($mysqli));
    t('hash_value column present', vrm_versioning_column_exists($mysqli, 'vrm_assessment_versions', 'hash_value'));
    t('APP_VERSION is 20260768-001', APP_VERSION === '20260768-001');

    mysqli_query(
        $mysqli,
        "UPDATE vendor_risk_assessments SET status='Draft' WHERE id={$ASSESSMENT_ID}"
    );

    $created = vrm_create_assessment_version(
        $mysqli,
        $ASSESSMENT_ID,
        $ADMIN_ID,
        VRM_VERSION_REASON_INITIAL,
        false
    );
    t('create version success', !empty($created['success']), json_encode($created['error'] ?? ''));
    $version = $created['version'] ?? [];
    $version_id = (int) ($version['id'] ?? 0);
    $stored_hash = (string) ($version['hash_value'] ?? '');
    $json = (string) ($version['snapshot_json'] ?? '');
    t('hash_value stored', $stored_hash !== '' && strlen($stored_hash) === 64, $stored_hash);
    t(
        'hash matches SHA256(snapshot_json)',
        $stored_hash !== '' && hash_equals($stored_hash, hash('sha256', $json))
    );
    t('integrity_ok on read', !empty($version['integrity_ok']));

    $reread = vrm_get_assessment_version_by_id($mysqli, $version_id);
    t('reread integrity_ok', is_array($reread) && !empty($reread['integrity_ok']));

    // Tamper snapshot_json while keeping old hash → failure
    mysqli_query(
        $mysqli,
        "UPDATE vrm_assessment_versions
         SET snapshot_json = CONCAT(snapshot_json, '{\"tamper\":true}')
         WHERE id = {$version_id}"
    );
    $tampered = vrm_get_assessment_version_by_id($mysqli, $version_id);
    t('tamper detected integrity_ok=false', is_array($tampered) && empty($tampered['integrity_ok']));

    $auditCount = (int) $pdo->query(
        "SELECT COUNT(*) FROM audit_logs
         WHERE entity_type='vrm_assessment' AND entity_id={$ASSESSMENT_ID}
           AND action_type='VRM_VERSION_INTEGRITY_FAILURE'
           AND created_at >= (NOW() - INTERVAL 5 MINUTE)"
    )->fetchColumn();
    t('VRM_VERSION_INTEGRITY_FAILURE audit logged', $auditCount >= 1, "count={$auditCount}");

    $denied = vrm_update_assessment_version($mysqli, $version_id, ['snapshot_json' => '{}']);
    t('update old version denied', empty($denied['success']) && (int) ($denied['code'] ?? 0) === 403);

    // Restore valid hash/json for cleanup path
    $goodJson = json_encode(['assessment' => ['id' => $ASSESSMENT_ID], 'risk_items' => [], 'captured_at' => gmdate('c')], JSON_UNESCAPED_UNICODE);
    $goodHash = hash('sha256', (string) $goodJson);
    $stmt = mysqli_prepare(
        $mysqli,
        'UPDATE vrm_assessment_versions SET snapshot_json = ?, hash_value = ? WHERE id = ?'
    );
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, 'ssi', $goodJson, $goodHash, $version_id);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    }
    $fixed = vrm_get_assessment_version_by_id($mysqli, $version_id);
    t('restored row verifies', is_array($fixed) && !empty($fixed['integrity_ok']));
} catch (Throwable $e) {
    t('exception-free run', false, $e->getMessage());
} finally {
    $cleanup();
    mysqli_close($mysqli);
    db_close($pdo);
}

echo "=== RESULT: {$pass} PASS / {$fail} FAIL ===\n";
exit($fail > 0 ? 1 : 0);
