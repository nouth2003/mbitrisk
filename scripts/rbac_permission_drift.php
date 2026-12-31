#!/usr/bin/env php
<?php

/**
 * RBAC permission drift — unused DB permissions, code-only keys, unmapped API routes.
 *
 * Usage:
 *   php scripts/rbac_permission_drift.php
 *   php scripts/rbac_permission_drift.php --md > ../RBAC_PERMISSION_DRIFT.md
 */

declare(strict_types=1);

$root = realpath(__DIR__ . '/..');
chdir($root);
$_SERVER['DOCUMENT_ROOT'] = $root;

require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/rbac_unified.php';

$writeMd = in_array('--md', $argv ?? [], true);
$asJson = in_array('--json', $argv ?? [], true);

$skipPathParts = ['/vendor/', '/backups/', '/documentation/', '/node_modules/'];

/** Collect permission-like strings from PHP sources. */
function drift_scan_code_permissions(string $scanRoot, array $skipPathParts): array
{
    $found = [];
    $patterns = [
        '/rbac_can\s*\(\s*[^,]+,\s*[\'"]([^\'"]+)[\'"]/',
        '/rbac_authorize\s*\(\s*[^,]+,\s*[\'"]([^\'"]+)[\'"]/',
        '/api_rbac_require\s*\(\s*[\'"]([^\'"]+)[\'"]/',
        '/api_rbac_require_any\s*\(\s*\[\s*([^\]]+)\]/',
        '/api_guard_permission\s*\(\s*[\'"]([^\'"]+)[\'"]/',
        '/api_v2_check_permission\s*\(\s*[\'"]([^\'"]+)[\'"]/',
        '/vrm_require_[a-z_]+\s*\([^)]*[\'"]([^\'"]+)[\'"]/',
        '/enforce_permission\s*\(\s*[\'"]([^\'"]+)[\'"]/',
    ];

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($scanRoot, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if (!$file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }
        $path = $file->getPathname();
        foreach ($skipPathParts as $part) {
            if (str_contains($path, $part)) {
                continue 2;
            }
        }
        $content = file_get_contents($path);
        if ($content === false) {
            continue;
        }
        foreach ($patterns as $re) {
            if (preg_match_all($re, $content, $m)) {
                foreach ($m[1] as $raw) {
                    if (str_contains($raw, "'") || str_contains($raw, '"')) {
                        if (preg_match_all('/[\'"]([^\'"]+)[\'"]/', $raw, $inner)) {
                            foreach ($inner[1] as $k) {
                                $found[$k] = true;
                            }
                        }
                    } else {
                        $found[trim($raw)] = true;
                    }
                }
            }
        }
    }

    return array_keys($found);
}

// DB permissions
$db = db_open();
$dbPerms = $db->query('SELECT `key`, name FROM permissions ORDER BY `key`')->fetchAll(PDO::FETCH_ASSOC);
$assigned = $db->query(
    'SELECT DISTINCT p.`key` FROM permissions p
     INNER JOIN role_permissions rp ON rp.permission_id = p.id
     ORDER BY p.`key`'
)->fetchAll(PDO::FETCH_COLUMN);

$neverAssigned = $db->query(
    'SELECT p.`key`, p.name FROM permissions p
     LEFT JOIN role_permissions rp ON rp.permission_id = p.id
     WHERE rp.permission_id IS NULL ORDER BY p.`key`'
)->fetchAll(PDO::FETCH_ASSOC);
db_close($db);

$dbKeys = array_column($dbPerms, 'key');
$codeKeys = drift_scan_code_permissions($root, $skipPathParts);
sort($codeKeys);

$aliases = RBAC_UNIFIED_PERMISSION_ALIASES;
$codeResolved = [];
foreach ($codeKeys as $k) {
    $codeResolved[$aliases[$k] ?? $k] = true;
}
$dbSet = array_fill_keys($dbKeys, true);

$unusedInCode = [];
foreach ($dbKeys as $k) {
    if (!isset($codeResolved[$k])) {
        $unusedInCode[] = $k;
    }
}

$missingInDb = [];
foreach (array_keys($codeResolved) as $k) {
    if (!isset($dbSet[$k])) {
        $missingInDb[] = $k;
    }
}

$deadAssigned = [];
foreach ($assigned as $k) {
    if (!isset($codeResolved[$k])) {
        $deadAssigned[] = $k;
    }
}

// Unmapped mutating routes from coverage JSON (subprocess)
$coverageJson = shell_exec('php ' . escapeshellarg($root . '/scripts/rbac_permission_coverage.php') . ' --json 2>/dev/null');
$unmappedApis = [];
if ($coverageJson !== null && $coverageJson !== '') {
    $cov = json_decode($coverageJson, true);
    if (is_array($cov)) {
        foreach ($cov['unprotected'] ?? [] as $ep) {
            if (!empty($ep['mutating'])) {
                $unmappedApis[] = [
                    'id' => $ep['id'] ?? '',
                    'handler' => $ep['handler'] ?? '',
                    'suggested' => $ep['suggested_permission'] ?? '',
                ];
            }
        }
    }
}

$report = [
    'generated_at' => date('c'),
    'db_permission_count' => count($dbKeys),
    'code_permission_refs' => count($codeKeys),
    'unused_in_code' => count($unusedInCode),
    'missing_in_db' => count($missingInDb),
    'dead_assigned_to_roles' => count($deadAssigned),
    'never_assigned' => count($neverAssigned),
    'unmapped_mutating_apis' => count($unmappedApis),
];

$criticalPerms = [
    'submit_risks', 'approve_level1', 'approve_level2', 'system_admin',
    'riskmanagement', 'modify_risks', 'view_all_risks',
    'governance', 'compliance', 'admin.users',
];
$criticalMissing = array_values(array_filter(
    $criticalPerms,
    static fn(string $k): bool => !isset($dbSet[$k])
));
$report['critical_missing'] = $criticalMissing;
$report['critical_missing_count'] = count($criticalMissing);

if ($asJson) {
    $report['missing_in_db_sample'] = array_slice($missingInDb, 0, 50);
    $report['unused_in_code_sample'] = array_slice($unusedInCode, 0, 50);
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
    exit($criticalMissing !== [] || $unmappedApis !== [] ? 1 : 0);
}

if ($writeMd) {
    $md = "# RBAC Permission Drift Report\n\n";
    $md .= '**Generated:** ' . $report['generated_at'] . "\n\n";
    $md .= "## Summary\n\n| Metric | Count |\n|--------|------:|\n";
    foreach ($report as $k => $v) {
        if ($k === 'generated_at' || str_starts_with($k, 'critical_missing') && $k !== 'critical_missing_count') {
            continue;
        }
        $md .= '| ' . str_replace('_', ' ', $k) . ' | ' . $v . " |\n";
    }
    $md .= "\n## Permissions in DB but not referenced in code\n\n";
    $md .= count($unusedInCode) ? implode("\n", array_map(static fn($k) => '- `' . $k . '`', array_slice($unusedInCode, 0, 80))) . "\n\n" : "_None._\n\n";
    $md .= "## Permission keys used in code but missing from DB catalog\n\n";
    $md .= count($missingInDb) ? implode("\n", array_map(static fn($k) => '- `' . $k . '`', $missingInDb)) . "\n\n" : "_None._\n\n";
    $md .= "## Assigned to roles but never checked in code (dead assignment)\n\n";
    $md .= count($deadAssigned) ? implode("\n", array_map(static fn($k) => '- `' . $k . '`', array_slice($deadAssigned, 0, 80))) . "\n\n" : "_None._\n\n";
    $md .= "## In permissions table, never on any role\n\n";
    $md .= count($neverAssigned) ? implode("\n", array_map(static fn($r) => '- `' . $r['key'] . '` — ' . $r['name'], array_slice($neverAssigned, 0, 40))) . "\n\n" : "_None._\n\n";
    $md .= "## Unmapped mutating API routes (coverage scanner)\n\n";
    if ($unmappedApis === []) {
        $md .= "_None._\n\n";
    } else {
        $md .= "| Endpoint | Handler | Suggested |\n|----------|---------|----------|\n";
        foreach ($unmappedApis as $u) {
            $md .= sprintf("| `%s` | `%s` | %s |\n", $u['id'], $u['handler'], $u['suggested']);
        }
        $md .= "\n";
    }
    echo $md;
    exit(0);
}

echo "RBAC Permission Drift\n";
foreach ($report as $k => $v) {
    if ($k === 'generated_at') {
        continue;
    }
    echo str_pad($k . ':', 32) . $v . "\n";
}
echo "\nRun with --md to write RBAC_PERMISSION_DRIFT.md\n";
