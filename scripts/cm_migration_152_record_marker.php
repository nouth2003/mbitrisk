<?php
declare(strict_types=1);

/**
 * Authoritative Migration 152 Verification & Marker CLI Runner (AUD-R1-03 — Option B).
 *
 * Strictly CLI-only. Verifies full Migration 152 schema before recording
 * `settings.cm_migration_152_version = '152'` with audit trail.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    if (!headers_sent()) {
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
    }
    exit("Forbidden.\n");
}

require_once realpath(__DIR__ . '/../includes/functions.php');
require_once realpath(__DIR__ . '/../includes/cm/CmCatalogService.php');
require_once realpath(__DIR__ . '/../includes/cm/CmImportV2MigrationMarkerService.php');

use Cm\CmImportV2MigrationMarkerService;

$opts = getopt('', ['confirm-database:', 'actor-id:']);
$confirmDb = trim((string) ($opts['confirm-database'] ?? ''));
$actorId = (int) ($opts['actor-id'] ?? 0);

if ($confirmDb === '' || $actorId <= 0) {
    fwrite(STDERR, "Usage: php scripts/cm_migration_152_record_marker.php --confirm-database=<db_name> --actor-id=<admin_uid>\n");
    exit(2);
}

$db = db_open();
try {
    $res = CmImportV2MigrationMarkerService::recordVerifiedMarker($db, $confirmDb, $actorId);
    echo json_encode($res, JSON_UNESCAPED_UNICODE) . "\n";
} catch (\Throwable $e) {
    fwrite(STDERR, json_encode(['ok' => false, 'error' => $e->getMessage()]) . "\n");
    exit(1);
} finally {
    db_close($db);
}
