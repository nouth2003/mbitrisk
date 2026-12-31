<?php

declare(strict_types=1);

/**
 * Phase 5/6 — Create one synthetic_target planned control per risk for CE_target integrity.
 *
 * Usage:
 *   php scripts/migrations/add_synthetic_target_controls.php [--dry-run] [--limit=N] [--validate]
 *
 * P0: Take a DB backup before running in production.
 */

if (php_sapi_name() !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

chdir(dirname(__DIR__, 2));
require_once realpath(__DIR__ . '/../../includes/functions.php');
require_once realpath(__DIR__ . '/../../includes/ce_control_helper.php');

$options = [
    'dry_run' => in_array('--dry-run', $argv, true),
    'limit' => 0,
    'user_id' => 0,
];

foreach ($argv as $arg) {
    if (preg_match('/^--limit=(\d+)$/', $arg, $m)) {
        $options['limit'] = (int) $m[1];
    }
}

$validate_only = in_array('--validate', $argv, true);

echo "=== Synthetic Target Control Migration (Phase 5/6) ===\n";
echo 'Mode: ' . ($options['dry_run'] ? 'DRY-RUN' : 'WRITE') . "\n";

if (!ce_control_helper_schema_ensure()) {
    fwrite(STDERR, "Schema ensure failed.\n");
    exit(1);
}

if ($validate_only) {
    $failures = 0;
    $db = db_open();
    $ids = $db->query('SELECT id FROM risks ORDER BY id ASC')->fetchAll(PDO::FETCH_COLUMN) ?: [];
    db_close($db);

    foreach ($ids as $rid) {
        $internal = (int) $rid;
        $resolved = ce_synthetic_target_resolve_ce($internal);
        $ce_l = (float) ($resolved['CE_L'] ?? 0);
        $ce_i = (float) ($resolved['CE_I'] ?? 0);
        if ($ce_l <= CE_SYNTHETIC_TARGET_EPS && $ce_i <= CE_SYNTHETIC_TARGET_EPS) {
            continue;
        }
        if (!has_synthetic_target_control($internal)) {
            echo "MISSING synthetic_target: risk_id={$internal}\n";
            $failures++;
            continue;
        }

        $controls = ce_load_control_effectiveness($internal);
        $current = $controls['current'] ?? [];
        $planned = [];
        foreach ($controls['planned'] ?? [] as $row) {
            if (is_array($row) && ce_synthetic_target_is_control_row($row)) {
                $planned[] = $row;
            }
        }
        if ($planned === []) {
            echo "WARN no synthetic planned row loaded: risk_id={$internal}\n";
            $failures++;
            continue;
        }

        if (!ce_synthetic_target_validate_pipeline($current, $planned, $ce_l, $ce_i, 0.001)) {
            $stages = compute_ce_pipeline_stages($current, $planned);
            echo sprintf(
                "DRIFT risk_id=%d expected L/I=%.4f/%.4f got %.4f/%.4f\n",
                $internal,
                $ce_l,
                $ce_i,
                (float) ($stages['CE_L_target'] ?? 0),
                (float) ($stages['CE_I_target'] ?? 0)
            );
            $failures++;
        }
    }

    echo $failures === 0 ? "Validation OK.\n" : "Validation failed: {$failures} issue(s).\n";
    exit($failures === 0 ? 0 : 1);
}

$result = ce_synthetic_target_migration_run($options);
$stats = $result['stats'] ?? [];

foreach ($result['rows'] ?? [] as $row) {
    echo sprintf(
        "risk_id=%d CE_target=%.4f action=%s%s\n",
        (int) ($row['risk_id'] ?? 0),
        (float) ($row['CE_target'] ?? 0),
        (string) ($row['action'] ?? ''),
        isset($row['reason']) && $row['reason'] !== null ? ' reason=' . $row['reason'] : ''
    );
}

echo "\n--- Summary ---\n";
echo 'total scanned: ' . (int) ($stats['scanned'] ?? 0) . "\n";
echo 'total created: ' . (int) ($stats['created'] ?? 0) . "\n";
echo 'total skipped: ' . (int) ($stats['skipped'] ?? 0) . "\n";
echo 'total failed:  ' . (int) ($stats['failed'] ?? 0) . "\n";

if (empty($result['ok'])) {
    exit(1);
}

exit(0);
