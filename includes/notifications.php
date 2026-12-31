<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

function notifications_ensure_schema($db = null): bool
{
    static $ready = false;
    if ($ready) {
        return true;
    }

    $own_db = $db === null;
    try {
        $db = $db ?? db_open();
        $db->exec(
            "CREATE TABLE IF NOT EXISTS user_notifications (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                user_id INT NOT NULL,
                type VARCHAR(64) NOT NULL,
                title VARCHAR(255) NOT NULL,
                message TEXT NOT NULL,
                link VARCHAR(1024) NOT NULL DEFAULT '',
                is_read TINYINT(1) NOT NULL DEFAULT 0,
                is_actioned TINYINT(1) NOT NULL DEFAULT 0,
                priority ENUM('low','normal','high','urgent') NOT NULL DEFAULT 'normal',
                reference_type VARCHAR(64) NULL DEFAULT NULL,
                reference_id BIGINT UNSIGNED NULL DEFAULT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                meta_json JSON NULL,
                PRIMARY KEY (id),
                KEY idx_user_created (user_id, created_at),
                KEY idx_user_unread (user_id, is_read, created_at),
                KEY idx_user_unread_actioned (user_id, is_read, is_actioned, created_at),
                KEY idx_user_reference (user_id, reference_type, reference_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        // Evolve existing installs that already have the table.
        $columns = [];
        try {
            $colStmt = $db->query('SHOW COLUMNS FROM user_notifications');
            $columns = array_column($colStmt->fetchAll(PDO::FETCH_ASSOC) ?: [], 'Field');
        } catch (Throwable $ignore) {
            $columns = [];
        }
        if ($columns !== []) {
            if (!in_array('is_actioned', $columns, true)) {
                $db->exec(
                    'ALTER TABLE user_notifications
                        ADD COLUMN is_actioned TINYINT(1) NOT NULL DEFAULT 0 AFTER is_read'
                );
            }
            if (!in_array('reference_type', $columns, true)) {
                $db->exec(
                    'ALTER TABLE user_notifications
                        ADD COLUMN reference_type VARCHAR(64) NULL DEFAULT NULL AFTER priority'
                );
            }
            if (!in_array('reference_id', $columns, true)) {
                $db->exec(
                    'ALTER TABLE user_notifications
                        ADD COLUMN reference_id BIGINT UNSIGNED NULL DEFAULT NULL AFTER reference_type'
                );
            }
            try {
                $idxStmt = $db->query('SHOW INDEX FROM user_notifications');
                $indexes = array_column($idxStmt->fetchAll(PDO::FETCH_ASSOC) ?: [], 'Key_name');
                if (!in_array('idx_user_unread_actioned', $indexes, true)) {
                    $db->exec(
                        'ALTER TABLE user_notifications
                            ADD KEY idx_user_unread_actioned (user_id, is_read, is_actioned, created_at)'
                    );
                }
                if (!in_array('idx_user_reference', $indexes, true)) {
                    $db->exec(
                        'ALTER TABLE user_notifications
                            ADD KEY idx_user_reference (user_id, reference_type, reference_id)'
                    );
                }
            } catch (Throwable $ignore) {
                // Index creation is best-effort.
            }
        }

        if ($own_db) {
            db_close($db);
        }
        $ready = true;

        return true;
    } catch (Throwable $e) {
        error_log('[NOTIFICATION_SCHEMA_FAILED]');

        return false;
    }
}

/**
 * Map notification type + link → reference_type / reference_id.
 *
 * @return array{0: ?string, 1: ?int}
 */
function notification_infer_reference(string $type, string $link): array
{
    $type = trim($type);
    $link = notification_normalize_link($link);
    $reference_type = null;
    $reference_id = null;

    if (str_starts_with($type, 'vrm_') || $type === 'vrm_approval') {
        $reference_type = 'vrm';
    } elseif (str_starts_with($type, 'risk_') || $type === 'risk_approval') {
        $reference_type = 'risk';
    } elseif (str_starts_with($type, 'control_')) {
        $reference_type = 'control';
    }

    if ($link !== '') {
        $query = parse_url($link, PHP_URL_QUERY);
        $fragment = parse_url($link, PHP_URL_FRAGMENT);
        $params = [];
        if (is_string($query) && $query !== '') {
            parse_str($query, $params);
        }
        if (isset($params['id']) && (int) $params['id'] > 0) {
            $reference_id = (int) $params['id'];
        } elseif (isset($params['control_id']) && (int) $params['control_id'] > 0) {
            $reference_id = (int) $params['control_id'];
            $reference_type = $reference_type ?? 'control';
        } elseif (is_string($fragment) && preg_match('/^risk-(\d+)$/', $fragment, $m)) {
            $reference_id = (int) $m[1];
            $reference_type = $reference_type ?? 'risk';
        }
    }

    return [$reference_type, $reference_id];
}

/**
 * Mark related notifications as actioned (approve/reject/sign completed).
 *
 * @return int Rows updated
 */
function notification_mark_actioned_for_reference(
    string $reference_type,
    int $reference_id,
    ?int $user_id = null
): int {
    $reference_type = trim($reference_type);
    if ($reference_type === '' || $reference_id <= 0) {
        return 0;
    }

    try {
        $db = db_open();
        if (!notifications_ensure_schema($db)) {
            db_close($db);

            return 0;
        }

        $userClause = '';
        $params = [
            ':reference_type' => substr($reference_type, 0, 64),
            ':reference_id' => $reference_id,
        ];
        if ($user_id !== null && $user_id > 0) {
            $userClause = ' AND user_id = :user_id';
            $params[':user_id'] = $user_id;
        }

        // Prefer typed reference columns; also match legacy rows by link pattern.
        $linkLike = null;
        if ($reference_type === 'vrm') {
            $linkLike = '%/vrm/risk_assessment.php?id=' . $reference_id . '%';
        } elseif ($reference_type === 'control') {
            $linkLike = '%control_id=' . $reference_id . '%';
        } elseif ($reference_type === 'risk') {
            $linkLike = '%#risk-' . $reference_id . '%';
        }

        $sql = 'UPDATE user_notifications
                   SET is_actioned = 1
                 WHERE is_actioned = 0
                   AND (
                        (reference_type = :reference_type AND reference_id = :reference_id)';
        if ($linkLike !== null) {
            $sql .= ' OR link LIKE :link_like';
            $params[':link_like'] = $linkLike;
        }
        $sql .= ')' . $userClause;

        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->rowCount();
        db_close($db);

        return $rows;
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * Mark notifications matching user/type/link as actioned.
 */
function notification_mark_actioned_by_link(int $user_id, string $type, string $link): bool
{
    if ($user_id <= 0 || $type === '' || $link === '') {
        return false;
    }
    $normalized = notification_normalize_link($link);
    if ($normalized === '') {
        return false;
    }

    try {
        $db = db_open();
        if (!notifications_ensure_schema($db)) {
            db_close($db);

            return false;
        }
        $stmt = $db->prepare(
            'UPDATE user_notifications
                SET is_actioned = 1
              WHERE user_id = :user_id AND type = :type AND link = :link AND is_actioned = 0'
        );
        $stmt->execute([
            ':user_id' => $user_id,
            ':type' => substr($type, 0, 64),
            ':link' => $normalized,
        ]);
        $ok = $stmt->rowCount() > 0;
        db_close($db);

        return $ok;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Only local application links are accepted in notifications.
 */
function notification_normalize_link(string $link): string
{
    $link = trim($link);
    if ($link === '' || $link[0] !== '/' || str_starts_with($link, '//')) {
        return '';
    }

    return substr($link, 0, 1024);
}

function notification_exists(int $user_id, string $type, string $link): bool
{
    if ($user_id <= 0 || $type === '' || $link === '') {
        return false;
    }

    try {
        $db = db_open();
        if (!notifications_ensure_schema($db)) {
            db_close($db);

            return false;
        }
        $stmt = $db->prepare(
            'SELECT id
               FROM user_notifications
              WHERE user_id = :user_id AND type = :type AND link = :link
              LIMIT 1'
        );
        $stmt->execute([
            ':user_id' => $user_id,
            ':type' => substr($type, 0, 64),
            ':link' => notification_normalize_link($link),
        ]);
        $exists = $stmt->fetchColumn() !== false;
        db_close($db);

        return $exists;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Re-open an existing notification as unread (e.g. review re-submitted to TL).
 */
function notification_mark_unread_by_link(int $user_id, string $type, string $link): bool
{
    if ($user_id <= 0 || $type === '' || $link === '') {
        return false;
    }

    $normalized = notification_normalize_link($link);
    if ($normalized === '') {
        return false;
    }

    try {
        $db = db_open();
        if (!notifications_ensure_schema($db)) {
            db_close($db);

            return false;
        }
        $stmt = $db->prepare(
            'UPDATE user_notifications
                SET is_read = 0, is_actioned = 0
              WHERE user_id = :user_id AND type = :type AND link = :link'
        );
        $stmt->execute([
            ':user_id' => $user_id,
            ':type' => substr($type, 0, 64),
            ':link' => $normalized,
        ]);
        $ok = $stmt->rowCount() > 0;
        db_close($db);

        return $ok;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Refresh title/message and mark unread for an existing notification row.
 */
function notification_refresh_by_link(
    int $user_id,
    string $type,
    string $link,
    string $title,
    string $message
): bool {
    if ($user_id <= 0 || $type === '' || $link === '' || trim($title) === '' || trim($message) === '') {
        return false;
    }

    $normalized = notification_normalize_link($link);
    if ($normalized === '') {
        return false;
    }

    try {
        $db = db_open();
        if (!notifications_ensure_schema($db)) {
            db_close($db);

            return false;
        }
        $stmt = $db->prepare(
            'UPDATE user_notifications
                SET title = :title, message = :message, is_read = 0, is_actioned = 0
              WHERE user_id = :user_id AND type = :type AND link = :link'
        );
        $stmt->execute([
            ':title' => substr(trim($title), 0, 255),
            ':message' => trim($message),
            ':user_id' => $user_id,
            ':type' => substr($type, 0, 64),
            ':link' => $normalized,
        ]);
        $ok = $stmt->rowCount() > 0;
        db_close($db);

        return $ok;
    } catch (Throwable $e) {
        return false;
    }
}

function notification_control_id_from_link(string $link): int
{
    $query = parse_url($link, PHP_URL_QUERY);
    if (!is_string($query) || $query === '') {
        return 0;
    }

    parse_str($query, $params);

    return (int) ($params['control_id'] ?? 0);
}

function control_pending_notification_is_actionable(string $link): bool
{
    $control_id = notification_control_id_from_link($link);
    if ($control_id <= 0) {
        return false;
    }

    try {
        $db = db_open();
        $stmt = $db->prepare(
            "SELECT id
               FROM framework_controls
              WHERE id = :id AND deleted = 0 AND lifecycle_status = 'draft'
              LIMIT 1"
        );
        $stmt->bindValue(':id', $control_id, PDO::PARAM_INT);
        $stmt->execute();
        $pending = $stmt->fetchColumn() !== false;
        db_close($db);

        return $pending;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Pending actionable controls stay unread; completed controls are closed.
 *
 * @param list<int> $pending_control_ids
 */
function reconcile_control_pending_notifications(int $user_id, array $pending_control_ids): void
{
    $pending_lookup = array_fill_keys(array_map('intval', $pending_control_ids), true);
    $db = db_open();
    $stmt = $db->prepare(
        "SELECT id, link, is_read, is_actioned
           FROM user_notifications
          WHERE user_id = :user_id AND type = 'control_pending_approval'"
    );
    $stmt->bindValue(':user_id', $user_id, PDO::PARAM_INT);
    $stmt->execute();
    $notifications = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

    $update = $db->prepare(
        'UPDATE user_notifications
            SET is_actioned = :is_actioned
          WHERE id = :id AND user_id = :user_id'
    );
    foreach ($notifications as $notification) {
        $control_id = notification_control_id_from_link((string) ($notification['link'] ?? ''));
        if ($control_id <= 0) {
            continue;
        }
        // Pending → not actioned; completed → actioned. Never auto-mark is_read
        // (unread badge/dot is user-driven via mark_read on click).
        $should_actioned = !isset($pending_lookup[$control_id]);
        $already_actioned = (int) ($notification['is_actioned'] ?? 0) === 1;
        if ($already_actioned === $should_actioned) {
            continue;
        }
        $update->bindValue(':is_actioned', $should_actioned ? 1 : 0, PDO::PARAM_INT);
        $update->bindValue(':id', (int) $notification['id'], PDO::PARAM_INT);
        $update->bindValue(':user_id', $user_id, PDO::PARAM_INT);
        $update->execute();
    }
    db_close($db);
}

/**
 * Keep notification links in the current pending set unread and close the rest.
 *
 * @param list<string> $pending_links
 */
function reconcile_pending_notification_links(int $user_id, string $type, array $pending_links): void
{
    $pending_lookup = array_fill_keys(array_map('notification_normalize_link', $pending_links), true);
    $db = db_open();
    $stmt = $db->prepare(
        'SELECT id, link, is_read, is_actioned
           FROM user_notifications
          WHERE user_id = :user_id AND type = :type'
    );
    $stmt->execute([':user_id' => $user_id, ':type' => $type]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $update = $db->prepare(
        'UPDATE user_notifications
            SET is_actioned = :is_actioned
          WHERE id = :id AND user_id = :user_id'
    );
    foreach ($rows as $row) {
        $link = notification_normalize_link((string) ($row['link'] ?? ''));
        // Pending → not actioned; completed → actioned. Never auto-mark is_read
        // (unread badge/dot is user-driven via mark_read on click).
        $should_actioned = !isset($pending_lookup[$link]);
        $already_actioned = (int) ($row['is_actioned'] ?? 0) === 1;
        if ($already_actioned === $should_actioned) {
            continue;
        }
        $update->execute([
            ':is_actioned' => $should_actioned ? 1 : 0,
            ':id' => (int) $row['id'],
            ':user_id' => $user_id,
        ]);
    }
    db_close($db);
}

/**
 * @return list<array{link:string,title:string,message:string}>
 */
function pending_risk_notification_items_for_user(int $user_id): array
{
    require_once realpath(__DIR__ . '/risk_approval.php');
    $items = [];
    foreach (get_pending_approval_risks_for_user($user_id) as $risk) {
        $display_id = risk_approval_dashboard_display_risk_id($risk);
        if ($display_id <= 0 || !is_user_approver($user_id, $display_id)) {
            continue;
        }
        $identifier = trim((string) ($risk['risk_code'] ?? ''));
        if ($identifier === '') {
            $identifier = (string) $display_id;
        }
        $subject = trim((string) ($risk['subject'] ?? ''));
        $items[] = [
            'link' => '/risk/pending_approvals.php#risk-' . $display_id,
            'title' => 'Risk awaiting approval',
            'message' => sprintf('Risk %s (%s) is awaiting your approval.', $identifier, $subject),
        ];
    }

    return $items;
}

/**
 * @return list<array{link:string,title:string,message:string}>
 */
function pending_vrm_notification_items_for_user(int $user_id): array
{
    require_once realpath(__DIR__ . '/../vrm/includes/vrm_assessment_approval.php');
    require_once realpath(__DIR__ . '/../vrm/includes/vrm_approval_engine.php');
    require_once realpath(__DIR__ . '/../vrm/includes/vrm_rbac.php');
    require_once realpath(__DIR__ . '/../vrm/includes/vrm_api_security.php');

    $db = @mysqli_connect(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int) DB_PORT);
    if ($db === false) {
        return [];
    }

    $items = [];
    foreach (vrm_fetch_pending_assessments($db, $user_id) as $assessment) {
        $status = (string) ($assessment['status'] ?? '');
        // Team-leader final approval has its own notification type/sync path.
        if ($status === 'PENDING_TEAM_LEADER_APPROVAL') {
            continue;
        }
        if (vrm_user_pending_approval_level($user_id, $assessment) === null) {
            continue;
        }
        $assessment_id = (int) ($assessment['id'] ?? 0);
        if ($assessment_id <= 0) {
            continue;
        }
        $name = trim((string) ($assessment['assessment_name'] ?? ''));
        $items[] = [
            'link' => '/vrm/risk_assessment.php?id=' . $assessment_id,
            'title' => 'VRM assessment awaiting approval',
            'message' => sprintf('VRM assessment %d (%s) is awaiting your approval.', $assessment_id, $name),
        ];
    }
    mysqli_close($db);

    return $items;
}

function sync_risk_pending_notifications_for_user(int $user_id): void
{
    try {
        $items = pending_risk_notification_items_for_user($user_id);
        $links = [];
        foreach ($items as $item) {
            $links[] = $item['link'];
            if (!notification_exists($user_id, 'risk_submitted', $item['link'])) {
                create_notification(
                    $user_id,
                    'risk_submitted',
                    $item['title'],
                    $item['message'],
                    $item['link'],
                    'high'
                );
            }
        }
        reconcile_pending_notification_links($user_id, 'risk_submitted', $links);
    } catch (Throwable $e) {
        error_log('[RISK_NOTIFICATION_SYNC_FAILED] user_id=' . $user_id);
    }
}

function sync_vrm_pending_notifications_for_user(int $user_id): void
{
    try {
        $items = pending_vrm_notification_items_for_user($user_id);
        $links = [];
        foreach ($items as $item) {
            $links[] = $item['link'];
            if (!notification_exists($user_id, 'vrm_signing', $item['link'])) {
                create_notification(
                    $user_id,
                    'vrm_signing',
                    $item['title'],
                    $item['message'],
                    $item['link'],
                    'high'
                );
            }
        }
        reconcile_pending_notification_links($user_id, 'vrm_signing', $links);
        sync_vrm_assignment_notifications_for_user($user_id);
        sync_vrm_pending_review_notifications_for_user($user_id);
        sync_vrm_final_approval_notifications_for_user($user_id);
    } catch (Throwable $e) {
        error_log(
            '[VRM_NOTIFICATION_SYNC_FAILED] user_id=' . $user_id
            . ' error=' . substr(preg_replace('/\s+/', ' ', $e->getMessage()), 0, 240)
        );
    }
}

/**
 * Backfill unread assignment handoffs for active Team Leaders awaiting a reviewer.
 *
 * @return list<array{link:string,title:string,message:string}>
 */
function pending_vrm_assignment_notification_items_for_user(int $user_id): array
{
    if ($user_id <= 0) {
        return [];
    }

    $db = @mysqli_connect(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int) DB_PORT);
    if ($db === false) {
        return [];
    }

    $sql = "SELECT a.id, a.assessment_name
              FROM vendor_risk_assessments a
              INNER JOIN vrm_assessment_assignments tl
                      ON tl.assessment_id = a.id
                     AND tl.assigned_role = 'TEAM_LEADER'
                     AND tl.assigned_user_id = ?
                     AND tl.status IN ('ASSIGNED','ACCEPTED','IN_PROGRESS')
             WHERE a.status IN (
                       'Assigned',
                       'ASSIGNED_TO_TEAM_LEADER',
                       'IN_REVIEW',
                       'REVIEW_IN_PROGRESS',
                       'Under_Review'
                   )
               AND NOT EXISTS (
                     SELECT 1 FROM vrm_assessment_assignments r
                      WHERE r.assessment_id = a.id
                        AND r.assigned_role = 'REVIEWER'
                        AND r.status IN ('ASSIGNED','ACCEPTED','IN_PROGRESS','COMPLETED')
               )
             ORDER BY a.id DESC
             LIMIT 50";
    $stmt = mysqli_prepare($db, $sql);
    if ($stmt === false) {
        mysqli_close($db);

        return [];
    }
    mysqli_stmt_bind_param($stmt, 'i', $user_id);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $items = [];
    while ($res && ($row = mysqli_fetch_assoc($res))) {
        $assessment_id = (int) ($row['id'] ?? 0);
        if ($assessment_id <= 0) {
            continue;
        }
        $name = trim((string) ($row['assessment_name'] ?? ''));
        $items[] = [
            'link' => '/vrm/risk_assessment.php?id=' . $assessment_id,
            'title' => 'VRM assessment assigned to you',
            'message' => sprintf(
                'VRM assessment %d%s was assigned to you as Team Leader. Assign a reviewer to continue.',
                $assessment_id,
                $name !== '' ? ' (' . $name . ')' : ''
            ),
        ];
    }
    mysqli_stmt_close($stmt);
    mysqli_close($db);

    return $items;
}

function sync_vrm_assignment_notifications_for_user(int $user_id): void
{
    try {
        $items = pending_vrm_assignment_notification_items_for_user($user_id);
        $links = [];
        foreach ($items as $item) {
            $links[] = $item['link'];
            if (!notification_exists($user_id, 'vrm_assignment', $item['link'])) {
                create_notification(
                    $user_id,
                    'vrm_assignment',
                    $item['title'],
                    $item['message'],
                    $item['link'],
                    'high'
                );
            }
        }
        reconcile_pending_notification_links($user_id, 'vrm_assignment', $links);
    } catch (Throwable $e) {
        error_log('[VRM_ASSIGNMENT_NOTIFICATION_SYNC_FAILED] user_id=' . $user_id);
    }
}

/**
 * Backfill unread reviewer work items (TL already assigned this user as Reviewer).
 *
 * @return list<array{link:string,title:string,message:string}>
 */
function pending_vrm_pending_review_notification_items_for_user(int $user_id): array
{
    if ($user_id <= 0) {
        return [];
    }

    $db = @mysqli_connect(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int) DB_PORT);
    if ($db === false) {
        return [];
    }

    $sql = "SELECT a.id, a.assessment_name
              FROM vendor_risk_assessments a
              INNER JOIN vrm_assessment_assignments rev
                      ON rev.assessment_id = a.id
                     AND rev.assigned_role = 'REVIEWER'
                     AND rev.assigned_user_id = ?
                     AND rev.status IN ('ASSIGNED','ACCEPTED','IN_PROGRESS')
             WHERE a.status IN (
                       'Assigned',
                       'ASSIGNED_TO_TEAM_LEADER',
                       'IN_REVIEW',
                       'REVIEW_IN_PROGRESS',
                       'Under_Review'
                   )
             ORDER BY a.id DESC
             LIMIT 50";
    $stmt = mysqli_prepare($db, $sql);
    if ($stmt === false) {
        mysqli_close($db);

        return [];
    }
    mysqli_stmt_bind_param($stmt, 'i', $user_id);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $items = [];
    while ($res && ($row = mysqli_fetch_assoc($res))) {
        $assessment_id = (int) ($row['id'] ?? 0);
        if ($assessment_id <= 0) {
            continue;
        }
        $name = trim((string) ($row['assessment_name'] ?? ''));
        $items[] = [
            'link' => '/vrm/risk_assessment.php?id=' . $assessment_id,
            'title' => 'VRM assessment awaiting your review',
            'message' => sprintf(
                'You were assigned as Reviewer on VRM assessment %d%s. Open it to start or continue the review.',
                $assessment_id,
                $name !== '' ? ' (' . $name . ')' : ''
            ),
        ];
    }
    mysqli_stmt_close($stmt);
    mysqli_close($db);

    return $items;
}

function sync_vrm_pending_review_notifications_for_user(int $user_id): void
{
    try {
        $items = pending_vrm_pending_review_notification_items_for_user($user_id);
        $links = [];
        foreach ($items as $item) {
            $links[] = $item['link'];
            if (!notification_exists($user_id, 'vrm_pending_review', $item['link'])) {
                create_notification(
                    $user_id,
                    'vrm_pending_review',
                    $item['title'],
                    $item['message'],
                    $item['link'],
                    'high'
                );
            }
        }
        reconcile_pending_notification_links($user_id, 'vrm_pending_review', $links);
    } catch (Throwable $e) {
        error_log('[VRM_PENDING_REVIEW_NOTIFICATION_SYNC_FAILED] user_id=' . $user_id);
    }
}

/**
 * Backfill unread final-approval handoffs for active Team Leaders.
 *
 * @return list<array{link:string,title:string,message:string}>
 */
function pending_vrm_final_approval_notification_items_for_user(int $user_id): array
{
    if ($user_id <= 0) {
        return [];
    }

    $db = @mysqli_connect(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int) DB_PORT);
    if ($db === false) {
        return [];
    }

    $sql = "SELECT a.id, a.assessment_name
              FROM vendor_risk_assessments a
              INNER JOIN vrm_assessment_assignments tl
                      ON tl.assessment_id = a.id
                     AND tl.assigned_role = 'TEAM_LEADER'
                     AND tl.assigned_user_id = ?
                     AND tl.status IN ('ASSIGNED','ACCEPTED','IN_PROGRESS')
             WHERE a.status = 'PENDING_TEAM_LEADER_APPROVAL'
             ORDER BY a.id DESC
             LIMIT 50";
    $stmt = mysqli_prepare($db, $sql);
    if ($stmt === false) {
        mysqli_close($db);

        return [];
    }
    mysqli_stmt_bind_param($stmt, 'i', $user_id);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $items = [];
    while ($res && ($row = mysqli_fetch_assoc($res))) {
        $assessment_id = (int) ($row['id'] ?? 0);
        if ($assessment_id <= 0) {
            continue;
        }
        $name = trim((string) ($row['assessment_name'] ?? ''));
        $items[] = [
            'link' => '/vrm/risk_assessment.php?id=' . $assessment_id,
            'title' => 'VRM assessment awaiting your final approval',
            'message' => sprintf(
                'Review was submitted for VRM assessment %d%s. Please approve or return to the reviewer.',
                $assessment_id,
                $name !== '' ? ' (' . $name . ')' : ''
            ),
        ];
    }
    mysqli_stmt_close($stmt);
    mysqli_close($db);

    return $items;
}

function sync_vrm_final_approval_notifications_for_user(int $user_id): void
{
    try {
        $items = pending_vrm_final_approval_notification_items_for_user($user_id);
        $links = [];
        foreach ($items as $item) {
            $links[] = $item['link'];
            if (!notification_exists($user_id, 'vrm_final_approval', $item['link'])) {
                create_notification(
                    $user_id,
                    'vrm_final_approval',
                    $item['title'],
                    $item['message'],
                    $item['link'],
                    'high'
                );
            }
        }
        reconcile_pending_notification_links($user_id, 'vrm_final_approval', $links);
    } catch (Throwable $e) {
        error_log('[VRM_FINAL_APPROVAL_NOTIFICATION_SYNC_FAILED] user_id=' . $user_id);
    }
}

function pending_action_notification_is_actionable(int $user_id, string $type, string $link): bool
{
    $link = notification_normalize_link($link);
    if ($type === 'control_pending_approval') {
        return control_pending_notification_is_actionable($link);
    }

    if ($type === 'risk_submitted') {
        $items = pending_risk_notification_items_for_user($user_id);
    } elseif ($type === 'vrm_signing') {
        $items = pending_vrm_notification_items_for_user($user_id);
    } elseif ($type === 'vrm_assignment') {
        $items = pending_vrm_assignment_notification_items_for_user($user_id);
    } elseif ($type === 'vrm_pending_review') {
        $items = pending_vrm_pending_review_notification_items_for_user($user_id);
    } elseif ($type === 'vrm_final_approval') {
        $items = pending_vrm_final_approval_notification_items_for_user($user_id);
    } else {
        $items = [];
    }

    foreach ($items as $item) {
        if (notification_normalize_link($item['link']) === $link) {
            return true;
        }
    }

    return false;
}

/**
 * Backfill notification rows for Quick Create controls that were already
 * pending before notification hooks were installed.
 */
function sync_control_pending_notifications_for_user(int $user_id): void
{
    if ($user_id <= 0) {
        return;
    }

    try {
        require_once realpath(__DIR__ . '/control_lifecycle.php');
        $pending = control_lifecycle_list_pending_approvals('', $user_id);
        $pending_control_ids = [];
        foreach ($pending as $control) {
            if (!control_lifecycle_user_can_approve_control($control, $user_id)) {
                continue;
            }

            $control_id = (int) ($control['id'] ?? 0);
            if ($control_id <= 0) {
                continue;
            }
            $pending_control_ids[] = $control_id;
            $link = '/governance/index.php?control_id=' . $control_id . '#controls-pending-approval-view';
            if (notification_exists($user_id, 'control_pending_approval', $link)) {
                continue;
            }

            $name = trim((string) ($control['short_name'] ?? $control['long_name'] ?? ''));
            create_notification(
                $user_id,
                'control_pending_approval',
                'Control awaiting L1 approval',
                sprintf('Control "%s" is awaiting your approval.', $name),
                $link,
                'high'
            );
        }
        reconcile_control_pending_notifications($user_id, $pending_control_ids);
    } catch (Throwable $e) {
        error_log('[CONTROL_NOTIFICATION_SYNC_FAILED] user_id=' . $user_id);
    }
}

/**
 * Create a notification for one user.
 *
 * @return int Inserted notification ID, or 0 when no notification was created.
 */
function create_notification(
    $user_id,
    $type,
    $title,
    $message,
    $link,
    $priority = 'normal',
    $reference_type = null,
    $reference_id = null,
    $is_actioned = 0
): int {
    $user_id = (int) $user_id;
    $type = trim((string) $type);
    $title = trim((string) $title);
    $message = trim((string) $message);
    $priority = strtolower(trim((string) $priority));
    $normalized_link = notification_normalize_link((string) $link);

    if ($user_id <= 0 || $type === '' || $title === '' || $message === '') {
        return 0;
    }

    $allowed_priorities = ['low', 'normal', 'high', 'urgent'];
    if (!in_array($priority, $allowed_priorities, true)) {
        $priority = 'normal';
    }

    if ($reference_type === null || $reference_id === null || (int) $reference_id <= 0) {
        [$inferred_type, $inferred_id] = notification_infer_reference($type, $normalized_link);
        if ($reference_type === null || $reference_type === '') {
            $reference_type = $inferred_type;
        }
        if ($reference_id === null || (int) $reference_id <= 0) {
            $reference_id = $inferred_id;
        }
    }
    $reference_type = $reference_type !== null && $reference_type !== ''
        ? substr(trim((string) $reference_type), 0, 64)
        : null;
    $reference_id = $reference_id !== null && (int) $reference_id > 0
        ? (int) $reference_id
        : null;

    try {
        $db = db_open();
        if (!notifications_ensure_schema($db)) {
            db_close($db);

            return 0;
        }
        $is_actioned = $is_actioned ? 1 : 0;
        $stmt = $db->prepare(
            'INSERT INTO user_notifications
                (user_id, type, title, message, link, is_read, is_actioned, priority, reference_type, reference_id, meta_json)
             VALUES
                (:user_id, :type, :title, :message, :link, 0, :is_actioned, :priority, :reference_type, :reference_id, NULL)'
        );
        $stmt->execute([
            ':user_id' => $user_id,
            ':type' => substr($type, 0, 64),
            ':title' => substr($title, 0, 255),
            ':message' => $message,
            ':link' => $normalized_link,
            ':is_actioned' => $is_actioned,
            ':priority' => $priority,
            ':reference_type' => $reference_type,
            ':reference_id' => $reference_id,
        ]);
        $id = (int) $db->lastInsertId();
        db_close($db);

        return $id;
    } catch (Throwable $e) {
        error_log('[NOTIFICATION_CREATE_FAILED] user_id=' . $user_id . ' type=' . substr($type, 0, 64));

        return 0;
    }
}

