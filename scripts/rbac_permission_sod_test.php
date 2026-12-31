<?php
/**
 * Permission-level SoD tests.
 * Run: docker exec mbrisk-web php /var/www/simplerisk/scripts/rbac_permission_sod_test.php
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/rbac_unified_store.php';
require_once __DIR__ . '/../includes/rbac_permission_sod.php';

function pid(string $key): int
{
    $db = db_open();
    $stmt = $db->prepare('SELECT id FROM permissions WHERE `key` = :k LIMIT 1');
    $stmt->execute([':k' => $key]);
    $id = (int) ($stmt->fetchColumn() ?: 0);
    db_close($db);

    return $id;
}

$fail = false;
$teamLead = 9;
$riskRole = 7; // RISK_COORDINATOR — policy allows RISK category

$approve = pid('risk.approve');
$create = pid('risk.create');
$view = pid('asset.view');
$edit = pid('asset.update');

echo "approve=$approve create=$create view=$view edit=$edit\n\n";

if ($approve && $create && $riskRole) {
    try {
        rbac_store_save_role_permissions($riskRole, false, false, [$approve, $create]);
        echo "FAIL: risk.approve + risk.create should be blocked by SoD\n";
        $fail = true;
    } catch (RbacStoreException $e) {
        $msg = $e->getMessage();
        if (stripos($msg, 'SoD') !== false || stripos($msg, 'conflict') !== false) {
            echo "PASS: approve+create blocked by SoD — $msg\n";
        } else {
            echo "PASS: approve+create blocked — $msg\n";
        }
    }
} else {
    echo "SKIP: approve+create SoD test\n";
}

if ($view && $edit && $teamLead) {
    try {
        $ok = rbac_store_save_role_permissions($teamLead, false, false, [$view, $edit]);
        echo ($ok ? 'PASS' : 'FAIL') . ": asset.view + asset.update → TEAM_LEAD (no SoD pair)\n";
        if (!$ok) {
            $fail = true;
        }
    } catch (RbacStoreException $e) {
        echo "FAIL: view+edit should pass — {$e->getMessage()}\n";
        $fail = true;
    }
} else {
    echo "SKIP: view+edit test\n";
}

$detect = rbac_permission_sod_detect_conflicts(
    rbac_store_resolve_role_id_from_legacy($riskRole) ?? 0,
    array_filter([$approve, $create])
);
echo "\nDetect approve+create conflicts: " . count($detect) . " (expect 1)\n";
if (count($detect) < 1) {
    echo "FAIL: matrix did not detect approve+create pair\n";
    $fail = true;
}

exit($fail ? 1 : 0);
