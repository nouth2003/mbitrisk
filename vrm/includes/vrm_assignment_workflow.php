<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * VRM assessment assignment workflow (Team Leader / Reviewer).
 *
 * Pre-approval work routing only — does not replace approval engine logic.
 * Persists to vrm_assessment_assignments; submits via vrm_mark_assessment_submitted().
 */

require_once(realpath(__DIR__ . '/vrm_rbac.php'));
require_once(realpath(__DIR__ . '/vrm_api_security.php'));
require_once(realpath(__DIR__ . '/vrm_audit.php'));
require_once(realpath(__DIR__ . '/vrm_assessment_lifecycle.php'));
require_once(realpath(__DIR__ . '/vrm_assessment_approval.php'));
require_once(realpath(__DIR__ . '/vrm_assessment_versioning.php'));

const VRM_ASSIGN_ROLE_TEAM_LEADER = 'TEAM_LEADER';
const VRM_ASSIGN_ROLE_REVIEWER = 'REVIEWER';

const VRM_ASSIGN_STATUS_ASSIGNED = 'ASSIGNED';
const VRM_ASSIGN_STATUS_ACCEPTED = 'ACCEPTED';
const VRM_ASSIGN_STATUS_IN_PROGRESS = 'IN_PROGRESS';
const VRM_ASSIGN_STATUS_COMPLETED = 'COMPLETED';
const VRM_ASSIGN_STATUS_RETURNED = 'RETURNED';

/** @var list<string> */
const VRM_ASSIGN_ACTIVE_STATUSES = [
    VRM_ASSIGN_STATUS_ASSIGNED,
    VRM_ASSIGN_STATUS_ACCEPTED,
    VRM_ASSIGN_STATUS_IN_PROGRESS,
];

// Audit action type aliases (canonical constants live in vrm_audit.php).
const VRM_AUDIT_TEAM_LEADER_ASSIGNED = VRM_AUDIT_ACTION_TEAM_LEADER_ASSIGNED;
const VRM_AUDIT_REVIEWER_ASSIGNED = VRM_AUDIT_ACTION_REVIEWER_ASSIGNED;
const VRM_AUDIT_TEAM_LEADER_REASSIGNED = VRM_AUDIT_ACTION_TEAM_LEADER_REASSIGNED;
const VRM_AUDIT_REVIEWER_REASSIGNED = VRM_AUDIT_ACTION_REVIEWER_REASSIGNED;
const VRM_AUDIT_REASSIGN_DENIED = VRM_AUDIT_ACTION_REASSIGN_DENIED;
const VRM_AUDIT_REVIEW_STARTED = VRM_AUDIT_ACTION_REVIEW_STARTED;
const VRM_AUDIT_REVIEW_COMPLETED = VRM_AUDIT_ACTION_REVIEW_COMPLETED;
const VRM_AUDIT_REVIEW_SUBMITTED = VRM_AUDIT_ACTION_REVIEW_SUBMITTED;
const VRM_AUDIT_REVIEW_RETURNED = VRM_AUDIT_ACTION_REVIEW_RETURNED;
const VRM_AUDIT_FINAL_APPROVED = VRM_AUDIT_ACTION_FINAL_APPROVED;
const VRM_AUDIT_SENT_FOR_APPROVAL = VRM_AUDIT_ACTION_SENT_FOR_APPROVAL;
const VRM_AUDIT_SENT_TO_TEAM_LEADER = VRM_AUDIT_ACTION_SENT_TO_TEAM_LEADER;
const VRM_AUDIT_ASSIGN_REVIEWER_DENIED = VRM_AUDIT_ACTION_ASSIGN_REVIEWER_DENIED;

/**
 * Ensure assignment table exists (migration / upgrade fallback).
 */
function vrm_assignment_table_ready(mysqli $db): bool
{
    if (vrm_table_exists($db, 'vrm_assessment_assignments')) {
        vrm_assignment_history_table_ready($db);

        return true;
    }

    $sql_file = realpath(__DIR__ . '/../../database/migrations/038_vrm_assessment_assignments.sql');
    if ($sql_file && is_readable($sql_file)) {
        $sql = file_get_contents($sql_file);
        if ($sql !== false && trim($sql) !== '' && mysqli_query($db, $sql)) {
            vrm_assignment_history_table_ready($db);

            return vrm_table_exists($db, 'vrm_assessment_assignments');
        }
    }

    error_log('[VRM SECURITY] vrm_assessment_assignments table missing');

    return false;
}

/**
 * Append-only reassignment history (never overwrite prior rows).
 */
function vrm_assignment_history_table_ready(mysqli $db): bool
{
    if (vrm_table_exists($db, 'vrm_assessment_assignment_history')) {
        return true;
    }

    $sql_file = realpath(__DIR__ . '/../../database/migrations/042_vrm_assessment_assignment_history.sql');
    if ($sql_file && is_readable($sql_file)) {
        $sql = file_get_contents($sql_file);
        if ($sql !== false && trim($sql) !== '' && mysqli_query($db, $sql)) {
            return vrm_table_exists($db, 'vrm_assessment_assignment_history');
        }
    }

    $ok = mysqli_query(
        $db,
        "CREATE TABLE IF NOT EXISTS vrm_assessment_assignment_history (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            assessment_id INT NOT NULL,
            assignment_type ENUM('TEAM_LEADER','REVIEWER') NOT NULL,
            old_user_id INT NULL DEFAULT NULL,
            new_user_id INT NOT NULL,
            changed_by INT NOT NULL,
            reason TEXT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_vrm_aah_assessment_id (assessment_id),
            KEY idx_vrm_aah_assignment_type (assignment_type),
            KEY idx_vrm_aah_created_at (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
    if (!$ok) {
        error_log('[VRM SECURITY] vrm_assessment_assignment_history create failed: ' . mysqli_error($db));

        return false;
    }

    return vrm_table_exists($db, 'vrm_assessment_assignment_history');
}

/**
 * Append one reassignment history row (never updates prior rows).
 */
function vrm_assignment_history_append(
    mysqli $db,
    int $assessment_id,
    string $assignment_type,
    ?int $old_user_id,
    int $new_user_id,
    int $changed_by,
    ?string $reason
): bool {
    if ($assessment_id <= 0 || $new_user_id <= 0 || $changed_by <= 0) {
        return false;
    }
    if (!in_array($assignment_type, [VRM_ASSIGN_ROLE_TEAM_LEADER, VRM_ASSIGN_ROLE_REVIEWER], true)) {
        return false;
    }
    if (!vrm_assignment_history_table_ready($db)) {
        return false;
    }

    $reason_val = $reason !== null ? trim($reason) : null;
    if ($reason_val === '') {
        $reason_val = null;
    }

    $old = ($old_user_id !== null && $old_user_id > 0) ? $old_user_id : null;
    if ($old === null) {
        $stmt = mysqli_prepare(
            $db,
            'INSERT INTO vrm_assessment_assignment_history
                (assessment_id, assignment_type, old_user_id, new_user_id, changed_by, reason, created_at)
             VALUES (?, ?, NULL, ?, ?, ?, CURRENT_TIMESTAMP)'
        );
        if ($stmt === false) {
            return false;
        }
        mysqli_stmt_bind_param(
            $stmt,
            'isiis',
            $assessment_id,
            $assignment_type,
            $new_user_id,
            $changed_by,
            $reason_val
        );
    } else {
        $stmt = mysqli_prepare(
            $db,
            'INSERT INTO vrm_assessment_assignment_history
                (assessment_id, assignment_type, old_user_id, new_user_id, changed_by, reason, created_at)
             VALUES (?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)'
        );
        if ($stmt === false) {
            return false;
        }
        mysqli_stmt_bind_param(
            $stmt,
            'isiiis',
            $assessment_id,
            $assignment_type,
            $old,
            $new_user_id,
            $changed_by,
            $reason_val
        );
    }

    $ok = mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);

    return $ok;
}

/**
 * Governance gate for reassignment of an active assignment.
 *
 * @param array<string, mixed> $assessment
 */
function rbac_can_reassign_vrm_assignment(int $user_id, array $assessment, string $role): bool
{
    if ($user_id <= 0) {
        return false;
    }
    if (!function_exists('vrm_rbac_is_global_assignment_admin')) {
        require_once(realpath(__DIR__ . '/vrm_rbac.php'));
    }

    // Phase 11.2: reviewer reassignment requires active TEAM_LEADER (no admin bypass).
    if ($role === VRM_ASSIGN_ROLE_REVIEWER) {
        return rbac_can_assign_vrm_reviewer($user_id, $assessment);
    }

    if (vrm_rbac_is_global_assignment_admin($user_id) || rbac_can_admin_vrm($user_id)) {
        return true;
    }

    if ($role === VRM_ASSIGN_ROLE_TEAM_LEADER) {
        $assessment_id = (int) ($assessment['id'] ?? 0);

        return rbac_can_assign_vrm_team_leader($user_id, $assessment)
            || ($assessment_id > 0 && vrm_user_is_assigned($user_id, $assessment_id, 'TEAM_LEADER'));
    }

    return false;
}

/**
 * @return array{success: bool, error?: string, code?: int, assignment_id?: int, assignment?: array<string, mixed>}
 */
function vrm_assign_team_leader(mysqli $db, int $assessment_id, int $user_id, int $actor_id, ?string $notes = null): array
{
    return vrm_assignment_create(
        $db,
        $assessment_id,
        VRM_ASSIGN_ROLE_TEAM_LEADER,
        $user_id,
        $actor_id,
        $notes,
        static function (mysqli $db, array $ctx, int $actor_id, int $assignee_id): array {
            if (!vrm_actor_can_assign_team_leader($db, $actor_id, $ctx)) {
                vrm_assignment_security_log('assign_team_leader_denied', $actor_id, (int) $ctx['id']);

                return ['success' => false, 'error' => 'Forbidden', 'code' => 403];
            }
            if (!vrm_user_is_assignable_team_leader($db, $assignee_id, $ctx)) {
                vrm_assignment_security_log('assign_team_leader_invalid_role', $actor_id, (int) $ctx['id'], [
                    'assigned_user_id' => $assignee_id,
                ]);

                return [
                    'success' => false,
                    'error' => 'Selected user must be an active Team Leader for this assessment',
                    'code' => 403,
                ];
            }

            return ['success' => true];
        },
        VRM_AUDIT_TEAM_LEADER_ASSIGNED
    );
}

/**
 * @return array{success: bool, error?: string, code?: int, assignment_id?: int, assignment?: array<string, mixed>}
 */
function vrm_assign_reviewer(mysqli $db, int $assessment_id, int $user_id, int $actor_id, ?string $notes = null): array
{
    return vrm_assignment_create(
        $db,
        $assessment_id,
        VRM_ASSIGN_ROLE_REVIEWER,
        $user_id,
        $actor_id,
        $notes,
        static function (mysqli $db, array $ctx, int $actor_id, int $assignee_id): array {
            $gate = vrm_can_assign_reviewer($db, $actor_id, $ctx, $assignee_id);
            if (empty($gate['success'])) {
                return $gate;
            }

            return ['success' => true];
        },
        VRM_AUDIT_REVIEWER_ASSIGNED
    );
}

/**
 * @return array{success: bool, error?: string, code?: int, assignment?: array<string, mixed>}
 */
function vrm_start_review(mysqli $db, int $assessment_id, int $actor_id, ?string $notes = null): array
{
    return vrm_assignment_transition_reviewer(
        $db,
        $assessment_id,
        $actor_id,
        [VRM_ASSIGN_STATUS_ASSIGNED, VRM_ASSIGN_STATUS_ACCEPTED],
        VRM_ASSIGN_STATUS_IN_PROGRESS,
        VRM_AUDIT_REVIEW_STARTED,
        $notes,
        false
    );
}

/**
 * @return array{success: bool, error?: string, code?: int, assignment?: array<string, mixed>, new_status?: string}
 */
function vrm_complete_review(mysqli $db, int $assessment_id, int $actor_id, ?string $notes = null): array
{
    // Require a Team Leader before completing the reviewer row — otherwise lifecycle
    // may land on Review_Completed while VrmWorkflowService expects PENDING_*,
    // leaving the assessment stuck with a COMPLETED reviewer and no TL notify.
    $tl = vrm_get_active_assignment($db, $assessment_id, VRM_ASSIGN_ROLE_TEAM_LEADER);
    if ($tl === null) {
        $tl = vrm_get_latest_assignment($db, $assessment_id, VRM_ASSIGN_ROLE_TEAM_LEADER);
    }
    $tlUid = (int) ($tl['assigned_user_id'] ?? 0);
    if ($tlUid <= 0) {
        return [
            'success' => false,
            'error' => 'Assign a Team Leader before submitting the review for final approval',
            'code' => 400,
        ];
    }

    $result = vrm_assignment_transition_reviewer(
        $db,
        $assessment_id,
        $actor_id,
        [VRM_ASSIGN_STATUS_IN_PROGRESS, VRM_ASSIGN_STATUS_ACCEPTED, VRM_ASSIGN_STATUS_ASSIGNED],
        VRM_ASSIGN_STATUS_COMPLETED,
        VRM_AUDIT_REVIEW_COMPLETED,
        $notes,
        true
    );
    if (empty($result['success'])) {
        return $result;
    }

    if (!function_exists('vrm_sla_on_review_submitted')) {
        require_once(realpath(__DIR__ . '/vrm_assessment_sla.php'));
    }
    vrm_sla_on_review_submitted($db, $assessment_id);

    // Hard guarantee Phase 11 status (lifecycle may have set Review_Completed if TL
    // row was not in ASSIGNED/ACCEPTED/IN_PROGRESS — still advance for TL of record).
    $statusRow = null;
    $stmt = mysqli_prepare($db, 'SELECT status FROM vendor_risk_assessments WHERE id = ? LIMIT 1');
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, 'i', $assessment_id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $statusRow = $res ? mysqli_fetch_assoc($res) : null;
        mysqli_stmt_close($stmt);
    }
    $newStatus = (string) ($statusRow['status'] ?? '');
    if ($newStatus !== VRM_STATUS_PENDING_TEAM_LEADER_APPROVAL) {
        $forced = vrm_assessment_set_status(
            $db,
            $assessment_id,
            VRM_STATUS_PENDING_TEAM_LEADER_APPROVAL,
            [
                VRM_STATUS_REVIEW_IN_PROGRESS,
                VRM_STATUS_IN_REVIEW,
                VRM_STATUS_ASSIGNED_TO_TEAM_LEADER,
                VRM_STATUS_UNDER_REVIEW,
                VRM_STATUS_ASSIGNED,
                VRM_STATUS_REVIEW_COMPLETED,
                VRM_STATUS_PENDING_TEAM_LEADER_APPROVAL,
            ]
        );
        if (!$forced) {
            // Last resort: set without from-status guard when already mid-transition.
            $forced = vrm_assessment_set_status(
                $db,
                $assessment_id,
                VRM_STATUS_PENDING_TEAM_LEADER_APPROVAL,
                null
            );
        }
        if (!$forced) {
            error_log('[VRM] submit_review could not set PENDING_TEAM_LEADER_APPROVAL aid=' . $assessment_id
                . ' status=' . $newStatus);

            return [
                'success' => false,
                'error' => 'Failed to advance assessment to Team Leader approval',
                'code' => 500,
            ];
        }
        $newStatus = VRM_STATUS_PENDING_TEAM_LEADER_APPROVAL;
    }

    if (!function_exists('vrm_seed_team_leader_final_approval_step')) {
        require_once(realpath(__DIR__ . '/vrm_approval_steps.php'));
    }
    $ctx = vrm_assessment_load_context($db, $assessment_id) ?? ['id' => $assessment_id];
    try {
        vrm_seed_team_leader_final_approval_step(
            $db,
            $assessment_id,
            is_array($ctx) ? $ctx : null,
            $tlUid
        );
    } catch (Throwable $e) {
        error_log('[VRM] seed TL final approval step failed aid=' . $assessment_id . ' ' . $e->getMessage());
    }

    vrm_assignment_audit(
        $actor_id,
        VRM_AUDIT_REVIEW_SUBMITTED,
        is_array($ctx) ? $ctx : ['id' => $assessment_id],
        $actor_id,
        ['status' => VRM_STATUS_IN_REVIEW],
        [
            'status' => VRM_STATUS_PENDING_TEAM_LEADER_APPROVAL,
            'notes' => $notes,
            'team_leader_user_id' => $tlUid,
        ]
    );

    // Always notify / re-open unread for Team Leader final approval.
    vrm_notify_final_approval_user(
        $tlUid,
        $actor_id,
        $assessment_id,
        (string) ($ctx['assessment_name'] ?? ''),
        $notes,
        date('Y-m-d H:i:s')
    );

    $result['new_status'] = $newStatus;
    $result['team_leader_user_id'] = $tlUid;

    return $result;
}

/**
 * Phase 11.5 — Active Team Leader final-approves after reviewer submit.
 * PENDING_TEAM_LEADER_APPROVAL → FINAL_APPROVED (+ TEAM_LEAD step APPROVED).
 *
 * @return array{success: bool, error?: string, code?: int, new_status?: string}
 */
function vrm_team_leader_final_approve(
    mysqli $db,
    int $assessment_id,
    int $actor_id,
    ?string $comment = null
): array {
    if ($assessment_id <= 0 || $actor_id <= 0) {
        return ['success' => false, 'error' => 'Invalid parameters', 'code' => 400];
    }
    if (!vrm_assignment_table_ready($db)) {
        return ['success' => false, 'error' => 'Assignment workflow is not available', 'code' => 503];
    }

    $ctx = vrm_assessment_load_context($db, $assessment_id);
    if ($ctx === null) {
        return ['success' => false, 'error' => 'Assessment not found', 'code' => 404];
    }

    // RBAC before status — unauthorized actors always get 403 (no status oracle).
    if (!function_exists('rbac_can_vrm_review_approval')) {
        require_once(realpath(__DIR__ . '/vrm_rbac.php'));
    }
    if (!rbac_can_vrm_review_approval($actor_id, $ctx)
        || !vrm_actor_is_active_team_leader($db, $actor_id, $assessment_id)
    ) {
        vrm_assignment_security_log('review_approval_denied', $actor_id, $assessment_id, [
            'action' => 'final_approve',
        ]);
        if (!function_exists('vrm_audit_security_denied')) {
            require_once(realpath(__DIR__ . '/vrm_audit.php'));
        }
        vrm_audit_security_denied($actor_id, 'approve_review', $assessment_id, [
            'reason' => 'not_active_team_leader',
        ]);

        return ['success' => false, 'error' => 'Forbidden', 'code' => 403];
    }

    $status = (string) ($ctx['status'] ?? '');
    if ($status !== VRM_STATUS_PENDING_TEAM_LEADER_APPROVAL) {
        return [
            'success' => false,
            'error' => 'Assessment is not awaiting Team Leader approval',
            'code' => 400,
        ];
    }

    if (!function_exists('vrm_apply_approval_step_decision')) {
        require_once(realpath(__DIR__ . '/vrm_approval_steps.php'));
    }
    // Ensure a PENDING TEAM_LEAD step exists (submit should have seeded; recover if missing).
    if (function_exists('vrm_get_pending_approval_step')
        && vrm_get_pending_approval_step($db, $assessment_id) === null
        && function_exists('vrm_seed_team_leader_final_approval_step')
    ) {
        vrm_seed_team_leader_final_approval_step($db, $assessment_id, $ctx, $actor_id);
    }

    $decision = vrm_apply_approval_step_decision($db, $assessment_id, $actor_id, false, $comment);
    if (empty($decision['success'])
        && (($decision['error'] ?? '') === 'No pending approval step')
        && function_exists('vrm_seed_team_leader_final_approval_step')
    ) {
        vrm_seed_team_leader_final_approval_step($db, $assessment_id, $ctx, $actor_id);
        $decision = vrm_apply_approval_step_decision($db, $assessment_id, $actor_id, false, $comment);
    }
    if (empty($decision['success'])) {
        return $decision;
    }

    $tl = vrm_get_active_assignment($db, $assessment_id, VRM_ASSIGN_ROLE_TEAM_LEADER);
    if ($tl !== null) {
        vrm_assignment_set_status($db, (int) $tl['id'], VRM_ASSIGN_STATUS_COMPLETED, true, $comment);
    }

    // Hard guarantee FINAL_APPROVED (decision path may only update the step).
    $statusRow = null;
    $stmt = mysqli_prepare($db, 'SELECT status FROM vendor_risk_assessments WHERE id = ? LIMIT 1');
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, 'i', $assessment_id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $statusRow = $res ? mysqli_fetch_assoc($res) : null;
        mysqli_stmt_close($stmt);
    }
    $newStatus = (string) ($statusRow['status'] ?? '');
    if ($newStatus !== VRM_STATUS_FINAL_APPROVED) {
        $forced = vrm_assessment_set_status(
            $db,
            $assessment_id,
            VRM_STATUS_FINAL_APPROVED,
            [
                VRM_STATUS_PENDING_TEAM_LEADER_APPROVAL,
                VRM_STATUS_FINAL_APPROVED,
                VRM_STATUS_APPROVED,
            ]
        );
        if (!$forced) {
            $forced = vrm_assessment_set_status($db, $assessment_id, VRM_STATUS_FINAL_APPROVED, null);
        }
        if (!$forced) {
            error_log('[VRM] approve could not set FINAL_APPROVED aid=' . $assessment_id
                . ' status=' . $newStatus);

            return [
                'success' => false,
                'error' => 'Failed to finalize assessment approval',
                'code' => 500,
            ];
        }
        $newStatus = VRM_STATUS_FINAL_APPROVED;
    }

    if (!function_exists('vrm_version_on_approved')) {
        require_once(realpath(__DIR__ . '/vrm_assessment_versioning.php'));
    }
    vrm_version_on_approved($db, $assessment_id, $actor_id);

    vrm_assignment_audit(
        $actor_id,
        VRM_AUDIT_FINAL_APPROVED,
        $ctx,
        $actor_id,
        ['status' => VRM_STATUS_PENDING_TEAM_LEADER_APPROVAL],
        [
            'status' => VRM_STATUS_FINAL_APPROVED,
            'comment' => $comment,
        ]
    );
    // Spec audit aliases (same actor / payload).
    if (defined('VRM_AUDIT_ACTION_TEAM_LEADER_APPROVED')) {
        vrm_assignment_audit(
            $actor_id,
            VRM_AUDIT_ACTION_TEAM_LEADER_APPROVED,
            $ctx,
            $actor_id,
            ['status' => VRM_STATUS_PENDING_TEAM_LEADER_APPROVAL],
            ['status' => VRM_STATUS_FINAL_APPROVED, 'comment' => $comment]
        );
    }
    if (defined('VRM_AUDIT_ACTION_ASSESSMENT_FINALIZED')) {
        vrm_assignment_audit(
            $actor_id,
            VRM_AUDIT_ACTION_ASSESSMENT_FINALIZED,
            $ctx,
            $actor_id,
            ['status' => VRM_STATUS_PENDING_TEAM_LEADER_APPROVAL],
            ['status' => VRM_STATUS_FINAL_APPROVED, 'comment' => $comment]
        );
    }

    if (!function_exists('notification_mark_actioned_for_reference')) {
        $notif = realpath(__DIR__ . '/../../includes/notifications.php');
        if ($notif && is_readable($notif)) {
            require_once $notif;
        }
    }
    if (function_exists('notification_mark_actioned_for_reference')) {
        notification_mark_actioned_for_reference('vrm', $assessment_id, $actor_id);
    }

    return [
        'success' => true,
        'new_status' => $newStatus,
        'step' => $decision['step'] ?? null,
    ];
}

/**
 * Phase 11.5 — Active Team Leader returns review to reviewer.
 * PENDING_TEAM_LEADER_APPROVAL → IN_REVIEW; reopens reviewer assignment.
 *
 * @return array{success: bool, error?: string, code?: int, assignment?: array<string, mixed>}
 */
function vrm_team_leader_return_to_reviewer(
    mysqli $db,
    int $assessment_id,
    int $actor_id,
    ?string $notes = null
): array {
    if ($assessment_id <= 0 || $actor_id <= 0) {
        return ['success' => false, 'error' => 'Invalid parameters', 'code' => 400];
    }
    if (!vrm_assignment_table_ready($db)) {
        return ['success' => false, 'error' => 'Assignment workflow is not available', 'code' => 503];
    }

    $ctx = vrm_assessment_load_context($db, $assessment_id);
    if ($ctx === null) {
        return ['success' => false, 'error' => 'Assessment not found', 'code' => 404];
    }

    $status = (string) ($ctx['status'] ?? '');
    if ($status !== VRM_STATUS_PENDING_TEAM_LEADER_APPROVAL) {
        return [
            'success' => false,
            'error' => 'Assessment is not awaiting Team Leader approval',
            'code' => 400,
        ];
    }

    if (!function_exists('rbac_can_vrm_review_approval')) {
        require_once(realpath(__DIR__ . '/vrm_rbac.php'));
    }
    if (!rbac_can_vrm_review_approval($actor_id, $ctx)
        || !vrm_actor_is_active_team_leader($db, $actor_id, $assessment_id)
    ) {
        vrm_assignment_security_log('review_approval_denied', $actor_id, $assessment_id, [
            'action' => 'return_to_reviewer',
        ]);
        if (!function_exists('vrm_audit_security_denied')) {
            require_once(realpath(__DIR__ . '/vrm_audit.php'));
        }
        vrm_audit_security_denied($actor_id, 'return_review', $assessment_id, [
            'reason' => 'not_active_team_leader',
        ]);

        return ['success' => false, 'error' => 'Forbidden', 'code' => 403];
    }

    $reviewer = vrm_get_latest_assignment($db, $assessment_id, VRM_ASSIGN_ROLE_REVIEWER, [
        VRM_ASSIGN_STATUS_COMPLETED,
        VRM_ASSIGN_STATUS_IN_PROGRESS,
        VRM_ASSIGN_STATUS_ACCEPTED,
        VRM_ASSIGN_STATUS_ASSIGNED,
        VRM_ASSIGN_STATUS_RETURNED,
    ]);
    if ($reviewer === null) {
        return ['success' => false, 'error' => 'No reviewer assignment to reopen', 'code' => 404];
    }

    if (!function_exists('vrm_approval_steps_table_ready')) {
        require_once(realpath(__DIR__ . '/vrm_approval_steps.php'));
    }
    if (vrm_approval_steps_table_ready($db)) {
        $comment = $notes !== null ? trim($notes) : '';
        $stmt = mysqli_prepare(
            $db,
            "UPDATE vrm_approval_steps
             SET status = 'REJECTED',
                 comment = COALESCE(NULLIF(?, ''), comment),
                 updated_at = CURRENT_TIMESTAMP
             WHERE assessment_id = ? AND status = 'PENDING'"
        );
        if ($stmt) {
            mysqli_stmt_bind_param($stmt, 'si', $comment, $assessment_id);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
        }
    }

    if (!vrm_assessment_set_status(
        $db,
        $assessment_id,
        VRM_STATUS_REVIEW_IN_PROGRESS,
        [VRM_STATUS_PENDING_TEAM_LEADER_APPROVAL]
    )) {
        return ['success' => false, 'error' => 'Failed to return assessment to review', 'code' => 500];
    }

    $revId = (int) ($reviewer['id'] ?? 0);
    if (!vrm_assignment_set_status($db, $revId, VRM_ASSIGN_STATUS_IN_PROGRESS, false, $notes)) {
        return ['success' => false, 'error' => 'Failed to reopen reviewer assignment', 'code' => 500];
    }

    $assignment = vrm_get_assignment_by_id($db, $revId);
    $reviewerUid = (int) ($reviewer['assigned_user_id'] ?? 0);

    vrm_assignment_audit(
        $actor_id,
        VRM_AUDIT_REVIEW_RETURNED,
        $ctx,
        $reviewerUid,
        ['status' => VRM_STATUS_PENDING_TEAM_LEADER_APPROVAL],
        [
            'status' => VRM_STATUS_REVIEW_IN_PROGRESS,
            'assignment_status' => VRM_ASSIGN_STATUS_IN_PROGRESS,
            'notes' => $notes,
            'reviewer_user_id' => $reviewerUid > 0 ? $reviewerUid : null,
        ]
    );

    if (!function_exists('create_notification')) {
        $notif = realpath(__DIR__ . '/../../includes/notifications.php');
        if ($notif && is_readable($notif)) {
            require_once($notif);
        }
    }
    if (function_exists('create_notification') && $reviewerUid > 0 && $reviewerUid !== $actor_id) {
        create_notification(
            $reviewerUid,
            'vrm_assignment',
            'VRM review returned',
            sprintf(
                'Team Leader returned VRM assessment %d for further review.%s',
                $assessment_id,
                ($notes !== null && trim($notes) !== '') ? ' Notes: ' . trim($notes) : ''
            ),
            '/vrm/risk_assessment.php?id=' . $assessment_id,
            'high'
        );
    }

    return ['success' => true, 'assignment' => $assignment ?? [], 'new_status' => VRM_STATUS_REVIEW_IN_PROGRESS];
}

/**
 * Return review to incomplete state.
 * Phase 11.5: from PENDING_TEAM_LEADER_APPROVAL → delegates to TL return (IN_REVIEW).
 * Legacy: active reviewer (self) or active team leader (send back) → Assigned.
 *
 * @return array{success: bool, error?: string, code?: int, assignment?: array<string, mixed>}
 */
function vrm_return_review(mysqli $db, int $assessment_id, int $actor_id, ?string $notes = null): array
{
    if ($assessment_id <= 0 || $actor_id <= 0) {
        return ['success' => false, 'error' => 'Invalid parameters', 'code' => 400];
    }
    if (!vrm_assignment_table_ready($db)) {
        return ['success' => false, 'error' => 'Assignment workflow is not available', 'code' => 503];
    }

    $ctx = vrm_assessment_load_context($db, $assessment_id);
    if ($ctx === null) {
        return ['success' => false, 'error' => 'Assessment not found', 'code' => 404];
    }

    if ((string) ($ctx['status'] ?? '') === VRM_STATUS_PENDING_TEAM_LEADER_APPROVAL) {
        return vrm_team_leader_return_to_reviewer($db, $assessment_id, $actor_id, $notes);
    }

    // Phase 11: with an active Team Leader, reviewers must Submit Review (not Return).
    // Return from non-pending statuses is a legacy self-return that blocks final approval.
    if (vrm_actor_is_active_team_leader($db, $actor_id, $assessment_id) === false
        && vrm_get_active_assignment($db, $assessment_id, VRM_ASSIGN_ROLE_TEAM_LEADER) !== null
    ) {
        vrm_assignment_security_log('return_review_denied_use_submit', $actor_id, $assessment_id);

        return [
            'success' => false,
            'error' => 'Use Submit Review to send this assessment to the Team Leader for final approval',
            'code' => 400,
        ];
    }

    $reviewer = vrm_get_active_assignment($db, $assessment_id, VRM_ASSIGN_ROLE_REVIEWER);
    if ($reviewer === null) {
        // Allow return of a just-completed reviewer assignment (team leader send-back).
        $reviewer = vrm_get_latest_assignment($db, $assessment_id, VRM_ASSIGN_ROLE_REVIEWER, [
            VRM_ASSIGN_STATUS_COMPLETED,
            VRM_ASSIGN_STATUS_IN_PROGRESS,
            VRM_ASSIGN_STATUS_ACCEPTED,
            VRM_ASSIGN_STATUS_ASSIGNED,
        ]);
    }
    if ($reviewer === null) {
        return ['success' => false, 'error' => 'No reviewer assignment to return', 'code' => 404];
    }

    $is_reviewer = (int) ($reviewer['assigned_user_id'] ?? 0) === $actor_id;
    $is_team_leader = vrm_actor_is_active_team_leader($db, $actor_id, $assessment_id);

    if (!$is_reviewer && !$is_team_leader) {
        if (function_exists('rbac_can_review_vrm_assessment') && rbac_can_review_vrm_assessment($actor_id, $ctx)) {
            $is_reviewer = true;
        }
    }

    if (!$is_reviewer && !$is_team_leader) {
        vrm_assignment_security_log('return_review_denied', $actor_id, $assessment_id);
        return ['success' => false, 'error' => 'Forbidden', 'code' => 403];
    }

    $updated = vrm_assignment_set_status(
        $db,
        (int) $reviewer['id'],
        VRM_ASSIGN_STATUS_RETURNED,
        true,
        $notes
    );
    if (!$updated) {
        return ['success' => false, 'error' => 'Failed to return review', 'code' => 500];
    }

    $assignment = vrm_get_assignment_by_id($db, (int) $reviewer['id']);
    vrm_assignment_audit(
        $actor_id,
        VRM_AUDIT_REVIEW_RETURNED,
        $ctx,
        (int) ($reviewer['assigned_user_id'] ?? 0),
        ['status' => $reviewer['status'] ?? null],
        ['status' => VRM_ASSIGN_STATUS_RETURNED, 'notes' => $notes]
    );

    vrm_lifecycle_on_assignment_change($db, $assessment_id, 'review_returned');

    return ['success' => true, 'assignment' => $assignment ?? []];
}

/**
 * Phase 11.3 — Owner sends assessment to assigned Team Leader.
 * Transition: ASSIGNED_TO_TEAM_LEADER|Draft|Assigned → IN_REVIEW.
 * Prefer calling via VrmWorkflowService::transition() (Phase 12.1).
 * Does NOT seed approval steps (that happens after reviewer submit in 11.4).
 *
 * @return array{success: bool, error?: string, code?: int, team_leader_user_id?: int}
 */
function vrm_send_to_team_leader(mysqli $db, int $assessment_id, int $actor_id, ?string $notes = null): array
{
    if ($assessment_id <= 0 || $actor_id <= 0) {
        return ['success' => false, 'error' => 'Invalid parameters', 'code' => 400];
    }
    if (!vrm_assignment_table_ready($db)) {
        return ['success' => false, 'error' => 'Assignment workflow is not available', 'code' => 503];
    }

    if (!function_exists('vrm_ensure_assessment_lifecycle_status_enum')) {
        require_once(realpath(__DIR__ . '/vrm_assessment_lifecycle.php'));
    }
    vrm_ensure_assessment_lifecycle_status_enum();

    $ctx = vrm_assessment_load_context($db, $assessment_id);
    if ($ctx === null) {
        return ['success' => false, 'error' => 'Assessment not found', 'code' => 404];
    }

    if (!function_exists('rbac_can_send_to_vrm_team_leader')) {
        require_once(realpath(__DIR__ . '/vrm_rbac.php'));
    }
    if (!rbac_can_send_to_vrm_team_leader($actor_id, $ctx)) {
        vrm_assignment_security_log('send_to_team_leader_denied', $actor_id, $assessment_id);
        if (!function_exists('vrm_audit_security_denied')) {
            require_once(realpath(__DIR__ . '/vrm_audit.php'));
        }
        vrm_audit_security_denied($actor_id, 'send_to_team_leader', $assessment_id, [
            'reason' => 'forbidden',
        ]);

        return ['success' => false, 'error' => 'Forbidden', 'code' => 403];
    }

    $status = (string) ($ctx['status'] ?? '');
    // Phase 11: ASSIGNED_TO_TEAM_LEADER → IN_REVIEW. Legacy Draft/Assigned still accepted.
    $allowed_from = [VRM_STATUS_ASSIGNED_TO_TEAM_LEADER, VRM_STATUS_DRAFT, VRM_STATUS_ASSIGNED];
    if (!in_array($status, $allowed_from, true)) {
        return [
            'success' => false,
            'error' => 'Assessment cannot be sent to Team Leader from status ' . $status,
            'code' => 400,
        ];
    }

    $tl = vrm_get_active_assignment($db, $assessment_id, VRM_ASSIGN_ROLE_TEAM_LEADER);
    if ($tl === null) {
        return [
            'success' => false,
            'error' => 'Assign a Team Leader before sending to Team Leader',
            'code' => 400,
        ];
    }
    $tl_user_id = (int) ($tl['assigned_user_id'] ?? 0);
    if ($tl_user_id <= 0) {
        return ['success' => false, 'error' => 'Invalid Team Leader assignment', 'code' => 400];
    }

    if (!vrm_assessment_set_status(
        $db,
        $assessment_id,
        VRM_STATUS_IN_REVIEW,
        $allowed_from
    )) {
        return ['success' => false, 'error' => 'Failed to update assessment status', 'code' => 500];
    }

    vrm_assignment_audit(
        $actor_id,
        VRM_AUDIT_SENT_TO_TEAM_LEADER,
        $ctx,
        $tl_user_id,
        ['status' => $status],
        [
            'status' => VRM_STATUS_IN_REVIEW,
            'team_leader_user_id' => $tl_user_id,
            'notes' => $notes,
        ]
    );

    // In-app notification to Team Leader (no approval-step seeding).
    vrm_notify_assignment_user(
        $tl_user_id,
        $actor_id,
        $assessment_id,
        (string) ($ctx['assessment_name'] ?? ''),
        'team_leader'
    );

    return [
        'success' => true,
        'team_leader_user_id' => $tl_user_id,
        'new_status' => VRM_STATUS_IN_REVIEW,
    ];
}

/**
 * Team leader submits assessment into existing approval workflow → Pending_Approval.
 * Legacy Phase 9/10 path — retained until Phase 11.4–11.6 replace UI with TL final approval.
 *
 * @return array{success: bool, error?: string, code?: int}
 */
function vrm_submit_for_approval(mysqli $db, int $assessment_id, int $actor_id, ?string $notes = null): array
{
    if ($assessment_id <= 0 || $actor_id <= 0) {
        return ['success' => false, 'error' => 'Invalid parameters', 'code' => 400];
    }
    if (!vrm_assignment_table_ready($db)) {
        return ['success' => false, 'error' => 'Assignment workflow is not available', 'code' => 503];
    }

    $ctx = vrm_assessment_load_context($db, $assessment_id);
    if ($ctx === null) {
        return ['success' => false, 'error' => 'Assessment not found', 'code' => 404];
    }

    if (!vrm_actor_can_submit_assignment_for_approval($db, $actor_id, $ctx)) {
        vrm_assignment_security_log('submit_for_approval_denied', $actor_id, $assessment_id);
        if (!function_exists('vrm_audit_security_denied')) {
            require_once(realpath(__DIR__ . '/vrm_audit.php'));
        }
        vrm_audit_security_denied($actor_id, 'send_for_approval', $assessment_id, [
            'reason' => 'forbidden',
        ]);

        return ['success' => false, 'error' => 'Forbidden', 'code' => 403];
    }

    $status = (string) ($ctx['status'] ?? '');
    // Phase 11.7 — Phase 11 lifecycle must use send_to_team_leader / approve_review.
    $phase11Blocked = [
        VRM_STATUS_ASSIGNED_TO_TEAM_LEADER,
        VRM_STATUS_IN_REVIEW,
        VRM_STATUS_PENDING_TEAM_LEADER_APPROVAL,
        VRM_STATUS_FINAL_APPROVED,
    ];
    if (in_array($status, $phase11Blocked, true)) {
        vrm_assignment_security_log('submit_for_approval_phase11_blocked', $actor_id, $assessment_id, [
            'status' => $status,
        ]);
        if (!function_exists('vrm_audit_security_denied')) {
            require_once(realpath(__DIR__ . '/vrm_audit.php'));
        }
        vrm_audit_security_denied($actor_id, 'send_for_approval', $assessment_id, [
            'reason' => 'phase11_use_dedicated_flow',
            'status' => $status,
        ]);

        return [
            'success' => false,
            'error' => 'Use Send To Team Leader / Approve Review for this assessment status',
            'code' => 400,
        ];
    }

    // Legacy Phase 9 path only (UI also gates to Review_Completed).
    $allowed_from = [
        VRM_STATUS_REVIEW_COMPLETED,
    ];
    if (!in_array($status, $allowed_from, true)) {
        return [
            'success' => false,
            'error' => 'Assessment cannot be sent for approval from status ' . $status,
            'code' => 400,
        ];
    }

    $active_reviewer = vrm_get_active_assignment($db, $assessment_id, VRM_ASSIGN_ROLE_REVIEWER);
    if ($active_reviewer !== null) {
        return [
            'success' => false,
            'error' => 'Active reviewer assignment must be completed or returned before approval',
            'code' => 400,
        ];
    }

    if (!function_exists('vrm_assessment_all_risk_items_complete_for_submit')) {
        require_once(realpath(__DIR__ . '/vrm_assessment_submit_rules.php'));
    }
    $chk = vrm_assessment_all_risk_items_complete_for_submit($db, $assessment_id);
    if (empty($chk['ok'])) {
        return [
            'success' => false,
            'error' => (string) ($chk['message'] ?? 'Risk items are incomplete'),
            'code' => 400,
        ];
    }

    if (!vrm_mark_assessment_submitted($db, $assessment_id, $actor_id)) {
        return ['success' => false, 'error' => 'Failed to submit assessment for approval', 'code' => 500];
    }

    // Ensure dynamic approval steps exist (seeded also inside mark_submitted).
    if (!function_exists('vrm_seed_approval_steps')) {
        require_once(realpath(__DIR__ . '/vrm_approval_steps.php'));
    }
    vrm_seed_approval_steps($db, $assessment_id, $ctx);

    $tl = vrm_get_active_assignment($db, $assessment_id, VRM_ASSIGN_ROLE_TEAM_LEADER);
    if ($tl !== null) {
        vrm_assignment_set_status($db, (int) $tl['id'], VRM_ASSIGN_STATUS_COMPLETED, true, $notes);
    }

    vrm_assignment_audit(
        $actor_id,
        VRM_AUDIT_SENT_FOR_APPROVAL,
        $ctx,
        $actor_id,
        ['status' => $status],
        ['status' => VRM_STATUS_PENDING_APPROVAL, 'notes' => $notes]
    );

    if (!function_exists('vrm_sla_on_sent_for_approval')) {
        require_once(realpath(__DIR__ . '/vrm_assessment_sla.php'));
    }
    vrm_sla_on_sent_for_approval($db, $assessment_id);

    return ['success' => true];
}

/**
 * @return array<string, mixed>|null
 */
function vrm_get_active_assignment(mysqli $db, int $assessment_id, string $role): ?array
{
    if ($assessment_id <= 0 || !vrm_assignment_table_ready($db)) {
        return null;
    }
    if (!in_array($role, [VRM_ASSIGN_ROLE_TEAM_LEADER, VRM_ASSIGN_ROLE_REVIEWER], true)) {
        return null;
    }

    // Active statuses are fixed constants — keep SQL literal to avoid bind_param packing issues.
    $sql = "SELECT * FROM vrm_assessment_assignments
            WHERE assessment_id = ?
              AND assigned_role = ?
              AND status IN ('ASSIGNED','ACCEPTED','IN_PROGRESS')
            ORDER BY id DESC LIMIT 1";
    $stmt = mysqli_prepare($db, $sql);
    if ($stmt === false) {
        return null;
    }

    mysqli_stmt_bind_param($stmt, 'is', $assessment_id, $role);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    mysqli_stmt_close($stmt);

    return $row ?: null;
}

/**
 * @param list<string>|null $statuses
 * @return array<string, mixed>|null
 */
function vrm_get_latest_assignment(mysqli $db, int $assessment_id, string $role, ?array $statuses = null): ?array
{
    if ($assessment_id <= 0 || !vrm_assignment_table_ready($db)) {
        return null;
    }

    $allowed = [
        VRM_ASSIGN_STATUS_ASSIGNED,
        VRM_ASSIGN_STATUS_ACCEPTED,
        VRM_ASSIGN_STATUS_IN_PROGRESS,
        VRM_ASSIGN_STATUS_COMPLETED,
        VRM_ASSIGN_STATUS_RETURNED,
    ];
    if ($statuses !== null && $statuses !== []) {
        $safe = [];
        foreach ($statuses as $st) {
            $st = (string) $st;
            if (in_array($st, $allowed, true)) {
                $safe[] = "'" . $st . "'";
            }
        }
        if ($safe === []) {
            return null;
        }
        $in = implode(',', $safe);
        $sql = "SELECT * FROM vrm_assessment_assignments
                WHERE assessment_id = ? AND assigned_role = ? AND status IN ({$in})
                ORDER BY id DESC LIMIT 1";
    } else {
        $sql = 'SELECT * FROM vrm_assessment_assignments
                WHERE assessment_id = ? AND assigned_role = ?
                ORDER BY id DESC LIMIT 1';
    }

    $stmt = mysqli_prepare($db, $sql);
    if ($stmt === false) {
        return null;
    }
    mysqli_stmt_bind_param($stmt, 'is', $assessment_id, $role);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    mysqli_stmt_close($stmt);

    return $row ?: null;
}

/**
 * @return array<string, mixed>|null
 */
function vrm_get_assignment_by_id(mysqli $db, int $assignment_id): ?array
{
    if ($assignment_id <= 0 || !vrm_assignment_table_ready($db)) {
        return null;
    }
    $stmt = mysqli_prepare($db, 'SELECT * FROM vrm_assessment_assignments WHERE id = ? LIMIT 1');
    if ($stmt === false) {
        return null;
    }
    mysqli_stmt_bind_param($stmt, 'i', $assignment_id);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    mysqli_stmt_close($stmt);

    return $row ?: null;
}

/**
 * Snapshot of current assignment workflow state for UI/API.
 *
 * @return array{
 *   assessment_id: int,
 *   assessment_status: string,
 *   owner_user_id: int|null,
 *   team_leader: array<string, mixed>|null,
 *   reviewer: array<string, mixed>|null,
 *   team_ids: list<int>
 * }
 */
function vrm_get_assignment_workflow_state(mysqli $db, int $assessment_id): array
{
    $ctx = vrm_assessment_load_context($db, $assessment_id);
    $team_leader = $assessment_id > 0 ? vrm_get_active_assignment($db, $assessment_id, VRM_ASSIGN_ROLE_TEAM_LEADER) : null;
    if ($team_leader === null && $assessment_id > 0) {
        $team_leader = vrm_get_latest_assignment($db, $assessment_id, VRM_ASSIGN_ROLE_TEAM_LEADER);
    }
    $reviewer = $assessment_id > 0 ? vrm_get_active_assignment($db, $assessment_id, VRM_ASSIGN_ROLE_REVIEWER) : null;
    if ($reviewer === null && $assessment_id > 0) {
        $reviewer = vrm_get_latest_assignment($db, $assessment_id, VRM_ASSIGN_ROLE_REVIEWER);
    }

    return [
        'assessment_id' => $assessment_id,
        'assessment_status' => (string) ($ctx['status'] ?? ''),
        'owner_user_id' => isset($ctx['requested_by']) ? (int) $ctx['requested_by'] : null,
        'team_leader' => $team_leader,
        'reviewer' => $reviewer,
        'team_ids' => array_values(array_map('intval', (array) ($ctx['team_ids'] ?? []))),
    ];
}

function vrm_actor_is_active_team_leader(mysqli $db, int $user_id, int $assessment_id): bool
{
    $row = vrm_get_active_assignment($db, $assessment_id, VRM_ASSIGN_ROLE_TEAM_LEADER);

    return $row !== null && (int) ($row['assigned_user_id'] ?? 0) === $user_id;
}

function vrm_actor_is_active_reviewer(mysqli $db, int $user_id, int $assessment_id): bool
{
    $row = vrm_get_active_assignment($db, $assessment_id, VRM_ASSIGN_ROLE_REVIEWER);

    return $row !== null && (int) ($row['assigned_user_id'] ?? 0) === $user_id;
}

/**
 * Phase-2 authorization (Phase 3 may override via rbac_can_assign_vrm_team_leader).
 *
 * @param array<string, mixed> $assessment
 */
function vrm_actor_can_assign_team_leader(mysqli $db, int $actor_id, array $assessment): bool
{
    if ($actor_id <= 0) {
        return false;
    }
    if (function_exists('rbac_can_assign_vrm_team_leader')) {
        return rbac_can_assign_vrm_team_leader($actor_id, $assessment);
    }

    if (rbac_can_admin_vrm($actor_id) || tprm_has_access($actor_id)) {
        return true;
    }
    if (rbac_can($actor_id, 'system_admin') || rbac_can($actor_id, 'vrm.template.admin')) {
        return true;
    }

    $team_ids = $assessment['team_ids'] ?? [];
    if (vrm_user_has_role_on_teams($actor_id, ['COORDINATOR'], $team_ids)) {
        return true;
    }

    if (vrm_user_is_assessment_creator($actor_id, $assessment) && rbac_can_submit_vrm_assessment($actor_id, $assessment)) {
        return true;
    }

    return false;
}

/**
 * @param array<string, mixed> $assessment
 */
function vrm_actor_can_assign_reviewer(mysqli $db, int $actor_id, array $assessment): bool
{
    if ($actor_id <= 0) {
        return false;
    }

    // Phase 11.2: only active TEAM_LEADER (rbac_can_assign_vrm_reviewer — no admin bypass).
    if (function_exists('rbac_can_assign_vrm_reviewer')) {
        return rbac_can_assign_vrm_reviewer($actor_id, $assessment);
    }

    return vrm_actor_is_active_team_leader($db, $actor_id, (int) ($assessment['id'] ?? 0));
}

/**
 * Phase 11.2 — Full assign-reviewer gate (actor + optional assignee checks).
 *
 * Rules:
 * - actor must be current active TEAM_LEADER
 * - reviewer must belong to the same assessment team scope
 * - reviewer must be eligible (active + review capability or team membership)
 *
 * @param array<string, mixed> $assessment
 * @return array{success: bool, error?: string, code?: int, reason?: string}
 */
function vrm_can_assign_reviewer(
    mysqli $db,
    int $actor_id,
    array $assessment,
    int $reviewer_user_id = 0
): array {
    $assessment_id = (int) ($assessment['id'] ?? 0);

    if ($actor_id <= 0 || $assessment_id <= 0) {
        vrm_log_assign_reviewer_denied($db, $actor_id, $assessment_id, $reviewer_user_id, 'invalid_parameters');

        return ['success' => false, 'error' => 'Invalid parameters', 'code' => 400, 'reason' => 'invalid_parameters'];
    }

    if (!vrm_actor_can_assign_reviewer($db, $actor_id, $assessment)
        || !vrm_actor_is_active_team_leader($db, $actor_id, $assessment_id)
    ) {
        vrm_log_assign_reviewer_denied($db, $actor_id, $assessment_id, $reviewer_user_id, 'not_active_team_leader');

        return ['success' => false, 'error' => 'Forbidden', 'code' => 403, 'reason' => 'not_active_team_leader'];
    }

    if ($reviewer_user_id > 0) {
        if (!vrm_assignment_user_in_assessment_team_scope($db, $reviewer_user_id, $assessment)) {
            vrm_log_assign_reviewer_denied($db, $actor_id, $assessment_id, $reviewer_user_id, 'cross_team');
            vrm_assignment_security_log('assign_reviewer_outside_team', $actor_id, $assessment_id, [
                'assigned_user_id' => $reviewer_user_id,
            ]);

            return [
                'success' => false,
                'error' => 'Reviewer must belong to the same team scope',
                'code' => 403,
                'reason' => 'cross_team',
            ];
        }

        if (!vrm_user_eligible_as_reviewer($db, $reviewer_user_id, $assessment)) {
            vrm_log_assign_reviewer_denied($db, $actor_id, $assessment_id, $reviewer_user_id, 'reviewer_not_eligible');

            return [
                'success' => false,
                'error' => 'Reviewer is not eligible for assignment',
                'code' => 403,
                'reason' => 'reviewer_not_eligible',
            ];
        }
    }

    return ['success' => true];
}

/**
 * Assignee may receive REVIEWER role: active user on assessment team, optionally with review perm.
 *
 * @param array<string, mixed> $assessment
 */
function vrm_user_eligible_as_reviewer(mysqli $db, int $user_id, array $assessment): bool
{
    if ($user_id <= 0 || !vrm_assignment_user_is_active($db, $user_id)) {
        return false;
    }
    if (!vrm_assignment_user_in_assessment_team_scope($db, $user_id, $assessment)) {
        return false;
    }

    if (!function_exists('vrm_has_permission')) {
        require_once(realpath(__DIR__ . '/vrm_rbac.php'));
    }

    // Explicit review/edit permission, or team membership (workflow role grant via assignment).
    if (vrm_has_permission($user_id, VRM_PERM_REVIEW) || vrm_has_permission($user_id, VRM_PERM_EDIT)) {
        return true;
    }

    return true;
}

/**
 * Audit + security log for assign-reviewer denials.
 */
function vrm_log_assign_reviewer_denied(
    mysqli $db,
    int $actor_id,
    int $assessment_id,
    int $reviewer_user_id,
    string $reason
): void {
    vrm_assignment_security_log('assign_reviewer_denied', $actor_id, $assessment_id, [
        'assigned_user_id' => $reviewer_user_id,
        'reason' => $reason,
    ]);

    if (!function_exists('log_audit_event')) {
        require_once(realpath(__DIR__ . '/vrm_audit.php'));
    }
    if (!defined('VRM_AUDIT_ACTION_ASSIGN_REVIEWER_DENIED')) {
        require_once(realpath(__DIR__ . '/vrm_audit.php'));
    }

    log_audit_event(
        $actor_id > 0 ? $actor_id : 0,
        VRM_AUDIT_ACTION_ASSIGN_REVIEWER_DENIED,
        'vrm_assessment',
        $assessment_id,
        null,
        [
            'assessment_id' => $assessment_id,
            'actor_id' => $actor_id,
            'assigned_user_id' => $reviewer_user_id,
            'reason' => $reason,
            'timestamp' => gmdate('c'),
        ]
    );
}

/**
 * @param array<string, mixed> $assessment
 */
function vrm_actor_can_submit_assignment_for_approval(mysqli $db, int $actor_id, array $assessment): bool
{
    if ($actor_id <= 0) {
        return false;
    }
    if (function_exists('rbac_can_submit_vrm_assessment_review')) {
        return rbac_can_submit_vrm_assessment_review($actor_id, $assessment);
    }
    // Prefer dedicated Phase-3 helper name when present; avoid colliding with Draft submit.
    if (function_exists('rbac_can_submit_vrm_assignment_for_approval')) {
        return rbac_can_submit_vrm_assignment_for_approval($actor_id, $assessment);
    }

    if (rbac_can_admin_vrm($actor_id) || tprm_has_access($actor_id)) {
        return true;
    }

    return vrm_actor_is_active_team_leader($db, $actor_id, (int) ($assessment['id'] ?? 0));
}

/**
 * @param array<string, mixed> $assessment
 */
/**
 * Active users who hold TEAM_LEAD RBAC (optionally scoped to assessment teams).
 *
 * When $team_ids is empty, returns all org-wide team leaders (soft scope fallback).
 *
 * @param list<int> $team_ids
 * @return list<array{id: int, name: string}>
 */
function vrm_list_assignable_team_leaders(mysqli $db, array $team_ids): array
{
    $team_ids = array_values(array_unique(array_filter(array_map('intval', $team_ids))));
    $users = [];
    $seen = [];

    $append_user = static function (array &$users, array &$seen, int $id, string $name): void {
        if ($id <= 0 || isset($seen[$id])) {
            return;
        }
        if ($name !== '' && function_exists('try_decrypt')) {
            $name = try_decrypt($name);
        }
        $seen[$id] = true;
        $users[] = ['id' => $id, 'name' => $name];
    };

    if (!function_exists('rbac_scope_team_lead_slug_sql_in')) {
        require_once(realpath(__DIR__ . '/../../includes/rbac_scope.php'));
    }
    $slug_in = rbac_scope_team_lead_slug_sql_in();

    if (vrm_table_exists($db, 'role_scopes') && vrm_table_exists($db, 'roles')) {
        if ($team_ids !== []) {
            $in = implode(',', $team_ids);
            $sql = "SELECT DISTINCT u.value AS id, u.name
                    FROM `user` u
                    INNER JOIN role_scopes rs ON rs.user_id = u.value
                        AND rs.scope_type = 'TEAM'
                        AND rs.team_id IN ({$in})
                    INNER JOIN roles r ON r.id = rs.role_id AND r.slug IN ({$slug_in})
                    WHERE u.enabled = 1
                    ORDER BY u.name";
        } else {
            $sql = "SELECT DISTINCT u.value AS id, u.name
                    FROM `user` u
                    INNER JOIN role_scopes rs ON rs.user_id = u.value
                        AND rs.scope_type = 'TEAM'
                    INNER JOIN roles r ON r.id = rs.role_id AND r.slug IN ({$slug_in})
                    WHERE u.enabled = 1
                    ORDER BY u.name";
        }

        $result = mysqli_query($db, $sql);
        if ($result) {
            while ($row = mysqli_fetch_assoc($result)) {
                $append_user($users, $seen, (int) ($row['id'] ?? 0), (string) ($row['name'] ?? ''));
            }
        }
    }

    if ($team_ids !== []
        && function_exists('field_exists_in_table')
        && field_exists_in_table('team_leader_user_id', 'team')
    ) {
        $in = implode(',', $team_ids);
        $sql = "SELECT DISTINCT u.value AS id, u.name
                FROM team t
                INNER JOIN `user` u ON u.value = t.team_leader_user_id AND u.enabled = 1
                WHERE t.value IN ({$in})
                  AND t.team_leader_user_id IS NOT NULL
                  AND t.team_leader_user_id > 0
                ORDER BY u.name";
        $result = mysqli_query($db, $sql);
        if ($result) {
            while ($row = mysqli_fetch_assoc($result)) {
                $append_user($users, $seen, (int) ($row['id'] ?? 0), (string) ($row['name'] ?? ''));
            }
        }
    }

    usort($users, static function (array $a, array $b): int {
        return strcasecmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''));
    });

    return $users;
}

/**
 * Whether assignee is an active Team Leader eligible for this assessment.
 *
 * @param array<string, mixed> $assessment
 */
function vrm_user_is_assignable_team_leader(mysqli $db, int $user_id, array $assessment): bool
{
    if ($user_id <= 0 || !vrm_assignment_user_is_active($db, $user_id)) {
        return false;
    }

    $team_ids = array_values(array_filter(array_map('intval', (array) ($assessment['team_ids'] ?? []))));
    foreach (vrm_list_assignable_team_leaders($db, $team_ids) as $leader) {
        if ((int) ($leader['id'] ?? 0) === $user_id) {
            return true;
        }
    }

    return false;
}

function vrm_assignment_user_in_assessment_team_scope(mysqli $db, int $user_id, array $assessment): bool
{
    if ($user_id <= 0 || !vrm_assignment_user_is_active($db, $user_id)) {
        return false;
    }

    $team_ids = array_values(array_filter(array_map('intval', (array) ($assessment['team_ids'] ?? []))));
    if ($team_ids === []) {
        // No team scope on assessment: only global VRM admins may be assigned.
        return rbac_can_admin_vrm($user_id) || tprm_has_access($user_id);
    }

    $user_teams = vrm_all_team_ids_from_assignments($user_id);
    if (array_intersect($user_teams, $team_ids) !== []) {
        return true;
    }

    if (vrm_table_exists($db, 'user_to_team')) {
        $in = implode(',', $team_ids);
        $stmt = mysqli_prepare(
            $db,
            "SELECT 1 FROM user_to_team WHERE user_id = ? AND team_id IN ({$in}) LIMIT 1"
        );
        if ($stmt) {
            mysqli_stmt_bind_param($stmt, 'i', $user_id);
            mysqli_stmt_execute($stmt);
            $res = mysqli_stmt_get_result($stmt);
            $ok = $res && mysqli_fetch_row($res);
            mysqli_stmt_close($stmt);
            if ($ok) {
                return true;
            }
        }
    }

    return false;
}

function vrm_assignment_user_is_active(mysqli $db, int $user_id): bool
{
    if ($user_id <= 0) {
        return false;
    }
    $stmt = mysqli_prepare($db, 'SELECT 1 FROM `user` WHERE `value` = ? AND `enabled` = 1 LIMIT 1');
    if ($stmt === false) {
        return false;
    }
    mysqli_stmt_bind_param($stmt, 'i', $user_id);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $ok = $res && mysqli_fetch_row($res);
    mysqli_stmt_close($stmt);

    return (bool) $ok;
}

/**
 * @param callable(mysqli, array<string, mixed>, int, int): array{success: bool, error?: string, code?: int} $authorize
 * @return array{success: bool, error?: string, code?: int, assignment_id?: int, assignment?: array<string, mixed>}
 */
function vrm_assignment_create(
    mysqli $db,
    int $assessment_id,
    string $role,
    int $user_id,
    int $actor_id,
    ?string $notes,
    callable $authorize,
    string $audit_action
): array {
    if ($assessment_id <= 0 || $user_id <= 0 || $actor_id <= 0) {
        return ['success' => false, 'error' => 'Invalid parameters', 'code' => 400];
    }
    if (!in_array($role, [VRM_ASSIGN_ROLE_TEAM_LEADER, VRM_ASSIGN_ROLE_REVIEWER], true)) {
        return ['success' => false, 'error' => 'Invalid assigned_role', 'code' => 400];
    }
    if (!vrm_assignment_table_ready($db)) {
        return ['success' => false, 'error' => 'Assignment workflow is not available', 'code' => 503];
    }
    if (!vrm_assignment_user_is_active($db, $user_id)) {
        return ['success' => false, 'error' => 'Assignee must be an active user', 'code' => 400];
    }

    $ctx = vrm_assessment_load_context($db, $assessment_id);
    if ($ctx === null) {
        return ['success' => false, 'error' => 'Assessment not found', 'code' => 404];
    }

    $assessment_status = (string) ($ctx['status'] ?? '');
    if (vrm_assessment_is_approved_or_later($assessment_status)
        || vrm_assessment_is_pending_approval_status($assessment_status)
        || $assessment_status === VRM_STATUS_REJECTED
    ) {
        return [
            'success' => false,
            'error' => 'Cannot assign on locked or pending-approval assessments',
            'code' => 400,
        ];
    }

    $existing = vrm_get_active_assignment($db, $assessment_id, $role);
    $is_reassignment = $existing !== null
        && (int) ($existing['assigned_user_id'] ?? 0) > 0
        && (int) ($existing['assigned_user_id'] ?? 0) !== $user_id;

    $auth = $authorize($db, $ctx, $actor_id, $user_id);
    if (empty($auth['success'])) {
        if ($is_reassignment || $existing !== null) {
            vrm_assignment_security_log('reassign_denied', $actor_id, $assessment_id, [
                'role' => $role,
                'old_user_id' => (int) ($existing['assigned_user_id'] ?? 0),
                'new_user_id' => $user_id,
                'reason' => (string) ($auth['error'] ?? 'Forbidden'),
            ]);
            log_audit_event(
                $actor_id,
                VRM_AUDIT_REASSIGN_DENIED,
                'vrm_assessment',
                $assessment_id,
                [
                    'old_user_id' => (int) ($existing['assigned_user_id'] ?? 0),
                    'assigned_role' => $role,
                ],
                [
                    'assessment_id' => $assessment_id,
                    'old_user_id' => (int) ($existing['assigned_user_id'] ?? 0),
                    'new_user_id' => $user_id,
                    'changed_by' => $actor_id,
                    'reason' => (string) ($auth['error'] ?? 'Forbidden'),
                    'assigned_role' => $role,
                    'timestamp' => gmdate('c'),
                ]
            );
        }

        return $auth;
    }

    if ($is_reassignment && !rbac_can_reassign_vrm_assignment($actor_id, $ctx, $role)) {
        vrm_assignment_security_log('reassign_rbac_denied', $actor_id, $assessment_id, [
            'role' => $role,
            'old_user_id' => (int) ($existing['assigned_user_id'] ?? 0),
            'new_user_id' => $user_id,
        ]);
        log_audit_event(
            $actor_id,
            VRM_AUDIT_REASSIGN_DENIED,
            'vrm_assessment',
            $assessment_id,
            [
                'old_user_id' => (int) ($existing['assigned_user_id'] ?? 0),
                'assigned_role' => $role,
            ],
            [
                'assessment_id' => $assessment_id,
                'old_user_id' => (int) ($existing['assigned_user_id'] ?? 0),
                'new_user_id' => $user_id,
                'changed_by' => $actor_id,
                'reason' => 'Unauthorized reassignment',
                'assigned_role' => $role,
                'timestamp' => gmdate('c'),
            ]
        );

        return ['success' => false, 'error' => 'Forbidden', 'code' => 403];
    }

    mysqli_begin_transaction($db);
    try {
        if ($existing !== null) {
            if ((int) ($existing['assigned_user_id'] ?? 0) === $user_id) {
                mysqli_commit($db);

                vrm_notify_assignment_user(
                    $user_id,
                    $actor_id,
                    $assessment_id,
                    (string) ($ctx['assessment_name'] ?? ''),
                    $role === VRM_ASSIGN_ROLE_REVIEWER ? 'reviewer' : 'team_leader'
                );

                return [
                    'success' => true,
                    'assignment_id' => (int) $existing['id'],
                    'assignment' => $existing,
                ];
            }
            if (!vrm_assignment_set_status(
                $db,
                (int) $existing['id'],
                VRM_ASSIGN_STATUS_COMPLETED,
                true,
                'Superseded by reassignment'
            )) {
                throw new RuntimeException('Failed to close previous assignment');
            }
        }

        $notes_val = $notes !== null ? trim($notes) : null;
        if ($notes_val === '') {
            $notes_val = null;
        }

        $stmt = mysqli_prepare(
            $db,
            'INSERT INTO vrm_assessment_assignments
                (assessment_id, assigned_role, assigned_user_id, assigned_by, status, notes, assigned_at, created_at)
             VALUES (?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)'
        );
        if ($stmt === false) {
            throw new RuntimeException(mysqli_error($db));
        }
        $status = VRM_ASSIGN_STATUS_ASSIGNED;
        mysqli_stmt_bind_param(
            $stmt,
            'isiiss',
            $assessment_id,
            $role,
            $user_id,
            $actor_id,
            $status,
            $notes_val
        );
        if (!mysqli_stmt_execute($stmt)) {
            $err = mysqli_stmt_error($stmt);
            mysqli_stmt_close($stmt);
            throw new RuntimeException($err !== '' ? $err : 'Insert failed');
        }
        $new_id = (int) mysqli_insert_id($db);
        mysqli_stmt_close($stmt);
        mysqli_commit($db);
    } catch (Throwable $e) {
        mysqli_rollback($db);
        error_log('[VRM] assignment_create failed: ' . $e->getMessage());

        return ['success' => false, 'error' => 'Failed to create assignment', 'code' => 500];
    }

    $assignment = vrm_get_assignment_by_id($db, $new_id);
    $old_user_id = $is_reassignment ? (int) ($existing['assigned_user_id'] ?? 0) : null;
    $reason = $notes !== null && trim($notes) !== '' ? trim($notes) : (
        $is_reassignment ? 'Reassignment' : 'Initial assignment'
    );

    if ($is_reassignment) {
        vrm_assignment_history_append(
            $db,
            $assessment_id,
            $role,
            $old_user_id,
            $user_id,
            $actor_id,
            $reason
        );
        $reassign_action = $role === VRM_ASSIGN_ROLE_REVIEWER
            ? VRM_AUDIT_REVIEWER_REASSIGNED
            : VRM_AUDIT_TEAM_LEADER_REASSIGNED;
        log_audit_event(
            $actor_id,
            $reassign_action,
            'vrm_assessment',
            $assessment_id,
            [
                'old_user_id' => $old_user_id,
                'assigned_role' => $role,
            ],
            [
                'assessment_id' => $assessment_id,
                'old_user_id' => $old_user_id,
                'new_user_id' => $user_id,
                'changed_by' => $actor_id,
                'reason' => $reason,
                'assignment_id' => $new_id,
                'assigned_role' => $role,
                'timestamp' => gmdate('c'),
            ]
        );
    } else {
        // Also record initial assignment in append-only history for governance trail.
        vrm_assignment_history_append(
            $db,
            $assessment_id,
            $role,
            null,
            $user_id,
            $actor_id,
            $reason
        );
        vrm_assignment_audit(
            $actor_id,
            $audit_action,
            $ctx,
            $user_id,
            null,
            [
                'assignment_id' => $new_id,
                'assigned_role' => $role,
                'assigned_user_id' => $user_id,
                'status' => VRM_ASSIGN_STATUS_ASSIGNED,
                'notes' => $notes,
            ]
        );
    }

    $lifecycle_event = $role === VRM_ASSIGN_ROLE_REVIEWER
        ? 'reviewer_assigned'
        : 'team_leader_assigned';
    vrm_lifecycle_on_assignment_change($db, $assessment_id, $lifecycle_event);

    if (!function_exists('vrm_sla_on_assignment_created')) {
        require_once(realpath(__DIR__ . '/vrm_assessment_sla.php'));
    }
    vrm_sla_on_assignment_created($db, $assessment_id, $role);

    // In-app notification so assignee sees the handoff in the bell (deduped by link).
    if ($role === VRM_ASSIGN_ROLE_TEAM_LEADER) {
        vrm_notify_assignment_user(
            $user_id,
            $actor_id,
            $assessment_id,
            (string) ($ctx['assessment_name'] ?? ''),
            'team_leader'
        );
    } elseif ($role === VRM_ASSIGN_ROLE_REVIEWER) {
        vrm_notify_assignment_user(
            $user_id,
            $actor_id,
            $assessment_id,
            (string) ($ctx['assessment_name'] ?? ''),
            'reviewer'
        );
    }

    return [
        'success' => true,
        'assignment_id' => $new_id,
        'assignment' => $assignment ?? [],
    ];
}

/**
 * In-app notification for assignment handoff (deduped by user/type/link).
 */
function vrm_notify_assignment_user(
    int $user_id,
    int $actor_id,
    int $assessment_id,
    string $assessment_name,
    string $kind
): void {
    if ($user_id <= 0 || $assessment_id <= 0 || $user_id === $actor_id) {
        return;
    }
    if (!function_exists('create_notification')) {
        $notif = realpath(__DIR__ . '/../../includes/notifications.php');
        if ($notif && is_readable($notif)) {
            require_once($notif);
        }
    }
    if (!function_exists('create_notification')) {
        return;
    }

    $link = '/vrm/risk_assessment.php?id=' . $assessment_id;
    $type = $kind === 'reviewer' ? 'vrm_pending_review' : 'vrm_assignment';
    $name = trim($assessment_name);
    if ($kind === 'reviewer') {
        $title = 'VRM assessment awaiting your review';
        $message = sprintf(
            'You were assigned as Reviewer on VRM assessment %d%s. Open it to start or continue the review.',
            $assessment_id,
            $name !== '' ? ' (' . $name . ')' : ''
        );
    } else {
        $title = 'VRM assessment assigned to you';
        $message = sprintf(
            'VRM assessment %d%s was assigned to you as Team Leader. Assign a reviewer to continue.',
            $assessment_id,
            $name !== '' ? ' (' . $name . ')' : ''
        );
    }

    if (function_exists('notification_exists') && notification_exists($user_id, $type, $link)) {
        if (function_exists('notification_refresh_by_link')) {
            notification_refresh_by_link($user_id, $type, $link, $title, $message);
        }

        return;
    }

    create_notification($user_id, $type, $title, $message, $link, 'high');
}

/**
 * In-app notification when review is submitted for Team Leader final approval.
 */
function vrm_notify_final_approval_user(
    int $user_id,
    int $actor_id,
    int $assessment_id,
    string $assessment_name,
    ?string $reason = null,
    ?string $at = null
): void {
    if ($user_id <= 0 || $assessment_id <= 0) {
        return;
    }
    // Still notify when actor === TL (self-test / same user) so the bell stays accurate.
    if (!function_exists('create_notification')) {
        $notif = realpath(__DIR__ . '/../../includes/notifications.php');
        if ($notif && is_readable($notif)) {
            require_once($notif);
        }
    }
    if (!function_exists('create_notification')) {
        return;
    }

    $link = '/vrm/risk_assessment.php?id=' . $assessment_id;
    $displayName = trim($assessment_name);
    if ($displayName === '') {
        $displayName = 'Assessment #' . $assessment_id;
    }
    $reasonText = trim((string) $reason);
    if ($reasonText === '') {
        $reasonText = 'Review submitted for Team Leader approval';
    }
    $atText = trim((string) $at);
    if ($atText === '') {
        $atText = date('Y-m-d H:i:s');
    }

    $title = 'VRM Assessment awaiting approval';
    $message = sprintf(
        'VRM Assessment: "%s" is awaiting your approval. Reason: "%s". At: "%s".',
        $displayName,
        $reasonText,
        $atText
    );

    // Re-submit / return cycle: refresh content and reopen unread for Team Leader.
    if (function_exists('notification_exists')
        && notification_exists($user_id, 'vrm_final_approval', $link)
    ) {
        if (function_exists('notification_refresh_by_link')) {
            notification_refresh_by_link($user_id, 'vrm_final_approval', $link, $title, $message);
        } elseif (function_exists('notification_mark_unread_by_link')) {
            notification_mark_unread_by_link($user_id, 'vrm_final_approval', $link);
        }

        return;
    }

    create_notification(
        $user_id,
        'vrm_final_approval',
        $title,
        $message,
        $link,
        'high'
    );
}

/**
 * @param list<string> $from_statuses
 * @return array{success: bool, error?: string, code?: int, assignment?: array<string, mixed>}
 */
function vrm_assignment_transition_reviewer(
    mysqli $db,
    int $assessment_id,
    int $actor_id,
    array $from_statuses,
    string $to_status,
    string $audit_action,
    ?string $notes,
    bool $set_completed_at
): array {
    if ($assessment_id <= 0 || $actor_id <= 0) {
        return ['success' => false, 'error' => 'Invalid parameters', 'code' => 400];
    }
    if (!vrm_assignment_table_ready($db)) {
        return ['success' => false, 'error' => 'Assignment workflow is not available', 'code' => 503];
    }

    $ctx = vrm_assessment_load_context($db, $assessment_id);
    if ($ctx === null) {
        return ['success' => false, 'error' => 'Assessment not found', 'code' => 404];
    }

    if (function_exists('rbac_can_review_vrm_assessment')) {
        if (!rbac_can_review_vrm_assessment($actor_id, $ctx)) {
            vrm_assignment_security_log('review_action_denied', $actor_id, $assessment_id, [
                'action' => $audit_action,
            ]);

            return ['success' => false, 'error' => 'Forbidden', 'code' => 403];
        }
    } elseif (!vrm_actor_is_active_reviewer($db, $actor_id, $assessment_id)) {
        vrm_assignment_security_log('review_action_denied', $actor_id, $assessment_id, [
            'action' => $audit_action,
        ]);

        return ['success' => false, 'error' => 'Forbidden', 'code' => 403];
    }

    $row = vrm_get_active_assignment($db, $assessment_id, VRM_ASSIGN_ROLE_REVIEWER);
    if ($row === null || (int) ($row['assigned_user_id'] ?? 0) !== $actor_id) {
        vrm_assignment_security_log('review_not_assigned', $actor_id, $assessment_id, [
            'action' => $audit_action,
        ]);

        return ['success' => false, 'error' => 'Reviewer can only modify assigned assessments', 'code' => 403];
    }

    $current = (string) ($row['status'] ?? '');
    if (!in_array($current, $from_statuses, true)) {
        return [
            'success' => false,
            'error' => 'Invalid review status transition from ' . $current,
            'code' => 400,
        ];
    }

    if (!vrm_assignment_set_status($db, (int) $row['id'], $to_status, $set_completed_at, $notes)) {
        return ['success' => false, 'error' => 'Failed to update review status', 'code' => 500];
    }

    $assignment = vrm_get_assignment_by_id($db, (int) $row['id']);
    vrm_assignment_audit(
        $actor_id,
        $audit_action,
        $ctx,
        $actor_id,
        ['status' => $current],
        ['status' => $to_status, 'notes' => $notes]
    );

    if ($to_status === VRM_ASSIGN_STATUS_IN_PROGRESS) {
        vrm_lifecycle_on_assignment_change($db, $assessment_id, 'review_started');
    } elseif ($to_status === VRM_ASSIGN_STATUS_COMPLETED) {
        vrm_lifecycle_on_assignment_change($db, $assessment_id, 'review_completed');
        vrm_version_on_review_completed($db, $assessment_id, $actor_id);
    }

    return ['success' => true, 'assignment' => $assignment ?? []];
}

function vrm_assignment_set_status(
    mysqli $db,
    int $assignment_id,
    string $status,
    bool $set_completed_at,
    ?string $notes = null
): bool {
    if ($assignment_id <= 0) {
        return false;
    }

    $notes_val = $notes !== null ? trim($notes) : null;
    if ($notes_val === '') {
        $notes_val = null;
    }

    if ($set_completed_at) {
        $stmt = mysqli_prepare(
            $db,
            'UPDATE vrm_assessment_assignments
             SET status = ?, completed_at = CURRENT_TIMESTAMP,
                 notes = COALESCE(?, notes)
             WHERE id = ?'
        );
    } else {
        $stmt = mysqli_prepare(
            $db,
            'UPDATE vrm_assessment_assignments
             SET status = ?, completed_at = NULL,
                 notes = COALESCE(?, notes)
             WHERE id = ?'
        );
    }
    if ($stmt === false) {
        return false;
    }
    mysqli_stmt_bind_param($stmt, 'ssi', $status, $notes_val, $assignment_id);
    $ok = mysqli_stmt_execute($stmt) && mysqli_stmt_affected_rows($stmt) >= 0;
    mysqli_stmt_close($stmt);

    return $ok;
}

/**
 * @param array<string, mixed> $assessment
 * @param array<string, mixed>|null $old
 * @param array<string, mixed>|null $new
 */
function vrm_assignment_audit(
    int $actor_id,
    string $action,
    array $assessment,
    int $assigned_user_id,
    $old,
    $new
): void {
    $team_ids = array_values(array_map('intval', (array) ($assessment['team_ids'] ?? [])));
    $extra = is_array($new) ? $new : [];
    if ($team_ids !== []) {
        $extra['team_ids'] = $team_ids;
    }

    log_vrm_assignment_audit_event(
        $actor_id,
        $action,
        (int) ($assessment['id'] ?? 0),
        $assigned_user_id,
        $team_ids[0] ?? null,
        $extra,
        $old
    );
}

/**
 * @param array<string, mixed> $extra
 */
function vrm_assignment_security_log(string $event, int $actor_id, int $assessment_id, array $extra = []): void
{
    error_log('[VRM SECURITY] ' . $event . ' ' . json_encode(array_merge([
        'actor_id' => $actor_id,
        'assessment_id' => $assessment_id,
    ], $extra)));

    if (function_exists('vrm_log_unauthorized_access')) {
        vrm_log_unauthorized_access($event, $assessment_id, array_merge([
            'entity_type' => 'vrm_assessment',
            'actor_id' => $actor_id,
        ], $extra));
    }
}
