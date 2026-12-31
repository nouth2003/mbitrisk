<?php
declare(strict_types=1);

/**
 * Phase 6 — Full System Data Reconciliation Script (STRICTLY READ-ONLY).
 * Enforces SET SESSION TRANSACTION READ ONLY + START TRANSACTION READ ONLY + @@tx_read_only = 1 (fail-closed).
 */

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}

require_once realpath(__DIR__ . '/../includes/config.php');

$targetDb = getenv('DB_DATABASE') ?: DB_DATABASE;
$dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', DB_HOSTNAME, DB_PORT, $targetDb);
$pdo = new PDO($dsn, DB_USERNAME, DB_PASSWORD, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

$pdo->exec('SET SESSION TRANSACTION READ ONLY');
$pdo->exec('START TRANSACTION READ ONLY');
if ((int) $pdo->query('SELECT @@tx_read_only')->fetchColumn() !== 1) {
    fwrite(STDERR, "ABORT: @@tx_read_only is not 1 on {$targetDb}\n");
    exit(2);
}

$riskScoring = $pdo->query('SELECT * FROM risk_scoring ORDER BY id')->fetchAll();
$rceAll = $pdo->query('SELECT * FROM risk_control_effectiveness ORDER BY id')->fetchAll();

$out = [
    'timestamp_utc' => gmdate('Y-m-d H:i:s'),
    'database' => (string) $pdo->query('SELECT DATABASE()')->fetchColumn(),
    'server_version' => (string) $pdo->query('SELECT VERSION()')->fetchColumn(),
    'tx_read_only' => (int) $pdo->query('SELECT @@tx_read_only')->fetchColumn(),
    'controls' => [
        'framework_controls_total' => (int) $pdo->query('SELECT COUNT(*) FROM framework_controls')->fetchColumn(),
        'framework_controls_active' => (int) $pdo->query('SELECT COUNT(*) FROM framework_controls WHERE deleted = 0')->fetchColumn(),
        'framework_controls_bridge_10488' => $pdo->query("SELECT id, short_name, control_number, control_origin, deleted FROM framework_controls WHERE id = 10488")->fetch(),
        'framework_controls_legacy_10475' => $pdo->query("SELECT id, short_name, deleted, is_implicit, definition_source FROM framework_controls WHERE id = 10475")->fetch(),
        'ce_control_library_total' => (int) $pdo->query('SELECT COUNT(*) FROM ce_control_library')->fetchColumn(),
        'ce_control_library_active_approved' => (int) $pdo->query("SELECT COUNT(*) FROM ce_control_library WHERE status = 'active' AND approval_status = 'approved'")->fetchColumn(),
    ],
    'legacy_registry' => [
        'total' => (int) $pdo->query('SELECT COUNT(*) FROM cm_legacy_control_registry')->fetchColumn(),
        'by_classification_lifecycle' => $pdo->query('SELECT classification, lifecycle_status, governance_status, COUNT(*) AS cnt FROM cm_legacy_control_registry GROUP BY classification, lifecycle_status, governance_status ORDER BY classification, lifecycle_status')->fetchAll(),
        'by_scope' => $pdo->query('SELECT scope_type, COUNT(*) AS cnt FROM cm_legacy_control_registry GROUP BY scope_type ORDER BY scope_type')->fetchAll(),
        'bridge_leak_count' => (int) $pdo->query('SELECT COUNT(*) FROM cm_legacy_control_registry WHERE is_cm_bridge = 1')->fetchColumn(),
    ],
    'legacy_enterprise_map' => [
        'total' => (int) $pdo->query('SELECT COUNT(*) FROM cm_legacy_enterprise_map')->fetchColumn(),
        'rows' => $pdo->query('SELECT id, legacy_registry_id, enterprise_control_id, mapping_type, mapping_status, mapping_confidence, maker_user_id, checker_user_id, effective_from, active_pair_key FROM cm_legacy_enterprise_map ORDER BY id')->fetchAll(),
    ],
    'enterprise_cm' => [
        'implementations' => (int) $pdo->query('SELECT COUNT(*) FROM cm_control_implementations')->fetchColumn(),
        'measure_catalog' => (int) $pdo->query('SELECT COUNT(*) FROM cm_measure_catalog')->fetchColumn(),
        'control_assessments_approved' => (int) $pdo->query("SELECT COUNT(*) FROM cm_control_assessments WHERE workflow_status = 'approved'")->fetchColumn(),
        'risk_control_mappings' => (int) $pdo->query('SELECT COUNT(*) FROM cm_risk_control_mappings')->fetchColumn(),
        'evidence_attachments_active' => (int) $pdo->query('SELECT COUNT(*) FROM cm_evidence_attachments WHERE is_archived = 0')->fetchColumn(),
        'cm_audit_log_total' => (int) $pdo->query('SELECT COUNT(*) FROM cm_audit_log')->fetchColumn(),
    ],
    'risks_and_rce' => [
        'live_risks_total' => (int) $pdo->query('SELECT COUNT(*) FROM risks')->fetchColumn(),
        'risk_scoring_total' => count($riskScoring),
        'risk_scoring_sha256' => hash('sha256', json_encode($riskScoring)),
        'rce_total' => count($rceAll),
        'rce_sha256' => hash('sha256', json_encode($rceAll)),
        'rce_live_rows' => (int) $pdo->query('SELECT COUNT(*) FROM risk_control_effectiveness rce INNER JOIN risks r ON r.id = rce.risk_id')->fetchColumn(),
        'rce_live_distinct_risks' => (int) $pdo->query('SELECT COUNT(DISTINCT rce.risk_id) FROM risk_control_effectiveness rce INNER JOIN risks r ON r.id = rce.risk_id')->fetchColumn(),
        'rce_orphan_rows' => (int) $pdo->query('SELECT COUNT(*) FROM risk_control_effectiveness rce LEFT JOIN risks r ON r.id = rce.risk_id WHERE r.id IS NULL')->fetchColumn(),
        'rce_cm_owned_rows' => (int) $pdo->query('SELECT COUNT(*) FROM risk_control_effectiveness WHERE cm_risk_control_assessment_id IS NOT NULL')->fetchColumn(),
    ],
    'feature_flags' => $pdo->query("SELECT name, value FROM settings WHERE name IN ('gov_legacy_readonly_enabled', 'gov_cm_unified_ui_enabled', 'cm_ce_live_sync_enabled') ORDER BY name")->fetchAll(),
    'protected_hashes' => [
        'includes/ce_pipeline.php' => hash_file('sha256', realpath(__DIR__ . '/../includes/ce_pipeline.php')),
        'includes/cm/CmOceEngine.php' => hash_file('sha256', realpath(__DIR__ . '/../includes/cm/CmOceEngine.php')),
        'includes/cm/CmEvidenceService.php' => hash_file('sha256', realpath(__DIR__ . '/../includes/cm/CmEvidenceService.php')),
        'includes/cm/CmLegacyControlService.php' => hash_file('sha256', realpath(__DIR__ . '/../includes/cm/CmLegacyControlService.php')),
        'includes/cm/CmLegacyControlReadOnlyGuard.php' => hash_file('sha256', realpath(__DIR__ . '/../includes/cm/CmLegacyControlReadOnlyGuard.php')),
        'includes/cm/CmLegacyCutoverGuard.php' => hash_file('sha256', realpath(__DIR__ . '/../includes/cm/CmLegacyCutoverGuard.php')),
    ],
];

$pdo->rollBack();
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
