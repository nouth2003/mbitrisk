<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * Shared bootstrap for AI Classification JSON APIs.
 */

require_once(realpath(__DIR__ . '/ai_classification_rbac.php'));
require_once(realpath(__DIR__ . '/ai_classification_api_security.php'));

/**
 * RBAC-aware JSON API bootstrap.
 *
 * @return array{db: PDO, request: array<string, mixed>, action: string, user_id: int}
 */
function ai_classify_api_json_bootstrap(string $default_permission = AI_CLASSIFY_PERM_VIEW): array
{
    require_once(realpath(__DIR__ . '/../../includes/authenticate.php'));
    require_once(realpath(__DIR__ . '/../../includes/api_rbac.php'));

    add_session_check([]);

    $user_id = (int) ($_SESSION['uid'] ?? 0);
    if ($user_id <= 0) {
        ai_classify_deny_json('Not authenticated', 401);
    }

    ai_classify_verify_csrf();

    if (!ai_classify_has_permission($user_id, $default_permission)) {
        ai_classify_log_unauthorized_access('api_' . $default_permission, null);
        ai_classify_deny_json('Access denied', 403);
    }

    $db = ai_classify_db();

    /** @var array<string, mixed> $req */
    $req = array_merge($_GET, $_POST);
    $action = trim((string) ($req['action'] ?? ''));

    return [
        'db' => $db,
        'request' => $req,
        'action' => $action,
        'user_id' => $user_id,
    ];
}