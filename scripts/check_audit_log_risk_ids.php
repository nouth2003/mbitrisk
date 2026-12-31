#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Phase 5.1: audit_log risk_id integrity check (optional DB).
 *
 * Flags rows where risk_id looks like legacy offset encoding:
 * risk_id >= 1000, no matching risks.id, but risks.id = risk_id - 1000 exists.
 *
 * Run: php scripts/check_audit_log_risk_ids.php
 */

if (php_sapi_name() !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

$root = dirname(__DIR__);
require_once $root . '/includes/functions.php';

/** Historical display offset (pre-Phase 5) — migration/audit scripts only. */
const RISK_ID_HISTORICAL_OFFSET = 1000;

if (!function_exists('db_open')) {
    fwrite(STDERR, "check_audit_log_risk_ids: db_open unavailable, skip\n");
    exit(0);
}

$db = db_open();

$threshold = RISK_ID_HISTORICAL_OFFSET;

$sql = "
    SELECT al.risk_id, COUNT(*) AS cnt,
           (al.risk_id - {$threshold}) AS inferred_internal
    FROM audit_log al
    LEFT JOIN risks r_canon ON r_canon.id = al.risk_id
    INNER JOIN risks r_legacy ON r_legacy.id = al.risk_id - {$threshold}
    WHERE al.risk_id >= {$threshold}
      AND r_canon.id IS NULL
    GROUP BY al.risk_id
    ORDER BY cnt DESC
    LIMIT 100
";

$rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
db_close($db);

if ($rows === []) {
    echo "check_audit_log_risk_ids: OK (no legacy-encoded audit_log.risk_id rows)\n";
    exit(0);
}

fwrite(STDERR, "check_audit_log_risk_ids: WARN legacy-encoded audit_log.risk_id rows:\n");
foreach ($rows as $row) {
    fwrite(STDERR, sprintf(
        "  risk_id=%d count=%d (likely internal id %d)\n",
        (int) $row['risk_id'],
        (int) $row['cnt'],
        (int) $row['inferred_internal']
    ));
}
fwrite(STDERR, "Run scripts/migrate_audit_log_risk_ids_phase5.sql after backup to normalize.\n");

$strict = in_array('--strict', $argv, true)
    || (function_exists('risk_id_audit_strict_enabled') && risk_id_audit_strict_enabled());

exit($strict ? 1 : 0);
