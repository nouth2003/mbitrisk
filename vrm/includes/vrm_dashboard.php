<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * RBAC-scoped VRM dashboard metrics. Never queries the full VRM corpus for
 * restricted users — always applies vrm_sql_assessment_visibility (+ assignment).
 */

require_once(realpath(__DIR__ . '/vrm_api_security.php'));
require_once(realpath(__DIR__ . '/vrm_assessment_sla.php'));

/**
 * SQL WHERE fragment for assessments visible to the user.
 * Unrestricted users (TPRM / system admin) get "1=1".
 */
function vrm_dashboard_assessment_scope_sql(mysqli $db, int $user_id, string $alias = 'a'): string
{
    if ($user_id <= 0) {
        return '0=1';
    }

    $vis = vrm_sql_assessment_visibility($db, $user_id, $alias);
    $uid = (int) $user_id;
    $assign = '';
    if (function_exists('vrm_table_exists') && vrm_table_exists($db, 'vrm_assessment_assignments')) {
        $assign = "EXISTS (
            SELECT 1 FROM vrm_assessment_assignments va
            WHERE va.assessment_id = {$alias}.id AND va.assigned_user_id = {$uid}
        )";
    }

    if ($vis === null) {
        return '1=1';
    }
    if ($assign !== '') {
        return "({$vis} OR {$assign})";
    }

    return $vis;
}

/**
 * @return array{
 *   draft:int, assigned:int, review:int, approval:int, approved:int, signed:int, total:int
 * }
 */
function vrm_dashboard_status_counts(mysqli $db, int $user_id): array
{
    $scope = vrm_dashboard_assessment_scope_sql($db, $user_id, 'a');
    $counts = [
        'draft' => 0,
        'assigned' => 0,
        'review' => 0,
        'approval' => 0,
        'approved' => 0,
        'signed' => 0,
        'total' => 0,
    ];

    $sql = "SELECT a.status, COUNT(*) AS cnt
            FROM vendor_risk_assessments a
            WHERE {$scope}
            GROUP BY a.status";
    $res = mysqli_query($db, $sql);
    if (!$res) {
        error_log('[VRM DASHBOARD] status_counts: ' . mysqli_error($db));

        return $counts;
    }

    while ($row = mysqli_fetch_assoc($res)) {
        $status = (string) ($row['status'] ?? '');
        $cnt = (int) ($row['cnt'] ?? 0);
        $counts['total'] += $cnt;
        switch ($status) {
            case 'Draft':
                $counts['draft'] += $cnt;
                break;
            case 'Assigned':
                $counts['assigned'] += $cnt;
                break;
            case 'Under_Review':
            case 'Review_Completed':
                $counts['review'] += $cnt;
                break;
            case 'Pending_Approval':
            case 'Submitted':
                $counts['approval'] += $cnt;
                break;
            case 'Approved':
                $counts['approved'] += $cnt;
                break;
            case 'Signed':
                $counts['signed'] += $cnt;
                break;
            default:
                break;
        }
    }

    return $counts;
}

/**
 * Active reviewer workload within scoped assessments.
 *
 * @return list<array{user_id:int, name:string, pending:int}>
 */
function vrm_dashboard_reviewer_workload(mysqli $db, int $user_id, int $limit = 50): array
{
    $out = [];
    if (!function_exists('vrm_table_exists') || !vrm_table_exists($db, 'vrm_assessment_assignments')) {
        return $out;
    }

    $scope = vrm_dashboard_assessment_scope_sql($db, $user_id, 'a');
    $limit = max(1, min(200, $limit));
    $sql = "SELECT va.assigned_user_id AS user_id,
                   COALESCE(u.name, CONCAT('User #', va.assigned_user_id)) AS name,
                   COUNT(*) AS pending
            FROM vrm_assessment_assignments va
            INNER JOIN vendor_risk_assessments a ON a.id = va.assessment_id
            LEFT JOIN `user` u ON u.value = va.assigned_user_id
            WHERE va.assigned_role = 'REVIEWER'
              AND va.status IN ('ASSIGNED','ACCEPTED','IN_PROGRESS')
              AND {$scope}
            GROUP BY va.assigned_user_id, u.name
            ORDER BY pending DESC, name ASC
            LIMIT {$limit}";
    $res = mysqli_query($db, $sql);
    if (!$res) {
        error_log('[VRM DASHBOARD] reviewer_workload: ' . mysqli_error($db));

        return $out;
    }
    while ($row = mysqli_fetch_assoc($res)) {
        $out[] = [
            'user_id' => (int) ($row['user_id'] ?? 0),
            'name' => (string) ($row['name'] ?? ''),
            'pending' => (int) ($row['pending'] ?? 0),
        ];
    }

    return $out;
}

/**
 * Overdue SLA rows for scoped assessments (open work only).
 *
 * @return array{count:int, items:list<array<string,mixed>>}
 */
function vrm_dashboard_overdue_reviews(mysqli $db, int $user_id, int $limit = 25): array
{
    $result = ['count' => 0, 'items' => []];
    if (!vrm_sla_table_ready($db)) {
        return $result;
    }

    $scope = vrm_dashboard_assessment_scope_sql($db, $user_id, 'a');
    $limit = max(1, min(100, $limit));

    $countSql = "SELECT COUNT(*) AS cnt
                 FROM vrm_assessment_sla s
                 INNER JOIN vendor_risk_assessments a ON a.id = s.assessment_id
                 WHERE {$scope}
                   AND s.completed_at IS NULL
                   AND a.status NOT IN ('Approved','Signed','Rejected')
                   AND (
                        (s.review_due_date IS NOT NULL AND s.review_due_date < NOW()
                            AND a.status IN ('Assigned','Under_Review','Review_Completed'))
                     OR (s.approval_due_date IS NOT NULL AND s.approval_due_date < NOW()
                            AND a.status IN ('Pending_Approval','Submitted'))
                     OR (s.assignment_due_date IS NOT NULL AND s.assignment_due_date < NOW()
                            AND a.status IN ('Draft','Assigned'))
                   )";
    $cq = mysqli_query($db, $countSql);
    if ($cq && ($crow = mysqli_fetch_assoc($cq))) {
        $result['count'] = (int) ($crow['cnt'] ?? 0);
    }

    $listSql = "SELECT a.id, a.status, v.name AS vendor_name,
                       s.assignment_due_date, s.review_due_date, s.approval_due_date
                FROM vrm_assessment_sla s
                INNER JOIN vendor_risk_assessments a ON a.id = s.assessment_id
                LEFT JOIN vendors v ON v.id = a.vendor_id
                WHERE {$scope}
                  AND s.completed_at IS NULL
                  AND a.status NOT IN ('Approved','Signed','Rejected')
                  AND (
                       (s.review_due_date IS NOT NULL AND s.review_due_date < NOW()
                           AND a.status IN ('Assigned','Under_Review','Review_Completed'))
                    OR (s.approval_due_date IS NOT NULL AND s.approval_due_date < NOW()
                           AND a.status IN ('Pending_Approval','Submitted'))
                    OR (s.assignment_due_date IS NOT NULL AND s.assignment_due_date < NOW()
                           AND a.status IN ('Draft','Assigned'))
                  )
                ORDER BY COALESCE(s.review_due_date, s.approval_due_date, s.assignment_due_date) ASC
                LIMIT {$limit}";
    $lq = mysqli_query($db, $listSql);
    if ($lq) {
        while ($row = mysqli_fetch_assoc($lq)) {
            $result['items'][] = $row;
        }
    }

    return $result;
}

/**
 * Average cycle-time seconds between lifecycle milestones (scoped).
 *
 * @return array{
 *   created_to_assigned:?float,
 *   assigned_to_reviewed:?float,
 *   reviewed_to_approved:?float,
 *   approved_to_signed:?float,
 *   created_to_signed:?float
 * }
 */
function vrm_dashboard_cycle_times(mysqli $db, int $user_id): array
{
    $out = [
        'created_to_assigned' => null,
        'assigned_to_reviewed' => null,
        'reviewed_to_approved' => null,
        'approved_to_signed' => null,
        'created_to_signed' => null,
    ];
    $scope = vrm_dashboard_assessment_scope_sql($db, $user_id, 'a');

    $hasAssignments = function_exists('vrm_table_exists') && vrm_table_exists($db, 'vrm_assessment_assignments');
    $hasSigned = function_exists('vrm_table_exists') && vrm_table_exists($db, 'vrm_signed_documents');
    $hasSubmitted = function_exists('vrm_table_has_column')
        && vrm_table_has_column($db, 'vendor_risk_assessments', 'submitted_at');
    $hasTlApproved = function_exists('vrm_table_has_column')
        && vrm_table_has_column($db, 'vendor_risk_assessments', 'team_lead_approved_at');

    $assignedExpr = $hasAssignments
        ? '(SELECT MIN(va.assigned_at) FROM vrm_assessment_assignments va WHERE va.assessment_id = a.id)'
        : 'NULL';
    $reviewedExpr = $hasAssignments
        ? "(SELECT MIN(va.completed_at) FROM vrm_assessment_assignments va
            WHERE va.assessment_id = a.id AND va.assigned_role = 'REVIEWER' AND va.completed_at IS NOT NULL)"
        : 'NULL';
    $approvedExpr = $hasTlApproved
        ? 'a.team_lead_approved_at'
        : ($hasSubmitted ? 'a.submitted_at' : 'NULL');
    $signedExpr = $hasSigned
        ? '(SELECT MIN(sd.signed_at) FROM vrm_signed_documents sd WHERE sd.assessment_id = a.id)'
        : 'NULL';

    $sql = "SELECT
                AVG(TIMESTAMPDIFF(SECOND, a.created_at, {$assignedExpr})) AS created_to_assigned,
                AVG(TIMESTAMPDIFF(SECOND, {$assignedExpr}, {$reviewedExpr})) AS assigned_to_reviewed,
                AVG(TIMESTAMPDIFF(SECOND, {$reviewedExpr}, {$approvedExpr})) AS reviewed_to_approved,
                AVG(TIMESTAMPDIFF(SECOND, {$approvedExpr}, {$signedExpr})) AS approved_to_signed,
                AVG(TIMESTAMPDIFF(SECOND, a.created_at, {$signedExpr})) AS created_to_signed
            FROM vendor_risk_assessments a
            WHERE {$scope}";
    $res = mysqli_query($db, $sql);
    if (!$res) {
        error_log('[VRM DASHBOARD] cycle_times: ' . mysqli_error($db));

        return $out;
    }
    $row = mysqli_fetch_assoc($res) ?: [];
    foreach (array_keys($out) as $key) {
        if (isset($row[$key]) && $row[$key] !== null && is_numeric($row[$key])) {
            $val = (float) $row[$key];
            if ($val >= 0) {
                $out[$key] = $val;
            }
        }
    }

    return $out;
}

/**
 * Scoped average SLA durations (seconds).
 *
 * @return array{average_review_time_seconds:?float, average_approval_time_seconds:?float}
 */
function vrm_dashboard_sla_averages(mysqli $db, int $user_id): array
{
    $out = [
        'average_review_time_seconds' => null,
        'average_approval_time_seconds' => null,
    ];
    if (!vrm_sla_table_ready($db)) {
        return $out;
    }
    $scope = vrm_dashboard_assessment_scope_sql($db, $user_id, 'a');
    $sql = "SELECT AVG(s.review_duration_seconds) AS avg_review,
                   AVG(s.approval_duration_seconds) AS avg_approval
            FROM vrm_assessment_sla s
            INNER JOIN vendor_risk_assessments a ON a.id = s.assessment_id
            WHERE {$scope}";
    $res = mysqli_query($db, $sql);
    if ($res && ($row = mysqli_fetch_assoc($res))) {
        if ($row['avg_review'] !== null && is_numeric($row['avg_review'])) {
            $out['average_review_time_seconds'] = (float) $row['avg_review'];
        }
        if ($row['avg_approval'] !== null && is_numeric($row['avg_approval'])) {
            $out['average_approval_time_seconds'] = (float) $row['avg_approval'];
        }
    }

    return $out;
}

/**
 * Full dashboard payload for a user (all sections RBAC-scoped).
 *
 * @return array<string, mixed>
 */
function vrm_dashboard_build(mysqli $db, int $user_id): array
{
    $overdue = vrm_dashboard_overdue_reviews($db, $user_id);
    $slaAvg = vrm_dashboard_sla_averages($db, $user_id);

    return [
        'status' => vrm_dashboard_status_counts($db, $user_id),
        'reviewer_workload' => vrm_dashboard_reviewer_workload($db, $user_id),
        'sla' => [
            'overdue_count' => $overdue['count'],
            'overdue_items' => $overdue['items'],
            'average_review_time_seconds' => $slaAvg['average_review_time_seconds'],
            'average_approval_time_seconds' => $slaAvg['average_approval_time_seconds'],
        ],
        'cycle_time' => vrm_dashboard_cycle_times($db, $user_id),
        'scoped' => vrm_sql_assessment_visibility($db, $user_id, 'a') !== null,
    ];
}
