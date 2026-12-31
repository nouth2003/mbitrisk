<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once realpath(__DIR__ . '/../../includes/api_secure_full.php');
require_once realpath(__DIR__ . '/../../includes/api_rbac.php');
require_once realpath(__DIR__ . '/../../includes/notifications.php');

header('Content-Type: application/json; charset=UTF-8');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'method_not_allowed']);
    exit;
}

$user_id = api_secure_init(false);
api_rbac_require('notifications.view');

try {
    sync_control_pending_notifications_for_user($user_id);
    sync_risk_pending_notifications_for_user($user_id);
    sync_vrm_pending_notifications_for_user($user_id);

    $db = db_open();
    if (!notifications_ensure_schema($db)) {
        throw new RuntimeException('Notification schema unavailable');
    }
    $stmt = $db->prepare(
        'SELECT id, type, title, message, link, is_read, is_actioned, priority,
                reference_type, reference_id, created_at, meta_json
           FROM user_notifications
          WHERE user_id = :user_id
          ORDER BY is_read ASC, is_actioned ASC, created_at DESC, id DESC
          LIMIT 20'
    );
    $stmt->bindValue(':user_id', $user_id, PDO::PARAM_INT);
    $stmt->execute();
    $notifications = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $count_stmt = $db->prepare(
        'SELECT COUNT(*)
           FROM user_notifications
          WHERE user_id = :user_id
            AND is_read = 0
            AND is_actioned = 0'
    );
    $count_stmt->bindValue(':user_id', $user_id, PDO::PARAM_INT);
    $count_stmt->execute();
    $unread_count = (int) $count_stmt->fetchColumn();
    db_close($db);

    foreach ($notifications as &$notification) {
        $notification['id'] = (int) $notification['id'];
        $notification['is_read'] = ((int) ($notification['is_read'] ?? 0)) === 1;
        $notification['is_actioned'] = ((int) ($notification['is_actioned'] ?? 0)) === 1;
        $notification['reference_id'] = isset($notification['reference_id']) && $notification['reference_id'] !== null
            ? (int) $notification['reference_id']
            : null;
        $notification['meta'] = $notification['meta_json'] !== null
            ? json_decode((string) $notification['meta_json'], true)
            : null;
        unset($notification['meta_json']);
    }
    unset($notification);

    echo json_encode([
        'success' => true,
        'data' => [
            'notifications' => $notifications,
            'unread_count' => $unread_count,
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    error_log('[NOTIFICATION_LIST_FAILED] user_id=' . $user_id);
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'notification_list_failed']);
}
