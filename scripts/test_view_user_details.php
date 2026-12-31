<?php
declare(strict_types=1);

$testUserId = (int) ($argv[1] ?? 100);
$start = microtime(true);

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/permissions.php';
require_once __DIR__ . '/../includes/rbac_unified_store.php';

$user_id = $testUserId;
echo "Testing user_id=$user_id\n";

$t0 = microtime(true);
$groups = get_grouped_permissions($user_id);
$sel = 0;
foreach ($groups as $grp) {
    foreach ($grp as $p) {
        if (!empty($p['selected'])) {
            $sel++;
        }
    }
}
echo 'get_grouped_permissions: ' . round(microtime(true) - $t0, 3) . "s selected=$sel groups=" . count($groups) . "\n";

$t1 = microtime(true);
$role = get_role(rbac_store_resolve_business_role_value(
    (int) (db_open() && ($s = db_open()) || true)
));
// simpler:
$db = db_open();
$st = $db->prepare('SELECT role_id FROM user WHERE value = ?');
$st->execute([$user_id]);
$stored = (int) $st->fetchColumn();
db_close($db);
$br = rbac_store_resolve_business_role_value($stored);
$role = get_role($br);
echo 'get_role: ' . round(microtime(true) - $t1, 3) . 's perms=' . count($role['responsibilities'] ?? []) . "\n";

echo 'total: ' . round(microtime(true) - $start, 3) . "s peak_mem=" . round(memory_get_peak_usage() / 1024 / 1024, 1) . "MB\n";
