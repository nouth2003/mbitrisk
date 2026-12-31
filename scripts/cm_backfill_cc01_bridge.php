<?php
declare(strict_types=1);

/**
 * GOV-CM-05 / GOV-DEC-02: Controlled CC-01 Bridge Backfill Script.
 * Creates/reuses a 1:1 framework_controls (control_origin = 'cm_bridge') row
 * for any cm_control_implementations row where framework_control_id IS NULL.
 *
 * Usage:
 *   php scripts/cm_backfill_cc01_bridge.php --dry-run   (default, read-only)
 *   php scripts/cm_backfill_cc01_bridge.php --execute   (applies inside transactions + cm_audit_log)
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

if (!defined('IN_SIMPLERISK')) {
    define('IN_SIMPLERISK', true);
}

$execute = in_array('--execute', $argv, true);
$actorUserId = 0;
foreach ($argv as $arg) {
    if (strpos($arg, '--actor=') === 0) {
        $actorUserId = (int) substr($arg, 8);
    }
}

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/cm/CmAuditService.php';
require_once __DIR__ . '/../includes/cm/CmImplementationService.php';

use Cm\CmAuditService;
use Cm\CmImplementationService;

$db = db_open();
$dbName = (string) $db->query('SELECT DATABASE()')->fetchColumn();
echo "=== GOV-CM-05 CC-01 BRIDGE BACKFILL ===\n";
echo "Database: {$dbName}\n";
echo 'Mode: ' . ($execute ? 'EXECUTE' : 'DRY-RUN (read-only)') . "\n";

$missing = $db->query(
    'SELECT ci.id, ci.library_control_id, ci.scope_type, ci.scope_id, ci.primary_team_id, ci.row_version,
            cl.control_id AS control_code, cl.title AS control_title
     FROM cm_control_implementations ci
     INNER JOIN ce_control_library cl ON cl.id = ci.library_control_id
     WHERE ci.framework_control_id IS NULL
     ORDER BY ci.id ASC'
)->fetchAll(PDO::FETCH_ASSOC);

echo 'Missing CC-01 bridge rows found: ' . count($missing) . "\n";

if ($missing === []) {
    echo "Nothing to backfill (idempotent).\n";
    db_close($db);
    exit(0);
}

foreach ($missing as $row) {
    $implId = (int) $row['id'];
    $libId = (int) $row['library_control_id'];
    $code = (string) $row['control_code'];
    $title = (string) $row['control_title'];

    if (!$execute) {
        echo "[DRY-RUN] Would backfill impl #{$implId} (library_control_id={$libId}, code={$code}, title={$title})\n";
        continue;
    }

    $opId = CmAuditService::uuidV4();
    $db->beginTransaction();
    try {
        $fwId = CmImplementationService::ensureFrameworkControlBridge($db, $libId, $actorUserId, $opId);
        $upd = $db->prepare(
            'UPDATE cm_control_implementations
             SET framework_control_id = :fwid, row_version = row_version + 1
             WHERE id = :id AND framework_control_id IS NULL'
        );
        $upd->execute([':fwid' => $fwId, ':id' => $implId]);
        if ($upd->rowCount() > 0) {
            CmAuditService::record($db, 'IMPLEMENTATION', $implId, 'CC01_BRIDGE_BACKFILL', $actorUserId, [
                'framework_control_id' => null,
                'row_version' => (int) $row['row_version'],
            ], [
                'framework_control_id' => $fwId,
                'row_version' => (int) $row['row_version'] + 1,
                'control_code' => $code,
            ], $opId, (string) $row['scope_type'], (int) $row['scope_id']);
        }
        $db->commit();
        echo "[EXECUTED] Backfilled impl #{$implId} -> framework_control_id={$fwId} (op={$opId})\n";
    } catch (\Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        fwrite(STDERR, "[ERROR] Failed impl #{$implId}: " . $e->getMessage() . "\n");
        db_close($db);
        exit(1);
    }
}

$remaining = (int) $db->query('SELECT COUNT(*) FROM cm_control_implementations WHERE framework_control_id IS NULL')->fetchColumn();
echo "Remaining NULL framework_control_id rows: {$remaining}\n";
db_close($db);
exit($execute && $remaining > 0 ? 1 : 0);
