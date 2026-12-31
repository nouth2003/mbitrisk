#!/usr/bin/env php
<?php

/**
 * Compare canonical role templates vs current role_permissions.
 *
 * Usage:
 *   php scripts/rbac_template_diff.php
 *   php scripts/rbac_template_diff.php --json-only
 *   php scripts/rbac_template_diff.php --output=scripts/output/rbac_template_before_114.json
 */

declare(strict_types=1);

$root = realpath(__DIR__ . '/..');
if ($root === false) {
    fwrite(STDERR, "Cannot resolve project root\n");
    exit(1);
}

chdir($root);
$_SERVER['DOCUMENT_ROOT'] = $root;

require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once __DIR__ . '/rbac_template_lib.php';

$argv = $argv ?? [];
$jsonOnly = in_array('--json-only', $argv, true);
$outputPath = $root . '/scripts/output/rbac_template_before_114.json';
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--output=')) {
        $custom = substr($arg, 9);
        $outputPath = str_starts_with($custom, '/') ? $custom : $root . '/' . ltrim($custom, '/');
    }
}

$db = db_open();
$report = rbac_template_build_diff_report($db);
db_close($db);

$outDir = dirname($outputPath);
if (!is_dir($outDir)) {
    mkdir($outDir, 0755, true);
}
file_put_contents($outputPath, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

if ($jsonOnly) {
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    exit($report['summary']['needs_normalization'] > 0 ? 1 : 0);
}

echo "RBAC Template Diff\n";
echo str_repeat('=', 60) . "\n";
echo 'Generated: ' . $report['generated_at'] . "\n";
echo 'JSON: ' . $outputPath . "\n\n";

$config = rbac_template_config();
foreach ($config['normalization_targets'] as $slug) {
    $role = $report['roles'][$slug] ?? null;
    if ($role === null) {
        echo "ROLE: {$slug}\n  (role not found in database)\n\n";
        continue;
    }

    echo "ROLE: {$slug}\n\n";
    echo "Expected permissions:\n";
    foreach ($role['expected_permissions'] as $key) {
        $mark = in_array($key, $role['current_permissions'], true) ? '✔' : '○';
        echo "  {$mark} {$key}\n";
    }
    echo "\nCurrent count: " . count($role['current_permissions']) . "\n\n";

    if ($role['missing'] !== []) {
        echo "Missing:\n";
        foreach ($role['missing'] as $m) {
            echo "  - {$m}\n";
        }
        echo "\n";
    }

    if ($role['extra'] !== []) {
        echo "Extra (legacy / drift):\n";
        foreach (array_slice($role['extra'], 0, 12) as $e) {
            echo "  - {$e}\n";
        }
        if (count($role['extra']) > 12) {
            echo '  ... +' . (count($role['extra']) - 12) . " more\n";
        }
        echo "\n";
    }

    echo 'Status: ' . $role['status'] . "\n";
    echo str_repeat('-', 60) . "\n\n";
}

echo "Summary\n";
echo '  Compared:              ' . $report['summary']['roles_compared'] . "\n";
echo '  ALIGNED:               ' . $report['summary']['aligned'] . "\n";
echo '  NEEDS_NORMALIZATION:   ' . $report['summary']['needs_normalization'] . "\n";
echo '  Protected (skipped):   ' . $report['summary']['protected'] . "\n\n";

exit($report['summary']['needs_normalization'] > 0 ? 1 : 0);
