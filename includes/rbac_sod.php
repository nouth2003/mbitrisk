<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once realpath(__DIR__ . '/rbac_unified.php');
require_once realpath(__DIR__ . '/rbac_scope.php');

/**
 * Default SoD pairs when rbac_sod_rules table is empty.
 * Keys are canonical sorted pairs "ROLE_A|ROLE_B".
 */
/** @var array<string, array{description:string, severity:string}> */
const RBAC_SOD_DEFAULT_CONFLICT_PAIRS = [
    'AUDITOR|RISK_OWNER' => ['description' => 'ROLE_AUDITOR ↔ ROLE_RISK_OWNER', 'severity' => 'HIGH'],
    'AUDITOR|RISK_MANAGER' => ['description' => 'ROLE_AUDITOR ↔ ROLE_RISK_MANAGER', 'severity' => 'HIGH'],
    'AUDITOR|TEAM_LEAD' => ['description' => 'ROLE_AUDITOR ↔ ROLE_TEAM_LEAD', 'severity' => 'HIGH'],
    'RISK_MANAGER|RISK_OWNER' => ['description' => 'ROLE_RISK_OWNER ↔ ROLE_RISK_MANAGER', 'severity' => 'MEDIUM'],
    'ASSET_OWNER|AUDITOR' => ['description' => 'ROLE_ASSET_OWNER ↔ ROLE_AUDITOR', 'severity' => 'MEDIUM'],
    'CENTER_DIRECTOR|TEAM_LEAD' => ['description' => 'OPTIONAL: TEAM_LEAD ↔ CENTER_DIRECTOR', 'severity' => 'MEDIUM'],
    'CENTER_DIRECTOR|RISK_COORDINATOR' => ['description' => 'Coordinator cannot also be Center Director', 'severity' => 'HIGH'],
    'RISK_COORDINATOR|TEAM_LEAD' => ['description' => 'Coordinator cannot approve as Team Lead', 'severity' => 'HIGH'],
    'RISK_MANAGER|RISK_SUPERVISOR' => ['description' => 'Operational manager vs read-only supervisor', 'severity' => 'HIGH'],
    'RISK_MANAGER|TEAM_LEAD' => ['description' => 'Manager cannot be Team Lead approver', 'severity' => 'MEDIUM'],
    'RISK_SUPERVISOR|TEAM_LEAD' => ['description' => 'Supervisor oversight vs Team Lead approval', 'severity' => 'MEDIUM'],
];

/** Roles excluded from *generating* new pair checks when alone (read-only / single-purpose). */
const RBAC_SOD_EXEMPT_ROLES = [
    'RISK_MGMT_VIEWER',
];

/** Break-glass roles — violations logged as bypass, never block. */
const RBAC_SOD_BYPASS_USER_ROLES = [
    'GLOBAL_ADMIN',
    'SYSTEM_ADMIN',
    'ADMIN',
];

/** Valid RBAC_SOD_MODE values. */
const RBAC_SOD_MODES = ['OFF', 'SOFT', 'HARD', 'GRADUAL'];

/**
 * Current SoD enforcement mode (OFF | SOFT | HARD | GRADUAL).
 * Legacy: RBAC_SOD_ENFORCE=true → HARD; false/unset → SOFT.
 */
function rbac_sod_get_mode(): string
{
    if (defined('RBAC_SOD_MODE')) {
        $mode = strtoupper(trim((string) RBAC_SOD_MODE));
    } else {
        $mode = getenv('RBAC_SOD_MODE');
        if ($mode === false || $mode === '') {
            $legacy = getenv('RBAC_SOD_ENFORCE');
            $mode = ($legacy !== false && $legacy !== '' && filter_var($legacy, FILTER_VALIDATE_BOOLEAN))
                ? 'HARD' : 'SOFT';
        } else {
            $mode = strtoupper(trim((string) $mode));
        }
    }

    return in_array($mode, RBAC_SOD_MODES, true) ? $mode : 'SOFT';
}

function rbac_sod_is_enabled(): bool
{
    return rbac_sod_get_mode() !== 'OFF';
}

/** @deprecated Use rbac_sod_get_mode() === 'HARD' */
function rbac_sod_is_hard_enforce(): bool
{
    return rbac_sod_get_mode() === 'HARD';
}

/**
 * Whether an assignment should be blocked given all conflict pairs after the change.
 *
 * @param list<array{is_baseline:bool}> $violations_after enriched pairs from post-assignment state
 */
function rbac_sod_should_block_assignment(array $violations_after, ?string $mode = null): bool
{
    if ($violations_after === []) {
        return false;
    }

    $mode = $mode ?? rbac_sod_get_mode();

    switch ($mode) {
        case 'OFF':
        case 'SOFT':
            return false;
        case 'HARD':
            return true;
        case 'GRADUAL':
            foreach ($violations_after as $v) {
                if ($v['is_baseline'] ?? false) {
                    continue;
                }
                $sev = strtoupper((string) ($v['rule_severity'] ?? $v['severity'] ?? 'HIGH'));
                if ($sev === 'HIGH') {
                    return true;
                }
            }

            return false;
        default:
            return false;
    }
}

/**
 * @param array<string, mixed> $violation
 * @return array<string, mixed>
 */
function rbac_sod_enrich_pair_violation(int $user_id, array $violation): array
{
    $in_baseline = rbac_sod_is_pair_in_baseline(
        $user_id,
        (string) ($violation['role_1'] ?? ''),
        (string) ($violation['role_2'] ?? '')
    );

    $rule_sev = strtoupper((string) ($violation['rule_severity'] ?? 'HIGH'));
    $violation['is_baseline'] = $in_baseline;
    $violation['rule_severity'] = $rule_sev;
    if ($in_baseline) {
        $violation['severity'] = 'LOW';
        $violation['classification'] = 'baseline';
    } else {
        $violation['severity'] = $rule_sev === 'MEDIUM' ? 'MEDIUM' : 'HIGH';
        $violation['classification'] = 'new';
    }

    return $violation;
}

/**
 * Standard API payload for SoD gate / validation.
 *
 * @param array<string, mixed> $check result from rbac_sod_validate_assignment()
 * @return array{allowed:bool, mode:string, violations:list<array<string,mixed>>}
 */
function rbac_sod_format_sod_result(array $check): array
{
    $violations = [];
    foreach ($check['violations'] ?? [] as $v) {
        $violations[] = [
            'role_1' => $v['role_1'] ?? '',
            'role_2' => $v['role_2'] ?? '',
            'is_baseline' => (bool) ($v['is_baseline'] ?? false),
            'severity' => $v['severity'] ?? 'HIGH',
            'description' => $v['description'] ?? null,
            'classification' => $v['classification'] ?? 'new',
        ];
    }

    return [
        'allowed' => (bool) ($check['allowed'] ?? true),
        'mode' => (string) ($check['mode'] ?? rbac_sod_get_mode()),
        'violations' => $violations,
    ];
}

/**
 * Optional conflict RISK_SUPERVISOR ↔ TEAM_LEAD (default on).
 */
function rbac_sod_supervisor_team_lead_conflict_enabled(): bool
{
    $env = getenv('RBAC_SOD_SUPERVISOR_TEAM_LEAD');
    if ($env === false || $env === '') {
        return true;
    }

    return filter_var($env, FILTER_VALIDATE_BOOLEAN);
}

function rbac_sod_table_exists(string $table): bool
{
    static $cache = [];
    if (isset($cache[$table])) {
        return $cache[$table];
    }
    try {
        $db = db_open();
        $stmt = $db->prepare(
            'SELECT 1 FROM information_schema.tables
             WHERE table_schema = DATABASE() AND table_name = :t LIMIT 1'
        );
        $stmt->execute([':t' => $table]);
        $cache[$table] = (bool) $stmt->fetchColumn();
        db_close($db);
    } catch (Throwable $e) {
        $cache[$table] = false;
    }

    return $cache[$table];
}

/**
 * Normalize role slug for SoD (COORDINATOR → RISK_COORDINATOR, etc.).
 */
function rbac_sod_normalize_role_slug(string $slug): string
{
    $slug = function_exists('rbac_unified_resolve_role_slug')
        ? rbac_unified_resolve_role_slug(trim($slug))
        : trim($slug);

    if ($slug === 'COORDINATOR') {
        return 'RISK_COORDINATOR';
    }

    return $slug;
}

/**
 * @return array<string, array{description:string, severity:string}> pair_key => meta
 */
function rbac_sod_load_conflict_pairs(): array
{
    static $pairs = null;
    if ($pairs !== null) {
        return $pairs;
    }

    $pairs = RBAC_SOD_DEFAULT_CONFLICT_PAIRS;

    if (!rbac_sod_supervisor_team_lead_conflict_enabled()) {
        unset($pairs['RISK_SUPERVISOR|TEAM_LEAD']);
    }

    if (rbac_sod_table_exists('rbac_sod_rules')) {
        try {
            $db = db_open();
            $stmt = $db->query(
                'SELECT role_slug_a, role_slug_b, description, severity
                 FROM rbac_sod_rules WHERE is_active = 1'
            );
            $fromDb = [];
            foreach ($stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
                $a = rbac_sod_normalize_role_slug((string) $row['role_slug_a']);
                $b = rbac_sod_normalize_role_slug((string) $row['role_slug_b']);
                if ($a === '' || $b === '' || $a === $b) {
                    continue;
                }
                if (strcmp($a, $b) > 0) {
                    [$a, $b] = [$b, $a];
                }
                $fromDb["{$a}|{$b}"] = [
                    'description' => (string) ($row['description'] ?? 'SoD conflict'),
                    'severity' => strtoupper((string) ($row['severity'] ?? 'HIGH')),
                ];
            }
            db_close($db);
            if ($fromDb !== []) {
                $pairs = $fromDb;
            }
        } catch (Throwable $e) {
            error_log('rbac_sod_load_conflict_pairs: ' . $e->getMessage());
        }
    }

    return $pairs;
}

/**
 * @return list<string> distinct role slugs for user (optional exclude one scope row).
 */
function rbac_sod_get_user_role_slugs(int $user_id, int $exclude_scope_id = 0): array
{
    if ($user_id <= 0) {
        return [];
    }

    $slugs = [];
    foreach (get_user_assignments($user_id) as $a) {
        if ($exclude_scope_id > 0 && (int) ($a['id'] ?? 0) === $exclude_scope_id) {
            continue;
        }
        $slug = rbac_sod_normalize_role_slug((string) ($a['role'] ?? ''));
        if ($slug !== '') {
            $slugs[$slug] = true;
        }
    }

    return array_keys($slugs);
}

function rbac_sod_role_is_exempt(string $slug): bool
{
    return in_array(rbac_sod_normalize_role_slug($slug), RBAC_SOD_EXEMPT_ROLES, true);
}

function rbac_sod_user_has_bypass_role(array $role_slugs): bool
{
    foreach ($role_slugs as $slug) {
        if (in_array($slug, RBAC_SOD_BYPASS_USER_ROLES, true)) {
            return true;
        }
    }

    return false;
}

/**
 * Build pair key for two roles.
 */
function rbac_sod_pair_key(string $role_a, string $role_b): ?string
{
    $a = rbac_sod_normalize_role_slug($role_a);
    $b = rbac_sod_normalize_role_slug($role_b);
    if ($a === '' || $b === '' || $a === $b) {
        return null;
    }
    if (rbac_sod_role_is_exempt($a) || rbac_sod_role_is_exempt($b)) {
        return null;
    }
    if (strcmp($a, $b) > 0) {
        [$a, $b] = [$b, $a];
    }

    return "{$a}|{$b}";
}

/**
 * @param list<string> $role_slugs
 * @return list<array{role_1:string, role_2:string, description:string, pair_key:string}>
 */
function rbac_sod_violations_for_role_slugs(array $role_slugs): array
{
    $pairs = rbac_sod_load_conflict_pairs();
    $slugs = array_values(array_unique(array_map('rbac_sod_normalize_role_slug', $role_slugs)));
    $slugs = array_values(array_filter($slugs, static fn ($s) => $s !== '' && !rbac_sod_role_is_exempt($s)));
    $out = [];
    $n = count($slugs);

    for ($i = 0; $i < $n; $i++) {
        for ($j = $i + 1; $j < $n; $j++) {
            $key = rbac_sod_pair_key($slugs[$i], $slugs[$j]);
            if ($key === null || !isset($pairs[$key])) {
                continue;
            }
            [$r1, $r2] = explode('|', $key, 2);
            $meta = $pairs[$key];
            $out[] = [
                'role_1' => $r1,
                'role_2' => $r2,
                'description' => is_array($meta) ? ($meta['description'] ?? 'SoD conflict') : (string) $meta,
                'rule_severity' => is_array($meta) ? ($meta['severity'] ?? 'HIGH') : 'HIGH',
                'pair_key' => $key,
            ];
        }
    }

    return $out;
}

/**
 * Violations introduced by adding $new_role_slug to $existing_slugs.
 *
 * @param list<string> $existing_slugs
 * @return list<array{role_1:string, role_2:string, description:string, pair_key:string}>
 */
function rbac_sod_introduced_violations(array $existing_slugs, string $new_role_slug): array
{
    $new_role_slug = rbac_sod_normalize_role_slug($new_role_slug);
    if ($new_role_slug === '' || rbac_sod_role_is_exempt($new_role_slug)) {
        return [];
    }

    $before = rbac_sod_violations_for_role_slugs($existing_slugs);
    $before_keys = array_column($before, 'pair_key');
    $after = rbac_sod_violations_for_role_slugs(array_merge($existing_slugs, [$new_role_slug]));

    $introduced = [];
    foreach ($after as $v) {
        if (!in_array($v['pair_key'], $before_keys, true)) {
            $introduced[] = $v;
        }
    }

    return $introduced;
}

function rbac_sod_is_pair_in_baseline(int $user_id, string $role_1, string $role_2): bool
{
    if ($user_id <= 0 || !rbac_sod_table_exists('rbac_sod_baseline')) {
        return false;
    }

    $r1 = rbac_sod_normalize_role_slug($role_1);
    $r2 = rbac_sod_normalize_role_slug($role_2);
    if (strcmp($r1, $r2) > 0) {
        [$r1, $r2] = [$r2, $r1];
    }

    try {
        $db = db_open();
        $stmt = $db->prepare(
            'SELECT 1 FROM rbac_sod_baseline
             WHERE user_id = :uid AND role_1 = :r1 AND role_2 = :r2 LIMIT 1'
        );
        $stmt->execute([':uid' => $user_id, ':r1' => $r1, ':r2' => $r2]);
        $found = (bool) $stmt->fetchColumn();
        db_close($db);

        return $found;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * @return array{inserted:int, skipped:int, snapshot_time:?string}
 */
function rbac_sod_baseline_capture(bool $truncate = false): array
{
    $inserted = 0;
    $skipped = 0;
    $snapshot_time = date('Y-m-d H:i:s');

    if (!rbac_sod_table_exists('rbac_sod_baseline')) {
        return ['inserted' => 0, 'skipped' => 0, 'snapshot_time' => null];
    }

    try {
        $db = db_open();
        if ($truncate) {
            $db->exec('TRUNCATE TABLE rbac_sod_baseline');
        }

        $violations = rbac_detect_sod_violations(null);
        $ins = $db->prepare(
            'INSERT IGNORE INTO rbac_sod_baseline (user_id, role_1, role_2, snapshot_time)
             VALUES (:uid, :r1, :r2, :st)'
        );

        foreach ($violations as $v) {
            $r1 = rbac_sod_normalize_role_slug($v['role_1']);
            $r2 = rbac_sod_normalize_role_slug($v['role_2']);
            if (strcmp($r1, $r2) > 0) {
                [$r1, $r2] = [$r2, $r1];
            }
            $ins->execute([
                ':uid' => (int) $v['user_id'],
                ':r1' => $r1,
                ':r2' => $r2,
                ':st' => $snapshot_time,
            ]);
            if ($ins->rowCount() > 0) {
                $inserted++;
            } else {
                $skipped++;
            }
        }
        db_close($db);
    } catch (Throwable $e) {
        error_log('rbac_sod_baseline_capture: ' . $e->getMessage());

        return ['inserted' => -1, 'skipped' => 0, 'snapshot_time' => null];
    }

    return ['inserted' => $inserted, 'skipped' => $skipped, 'snapshot_time' => $snapshot_time];
}

/**
 * Enrich violation row with baseline / severity for reporting.
 *
 * @param array<string, mixed> $violation
 * @return array<string, mixed>
 */
function rbac_sod_enrich_violation(array $violation): array
{
    $uid = (int) ($violation['user_id'] ?? 0);
    $r1 = (string) ($violation['role_1'] ?? '');
    $r2 = (string) ($violation['role_2'] ?? '');
    $in_baseline = rbac_sod_is_pair_in_baseline($uid, $r1, $r2);

    $violation['is_baseline'] = $in_baseline;
    $violation['severity'] = $in_baseline ? 'LOW' : 'HIGH';
    $violation['classification'] = $in_baseline ? 'baseline' : 'new';

    return $violation;
}

/**
 * Detect SoD violations for one user or all users.
 *
 * @return list<array{user_id:int, role_1:string, role_2:string, description:string, scopes:list<array<string,mixed>>}>
 */
function rbac_detect_sod_violations(?int $user_id = null): array
{
    if (!rbac_sod_is_enabled()) {
        return [];
    }

    $pairs = rbac_sod_load_conflict_pairs();
    $violations = [];

    $user_ids = [];
    if ($user_id !== null && $user_id > 0) {
        $user_ids = [$user_id];
    } else {
        try {
            $db = db_open();
            $stmt = $db->query('SELECT DISTINCT user_id FROM role_scopes ORDER BY user_id');
            $user_ids = array_map('intval', $stmt ? $stmt->fetchAll(PDO::FETCH_COLUMN) : []);
            db_close($db);
        } catch (Throwable $e) {
            return [];
        }
    }

    foreach ($user_ids as $uid) {
        $assignments = get_user_assignments($uid);
        $slugs = [];
        foreach ($assignments as $a) {
            $slug = rbac_sod_normalize_role_slug((string) ($a['role'] ?? ''));
            if ($slug !== '') {
                $slugs[$slug] = true;
            }
        }
        $slug_list = array_keys($slugs);

        if (rbac_sod_user_has_bypass_role($slug_list)) {
            continue;
        }

        $n = count($slug_list);
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                $key = rbac_sod_pair_key($slug_list[$i], $slug_list[$j]);
                if ($key === null || !isset($pairs[$key])) {
                    continue;
                }
                $meta = $pairs[$key];
                $row = [
                    'user_id' => $uid,
                    'role_1' => explode('|', $key)[0],
                    'role_2' => explode('|', $key)[1],
                    'description' => is_array($meta) ? ($meta['description'] ?? 'SoD conflict') : (string) $meta,
                    'rule_severity' => is_array($meta) ? ($meta['severity'] ?? 'HIGH') : 'HIGH',
                    'pair_key' => $key,
                    'scopes' => $assignments,
                ];
                $violations[] = rbac_sod_enrich_violation($row);
            }
        }
    }

    return $violations;
}

require_once realpath(__DIR__ . '/rbac_sod_remediation.php');

/**
 * Check proposed assignment against SoD policy.
 *
 * @return array{
 *   allowed:bool,
 *   mode:string,
 *   bypass:bool,
 *   violations:list<array<string,mixed>>,
 *   introduced:list<array<string,mixed>>,
 *   has_new_violation:bool,
 *   message:?string,
 *   warning:?string
 * }
 */
function rbac_sod_format_sod_violation_message(string $new_role_slug, array $violations): string
{
    if ($violations === []) {
        return '';
    }

    $parts = [];
    foreach ($violations as $v) {
        $parts[] = sprintf(
            '%s + %s (%s)',
            $v['role_1'] ?? '',
            $v['role_2'] ?? '',
            $v['description'] ?? 'SoD conflict'
        );
    }

    return 'SoD violation introduced by assigning '
        . $new_role_slug
        . ': '
        . implode('; ', $parts);
}

function rbac_sod_validate_assignment(
    int $user_id,
    string $new_role_slug,
    int $exclude_scope_id = 0,
    string $action = 'assign',
    ?int $actor_user_id = null
): array {
    $mode = rbac_sod_get_mode();
    $result = [
        'allowed' => true,
        'mode' => $mode,
        'bypass' => false,
        'violations' => [],
        'introduced' => [],
        'has_new_violation' => false,
        'message' => null,
        'warning' => null,
    ];

    if (!rbac_sod_is_enabled() || $user_id <= 0) {
        return $result;
    }

    $new_role_slug = rbac_sod_normalize_role_slug($new_role_slug);
    if ($new_role_slug === '' || rbac_sod_role_is_exempt($new_role_slug)) {
        return $result;
    }

    $existing = rbac_sod_get_user_role_slugs($user_id, $exclude_scope_id);
    $simulated = array_values(array_unique(array_merge($existing, [$new_role_slug])));

    if (rbac_sod_user_has_bypass_role($simulated)) {
        $result['bypass'] = true;
        rbac_sod_log_violation(
            $user_id,
            $new_role_slug,
            'GLOBAL_ADMIN',
            $action,
            false,
            $actor_user_id,
            'SoD check bypassed: user has break-glass admin role'
        );

        return $result;
    }

    $introduced_raw = rbac_sod_introduced_violations($existing, $new_role_slug);
    foreach ($introduced_raw as $v) {
        $result['introduced'][] = rbac_sod_enrich_pair_violation($user_id, $v);
    }

    $after_raw = rbac_sod_violations_for_role_slugs($simulated);
    foreach ($after_raw as $v) {
        $result['violations'][] = rbac_sod_enrich_pair_violation($user_id, $v);
    }

    if ($result['violations'] === [] && $result['introduced'] === []) {
        return $result;
    }

    foreach ($result['violations'] as $v) {
        if (!($v['is_baseline'] ?? false)) {
            $result['has_new_violation'] = true;
            break;
        }
    }

    $msg = rbac_sod_format_sod_violation_message($new_role_slug, $result['introduced']);
    if ($msg === '' && $result['violations'] !== []) {
        $msg = rbac_sod_format_sod_violation_message(
            $new_role_slug,
            array_values(array_filter(
                $result['violations'],
                static fn ($v) => !($v['is_baseline'] ?? false)
            ))
        );
        if ($msg !== '') {
            $msg = 'SoD conflict state after assignment: ' . substr($msg, strpos($msg, ': ') + 2);
        }
    }
    if ($msg !== '') {
        $result['message'] = $msg;
    }

    $will_block = rbac_sod_should_block_assignment($result['violations'], $mode);

    if ($will_block) {
        $result['allowed'] = false;
        $result['message'] = ($result['message'] ?? 'SoD violation') . ' [blocked: mode=' . $mode . ']';
    } elseif ($mode === 'SOFT' && $result['introduced'] !== []) {
        $result['warning'] = $result['message'];
    } elseif ($mode === 'GRADUAL' && !$result['has_new_violation']) {
        $result['warning'] = ($result['message'] ?? '') . ' (baseline only — allowed in GRADUAL)';
    }

    $introduced_with_user = array_map(
        static fn ($v) => array_merge($v, ['user_id' => $user_id]),
        $result['introduced']
    );
    rbac_sod_remediation_ensure_from_assignment_violations($introduced_with_user);

    foreach ($result['introduced'] as $v) {
        $pair_blocked = $will_block && !($v['is_baseline'] ?? false);
        rbac_sod_log_violation(
            $user_id,
            (string) $v['role_1'],
            (string) $v['role_2'],
            $action,
            $pair_blocked,
            $actor_user_id,
            sprintf(
                '%s severity=%s is_baseline=%d mode=%s introduced=1',
                $v['description'] ?? 'SoD conflict',
                $v['severity'] ?? 'HIGH',
                ($v['is_baseline'] ?? false) ? 1 : 0,
                $mode
            )
        );
    }

    return $result;
}

function rbac_sod_log_violation(
    int $user_id,
    string $role_1,
    string $role_2,
    string $action,
    bool $enforced,
    ?int $actor_user_id = null,
    ?string $message = null
): void {
    if (!rbac_sod_table_exists('rbac_sod_violations_log')) {
        error_log(sprintf(
            '[RBAC_SOD] user=%d %s+%s action=%s enforced=%d %s',
            $user_id,
            $role_1,
            $role_2,
            $action,
            $enforced ? 1 : 0,
            $message ?? ''
        ));

        return;
    }

    $r1 = rbac_sod_normalize_role_slug($role_1);
    $r2 = rbac_sod_normalize_role_slug($role_2);
    if (strcmp($r1, $r2) > 0) {
        [$r1, $r2] = [$r2, $r1];
    }

    try {
        $db = db_open();
        $stmt = $db->prepare(
            'INSERT INTO rbac_sod_violations_log
             (user_id, role_1, role_2, action, enforced, actor_user_id, message)
             VALUES (:uid, :r1, :r2, :act, :enf, :actor, :msg)'
        );
        $stmt->execute([
            ':uid' => $user_id,
            ':r1' => $r1,
            ':r2' => $r2,
            ':act' => substr($action, 0, 32),
            ':enf' => $enforced ? 1 : 0,
            ':actor' => $actor_user_id,
            ':msg' => $message !== null ? substr($message, 0, 500) : null,
        ]);
        db_close($db);
    } catch (Throwable $e) {
        error_log('rbac_sod_log_violation: ' . $e->getMessage());
    }
}

/**
 * Apply SoD gate before persisting role_scopes (called from store layer).
 *
 * @return array{success:bool, error:?string, sod_warning:?string, sod_violations?:list}
 */
function rbac_sod_gate_save_scope(
    int $user_id,
    string $role_slug,
    int $exclude_scope_id = 0,
    string $action = 'assign',
    ?int $actor_user_id = null
): array {
    $check = rbac_sod_validate_assignment($user_id, $role_slug, $exclude_scope_id, $action, $actor_user_id);
    $sod_result = rbac_sod_format_sod_result($check);

    if (!$check['allowed']) {
        return [
            'success' => false,
            'error' => $check['message'],
            'sod_warning' => null,
            'sod_violations' => $check['violations'],
            'sod_result' => $sod_result,
            'sod_mode' => $check['mode'],
            'error_code' => 'SOD_VIOLATION',
        ];
    }

    return [
        'success' => true,
        'error' => null,
        'sod_warning' => $check['warning'],
        'sod_violations' => $check['violations'],
        'sod_result' => $sod_result,
        'sod_mode' => $check['mode'],
    ];
}
