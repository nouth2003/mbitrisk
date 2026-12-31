<?php
/**
 * Simulate browser POST delete on risk_assessment.php
 * Run: docker exec mbrisk-web php /var/www/simplerisk/scripts/vrm_delete_post_simulate.php 25 413 101
 */
declare(strict_types=1);

$assessmentId = (int) ($argv[1] ?? 25);
$itemId = (int) ($argv[2] ?? 413);
$uid = (int) ($argv[3] ?? 101);

if (!defined('IN_SIMPLERISK')) {
    define('IN_SIMPLERISK', true);
}

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../vrm/includes/vrm_api_security.php';

session_name('SimpleRisk');
if (session_status() === PHP_SESSION_NONE) {
    if (defined('USE_DATABASE_FOR_SESSIONS') && USE_DATABASE_FOR_SESSIONS === 'true') {
        require_once __DIR__ . '/../includes/authenticate.php';
    } else {
        require_once __DIR__ . '/../includes/authenticate.php';
    }
    session_start();
}

$_SESSION['uid'] = $uid;
$_SESSION['LAST_ACTIVITY'] = time();
$_SESSION['CREATED'] = time();
$token = vrm_csrf_token();

$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = [
    'delete_risk_item' => '1',
    'risk_item_id' => (string) $itemId,
    'assessment_id' => (string) $assessmentId,
    'csrf_token' => $token,
];

$before = 0;
$db = db_open();
$stmt = $db->prepare('SELECT COUNT(*) FROM vendor_risk_items WHERE id = :id');
$stmt->execute([':id' => $itemId]);
$before = (int) $stmt->fetchColumn();
db_close($db);

echo "Before delete item $itemId: $before\n";

ob_start();
try {
    include __DIR__ . '/../vrm/risk_assessment.php';
} catch (Throwable $e) {
    ob_end_clean();
    echo "Exception: " . $e->getMessage() . "\n";
    exit(1);
}
$out = ob_get_clean();
if ($out !== '') {
    echo "Unexpected output length: " . strlen($out) . "\n";
}

$db = db_open();
$stmt = $db->prepare('SELECT COUNT(*) FROM vendor_risk_items WHERE id = :id');
$stmt->execute([':id' => $itemId]);
$after = (int) $stmt->fetchColumn();
db_close($db);

echo "After delete item $itemId: $after\n";
exit($after === 0 && $before === 1 ? 0 : 1);
