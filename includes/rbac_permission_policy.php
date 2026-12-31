<?php

declare(strict_types=1);

/**
 * Semantic RBAC: permission categories and role → allowed-category policy.
 */

require_once realpath(__DIR__ . '/rbac_unified.php');

/** @return array<string, list<string>|string> slug => categories or ALL */
function rbac_permission_policy_map(): array
{
    static $map = null;
    if ($map !== null) {
        return $map;
    }

    if (defined('RBAC_ROLE_PERMISSION_POLICY') && is_array(RBAC_ROLE_PERMISSION_POLICY)) {
        $map = RBAC_ROLE_PERMISSION_POLICY;

        return $map;
    }

    $map = [
        'GLOBAL_ADMIN' => ['ALL'],
        'SYSTEM_ADMIN' => ['ALL'],
        'ADMIN' => ['ALL'],
        'CENTER_DIRECTOR' => ['RISK', 'USER', 'AI_CLASSIFICATION'],
        'TEAM_LEAD' => ['USER', 'AI_CLASSIFICATION'],
        'DEPARTMENT_HEAD' => ['USER', 'AI_CLASSIFICATION'],
        'RISK_SUPERVISOR' => ['RISK', 'AI_CLASSIFICATION'],
        'RISK_MANAGER' => ['RISK', 'USER', 'AI_CLASSIFICATION'],
        'RISK_COORDINATOR' => ['RISK', 'USER', 'AI_CLASSIFICATION'],
        'RISK_OWNER' => ['RISK', 'USER', 'AI_CLASSIFICATION'],
        'RISK_MGMT_VIEWER' => ['RISK', 'USER', 'AI_CLASSIFICATION'],
        'USER' => ['USER', 'AI_CLASSIFICATION'],
    ];

    return $map;
}

function rbac_permission_policy_categories_for_slug(string $slug): ?array
{
    $slug = strtoupper(trim($slug));
    $map = rbac_permission_policy_map();

    $resolvePolicy = static function ($policy): ?array {
        if ($policy === 'ALL' || (is_array($policy) && in_array('ALL', $policy, true))) {
            return null;
        }

        return array_values(array_map('strtoupper', (array) $policy));
    };

    if (isset($map[$slug])) {
        return $resolvePolicy($map[$slug]);
    }

    // Case-insensitive match (config may use risk_reviewer_l1 vs RISK_REVIEWER_L1).
    foreach ($map as $key => $policy) {
        if (strtoupper((string) $key) === $slug) {
            return $resolvePolicy($policy);
        }
    }

    if (isset($map['DEFAULT'])) {
        return $resolvePolicy($map['DEFAULT']);
    }

    if (str_contains($slug, 'RISK')) {
        return ['RISK', 'USER', 'AI_CLASSIFICATION'];
    }
    if (str_contains($slug, 'ADMIN')) {
        return null;
    }

    // Custom / newly created business roles (slug not in RBAC_ROLE_PERMISSION_POLICY).
    return ['RISK', 'USER', 'AI_CLASSIFICATION'];
}

function rbac_permission_infer_category_from_key(string $key): string
{
    $k = strtolower(trim($key));

    if (in_array($k, ['system_admin', 'system.admin'], true) || str_starts_with($k, 'system.')) {
        return 'SYSTEM';
    }
    if (str_starts_with($k, 'admin.') || $k === 'admin_manage') {
        return 'ADMIN';
    }

    $riskPrefixes = ['risk.', 'risk_', 'vrm.', 'vrm_', 'third_party_risk', 'review_cycle', 'governance'];
    foreach ($riskPrefixes as $prefix) {
        if (str_starts_with($k, $prefix)) {
            return 'RISK';
        }
    }

    $riskKeys = [
        'riskmanagement', 'governance', 'submit_risks', 'modify_risks', 'close_risks',
        'plan_mitigations', 'accept_mitigation', 'view_all_risks', 'risk_governance',
        'risk_reporting', 'risk_execution', 'risk_execution_limited', 'compliance',
        'reporting.view', 'reporting_admin_access', 'ai_access', 'assessments',
    ];
    if (in_array($k, $riskKeys, true)) {
        return 'RISK';
    }

    if (preg_match('/^(review_|approve_|modify_|delete_|add_new_|create_|update_)/', $k)) {
        return 'RISK';
    }

    return 'USER';
}

function rbac_permission_categories_column_exists(): bool
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    if (!rbac_unified_table_exists('permissions')) {
        $cache = false;

        return false;
    }
    $db = db_open();
    $stmt = $db->query(
        "SELECT 1 FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'permissions' AND COLUMN_NAME = 'category'
         LIMIT 1"
    );
    $cache = (bool) $stmt->fetchColumn();
    db_close($db);

    return $cache;
}

/**
 * @param list<int> $permission_ids
 * @return array<int,string> permission_id => category
 */
function rbac_permission_categories_by_ids(array $permission_ids): array
{
    $permission_ids = array_values(array_unique(array_filter(array_map('intval', $permission_ids))));
    if ($permission_ids === []) {
        return [];
    }

    $db = db_open();
    $hasCol = rbac_permission_categories_column_exists();
    $placeholders = implode(',', array_fill(0, count($permission_ids), '?'));
    $sql = $hasCol
        ? "SELECT id, `key`, COALESCE(NULLIF(TRIM(category), ''), 'USER') AS category FROM permissions WHERE id IN ($placeholders)"
        : "SELECT id, `key` FROM permissions WHERE id IN ($placeholders)";
    $stmt = $db->prepare($sql);
    $stmt->execute($permission_ids);
    $out = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $id = (int) $row['id'];
        $cat = $hasCol
            ? strtoupper((string) $row['category'])
            : rbac_permission_infer_category_from_key((string) $row['key']);
        $out[$id] = $cat;
    }
    db_close($db);

    return $out;
}

function rbac_permission_violation_log_exists(): bool
{
    return rbac_unified_table_exists('rbac_permission_violation_log');
}

function rbac_permission_log_violation(
    int $roles_id,
    ?int $business_role_id,
    int $permission_id,
    string $reason,
    string $violation_type = 'POLICY',
    ?int $permission_id_2 = null
): void {
    if (!rbac_permission_violation_log_exists()) {
        error_log('[RBAC ' . $violation_type . '] ' . $reason . " role_id=$roles_id permission_id=$permission_id");

        return;
    }

    $attempted_by = null;
    if (function_exists('get_current_user_id')) {
        $uid = (int) get_current_user_id();
        $attempted_by = $uid > 0 ? $uid : null;
    }

    $has_type = rbac_permission_violation_log_has_type_column();

    $db = db_open();
    try {
        if ($has_type) {
            $stmt = $db->prepare(
                'INSERT INTO rbac_permission_violation_log
                    (role_id, business_role_id, permission_id, permission_id_2, violation_type, reason, attempted_by)
                 VALUES (:rid, :br, :pid, :pid2, :vtype, :reason, :uid)'
            );
            $stmt->execute([
                ':rid' => $roles_id,
                ':br' => $business_role_id,
                ':pid' => $permission_id,
                ':pid2' => $permission_id_2,
                ':vtype' => $violation_type,
                ':reason' => mb_substr($reason, 0, 512),
                ':uid' => $attempted_by,
            ]);
        } else {
            $stmt = $db->prepare(
                'INSERT INTO rbac_permission_violation_log
                    (role_id, business_role_id, permission_id, reason, attempted_by)
                 VALUES (:rid, :br, :pid, :reason, :uid)'
            );
            $stmt->execute([
                ':rid' => $roles_id,
                ':br' => $business_role_id,
                ':pid' => $permission_id,
                ':reason' => mb_substr($reason, 0, 512) . ($violation_type !== 'POLICY' ? ' [' . $violation_type . ']' : ''),
                ':uid' => $attempted_by,
            ]);
        }
    } catch (Throwable $e) {
        error_log('[RBAC policy] violation log failed: ' . $e->getMessage());
    } finally {
        db_close($db);
    }
}

function rbac_permission_violation_log_has_type_column(): bool
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    if (!rbac_permission_violation_log_exists()) {
        $cache = false;

        return false;
    }
    $db = db_open();
    $stmt = $db->query(
        "SELECT 1 FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'rbac_permission_violation_log'
           AND COLUMN_NAME = 'violation_type' LIMIT 1"
    );
    $cache = (bool) $stmt->fetchColumn();
    db_close($db);

    return $cache;
}

function rbac_permission_auto_filter_enabled(): bool
{
    return defined('RBAC_AUTO_FILTER_INVALID') && RBAC_AUTO_FILTER_INVALID;
}

/**
 * SYSTEM/ADMIN categories may only be assigned to GLOBAL_ADMIN (and ALL-policy roles).
 */
function rbac_permission_is_global_admin_slug(string $slug): bool
{
    return in_array(strtoupper($slug), ['GLOBAL_ADMIN', 'SYSTEM_ADMIN', 'ADMIN'], true);
}

/**
 * Validate and optionally filter permission IDs for a role save.
 *
 * @param list<int> $permission_ids
 * @return list<int>
 * @throws RbacStoreException
 */
function rbac_permission_validate_for_role_save(
    int $roles_id,
    string $role_slug,
    ?int $business_role_id,
    array $permission_ids,
    bool $is_system_admin
): array {
    if ($is_system_admin && !rbac_permission_is_global_admin_slug($role_slug)) {
        $reason = 'is_system_admin flag only allowed for GLOBAL_ADMIN roles, got slug=' . $role_slug;
        rbac_permission_log_violation($roles_id, $business_role_id, 0, $reason);
        throw new RbacStoreException($reason);
    }

    $allowed = rbac_permission_policy_categories_for_slug($role_slug);
    if ($allowed === null) {
        return $permission_ids;
    }

    $categories = rbac_permission_categories_by_ids($permission_ids);
    $valid = [];
    $autoFilter = rbac_permission_auto_filter_enabled();
    $strict = rbac_store_strict_mode_enabled();

    foreach ($permission_ids as $pid) {
        $pid = (int) $pid;
        if ($pid <= 0) {
            continue;
        }
        $cat = $categories[$pid] ?? 'USER';

        if (in_array($cat, ['SYSTEM', 'ADMIN'], true) && !rbac_permission_is_global_admin_slug($role_slug)) {
            $reason = sprintf(
                '%s permission id=%d (%s) only allowed for GLOBAL_ADMIN, role slug=%s',
                $cat,
                $pid,
                $cat,
                $role_slug
            );
            rbac_permission_log_violation($roles_id, $business_role_id, $pid, $reason);
            if ($autoFilter && !$strict) {
                continue;
            }
            throw new RbacStoreException($reason);
        }

        if (!in_array($cat, $allowed, true)) {
            $reason = sprintf(
                'permission id=%d category=%s not allowed for role %s (allowed: %s)',
                $pid,
                $cat,
                $role_slug,
                implode(',', $allowed)
            );
            rbac_permission_log_violation($roles_id, $business_role_id, $pid, $reason);
            if ($autoFilter && !$strict) {
                continue;
            }
            throw new RbacStoreException($reason);
        }

        $valid[] = $pid;
    }

    return array_values(array_unique($valid));
}

/**
 * UI/API: which permission IDs are disallowed for a business role template.
 *
 * @return array{allowed_categories: list<string>, invalid: array<int, array{category: string, reason: string}>}
 */
function rbac_permission_policy_status_for_legacy_role(int $legacy_role_id): array
{
    $invalid = [];
    $slug = 'USER';
    $allowed = ['USER'];

    if (!function_exists('rbac_store_resolve_role_id_for_read')) {
        require_once realpath(__DIR__ . '/rbac_unified_store.php');
    }

    try {
        $roles_id = rbac_store_resolve_role_id_for_read($legacy_role_id);
        if ($roles_id === null) {
            return ['allowed_categories' => $allowed, 'invalid' => $invalid, 'role_slug' => $slug];
        }
        $db = db_open();
        $stmt = $db->prepare('SELECT slug FROM roles WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $roles_id]);
        $slug = (string) ($stmt->fetchColumn() ?: 'USER');
        db_close($db);

        $policyAllowed = rbac_permission_policy_categories_for_slug($slug);
        $allowed = $policyAllowed ?? ['ALL'];

        $db = db_open();
        $hasCol = rbac_permission_categories_column_exists();
        $sql = $hasCol
            ? 'SELECT id, `key`, COALESCE(NULLIF(TRIM(category), \'\'), \'USER\') AS category FROM permissions'
            : 'SELECT id, `key` FROM permissions';
        $stmt = $db->query($sql);
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $pid = (int) $row['id'];
            $cat = $hasCol
                ? strtoupper((string) $row['category'])
                : rbac_permission_infer_category_from_key((string) $row['key']);

            if ($policyAllowed === null) {
                continue;
            }

            if (in_array($cat, ['SYSTEM', 'ADMIN'], true) && !rbac_permission_is_global_admin_slug($slug)) {
                $invalid[$pid] = [
                    'category' => $cat,
                    'reason' => 'Not allowed for this role (' . $cat . ' permissions require GLOBAL_ADMIN)',
                ];
                continue;
            }

            if (!in_array($cat, $policyAllowed, true)) {
                $invalid[$pid] = [
                    'category' => $cat,
                    'reason' => 'Not allowed for this role',
                ];
            }
        }
        db_close($db);

        $template_ids = rbac_store_get_permission_ids_for_legacy_role($legacy_role_id);
        foreach ($template_ids as $tid) {
            unset($invalid[(int) $tid]);
        }
    } catch (Throwable $e) {
        error_log('[RBAC policy] status_for_legacy_role: ' . $e->getMessage());
    }

    return [
        'allowed_categories' => $allowed,
        'invalid' => $invalid,
        'role_slug' => $slug,
    ];
}
