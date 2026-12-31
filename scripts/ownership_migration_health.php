<?php

/**
 * Post-migration ownership data health report (Phase 8).
 *
 * Usage: php code-mbrisk/scripts/ownership_migration_health.php
 */

declare(strict_types=1);

require_once realpath(__DIR__ . '/../includes/config.php');
require_once realpath(__DIR__ . '/../includes/functions.php');
require_once realpath(__DIR__ . '/../includes/ce_ownership.php');

$db = db_open();

$report = [
    'columns_ready' => ownership_lifecycle_columns_ready(),
    'team_lifecycle_ready' => ownership_team_lifecycle_ready(),
    'total_risks' => 0,
    'mitigations_total' => 0,
    'missing_current_owner' => 0,
    'missing_target_owner_with_planned' => 0,
    'same_current_target_owner' => 0,
    'unmapped_legacy_owner' => 0,
];

$report['total_risks'] = (int) $db->query('SELECT COUNT(*) FROM risks')->fetchColumn();
$report['mitigations_total'] = (int) $db->query('SELECT COUNT(*) FROM mitigations')->fetchColumn();

if ($report['columns_ready']) {
    $report['missing_current_owner'] = (int) $db->query(
        'SELECT COUNT(*) FROM mitigations WHERE current_mitigation_owner IS NULL OR current_mitigation_owner = 0'
    )->fetchColumn();

    $report['unmapped_legacy_owner'] = (int) $db->query(
        'SELECT COUNT(*) FROM mitigations
         WHERE mitigation_owner > 0
           AND (current_mitigation_owner IS NULL OR current_mitigation_owner = 0)'
    )->fetchColumn();

    $report['same_current_target_owner'] = (int) $db->query(
        'SELECT COUNT(*) FROM mitigations
         WHERE current_mitigation_owner > 0
           AND target_mitigation_owner > 0
           AND current_mitigation_owner = target_mitigation_owner'
    )->fetchColumn();

    if (table_exists('risk_control_effectiveness')) {
        $report['missing_target_owner_with_planned'] = (int) $db->query(
            "SELECT COUNT(DISTINCT m.id) FROM mitigations m
             INNER JOIN risk_control_effectiveness rce ON rce.risk_id = m.risk_id AND rce.status = 'planned'
             WHERE m.target_mitigation_owner IS NULL OR m.target_mitigation_owner = 0"
        )->fetchColumn();
    }
}

db_close($db);

echo json_encode($report, JSON_PRETTY_PRINT) . PHP_EOL;
