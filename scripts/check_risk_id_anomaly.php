#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Phase 6: anomaly detection — recent audit_log risk_id far above MAX(risks.id).
 * Observability / alerting signal (WARN). Use --strict to fail CI.
 *
 * Run: php scripts/check_risk_id_anomaly.php
 * Env: RISK_ID_ANOMALY_BUFFER (default 1000), RISK_ID_ANOMALY_DAYS (default 7)
 */

if (php_sapi_name() !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

$root = dirname(__DIR__);
require_once $root . '/includes/functions.php';
require_once $root . '/includes/risk_id_helper.php';

if (!function_exists('db_open')) {
    fwrite(STDERR, "check_risk_id_anomaly: db_open unavailable, skip\n");
    exit(0);
}

$buffer = (int) (getenv('RISK_ID_ANOMALY_BUFFER') ?: 1000);
$days = (int) (getenv('RISK_ID_ANOMALY_DAYS') ?: 7);
$db = db_open();

$max_id = (int) $db->query('SELECT COALESCE(MAX(id), 0) FROM risks')->fetchColumn();
$ceiling = $max_id + $buffer;

$sql = "
    SELECT al.risk_id, COUNT(*) AS cnt
    FROM audit_log al
    INNER JOIN risks r ON r.id = al.risk_id
    WHERE al.risk_id > :ceiling
      AND al.timestamp >= DATE_SUB(NOW(), INTERVAL {$days} DAY)
    GROUP BY al.risk_id
    ORDER BY cnt DESC
    LIMIT 50
";
$stmt = $db->prepare($sql);
$stmt->execute(['ceiling' => $ceiling]);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
db_close($db);

if ($rows === []) {
    echo "check_risk_id_anomaly: OK (no recent canonical audit_log.risk_id > {$ceiling}, max_risk_id={$max_id})\n";
    exit(0);
}

fwrite(STDERR, "check_risk_id_anomaly: WARN recent risk_id > {$ceiling} (max risks.id={$max_id}, last {$days}d):\n");
foreach ($rows as $row) {
    fwrite(STDERR, sprintf("  risk_id=%d count=%d\n", (int) $row['risk_id'], (int) $row['cnt']));
}

$strict = in_array('--strict', $argv, true);
exit($strict ? 1 : 0);
