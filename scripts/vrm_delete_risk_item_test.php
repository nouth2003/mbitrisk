<?php
/**
 * CLI: simulate risk_items_api delete path.
 * Run: docker exec mbrisk-web php /var/www/simplerisk/scripts/vrm_delete_risk_item_test.php 24 410
 */
declare(strict_types=1);

$assessmentId = (int) ($argv[1] ?? 24);
$itemId = (int) ($argv[2] ?? 0);
if ($itemId <= 0) {
    $itemId = 410;
}

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../vrm/includes/vrm_assessment_editable.php';
require_once __DIR__ . '/../vrm/includes/vrm_api_security.php';
require_once __DIR__ . '/../vrm/includes/vrm_rbac.php';

$db = @mysqli_connect(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int) DB_PORT);
if (!$db) {
    echo "FAIL: db connect\n";
    exit(1);
}

$stmt = mysqli_prepare($db, 'SELECT assessment_id FROM vendor_risk_items WHERE id = ? LIMIT 1');
mysqli_stmt_bind_param($stmt, 'i', $itemId);
mysqli_stmt_execute($stmt);
$res = mysqli_stmt_get_result($stmt);
$row = mysqli_fetch_assoc($res) ?: null;
mysqli_stmt_close($stmt);

if (!$row) {
    echo "FAIL: item $itemId not found\n";
    exit(1);
}

$aid = (int) $row['assessment_id'];
echo "Item $itemId belongs to assessment $aid\n";

$guard = vrm_risk_items_assessment_edit_guard_message($db, $aid);
if ($guard !== null) {
    echo "FAIL guard (no session user): $guard\n";
    echo "(Expected without login — check assessment status is Draft)\n";
}

$stmt = mysqli_prepare($db, 'DELETE FROM vendor_risk_items WHERE id = ? AND assessment_id = ?');
mysqli_stmt_bind_param($stmt, 'ii', $itemId, $aid);
mysqli_stmt_execute($stmt);
$affected = mysqli_stmt_affected_rows($stmt);
mysqli_stmt_close($stmt);
mysqli_close($db);

echo "DELETE affected_rows=$affected\n";
exit($affected === 1 ? 0 : 1);
