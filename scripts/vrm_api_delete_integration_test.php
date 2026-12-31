<?php
/**
 * Simulate POST to risk_items_api delete (CLI with session).
 * Run: docker exec mbrisk-web php /var/www/simplerisk/scripts/vrm_api_delete_integration_test.php 410 24
 */
declare(strict_types=1);

$itemId = (int) ($argv[1] ?? 410);
$assessmentId = (int) ($argv[2] ?? 24);

require_once __DIR__ . '/../includes/config.php';

if (session_status() === PHP_SESSION_NONE) {
    if (defined('USE_DATABASE_FOR_SESSIONS') && USE_DATABASE_FOR_SESSIONS === 'true') {
        require_once __DIR__ . '/../includes/authenticate.php';
    } else {
        require_once __DIR__ . '/../includes/authenticate.php';
    }
    session_name('SimpleRisk');
    session_start();
}

$db = db_open();
$stmt = $db->query('SELECT value FROM user WHERE admin = 1 ORDER BY value ASC LIMIT 1');
$adminId = (int) ($stmt->fetchColumn() ?: 0);
db_close($db);

if ($adminId <= 0) {
    echo "FAIL: no admin user\n";
    exit(1);
}

$_SESSION['uid'] = $adminId;
$_SESSION['LAST_ACTIVITY'] = time();
$_SESSION['CREATED'] = time();

require_once __DIR__ . '/../vrm/includes/vrm_api_security.php';
$token = vrm_csrf_token();

$before = 0;
$db = db_open();
$stmt = $db->prepare('SELECT COUNT(*) FROM vendor_risk_items WHERE id = :id AND assessment_id = :aid');
$stmt->execute([':id' => $itemId, ':aid' => $assessmentId]);
$before = (int) $stmt->fetchColumn();
db_close($db);

echo "Admin uid=$adminId item=$itemId assessment=$assessmentId before=$before csrf=" . substr($token, 0, 8) . "...\n";

$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = [
    'action' => 'delete',
    'id' => (string) $itemId,
    'csrf_token' => $token,
];

ob_start();
try {
    include __DIR__ . '/../vrm/api/risk_items_api.php';
} catch (Throwable $e) {
    ob_end_clean();
    echo "EXCEPTION: " . $e->getMessage() . "\n";
    exit(1);
}
$out = ob_get_clean();

echo "API output: $out\n";

$db = db_open();
$stmt = $db->prepare('SELECT COUNT(*) FROM vendor_risk_items WHERE id = :id AND assessment_id = :aid');
$stmt->execute([':id' => $itemId, ':aid' => $assessmentId]);
$after = (int) $stmt->fetchColumn();
db_close($db);

echo "after=$after\n";
$ok = $after === 0 && str_contains($out, '"success":true');
exit($ok ? 0 : 1);
