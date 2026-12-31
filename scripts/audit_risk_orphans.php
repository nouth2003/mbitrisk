#!/usr/bin/env php
<?php

/**
 * Read-only Risk orphan audit (V-04).
 *
 * Usage:
 *   php scripts/audit_risk_orphans.php
 *   docker exec mbrisk-web php /var/www/simplerisk/scripts/audit_risk_orphans.php
 *
 * This script only reads. It classifies every base table with a `risk_id`
 * column using risk_delete_dependency_policy() and counts rows whose Risk no
 * longer exists.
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
require_once $root . '/includes/risk_delete_integrity.php';

$db = db_open();
$policy = risk_delete_dependency_policy();
$category = [];
foreach (['delete', 'retain', 'cascade'] as $class) {
    foreach ($policy[$class] as $table) {
        $category[$table] = $class;
    }
}

$tables = risk_delete_all_risk_id_base_tables($db);
$rows = [];
$summary = ['delete' => 0, 'retain' => 0, 'cascade' => 0, 'unclassified' => 0];
$totalOrphans = 0;

foreach ($tables as $table) {
    $orphans = (int) $db->query("SELECT COUNT(*) FROM `{$table}` x LEFT JOIN `risks` r ON r.id = x.risk_id WHERE r.id IS NULL")->fetchColumn();
    $total = (int) $db->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
    $class = $category[$table] ?? 'unclassified';
    $summary[$class] += $orphans;
    $totalOrphans += $orphans;
    if ($orphans > 0) {
        $rows[] = ['table' => $table, 'class' => $class, 'orphans' => $orphans, 'total' => $total];
    }
}

usort($rows, static function ($a, $b) {
    $order = ['delete' => 0, 'cascade' => 1, 'retain' => 2, 'unclassified' => 3];
    return [$order[$a['class']] ?? 9, -$a['orphans']] <=> [$order[$b['class']] ?? 9, -$b['orphans']];
});

printf("%-12s %-46s %10s %10s\n", 'Class', 'Table', 'Orphans', 'Total');
printf("%-12s %-46s %10s %10s\n", str_repeat('-', 12), str_repeat('-', 46), str_repeat('-', 10), str_repeat('-', 10));
foreach ($rows as $row) {
    printf("%-12s %-46s %10d %10d\n", $row['class'], $row['table'], $row['orphans'], $row['total']);
}

echo "\nSummary\n";
foreach ($summary as $class => $count) {
    printf("  %-12s %10d orphan row(s)\n", $class, $count);
}
printf("  %-12s %10d\n", 'TOTAL', $totalOrphans);
printf("  %-12s %10d table(s) scanned\n", 'TABLES', count($tables));

db_close($db);
exit(0);
