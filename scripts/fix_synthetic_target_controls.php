<?php

declare(strict_types=1);

/**
 * Phase 5/6 — Auto-fix synthetic target control audit issues.
 *
 * Usage:
 *   php scripts/fix_synthetic_target_controls.php [--dry-run] [--limit=N] [--risk-id=N]
 *       [--fix-orphans] [--verbose] [--force-rebuild] [--test] [--env=/path/.env]
 */

if (php_sapi_name() !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

ini_set('memory_limit', '768M');

$root = dirname(__DIR__);

// Load .env before config (non-Laravel manual parse).
$env_path = dirname($root) . '/.env';
foreach ($argv as $arg) {
    if (preg_match('/^--env=(.+)$/', $arg, $m)) {
        $env_path = $m[1];
    }
}

require_once $root . '/includes/ce_control_helper.php';
$env_vars = ce_synthetic_target_parse_env_file($env_path);
if ($env_vars !== []) {
    ce_synthetic_target_apply_env($env_vars);
}

require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';

$options = [
    'dry_run' => false,
    'limit' => 0,
    'risk_id' => 0,
    'fix_orphans' => false,
    'verbose' => false,
    'force_rebuild' => false,
];
$run_test = false;

foreach ($argv as $arg) {
    if ($arg === '--dry-run') {
        $options['dry_run'] = true;
    }
    if ($arg === '--fix-orphans') {
        $options['fix_orphans'] = true;
    }
    if ($arg === '--verbose') {
        $options['verbose'] = true;
    }
    if ($arg === '--force-rebuild') {
        $options['force_rebuild'] = true;
    }
    if ($arg === '--test') {
        $run_test = true;
    }
    if (preg_match('/^--limit=(\d+)$/', $arg, $m)) {
        $options['limit'] = (int) $m[1];
    }
    if (preg_match('/^--risk-id=(\d+)$/', $arg, $m)) {
        $options['risk_id'] = (int) $m[1];
    }
}

echo "=== Synthetic Target Control Auto-Fix (Phase 5/6) ===\n";
echo 'Mode: ' . ($options['dry_run'] ? 'DRY-RUN' : 'WRITE') . "\n";

if ($env_vars !== []) {
    echo 'Env: ' . $env_path . ' (DB=' . ($env_vars['DB_DATABASE'] ?? '?') . '@' . ($env_vars['DB_HOST'] ?? '?') . ")\n";
}

try {
    $db = db_open();
    $db->query('SELECT 1');
    db_close($db);
} catch (Throwable $e) {
    fwrite(STDERR, 'DB connection failed: ' . $e->getMessage() . "\n");
    exit(1);
}

if (!ce_control_helper_schema_ensure()) {
    fwrite(STDERR, "Schema ensure failed.\n");
    exit(1);
}

    if ($run_test) {
    $options['fix_orphans'] = true;
    $report = ce_synthetic_target_fix_test_run($options);

    echo "\n=== AUTO-FIX TEST REPORT ===\n\n";
    echo "Before Fix:\n";
    echo '  Errors: ' . (int) ($report['errors_before'] ?? 0) . "\n";
    if (!empty($report['issue_before'])) {
        echo "  Breakdown:\n";
        foreach ($report['issue_before'] as $issue => $count) {
            echo "    {$issue}: {$count}\n";
        }
    }

    echo "\nAfter Fix:\n";
    echo '  Errors: ' . (int) ($report['errors_after'] ?? 0) . "\n";
    if (!empty($report['issue_after'])) {
        echo "  Breakdown:\n";
        foreach ($report['issue_after'] as $issue => $count) {
            echo "    {$issue}: {$count}\n";
        }
    } else {
        echo "  (none)\n";
    }

    echo "\nFixed: " . (int) ($report['fixed_count'] ?? 0) . "\n";
    if (!empty($report['fixed_by_issue'])) {
        echo "\nFixed by issue type:\n";
        foreach ($report['fixed_by_issue'] as $issue => $count) {
            echo "  - {$issue}: {$count}\n";
        }
    }

    echo "\nPipeline validate: " . (!empty($report['validate_ok']) ? 'OK' : 'FAILED')
        . ' (failures=' . (int) ($report['validate_failures'] ?? 0) . ")\n";

    if (!empty($report['sample_fixed'])) {
        echo "\nSample fixed risks:\n";
        foreach ($report['sample_fixed'] as $row) {
            echo sprintf(
                "  risk_id=%d control_id=%s actions=%s\n",
                (int) ($row['risk_id'] ?? 0),
                (string) ($row['control_id'] ?? 'null'),
                implode(',', (array) ($row['actions'] ?? []))
            );
        }
    }

    if (function_exists('risk_version_submit_flush_or_fail')) {
        try {
            risk_version_submit_flush_or_fail();
        } catch (Throwable $e) {
            // ignore
        }
    }

    exit(!empty($report['ok']) ? 0 : 1);
}

$result = ce_synthetic_target_fix_run($options);
$stats = $result['stats'] ?? [];

foreach ($result['rows'] ?? [] as $row) {
    $action = (string) ($row['action'] ?? '');
    echo sprintf(
        'risk_id=%d ACTION=%s',
        (int) ($row['risk_id'] ?? 0),
        $action
    );
    if (!empty($row['issues'])) {
        echo ' issues=[' . implode(',', (array) $row['issues']) . ']';
    }
    if (!empty($row['actions'])) {
        echo ' actions=[' . implode(',', (array) $row['actions']) . ']';
    }
    if (!empty($row['error'])) {
        echo ' error=' . $row['error'];
    }
    echo "\n";
}

if (!empty($options['fix_orphans'])) {
    $orphan_fix = ce_synthetic_target_fix_orphans($options);
    foreach ($orphan_fix['rows'] ?? [] as $orow) {
        echo sprintf(
            "orphan control_id=%d risk_id=%s ACTION=%s actions=[%s]\n",
            (int) ($orow['control_id'] ?? 0),
            (string) ($orow['risk_id'] ?? 'null'),
            (string) ($orow['action'] ?? ''),
            implode(',', (array) ($orow['actions'] ?? []))
        );
    }
}

echo "\n--- Summary ---\n";
echo 'TOTAL SCANNED: ' . (int) ($stats['scanned'] ?? 0) . "\n";
echo 'FIXED: ' . (int) ($stats['fixed'] ?? 0) . "\n";
echo 'SKIPPED: ' . (int) ($stats['skipped'] ?? 0) . "\n";
echo 'FAILED: ' . (int) ($stats['failed'] ?? 0) . "\n";

$before_err = (int) (($result['before']['summary']['error'] ?? 0))
    + (int) (($result['before']['summary']['orphan_controls'] ?? 0));
$after = $result['after'];
if ($after !== null) {
    $after_err = (int) ($after['summary']['error'] ?? 0) + (int) ($after['summary']['orphan_controls'] ?? 0);
    echo "\nAudit errors: before={$before_err} after={$after_err}\n";
}

if (!$options['dry_run'] && $after !== null && !empty($after['ok'])) {
    echo "Post-fix audit: OK\n";
}

if (function_exists('risk_version_submit_flush_or_fail')) {
    try {
        risk_version_submit_flush_or_fail();
    } catch (Throwable $e) {
        // best-effort for CLI batch jobs
    }
}

exit(!empty($result['ok']) ? 0 : 1);
