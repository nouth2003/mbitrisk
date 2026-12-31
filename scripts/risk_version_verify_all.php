<?php

declare(strict_types=1);

/**
 * CLI watchdog: verify versioned scoring invariants across all risks.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/scripts/risk_version_verify_all.php
 */

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/risk_version_watchdog.php';

$auto_repair = !in_array('--no-repair', $argv ?? [], true);

try {
    $report = risk_version_verify_all($auto_repair);
    fwrite(STDOUT, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n");
    if (!empty($report['errors'])) {
        exit(1);
    }
    if (!empty($report['alerts']['alerts'])) {
        exit(3);
    }
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL: ' . $e->getMessage() . "\n");
    exit(1);
}
