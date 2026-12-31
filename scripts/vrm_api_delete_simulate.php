<?php
/**
 * Simulate risk_items_api.php delete (POST).
 * Run: docker exec mbrisk-web php /var/www/simplerisk/scripts/vrm_api_delete_simulate.php 25 416 101
 */
declare(strict_types=1);

$assessmentId = (int) ($argv[1] ?? 25);
$itemId = (int) ($argv[2] ?? 0);
$uid = (int) ($argv[3] ?? 101);

if ($itemId <= 0) {
    fwrite(STDERR, "Usage: vrm_api_delete_simulate.php <assessment_id> <risk_item_id> [user_id]\n");
    exit(1);
}

define('IN_SIMPLERISK', true);
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../vrm/includes/vrm_api_security.php';

session_name('SimpleRisk');
if (session_status() === PHP_SESSION_NONE) {
    require_once __DIR__ . '/../includes/authenticate.php';
    session_start();
}

$_SESSION['uid'] = $uid;
$_SESSION['LAST_ACTIVITY'] = time();
$token = vrm_csrf_token();

$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = [
    'action' => 'delete',
    'id' => (string) $itemId,
    'csrf_token' => $token,
];

$db = db_open();
$stmt = $db->prepare('SELECT COUNT(*) FROM vendor_risk_items WHERE id = :id AND assessment_id = :aid');
$stmt->execute([':id' => $itemId, ':aid' => $assessmentId]);
$before = (int) $stmt->fetchColumn();
db_close($db);

echo "Before: item $itemId exists=$before\n";

ob_start();
include __DIR__ . '/../vrm/api/risk_items_api.php';
$out = ob_get_clean();
echo "API response: $out\n";

$db = db_open();
$stmt = $db->prepare('SELECT COUNT(*) FROM vendor_risk_items WHERE id = :id');
$stmt->execute([':id' => $itemId]);
$after = (int) $stmt->fetchColumn();
db_close($db);

echo "After: row count=$after\n";
exit($after === 0 && $before === 1 ? 0 : 1);
