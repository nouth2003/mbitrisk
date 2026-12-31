#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Phase 7 release gate (blocking): offset scan, invariant tests, audit integrity,
 * cache key patterns, anomaly detection.
 *
 * Run: php scripts/risk_id_release_gate.php
 */

if (php_sapi_name() !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

putenv('RISK_ID_AUDIT_STRICT=1');

$root = dirname(__DIR__);
$php = PHP_BINARY;

$steps = [
    ['bash ' . escapeshellarg($root . '/scripts/check_risk_id_offset.sh'), 'offset scan'],
    ['bash ' . escapeshellarg($root . '/scripts/check_risk_id_invariant_guard.sh'), 'invariant guard'],
    [$php . ' ' . escapeshellarg($root . '/tests/risk_id_invariant_test.php'), 'invariant tests'],
    [$php . ' ' . escapeshellarg($root . '/tests/risk_id_helper_test.php'), 'unit tests'],
    [$php . ' ' . escapeshellarg($root . '/scripts/check_audit_log_risk_ids.php') . ' --strict', 'audit_log integrity'],
    [$php . ' ' . escapeshellarg($root . '/scripts/check_risk_cache_keys.php'), 'cache key patterns'],
    [$php . ' ' . escapeshellarg($root . '/scripts/check_risk_id_anomaly.php'), 'anomaly detection (warn)'],
    [$php . ' ' . escapeshellarg($root . '/scripts/check_audit_log_orphan_risk_ids.php'), 'audit_log orphan check'],
];

foreach ($steps as [$cmd, $label]) {
    passthru($cmd, $code);
    if ($code !== 0) {
        fwrite(STDERR, "risk_id_release_gate: failed at {$label}\n");
        exit(1);
    }
}

echo "risk_id_release_gate: all passed\n";
