<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Shared bootstrap for VRM JSON APIs.
 *
 * vrm_api_json_bootstrap() — RBAC-aware (preferred).
 * vrm_api_admin_json_bootstrap() — system admin only (RBAC).
 */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/vrm_rbac.php'));
require_once(realpath(__DIR__ . '/vrm_ui_access.php'));

/**
 * System admin only (RBAC). Used for VRM endpoints that require global admin.
 *
 * @return array{db: mysqli, request: array<string, mixed>, action: string, user_id: int}
 */
function vrm_api_admin_json_bootstrap(): array
{
    require_once(realpath(__DIR__ . '/../../includes/authenticate.php'));
    require_once(realpath(__DIR__ . '/../../includes/api_rbac.php'));

    add_session_check([]);

    if (api_rbac_user_id() <= 0) {
        header('Content-Type: application/json; charset=UTF-8');
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => 'unauthorized', 'message' => 'Not authenticated']);
        exit;
    }

    if (!api_rbac_is_system_admin()) {
        header('Content-Type: application/json; charset=UTF-8');
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'forbidden', 'message' => 'Access denied']);
        exit;
    }

    return vrm_api_json_bootstrap_inner(false);
}

/**
 * RBAC-aware API bootstrap.
 *
 * @param string $default_capability view|create|edit|submit — used when action does not imply assessment id
 * @return array{db: mysqli, request: array<string, mixed>, action: string, user_id: int}
 */
function vrm_api_json_bootstrap(string $default_capability = 'view'): array
{
    require_once(realpath(__DIR__ . '/../../includes/authenticate.php'));
    require_once(realpath(__DIR__ . '/../../includes/api_rbac.php'));

    add_session_check([]);

    if (api_rbac_user_id() <= 0) {
        api_rbac_unauthorized('Not authenticated.');
    }

    $user_id = api_rbac_user_id();

    if ($default_capability === 'create' && !rbac_can_create_vrm_assessment($user_id)) {
        vrm_rbac_deny_json();
    }

    if ($default_capability === 'view' && !vrm_user_can_access_vrm_module($user_id)) {
        vrm_rbac_deny_json('No VRM access', 403);
    }

    return vrm_api_json_bootstrap_inner(true);
}

/**
 * @return array{db: mysqli, request: array<string, mixed>, action: string, user_id: int}
 */
function vrm_api_json_bootstrap_inner(bool $rbac_mode): array
{
    $db = @mysqli_connect(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int)DB_PORT);
    if ($db === false) {
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['success' => false, 'message' => 'Database connection failed']);
        exit;
    }

    // MySQL TIMESTAMP values are stored as UTC. Match the MySQLi session to
    // SimpleRisk's configured PHP timezone before reading them for the UI.
    $timezoneOffset = date('P');
    if (!mysqli_query($db, "SET time_zone = '{$timezoneOffset}'")) {
        error_log('[VRM API] Unable to set database session timezone: ' . mysqli_error($db));
    }

    /** @var array<string, mixed> $req */
    $req = array_merge($_GET, $_POST);
    $action = trim((string)($req['action'] ?? ''));

    return [
        'db' => $db,
        'request' => $req,
        'action' => $action,
        'user_id' => (int)($_SESSION['uid'] ?? 0),
        'rbac_mode' => $rbac_mode,
    ];
}
