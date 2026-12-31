<?php
declare(strict_types=1);

/**
 * R7-W5 — Continuous Assurance, Expiry & Control Owner Readiness Monitor (STRICTLY READ-ONLY).
 * Enforces SET SESSION TRANSACTION READ ONLY + START TRANSACTION READ ONLY + @@tx_read_only = 1.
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

$today = date('Y-m-d');
$in30d = date('Y-m-d', strtotime('+30 days'));
$in14d = date('Y-m-d', strtotime('+14 days'));

// 1. Enterprise Catalog & Operational Maturation KPIs
$catTotal = (int) $pdo->query("SELECT COUNT(*) FROM ce_control_library WHERE status = 'active' AND approval_status = 'approved'")->fetchColumn();
$catOwned = (int) $pdo->query("SELECT COUNT(*) FROM ce_control_library WHERE status = 'active' AND approval_status = 'approved' AND owner_user_id IS NOT NULL")->fetchColumn();
$catWithMeasures = (int) $pdo->query("SELECT COUNT(DISTINCT library_control_id) FROM cm_control_measure_map WHERE effective_to IS NULL OR effective_to >= CURDATE()")->fetchColumn();
$catWithImpl = (int) $pdo->query("SELECT COUNT(DISTINCT library_control_id) FROM cm_control_implementations WHERE status = 'active'")->fetchColumn();
$catWithValidOce = (int) $pdo->query("SELECT COUNT(DISTINCT ci.library_control_id) FROM cm_control_assessments ca INNER JOIN cm_control_implementations ci ON ci.id = ca.implementation_id WHERE ca.workflow_status = 'approved' AND (ca.valid_until IS NULL OR ca.valid_until >= CURDATE())")->fetchColumn();

// 2. Expiry & Exception TTL Monitors
$oceExpiring30d = $pdo->prepare("SELECT ca.id, ca.implementation_id, cl.control_id, ca.assessment_period, ca.valid_until FROM cm_control_assessments ca INNER JOIN cm_control_implementations ci ON ci.id = ca.implementation_id INNER JOIN ce_control_library cl ON cl.id = ci.library_control_id WHERE ca.workflow_status = 'approved' AND ca.valid_until IS NOT NULL AND ca.valid_until <= :d ORDER BY ca.valid_until ASC");
$oceExpiring30d->execute([':d' => $in30d]);

$excExpiring14d = $pdo->prepare("SELECT im.id, im.implementation_id, mc.measure_code, im.exception_id, im.exception_expires_at FROM cm_implementation_measures im INNER JOIN cm_measure_catalog mc ON mc.id = im.measure_id WHERE im.exception_expires_at IS NOT NULL AND im.exception_expires_at <= :d ORDER BY im.exception_expires_at ASC");
$excExpiring14d->execute([':d' => $in14d]);

// 3. Control Owner Action Queue (Active Implementations with NOT_IMPLEMENTED / unassessed measures)
$ownerQueue = $pdo->query(
    "SELECT ci.id AS implementation_id, cl.id AS library_control_id, cl.control_id, cl.title, cl.owner_user_id,
            ci.framework_control_id AS bridge_id,
            COUNT(im.id) AS total_measures,
            SUM(im.implementation_status = 'IMPLEMENTED') AS implemented_measures,
            (SELECT COUNT(*) FROM cm_control_assessments ca WHERE ca.implementation_id = ci.id AND ca.workflow_status = 'approved' AND (ca.valid_until IS NULL OR ca.valid_until >= CURDATE())) AS valid_oce_count,
            (SELECT COUNT(DISTINCT ev.id) FROM cm_evidence_attachments ev INNER JOIN cm_measure_assessments ma ON ev.entity_type = 'MEASURE_ASSESSMENT' AND ev.entity_id = ma.id INNER JOIN cm_implementation_measures im2 ON im2.id = ma.implementation_measure_id WHERE im2.implementation_id = ci.id AND ev.is_archived = 0) AS active_evidence_count
     FROM cm_control_implementations ci
     INNER JOIN ce_control_library cl ON cl.id = ci.library_control_id
     LEFT JOIN cm_implementation_measures im ON im.implementation_id = ci.id
     WHERE ci.status = 'active'
     GROUP BY ci.id, cl.id, cl.control_id, cl.title, cl.owner_user_id, ci.framework_control_id
     ORDER BY ci.id"
)->fetchAll();

// 4. 7 Live Legacy-CE Risks Cutover Readiness Dashboard
$liveLegacyRisks = $pdo->query(
    "SELECT r.id AS risk_id, r.risk_code, r.center_id,
            COUNT(rce.id) AS legacy_rce_rows,
            COUNT(DISTINCT rce.control_id) AS distinct_legacy_controls,
            GROUP_CONCAT(DISTINCT rce.status ORDER BY rce.status) AS stages,
            (SELECT COUNT(*) FROM cm_risk_control_mappings rcm WHERE rcm.risk_id = r.id AND rcm.workflow_status = 'approved') AS enterprise_rcm_count,
            (SELECT COUNT(*) FROM risk_control_effectiveness rce2 WHERE rce2.risk_id = r.id AND rce2.cm_risk_control_assessment_id IS NOT NULL) AS enterprise_synced_rce_count
     FROM risks r
     INNER JOIN risk_control_effectiveness rce ON rce.risk_id = r.id AND rce.cm_risk_control_assessment_id IS NULL
     GROUP BY r.id, r.risk_code, r.center_id
     ORDER BY r.id"
)->fetchAll();

foreach ($liveLegacyRisks as &$lr) {
    $hasBoth = strpos((string) $lr['stages'], 'current') !== false && strpos((string) $lr['stages'], 'planned') !== false;
    $sameCtrl = ((int) $lr['distinct_legacy_controls'] === 1);
    $lr['cutover_mode_required'] = ($hasBoth && $sameCtrl) ? 'PAIRED_STAGE_ATOMIC' : ($hasBoth ? 'TWO_STAGE_OR_PAIRED' : 'SINGLE_STAGE_ATOMIC');
    $lr['ready_for_cutover'] = ((int) $lr['enterprise_rcm_count'] > 0 && $catWithValidOce > 0);
}
unset($lr);

// 5. Orphan RCE Breakdown (LEG-DEC-07)
$orphanBreakdown = $pdo->query(
    "SELECT rce.status, rce.ce_source, COUNT(*) AS cnt
     FROM risk_control_effectiveness rce
     LEFT JOIN risks r ON r.id = rce.risk_id
     WHERE r.id IS NULL
     GROUP BY rce.status, rce.ce_source
     ORDER BY cnt DESC"
)->fetchAll();

$out = [
    'timestamp_utc' => gmdate('Y-m-d H:i:s'),
    'database' => (string) $pdo->query('SELECT DATABASE()')->fetchColumn(),
    'tx_read_only' => (int) $pdo->query('SELECT @@tx_read_only')->fetchColumn(),
    'kpis' => [
        'active_approved_enterprise_controls' => $catTotal,
        'controls_with_owner' => $catOwned,
        'controls_with_measures' => $catWithMeasures,
        'controls_with_active_implementation' => $catWithImpl,
        'controls_with_valid_approved_oce' => $catWithValidOce,
        'live_legacy_ce_risks_remaining' => count($liveLegacyRisks),
        'live_risks_cutover_completed' => (int) $pdo->query('SELECT COUNT(DISTINCT risk_id) FROM risk_control_effectiveness WHERE cm_risk_control_assessment_id IS NOT NULL')->fetchColumn(),
        'bridge_leak_count' => (int) $pdo->query('SELECT COUNT(*) FROM cm_legacy_control_registry WHERE is_cm_bridge = 1')->fetchColumn(),
    ],
    'expiry_alerts' => [
        'oce_expiring_within_30d' => $oceExpiring30d->fetchAll(),
        'exceptions_expiring_within_14d' => $excExpiring14d->fetchAll(),
    ],
    'control_owner_completion_queue' => $ownerQueue,
    'live_legacy_risks_cutover_dashboard' => $liveLegacyRisks,
    'orphan_rce_breakdown' => $orphanBreakdown,
    'protected_hashes' => [
        'includes/ce_pipeline.php' => hash_file('sha256', realpath(__DIR__ . '/../includes/ce_pipeline.php')),
        'includes/cm/CmOceEngine.php' => hash_file('sha256', realpath(__DIR__ . '/../includes/cm/CmOceEngine.php')),
        'includes/cm/CmEvidenceService.php' => hash_file('sha256', realpath(__DIR__ . '/../includes/cm/CmEvidenceService.php')),
        'includes/cm/CmLegacyCutoverGuard.php' => hash_file('sha256', realpath(__DIR__ . '/../includes/cm/CmLegacyCutoverGuard.php')),
    ],
];

$pdo->rollBack();
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
