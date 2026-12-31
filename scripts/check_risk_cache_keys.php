#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Phase 6: static check — no legacy offset cache key patterns in production PHP.
 *
 * Canonical cache keys use risks.id via get_display_risk_id() / risk:{id} style.
 */

if (php_sapi_name() !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

$root = dirname(__DIR__);
$fail = 0;

$patterns = [
    "risk:.*\\+\\s*1000" => 'legacy risk cache key with +1000',
    "risk_cache.*\\+\\s*1000" => 'risk cache arithmetic +1000',
    "CONCAT\\s*\\(\\s*'risk:'\\s*,.*\\+\\s*1000" => 'SQL CONCAT risk key with offset',
];

$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
);

foreach ($iterator as $file) {
    if (!$file->isFile() || $file->getExtension() !== 'php') {
        continue;
    }
    $path = $file->getPathname();
    if (str_contains($path, '/vendor/')
        || str_contains($path, '/tests/')
        || str_contains($path, '/scripts/check_risk_cache_keys.php')) {
        continue;
    }

    $content = file_get_contents($path);
    if ($content === false) {
        continue;
    }

    foreach ($patterns as $regex => $label) {
        if (preg_match('/' . $regex . '/i', $content)) {
            fwrite(STDERR, "check_risk_cache_keys: {$label} in {$path}\n");
            $fail++;
        }
    }
}

if ($fail > 0) {
    fwrite(STDERR, "check_risk_cache_keys: FAIL ({$fail} issue(s))\n");
    exit(1);
}

echo "check_risk_cache_keys: OK (no legacy offset cache key patterns)\n";
exit(0);
