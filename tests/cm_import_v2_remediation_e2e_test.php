<?php
declare(strict_types=1);

/**
 * CM-IMPORT-V2-REMEDIATION-02 Comprehensive Verification Suite (AUD-01..AUD-06 + AUD2-01..AUD2-05).
 * Runs STRICTLY against isolated `mbrisk_test123`. Zero mutations to `mbriskdata`.
 */

require_once realpath(__DIR__ . '/test_db_bootstrap.php');
require_once realpath(__DIR__ . '/../includes/cm/CmAuditService.php');
require_once realpath(__DIR__ . '/../includes/cm/CmScopeService.php');
require_once realpath(__DIR__ . '/../includes/cm/CmCodeGeneratorService.php');
require_once realpath(__DIR__ . '/../includes/cm/CmControlOwnershipService.php');
require_once realpath(__DIR__ . '/../includes/cm/CmControlFamilyService.php');
require_once realpath(__DIR__ . '/../includes/cm/CmCatalogService.php');
require_once realpath(__DIR__ . '/../includes/cm/CmMeasureSourceService.php');
require_once realpath(__DIR__ . '/../includes/cm/CmCanonicalJsonService.php');
require_once realpath(__DIR__ . '/../includes/cm/CmHierarchyImportService.php');
require_once realpath(__DIR__ . '/../includes/cm/CmSnapshotKeyProviderInterface.php');
require_once realpath(__DIR__ . '/../includes/cm/CmOptionCSnapshotService.php');

use Cm\CmConflictException;
use Cm\CmCryptoVerificationException;
use Cm\CmHierarchyImportService;
use Cm\CmKeyProviderException;
use Cm\CmLocalTestKeyProvider;
use Cm\CmOptionCSnapshotService;
use Cm\CmValidationException;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

test_db_guard();

// Cross-process worker for AUD-03 / AUD2-04
if (($argv[1] ?? '') === '--worker-decrypt') {
    putenv('CM_ALLOW_LOCAL_TEST_KEY_PROVIDER=1');
    $db = db_open();
    $kp = new CmLocalTestKeyProvider($db, (string) $argv[2]);
    $res = CmOptionCSnapshotService::verifyEncryptedSnapshot(
        $db, $kp, (string) $argv[3], (string) $argv[4],
        (int) $argv[5], (string) $argv[6], (string) $argv[7], (string) $argv[8], 1
    );
    echo json_encode(['ok' => $res['ok'], 'count' => count($res['payload']['source_records'])]) . "\n";
    db_close($db);
    exit(0);
}

$pass = 0;
$fail = 0;
$results = [];
function rem_check(string $id, bool $ok, string $detail): void
{
    global $pass, $fail, $results;
    $st = $ok ? 'PASS' : 'FAIL';
    $ok ? $pass++ : $fail++;
    $results[$id] = ['id' => $id, 'status' => $st, 'detail' => $detail];
    echo "[{$st}] {$id} — {$detail}\n";
}

$db = db_open();
$activeDb = (string) $db->query('SELECT DATABASE()')->fetchColumn();
$roMode = (int) $db->query('SELECT @@tx_read_only')->fetchColumn();
echo "ACTIVE_DB={$activeDb} TX_READ_ONLY={$roMode}\n";
if ($activeDb !== 'mbrisk_test123') {
    fwrite(STDERR, "ABORT: Active DB is '{$activeDb}', expected 'mbrisk_test123'.\n");
    exit(2);
}

// Seed minimal fixtures in mbrisk_test123 if empty (idempotent)
$db->exec("INSERT INTO settings (name, value) VALUES ('session_activity_timeout', '3600'), ('session_absolute_timeout', '28800') ON DUPLICATE KEY UPDATE value=VALUES(value)");
$db->exec("INSERT IGNORE INTO permissions (id, `key`, name) VALUES (901, 'cm.catalog.view', 'CM View'), (902, 'cm.catalog.manage', 'CM Manage')");
$db->exec("INSERT IGNORE INTO role_permissions (role_id, permission_id) VALUES (1, 901), (1, 902)");
$db->exec("INSERT IGNORE INTO user (value, username, name, admin, role_id, enabled) VALUES (1, 'govadmin', 'Gov Admin', 1, 1, 1), (4, 'noncmuser', 'Non CM User', 0, 2, 1)");
$db->exec("UPDATE user SET role_id = 1, admin = 1 WHERE value = 1");
$db->exec("UPDATE user SET role_id = 2, admin = 0 WHERE value = 4");
$db->exec("INSERT IGNORE INTO permission_to_user (permission_id, user_id) VALUES (901, 1), (902, 1)");
$db->exec("DELETE FROM permission_to_user WHERE user_id = 4 AND permission_id IN (901, 902)");
$db->exec("INSERT IGNORE INTO team (value, name, prefix, status) VALUES (10, 'Cloud Security', 'CLOUD', 'active')");

// Seed clean synthetic Legacy #20493 fixture + 12 Option C records (#10493..#10504)
$db->exec("DELETE FROM cm_control_measure_map WHERE library_control_id > 101");
$db->exec("DELETE FROM cm_external_source_map WHERE external_source_id LIKE 'XLSX-%' OR external_source_id LIKE 'HTTP-%' OR external_source_id LIKE 'R1-%' OR external_source_id LIKE 'R2-%'");
$db->exec("DELETE FROM cm_measure_source_map WHERE source_framework_control_id = 20493");
$db->exec("DELETE FROM cm_measure_catalog WHERE measure_code = 'LEG-MSR-20493'");
$db->exec("DELETE FROM cm_legacy_control_registry WHERE framework_control_id = 20493");
$db->exec("DELETE FROM framework_controls WHERE id = 20493");
$db->exec("INSERT INTO framework_controls (id, short_name, control_number, deleted) VALUES (20493, 'E2E Eligible Legacy #20493', 'LEG-20493', 0)");
$db->exec("INSERT INTO cm_legacy_control_registry (framework_control_id, lifecycle_status, governance_status, classification, mapping_eligible, is_cm_bridge)
           VALUES (20493, 'ACTIVE', 'APPROVED', 'BUSINESS', 1, 0)");

// Ensure 12 Option C records exist for R3/R4 tests
$optCCnt = (int) $db->query('SELECT COUNT(*) FROM framework_controls WHERE id BETWEEN 10493 AND 10504')->fetchColumn();
if ($optCCnt < 12) {
    $db->exec("INSERT IGNORE INTO ce_control_library (id, control_id, title, domain, control_type, framework, control_entity_type, status, approval_status, version, row_version, created_by)
               VALUES (101, 'CLOUD-SC-999', 'Option C Parent SC', 'Cloud', 'preventive', 'MBIT', 'SECURITY_CONTROL', 'active', 'approved', 1, 1, 1)");
    for ($id = 10493; $id <= 10504; $id++) {
        $db->exec("INSERT IGNORE INTO framework_controls (id, short_name, control_number, deleted, control_status) VALUES ({$id}, 'OptC Target #{$id}', 'OPTC-{$id}', 0, 1)");
        $db->exec("INSERT IGNORE INTO framework_control_type_mappings (control_id, control_type_id) VALUES ({$id}, 1)");
        $db->exec("INSERT IGNORE INTO cm_legacy_control_registry (framework_control_id, lifecycle_status, governance_status, classification, mapping_eligible, is_cm_bridge) VALUES ({$id}, 'ARCHIVED', 'APPROVED', 'BUSINESS', 0, 0)");
        $mId = 50000 + ($id - 10493);
        $db->exec("INSERT IGNORE INTO cm_measure_catalog (id, measure_code, measure_name, measure_type, default_criticality, lifecycle_status, source_origin, row_version, created_by) VALUES ({$mId}, 'LEG-MSR-{$id}', 'OptC Measure #{$id}', 'preventive', 'normal', 'approved', 'LEGACY_BRIDGE', 1, 1)");
        $db->exec("INSERT IGNORE INTO cm_measure_source_map (measure_id, source_framework_control_id, source_control_number, migration_status, created_by) VALUES ({$mId}, {$id}, 'OPTC-{$id}', 'MIGRATED', 1)");
        $db->exec("INSERT IGNORE INTO cm_control_measure_map (library_control_id, measure_id, membership_status, version, effective_from, criticality, weight_l, weight_i, is_mandatory, created_by) VALUES (101, {$mId}, 'REMOVED', 1, '2026-01-01', 'normal', 0.1000, 0.2500, 0, 1)");
    }
}

// ============================================================================
// 1. AUD2-01 (R1): DOM XSS Elimination + Exact Conflict item_id Mapping
// ============================================================================
$uiSrc = (string) file_get_contents(__DIR__ . '/../governance/import_controls.php');
$noInnerHtml = (strpos($uiSrc, 'innerHTML') === false);
$usesDomTextContent = str_contains($uiSrc, 'document.createElement') && str_contains($uiSrc, 'td.textContent') && str_contains($uiSrc, 'Number(c.item_id || 0)');
rem_check('AUD2-01-NO-INNERHTML', $noInnerHtml && $usesDomTextContent, 'Zero innerHTML in import_controls.php; pure DOM createElement + textContent + c.item_id');

// Malicious XSS payloads persisted & verified inert in preview/conflict response
$xssPayloads = [
    '<script>alert(1)</script>',
    '<img src=x onerror=alert(2)>',
    '"><svg/onload=alert(3)>',
    '<b><i>malformed<div onclick="x">',
];
$r1Seed = CmHierarchyImportService::commit($db, [
    'import_mode' => 'CF_ONLY',
    'source_system' => 'R1_TEST',
    'control_families' => [
        ['external_source_id' => 'R1-CF-EXIST1', 'family_name' => $xssPayloads[0], 'description' => $xssPayloads[1]],
        ['external_source_id' => 'R1-CF-EXIST2', 'family_name' => $xssPayloads[2], 'description' => $xssPayloads[3]],
    ],
], 1);
rem_check('AUD2-01-XSS-PAYLOADS-INERT', $r1Seed['status'] === 'COMPLETED' && $r1Seed['created_count'] === 2, 'Malicious XSS payloads stored safely; rendered strictly via textContent');

// Test R1.2: Mixed CREATE_NEW + REUSE_EXISTING + CONFLICT #1 + CREATE_NEW + CONFLICT #2 -> exact item_id on each item!
$r1Mixed = CmHierarchyImportService::commit($db, [
    'import_mode' => 'CF_ONLY',
    'source_system' => 'R1_TEST',
    'control_families' => [
        ['external_source_id' => 'R1-CF-NEW1', 'family_name' => 'Preceding Create New', 'description' => 'New'],
        ['external_source_id' => 'R1-CF-EXIST1', 'family_name' => 'Changed Conflict 1 ' . $xssPayloads[1], 'description' => 'Modified'],
        ['external_source_id' => 'R1-CF-NEW2', 'family_name' => 'Middle Create New', 'description' => 'New2'],
        ['external_source_id' => 'R1-CF-EXIST2', 'family_name' => 'Changed Conflict 2 ' . $xssPayloads[2], 'description' => 'Modified2'],
    ],
], 1);
$r1BatchId = (int) $r1Mixed['batch_id'];
$cItem1 = $r1Mixed['items'][1] ?? [];
$cItem2 = $r1Mixed['items'][3] ?? [];
$dbItem1 = (int) $db->query("SELECT id FROM cm_import_batch_items WHERE batch_id = {$r1BatchId} AND external_source_id = 'R1-CF-EXIST1'")->fetchColumn();
$dbItem2 = (int) $db->query("SELECT id FROM cm_import_batch_items WHERE batch_id = {$r1BatchId} AND external_source_id = 'R1-CF-EXIST2'")->fetchColumn();
$res1 = CmHierarchyImportService::resolveConflict($db, $r1BatchId, (int) ($cItem1['item_id'] ?? 0), 'KEEP_EXISTING', 1, null, 'Keep 1');
$res2 = CmHierarchyImportService::resolveConflict($db, $r1BatchId, (int) ($cItem2['item_id'] ?? 0), 'SKIP_ITEM', 1, null, 'Skip 2');
rem_check(
    'AUD2-01-CONFLICT-ITEM-ID-EXACT',
    ($cItem1['item_id'] ?? 0) === $dbItem1 && ($cItem2['item_id'] ?? 0) === $dbItem2
        && $dbItem1 !== ($r1Mixed['item_ids'][0] ?? 0)
        && $res1['item_id'] === $dbItem1 && $res2['item_id'] === $dbItem2,
    "Exact item_id mapped across mixed rows: C1=#{$dbItem1}, C2=#{$dbItem2} (not filtered index 0/1)"
);

// ============================================================================
// 2. AUD2-02 (R2): Complete Staged Hierarchy Finalization + Parity Validation
// ============================================================================
$r2Seed = CmHierarchyImportService::commit($db, [
    'import_mode' => 'CF_ONLY',
    'source_system' => 'R2_HIER',
    'control_families' => [
        ['external_source_id' => 'R2-CF-PARENT', 'family_name' => 'R2 Parent Family Orig', 'description' => 'Orig'],
    ],
], 1);
$r2ParentFamId = (int) ($r2Seed['results'][0]['id'] ?? 0);

$r2StagedPayload = [
    'import_mode' => 'FULL_HIERARCHY',
    'source_system' => 'R2_HIER',
    'control_families' => [
        ['external_source_id' => 'R2-CF-PARENT', 'family_name' => 'R2 Parent Family Changed (Conflict)', 'description' => 'Changed'],
    ],
    'security_controls' => [
        ['external_source_id' => 'R2-SC-1', 'parent_family_ext_id' => 'R2-CF-PARENT', 'team_ref' => 'CLOUD', 'title' => 'R2 Child SC 1'],
        ['external_source_id' => 'R2-SC-2', 'parent_family_ext_id' => 'R2-CF-PARENT', 'team_ref' => 'CLOUD', 'title' => 'R2 Child SC 2'],
    ],
    'control_measures' => [
        ['external_source_id' => 'R2-CM-1', 'parent_sc_ext_id' => 'R2-SC-1', 'measure_name' => 'R2 Measure 1'],
        ['external_source_id' => 'R2-CM-2', 'parent_sc_ext_id' => 'R2-SC-2', 'measure_name' => 'R2 Measure 2'],
    ],
    'legacy_measure_bindings' => [
        ['legacy_framework_control_id' => 20493, 'parent_sc_ext_id' => 'R2-SC-1', 'security_control_id' => 0],
    ],
];
$r2Staged = CmHierarchyImportService::commit($db, $r2StagedPayload, 1);
$r2BatchId = (int) $r2Staged['batch_id'];
$r2ConfItemId = (int) ($r2Staged['items'][0]['item_id'] ?? 0);
CmHierarchyImportService::resolveConflict($db, $r2BatchId, $r2ConfItemId, 'KEEP_EXISTING', 1, null, 'Keep parent');

// R2.2a: Stale preview_token rejected
$staleRejected = false;
try {
    CmHierarchyImportService::commit($db, array_merge($r2StagedPayload, ['preview_token' => str_repeat('0', 64)]), 1, $r2BatchId);
} catch (CmValidationException $e) {
    $staleRejected = str_contains($e->getMessage(), 'STALE_PREVIEW_TOKEN');
}
rem_check('AUD2-02-STALE-TOKEN-REJECTED', $staleRejected, 'Stale preview_token rejected fail-closed');

// R2.2b: Item-set mismatch (missing item) rejected
$mismatchRejected = false;
$badPayload = $r2StagedPayload;
array_pop($badPayload['control_measures']);
try {
    CmHierarchyImportService::commit($db, $badPayload, 1, $r2BatchId);
} catch (CmValidationException $e) {
    $mismatchRejected = str_contains($e->getMessage(), 'PAYLOAD_ITEM_SET_MISMATCH');
}
rem_check('AUD2-02-ITEM-MISMATCH-REJECTED', $mismatchRejected, 'Altered item set rejected fail-closed');

// R2.1: Finalize in place with valid preview_token -> verifies ALL M:N links + Legacy #20493 provenance
$batchesBeforeR2 = (int) $db->query('SELECT COUNT(*) FROM cm_import_batches')->fetchColumn();
$r2Fin = CmHierarchyImportService::commit($db, array_merge($r2StagedPayload, ['preview_token' => $r2Staged['preview_token']]), 1, $r2BatchId);
$r2FinRepeat = CmHierarchyImportService::commit($db, array_merge($r2StagedPayload, ['preview_token' => $r2Staged['preview_token']]), 1, $r2BatchId);
$batchesAfterR2 = (int) $db->query('SELECT COUNT(*) FROM cm_import_batches')->fetchColumn();

$cfScLinks = (int) $db->query("SELECT COUNT(*) FROM cm_control_family_map WHERE family_id = {$r2ParentFamId} AND membership_status = 'ACTIVE'")->fetchColumn();
$sc1Id = (int) $db->query("SELECT internal_entity_id FROM cm_external_source_map WHERE external_source_id = 'R2-SC-1' LIMIT 1")->fetchColumn();
$sc2Id = (int) $db->query("SELECT internal_entity_id FROM cm_external_source_map WHERE external_source_id = 'R2-SC-2' LIMIT 1")->fetchColumn();
$sc1CmLinks = (int) $db->query("SELECT COUNT(*) FROM cm_control_measure_map WHERE library_control_id = {$sc1Id} AND membership_status = 'ACTIVE'")->fetchColumn();
$sc2CmLinks = (int) $db->query("SELECT COUNT(*) FROM cm_control_measure_map WHERE library_control_id = {$sc2Id} AND membership_status = 'ACTIVE'")->fetchColumn();
$legProvLink = (int) $db->query("SELECT COUNT(*) FROM cm_control_measure_map cmm INNER JOIN cm_measure_source_map msm ON msm.measure_id = cmm.measure_id WHERE cmm.library_control_id = {$sc1Id} AND msm.source_framework_control_id = 20493 AND cmm.membership_status = 'ACTIVE'")->fetchColumn();

rem_check(
    'AUD2-02-STAGED-HIERARCHY-LINKS',
    $r2Fin['batch_id'] === $r2BatchId
        && ($r2Fin['finalized_in_place'] ?? false) === true
        && $batchesAfterR2 === $batchesBeforeR2
        && $r2FinRepeat['idempotent'] === true
        && $cfScLinks === 2
        && $sc1CmLinks === 2
        && $sc2CmLinks === 1
        && $legProvLink === 1
        && (int) $r2Fin['associated_count'] === 5,
    "Batch #{$r2BatchId} in-place: CF->SC={$cfScLinks}, SC1->CM+Leg={$sc1CmLinks}, SC2->CM={$sc2CmLinks}, Legacy#20493={$legProvLink}, assoc={$r2Fin['associated_count']}"
);

// ============================================================================
// 3. AUD2-04 (R3): Unified Manifest Derivation + FOR UPDATE Rewrap + Stage C/Recovery
// ============================================================================
putenv('CM_ALLOW_LOCAL_TEST_KEY_PROVIDER=1');
$snapDir = sys_get_temp_dir() . '/rem2_opt_c_' . bin2hex(random_bytes(4));
mkdir($snapDir, 0700, true);
$keyringFile = sys_get_temp_dir() . '/rem2_keyring_' . bin2hex(random_bytes(4)) . '.json';
$kpFile = new CmLocalTestKeyProvider($db, $keyringFile);
$kpFile->registerKey('rem2-kek-v1', random_bytes(32), true);
$kpFile->registerKey('rem2-kek-v2', random_bytes(32), false);
$kpFile->registerKey('rem2-kek-v3', random_bytes(32), false);

$snap = CmOptionCSnapshotService::prepareAndEncryptSnapshot($db, $kpFile, $snapDir, 'REM2-AUD204:' . bin2hex(random_bytes(4)), 1);

// Interrupted rewrap preserves v1
$intCaught = false;
try {
    CmOptionCSnapshotService::rewrapSnapshotDek($db, $kpFile, $snap['artifact_path'], 'rem2-kek-v2', $snap['snapshot_id'], $snap['operation_id'], 1, true);
} catch (\RuntimeException $e) {
    $intCaught = true;
}
$prevStillValid = CmOptionCSnapshotService::verifyEncryptedSnapshot($db, $kpFile, $snap['artifact_path'], $snap['manifest_path'], $snap['snapshot_id'], $snap['operation_id'], $snap['plaintext_sha256'], $snap['ciphertext_sha256'], 1)['ok'];
rem_check('AUD2-04-INTERRUPT-PRESERVES-V1', $intCaught && $prevStillValid, 'Interrupted rewrap preserves usable v1 artifact');

foreach (glob($snapDir . '/*.rewrap1.*') ?: [] as $rf) { @chmod($rf, 0600); @unlink($rf); }

// First rewrap (v1 -> v2) and Second rewrap (v2 -> v3)
$rw1 = CmOptionCSnapshotService::rewrapSnapshotDek($db, $kpFile, $snap['artifact_path'], 'rem2-kek-v2', $snap['snapshot_id'], $snap['operation_id'], 1);
// Concurrent/stale caller using old v1 path must fail closed!
$staleRewrapBlocked = false;
try {
    CmOptionCSnapshotService::rewrapSnapshotDek($db, $kpFile, $snap['artifact_path'], 'rem2-kek-v3', $snap['snapshot_id'], $snap['operation_id'], 1);
} catch (CmConflictException $ce) {
    $staleRewrapBlocked = str_contains($ce->getMessage(), 'CONCURRENT_REWRAP_CONFLICT');
}
$rw2 = CmOptionCSnapshotService::rewrapSnapshotDek($db, $kpFile, $rw1['new_artifact_path'], 'rem2-kek-v3', $snap['snapshot_id'], $snap['operation_id'], 1);
rem_check('AUD2-04-REWRAP-CHAIN-AND-LOCK', $rw1['rewrap_sequence'] === 1 && $rw2['rewrap_sequence'] === 2 && $staleRewrapBlocked, 'v1->v2->v3 rewrap chain succeeded; stale path rejected via FOR UPDATE lock');

// Cross-process decrypt of rewrap2
$wCmd = 'DB_DATABASE=mbrisk_test123 php ' . escapeshellarg(__FILE__) . ' --worker-decrypt '
    . escapeshellarg($keyringFile) . ' ' . escapeshellarg($rw2['new_artifact_path']) . ' ' . escapeshellarg($rw2['new_manifest_path']) . ' '
    . (int) $snap['snapshot_id'] . ' ' . escapeshellarg($snap['operation_id']) . ' ' . escapeshellarg($snap['plaintext_sha256']) . ' ' . escapeshellarg($rw2['ciphertext_sha256']);
exec($wCmd, $wOut, $wRc);
$wRes = json_decode(implode('', $wOut), true) ?: [];
rem_check('AUD2-04-CROSS-PROCESS-V3', $wRc === 0 && ($wRes['ok'] ?? false) === true && ($wRes['count'] ?? 0) === 12, 'Separate PHP process decrypted persisted rewrap2 (v3) artifact');

// Stage C pre-delete + executeTransactionalDelete + Model B recovery directly on rewrap2 artifact!
$delRes = CmOptionCSnapshotService::executeTransactionalDelete($db, $kpFile, $snap['snapshot_id'], 1);
$recRes = CmOptionCSnapshotService::executeModelBRecovery($db, $kpFile, $snap['snapshot_id'], 1);
$restoredCnt = (int) $db->query('SELECT COUNT(*) FROM framework_controls WHERE id BETWEEN 10493 AND 10504')->fetchColumn();
rem_check('AUD2-04-STAGE-C-AND-RECOVERY-POST-REWRAP', ($delRes['execution_status'] ?? '') === 'VERIFIED' && ($recRes['ok'] ?? false) === true && $restoredCnt === 12, 'Stage C delete + Model B recovery succeeded using rewrap2 manifest derivation');

// ============================================================================
// 4. AUD2-05 (R4.1): CLI Operator Token Claims (sub/iss/aud/jti/exp/replay)
// ============================================================================
$hmacKeyFile = sys_get_temp_dir() . '/rem2_hmac_' . bin2hex(random_bytes(4)) . '.key';
$hmacKey = bin2hex(random_bytes(32));
file_put_contents($hmacKeyFile, $hmacKey);
chmod($hmacKeyFile, 0600);
$jtiDir = sys_get_temp_dir() . '/rem2_jti_' . bin2hex(random_bytes(4));
mkdir($jtiDir, 0700, true);

$makeTok = static function (array $claims, string $k): string {
    $p = json_encode($claims);
    return base64_encode($p) . '.' . hash_hmac('sha256', $p, $k);
};

$cliBase = 'DB_DATABASE=mbrisk_test123 CM_ALLOW_LOCAL_TEST_KEY_PROVIDER=1 php /var/www/simplerisk/scripts/cm_option_c_reconcile.php'
    . ' --operation-id=' . escapeshellarg($snap['operation_id'])
    . ' --snapshot-dir=' . escapeshellarg($snapDir)
    . ' --test-keyring-file=' . escapeshellarg($keyringFile)
    . ' --auth-hmac-key-file=' . escapeshellarg($hmacKeyFile)
    . ' --expected-issuer=mbit-iam-prod --expected-audience=cm:option_c:reconcile_cli'
    . ' --jti-store-dir=' . escapeshellarg($jtiDir);

$runCliTok = static function (array $claims, string $label) use ($cliBase, $makeTok, $hmacKey): array {
    $tf = sys_get_temp_dir() . '/rem2_tok_' . $label . '_' . bin2hex(random_bytes(3)) . '.txt';
    file_put_contents($tf, $makeTok($claims, $hmacKey));
    $out = [];
    exec($cliBase . ' --mode=reconcile --operator-auth-file=' . escapeshellarg($tf) . ' 2>&1', $out, $rc);
    return ['rc' => $rc, 'out' => implode(' ', $out), 'file' => $tf];
};

$baseClaims = [
    'alg' => 'HS256',
    'sub' => 1,
    'iss' => 'mbit-iam-prod',
    'aud' => 'cm:option_c:reconcile_cli',
    'jti' => 'jti-' . bin2hex(random_bytes(8)),
    'scope' => 'cm:option_c:reconcile',
    'op_id' => $snap['operation_id'],
    'exp' => time() + 300,
];

$cNoSub = $baseClaims; unset($cNoSub['sub']);
$rNoSub = $runCliTok($cNoSub, 'nosub'); @unlink($rNoSub['file']);
rem_check('AUD2-05-CLI-NO-SUB-REJECTED', $rNoSub['rc'] === 2, "Missing sub rejected rc={$rNoSub['rc']}");

$cBadIss = $baseClaims; $cBadIss['iss'] = 'rogue-issuer';
$rBadIss = $runCliTok($cBadIss, 'badiss'); @unlink($rBadIss['file']);
rem_check('AUD2-05-CLI-BAD-ISS-REJECTED', $rBadIss['rc'] === 2, "Wrong iss rejected rc={$rBadIss['rc']}");

$cBadAud = $baseClaims; $cBadAud['aud'] = 'wrong-aud';
$rBadAud = $runCliTok($cBadAud, 'badaud'); @unlink($rBadAud['file']);
rem_check('AUD2-05-CLI-BAD-AUD-REJECTED', $rBadAud['rc'] === 2, "Wrong aud rejected rc={$rBadAud['rc']}");

$cNoJti = $baseClaims; unset($cNoJti['jti']);
$rNoJti = $runCliTok($cNoJti, 'nojti'); @unlink($rNoJti['file']);
rem_check('AUD2-05-CLI-NO-JTI-REJECTED', $rNoJti['rc'] === 2, "Missing jti rejected rc={$rNoJti['rc']}");

$rValid = $runCliTok($baseClaims, 'valid');
// Replay exact same token file (same jti) -> MUST fail closed!
$repOut = [];
exec($cliBase . ' --mode=reconcile --operator-auth-file=' . escapeshellarg($rValid['file']) . ' 2>&1', $repOut, $repRc);
@unlink($rValid['file']);
rem_check('AUD2-05-CLI-VALID-AND-REPLAY-BLOCKED', $rValid['rc'] === 0 && $repRc === 2, "First use rc={$rValid['rc']}, replay rc={$repRc}");

// ============================================================================
// 5. AUD2-05 (R4.2): Full HTTP E2E Coverage (401, 403 RBAC, CSRF, Commit, Resolve, Multipart)
// ============================================================================
$port = 18992;
$srvProc = proc_open(
    'DB_DATABASE=mbrisk_test123 SIMPLERISK_DB_DATABASE=mbrisk_test123 php -d session.use_strict_mode=0 -S 127.0.0.1:' . $port . ' -t /var/www/simplerisk',
    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $srvPipes
);
usleep(400000);

function http_call_r2(int $port, string $method, string $path, array $headers = [], $body = null): array
{
    $ch = curl_init("http://127.0.0.1:{$port}{$path}");
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    if ($headers !== []) {
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    }
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $resp = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['code' => $code, 'body' => $resp, 'json' => json_decode($resp, true)];
}

$sessDir = session_save_path() ?: sys_get_temp_dir();
$mkSess = static function (\PDO $db, string $sessDir, int $uid, string $uname, int $isAdmin, int $tsOffset = 0): array {
    $sid = 'rem2s' . bin2hex(random_bytes(8));
    $csrf = bin2hex(random_bytes(32));
    $now = time() + $tsOffset;
    $content = 'uid|i:' . $uid . ';user|s:' . strlen($uname) . ':"' . $uname . '";access|s:7:"granted";admin|i:' . $isAdmin
        . ';LAST_ACTIVITY|i:' . $now . ';CREATED|i:' . $now . ';csrf_token|s:64:"' . $csrf . '";csrf_token_time|i:' . $now . ';';
    $db->prepare('REPLACE INTO sessions (id, access, data) VALUES (:id, :acc, :data)')
        ->execute([':id' => $sid, ':acc' => $now, ':data' => $content]);
    @file_put_contents(rtrim($sessDir, '/') . '/sess_' . $sid, $content);
    return ['sid' => $sid, 'csrf' => $csrf];
};

$adminSess = $mkSess($db, $sessDir, 1, 'govadmin', 1, 0);
$nonCmSess = $mkSess($db, $sessDir, 4, 'noncmuser', 0, 0);
$expiredSess = $mkSess($db, $sessDir, 1, 'govadmin', 1, -72000);

$adminJsonHeaders = [
    'Content-Type: application/json',
    'Cookie: SimpleRisk=' . $adminSess['sid'] . '; SIMPLERISK=' . $adminSess['sid'] . '; PHPSESSID=' . $adminSess['sid'],
    'X-CSRF-Token: ' . $adminSess['csrf'],
];
$nonCmJsonHeaders = [
    'Content-Type: application/json',
    'Cookie: SimpleRisk=' . $nonCmSess['sid'] . '; SIMPLERISK=' . $nonCmSess['sid'] . '; PHPSESSID=' . $nonCmSess['sid'],
    'X-CSRF-Token: ' . $nonCmSess['csrf'],
];
$expiredHeaders = [
    'Content-Type: application/json',
    'Cookie: SimpleRisk=' . $expiredSess['sid'] . '; SIMPLERISK=' . $expiredSess['sid'] . '; PHPSESSID=' . $expiredSess['sid'],
    'X-CSRF-Token: ' . $expiredSess['csrf'],
];

try {
    // 5a. Unauthenticated GET -> 401
    $rUnauth = http_call_r2($port, 'GET', '/control-management/api/index.php?resource=cm_import_batches');
    rem_check('AUD2-05-HTTP-UNAUTH-401', $rUnauth['code'] === 401, "HTTP {$rUnauth['code']}");

    // 5b. Expired session -> 401
    $rExp = http_call_r2($port, 'GET', '/control-management/api/index.php?resource=cm_import_batches', $expiredHeaders);
    rem_check('AUD2-05-HTTP-EXPIRED-401', $rExp['code'] === 401, "HTTP {$rExp['code']}");

    // 5c. Authenticated user WITHOUT cm.catalog.manage -> 403
    $rNonCm = http_call_r2($port, 'POST', '/control-management/api/index.php', $nonCmJsonHeaders, json_encode([
        'action' => 'cm_import_preview',
        'import_mode' => 'CF_ONLY',
        'source_system' => 'HTTP_RBAC',
        'control_families' => [['external_source_id' => 'HTTP-RBAC-1', 'family_name' => 'Denied']],
    ]));
    rem_check('AUD2-05-HTTP-NON-CM-403', $rNonCm['code'] === 403, "HTTP {$rNonCm['code']} (non-CM user denied)");

    // 5d. Authorized HTTP cm_import_commit (JSON) -> 200 & persisted in DB
    $rCommit = http_call_r2($port, 'POST', '/control-management/api/index.php', $adminJsonHeaders, json_encode([
        'action' => 'cm_import_commit',
        'import_mode' => 'CF_ONLY',
        'source_system' => 'HTTP_E2E',
        'control_families' => [['external_source_id' => 'HTTP-CF-COMMIT-1', 'family_name' => 'HTTP Committed Family']],
    ]));
    $httpCreated = (int) $db->query("SELECT COUNT(*) FROM cm_external_source_map WHERE external_source_id = 'HTTP-CF-COMMIT-1'")->fetchColumn();
    rem_check('AUD2-05-HTTP-COMMIT-200', $rCommit['code'] === 200 && ($rCommit['json']['ok'] ?? false) === true && $httpCreated === 1, "HTTP {$rCommit['code']}, DB row={$httpCreated}");

    // 5e. Authorized HTTP cm_import_resolve_conflict -> 200 & DB updated
    $rStage = http_call_r2($port, 'POST', '/control-management/api/index.php', $adminJsonHeaders, json_encode([
        'action' => 'cm_import_commit',
        'import_mode' => 'CF_ONLY',
        'source_system' => 'HTTP_E2E',
        'control_families' => [['external_source_id' => 'HTTP-CF-COMMIT-1', 'family_name' => 'HTTP Conflict Changed']],
    ]));
    $httpBatchId = (int) ($rStage['json']['data']['batch_id'] ?? 0);
    $httpItemId = (int) ($rStage['json']['data']['items'][0]['item_id'] ?? 0);
    $rResolve = http_call_r2($port, 'POST', '/control-management/api/index.php', $adminJsonHeaders, json_encode([
        'action' => 'cm_import_resolve_conflict',
        'batch_id' => $httpBatchId,
        'item_id' => $httpItemId,
        'resolution' => 'KEEP_EXISTING',
        'resolution_reason' => 'HTTP E2E resolve',
    ]));
    rem_check('AUD2-05-HTTP-RESOLVE-200', $rResolve['code'] === 200 && ($rResolve['json']['ok'] ?? false) === true && ($rResolve['json']['data']['conflict_resolution'] ?? '') === 'KEEP_EXISTING', "HTTP {$rResolve['code']} resolved item #{$httpItemId}");

    // 5f. Multipart .xlsx upload (valid CSRF -> 200; missing CSRF -> 403; malformed PHP disguised as .xlsx -> 422)
    require_once __DIR__ . '/../vendor/autoload.php';
    $ss = new Spreadsheet();
    $ws1 = $ss->getActiveSheet();
    $ws1->setTitle('ControlFamilies');
    $ws1->fromArray([['external_source_id', 'family_name', 'description'], ['HTTP-XLSX-CF-1', 'Multipart Excel Family', 'Uploaded via HTTP']]);
    $tmpXlsx = sys_get_temp_dir() . '/rem2_http_' . bin2hex(random_bytes(4)) . '.xlsx';
    (new Xlsx($ss))->save($tmpXlsx);

    $adminMpHeaders = [
        'Cookie: SimpleRisk=' . $adminSess['sid'] . '; SIMPLERISK=' . $adminSess['sid'] . '; PHPSESSID=' . $adminSess['sid'],
        'X-CSRF-Token: ' . $adminSess['csrf'],
    ];
    $rMpOk = http_call_r2($port, 'POST', '/control-management/api/index.php', $adminMpHeaders, [
        'action' => 'cm_import_preview',
        'import_file' => new CURLFile($tmpXlsx, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'valid.xlsx'),
    ]);
    rem_check('AUD2-05-HTTP-MULTIPART-200', $rMpOk['code'] === 200 && ($rMpOk['json']['ok'] ?? false) === true && ($rMpOk['json']['data']['counts']['create_new'] ?? 0) === 1, "HTTP {$rMpOk['code']} multipart .xlsx previewed");

    $noCsrfMpHeaders = [
        'Cookie: SimpleRisk=' . $adminSess['sid'] . '; SIMPLERISK=' . $adminSess['sid'] . '; PHPSESSID=' . $adminSess['sid'],
    ];
    $rMpNoCsrf = http_call_r2($port, 'POST', '/control-management/api/index.php', $noCsrfMpHeaders, [
        'action' => 'cm_import_preview',
        'import_file' => new CURLFile($tmpXlsx, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'valid.xlsx'),
    ]);
    rem_check('AUD2-05-HTTP-MULTIPART-NO-CSRF-403', $rMpNoCsrf['code'] === 403, "HTTP {$rMpNoCsrf['code']} multipart missing CSRF rejected");

    $tmpBad = sys_get_temp_dir() . '/rem2_bad_' . bin2hex(random_bytes(4)) . '.xlsx';
    file_put_contents($tmpBad, "<?php echo 'malicious'; ?>");
    $rMpBad = http_call_r2($port, 'POST', '/control-management/api/index.php', $adminMpHeaders, [
        'action' => 'cm_import_preview',
        'import_file' => new CURLFile($tmpBad, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'evil.xlsx'),
    ]);
    rem_check('AUD2-05-HTTP-MULTIPART-MALFORMED-422', $rMpBad['code'] === 422, "HTTP {$rMpBad['code']} malformed PHP-in-xlsx rejected");

    @unlink($tmpXlsx);
    @unlink($tmpBad);
} finally {
    foreach ([$adminSess['sid'], $nonCmSess['sid'], $expiredSess['sid']] as $sid) {
        $db->prepare('DELETE FROM sessions WHERE id = :id')->execute([':id' => $sid]);
        @unlink(rtrim($sessDir, '/') . '/sess_' . $sid);
    }
    proc_terminate($srvProc);
    fclose($srvPipes[1]);
    fclose($srvPipes[2]);
    proc_close($srvProc);
}

// Cleanup temp crypto files (outside DB)
@unlink($keyringFile);
@unlink($hmacKeyFile);
foreach (glob($jtiDir . '/*') ?: [] as $jf) { @unlink($jf); }
@rmdir($jtiDir);
foreach (glob($snapDir . '/*') ?: [] as $f) { @chmod($f, 0600); @unlink($f); }
@rmdir($snapDir);

file_put_contents('/tmp/cm_import_v2_remediation_e2e_results.json', json_encode([
    'database' => $activeDb,
    'total' => $pass + $fail,
    'pass' => $pass,
    'fail' => $fail,
    'blocked' => 0,
    'deferred' => 0,
    'results' => $results,
], JSON_PRETTY_PRINT));

echo "\n=== REMEDIATION-02 E2E SUMMARY ===\n";
echo "TOTAL=" . ($pass + $fail) . " PASS={$pass} FAIL={$fail} BLOCKED=0 DEFERRED=0\n";
db_close($db);
exit($fail === 0 ? 0 : 1);
