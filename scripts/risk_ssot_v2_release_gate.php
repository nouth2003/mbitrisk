<?php

declare(strict_types=1);

/**
 * V2 scoring release gate — unit tests (no DB required).
 *
 * Run: php scripts/risk_ssot_v2_release_gate.php
 */

if (php_sapi_name() !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

$root = dirname(__DIR__);
$tests = [
    $root . '/tests/ce_risk_scoring_v2_test.php',
    $root . '/tests/risk_ssot_v2_e2e_test.php',
];

foreach ($tests as $test) {
    if (!is_readable($test)) {
        fwrite(STDERR, "Missing test: {$test}\n");
        exit(1);
    }
    passthru(PHP_BINARY . ' ' . escapeshellarg($test), $code);
    if ($code !== 0) {
        fwrite(STDERR, "Failed: {$test}\n");
        exit(1);
    }
}

$compare = $root . '/scripts/risk_scoring_v2_compare.php';
if (is_readable($compare)) {
    passthru(PHP_BINARY . ' ' . escapeshellarg($compare) . ' --limit=5', $code);
    if ($code !== 0 && $code !== 1) {
        fwrite(STDERR, "Compare script error exit={$code}\n");
        exit(1);
    }
}

echo "risk_ssot_v2_release_gate: all passed\n";
