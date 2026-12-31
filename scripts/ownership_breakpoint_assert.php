<?php

/**
 * Breakpoint assertions for ownership refactor (Phase 9).
 * Exits non-zero if deprecated patterns remain in active code paths.
 *
 * Usage: php code-mbrisk/scripts/ownership_breakpoint_assert.php
 */

declare(strict_types=1);

$root = realpath(__DIR__ . '/..');
$failures = [];

$scanDirs = [
    $root . '/includes',
    $root . '/js/simplerisk/pages',
    $root . '/management',
];

$patterns = [
    "name='mitigation_owner'" => 'UI field name mitigation_owner',
    'name="mitigation_owner"' => 'UI field name mitigation_owner',
    "'mitigation_owner'" => 'string mitigation_owner (review manually)',
];

$allowlist = [
    '/includes/ce_ownership.php',
    '/includes/upgrade.php',
    '/includes/functions.php',
    '/includes/import/MappingEngine.php',
    '/includes/import/ImportService.php',
    '/includes/api.php',
    '/scripts/ownership_breakpoint_assert.php',
];

foreach ($scanDirs as $dir) {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir));
    foreach ($iterator as $file) {
        if (!$file->isFile()) {
            continue;
        }
        $path = $file->getPathname();
        if (!preg_match('/\.(php|js)$/', $path)) {
            continue;
        }
        $rel = str_replace($root, '', $path);
        foreach ($allowlist as $allowed) {
            if (str_contains($rel, $allowed)) {
                continue 2;
            }
        }
        $contents = file_get_contents($path);
        if ($contents === false) {
            continue;
        }
        if (preg_match('/Mitigation Owner(?!\\s*(?:\\(|\\|))/', $contents) && !preg_match('/Current Mitigation Owner|Target Mitigation Owner/', $contents)) {
            if (str_contains($path, 'display copy.php') || str_contains($path, 'view copy')) {
                continue;
            }
            $failures[] = "Ambiguous label 'Mitigation Owner' in {$rel}";
        }
        if (preg_match('/\\$post\\[[\'"]mitigation_owner[\'"]\\]/', $contents)) {
            $failures[] = "POST mitigation_owner write in {$rel}";
        }
        if (preg_match('/form\\.delete\\([\'"]mitigation_owner[\'"]\\)/', $contents)) {
            // allowed in risk.js as cleanup
        }
    }
}

if ($failures !== []) {
    fwrite(STDERR, "Ownership breakpoint failures:\n" . implode("\n", $failures) . "\n");
    exit(1);
}

echo "Ownership breakpoint assertions passed.\n";
