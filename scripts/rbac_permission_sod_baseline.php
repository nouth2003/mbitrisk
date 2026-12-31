<?php
/**
 * Snapshot permission SoD conflicts per role template into rbac_permission_sod_baseline.
 * Run: docker exec mbrisk-web php /var/www/simplerisk/scripts/rbac_permission_sod_baseline.php
 */
declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/rbac_permission_sod.php';
require_once __DIR__ . '/../includes/rbac_unified_store.php';

if (!rbac_permission_sod_baseline_table_exists()) {
    fwrite(STDERR, "Run migration 024 first.\n");
    exit(1);
}

$db = db_open();
$roles = $db->query('SELECT id, slug FROM roles ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
db_close($db);

$total = 0;
foreach ($roles as $r) {
    $rid = (int) $r['id'];
    $res = rbac_permission_sod_baseline_capture_role($rid, false);
    $total += $res['inserted'];
    printf("  %s (id=%d): inserted=%d skipped=%d\n", $r['slug'], $rid, $res['inserted'], $res['skipped']);
}

echo "Total baseline pairs inserted: $total\n";
exit(0);
