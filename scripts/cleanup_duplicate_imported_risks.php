#!/usr/bin/env php
<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * Cleanup duplicate risks created by non-idempotent re-imports.
 *
 * Strategy:
 *  1) Group by external_id (preferred) — keep lowest id, delete rest
 *  2) Optionally also group by reference_id when external_id empty
 *  3) Optionally group by subject+team when --by-subject
 *
 * Usage:
 *   php scripts/cleanup_duplicate_imported_risks.php --dry-run
 *   php scripts/cleanup_duplicate_imported_risks.php --apply
 *   php scripts/cleanup_duplicate_imported_risks.php --apply --by-subject
 *   php scripts/cleanup_duplicate_imported_risks.php --apply --limit=50
 */

if (php_sapi_name() !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

$root = dirname(__DIR__);
chdir($root);

require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';

$dry_run = !in_array('--apply', $argv, true);
$by_subject = in_array('--by-subject', $argv, true);
$limit = 0;
foreach ($argv as $arg) {
    if (strpos($arg, '--limit=') === 0) {
        $limit = max(0, (int) substr($arg, strlen('--limit=')));
    }
}

echo $dry_run
    ? "=== Duplicate risk cleanup (DRY-RUN) ===\n"
    : "=== Duplicate risk cleanup (APPLY) ===\n";

if (!function_exists('field_exists_in_table') || !field_exists_in_table('external_id', 'risks')) {
    fwrite(STDERR, "risks.external_id column missing — cannot group by external_id.\n");
    exit(1);
}

$db = db_open();

/**
 * @return array<int, array{key:string, ids:array<int,int>}>
 */
function load_duplicate_groups(PDO $db, string $mode, int $limit): array
{
    if ($mode === 'external_id') {
        $sql = "
            SELECT external_id AS grp_key, GROUP_CONCAT(id ORDER BY id ASC) AS ids, COUNT(*) AS cnt
            FROM risks
            WHERE external_id IS NOT NULL AND TRIM(external_id) <> ''
            GROUP BY external_id
            HAVING cnt > 1
            ORDER BY cnt DESC
        ";
    } elseif ($mode === 'reference_id') {
        $sql = "
            SELECT reference_id AS grp_key, GROUP_CONCAT(id ORDER BY id ASC) AS ids, COUNT(*) AS cnt
            FROM risks
            WHERE (external_id IS NULL OR TRIM(external_id) = '')
              AND reference_id IS NOT NULL AND TRIM(reference_id) <> ''
            GROUP BY reference_id
            HAVING cnt > 1
            ORDER BY cnt DESC
        ";
    } else {
        $sql = "
            SELECT CONCAT(IFNULL(subject,''), '||', IFNULL(team_id,0)) AS grp_key,
                   GROUP_CONCAT(id ORDER BY id ASC) AS ids,
                   COUNT(*) AS cnt
            FROM risks
            WHERE (external_id IS NULL OR TRIM(external_id) = '')
              AND status NOT IN ('Closed', 'Rejected')
            GROUP BY subject, team_id
            HAVING cnt > 1
            ORDER BY cnt DESC
        ";
    }
    if ($limit > 0) {
        $sql .= ' LIMIT ' . (int) $limit;
    }

    $rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $groups = [];
    foreach ($rows as $row) {
        $ids = array_values(array_filter(array_map('intval', explode(',', (string) $row['ids']))));
        if (count($ids) < 2) {
            continue;
        }
        $groups[] = [
            'key' => (string) $row['grp_key'],
            'ids' => $ids,
        ];
    }

    return $groups;
}

/**
 * Soft-delete / hard-delete a risk duplicate safely.
 * Prefers delete_risk() when available; otherwise marks Closed + notes.
 */
function delete_duplicate_risk(int $risk_id, int $keep_id, bool $dry_run): bool
{
    if ($risk_id <= 0 || $risk_id === $keep_id) {
        return false;
    }

    $note = "Duplicate of risk_id={$keep_id}; removed by cleanup_duplicate_imported_risks.php on " . date('c');
    echo ($dry_run ? '[dry-run] ' : '') . "DELETE duplicate risk_id={$risk_id} (keep={$keep_id})\n";

    if ($dry_run) {
        return true;
    }

    if (function_exists('delete_risk')) {
        // Some SimpleRisk builds require a close reason / user — try soft close first.
        try {
            delete_risk($risk_id);
            return true;
        } catch (Throwable $e) {
            error_log('delete_risk failed for ' . $risk_id . ': ' . $e->getMessage());
        }
    }

    $db = db_open();
    try {
        $stmt = $db->prepare(
            "UPDATE risks
             SET status = 'Closed',
                 notes = CONCAT(IFNULL(notes,''), '\n', :note)
             WHERE id = :id"
        );
        $stmt->bindValue(':note', $note, PDO::PARAM_STR);
        $stmt->bindValue(':id', $risk_id, PDO::PARAM_INT);
        $ok = $stmt->execute();
    } catch (Throwable $e) {
        error_log('close duplicate failed: ' . $e->getMessage());
        $ok = false;
    }
    db_close($db);

    return (bool) $ok;
}

$modes = ['external_id', 'reference_id'];
if ($by_subject) {
    $modes[] = 'subject_team';
}

$total_groups = 0;
$total_deleted = 0;

foreach ($modes as $mode) {
    echo "\n-- Mode: {$mode} --\n";
    $groups = load_duplicate_groups($db, $mode, $limit);
    foreach ($groups as $group) {
        $total_groups++;
        $keep = $group['ids'][0];
        $dupes = array_slice($group['ids'], 1);
        echo "group={$group['key']} keep={$keep} dupes=" . implode(',', $dupes) . "\n";
        foreach ($dupes as $dupe_id) {
            if (delete_duplicate_risk($dupe_id, $keep, $dry_run)) {
                $total_deleted++;
            }
        }
    }
}

db_close($db);

echo "\nGroups: {$total_groups}\n";
echo ($dry_run ? 'Would remove' : 'Removed') . ": {$total_deleted}\n";
echo $dry_run ? "Re-run with --apply to execute.\n" : "Done.\n";
exit(0);
