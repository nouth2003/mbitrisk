<?php
declare(strict_types=1);

/**
 * Idempotent Migration Runner for Migration 147 (M1-M4) — MBIT-CM-IMPLEMENTATION-R1.
 *
 * Usage:
 *   php scripts/migrate_147_cm_architecture.php --target-db=mbrisk_test123 [--dry-run] [--rollback]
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

echo "=== Migration 147 Runner ===\n";
echo "Target DB: {$actualDb}\n";
echo "Mode: " . ($rollback ? 'ROLLBACK' : 'APPLY') . ($dryRun ? ' (DRY-RUN)' : '') . "\n";

// Pre-flight check: verify zero duplicate active pairs in cm_control_measure_map
$dupActive = (int) $pdo->query(
    'SELECT COUNT(*) FROM (
        SELECT library_control_id, measure_id, COUNT(*) AS cnt
        FROM cm_control_measure_map
        WHERE effective_to IS NULL OR effective_to >= CURDATE()
        GROUP BY library_control_id, measure_id
        HAVING cnt > 1
     ) t'
)->fetchColumn();
echo "Pre-flight cm_control_measure_map duplicate active pairs: {$dupActive}\n";
if (!$rollback && $dupActive > 0) {
    fwrite(STDERR, "FAIL-CLOSED: Duplicate active pairs detected in cm_control_measure_map.\n");
    exit(1);
}

// Pre-flight check: verify zero ambiguous ce_control_library rows outside SC-* and ISO27001-*
$ambig = (int) $pdo->query(
    "SELECT COUNT(*) FROM ce_control_library
     WHERE control_id NOT LIKE 'SC-%' AND control_id NOT LIKE 'ISO27001-%'"
)->fetchColumn();
echo "Pre-flight ce_control_library ambiguous rows (neither SC-* nor ISO27001-*): {$ambig}\n";

$sqlFile = $rollback
    ? __DIR__ . '/../database/migrations/147_cm_architecture_correction_rollback.sql'
    : __DIR__ . '/../database/migrations/147_cm_architecture_correction.sql';

if (!is_file($sqlFile)) {
    fwrite(STDERR, "ERROR: SQL file not found: {$sqlFile}\n");
    exit(1);
}

$sql = (string) file_get_contents($sqlFile);
// Split statements safely on semicolon followed by newline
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
    foreach ($statements as $i => $stmt) {
        echo sprintf("  [%d] %s...\n", $i + 1, preg_replace('/\s+/', ' ', substr($stmt, 0, 100)));
    }
    echo "DRY-RUN COMPLETE (no DDL/DML executed).\n";
    exit(0);
}

foreach ($statements as $i => $stmt) {
    echo sprintf("Executing [%d/%d]...\n", $i + 1, count($statements));
    $pdo->exec($stmt);
}

// Post-flight verification
echo "\n=== Post-Flight Verification ===\n";
$hasEntity = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ce_control_library' AND COLUMN_NAME='control_entity_type'")->fetchColumn();
$hasOrigin = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='cm_measure_catalog' AND COLUMN_NAME='source_origin'")->fetchColumn();
$hasBridge = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='cm_measure_source_map'")->fetchColumn();
$hasStatus = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='cm_control_measure_map' AND COLUMN_NAME='membership_status'")->fetchColumn();
$hasUqPair = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='cm_control_measure_map' AND INDEX_NAME='uq_cmm_active_pair'")->fetchColumn();
$fkCount = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME IN ('ce_control_library','cm_measure_catalog','cm_control_measure_map','framework_controls','cm_legacy_control_registry','cm_control_families','cm_control_family_framework_map','cm_legacy_control_measure_map')")->fetchColumn();

echo "M1 ce_control_library.control_entity_type : {$hasEntity}\n";
echo "M2 cm_measure_catalog.source_origin       : {$hasOrigin}\n";
echo "M3 cm_measure_source_map table            : {$hasBridge}\n";
echo "M4 cm_control_measure_map.membership_status: {$hasStatus}\n";
echo "M4 uq_cmm_active_pair index               : {$hasUqPair}\n";
echo "Total CM/Control FK constraints           : {$fkCount}\n";

if (!$rollback) {
    $ecCounts = $pdo->query("SELECT control_entity_type, COUNT(*) AS cnt FROM ce_control_library GROUP BY control_entity_type ORDER BY control_entity_type")->fetchAll();
    foreach ($ecCounts as $r) {
        echo "  ce_control_library[{$r['control_entity_type']}] = {$r['cnt']}\n";
    }
    $mcCounts = $pdo->query("SELECT source_origin, lifecycle_status, COUNT(*) AS cnt FROM cm_measure_catalog GROUP BY source_origin, lifecycle_status")->fetchAll();
    foreach ($mcCounts as $r) {
        echo "  cm_measure_catalog[{$r['source_origin']}/{$r['lifecycle_status']}] = {$r['cnt']}\n";
    }
    $cmmCounts = $pdo->query("SELECT membership_status, COUNT(*) AS cnt FROM cm_control_measure_map GROUP BY membership_status")->fetchAll();
    foreach ($cmmCounts as $r) {
        echo "  cm_control_measure_map[{$r['membership_status']}] = {$r['cnt']}\n";
    }
}
echo "DONE.\n";
