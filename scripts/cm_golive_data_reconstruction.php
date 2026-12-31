<?php
declare(strict_types=1);

/**
 * MBIT Go-Live Control Data Reconstruction Script (Manifest: MBIT-GOLIVE-RECON-20261225)
 *
 * Owner-authorized selective Control-domain cleanup & rebuild.
 * NEVER deletes Risks, Risk Versions, Risk Approvals, Review Snapshots, Mitigations,
 * Risk-Control Mappings, Control Implementations, Legacy Framework Controls, Audit Logs,
 * Users, Teams, Centers, or Projects.
 *
 * Usage:
 *   php scripts/cm_golive_data_reconstruction.php --db=<target_db> --dry-run
 *   php scripts/cm_golive_data_reconstruction.php --db=<target_db> --confirm-manifest=MBIT-GOLIVE-RECON-20261225
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

$opts = getopt('', ['db:', 'dry-run', 'confirm-manifest:', 'actor-uid::']);
$targetDb = trim((string) ($opts['db'] ?? ''));
$dryRun = array_key_exists('dry-run', $opts);
$manifest = trim((string) ($opts['confirm-manifest'] ?? ''));
$actorUid = (int) ($opts['actor-uid'] ?? 9);

const EXPECTED_MANIFEST = 'MBIT-GOLIVE-RECON-20261225';

if ($targetDb === '') {
    fwrite(STDERR, "ERROR: --db=<dbname> is required.\n");
    exit(2);
}
if (!$dryRun && $manifest !== EXPECTED_MANIFEST) {
    fwrite(STDERR, "ERROR: Pass --dry-run OR --confirm-manifest=" . EXPECTED_MANIFEST . "\n");
    exit(2);
}

$host = getenv('SIMPLERISK_DB_HOSTNAME') ?: 'mbrisk-db';
$port = getenv('SIMPLERISK_DB_PORT') ?: '3306';
$user = getenv('SIMPLERISK_DB_USERNAME') ?: 'root';
$pass = getenv('SIMPLERISK_DB_PASSWORD') ?: (getenv('MARIADB_ROOT_PASSWORD') ?: '');

$dsn = "mysql:host={$host};port={$port};dbname={$targetDb};charset=utf8mb4";
$db = new PDO($dsn, $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

$connectedDb = (string) $db->query('SELECT DATABASE()')->fetchColumn();
if ($connectedDb !== $targetDb) {
    fwrite(STDERR, "ABORT: Connected DB '{$connectedDb}' !== requested '{$targetDb}'.\n");
    exit(3);
}

require_once __DIR__ . '/../includes/cm/CmAuditService.php';

function snapshotCounts(PDO $db): array
{
    $tables = [
        'cm_control_families',
        'cm_control_family_map',
        'cm_control_family_framework_map',
        'ce_control_library',
        'cm_measure_catalog',
        'cm_control_measure_map',
        'cm_legacy_control_measure_map',
        'cm_control_team_owners',
        'cm_control_implementations',
        'cm_implementation_measures',
        'cm_implementation_teams',
        'cm_risk_control_mappings',
        'cm_legacy_enterprise_map',
        'cm_legacy_control_registry',
        'cm_audit_log',
        'framework_controls',
        'risks',
        'risk_versions',
        'risk_approvals',
        'risk_approval_history',
        'risk_review_snapshots',
        'risk_controls',
        'risk_control_effectiveness',
        'mitigations',
        'audit_log',
    ];
    $out = [];
    foreach ($tables as $t) {
        $out[$t] = (int) $db->query("SELECT COUNT(*) FROM `{$t}`")->fetchColumn();
    }
    $out['ce_control_library_active'] = (int) $db->query("SELECT COUNT(*) FROM ce_control_library WHERE status = 'active' AND approval_status = 'approved'")->fetchColumn();
    $out['cm_control_family_map_active'] = (int) $db->query("SELECT COUNT(*) FROM cm_control_family_map WHERE membership_status = 'ACTIVE'")->fetchColumn();
    $out['cm_control_family_framework_map_active'] = (int) $db->query("SELECT COUNT(*) FROM cm_control_family_framework_map WHERE membership_status = 'ACTIVE'")->fetchColumn();
    return $out;
}

$before = snapshotCounts($db);
echo "=== MBIT CONTROL DATA RECONSTRUCTION ({$connectedDb}) ===\n";
echo "Mode: " . ($dryRun ? "DRY-RUN (transaction will ROLLBACK)" : "EXECUTE (manifest=" . EXPECTED_MANIFEST . ")") . "\n";

$db->beginTransaction();
try {
    // Step 1: Purge test-family & illegal ARCHIVED/RETIRED mappings in cm_control_family_framework_map
    $delCffm = $db->exec(
        "DELETE cffm FROM cm_control_family_framework_map cffm
         LEFT JOIN cm_legacy_control_registry lcr ON lcr.framework_control_id = cffm.framework_control_id
         WHERE cffm.family_id IN (1, 2, 3)
            OR UPPER(COALESCE(lcr.lifecycle_status, '')) IN ('ARCHIVED', 'RETIRED')"
    );

    // Step 2: Purge REMOVED test-family rows in cm_control_family_map
    $delCfm = $db->exec(
        "DELETE FROM cm_control_family_map
         WHERE family_id IN (1, 3, 5) AND membership_status = 'REMOVED'"
    );

    // Step 3: Purge REMOVED R29 trial-verify rows in cm_legacy_control_measure_map
    $delLcmm = $db->exec(
        "DELETE FROM cm_legacy_control_measure_map
         WHERE membership_status = 'REMOVED' AND notes LIKE 'R29-PROD-TRIAL-VERIFY%'"
    );

    // Step 4: Purge test-control #104 ownership rows
    $delCto = $db->exec(
        "DELETE FROM cm_control_team_owners WHERE library_control_id = 104"
    );

    // Step 5: Remove unreferenced test-garbage control #104 (SC-000004 'control family')
    $delTestCtrl = 0;
    $chk104 = $db->query("SELECT id, control_id, title FROM ce_control_library WHERE id = 104 AND control_id = 'SC-000004' AND title = 'control family'")->fetch();
    if ($chk104) {
        $refCount = (int) $db->query(
            "SELECT (SELECT COUNT(*) FROM cm_control_implementations WHERE library_control_id = 104)
                  + (SELECT COUNT(*) FROM cm_risk_control_mappings WHERE library_control_id = 104)
                  + (SELECT COUNT(*) FROM cm_control_measure_map WHERE library_control_id = 104)
                  + (SELECT COUNT(*) FROM cm_legacy_enterprise_map WHERE enterprise_control_id = 104)"
        )->fetchColumn();
        if ($refCount > 0) {
            throw new RuntimeException("ABORT: Test control #104 has {$refCount} unexpected references.");
        }
        $delTestCtrl = $db->exec("DELETE FROM ce_control_library WHERE id = 104");
    }

    // Step 6: Remove unreferenced test-garbage measure #1 ('control bắc')
    $delTestMsr = 0;
    $chkMsr1 = $db->query("SELECT id, measure_code FROM cm_measure_catalog WHERE id = 1 AND measure_code = 'control bắc'")->fetch();
    if ($chkMsr1) {
        $mRefCount = (int) $db->query(
            "SELECT (SELECT COUNT(*) FROM cm_control_measure_map WHERE measure_id = 1)
                  + (SELECT COUNT(*) FROM cm_implementation_measures WHERE measure_id = 1)
                  + (SELECT COUNT(*) FROM cm_legacy_control_measure_map WHERE measure_id = 1)"
        )->fetchColumn();
        if ($mRefCount > 0) {
            throw new RuntimeException("ABORT: Test measure #1 has {$mRefCount} unexpected references.");
        }
        $delTestMsr = $db->exec("DELETE FROM cm_measure_catalog WHERE id = 1");
    }

    // Step 7: Reactivate valid Security Controls #101..103 (SC-000001..003)
    $reactivated = $db->exec(
        "UPDATE ce_control_library
         SET status = 'active', approval_status = 'approved',
             approved_by = {$actorUid}, approved_at = COALESCE(approved_at, NOW()),
             row_version = row_version + 1, updated_at = NOW()
         WHERE id IN (101, 102, 103) AND control_id IN ('SC-000001', 'SC-000002', 'SC-000003')
           AND (status <> 'active' OR approval_status <> 'approved')"
    );

    // Step 8: Clean cm_control_families — delete test families (1, 2, 5), standardize clean families
    $delTestFams = $db->exec(
        "DELETE FROM cm_control_families
         WHERE id IN (1, 2, 5)
           AND family_code IN ('5235', '2334', 'ENT-CF-001')"
    );

    // Update id=3 (CF-0001 Access Control) -> ENT-CF-002 Access Control & Identity
    $famAccessId = (int) $db->query("SELECT id FROM cm_control_families WHERE id = 3 OR family_code = 'ENT-CF-002' LIMIT 1")->fetchColumn();
    if ($famAccessId > 0) {
        $updFam = $db->prepare(
            "UPDATE cm_control_families
             SET family_code = 'ENT-CF-002',
                 family_name = 'Access Control & Identity',
                 description = 'Standardized Access Control, Identity, Account Management, Access Enforcement, and Information Flow Enforcement controls.',
                 lifecycle_status = 'active',
                 display_order = 2,
                 updated_by = :uid,
                 updated_at = NOW(),
                 row_version = row_version + 1
             WHERE id = :id"
        );
        $updFam->execute([':uid' => $actorUid, ':id' => $famAccessId]);
    } else {
        $insFam = $db->prepare(
            "INSERT INTO cm_control_families (family_code, family_name, description, lifecycle_status, display_order, created_by, updated_by)
             VALUES ('ENT-CF-002', 'Access Control & Identity', 'Standardized Access Control, Identity, Account Management, Access Enforcement, and Information Flow Enforcement controls.', 'active', 2, :uid, :uid)"
        );
        $insFam->execute([':uid' => $actorUid]);
        $famAccessId = (int) $db->lastInsertId();
    }

    // Ensure ENT-CF-001 (Organizational & Governance Controls)
    $famOrgId = (int) $db->query("SELECT id FROM cm_control_families WHERE family_code = 'ENT-CF-001' LIMIT 1")->fetchColumn();
    if ($famOrgId <= 0) {
        $insOrg = $db->prepare(
            "INSERT INTO cm_control_families (family_code, family_name, description, lifecycle_status, display_order, created_by, updated_by)
             VALUES ('ENT-CF-001', 'Organizational & Governance Controls', 'ISO/IEC 27001 Annex A.5 organizational, policy, asset, supplier, incident, and compliance controls.', 'active', 1, :uid, :uid)"
        );
        $insOrg->execute([':uid' => $actorUid]);
        $famOrgId = (int) $db->lastInsertId();
    }

    // Ensure ENT-CF-003 (Technological & Infrastructure Security)
    $famTechId = (int) $db->query("SELECT id FROM cm_control_families WHERE family_code = 'ENT-CF-003' LIMIT 1")->fetchColumn();
    if ($famTechId <= 0) {
        $insTech = $db->prepare(
            "INSERT INTO cm_control_families (family_code, family_name, description, lifecycle_status, display_order, created_by, updated_by)
             VALUES ('ENT-CF-003', 'Technological & Infrastructure Security', 'ISO/IEC 27001 Annex A.8 endpoint, malware, configuration, DLP, logging, and cryptography controls.', 'active', 3, :uid, :uid)"
        );
        $insTech->execute([':uid' => $actorUid]);
        $famTechId = (int) $db->lastInsertId();
    }

    // Step 9: Map all active approved Enterprise Controls into their clean Control Families
    $accessCodes = [
        'ISO27001-A.5.15', 'ISO27001-A.5.16', 'ISO27001-A.5.17', 'ISO27001-A.5.18', 'ISO27001-A.8.2',
        'SC-000001', 'SC-000002', 'SC-000003',
    ];
    $techCodes = [
        'ISO27001-A.8.1', 'ISO27001-A.8.7', 'ISO27001-A.8.9', 'ISO27001-A.8.12', 'ISO27001-A.8.15', 'ISO27001-A.8.24',
    ];

    $allActiveCtrls = $db->query(
        "SELECT id, control_id FROM ce_control_library WHERE status = 'active' AND approval_status = 'approved' ORDER BY id ASC"
    )->fetchAll();

    $insCfm = $db->prepare(
        "INSERT IGNORE INTO cm_control_family_map (family_id, enterprise_control_id, membership_status, added_by)
         VALUES (:fid, :cid, 'ACTIVE', :uid)"
    );
    $mappedEnterprise = 0;
    foreach ($allActiveCtrls as $c) {
        $code = (string) $c['control_id'];
        $cid = (int) $c['id'];
        if (in_array($code, $accessCodes, true)) {
            $fid = $famAccessId;
        } elseif (in_array($code, $techCodes, true)) {
            $fid = $famTechId;
        } else {
            $fid = $famOrgId;
        }
        $insCfm->execute([':fid' => $fid, ':cid' => $cid, ':uid' => $actorUid]);
        $mappedEnterprise += $insCfm->rowCount();
    }

    // Step 10: Map verified eligible Legacy Control #10475 into ENT-CF-002 (Access Control & Identity)
    $mappedLegacy = 0;
    $chk10475 = $db->query(
        "SELECT fc.id FROM framework_controls fc
         LEFT JOIN cm_legacy_control_registry lcr ON lcr.framework_control_id = fc.id
         WHERE fc.id = 10475 AND fc.deleted = 0
           AND COALESCE(fc.control_origin, '') NOT IN ('cm_bridge', 'synthetic_target')
           AND (lcr.id IS NULL OR UPPER(COALESCE(lcr.lifecycle_status, '')) NOT IN ('ARCHIVED', 'RETIRED'))"
    )->fetchColumn();
    if ($chk10475) {
        $insCffm = $db->prepare(
            "INSERT IGNORE INTO cm_control_family_framework_map (family_id, framework_control_id, membership_status, added_by)
             VALUES (:fid, 10475, 'ACTIVE', :uid)"
        );
        $insCffm->execute([':fid' => $famAccessId, ':uid' => $actorUid]);
        $mappedLegacy = $insCffm->rowCount();
    }

    // Step 11: Sync cm_code_sequences
    $db->exec("UPDATE cm_code_sequences SET last_value = 3, updated_at = NOW() WHERE sequence_key = 'CONTROL_FAMILY'");
    $db->exec("UPDATE cm_code_sequences SET last_value = 3, updated_at = NOW() WHERE sequence_key = 'SECURITY_CONTROL'");
    $db->exec("UPDATE cm_code_sequences SET last_value = 35, updated_at = NOW() WHERE sequence_key = 'MEASURE'");

    // Step 12: Integrity assertions before commit
    $after = snapshotCounts($db);

    $protectedTables = [
        'risks', 'risk_versions', 'risk_approvals', 'risk_approval_history',
        'risk_review_snapshots', 'risk_controls', 'risk_control_effectiveness',
        'mitigations', 'audit_log', 'framework_controls', 'cm_legacy_control_registry',
        'cm_legacy_enterprise_map', 'cm_control_implementations', 'cm_implementation_measures',
        'cm_implementation_teams', 'cm_risk_control_mappings', 'cm_control_measure_map',
    ];
    foreach ($protectedTables as $pt) {
        if ($before[$pt] !== $after[$pt]) {
            throw new RuntimeException("PROTECTED TABLE COUNT CHANGED: {$pt} ({$before[$pt]} -> {$after[$pt]})");
        }
    }

    $illegalLegacy = (int) $db->query(
        "SELECT COUNT(*) FROM cm_control_family_framework_map cffm
         JOIN framework_controls fc ON fc.id = cffm.framework_control_id
         LEFT JOIN cm_legacy_control_registry lcr ON lcr.framework_control_id = fc.id
         WHERE cffm.membership_status = 'ACTIVE'
           AND (fc.deleted <> 0
                OR COALESCE(fc.control_origin, '') IN ('cm_bridge', 'synthetic_target')
                OR UPPER(COALESCE(lcr.lifecycle_status, '')) IN ('ARCHIVED', 'RETIRED'))"
    )->fetchColumn();
    if ($illegalLegacy !== 0) {
        throw new RuntimeException("INTEGRITY FAILURE: {$illegalLegacy} illegal Legacy controls in cm_control_family_framework_map.");
    }

    $orphanEnterprise = (int) $db->query(
        "SELECT COUNT(*) FROM ce_control_library c
         WHERE c.status = 'active' AND c.approval_status = 'approved'
           AND NOT EXISTS (
               SELECT 1 FROM cm_control_family_map cfm
               WHERE cfm.enterprise_control_id = c.id AND cfm.membership_status = 'ACTIVE'
           )"
    )->fetchColumn();
    if ($orphanEnterprise !== 0) {
        throw new RuntimeException("INTEGRITY FAILURE: {$orphanEnterprise} active Enterprise Controls have no Family.");
    }

    // Step 13: Append immutable audit log entry
    \Cm\CmAuditService::record($db, 'CONTROL_DOMAIN', 0, 'DATA_RECONSTRUCTION', $actorUid, [
        'manifest' => EXPECTED_MANIFEST,
        'before' => $before,
    ], [
        'manifest' => EXPECTED_MANIFEST,
        'after' => $after,
        'actions' => [
            'deleted_cffm' => $delCffm,
            'deleted_cfm' => $delCfm,
            'deleted_lcmm' => $delLcmm,
            'deleted_cto' => $delCto,
            'deleted_test_ctrl' => $delTestCtrl,
            'deleted_test_msr' => $delTestMsr,
            'reactivated_controls' => $reactivated,
            'deleted_test_families' => $delTestFams,
            'mapped_enterprise' => $mappedEnterprise,
            'mapped_legacy' => $mappedLegacy,
        ],
    ]);

    if ($dryRun) {
        $db->rollBack();
        echo "[DRY-RUN PASS] All assertions passed; transaction rolled back cleanly.\n";
    } else {
        $db->commit();
        echo "[EXECUTED PASS] Reconstruction committed cleanly.\n";
    }

    echo json_encode([
        'database' => $connectedDb,
        'mode' => $dryRun ? 'dry-run' : 'executed',
        'manifest' => EXPECTED_MANIFEST,
        'summary' => [
            'cm_control_families' => [$before['cm_control_families'], $after['cm_control_families']],
            'cm_control_family_map_active' => [$before['cm_control_family_map_active'], $after['cm_control_family_map_active']],
            'cm_control_family_framework_map_active' => [$before['cm_control_family_framework_map_active'], $after['cm_control_family_framework_map_active']],
            'ce_control_library_total' => [$before['ce_control_library'], $after['ce_control_library']],
            'ce_control_library_active' => [$before['ce_control_library_active'], $after['ce_control_library_active']],
            'cm_measure_catalog' => [$before['cm_measure_catalog'], $after['cm_measure_catalog']],
            'cm_legacy_control_measure_map' => [$before['cm_legacy_control_measure_map'], $after['cm_legacy_control_measure_map']],
            'risks_preserved' => $after['risks'],
            'risk_control_effectiveness_preserved' => $after['risk_control_effectiveness'],
            'cm_risk_control_mappings_preserved' => $after['cm_risk_control_mappings'],
            'cm_audit_log_before' => $before['cm_audit_log'],
        ],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    fwrite(STDERR, "RECONSTRUCTION FAILED (ROLLED BACK): " . $e->getMessage() . "\n");
    exit(1);
}
