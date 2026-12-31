<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * Assessment SLA: due dates + review/approval duration tracking.
 */

function vrm_sla_table_ready(mysqli $db): bool
{
    if (function_exists('vrm_table_exists') && vrm_table_exists($db, 'vrm_assessment_sla')) {
        return true;
    }
    $check = mysqli_query(
        $db,
        "SELECT 1 FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = 'vrm_assessment_sla' LIMIT 1"
    );
    if ($check && mysqli_fetch_row($check)) {
        return true;
    }

    $sql_file = realpath(__DIR__ . '/../../database/migrations/046_vrm_assessment_sla.sql');
    if ($sql_file && is_readable($sql_file)) {
        $sql = file_get_contents($sql_file);
        if ($sql !== false && trim($sql) !== '') {
            mysqli_query($db, $sql);
        }
    }

    $ok = mysqli_query(
        $db,
        "CREATE TABLE IF NOT EXISTS vrm_assessment_sla (
            assessment_id INT NOT NULL,
            assignment_due_date DATETIME NULL DEFAULT NULL,
            review_due_date DATETIME NULL DEFAULT NULL,
            approval_due_date DATETIME NULL DEFAULT NULL,
            completed_at DATETIME NULL DEFAULT NULL,
            review_duration_seconds INT UNSIGNED NULL DEFAULT NULL,
            approval_duration_seconds INT UNSIGNED NULL DEFAULT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (assessment_id),
            KEY idx_vrm_sla_review_due (review_due_date),
            KEY idx_vrm_sla_approval_due (approval_due_date),
            KEY idx_vrm_sla_completed (completed_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );

    return (bool) $ok;
}

function vrm_sla_days_setting(string $key, int $default): int
{
    if (function_exists('get_setting')) {
        $raw = get_setting($key);
        if ($raw !== false && $raw !== null && $raw !== '' && is_numeric($raw)) {
            $n = (int) $raw;
            if ($n > 0 && $n <= 365) {
                return $n;
            }
        }
    }

    return $default;
}

function vrm_sla_assignment_days(): int
{
    return vrm_sla_days_setting('vrm_sla_assignment_days', 5);
}

function vrm_sla_review_days(): int
{
    return vrm_sla_days_setting('vrm_sla_review_days', 7);
}

function vrm_sla_approval_days(): int
{
    return vrm_sla_days_setting('vrm_sla_approval_days', 3);
}

/**
 * @return array<string, mixed>|null
 */
function vrm_sla_get(mysqli $db, int $assessment_id): ?array
{
    if ($assessment_id <= 0 || !vrm_sla_table_ready($db)) {
        return null;
    }
    $stmt = mysqli_prepare($db, 'SELECT * FROM vrm_assessment_sla WHERE assessment_id = ? LIMIT 1');
    if ($stmt === false) {
        return null;
    }
    mysqli_stmt_bind_param($stmt, 'i', $assessment_id);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    mysqli_stmt_close($stmt);

    return $row ?: null;
}

function vrm_sla_ensure_row(mysqli $db, int $assessment_id): bool
{
    if ($assessment_id <= 0 || !vrm_sla_table_ready($db)) {
        return false;
    }
    $stmt = mysqli_prepare(
        $db,
        'INSERT IGNORE INTO vrm_assessment_sla (assessment_id, created_at)
         VALUES (?, CURRENT_TIMESTAMP)'
    );
    if ($stmt === false) {
        return false;
    }
    mysqli_stmt_bind_param($stmt, 'i', $assessment_id);
    $ok = mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);

    return $ok;
}

/**
 * Assignment created → set due dates.
 * TEAM_LEADER → assignment_due_date
 * REVIEWER → review_due_date (spec: set review_due_date)
 */
function vrm_sla_on_assignment_created(mysqli $db, int $assessment_id, string $role): void
{
    if ($assessment_id <= 0 || !vrm_sla_ensure_row($db, $assessment_id)) {
        return;
    }

    if ($role === 'TEAM_LEADER') {
        $days = vrm_sla_assignment_days();
        mysqli_query(
            $db,
            "UPDATE vrm_assessment_sla
             SET assignment_due_date = DATE_ADD(NOW(), INTERVAL {$days} DAY),
                 updated_at = CURRENT_TIMESTAMP
             WHERE assessment_id = {$assessment_id}
               AND (assignment_due_date IS NULL OR completed_at IS NULL)"
        );

        return;
    }

    if ($role === 'REVIEWER') {
        $days = vrm_sla_review_days();
        mysqli_query(
            $db,
            "UPDATE vrm_assessment_sla
             SET review_due_date = DATE_ADD(NOW(), INTERVAL {$days} DAY),
                 updated_at = CURRENT_TIMESTAMP
             WHERE assessment_id = {$assessment_id}"
        );
    }
}

/**
 * Review submitted/completed → calculate review duration (seconds).
 */
function vrm_sla_on_review_submitted(mysqli $db, int $assessment_id): void
{
    if ($assessment_id <= 0 || !vrm_sla_ensure_row($db, $assessment_id)) {
        return;
    }

    $duration = null;
    $stmt = mysqli_prepare(
        $db,
        "SELECT assigned_at, completed_at
         FROM vrm_assessment_assignments
         WHERE assessment_id = ? AND assigned_role = 'REVIEWER'
         ORDER BY id DESC LIMIT 1"
    );
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, 'i', $assessment_id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        mysqli_stmt_close($stmt);
        if ($row) {
            $start = strtotime((string) ($row['assigned_at'] ?? ''));
            $end = strtotime((string) ($row['completed_at'] ?? '')) ?: time();
            if ($start > 0 && $end >= $start) {
                $duration = (int) ($end - $start);
            }
        }
    }

    if ($duration === null) {
        return;
    }

    $upd = mysqli_prepare(
        $db,
        'UPDATE vrm_assessment_sla
         SET review_duration_seconds = ?, updated_at = CURRENT_TIMESTAMP
         WHERE assessment_id = ?'
    );
    if ($upd) {
        mysqli_stmt_bind_param($upd, 'ii', $duration, $assessment_id);
        mysqli_stmt_execute($upd);
        mysqli_stmt_close($upd);
    }
}

/**
 * Sent for approval → set approval_due_date.
 */
function vrm_sla_on_sent_for_approval(mysqli $db, int $assessment_id): void
{
    if ($assessment_id <= 0 || !vrm_sla_ensure_row($db, $assessment_id)) {
        return;
    }
    // Ensure review duration captured if complete_review was skipped.
    $existing = vrm_sla_get($db, $assessment_id);
    if ($existing !== null && empty($existing['review_duration_seconds'])) {
        vrm_sla_on_review_submitted($db, $assessment_id);
    }

    $days = vrm_sla_approval_days();
    mysqli_query(
        $db,
        "UPDATE vrm_assessment_sla
         SET approval_due_date = DATE_ADD(NOW(), INTERVAL {$days} DAY),
             updated_at = CURRENT_TIMESTAMP
         WHERE assessment_id = {$assessment_id}"
    );
}

/**
 * Approval completed → completed_at + approval duration.
 */
function vrm_sla_on_approval_completed(mysqli $db, int $assessment_id): void
{
    if ($assessment_id <= 0 || !vrm_sla_ensure_row($db, $assessment_id)) {
        return;
    }

    $start = null;
    $stmt = mysqli_prepare(
        $db,
        'SELECT submitted_at, team_lead_approved_at, updated_at
         FROM vendor_risk_assessments WHERE id = ? LIMIT 1'
    );
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, 'i', $assessment_id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        mysqli_stmt_close($stmt);
        if ($row) {
            $start = strtotime((string) ($row['submitted_at'] ?? '')) ?: null;
        }
    }

    $end = time();
    $duration = ($start !== null && $end >= $start) ? (int) ($end - $start) : null;

    if ($duration !== null) {
        $upd = mysqli_prepare(
            $db,
            'UPDATE vrm_assessment_sla
             SET completed_at = CURRENT_TIMESTAMP,
                 approval_duration_seconds = ?,
                 updated_at = CURRENT_TIMESTAMP
             WHERE assessment_id = ?'
        );
        if ($upd) {
            mysqli_stmt_bind_param($upd, 'ii', $duration, $assessment_id);
            mysqli_stmt_execute($upd);
            mysqli_stmt_close($upd);
        }

        return;
    }

    mysqli_query(
        $db,
        "UPDATE vrm_assessment_sla
         SET completed_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP
         WHERE assessment_id = {$assessment_id}"
    );
}

/**
 * Whether any open due date is past and work not completed.
 *
 * @param array<string, mixed>|null $sla
 */
function vrm_sla_is_overdue(?array $sla, ?string $assessment_status = null): bool
{
    if ($sla === null || !empty($sla['completed_at'])) {
        return false;
    }
    if ($assessment_status !== null
        && in_array($assessment_status, ['Approved', 'Signed', 'Rejected'], true)
    ) {
        return false;
    }

    $now = time();
    foreach (['assignment_due_date', 'review_due_date', 'approval_due_date'] as $col) {
        $raw = (string) ($sla[$col] ?? '');
        if ($raw === '') {
            continue;
        }
        $ts = strtotime($raw);
        if ($ts !== false && $ts < $now) {
            // Only flag relevant due date for current lifecycle stage when status known.
            if ($assessment_status === null) {
                return true;
            }
            if ($col === 'approval_due_date'
                && in_array($assessment_status, ['Pending_Approval', 'Submitted'], true)
            ) {
                return true;
            }
            if ($col === 'review_due_date'
                && in_array($assessment_status, ['Assigned', 'Under_Review', 'Review_Completed'], true)
            ) {
                return true;
            }
            if ($col === 'assignment_due_date'
                && in_array($assessment_status, ['Draft', 'Assigned'], true)
            ) {
                return true;
            }
        }
    }

    return false;
}

/**
 * Dashboard metrics (used by Phase 10.6 dashboard; available now).
 *
 * @return array{
 *   average_review_time_seconds: ?float,
 *   average_approval_time_seconds: ?float,
 *   overdue_assessment_count: int,
 *   completed_count: int,
 *   tracked_count: int
 * }
 */
function vrm_sla_dashboard_metrics(mysqli $db): array
{
    $empty = [
        'average_review_time_seconds' => null,
        'average_approval_time_seconds' => null,
        'overdue_assessment_count' => 0,
        'completed_count' => 0,
        'tracked_count' => 0,
    ];
    if (!vrm_sla_table_ready($db)) {
        return $empty;
    }

    $avgReview = null;
    $avgApproval = null;
    $q = mysqli_query(
        $db,
        'SELECT
            AVG(review_duration_seconds) AS avg_review,
            AVG(approval_duration_seconds) AS avg_approval,
            SUM(CASE WHEN completed_at IS NOT NULL THEN 1 ELSE 0 END) AS completed_count,
            COUNT(*) AS tracked_count
         FROM vrm_assessment_sla'
    );
    if ($q && ($row = mysqli_fetch_assoc($q))) {
        if ($row['avg_review'] !== null) {
            $avgReview = (float) $row['avg_review'];
        }
        if ($row['avg_approval'] !== null) {
            $avgApproval = (float) $row['avg_approval'];
        }
        $empty['completed_count'] = (int) ($row['completed_count'] ?? 0);
        $empty['tracked_count'] = (int) ($row['tracked_count'] ?? 0);
    }

    $overdue = 0;
    $oq = mysqli_query(
        $db,
        "SELECT s.*, a.status
         FROM vrm_assessment_sla s
         INNER JOIN vendor_risk_assessments a ON a.id = s.assessment_id
         WHERE s.completed_at IS NULL
           AND a.status NOT IN ('Approved','Signed','Rejected')
           AND (
                (s.review_due_date IS NOT NULL AND s.review_due_date < NOW()
                    AND a.status IN ('Assigned','Under_Review','Review_Completed'))
             OR (s.approval_due_date IS NOT NULL AND s.approval_due_date < NOW()
                    AND a.status IN ('Pending_Approval','Submitted'))
             OR (s.assignment_due_date IS NOT NULL AND s.assignment_due_date < NOW()
                    AND a.status IN ('Draft','Assigned'))
           )"
    );
    if ($oq) {
        $overdue = (int) mysqli_num_rows($oq);
    }

    return [
        'average_review_time_seconds' => $avgReview,
        'average_approval_time_seconds' => $avgApproval,
        'overdue_assessment_count' => $overdue,
        'completed_count' => $empty['completed_count'],
        'tracked_count' => $empty['tracked_count'],
    ];
}

function vrm_sla_format_duration(?int $seconds): string
{
    if ($seconds === null || $seconds < 0) {
        return '—';
    }
    if ($seconds < 60) {
        return $seconds . 's';
    }
    $mins = intdiv($seconds, 60);
    if ($mins < 60) {
        return $mins . 'm';
    }
    $hours = intdiv($mins, 60);
    $remMins = $mins % 60;
    if ($hours < 48) {
        return $hours . 'h' . ($remMins > 0 ? ' ' . $remMins . 'm' : '');
    }
    $days = intdiv($hours, 24);
    $remHours = $hours % 24;

    return $days . 'd' . ($remHours > 0 ? ' ' . $remHours . 'h' : '');
}
