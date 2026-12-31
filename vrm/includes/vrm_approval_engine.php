<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/vrm_rbac.php'));
require_once(realpath(__DIR__ . '/vrm_assessment_approval.php'));
require_once(realpath(__DIR__ . '/vrm_approval_steps.php'));

/**
 * Ordered approval steps. Source of truth: vrm_approval_steps when present;
 * otherwise approval_matrix / default template (legacy columns are not SoT).
 *
 * @param array<string, mixed> $assessment Context from vrm_assessment_load_context()
 * @return array<int, array<string, mixed>>
 */
function vrm_get_approval_chain(array $assessment): array
{
    $mysqli = vrm_approval_engine_db();
    if ($mysqli === false) {
        return vrm_default_approval_chain($assessment);
    }

    $assessment_id = (int) ($assessment['id'] ?? 0);
    $status = (string) ($assessment['status'] ?? '');

    // Prefer persisted per-assessment steps (dynamic matrix).
    if ($assessment_id > 0 && vrm_approval_steps_table_ready($mysqli)) {
        $stored = vrm_list_approval_steps($mysqli, $assessment_id);
        if ($stored === []
            && function_exists('vrm_assessment_is_pending_approval_status')
            && vrm_assessment_is_pending_approval_status($status)
        ) {
            $stored = vrm_seed_approval_steps($mysqli, $assessment_id, $assessment);
        }
        if ($stored !== []) {
            $levels = vrm_approval_steps_to_chain($stored);
            $levels = vrm_enrich_chain_with_history($mysqli, $assessment_id, $levels);
            mysqli_close($mysqli);

            return $levels;
        }
    }

    $risk_level = (string) ($assessment['risk_level_band'] ?? 'any');
    $team_ids = $assessment['team_ids'] ?? [];
    $primary_team = !empty($team_ids) ? (int) $team_ids[0] : 0;

    if (!vrm_table_exists($mysqli, 'approval_matrix')) {
        $levels = vrm_default_approval_chain($assessment);
        $levels = vrm_enrich_chain_with_history($mysqli, $assessment_id, $levels);
        mysqli_close($mysqli);

        return $levels;
    }

    $levels = [];
    $bands = [$risk_level, 'any'];

    foreach ($bands as $band) {
        $steps = vrm_fetch_matrix_steps($mysqli, $primary_team, $band);
        if (!empty($steps)) {
            $levels = $steps;
            break;
        }
    }

    if (empty($levels)) {
        $levels = vrm_default_approval_chain($assessment);
    }

    $levels = vrm_normalize_approval_chain($levels);
    $levels = vrm_enrich_chain_with_history($mysqli, $assessment_id, $levels);
    mysqli_close($mysqli);

    return $levels;
}

/**
 * @return array<int, array<string, mixed>>
 */
function vrm_default_approval_chain(array $assessment): array
{
    $template = vrm_approval_step_template($assessment);
    $chain = [];
    foreach ($template as $step) {
        $role = vrm_approval_normalize_role((string) ($step['approver_role'] ?? 'TEAM_LEAD'));
        $chain[] = [
            'level' => (int) ($step['step_order'] ?? 1),
            'role_required' => $role,
            'user_id' => $step['approver_user_id'] ?? null,
            'label' => vrm_role_label($role),
            'status' => 'pending',
        ];
    }

    return $chain !== [] ? $chain : [
        ['level' => 1, 'role_required' => 'TEAM_LEAD', 'user_id' => null, 'label' => 'Team Leader', 'status' => 'pending'],
    ];
}

/**
 * Normalize multi-step chain: keep ordered unique levels; map role aliases.
 * Does not hard-collapse to TEAM_LEAD.
 *
 * @param array<int, array<string, mixed>> $steps
 * @return array<int, array<string, mixed>>
 */
function vrm_normalize_approval_chain(array $steps): array
{
    $normalized = [];
    $seen = [];
    foreach ($steps as $step) {
        $role = function_exists('vrm_approval_normalize_role')
            ? vrm_approval_normalize_role((string) ($step['role_required'] ?? ''))
            : (string) ($step['role_required'] ?? '');
        if ($role === '') {
            continue;
        }
        $level = (int) ($step['level'] ?? $step['step_order'] ?? 0);
        if ($level <= 0) {
            $level = count($normalized) + 1;
        }
        if (isset($seen[$level])) {
            continue;
        }
        $seen[$level] = true;
        $normalized[] = [
            'level' => $level,
            'role_required' => $role,
            'user_id' => $step['user_id'] ?? $step['approver_user_id'] ?? null,
            'label' => $step['label'] ?? vrm_role_label($role),
            'status' => $step['status'] ?? 'pending',
        ];
    }

    usort($normalized, static fn(array $a, array $b): int => ($a['level'] <=> $b['level']));

    return $normalized !== [] ? $normalized : vrm_default_approval_chain([]);
}

/**
 * @return mysqli|false
 */
function vrm_approval_engine_db()
{
    $db = @mysqli_connect(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int)DB_PORT);

    return $db ?: false;
}

/**
 * @return array<int, array<string, mixed>>
 */
function vrm_fetch_matrix_steps(mysqli $db, int $team_id, string $risk_level): array
{
    $risk_level = mysqli_real_escape_string($db, $risk_level);
    $team_clause = $team_id > 0
        ? "(team_id IS NULL OR team_id = {$team_id})"
        : 'team_id IS NULL';

    $sql = "SELECT level, role_required, user_id
            FROM approval_matrix
            WHERE module = 'vrm' AND is_active = 1 AND risk_level = '{$risk_level}' AND {$team_clause}
            ORDER BY level ASC";
    $q = mysqli_query($db, $sql);
    if (!$q) {
        return [];
    }

    $steps = [];
    while ($row = mysqli_fetch_assoc($q)) {
        $required = function_exists('vrm_approval_normalize_role')
            ? vrm_approval_normalize_role((string) $row['role_required'])
            : (string) $row['role_required'];
        if ($required === '' || !in_array($required, vrm_approval_allowed_roles(), true)) {
            continue;
        }
        $steps[] = [
            'level' => (int) $row['level'],
            'role_required' => $required,
            'user_id' => $row['user_id'] ? (int) $row['user_id'] : null,
            'label' => vrm_role_label($required),
        ];
    }

    return vrm_normalize_approval_chain($steps);
}

function vrm_role_label(string $role): string
{
    $canonical = function_exists('vrm_approval_normalize_role')
        ? vrm_approval_normalize_role($role)
        : (function_exists('rbac_unified_role_slug_for_api')
            ? rbac_unified_role_slug_for_api($role)
            : $role);

    $map = [
        'COORDINATOR' => 'Risk Coordinator',
        'RISK_COORDINATOR' => 'Risk Coordinator',
        'TEAM_LEAD' => 'Team Leader',
        'DEPARTMENT_HEAD' => 'Department Head',
        'CENTER_DIRECTOR' => 'Center Director',
        'GLOBAL_ADMIN' => 'Risk Committee',
        'RISK_MANAGER' => 'Risk Manager',
    ];

    return $map[$canonical] ?? $map[$role] ?? $role;
}

/**
 * @param array<int, array<string, mixed>> $chain
 * @return array<int, array<string, mixed>>
 */
function vrm_enrich_chain_with_history(mysqli $db, int $assessment_id, array $chain): array
{
    if (!vrm_table_exists($db, 'vrm_approval_history')) {
        return $chain;
    }

    $stmt = mysqli_prepare(
        $db,
        'SELECT h.approval_level, h.decision, h.approver_id, h.comment, h.decided_at,
                u.name AS approver_name
         FROM vrm_approval_history h
         LEFT JOIN `user` u ON u.value = h.approver_id
         WHERE h.assessment_id = ? ORDER BY h.approval_level, h.id'
    );
    if ($stmt === false) {
        return $chain;
    }
    mysqli_stmt_bind_param($stmt, 'i', $assessment_id);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $by_level = [];
    while ($row = mysqli_fetch_assoc($res)) {
        $lv = (int)$row['approval_level'];
        if (!isset($by_level[$lv]) || $row['decision'] === 'approved') {
            $by_level[$lv] = $row;
        }
    }
    mysqli_stmt_close($stmt);

    foreach ($chain as &$step) {
        $lv = (int) $step['level'];
        $step['history'] = $by_level[$lv] ?? null;
        // Preserve status from vrm_approval_steps when already set.
        $existing = strtolower((string) ($step['status'] ?? ''));
        if (in_array($existing, ['pending', 'approved', 'rejected', 'skipped'], true)) {
            // keep
        } elseif (!empty($step['history'])) {
            $step['status'] = $step['history']['decision'] === 'approved' ? 'approved' : $step['history']['decision'];
        } else {
            $step['status'] = 'pending';
        }
        // Normalize uppercase step statuses from DB.
        $step['status'] = strtolower((string) $step['status']);
    }
    unset($step);

    return $chain;
}

/**
 * Full approval history for UI (newest first).
 *
 * @return array<int, array<string, mixed>>
 */
function vrm_fetch_approval_history_list(mysqli $db, int $assessment_id): array
{
    if ($assessment_id <= 0 || !vrm_table_exists($db, 'vrm_approval_history')) {
        return [];
    }

    $sql = 'SELECT h.approval_level, h.decision, h.comment, h.decided_at, h.approver_id, u.name AS approver_name
            FROM vrm_approval_history h
            LEFT JOIN `user` u ON u.value = h.approver_id
            WHERE h.assessment_id = ?
            ORDER BY h.decided_at DESC, h.id DESC';
    $stmt = mysqli_prepare($db, $sql);
    if ($stmt === false) {
        return [];
    }
    mysqli_stmt_bind_param($stmt, 'i', $assessment_id);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $rows = [];
    while ($row = mysqli_fetch_assoc($res)) {
        $rows[] = $row;
    }
    mysqli_stmt_close($stmt);

    return $rows;
}

/**
 * Chain payload for approval UI: current level, permissions, history.
 *
 * @param array<string, mixed> $assessment
 * @return array<string, mixed>
 */
function vrm_approval_chain_ui_payload(int $user_id, array $assessment, mysqli $db): array
{
    $chain = vrm_get_approval_chain($assessment);
    $current_level = null;
    $next_step = null;

    foreach ($chain as $step) {
        $st = (string)($step['status'] ?? 'pending');
        if ($st === 'approved') {
            continue;
        }
        if ($st === 'rejected') {
            break;
        }
        $current_level = (int)$step['level'];
        $next_step = $step;
        break;
    }

    foreach ($chain as &$step) {
        $lv = (int)$step['level'];
        $step['can_approve'] = rbac_can_approve_vrm($user_id, $assessment, $lv);
        $step['can_reject'] = rbac_can_reject_vrm($user_id, $assessment, $lv);
    }
    unset($step);

    return [
        'chain' => $chain,
        'history' => vrm_fetch_approval_history_list($db, (int)($assessment['id'] ?? 0)),
        'current_level' => $current_level,
        'next_step' => $next_step,
        'user_pending_level' => vrm_user_pending_approval_level($user_id, $assessment),
    ];
}

/**
 * Current pending level for user, if any.
 */
/**
 * User previously acted on this assessment in vrm_approval_history (approved/rejected).
 */
function vrm_user_appears_in_approval_history(int $user_id, int $assessment_id): bool
{
    if ($user_id <= 0 || $assessment_id <= 0) {
        return false;
    }

    $mysqli = vrm_approval_engine_db();
    if ($mysqli === false || !vrm_table_exists($mysqli, 'vrm_approval_history')) {
        if ($mysqli !== false) {
            mysqli_close($mysqli);
        }

        return false;
    }

    $stmt = mysqli_prepare(
        $mysqli,
        'SELECT 1 FROM vrm_approval_history WHERE assessment_id = ? AND approver_id = ? LIMIT 1'
    );
    if ($stmt === false) {
        mysqli_close($mysqli);

        return false;
    }

    mysqli_stmt_bind_param($stmt, 'ii', $assessment_id, $user_id);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $found = $res && mysqli_fetch_assoc($res);
    mysqli_stmt_close($stmt);
    mysqli_close($mysqli);

    return (bool) $found;
}

function vrm_user_pending_approval_level(int $user_id, array $assessment): ?int
{
    $status = (string) ($assessment['status'] ?? '');
    if (!function_exists('vrm_assessment_is_pending_approval_status')) {
        require_once(realpath(__DIR__ . '/vrm_assessment_lifecycle.php'));
    }
    if (!vrm_assessment_is_pending_approval_status($status)) {
        return null;
    }

    $chain = vrm_get_approval_chain($assessment);
    foreach ($chain as $step) {
        $st = strtolower((string) ($step['status'] ?? 'pending'));
        if ($st !== 'pending') {
            continue;
        }
        $level = (int) ($step['level'] ?? 0);
        if ($level > 0 && rbac_can_approve_vrm($user_id, $assessment, $level)) {
            return $level;
        }

        return null;
    }

    return null;
}

/**
 * Resolve approval level from API input (numeric preferred; legacy names deprecated).
 */
function vrm_resolve_approval_level(mixed $raw, array $chain): int
{
    if (is_numeric($raw)) {
        $level = (int) $raw;
    } else {
        $level = vrm_legacy_level_to_int((string) $raw);
    }

    if ($level <= 0) {
        return 0;
    }

    foreach ($chain as $step) {
        if ((int) ($step['level'] ?? 0) === $level) {
            return $level;
        }
    }

    return 0;
}

/**
 * @deprecated Use vrm_resolve_approval_level(); maps legacy coordinator / team leader names.
 */
function vrm_legacy_level_to_int(string $legacy_level): int
{
    return match ($legacy_level) {
        'risk_coordinator', 'risk_coord', 'team_leader', 'team_lead' => VRM_APPROVAL_LEVEL_TEAM_LEAD,
        default => (int) $legacy_level > 0 ? (int) $legacy_level : 0,
    };
}

/**
 * Persist Team Lead approval decision on vendor_risk_assessments.
 */
function vrm_apply_approval_level_update(
    mysqli $db,
    int $assessment_id,
    int $level,
    int $approver_id,
    string $new_status,
    array $chain
): bool {
    if ($level <= 0 || $assessment_id <= 0 || $approver_id <= 0) {
        return false;
    }

    if ($new_status === 'Approved' || $new_status === 'Rejected') {
        if (function_exists('vrm_apply_approval_step_decision') && vrm_approval_steps_table_ready($db)) {
            $res = vrm_apply_approval_step_decision(
                $db,
                $assessment_id,
                $approver_id,
                $new_status === 'Rejected',
                null
            );

            return !empty($res['success']);
        }
        if ($new_status === 'Approved') {
            return vrm_apply_team_lead_approval_decision($db, $assessment_id, $approver_id, false);
        }

        return vrm_apply_team_lead_approval_decision($db, $assessment_id, $approver_id, true, null);
    }

    // Intermediate target status — caller updates steps separately.
    if ($new_status === 'Pending_Approval' || $new_status === 'Submitted') {
        return true;
    }

    return false;
}

/**
 * Clear legacy approval columns on reject (history retains audit trail).
 */
function vrm_clear_legacy_approval_columns(mysqli $db, int $assessment_id): bool
{
    if (vrm_assessment_approval_schema_v2($db)) {
        $query = "UPDATE vendor_risk_assessments
                  SET team_lead_approved_by = NULL, team_lead_approved_at = NULL,
                      updated_at = CURRENT_TIMESTAMP
                  WHERE id = ?";
    } elseif (vrm_table_has_column($db, 'vendor_risk_assessments', 'approved_by_team_lead')) {
        $query = "UPDATE vendor_risk_assessments
                  SET approved_by_risk_coord = NULL, approved_by_team_lead = NULL,
                      updated_at = CURRENT_TIMESTAMP
                  WHERE id = ?";
    } else {
        return true;
    }

    $stmt = mysqli_prepare($db, $query);
    if ($stmt === false) {
        return false;
    }
    mysqli_stmt_bind_param($stmt, 'i', $assessment_id);
    $ok = mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);

    return $ok;
}

/**
 * Record approval history row.
 */
function vrm_record_approval_history(
    mysqli $db,
    int $assessment_id,
    int $level,
    int $approver_id,
    string $decision,
    ?string $role_required = null,
    ?string $comment = null
): bool {
    if (!vrm_table_exists($db, 'vrm_approval_history')) {
        return false;
    }

    $role_required = $role_required ?? '';
    $comment = $comment ?? '';

    $stmt = mysqli_prepare(
        $db,
        'INSERT INTO vrm_approval_history
            (assessment_id, approval_level, role_required, approver_id, decision, comment, decided_at)
         VALUES (?, ?, ?, ?, ?, ?, NOW())'
    );
    if ($stmt === false) {
        return false;
    }
    mysqli_stmt_bind_param($stmt, 'iisiss', $assessment_id, $level, $role_required, $approver_id, $decision, $comment);
    $ok = mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);

    return $ok;
}

/**
 * Compute target status after approval at level.
 *
 * Lifecycle ENUM includes Assigned / Under_Review / Review_Completed / Pending_Approval.
 * Legacy Submitted is still accepted as pending. Intermediate approvals stay Pending_Approval.
 */
function vrm_status_after_level_approval(array $assessment, int $level, array $chain): string
{
    $max = 0;
    foreach ($chain as $step) {
        $max = max($max, (int) ($step['level'] ?? 0));
    }
    if ($level > 0 && $level >= $max) {
        return 'Approved';
    }

    return 'Pending_Approval';
}

/**
 * User names holding a scope role on assessment team(s).
 *
 * @param array<string, mixed> $assessment
 * @return list<string>
 */
function vrm_get_role_holder_names_for_assessment_teams(mysqli $db, array $assessment, string $role_required): array
{
    $team_ids = $assessment['team_ids'] ?? [];
    if (empty($team_ids) || !vrm_table_exists($db, 'role_scopes')) {
        return [];
    }

    if (!function_exists('rbac_unified_role_slug_variants')) {
        require_once realpath(__DIR__ . '/../../includes/rbac_unified.php');
    }

    $canonical = function_exists('rbac_unified_resolve_role_slug')
        ? rbac_unified_resolve_role_slug($role_required)
        : $role_required;
    $slugs = rbac_unified_role_slug_variants($canonical);
    if ($canonical === 'COORDINATOR' || $canonical === 'RISK_COORDINATOR') {
        $slugs = array_values(array_unique(array_merge(
            rbac_unified_role_slug_variants('RISK_COORDINATOR'),
            rbac_unified_role_slug_variants('COORDINATOR')
        )));
    }
    if ($canonical === 'TEAM_LEAD') {
        $slugs = array_values(array_unique(array_merge(
            rbac_unified_role_slug_variants('TEAM_LEAD'),
            rbac_unified_role_slug_variants('DEPARTMENT_HEAD')
        )));
    }

    $slug_in = implode(',', array_map(
        static fn ($s) => "'" . mysqli_real_escape_string($db, $s) . "'",
        $slugs
    ));
    $team_in = implode(',', array_map('intval', $team_ids));

    $sql = "SELECT DISTINCT u.name
            FROM role_scopes rs
            INNER JOIN roles r ON r.id = rs.role_id
            INNER JOIN `user` u ON u.value = rs.user_id
            WHERE r.slug IN ({$slug_in})
              AND rs.scope_type = 'TEAM'
              AND rs.team_id IN ({$team_in})
            ORDER BY u.name ASC";
    $q = mysqli_query($db, $sql);
    if (!$q) {
        return [];
    }

    $names = [];
    while ($row = mysqli_fetch_assoc($q)) {
        $n = trim((string) ($row['name'] ?? ''));
        if ($n !== '') {
            $names[] = $n;
        }
    }

    return $names;
}

/**
 * User IDs holding an approval role in the assessment's team scope.
 *
 * @return list<int>
 */
function vrm_get_role_holder_user_ids_for_assessment_teams(
    mysqli $db,
    array $assessment,
    string $role_required
): array {
    $team_ids = array_values(array_filter(array_map('intval', (array) ($assessment['team_ids'] ?? []))));
    if ($team_ids === [] || !vrm_table_exists($db, 'role_scopes')) {
        return [];
    }

    if (!function_exists('rbac_unified_role_slug_variants')) {
        require_once realpath(__DIR__ . '/../../includes/rbac_unified.php');
    }

    $canonical = rbac_unified_resolve_role_slug($role_required);
    $slugs = rbac_unified_role_slug_variants($canonical);
    $slug_in = implode(',', array_map(
        static fn (string $slug): string => "'" . mysqli_real_escape_string($db, $slug) . "'",
        $slugs
    ));
    $team_in = implode(',', $team_ids);

    $sql = "SELECT DISTINCT rs.user_id
              FROM role_scopes rs
              INNER JOIN roles r ON r.id = rs.role_id
              INNER JOIN `user` u ON u.value = rs.user_id AND u.enabled = 1
             WHERE r.slug IN ({$slug_in})
               AND rs.scope_type = 'TEAM'
               AND rs.team_id IN ({$team_in})";
    $result = mysqli_query($db, $sql);
    if ($result === false) {
        return [];
    }

    $ids = [];
    while ($row = mysqli_fetch_assoc($result)) {
        $id = (int) ($row['user_id'] ?? 0);
        if ($id > 0) {
            $ids[] = $id;
        }
    }

    return array_values(array_unique($ids));
}

/**
 * Display payload for one approval level (list / DataTables).
 *
 * @param array<int, array<string, mixed>> $chain
 * @return array{status:string, approver_name:?string, decided_at:?string, pending_names:list<string>, role_label:string}
 */
function vrm_build_approval_step_display(
    mysqli $db,
    array $assessment,
    array $chain,
    int $level,
    ?string $legacy_approver_name,
    int $legacy_approver_id
): array {
    $step = null;
    foreach ($chain as $s) {
        if ((int) ($s['level'] ?? 0) === $level) {
            $step = $s;
            break;
        }
    }

    if ($step === null) {
        return [
            'status' => 'not_required',
            'approver_name' => null,
            'decided_at' => null,
            'pending_names' => [],
            'role_label' => '',
        ];
    }

    $role_label = (string) ($step['label'] ?? vrm_role_label((string) ($step['role_required'] ?? '')));
    $hist = $step['history'] ?? null;
    $decision = $hist ? (string) ($hist['decision'] ?? '') : '';

    if ($decision === 'approved') {
        $name = trim((string) ($hist['approver_name'] ?? ''));
        if ($name === '' && $legacy_approver_name) {
            $name = trim($legacy_approver_name);
        }

        return [
            'status' => 'approved',
            'approver_name' => $name !== '' ? $name : null,
            'decided_at' => $hist['decided_at'] ?? null,
            'pending_names' => [],
            'role_label' => $role_label,
        ];
    }

    if ($decision === 'rejected') {
        $name = trim((string) ($hist['approver_name'] ?? ''));

        return [
            'status' => 'rejected',
            'approver_name' => $name !== '' ? $name : null,
            'decided_at' => $hist['decided_at'] ?? null,
            'pending_names' => [],
            'role_label' => $role_label,
        ];
    }

    if ($legacy_approver_id > 0 || ($legacy_approver_name !== null && trim($legacy_approver_name) !== '')) {
        return [
            'status' => 'approved',
            'approver_name' => trim((string) $legacy_approver_name),
            'decided_at' => null,
            'pending_names' => [],
            'role_label' => $role_label,
        ];
    }

    $pending = vrm_get_role_holder_names_for_assessment_teams(
        $db,
        $assessment,
        (string) ($step['role_required'] ?? '')
    );

    return [
        'status' => 'pending',
        'approver_name' => null,
        'decided_at' => null,
        'pending_names' => $pending,
        'role_label' => $role_label,
    ];
}

/**
 * Enrich assessment list row with approval user columns for workflow tables.
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function vrm_enrich_assessment_list_approval_fields(mysqli $db, array $row): array
{
    return vrm_enrich_assessment_approval_list_row($db, $row);
}
