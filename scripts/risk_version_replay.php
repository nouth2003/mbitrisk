<?php

declare(strict_types=1);

/**
 * CLI replay: compare stored vs recomputed scoring for a historical version.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/scripts/risk_version_replay.php --version_id=123
 */

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/risk_version_replay.php';

$version_id = 0;
$compatibility_mode = false;

foreach ($argv ?? [] as $arg) {
    if (str_starts_with($arg, '--version_id=')) {
        $version_id = (int) substr($arg, strlen('--version_id='));
    }
    if ($arg === '--compatibility' || $arg === '--compatibility-mode') {
        $compatibility_mode = true;
    }
}

if ($version_id <= 0) {
    fwrite(STDERR, "Usage: risk_version_replay.php --version_id=<id> [--compatibility-mode]\n");
    exit(1);
}

try {
    $result = risk_version_replay_scoring($version_id, ['compatibility_mode' => $compatibility_mode]);
    fwrite(STDOUT, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n");

    if (empty($result['success'])) {
        exit(1);
    }

    if (!empty($result['engine_version_warning'])) {
        fwrite(STDOUT, "WARNING: scoring engine version mismatch — use --compatibility-mode for warn-only replay\n");
    }

    if (!empty($result['drift_detected'])) {
        exit(2);
    }

    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL: ' . $e->getMessage() . "\n");
    exit(1);
}
