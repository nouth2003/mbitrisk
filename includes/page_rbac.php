<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/sidebar_visibility.php'));

/**
 * Page gate: reporting_admin_access RBAC (Reporting Admin menu and pages).
 */
function rbac_page_require_reporting_admin(string $redirect = '../index.php'): void
{
    rbac_page_require_module('reporting_admin_access', $redirect);
}

/**
 * Page gate: legacy admin or GLOBAL_ADMIN RBAC (mirrors sidebar Configure).
 */
function rbac_page_require_system_admin(string $redirect = '../index.php'): void
{
    $uid = (int) ($_SESSION['uid'] ?? 0);
    if (rbac_sidebar_is_system_admin($uid)) {
        return;
    }

    if (function_exists('set_alert')) {
        set_alert(true, 'bad', 'You do not have permission to access this page.');
    }

    header('Location: ' . $redirect);
    exit;
}

/**
 * Page gate: module permission from RBAC map / permission_to_user / legacy admin.
 */
function rbac_page_require_module(string $permission, string $redirect = '../index.php'): void
{
    $uid = (int) ($_SESSION['uid'] ?? 0);
    if (rbac_user_has_module_permission($uid, $permission)) {
        return;
    }

    if (function_exists('set_alert')) {
        set_alert(true, 'bad', 'You do not have permission to access this page.');
    }

    header('Location: ' . $redirect);
    exit;
}
