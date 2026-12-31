#!/usr/bin/env php
<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * Audit CE-based Excel imports for control / pipeline integrity.
 *
 * Checks:
 *   ERROR   — risk has CE/OCE data but no linked controls
 *   WARNING — synthetic control CE values mismatch expected Excel-derived RCE
 *   ERROR   — CE pipeline output missing / inconsistent after synthetic import
 *
 * Usage:
 *   php scripts/audit_ce_import.php
 *   php scripts/audit_ce_import.php --risk-id=2930
 *   php scripts/audit_ce_import.php --limit=100 --json
 *   php scripts/audit_ce_import.php --fix   # re-run ce_import_compute_ce_pipeline on synthetic risks
 */

if (php_sapi_name() !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

$root = dirname(__DIR__);
chdir($root);

require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/ce_import_helper.php';

$as_json = in_array('--json', $argv, true);
$do_fix = in_array('--fix', $argv, true);
$risk_id = 0;
$limit = 0;

foreach ($argv as $arg) {
    if (strpos($arg, '--risk-id=') === 0) {
        $risk_id = (int) substr($arg, strlen('--risk-id='));
    }
    if (strpos($arg, '--limit=') === 0) {
        $limit = max(0, (int) substr($arg, strlen('--limit=')));
    }
}

if (!function_exists('table_exists') || !table_exists('risk_control_effectiveness')) {
    fwrite(STDERR, "risk_control_effectiveness table missing — CE schema not ready.\n");
    exit(1);
}

$db = db_open();

if ($risk_id > 0) {
    $internal = function_exists('risk_parse_input_id') ? risk_parse_input_id($risk_id) : $risk_id;
    $ids = [$internal];
} else {
    // Risks with any RCE rows OR SYN-IMPORT controls
    $sql = "
        SELECT DISTINCT r.id
        FROM risks r
        LEFT JOIN risk_control_effectiveness rce ON rce.risk_id = r.id
        LEFT JOIN mitigations m ON m.risk_id = r.id
        LEFT JOIN mitigation_to_controls mtc ON mtc.mitigation_id = m.id
        LEFT JOIN framework_controls fc ON fc.id = mtc.control_id AND fc.deleted = 0
        WHERE rce.risk_id IS NOT NULL
           OR fc.control_number LIKE 'SYN-IMPORT-%'
           OR fc.short_name LIKE '[SYN] Imported%'
           OR fc.is_implicit = 1
        ORDER BY r.id ASC
    ";
    if ($limit > 0) {
        $sql .= ' LIMIT ' . (int) $limit;
    }
    $ids = array_map('intval', $db->query($sql)->fetchAll(PDO::FETCH_COLUMN) ?: []);
}

db_close($db);

$report = [
    'scanned' => 0,
    'errors' => [],
    'warnings' => [],
    'ok' => 0,
    'fixed' => 0,
];

foreach ($ids as $internal) {
    if ($internal <= 0) {
        continue;
    }
    $report['scanned']++;
    $display = function_exists('risk_get_display_id') ? risk_get_display_id($internal) : $internal;

    $has_rce = false;
    $rce_rows = [];
    $db = db_open();
    $stmt = $db->prepare(
        'SELECT control_id, status, effectiveness_likelihood, effectiveness_impact
         FROM risk_control_effectiveness WHERE risk_id = :rid'
    );
    $stmt->bindValue(':rid', $internal, PDO::PARAM_INT);
    $stmt->execute();
    $rce_rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    db_close($db);
    $has_rce = $rce_rows !== [];

    $linked = [];
    if (function_exists('ce_import_linked_control_ids')) {
        require_once $root . '/includes/ce_implicit_controls.php';
        $linked = ce_import_linked_control_ids($internal);
    }

    $has_synthetic = ce_has_synthetic_controls($internal);
    $has_real = ce_has_real_controls($internal);

    // ERROR: CE/OCE data (RCE) but no linked controls
    if ($has_rce && $linked === []) {
        $report['errors'][] = [
            'risk_id' => $internal,
            'display_id' => $display,
            'code' => 'CE_WITHOUT_CONTROLS',
            'message' => 'Risk has CE/OCE rows but no linked mitigation controls',
        ];
        continue;
    }

    // WARNING: synthetic CE mismatch (clamp drift / missing axis)
    if ($has_synthetic) {
        foreach ($rce_rows as $row) {
            $cid = (int) ($row['control_id'] ?? 0);
            if ($cid <= 0 || !ce_import_is_synthetic_control_id($cid)) {
                continue;
            }
            $el = isset($row['effectiveness_likelihood']) ? (float) $row['effectiveness_likelihood'] : null;
            $ei = isset($row['effectiveness_impact']) ? (float) $row['effectiveness_impact'] : null;
            if ($el !== null && ($el < CE_IMPORT_CE_MIN - 0.0001 || $el > CE_IMPORT_CE_MAX + 0.0001)) {
                $report['warnings'][] = [
                    'risk_id' => $internal,
                    'display_id' => $display,
                    'code' => 'SYN_CE_OUT_OF_CLAMP',
                    'message' => sprintf(
                        'Synthetic control %d CE_L=%.4f outside [%.2f, %.2f]',
                        $cid,
                        $el,
                        CE_IMPORT_CE_MIN,
                        CE_IMPORT_CE_MAX
                    ),
                ];
            }
            if ($ei !== null && ($ei < CE_IMPORT_CE_MIN - 0.0001 || $ei > CE_IMPORT_CE_MAX + 0.0001)) {
                $report['warnings'][] = [
                    'risk_id' => $internal,
                    'display_id' => $display,
                    'code' => 'SYN_CE_OUT_OF_CLAMP',
                    'message' => sprintf(
                        'Synthetic control %d CE_I=%.4f outside [%.2f, %.2f]',
                        $cid,
                        $ei,
                        CE_IMPORT_CE_MIN,
                        CE_IMPORT_CE_MAX
                    ),
                ];
            }
        }

        // ERROR: synthetic present but pipeline scores missing
        $db = db_open();
        $stmt = $db->prepare(
            'SELECT calculated_risk, residual_risk, current_likelihood, current_impact
             FROM risk_scoring WHERE id = :id LIMIT 1'
        );
        $stmt->bindValue(':id', $internal, PDO::PARAM_INT);
        $stmt->execute();
        $scores = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        db_close($db);

        if ($scores === []) {
            $report['errors'][] = [
                'risk_id' => $internal,
                'display_id' => $display,
                'code' => 'PIPELINE_NO_SCORING_ROW',
                'message' => 'Synthetic CE import risk missing risk_scoring row',
            ];
            if ($do_fix) {
                ce_import_compute_ce_pipeline($internal);
                $report['fixed']++;
            }
            continue;
        }

        if ($do_fix) {
            ce_import_compute_ce_pipeline($internal);
            $report['fixed']++;
        }
    }

    // ERROR: has CE RCE current but neither real nor synthetic controls linked
    $has_current_oce = false;
    foreach ($rce_rows as $row) {
        if (($row['status'] ?? '') === 'current') {
            $has_current_oce = true;
            break;
        }
    }
    if ($has_current_oce && !$has_real && !$has_synthetic && $linked === []) {
        $report['errors'][] = [
            'risk_id' => $internal,
            'display_id' => $display,
            'code' => 'ORPHAN_OCE',
            'message' => 'Current OCE exists without real or synthetic linked controls',
        ];
        continue;
    }

    $report['ok']++;
}

if ($as_json) {
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
    exit($report['errors'] === [] ? 0 : 1);
}

echo "=== CE Import Audit ===\n";
echo "Scanned: {$report['scanned']}\n";
echo "OK:      {$report['ok']}\n";
echo "Errors:  " . count($report['errors']) . "\n";
echo "Warns:   " . count($report['warnings']) . "\n";
if ($do_fix) {
    echo "Fixed:   {$report['fixed']}\n";
}
echo "\n";

foreach ($report['errors'] as $err) {
    echo sprintf(
        "[ERROR] risk=%s display=%s %s — %s\n",
        $err['risk_id'],
        $err['display_id'],
        $err['code'],
        $err['message']
    );
}
foreach ($report['warnings'] as $warn) {
    echo sprintf(
        "[WARN]  risk=%s display=%s %s — %s\n",
        $warn['risk_id'],
        $warn['display_id'],
        $warn['code'],
        $warn['message']
    );
}

exit($report['errors'] === [] ? 0 : 1);
