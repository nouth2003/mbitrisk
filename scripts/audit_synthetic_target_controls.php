<?php

declare(strict_types=1);

/**
 * Phase 5/6 — Audit synthetic target controls + CE pipeline integrity (DB-only).
 *
 * Usage:
 *   php scripts/audit_synthetic_target_controls.php [--json] [--limit=N] [--suggest-fixes]
 *       [--include-zero-ce] [--no-pipeline]
 *
 * Trusts database only — does not assume UI state.
 */

if (php_sapi_name() !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

ini_set('memory_limit', '512M');

$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/ce_control_helper.php';

$options = [
    'limit' => 0,
    'validate_pipeline' => true,
    'include_zero_ce' => false,
    'suggest_fixes' => false,
];
$as_json = false;
$output_path = null;

foreach ($argv as $arg) {
    if ($arg === '--json') {
        $as_json = true;
    }
    if ($arg === '--suggest-fixes') {
        $options['suggest_fixes'] = true;
    }
    if ($arg === '--include-zero-ce') {
        $options['include_zero_ce'] = true;
    }
    if ($arg === '--no-pipeline') {
        $options['validate_pipeline'] = false;
    }
    if (preg_match('/^--limit=(\d+)$/', $arg, $m)) {
        $options['limit'] = (int) $m[1];
    }
    if (preg_match('/^--output=(.+)$/', $arg, $m)) {
        $output_path = $m[1];
    }
}

echo "=== Synthetic Target Control Audit (Phase 5/6) ===\n";

if (!ce_control_helper_schema_ensure()) {
    fwrite(STDERR, "Schema not ready (framework_controls / map table).\n");
    exit(1);
}

$report = ce_synthetic_target_audit_run($options);
$summary = $report['summary'] ?? [];
$breakdown = $report['issue_breakdown'] ?? [];

if ($as_json) {
    $payload = json_encode($report['risks'] ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($output_path !== null) {
        file_put_contents($output_path, $payload . "\n");
        echo "JSON written to {$output_path}\n";
    } else {
        echo $payload . "\n";
    }
} else {
    foreach ($report['risks'] ?? [] as $row) {
        $line = sprintf(
            'risk_id=%d CE_target=%.4f status=%s',
            (int) ($row['risk_id'] ?? 0),
            (float) ($row['CE_target'] ?? 0),
            (string) ($row['status'] ?? '')
        );
        if (!empty($row['control_id'])) {
            $line .= ' control_id=' . (int) $row['control_id'];
        }
        if (!empty($row['issues'])) {
            $line .= ' issues=' . implode(',', (array) $row['issues']);
        }
        echo $line . "\n";
        if (!empty($row['fix_suggestions'])) {
            foreach ((array) $row['fix_suggestions'] as $fix) {
                echo "  fix: {$fix}\n";
            }
        }
    }

    foreach ($report['orphan_controls'] ?? [] as $orphan) {
        echo sprintf(
            "orphan control_id=%d issues=%s\n",
            (int) ($orphan['control_id'] ?? 0),
            implode(',', (array) ($orphan['issues'] ?? []))
        );
    }
}

echo "\n--- Summary ---\n";
echo 'TOTAL RISKS SCANNED: ' . (int) ($summary['total_risks_scanned'] ?? 0) . "\n";
echo 'REQUIRES SYNTHETIC (CE_target > 0): ' . (int) ($summary['requires_synthetic'] ?? 0) . "\n";
echo 'OK: ' . (int) ($summary['ok'] ?? 0) . "\n";
echo 'ERROR: ' . (int) ($summary['error'] ?? 0) . "\n";
echo 'ORPHAN CONTROLS: ' . (int) ($summary['orphan_controls'] ?? 0) . "\n";

if ($breakdown !== []) {
    echo "\n--- Issue breakdown ---\n";
    foreach ($breakdown as $issue => $count) {
        echo "{$issue}: {$count}\n";
    }
}

echo "\nLink sources: " . json_encode($report['link_sources'] ?? [], JSON_UNESCAPED_SLASHES) . "\n";
echo 'RCE planned column: ' . (string) ($report['rce_planned_column'] ?? 'status') . "\n";

if (!$as_json && $output_path !== null) {
    $full = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    file_put_contents($output_path, $full . "\n");
    echo "\nFull report JSON: {$output_path}\n";
}

exit(!empty($report['ok']) ? 0 : 1);
