<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * AI Classification RBAC — unified permissions (ai_classification.*).
 */

require_once(realpath(__DIR__ . '/../../includes/config.php'));
require_once(realpath(__DIR__ . '/../../includes/rbac_helpers.php'));
require_once(realpath(__DIR__ . '/../../includes/rbac_unified.php'));

/** Unified AI classification permission keys (permissions.key / rbac_can). */
const AI_CLASSIFY_PERM_VIEW = 'ai_classification.view';
const AI_CLASSIFY_PERM_CREATE = 'ai_classification.create';
const AI_CLASSIFY_PERM_EDIT = 'ai_classification.edit';
const AI_CLASSIFY_PERM_ASSESS = 'ai_classification.assess';
const AI_CLASSIFY_PERM_ADMIN = 'ai_classification.admin';

/**
 * Non-terminating permission check via unified RBAC.
 */
function ai_classify_has_permission(int $user_id, string $permission): bool
{
    return $user_id > 0 && rbac_can($user_id, $permission);
}

/**
 * User may open any AI classification UI surface.
 */
function ai_classify_user_can_access_module(int $user_id): bool
{
    if ($user_id <= 0) {
        return false;
    }
    if (rbac_unified_is_system_admin($user_id)) {
        return true;
    }

    foreach ([
        AI_CLASSIFY_PERM_VIEW,
        AI_CLASSIFY_PERM_CREATE,
        AI_CLASSIFY_PERM_EDIT,
        AI_CLASSIFY_PERM_ASSESS,
        AI_CLASSIFY_PERM_ADMIN,
    ] as $perm) {
        if (ai_classify_has_permission($user_id, $perm)) {
            return true;
        }
    }

    return false;
}

/**
 * Terminating page gate (redirect) for module access.
 */
function ai_classify_page_require_module(string $redirect = '../index.php'): void
{
    ai_classify_ensure_session();
    $uid = (int) ($_SESSION['uid'] ?? 0);
    if (!ai_classify_user_can_access_module($uid)) {
        if (function_exists('set_alert')) {
            set_alert(true, 'bad', 'You do not have permission to access AI System Classification.');
        }
        header('Location: ' . $redirect);
        exit;
    }
}

/**
 * Terminating page gate for a specific permission.
 */
function ai_classify_page_require_permission(string $permission, string $redirect = '../index.php'): void
{
    ai_classify_ensure_session();
    $uid = (int) ($_SESSION['uid'] ?? 0);
    if (!ai_classify_has_permission($uid, $permission)) {
        if (function_exists('set_alert')) {
            set_alert(true, 'bad', 'You do not have permission to perform this action.');
        }
        header('Location: ' . $redirect);
        exit;
    }
}

/**
 * Terminating API gate (401/403 JSON) — mirrors rbac_authorize.
 */
function ai_classify_authorize(string $permission): int
{
    $uid = (int) ($_SESSION['uid'] ?? 0);
    if ($uid <= 0) {
        api_rbac_unauthorized('Not authenticated.');
    }

    return rbac_authorize($uid, $permission, null, true);
}

/**
 * Terminating JSON denial helper.
 *
 * @param array<string, mixed> $extra
 */
function ai_classify_deny_json(string $message = 'Access denied', int $http_code = 403, array $extra = []): void
{
    if ($http_code >= 400) {
        error_log('[AI CLASSIFY] api_access_denied ' . json_encode([
            'message' => $message,
            'http_code' => $http_code,
            'user_id' => (int) ($_SESSION['uid'] ?? 0),
        ]));
    }
    http_response_code($http_code);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(array_merge(['success' => false, 'message' => $message], $extra));
    exit;
}

/**
 * Ensure session + funcs loaded before a page draws the header/sidebar.
 */
function ai_classify_ensure_session(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    if (!function_exists('db_open')) {
        require_once(realpath(__DIR__ . '/../../includes/authenticate.php'));
    }

    if (function_exists('api_rbac_unauthorized')
        && function_exists('add_session_check')
        && session_status() === PHP_SESSION_NONE) {
        add_session_check([]);
    } elseif (session_status() === PHP_SESSION_NONE && function_exists('add_session_check')) {
        add_session_check([]);
    }
}

/**
 * Load a session like vrms but without mysqli dependencies.
 */
function ai_classify_db(): PDO
{
    if (!function_exists('db_open')) {
        require_once(realpath(__DIR__ . '/../../includes/functions.php'));
    }

    return db_open();
}