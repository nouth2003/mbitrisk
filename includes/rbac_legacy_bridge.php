<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * @deprecated Legacy bridge — all helpers delegate to rbac_can() only (no is_admin() fallback).
 * Call rbac_can() directly in new code.
 */

require_once realpath(__DIR__ . '/rbac_unified.php');

/** @deprecated Use rbac_can($user_id, $permission) */
function rbac_can_or_legacy_admin(int $user_id, string $permission, string $context = ''): bool
{
    return rbac_can($user_id, $permission);
}

/** @deprecated Use rbac_can((int) ($_SESSION['uid'] ?? 0), $permission) */
function rbac_session_can_or_legacy_admin(string $permission, string $context = ''): bool
{
    return rbac_can((int) ($_SESSION['uid'] ?? 0), $permission);
}

/** @deprecated Use rbac_can((int) ($_SESSION['uid'] ?? 0), 'system_admin') */
function rbac_session_is_system_admin(string $context = ''): bool
{
    return rbac_can((int) ($_SESSION['uid'] ?? 0), 'system_admin');
}

/** @deprecated Use rbac_can($user_id, 'system_admin') || rbac_can($user_id, 'vrm.template.admin') */
function rbac_vrm_is_platform_admin(int $user_id, string $context = ''): bool
{
    return rbac_can($user_id, 'system_admin') || rbac_can($user_id, 'vrm.template.admin');
}
