#!/usr/bin/env php
<?php

/**
 * Apply migration 126 — Project / Application Security Foundation (Phase 1).
 *
 * - Adds projects.center_id, projects.team_id, projects.lifecycle_stage
 * - Creates project_security_assessments (project-bound assessment entity)
 * - Adds project.* / project.assessment.* RBAC permissions + "Project Security" group
 * - Records deterministic scope backfill evidence (report table)
 *
 * Usage: php scripts/apply_migration_126.php [--dry-run]
 * Inside Docker: docker exec mbrisk-web php /var/www/simplerisk/scripts/apply_migration_126.php
 */

declare(strict_types=1);

$root = realpath(__DIR__ . '/..');
if ($root === false) {
    fwrite(STDERR, "Cannot resolve project root\n");
    exit(1);
}

chdir($root);
$_SERVER['DOCUMENT_ROOT'] = $root;

require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';

$dryRun = in_array('--dry-run', $argv ?? [], true);
$sqlFile = $root . '/database/migrations/126_project_security_foundation.sql';

if (!is_readable($sqlFile)) {
    fwrite(STDERR, "Missing migration file: {$sqlFile}\n");
    exit(1);
}

$db = db_open();

// ---------------------------------------------------------------------------
// Guard: already applied when the canonical markers are present.
// ---------------------------------------------------------------------------
$hasCenter = function_exists('field_exists_in_table') && field_exists_in_table('center_id', 'projects');
$hasLifecycle = function_exists('field_exists_in_table') && field_exists_in_table('lifecycle_stage', 'projects');
$tableExists = function_exists('table_exists') && table_exists('project_security_assessments');
$permExists = false;
try {
    $stmt = $db->query("SELECT COUNT(*) FROM permissions WHERE `key` = 'project.view'");
    $permExists = ((int) $stmt->fetchColumn()) > 0;
} catch (Throwable $e) {
    $permExists = false;
}

if ($hasCenter && $hasLifecycle && $tableExists && $permExists) {
    echo "Migration 126: already applied (scope columns + assessments + permissions present)\n";
    db_close($db);
    exit(0);
}

if ($dryRun) {
    echo "Migration 126 dry-run: would add projects.center_id/team_id/lifecycle_stage, "
        . "project_security_assessments, project.* permissions, Project Security group, backfill report\n";
    db_close($db);
    exit(0);
}

// ---------------------------------------------------------------------------
// 1. ALTER projects (guarded, idempotent).
// ---------------------------------------------------------------------------
try {
    $db->exec('SET FOREIGN_KEY_CHECKS=0');

    if (!$hasCenter) {
        $db->exec("ALTER TABLE `projects` ADD `center_id` INT(11) DEFAULT NULL AFTER `status`");
        echo "Added projects.center_id\n";
    }
    if (!function_exists('field_exists_in_table') || !field_exists_in_table('team_id', 'projects')) {
        $db->exec("ALTER TABLE `projects` ADD `team_id` INT(11) DEFAULT NULL AFTER `center_id`");
        echo "Added projects.team_id\n";
    }
    if (!$hasLifecycle) {
        $db->exec("ALTER TABLE `projects` ADD `lifecycle_stage` ENUM('draft','active','completed','closed') NOT NULL DEFAULT 'draft' AFTER `team_id`");
        echo "Added projects.lifecycle_stage\n";
    }

    // Indexes (idempotent).
    foreach ([
        'idx_projects_center_id' => "CREATE INDEX `idx_projects_center_id` ON `projects` (`center_id`)",
        'idx_projects_team_id' => "CREATE INDEX `idx_projects_team_id` ON `projects` (`team_id`)",
        'idx_projects_lifecycle_stage' => "CREATE INDEX `idx_projects_lifecycle_stage` ON `projects` (`lifecycle_stage`)",
    ] as $indexName => $ddl) {
        if (!function_exists('index_exists_on_table') || !index_exists_on_table($indexName, 'projects')) {
            $db->exec($ddl);
            echo "Added index {$indexName}\n";
        }
    }

    // -----------------------------------------------------------------------
    // 2. Deterministic scope backfill (projects table; empty in production).
    //    Resolution: business_owner -> unique TEAM scope -> team.center_id.
    //    Ambiguous/unknown -> NULL + report row (no arbitrary fallback).
    // -----------------------------------------------------------------------
    $rows = $db->query("SELECT value, business_owner, team_id, center_id FROM projects")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $project) {
        $projectId = (int) $project['value'];
        $teamId = (int) ($project['team_id'] ?? 0);
        $centerId = (int) ($project['center_id'] ?? 0);
        if ($teamId > 0 && $centerId > 0) {
            continue;
        }
        $ownerId = (int) ($project['business_owner'] ?? 0);
        $method = 'none';
        $note = 'no business_owner';
        $resolvedTeam = null;
        $resolvedCenter = null;
        if ($ownerId > 0) {
            $stmt = $db->prepare(
                "SELECT rs.team_id FROM role_scopes rs WHERE rs.user_id = :uid AND rs.scope_type = 'TEAM' AND rs.team_id IS NOT NULL"
            );
            $stmt->execute([':uid' => $ownerId]);
            $ownerTeams = array_values(array_unique(array_filter(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN, 0)))));
            if (count($ownerTeams) === 1) {
                $resolvedTeam = $ownerTeams[0];
                $stmt = $db->prepare("SELECT center_id FROM team WHERE value = :tid");
                $stmt->execute([':tid' => $resolvedTeam]);
                $resolvedCenter = (int) $stmt->fetchColumn();
                $method = 'business_owner_team';
                $note = '';
            } elseif (count($ownerTeams) > 1) {
                $method = 'ambiguous';
                $note = 'business_owner belongs to ' . count($ownerTeams) . ' teams; left unassigned';
            } else {
                $method = 'unknown';
                $note = 'business_owner has no TEAM scope';
            }
        }
        $db->prepare(
            "INSERT INTO project_scope_backfill_report_126 (project_id, old_state, resolved_team_id, resolved_center_id, resolution_method, note)
             VALUES (:pid, :old, :tid, :cid, :method, :note)
             ON DUPLICATE KEY UPDATE resolved_team_id = VALUES(resolved_team_id), resolved_center_id = VALUES(resolved_center_id),
                                     resolution_method = VALUES(resolution_method), note = VALUES(note)"
        )->execute([
            ':pid' => $projectId,
            ':old' => json_encode(['team_id' => $teamId, 'center_id' => $centerId, 'business_owner' => $ownerId]),
            ':tid' => $resolvedTeam,
            ':cid' => $resolvedCenter,
            ':method' => $method,
            ':note' => $note,
        ]);
        if ($resolvedTeam !== null && $resolvedCenter !== null) {
            $db->prepare("UPDATE projects SET team_id = :tid, center_id = :cid WHERE value = :pid")
                ->execute([':tid' => $resolvedTeam, ':cid' => $resolvedCenter, ':pid' => $projectId]);
            echo "Backfilled project {$projectId} -> team {$resolvedTeam} / center {$resolvedCenter}\n";
        } elseif ($method !== 'none') {
            echo "Project {$projectId}: {$method} — left NULL (" . ($note ?: 'no unambiguous scope') . ")\n";
        }
    }

    // -----------------------------------------------------------------------
    // 3. Apply the DDL/data migration file (tables, permissions, grants).
    // -----------------------------------------------------------------------
    $sql = file_get_contents($sqlFile);
    $db->exec($sql);
    $db->exec('SET FOREIGN_KEY_CHECKS=1');
    echo "Migration 126 applied: project scope columns, lifecycle_stage, project_security_assessments, project.* permissions, Project Security group\n";
} catch (Throwable $e) {
    try {
        $db->exec('SET FOREIGN_KEY_CHECKS=1');
    } catch (Throwable $ignore) {
    }
    fwrite(STDERR, 'Migration 126 failed: ' . $e->getMessage() . "\n");
    db_close($db);
    exit(1);
}

db_close($db);
exit(0);