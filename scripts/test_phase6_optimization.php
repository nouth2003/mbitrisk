<?php

declare(strict_types=1);

/**
 * Phase 6 smoke test (CLI).
 * Usage: php scripts/test_phase6_optimization.php [--risk-id=5292]
 */

if (php_sapi_name() !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

chdir(dirname(__DIR__));
require_once realpath(__DIR__ . '/../includes/functions.php');
require_once realpath(__DIR__ . '/../includes/ce_phase6_optimization.php');

$risk_id = 5292;
foreach ($argv as $arg) {
    if (preg_match('/^--risk-id=(\d+)$/', $arg, $m)) {
        $risk_id = (int) $m[1];
    }
}

ce_phase6_ensure_schema();

$t0 = microtime(true);
$pkg = ce_phase6_risk_intelligence_package($risk_id);
$elapsed = round((microtime(true) - $t0) * 1000, 2);

echo "risk_id={$risk_id} elapsed_ms={$elapsed}\n";
echo json_encode($pkg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";

$sim = ce_phase6_simulate_ce($risk_id, []);
echo "\n--- simulate (empty planned) ---\n";
echo json_encode($sim, JSON_PRETTY_PRINT) . "\n";

exit(!empty($pkg['ok']) ? 0 : 1);
