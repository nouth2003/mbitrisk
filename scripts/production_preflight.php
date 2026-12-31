<?php

/**
 * Phase 7 production preflight (read-only).
 *
 * Verifies schema objects, data integrity, Team 31/Center 23 decisions,
 * retention classes, deletion-job health, and backup/binlog warnings.
 *
 * Usage:
 *   docker exec mbrisk-web php /var/www/simplerisk/scripts/production_preflight.php
 *   docker exec mbrisk-web php /var/www/simplerisk/scripts/production_preflight.php --json
 *
 * Exit codes: 0 PASS, 1 PASS WITH WARNINGS, 2 FAIL.
 */

declare(strict_types=1);

$root = realpath(__DIR__ . '/..');
if ($root === false) {
    fwrite(STDERR, "Cannot resolve project root\n");
    exit(2);
}
chdir($root);
$_SERVER['DOCUMENT_ROOT'] = $root;

require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/risk_delete_integrity.php';
require_once $root . '/includes/risk_delete_monitor.php';

if (DB_DATABASE !== 'mbriskdata') {
    fwrite(STDERR, "Production preflight must run against mbriskdata.\n");
    exit(2);
}

$json = in_array('--json', $argv ?? [], true);
$db = db_open();
$checks = [];

$add = static function (string $name, string $status, string $detail = '') use (&$checks): void {
    $checks[] = ['name' => $name, 'status' => $status, 'detail' => $detail];
};

$tableExists = static function (PDO $db, string $table): bool {
    $stmt = $db->prepare('SHOW TABLES LIKE :t');
    $stmt->execute([':t' => $table]);
    return (bool) $stmt->fetchColumn();
};
$columnExists = static function (PDO $db, string $table, string $column): bool {
    $stmt = $db->prepare('SHOW COLUMNS FROM `' . $table . '` LIKE :c');
    $stmt->execute([':c' => $column]);
    return (bool) $stmt->fetch(PDO::FETCH_ASSOC);
};
$indexExists = static function (PDO $db, string $table, string $index): bool {
    $stmt = $db->prepare('SHOW INDEX FROM `' . $table . '` WHERE Key_name = :i');
    $stmt->execute([':i' => $index]);
    return (bool) $stmt->fetch(PDO::FETCH_ASSOC);
};
$triggerExists = static function (PDO $db, string $trigger): bool {
    $stmt = $db->prepare("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME=:t");
    $stmt->execute([':t' => $trigger]);
    return (int) $stmt->fetchColumn() > 0;
};
$fkExists = static function (PDO $db, string $table, string $fk): bool {
    $stmt = $db->prepare("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME=:t AND CONSTRAINT_NAME=:c AND CONSTRAINT_TYPE='FOREIGN KEY'");
    $stmt->execute([':t' => $table, ':c' => $fk]);
    return (int) $stmt->fetchColumn() > 0;
};

try {
    // Schema objects.
    $schema = [
        ['centers.unit_type', $columnExists($db, 'centers', 'unit_type')],
        ['centers.parent_center_id', $columnExists($db, 'centers', 'parent_center_id')],
        ['fk_centers_parent', $fkExists($db, 'centers', 'fk_centers_parent')],
        ['risk_deletion_jobs', $tableExists($db, 'risk_deletion_jobs')],
        ['audit_log.operation_id', $columnExists($db, 'audit_log', 'operation_id')],
        ['uk_audit_operation_risk', $indexExists($db, 'audit_log', 'uk_audit_operation_risk')],
        ['team_audit_log', $tableExists($db, 'team_audit_log')],
        ['risk_review_snapshot_archive', $tableExists($db, 'risk_review_snapshot_archive')],
        ['archive trigger', $triggerExists($db, 'trg_risks_archive_review_snapshots')],
        ['rbac_scope_audit', $tableExists($db, 'rbac_scope_audit')],
    ];
    foreach ($schema as [$name, $ok]) {
        $add('schema: ' . $name, $ok ? 'pass' : 'fail', $ok ? '' : 'missing');
    }

    // Core integrity.
    $risks = (int) $db->query('SELECT COUNT(*) FROM risks')->fetchColumn();
    $teams = (int) $db->query('SELECT COUNT(*) FROM team')->fetchColumn();
    $centers = (int) $db->query('SELECT COUNT(*) FROM centers')->fetchColumn();
    $roleScopes = (int) $db->query('SELECT COUNT(*) FROM role_scopes')->fetchColumn();
    $memberships = (int) $db->query('SELECT COUNT(*) FROM user_to_team')->fetchColumn();
    $add('data: Risks', $risks > 0 ? 'pass' : 'fail', (string) $risks);
    $add('data: Teams', $teams > 0 ? 'pass' : 'fail', (string) $teams);
    $add('data: Centers', $centers > 0 ? 'pass' : 'fail', (string) $centers);
    $add('data: role_scopes', $roleScopes > 0 ? 'pass' : 'fail', (string) $roleScopes);
    $add('data: user_to_team', $memberships > 0 ? 'pass' : 'fail', (string) $memberships);

    $mismatch = (int) $db->query('SELECT COUNT(*) FROM risks r JOIN team t ON t.value=r.team_id WHERE r.center_id<>t.center_id')->fetchColumn();
    $orphanTeam = (int) $db->query('SELECT COUNT(*) FROM risks r LEFT JOIN team t ON t.value=r.team_id WHERE r.team_id > 0 AND t.value IS NULL')->fetchColumn();
    $add('integrity: Risk/Team center mismatch', $mismatch === 0 ? 'pass' : 'fail', (string) $mismatch);
    $add('integrity: orphan Risk Team', $orphanTeam === 0 ? 'pass' : 'fail', (string) $orphanTeam);

    $dupKeys = (int) $db->query("SELECT COUNT(*) FROM (SELECT operation_id, risk_id FROM audit_log WHERE operation_id IS NOT NULL GROUP BY operation_id, risk_id HAVING COUNT(*) > 1) d")->fetchColumn();
    $add('integrity: duplicate operation audit keys', $dupKeys === 0 ? 'pass' : 'fail', (string) $dupKeys);

    // Team 31 acceptance state.
    $stmt = $db->prepare('SELECT name, center_id FROM team WHERE value=31 LIMIT 1');
    $stmt->execute();
    $team31 = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $t31Members = (int) $db->query('SELECT COUNT(*) FROM user_to_team WHERE team_id=31')->fetchColumn();
    $t31Scopes = (int) $db->query('SELECT COUNT(*) FROM role_scopes WHERE team_id=31')->fetchColumn();
    $t31Risks = (int) $db->query('SELECT COUNT(*) FROM risks WHERE team_id=31')->fetchColumn();
    $add('Team 31 exists', !empty($team31) ? 'pass' : 'fail', (string) ($team31['name'] ?? 'missing'));
    $add('Team 31 membership count', $t31Members === 12 ? 'pass' : 'warn', (string) $t31Members);
    $add('Team 31 role-scope count', $t31Scopes === 7 ? 'pass' : 'warn', (string) $t31Scopes);
    $add('Team 31 owns no Risks', $t31Risks === 0 ? 'pass' : 'fail', (string) $t31Risks);

    // Center 23 decision.
    $stmt = $db->prepare('SELECT unit_type, parent_center_id FROM centers WHERE id=23 LIMIT 1');
    $stmt->execute();
    $c23 = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $c23Ok = !empty($c23) && empty($c23['parent_center_id']) && !in_array((int) ($c23['parent_center_id'] ?? 0), [11, 12], true);
    $add('Center 23 remains unresolved', $c23Ok ? 'pass' : 'fail', 'parent=' . (string) ($c23['parent_center_id'] ?? 'null'));

    // Manifest.
    $manifestPath = $root . '/database/migrations/135_organization_hierarchy_mapping.json';
    $manifest = is_file($manifestPath) ? json_decode((string) file_get_contents($manifestPath), true) : null;
    $units = is_array($manifest) ? ($manifest['units'] ?? []) : [];
    $manifestOk = count($units) === 16;
    $mismatches = 0;
    foreach ($units as $unit) {
        $stmt = $db->prepare('SELECT name, prefix, unit_type, parent_center_id FROM centers WHERE id=:id LIMIT 1');
        $stmt->execute([':id' => (int) ($unit['id'] ?? 0)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row
            || (string) $row['name'] !== (string) ($unit['name'] ?? '')
            || (string) $row['prefix'] !== (string) ($unit['prefix'] ?? '')
            || (string) $row['unit_type'] !== (string) ($unit['unit_type'] ?? '')
            || (int) ($row['parent_center_id'] ?? 0) !== (int) ($unit['parent_center_id'] ?? 0)) {
            $mismatches++;
        }
    }
    $add('manifest: 16 units', $manifestOk ? 'pass' : 'fail', (string) count($units));
    $add('manifest: matches current centers', $mismatches === 0 ? 'pass' : 'fail', 'mismatches=' . $mismatches);

    // Retention classes and orphan counts.
    $policy = risk_delete_dependency_policy();
    $known = array_fill_keys(array_merge($policy['delete'], $policy['retain'], $policy['cascade']), true);
    $riskTables = risk_delete_all_risk_id_base_tables($db);
    $unclassified = array_values(array_diff($riskTables, array_keys($known)));
    $add('retention: all risk_id tables classified', $unclassified === [] ? 'pass' : 'fail', implode(',', $unclassified));

    $deleteOrphans = 0;
    foreach ($policy['delete'] as $table) {
        if (!$tableExists($db, $table)) {
            continue;
        }
        $deleteOrphans += (int) $db->query("SELECT COUNT(*) FROM `{$table}` x LEFT JOIN risks r ON r.id=x.risk_id WHERE r.id IS NULL")->fetchColumn();
    }
    $add('retention: delete-class orphans retained', 'warn', (string) $deleteOrphans);

    // Deletion job health.
    $health = risk_delete_job_health($db);
    $healthStatus = ($health['severity'] ?? 'unknown') === 'ok' ? 'pass' : (($health['severity'] ?? '') === 'warning' ? 'warn' : 'fail');
    $add('deletion jobs: health', $healthStatus, (string) ($health['severity'] ?? 'unknown') . ' pending=' . (int) ($health['pending_total'] ?? 0) . ' stale=' . (int) ($health['stale_processing'] ?? 0));

    // Backup/binlog warnings.
    $backupRows = $tableExists($db, 'backups') ? (int) $db->query('SELECT COUNT(*) FROM backups')->fetchColumn() : 0;
    $add('backup registry rows', $backupRows > 0 ? 'pass' : 'warn', (string) $backupRows);
    $logBin = (string) $db->query("SHOW VARIABLES LIKE 'log_bin'")->fetch(PDO::FETCH_ASSOC)['Value'] ?? 'OFF';
    $add('MySQL binlog', strtoupper($logBin) === 'ON' ? 'pass' : 'warn', $logBin);
} catch (Throwable $e) {
    $add('preflight execution', 'fail', $e->getMessage());
} finally {
    db_close($db);
}

$fails = array_filter($checks, static fn($c) => $c['status'] === 'fail');
$warns = array_filter($checks, static fn($c) => $c['status'] === 'warn');
$exit = $fails !== [] ? 2 : ($warns !== [] ? 1 : 0);

if ($json) {
    echo json_encode([
        'status' => $fails !== [] ? 'FAIL' : ($warns !== [] ? 'PASS_WITH_WARNINGS' : 'PASS'),
        'exit' => $exit,
        'checks' => $checks,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
} else {
    foreach ($checks as $check) {
        printf("[%s] %-46s %s\n", strtoupper($check['status']), $check['name'], $check['detail']);
    }
    printf("\nSummary: %d pass, %d warning, %d fail\n",
        count($checks) - count($warns) - count($fails),
        count($warns),
        count($fails)
    );
    echo "Status: " . ($fails !== [] ? 'FAIL' : ($warns !== [] ? 'PASS WITH WARNINGS' : 'PASS')) . "\n";
}

exit($exit);
