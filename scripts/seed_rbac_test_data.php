<?php

/**
 * RBAC + risk dataset seed for QA (CLI).
 *
 * Usage:
 *   php scripts/seed_rbac_test_data.php
 *   # Hoặc từ repo root, nạp .env (map MYSQL_* → DB_*):
 *   ./scripts/run_with_repo_env.sh php code-mbrisk/scripts/seed_rbac_test_data.php --dry-run
 *   php scripts/seed_rbac_test_data.php --risks=200
 *   php scripts/seed_rbac_test_data.php --reset
 *   php scripts/seed_rbac_test_data.php --email-domain=example.com
 *   php scripts/seed_rbac_test_data.php --dry-run
 *
 * Safety:
 *   - Marks risks via reference_id prefix RBACSEED-
 *   - Marks users via email @<domain> (default rbacseed.test)
 *   - Without --reset, aborts if RBACSEED risks already exist (use --reset to replace)
 */

declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

$root = realpath(__DIR__ . '/..');
if ($root === false) {
    fwrite(STDERR, "Cannot resolve application root.\n");
    exit(1);
}

require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/password_hasher.php';
require_once $root . '/includes/permissions.php';

if (DB_DATABASE !== 'mbrisk_test123') {
    fwrite(STDERR, "Refusing to run outside mbrisk_test123 (current: " . DB_DATABASE . ").\n");
    exit(1);
}

const SEED_REF_PREFIX = 'RBACSEED-';
const SEED_CYCLE_NAME = 'RBAC Seed Cycle';
const DEFAULT_EMAIL_DOMAIN = 'rbacseed.test';
const DEFAULT_PASSWORD = 'Test@123';

/** Canonical RBAC assignment roles (matches api/save_assignment.php). */
const CANONICAL_ROLES = [
    'GLOBAL_ADMIN',
    'CENTER_DIRECTOR',
    'TEAM_LEAD',
    'COORDINATOR',
    'RISK_MGMT_VIEWER',
];

/** Map legacy rbac_roles.name (if table exists) → assignment role string. */
const LEGACY_ROLE_MAP = [
    'ADMIN' => 'GLOBAL_ADMIN',
    'GLOBAL_ADMIN' => 'GLOBAL_ADMIN',
    'CENTER_DIRECTOR' => 'CENTER_DIRECTOR',
    'TEAM_LEAD' => 'TEAM_LEAD',
    'COORDINATOR' => 'COORDINATOR',
    'RISK_MGMT_VIEWER' => 'RISK_MGMT_VIEWER',
    'RISK_MANAGER' => 'COORDINATOR',
    'RISK_COORDINATOR' => 'COORDINATOR',
    'VIEWER' => 'RISK_MGMT_VIEWER',
];

function argv_flag(array $argv, string $flag): bool
{
    return in_array($flag, $argv, true);
}

function argv_value(array $argv, string $prefix, string $default): string
{
    foreach ($argv as $arg) {
        if (strpos($arg, $prefix) === 0) {
            return substr($arg, strlen($prefix));
        }
    }
    return $default;
}

function argv_int(array $argv, string $prefix, int $default): int
{
    $v = argv_value($argv, $prefix, (string) $default);
    return max(1, (int) $v);
}

function table_ok(PDO $db, string $table): bool
{
    $s = $db->prepare('SHOW TABLES LIKE ?');
    $s->execute([$table]);
    return (bool) $s->fetchColumn();
}

function column_exists(PDO $db, string $table, string $column): bool
{
    $t = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
    $c = preg_replace('/[^a-zA-Z0-9_]/', '', $column);
    $s = $db->query('SHOW COLUMNS FROM `' . $t . '` LIKE ' . $db->quote($c));
    return (bool) $s->fetch();
}

function load_org_context(PDO $db): array
{
    $teams = $db->query("
        SELECT t.`value` AS team_id, t.name AS team_name, t.center_id
        FROM team t
        WHERE t.center_id IS NOT NULL AND t.center_id > 0
        ORDER BY t.`value` ASC
        LIMIT 10
    ")->fetchAll(PDO::FETCH_ASSOC);

    if (count($teams) < 1) {
        throw new RuntimeException('Need at least one team with center_id. Create centers/teams in Admin UI first.');
    }

    $centers = $db->query("SELECT id, name FROM centers ORDER BY id ASC LIMIT 20")->fetchAll(PDO::FETCH_ASSOC);
    $centerById = [];
    foreach ($centers as $c) {
        $centerById[(int) $c['id']] = $c['name'];
    }

    $teamA = $teams[0];
    $teamB = $teams[1] ?? $teams[0];

    return [
        'teams' => $teams,
        'team_a' => $teamA,
        'team_b' => $teamB,
        'center_names' => $centerById,
    ];
}

function pick_lookup_ids(PDO $db): array
{
    $reg = (int) ($db->query("SELECT `value` FROM regulation ORDER BY `value` ASC LIMIT 1")->fetchColumn() ?: 0);
    $src = (int) ($db->query("SELECT `value` FROM source ORDER BY `value` ASC LIMIT 1")->fetchColumn() ?: 0);
    $cat = (int) ($db->query("SELECT `value` FROM category ORDER BY `value` ASC LIMIT 1")->fetchColumn() ?: 0);
    return ['regulation' => $reg, 'source' => $src, 'category' => $cat];
}

function default_role_id(PDO $db): int
{
    if (table_ok($db, 'role')) {
        $v = $db->query('SELECT `value` FROM role ORDER BY `value` ASC LIMIT 1')->fetchColumn();
        if ($v) {
            return (int) $v;
        }
    }
    if (table_ok($db, 'business_roles')) {
        $v = $db->query('SELECT `value` FROM business_roles ORDER BY `default` DESC, `value` ASC LIMIT 1')->fetchColumn();
        if ($v) {
            return (int) $v;
        }
    }

    return 1;
}

function clone_permissions_from_user(PDO $db, int $fromUserId): array
{
    if ($fromUserId <= 0 || !table_ok($db, 'permission_to_user')) {
        return [];
    }
    $st = $db->prepare('SELECT permission_id FROM permission_to_user WHERE user_id = ?');
    $st->execute([$fromUserId]);
    $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN, 0));
    if ($ids !== []) {
        return $ids;
    }
    if (table_ok($db, 'permissions')) {
        $all = $db->query('SELECT id FROM permissions')->fetchAll(PDO::FETCH_COLUMN);

        return array_map('intval', $all ?: []);
    }

    return [];
}

/**
 * @return list<array{role_key: string, rbac_role_id: int|null, assignment: array}>
 */
function build_role_plan(PDO $db): array
{
    $plan = [];
    if (table_ok($db, 'rbac_roles')) {
        $rows = $db->query('SELECT id, name FROM rbac_roles ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $name = trim((string) ($row['name'] ?? ''));
            $key = strtoupper(str_replace(' ', '_', $name));
            $roleKey = LEGACY_ROLE_MAP[$key] ?? LEGACY_ROLE_MAP[$name] ?? null;
            if ($roleKey === null && in_array($key, CANONICAL_ROLES, true)) {
                $roleKey = $key;
            }
            if ($roleKey === null) {
                fwrite(STDERR, "Skipping rbac_roles row id={$row['id']} name={$name} (no mapping to GLOBAL_ADMIN/CENTER_DIRECTOR/...)\n");
                continue;
            }
            $plan[] = [
                'role_key' => $roleKey,
                'rbac_role_id' => (int) $row['id'],
                'assignment' => assignment_for_role($roleKey, null),
            ];
        }
    }

    if ($plan === []) {
        foreach (CANONICAL_ROLES as $rk) {
            $plan[] = ['role_key' => $rk, 'rbac_role_id' => null, 'assignment' => assignment_for_role($rk, null)];
        }
    }

    return $plan;
}

/**
 * @param array|null $ctx from load_org_context; resolved later if null
 */
function assignment_for_role(string $roleKey, ?array $ctx): array
{
    if ($ctx === null) {
        return ['role' => $roleKey, 'scope_type' => 'GLOBAL', 'center_id' => null, 'team_id' => null];
    }
    $ta = $ctx['team_a'];
    $tb = $ctx['team_b'];
    $cidA = (int) $ta['center_id'];
    $cidB = (int) $tb['center_id'];
    $tidA = (int) $ta['team_id'];
    $tidB = (int) $tb['team_id'];

    switch ($roleKey) {
        case 'GLOBAL_ADMIN':
            return ['role' => 'GLOBAL_ADMIN', 'scope_type' => 'GLOBAL', 'center_id' => null, 'team_id' => null];
        case 'CENTER_DIRECTOR':
            return ['role' => 'CENTER_DIRECTOR', 'scope_type' => 'CENTER', 'center_id' => $cidA, 'team_id' => null];
        case 'TEAM_LEAD':
            return ['role' => 'TEAM_LEAD', 'scope_type' => 'TEAM', 'center_id' => $cidA, 'team_id' => $tidA];
        case 'COORDINATOR':
            return ['role' => 'COORDINATOR', 'scope_type' => 'TEAM', 'center_id' => $cidA, 'team_id' => $tidA];
        case 'RISK_MGMT_VIEWER':
            return ['role' => 'RISK_MGMT_VIEWER', 'scope_type' => 'GLOBAL', 'center_id' => null, 'team_id' => null];
        default:
            return ['role' => $roleKey, 'scope_type' => 'GLOBAL', 'center_id' => null, 'team_id' => null];
    }
}

function username_for_role(string $roleKey): string
{
    return 'test_' . strtolower($roleKey);
}

/**
 * @return array{0: int, 1: bool} user id, created new user
 */
function ensure_test_user(
    string $username,
    string $email,
    string $displayName,
    int $roleId,
    int $admin,
    array $teamIds,
    array $permissionIds
): array {
    $db = db_open();
    $st = $db->prepare('SELECT `value` FROM `user` WHERE username = ? LIMIT 1');
    $st->execute([$username]);
    $existing = $st->fetchColumn();
    db_close($db);

    if ($existing) {
        $uid = (int) $existing;
        if ($teamIds !== []) {
            set_teams_of_user($uid, $teamIds);
        }
        if ($permissionIds !== [] && function_exists('update_permissions')) {
            update_permissions($uid, $permissionIds);
        }

        return [$uid, false];
    }

    $hash = hash_password(DEFAULT_PASSWORD);
    $uid = (int) add_user(
        'simplerisk',
        $username,
        $email,
        $displayName,
        '',
        $hash,
        $teamIds,
        $roleId,
        $admin,
        0,
        0,
        $permissionIds
    );

    return [$uid, true];
}

function replace_assignments(PDO $db, int $userId, array $rows): void
{
    $db->prepare('DELETE FROM rbac_assignments WHERE user_id = ?')->execute([$userId]);
    $ins = $db->prepare('
        INSERT INTO rbac_assignments (user_id, role, scope_type, center_id, team_id, created_by)
        VALUES (?, ?, ?, ?, ?, NULL)
    ');
    foreach ($rows as $r) {
        $ins->execute([
            $userId,
            $r['role'],
            $r['scope_type'],
            $r['center_id'],
            $r['team_id'],
        ]);
    }
}

function assignment_exists(PDO $db, int $userId, array $a): bool
{
    $st = $db->prepare('
        SELECT id FROM rbac_assignments
        WHERE user_id = ? AND role = ? AND scope_type = ?
          AND center_id <=> ? AND team_id <=> ?
        LIMIT 1
    ');
    $st->execute([$userId, $a['role'], $a['scope_type'], $a['center_id'], $a['team_id']]);
    return (bool) $st->fetchColumn();
}

function insert_assignment(PDO $db, int $userId, array $a): void
{
    if (assignment_exists($db, $userId, $a)) {
        return;
    }
    $ins = $db->prepare('
        INSERT INTO rbac_assignments (user_id, role, scope_type, center_id, team_id, created_by)
        VALUES (?, ?, ?, ?, ?, NULL)
    ');
    $ins->execute([$userId, $a['role'], $a['scope_type'], $a['center_id'], $a['team_id']]);
}

function seed_reset(PDO $db, string $emailDomain): void
{
    $db->beginTransaction();
    try {
        $db->exec("
            DELETE rcr FROM review_cycle_risks rcr
            INNER JOIN risks r ON rcr.risk_id = r.id
            WHERE r.reference_id LIKE " . $db->quote(SEED_REF_PREFIX . '%') . "
        ");
        $db->exec("
            DELETE m FROM mitigations m
            INNER JOIN risks r ON m.risk_id = r.id
            WHERE r.reference_id LIKE " . $db->quote(SEED_REF_PREFIX . '%') . "
        ");
        $db->exec("
            DELETE g FROM mgmt_reviews g
            INNER JOIN risks r ON g.risk_id = r.id
            WHERE r.reference_id LIKE " . $db->quote(SEED_REF_PREFIX . '%') . "
        ");
        $db->exec("
            DELETE rs FROM risk_scoring rs
            INNER JOIN risks r ON rs.id = r.id
            WHERE r.reference_id LIKE " . $db->quote(SEED_REF_PREFIX . '%') . "
        ");
        $db->exec('DELETE FROM risks WHERE reference_id LIKE ' . $db->quote(SEED_REF_PREFIX . '%'));
        $db->exec('DELETE FROM risk_review_cycles WHERE cycle_name = ' . $db->quote(SEED_CYCLE_NAME));

        $likeDomain = '%@' . str_replace(['%', '_'], ['\\%', '\\_'], $emailDomain);
        $uids = $db->query("
            SELECT `value` FROM `user`
            WHERE email LIKE " . $db->quote($likeDomain) . "
               OR username IN ('test_user_no_role','test_user_multi_role','test_user_admin')
        ")->fetchAll(PDO::FETCH_COLUMN);
        $uids = array_map('intval', $uids ?: []);
        foreach ($uids as $uid) {
            if ($uid <= 0) {
                continue;
            }
            $db->prepare('DELETE FROM rbac_assignments WHERE user_id = ?')->execute([$uid]);
            if (table_ok($db, 'permission_to_user')) {
                $db->prepare('DELETE FROM permission_to_user WHERE user_id = ?')->execute([$uid]);
            }
            if (table_ok($db, 'user_to_team')) {
                $db->prepare('DELETE FROM user_to_team WHERE user_id = ?')->execute([$uid]);
            }
            $db->prepare('DELETE FROM `user` WHERE `value` = ?')->execute([$uid]);
        }

        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}

// --- main ---

$dry = argv_flag($argv, '--dry-run');
$reset = argv_flag($argv, '--reset');
$emailDomain = argv_value($argv, '--email-domain=', DEFAULT_EMAIL_DOMAIN);
$riskTarget = argv_int($argv, '--risks=', 150);
$riskTarget = min(500, max(50, $riskTarget));

if (!function_exists('db_open')) {
    fwrite(STDERR, "db_open() missing.\n");
    exit(1);
}

$db = db_open();

if (!table_ok($db, 'rbac_assignments')) {
    fwrite(STDERR, "Table rbac_assignments missing.\n");
    exit(1);
}

$ctx = load_org_context($db);
$lookups = pick_lookup_ids($db);
$roleIdDefault = default_role_id($db);
$permCloneSource = (int) ($db->query("SELECT `value` FROM `user` ORDER BY admin DESC, `value` ASC LIMIT 1")->fetchColumn() ?: 1);
$permIds = clone_permissions_from_user($db, $permCloneSource);

$existingSeed = (int) $db->query("
    SELECT COUNT(*) FROM risks WHERE reference_id LIKE " . $db->quote(SEED_REF_PREFIX . '%') . "
")->fetchColumn();

if ($existingSeed > 0 && !$reset && !$dry) {
    fwrite(STDERR, "Found {$existingSeed} seeded risks (reference_id " . SEED_REF_PREFIX . "*). Re-run with --reset or pick another DB.\n");
    exit(1);
}

if ($reset && !$dry) {
    fwrite(STDOUT, "--reset: removing prior RBAC seed data...\n");
    seed_reset($db, $emailDomain);
}

$plan = build_role_plan($db);
foreach ($plan as &$entry) {
    $entry['assignment'] = assignment_for_role($entry['role_key'], $ctx);
}
unset($entry);

if ($dry) {
    fwrite(STDOUT, "[dry-run] Would seed " . count($plan) . " role users, {$riskTarget} risks, domain @{$emailDomain}\n");
    db_close($db);
    exit(0);
}

$userIdsByRole = [];
$createdUsers = 0;

foreach ($plan as $entry) {
    $rk = $entry['role_key'];
    $username = username_for_role($rk);
    $email = $username . '@' . $emailDomain;
    $name = 'Test ' . str_replace('_', ' ', $rk);
    $teamIds = array_values(array_unique([
        (int) $ctx['team_a']['team_id'],
        (int) $ctx['team_b']['team_id'],
    ]));

    [$uid, $created] = ensure_test_user($username, $email, $name, $roleIdDefault, 0, $teamIds, $permIds);
    if ($created) {
        $createdUsers++;
    }
    insert_assignment($db, $uid, $entry['assignment']);
    if (function_exists('clear_rbac_cache_for_user')) {
        clear_rbac_cache_for_user($uid);
    }
    $userIdsByRole[$rk] = $uid;
}

[$adminUid, $cAdmin] = ensure_test_user(
    'test_user_admin',
    'test_user_admin@' . $emailDomain,
    'Test User Admin',
    $roleIdDefault,
    1,
    [(int) $ctx['team_a']['team_id'], (int) $ctx['team_b']['team_id']],
    $permIds
);
if ($cAdmin) {
    $createdUsers++;
}
if (!assignment_exists($db, $adminUid, assignment_for_role('GLOBAL_ADMIN', $ctx))) {
    insert_assignment($db, $adminUid, assignment_for_role('GLOBAL_ADMIN', $ctx));
}
if (function_exists('clear_rbac_cache_for_user')) {
    clear_rbac_cache_for_user($adminUid);
}

[$noRoleUid, $cNo] = ensure_test_user(
    'test_user_no_role',
    'test_user_no_role@' . $emailDomain,
    'Test User No Role',
    $roleIdDefault,
    0,
    [(int) $ctx['team_a']['team_id']],
    $permIds
);
if ($cNo) {
    $createdUsers++;
}
replace_assignments($db, $noRoleUid, []);
if (function_exists('clear_rbac_cache_for_user')) {
    clear_rbac_cache_for_user($noRoleUid);
}

[$multiUid, $cMu] = ensure_test_user(
    'test_user_multi_role',
    'test_user_multi_role@' . $emailDomain,
    'Test User Multi Role',
    $roleIdDefault,
    0,
    [(int) $ctx['team_a']['team_id'], (int) $ctx['team_b']['team_id']],
    $permIds
);
if ($cMu) {
    $createdUsers++;
}
replace_assignments($db, $multiUid, [
    assignment_for_role('COORDINATOR', $ctx),
    [
        'role' => 'TEAM_LEAD',
        'scope_type' => 'TEAM',
        'center_id' => (int) $ctx['team_b']['center_id'],
        'team_id' => (int) $ctx['team_b']['team_id'],
    ],
    assignment_for_role('RISK_MGMT_VIEWER', $ctx),
]);
if (function_exists('clear_rbac_cache_for_user')) {
    clear_rbac_cache_for_user($multiUid);
}

$uidsPool = array_values($userIdsByRole);
$uidsPool[] = $adminUid;
$uidsPool[] = $multiUid;
$uidsPool = array_values(array_unique(array_filter($uidsPool)));

$statuses = ['Open', 'Mitigated', 'Closed'];
$riskIds = [];

for ($i = 1; $i <= $riskTarget; $i++) {
    $ref = SEED_REF_PREFIX . str_pad((string) $i, 6, '0', STR_PAD_LEFT);
    $owner = $uidsPool[($i * 7) % count($uidsPool)];
    $submitter = $uidsPool[($i * 3) % count($uidsPool)];
    $teamPick = ($i % 5 === 0) ? $ctx['team_b'] : $ctx['team_a'];
    $teamId = (int) $teamPick['team_id'];
    $centerId = (int) $teamPick['center_id'];
    $status = $statuses[$i % count($statuses)];
    $subj = 'Test Risk #' . $i;
    $subDate = date('Y-m-d H:i:s', strtotime('-' . ($i % 400) . ' days'));

    $rid = submit_risk(
        $status,
        $subj,
        $ref,
        $lookups['regulation'],
        '',
        '',
        $lookups['source'],
        $lookups['category'],
        $teamId,
        '',
        $owner,
        'RBAC seed assessment',
        'RBAC seed notes',
        0,
        $submitter,
        $subDate,
        [],
        [],
        [],
        '',
        true,
        [],
        0
    );
    if (!$rid) {
        throw new RuntimeException("submit_risk failed at i={$i}");
    }

    $dbc = db_open();
    $dbc->prepare('UPDATE risks SET center_id = ? WHERE id = ?')->execute([$centerId, $rid]);

    if ($i % 9 === 0 && $ctx['team_a']['team_id'] !== $ctx['team_b']['team_id']) {
        $dbc->prepare('INSERT IGNORE INTO risk_team_relations (risk_id, team_id) VALUES (?, ?)')
            ->execute([$rid, (int) $ctx['team_b']['team_id']]);
    }
    db_close($dbc);

    $like = 2 + ($i % 4);
    $imp = 2 + ($i % 5);
    submit_risk_scoring((int) $rid, '1', (string) $like, (string) $imp);

    $riskIds[] = (int) $rid;
}

$db = db_open();

$creator = $adminUid > 0 ? $adminUid : ($uidsPool[0] ?? 1);
$cycleCenterId = (int) $ctx['team_a']['center_id'];
$cycleCenterName = (string) ($ctx['center_names'][$cycleCenterId] ?? 'Center');

$mitigationTemplate = column_exists($db, 'mitigations', 'planned_mitigation_percent')
    ? 'INSERT INTO mitigations (risk_id, planning_strategy, mitigation_effort, mitigation_cost, mitigation_owner, current_solution, security_requirements, security_recommendations, submitted_by, planning_date, submission_date, mitigation_percent, planned_mitigation_percent) VALUES (?,1,1,1,?,\'Seed mitigation\',\'\',\'\',?,CURDATE(),NOW(),25,25)'
    : 'INSERT INTO mitigations (risk_id, planning_strategy, mitigation_effort, mitigation_cost, mitigation_owner, current_solution, security_requirements, security_recommendations, submitted_by, planning_date, submission_date, mitigation_percent) VALUES (?,1,1,1,?,\'Seed mitigation\',\'\',\'\',?,CURDATE(),NOW(),25)';

$stMit = $db->prepare($mitigationTemplate);
foreach ($riskIds as $idx => $rid) {
    if ($idx % 2 !== 0) {
        continue;
    }
    $owner = $uidsPool[$rid % count($uidsPool)];
    $stMit->execute([$rid, $owner, $owner]);
    $mid = (int) $db->query('SELECT id FROM mitigations WHERE risk_id = ' . (int) $rid . ' ORDER BY id DESC LIMIT 1')->fetchColumn();
    $db->prepare('UPDATE risks SET mitigation_id = ? WHERE id = ?')->execute([$mid ?: null, $rid]);
}

if (table_ok($db, 'mgmt_reviews')) {
    $mr = $db->prepare("
        INSERT INTO mgmt_reviews (`risk_id`, `review`, `reviewer`, `next_step`, `comments`, `next_review`, `submission_date`)
        VALUES (?, 1, ?, 0, 'RBAC seed management review', DATE_ADD(CURDATE(), INTERVAL 90 DAY), NOW())
    ");
    foreach (array_slice($riskIds, 0, min(50, count($riskIds))) as $k => $rid) {
        if ($k % 3 === 0) {
            continue;
        }
        $mr->execute([$rid, $creator]);
    }
}

$db->prepare("
    INSERT INTO risk_review_cycles
        (cycle_name, year, center_id, center_name, frameworks, status, created_by_user_id, created_by_username, created_by_role)
    VALUES (?, 2099, ?, ?, '[]', 'Draft', ?, 'seed_rbac_test_data.php', 'Seed')
")->execute([SEED_CYCLE_NAME, $cycleCenterId, $cycleCenterName, $creator]);
$cycleId = (int) $db->lastInsertId();

$link = $db->prepare('INSERT IGNORE INTO review_cycle_risks (review_cycle_id, risk_id, added_by) VALUES (?,?,?)');
foreach (array_slice($riskIds, 0, min(40, count($riskIds))) as $rid) {
    $link->execute([$cycleId, $rid, $creator]);
}

fwrite(STDOUT, "\n=== RBAC seed complete ===\n");
fwrite(STDOUT, "Users created (new rows this run, approx): {$createdUsers}\n");
fwrite(STDOUT, "Role-mapped users: " . count($userIdsByRole) . "\n");
fwrite(STDOUT, "Risks inserted: {$riskTarget} (reference_id " . SEED_REF_PREFIX . "*)\n");
fwrite(STDOUT, "Review cycle id: {$cycleId} name: " . SEED_CYCLE_NAME . "\n");
fwrite(STDOUT, "Password for all test users: " . DEFAULT_PASSWORD . "\n");
fwrite(STDOUT, "Email domain: @{$emailDomain}\n\n");

$assignCount = (int) $db->query("
    SELECT COUNT(*) FROM rbac_assignments ra
    INNER JOIN `user` u ON u.`value` = ra.user_id
    WHERE u.email LIKE " . $db->quote('%@' . $emailDomain) . "
       OR u.username IN ('test_user_no_role','test_user_multi_role','test_user_admin')
")->fetchColumn();

fwrite(STDOUT, "RBAC assignment rows (seed users): {$assignCount}\n");

$statusRows = $db->query("
    SELECT status, COUNT(*) c FROM risks WHERE reference_id LIKE " . $db->quote(SEED_REF_PREFIX . '%') . " GROUP BY status
")->fetchAll(PDO::FETCH_ASSOC);
fwrite(STDOUT, "Risks by status: " . json_encode($statusRows, JSON_UNESCAPED_UNICODE) . "\n");

$sample = $db->query("
    SELECT id, owner, submitted_by, team_id, center_id
    FROM risks WHERE reference_id LIKE " . $db->quote(SEED_REF_PREFIX . '%') . "
    ORDER BY id ASC LIMIT 120
")->fetchAll(PDO::FETCH_ASSOC);

fwrite(STDOUT, "\n--- can_view_risk on first " . count($sample) . " seeded risks (cached=false) ---\n");
$samples = [
    'test_user_no_role' => $noRoleUid,
    'test_coordinator' => $userIdsByRole['COORDINATOR'] ?? 0,
    'test_user_admin' => $adminUid,
];
foreach ($samples as $label => $uid) {
    if ($uid <= 0) {
        continue;
    }
    $visible = 0;
    foreach ($sample as $row) {
        if (can_view_risk($uid, $row, false)) {
            $visible++;
        }
    }
    fwrite(STDOUT, "{$label} (uid={$uid}): visible {$visible} / " . count($sample) . "\n");
}

fwrite(STDOUT, "\n--- Sample verification SQL ---\n");
fwrite(STDOUT, "-- Risks per owner user\n");
fwrite(STDOUT, "SELECT owner, COUNT(*) c FROM risks WHERE reference_id LIKE '" . SEED_REF_PREFIX . "%' GROUP BY owner ORDER BY c DESC;\n\n");
fwrite(STDOUT, "-- Risks per status\n");
fwrite(STDOUT, "SELECT status, COUNT(*) c FROM risks WHERE reference_id LIKE '" . SEED_REF_PREFIX . "%' GROUP BY status;\n\n");
fwrite(STDOUT, "-- Assignments for seeded emails\n");
fwrite(STDOUT, "SELECT u.username, u.email, ra.role, ra.scope_type, ra.center_id, ra.team_id\n");
fwrite(STDOUT, "FROM user u LEFT JOIN rbac_assignments ra ON ra.user_id = u.value\n");
fwrite(STDOUT, "WHERE u.email LIKE '%@" . $emailDomain . "' ORDER BY u.username, ra.role;\n");

db_close($db);
