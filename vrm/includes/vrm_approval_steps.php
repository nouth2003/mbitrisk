<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * Per-assessment dynamic approval steps (source of truth for approval decisions).
 *
 * Canonical role slugs (RBAC-mapped):
 *   COORDINATOR | TEAM_LEAD | DEPARTMENT_HEAD | CENTER_DIRECTOR | GLOBAL_ADMIN
 *
 * DEPARTMENT_HEAD maps to TEAM_LEAD scope for this deployment.
 */

require_once(realpath(__DIR__ . '/vrm_assessment_lifecycle.php'));
if (!function_exists('vrm_table_exists')) {
    require_once(realpath(__DIR__ . '/vrm_rbac.php'));
}

const VRM_STEP_PENDING = 'PENDING';
const VRM_STEP_APPROVED = 'APPROVED';
const VRM_STEP_REJECTED = 'REJECTED';
const VRM_STEP_SKIPPED = 'SKIPPED';

/**
 * @return list<string>
 */
function vrm_approval_allowed_roles(): array
{
    return [
        'COORDINATOR',
        'TEAM_LEAD',
        'DEPARTMENT_HEAD',
        'CENTER_DIRECTOR',
        'GLOBAL_ADMIN',
        'RISK_MANAGER',
    ];
}

function vrm_approval_steps_table_ready(mysqli $db): bool
{
    if (function_exists('vrm_table_exists') && vrm_table_exists($db, 'vrm_approval_steps')) {
        return true;
    }

    $sql_file = realpath(__DIR__ . '/../../database/migrations/043_vrm_approval_steps.sql');
    if ($sql_file && is_readable($sql_file)) {
        $sql = file_get_contents($sql_file);
        if ($sql !== false && trim($sql) !== '' && mysqli_query($db, $sql)) {
            return function_exists('vrm_table_exists') && vrm_table_exists($db, 'vrm_approval_steps');
        }
    }

    $ok = mysqli_query(
        $db,
        "CREATE TABLE IF NOT EXISTS vrm_approval_steps (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            assessment_id INT NOT NULL,
            step_order INT UNSIGNED NOT NULL,
            approver_role VARCHAR(64) NOT NULL,
            approver_user_id INT NULL DEFAULT NULL,
            status ENUM('PENDING','APPROVED','REJECTED','SKIPPED') NOT NULL DEFAULT 'PENDING',
            approved_at TIMESTAMP NULL DEFAULT NULL,
            comment TEXT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uk_vrm_approval_steps_assessment_order (assessment_id, step_order),
            KEY idx_vrm_approval_steps_assessment_id (assessment_id),
            KEY idx_vrm_approval_steps_status (status),
            KEY idx_vrm_approval_steps_role (approver_role)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );

    return (bool) $ok
        && function_exists('vrm_table_exists')
        && vrm_table_exists($db, 'vrm_approval_steps');
}

/**
 * Normalize role slug for step storage / RBAC checks.
 */
function vrm_approval_normalize_role(string $role): string
{
    $role = strtoupper(trim($role));
    if (function_exists('rbac_unified_role_slug_for_api')) {
        $role = strtoupper(rbac_unified_role_slug_for_api($role));
    }

    return match ($role) {
        'RISK_COORDINATOR', 'COORDINATOR' => 'COORDINATOR',
        'DEPARTMENT_HEAD', 'DEPT_HEAD', 'TEAM_LEADER', 'TEAM_LEAD' => 'TEAM_LEAD',
        'MANAGEMENT', 'CENTER_DIRECTOR' => 'CENTER_DIRECTOR',
        'RISK_COMMITTEE', 'GLOBAL_ADMIN', 'ADMIN' => 'GLOBAL_ADMIN',
        'RISK_MANAGER' => 'RISK_MANAGER',
        default => $role,
    };
}

/**
 * Default step template. Preserves current single-step TEAM_LEAD workflow.
 * Extended chain available when setting vrm_approval_chain_mode = extended.
 *
 * @return list<array{step_order:int, approver_role:string, approver_user_id:?int}>
 */
function vrm_approval_step_template(array $assessment = []): array
{
    $mode = 'team_lead_only';
    if (function_exists('get_setting')) {
        $raw = (string) get_setting('vrm_approval_chain_mode');
        if (in_array($raw, ['extended', 'team_lead_only'], true)) {
            $mode = $raw;
        }
    }

    if ($mode === 'extended') {
        // Assessment → Team Leader → Center Director → Risk Committee (GLOBAL_ADMIN)
        return [
            ['step_order' => 1, 'approver_role' => 'TEAM_LEAD', 'approver_user_id' => null],
            ['step_order' => 2, 'approver_role' => 'CENTER_DIRECTOR', 'approver_user_id' => null],
            ['step_order' => 3, 'approver_role' => 'GLOBAL_ADMIN', 'approver_user_id' => null],
        ];
    }

    return [
        ['step_order' => 1, 'approver_role' => 'TEAM_LEAD', 'approver_user_id' => null],
    ];
}

/**
 * Phase 11.4 — Seed a single TEAM_LEAD final-approval step after reviewer submit.
 * Binds active Team Leader user when available. Replaces any prior chain for this submit.
 *
 * @param array<string, mixed>|null $assessment
 * @return list<array<string, mixed>>
 */
function vrm_seed_team_leader_final_approval_step(
    mysqli $db,
    int $assessment_id,
    ?array $assessment = null,
    ?int $team_leader_user_id = null
): array {
    if ($assessment_id <= 0 || !vrm_approval_steps_table_ready($db)) {
        return [];
    }

    $existing = vrm_list_approval_steps($db, $assessment_id);
    $pendingTl = null;
    foreach ($existing as $row) {
        $st = strtoupper((string) ($row['status'] ?? ''));
        $role = vrm_approval_normalize_role((string) ($row['approver_role'] ?? ''));
        if ($st === 'PENDING' && $role === 'TEAM_LEAD') {
            $pendingTl = $row;
            break;
        }
    }
    if ($pendingTl !== null) {
        return $existing;
    }

    // Fresh final-approval chain for this submit (legacy / prior steps must not block).
    mysqli_query($db, "DELETE FROM vrm_approval_steps WHERE assessment_id = {$assessment_id}");

    $tl_uid = ($team_leader_user_id !== null && $team_leader_user_id > 0)
        ? $team_leader_user_id
        : null;
    if ($tl_uid === null && function_exists('vrm_get_active_assignment')) {
        $tl = vrm_get_active_assignment($db, $assessment_id, 'TEAM_LEADER');
        if ($tl === null && function_exists('vrm_get_latest_assignment')) {
            $tl = vrm_get_latest_assignment($db, $assessment_id, 'TEAM_LEADER');
        }
        $tl_uid = (int) ($tl['assigned_user_id'] ?? 0) ?: null;
    }

    $role = 'TEAM_LEAD';
    $order = 1;
    $status = VRM_STEP_PENDING;
    if ($tl_uid !== null && $tl_uid > 0) {
        $stmt = mysqli_prepare(
            $db,
            'INSERT INTO vrm_approval_steps
                (assessment_id, step_order, approver_role, approver_user_id, status, created_at)
             VALUES (?, ?, ?, ?, ?, CURRENT_TIMESTAMP)'
        );
        if ($stmt !== false) {
            mysqli_stmt_bind_param($stmt, 'iisis', $assessment_id, $order, $role, $tl_uid, $status);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
        }
    } else {
        $stmt = mysqli_prepare(
            $db,
            'INSERT INTO vrm_approval_steps
                (assessment_id, step_order, approver_role, approver_user_id, status, created_at)
             VALUES (?, ?, ?, NULL, ?, CURRENT_TIMESTAMP)'
        );
        if ($stmt !== false) {
            mysqli_stmt_bind_param($stmt, 'iiss', $assessment_id, $order, $role, $status);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
        }
    }

    return vrm_list_approval_steps($db, $assessment_id);
}

/**
 * Seed steps for an assessment entering approval (idempotent if PENDING steps exist).
 *
 * @return list<array<string, mixed>>
 */
function vrm_seed_approval_steps(mysqli $db, int $assessment_id, ?array $assessment = null): array
{
    if ($assessment_id <= 0 || !vrm_approval_steps_table_ready($db)) {
        return [];
    }

    $existing = vrm_list_approval_steps($db, $assessment_id);
    if ($existing !== []) {
        return $existing;
    }

    $template = vrm_approval_step_template($assessment ?? []);
    foreach ($template as $step) {
        $role = vrm_approval_normalize_role((string) ($step['approver_role'] ?? ''));
        if ($role === '' || !in_array($role, vrm_approval_allowed_roles(), true)) {
            continue;
        }
        $order = (int) ($step['step_order'] ?? 0);
        if ($order <= 0) {
            continue;
        }
        $uid = isset($step['approver_user_id']) ? (int) $step['approver_user_id'] : null;
        if ($uid !== null && $uid <= 0) {
            $uid = null;
        }

        if ($uid === null) {
            $stmt = mysqli_prepare(
                $db,
                'INSERT INTO vrm_approval_steps
                    (assessment_id, step_order, approver_role, approver_user_id, status, created_at)
                 VALUES (?, ?, ?, NULL, ?, CURRENT_TIMESTAMP)'
            );
            if ($stmt === false) {
                continue;
            }
            $status = VRM_STEP_PENDING;
            mysqli_stmt_bind_param($stmt, 'iiss', $assessment_id, $order, $role, $status);
        } else {
            $stmt = mysqli_prepare(
                $db,
                'INSERT INTO vrm_approval_steps
                    (assessment_id, step_order, approver_role, approver_user_id, status, created_at)
                 VALUES (?, ?, ?, ?, ?, CURRENT_TIMESTAMP)'
            );
            if ($stmt === false) {
                continue;
            }
            $status = VRM_STEP_PENDING;
            mysqli_stmt_bind_param($stmt, 'iisis', $assessment_id, $order, $role, $uid, $status);
        }
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    }

    return vrm_list_approval_steps($db, $assessment_id);
}

/**
 * @return list<array<string, mixed>>
 */
function vrm_list_approval_steps(mysqli $db, int $assessment_id): array
{
    if ($assessment_id <= 0 || !vrm_approval_steps_table_ready($db)) {
        return [];
    }
    $stmt = mysqli_prepare(
        $db,
        'SELECT * FROM vrm_approval_steps
         WHERE assessment_id = ?
         ORDER BY step_order ASC, id ASC'
    );
    if ($stmt === false) {
        return [];
    }
    mysqli_stmt_bind_param($stmt, 'i', $assessment_id);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $rows = [];
    if ($res) {
        while ($row = mysqli_fetch_assoc($res)) {
            $rows[] = $row;
        }
    }
    mysqli_stmt_close($stmt);

    return $rows;
}

/**
 * First PENDING step (source of truth for who may act next).
 *
 * @return array<string, mixed>|null
 */
function vrm_get_pending_approval_step(mysqli $db, int $assessment_id): ?array
{
    if ($assessment_id <= 0 || !vrm_approval_steps_table_ready($db)) {
        return null;
    }
    $stmt = mysqli_prepare(
        $db,
        "SELECT * FROM vrm_approval_steps
         WHERE assessment_id = ? AND status = 'PENDING'
         ORDER BY step_order ASC, id ASC
         LIMIT 1"
    );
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

/**
 * Convert step rows to engine chain shape (level = step_order).
 *
 * @param list<array<string, mixed>> $steps
 * @return list<array<string, mixed>>
 */
function vrm_approval_steps_to_chain(array $steps): array
{
    $chain = [];
    foreach ($steps as $step) {
        $role = vrm_approval_normalize_role((string) ($step['approver_role'] ?? ''));
        $chain[] = [
            'level' => (int) ($step['step_order'] ?? 0),
            'step_id' => (int) ($step['id'] ?? 0),
            'role_required' => $role,
            'user_id' => !empty($step['approver_user_id']) ? (int) $step['approver_user_id'] : null,
            'label' => function_exists('vrm_role_label') ? vrm_role_label($role) : $role,
            'status' => (string) ($step['status'] ?? VRM_STEP_PENDING),
            'approved_at' => $step['approved_at'] ?? null,
            'comment' => $step['comment'] ?? null,
        ];
    }

    return $chain;
}

/**
 * Whether user may approve the given step (role + team/center scope).
 *
 * @param array<string, mixed> $assessment
 * @param array<string, mixed> $step
 */
function vrm_user_can_approve_step(int $user_id, array $assessment, array $step): bool
{
    if ($user_id <= 0) {
        return false;
    }
    if (!function_exists('vrm_rbac_bootstrap')) {
        require_once(realpath(__DIR__ . '/vrm_rbac.php'));
    }
    vrm_rbac_bootstrap();

    if (function_exists('tprm_has_access') && tprm_has_access($user_id)) {
        return true;
    }
    if (function_exists('rbac_can') && (rbac_can($user_id, 'system_admin') || rbac_can($user_id, 'vrm.template.admin'))) {
        return true;
    }
    if (function_exists('rbac_can_admin_vrm') && rbac_can_admin_vrm($user_id)) {
        return true;
    }

    $explicit = (int) ($step['approver_user_id'] ?? $step['user_id'] ?? 0);
    if ($explicit > 0) {
        return $explicit === $user_id;
    }

    $role = vrm_approval_normalize_role((string) ($step['approver_role'] ?? $step['role_required'] ?? ''));
    $team_ids = $assessment['team_ids'] ?? [];
    $center_ids = $assessment['center_ids'] ?? [];

    return match ($role) {
        'GLOBAL_ADMIN' => function_exists('vrm_user_has_global_admin_assignment')
            && vrm_user_has_global_admin_assignment($user_id),
        'CENTER_DIRECTOR' => function_exists('vrm_user_has_role_on_centers')
            && vrm_user_has_role_on_centers($user_id, ['CENTER_DIRECTOR'], $center_ids),
        'COORDINATOR' => function_exists('vrm_user_has_role_on_teams')
            && vrm_user_has_role_on_teams($user_id, ['COORDINATOR', 'RISK_COORDINATOR'], $team_ids),
        'TEAM_LEAD', 'DEPARTMENT_HEAD' => (
            function_exists('vrm_user_has_role_on_teams')
            && vrm_user_has_role_on_teams($user_id, ['TEAM_LEAD'], $team_ids)
        ) || (
            function_exists('vrm_has_permission')
            && vrm_has_permission($user_id, 'vrm.assessment.approve_l2')
        ),
        'RISK_MANAGER' => function_exists('vrm_user_has_role_on_teams')
            && vrm_user_has_role_on_teams($user_id, ['RISK_MANAGER'], $team_ids),
        default => false,
    };
}

/**
 * Apply approve/reject on the current pending step.
 *
 * @return array{success:bool, error?:string, code?:int, new_status?:string, step?:array<string,mixed>}
 */
function vrm_apply_approval_step_decision(
    mysqli $db,
    int $assessment_id,
    int $actor_id,
    bool $is_reject,
    ?string $comment = null
): array {
    if ($assessment_id <= 0 || $actor_id <= 0) {
        return ['success' => false, 'error' => 'Invalid parameters', 'code' => 400];
    }
    if (!vrm_approval_steps_table_ready($db)) {
        return ['success' => false, 'error' => 'Approval steps unavailable', 'code' => 503];
    }

    if (!function_exists('vrm_assessment_load_context')) {
        require_once(realpath(__DIR__ . '/vrm_rbac.php'));
    }
    $assessment = vrm_assessment_load_context($db, $assessment_id);
    if ($assessment === null) {
        return ['success' => false, 'error' => 'Assessment not found', 'code' => 404];
    }

    $status = (string) ($assessment['status'] ?? '');
    if (!vrm_assessment_is_pending_approval_status($status)) {
        return ['success' => false, 'error' => 'Assessment is not pending approval', 'code' => 400];
    }

    $phase11Pending = ($status === 'PENDING_TEAM_LEADER_APPROVAL');

    // Phase 11.5: final TL approval is active TEAM_LEADER only (no admin/tprm bypass).
    if ($phase11Pending) {
        if (!function_exists('rbac_can_vrm_review_approval')) {
            require_once(realpath(__DIR__ . '/vrm_rbac.php'));
        }
        if (!rbac_can_vrm_review_approval($actor_id, $assessment)) {
            error_log('[VRM SECURITY] review_approval_denied ' . json_encode([
                'actor_id' => $actor_id,
                'assessment_id' => $assessment_id,
                'reason' => 'not_active_team_leader',
            ]));

            return ['success' => false, 'error' => 'Forbidden', 'code' => 403];
        }
    }

    if (!$phase11Pending) {
        vrm_seed_approval_steps($db, $assessment_id, $assessment);
    }
    $step = vrm_get_pending_approval_step($db, $assessment_id);
    if ($step === null) {
        return ['success' => false, 'error' => 'No pending approval step', 'code' => 400];
    }

    if (!$phase11Pending && !vrm_user_can_approve_step($actor_id, $assessment, $step)) {
        error_log('[VRM SECURITY] approval_step_denied ' . json_encode([
            'actor_id' => $actor_id,
            'assessment_id' => $assessment_id,
            'step_order' => (int) ($step['step_order'] ?? 0),
            'approver_role' => (string) ($step['approver_role'] ?? ''),
        ]));

        return ['success' => false, 'error' => 'Forbidden', 'code' => 403];
    }

    $comment_val = $comment !== null ? trim($comment) : '';
    $step_id = (int) $step['id'];
    $new_step_status = $is_reject ? VRM_STEP_REJECTED : VRM_STEP_APPROVED;

    $upd = mysqli_prepare(
        $db,
        'UPDATE vrm_approval_steps
         SET status = ?, approved_at = CURRENT_TIMESTAMP, comment = ?,
             approver_user_id = COALESCE(approver_user_id, ?),
             updated_at = CURRENT_TIMESTAMP
         WHERE id = ? AND status = \'PENDING\''
    );
    if ($upd === false) {
        return ['success' => false, 'error' => 'Failed to update step', 'code' => 500];
    }
    mysqli_stmt_bind_param($upd, 'ssii', $new_step_status, $comment_val, $actor_id, $step_id);
    if (!mysqli_stmt_execute($upd) || mysqli_stmt_affected_rows($upd) < 1) {
        mysqli_stmt_close($upd);

        return ['success' => false, 'error' => 'Failed to update approval step', 'code' => 500];
    }
    mysqli_stmt_close($upd);

    if (!function_exists('vrm_apply_team_lead_approval_decision')) {
        require_once(realpath(__DIR__ . '/vrm_assessment_approval.php'));
    }

    $role = vrm_approval_normalize_role((string) ($step['approver_role'] ?? ''));
    $reject_reason = $comment_val !== '' ? $comment_val : null;

    if ($is_reject) {
        // Reject remaining pending steps + assessment.
        mysqli_query(
            $db,
            "UPDATE vrm_approval_steps
             SET status = 'REJECTED', updated_at = CURRENT_TIMESTAMP
             WHERE assessment_id = {$assessment_id} AND status = 'PENDING'"
        );
        if (!vrm_apply_team_lead_approval_decision($db, $assessment_id, $actor_id, true, $reject_reason)) {
            return ['success' => false, 'error' => 'Failed to reject assessment', 'code' => 500];
        }

        return [
            'success' => true,
            'new_status' => 'Rejected',
            'step' => vrm_get_approval_step_by_id($db, $step_id) ?? $step,
        ];
    }

    $next = vrm_get_pending_approval_step($db, $assessment_id);
    if ($next === null) {
        $finalStatus = $phase11Pending ? 'FINAL_APPROVED' : 'Approved';
        // Final step — Approved / FINAL_APPROVED.
        if ($role === 'TEAM_LEAD' || $phase11Pending) {
            if (!vrm_apply_team_lead_approval_decision($db, $assessment_id, $actor_id, false)) {
                $safeFinal = $phase11Pending ? 'FINAL_APPROVED' : 'Approved';
                $fromIn = $phase11Pending
                    ? "'PENDING_TEAM_LEADER_APPROVAL'"
                    : "'Pending_Approval','Submitted'";
                mysqli_query(
                    $db,
                    "UPDATE vendor_risk_assessments
                     SET status = '{$safeFinal}', updated_at = CURRENT_TIMESTAMP
                     WHERE id = {$assessment_id}
                       AND status IN ({$fromIn})"
                );
            }
        } else {
            mysqli_query(
                $db,
                "UPDATE vendor_risk_assessments
                 SET status = 'Approved', updated_at = CURRENT_TIMESTAMP
                 WHERE id = {$assessment_id}
                   AND status IN ('Pending_Approval','Submitted')"
            );
        }

        if (!function_exists('vrm_sla_on_approval_completed')) {
            require_once(realpath(__DIR__ . '/vrm_assessment_sla.php'));
        }
        vrm_sla_on_approval_completed($db, $assessment_id);

        return [
            'success' => true,
            'new_status' => $finalStatus,
            'step' => vrm_get_approval_step_by_id($db, $step_id) ?? $step,
        ];
    }

    // Intermediate approval — keep Pending_Approval; sync legacy TL columns for compat only.
    if ($role === 'TEAM_LEAD') {
        vrm_sync_legacy_team_lead_approval_columns($db, $assessment_id, $actor_id);
    }

    return [
        'success' => true,
        'new_status' => 'Pending_Approval',
        'step' => vrm_get_approval_step_by_id($db, $step_id) ?? $step,
    ];
}

/**
 * @return array<string, mixed>|null
 */
function vrm_get_approval_step_by_id(mysqli $db, int $step_id): ?array
{
    if ($step_id <= 0 || !vrm_approval_steps_table_ready($db)) {
        return null;
    }
    $stmt = mysqli_prepare($db, 'SELECT * FROM vrm_approval_steps WHERE id = ? LIMIT 1');
    if ($stmt === false) {
        return null;
    }
    mysqli_stmt_bind_param($stmt, 'i', $step_id);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    mysqli_stmt_close($stmt);

    return $row ?: null;
}

/**
 * Legacy column sync (not source of truth).
 */
function vrm_sync_legacy_team_lead_approval_columns(mysqli $db, int $assessment_id, int $approver_id): void
{
    if ($assessment_id <= 0 || $approver_id <= 0) {
        return;
    }
    if (!function_exists('vrm_assessment_approval_schema_v2')) {
        require_once(realpath(__DIR__ . '/vrm_assessment_approval.php'));
    }
    if (vrm_assessment_approval_schema_v2($db)) {
        $stmt = mysqli_prepare(
            $db,
            'UPDATE vendor_risk_assessments
             SET team_lead_approved_by = COALESCE(team_lead_approved_by, ?),
                 team_lead_approved_at = COALESCE(team_lead_approved_at, CURRENT_TIMESTAMP),
                 updated_at = CURRENT_TIMESTAMP
             WHERE id = ?'
        );
        if ($stmt) {
            mysqli_stmt_bind_param($stmt, 'ii', $approver_id, $assessment_id);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
        }

        return;
    }
    if (function_exists('vrm_table_has_column')
        && vrm_table_has_column($db, 'vendor_risk_assessments', 'approved_by_team_lead')
    ) {
        $stmt = mysqli_prepare(
            $db,
            'UPDATE vendor_risk_assessments
             SET approved_by_team_lead = COALESCE(approved_by_team_lead, ?),
                 approval_date = COALESCE(approval_date, CURRENT_TIMESTAMP),
                 updated_at = CURRENT_TIMESTAMP
             WHERE id = ?'
        );
        if ($stmt) {
            mysqli_stmt_bind_param($stmt, 'ii', $approver_id, $assessment_id);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
        }
    }
}
