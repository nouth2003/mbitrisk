#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Phase 5/6: apply audit_log risk_id normalization (legacy offset → canonical).
 *
 * Run after backup:
 *   php scripts/apply_audit_log_risk_ids_migration.php
 *   php scripts/apply_audit_log_risk_ids_migration.php --dry-run
 */

if (php_sapi_name() !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

$dry_run = in_array('--dry-run', $argv, true);
$root = dirname(__DIR__);
require_once $root . '/includes/functions.php';

/** Historical display offset (pre-Phase 5) — migration scripts only. */
const RISK_ID_HISTORICAL_OFFSET = 1000;

if (!function_exists('db_open')) {
    fwrite(STDERR, "apply_audit_log_risk_ids_migration: db_open unavailable\n");
    exit(1);
}

$threshold = RISK_ID_HISTORICAL_OFFSET;
$db = db_open();

$count_sql = "
    SELECT COUNT(*) AS cnt
    FROM audit_log al
    LEFT JOIN risks r_canon ON r_canon.id = al.risk_id
    INNER JOIN risks r_legacy ON r_legacy.id = al.risk_id - {$threshold}
    WHERE al.risk_id >= {$threshold}
      AND r_canon.id IS NULL
";
$to_migrate = (int) $db->query($count_sql)->fetchColumn();

echo "audit_log rows to normalize (legacy-encoded risk_id): {$to_migrate}\n";

if ($to_migrate === 0) {
    db_close($db);
    echo "Nothing to migrate.\n";
    exit(0);
}

if ($dry_run) {
    db_close($db);
    echo "Dry run — no changes applied.\n";
    exit(0);
}

$update_sql = "
    UPDATE audit_log al
    INNER JOIN risks r_legacy ON r_legacy.id = al.risk_id - {$threshold}
    LEFT JOIN risks r_canon ON r_canon.id = al.risk_id
    SET al.risk_id = al.risk_id - {$threshold}
    WHERE al.risk_id >= {$threshold}
      AND r_canon.id IS NULL
";

$updated = $db->exec($update_sql);
db_close($db);

echo "Updated rows: " . ($updated === false ? '0 (error)' : (string) $updated) . "\n";
echo "Verify: php scripts/check_audit_log_risk_ids.php --strict\n";

exit($updated === false ? 1 : 0);
