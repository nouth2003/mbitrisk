<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/vrm_assessment_lifecycle.php'));

require_once realpath(__DIR__ . '/vrm_rbac.php');

/** Default / legacy Team Lead step_order (dynamic chains use vrm_approval_steps). */
const VRM_APPROVAL_LEVEL_TEAM_LEAD = 1;

/**
 * New workflow columns present on vendor_risk_assessments.
 */
function vrm_assessment_approval_schema_v2(mysqli $db): bool
{
    return vrm_table_has_column($db, 'vendor_risk_assessments', 'team_lead_approved_by');
}

/**
 * SQL fragments for list/detail queries (new schema with legacy fallback).
 *
 * @return array<string, string>
 */
function vrm_assessment_approval_sql_fragments(mysqli $db): array
{
    if (vrm_assessment_approval_schema_v2($db)) {
        return [
            'submitted_at_expr' => 'COALESCE(a.submitted_at, a.updated_at) AS submitted_at',
            'submitted_by_join' => 'LEFT JOIN `user` subu ON subu.value = COALESCE(a.submitted_by, a.requested_by)',
            'submitted_by_name' => 'subu.name AS submitted_by_name',
            'requested_by_name' => 'subu.name AS requested_by_name',
            'team_lead_join' => 'LEFT JOIN `user` tla ON tla.value = a.team_lead_approved_by',
            'team_lead_approver_name' => 'tla.name AS team_lead_approver_name',
            'team_lead_approved_at' => 'a.team_lead_approved_at',
            // Status is SoT for pending queue; legacy TL columns are compat-only.
            'pending_predicate' => '(' . vrm_sql_pending_approval_status_in('a') . ')',
        ];
    }

    return [
        'submitted_at_expr' => 'a.updated_at AS submitted_at',
        'submitted_by_join' => 'LEFT JOIN `user` subu ON subu.value = a.requested_by',
        'submitted_by_name' => 'subu.name AS submitted_by_name',
        'requested_by_name' => 'subu.name AS requested_by_name',
        'team_lead_join' => 'LEFT JOIN `user` tla ON tla.value = a.approved_by_team_lead',
        'team_lead_approver_name' => 'tla.name AS team_lead_approver_name',
        'team_lead_approved_at' => 'a.approval_date AS team_lead_approved_at',
        'pending_predicate' => '(' . vrm_sql_pending_approval_status_in('a') . ')',
    ];
}

/**
 * @param array<string, mixed> $row
 */
function vrm_assessment_team_lead_approved_by_id(array $row): int
{
    if (!empty($row['team_lead_approved_by'])) {
        return (int) $row['team_lead_approved_by'];
    }

    return (int) ($row['approved_by_team_lead'] ?? 0);
}

/**
 * @param array<string, mixed> $row
 */
function vrm_assessment_is_pending_team_lead(array $row): bool
{
    $status = (string) ($row['status'] ?? '');

    return vrm_assessment_is_pending_approval_status($status)
        && vrm_assessment_team_lead_approved_by_id($row) <= 0;
}

/**
 * Mark assessment pending approval (lifecycle → Pending_Approval).
 * Accepts Draft / Assigned / Review_Completed (assignment workflow).
 * Legacy 'Submitted' remains readable as pending.
 */
function vrm_mark_assessment_submitted(mysqli $db, int $assessment_id, int $user_id): bool
{
    if ($assessment_id <= 0 || $user_id <= 0) {
        return false;
    }

    vrm_ensure_assessment_lifecycle_status_enum();

    $from = "'Draft','Assigned','Review_Completed','Under_Review'";

    if (vrm_assessment_approval_schema_v2($db)) {
        $stmt = mysqli_prepare(
            $db,
            "UPDATE vendor_risk_assessments
             SET status = 'Pending_Approval', submitted_by = ?, submitted_at = CURRENT_TIMESTAMP,
                 updated_at = CURRENT_TIMESTAMP
             WHERE id = ? AND status IN ({$from})"
        );
        if ($stmt === false) {
            return false;
        }
        mysqli_stmt_bind_param($stmt, 'ii', $user_id, $assessment_id);
    } else {
        $stmt = mysqli_prepare(
            $db,
            "UPDATE vendor_risk_assessments
             SET status = 'Pending_Approval', requested_by = COALESCE(requested_by, ?),
                 updated_at = CURRENT_TIMESTAMP
             WHERE id = ? AND status IN ({$from})"
        );
        if ($stmt === false) {
            return false;
        }
        mysqli_stmt_bind_param($stmt, 'ii', $user_id, $assessment_id);
    }

    $ok = mysqli_stmt_execute($stmt) && mysqli_stmt_affected_rows($stmt) > 0;
    mysqli_stmt_close($stmt);

    if ($ok) {
        if (!function_exists('vrm_seed_approval_steps')) {
            require_once(realpath(__DIR__ . '/vrm_approval_steps.php'));
        }
        $ctx = function_exists('vrm_assessment_load_context')
            ? vrm_assessment_load_context($db, $assessment_id)
            : ['id' => $assessment_id];
        vrm_seed_approval_steps($db, $assessment_id, is_array($ctx) ? $ctx : ['id' => $assessment_id]);
    }

    return $ok;
}

/**
 * Team Lead approval → Approved / FINAL_APPROVED, or reject.
 * Phase 11.5: PENDING_TEAM_LEADER_APPROVAL → FINAL_APPROVED.
 * Legacy: Pending_Approval / Submitted → Approved.
 */
function vrm_apply_team_lead_approval_decision(
    mysqli $db,
    int $assessment_id,
    int $approver_id,
    bool $is_reject,
    ?string $rejection_reason = null
): bool {
    if ($assessment_id <= 0 || $approver_id <= 0) {
        return false;
    }

    $current = '';
    $st = mysqli_prepare($db, 'SELECT status FROM vendor_risk_assessments WHERE id = ? LIMIT 1');
    if ($st) {
        mysqli_stmt_bind_param($st, 'i', $assessment_id);
        mysqli_stmt_execute($st);
        $res = mysqli_stmt_get_result($st);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        mysqli_stmt_close($st);
        $current = (string) ($row['status'] ?? '');
    }

    $phase11 = ($current === 'PENDING_TEAM_LEADER_APPROVAL');
    $pendingIn = $phase11
        ? "'PENDING_TEAM_LEADER_APPROVAL'"
        : "'Pending_Approval','Submitted'";
    $approveStatus = $phase11 ? 'FINAL_APPROVED' : 'Approved';

    if ($is_reject) {
        $reason = $rejection_reason ?? '';
        if (vrm_assessment_approval_schema_v2($db)) {
            $sql = "UPDATE vendor_risk_assessments
                    SET status = 'Rejected', rejection_reason = ?,
                        team_lead_approved_by = NULL, team_lead_approved_at = NULL,
                        updated_at = CURRENT_TIMESTAMP
                    WHERE id = ? AND status IN ({$pendingIn})";
        } else {
            $sql = "UPDATE vendor_risk_assessments
                    SET status = 'Rejected', rejection_reason = ?,
                        approved_by_risk_coord = NULL, approved_by_team_lead = NULL,
                        updated_at = CURRENT_TIMESTAMP
                    WHERE id = ? AND status IN ({$pendingIn})";
        }
        $stmt = mysqli_prepare($db, $sql);
        if ($stmt === false) {
            return false;
        }
        mysqli_stmt_bind_param($stmt, 'si', $reason, $assessment_id);
    } elseif (vrm_assessment_approval_schema_v2($db)) {
        $stmt = mysqli_prepare(
            $db,
            "UPDATE vendor_risk_assessments
             SET status = ?, team_lead_approved_by = ?, team_lead_approved_at = CURRENT_TIMESTAMP,
                 updated_at = CURRENT_TIMESTAMP
             WHERE id = ? AND status IN ({$pendingIn})"
        );
        if ($stmt === false) {
            return false;
        }
        mysqli_stmt_bind_param($stmt, 'sii', $approveStatus, $approver_id, $assessment_id);
    } else {
        $stmt = mysqli_prepare(
            $db,
            "UPDATE vendor_risk_assessments
             SET status = ?, approved_by_team_lead = ?,
                 approval_date = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP
             WHERE id = ? AND status IN ({$pendingIn})"
        );
        if ($stmt === false) {
            return false;
        }
        mysqli_stmt_bind_param($stmt, 'sii', $approveStatus, $approver_id, $assessment_id);
    }

    $ok = mysqli_stmt_execute($stmt) && mysqli_stmt_affected_rows($stmt) > 0;
    mysqli_stmt_close($stmt);

    return $ok;
}

/**
 * Enrich list row for approval workflow DataTables.
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function vrm_enrich_assessment_approval_list_row(mysqli $db, array $row): array
{
    if (!function_exists('vrm_get_approval_chain')) {
        require_once realpath(__DIR__ . '/vrm_approval_engine.php');
    }

    $ctx = $row;
    if (empty($ctx['team_ids']) && !empty($ctx['id'])) {
        $loaded = vrm_assessment_load_context($db, (int) $ctx['id']);
        if ($loaded) {
            $ctx = array_merge($row, $loaded);
        }
    }

    $chain = vrm_get_approval_chain($ctx);
    $tl = vrm_build_approval_step_display(
        $db,
        $ctx,
        $chain,
        VRM_APPROVAL_LEVEL_TEAM_LEAD,
        (string) ($row['team_lead_approver_name'] ?? ''),
        vrm_assessment_team_lead_approved_by_id($row)
    );

    $row['team_lead_approval_status'] = $tl['status'];
    $row['team_lead_approver_name'] = $tl['approver_name'];
    $row['team_lead_pending_names'] = $tl['pending_names'];
    $row['team_lead_decided_at'] = $tl['decided_at'] ?? ($row['team_lead_approved_at'] ?? null);
    $row['approved_by_team_lead_name'] = $tl['approver_name'];
    $row['submitted_by_name'] = $row['submitted_by_name'] ?? null;

    if (!empty($row['submitted_by_name'])) {
        $row['requested_by_name'] = $row['submitted_by_name'];
    }

    return $row;
}

/**
 * Signed-document mapping flags for approval workflow UI.
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function vrm_enrich_assessment_signed_document_fields(array $row, int $user_id): array
{
    if (!function_exists('rbac_can_save_signed_vrm_document')) {
        require_once realpath(__DIR__ . '/vrm_signed_documents.php');
    }

    $status = (string) ($row['status'] ?? '');
    $docId = trim((string) ($row['document_id'] ?? ''));
    $row['has_signed_document'] = $docId !== '';
    $row['can_link_signed_document'] = false;

    if ($user_id > 0 && !$row['has_signed_document']) {
        $linkable = in_array($status, ['Approved', 'FINAL_APPROVED', 'Signed'], true);
        $row['can_link_signed_document'] = $linkable && rbac_can_save_signed_vrm_document($user_id, $row);
    }

    return $row;
}

/**
 * Assessments awaiting Team Lead approval (same rules as list_pending API).
 *
 * @return list<array<string, mixed>>
 */
function vrm_fetch_pending_assessments(mysqli $db, int $user_id): array
{
    if ($user_id <= 0) {
        return [];
    }

    $frag = vrm_assessment_approval_sql_fragments($db);
    $vis = vrm_sql_assessment_visibility($db, $user_id, 'a');
    $visSuffix = $vis !== null ? ' AND ' . $vis : '';
    $sql = 'SELECT a.id FROM vendor_risk_assessments a
            WHERE ' . $frag['pending_predicate'] . $visSuffix . '
            ' . vrm_assessment_list_order_by_sql($db);
    $result = mysqli_query($db, $sql);
    if ($result === false) {
        error_log('[VRM] vrm_fetch_pending_assessments: ' . mysqli_error($db));

        return [];
    }

    $rows = [];
    while ($row = mysqli_fetch_assoc($result)) {
        $id = (int) ($row['id'] ?? 0);
        if ($id <= 0) {
            continue;
        }
        $ctx = vrm_assessment_load_context($db, $id);
        if ($ctx !== null && rbac_can_view_vrm_assessment($user_id, $ctx)) {
            $rows[] = $ctx;
        }
    }

    return $rows;
}

/**
 * Assessments where Team Leader has assigned an active Reviewer (awaiting review work).
 *
 * @return list<array<string, mixed>>
 */
function vrm_fetch_pending_reviewer_assessments(mysqli $db, int $user_id): array
{
    if ($user_id <= 0) {
        return [];
    }

    if (!function_exists('vrm_table_exists') || !vrm_table_exists($db, 'vrm_assessment_assignments')) {
        return [];
    }

    $vis = vrm_sql_assessment_visibility($db, $user_id, 'a');
    $visSuffix = $vis !== null ? ' AND ' . $vis : '';
    $sql = "SELECT a.id
              FROM vendor_risk_assessments a
              INNER JOIN vrm_assessment_assignments rev
                      ON rev.assessment_id = a.id
                     AND rev.assigned_role = 'REVIEWER'
                     AND rev.status IN ('ASSIGNED','ACCEPTED','IN_PROGRESS')
             WHERE a.status IN ('Assigned','ASSIGNED_TO_TEAM_LEADER','IN_REVIEW','REVIEW_IN_PROGRESS','Under_Review')
             {$visSuffix}
             " . vrm_assessment_list_order_by_sql($db);
    $result = mysqli_query($db, $sql);
    if ($result === false) {
        error_log('[VRM] vrm_fetch_pending_reviewer_assessments: ' . mysqli_error($db));

        return [];
    }

    $rows = [];
    $seen = [];
    while ($row = mysqli_fetch_assoc($result)) {
        $id = (int) ($row['id'] ?? 0);
        if ($id <= 0 || isset($seen[$id])) {
            continue;
        }
        $seen[$id] = true;
        $ctx = vrm_assessment_load_context($db, $id);
        if ($ctx !== null && rbac_can_view_vrm_assessment($user_id, $ctx)) {
            $rows[] = $ctx;
        }
    }

    return $rows;
}

/**
 * Enrich list row with active reviewer / team-leader assignment display fields.
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function vrm_enrich_pending_reviewer_list_row(mysqli $db, array $row): array
{
    $assessment_id = (int) ($row['id'] ?? 0);
    if ($assessment_id <= 0) {
        return $row;
    }

    $stmt = mysqli_prepare(
        $db,
        "SELECT rev.assigned_user_id, rev.status AS reviewer_status, rev.assigned_at AS reviewer_assigned_at,
                ru.name AS reviewer_name,
                tl.assigned_user_id AS team_leader_user_id, tlu.name AS team_leader_name
           FROM vrm_assessment_assignments rev
           LEFT JOIN `user` ru ON ru.value = rev.assigned_user_id
           LEFT JOIN vrm_assessment_assignments tl
                  ON tl.assessment_id = rev.assessment_id
                 AND tl.assigned_role = 'TEAM_LEADER'
                 AND tl.status IN ('ASSIGNED','ACCEPTED','IN_PROGRESS')
           LEFT JOIN `user` tlu ON tlu.value = tl.assigned_user_id
          WHERE rev.assessment_id = ?
            AND rev.assigned_role = 'REVIEWER'
            AND rev.status IN ('ASSIGNED','ACCEPTED','IN_PROGRESS')
          ORDER BY rev.id DESC
          LIMIT 1"
    );
    if ($stmt === false) {
        return $row;
    }
    mysqli_stmt_bind_param($stmt, 'i', $assessment_id);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $assign = $res ? mysqli_fetch_assoc($res) : null;
    mysqli_stmt_close($stmt);

    if (!is_array($assign)) {
        return $row;
    }

    $row['reviewer_user_id'] = (int) ($assign['assigned_user_id'] ?? 0);
    $row['reviewer_name'] = (string) ($assign['reviewer_name'] ?? '');
    $row['reviewer_status'] = (string) ($assign['reviewer_status'] ?? '');
    $row['reviewer_assigned_at'] = $assign['reviewer_assigned_at'] ?? null;
    $row['team_leader_user_id'] = (int) ($assign['team_leader_user_id'] ?? 0);
    $row['team_leader_name'] = (string) ($assign['team_leader_name'] ?? '');
    $row['is_assigned_reviewer'] = false;

    return $row;
}

/**
 * Newest-first sort for vendor catalog assessment list (no status priority).
 */
function vrm_assessment_vendors_list_order_sql(mysqli $db, string $alias = 'a'): string
{
    if (vrm_table_has_column($db, 'vendor_risk_assessments', 'created_at')) {
        $dateExpr = vrm_table_has_column($db, 'vendor_risk_assessments', 'updated_at')
            ? "COALESCE({$alias}.updated_at, {$alias}.created_at)"
            : "{$alias}.created_at";

        return "ORDER BY {$dateExpr} DESC, {$alias}.id DESC";
    }

    return "ORDER BY {$alias}.id DESC";
}

/**
 * Load assessments for list UIs (vendors catalog, admin management, APIs).
 *
 * @param array{admin_all?: bool, vendors_list?: bool} $opts
 *   admin_all — skip visibility filter (caller must enforce admin).
 *   vendors_list — use vendors.php sort (newest activity first).
 * @return list<array<string, mixed>>
 */
function vrm_get_assessments(mysqli $db, int $user_id, array $opts = []): array
{
    $adminAll = !empty($opts['admin_all']);
    $where = '';
    if (!$adminAll) {
        $vis = vrm_sql_assessment_visibility($db, $user_id, 'a');
        if ($vis !== null) {
            $where = ' WHERE ' . $vis;
        }
    }

    $selectStakeholder = '';
    $joinStakeholder = '';
    if (vrm_table_has_column($db, 'vendor_risk_assessments', 'additional_stakeholder_user_id')) {
        $selectStakeholder = ', su.name AS additional_stakeholder_name';
        $joinStakeholder = ' LEFT JOIN `user` su ON su.value = a.additional_stakeholder_user_id ';
    }

    $signedDocSelect = ', NULL AS document_id';
    $signedDocJoin = '';
    if (function_exists('vrm_table_exists') && vrm_table_exists($db, 'vrm_signed_documents')) {
        $signedDocSelect = ', sd.document_id AS document_id';
        $signedDocJoin = ' LEFT JOIN vrm_signed_documents sd ON sd.assessment_id = a.id ';
    }

    $orderSql = !empty($opts['vendors_list'])
        ? vrm_assessment_vendors_list_order_sql($db)
        : vrm_assessment_list_order_by_sql($db);

    $query = "SELECT a.*, v.name AS vendor_name, u.name AS requested_by_name{$selectStakeholder}{$signedDocSelect}
             FROM vendor_risk_assessments a
             LEFT JOIN vendors v ON a.vendor_id = v.id
             LEFT JOIN `user` u ON a.requested_by = u.value
             {$joinStakeholder}{$signedDocJoin}
             {$where}
             {$orderSql}";

    $result = mysqli_query($db, $query);
    if ($result === false) {
        return [];
    }

    require_once(realpath(__DIR__ . '/vrm_risk_code.php'));
    require_once(realpath(__DIR__ . '/vrm_workflow_logs.php'));

    $assessments = [];
    while ($row = mysqli_fetch_assoc($result)) {
        $row['assessment_display_id'] = vrm_assessment_display_id($row);
        $statusRaw = (string) ($row['status'] ?? '');
        $statusLabel = vrm_workflow_status_label($statusRaw);
        $row['status_display'] = $statusLabel;
        $row['current_status'] = $statusLabel;
        $assessments[] = $row;
    }

    return $assessments;
}

/**
 * Default list sort: Submitted first, then Draft, Approved, other; newest activity first.
 * Uses submitted_at with fallback to created_at (updated_at when submitted_at column absent).
 */
function vrm_assessment_list_order_by_sql(mysqli $db, string $alias = 'a'): string
{
    $dateExpr = vrm_table_has_column($db, 'vendor_risk_assessments', 'submitted_at')
        ? "COALESCE({$alias}.submitted_at, {$alias}.created_at)"
        : "COALESCE({$alias}.updated_at, {$alias}.created_at)";

    return "ORDER BY
        CASE
            WHEN {$alias}.status IN ('Pending_Approval','Submitted') THEN 1
            WHEN {$alias}.status IN ('Review_Completed','Under_Review','Assigned') THEN 2
            WHEN {$alias}.status = 'Draft' THEN 3
            WHEN {$alias}.status = 'Approved' THEN 4
            WHEN {$alias}.status = 'Signed' THEN 5
            ELSE 6
        END,
        {$dateExpr} DESC,
        {$alias}.id DESC";
}

/**
 * Count assessments visible to user for an approval-workflow tab (matches list API filters).
 */
function vrm_count_approval_workflow_tab(mysqli $db, int $user_id, string $tab): int
{
    if ($user_id <= 0) {
        return 0;
    }

    $vis = vrm_sql_assessment_visibility($db, $user_id, 'a');
    $visSuffix = $vis !== null ? ' AND ' . $vis : '';

    switch ($tab) {
        case 'all':
            $sql = 'SELECT COUNT(*) AS c FROM vendor_risk_assessments a WHERE 1=1' . $visSuffix;
            break;
        case 'pending_reviewer':
            if (!function_exists('vrm_table_exists') || !vrm_table_exists($db, 'vrm_assessment_assignments')) {
                return 0;
            }
            $sql = "SELECT COUNT(DISTINCT a.id) AS c
                    FROM vendor_risk_assessments a
                    INNER JOIN vrm_assessment_assignments rev
                            ON rev.assessment_id = a.id
                           AND rev.assigned_role = 'REVIEWER'
                           AND rev.status IN ('ASSIGNED','ACCEPTED','IN_PROGRESS')
                    WHERE a.status IN ('Assigned','ASSIGNED_TO_TEAM_LEADER','IN_REVIEW','REVIEW_IN_PROGRESS','Under_Review')
                    {$visSuffix}";
            break;
        case 'reviewed':
            $sql = "SELECT COUNT(*) AS c FROM vendor_risk_assessments a WHERE a.status = 'Review_Completed'{$visSuffix}";
            break;
        case 'pending':
            $frag = vrm_assessment_approval_sql_fragments($db);
            $sql = 'SELECT COUNT(*) AS c FROM vendor_risk_assessments a WHERE ' . $frag['pending_predicate'] . $visSuffix;
            break;
        case 'approved':
            $sql = "SELECT COUNT(*) AS c FROM vendor_risk_assessments a
                    WHERE a.status IN ('Approved','FINAL_APPROVED','Signed'){$visSuffix}";
            break;
        case 'rejected':
            $sql = "SELECT COUNT(*) AS c FROM vendor_risk_assessments a WHERE a.status = 'Rejected'{$visSuffix}";
            break;
        default:
            return 0;
    }

    $result = mysqli_query($db, $sql);
    if ($result === false) {
        error_log('[VRM] vrm_count_approval_workflow_tab: ' . mysqli_error($db));

        return 0;
    }
    $row = mysqli_fetch_assoc($result);
    mysqli_free_result($result);

    return (int) ($row['c'] ?? 0);
}

/**
 * Base SELECT for approval workflow list endpoints.
 */
function vrm_assessment_list_select_sql(mysqli $db): string
{
    $f = vrm_assessment_approval_sql_fragments($db);

    $signedDocSelect = ', NULL AS document_id, NULL AS signed_document_signed_at, NULL AS signed_document_verification_url';
    $signedDocJoin = '';
    if (vrm_table_exists($db, 'vrm_signed_documents')) {
        $signedDocSelect = ', sd.document_id AS document_id, sd.signed_at AS signed_document_signed_at, sd.verification_url AS signed_document_verification_url';
        $signedDocJoin = ' LEFT JOIN vrm_signed_documents sd ON sd.assessment_id = a.id ';
    }

    return "SELECT a.*, v.name AS vendor_name,
            {$f['submitted_at_expr']},
            {$f['submitted_by_name']},
            {$f['requested_by_name']},
            {$f['team_lead_approver_name']},
            {$f['team_lead_approved_at']} AS approval_date
            {$signedDocSelect}
            FROM vendor_risk_assessments a
            LEFT JOIN vendors v ON a.vendor_id = v.id
            {$f['submitted_by_join']}
            {$f['team_lead_join']}
            {$signedDocJoin}";
}

/**
 * Hard-delete an assessment and its risk items (DB cascade).
 *
 * @return array{success: bool, message: string}
 */
function vrm_delete_assessment(mysqli $db, int $assessment_id, int $actor_user_id): array
{
    if ($assessment_id <= 0) {
        return ['success' => false, 'message' => 'Invalid assessment id'];
    }

    $assessment = vrm_assessment_load_context($db, $assessment_id);
    if ($assessment === null) {
        return ['success' => false, 'message' => 'Assessment not found'];
    }

    $query = 'DELETE FROM vendor_risk_assessments WHERE id = ?';
    $stmt = mysqli_prepare($db, $query);
    if ($stmt === false) {
        return ['success' => false, 'message' => 'Database error: ' . mysqli_error($db)];
    }
    mysqli_stmt_bind_param($stmt, 'i', $assessment_id);

    if (!mysqli_stmt_execute($stmt) || mysqli_stmt_affected_rows($stmt) <= 0) {
        return ['success' => false, 'message' => 'Assessment not found or could not be deleted'];
    }

    if (function_exists('log_audit_event')) {
        log_audit_event($actor_user_id, 'vrm_assessment_delete', 'vrm_assessment', $assessment_id, $assessment, null);
    }

    return ['success' => true, 'message' => 'Assessment deleted successfully'];
}
