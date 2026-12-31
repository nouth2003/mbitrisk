<?php
declare(strict_types=1);

/**
 * Idempotent Migration Runner for Migration 148 (CASE-01-IMPLEMENTATION-01).
 *
 * Usage:
 *   php scripts/migrate_148_case01.php --target-db=mbrisk_test123 [--dry-run] [--rollback]
 */

require_once __DIR__ . '/../includes/config.php';

$opts = getopt('', ['target-db:', 'dry-run', 'rollback']);
$expectedDb = trim((string) ($opts['target-db'] ?? ''));
$dryRun = array_key_exists('dry-run', $opts);
$rollback = array_key_exists('rollback', $opts);

if ($expectedDb === '') {
    fwrite(STDERR, "ERROR: --target-db=<db_name> is required.\n");
    exit(2);
}

$dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', DB_HOSTNAME, DB_PORT, $expectedDb);
$pdo = new PDO($dsn, DB_USERNAME, DB_PASSWORD, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

$actualDb = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
if ($actualDb !== $expectedDb) {
    fwrite(STDERR, "FAIL-CLOSED: Connected DB ({$actualDb}) !== expected ({$expectedDb}).\n");
    exit(1);
}

echo "=== Migration 148 Runner (CASE-01) ===\n";
echo "Target DB: {$actualDb}\n";
echo "Mode: " . ($rollback ? 'ROLLBACK' : 'APPLY') . ($dryRun ? ' (DRY-RUN)' : '') . "\n";

$hasEntityCol = (int) $pdo->query(
    "SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ce_control_library' AND COLUMN_NAME = 'control_entity_type'"
)->fetchColumn();
if ($hasEntityCol !== 1) {
    fwrite(STDERR, "FAIL-CLOSED: Migration 147 (control_entity_type) must be applied before Migration 148.\n");
    exit(1);
}

$activeEntFamBefore = (int) $pdo->query(
    "SELECT COUNT(*) FROM cm_control_family_map cfm
     INNER JOIN ce_control_library cl ON cl.id = cfm.enterprise_control_id
     WHERE cl.control_entity_type = 'ENTERPRISE_CONTROL' AND cfm.membership_status = 'ACTIVE'"
)->fetchColumn();
echo "Pre-flight ACTIVE ENTERPRISE_CONTROL rows in cm_control_family_map: {$activeEntFamBefore}\n";

$sqlFile = $rollback
    ? __DIR__ . '/../database/migrations/148_case01_entity_separation_and_archive_rollback.sql'
    : __DIR__ . '/../database/migrations/148_case01_entity_separation_and_archive.sql';

$sql = (string) file_get_contents($sqlFile);
$statements = array_values(array_filter(
    array_map('trim', preg_split('/;\s*(?:\r?\n|$)/', $sql) ?: []),
    static function (string $s): bool {
        $lines = array_filter(
            array_map('trim', explode("\n", $s)),
            static fn(string $l): bool => $l !== '' && !str_starts_with($l, '--')
        );
        return $lines !== [];
    }
));

echo "Statements parsed: " . count($statements) . "\n";
if ($dryRun) {
    echo "DRY-RUN COMPLETE (no DDL/DML executed).\n";
    exit(0);
}

foreach ($statements as $i => $stmt) {
    echo sprintf("Executing [%d/%d]...\n", $i + 1, count($statements));
    $pdo->exec($stmt);
}

$activeEntFamAfter = (int) $pdo->query(
    "SELECT COUNT(*) FROM cm_control_family_map cfm
     INNER JOIN ce_control_library cl ON cl.id = cfm.enterprise_control_id
     WHERE cl.control_entity_type = 'ENTERPRISE_CONTROL' AND cfm.membership_status = 'ACTIVE'"
)->fetchColumn();
$hasHistCol = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ce_control_library' AND COLUMN_NAME='is_historical'")->fetchColumn();
$hasArcTbl = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='cm_control_family_enterprise_archive'")->fetchColumn();
$hasMnTbl = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='cm_enterprise_security_control_map'")->fetchColumn();

echo "\n=== Post-Flight Verification ===\n";
echo "ACTIVE ENTERPRISE_CONTROL in cm_control_family_map : {$activeEntFamAfter}\n";
echo "ce_control_library.is_historical column            : {$hasHistCol}\n";
echo "cm_control_family_enterprise_archive table         : {$hasArcTbl}\n";
echo "cm_enterprise_security_control_map table           : {$hasMnTbl}\n";
if (!$rollback && $hasHistCol === 1) {
    $histCnt = (int) $pdo->query('SELECT COUNT(*) FROM ce_control_library WHERE is_historical = 1')->fetchColumn();
    $arcCnt = (int) $pdo->query('SELECT COUNT(*) FROM cm_control_family_enterprise_archive')->fetchColumn();
    echo "Historical Security Controls marked (is_historical=1): {$histCnt}\n";
    echo "Archived Enterprise Family memberships snapshotted   : {$arcCnt}\n";
}
echo "DONE.\n";
