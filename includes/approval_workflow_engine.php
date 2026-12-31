<?php


require_once(realpath(__DIR__ . '/risk_id_helper.php'));
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Risk Approval Workflow Engine — instances, steps, SLA, escalation, re-approval.
 *
 * Works alongside legacy risk_approvals / risk_approval.php. When workflow tables
 * are absent, callers fall back to legacy behavior.
 */

require_once realpath(__DIR__ . '/risk_approval.php');

const APPROVAL_WORKFLOW_STATUS_PENDING = 'PENDING';
const APPROVAL_WORKFLOW_STATUS_APPROVED = 'APPROVED';
const APPROVAL_WORKFLOW_STATUS_REJECTED = 'REJECTED';
const APPROVAL_WORKFLOW_STATUS_ESCALATED = 'ESCALATED';
const APPROVAL_WORKFLOW_STATUS_SKIPPED = 'SKIPPED';

const APPROVAL_LOG_SUBMITTED = 'SUBMITTED';
const APPROVAL_LOG_APPROVED = 'APPROVED';
const APPROVAL_LOG_REJECTED = 'REJECTED';
const APPROVAL_LOG_ESCALATED = 'ESCALATED';
const APPROVAL_LOG_REOPENED = 'REOPENED';

const APPROVAL_SLA_ON_TIME = 'ON_TIME';
const APPROVAL_SLA_DUE_SOON = 'DUE_SOON';
const APPROVAL_SLA_OVERDUE = 'OVERDUE';

/**
 * Map workflow/instance status to canonical risks.approval_status ENUM value.
 */
function approval_workflow_risk_column_status(string $workflow_status): string
{
    return risk_approval_normalize_status($workflow_status);
}

/** Fields that trigger re-approval when changed on an approved risk. */
const APPROVAL_REAPPROVAL_FIELD_KEYS = [
    'owner',
    'team_id',
    'team',
    'category',
    'assessment',
    'notes',
    'CLASSIC_likelihood',
    'CLASSIC_impact',
    'calculated_risk',
    'current_likelihood',
    'current_impact',
    'current_risk',
    'confidentiality_impact',
    'integrity_impact',
    'availability_impact',
    'current_solution',
    'planning_strategy',
    'security_requirements',
    'security_recommendations',
    'mitigation_effort',
];

function approval_workflow_engine_ready(): bool
{
    static $ready = null;

    if ($ready === null) {
        $ready = function_exists('table_exists')
            && table_exists('approval_instances')
            && table_exists('approval_steps')
            && table_exists('approval_logs')
            && risk_approval_columns_ready();
    }

    return $ready;
}

function approval_workflow_sla_days(): int
{
    if (function_exists('get_setting')) {
        $days = (int)get_setting('risk_approval_sla_days', '3');
        return $days >= 1 ? $days : 3;
    }

    return 3;
}

function approval_workflow_due_soon_hours(): int
{
    if (function_exists('get_setting')) {
        $hours = (int)get_setting('risk_approval_due_soon_hours', '24');
        return $hours >= 1 ? $hours : 24;
    }

    return 24;
}

function approval_workflow_compute_due_date(?int $sla_days = null): string
{
    $days = $sla_days ?? approval_workflow_sla_days();

    return date('Y-m-d H:i:s', strtotime('+' . $days . ' days'));
}

function approval_workflow_sla_status(?string $due_date): string
{
    if ($due_date === null || trim($due_date) === '') {
        return APPROVAL_SLA_ON_TIME;
    }

    $due_ts = strtotime($due_date);
    if ($due_ts === false) {
        return APPROVAL_SLA_ON_TIME;
    }

    $now = time();
    if ($now > $due_ts) {
        return APPROVAL_SLA_OVERDUE;
    }

    $due_soon_cutoff = $now + (approval_workflow_due_soon_hours() * 3600);
    if ($due_ts <= $due_soon_cutoff) {
        return APPROVAL_SLA_DUE_SOON;
    }

    return APPROVAL_SLA_ON_TIME;
}

function approval_workflow_log(
    $db,
    int $internal_risk_id,
    string $action,
    int $user_id,
    ?string $comment = null,
    ?int $instance_id = null,
    ?int $step_id = null
): void {
    if (!approval_workflow_engine_ready()) {
        return;
    }

    $now = date('Y-m-d H:i:s');
    $stmt = $db->prepare(
        'INSERT INTO approval_logs
            (risk_id, approval_instance_id, approval_step_id, action, user_id, comment, created_at)
         VALUES
            (:risk_id, :instance_id, :step_id, :action, :user_id, :comment, :created_at)'
    );
    $stmt->bindParam(':risk_id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->bindValue(':instance_id', $instance_id, $instance_id === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
    $stmt->bindValue(':step_id', $step_id, $step_id === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
    $stmt->bindParam(':action', $action, PDO::PARAM_STR);
    $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
    $stmt->bindParam(':comment', $comment, PDO::PARAM_STR);
    $stmt->bindParam(':created_at', $now, PDO::PARAM_STR);
    $stmt->execute();
}

function approval_workflow_next_version($db, int $internal_risk_id): int
{
    $stmt = $db->prepare('SELECT COALESCE(MAX(version), 0) + 1 FROM approval_instances WHERE risk_id = :risk_id');
    $stmt->bindParam(':risk_id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();

    return max(1, (int)$stmt->fetchColumn());
}

/**
 * Create a new approval cycle for a risk.
 *
 * @return array{success:bool,instance_id?:int,version?:int,message?:string}
 */
function create_approval_instance($db, int $internal_risk_id, int $actor_user_id = 0): array
{
    return approval_workflow_create_instance($db, $internal_risk_id, $actor_user_id);
}

function approval_workflow_create_instance($db, int $internal_risk_id, int $actor_user_id = 0): array
{
    if (!approval_workflow_engine_ready() || $internal_risk_id <= 0) {
        return ['success' => false, 'message' => 'Workflow engine not available'];
    }

    $version = approval_workflow_next_version($db, $internal_risk_id);
    $now = date('Y-m-d H:i:s');
    $pending = APPROVAL_WORKFLOW_STATUS_PENDING;
    $risk_pending = approval_workflow_risk_column_status($pending);

    $stmt = $db->prepare(
        'INSERT INTO approval_instances (risk_id, version, status, created_at)
         VALUES (:risk_id, :version, :status, :created_at)'
    );
    $stmt->bindParam(':risk_id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->bindParam(':version', $version, PDO::PARAM_INT);
    $stmt->bindParam(':status', $pending, PDO::PARAM_STR);
    $stmt->bindParam(':created_at', $now, PDO::PARAM_STR);
    $stmt->execute();

    $instance_id = (int)$db->lastInsertId();

    $stmt = $db->prepare(
        'UPDATE risks SET approval_status = :approval_status, approval_required = 1, approval_level = 1
         WHERE id = :id'
    );
    $stmt->bindParam(':approval_status', $risk_pending, PDO::PARAM_STR);
    $stmt->bindParam(':id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();

    approval_workflow_sync_steps_from_chain($db, $instance_id, $internal_risk_id);

    approval_workflow_log(
        $db,
        $internal_risk_id,
        $version > 1 ? APPROVAL_LOG_REOPENED : APPROVAL_LOG_SUBMITTED,
        $actor_user_id > 0 ? $actor_user_id : 1,
        null,
        $instance_id
    );

    if (function_exists('sync_lifecycle_from_approval_and_status')) {
        sync_lifecycle_from_approval_and_status($db, $internal_risk_id);
    }

    return ['success' => true, 'instance_id' => $instance_id, 'version' => $version];
}

/** @alias create_approval_instance */
function createApprovalInstance($db, int $internal_risk_id, int $actor_user_id = 0): array
{
    return approval_workflow_create_instance($db, $internal_risk_id, $actor_user_id);
}

/**
 * Build approval_steps from legacy risk_approvals chain (pending level only).
 */
function approval_workflow_sync_steps_from_chain($db, int $instance_id, int $internal_risk_id): void
{
    if ($instance_id <= 0 || $internal_risk_id <= 0) {
        return;
    }

    $display_id = risk_get_display_id((int) $internal_risk_id);
    if (function_exists('build_approval_chain') && function_exists('risk_approval_chain_exists')
        && !risk_approval_chain_exists($internal_risk_id)) {
        build_approval_chain($display_id, true, $db);
    }

    $level = 1;
    if (function_exists('risk_approval_get_row')) {
        $row = risk_approval_get_row($db, $internal_risk_id);
        $level = max(1, (int)($row['approval_level'] ?? 1));
    }

    $now = date('Y-m-d H:i:s');
    $due = approval_workflow_compute_due_date();
    $pending = APPROVAL_WORKFLOW_STATUS_PENDING;

    if (function_exists('risk_approvals_table_ready') && risk_approvals_table_ready()) {
        $ra_pending = defined('RISK_APPROVAL_CHAIN_STATUS_PENDING')
            ? RISK_APPROVAL_CHAIN_STATUS_PENDING
            : 'pending';
        $stmt = $db->prepare(
            "SELECT DISTINCT approver_id, level FROM risk_approvals
             WHERE risk_id = :risk_id AND level = :level AND status = :status"
        );
        $stmt->bindParam(':risk_id', $internal_risk_id, PDO::PARAM_INT);
        $stmt->bindParam(':level', $level, PDO::PARAM_INT);
        $stmt->bindParam(':status', $ra_pending, PDO::PARAM_STR);
        $stmt->execute();
        $approvers = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $insert = $db->prepare(
            'INSERT INTO approval_steps
                (approval_instance_id, approver_user_id, step_order, status, due_date, escalation_level, created_at)
             VALUES
                (:instance_id, :approver_id, :step_order, :status, :due_date, 0, :created_at)'
        );

        foreach ($approvers as $approver_row) {
            $approver_id = (int)($approver_row['approver_id'] ?? 0);
            if ($approver_id <= 0) {
                continue;
            }
            $insert->bindParam(':instance_id', $instance_id, PDO::PARAM_INT);
            $insert->bindParam(':approver_id', $approver_id, PDO::PARAM_INT);
            $insert->bindParam(':step_order', $level, PDO::PARAM_INT);
            $insert->bindParam(':status', $pending, PDO::PARAM_STR);
            $insert->bindParam(':due_date', $due, PDO::PARAM_STR);
            $insert->bindParam(':created_at', $now, PDO::PARAM_STR);
            $insert->execute();
        }

        if (!empty($approvers)) {
            return;
        }
    }

  // Fallback: team leader for primary team
    $row = function_exists('risk_approval_get_row') ? risk_approval_get_row($db, $internal_risk_id) : null;
    $team_id = $row ? (int)($row['team_id'] ?? 0) : 0;
    if ($team_id > 0 && function_exists('approval_rule_fetch_team_leader_user_ids')) {
        $risk_team_role_id = function_exists('approval_business_role_id_by_name')
            ? approval_business_role_id_by_name('RISK_TEAM')
            : 0;
        $leaders = approval_rule_fetch_team_leader_user_ids($risk_team_role_id, $team_id);
        foreach ($leaders as $leader_id) {
            $insert = $db->prepare(
                'INSERT INTO approval_steps
                    (approval_instance_id, approver_user_id, step_order, status, due_date, escalation_level, created_at)
                 VALUES
                    (:instance_id, :approver_id, :step_order, :status, :due_date, 0, :created_at)'
            );
            $insert->bindParam(':instance_id', $instance_id, PDO::PARAM_INT);
            $insert->bindParam(':approver_id', $leader_id, PDO::PARAM_INT);
            $insert->bindParam(':step_order', $level, PDO::PARAM_INT);
            $insert->bindParam(':status', $pending, PDO::PARAM_STR);
            $insert->bindParam(':due_date', $due, PDO::PARAM_STR);
            $insert->bindParam(':created_at', $now, PDO::PARAM_STR);
            $insert->execute();
        }
    }
}

function approval_workflow_get_active_instance($db, int $internal_risk_id): ?array
{
    if (!approval_workflow_engine_ready() || $internal_risk_id <= 0) {
        return null;
    }

    $pending = APPROVAL_WORKFLOW_STATUS_PENDING;
    $stmt = $db->prepare(
        "SELECT * FROM approval_instances
         WHERE risk_id = :risk_id AND status = :status
         ORDER BY version DESC LIMIT 1"
    );
    $stmt->bindParam(':risk_id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->bindParam(':status', $pending, PDO::PARAM_STR);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row ?: null;
}

/**
 * When one approver satisfies a level, waive remaining peer steps (mirrors risk_approvals chain).
 */
function approval_workflow_waive_peer_steps(
    $db,
    int $instance_id,
    int $step_order,
    int $acting_user_id,
    ?string $comment = null
): void {
    if ($instance_id <= 0 || $step_order <= 0) {
        return;
    }

    $pending = APPROVAL_WORKFLOW_STATUS_PENDING;
    $waived = APPROVAL_WORKFLOW_STATUS_SKIPPED;
    $now = date('Y-m-d H:i:s');
    $waive_comment = $comment ?: 'Level satisfied by another approver';

    $stmt = $db->prepare(
        "UPDATE approval_steps
         SET status = :waived, approved_at = :approved_at, comments = :comments
         WHERE approval_instance_id = :instance_id
           AND step_order = :step_order
           AND status = :pending
           AND approver_user_id != :acting_user_id"
    );
    $stmt->bindParam(':waived', $waived, PDO::PARAM_STR);
    $stmt->bindParam(':approved_at', $now, PDO::PARAM_STR);
    $stmt->bindParam(':comments', $waive_comment, PDO::PARAM_STR);
    $stmt->bindParam(':instance_id', $instance_id, PDO::PARAM_INT);
    $stmt->bindParam(':step_order', $step_order, PDO::PARAM_INT);
    $stmt->bindParam(':pending', $pending, PDO::PARAM_STR);
    $stmt->bindParam(':acting_user_id', $acting_user_id, PDO::PARAM_INT);
    $stmt->execute();
}

/**
 * Align workflow instance with legacy chain when chain level is already satisfied.
 */
function approval_workflow_reconcile_instance_with_chain($db, int $internal_risk_id): void
{
    if (!approval_workflow_engine_ready() || $internal_risk_id <= 0) {
        return;
    }

    $instance = approval_workflow_get_active_instance($db, $internal_risk_id);
    if (!$instance) {
        return;
    }

    if (!function_exists('risk_approvals_table_ready') || !risk_approvals_table_ready()) {
        return;
    }

    $instance_id = (int)$instance['id'];
    $row = risk_approval_get_row($db, $internal_risk_id);
    $level = max(1, (int)($row['approval_level'] ?? 1));
    $ra_pending = defined('RISK_APPROVAL_CHAIN_STATUS_PENDING')
        ? RISK_APPROVAL_CHAIN_STATUS_PENDING
        : 'pending';

    $stmt = $db->prepare(
        "SELECT COUNT(*) FROM risk_approvals
         WHERE risk_id = :risk_id AND level = :level AND status = :pending"
    );
    $stmt->bindParam(':risk_id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->bindParam(':level', $level, PDO::PARAM_INT);
    $stmt->bindParam(':pending', $ra_pending, PDO::PARAM_STR);
    $stmt->execute();
    $chain_pending_at_level = (int)$stmt->fetchColumn();

    if ($chain_pending_at_level > 0) {
        return;
    }

    $stmt = $db->prepare(
        "SELECT COUNT(*) FROM risk_approvals
         WHERE risk_id = :risk_id AND level = :level AND status IN ('approved', 'APPROVED')"
    );
    $stmt->bindParam(':risk_id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->bindParam(':level', $level, PDO::PARAM_INT);
    $stmt->execute();
    $chain_approved_at_level = (int)$stmt->fetchColumn();

    if ($chain_approved_at_level <= 0) {
        return;
    }

    approval_workflow_waive_peer_steps($db, $instance_id, $level, 0);

    $pending = APPROVAL_WORKFLOW_STATUS_PENDING;
    $stmt = $db->prepare(
        "SELECT COUNT(*) FROM approval_steps
         WHERE approval_instance_id = :instance_id AND status = :pending"
    );
    $stmt->bindParam(':instance_id', $instance_id, PDO::PARAM_INT);
    $stmt->bindParam(':pending', $pending, PDO::PARAM_STR);
    $stmt->execute();
    $remaining = (int)$stmt->fetchColumn();

    if ($remaining > 0) {
        return;
    }

    $approved = APPROVAL_WORKFLOW_STATUS_APPROVED;
    $now = date('Y-m-d H:i:s');

    $stmt = $db->prepare(
        'UPDATE approval_instances SET status = :status, completed_at = :completed_at WHERE id = :id'
    );
    $stmt->bindParam(':status', $approved, PDO::PARAM_STR);
    $stmt->bindParam(':completed_at', $now, PDO::PARAM_STR);
    $stmt->bindParam(':id', $instance_id, PDO::PARAM_INT);
    $stmt->execute();

    $max_level = function_exists('risk_approval_chain_max_level')
        ? risk_approval_chain_max_level($internal_risk_id)
        : $level;

    if ($level >= $max_level) {
        $risk_approved = approval_workflow_risk_column_status($approved);
        $stmt = $db->prepare(
            'UPDATE risks SET approval_status = :status, last_approval_at = :last_approval_at WHERE id = :id'
        );
        $stmt->bindParam(':status', $risk_approved, PDO::PARAM_STR);
        $stmt->bindParam(':last_approval_at', $now, PDO::PARAM_STR);
        $stmt->bindParam(':id', $internal_risk_id, PDO::PARAM_INT);
        $stmt->execute();
    }
}

function approval_workflow_user_has_pending_step(int $user_id, int $internal_risk_id): bool
{
    if (!approval_workflow_engine_ready() || $user_id <= 0 || $internal_risk_id <= 0) {
        return false;
    }

    $db = db_open();
    $instance = approval_workflow_get_active_instance($db, $internal_risk_id);
    if (!$instance) {
        db_close($db);
        return false;
    }

    $pending = APPROVAL_WORKFLOW_STATUS_PENDING;
    $instance_id = (int)$instance['id'];
    $stmt = $db->prepare(
        "SELECT COUNT(*) FROM approval_steps
         WHERE approval_instance_id = :instance_id
           AND approver_user_id = :user_id
           AND status = :status"
    );
    $stmt->bindParam(':instance_id', $instance_id, PDO::PARAM_INT);
    $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
    $stmt->bindParam(':status', $pending, PDO::PARAM_STR);
    $stmt->execute();
    $count = (int)$stmt->fetchColumn();
    db_close($db);

    return $count > 0;
}

function approval_workflow_user_can_approve(int $user_id, int $internal_risk_id): bool
{
    return approval_workflow_user_has_pending_step($user_id, $internal_risk_id);
}

/**
 * Start workflow on new / resubmitted risk (called after risk insert).
 */
function approval_workflow_start_on_risk_created($db, int $internal_risk_id, int $actor_user_id = 0): array
{
    if (!approval_workflow_engine_ready()) {
        return ['success' => false, 'message' => 'Workflow not enabled'];
    }

    return approval_workflow_create_instance($db, $internal_risk_id, $actor_user_id);
}

/**
 * Approve current pending step(s) for user; completes instance when all steps done.
 */
function approval_workflow_approve_step(
    $db,
    int $internal_risk_id,
    int $user_id,
    ?string $comment = null
): array {
    if (!approval_workflow_engine_ready()) {
        return ['success' => false, 'message' => 'Workflow not enabled'];
    }

    $instance = approval_workflow_get_active_instance($db, $internal_risk_id);
    if (!$instance) {
        return ['success' => false, 'message' => 'No active approval instance'];
    }

    $instance_id = (int)$instance['id'];
    $pending = APPROVAL_WORKFLOW_STATUS_PENDING;
    $approved = APPROVAL_WORKFLOW_STATUS_APPROVED;
    $now = date('Y-m-d H:i:s');

    $stmt = $db->prepare(
        "SELECT id FROM approval_steps
         WHERE approval_instance_id = :instance_id
           AND approver_user_id = :user_id
           AND status = :status"
    );
    $stmt->bindParam(':instance_id', $instance_id, PDO::PARAM_INT);
    $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
    $stmt->bindParam(':status', $pending, PDO::PARAM_STR);
    $stmt->execute();
    $step_ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);

    if (empty($step_ids)) {
        return ['success' => false, 'message' => 'No pending approval step for this user'];
    }

    $update = $db->prepare(
        'UPDATE approval_steps SET status = :status, approved_at = :approved_at, comments = :comments WHERE id = :id'
    );
    foreach ($step_ids as $step_id) {
        $update->bindParam(':status', $approved, PDO::PARAM_STR);
        $update->bindParam(':approved_at', $now, PDO::PARAM_STR);
        $update->bindParam(':comments', $comment, PDO::PARAM_STR);
        $update->bindParam(':id', $step_id, PDO::PARAM_INT);
        $update->execute();
        approval_workflow_log($db, $internal_risk_id, APPROVAL_LOG_APPROVED, $user_id, $comment, $instance_id, $step_id);
    }

    $risk_row = function_exists('risk_approval_get_row') ? risk_approval_get_row($db, $internal_risk_id) : null;
    $step_order = max(1, (int)($risk_row['approval_level'] ?? 1));
    approval_workflow_waive_peer_steps($db, $instance_id, $step_order, $user_id, $comment);

    $stmt = $db->prepare(
        "SELECT COUNT(*) FROM approval_steps
         WHERE approval_instance_id = :instance_id AND status = :status"
    );
    $stmt->bindParam(':instance_id', $instance_id, PDO::PARAM_INT);
    $stmt->bindParam(':status', $pending, PDO::PARAM_STR);
    $stmt->execute();
    $remaining = (int)$stmt->fetchColumn();

    if ($remaining > 0) {
        return ['success' => true, 'approval_status' => RISK_APPROVAL_STATUS_PENDING, 'instance_pending' => true];
    }

    $stmt = $db->prepare(
        'UPDATE approval_instances SET status = :status, completed_at = :completed_at WHERE id = :id'
    );
    $stmt->bindParam(':status', $approved, PDO::PARAM_STR);
    $stmt->bindParam(':completed_at', $now, PDO::PARAM_STR);
    $stmt->bindParam(':id', $instance_id, PDO::PARAM_INT);
    $stmt->execute();

    $risk_approved = approval_workflow_risk_column_status($approved);
    $stmt = $db->prepare(
        'UPDATE risks SET approval_status = :status, last_approval_at = :last_approval_at WHERE id = :id'
    );
    $stmt->bindParam(':status', $risk_approved, PDO::PARAM_STR);
    $stmt->bindParam(':last_approval_at', $now, PDO::PARAM_STR);
    $stmt->bindParam(':id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();

    return ['success' => true, 'approval_status' => RISK_APPROVAL_STATUS_APPROVED, 'instance_pending' => false];
}

/** @alias approval_workflow_approve_step */
function approveRisk($db, int $internal_risk_id, int $user_id, ?string $comment = null): array
{
    return approval_workflow_approve_step($db, $internal_risk_id, $user_id, $comment);
}

function approval_workflow_reject_step(
    $db,
    int $internal_risk_id,
    int $user_id,
    ?string $comment = null
): array {
    if (!approval_workflow_engine_ready()) {
        return ['success' => false, 'message' => 'Workflow not enabled'];
    }

    $instance = approval_workflow_get_active_instance($db, $internal_risk_id);
    if (!$instance) {
        return ['success' => false, 'message' => 'No active approval instance'];
    }

    $instance_id = (int)$instance['id'];
    $pending = APPROVAL_WORKFLOW_STATUS_PENDING;
    $rejected = APPROVAL_WORKFLOW_STATUS_REJECTED;
    $now = date('Y-m-d H:i:s');

    $stmt = $db->prepare(
        'UPDATE approval_steps SET status = :status, approved_at = :approved_at, comments = :comments
         WHERE approval_instance_id = :instance_id AND status = :pending'
    );
    $stmt->bindParam(':status', $rejected, PDO::PARAM_STR);
    $stmt->bindParam(':approved_at', $now, PDO::PARAM_STR);
    $stmt->bindParam(':comments', $comment, PDO::PARAM_STR);
    $stmt->bindParam(':instance_id', $instance_id, PDO::PARAM_INT);
    $stmt->bindParam(':pending', $pending, PDO::PARAM_STR);
    $stmt->execute();

    $stmt = $db->prepare(
        'UPDATE approval_instances SET status = :status, completed_at = :completed_at WHERE id = :id'
    );
    $stmt->bindParam(':status', $rejected, PDO::PARAM_STR);
    $stmt->bindParam(':completed_at', $now, PDO::PARAM_STR);
    $stmt->bindParam(':id', $instance_id, PDO::PARAM_INT);
    $stmt->execute();

    $risk_rejected = approval_workflow_risk_column_status($rejected);
    $stmt = $db->prepare('UPDATE risks SET approval_status = :status WHERE id = :id');
    $stmt->bindParam(':status', $risk_rejected, PDO::PARAM_STR);
    $stmt->bindParam(':id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();

    approval_workflow_log($db, $internal_risk_id, APPROVAL_LOG_REJECTED, $user_id, $comment, $instance_id);

    return ['success' => true, 'approval_status' => RISK_APPROVAL_STATUS_REJECTED];
}

/** @alias approval_workflow_reject_step */
function rejectRisk($db, int $internal_risk_id, int $user_id, ?string $comment = null): array
{
    return approval_workflow_reject_step($db, $internal_risk_id, $user_id, $comment);
}

/**
 * Re-open approval when key risk fields change after approval.
 */
function trigger_re_approval(int $internal_risk_id, array $changed_fields, int $actor_user_id): array
{
    return approval_workflow_trigger_re_approval($internal_risk_id, $changed_fields, $actor_user_id);
}

/** @alias trigger_re_approval */
function triggerReApproval(int $internal_risk_id, array $changed_fields, int $actor_user_id): array
{
    return approval_workflow_trigger_re_approval($internal_risk_id, $changed_fields, $actor_user_id);
}

function approval_workflow_trigger_re_approval(int $internal_risk_id, array $changed_fields, int $actor_user_id): array
{
    if (!approval_workflow_engine_ready() || $internal_risk_id <= 0) {
        return ['success' => false, 'message' => 'Workflow not enabled'];
    }

    $db = db_open();
    $row = risk_approval_get_row($db, $internal_risk_id);
    if (!$row || !risk_approval_is_approved($row['approval_status'] ?? null)) {
        db_close($db);
        return ['success' => false, 'message' => 'Risk is not in approved state'];
    }

    if ((int)($row['approval_required'] ?? 1) === 0) {
        db_close($db);
        return ['success' => false, 'message' => 'Approval not required for this risk'];
    }

    $trigger = false;
    foreach (array_keys($changed_fields) as $field_key) {
        if (in_array($field_key, APPROVAL_REAPPROVAL_FIELD_KEYS, true)) {
            $trigger = true;
            break;
        }
    }

    if (!$trigger) {
        db_close($db);
        return ['success' => false, 'message' => 'No re-approval trigger fields changed'];
    }

    $display_id = risk_get_display_id((int) $internal_risk_id);
    if (function_exists('build_approval_chain')) {
        build_approval_chain($display_id, true, $db);
    }

    $result = approval_workflow_create_instance($db, $internal_risk_id, $actor_user_id);
    db_close($db);

    return $result;
}

function approval_workflow_resolve_escalation_target(int $current_approver_id, int $internal_risk_id): int
{
    require_once realpath(__DIR__ . '/org_structure.php');

    $manager_id = getManager($current_approver_id);
    if ($manager_id > 0 && $manager_id !== $current_approver_id) {
        return $manager_id;
    }

    require_once realpath(__DIR__ . '/permissions.php');
    require_once realpath(__DIR__ . '/rbac_unified.php');

    $db = db_open();
    $row = risk_approval_get_row($db, $internal_risk_id);
    db_close($db);

    if ($row && function_exists('get_center_id_for_team')) {
        $center_id = (int)($row['center_id'] ?? 0);
        if ($center_id <= 0 && !empty($row['team_id'])) {
            $center_id = (int)get_center_id_for_team((int)$row['team_id']);
        }

        if ($center_id > 0) {
            $db = db_open();
            $stmt = $db->prepare(
                "SELECT DISTINCT rs.user_id FROM role_scopes rs
                 INNER JOIN roles r ON r.id = rs.role_id
                 WHERE rs.scope_type = 'CENTER' AND rs.center_id = :center_id
                   AND r.slug IN ('CENTER_DIRECTOR', 'RISK_MANAGER')
                   AND rs.user_id IS NOT NULL AND rs.user_id > 0
                   AND rs.user_id <> :current_approver
                 ORDER BY FIELD(r.slug, 'CENTER_DIRECTOR', 'RISK_MANAGER')
                 LIMIT 1"
            );
            $stmt->bindParam(':center_id', $center_id, PDO::PARAM_INT);
            $stmt->bindParam(':current_approver', $current_approver_id, PDO::PARAM_INT);
            $stmt->execute();
            $target = (int)($stmt->fetchColumn() ?: 0);
            db_close($db);
            if ($target > 0) {
                return $target;
            }
        }
    }

    if (function_exists('field_exists_in_table') && field_exists_in_table('team_leader_user_id', 'team')) {
        $team_id = (int)($row['team_id'] ?? 0);
        if ($team_id > 0) {
            $db = db_open();
            $stmt = $db->prepare('SELECT team_leader_user_id FROM team WHERE value = :team_id LIMIT 1');
            $stmt->bindParam(':team_id', $team_id, PDO::PARAM_INT);
            $stmt->execute();
            $leader_id = (int)($stmt->fetchColumn() ?: 0);
            db_close($db);
            if ($leader_id > 0 && $leader_id !== $current_approver_id) {
                return $leader_id;
            }
        }
    }

    if (function_exists('rbac_unified_is_system_admin')) {
        $db = db_open();
        $stmt = $db->query(
            "SELECT u.value FROM user u
             INNER JOIN role_scopes rs ON rs.user_id = u.value
             INNER JOIN roles r ON r.id = rs.role_id
             WHERE u.enabled = 1 AND r.slug IN ('SYSTEM_ADMIN', 'GLOBAL_ADMIN')
             LIMIT 1"
        );
        $admin_id = (int)($stmt->fetchColumn() ?: 0);
        db_close($db);
        if ($admin_id > 0) {
            return $admin_id;
        }
    }

    return 0;
}

function approval_workflow_escalate_step($db, int $step_id): array
{
    if (!approval_workflow_engine_ready() || $step_id <= 0) {
        return ['success' => false, 'message' => 'Workflow not enabled'];
    }

    $stmt = $db->prepare(
        'SELECT s.*, i.risk_id FROM approval_steps s
         INNER JOIN approval_instances i ON i.id = s.approval_instance_id
         WHERE s.id = :id'
    );
    $stmt->bindParam(':id', $step_id, PDO::PARAM_INT);
    $stmt->execute();
    $step = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$step || ($step['status'] ?? '') !== APPROVAL_WORKFLOW_STATUS_PENDING) {
        return ['success' => false, 'message' => 'Step not pending'];
    }

    $internal_risk_id = (int)$step['risk_id'];
    $current_approver = (int)$step['approver_user_id'];
    $target = approval_workflow_resolve_escalation_target($current_approver, $internal_risk_id);
    if ($target <= 0) {
        return ['success' => false, 'message' => 'No escalation target found'];
    }

    $now = date('Y-m-d H:i:s');
    $escalated = APPROVAL_WORKFLOW_STATUS_ESCALATED;
    $pending = APPROVAL_WORKFLOW_STATUS_PENDING;
    $due = approval_workflow_compute_due_date();
    $new_level = (int)($step['escalation_level'] ?? 0) + 1;
    $instance_id = (int)$step['approval_instance_id'];

    $stmt = $db->prepare(
        'UPDATE approval_steps SET status = :status, escalated_to = :escalated_to WHERE id = :id'
    );
    $stmt->bindParam(':status', $escalated, PDO::PARAM_STR);
    $stmt->bindParam(':escalated_to', $target, PDO::PARAM_INT);
    $stmt->bindParam(':id', $step_id, PDO::PARAM_INT);
    $stmt->execute();

    $step_order = (int)($step['step_order'] ?? 1);
    $insert = $db->prepare(
        'INSERT INTO approval_steps
            (approval_instance_id, approver_user_id, step_order, status, due_date, escalation_level, created_at)
         VALUES
            (:instance_id, :approver_id, :step_order, :status, :due_date, :escalation_level, :created_at)'
    );
    $insert->bindParam(':instance_id', $instance_id, PDO::PARAM_INT);
    $insert->bindParam(':approver_id', $target, PDO::PARAM_INT);
    $insert->bindParam(':step_order', $step_order, PDO::PARAM_INT);
    $insert->bindParam(':status', $pending, PDO::PARAM_STR);
    $insert->bindParam(':due_date', $due, PDO::PARAM_STR);
    $insert->bindParam(':escalation_level', $new_level, PDO::PARAM_INT);
    $insert->bindParam(':created_at', $now, PDO::PARAM_STR);
    $insert->execute();

    $new_step_id = (int)$db->lastInsertId();

    $risk_escalated = approval_workflow_risk_column_status(RISK_APPROVAL_STATUS_ESCALATED);
    $stmt = $db->prepare('UPDATE risks SET approval_status = :status WHERE id = :id');
    $stmt->bindParam(':status', $risk_escalated, PDO::PARAM_STR);
    $stmt->bindParam(':id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();

    approval_workflow_log(
        $db,
        $internal_risk_id,
        APPROVAL_LOG_ESCALATED,
        $current_approver,
        'Escalated to user ' . $target,
        $instance_id,
        $new_step_id
    );

    return ['success' => true, 'escalated_to' => $target, 'step_id' => $new_step_id];
}

/** @alias approval_workflow_escalate_step */
function escalateApproval($db, int $step_id): array
{
    return approval_workflow_escalate_step($db, $step_id);
}

/**
 * SLA breach scan — run from cron.
 *
 * @return array{breached:int,escalated:int}
 */
function check_sla($db = null): array
{
    return approval_workflow_check_sla($db);
}

function approval_workflow_check_sla($db = null): array
{
    if (!approval_workflow_engine_ready()) {
        return ['breached' => 0, 'escalated' => 0];
    }

    $owns_db = ($db === null);
    if ($owns_db) {
        $db = db_open();
    }

    $now = date('Y-m-d H:i:s');
    $pending = APPROVAL_WORKFLOW_STATUS_PENDING;

    $stmt = $db->prepare(
        "SELECT id FROM approval_steps
         WHERE status = :status AND due_date IS NOT NULL AND due_date < :now"
    );
    $stmt->bindParam(':status', $pending, PDO::PARAM_STR);
    $stmt->bindParam(':now', $now, PDO::PARAM_STR);
    $stmt->execute();
    $step_ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);

    $escalated = 0;
    foreach ($step_ids as $step_id) {
        $result = approval_workflow_escalate_step($db, $step_id);
        if (!empty($result['success'])) {
            $escalated++;
        }
    }

    if ($owns_db) {
        db_close($db);
    }

    return ['breached' => count($step_ids), 'escalated' => $escalated];
}

/**
 * Pending queue rows for a user (workflow-native query).
 */
function approval_workflow_pending_rows_for_user(int $user_id): array
{
    if (!approval_workflow_engine_ready() || $user_id <= 0) {
        return [];
    }

    $pending = APPROVAL_WORKFLOW_STATUS_PENDING;
    $db = db_open();
    $stmt = $db->prepare(
        "SELECT r.id, r.subject, r.owner, r.status, r.team_id, r.approval_status, r.approval_level,
                r.lifecycle_stage, r.risk_code,
                s.id AS approval_step_id, s.due_date, s.escalation_level, s.step_order,
                i.version AS approval_version,
                u.name AS owner_name
         FROM approval_steps s
         INNER JOIN approval_instances i ON i.id = s.approval_instance_id AND i.status = :instance_status
         INNER JOIN risks r ON r.id = i.risk_id
         LEFT JOIN user u ON u.value = r.owner
         WHERE s.approver_user_id = :user_id AND s.status = :step_status
         ORDER BY s.due_date ASC, r.id DESC"
    );
    $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
    $stmt->bindParam(':step_status', $pending, PDO::PARAM_STR);
    $stmt->bindParam(':instance_status', $pending, PDO::PARAM_STR);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    db_close($db);

    foreach ($rows as &$row) {
        $row['sla_status'] = approval_workflow_sla_status($row['due_date'] ?? null);
        $row['display_risk_id'] = (int)risk_get_display_id((int) $row['id']);
        $row['user_can_approve'] = true;
    }
    unset($row);

    return $rows;
}

function approval_workflow_pending_count_for_user(int $user_id): int
{
    $rows = approval_workflow_pending_rows_for_user($user_id);
    if (!function_exists('risk_approval_row_awaiting_approval')) {
        return count($rows);
    }

    $count = 0;
    $seen = [];
    foreach ($rows as $row) {
        $internal_id = (int)($row['id'] ?? 0);
        if ($internal_id <= 0 || isset($seen[$internal_id])) {
            continue;
        }
        if (!risk_approval_row_awaiting_approval($row)) {
            continue;
        }
        $seen[$internal_id] = true;
        $count++;
    }

    return $count;
}

/**
 * Enrich dashboard row with workflow SLA fields when available.
 */
function approval_workflow_enrich_dashboard_row(array $row, int $user_id): array
{
    if (!approval_workflow_engine_ready() || $user_id <= 0) {
        return $row;
    }

    $internal_id = (int)($row['id'] ?? 0);
    if ($internal_id <= 0) {
        return $row;
    }

    static $cache = [];
    $cache_key = $internal_id . ':' . $user_id;
    if (array_key_exists($cache_key, $cache)) {
        foreach ($cache[$cache_key] as $field => $value) {
            $row[$field] = $value;
        }

        return $row;
    }

    $fields = [];
    $db = db_open();
    $instance = approval_workflow_get_active_instance($db, $internal_id);
    if (!$instance) {
        db_close($db);
        $cache[$cache_key] = $fields;

        return $row;
    }

    $pending = APPROVAL_WORKFLOW_STATUS_PENDING;
    $instance_id = (int)$instance['id'];
    $stmt = $db->prepare(
        "SELECT id, due_date, escalation_level, step_order FROM approval_steps
         WHERE approval_instance_id = :instance_id AND approver_user_id = :user_id AND status = :status
         ORDER BY id ASC LIMIT 1"
    );
    $stmt->bindParam(':instance_id', $instance_id, PDO::PARAM_INT);
    $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
    $stmt->bindParam(':status', $pending, PDO::PARAM_STR);
    $stmt->execute();
    $step = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    if ($step) {
        $row['approval_step_id'] = (int)$step['id'];
        $row['due_date'] = $step['due_date'] ?? null;
        $row['escalation_level'] = (int)($step['escalation_level'] ?? 0);
        $row['approval_version'] = (int)($instance['version'] ?? 1);
        $row['sla_status'] = approval_workflow_sla_status($row['due_date']);

        $fields = [
            'approval_step_id' => $row['approval_step_id'],
            'due_date' => $row['due_date'],
            'escalation_level' => $row['escalation_level'],
            'approval_version' => $row['approval_version'],
            'sla_status' => $row['sla_status'],
        ];
    }
    $cache[$cache_key] = $fields;

    return $row;
}

function approval_workflow_backfill_from_legacy($db): void
{
    if (!approval_workflow_engine_ready()) {
        return;
    }

    $pending_sql = risk_approval_pending_sql_condition('r');
    $stmt = $db->query(
        "SELECT r.id FROM risks r
         WHERE ({$pending_sql})
           AND NOT EXISTS (
               SELECT 1 FROM approval_instances ai
               WHERE ai.risk_id = r.id AND ai.status = 'PENDING'
           )"
    );
    $risk_ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);

    foreach ($risk_ids as $internal_risk_id) {
        approval_workflow_create_instance($db, $internal_risk_id, 1);
    }
}
