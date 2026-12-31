#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Phase 6: verify no legacy-encoded audit_log.risk_id rows remain (post-migration).
 * Equivalent to: legacy offset rows where risks.id = risk_id - 1000 but risks.id = risk_id missing.
 *
 * Run: php scripts/check_audit_log_orphan_risk_ids.php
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
    fwrite(STDERR, "check_audit_log_orphan_risk_ids: db_open unavailable, skip\n");
    exit(0);
}

$threshold = RISK_ID_HISTORICAL_OFFSET;
$db = db_open();

$sql = "
    SELECT COUNT(*) AS cnt
    FROM audit_log al
    LEFT JOIN risks r_canon ON r_canon.id = al.risk_id
    INNER JOIN risks r_legacy ON r_legacy.id = al.risk_id - {$threshold}
    WHERE al.risk_id >= {$threshold}
      AND r_canon.id IS NULL
";
$legacy_encoded = (int) $db->query($sql)->fetchColumn();
db_close($db);

if ($legacy_encoded === 0) {
    echo "check_audit_log_orphan_risk_ids: OK (legacy-encoded orphan count = 0)\n";
    exit(0);
}

fwrite(STDERR, "check_audit_log_orphan_risk_ids: FAIL legacy-encoded orphan count = {$legacy_encoded}\n");
fwrite(STDERR, "Run: php scripts/apply_audit_log_risk_ids_migration.php\n");
exit(1);
