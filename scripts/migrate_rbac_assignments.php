<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Migrate risk owners → rbac_assignments (COORDINATOR / TEAM scope).
 *
 * Usage:
 *   php scripts/migrate_rbac_assignments.php --dry-run
 *   php scripts/migrate_rbac_assignments.php
 *
 * Options:
 *   --dry-run     Log only; no INSERT
 *   --user-id=N   Limit to one owner user id
 *   --verbose     Per-row log
 */

declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

$root = realpath(__DIR__ . '/..');
if ($root === false) {
    fwrite(STDERR, "Cannot resolve code-mbrisk root.\n");
    exit(1);
}

require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';

$dry_run = in_array('--dry-run', $argv, true);
$verbose = in_array('--verbose', $argv, true);
$filter_user = null;
foreach ($argv as $arg) {
    if (strpos($arg, '--user-id=') === 0) {
        $filter_user = (int) substr($arg, 10);
    }
}

if (!table_exists('rbac_assignments')) {
    fwrite(STDERR, "Table rbac_assignments does not exist. Run DB migrations first.\n");
    exit(1);
}

$role = 'COORDINATOR';
$scope_type = 'TEAM';

$db = db_open();

// Distinct owner + team (+ center) from active risks
$sql = "
    SELECT
        r.owner AS user_id,
        r.team_id,
        r.center_id,
        COUNT(*) AS risk_count
    FROM risks r
    WHERE r.owner IS NOT NULL AND r.owner > 0
      AND r.team_id IS NOT NULL AND r.team_id > 0
";
$params = [];
if ($filter_user !== null && $filter_user > 0) {
    $sql .= ' AND r.owner = :filter_user';
    $params[':filter_user'] = $filter_user;
}
$sql .= ' GROUP BY r.owner, r.team_id, r.center_id ORDER BY r.owner, r.team_id';

$stmt = $db->prepare($sql);
$stmt->execute($params);
$groups = $stmt->fetchAll(PDO::FETCH_ASSOC);

$check_stmt = $db->prepare("
    SELECT id FROM rbac_assignments
    WHERE user_id = :user_id
      AND role = :role
      AND scope_type = :scope_type
      AND team_id = :team_id
    LIMIT 1
");

$insert_stmt = $db->prepare("
    INSERT INTO rbac_assignments (user_id, role, scope_type, center_id, team_id, created_by)
    VALUES (:user_id, :role, :scope_type, :center_id, :team_id, NULL)
");

$users_touched = [];
$assignments_created = 0;
$risks_affected = 0;
$skipped_existing = 0;
$skipped_invalid = 0;
$log = [];

foreach ($groups as $g) {
    $user_id = (int) ($g['user_id'] ?? 0);
    $team_id = (int) ($g['team_id'] ?? 0);
    $center_id = isset($g['center_id']) && $g['center_id'] !== '' ? (int) $g['center_id'] : null;
    $risk_count = (int) ($g['risk_count'] ?? 0);

    if ($user_id <= 0 || $team_id <= 0) {
        $skipped_invalid++;
        continue;
    }

    // Resolve center from team if missing on risk
    if ($center_id === null || $center_id <= 0) {
        $tq = $db->prepare('SELECT center_id FROM team WHERE `value` = :tid LIMIT 1');
        $tq->execute([':tid' => $team_id]);
        $crow = $tq->fetch(PDO::FETCH_ASSOC);
        $center_id = $crow && !empty($crow['center_id']) ? (int) $crow['center_id'] : null;
    }

    $check_stmt->execute([
        ':user_id' => $user_id,
        ':role' => $role,
        ':scope_type' => $scope_type,
        ':team_id' => $team_id,
    ]);
    if ($check_stmt->fetch()) {
        $skipped_existing++;
        if ($verbose) {
            $log[] = "SKIP existing user={$user_id} team={$team_id}";
        }
        continue;
    }

    $users_touched[$user_id] = true;
    $risks_affected += $risk_count;

    $entry = [
        'user_id' => $user_id,
        'role' => $role,
        'scope_type' => $scope_type,
        'center_id' => $center_id,
        'team_id' => $team_id,
        'risk_count' => $risk_count,
    ];

    if ($dry_run) {
        $log[] = 'DRY-RUN would insert: ' . json_encode($entry);
        $assignments_created++;
        continue;
    }

    try {
        $insert_stmt->execute([
            ':user_id' => $user_id,
            ':role' => $role,
            ':scope_type' => $scope_type,
            ':center_id' => $center_id,
            ':team_id' => $team_id,
        ]);
        $assignments_created++;
        $log[] = 'INSERT ' . json_encode($entry);
        if (function_exists('clear_rbac_cache_for_user')) {
            clear_rbac_cache_for_user($user_id);
        }
    } catch (PDOException $e) {
        $log[] = "ERROR user={$user_id} team={$team_id}: " . $e->getMessage();
    }
}

db_close($db);

$report = [
    'dry_run' => $dry_run,
    'role' => $role,
    'scope_type' => $scope_type,
    'users_assigned' => count($users_touched),
    'assignments_created' => $assignments_created,
    'risks_affected' => $risks_affected,
    'skipped_existing' => $skipped_existing,
    'skipped_invalid' => $skipped_invalid,
];

echo "=== migrate_rbac_assignments ===\n";
echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";

if ($verbose && !empty($log)) {
    echo "\n--- log ---\n";
    echo implode("\n", $log) . "\n";
}

echo $dry_run
    ? "\nDry-run complete. Re-run without --dry-run to apply.\n"
    : "\nMigration complete.\n";

exit(0);
