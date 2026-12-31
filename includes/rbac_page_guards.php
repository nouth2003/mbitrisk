<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once realpath(__DIR__ . '/rbac_middleware.php');

/**
 * Terminating HTML gate for read-only risk detail pages (capability model).
 *
 * @return bool true when authorized (non-terminating only when $json is false and risk missing)
 */
function rbac_require_risk_view(int $risk_id, bool $json = false, string $redirect = '../reports/index.php'): bool
{
    $uid = (int) ($_SESSION['uid'] ?? 0);

    if ($risk_id <= 0) {
        rbac_page_guard_deny_risk_view($json, $redirect, 'Invalid risk identifier');

        return false;
    }

    $db = db_open();
    $stmt = $db->prepare(
        'SELECT id, owner, team_id, center_id, submitted_by FROM risks WHERE id = :risk_id LIMIT 1'
    );
    $stmt->bindValue(':risk_id', $risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $risk = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    if (!$risk) {
        return false;
    }

    $resource = [
        'type' => 'risk',
        'id' => (int) $risk['id'],
        'owner' => (int) ($risk['owner'] ?? 0),
        'team_id' => (int) ($risk['team_id'] ?? 0),
        'center_id' => (int) ($risk['center_id'] ?? 0),
        'submitted_by' => (int) ($risk['submitted_by'] ?? 0),
    ];

    if (RBACMiddleware::authorize($uid, 'risk.view', $resource, $json)) {
        return true;
    }

    if (!$json) {
        rbac_page_guard_deny_risk_view(false, $redirect, 'You do not have permission to view this risk.');
    }

    return false;
}

/**
 * @return never
 */
function rbac_page_guard_deny_risk_view(bool $json, string $redirect, string $message): void
{
    if ($json) {
        rbac_middleware_deny_json(403, $message, 'risk.view');
    }

    if (function_exists('set_alert')) {
        set_alert(true, 'bad', $message);
    }

    header('Location: ' . $redirect);
    exit;
}
