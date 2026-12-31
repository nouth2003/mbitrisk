<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/api_rbac.php'));
require_once(realpath(__DIR__ . '/permissions.php'));
require_once(realpath(__DIR__ . '/rbac_unified.php'));
require_once(realpath(__DIR__ . '/rbac_legacy_bridge.php'));

/**
 * API: require module permission or exit with 403 JSON.
 * Alias for api_rbac_require() — use on all mutating JSON endpoints.
 */
function rbac_api_require_permission(string $permission, string $message = 'Forbidden'): void
{
    $uid = api_rbac_user_id();
    if ($uid <= 0) {
        api_rbac_unauthorized('Authentication required.', $permission);
    }
    if (!rbac_can($uid, $permission)) {
        api_rbac_forbidden($message, $permission);
    }
}

/**
 * API: check module permission (non-terminating).
 */
function rbac_api_can(string $permission): bool
{
    return api_rbac_can($permission);
}

/**
 * Page: require permission or redirect to login (enforce_permission).
 */
function rbac_page_require_permission(string $permission): void
{
    enforce_permission($permission);
}

/**
 * Page: check permission without redirect.
 */
function rbac_page_can(string $permission): bool
{
    return check_permission($permission);
}

/**
 * Risk submit: RBAC module gate (riskmanagement + submit_risks).
 */
function rbac_user_can_submit_risks(int $user_id): bool
{
    if ($user_id <= 0) {
        return false;
    }

    if (!function_exists('rbac_user_has_module_permission')) {
        require_once(realpath(__DIR__ . '/sidebar_visibility.php'));
    }

    return rbac_user_has_module_permission($user_id, 'riskmanagement')
        && rbac_user_has_module_permission($user_id, 'submit_risks');
}
