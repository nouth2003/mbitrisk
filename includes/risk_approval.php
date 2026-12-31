<?php


require_once(realpath(__DIR__ . '/risk_id_helper.php'));
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Risk approval workflow — sole module for approval logic (decoupled from status).
 */

require_once realpath(__DIR__ . '/risk_lifecycle.php');
require_once realpath(__DIR__ . '/approval_rule_engine.php');
require_once realpath(__DIR__ . '/risk_approval_status.php');
require_once realpath(__DIR__ . '/risk_versions.php');
require_once realpath(__DIR__ . '/notifications.php');

/** Legacy alias — use RISK_APPROVAL_STATUS_PENDING_APPROVAL */
if (!defined('RISK_APPROVAL_STATUS_PENDING')) {
    define('RISK_APPROVAL_STATUS_PENDING', RISK_APPROVAL_STATUS_PENDING_APPROVAL);
}
/** @deprecated Escalated risks are stored as PENDING_APPROVAL */
if (!defined('RISK_APPROVAL_STATUS_ESCALATED')) {
    define('RISK_APPROVAL_STATUS_ESCALATED', RISK_APPROVAL_STATUS_PENDING_APPROVAL);
}

/**
 * Canonical approval_status value for SQL/bind parameters.
 */
function risk_approval_normalize_status(?string $status): string
{
    return risk_normalize_approval_status($status);
}

function risk_approval_is_pending(?string $status): bool
{
    return risk_approval_normalize_status($status) === RISK_APPROVAL_STATUS_PENDING;
}

function risk_approval_is_approved(?string $status): bool
{
    return risk_approval_normalize_status($status) === RISK_APPROVAL_STATUS_APPROVED;
}

function risk_approval_is_rejected(?string $status): bool
{
    return risk_approval_normalize_status($status) === RISK_APPROVAL_STATUS_REJECTED;
}

function risk_approval_is_escalated(?string $status): bool
{
    $raw = strtoupper(trim((string) $status));
    return $raw === 'ESCALATED'
        || risk_approval_normalize_status($status) === RISK_APPROVAL_STATUS_PENDING_APPROVAL;
}

/**
 * SQL condition for reporting approval_status filter.
 */
function getApprovalCondition($filter, string $alias = ''): string
{
    return risk_approval_status_reporting_filter_condition((string) $filter, $alias !== '' ? $alias : 'r');
}

/**
 * @return string[]
 */
function reporting_approval_filter_values(): array
{
    return risk_approval_status_reporting_filter_values();
}

/**
 * Active approval filter from ?approval_status= GET (default APPROVED when omitted).
 */
function reporting_approval_filter_from_request(): string
{
    if (!isset($_GET['approval_status'])) {
        return RISK_APPROVAL_STATUS_APPROVED;
    }

    $raw = strtoupper(trim((string) $_GET['approval_status']));
    if ($raw === 'ALL') {
        return 'ALL';
    }

    $canonical = risk_normalize_approval_status($raw);

    return in_array($canonical, risk_approval_status_valid_values(), true)
        ? $canonical
        : RISK_APPROVAL_STATUS_APPROVED;
}

/**
 * AND (...) fragment for reporting queries.
 */
function reporting_approval_filter_sql(string $alias = 'a', ?string $approval = null): string
{
    if (!risk_approval_columns_ready()) {
        return '';
    }

    $approval = $approval ?? reporting_approval_filter_from_request();
    if ($approval === 'ALL') {
        return '';
    }

    $condition = getApprovalCondition($approval, $alias);

    return $condition === '1=1' ? '' : ' AND (' . $condition . ')';
}

function reporting_approval_filter_label(?string $approval = null): string
{
    global $lang;

    $approval = strtoupper(trim((string)($approval ?? reporting_approval_filter_from_request())));

    if ($approval === 'ALL') {
        return $lang['All'] ?? 'All';
    }

    return risk_approval_status_reporting_filter_label($approval);
}

function reporting_approval_filter_banner_text(?string $approval = null): string
{
    global $lang;

    $approval = $approval ?? reporting_approval_filter_from_request();

    if ($approval === RISK_APPROVAL_STATUS_APPROVED) {
        return $lang['ShowingApprovedRisksOnly'] ?? 'Showing: Approved risks only';
    }

    if ($approval === 'ALL') {
        return $lang['ShowingAllApprovalRisks'] ?? 'Showing: All risks';
    }

    $template = $lang['ShowingApprovalRisksOnly'] ?? 'Showing: %s risks only';

    return sprintf($template, reporting_approval_filter_label($approval));
}

function risk_approval_is_actionable(?string $status): bool
{
    return risk_approval_is_pending($status) || risk_approval_is_escalated($status);
}

/**
 * SQL fragment: risk row is awaiting approval (case-insensitive legacy values).
 */
function risk_approval_pending_sql_condition(string $alias = 'r'): string
{
    return risk_approval_status_sql_pending_condition($alias);
}

/**
 * Whether a risk row still needs an approval decision (PHP-side, mirrors pending SQL).
 */
function risk_approval_row_awaiting_approval(array $row): bool
{
    $canonical = risk_normalize_approval_status($row['approval_status'] ?? '');

    return $canonical === RISK_APPROVAL_STATUS_PENDING_APPROVAL;
}

/**
 * Primary team id from a risk row (supports get_risk_by_id `team` alias).
 */
function risk_approval_risk_primary_team_id(array $risk): int
{
    if (!empty($risk['team_id'])) {
        return (int)$risk['team_id'];
    }

    if (!empty($risk['team'])) {
        return (int)$risk['team'];
    }

    return 0;
}

/**
 * Normalize legacy New/Imported risks to PENDING and ensure an approval chain exists.
 */
function risk_approval_sync_legacy_pending_risk(int $internal_risk_id, $db = null): void
{
    if ($internal_risk_id <= 0 || !risk_approval_columns_ready()) {
        return;
    }

    $own_db = $db === null;
    if ($own_db) {
        $db = db_open();
    }

    $row = risk_approval_get_row($db, $internal_risk_id);
    if (!$row || !risk_approval_row_awaiting_approval($row)) {
        if ($own_db) {
            db_close($db);
        }
        return;
    }

    $level = max(1, (int)($row['approval_level'] ?? 0));
    if (!risk_approval_is_pending($row['approval_status'] ?? null)) {
        $pending = RISK_APPROVAL_STATUS_PENDING;
        $stmt = $db->prepare(
            'UPDATE risks SET approval_status = :approval_status, approval_level = :approval_level
             WHERE id = :id'
        );
        $stmt->bindParam(':approval_status', $pending, PDO::PARAM_STR);
        $stmt->bindParam(':approval_level', $level, PDO::PARAM_INT);
        $stmt->bindParam(':id', $internal_risk_id, PDO::PARAM_INT);
        $stmt->execute();
    }

    $display_id = function_exists('get_display_risk_id')
        ? (int)get_display_risk_id($internal_risk_id)
        : (risk_get_display_id((int) $internal_risk_id));
    if (function_exists('build_approval_chain') && function_exists('risk_approval_chain_exists')
        && !risk_approval_chain_exists($internal_risk_id)) {
        build_approval_chain($display_id, true, $db);
    }

    sync_lifecycle_from_approval_and_status($db, $internal_risk_id);

    if ($own_db) {
        db_close($db);
    }
}

/**
 * After management review is reset, return the risk to the approval queue when needed.
 */
function risk_approval_reset_after_management_unreview(
    $db,
    int $internal_risk_id,
    string $previous_status,
    string $new_status,
    int $actor_user_id = 0
): void {
    if ($internal_risk_id <= 0 || !risk_approval_columns_ready()) {
        return;
    }

    $row = risk_approval_get_row($db, $internal_risk_id);
    if (!$row) {
        return;
    }

    $was_mgmt_reviewed = strcasecmp($previous_status, 'Mgmt Reviewed') === 0;
    $returns_to_new = strcasecmp($new_status, 'New') === 0;
    $was_approved = risk_approval_is_approved($row['approval_status'] ?? null);

    if (!$was_approved && !($was_mgmt_reviewed && $returns_to_new)) {
        sync_lifecycle_from_approval_and_status($db, $internal_risk_id, $new_status);
        return;
    }

    if (function_exists('approval_rule_clear_chain')) {
        require_once realpath(__DIR__ . '/approval_rule_engine.php');
        approval_rule_clear_chain($db, $internal_risk_id);
    }

    $pending = RISK_APPROVAL_STATUS_PENDING;
    $stmt = $db->prepare(
        'UPDATE risks SET approval_status = :approval_status, approval_level = 1,
                approved_by = NULL, approved_at = NULL, approval_required = 1
         WHERE id = :id'
    );
    $stmt->bindParam(':approval_status', $pending, PDO::PARAM_STR);
    $stmt->bindParam(':id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();

    $display_id = function_exists('get_display_risk_id')
        ? (int)get_display_risk_id($internal_risk_id)
        : (risk_get_display_id((int) $internal_risk_id));

    if (function_exists('build_approval_chain')) {
        require_once realpath(__DIR__ . '/approval_rule_engine.php');
        build_approval_chain($display_id, true, $db);
    }

    require_once realpath(__DIR__ . '/approval_workflow_engine.php');
    if (approval_workflow_engine_ready()) {
        $rejected = APPROVAL_WORKFLOW_STATUS_REJECTED;
        $now = date('Y-m-d H:i:s');
        $pending_instance = APPROVAL_WORKFLOW_STATUS_PENDING;
        $stmt = $db->prepare(
            "UPDATE approval_instances SET status = :status, completed_at = :completed_at
             WHERE risk_id = :risk_id AND status = :pending"
        );
        $stmt->bindParam(':status', $rejected, PDO::PARAM_STR);
        $stmt->bindParam(':completed_at', $now, PDO::PARAM_STR);
        $stmt->bindParam(':risk_id', $internal_risk_id, PDO::PARAM_INT);
        $stmt->bindParam(':pending', $pending_instance, PDO::PARAM_STR);
        $stmt->execute();

        approval_workflow_create_instance(
            $db,
            $internal_risk_id,
            $actor_user_id > 0 ? $actor_user_id : (int)($_SESSION['uid'] ?? 0)
        );
    }

    if (function_exists('log_risk_approval_history')) {
        log_risk_approval_history(
            $db,
            $internal_risk_id,
            'RESET_AFTER_UNREVIEW',
            1,
            $was_approved ? RISK_APPROVAL_STATUS_APPROVED : (string)($row['approval_status'] ?? ''),
            RISK_APPROVAL_STATUS_PENDING,
            $previous_status,
            $new_status,
            $actor_user_id > 0 ? $actor_user_id : (int)($_SESSION['uid'] ?? 0),
            'Management review reset — approval restarted'
        );
    }

    sync_lifecycle_from_approval_and_status($db, $internal_risk_id, $new_status);
}

function risk_approval_columns_ready(): bool
{
    static $ready = null;

    if ($ready === null) {
        $ready = function_exists('field_exists_in_table')
            && field_exists_in_table('approval_status', 'risks');
    }

    return $ready;
}

function risk_approval_history_table_ready(): bool
{
    static $ready = null;

    if ($ready === null) {
        $ready = function_exists('table_exists') && table_exists('risk_approval_history');
    }

    return $ready;
}

/**
 * Maximum approval levels (global setting; per-risk chain may override).
 */
function risk_approval_max_level(): int
{
    if (function_exists('get_setting')) {
        $setting = get_setting('risk_approval_max_level', '2');
        $level = (int)$setting;
        return $level >= 1 ? $level : 2;
    }

    return 2;
}

/**
 * Effective max level for a risk (rule chain or global fallback).
 */
function risk_approval_effective_max_level(array $risk): int
{
    $internal_id = risk_approval_resolve_internal_id($risk);

    if ($internal_id > 0 && function_exists('risk_approval_chain_max_level')) {
        $chain_max = risk_approval_chain_max_level($internal_id);
        if ($chain_max > 0) {
            return $chain_max;
        }
    }

    return risk_approval_max_level();
}

/**
 * Resolve internal risks.id from a display id or risk row from get_risk_by_id().
 */
function risk_approval_resolve_internal_id($risk_or_display_id): int
{
    if (is_array($risk_or_display_id)) {
        return max(0, (int)($risk_or_display_id['id'] ?? 0));
    }

    $display_id = (int)$risk_or_display_id;
    if ($display_id <= 0) {
        return 0;
    }

    if (function_exists('get_internal_risk_id')) {
        return get_internal_risk_id($display_id);
    }

    return risk_parse_input_id($display_id);
}

/**
 * RBAC: can the user approve at the given level?
 */
function can_approve(int $user_id, int $level, ?array $risk = null): bool
{
    $user_id = (int)$user_id;
    $level = (int)$level;

    if ($user_id <= 0 || $level <= 0) {
        return false;
    }

    if (function_exists('rbac_can') && rbac_can($user_id, 'system_admin')) {
        return true;
    }

    if ($risk !== null && function_exists('risk_approval_chain_exists') && function_exists('approval_rule_user_can_approve_at_level')) {
        $internal_id = risk_approval_resolve_internal_id($risk);
        if ($internal_id > 0 && risk_approval_chain_exists($internal_id)) {
            return approval_rule_user_can_approve_at_level($user_id, $internal_id, $level);
        }
    }

    if ($level === 1) {
        if ($risk !== null && function_exists('can_approve_level_1')) {
            return (bool)can_approve_level_1($user_id, $risk);
        }

        return function_exists('rbac_can') && rbac_can($user_id, 'approve_level1');
    }

    if ($level === 2) {
        if ($risk !== null && function_exists('can_approve_level_2')) {
            return (bool)can_approve_level_2($user_id, $risk);
        }

        return function_exists('rbac_can') && rbac_can($user_id, 'approve_level2');
    }

    return false;
}

/**
 * Load internal risk row (internal risks.id, not display format).
 */
function risk_approval_get_row($db, int $internal_risk_id): ?array
{
    if (!risk_approval_columns_ready()) {
        $stmt = $db->prepare('SELECT id, status FROM risks WHERE id = :id');
        $stmt->bindParam(':id', $internal_risk_id, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    $stmt = $db->prepare(
        'SELECT id, status, subject, submitted_by, team_id, owner,
                approval_status, approval_level, approved_by, approved_at
         FROM risks WHERE id = :id'
    );
    $stmt->bindParam(':id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row ?: null;
}

/**
 * Persist lifecycle_stage from approval_status + status (replaces sync_risk_lifecycle_stage).
 */
function sync_lifecycle_from_approval_and_status($db, int $risk_id, ?string $status_override = null): void
{
    if (!risk_lifecycle_stage_column_ready()) {
        return;
    }

    $row = risk_approval_get_row($db, $risk_id);
    if (!$row) {
        return;
    }

    $status = $status_override !== null ? $status_override : (string)$row['status'];
    $approval_status = risk_approval_columns_ready()
        ? risk_approval_normalize_status($row['approval_status'] ?? RISK_APPROVAL_STATUS_PENDING)
        : null;
    $approval_level = risk_approval_columns_ready()
        ? (int)($row['approval_level'] ?? 0)
        : null;

    $lifecycle_stage = derive_lifecycle_stage($status, $approval_status, $approval_level);

    $stmt = $db->prepare('UPDATE risks SET lifecycle_stage = :lifecycle_stage WHERE id = :id');
    $stmt->bindParam(':lifecycle_stage', $lifecycle_stage, PDO::PARAM_STR);
    $stmt->bindParam(':id', $risk_id, PDO::PARAM_INT);
    $stmt->execute();
}

/**
 * Append audit row for an approval transition.
 */
function log_risk_approval_history(
    $db,
    int $internal_risk_id,
    string $action,
    int $approval_level,
    ?string $from_approval_status,
    ?string $to_approval_status,
    string $from_status,
    string $to_status,
    int $actor_user_id,
    ?string $comments = null
): void {
    if (!risk_approval_history_table_ready()) {
        return;
    }

    $now = date('Y-m-d H:i:s');
    $stmt = $db->prepare(
        'INSERT INTO risk_approval_history
            (risk_id, action, approval_level, from_approval_status, to_approval_status,
             from_status, to_status, actor_user_id, comments, created_at)
         VALUES
            (:risk_id, :action, :approval_level, :from_approval_status, :to_approval_status,
             :from_status, :to_status, :actor_user_id, :comments, :created_at)'
    );
    $stmt->bindParam(':risk_id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->bindParam(':action', $action, PDO::PARAM_STR);
    $stmt->bindParam(':approval_level', $approval_level, PDO::PARAM_INT);
    $stmt->bindParam(':from_approval_status', $from_approval_status, PDO::PARAM_STR);
    $stmt->bindParam(':to_approval_status', $to_approval_status, PDO::PARAM_STR);
    $stmt->bindParam(':from_status', $from_status, PDO::PARAM_STR);
    $stmt->bindParam(':to_status', $to_status, PDO::PARAM_STR);
    $stmt->bindParam(':actor_user_id', $actor_user_id, PDO::PARAM_INT);
    $stmt->bindParam(':comments', $comments, PDO::PARAM_STR);
    $stmt->bindParam(':created_at', $now, PDO::PARAM_STR);
    $stmt->execute();

    if (in_array($action, ['approve', 'reject'], true)) {
        $risk_stmt = $db->prepare(
            'SELECT subject, submitted_by, owner FROM risks WHERE id = :id LIMIT 1'
        );
        $risk_stmt->bindValue(':id', $internal_risk_id, PDO::PARAM_INT);
        $risk_stmt->execute();
        $risk = $risk_stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $creator_id = (int) ($risk['submitted_by'] ?? 0);
        if ($creator_id <= 0) {
            $creator_id = (int) ($risk['owner'] ?? 0);
        }
        if ($creator_id > 0 && $creator_id !== $actor_user_id) {
            $display_id = risk_get_display_id($internal_risk_id);
            $approved = $action === 'approve';
            create_notification(
                $creator_id,
                'risk_approval',
                $approved ? 'Risk approval updated' : 'Risk rejected',
                sprintf(
                    'Risk %d (%s) was %s at approval level %d.',
                    $display_id,
                    trim((string) ($risk['subject'] ?? '')),
                    $approved ? 'approved' : 'rejected',
                    $approval_level
                ),
                '/management/view.php?id=' . $display_id,
                $approved ? 'normal' : 'high',
                is_actioned: 1
            );
        }
        if (function_exists('notification_mark_actioned_for_reference')) {
            $display_id = risk_get_display_id($internal_risk_id);
            notification_mark_actioned_for_reference('risk', $display_id, $actor_user_id);
            notification_mark_actioned_for_reference('risk', $internal_risk_id, $actor_user_id);
        }
    }
}

/**
 * Submit risk for level-1 approval (does not change technical status).
 */
function submit_for_approval(int $risk_id, int $user_id, ?string $comments = null)
{
    if (!risk_approval_columns_ready()) {
        return ['success' => false, 'message' => 'Approval workflow not available'];
    }

    $internal_id = risk_parse_input_id($risk_id);
    if ($internal_id <= 0) {
        return ['success' => false, 'message' => 'Invalid risk id'];
    }

    $db = db_open();
    $row = risk_approval_get_row($db, $internal_id);
    if (!$row) {
        db_close($db);
        return ['success' => false, 'message' => 'Risk not found'];
    }

    $current_approval = risk_approval_normalize_status($row['approval_status'] ?? RISK_APPROVAL_STATUS_PENDING);
    if (!risk_approval_is_rejected($current_approval)) {
        db_close($db);
        return ['success' => false, 'message' => 'Risk is not in a submittable approval state'];
    }

    if ((string)$row['status'] === 'Closed') {
        db_close($db);
        return ['success' => false, 'message' => 'Closed risks cannot be submitted for approval'];
    }

    if (function_exists('build_approval_chain')) {
        $chain_result = build_approval_chain(risk_get_display_id((int) $internal_id), true, $db);
        if (empty($chain_result['success'])) {
            db_close($db);
            return ['success' => false, 'message' => $chain_result['message'] ?? 'Could not build approval chain'];
        }
    }

    $from_status = (string)$row['status'];
    $stmt = $db->prepare(
        'UPDATE risks SET approval_status = :approval_status, approval_level = 1,
         approved_by = NULL, approved_at = NULL WHERE id = :id'
    );
    $pending = RISK_APPROVAL_STATUS_PENDING;
    $stmt->bindParam(':approval_status', $pending, PDO::PARAM_STR);
    $stmt->bindParam(':id', $internal_id, PDO::PARAM_INT);
    $stmt->execute();

    log_risk_approval_history(
        $db,
        $internal_id,
        'submit',
        1,
        $current_approval,
        RISK_APPROVAL_STATUS_PENDING,
        $from_status,
        $from_status,
        $user_id,
        $comments
    );

    sync_lifecycle_from_approval_and_status($db, $internal_id);

    $display_id = risk_get_display_id((int) $internal_id);
    if (function_exists('write_log')) {
        write_log($display_id, $user_id, 'Risk submitted for approval.');
    }

    db_close($db);

    $approver_ids = risk_approval_dashboard_pending_approver_user_ids($internal_id, 1);
    foreach ($approver_ids as $approver_id) {
        $approver_id = (int) $approver_id;
        if ($approver_id <= 0 || $approver_id === $user_id) {
            continue;
        }
        create_notification(
            $approver_id,
            'risk_submitted',
            'Risk awaiting approval',
            sprintf(
                'Risk %d (%s) was submitted for your approval.',
                $display_id,
                trim((string) ($row['subject'] ?? ''))
            ),
            '/risk/pending_approvals.php#risk-' . $display_id,
            'high'
        );
    }

    return ['success' => true, 'approval_status' => RISK_APPROVAL_STATUS_PENDING, 'approval_level' => 1];
}

/**
 * Approve risk at current pending level; escalates to next level when configured.
 */
function approve_risk(int $risk_id, int $user_id, ?string $comments = null)
{
    if (!risk_approval_columns_ready()) {
        return ['success' => false, 'message' => 'Approval workflow not available'];
    }

    $internal_id = risk_parse_input_id($risk_id);
    if ($internal_id <= 0) {
        return ['success' => false, 'message' => 'Invalid risk id'];
    }

    $db = db_open();
    $row = risk_approval_get_row($db, $internal_id);
    if (!$row) {
        db_close($db);
        return ['success' => false, 'message' => 'Risk not found'];
    }

    if (!risk_approval_is_actionable($row['approval_status'] ?? null)) {
        db_close($db);
        return ['success' => false, 'message' => 'Risk is not pending approval'];
    }

    $level = max(1, (int)($row['approval_level'] ?? 1));
    if (risk_approval_user_blocked_as_owner($user_id, $row, $internal_id, $level)) {
        db_close($db);
        return ['success' => false, 'message' => 'You cannot approve a risk that you own'];
    }

    require_once realpath(__DIR__ . '/approval_workflow_engine.php');
    if (approval_workflow_engine_ready()) {
        approval_workflow_reconcile_instance_with_chain($db, $internal_id);
    }

    $active_instance = approval_workflow_engine_ready()
        ? approval_workflow_get_active_instance($db, $internal_id)
        : null;
    $has_workflow_step = $active_instance
        && approval_workflow_user_has_pending_step($user_id, $internal_id);

    if ($active_instance && $has_workflow_step) {
        $wf_result = approval_workflow_approve_step($db, $internal_id, $user_id, $comments);
        if (empty($wf_result['success'])) {
            db_close($db);
            return $wf_result;
        }

        if (!empty($wf_result['instance_pending'])) {
            if (function_exists('risk_approval_chain_record_action') && risk_approval_chain_exists($internal_id)) {
                risk_approval_chain_record_action($db, $internal_id, $user_id, $level, 'approve', $comments);
            }
            sync_lifecycle_from_approval_and_status($db, $internal_id);
            db_close($db);

            return [
                'success' => true,
                'approval_status' => RISK_APPROVAL_STATUS_PENDING,
                'approval_level' => $level,
                'partial' => true,
                'message' => 'Your approval was recorded; additional approvers are still required.',
            ];
        }

        $risk_context = get_risk_by_id($risk_id);
        $risk_array = !empty($risk_context[0]) ? $risk_context[0] : ['id' => $risk_id, 'team_id' => $row['team_id'] ?? 0];
        $from_status = (string)$row['status'];
        $from_approval = (string)$row['approval_status'];
        $now = date('Y-m-d H:i:s');

        if (function_exists('risk_approval_chain_record_action') && risk_approval_chain_exists($internal_id)) {
            risk_approval_chain_record_action($db, $internal_id, $user_id, $level, 'approve', $comments);
        }

        $final_status = (string)$from_status;
        $config = function_exists('approval_rule_config') ? approval_rule_config() : [];
        if (!empty($config['sync_mgmt_reviewed_on_complete'])) {
            $final_status = 'Mgmt Reviewed';
            $stmt_status = $db->prepare('UPDATE risks SET status = :status WHERE id = :id');
            $stmt_status->bindParam(':status', $final_status, PDO::PARAM_STR);
            $stmt_status->bindParam(':id', $internal_id, PDO::PARAM_INT);
            $stmt_status->execute();
        }

        $stmt = $db->prepare(
            'UPDATE risks SET approved_by = :approved_by, approved_at = :approved_at, last_approval_at = :last_approval_at WHERE id = :id'
        );
        $stmt->bindParam(':approved_by', $user_id, PDO::PARAM_INT);
        $stmt->bindParam(':approved_at', $now, PDO::PARAM_STR);
        $stmt->bindParam(':last_approval_at', $now, PDO::PARAM_STR);
        $stmt->bindParam(':id', $internal_id, PDO::PARAM_INT);
        $stmt->execute();

        log_risk_approval_history(
            $db,
            $internal_id,
            'approve',
            $level,
            $from_approval,
            RISK_APPROVAL_STATUS_APPROVED,
            $from_status,
            $final_status,
            $user_id,
            $comments
        );

        sync_lifecycle_from_approval_and_status($db, $internal_id, $final_status);

        $display_id = risk_get_display_id((int) $internal_id);
        if (function_exists('write_log')) {
            write_log($display_id, $user_id, 'Risk fully approved at level ' . $level . '.');
        }

        $version_id = risk_version_current_id($internal_id);
        if ($version_id > 0) {
            approve_risk_version($version_id, $user_id);
        }

        db_close($db);

        return ['success' => true, 'approval_status' => RISK_APPROVAL_STATUS_APPROVED, 'approval_level' => $level];
    }

    if ($active_instance && !is_user_approver($user_id, $risk_id)) {
        db_close($db);
        return ['success' => false, 'message' => 'No pending approval step assigned to you'];
    }

    $risk_context = get_risk_by_id($risk_id);
    $risk_array = !empty($risk_context[0]) ? $risk_context[0] : ['id' => $risk_id, 'team_id' => $row['team_id'] ?? 0];

    if (!can_approve($user_id, $level, $risk_array)) {
        db_close($db);
        return ['success' => false, 'message' => 'Not authorized to approve at this level'];
    }

    $from_status = (string)$row['status'];
    $from_approval = (string)$row['approval_status'];
    $max_level = risk_approval_effective_max_level($risk_array);
    $now = date('Y-m-d H:i:s');

    $chain_result = ['level_complete' => true, 'all_complete' => false, 'next_level' => 0];
    if (function_exists('risk_approval_chain_record_action') && risk_approval_chain_exists($internal_id)) {
        $chain_result = risk_approval_chain_record_action($db, $internal_id, $user_id, $level, 'approve', $comments);
    }

    $advance_level = !risk_approval_chain_exists($internal_id) || !empty($chain_result['level_complete']);

    if (risk_approval_chain_exists($internal_id) && empty($chain_result['level_complete'])) {
        log_risk_approval_history(
            $db,
            $internal_id,
            'approve',
            $level,
            $from_approval,
            RISK_APPROVAL_STATUS_PENDING,
            $from_status,
            $from_status,
            $user_id,
            $comments
        );
        sync_lifecycle_from_approval_and_status($db, $internal_id);
        db_close($db);

        return [
            'success' => true,
            'approval_status' => RISK_APPROVAL_STATUS_PENDING,
            'approval_level' => $level,
            'partial' => true,
            'message' => 'Your approval was recorded; this level still requires additional approvers.',
        ];
    }

    if ($advance_level && $level < $max_level && empty($chain_result['all_complete'])) {
        $next_level = !empty($chain_result['next_level']) ? (int)$chain_result['next_level'] : ($level + 1);
        $stmt = $db->prepare(
            'UPDATE risks SET approval_status = :approval_status, approval_level = :approval_level
             WHERE id = :id'
        );
        $pending = RISK_APPROVAL_STATUS_PENDING;
        $stmt->bindParam(':approval_status', $pending, PDO::PARAM_STR);
        $stmt->bindParam(':approval_level', $next_level, PDO::PARAM_INT);
        $stmt->bindParam(':id', $internal_id, PDO::PARAM_INT);
        $stmt->execute();

        log_risk_approval_history(
            $db,
            $internal_id,
            'approve',
            $level,
            $from_approval,
            RISK_APPROVAL_STATUS_PENDING,
            $from_status,
            $from_status,
            $user_id,
            $comments
        );

        sync_lifecycle_from_approval_and_status($db, $internal_id);
        db_close($db);

        return [
            'success' => true,
            'approval_status' => RISK_APPROVAL_STATUS_PENDING,
            'approval_level' => $next_level,
            'message' => 'Approved at level ' . $level . '; pending level ' . $next_level . '.',
        ];
    }

    $final_status = (string)$from_status;
    $config = function_exists('approval_rule_config') ? approval_rule_config() : [];
    if (!empty($config['sync_mgmt_reviewed_on_complete']) && $advance_level) {
        $final_status = 'Mgmt Reviewed';
        $stmt_status = $db->prepare('UPDATE risks SET status = :status WHERE id = :id');
        $stmt_status->bindParam(':status', $final_status, PDO::PARAM_STR);
        $stmt_status->bindParam(':id', $internal_id, PDO::PARAM_INT);
        $stmt_status->execute();
    }

    $stmt = $db->prepare(
        'UPDATE risks SET approval_status = :approval_status, approval_level = :approval_level,
         approved_by = :approved_by, approved_at = :approved_at, last_approval_at = :last_approval_at WHERE id = :id'
    );
    $approved = RISK_APPROVAL_STATUS_APPROVED;
    $stmt->bindParam(':approval_status', $approved, PDO::PARAM_STR);
    $stmt->bindParam(':approval_level', $level, PDO::PARAM_INT);
    $stmt->bindParam(':approved_by', $user_id, PDO::PARAM_INT);
    $stmt->bindParam(':approved_at', $now, PDO::PARAM_STR);
    $stmt->bindParam(':last_approval_at', $now, PDO::PARAM_STR);
    $stmt->bindParam(':id', $internal_id, PDO::PARAM_INT);
    $stmt->execute();

    log_risk_approval_history(
        $db,
        $internal_id,
        'approve',
        $level,
        $from_approval,
        RISK_APPROVAL_STATUS_APPROVED,
        $from_status,
        $final_status,
        $user_id,
        $comments
    );

    sync_lifecycle_from_approval_and_status($db, $internal_id, $final_status);

    $display_id = risk_get_display_id((int) $internal_id);
    if (function_exists('write_log')) {
        write_log($display_id, $user_id, 'Risk fully approved at level ' . $level . '.');
    }

    $version_id = risk_version_current_id($internal_id);
    if ($version_id > 0) {
        approve_risk_version($version_id, $user_id);
    }

    db_close($db);

    return ['success' => true, 'approval_status' => RISK_APPROVAL_STATUS_APPROVED, 'approval_level' => $level];
}

/**
 * Reject risk at current pending level (does not change technical status).
 */
function reject_risk(int $risk_id, int $user_id, ?string $comments = null)
{
    if (!risk_approval_columns_ready()) {
        return ['success' => false, 'message' => 'Approval workflow not available'];
    }

    $internal_id = risk_parse_input_id($risk_id);
    if ($internal_id <= 0) {
        return ['success' => false, 'message' => 'Invalid risk id'];
    }

    $db = db_open();
    $row = risk_approval_get_row($db, $internal_id);
    if (!$row) {
        db_close($db);
        return ['success' => false, 'message' => 'Risk not found'];
    }

    if (!risk_approval_is_actionable($row['approval_status'] ?? null)) {
        db_close($db);
        return ['success' => false, 'message' => 'Risk is not pending approval'];
    }

    require_once realpath(__DIR__ . '/approval_workflow_engine.php');
    if (approval_workflow_engine_ready()) {
        approval_workflow_reconcile_instance_with_chain($db, $internal_id);
    }

    $active_instance = approval_workflow_engine_ready()
        ? approval_workflow_get_active_instance($db, $internal_id)
        : null;
    $has_workflow_step = $active_instance
        && approval_workflow_user_has_pending_step($user_id, $internal_id);

    if ($active_instance && $has_workflow_step) {
        $wf_result = approval_workflow_reject_step($db, $internal_id, $user_id, $comments);
        if (empty($wf_result['success'])) {
            db_close($db);
            return $wf_result;
        }

        $level = max(1, (int)($row['approval_level'] ?? 1));
        if (function_exists('risk_approval_chain_record_action') && risk_approval_chain_exists($internal_id)) {
            risk_approval_chain_record_action($db, $internal_id, $user_id, $level, 'reject', $comments);
        }

        log_risk_approval_history(
            $db,
            $internal_id,
            'reject',
            $level,
            (string)$row['approval_status'],
            RISK_APPROVAL_STATUS_REJECTED,
            (string)$row['status'],
            (string)$row['status'],
            $user_id,
            $comments
        );

        sync_lifecycle_from_approval_and_status($db, $internal_id);
        db_close($db);

        return ['success' => true, 'approval_status' => RISK_APPROVAL_STATUS_REJECTED, 'approval_level' => 0];
    }

    if ($active_instance && !is_user_approver($user_id, $risk_id)) {
        db_close($db);
        return ['success' => false, 'message' => 'No pending approval step assigned to you'];
    }

    $level = max(1, (int)($row['approval_level'] ?? 1));
    $risk_context = get_risk_by_id($risk_id);
    $risk_array = !empty($risk_context[0]) ? $risk_context[0] : ['id' => $risk_id];

    if (!can_approve($user_id, $level, $risk_array)) {
        db_close($db);
        return ['success' => false, 'message' => 'Not authorized to reject at this level'];
    }

    $from_status = (string)$row['status'];
    $from_approval = (string)$row['approval_status'];

    $stmt = $db->prepare(
        'UPDATE risks SET approval_status = :approval_status, approval_level = 0,
         approved_by = NULL, approved_at = NULL WHERE id = :id'
    );
    $rejected = RISK_APPROVAL_STATUS_REJECTED;
    $stmt->bindParam(':approval_status', $rejected, PDO::PARAM_STR);
    $stmt->bindParam(':id', $internal_id, PDO::PARAM_INT);
    $stmt->execute();

    if (function_exists('risk_approval_chain_record_action') && risk_approval_chain_exists($internal_id)) {
        risk_approval_chain_record_action($db, $internal_id, $user_id, $level, 'reject', $comments);
    }

    log_risk_approval_history(
        $db,
        $internal_id,
        'reject',
        $level,
        $from_approval,
        RISK_APPROVAL_STATUS_REJECTED,
        $from_status,
        $from_status,
        $user_id,
        $comments
    );

    sync_lifecycle_from_approval_and_status($db, $internal_id);

    $display_id = risk_get_display_id((int) $internal_id);
    if (function_exists('write_log')) {
        write_log($display_id, $user_id, 'Risk approval rejected at level ' . $level . '.');
    }

    db_close($db);

    return ['success' => true, 'approval_status' => RISK_APPROVAL_STATUS_REJECTED, 'approval_level' => 0];
}

/**
 * Backfill lifecycle_stage using approval + status (post-migration).
 */
function risk_approval_backfill_lifecycle($db): void
{
    if (!risk_lifecycle_stage_column_ready()) {
        return;
    }

    $select = 'SELECT id, status';
    if (risk_approval_columns_ready()) {
        $select .= ', approval_status, approval_level';
    }
    $select .= ' FROM risks';

    $stmt = $db->query($select);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $update = $db->prepare('UPDATE risks SET lifecycle_stage = :lifecycle_stage WHERE id = :id');

    foreach ($rows as $row) {
        $lifecycle = derive_lifecycle_stage(
            (string)$row['status'],
            risk_approval_columns_ready() ? risk_approval_normalize_status($row['approval_status'] ?? RISK_APPROVAL_STATUS_PENDING) : null,
            risk_approval_columns_ready() ? (int)($row['approval_level'] ?? 0) : null
        );
        $update->bindParam(':lifecycle_stage', $lifecycle, PDO::PARAM_STR);
        $update->bindParam(':id', $row['id'], PDO::PARAM_INT);
        $update->execute();
    }
}

/**
 * Whether approved risks should block description / scoring edits.
 * Versioned architecture: never hard-lock; edits create a new version.
 */
function risk_approval_is_edit_locked(array $risk): bool
{
    if (function_exists('risk_versions_schema_ready') && risk_versions_schema_ready()) {
        return false;
    }

    if (!risk_approval_columns_ready()) {
        return false;
    }

    return risk_approval_is_approved($risk['approval_status'] ?? null);
}

/**
 * Whether UI should show the version-edit notice (approved active version).
 */
function risk_approval_show_version_edit_notice(int $internal_risk_id): bool
{
    return function_exists('risk_version_edit_will_create_new')
        && risk_version_edit_will_create_new($internal_risk_id);
}

/**
 * Fetch approval history rows for display (newest first).
 */
function get_risk_approval_history_rows(int $display_risk_id): array
{
    if (!risk_approval_history_table_ready()) {
        return [];
    }

    $internal_id = risk_parse_input_id($display_risk_id);
    if ($internal_id <= 0) {
        return [];
    }

    $db = db_open();
    $stmt = $db->prepare(
        'SELECT h.*, u.name AS actor_name
         FROM risk_approval_history h
         LEFT JOIN user u ON h.actor_user_id = u.value
         WHERE h.risk_id = :risk_id
         ORDER BY h.created_at DESC'
    );
    $stmt->bindParam(':risk_id', $internal_id, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    return $rows ?: [];
}

/**
 * Current pending approval level awaiting action (0 if not pending).
 */
function risk_approval_pending_level(array $risk): int
{
    if (!risk_approval_columns_ready()) {
        return 0;
    }

    if (!risk_approval_row_awaiting_approval($risk)) {
        return 0;
    }

    return max(1, (int)($risk['approval_level'] ?? 1));
}

/**
 * Return error message if risk edits are blocked, or null if allowed.
 */
function risk_approval_guard_edit_or_fail(int $display_risk_id): ?string
{
    if (!risk_approval_columns_ready() || !function_exists('get_risk_by_id')) {
        return null;
    }

    if (function_exists('risk_versions_schema_ready') && risk_versions_schema_ready()) {
        return null;
    }

    $rows = get_risk_by_id($display_risk_id);
    if (empty($rows[0]) || !risk_approval_is_edit_locked($rows[0])) {
        return null;
    }

    return 'This risk is approved and locked. Risk description, impact, and likelihood cannot be edited.';
}

/**
 * Whether the user is configured as a risk approver (team leader, L1/L2 role, etc.).
 * Used for menu/page access even when the pending queue is empty.
 */
function risk_approval_user_is_potential_approver(int $user_id): bool
{
    if ($user_id <= 0 || !risk_approval_columns_ready()) {
        return false;
    }

    require_once realpath(__DIR__ . '/permissions.php');
    require_once realpath(__DIR__ . '/rbac_unified.php');

    if (function_exists('rbac_can')) {
        if (rbac_can($user_id, 'system_admin')
            || rbac_can($user_id, 'approve_level1')
            || rbac_can($user_id, 'approve_level2')) {
            return true;
        }
    }

    if (function_exists('get_all_assignments_cached')) {
        foreach (get_all_assignments_cached($user_id) as $assignment) {
            if (function_exists('rbac_scope_is_level1_approver_assignment')
                && rbac_scope_is_level1_approver_assignment($assignment)) {
                return true;
            }
            if (($assignment['scope_type'] ?? '') === 'CENTER'
                && ($assignment['role'] ?? '') === 'CENTER_DIRECTOR') {
                return true;
            }
        }
    }

    require_once realpath(__DIR__ . '/org_structure.php');
    foreach (org_structure_user_team_lead_team_ids($user_id) as $team_id) {
        if ($team_id > 0) {
            return true;
        }
    }

    if (function_exists('risk_approvals_table_ready') && risk_approvals_table_ready()) {
        $pending_risk_sql = risk_approval_pending_sql_condition('r');
        $db = db_open();
        $stmt = $db->prepare(
            'SELECT COUNT(*) FROM risk_approvals ra
             INNER JOIN risks r ON r.id = ra.risk_id
             WHERE ra.approver_id = :user_id
               AND ra.status IN (\'pending\', \'waiting\')
               AND (' . $pending_risk_sql . ')'
        );
        $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
        $stmt->execute();
        $chain_count = (int)$stmt->fetchColumn();
        db_close($db);
        if ($chain_count > 0) {
            return true;
        }
    }

    return false;
}

/**
 * Whether the user may open the pending approvals page.
 */
function risk_approval_user_can_access_dashboard(int $user_id): bool
{
    if ($user_id <= 0 || !risk_approval_columns_ready()) {
        return false;
    }

    require_once realpath(__DIR__ . '/rbac_unified.php');

    if (function_exists('rbac_can') && rbac_can($user_id, 'system_admin')) {
        return true;
    }

    if (risk_approval_user_is_potential_approver($user_id)) {
        return true;
    }

    return get_user_pending_approval_count($user_id) > 0;
}

/**
 * Relative URL path for the pending approvals page (under /risk/).
 */
function risk_approval_pending_page_path(): string
{
    return 'pending_approvals.php';
}

/**
 * Whether SoD blocks this user from approving as risk owner.
 * Explicit chain / workflow pending-step assignees may still approve their own risk.
 *
 * @param array<string, mixed> $risk Risk row with at least owner (+ approval_level optional)
 */
function risk_approval_user_blocked_as_owner(
    int $user_id,
    array $risk,
    ?int $internal_id = null,
    ?int $level = null
): bool {
    $owner_id = (int) ($risk['owner'] ?? 0);
    if ($owner_id <= 0 || $user_id !== $owner_id) {
        return false;
    }

    $internal_id = $internal_id ?? risk_approval_resolve_internal_id($risk);
    $level = $level ?? risk_approval_pending_level($risk);
    if ($internal_id <= 0 || $level <= 0) {
        return true;
    }

    if (function_exists('risk_approval_chain_user_can_approve')
        && risk_approval_chain_user_can_approve($user_id, $internal_id, $level)) {
        return false;
    }

    require_once realpath(__DIR__ . '/approval_workflow_engine.php');
    if (function_exists('approval_workflow_user_has_pending_step')
        && approval_workflow_user_has_pending_step($user_id, $internal_id)) {
        return false;
    }

    return true;
}

/**
 * Whether a user may approve a specific pending risk.
 *
 * Team leader of the risk owner, approval-rule assignee, or explicit chain approver.
 */
function can_user_approve_risk(int $user_id, $risk_id): bool
{
    static $cache = [];

    $cache_key = $user_id . ':' . (is_numeric($risk_id) ? (int) $risk_id : (string) $risk_id);
    if (array_key_exists($cache_key, $cache)) {
        return $cache[$cache_key];
    }

    $result = can_user_approve_risk_compute($user_id, $risk_id);
    $cache[$cache_key] = $result;

    return $result;
}

function can_user_approve_risk_compute(int $user_id, $risk_id): bool
{
    if ($user_id <= 0 || !risk_approval_columns_ready()) {
        return false;
    }

    require_once realpath(__DIR__ . '/permissions.php');

    $display_id = is_numeric($risk_id) ? (int)$risk_id : 0;
    if ($display_id <= 0) {
        return false;
    }

    if (!risk_is_valid_display_risk_id($display_id) && function_exists('get_display_risk_id')) {
        $display_id = (int) get_display_risk_id((int) $risk_id);
    }

    $risk_rows = function_exists('get_risk_by_id') ? get_risk_by_id($display_id) : [];
    if (empty($risk_rows[0])) {
        return false;
    }

    $risk = $risk_rows[0];
    $team_id = risk_approval_risk_primary_team_id($risk);
    if ($team_id > 0) {
        $risk['team_id'] = $team_id;
    }

    if (!risk_approval_row_awaiting_approval($risk)) {
        return false;
    }

    $internal_id = risk_approval_resolve_internal_id($risk);
    $level = risk_approval_pending_level($risk);

    // Same SoD as approve_risk — including system_admin (no self-approve unless designated).
    if (risk_approval_user_blocked_as_owner($user_id, $risk, $internal_id, $level)) {
        return false;
    }

    if (function_exists('rbac_can') && rbac_can($user_id, 'system_admin')) {
        return true;
    }

    require_once realpath(__DIR__ . '/approval_workflow_engine.php');
    if (approval_workflow_engine_ready() && $internal_id > 0) {
        if (approval_workflow_user_has_pending_step($user_id, $internal_id)) {
            return true;
        }
        $wf_db = db_open();
        $has_active_instance = (bool)approval_workflow_get_active_instance($wf_db, $internal_id);
        db_close($wf_db);
        if ($has_active_instance) {
            if ($level > 0
                && function_exists('risk_approval_chain_user_can_approve')
                && risk_approval_chain_user_can_approve($user_id, $internal_id, $level)) {
                return true;
            }

            return false;
        }
    }

    if ($level <= 0) {
        return false;
    }

    if ($internal_id > 0
        && function_exists('risk_approval_chain_user_can_approve')
        && risk_approval_chain_user_can_approve($user_id, $internal_id, $level)) {
        return true;
    }

    if (function_exists('can_approve') && can_approve($user_id, $level, $risk)) {
        return true;
    }

    return risk_user_is_team_leader_for_risk_owner($user_id, $risk);
}

/** @alias can_user_approve_risk */
function canUserApproveRisk(int $user_id, $risk_id): bool
{
    return can_user_approve_risk($user_id, $risk_id);
}

/** @alias can_user_approve_risk */
function is_user_approver(int $user_id, $risk_id): bool
{
    return can_user_approve_risk($user_id, $risk_id);
}

/** @alias is_user_approver */
function isUserApprover(int $user_id, $risk_id): bool
{
    return is_user_approver($user_id, $risk_id);
}

/**
 * User is team leader for a team linked to the risk (owner's team context).
 */
function risk_user_is_team_leader_for_risk_owner(int $user_id, array $risk): bool
{
    if ($user_id <= 0) {
        return false;
    }

    require_once realpath(__DIR__ . '/permissions.php');

    if (function_exists('can_approve_level_1') && can_approve_level_1($user_id, $risk)) {
        return true;
    }

    if (function_exists('can_approve_level_2') && can_approve_level_2($user_id, $risk)) {
        return true;
    }

    require_once realpath(__DIR__ . '/org_structure.php');

    $team_id = risk_approval_risk_primary_team_id($risk);
    if ($team_id > 0 && org_structure_user_is_team_leader($user_id, $team_id)) {
        return true;
    }

    $internal_id = max(0, (int) ($risk['id'] ?? 0));
    if ($internal_id <= 0 || !function_exists('table_exists') || !table_exists('risk_to_team')) {
        return false;
    }

    $db = db_open();
    $stmt = $db->prepare('SELECT team_id FROM risk_to_team WHERE risk_id = :risk_id');
    $stmt->bindParam(':risk_id', $internal_id, PDO::PARAM_INT);
    $stmt->execute();
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $linked_team_id) {
        if (org_structure_user_is_team_leader($user_id, (int)$linked_team_id)) {
            db_close($db);
            return true;
        }
    }
    db_close($db);

    return false;
}

/**
 * Pending risks for the approval inbox.
 *
 * Includes:
 * - risks the user can approve (assignee / rule / system admin), and
 * - risks the user owns that are still awaiting someone else's approval (tracking).
 *
 * Team membership is not used as a hard gate so designated approvers still see
 * assignments outside their user_to_team list. Optional UI filters (team/owner) remain.
 */
function get_pending_approval_risks_for_user(int $user_id, array $filters = []): array
{
    if ($user_id <= 0 || !risk_approval_columns_ready()) {
        return [];
    }

    require_once realpath(__DIR__ . '/approval_workflow_engine.php');
    require_once realpath(__DIR__ . '/permissions.php');

    $query_filters = $filters;
    // Do not restrict discovery to the caller's team membership list.
    unset($query_filters['teams']);
    $query_filters['pending_for_approver_user_id'] = $user_id;

    $rows_by_id = [];
    foreach (get_approval_dashboard_risks($query_filters) as $row) {
        $internal_id = (int)($row['id'] ?? 0);
        if ($internal_id > 0) {
            $rows_by_id[$internal_id] = $row;
        }
    }

    if (approval_workflow_engine_ready()) {
        foreach (approval_workflow_pending_rows_for_user($user_id) as $wf_row) {
            $internal_id = (int)($wf_row['id'] ?? 0);
            if ($internal_id <= 0 || !risk_approval_row_awaiting_approval($wf_row)) {
                continue;
            }
            if (!isset($rows_by_id[$internal_id])) {
                $rows_by_id[$internal_id] = $wf_row;
            } else {
                foreach (['approval_step_id', 'due_date', 'escalation_level', 'approval_version', 'sla_status'] as $wf_key) {
                    if (array_key_exists($wf_key, $wf_row)) {
                        $rows_by_id[$internal_id][$wf_key] = $wf_row[$wf_key];
                    }
                }
            }
        }
    }

    if (!empty($filters['team']) && is_numeric($filters['team'])) {
        $filter_team = (int)$filters['team'];
        $rows_by_id = array_filter($rows_by_id, static function (array $row) use ($filter_team): bool {
            return (int)($row['team_id'] ?? 0) === $filter_team;
        });
    }
    if (!empty($filters['owner']) && is_numeric($filters['owner'])) {
        $filter_owner = (int)$filters['owner'];
        $rows_by_id = array_filter($rows_by_id, static function (array $row) use ($filter_owner): bool {
            return (int)($row['owner'] ?? 0) === $filter_owner;
        });
    }

    foreach ($rows_by_id as $internal_id => $row) {
        risk_approval_sync_legacy_pending_risk($internal_id);
        if (function_exists('approval_workflow_reconcile_instance_with_chain')) {
            $reconcile_db = db_open();
            approval_workflow_reconcile_instance_with_chain($reconcile_db, $internal_id);
            db_close($reconcile_db);
        }
    }

    $is_system_admin = function_exists('rbac_can') && rbac_can($user_id, 'system_admin');

    $visible = array_values(array_filter($rows_by_id, static function (array $row) use ($user_id, $is_system_admin): bool {
        if (!risk_approval_row_awaiting_approval($row)) {
            return false;
        }

        if (!empty($row['user_can_approve'])) {
            return true;
        }

        $display_id = risk_approval_dashboard_display_risk_id($row);
        if ($display_id > 0 && is_user_approver($user_id, $display_id)) {
            return true;
        }

        // Submitter tracking: owner can see their submitted risks waiting on others.
        if ((int)($row['owner'] ?? 0) === $user_id) {
            return true;
        }

        // Oversight: system admins see the full pending queue.
        return $is_system_admin;
    }));

    return enrich_approval_dashboard_risk_rows($visible, $user_id);
}

/**
 * Count of pending risks the user can approve (sidebar badge).
 */
function get_user_pending_approval_count(int $user_id): int
{
    require_once realpath(__DIR__ . '/approval_workflow_engine.php');
    if (approval_workflow_engine_ready()) {
        return approval_workflow_pending_count_for_user($user_id);
    }

    return count(get_pending_approval_risks_for_user($user_id));
}

/**
 * Team filter SQL for approval dashboard queries.
 */
function risk_approval_dashboard_teams_sql($teams, string $rtt_alias = 'rtt', string $risk_alias = 'r'): string
{
    if (!function_exists('generate_teams_query')) {
        return '1=1';
    }

    if ($teams === false) {
        return '1=1';
    }

    $rtt_query = generate_teams_query($teams, "{$rtt_alias}.team_id");
    $primary_query = generate_teams_query($teams, "{$risk_alias}.team_id", false);

    return "({$rtt_query} OR {$primary_query})";
}

/**
 * risk_scoring FK column for this installation (id or risk_id).
 */
function risk_approval_risk_scoring_foreign_key_column(): string
{
    static $column = null;

    if ($column !== null) {
        return $column;
    }

    $column = 'id';
    if (function_exists('field_exists_in_table') && field_exists_in_table('risk_id', 'risk_scoring')) {
        $column = 'risk_id';
    }

    return $column;
}

/**
 * KPI counts grouped by approval_status (scoped to user + optional teams).
 *
 * @return array{total:int,draft:int,pending:int,approved:int,rejected:int}
 */
function get_approval_status_kpi_counts($teams = false, ?int $user_id = null, bool $open_only = false, bool $owner_only = false): array
{
    $empty = ['total' => 0, 'draft' => 0, 'pending' => 0, 'approved' => 0, 'rejected' => 0];

    if (!risk_approval_columns_ready()) {
        return $empty;
    }

    $user_id = $user_id ?? (int)($_SESSION['uid'] ?? 0);
    if ($user_id <= 0) {
        return $empty;
    }

    require_once realpath(__DIR__ . '/permissions.php');

    $teams_query = risk_approval_dashboard_teams_sql($teams, 'rtt', 'r');
    $open_sql = $open_only ? " AND r.status != 'Closed' " : '';

    // "My" analytics dashboard shows only risks owned by the user.
    if ($owner_only) {
        $scope_condition = 'r.owner = ' . (int) $user_id;
        $scope_params = [];
    } else {
        $scope = get_risk_scope_query_fragment($user_id, 'r');
        $scope_condition = $scope['condition'];
        $scope_params = $scope['params'];
    }

    $db = db_open();
    $stmt = $db->prepare(
        "SELECT UPPER(TRIM(COALESCE(r.approval_status, 'PENDING'))) AS approval_status, COUNT(DISTINCT r.id) AS cnt
         FROM risks r
         LEFT JOIN risk_to_team rtt ON r.id = rtt.risk_id
         WHERE {$scope_condition}
           AND {$teams_query}
           {$open_sql}
         GROUP BY UPPER(TRIM(COALESCE(r.approval_status, 'PENDING')))"
    );
    $stmt->execute($scope_params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    $counts = $empty;
    foreach ($rows as $row) {
        $canonical = risk_normalize_approval_status($row['approval_status'] ?? '');
        $n = (int)($row['cnt'] ?? 0);
        switch ($canonical) {
            case RISK_APPROVAL_STATUS_DRAFT:
                $counts['draft'] += $n;
                break;
            case RISK_APPROVAL_STATUS_PENDING_APPROVAL:
                $counts['pending'] += $n;
                break;
            case RISK_APPROVAL_STATUS_APPROVED:
                $counts['approved'] += $n;
                break;
            case RISK_APPROVAL_STATUS_REJECTED:
                $counts['rejected'] += $n;
                break;
        }
        $counts['total'] += $n;
    }

    return $counts;
}

/**
 * Risks for the approval dashboard table (filters via GET on the page).
 */
function get_approval_dashboard_risks(array $filters = []): array
{
    if (!risk_approval_columns_ready()) {
        return [];
    }

    $user_id = (int)($_SESSION['uid'] ?? 0);
    if ($user_id <= 0) {
        return [];
    }

    require_once realpath(__DIR__ . '/permissions.php');

    $teams = $filters['teams'] ?? false;
    $teams_query = risk_approval_dashboard_teams_sql($teams, 'rtt', 'r');
    $approver_user_id = isset($filters['pending_for_approver_user_id'])
        ? (int)$filters['pending_for_approver_user_id']
        : 0;

    $where = ["({$teams_query})"];
    $params = [];

    if ($approver_user_id > 0) {
        $where[] = risk_approval_pending_sql_condition('r');
    } else {
        $scope = get_risk_scope_query_fragment($user_id, 'r');
        $where[] = "({$scope['condition']})";
        $params = array_merge($params, $scope['params']);
    }

    if (!empty($filters['approval_status']) && $approver_user_id <= 0) {
        $where[] = risk_approval_status_reporting_filter_condition((string) $filters['approval_status'], 'r');
    }

    if (!empty($filters['lifecycle_stage']) && risk_lifecycle_stage_column_ready()) {
        $where[] = 'r.lifecycle_stage = :lifecycle_stage';
        $params[':lifecycle_stage'] = (string)$filters['lifecycle_stage'];
    }

    if (!empty($filters['owner']) && is_numeric($filters['owner'])) {
        $where[] = 'r.owner = :owner_id';
        $params[':owner_id'] = (int)$filters['owner'];
    }

    if (!empty($filters['team']) && is_numeric($filters['team'])) {
        $where[] = 'EXISTS (
            SELECT 1 FROM risk_to_team rt_filter
            WHERE rt_filter.risk_id = r.id AND rt_filter.team_id = :filter_team
        )';
        $params[':filter_team'] = (int)$filters['team'];
    }

    $lifecycle_select = risk_lifecycle_stage_column_ready()
        ? 'r.lifecycle_stage'
        : "NULL AS lifecycle_stage";

    $risk_code_select = function_exists('field_exists_in_table') && field_exists_in_table('risk_code', 'risks')
        ? 'r.risk_code'
        : "NULL AS risk_code";

    $risk_scoring_fk = risk_approval_risk_scoring_foreign_key_column();

    $db = db_open();
    $stmt = $db->prepare(
        "SELECT r.id, r.subject, r.owner, r.status, r.team_id,
                r.approval_status, r.approval_level,
                {$lifecycle_select},
                {$risk_code_select},
                MAX(rs.scoring_method) AS scoring_method,
                MAX(rs.CLASSIC_impact) AS CLASSIC_impact,
                MAX(rs.CLASSIC_likelihood) AS CLASSIC_likelihood,
                MAX(rs.current_impact) AS current_impact,
                MAX(rs.current_likelihood) AS current_likelihood,
                MAX(rs.target_impact) AS target_impact,
                MAX(rs.target_likelihood) AS target_likelihood,
                MAX(rs.calculated_risk) AS calculated_risk,
                MAX(rs.current_risk) AS current_risk,
                MAX(rs.target_risk) AS residual_risk_new,
                u.name AS owner_name,
                GROUP_CONCAT(DISTINCT t.name ORDER BY t.name SEPARATOR ', ') AS team_names
         FROM risks r
         LEFT JOIN risk_scoring rs ON rs.{$risk_scoring_fk} = r.id
         LEFT JOIN user u ON r.owner = u.value
         LEFT JOIN risk_to_team rtt ON r.id = rtt.risk_id
         LEFT JOIN team t ON rtt.team_id = t.value
         WHERE " . implode(' AND ', $where) . "
         GROUP BY r.id
         ORDER BY
            CASE UPPER(TRIM(COALESCE(r.approval_status, 'PENDING')))
                WHEN 'PENDING' THEN 0
                WHEN 'REJECTED' THEN 1
                ELSE 2
            END,
            r.id DESC"
    );
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    if (function_exists('team_separation_extra') && team_separation_extra()) {
        require_once realpath(__DIR__ . '/../extras/separation/index.php');
        $rows = strip_no_access_risks($rows);
    }

    return enrich_approval_dashboard_risk_rows($rows, $user_id);
}

/**
 * Resolve display score for approval dashboard cells (inherent / current / target).
 */
function risk_approval_dashboard_resolve_risk_score(array $risk_row, string $which): ?string
{
    if (!function_exists('resolve_risk_datatable_scoring_row')) {
        require_once realpath(__DIR__ . '/risk_level_method.php');
    }

    $scoring = resolve_risk_datatable_scoring_row($risk_row);
    $leg = normalize_risk_datatable_scoring_leg($which);
    $value = $scoring[$leg] ?? null;

    if ($value === null || $value === '' || (is_numeric($value) && (float) $value <= 0)) {
        return null;
    }

    return (string) $value;
}

/**
 * Background color for an approval dashboard risk score cell.
 */
function risk_approval_dashboard_risk_score_color(array $risk_row, string $which, $score): string
{
    if (!function_exists('get_risk_color_for_scoring')) {
        require_once realpath(__DIR__ . '/risk_level_method.php');
    }

    $scoring = resolve_risk_datatable_scoring_row($risk_row);
    $level_leg = get_risk_datatable_scoring_level_leg($which);
    $levels = function_exists('get_risk_levels') ? get_risk_levels() : [];
    $color = get_risk_color_from_levels_for_scoring($scoring['row'], $levels, $level_leg, $score);

    if (
        ($color === '' || strcasecmp((string)$color, '#FFFFFF') === 0 || strcasecmp((string)$color, 'white') === 0)
        && is_numeric($score)
        && (float)$score > 0
        && function_exists('get_risk_color_from_score_threshold')
    ) {
        $threshold_color = get_risk_color_from_score_threshold($score);
        if ($threshold_color !== '' && strcasecmp((string)$threshold_color, '#FFFFFF') !== 0) {
            $color = $threshold_color;
        }
    }

    return (string)$color;
}

/**
 * Display risk ID (external format) for dashboard links and forms.
 */
function risk_approval_dashboard_display_risk_id(array $risk_row): int
{
    $internal_id = (int)($risk_row['id'] ?? 0);
    if ($internal_id <= 0) {
        return 0;
    }

    if (function_exists('get_display_risk_id')) {
        return (int)get_display_risk_id($internal_id);
    }

    return risk_get_display_id((int) $internal_id);
}

/**
 * Human-readable risk identifier: risk_code when set, otherwise numeric display id.
 */
function risk_approval_dashboard_risk_identifier(array $risk_row): string
{
    $code = trim((string)($risk_row['risk_code'] ?? ''));
    if ($code !== '') {
        return $code;
    }

    $display_id = risk_approval_dashboard_display_risk_id($risk_row);

    return $display_id > 0 ? (string)$display_id : '—';
}

/**
 * Format approver user ids as a human-readable label.
 *
 * @param int[] $user_ids
 */
function risk_approval_format_approver_user_labels(array $user_ids, ?int $level = null): string
{
    $user_ids = array_values(array_unique(array_filter(array_map('intval', $user_ids))));
    if (empty($user_ids)) {
        return '';
    }

    $placeholders = implode(',', array_fill(0, count($user_ids), '?'));
    $db = db_open();
    $stmt = $db->prepare("SELECT value, name FROM user WHERE value IN ({$placeholders}) ORDER BY name ASC");
    $stmt->execute($user_ids);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    db_close($db);

    $names = [];
    foreach ($rows as $row) {
        $name = trim((string)($row['name'] ?? ''));
        if ($name !== '' && function_exists('try_decrypt')) {
            $name = try_decrypt($name);
        }
        if ($name !== '') {
            $names[] = $name;
        }
    }

    if (empty($names)) {
        return '';
    }

    $label = implode(', ', array_unique($names));

    return $level !== null && $level > 0 ? ('L' . $level . ' — ' . $label) : $label;
}

/**
 * Resolve pending approver label when risk_approvals rows are missing.
 */
function risk_approval_dashboard_resolve_pending_approver_label(array $risk_row): string
{
    $display_risk_id = risk_approval_dashboard_display_risk_id($risk_row);
    $internal_id = (int)($risk_row['id'] ?? 0);
    $level = max(1, (int)($risk_row['approval_level'] ?? 1));
    if ($display_risk_id <= 0 && $internal_id <= 0) {
        return '';
    }

    $user_ids = risk_approval_dashboard_pending_approver_user_ids($internal_id, $level);
    if (!empty($user_ids)) {
        return risk_approval_format_approver_user_labels($user_ids, $level);
    }

    $team_id = (int)($risk_row['team_id'] ?? 0);
    if ($team_id <= 0 && $internal_id > 0) {
        $db = db_open();
        $stmt = $db->prepare('SELECT team_id FROM risks WHERE id = :id LIMIT 1');
        $stmt->bindParam(':id', $internal_id, PDO::PARAM_INT);
        $stmt->execute();
        $team_id = (int)($stmt->fetchColumn() ?: 0);
        db_close($db);
    }

    require_once realpath(__DIR__ . '/org_structure.php');
    if ($team_id > 0) {
        $leader_ids = org_structure_team_leader_user_ids($team_id);
        if (!empty($leader_ids)) {
            return risk_approval_format_approver_user_labels($leader_ids, $level);
        }
    }

    if ($display_risk_id > 0) {
        require_once realpath(__DIR__ . '/approval_resolver.php');
        try {
            $resolved = resolveApprovers($display_risk_id);
            if (!empty($resolved)) {
                return risk_approval_format_approver_user_labels($resolved, $level);
            }
        } catch (Throwable $e) {
            // Display-only: fall through to role hint below.
        }

        if (function_exists('approval_resolver_rule_fallback_approvers')) {
            $fallback = approval_resolver_rule_fallback_approvers($display_risk_id);
            if (!empty($fallback)) {
                return risk_approval_format_approver_user_labels($fallback, $level);
            }
        }
    }

    global $lang;

    return $lang['ApprovalNoTeamLeaderAssigned'] ?? 'No team leader assigned';
}

/**
 * Pending approver user ids for a risk at the given approval level.
 *
 * @return int[]
 */
function risk_approval_dashboard_pending_approver_user_ids(int $internal_risk_id, int $level): array
{
    if ($internal_risk_id <= 0 || $level <= 0) {
        return [];
    }

    $user_ids = [];

    if (risk_approvals_table_ready()) {
        $db = db_open();
        $pending = RISK_APPROVAL_CHAIN_STATUS_PENDING;
        $waiting = RISK_APPROVAL_CHAIN_STATUS_WAITING;
        $stmt = $db->prepare(
            "SELECT DISTINCT approver_id FROM risk_approvals
             WHERE risk_id = :risk_id AND level = :level
               AND status IN (:pending, :waiting)
               AND approver_id IS NOT NULL AND approver_id > 0"
        );
        $stmt->bindParam(':risk_id', $internal_risk_id, PDO::PARAM_INT);
        $stmt->bindParam(':level', $level, PDO::PARAM_INT);
        $stmt->bindParam(':pending', $pending, PDO::PARAM_STR);
        $stmt->bindParam(':waiting', $waiting, PDO::PARAM_STR);
        $stmt->execute();
        $user_ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
        db_close($db);
    }

    if (empty($user_ids) && function_exists('approval_workflow_engine_ready') && approval_workflow_engine_ready()
        && function_exists('table_exists') && table_exists('approval_steps') && table_exists('approval_instances')) {
        $db = db_open();
        $instance_status = defined('APPROVAL_WORKFLOW_STATUS_PENDING')
            ? APPROVAL_WORKFLOW_STATUS_PENDING
            : 'PENDING';
        $stmt = $db->prepare(
            "SELECT DISTINCT s.approver_user_id
             FROM approval_instances ai
             INNER JOIN approval_steps s ON s.approval_instance_id = ai.id
             WHERE ai.risk_id = :risk_id
               AND ai.status = :instance_status
               AND s.step_order = :level
               AND s.status = 'PENDING'
               AND s.approver_user_id IS NOT NULL AND s.approver_user_id > 0"
        );
        $stmt->bindParam(':risk_id', $internal_risk_id, PDO::PARAM_INT);
        $stmt->bindParam(':instance_status', $instance_status, PDO::PARAM_STR);
        $stmt->bindParam(':level', $level, PDO::PARAM_INT);
        $stmt->execute();
        $user_ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
        db_close($db);
    }

    return array_values(array_unique(array_filter($user_ids)));
}

/**
 *
 * @param int[] $internal_risk_ids
 * @return array<int, string>
 */
function get_approval_dashboard_pending_approver_labels(array $internal_risk_ids, array $level_by_risk = []): array
{
    $internal_risk_ids = array_values(array_filter(array_map('intval', $internal_risk_ids)));
    if (empty($internal_risk_ids)) {
        return [];
    }

    $formatted = [];

    if (risk_approvals_table_ready()) {
        $placeholders = implode(',', array_fill(0, count($internal_risk_ids), '?'));
        $db = db_open();
        $stmt = $db->prepare(
            "SELECT ra.risk_id, ra.level, ra.status, ra.business_role_id,
                    u.name AS approver_name, ubr.name AS role_name
             FROM risk_approvals ra
             LEFT JOIN user u ON ra.approver_id = u.value
             LEFT JOIN user_business_roles ubr ON ra.business_role_id = ubr.value
             WHERE ra.risk_id IN ({$placeholders})
               AND ra.status IN ('pending', 'waiting')
             ORDER BY ra.risk_id ASC, ra.level ASC, u.name ASC"
        );
        $stmt->execute($internal_risk_ids);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        db_close($db);

        $labels = [];
        foreach ($rows as $row) {
            $risk_id = (int)($row['risk_id'] ?? 0);
            $level = (int)($row['level'] ?? 0);
            if ($risk_id <= 0 || $level <= 0) {
                continue;
            }

            if (!isset($level_by_risk[$risk_id]) || (int)$level_by_risk[$risk_id] !== $level) {
                continue;
            }

            $name = trim((string)($row['approver_name'] ?? ''));
            if ($name !== '' && function_exists('try_decrypt')) {
                $name = try_decrypt($name);
            }
            if ($name === '') {
                continue;
            }

            $role_name = trim((string)($row['role_name'] ?? ''));
            $entry = $role_name !== '' ? ($role_name . ': ' . $name) : $name;
            $labels[$risk_id][$level][] = $entry;
        }

        foreach ($labels as $risk_id => $by_level) {
            $parts = [];
            foreach ($by_level as $level => $entries) {
                $unique = array_values(array_unique($entries));
                $parts[] = 'L' . $level . ' — ' . implode(', ', $unique);
            }
            $formatted[$risk_id] = implode('; ', $parts);
        }
    }

    require_once realpath(__DIR__ . '/approval_workflow_engine.php');
    if (approval_workflow_engine_ready()
        && function_exists('table_exists')
        && table_exists('approval_steps')
        && table_exists('approval_instances')) {
        $placeholders = implode(',', array_fill(0, count($internal_risk_ids), '?'));
        $db = db_open();
        $instance_status = defined('APPROVAL_WORKFLOW_STATUS_PENDING')
            ? APPROVAL_WORKFLOW_STATUS_PENDING
            : 'PENDING';
        $stmt = $db->prepare(
            "SELECT ai.risk_id, s.step_order, u.name AS approver_name
             FROM approval_instances ai
             INNER JOIN approval_steps s ON s.approval_instance_id = ai.id
             LEFT JOIN user u ON u.value = s.approver_user_id
             WHERE ai.risk_id IN ({$placeholders})
               AND ai.status = ?
               AND s.status = 'PENDING'
             ORDER BY ai.risk_id ASC, s.step_order ASC, u.name ASC"
        );
        $bind = array_merge($internal_risk_ids, [$instance_status]);
        $stmt->execute($bind);
        $workflow_rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        db_close($db);

        $workflow_labels = [];
        foreach ($workflow_rows as $row) {
            $risk_id = (int)($row['risk_id'] ?? 0);
            $level = (int)($row['step_order'] ?? 0);
            if ($risk_id <= 0 || $level <= 0) {
                continue;
            }
            if (!isset($level_by_risk[$risk_id]) || (int)$level_by_risk[$risk_id] !== $level) {
                continue;
            }
            $name = trim((string)($row['approver_name'] ?? ''));
            if ($name !== '' && function_exists('try_decrypt')) {
                $name = try_decrypt($name);
            }
            if ($name === '') {
                continue;
            }
            $workflow_labels[$risk_id][$level][] = $name;
        }

        foreach ($workflow_labels as $risk_id => $by_level) {
            if (!empty($formatted[$risk_id])) {
                continue;
            }
            $parts = [];
            foreach ($by_level as $level => $entries) {
                $parts[] = 'L' . $level . ' — ' . implode(', ', array_values(array_unique($entries)));
            }
            $formatted[$risk_id] = implode('; ', $parts);
        }
    }

    return $formatted;
}

/**
 * Whether the user may submit this risk for approval from the dashboard.
 */
function risk_approval_dashboard_user_can_submit(array $risk, int $user_id): bool
{
    if ($user_id <= 0 || strtolower((string)($risk['status'] ?? '')) === 'closed') {
        return false;
    }

    $approval_status = risk_approval_normalize_status($risk['approval_status'] ?? RISK_APPROVAL_STATUS_PENDING);
    if (!risk_approval_is_rejected($approval_status)) {
        return false;
    }

    return has_permission('modify_risks') || (int)($risk['owner'] ?? 0) === $user_id;
}

/**
 * Add dashboard display fields: identifiers, approver labels, bulk action eligibility.
 */
function enrich_approval_dashboard_risk_rows(array $rows, int $user_id): array
{
    if (empty($rows)) {
        return [];
    }

    $internal_ids = [];
    $level_by_risk = [];
    foreach ($rows as $row) {
        $internal_id = (int)($row['id'] ?? 0);
        if ($internal_id <= 0) {
            continue;
        }
        $internal_ids[] = $internal_id;
        if (risk_approval_row_awaiting_approval($row)) {
            $level_by_risk[$internal_id] = max(1, (int)($row['approval_level'] ?? 1));
        }
    }

    $approver_labels = get_approval_dashboard_pending_approver_labels($internal_ids, $level_by_risk);

    foreach ($rows as &$row) {
        $internal_id = (int)($row['id'] ?? 0);
        $row['display_risk_id'] = risk_approval_dashboard_display_risk_id($row);
        $row['risk_identifier'] = risk_approval_dashboard_risk_identifier($row);

        $pending_level = risk_approval_pending_level($row);
        $approver_label = trim((string)($approver_labels[$internal_id] ?? ''));
        if ($approver_label === '' || $approver_label === '—') {
            $approver_label = risk_approval_dashboard_resolve_pending_approver_label($row);
        }
        $row['pending_approver_label'] = $approver_label !== '' ? $approver_label : '—';
        $row['user_can_approve'] = $pending_level > 0 && is_user_approver($user_id, $row['display_risk_id']);
        $row['user_can_submit'] = risk_approval_dashboard_user_can_submit($row, $user_id);
        $row['user_bulk_action'] = !empty($row['user_can_approve'])
            ? 'approve'
            : (!empty($row['user_can_submit']) ? 'submit' : '');

        require_once realpath(__DIR__ . '/approval_workflow_engine.php');
        if (function_exists('approval_workflow_enrich_dashboard_row')) {
            $row = approval_workflow_enrich_dashboard_row($row, $user_id);
        }
    }
    unset($row);

    return $rows;
}

/**
 * Execute submit for approval (shared by single and bulk dashboard actions).
 *
 * @return array{success:bool,message?:string,approval_status?:string,approval_level?:int}
 */
function risk_approval_dashboard_process_submit(int $display_risk_id, int $user_id, ?string $comments = null): array
{
    if (!risk_is_valid_display_risk_id($display_risk_id) || $user_id <= 0) {
        return ['success' => false, 'message' => 'Invalid risk or user'];
    }

    if (!check_risk_access_permission($display_risk_id, $user_id)) {
        return ['success' => false, 'message' => 'No permission for risk ' . $display_risk_id];
    }

    $risk_rows = get_risk_by_id($display_risk_id);
    if (empty($risk_rows[0])) {
        return ['success' => false, 'message' => 'Risk not found: ' . $display_risk_id];
    }

    if (!risk_approval_dashboard_user_can_submit($risk_rows[0], $user_id)) {
        return ['success' => false, 'message' => 'Risk ' . $display_risk_id . ' cannot be submitted'];
    }

    return submit_for_approval($display_risk_id, $user_id, $comments);
}

/**
 * Execute approve for one dashboard risk (shared by single and bulk actions).
 *
 * @return array{success:bool,message?:string,approval_status?:string,approval_level?:int}
 */
function risk_approval_dashboard_process_approve(int $display_risk_id, int $user_id, ?string $comments = null): array
{
    if (!risk_is_valid_display_risk_id($display_risk_id) || $user_id <= 0) {
        return ['success' => false, 'message' => 'Invalid risk or user'];
    }

    if (!check_risk_access_permission($display_risk_id, $user_id)) {
        return ['success' => false, 'message' => 'No permission for risk ' . $display_risk_id];
    }

    $risk_rows = get_risk_by_id($display_risk_id);
    if (empty($risk_rows[0])) {
        return ['success' => false, 'message' => 'Risk not found: ' . $display_risk_id];
    }

    $risk = $risk_rows[0];
    $internal_id = risk_approval_resolve_internal_id($display_risk_id);

    if (
        function_exists('risk_approval_chain_exists')
        && function_exists('build_approval_chain')
        && !risk_approval_chain_exists($internal_id)
        && risk_approval_is_pending($risk['approval_status'] ?? null)
    ) {
        $chain_result = build_approval_chain($display_risk_id, true);
        if (empty($chain_result['success'])) {
            require_once realpath(__DIR__ . '/approval_workflow_engine.php');
            $workflow_ok = approval_workflow_engine_ready()
                && approval_workflow_user_has_pending_step($user_id, $internal_id);
            if (!$workflow_ok && !is_user_approver($user_id, $display_risk_id)) {
                return ['success' => false, 'message' => $chain_result['message'] ?? 'Could not build approval chain'];
            }
        }
        $risk_rows = get_risk_by_id($display_risk_id);
        $risk = !empty($risk_rows[0]) ? $risk_rows[0] : $risk;
    }

    $level = risk_approval_pending_level($risk);
    if ($level <= 0) {
        return ['success' => false, 'message' => 'Risk ' . $display_risk_id . ' is not pending approval'];
    }

    if (!is_user_approver($user_id, $display_risk_id)) {
        return ['success' => false, 'message' => 'Not authorized to approve risk ' . $display_risk_id . ' at level ' . $level];
    }

    return approve_risk($display_risk_id, $user_id, $comments);
}

/**
 * Distinct risk owners visible in the approval dashboard scope (for filter dropdown).
 */
function get_approval_dashboard_owner_options(?int $user_id = null): array
{
    if (!risk_approval_columns_ready()) {
        return [];
    }

    $user_id = $user_id ?? (int)($_SESSION['uid'] ?? 0);
    if ($user_id <= 0) {
        return [];
    }

    require_once realpath(__DIR__ . '/permissions.php');

    $scope = get_risk_scope_query_fragment($user_id, 'r');

    $db = db_open();
    $stmt = $db->prepare(
        "SELECT DISTINCT r.owner AS value, u.name
         FROM risks r
         LEFT JOIN user u ON r.owner = u.value
         WHERE {$scope['condition']} AND r.owner IS NOT NULL AND r.owner > 0
         ORDER BY u.name ASC"
    );
    $stmt->execute($scope['params']);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    $options = [];
    foreach ($rows as $row) {
        $name = (string)($row['name'] ?? '');
        if ($name !== '' && function_exists('try_decrypt')) {
            $name = try_decrypt($name);
        }
        $options[] = [
            'value' => (int)$row['value'],
            'name' => $name !== '' ? $name : ('User #' . (int)$row['value']),
        ];
    }

    return $options;
}

/**
 * Chart.js pie data for risks by approval_status (Approved / Pending / Rejected).
 */
function risk_approval_build_status_pie_chart_data($teams = false, ?int $user_id = null, bool $open_only = false, bool $owner_only = false): array
{
    global $lang;

    $counts = get_approval_status_kpi_counts($teams, $user_id, $open_only, $owner_only);
    $colors = [
        RISK_APPROVAL_STATUS_APPROVED => '#3aa2eb',
        RISK_APPROVAL_STATUS_PENDING_APPROVAL => '#f36384',
        RISK_APPROVAL_STATUS_REJECTED => '#b8b8b8',
    ];
    $count_keys = [
        RISK_APPROVAL_STATUS_PENDING_APPROVAL => 'pending',
        RISK_APPROVAL_STATUS_APPROVED => 'approved',
        RISK_APPROVAL_STATUS_REJECTED => 'rejected',
    ];
    $labels = [
        RISK_APPROVAL_STATUS_PENDING_APPROVAL => $lang['ApprovalPending'] ?? 'Pending Approval',
        RISK_APPROVAL_STATUS_APPROVED => $lang['ApprovalApproved'] ?? 'Approved',
        RISK_APPROVAL_STATUS_REJECTED => $lang['ApprovalRejected'] ?? 'Rejected',
    ];

    $chart = [];
    foreach ([RISK_APPROVAL_STATUS_APPROVED, RISK_APPROVAL_STATUS_PENDING_APPROVAL, RISK_APPROVAL_STATUS_REJECTED] as $status) {
        $key = $count_keys[$status];
        $n = (int) ($counts[$key] ?? 0);
        if ($n <= 0) {
            continue;
        }
        $chart[] = [
            'label' => $labels[$status] ?? ucfirst($key),
            'data' => $n,
            'color' => $colors[$status] ?? '#6c757d',
        ];
    }

    return $chart;
}

/**
 * Chart.js pie data for risks by lifecycle_stage (reuses reporting pie helpers).
 */
function risk_approval_build_lifecycle_pie_chart_data($teams = false): array
{
    if (!function_exists('get_pie_array')) {
        require_once realpath(__DIR__ . '/reporting.php');
    }

    $array = get_pie_array('status', $teams);
    $data = [];

    if (!empty($array)) {
        $sort = risk_lifecycle_pie_group_field();
        $array = sort_array($array, $sort);
        $data = count_array_values($array, $sort);
        $data = encode_data_before_display($data);
    }

    $chart = [];
    foreach ($data as $row) {
        $chart[] = [
            'label' => localize_dashboard_chart_label((string)$row[0]),
            'data' => $row[1],
        ];
    }

    return $chart;
}

/**
 * Preserve dashboard GET filters when redirecting after an action.
 */
function risk_approval_dashboard_redirect_url(): string
{
    $params = [];
    foreach (['approval_status', 'lifecycle_stage', 'team', 'owner', 'teams'] as $key) {
        if (isset($_POST[$key]) && $_POST[$key] !== '') {
            $params[$key] = (string)$_POST[$key];
        } elseif (isset($_GET[$key]) && $_GET[$key] !== '') {
            $params[$key] = (string)$_GET[$key];
        }
    }

    $query = $params ? ('?' . http_build_query($params)) : '';

    return risk_approval_pending_page_path() . $query;
}
