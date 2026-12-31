#!/usr/bin/env php
<?php

/**
 * Full RBAC audit — DB + PHP permission string inventory.
 * Usage: php scripts/rbac_full_audit.php [--json]
 */

declare(strict_types=1);

$root = realpath(__DIR__ . '/..');
chdir($root);
$_SERVER['DOCUMENT_ROOT'] = $root;

require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/rbac_unified.php';

$asJson = in_array('--json', $argv ?? [], true);
$report = ['generated_at' => date('c'), 'database' => [], 'code' => []];

$db = db_open();

// Permissions catalog
$stmt = $db->query('SELECT id, `key`, name FROM permissions ORDER BY `key`');
$dbPerms = [];
while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    $dbPerms[] = $row;
}
$report['database']['permissions'] = $dbPerms;
$report['database']['permission_count'] = count($dbPerms);

// Duplicate keys
$dup = $db->query('SELECT `key`, COUNT(*) c FROM permissions GROUP BY `key` HAVING c > 1')->fetchAll(PDO::FETCH_ASSOC);
$report['database']['duplicate_keys'] = $dup;

// Unused in role_permissions
$unused = $db->query(
    'SELECT p.id, p.`key`, p.name FROM permissions p
     LEFT JOIN role_permissions rp ON rp.permission_id = p.id
     WHERE rp.permission_id IS NULL ORDER BY p.`key`'
)->fetchAll(PDO::FETCH_ASSOC);
$report['database']['unused_permissions'] = $unused;

// Roles
$roles = $db->query(
    'SELECT r.id, r.slug, r.name, r.is_system_admin, r.legacy_business_role_value,
            COUNT(rp.permission_id) AS permission_count
     FROM roles r
     LEFT JOIN role_permissions rp ON rp.role_id = r.id
     GROUP BY r.id ORDER BY r.slug'
)->fetchAll(PDO::FETCH_ASSOC);
$report['database']['roles'] = $roles;
$report['database']['roles_without_permissions'] = array_values(array_filter(
    $roles,
    static fn(array $r): bool => (int) ($r['permission_count'] ?? 0) === 0
));

// Users without role_scopes
$noScope = $db->query(
    'SELECT u.value AS user_id, u.username, u.role_id AS business_role_id
     FROM user u
     LEFT JOIN role_scopes rs ON rs.user_id = u.value
     WHERE u.enabled = 1 AND rs.user_id IS NULL
     ORDER BY u.value'
)->fetchAll(PDO::FETCH_ASSOC);
$report['database']['users_without_role_scopes'] = $noScope;

// user_roles legacy table
if (rbac_unified_table_exists('user_roles')) {
    $report['database']['user_roles_count'] = (int) $db->query('SELECT COUNT(*) FROM user_roles')->fetchColumn();
}
$report['database']['role_scopes_count'] = rbac_unified_table_exists('role_scopes')
    ? (int) $db->query('SELECT COUNT(*) FROM role_scopes')->fetchColumn()
    : 0;

db_close($db);

// Scan PHP for permission-like strings in rbac/check/api calls
$patterns = [
    '/rbac_can\s*\(\s*[^,]+,\s*[\'"]([^\'"]+)[\'"]/',
    '/check_permission\s*\(\s*[\'"]([^\'"]+)[\'"]/',
    '/api_rbac_require\s*\(\s*[\'"]([^\'"]+)[\'"]/',
    '/api_rbac_can\s*\(\s*[\'"]([^\'"]+)[\'"]/',
    '/api_rbac_require_any\s*\(\s*\[([^\]]+)\]/',
    '/rbac_authorize\s*\([^,]+,\s*[\'"]([^\'"]+)[\'"]/',
    '/enforce_permission\s*\(\s*[\'"]([^\'"]+)[\'"]/',
    '/vrm_rbac_require\s*\(\s*[\'"]([^\'"]+)[\'"]/',
];
$codePerms = [];
$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
);
foreach ($iterator as $file) {
    if (!$file->isFile() || $file->getExtension() !== 'php') {
        continue;
    }
    $path = $file->getPathname();
    if (str_contains($path, '/vendor/') || str_contains($path, '/backups/')) {
        continue;
    }
    $content = file_get_contents($path);
    if ($content === false) {
        continue;
    }
    foreach ($patterns as $pattern) {
        if (preg_match_all($pattern, $content, $m)) {
            foreach ($m[1] as $hit) {
                if (str_contains($hit, "'") || str_contains($hit, '"')) {
                    if (preg_match_all('/[\'"]([^\'"]+)[\'"]/', $hit, $inner)) {
                        foreach ($inner[1] as $p) {
                            $codePerms[$p] = ($codePerms[$p] ?? 0) + 1;
                        }
                    }
                } else {
                    $codePerms[$hit] = ($codePerms[$hit] ?? 0) + 1;
                }
            }
        }
    }
}
ksort($codePerms);
$report['code']['permission_references'] = $codePerms;

$dbKeys = array_column($dbPerms, 'key');
$dbKeySet = array_flip($dbKeys);
$missingInDb = [];
$usedInCode = array_keys($codePerms);
foreach ($usedInCode as $key) {
    $resolved = rbac_unified_resolve_permission($key);
    if (!isset($dbKeySet[$key]) && !isset($dbKeySet[$resolved])) {
        $missingInDb[$key] = $resolved;
    }
}
$report['code']['missing_in_db'] = $missingInDb;

$neverUsed = [];
foreach ($dbKeys as $key) {
    $found = isset($codePerms[$key]);
    if (!$found) {
        foreach (array_keys($codePerms) as $ck) {
            if (rbac_unified_resolve_permission($ck) === $key) {
                $found = true;
                break;
            }
        }
    }
    if (!$found) {
        $neverUsed[] = $key;
    }
}
$report['code']['defined_not_referenced_in_scan'] = $neverUsed;

if ($asJson) {
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
}

echo "RBAC Full Audit\n";
echo "Permissions in DB: " . count($dbPerms) . "\n";
echo "Unused in role_permissions: " . count($unused) . "\n";
echo "Roles without permissions: " . count($report['database']['roles_without_permissions']) . "\n";
echo "Users without role_scopes: " . count($noScope) . "\n";
echo "Code permission refs: " . count($codePerms) . "\n";
echo "Missing in DB (sample): " . implode(', ', array_slice(array_keys($missingInDb), 0, 15)) . "\n";
exit(count($missingInDb) > 0 || count($noScope) > 0 ? 1 : 0);
