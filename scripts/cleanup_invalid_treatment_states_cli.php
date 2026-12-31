#!/usr/bin/env php
<?php
/* One-time cleanup of inconsistent treatment states (ACCEPT+controls, AVOID+target, etc.) */

declare(strict_types=1);

$dry_run = in_array('--dry-run', $argv, true);

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/risk_strategy_guard.php';

echo ($dry_run ? '[DRY RUN] ' : '') . "Cleaning invalid treatment states...\n";

strategy_guard_set_bypass(true);
$stats = cleanup_invalid_treatment_states($dry_run);
strategy_guard_set_bypass(false);

foreach ($stats as $key => $value) {
    echo str_pad($key, 28) . ': ' . $value . "\n";
}

echo "Done.\n";
