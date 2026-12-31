<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once realpath(__DIR__ . '/rbac_unified.php');

/**
 * Canonical permission aliases (policy layer → catalog keys).
 *
 * @return array<string, string>
 */
function rbac_core_permission_aliases(): array
{
    return [
        // risk.view / view_risk are capability keys — not aliased to riskmanagement (operational module).
        'risk.edit' => 'modify_risks',
        'edit_risk' => 'modify_risks',
        'risk.create' => 'submit_risks',
        'risk.submit' => 'submit_risks',
        'risk.delete' => 'delete_risk',
        'risk.view_all' => 'view_all_risks',
        'risk.comment' => 'comment_risk_management',
    ];
}

/**
 * Catalog keys that satisfy the risk.view read capability (not riskmanagement module).
 *
 * @return list<string>
 */
function rbac_core_risk_view_catalog_keys(): array
{
    return ['risk.view', 'view_risk', 'viewrisks', 'view_all_risks'];
}

/**
 * Whether the user holds any risk read capability (capability model, not operational module).
 */
function rbac_core_can_risk_view(int $user_id): bool
{
    if ($user_id <= 0) {
        return false;
    }

    if (rbac_can($user_id, 'system_admin')) {
        return true;
    }

    require_once realpath(__DIR__ . '/rbac_scope.php');

    foreach (rbac_core_risk_view_catalog_keys() as $key) {
        if (!rbac_can($user_id, $key)) {
            continue;
        }
        if ($key === 'view_all_risks' && !rbac_scope_user_may_view_all($user_id)) {
            continue;
        }

        return true;
    }

    return false;
}

/**
 * Resolve a policy permission to the runtime catalog key.
 */
function rbac_core_resolve_permission(string $permission): string
{
    $permission = trim($permission);
    if ($permission === '') {
        return '';
    }

    $aliases = rbac_core_permission_aliases();
    if (isset($aliases[$permission])) {
        $permission = $aliases[$permission];
    }

    if (function_exists('rbac_unified_resolve_permission')) {
        return rbac_unified_resolve_permission($permission);
    }

    return $permission;
}

/**
 * Role slugs assigned to a user (from role_scopes / rbac_assignments).
 *
 * @return list<string>
 */
function rbac_get_roles(int $user_id): array
{
    if ($user_id <= 0) {
        return [];
    }

    require_once realpath(__DIR__ . '/rbac_scope.php');

    $slugs = [];
    foreach (get_user_assignments($user_id) as $assignment) {
        $slug = strtoupper(trim((string) ($assignment['role'] ?? '')));
        if ($slug !== '') {
            $slugs[$slug] = true;
        }
    }

    return array_keys($slugs);
}

/**
 * Whether the user holds any of the given role slugs (case-insensitive).
 *
 * @param list<string> $role_slugs
 */
function rbac_user_has_any_role(int $user_id, array $role_slugs): bool
{
    if ($user_id <= 0 || $role_slugs === []) {
        return false;
    }

    $want = [];
    foreach ($role_slugs as $slug) {
        $want[strtoupper(trim($slug))] = true;
    }

    foreach (rbac_get_roles($user_id) as $have) {
        if (isset($want[strtoupper($have)])) {
            return true;
        }
    }

    return false;
}

/**
 * Roles allowed to use view_all_risks as org-wide read (never RISK_OWNER).
 *
 * @return list<string>
 */
function rbac_core_view_all_whitelist_roles(): array
{
    return [
        'GLOBAL_ADMIN',
        'SYSTEM_ADMIN',
        'ADMIN',
        'RISK_MANAGER',
        'CENTER_DIRECTOR',
        'RISK_MGMT_VIEWER',
        'RISK_SUPERVISOR',
        'AUDITOR',
    ];
}

/**
 * Non-terminating permission check via unified RBAC.
 */
function rbac_core_can(int $user_id, string $permission): bool
{
    if ($user_id <= 0) {
        return false;
    }

    $permission = trim($permission);
    if ($permission === 'risk.view' || $permission === 'view_risk' || $permission === 'viewrisks') {
        return rbac_core_can_risk_view($user_id);
    }

    $key = rbac_core_resolve_permission($permission);
    if ($key === '') {
        return false;
    }

    return rbac_can($user_id, $key);
}
