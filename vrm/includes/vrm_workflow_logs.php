<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * Phase 13 — Workflow timeline helpers (read/format only).
 * Schema columns: user_id / created_at (aliases: performed_by / performed_at).
 */

if (!function_exists('vrm_table_exists')) {
    require_once(realpath(__DIR__ . '/vrm_rbac.php'));
}

/**
 * Direct column check (bypasses vrm_table_has_column static cache).
 */
function vrm_workflow_logs_has_metadata_column(mysqli $db): bool
{
    $q = mysqli_query($db, "SHOW COLUMNS FROM vrm_workflow_logs LIKE 'metadata'");

    return $q && mysqli_num_rows($q) > 0;
}

/**
 * Ensure optional metadata column + composite index exist.
 */
function vrm_workflow_logs_schema_ready(mysqli $db): bool
{
    $q = mysqli_query($db, "SHOW TABLES LIKE 'vrm_workflow_logs'");
    if (!$q || mysqli_num_rows($q) === 0) {
        if (class_exists('VrmWorkflowService')) {
            VrmWorkflowService::ensureLogsTable($db);
        } else {
            $svc = realpath(__DIR__ . '/../lib/VrmWorkflowService.php');
            if ($svc && is_readable($svc)) {
                require_once($svc);
                VrmWorkflowService::ensureLogsTable($db);
            }
        }
    }

    $q2 = mysqli_query($db, "SHOW TABLES LIKE 'vrm_workflow_logs'");
    if (!$q2 || mysqli_num_rows($q2) === 0) {
        return false;
    }

    if (!vrm_workflow_logs_has_metadata_column($db)) {
        @mysqli_query(
            $db,
            'ALTER TABLE vrm_workflow_logs
             ADD COLUMN metadata JSON NULL DEFAULT NULL AFTER user_id'
        );
    }

    $idx = mysqli_query($db, "SHOW INDEX FROM vrm_workflow_logs WHERE Key_name = 'idx_vrm_wf_logs_assessment_created'");
    if (!$idx || mysqli_num_rows($idx) === 0) {
        @mysqli_query(
            $db,
            'ALTER TABLE vrm_workflow_logs
             ADD INDEX idx_vrm_wf_logs_assessment_created (assessment_id, created_at)'
        );
    }

    return true;
}

/**
 * Human-readable action label.
 */
function vrm_workflow_action_label(string $action): string
{
    return match ($action) {
        'assign_team_leader' => 'Assigned Team Leader',
        'send_to_team_leader' => 'Sent to Team Leader',
        'assign_reviewer' => 'Assigned Reviewer',
        'submit_review' => 'Submitted Review',
        'approve' => 'Approved Assessment',
        'reopen' => 'Re-opened Assessment',
        'email_sent' => 'Email Sent',
        'return_review' => 'Returned to Reviewer',
        default => $action !== '' ? ucwords(str_replace('_', ' ', $action)) : 'Unknown action',
    };
}

/**
 * Human-readable lifecycle status label.
 */
function vrm_workflow_status_label(string $status): string
{
    return match ($status) {
        'Draft' => 'Draft',
        'Assigned' => 'Assigned',
        'ASSIGNED_TO_TEAM_LEADER' => 'Assigned to Team Leader',
        'IN_REVIEW' => 'In Review',
        'REVIEW_IN_PROGRESS' => 'Review In Progress',
        'PENDING_TEAM_LEADER_APPROVAL' => 'Pending Team Leader Approval',
        'FINAL_APPROVED' => 'Final Approved',
        'Approved' => 'Approved',
        'Signed' => 'Signed',
        'Rejected' => 'Rejected',
        'Under_Review' => 'Under Review',
        'Review_Completed' => 'Review Completed',
        'Pending_Approval' => 'Pending Approval',
        'Submitted' => 'Submitted',
        '' => '—',
        default => $status,
    };
}

/**
 * Step index 1–6 for progress bar (0 = unknown/rejected).
 */
function vrm_workflow_step_index(string $status): int
{
    return match ($status) {
        'Draft' => 1,
        'Assigned', 'ASSIGNED_TO_TEAM_LEADER' => 2,
        'IN_REVIEW' => 3,
        'REVIEW_IN_PROGRESS', 'Under_Review' => 4,
        'PENDING_TEAM_LEADER_APPROVAL', 'Pending_Approval', 'Submitted', 'Review_Completed' => 5,
        'FINAL_APPROVED', 'Approved', 'Signed' => 6,
        default => 0,
    };
}

/**
 * Fixed step definitions for the progress bar.
 *
 * @return list<array{index: int, key: string, label: string}>
 */
function vrm_workflow_step_definitions(): array
{
    return [
        ['index' => 1, 'key' => 'Draft', 'label' => 'Draft'],
        ['index' => 2, 'key' => 'ASSIGNED_TO_TEAM_LEADER', 'label' => 'Assigned to Team Leader'],
        ['index' => 3, 'key' => 'IN_REVIEW', 'label' => 'In Review'],
        ['index' => 4, 'key' => 'REVIEW_IN_PROGRESS', 'label' => 'Review In Progress'],
        ['index' => 5, 'key' => 'PENDING_TEAM_LEADER_APPROVAL', 'label' => 'Pending Team Leader Approval'],
        ['index' => 6, 'key' => 'FINAL_APPROVED', 'label' => 'Final Approved'],
    ];
}

function vrm_get_user_name(mysqli $db, int $user_id): string
{
    if ($user_id <= 0) {
        return '—';
    }
    static $cache = [];
    if (isset($cache[$user_id])) {
        return $cache[$user_id];
    }
    $stmt = mysqli_prepare($db, 'SELECT `name` FROM `user` WHERE `value` = ? LIMIT 1');
    if ($stmt === false) {
        $cache[$user_id] = 'User #' . $user_id;

        return $cache[$user_id];
    }
    mysqli_stmt_bind_param($stmt, 'i', $user_id);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    mysqli_stmt_close($stmt);
    $name = trim((string) ($row['name'] ?? ''));
    $cache[$user_id] = $name !== '' ? $name : ('User #' . $user_id);

    return $cache[$user_id];
}

/**
 * @return list<array<string, mixed>>
 */
function vrm_get_workflow_logs(mysqli $db, int $assessment_id, int $limit = 50, int $offset = 0): array
{
    if ($assessment_id <= 0) {
        return [];
    }
    vrm_workflow_logs_schema_ready($db);
    $limit = max(1, min(50, $limit));
    $offset = max(0, $offset);
    $hasMeta = vrm_workflow_logs_has_metadata_column($db);
    $cols = 'id, assessment_id, action, from_status, to_status, user_id, created_at'
        . ($hasMeta ? ', metadata' : '');
    $sql = "SELECT {$cols}
            FROM vrm_workflow_logs
            WHERE assessment_id = ?
            ORDER BY created_at DESC, id DESC
            LIMIT {$limit} OFFSET {$offset}";
    $stmt = mysqli_prepare($db, $sql);
    if ($stmt === false) {
        return [];
    }
    mysqli_stmt_bind_param($stmt, 'i', $assessment_id);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $rows = [];
    if ($res) {
        while ($row = mysqli_fetch_assoc($res)) {
            // Aliases for Phase 13 naming.
            $row['performed_by'] = (int) ($row['user_id'] ?? 0);
            $row['performed_at'] = (string) ($row['created_at'] ?? '');
            if (!$hasMeta) {
                $row['metadata'] = null;
            }
            $rows[] = $row;
        }
    }
    mysqli_stmt_close($stmt);

    return $rows;
}

function vrm_workflow_logs_count(mysqli $db, int $assessment_id): int
{
    if ($assessment_id <= 0 || !vrm_workflow_logs_schema_ready($db)) {
        return 0;
    }
    $stmt = mysqli_prepare($db, 'SELECT COUNT(*) AS c FROM vrm_workflow_logs WHERE assessment_id = ?');
    if ($stmt === false) {
        return 0;
    }
    mysqli_stmt_bind_param($stmt, 'i', $assessment_id);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $c = (int) (mysqli_fetch_assoc($res)['c'] ?? 0);
    mysqli_stmt_close($stmt);

    return $c;
}

/**
 * Decode metadata JSON to array.
 *
 * @param mixed $raw
 * @return array<string, mixed>
 */
function vrm_workflow_decode_metadata($raw): array
{
    if (is_array($raw)) {
        return $raw;
    }
    if (!is_string($raw) || trim($raw) === '') {
        return [];
    }
    $decoded = json_decode($raw, true);

    return is_array($decoded) ? $decoded : [];
}

/**
 * Format one log row for UI (all strings escaped by caller where needed).
 *
 * @param array<string, mixed> $log
 * @return array{
 *   time: string,
 *   user_id: int,
 *   user_name: string,
 *   action: string,
 *   action_label: string,
 *   from_status: string,
 *   to_status: string,
 *   from_label: string,
 *   to_label: string,
 *   context: string,
 *   success: bool,
 *   metadata: array<string, mixed>
 * }
 */
function vrm_format_workflow_action(mysqli $db, array $log): array
{
    $userId = (int) ($log['performed_by'] ?? $log['user_id'] ?? 0);
    $from = (string) ($log['from_status'] ?? '');
    $to = (string) ($log['to_status'] ?? '');
    $action = (string) ($log['action'] ?? '');
    $meta = vrm_workflow_decode_metadata($log['metadata'] ?? null);
    $context = '';

    if ($action === 'assign_team_leader') {
        $tlId = (int) ($meta['team_leader_user_id'] ?? $meta['assignee_user_id'] ?? 0);
        if ($tlId > 0) {
            $context = 'Team Leader: ' . vrm_get_user_name($db, $tlId);
        } elseif (!empty($meta['team_leader_name'])) {
            $context = 'Team Leader: ' . (string) $meta['team_leader_name'];
        }
    } elseif ($action === 'assign_reviewer') {
        $revId = (int) ($meta['reviewer_user_id'] ?? $meta['assignee_user_id'] ?? 0);
        if ($revId > 0) {
            $context = 'Reviewer: ' . vrm_get_user_name($db, $revId);
        } elseif (!empty($meta['reviewer_name'])) {
            $context = 'Reviewer: ' . (string) $meta['reviewer_name'];
        }
    } elseif ($action === 'reopen') {
        $reason = trim((string) ($meta['reason'] ?? $meta['notes'] ?? ''));
        if ($reason !== '') {
            $context = 'Reason: ' . $reason;
        }
    } elseif ($action === 'send_to_team_leader') {
        $tlId = (int) ($meta['team_leader_user_id'] ?? 0);
        if ($tlId > 0) {
            $context = 'Team Leader: ' . vrm_get_user_name($db, $tlId);
        }
    }

    return [
        'time' => (string) ($log['performed_at'] ?? $log['created_at'] ?? ''),
        'user_id' => $userId,
        'user_name' => vrm_get_user_name($db, $userId),
        'action' => $action,
        'action_label' => vrm_workflow_action_label($action),
        'from_status' => $from,
        'to_status' => $to,
        'from_label' => vrm_workflow_status_label($from),
        'to_label' => $to !== '' ? vrm_workflow_status_label($to) : '— (failed / denied)',
        'context' => $context,
        'success' => $to !== '',
        'metadata' => $meta,
    ];
}
