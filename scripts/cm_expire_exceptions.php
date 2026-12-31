<?php
declare(strict_types=1);

/**
 * GOV-CM-10 (BLK-03B Option A): Scheduled CLI Cron to auto-revert expired Approved Exceptions.
 *
 * Usage:
 *   php scripts/cm_expire_exceptions.php --dry-run
 *   php scripts/cm_expire_exceptions.php --execute [--today=YYYY-MM-DD]
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

if (!defined('IN_SIMPLERISK')) {
    define('IN_SIMPLERISK', true);
}

$execute = in_array('--execute', $argv, true);
$todayYmd = date('Y-m-d');
foreach ($argv as $arg) {
    if (strpos($arg, '--today=') === 0) {
        $todayYmd = trim(substr($arg, 8));
    }
}

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/cm/CmAuditService.php';
require_once __DIR__ . '/../includes/cm/CmOceEngine.php';

use Cm\CmOceEngine;

$db = db_open();
$dbName = (string) $db->query('SELECT DATABASE()')->fetchColumn();

if (!$execute) {
    $stmt = $db->prepare(
        'SELECT COUNT(*) FROM cm_implementation_measures
         WHERE exception_id IS NOT NULL AND exception_expires_at IS NOT NULL AND exception_expires_at < :today'
    );
    $stmt->execute([':today' => $todayYmd]);
    $cnt = (int) $stmt->fetchColumn();
    echo "[DRY-RUN] DB={$dbName} today={$todayYmd} expired_exceptions={$cnt}\n";
    db_close($db);
    exit(0);
}

$expiredCount = CmOceEngine::expireElapsedExceptions($db, $todayYmd);
echo "[EXECUTED] DB={$dbName} today={$todayYmd} auto_reverted_exceptions={$expiredCount}\n";
db_close($db);
exit(0);
