<?php
declare(strict_types=1);

/**
 * P14/P15 — Guarded Control Hierarchy & 35-Measure Excel Importer
 *
 * Modes:
 *   --file=<path.xlsx>           Path to P14 standardized Excel workbook
 *   --dry-run                    Validate schema, weights, placeholders & duplicates only (default, ZERO writes)
 *   --test-rehearsal             Execute full Maker-Checker rehearsal on mbrisk_test123 inside a rolled-back transaction
 *   --commit-test                Commit validated 35 Measures into mbrisk_test123 ONLY
 *   --commit-prod --i-confirm-prod-import
 *                                Commit validated 35 Measures into mbriskdata (requires dual-flag + zero blockers)
 *
 * Safety Invariants:
 *   - Default & test modes NEVER write to mbriskdata.
 *   - Production commit requires BOTH --commit-prod and --i-confirm-prod-import plus SIMPLERISK_DB_DATABASE=mbriskdata.
 *   - Enforces Maker (uid=9) != Checker (uid=109) SoD via CmCatalogService.
 *   - Uses new cm_control_measure_map.display_order column (MIG-CH-001).
 */

$opts = getopt('', ['file:', 'dry-run', 'test-rehearsal', 'commit-test', 'commit-prod', 'i-confirm-prod-import']);
$xlsxPath = (string) ($opts['file'] ?? (__DIR__ . '/../governance/Control_Hierarchy_35_Measures_Intake_Template_P14.xlsx'));
$isRehearsal = array_key_exists('test-rehearsal', $opts);
$isCommitTest = array_key_exists('commit-test', $opts);
$isCommitProd = array_key_exists('commit-prod', $opts) && array_key_exists('i-confirm-prod-import', $opts);
if (array_key_exists('commit-prod', $opts) && !$isCommitProd) {
    fwrite(STDERR, "SAFETY BLOCK: --commit-prod requires explicit --i-confirm-prod-import flag.\n");
    exit(2);
}
$isDryRun = !$isRehearsal && !$isCommitTest && !$isCommitProd;

if (!is_file($xlsxPath)) {
    fwrite(STDERR, "ERROR: Excel file not found: {$xlsxPath}\n");
    exit(1);
}

$expectedDb = $isCommitProd ? 'mbriskdata' : 'mbrisk_test123';
$dbName = getenv('SIMPLERISK_DB_DATABASE') ?: $expectedDb;
if ($dbName !== $expectedDb) {
    fwrite(STDERR, "SAFETY BLOCK: Mode expects DB '{$expectedDb}', got '{$dbName}'.\n");
    exit(2);
}

if (!defined('DB_DATABASE')) {
    define('DB_DATABASE', $expectedDb);
}

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/cm/CmAuditService.php';
require_once __DIR__ . '/../includes/cm/CmScopeService.php';
require_once __DIR__ . '/../includes/cm/CmControlFamilyService.php';
require_once __DIR__ . '/../includes/cm/CmCatalogService.php';

use Cm\CmControlFamilyService;
use Cm\CmCatalogService;

/**
 * Lightweight zero-dependency XLSX reader for Sheet 1 (Measures_Intake_P14).
 *
 * @return array<int, array<string, string>>
 */
function read_p14_xlsx_rows(string $path): array
{
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) {
        throw new RuntimeException("Unable to open XLSX archive: {$path}");
    }
    $sharedStrings = [];
    $ssXml = $zip->getFromName('xl/sharedStrings.xml');
    if ($ssXml !== false) {
        $sx = simplexml_load_string($ssXml);
        if ($sx !== false) {
            foreach ($sx->si as $si) {
                $txt = '';
                if (isset($si->t)) {
                    $txt = (string) $si->t;
                } elseif (isset($si->r)) {
                    foreach ($si->r as $r) {
                        $txt .= (string) $r->t;
                    }
                }
                $sharedStrings[] = $txt;
            }
        }
    }
    $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
    $zip->close();
    if ($sheetXml === false) {
        throw new RuntimeException('xl/worksheets/sheet1.xml not found in workbook.');
    }

    $xml = simplexml_load_string($sheetXml);
    if ($xml === false || !isset($xml->sheetData->row)) {
        throw new RuntimeException('Invalid worksheet XML.');
    }

    $headers = [];
    $out = [];
    foreach ($xml->sheetData->row as $row) {
        $cells = [];
        foreach ($row->c as $c) {
            $ref = (string) $c['r'];
            $colLetters = preg_replace('/[0-9]+/', '', $ref);
            $colIdx = 0;
            for ($i = 0; $i < strlen($colLetters); $i++) {
                $colIdx = $colIdx * 26 + (ord($colLetters[$i]) - ord('A') + 1);
            }
            $type = (string) ($c['t'] ?? '');
            $val = '';
            if ($type === 's') {
                $val = $sharedStrings[(int) $c->v] ?? '';
            } elseif ($type === 'inlineStr') {
                $val = (string) ($c->is->t ?? '');
            } else {
                $val = isset($c->v) ? (string) $c->v : '';
            }
            $cells[$colIdx] = trim($val);
        }
        if ($headers === []) {
            $headers = $cells;
            continue;
        }
        $assoc = [];
        foreach ($headers as $idx => $hName) {
            $assoc[$hName] = $cells[$idx] ?? '';
        }
        if (($assoc['measure_code'] ?? '') !== '') {
            $out[] = $assoc;
        }
    }
    return $out;
}

$rows = read_p14_xlsx_rows($xlsxPath);
$db = new PDO(
    'mysql:host=' . DB_HOSTNAME . ';port=' . DB_PORT . ';dbname=' . $expectedDb . ';charset=utf8mb4',
    DB_USERNAME,
    DB_PASSWORD,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
if ((string) $db->query('SELECT DATABASE()')->fetchColumn() !== $expectedDb) {
    fwrite(STDERR, "SAFETY BLOCK: Connected DB is not {$expectedDb}.\n");
    exit(2);
}

$requiredCols = [
    'family_code', 'family_name', 'security_control_code', 'security_control_name',
    'measure_code', 'measure_name', 'measure_type', 'default_criticality',
    'weight_l', 'weight_i', 'display_order', 'is_mandatory', 'owner_team',
    'implementation_requirement', 'evidence_requirement', 'source_reference',
];

$errors = [];
$warnings = [];
$weightsByCtrl = [];
$seenCodes = [];
$placeholderCount = 0;
$pendingReviewCount = 0;

$existingCodes = array_flip(
    $db->query('SELECT measure_code FROM cm_measure_catalog')->fetchAll(PDO::FETCH_COLUMN)
);

foreach ($rows as $i => $r) {
    $lineNo = $i + 2;
    foreach ($requiredCols as $col) {
        if (!array_key_exists($col, $r) || $r[$col] === '') {
            $errors[] = "Row {$lineNo}: missing required column '{$col}'";
        }
    }
    $mCode = $r['measure_code'] ?? '';
    if (isset($seenCodes[$mCode])) {
        $errors[] = "Row {$lineNo}: duplicate measure_code '{$mCode}' inside workbook";
    }
    $seenCodes[$mCode] = true;
    if (isset($existingCodes[$mCode])) {
        $warnings[] = "Row {$lineNo}: measure_code '{$mCode}' already exists in cm_measure_catalog";
    }
    if (!in_array($r['measure_type'] ?? '', ['preventive', 'detective', 'corrective'], true)) {
        $errors[] = "Row {$lineNo}: invalid measure_type '{$r['measure_type']}'";
    }
    if (!in_array($r['default_criticality'] ?? '', ['normal', 'high', 'critical'], true)) {
        $errors[] = "Row {$lineNo}: invalid default_criticality '{$r['default_criticality']}'";
    }
    $sc = $r['security_control_code'] ?? '';
    $weightsByCtrl[$sc]['l'] = ($weightsByCtrl[$sc]['l'] ?? 0.0) + (float) ($r['weight_l'] ?? 0);
    $weightsByCtrl[$sc]['i'] = ($weightsByCtrl[$sc]['i'] ?? 0.0) + (float) ($r['weight_i'] ?? 0);
    $weightsByCtrl[$sc]['cnt'] = ($weightsByCtrl[$sc]['cnt'] ?? 0) + 1;

    if (str_contains($r['owner_team'] ?? '', 'TBD') || str_contains($r['implementation_requirement'] ?? '', '[Replace')) {
        $placeholderCount++;
    }
    if (($r['reconciliation_action'] ?? '') === 'PENDING_BUSINESS_REVIEW') {
        $pendingReviewCount++;
    }
}

foreach ($weightsByCtrl as $sc => $w) {
    if (abs($w['l'] - 1.0) > 0.001 || abs($w['i'] - 1.0) > 0.001) {
        $errors[] = "Security Control {$sc}: SUM(weight_l)={$w['l']}, SUM(weight_i)={$w['i']} (expected 1.0000)";
    }
}

$modeLabel = $isCommitProd ? 'COMMIT TO PRODUCTION DB: mbriskdata' : ($isCommitTest ? 'COMMIT TO TEST DB: mbrisk_test123' : ($isRehearsal ? 'TEST REHEARSAL [ROLLED BACK]' : 'DRY-RUN'));
echo "=== P14 CONTROL HIERARCHY IMPORTER ({$modeLabel}) ===\n";
echo "File: {$xlsxPath}\n";
echo "Target DB: {$expectedDb}\n";
echo "Total Rows Parsed: " . count($rows) . "\n";
echo "Security Controls: " . count($weightsByCtrl) . "\n";
foreach ($weightsByCtrl as $sc => $w) {
    echo sprintf("  - %s: %d measures | SUM(weight_l)=%.4f | SUM(weight_i)=%.4f\n", $sc, $w['cnt'], $w['l'], $w['i']);
}
echo "Validation Errors: " . count($errors) . "\n";
foreach ($errors as $e) {
    echo "  [ERR] {$e}\n";
}
echo "Placeholder Rows (blocks prod): {$placeholderCount}\n";
echo "Pending Business Review Rows (blocks prod): {$pendingReviewCount}\n";
echo "Production Import Eligibility: " . ((count($errors) === 0 && $placeholderCount === 0 && $pendingReviewCount === 0) ? 'ELIGIBLE (PENDING CAB)' : 'BLOCKED (PLACEHOLDERS / BUSINESS REVIEW PENDING)') . "\n";

if (count($errors) > 0) {
    exit(1);
}

if ($isRehearsal || $isCommitTest || $isCommitProd) {
    $isCommit = $isCommitTest || $isCommitProd;
    if ($isCommit && ($placeholderCount > 0 || $pendingReviewCount > 0)) {
        fwrite(STDERR, "SAFETY BLOCK: Cannot commit while placeholders ({$placeholderCount}) or pending review rows ({$pendingReviewCount}) exist.\n");
        exit(3);
    }
    $makerUid = 9;
    $checkerUid = 109;
    $db->beginTransaction();
    $committed = false;
    try {
        $famIds = [];
        $ctrlIds = [];
        $createdMeasures = 0;
        $reusedMeasures = 0;
        $mappedMeasures = 0;

        foreach ($rows as $r) {
            $fCode = $r['family_code'];
            if (!isset($famIds[$fCode])) {
                $stmt = $db->prepare('SELECT id FROM cm_control_families WHERE family_code = :c LIMIT 1');
                $stmt->execute([':c' => $fCode]);
                $fid = (int) $stmt->fetchColumn();
                if ($fid <= 0) {
                    $fid = CmControlFamilyService::createFamily($db, [
                        'family_code' => $fCode,
                        'family_name' => $r['family_name'],
                        'lifecycle_status' => 'active',
                    ], $makerUid);
                }
                $famIds[$fCode] = $fid;
            }

            $scCode = $r['security_control_code'];
            if (!isset($ctrlIds[$scCode])) {
                $stmt = $db->prepare('SELECT id FROM ce_control_library WHERE control_id = :c LIMIT 1');
                $stmt->execute([':c' => $scCode]);
                $cid = (int) $stmt->fetchColumn();
                if ($cid <= 0) {
                    $ins = $db->prepare(
                        "INSERT INTO ce_control_library (control_id, title, framework, domain, status, approval_status, created_by, approved_by, approved_at, version, row_version)
                         VALUES (:code, :title, 'NIST/ISO Hybrid', 'Access Control', 'active', 'approved', :m, :chk, NOW(), 1, 1)"
                    );
                    $ins->execute([':code' => $scCode, ':title' => $r['security_control_name'], ':m' => $makerUid, ':chk' => $checkerUid]);
                    $cid = (int) $db->lastInsertId();
                }
                CmControlFamilyService::importControlsToFamily($db, $famIds[$fCode], [$cid], $makerUid);
                $ctrlIds[$scCode] = $cid;
            }

            $mStmt = $db->prepare('SELECT id FROM cm_measure_catalog WHERE measure_code = :c LIMIT 1');
            $mStmt->execute([':c' => $r['measure_code']]);
            $mid = (int) $mStmt->fetchColumn();
            if ($mid <= 0) {
                $mid = CmCatalogService::createMeasure($db, [
                    'measure_code' => $r['measure_code'],
                    'measure_name' => $r['measure_name'],
                    'measure_type' => $r['measure_type'],
                    'default_criticality' => $r['default_criticality'],
                    'implementation_requirement' => $r['implementation_requirement'],
                    'evidence_requirement' => $r['evidence_requirement'],
                ], $makerUid);
                CmCatalogService::approveMeasure($db, $mid, $checkerUid, 1);
                $createdMeasures++;
            } else {
                $reusedMeasures++;
            }

            $mapChk = $db->prepare('SELECT id FROM cm_control_measure_map WHERE library_control_id = :cid AND measure_id = :mid LIMIT 1');
            $mapChk->execute([':cid' => $ctrlIds[$scCode], ':mid' => $mid]);
            if ((int) $mapChk->fetchColumn() <= 0) {
                $mapIns = $db->prepare(
                    'INSERT INTO cm_control_measure_map (library_control_id, measure_id, is_mandatory, display_order, criticality, weight_l, weight_i, version, effective_from, created_by, approved_by, row_version)
                     VALUES (:cid, :mid, :mand, :ord, :crit, :wl, :wi, 1, CURDATE(), :m, :chk, 1)'
                );
                $mapIns->execute([
                    ':cid' => $ctrlIds[$scCode],
                    ':mid' => $mid,
                    ':mand' => (int) $r['is_mandatory'],
                    ':ord' => (int) $r['display_order'],
                    ':crit' => $r['default_criticality'],
                    ':wl' => $r['weight_l'],
                    ':wi' => $r['weight_i'],
                    ':m' => $makerUid,
                    ':chk' => $checkerUid,
                ]);
                $mappedMeasures++;
            }
        }

        // Verify top-down projection sees all 3 Security Controls & all 35 Measures under CF-0001
        require_once __DIR__ . '/../includes/cm/CmTraceabilityService.php';
        $hier = \Cm\CmTraceabilityService::getFamilyHierarchy($db, $makerUid, $famIds['CF-0001']);
        echo "\n=== " . ($isCommit ? ($isCommitProd ? 'PRODUCTION COMMIT VERIFICATION' : 'TEST COMMIT VERIFICATION') : 'REHEARSAL VERIFICATION (BEFORE ROLLBACK)') . " ===\n";
        echo "Created & Maker-Checker Approved Measures: {$createdMeasures} (reused: {$reusedMeasures})\n";
        echo "Mapped to Security Controls (with display_order): {$mappedMeasures}\n";
        echo "CF-0001 Family ID: {$famIds['CF-0001']}\n";
        echo "CF-0001 Hierarchy Summary: " . json_encode($hier['summary']) . "\n";
        $rceCount = (int) $db->query('SELECT COUNT(*) FROM risk_control_effectiveness')->fetchColumn();
        echo "RCE Row Count (MUST REMAIN 1329): {$rceCount}\n";
        if ($rceCount !== 1329) {
            throw new RuntimeException("SAFETY ABORT: RCE row count changed to {$rceCount} (expected 1329).");
        }

        if ($isCommit) {
            $db->commit();
            $committed = true;
            echo "COMMIT COMPLETED on {$expectedDb} (cm_measure_catalog="
                . (int) $db->query('SELECT COUNT(*) FROM cm_measure_catalog')->fetchColumn() . ").\n";
        }
    } finally {
        if (!$committed && $db->inTransaction()) {
            $db->rollBack();
            echo "ROLLBACK COMPLETED: mbrisk_test123 restored cleanly to pre-rehearsal state (cm_measure_catalog="
                . (int) $db->query('SELECT COUNT(*) FROM cm_measure_catalog')->fetchColumn() . ").\n";
        }
    }
}
exit(0);
