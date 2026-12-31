<?php

declare(strict_types=1);

/**
 * Backfill missing current + planned CE rows from catalog maturity.
 * Usage: php scripts/run_ce_hybrid_backfill.php [internal_risk_id]
 */

if (php_sapi_name() !== 'cli') {
    exit(1);
}

chdir(dirname(__DIR__));
require_once realpath(__DIR__ . '/../includes/functions.php');
require_once realpath(__DIR__ . '/../includes/ce_hybrid_scoring.php');

$internal_risk_id = isset($argv[1]) ? (int) $argv[1] : 0;

echo "CE Hybrid D backfill (current + planned from maturity)\n";
if ($internal_risk_id > 0) {
    echo "Scope: risk internal id {$internal_risk_id}\n";
} else {
    echo "Scope: all risks with mitigation controls\n";
}

$result = ce_hybrid_backfill_missing_ce($internal_risk_id);

echo "Created current: {$result['created_current']}\n";
echo "Created planned: {$result['created_planned']}\n";
echo "Skipped (already exists / manual): {$result['skipped']}\n";
echo "Done.\n";
