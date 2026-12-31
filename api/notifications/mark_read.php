<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once realpath(__DIR__ . '/../../includes/api_secure_full.php');
require_once realpath(__DIR__ . '/../../includes/api_rbac.php');
require_once realpath(__DIR__ . '/../../includes/notifications.php');

header('Content-Type: application/json; charset=UTF-8');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'method_not_allowed']);
    exit;
}

$user_id = api_secure_init(true);
api_rbac_require('notifications.view');

$input = $_POST;
$content_type = (string) ($_SERVER['CONTENT_TYPE'] ?? '');
if (stripos($content_type, 'application/json') !== false) {
    $decoded = json_decode((string) file_get_contents('php://input'), true);
    if (is_array($decoded)) {
        $input = $decoded;
    }
}

$notification_id = (int) ($input['id'] ?? 0);
if ($notification_id <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'notification_id_required']);
    exit;
}

try {
    $db = db_open();
    if (!notifications_ensure_schema($db)) {
        throw new RuntimeException('Notification schema unavailable');
    }

    $ownership = $db->prepare(
        'SELECT type, link, is_read, is_actioned
           FROM user_notifications
          WHERE id = :id AND user_id = :user_id
          LIMIT 1'
    );
    $ownership->bindValue(':id', $notification_id, PDO::PARAM_INT);
    $ownership->bindValue(':user_id', $user_id, PDO::PARAM_INT);
    $ownership->execute();
    $notification = $ownership->fetch(PDO::FETCH_ASSOC);
    if (!is_array($notification)) {
        db_close($db);
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'notification_not_found']);
        exit;
    }

    // Clicking a notification always marks it as read (even if still actionable).
    $stmt = $db->prepare(
        'UPDATE user_notifications
            SET is_read = 1
          WHERE id = :id AND user_id = :user_id'
    );
    $stmt->bindValue(':id', $notification_id, PDO::PARAM_INT);
    $stmt->bindValue(':user_id', $user_id, PDO::PARAM_INT);
    $stmt->execute();

    db_close($db);
    echo json_encode(['success' => true]);
} catch (Throwable $e) {
    error_log('[NOTIFICATION_MARK_READ_FAILED] user_id=' . $user_id . ' notification_id=' . $notification_id);
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'notification_mark_read_failed']);
}
