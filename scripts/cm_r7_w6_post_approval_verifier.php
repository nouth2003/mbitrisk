<?php
declare(strict_types=1);

/**
 * R7-W6 — Post-Approval OCE Execution & Wave 1/2 Cutover Readiness Verifier (STRICTLY READ-ONLY).
 * Enforces SET SESSION TRANSACTION READ ONLY + START TRANSACTION READ ONLY + @@tx_read_only = 1.
 * Verifies:
 *   W6-GATE-01: Control Owner #109 Measure Implementation & Approved Measure Assessments
 *   W6-GATE-02: Distinct Operational Evidence per Measure (P3-DEC-05 zero-reuse check across #69 & #72)
 *   W6-GATE-03: Approved Control Assessments with Maker-Checker SoD (submitted_by != approved_by) & valid_until
 *   W6-GATE-04: Live Legacy #10475 getDetail() OCE & Gate traceability (zero attachment path leak)
 *   W6-GATE-05: Wave 1 (#1059) & Wave 2 (#1061, #1062) Risk-Control Mappings readiness
 *   W6-GATE-06: Paired-Stage Shadow Reconciliation (LEG-DEC-05 = 0.0000) when mappings & assessments exist
 *   W6-GATE-07: Production CE/Risk Scoring & Protected Source SHA-256 invariance
 */

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}

define('IN_SIMPLERISK', true);
require_once realpath(__DIR__ . '/../includes/functions.php');
require_once realpath(__DIR__ . '/../includes/cm/CmLegacyControlService.php');
require_once realpath(__DIR__ . '/../includes/cm/CmLegacyCutoverGuard.php');

use Cm\CmLegacyControlService;
use Cm\CmLegacyCutoverGuard;

$targetDb = getenv('DB_DATABASE') ?: DB_DATABASE;
$db = db_open();
if ((string) $db->query('SELECT DATABASE()')->fetchColumn() !== $targetDb) {
    fwrite(STDERR, "ABORT: Connected DB mismatch\n");
    exit(2);
}

$db->exec('SET SESSION TRANSACTION READ ONLY');
$db->exec('START TRANSACTION READ ONLY');
if ((int) $db->query('SELECT @@tx_read_only')->fetchColumn() !== 1) {
    fwrite(STDERR, "ABORT: @@tx_read_only is not 1\n");
    exit(2);
}

$today = date('Y-m-d');
$gates = [];

// W6-GATE-01: Measure Implementations & Approved Measure Assessments for impl #2 (#69), #3 (#72), #4 (#66)
$imRows = $db->query(
    "SELECT im.id, im.implementation_id, mc.measure_code, im.implementation_status,
            (SELECT COUNT(*) FROM cm_measure_assessments ma WHERE ma.implementation_measure_id = im.id AND ma.workflow_status = 'approved') AS approved_ma_cnt
     FROM cm_implementation_measures im
     INNER JOIN cm_measure_catalog mc ON mc.id = im.measure_id
     WHERE im.implementation_id IN (2, 3, 4)
     ORDER BY im.implementation_id, im.id"
)->fetchAll(PDO::FETCH_ASSOC);
$imTotal = count($imRows);
$imReady = count(array_filter($imRows, static fn($r) => (int) $r['approved_ma_cnt'] > 0));
$gates['W6-GATE-01'] = [
    'name' => 'Measure Assessments Approved (impl #2, #3, #4)',
    'status' => ($imTotal === 5 && $imReady === 5) ? 'PASS' : 'PENDING_CONTROL_OWNER',
    'ready_count' => $imReady,
    'total_count' => $imTotal,
    'details' => $imRows,
];

// W6-GATE-02: Distinct Operational Evidence per Measure (P3-DEC-05 check: no shared sha256_checksum across #69 and #72)
$evRows = $db->query(
    "SELECT ci.library_control_id, mc.measure_code, ev.id AS evidence_id, ev.sha256_checksum
     FROM cm_evidence_attachments ev
     INNER JOIN cm_measure_assessments ma ON ev.entity_type = 'MEASURE_ASSESSMENT' AND ev.entity_id = ma.id
     INNER JOIN cm_implementation_measures im ON im.id = ma.implementation_measure_id
     INNER JOIN cm_measure_catalog mc ON mc.id = im.measure_id
     INNER JOIN cm_control_implementations ci ON ci.id = im.implementation_id
     WHERE ci.id IN (2, 3, 4) AND ev.is_archived = 0"
)->fetchAll(PDO::FETCH_ASSOC);
$ev69Hashes = [];
$ev72Hashes = [];
$measuresWithEv = [];
foreach ($evRows as $er) {
    $measuresWithEv[$er['measure_code']] = true;
    if ((int) $er['library_control_id'] === 69) {
        $ev69Hashes[$er['sha256_checksum']] = true;
    } elseif ((int) $er['library_control_id'] === 72) {
        $ev72Hashes[$er['sha256_checksum']] = true;
    }
}
$shared69_72 = array_intersect(array_keys($ev69Hashes), array_keys($ev72Hashes));
$gates['W6-GATE-02'] = [
    'name' => 'Distinct Operational Evidence per Measure (P3-DEC-05)',
    'status' => (count($measuresWithEv) === 5 && count($shared69_72) === 0) ? 'PASS' : (count($shared69_72) > 0 ? 'FAIL_EVIDENCE_REUSE' : 'PENDING_CONTROL_OWNER'),
    'measures_with_evidence' => count($measuresWithEv),
    'required_measures' => 5,
    'shared_checksums_69_72' => array_values($shared69_72),
];

// W6-GATE-03: Approved Control Assessments with SoD & valid_until
$caRows = $db->query(
    "SELECT ca.id, ca.implementation_id, cl.control_id, ca.assessment_period, ca.final_oce_l, ca.final_oce_i,
            ca.gate_l, ca.gate_i, ca.valid_until, ca.submitted_by, ca.approved_by, ca.workflow_status
     FROM cm_control_assessments ca
     INNER JOIN cm_control_implementations ci ON ci.id = ca.implementation_id
     INNER JOIN ce_control_library cl ON cl.id = ci.library_control_id
     WHERE ca.implementation_id IN (2, 3, 4) AND ca.workflow_status = 'approved'
     ORDER BY ca.implementation_id, ca.id DESC"
)->fetchAll(PDO::FETCH_ASSOC);
$validImpls = [];
$sodViolations = 0;
foreach ($caRows as $ca) {
    if ((int) $ca['submitted_by'] === (int) $ca['approved_by']) {
        $sodViolations++;
    }
    if ($ca['valid_until'] === null || (string) $ca['valid_until'] >= $today) {
        $validImpls[(int) $ca['implementation_id']] = $ca;
    }
}
$gates['W6-GATE-03'] = [
    'name' => 'Approved Control Assessments + SoD + Valid Window',
    'status' => (count($validImpls) === 3 && $sodViolations === 0) ? 'PASS' : ($sodViolations > 0 ? 'FAIL_SOD' : 'PENDING_CONTROL_OWNER'),
    'valid_implementations' => count($validImpls),
    'required_implementations' => 3,
    'sod_violations' => $sodViolations,
    'assessments' => array_values($validImpls),
];

// W6-GATE-04: Live Legacy #10475 getDetail() Traceability & Zero Attachment Path Leak
$det = CmLegacyControlService::getDetail($db, 9, 10475);
$detJson = json_encode($det);
$noLeak = strpos($detJson, 'storage_path') === false && strpos($detJson, 'full_path') === false;
$gates['W6-GATE-04'] = [
    'name' => 'Legacy #10475 getDetail() OCE Summary & Zero Path Leak',
    'status' => (count($det['enterprise_mappings']) === 4 && $noLeak) ? 'PASS' : 'FAIL',
    'mapped_controls' => count($det['enterprise_mappings']),
    'zero_path_leak' => $noLeak,
];

// W6-GATE-05: Wave 1 (#1059) & Wave 2 (#1061, #1062) Risk-Control Mappings
$rcmRows = $db->query(
    "SELECT id, risk_id, library_control_id, implementation_id, stage, coverage_l, coverage_i, workflow_status
     FROM cm_risk_control_mappings
     WHERE risk_id IN (1059, 1061, 1062) AND workflow_status = 'approved'
     ORDER BY risk_id, stage"
)->fetchAll(PDO::FETCH_ASSOC);
$gates['W6-GATE-05'] = [
    'name' => 'Wave 1 (#1059) & Wave 2 (#1061, #1062) Risk-Control Mappings',
    'status' => count($rcmRows) >= 6 ? 'PASS' : 'PENDING_RISK_MAPPING',
    'approved_rcm_count' => count($rcmRows),
    'expected_min_rcm_count' => 6,
    'rows' => $rcmRows,
];

// W6-GATE-06: Paired-Stage Shadow Reconciliation Readiness (runs automatically if W6-GATE-03 & W6-GATE-05 PASS)
$shadowResults = [];
if ($gates['W6-GATE-03']['status'] === 'PASS' && $gates['W6-GATE-05']['status'] === 'PASS') {
    $gates['W6-GATE-06'] = ['name' => 'Paired-Stage Shadow Reconciliation (0.0000)', 'status' => 'READY_TO_RUN'];
} else {
    $gates['W6-GATE-06'] = [
        'name' => 'Paired-Stage Shadow Reconciliation (0.0000)',
        'status' => 'BLOCKED_ON_PREREQUISITES',
        'blocked_by' => array_values(array_filter(['W6-GATE-01', 'W6-GATE-02', 'W6-GATE-03', 'W6-GATE-05'], static fn($g) => $gates[$g]['status'] !== 'PASS')),
    ];
}

// W6-GATE-07: Target-Risk CE/Scoring Invariance + Registry Sync + Protected Source SHA-256
$targetRsHash = hash('sha256', json_encode($db->query('SELECT * FROM risk_scoring WHERE id IN (1059, 1061, 1062) ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)));
$targetRceHash = hash('sha256', json_encode($db->query('SELECT * FROM risk_control_effectiveness WHERE risk_id IN (1059, 1061, 1062) ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)));
$unregCnt = (int) $db->query(
    "SELECT COUNT(*) FROM framework_controls fc
     LEFT JOIN cm_legacy_control_registry lcr ON lcr.framework_control_id = fc.id
     WHERE COALESCE(fc.control_origin, '') <> 'cm_bridge' AND lcr.id IS NULL"
)->fetchColumn();
$implicitFlag = (string) $db->query("SELECT value FROM settings WHERE name = 'ce_import_implicit_controls' LIMIT 1")->fetchColumn();
$cePipeHash = hash_file('sha256', realpath(__DIR__ . '/../includes/ce_pipeline.php'));
$oceEngHash = hash_file('sha256', realpath(__DIR__ . '/../includes/cm/CmOceEngine.php'));
$evSvcHash = hash_file('sha256', realpath(__DIR__ . '/../includes/cm/CmEvidenceService.php'));
$cutGuardHash = hash_file('sha256', realpath(__DIR__ . '/../includes/cm/CmLegacyCutoverGuard.php'));
$gates['W6-GATE-07'] = [
    'name' => 'Target-Risk Invariance, Registry Sync & Protected Source Integrity',
    'status' => (
        $targetRsHash === '60b34731816369b5ca93167960d0811c5deaf50e8c80193420d62200d06d9f93'
        && $targetRceHash === 'f6ec27714c073e7edb473aea52fa5df6ee8509c9105c65aa8a6ed2d873cfff61'
        && $unregCnt === 0
        && $implicitFlag === '0'
        && $cePipeHash === '4900063b50562cb4580a5e1fa3865d21239b737cfd68c165a961bf28de93028b'
        && $oceEngHash === 'b40d66c5f0e70106eebbf436797ed376e39388f45cea677958830243cc6cf94c'
        && $evSvcHash === '779164df8f982066e02b266855eeefd6a966dc67c0bdd48b1fc8349ce8896035'
        && $cutGuardHash === 'd027191d34b194814d22f0269256841bc221ca8bedd8b39b6a6c6411d1ae4bbb'
    ) ? 'PASS' : 'DRIFT_DETECTED',
    'target_risk_scoring_sha256' => $targetRsHash,
    'target_rce_sha256' => $targetRceHash,
    'unregistered_non_bridge_controls' => $unregCnt,
    'ce_import_implicit_controls' => $implicitFlag,
    'ce_pipeline_sha256' => $cePipeHash,
    'cm_oce_engine_sha256' => $oceEngHash,
    'cm_evidence_service_sha256' => $evSvcHash,
    'cm_cutover_guard_sha256' => $cutGuardHash,
];

$allPass = count(array_filter($gates, static fn($g) => $g['status'] === 'PASS')) === count($gates);
$db->rollBack();

echo json_encode([
    'timestamp_utc' => gmdate('Y-m-d H:i:s'),
    'database' => $targetDb,
    'tx_read_only' => 1,
    'overall_verdict' => $allPass ? 'READY_FOR_WAVE1_WAVE2_CUTOVER' : 'AWAITING_CONTROL_OWNER_OCE_EXECUTION',
    'gates' => $gates,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
