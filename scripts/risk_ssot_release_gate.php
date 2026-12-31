<?php

declare(strict_types=1);

/**
 * SSOT Phase 1 mandatory release gate (CI/CD enforced).
 *
 * Runs the locked baseline contract (A–K) plus fleet CLI audit.
 * Exit 0 = release authorized. Non-zero = deployment blocked.
 *
 * Usage:
 *   php scripts/risk_ssot_release_gate.php [--audit-limit=N]
 *
 * Docker:
 *   docker exec mbrisk-web php /var/www/simplerisk/scripts/risk_ssot_release_gate.php
 */

if (php_sapi_name() !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

$root = dirname(__DIR__);
$audit_limit = 50;

foreach ($argv as $arg) {
    if (preg_match('/^--audit-limit=(\d+)$/', $arg, $m)) {
        $audit_limit = max(1, (int) $m[1]);
    }
}

function ssot_gate_block(string $reason): void
{
    fwrite(STDERR, "\nARCHITECTURE REGRESSION DETECTED\n");
    fwrite(STDERR, "RELEASE BLOCKED\n");
    fwrite(STDERR, $reason . "\n");
    exit(1);
}

echo "=== SSOT Phase 1 Release Gate ===\n";
echo "Phase 1 status: SSOT LOCKED\n\n";

// Step 1 — full lifecycle contract (parts A–K, includes CLI audit sample in part J).
$lifecycle = escapeshellarg($root . '/tests/risk_ssot_full_lifecycle_test.php');
echo "--- Step 1/2: Baseline contract (A–K) ---\n";
passthru('php ' . $lifecycle, $lifecycle_exit);
if ($lifecycle_exit !== 0) {
    ssot_gate_block('Lifecycle contract failed (tests/risk_ssot_full_lifecycle_test.php).');
}

// Step 2 — fleet drift audit (broader sample than part J's --limit=10).
echo "\n--- Step 2/2: Fleet SSOT audit (limit={$audit_limit}) ---\n";
$audit = escapeshellarg($root . '/scripts/risk_ssot_audit.php');
passthru('php ' . $audit . ' --limit=' . $audit_limit, $audit_exit);
if ($audit_exit !== 0) {
    ssot_gate_block("Fleet audit failed (scripts/risk_ssot_audit.php --limit={$audit_limit}).");
}

echo "\nFINAL RESULT: ALL TESTS PASSED\n";
echo "RELEASE GATE: AUTHORIZED — Phase 2 entry criteria met.\n";
exit(0);
