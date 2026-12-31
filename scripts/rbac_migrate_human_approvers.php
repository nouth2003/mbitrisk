#!/usr/bin/env php
<?php

/**
 * Migrate L1/L2 approval workflow from service accounts to named human users.
 *
 * Usage:
 *   php scripts/rbac_migrate_human_approvers.php --dry-run
 *   php scripts/rbac_migrate_human_approvers.php --apply
 *   php scripts/rbac_migrate_human_approvers.php --apply --md > ../RBAC_HUMAN_APPROVERS.md
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Forbidden: CLI execution only.\n");
}

$root = realpath(__DIR__ . '/..');
chdir($root);
$_SERVER['DOCUMENT_ROOT'] = $root;

require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/password_hasher.php';
require_once $root . '/includes/permissions.php';
require_once $root . '/includes/rbac_unified.php';
require_once $root . '/includes/rbac_unified_store.php';
require_once $root . '/includes/rbac_governance.php';

$apply = in_array('--apply', $argv ?? [], true);
if ($apply) {
    rbac_governance_assert_script_may_mutate(basename(__FILE__));
}
$writeMd = in_array('--md', $argv ?? [], true);

const CREATED_BY = 9;

/**
 * Generate a unique CSPRNG temporary password per newly provisioned user.
 * Never uses a shared static default password.
 */
function rbac_generate_unique_temp_password(): string
{
    return 'Tmp#' . bin2hex(random_bytes(12)) . 'A1!';
}

/** Service accounts removed from workflow (role_scopes cleared; disabled when --apply). */
const SERVICE_USER_IDS = [102, 105];

/** Human approver definitions — unique logins, no shared accounts. */
const HUMAN_APPROVERS = [
    'l1' => [
        'username' => 'nguyen.thi.huong',
        'email' => 'nguyen.thi.huong@mbrisk.local',
        'name' => 'Nguyễn Thị Hương',
        'role_slug' => 'risk_reviewer_l1',
        'legacy_role_id' => 28,
    ],
    'l2' => [
        'username' => 'tran.van.duc',
        'email' => 'tran.van.duc@mbrisk.local',
        'name' => 'Trần Văn Đức',
        'role_slug' => 'risk_approver_l2',
        'legacy_role_id' => 29,
    ],
];

const SUBMITTER_USER_ID = 101;

$log = static function (string $msg) use ($apply): void {
    echo ($apply ? '' : '[dry-run] ') . $msg . "\n";
};

/**
 * @return array{user_id:int,created:bool}
 */
function ensure_human_approver(array $spec, bool $apply): array
{
    $db = db_open();
    $st = $db->prepare('SELECT `value`, lockout, enabled FROM `user` WHERE username = ? LIMIT 1');
    $st->execute([$spec['username']]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    if ($row) {
        $uid = (int) $row['value'];
        if ($apply) {
            $db = db_open();
            $db->prepare(
                'UPDATE `user` SET name = :name, email = :email, enabled = 1, lockout = 0,
                 role_id = :rid, change_password = 1 WHERE value = :uid'
            )->execute([
                ':name' => $spec['name'],
                ':email' => $spec['email'],
                ':rid' => $spec['legacy_role_id'],
                ':uid' => $uid,
            ]);
            db_close($db);
        }

        return ['user_id' => $uid, 'created' => false];
    }

    if (!$apply) {
        return ['user_id' => 0, 'created' => true];
    }

    $teams = [];
    $db = db_open();
    $teamRows = $db->query('SELECT `value` FROM team ORDER BY `value` LIMIT 20')->fetchAll(PDO::FETCH_COLUMN);
    db_close($db);
    foreach ($teamRows as $tid) {
        $teams[] = (int) $tid;
    }

    $uid = (int) add_user(
        'simplerisk',
        $spec['username'],
        $spec['email'],
        $spec['name'],
        '',
        hash_password(rbac_generate_unique_temp_password()),
        $teams,
        (int) $spec['legacy_role_id'],
        0,
        0,
        1,
        []
    );

    rbac_unified_clear_user_cache($uid);

    return ['user_id' => $uid, 'created' => true];
}

function replace_user_scopes_to_single_role(int $userId, string $roleSlug, bool $apply): void
{
    if (!$apply || $userId <= 0) {
        return;
    }

    $db = db_open();
    $rs = $db->prepare('SELECT id FROM roles WHERE slug = ? LIMIT 1');
    $rs->execute([$roleSlug]);
    $roleId = (int) ($rs->fetchColumn() ?: 0);
    if ($roleId <= 0) {
        db_close($db);
        return;
    }

    $db->prepare('DELETE FROM role_scopes WHERE user_id = ?')->execute([$userId]);
    $db->prepare(
        "INSERT INTO role_scopes (user_id, role_id, scope_type, center_id, team_id, created_by)
         VALUES (?, ?, 'GLOBAL', NULL, NULL, ?)"
    )->execute([$userId, $roleId, CREATED_BY]);
    db_close($db);
    rbac_unified_clear_user_cache($userId);
}

function remove_service_accounts_from_workflow(bool $apply): void
{
    if (!$apply) {
        return;
    }

    $db = db_open();
    foreach (SERVICE_USER_IDS as $uid) {
        $db->prepare('DELETE FROM role_scopes WHERE user_id = ?')->execute([$uid]);
        $db->prepare(
            'UPDATE `user` SET enabled = 0, lockout = 1 WHERE value = ?'
        )->execute([$uid]);
        rbac_unified_clear_user_cache($uid);
    }
    db_close($db);
}

$results = [
    'human_approvers' => [],
    'service_accounts' => [],
    'workflow' => [],
    'audit' => [],
    'failures' => [],
];

// --- STEP 1–2: Create / ensure humans + assign approval-only roles ---
foreach (HUMAN_APPROVERS as $key => $spec) {
    $ensured = ensure_human_approver($spec, $apply);
    $uid = $ensured['user_id'];
    $log(sprintf(
        '%s %s (%s) user_id=%d %s',
        $key,
        $spec['username'],
        $spec['role_slug'],
        $uid,
        $ensured['created'] ? 'CREATED' : 'exists'
    ));

    if ($apply && $uid > 0) {
        replace_user_scopes_to_single_role($uid, $spec['role_slug'], true);
    } elseif (!$apply && $uid === 0) {
        $log("  would create {$spec['username']} with role {$spec['role_slug']} only");
    }

    if ($uid > 0) {
        $perms = rbac_unified_permission_set($uid);
        $results['human_approvers'][$key] = [
            'user_id' => $uid,
            'username' => $spec['username'],
            'name' => $spec['name'],
            'role' => $spec['role_slug'],
            'submit_risks' => !empty($perms['submit_risks']),
            'approve_level1' => !empty($perms['approve_level1']),
            'approve_level2' => !empty($perms['approve_level2']),
        ];
        if (!empty($perms['submit_risks'])) {
            $results['failures'][] = "{$spec['username']} must not have submit_risks";
        }
        if ($key === 'l1' && empty($perms['approve_level1'])) {
            $results['failures'][] = "{$spec['username']} missing approve_level1";
        }
        if ($key === 'l2' && empty($perms['approve_level2'])) {
            $results['failures'][] = "{$spec['username']} missing approve_level2";
        }
    }
}

// --- STEP 3: Remove service accounts from workflow ---
foreach (SERVICE_USER_IDS as $svcId) {
    $db = db_open();
    $st = $db->prepare('SELECT username, enabled, lockout FROM user WHERE value = ?');
    $st->execute([$svcId]);
    $u = $st->fetch(PDO::FETCH_ASSOC);
    $scopes = $db->prepare(
        'SELECT COUNT(*) FROM role_scopes WHERE user_id = ?'
    );
    $scopes->execute([$svcId]);
    $scopeCount = (int) $scopes->fetchColumn();
    db_close($db);

    $log("Service user {$svcId} ({$u['username']}): {$scopeCount} role_scopes → remove, disable");
    $results['service_accounts'][] = [
        'user_id' => $svcId,
        'username' => $u['username'] ?? '',
        'scopes_before' => $scopeCount,
        'enabled_after' => $apply ? 0 : (int) ($u['enabled'] ?? 0),
    ];
}

remove_service_accounts_from_workflow($apply);

// Submitter must not overlap with approvers
$submitterPerms = rbac_unified_permission_set(SUBMITTER_USER_ID);
$l1Id = $results['human_approvers']['l1']['user_id'] ?? 0;
$l2Id = $results['human_approvers']['l2']['user_id'] ?? 0;
if ($l1Id === SUBMITTER_USER_ID || $l2Id === SUBMITTER_USER_ID) {
    $results['failures'][] = 'Approver cannot be the same user_id as submitter (101)';
}

// --- STEP 4: Workflow simulation ---
$simRisk = [
    'id' => 999001,
    'team_id' => 52,
    'center_id' => 15,
    'submitted_by' => SUBMITTER_USER_ID,
];

if ($l1Id > 0 && $l2Id > 0) {
    $results['workflow'] = [
        'A_submitter' => [
            'user_id' => SUBMITTER_USER_ID,
            'username' => 'bacpn5',
            'submit_risks' => rbac_can(SUBMITTER_USER_ID, 'submit_risks'),
        ],
        'B_l1_human' => [
            'user_id' => $l1Id,
            'username' => HUMAN_APPROVERS['l1']['username'],
            'can_approve_l1' => can_approve_level_1($l1Id, $simRisk),
            'is_service' => str_starts_with(HUMAN_APPROVERS['l1']['username'], 'svc.'),
        ],
        'C_l2_human' => [
            'user_id' => $l2Id,
            'username' => HUMAN_APPROVERS['l2']['username'],
            'can_approve_l2' => can_approve_level_2($l2Id, $simRisk),
            'is_service' => str_starts_with(HUMAN_APPROVERS['l2']['username'], 'svc.'),
        ],
        'self_approval_blocked' => [
            'l1' => !can_approve_level_1(SUBMITTER_USER_ID, $simRisk),
            'l2' => !can_approve_level_2(SUBMITTER_USER_ID, $simRisk),
        ],
    ];

    if (!$results['workflow']['B_l1_human']['can_approve_l1']) {
        $results['failures'][] = 'Human L1 cannot approve simulated risk';
    }
    if (!$results['workflow']['C_l2_human']['can_approve_l2']) {
        $results['failures'][] = 'Human L2 cannot approve simulated risk';
    }
    if ($results['workflow']['B_l1_human']['is_service'] || $results['workflow']['C_l2_human']['is_service']) {
        $results['failures'][] = 'Workflow still using svc.* usernames';
    }
}

// --- STEP 5: Audit probe (human UIDs only) ---
if ($l1Id > 0) {
    rbac_access_audit_log($l1Id, 'approve_level1', (int) $simRisk['id'], true, 'human_l1_migration_probe');
}
if ($l2Id > 0) {
    rbac_access_audit_log($l2Id, 'approve_level2', (int) $simRisk['id'], true, 'human_l2_migration_probe');
}

$db = db_open();
try {
    $db->query('SELECT 1 FROM permission_log LIMIT 1');
    $results['audit']['permission_log_table'] = 'exists';
    if ($l1Id > 0) {
        log_permission_check($l1Id, 'can_approve_level_1', (int) $simRisk['id'], true, [
            'reason' => 'migration_verify',
            'actor' => HUMAN_APPROVERS['l1']['username'],
        ]);
    }
} catch (Throwable $e) {
    $results['audit']['permission_log_table'] = 'missing';
}
db_close($db);

$results['audit']['note'] = 'Grep container logs: [RBAC_ACCESS] uid=' . $l1Id . ' and uid=' . $l2Id . ' (not 102/105)';

// SoD subprocess
$sodExit = 0;
exec('php ' . escapeshellarg($root . '/scripts/rbac_sod_check.php') . ' >/dev/null 2>&1', $_, $sodExit);
if ($sodExit !== 0) {
    $results['failures'][] = 'rbac_sod_check.php failed (exit ' . $sodExit . ')';
}

$ready = $results['failures'] === [] && $l1Id > 0 && $l2Id > 0;
$status = $ready ? 'AUDIT_READY' : ($apply ? 'NEEDS_ATTENTION' : 'DRY_RUN');

if ($writeMd) {
    $md = "# RBAC Human Approver Migration\n\n";
    $md .= '**Generated:** ' . date('c') . "\n\n";
    $md .= '**Status:** ' . $status . ($apply ? '' : ' (dry-run)') . "\n\n";
    $md .= "## Human approvers\n\n| Role | user_id | Username | Display name | submit_risks |\n|------|--------:|----------|--------------|-------------|\n";
    foreach ($results['human_approvers'] as $row) {
        $md .= sprintf(
            "| %s | %d | `%s` | %s | %s |\n",
            $row['role'],
            $row['user_id'],
            $row['username'],
            $row['name'],
            $row['submit_risks'] ? 'yes (FAIL)' : 'no'
        );
    }
    $md .= "\n**Initial password (new accounts only):** `[CSPRNG per-user temporary password — never logged; user must reset via secure reset workflow]` — `change_password=1` on first login.\n\n";
    $md .= "## Service accounts removed from workflow\n\n";
    foreach ($results['service_accounts'] as $s) {
        $md .= sprintf(
            "- User **%d** `%s`: scopes cleared, **disabled** (was %d scope(s))\n",
            $s['user_id'],
            $s['username'],
            $s['scopes_before']
        );
    }
    $md .= "\n## Workflow simulation\n\n```json\n" . json_encode($results['workflow'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n```\n\n";
    if ($results['failures'] !== []) {
        $md .= "## Failures\n\n";
        foreach ($results['failures'] as $f) {
            $md .= "- {$f}\n";
        }
    }
    echo $md;
    exit($ready ? 0 : 1);
}

echo "\nRBAC Human Approver Migration: {$status}\n\n";
foreach ($results['human_approvers'] as $key => $row) {
    echo "  [{$key}] uid={$row['user_id']} {$row['username']} L1=" . ($row['approve_level1'] ? 'Y' : 'n')
        . ' L2=' . ($row['approve_level2'] ? 'Y' : 'n') . ' submit=' . ($row['submit_risks'] ? 'Y' : 'n') . "\n";
}
echo "\nService accounts detached: " . implode(', ', SERVICE_USER_IDS) . "\n";
if ($results['failures'] !== []) {
    echo "\nFailures:\n";
    foreach ($results['failures'] as $f) {
        echo "  - {$f}\n";
    }
}
if (!$apply) {
    echo "\nRun with --apply to persist.\n";
}
exit($ready ? 0 : 1);
