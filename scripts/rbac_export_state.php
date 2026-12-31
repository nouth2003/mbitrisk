#!/usr/bin/env php
<?php

/**
 * Export RBAC state for backup / disaster recovery.
 *
 * Usage:
 *   php scripts/rbac_export_state.php
 *   php scripts/rbac_export_state.php --out ../rbac_backup
 */

declare(strict_types=1);

$root = realpath(__DIR__ . '/..');
chdir($root);
$_SERVER['DOCUMENT_ROOT'] = $root;

require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';

$outArg = null;
foreach ($argv ?? [] as $i => $arg) {
    if ($arg === '--out' && isset($argv[$i + 1])) {
        $outArg = $argv[$i + 1];
    }
}

$stamp = date('Y-m-d_His');
if ($outArg !== null) {
    $resolved = realpath($outArg);
    $outDir = $resolved !== false ? $resolved : (dirname($outArg) . '/' . basename($outArg));
} else {
    $default = $root . '/../rbac_backup';
    $resolved = realpath($default);
    $outDir = $resolved !== false ? $resolved : $default;
}

if (!is_dir($outDir)) {
    mkdir($outDir, 0755, true);
}

$exportDir = $outDir . '/rbac_export_' . $stamp;
mkdir($exportDir, 0755, true);

$db = db_open();

$tables = [
    'permissions' => 'SELECT id, `key`, name FROM permissions ORDER BY `key`',
    'roles' => 'SELECT id, slug, name, type, is_system_admin, is_default, legacy_business_role_value, is_active, is_assignable FROM roles ORDER BY slug',
    'role_permissions' => 'SELECT role_id, permission_id FROM role_permissions ORDER BY role_id, permission_id',
    'role_scopes' => 'SELECT id, user_id, role_id, scope_type, center_id, team_id, created_at, created_by FROM role_scopes ORDER BY user_id, role_id',
];

$manifest = [
    'exported_at' => date('c'),
    'database' => DB_DATABASE ?? 'mbriskdata',
    'files' => [],
];

foreach ($tables as $name => $sql) {
    $rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    $jsonPath = $exportDir . '/' . $name . '.json';
    file_put_contents($jsonPath, json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    $manifest['files'][$name] = ['path' => basename($jsonPath), 'rows' => count($rows)];

    $sqlPath = $exportDir . '/' . $name . '.sql';
    $fh = fopen($sqlPath, 'w');
    fwrite($fh, "-- RBAC export {$name} @ {$stamp}\n");
    foreach ($rows as $row) {
        $cols = array_keys($row);
        $vals = array_map(static function ($v) {
            if ($v === null) {
                return 'NULL';
            }
            if (is_numeric($v)) {
                return (string) $v;
            }

            return "'" . str_replace(["\\", "'"], ["\\\\", "\\'"], (string) $v) . "'";
        }, array_values($row));
        fwrite($fh, 'INSERT INTO `' . $name . '` (`' . implode('`,`', $cols) . '`) VALUES (' . implode(',', $vals) . ");\n");
    }
    fclose($fh);
    $manifest['files'][$name]['sql'] = basename($sqlPath);
}

db_close($db);

file_put_contents($exportDir . '/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

echo "RBAC state exported to: {$exportDir}\n";
foreach ($manifest['files'] as $t => $info) {
    echo "  {$t}: {$info['rows']} rows\n";
}
