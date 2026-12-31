<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/** Thrown when role-permission storage rules are violated (strict mode / cross-role guard). */
class RbacStoreException extends RuntimeException
{
}

require_once realpath(__DIR__ . '/rbac_unified.php');
require_once realpath(__DIR__ . '/rbac_sod.php');
require_once realpath(__DIR__ . '/rbac_permission_policy.php');
require_once realpath(__DIR__ . '/rbac_permission_sod.php');

/**
 * Unified RBAC persistence (phase 2): writes role_scopes + role_permissions only.
 */

function rbac_store_role_scopes_enabled(): bool
{
    return rbac_unified_table_exists('role_scopes');
}

function rbac_store_role_permissions_enabled(): bool
{
    return rbac_unified_table_exists('role_permissions') && rbac_unified_table_exists('roles');
}

function rbac_store_strict_mode_enabled(): bool
{
    return defined('RBAC_STRICT_MODE') && RBAC_STRICT_MODE;
}

function rbac_store_audit_table_exists(): bool
{
    return rbac_unified_table_exists('rbac_role_permission_audit');
}

/**
 * @return int|null roles.id
 */
function rbac_store_resolve_role_id_by_slug(string $slug): ?int
{
    $slug = trim($slug);
    if ($slug === '') {
        return null;
    }

    if (function_exists('rbac_unified_resolve_role_slug')) {
        $slug = rbac_unified_resolve_role_slug($slug);
    }

    $db = db_open();
    $stmt = $db->prepare('SELECT id FROM roles WHERE slug = :slug LIMIT 1');
    $stmt->execute([':slug' => $slug]);
    $id = $stmt->fetchColumn();
    db_close($db);

    return $id !== false ? (int) $id : null;
}

/**
 * user.role_id must store user_business_roles.value (legacy UI).
 * If it incorrectly stores roles.id, map back via legacy_business_role_value.
 */
function rbac_store_resolve_business_role_value(int $stored_role_id): int
{
    if ($stored_role_id <= 0) {
        return 0;
    }

    $db = db_open();
    $stmt = $db->prepare('SELECT 1 FROM user_business_roles WHERE value = :v LIMIT 1');
    $stmt->execute([':v' => $stored_role_id]);
    if ($stmt->fetchColumn()) {
        db_close($db);

        return $stored_role_id;
    }

    $stmt = $db->prepare(
        'SELECT legacy_business_role_value FROM roles WHERE id = :id LIMIT 1'
    );
    $stmt->execute([':id' => $stored_role_id]);
    $legacy = $stmt->fetchColumn();
    db_close($db);

    return $legacy !== false && $legacy !== null ? (int) $legacy : 0;
}

/**
 * Normalize user_business_roles.name to roles.slug form.
 */
function rbac_store_normalize_business_role_slug(string $name): string
{
    $slug = strtoupper(preg_replace('/[^A-Za-z0-9]+/', '_', trim($name)));
    if ($slug === '') {
        return '';
    }

    if (function_exists('rbac_unified_resolve_role_slug')) {
        $resolved = rbac_unified_resolve_role_slug($slug);
        if ($resolved !== '') {
            return $resolved;
        }
    }

    return $slug;
}

/**
 * @return int[] roles.id via rbac_business_role_map
 */
function rbac_store_resolve_role_ids_via_business_role_map(int $legacy_role_value): array
{
    if ($legacy_role_value <= 0 || !rbac_unified_table_exists('rbac_business_role_map')) {
        return [];
    }

    $db = db_open();
    try {
        $stmt = $db->prepare(
            'SELECT r.id FROM rbac_business_role_map m
             INNER JOIN roles r ON r.slug = m.primary_role_slug
             WHERE m.business_role_value = :legacy ORDER BY r.id ASC'
        );
        $stmt->execute([':legacy' => $legacy_role_value]);
        $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

        return array_values(array_unique($ids));
    } finally {
        db_close($db);
    }
}

function rbac_store_upsert_business_role_map(int $business_role_value, string $primary_role_slug, ?string $notes = null): void
{
    if (!rbac_unified_table_exists('rbac_business_role_map')) {
        return;
    }

    $primary_role_slug = trim($primary_role_slug);
    if ($business_role_value <= 0 || $primary_role_slug === '') {
        return;
    }

    $db = db_open();
    try {
        $stmt = $db->prepare(
            'INSERT INTO rbac_business_role_map (business_role_value, primary_role_slug, notes)
             VALUES (:v, :slug, :notes)
             ON DUPLICATE KEY UPDATE primary_role_slug = VALUES(primary_role_slug),
                 notes = COALESCE(VALUES(notes), notes)'
        );
        $stmt->execute([
            ':v' => $business_role_value,
            ':slug' => $primary_role_slug,
            ':notes' => $notes,
        ]);
    } finally {
        db_close($db);
    }
}

/**
 * Link orphan user_business_roles row to an existing roles.slug or create roles row (write path).
 *
 * @return int|null roles.id
 */
function rbac_store_ensure_business_role_linked(int $legacy_role_value): ?int
{
    if ($legacy_role_value <= 0) {
        return null;
    }

    $ids = rbac_store_resolve_role_ids_from_legacy($legacy_role_value, true);
    if ($ids !== []) {
        return $ids[0];
    }

    $map_ids = rbac_store_resolve_role_ids_via_business_role_map($legacy_role_value);
    if ($map_ids !== []) {
        return $map_ids[0];
    }

    $db = db_open();
    try {
        $stmt = $db->prepare('SELECT name FROM user_business_roles WHERE value = :v LIMIT 1');
        $stmt->execute([':v' => $legacy_role_value]);
        $name = $stmt->fetchColumn();
        if ($name === false || trim((string) $name) === '') {
            return null;
        }

        $name = trim((string) $name);
        $slug = rbac_store_normalize_business_role_slug($name);
        if ($slug === '') {
            return null;
        }

        $role_id = rbac_store_resolve_role_id_by_slug($slug);
        if ($role_id !== null) {
            rbac_store_upsert_business_role_map(
                $legacy_role_value,
                $slug,
                'auto-linked from business role name'
            );

            return $role_id;
        }

        $stmt = $db->prepare(
            'INSERT INTO roles (slug, name, legacy_business_role_value, type)
             VALUES (:slug, :name, :legacy, \'business_role\')'
        );
        $stmt->execute([
            ':slug' => $slug,
            ':name' => $name,
            ':legacy' => $legacy_role_value,
        ]);

        return (int) $db->lastInsertId();
    } catch (Throwable $e) {
        error_log('[RBAC] rbac_store_ensure_business_role_linked failed for legacy='
            . $legacy_role_value . ': ' . $e->getMessage());

        return isset($slug) && $slug !== '' ? rbac_store_resolve_role_id_by_slug($slug) : null;
    } finally {
        db_close($db);
    }
}

/**
 * @return int[] roles.id (all matches on legacy_business_role_value; optional slug fallback)
 */
function rbac_store_resolve_role_ids_from_legacy(int $legacy_role_value, bool $allow_slug_fallback = true): array
{
    if ($legacy_role_value <= 0) {
        return [];
    }

    $db = db_open();
    try {
        $stmt = $db->prepare(
            'SELECT id FROM roles WHERE legacy_business_role_value = :legacy ORDER BY id ASC'
        );
        $stmt->execute([':legacy' => $legacy_role_value]);
        $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        if ($ids !== []) {
            return array_values(array_unique($ids));
        }

        $map_ids = rbac_store_resolve_role_ids_via_business_role_map($legacy_role_value);
        if ($map_ids !== []) {
            return $map_ids;
        }

        if (!$allow_slug_fallback || rbac_store_strict_mode_enabled()) {
            return [];
        }

        $stmt = $db->prepare(
            'SELECT r.id
             FROM roles r
             INNER JOIN user_business_roles ubr ON ubr.value = :legacy
             WHERE (
                    UPPER(REPLACE(REPLACE(TRIM(ubr.name), \' \', \'_\'), \'-\', \'_\')) COLLATE utf8mb4_unicode_ci
                        = r.slug COLLATE utf8mb4_unicode_ci
                    OR (ubr.name = \'DEPARTMENT_HEAD\' AND r.slug = \'TEAM_LEAD\')
               )
             ORDER BY r.id ASC'
        );
        $stmt->execute([':legacy' => $legacy_role_value]);
        $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

        return array_values(array_unique($ids));
    } finally {
        db_close($db);
    }
}

/**
 * Read-only resolve: never throws (UI / get_responsibilities must not 500).
 *
 * @return int|null roles.id
 */
function rbac_store_resolve_role_id_for_read(int $legacy_role_value): ?int
{
    if ($legacy_role_value <= 0) {
        return null;
    }

    $db = db_open();
    try {
        $stmt = $db->prepare(
            'SELECT id FROM roles WHERE legacy_business_role_value = :legacy ORDER BY id ASC LIMIT 1'
        );
        $stmt->execute([':legacy' => $legacy_role_value]);
        $id = $stmt->fetchColumn();
        if ($id !== false) {
            return (int) $id;
        }

        if (rbac_unified_table_exists('rbac_business_role_map')) {
            $stmt = $db->prepare(
                'SELECT r.id FROM rbac_business_role_map m
                 INNER JOIN roles r ON r.slug = m.primary_role_slug
                 WHERE m.business_role_value = :legacy LIMIT 1'
            );
            $stmt->execute([':legacy' => $legacy_role_value]);
            $id = $stmt->fetchColumn();
            if ($id !== false) {
                return (int) $id;
            }
        }

        $ids = rbac_store_resolve_role_ids_from_legacy($legacy_role_value, true);

        return $ids[0] ?? null;
    } finally {
        db_close($db);
    }
}

/**
 * @throws RbacStoreException when multiple roles match, or none match on write/strict paths
 * @return int|null roles.id from user_business_roles.value
 */
function rbac_store_resolve_role_id_from_legacy(int $legacy_role_value, bool $for_write = false): ?int
{
    if (!$for_write && !rbac_store_strict_mode_enabled()) {
        return rbac_store_resolve_role_id_for_read($legacy_role_value);
    }

    $strict = $for_write || rbac_store_strict_mode_enabled();
    $ids = rbac_store_resolve_role_ids_from_legacy($legacy_role_value, !$strict);

    if (count($ids) > 1) {
        throw new RbacStoreException(
            'Ambiguous role mapping for business role_id=' . $legacy_role_value
            . ': roles.id=' . implode(',', $ids)
        );
    }

    if (count($ids) === 1) {
        return $ids[0];
    }

    if ($strict || $for_write) {
        $linked = rbac_store_ensure_business_role_linked($legacy_role_value);
        if ($linked !== null && $linked > 0) {
            return $linked;
        }

        throw new RbacStoreException(
            'No roles.id for business role_id=' . $legacy_role_value
        );
    }

    return null;
}

/**
 * @return array<int,int> roles.id => permission count
 */
function rbac_store_role_permission_counts_snapshot(): array
{
    if (!rbac_store_role_permissions_enabled()) {
        return [];
    }

    $db = db_open();
    try {
        $stmt = $db->query('SELECT role_id, COUNT(*) AS c FROM role_permissions GROUP BY role_id');
        $out = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $out[(int) $row['role_id']] = (int) $row['c'];
        }

        return $out;
    } finally {
        db_close($db);
    }
}

function rbac_store_audit_log(
    int $business_role_id,
    int $role_id,
    string $action,
    int $count_before,
    int $count_after,
    int $total_before,
    int $total_after,
    ?string $detail = null
): void {
    if (!rbac_store_audit_table_exists()) {
        return;
    }

    $updated_by = null;
    if (function_exists('get_current_user_id')) {
        $uid = (int) get_current_user_id();
        $updated_by = $uid > 0 ? $uid : null;
    }

    $db = db_open();
    try {
        $stmt = $db->prepare(
            'INSERT INTO rbac_role_permission_audit
                (business_role_id, role_id, action, count_before, count_after, total_before, total_after, updated_by, detail)
             VALUES (:br, :rid, :act, :cb, :ca, :tb, :ta, :uid, :det)'
        );
        $stmt->execute([
            ':br' => $business_role_id,
            ':rid' => $role_id,
            ':act' => $action,
            ':cb' => $count_before,
            ':ca' => $count_after,
            ':tb' => $total_before,
            ':ta' => $total_after,
            ':uid' => $updated_by,
            ':det' => $detail,
        ]);
    } catch (Throwable $e) {
        error_log('[RBAC] audit log failed: ' . $e->getMessage());
    } finally {
        db_close($db);
    }
}

/**
 * Block legacy junction writes to the read-only VIEW.
 */
function rbac_store_assert_junction_table_writable(string $table_name): void
{
    if ($table_name !== 'role_responsibilities') {
        return;
    }

    error_log('[RBAC BLOCKED] write to role_responsibilities (use rbac_store_save_role_permissions)');

    if (rbac_store_strict_mode_enabled()) {
        throw new RbacStoreException(
            'Writes to role_responsibilities are forbidden; use rbac_store_save_role_permissions()'
        );
    }
}

/**
 * @return array{success:bool, error:?string, id:?int}
 */
function rbac_store_save_scope(
    int $user_id,
    string $role_slug,
    string $scope_type,
    ?int $center_id,
    ?int $team_id,
    ?int $created_by = null,
    int $assignment_id = 0
): array {
    if ($user_id <= 0) {
        return ['success' => false, 'error' => 'Invalid user ID', 'id' => null];
    }

    if (!rbac_store_role_scopes_enabled()) {
        return ['success' => false, 'error' => 'Unified role_scopes table not available', 'id' => null];
    }

    $role_id = rbac_store_resolve_role_id_by_slug($role_slug);
    if ($role_id === null) {
        return ['success' => false, 'error' => "Unknown role: {$role_slug}", 'id' => null];
    }

    $sod = rbac_sod_gate_save_scope(
        $user_id,
        $role_slug,
        $assignment_id,
        'assign',
        $created_by
    );
    if (!$sod['success']) {
        return [
            'success' => false,
            'error' => $sod['error'],
            'id' => null,
            'sod_violations' => $sod['sod_violations'] ?? [],
        ];
    }

    try {
        $db = db_open();

        if ($assignment_id > 0) {
            $del = $db->prepare('DELETE FROM role_scopes WHERE id = :id');
            $del->execute([':id' => $assignment_id]);
        }

        $check = $db->prepare(
            'SELECT id FROM role_scopes
             WHERE user_id = :uid AND role_id = :rid AND scope_type = :st
             AND center_id <=> :cid AND team_id <=> :tid
             LIMIT 1'
        );
        $check->execute([
            ':uid' => $user_id,
            ':rid' => $role_id,
            ':st' => $scope_type,
            ':cid' => $center_id,
            ':tid' => $team_id,
        ]);
        if ($check->fetchColumn()) {
            db_close($db);

            return ['success' => false, 'error' => 'This assignment already exists', 'id' => null];
        }

        $ins = $db->prepare(
            'INSERT INTO role_scopes (user_id, role_id, scope_type, center_id, team_id, created_by)
             VALUES (:uid, :rid, :st, :cid, :tid, :by)'
        );
        $ins->execute([
            ':uid' => $user_id,
            ':rid' => $role_id,
            ':st' => $scope_type,
            ':cid' => $center_id,
            ':tid' => $team_id,
            ':by' => $created_by,
        ]);
        $new_id = (int) $db->lastInsertId();
        db_close($db);

        rbac_unified_clear_user_cache($user_id);

        $out = ['success' => true, 'error' => null, 'id' => $new_id];
        if (!empty($sod['sod_warning'])) {
            $out['sod_warning'] = $sod['sod_warning'];
            $out['sod_violations'] = $sod['sod_violations'] ?? [];
        }

        return $out;
    } catch (Exception $e) {
        if (isset($db)) {
            db_close($db);
        }

        return ['success' => false, 'error' => $e->getMessage(), 'id' => null];
    }
}

/**
 * @return array{success:bool, error:?string, user_id:int}
 */
/**
 * Remove all role_scopes for a role at a fixed org target (e.g. one team lead slot).
 *
 * @return int rows deleted
 */
function rbac_store_clear_role_scope_at(
    string $role_slug,
    string $scope_type,
    ?int $center_id,
    ?int $team_id
): int {
    if (!rbac_store_role_scopes_enabled()) {
        return 0;
    }

    $role_id = rbac_store_resolve_role_id_by_slug($role_slug);
    if ($role_id === null) {
        return 0;
    }

    try {
        $db = db_open();
        $stmt = $db->prepare(
            'DELETE FROM role_scopes
             WHERE role_id = :rid AND scope_type = :st
             AND center_id <=> :cid AND team_id <=> :tid'
        );
        $stmt->execute([
            ':rid' => $role_id,
            ':st' => $scope_type,
            ':cid' => $center_id,
            ':tid' => $team_id,
        ]);
        $count = $stmt->rowCount();
        db_close($db);

        return $count;
    } catch (Exception $e) {
        if (isset($db)) {
            db_close($db);
        }

        return 0;
    }
}

/**
 * Replace the single holder of a scoped role (unset when user_id is 0).
 *
 * @return array{success:bool, message?:string, affected:int}
 */
function rbac_store_replace_role_holder(
    string $role_slug,
    string $scope_type,
    ?int $center_id,
    ?int $team_id,
    int $user_id,
    ?int $created_by = null
): array {
    $affected = rbac_store_clear_role_scope_at($role_slug, $scope_type, $center_id, $team_id);

    if ($user_id <= 0) {
        return ['success' => true, 'affected' => $affected];
    }

    $result = rbac_store_save_scope($user_id, $role_slug, $scope_type, $center_id, $team_id, $created_by);
    if ($result['success']) {
        $affected += 1;
    }

    return [
        'success' => $result['success'],
        'message' => $result['error'] ?? null,
        'affected' => $affected,
    ];
}

function rbac_store_delete_scope(int $assignment_id): array
{
    if ($assignment_id <= 0) {
        return ['success' => false, 'error' => 'Invalid assignment ID', 'user_id' => 0];
    }

    if (!rbac_store_role_scopes_enabled()) {
        return ['success' => false, 'error' => 'Unified role_scopes table not available', 'user_id' => 0];
    }

    try {
        $db = db_open();
        $sel = $db->prepare('SELECT user_id FROM role_scopes WHERE id = :id LIMIT 1');
        $sel->execute([':id' => $assignment_id]);
        $user_id = (int) ($sel->fetchColumn() ?: 0);

        if ($user_id <= 0) {
            db_close($db);

            return ['success' => false, 'error' => 'Assignment not found', 'user_id' => 0];
        }

        $del = $db->prepare('DELETE FROM role_scopes WHERE id = :id');
        $del->execute([':id' => $assignment_id]);
        db_close($db);

        rbac_unified_clear_user_cache($user_id);

        return ['success' => true, 'error' => null, 'user_id' => $user_id];
    } catch (Exception $e) {
        if (isset($db)) {
            db_close($db);
        }

        return ['success' => false, 'error' => $e->getMessage(), 'user_id' => 0];
    }
}

/**
 * @return array<int, array<string, mixed>>
 */
function rbac_store_list_scopes(
    ?string $scope_type = null,
    ?int $center_id = null,
    ?int $team_id = null,
    ?string $role_slug = null
): array {
    if (!rbac_store_role_scopes_enabled()) {
        return [];
    }

    $where = ['1=1'];
    $params = [];

    if ($scope_type !== null && $scope_type !== '') {
        $where[] = 'rs.scope_type = :st';
        $params[':st'] = $scope_type;
    }
    if ($center_id !== null && $center_id > 0) {
        $where[] = 'rs.center_id = :cid';
        $params[':cid'] = $center_id;
    }
    if ($team_id !== null && $team_id > 0) {
        $where[] = 'rs.team_id = :tid';
        $params[':tid'] = $team_id;
    }
    if ($role_slug !== null && $role_slug !== '') {
        $variants = function_exists('rbac_unified_role_slug_variants')
            ? rbac_unified_role_slug_variants($role_slug)
            : [$role_slug];
        $placeholders = [];
        foreach ($variants as $idx => $variant) {
            $key = ':role_' . $idx;
            $placeholders[] = $key;
            $params[$key] = $variant;
        }
        $where[] = 'r.slug IN (' . implode(', ', $placeholders) . ')';
    }

    $sql = '
        SELECT rs.id, rs.user_id, r.slug AS role, rs.scope_type, rs.center_id, rs.team_id,
               u.name AS user_name, u.email
        FROM role_scopes rs
        INNER JOIN roles r ON r.id = rs.role_id
        LEFT JOIN user u ON rs.user_id = u.value
        WHERE ' . implode(' AND ', $where) . '
        ORDER BY rs.created_at DESC
    ';

    $db = db_open();
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    db_close($db);

    return $rows;
}

/**
 * @return array<int, array<string, mixed>>
 */
function rbac_store_list_all_scopes_with_names(): array
{
    if (!rbac_store_role_scopes_enabled()) {
        return [];
    }

    $db = db_open();
    $stmt = $db->query(
        'SELECT rs.*, r.slug AS role, u.name AS user_name, c.name AS center_name, t.name AS team_name
         FROM role_scopes rs
         INNER JOIN roles r ON r.id = rs.role_id
         LEFT JOIN user u ON rs.user_id = u.value
         LEFT JOIN centers c ON rs.center_id = c.id
         LEFT JOIN team t ON rs.team_id = t.value
         ORDER BY r.slug, c.name, t.name, u.name'
    );
    $rows = $stmt ? ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];
    db_close($db);

    return $rows;
}

/**
 * All permissions.key values in the catalog (cached).
 *
 * @return array<string, true>
 */
function rbac_store_permission_catalog_index(): array
{
    static $index = null;
    if ($index !== null) {
        return $index;
    }

    $index = [];
    if (!rbac_unified_table_exists('permissions')) {
        return $index;
    }

    $db = db_open();
    $stmt = $db->query('SELECT `key` FROM permissions');
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $k = (string) ($row['key'] ?? '');
        if ($k !== '') {
            $index[$k] = true;
        }
    }
    db_close($db);

    return $index;
}

/**
 * Normalize config/UI keys to catalog keys; warn on unknown (no silent misses).
 *
 * @param list<string> $keys
 * @return list<string>
 */
function rbac_store_normalize_role_permission_keys(array $keys, string $context): array
{
    $catalog = rbac_store_permission_catalog_index();
    $out = [];

    foreach ($keys as $key) {
        $raw = trim((string) $key);
        if ($raw === '') {
            continue;
        }

        $normalized = rbac_unified_resolve_permission($raw);
        if ($normalized === '') {
            error_log('[RBAC] empty permission key in ' . $context . ': ' . $raw);
            continue;
        }

        if (!isset($catalog[$normalized])) {
            $hint = $raw !== $normalized ? ' (resolved from ' . $raw . ')' : '';
            error_log('[RBAC] unknown permission key in ' . $context . ': ' . $normalized . $hint);

            continue;
        }

        $out[] = $normalized;
    }

    return array_values(array_unique($out));
}

/**
 * Role slug => permission keys that must not be dropped by business-role saves.
 *
 * @return array<string, list<string>>
 */
function rbac_store_protected_permissions_map(): array
{
    $defaults = [
        'CENTER_DIRECTOR' => [
            'vrm.template.admin',
            'vrm.assessment.view',
            'vrm.assessment.edit',
            'view_all_risks',
        ],
        'TEAM_LEAD' => [
            'assign_user',
            'view_team',
            'vrm.assessment.assign_reviewer',
            'vrm.assessment.submit_review',
        ],
        'RISK_TEAM' => [
            'vrm.assessment.assign_team_leader',
            'vrm.assessment.review',
        ],
    ];

    if (defined('RBAC_PROTECTED_PERMISSIONS') && is_array(RBAC_PROTECTED_PERMISSIONS)) {
        return RBAC_PROTECTED_PERMISSIONS;
    }

    global $rbac_protected_permissions;
    if (isset($rbac_protected_permissions) && is_array($rbac_protected_permissions)) {
        foreach ($rbac_protected_permissions as $slug => $keys) {
            if (!is_string($slug) || !is_array($keys)) {
                continue;
            }
            $defaults[$slug] = array_values(array_unique(array_merge(
                $defaults[$slug] ?? [],
                array_map('strval', $keys)
            )));
        }
    }

    return $defaults;
}

/**
 * @return list<string>
 */
function rbac_store_get_protected_permission_keys(string $role_slug): array
{
    $role_slug = trim($role_slug);
    if ($role_slug === '') {
        return [];
    }

    $map = rbac_store_protected_permissions_map();
    $keys = $map[$role_slug] ?? [];

    return rbac_store_normalize_role_permission_keys(
        array_map('strval', $keys),
        'protected_permissions:' . $role_slug
    );
}

/**
 * Re-apply protected permissions after UI save (INSERT IGNORE; same transaction).
 *
 * @return int rows inserted (0 if all already present)
 */
function rbac_store_reapply_protected_role_permissions(PDO $db, int $role_id, string $role_slug): int
{
    if ($role_id <= 0) {
        return 0;
    }

    $keys = rbac_store_get_protected_permission_keys($role_slug);
    if ($keys === []) {
        return 0;
    }

    $placeholders = implode(',', array_fill(0, count($keys), '?'));
    $stmt = $db->prepare(
        'INSERT IGNORE INTO role_permissions (role_id, permission_id)
         SELECT ?, p.id FROM permissions p WHERE p.`key` IN (' . $placeholders . ')'
    );
    $params = array_merge([$role_id], $keys);
    $stmt->execute($params);
    $inserted = (int) $stmt->rowCount();

    if ($inserted > 0) {
        error_log(sprintf(
            '[RBAC] re-applied %d protected permission(s) for role %s (roles.id=%d)',
            $inserted,
            $role_slug,
            $role_id
        ));
    }

    return $inserted;
}

/**
 * Role slug => minimum permission keys that must always be present after a business-role save.
 *
 * @return array<string, list<string>>
 */
function rbac_store_role_baseline_permissions_map(): array
{
    $defaults = [
        'CENTER_DIRECTOR' => [
            'riskmanagement',
            'view_all_risks',
            'governance',
            'manage_review_cycle',
            'risk_execution',
            'risk_governance',
            'vrm.assessment.view',
            'vrm.assessment.edit',
        ],
        'TEAM_LEAD' => [
            'assign_user',
            'view_team',
            'risk.view',
            'approve_level1',
            'vrm.assessment.assign_reviewer',
            'vrm.assessment.submit_review',
        ],
        'RISK_TEAM' => [
            'vrm.assessment.assign_team_leader',
            'vrm.assessment.review',
        ],
    ];

    if (defined('RBAC_ROLE_BASELINE_PERMISSIONS') && is_array(RBAC_ROLE_BASELINE_PERMISSIONS)) {
        return RBAC_ROLE_BASELINE_PERMISSIONS;
    }

    global $rbac_role_baseline_permissions;
    if (isset($rbac_role_baseline_permissions) && is_array($rbac_role_baseline_permissions)) {
        foreach ($rbac_role_baseline_permissions as $slug => $keys) {
            if (!is_string($slug) || !is_array($keys)) {
                continue;
            }
            $defaults[$slug] = array_values(array_unique(array_merge(
                $defaults[$slug] ?? [],
                array_map('strval', $keys)
            )));
        }
    }

    return $defaults;
}

/**
 * @return list<string>
 */
function rbac_store_get_baseline_permission_keys(string $role_slug): array
{
    $role_slug = trim($role_slug);
    if ($role_slug === '') {
        return [];
    }

    $map = rbac_store_role_baseline_permissions_map();
    $keys = $map[$role_slug] ?? [];

    return rbac_store_normalize_role_permission_keys(
        array_map('strval', $keys),
        'baseline_permissions:' . $role_slug
    );
}

/**
 * Re-apply baseline permissions after UI save (INSERT IGNORE; same transaction).
 *
 * @return int rows inserted (0 if all already present)
 */
function rbac_store_reapply_role_baseline_permissions(PDO $db, int $role_id, string $role_slug): int
{
    if ($role_id <= 0) {
        return 0;
    }

    $keys = rbac_store_get_baseline_permission_keys($role_slug);
    if ($keys === []) {
        return 0;
    }

    $placeholders = implode(',', array_fill(0, count($keys), '?'));
    $stmt = $db->prepare(
        'INSERT IGNORE INTO role_permissions (role_id, permission_id)
         SELECT ?, p.id FROM permissions p WHERE p.`key` IN (' . $placeholders . ')'
    );
    $params = array_merge([$role_id], $keys);
    $stmt->execute($params);
    $inserted = (int) $stmt->rowCount();

    if ($inserted > 0) {
        error_log(sprintf(
            '[RBAC] re-applied %d baseline permission(s) for role %s (roles.id=%d)',
            $inserted,
            $role_slug,
            $role_id
        ));
    }

    return $inserted;
}

/**
 * Role slug => maximum permission keys (whitelist) when RBAC_STRICT_MODE is enabled.
 *
 * @return array<string, list<string>>
 */
function rbac_store_role_allowed_permissions_map(): array
{
    $defaults = [
        'CENTER_DIRECTOR' => [
            'riskmanagement',
            'view_all_risks',
            'governance',
            'manage_review_cycle',
            'risk_execution',
            'risk_governance',
            'vrm.template.admin',
        ],
    ];

    if (defined('RBAC_ROLE_ALLOWED_PERMISSIONS') && is_array(RBAC_ROLE_ALLOWED_PERMISSIONS)) {
        return RBAC_ROLE_ALLOWED_PERMISSIONS;
    }

    global $rbac_role_allowed_permissions;
    if (isset($rbac_role_allowed_permissions) && is_array($rbac_role_allowed_permissions)) {
        foreach ($rbac_role_allowed_permissions as $slug => $keys) {
            if (!is_string($slug) || !is_array($keys)) {
                continue;
            }
            $defaults[$slug] = array_values(array_unique(array_merge(
                $defaults[$slug] ?? [],
                array_map('strval', $keys)
            )));
        }
    }

    return $defaults;
}

/**
 * True when config defines an explicit maximum permission key list for this role slug.
 * Roles without an entry (AUDITOR, RISK_OWNER, USER, …) use category policy only — no key whitelist trim.
 */
function rbac_store_role_has_configured_allowlist(string $role_slug): bool
{
    $role_slug = strtoupper(trim($role_slug));
    if ($role_slug === '') {
        return false;
    }

    if (function_exists('rbac_unified_resolve_role_slug')) {
        $role_slug = rbac_unified_resolve_role_slug($role_slug);
    }

    if (defined('RBAC_ROLE_ALLOWED_PERMISSIONS') && is_array(RBAC_ROLE_ALLOWED_PERMISSIONS)) {
        return isset(RBAC_ROLE_ALLOWED_PERMISSIONS[$role_slug])
            && is_array(RBAC_ROLE_ALLOWED_PERMISSIONS[$role_slug])
            && RBAC_ROLE_ALLOWED_PERMISSIONS[$role_slug] !== [];
    }

    global $rbac_role_allowed_permissions;

    return isset($rbac_role_allowed_permissions[$role_slug])
        && is_array($rbac_role_allowed_permissions[$role_slug])
        && $rbac_role_allowed_permissions[$role_slug] !== [];
}

/**
 * Effective whitelist: configured allowed + protected + baseline (never trim below floor).
 *
 * @return list<string>
 */
function rbac_store_get_allowed_permission_keys(string $role_slug): array
{
    $role_slug = trim($role_slug);
    if ($role_slug === '') {
        return [];
    }

    $map = rbac_store_role_allowed_permissions_map();
    $keys = $map[$role_slug] ?? [];

    $keys = array_merge(
        $keys,
        rbac_store_get_protected_permission_keys($role_slug),
        rbac_store_get_baseline_permission_keys($role_slug)
    );

    return rbac_store_normalize_role_permission_keys(
        array_map('strval', $keys),
        'allowed_permissions:' . $role_slug
    );
}

/**
 * Remove permissions outside the role whitelist (RBAC_STRICT_MODE only).
 *
 * @return int rows deleted
 */
function rbac_store_enforce_role_allowed_permissions(PDO $db, int $role_id, string $role_slug): int
{
    if ($role_id <= 0 || !rbac_store_strict_mode_enabled()) {
        return 0;
    }

    if (!rbac_store_role_has_configured_allowlist($role_slug)) {
        return 0;
    }

    $keys = rbac_store_get_allowed_permission_keys($role_slug);
    if ($keys === []) {
        return 0;
    }
    $allowed = array_flip($keys);

    $sel = $db->prepare(
        'SELECT rp.permission_id, p.`key` FROM role_permissions rp
         LEFT JOIN permissions p ON p.id = rp.permission_id
         WHERE rp.role_id = ?'
    );
    $sel->execute([$role_id]);
    $to_delete = [];
    while ($row = $sel->fetch(PDO::FETCH_ASSOC)) {
        $perm_key = (string) ($row['key'] ?? '');
        $resolved = $perm_key !== '' ? rbac_unified_resolve_permission($perm_key) : $perm_key;
        if (!isset($allowed[$resolved])) {
            $to_delete[] = (int) $row['permission_id'];
        }
    }

    if ($to_delete === []) {
        return 0;
    }

    $in = implode(',', array_fill(0, count($to_delete), '?'));
    $params = array_merge([$role_id], $to_delete);
    $stmt = $db->prepare(
        'DELETE FROM role_permissions WHERE role_id = ? AND permission_id IN (' . $in . ')'
    );
    $stmt->execute($params);
    $deleted = (int) $stmt->rowCount();

    if ($deleted > 0) {
        error_log(sprintf(
            '[RBAC] strict allowlist removed %d permission(s) from role %s (roles.id=%d)',
            $deleted,
            $role_slug,
            $role_id
        ));
    }

    return $deleted;
}

/**
 * Sync role_permissions from business-role editor (legacy role_id = user_business_roles.value).
 *
 * @param list<int|string> $permission_ids
 */
function rbac_store_save_role_permissions(
    int $legacy_role_id,
    bool $is_system_admin,
    bool $is_default,
    array $permission_ids
): bool {
    if (!rbac_store_role_permissions_enabled()) {
        if (rbac_store_strict_mode_enabled()) {
            throw new RbacStoreException('role_permissions table not available');
        }

        return false;
    }

    $role_id = rbac_store_resolve_role_id_from_legacy($legacy_role_id, true);

    $permission_ids = array_map('intval', array_filter($permission_ids, 'is_numeric'));

    $db_slug = db_open();
    $slugStmt = $db_slug->prepare('SELECT slug FROM roles WHERE id = :id LIMIT 1');
    $slugStmt->execute([':id' => $role_id]);
    $role_slug = (string) ($slugStmt->fetchColumn() ?: 'USER');
    db_close($db_slug);

    if (!$is_system_admin && $permission_ids !== []) {
        $permission_ids = rbac_permission_validate_for_role_save(
            $role_id,
            $role_slug,
            $legacy_role_id,
            $permission_ids,
            false
        );
    } elseif ($is_system_admin) {
        rbac_permission_validate_for_role_save(
            $role_id,
            $role_slug,
            $legacy_role_id,
            [],
            true
        );
    }

    $sod_check_ids = $permission_ids;
    if ($is_system_admin && rbac_permission_sod_applies_to_role_save($role_slug, true)) {
        $db_sod = db_open();
        $sod_check_ids = array_map('intval', $db_sod->query('SELECT id FROM permissions')->fetchAll(PDO::FETCH_COLUMN) ?: []);
        db_close($db_sod);
    }
    if ($sod_check_ids !== [] || rbac_permission_sod_applies_to_role_save($role_slug, $is_system_admin)) {
        $validated = rbac_permission_sod_validate_for_role_save(
            $role_id,
            $role_slug,
            $legacy_role_id,
            $sod_check_ids,
            $is_system_admin
        );
        if (!$is_system_admin) {
            $permission_ids = $validated;
        }
    }

    $count_before = 0;
    $count_after = 0;
    $total_before = 0;
    $total_after = 0;

    $db = db_open();

    try {
        $db->beginTransaction();

        $counts_before = [];
        $snap = $db->query('SELECT role_id, COUNT(*) AS c FROM role_permissions GROUP BY role_id');
        while ($row = $snap->fetch(PDO::FETCH_ASSOC)) {
            $counts_before[(int) $row['role_id']] = (int) $row['c'];
        }
        $count_before = $counts_before[$role_id] ?? 0;
        $total_before = array_sum($counts_before);

        $stmt = $db->prepare(
            'UPDATE roles SET is_system_admin = :admin, is_default = :def WHERE id = :id'
        );
        $stmt->execute([
            ':admin' => $is_system_admin ? 1 : 0,
            ':def' => $is_default ? 1 : 0,
            ':id' => $role_id,
        ]);

        if ($is_default) {
            $db->prepare('UPDATE roles SET is_default = 0 WHERE id != :id')
                ->execute([':id' => $role_id]);
        }

        $del = $db->prepare('DELETE FROM role_permissions WHERE role_id = :rid');
        $del->execute([':rid' => $role_id]);

        $inserted = 0;
        if ($is_system_admin) {
            $ins = $db->prepare(
                'INSERT IGNORE INTO role_permissions (role_id, permission_id)
                 SELECT :rid, p.id FROM permissions p'
            );
            $ins->execute([':rid' => $role_id]);
            $inserted = $ins->rowCount();
        } elseif ($permission_ids !== []) {
            $ins = $db->prepare(
                'INSERT IGNORE INTO role_permissions (role_id, permission_id) VALUES (:rid, :pid)'
            );
            foreach ($permission_ids as $pid) {
                $ins->execute([':rid' => $role_id, ':pid' => (int) $pid]);
                $inserted += $ins->rowCount();
            }
        }

        if (!$is_system_admin) {
            $inserted += rbac_store_reapply_protected_role_permissions($db, $role_id, $role_slug);
            $inserted += rbac_store_reapply_role_baseline_permissions($db, $role_id, $role_slug);
            rbac_store_enforce_role_allowed_permissions($db, $role_id, $role_slug);
        }

        $counts_after = [];
        $snap = $db->query('SELECT role_id, COUNT(*) AS c FROM role_permissions GROUP BY role_id');
        while ($row = $snap->fetch(PDO::FETCH_ASSOC)) {
            $counts_after[(int) $row['role_id']] = (int) $row['c'];
        }
        $count_after = $counts_after[$role_id] ?? 0;
        $total_after = array_sum($counts_after);

        foreach ($counts_before as $other_rid => $before_c) {
            if ($other_rid === $role_id) {
                continue;
            }
            $after_c = $counts_after[$other_rid] ?? 0;
            if ($before_c > 0 && $after_c === 0) {
                $msg = 'cross-role permission wipe: roles.id=' . $other_rid
                    . ' before=' . $before_c . ' after=0 saving business_role_id=' . $legacy_role_id;
                throw new RbacStoreException($msg);
            }
        }

        $expected_total = $total_before - $count_before + $count_after;
        if ($total_after < $expected_total) {
            throw new RbacStoreException(
                'role_permissions total dropped: expected>=' . $expected_total
                . ' actual=' . $total_after . ' business_role_id=' . $legacy_role_id
            );
        }

        $db->commit();

        $actor = function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;
        error_log(sprintf(
            '[RBAC] save_role_permissions business_role_id=%d roles.id=%d permissions=%d user_id=%d (was %d, total %d→%d)',
            $legacy_role_id,
            $role_id,
            $count_after,
            $actor,
            $count_before,
            $total_before,
            $total_after
        ));

        rbac_store_audit_log(
            $legacy_role_id,
            $role_id,
            'SAVE',
            $count_before,
            $count_after,
            $total_before,
            $total_after,
            'inserted=' . $inserted . ' admin=' . ($is_system_admin ? '1' : '0')
        );

        db_close($db);

        return true;
    } catch (RbacStoreException $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log('[RBAC CRITICAL] rbac_store_save_role_permissions: ' . $e->getMessage());
        rbac_store_audit_log(
            $legacy_role_id,
            $role_id ?? 0,
            'BLOCKED',
            $count_before ?? 0,
            $count_after ?? 0,
            $total_before ?? 0,
            $total_after ?? 0,
            $e->getMessage()
        );
        db_close($db);

        return false;
    } catch (Exception $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        db_close($db);
        error_log('rbac_store_save_role_permissions: ' . $e->getMessage());
        if (rbac_store_strict_mode_enabled()) {
            throw new RbacStoreException($e->getMessage(), 0, $e);
        }

        return false;
    }
}

/**
 * @return list<int>
 */
function rbac_store_get_permission_ids_for_legacy_role(int $legacy_role_id): array
{
    $role_id = rbac_store_resolve_role_id_for_read($legacy_role_id);
    if ($role_id === null) {
        return [];
    }

    $db = db_open();
    $stmt = $db->prepare(
        'SELECT permission_id FROM role_permissions WHERE role_id = :rid'
    );
    $stmt->execute([':rid' => $role_id]);
    $ids = $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [];
    db_close($db);

    return array_map('intval', $ids);
}

/**
 * Copy role_permissions (business role template) → permission_to_user for all users with that role.
 * Keeps view_user_details in sync with business_role_management.
 */
/**
 * Primary unified role slug for a business role dropdown value (user_business_roles.value).
 */
function rbac_store_get_primary_role_slug_for_business_role(int $business_role_value): ?string
{
    if ($business_role_value === 1) {
        return 'GLOBAL_ADMIN';
    }

    if ($business_role_value <= 0) {
        return 'USER';
    }

    $db = db_open();
    try {
        if (rbac_unified_table_exists('rbac_business_role_map')) {
            $stmt = $db->prepare(
                'SELECT primary_role_slug FROM rbac_business_role_map WHERE business_role_value = :v LIMIT 1'
            );
            $stmt->execute([':v' => $business_role_value]);
            $slug = $stmt->fetchColumn();
            if ($slug !== false && $slug !== null && $slug !== '') {
                return (string) $slug;
            }
        }

        $stmt = $db->prepare(
            'SELECT slug FROM roles WHERE legacy_business_role_value = :legacy ORDER BY id ASC LIMIT 1'
        );
        $stmt->execute([':legacy' => $business_role_value]);
        $slug = $stmt->fetchColumn();

        return $slug !== false && $slug !== null && $slug !== '' ? (string) $slug : null;
    } finally {
        db_close($db);
    }
}

/**
 * Expected unified role slug for a business role (or GLOBAL_ADMIN for system admins).
 */
function rbac_store_resolve_expected_primary_slug(int $business_role_value, bool $is_admin_user): ?string
{
    if ($is_admin_user || $business_role_value === 1) {
        return 'GLOBAL_ADMIN';
    }

    if ($business_role_value <= 0) {
        $business_role_value = 25;
    }

    return rbac_store_get_primary_role_slug_for_business_role($business_role_value);
}

/**
 * @return int rows deleted
 */
function rbac_store_delete_all_user_scopes(int $user_id): int
{
    if ($user_id <= 0 || !rbac_store_role_scopes_enabled()) {
        return 0;
    }

    try {
        $db = db_open();
        $stmt = $db->prepare('DELETE FROM role_scopes WHERE user_id = :uid');
        $stmt->execute([':uid' => $user_id]);
        $count = $stmt->rowCount();
        db_close($db);

        require_once realpath(__DIR__ . '/rbac_unified.php');
        rbac_unified_clear_user_cache($user_id);

        return $count;
    } catch (Exception $e) {
        if (isset($db)) {
            db_close($db);
        }

        return 0;
    }
}

/**
 * True when the user has only the default USER/GLOBAL placeholder from early provisioning.
 *
 * @param array<int, array<string, mixed>> $scopes
 */
function rbac_store_scope_is_legacy_user_placeholder(array $scopes): bool
{
    if (count($scopes) !== 1) {
        return false;
    }

    $s = $scopes[0];

    return ($s['slug'] ?? '') === 'USER'
        && ($s['scope_type'] ?? '') === 'GLOBAL'
        && empty($s['center_id'])
        && empty($s['team_id']);
}

/**
 * Align role_scopes with user.role_id / business role map (strict RBAC reads scopes only).
 *
 * When the user's primary business role changes (user.role_id), the previous primary
 * role's scopes are retired and a scope for the new primary role is provisioned, so
 * the effective permission set always matches the configured role. Other manually
 * assigned scopes (access_control_management) are preserved.
 */
function rbac_store_reconcile_primary_scope_from_business_role(
    int $user_id,
    int $business_role_value,
    bool $is_admin_user,
    ?int $created_by = null,
    int $previous_business_role_value = 0,
    bool $previous_is_admin_user = false
): void {
    if ($user_id <= 0 || !rbac_store_role_scopes_enabled()) {
        return;
    }

    require_once realpath(__DIR__ . '/rbac_unified.php');

    if ($business_role_value <= 0 && !$is_admin_user) {
        $business_role_value = 25;
        $db = db_open();
        $stmt = $db->prepare(
            'UPDATE `user` SET `role_id` = :rid WHERE `value` = :uid AND (`role_id` IS NULL OR `role_id` = 0)'
        );
        $stmt->execute([':rid' => $business_role_value, ':uid' => $user_id]);
        db_close($db);
    }

    $expected = rbac_store_resolve_expected_primary_slug($business_role_value, $is_admin_user);
    if ($expected === null) {
        error_log('[RBAC] reconcile: no role slug for business_role_value=' . $business_role_value);

        return;
    }

    $scopes = rbac_unified_load_user_scopes($user_id);
    foreach ($scopes as $s) {
        if (($s['slug'] ?? '') === $expected) {
            return;
        }
    }

    // Determine the previous primary role slug so its scopes can be retired when the
    // primary business role changes. Without this, the user keeps the old role's
    // permission set (stale permissions) and never inherits the new role's.
    $previous_expected = null;
    if ($previous_is_admin_user || $previous_business_role_value > 0) {
        $previous_expected = rbac_store_resolve_expected_primary_slug(
            $previous_business_role_value,
            $previous_is_admin_user
        );
    }

    // The default USER/GLOBAL placeholder is not a real role assignment; drop it so
    // it is replaced below instead of lingering and leaking USER permissions.
    if (rbac_store_scope_is_legacy_user_placeholder($scopes)) {
        rbac_store_delete_all_user_scopes($user_id);
        $scopes = [];
        rbac_unified_clear_user_cache($user_id);
    }

    if ($scopes === []) {
        $result = rbac_store_save_scope($user_id, $expected, 'GLOBAL', null, null, $created_by);
        if (!$result['success']) {
            error_log('[RBAC] provision failed user_id=' . $user_id . ': ' . ($result['error'] ?? 'unknown'));
        }
        rbac_unified_clear_user_cache($user_id);

        return;
    }

    // An admin user (ROLE_ADMIN / legacy user.admin) must always carry the
    // GLOBAL_ADMIN scope, even when they already hold other role scopes
    // (e.g. TEAM_LEAD / CENTER_DIRECTOR). Otherwise, under RBAC_UNIFIED_STRICT
    // the legacy user.admin column no longer grants any capability and the
    // user silently loses admin powers.
    if ($expected === 'GLOBAL_ADMIN') {
        $result = rbac_store_save_scope($user_id, $expected, 'GLOBAL', null, null, $created_by);
        if (!$result['success']) {
            error_log('[RBAC] reconcile failed to add GLOBAL_ADMIN user_id=' . $user_id . ': ' . ($result['error'] ?? 'unknown'));
        }
        rbac_unified_clear_user_cache($user_id);

        // Continue so a role downgrade also retires the previous admin scope.
    } elseif ($previous_expected !== null) {
        // The user's primary business role changed (or its scope was missing).
        // Provision the new primary scope BEFORE retiring the old one so SoD
        // checks evaluate the resulting combination and a failure leaves the
        // previous role intact (fail-safe, no lock-out).
        $added = false;
        $result = rbac_store_save_scope($user_id, $expected, 'GLOBAL', null, null, $created_by);
        if ($result['success']) {
            $added = true;
            error_log('[RBAC] reconciled role_scopes user_id=' . $user_id . ' to ' . $expected);
        } else {
            error_log('[RBAC] reconcile failed to add primary scope ' . $expected . ' user_id=' . $user_id
                . ': ' . ($result['error'] ?? 'unknown'));
        }
        rbac_unified_clear_user_cache($user_id);

        if (!$added) {
            return;
        }
    } else {
        // No previous primary role known (e.g. legacy user edited for the first
        // time). Preserve manually assigned scopes and just add the primary role.
        $result = rbac_store_save_scope($user_id, $expected, 'GLOBAL', null, null, $created_by);
        if (!$result['success']) {
            error_log('[RBAC] reconcile failed to add primary scope ' . $expected . ' user_id=' . $user_id
                . ': ' . ($result['error'] ?? 'unknown'));
        }
        rbac_unified_clear_user_cache($user_id);
    }

    // Retire the previous primary role's scopes (all scope types) so the user no
    // longer retains the old role's permissions. Never remove other manually
    // assigned scopes (access_control_management).
    if ($previous_expected !== null && $previous_expected !== $expected) {
        $previous_role_id = rbac_store_resolve_role_id_by_slug($previous_expected);
        if ($previous_role_id !== null) {
            $db = db_open();
            $del = $db->prepare('DELETE FROM role_scopes WHERE user_id = :uid AND role_id = :rid');
            $del->execute([':uid' => $user_id, ':rid' => $previous_role_id]);
            $removed = $del->rowCount();
            db_close($db);
            if ($removed > 0) {
                error_log('[RBAC] reconcile removed ' . $removed . ' scope(s) of previous primary role '
                    . $previous_expected . ' user_id=' . $user_id);
            }
            rbac_unified_clear_user_cache($user_id);
        }
    }
}

/**
 * Assign default role_scopes for a new or legacy user (required under RBAC_UNIFIED_STRICT).
 */
function rbac_store_provision_user_rbac_assignment(
    int $user_id,
    int $business_role_value,
    bool $is_admin_user,
    ?int $created_by = null,
    int $previous_business_role_value = 0,
    bool $previous_is_admin_user = false
): void {
    if ($user_id <= 0 || !rbac_store_role_scopes_enabled()) {
        return;
    }

    rbac_store_reconcile_primary_scope_from_business_role(
        $user_id,
        $business_role_value,
        $is_admin_user,
        $created_by,
        $previous_business_role_value,
        $previous_is_admin_user
    );

    rbac_store_sync_primary_team_scopes_to_membership($user_id, $business_role_value, $is_admin_user, $created_by);
}

/**
 * Re-point membership-bound TEAM scopes (e.g. RISK_OWNER) to the user's current
 * team membership (user_to_team). This keeps RBAC role scope in sync with the
 * teams configured on the user edit page (view_user_details.php).
 *
 * Only the user's primary business-role slug is reconciled; admin users are
 * skipped (their scope is GLOBAL).
 */
function rbac_store_sync_primary_team_scopes_to_membership(
    int $user_id,
    int $business_role_value,
    bool $is_admin_user,
    ?int $created_by = null
): void {
    if ($user_id <= 0 || !rbac_store_role_scopes_enabled()) {
        return;
    }

    if ($is_admin_user || $business_role_value === 1) {
        return;
    }

    $slug = rbac_store_resolve_expected_primary_slug($business_role_value, false);
    if ($slug === null || $slug === 'GLOBAL_ADMIN') {
        return;
    }

    if (!function_exists('get_user_teams')) {
        require_once realpath(__DIR__ . '/functions.php');
    }
    $membership_team_ids = array_map('intval', (array) get_user_teams($user_id));
    $membership_team_ids = array_values(array_unique(array_filter($membership_team_ids)));

    $role_id = rbac_store_resolve_role_id_by_slug($slug);
    if ($role_id === null) {
        return;
    }

    $db = db_open();

    try {
        // Team-id => center-id from the team table (teams 1 & 2 both live in center 1).
        $team_to_center = [];
        if (!empty($membership_team_ids)) {
            $in = implode(',', $membership_team_ids);
            $stmt = $db->query("SELECT `value` AS team_id, `center_id` FROM `team` WHERE `value` IN ({$in})");
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $team_to_center[(int) $row['team_id']] = (int) ($row['center_id'] ?? 0);
            }
        }

        // Existing TEAM scopes for this role (with their primary keys).
        $stmt = $db->prepare(
            'SELECT id, center_id, team_id FROM role_scopes WHERE user_id = :uid AND role_id = :rid AND scope_type = \'TEAM\''
        );
        $stmt->execute([':uid' => $user_id, ':rid' => $role_id]);
        $existing_scopes = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $seen_teams = [];

        foreach ($existing_scopes as $s) {
            $existing_id = (int) $s['id'];
            $existing_team = (int) ($s['team_id'] ?? 0);

            if ($existing_team > 0 && in_array($existing_team, $membership_team_ids, true)) {
                // Already aligned; make sure center_id is correct too.
                $center = $team_to_center[$existing_team] ?? 0;
                if ((int) ($s['center_id'] ?? 0) !== $center) {
                    $upd = $db->prepare('UPDATE role_scopes SET center_id = :cid WHERE id = :id');
                    $upd->execute([':cid' => $center > 0 ? $center : null, ':id' => $existing_id]);
                }
                $seen_teams[] = $existing_team;
            } else {
                // Stale TEAM scope (team no longer in membership, or empty) — remove it.
                $del = $db->prepare('DELETE FROM role_scopes WHERE id = :id');
                $del->execute([':id' => $existing_id]);
            }
        }

        // Add a TEAM scope for any membership team that lacks one for this role.
        foreach ($membership_team_ids as $team_id) {
            if (in_array($team_id, $seen_teams, true)) {
                continue;
            }
            $center = $team_to_center[$team_id] ?? 0;
            $ins = $db->prepare(
                'INSERT INTO role_scopes (user_id, role_id, scope_type, center_id, team_id, created_by)
                 VALUES (:uid, :rid, \'TEAM\', :cid, :tid, :by)'
            );
            $ins->execute([
                ':uid' => $user_id,
                ':rid' => $role_id,
                ':cid' => $center > 0 ? $center : null,
                ':tid' => $team_id,
                ':by' => $created_by,
            ]);
        }
    } catch (Exception $e) {
        error_log('[RBAC] sync primary team scopes failed user_id=' . $user_id . ': ' . $e->getMessage());
    } finally {
        db_close($db);
    }

    require_once realpath(__DIR__ . '/rbac_unified.php');
    rbac_unified_clear_user_cache($user_id);
}

function rbac_store_sync_users_permissions_from_business_role(int $legacy_role_id, bool $is_system_admin): void
{
    if ($legacy_role_id <= 0) {
        return;
    }

    if ($is_system_admin) {
        if (!function_exists('get_possible_permission_ids')) {
            require_once realpath(__DIR__ . '/permissions.php');
        }
        $permission_ids = get_possible_permission_ids();
    } else {
        $permission_ids = rbac_store_get_permission_ids_for_legacy_role($legacy_role_id);
    }

    if ($permission_ids === []) {
        return;
    }

    if (!function_exists('update_permissions')) {
        require_once realpath(__DIR__ . '/functions.php');
    }

    $db = db_open();
    $stmt = $db->prepare('SELECT `value` FROM `user` WHERE `role_id` = :rid');
    $stmt->execute([':rid' => $legacy_role_id]);
    $user_ids = $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [];
    db_close($db);

    foreach ($user_ids as $uid) {
        $uid = (int) $uid;
        if ($uid <= 0) {
            continue;
        }
        update_permissions($uid, $permission_ids);
    }

    if (isset($_SESSION['uid']) && in_array((int) $_SESSION['uid'], array_map('intval', $user_ids), true)) {
        refresh_permissions_in_sessions_of_user((int) $_SESSION['uid']);
    }
}

/**
 * Permission IDs for keys in the permissions catalog.
 *
 * @param list<string> $keys
 * @return list<int>
 */
function rbac_store_permission_ids_from_keys(array $keys): array
{
    $keys = array_values(array_unique(array_filter(array_map('strval', $keys))));
    if ($keys === []) {
        return [];
    }

    $db = db_open();
    $placeholders = implode(',', array_fill(0, count($keys), '?'));
    $stmt = $db->prepare(
        'SELECT id FROM permissions WHERE `key` IN (' . $placeholders . ')'
    );
    $stmt->execute($keys);
    $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    db_close($db);

    return $ids;
}

/**
 * Permission IDs for user edit UI — union of per-user grants and role/effective RBAC (not role template only).
 *
 * @return list<int>
 */
function rbac_store_get_permission_ids_for_user_edit(int $user_id): array
{
    if ($user_id <= 0) {
        return [];
    }

    if (!function_exists('get_permission_ids_of_user')) {
        require_once realpath(__DIR__ . '/permissions.php');
    }

    $ids = array_map('intval', get_permission_ids_of_user($user_id));

    $db = db_open();
    $stmt = $db->prepare('SELECT role_id, admin FROM user WHERE value = :uid LIMIT 1');
    $stmt->execute([':uid' => $user_id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    db_close($db);

    if (!$row) {
        return array_values(array_unique($ids));
    }

    $business_role = rbac_store_resolve_business_role_value((int) $row['role_id']);
    if ($business_role > 0 && rbac_store_role_permissions_enabled()) {
        if (!empty($row['admin'])) {
            if (!function_exists('get_possible_permission_ids')) {
                require_once realpath(__DIR__ . '/permissions.php');
            }

            return array_map('intval', get_possible_permission_ids());
        }

        $ids = array_merge($ids, rbac_store_get_permission_ids_for_legacy_role($business_role));

        if (defined('RBAC_UNIFIED_STRICT') && RBAC_UNIFIED_STRICT) {
            require_once realpath(__DIR__ . '/rbac_unified.php');
            $ids = array_merge($ids, rbac_store_permission_ids_from_keys(
                array_keys(rbac_unified_permission_set($user_id))
            ));
        }
    }

    return array_values(array_unique(array_filter($ids)));
}

/**
 * Whether roles table has is_active / is_assignable / type columns (migration 109+).
 */
function rbac_store_roles_have_assignable_metadata(): bool
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }

    if (!rbac_unified_table_exists('roles')) {
        $cached = false;

        return false;
    }

    $db = db_open();
    $stmt = $db->query(
        "SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'roles'
           AND COLUMN_NAME IN ('is_assignable', 'is_active', 'type')"
    );
    $count = $stmt ? (int) $stmt->fetchColumn() : 0;
    db_close($db);

    $cached = $count >= 3;

    return $cached;
}

/**
 * Roles available in scope assignment UI (slug => label).
 * Prefer is_assignable + is_active; include business_role and legacy scope slugs.
 *
 * @return array<string, string>
 */
function rbac_store_get_assignable_roles(): array
{
    if (!rbac_store_role_permissions_enabled()) {
        error_log('[RBAC] get_assignable_roles: role_permissions/roles unavailable');

        return [];
    }

    $legacy_slugs = [
        'GLOBAL_ADMIN', 'SYSTEM_ADMIN', 'CENTER_DIRECTOR', 'TEAM_LEAD',
        'RISK_SUPERVISOR', 'RISK_MGMT_VIEWER', 'AUDITOR',
        'RISK_MANAGER', 'RISK_COORDINATOR', 'RISK_OWNER', 'ASSET_OWNER', 'RISK_ANALYST',
    ];
    $placeholders = implode(',', array_fill(0, count($legacy_slugs), '?'));

    $db = db_open();
    if (rbac_store_roles_have_assignable_metadata()) {
        $stmt = $db->prepare(
            "SELECT slug, name FROM roles
             WHERE slug IN ({$placeholders})
               AND is_active = 1 AND is_assignable = 1
             ORDER BY name ASC"
        );
        $stmt->execute($legacy_slugs);
    } else {
        $stmt = $db->prepare(
            "SELECT slug, name FROM roles
             WHERE slug IN ({$placeholders})
             ORDER BY name ASC"
        );
        $stmt->execute($legacy_slugs);
    }

    $out = [];
    foreach ($stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
        $slug = (string) ($row['slug'] ?? '');
        if ($slug !== '') {
            $out[$slug] = (string) ($row['name'] ?? $slug);
        }
    }
    db_close($db);

    foreach (['TEAM_LEAD', 'CENTER_DIRECTOR'] as $required) {
        if (!isset($out[$required])) {
            $rid = rbac_store_resolve_role_id_by_slug($required);
            if ($rid !== null) {
                $db2 = db_open();
                $s = $db2->prepare('SELECT name FROM roles WHERE id = :id LIMIT 1');
                $s->execute([':id' => $rid]);
                $name = $s->fetchColumn();
                db_close($db2);
                $out[$required] = $name !== false ? (string) $name : $required;
                error_log('[RBAC] get_assignable_roles: merged missing slug ' . $required);
            }
        }
    }

    error_log('[RBAC] get_assignable_roles returned ' . count($out) . ' roles: ' . implode(', ', array_keys($out)));

    return $out;
}

/**
 * @return array{is_system_admin:bool, is_default:bool}|null
 */
function rbac_store_get_role_meta_by_legacy(int $legacy_role_id): ?array
{
    $role_id = rbac_store_resolve_role_id_for_read($legacy_role_id);
    if ($role_id === null) {
        return null;
    }

    $db = db_open();
    $stmt = $db->prepare(
        'SELECT is_system_admin, is_default FROM roles WHERE id = :id LIMIT 1'
    );
    $stmt->execute([':id' => $role_id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    if (!$row) {
        return null;
    }

    return [
        'is_system_admin' => !empty($row['is_system_admin']),
        'is_default' => !empty($row['is_default']),
    ];
}
