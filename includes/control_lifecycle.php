<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once realpath(__DIR__ . '/functions_control_maturity.php');
require_once realpath(__DIR__ . '/ce_design_operating.php');

const CL_LIFECYCLE_DRAFT = 'draft';
const CL_LIFECYCLE_ACTIVE = 'active';
const CL_LIFECYCLE_DEPRECATED = 'deprecated';

const CL_SOURCE_MANUAL = 'manual';
const CL_SOURCE_QUICK_CREATE = 'quick_create';
const CL_SOURCE_IMPORTED = 'imported';

const CL_RCE_SOURCE_MANUAL = 'manual';
const CL_RCE_SOURCE_SUGGESTED = 'suggested';
const CL_RCE_SOURCE_INHERITED = 'inherited';

/**
 * Lifecycle pack enabled (strict DE/OCE separation).
 */
function control_lifecycle_test_override(?bool $enabled): void
{
    if ($enabled === null) {
        unset($GLOBALS['control_lifecycle_test_override']);
        return;
    }
    $GLOBALS['control_lifecycle_test_override'] = $enabled;
}

function control_lifecycle_enabled(): bool
{
    if (array_key_exists('control_lifecycle_test_override', $GLOBALS)) {
        return (bool) $GLOBALS['control_lifecycle_test_override'];
    }
    if (!function_exists('get_setting')) {
        return true;
    }
    $v = get_setting('control_lifecycle_enabled');
    if ($v === null || $v === '') {
        return true;
    }

    return $v === '1' || $v === 'true' || $v === 'yes';
}

function control_lifecycle_schema_ready(): bool
{
    return function_exists('table_exists')
        && table_exists('framework_controls')
        && function_exists('field_exists_in_table')
        && field_exists_in_table('lifecycle_status', 'framework_controls');
}

function control_lifecycle_rbac_can(string $action, ?int $user_id = null): bool
{
    $uid = $user_id ?? (int) ($_SESSION['uid'] ?? 0);
    if ($uid <= 0) {
        return false;
    }

    $map = [
        'control_create' => ['add_new_controls', 'control_create'],
        'control_edit' => ['modify_controls', 'control_edit'],
        'control_assign' => ['plan_mitigations', 'control_assign'],
    ];
    $keys = $map[$action] ?? [$action];

    foreach ($keys as $key) {
        if (function_exists('rbac_can') && rbac_can($uid, $key)) {
            return true;
        }
        if ($user_id === null && function_exists('api_rbac_can') && api_rbac_can($key)) {
            return true;
        }
        if ($uid === (int) ($_SESSION['uid'] ?? 0) && !empty($_SESSION[$key])) {
            return true;
        }
    }

    if (function_exists('rbac_user_has_role_slug')) {
        foreach (['GLOBAL_ADMIN', 'ADMIN', 'RISK_COORDINATOR'] as $role) {
            if (rbac_user_has_role_slug($uid, $role)) {
                return true;
            }
        }
    }

    return false;
}

function control_lifecycle_user_is_system_admin(?int $user_id = null): bool
{
    $uid = $user_id ?? (int) ($_SESSION['uid'] ?? 0);
    if ($uid <= 0) {
        return false;
    }

    if (function_exists('rbac_can') && rbac_can($uid, 'system_admin')) {
        return true;
    }

    return function_exists('rbac_user_has_role_slug')
        && (rbac_user_has_role_slug($uid, 'GLOBAL_ADMIN')
            || rbac_user_has_role_slug($uid, 'ADMIN'));
}

function control_lifecycle_pending_approval_role_name(): string
{
    return 'RISK_TEAM';
}

function control_lifecycle_pending_approval_level(): int
{
    return 1;
}

/**
 * Infer approval team from the control owner (controls have no team_id column).
 *
 * @param array<string, mixed> $control
 */
function control_lifecycle_pending_approval_team_id(array $control): int
{
    $owner_id = (int) ($control['control_owner'] ?? 0);
    if ($owner_id <= 0) {
        return 0;
    }

    if (!function_exists('org_structure_user_primary_team_id')) {
        require_once realpath(__DIR__ . '/org_structure.php');
    }

    $team_id = 0;
    if (function_exists('field_exists_in_table') && field_exists_in_table('team', 'user')) {
        try {
            $team_id = org_structure_user_primary_team_id($owner_id);
        } catch (Throwable $e) {
            $team_id = 0;
        }
    }
    if ($team_id > 0) {
        return $team_id;
    }

    if (function_exists('get_user_teams')) {
        if (!function_exists('db_open')) {
            require_once realpath(__DIR__ . '/functions.php');
        }
        $teams = get_user_teams($owner_id);
        if (is_array($teams)) {
            foreach ($teams as $candidate) {
                $candidate = (int) $candidate;
                if ($candidate > 0) {
                    return $candidate;
                }
            }
        }
    }

    return 0;
}

/**
 * Last-resort L1 approvers: all RISK_TEAM business-role members (non-leader_only).
 *
 * @return list<int>
 */
function control_lifecycle_risk_team_l1_rbac_fallback_user_ids(int $exclude_owner): array
{
    if (!function_exists('approval_business_role_id_by_name')) {
        require_once realpath(__DIR__ . '/approval_rule_engine.php');
    }

    $role_id = approval_business_role_id_by_name(control_lifecycle_pending_approval_role_name());
    if ($role_id <= 0 || !function_exists('approval_rule_fetch_user_ids_by_role')) {
        return [];
    }

    $user_ids = approval_rule_fetch_user_ids_by_role($role_id, 0);
    if ($exclude_owner > 0) {
        $user_ids = array_values(array_filter(
            $user_ids,
            static fn (int $uid): bool => $uid !== $exclude_owner
        ));
    }

    return $user_ids;
}

/**
 * Union of RISK_TEAM team leaders across all teams when owner team is unknown or has no leader.
 *
 * @return list<int>
 */
function control_lifecycle_collect_risk_team_l1_leader_user_ids(int $exclude_owner): array
{
    if (!function_exists('approval_business_role_id_by_name')) {
        require_once realpath(__DIR__ . '/approval_rule_engine.php');
    }

    $role_id = approval_business_role_id_by_name(control_lifecycle_pending_approval_role_name());
    if ($role_id <= 0 || !function_exists('table_exists') || !table_exists('team')) {
        return control_lifecycle_risk_team_l1_rbac_fallback_user_ids($exclude_owner);
    }

    $db = db_open();
    $stmt = $db->query('SELECT value FROM team');
    $team_ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    db_close($db);

    $user_ids = [];
    foreach ($team_ids as $team_id) {
        if ($team_id <= 0) {
            continue;
        }
        foreach (approval_rule_fetch_team_leader_user_ids($role_id, $team_id) as $uid) {
            $uid = (int) $uid;
            if ($uid > 0 && ($exclude_owner <= 0 || $uid !== $exclude_owner)) {
                $user_ids[$uid] = $uid;
            }
        }
    }

    $user_ids = array_values($user_ids);

    return $user_ids !== []
        ? $user_ids
        : control_lifecycle_risk_team_l1_rbac_fallback_user_ids($exclude_owner);
}

/**
 * L1 RISK_TEAM approvers for a control (leader_only — mirrors risk pending_approvals.php).
 *
 * @return list<int>
 */
function control_lifecycle_risk_team_l1_approver_user_ids(int $team_id, int $exclude_owner): array
{
    if (!function_exists('approval_business_role_id_by_name')) {
        require_once realpath(__DIR__ . '/approval_rule_engine.php');
    }

    $role_id = approval_business_role_id_by_name(control_lifecycle_pending_approval_role_name());
    if ($role_id <= 0) {
        return [];
    }

    if ($team_id > 0) {
        try {
            $user_ids = resolve_approvers_by_business_role($role_id, [
                'team_id' => $team_id,
                'owner' => $exclude_owner,
            ]);
            if ($user_ids !== []) {
                return $user_ids;
            }
        } catch (Throwable $e) {
            // Strict leader_only: fall through to global leader union below.
        }
    }

    return control_lifecycle_collect_risk_team_l1_leader_user_ids($exclude_owner);
}

/**
 * SoD: a control owner may track a pending control but may not approve it.
 *
 * @param array<string, mixed> $control
 */
function control_lifecycle_user_can_approve_control(array $control, ?int $user_id = null): bool
{
    $uid = $user_id ?? (int) ($_SESSION['uid'] ?? 0);
    if ($uid <= 0 || (int) ($control['control_owner'] ?? 0) === $uid) {
        return false;
    }

    if (control_lifecycle_user_is_system_admin($uid)) {
        return true;
    }

    return in_array($uid, control_lifecycle_pending_approver_user_ids($control), true);
}

/**
 * Pending-control inbox visibility: approvers see their work queue, owners see
 * submissions they are waiting on, and system admins retain oversight.
 *
 * @param array<string, mixed> $control
 */
function control_lifecycle_user_can_view_pending_control(array $control, ?int $user_id = null): bool
{
    $uid = $user_id ?? (int) ($_SESSION['uid'] ?? 0);
    if ($uid <= 0) {
        return false;
    }

    return (int) ($control['control_owner'] ?? 0) === $uid
        || control_lifecycle_user_is_system_admin($uid)
        || control_lifecycle_user_can_approve_control($control, $uid);
}

/**
 * Enabled users who may approve this pending control.
 *
 * @param array<string, mixed> $control
 * @return list<int>
 */
function control_lifecycle_pending_approver_user_ids(array $control): array
{
    $owner_id = (int) ($control['control_owner'] ?? 0);

    return control_lifecycle_risk_team_l1_approver_user_ids(
        control_lifecycle_pending_approval_team_id($control),
        $owner_id
    );
}

/**
 * Display label for governance approvers (mirrors risk pending_approvals.php).
 *
 * @param array<string, mixed> $control
 */
function control_lifecycle_pending_approver_label(array $control): string
{
    global $lang;

    $user_ids = control_lifecycle_pending_approver_user_ids($control);
    $level = control_lifecycle_pending_approval_level();
    if ($user_ids === []) {
        return $lang['ApprovalNoTeamLeaderAssigned'] ?? 'No team leader assigned';
    }

    if (!function_exists('risk_approval_format_approver_user_labels')) {
        require_once realpath(__DIR__ . '/risk_approval.php');
    }

    if (count($user_ids) > 5) {
        $label = risk_approval_format_approver_user_labels(array_slice($user_ids, 0, 3), $level);
        $extra = count($user_ids) - 3;

        return $label !== ''
            ? $label . ' +' . $extra
            : ('L' . $level . ' — ' . count($user_ids) . ' ' . ($lang['Approvers'] ?? 'Approvers'));
    }

    $label = risk_approval_format_approver_user_labels($user_ids, $level);

    return $label !== '' ? $label : '—';
}

/**
 * @return array<string, mixed>|null
 */
function control_lifecycle_load_definition(int $control_id): ?array
{
    if ($control_id <= 0) {
        return null;
    }

    $control = get_framework_control_by_id($control_id);
    if ($control === []) {
        return null;
    }

    if (control_lifecycle_schema_ready()) {
        $db = db_open();
        $stmt = $db->prepare(
            'SELECT lifecycle_status, governance_ready, completeness_score, definition_source, evidence_required
             FROM framework_controls WHERE id = :id AND deleted = 0 LIMIT 1'
        );
        $stmt->bindValue(':id', $control_id, PDO::PARAM_INT);
        $stmt->execute();
        $extra = $stmt->fetch(PDO::FETCH_ASSOC);
        db_close($db);
        if (is_array($extra)) {
            $control = array_merge($control, $extra);
        }
    }

    return $control;
}

/**
 * Completeness score 0–100 for governance readiness.
 *
 * @param array<string, mixed> $control
 */
function calculate_control_completeness(array $control): int
{
    $score = 0;

    $owner = (int) ($control['control_owner'] ?? 0);
    if ($owner > 0) {
        $score += 20;
    }

    $frequency = (int) ($control['desired_frequency'] ?? 0);
    if ($frequency > 0) {
        $score += 15;
    }

    if (!empty($control['evidence_required'])) {
        $score += 15;
    }

    $de = 0.0;
    if (function_exists('ce_design_get_control_percent')) {
        $de = ce_design_get_control_percent((int) ($control['id'] ?? 0));
    }
    if ($de <= 1e-6 && isset($control['ce_design_percent']) && is_numeric($control['ce_design_percent'])) {
        $de = (float) $control['ce_design_percent'];
        if ($de > 1.0) {
            $de /= 100.0;
        }
    }
    if ($de > 1e-6) {
        $score += 20;
    }

    $description = trim((string) ($control['description'] ?? ''));
    if ($description !== '' && strlen($description) > 10) {
        $score += 10;
    }

    $family = (int) ($control['family'] ?? 0);
    if ($family > 0) {
        $score += 10;
    }

    $type_ids = trim((string) ($control['control_type_ids'] ?? ''));
    if ($type_ids !== '') {
        $score += 10;
    }

    return max(0, min(100, $score));
}

/**
 * LEG-P2-04: Pure read-only completeness computation (ZERO DB writes; safe for GET requests).
 *
 * @param array<string, mixed> $control
 * @return array{completeness_score:int,governance_ready:bool}
 */
function control_lifecycle_compute_completeness(array $control): array
{
    $score = calculate_control_completeness($control);
    return [
        'completeness_score' => $score,
        'governance_ready' => $score >= 80,
    ];
}

/**
 * Persist completeness + governance_ready on framework_controls (explicit write commands only).
 *
 * @param array<string, mixed> $control
 */
function control_lifecycle_persist_completeness(int $control_id, array $control): array
{
    $score = calculate_control_completeness($control);
    $ready = $score >= 80;

    if ($control_id > 0 && control_lifecycle_schema_ready()) {
        $db = db_open();
        $stmt = $db->prepare(
            'UPDATE framework_controls
             SET completeness_score = :score, governance_ready = :ready
             WHERE id = :id AND deleted = 0'
        );
        $stmt->bindValue(':score', $score, PDO::PARAM_INT);
        $stmt->bindValue(':ready', $ready ? 1 : 0, PDO::PARAM_INT);
        $stmt->bindValue(':id', $control_id, PDO::PARAM_INT);
        $stmt->execute();
        db_close($db);
    }

    return [
        'completeness_score' => $score,
        'governance_ready' => $ready,
    ];
}

/**
 * Create draft definition (quick create path). NEVER creates OCE rows.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function control_lifecycle_quick_create(array $input): array
{
    global $lang;

    if (!control_lifecycle_rbac_can('control_create')) {
        return ['success' => false, 'error' => 'forbidden', 'message' => $lang['ControlQuickCreateForbidden'] ?? 'Forbidden'];
    }

    $name = trim((string) ($input['name'] ?? ''));
    if ($name === '') {
        return ['success' => false, 'error' => 'validation', 'message' => $lang['TheControlNameCannotBeEmpty'] ?? 'Name required'];
    }

    $de = null;
    if (isset($input['design_effectiveness']) && $input['design_effectiveness'] !== '' && is_numeric($input['design_effectiveness'])) {
        $de = (float) $input['design_effectiveness'];
        if ($de > 1.0 && $de <= 100.0) {
            $de = $de / 100.0;
        }
        $de = max(0.0, min(1.0, $de));
    }

    $owner = (int) ($input['control_owner'] ?? 0);
    $payload = [
        'short_name' => $name,
        'name' => $name,
        'description' => trim((string) ($input['description'] ?? $name)),
        'control_owner' => $owner > 0 ? $owner : 0,
    ];
    if ($de !== null) {
        $payload['design_effectiveness'] = $de;
    }

    $id = ce_p3_create_definition($payload);
    if ($id <= 0) {
        return ['success' => false, 'error' => 'create_failed', 'message' => $lang['ControlQuickCreateFailed'] ?? 'Create failed'];
    }

    if (control_lifecycle_schema_ready()) {
        $db = db_open();
        $stmt = $db->prepare(
            "UPDATE framework_controls
             SET lifecycle_status = 'draft',
                 definition_source = 'quick_create',
                 governance_ready = 0,
                 control_status = 1
             WHERE id = :id"
        );
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        db_close($db);
    }

    $def = control_lifecycle_load_definition($id) ?? ['id' => $id, 'short_name' => $name];
    $meta = control_lifecycle_persist_completeness($id, $def);

    require_once realpath(__DIR__ . '/notifications.php');
    $creator_id = (int) ($_SESSION['uid'] ?? 0);
    foreach (control_lifecycle_pending_approver_user_ids($def) as $approver_id) {
        if ($approver_id === $creator_id) {
            continue;
        }
        create_notification(
            $approver_id,
            'control_pending_approval',
            'Control awaiting L1 approval',
            sprintf('Control "%s" was quick-created and is awaiting your approval.', $name),
            '/governance/index.php?control_id=' . $id . '#controls-pending-approval-view',
            'high'
        );
    }

    return [
        'success' => true,
        'control_id' => $id,
        'control' => [
            'id' => $id,
            'name' => $name,
            'design_effectiveness' => $de,
            'lifecycle_status' => CL_LIFECYCLE_DRAFT,
            'governance_ready' => $meta['governance_ready'],
            'completeness_score' => $meta['completeness_score'],
        ],
        'warnings' => [
            $lang['ControlLifecycleNotEffectiveYet'] ?? 'Control created but not effective yet — OCE not set.',
            $lang['ControlLifecycleNoCeImpact'] ?? 'OCE not set → no risk reduction until effectiveness is assigned.',
        ],
    ];
}

/**
 * Seed risk_control_effectiveness with OCE=0 (never copy DE).
 */
function control_lifecycle_seed_rce_zero(int $internal_risk_id, int $control_id, string $status = 'current'): bool
{
    if ($internal_risk_id <= 0 || $control_id <= 0 || !table_exists('risk_control_effectiveness')) {
        return false;
    }

    if (!function_exists('ce_autofill_get_existing_row')) {
        require_once realpath(__DIR__ . '/ce_autofill.php');
    }
    if (ce_autofill_get_existing_row($internal_risk_id, $control_id, $status) !== null) {
        return false;
    }

    $status = ($status === 'planned') ? 'planned' : 'current';
    $seen = [];

    return ce_upsert_control_effectiveness(
        $internal_risk_id,
        $control_id,
        0.0,
        0.0,
        $status,
        $seen,
        null,
        null,
        CL_RCE_SOURCE_MANUAL,
        CL_RCE_SOURCE_MANUAL,
        CL_RCE_SOURCE_MANUAL,
        null,
        null,
        null,
        null,
        null,
        null,
        $status === 'current' ? 0.0 : null,
        $status === 'planned' ? 0.0 : null,
        true
    );
}

/**
 * Add control to risk: link mitigation + zero OCE row.
 *
 * @return array<string, mixed>
 */
function control_lifecycle_add_control_to_risk(int $display_risk_id, int $control_id, string $status = 'current'): array
{
    global $lang;

    if (!control_lifecycle_rbac_can('control_assign')) {
        return ['success' => false, 'error' => 'forbidden'];
    }

    $internal_id = get_internal_risk_id($display_risk_id);
    if ($internal_id <= 0 || $control_id <= 0) {
        return ['success' => false, 'error' => 'validation'];
    }

    $def = control_lifecycle_load_definition($control_id);
    if ($def === null) {
        return ['success' => false, 'error' => 'control_not_found'];
    }

    if (!function_exists('ce_mitigation_ensure_record')) {
        require_once realpath(__DIR__ . '/ce_mitigation_controls_ui.php');
    }
    $mitigation_id = ce_mitigation_ensure_record($internal_id);
    if ($mitigation_id <= 0) {
        return ['success' => false, 'error' => 'no_mitigation'];
    }

    $existing = [];
    if (function_exists('ce_ui_load_control_ids_from_mitigation')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring_ui.php');
        $existing = ce_ui_load_control_ids_from_mitigation($mitigation_id);
    }
    $ids = array_values(array_unique(array_merge($existing, [$control_id])));

    if (function_exists('save_mitigation_controls') && save_mitigation_controls($mitigation_id, $ids, []) === false) {
        return ['success' => false, 'error' => 'link_failed'];
    }

    $seeded_new = control_lifecycle_seed_rce_zero($internal_id, $control_id, $status);

    if (!function_exists('ce_incremental_get_rce_oce')) {
        require_once realpath(__DIR__ . '/ce_incremental.php');
    }
    if (ce_incremental_enabled()) {
        if ($seeded_new) {
            ce_incremental_update($internal_id, null, null, 0.0, 0.0, ['status' => $status]);
        }
    } elseif (function_exists('persist_risk_scores_from_ce')) {
        persist_risk_scores_from_ce($display_risk_id);
    }

    $warnings = [
        $lang['ControlLifecycleNoOceWarning'] ?? 'Control has no operational effectiveness yet.',
        $lang['ControlLifecycleNoCeImpact'] ?? 'OCE not set → no risk reduction.',
    ];
    if (($def['lifecycle_status'] ?? CL_LIFECYCLE_ACTIVE) === CL_LIFECYCLE_DRAFT) {
        $warnings[] = $lang['ControlLifecycleDraftWarning'] ?? 'Control is still in draft governance status.';
    }

    return [
        'success' => true,
        'risk_id' => $display_risk_id,
        'control_id' => $control_id,
        'OCE_L' => 0.0,
        'OCE_I' => 0.0,
        'warnings' => $warnings,
        'lifecycle_status' => (string) ($def['lifecycle_status'] ?? CL_LIFECYCLE_ACTIVE),
    ];
}

/**
 * Update OCE on risk (manual application layer).
 *
 * @return array<string, mixed>
 */
function control_lifecycle_update_oce(
    int $display_risk_id,
    int $control_id,
    float $oce_l,
    float $oce_i,
    string $status = 'current'
): array {
    if (!control_lifecycle_rbac_can('control_assign')) {
        return ['success' => false, 'error' => 'forbidden'];
    }

    $internal_id = get_internal_risk_id($display_risk_id);
    if ($internal_id <= 0 || $control_id <= 0) {
        return ['success' => false, 'error' => 'validation'];
    }

    $oce_l = max(0.0, min(1.0, $oce_l));
    $oce_i = max(0.0, min(1.0, $oce_i));
    if ($oce_l > 1.0 && $oce_l <= 100.0) {
        $oce_l /= 100.0;
    }
    if ($oce_i > 1.0 && $oce_i <= 100.0) {
        $oce_i /= 100.0;
    }

    $status = ($status === 'planned') ? 'planned' : 'current';

    // GOV-CM-01: Block legacy OCE override on CM-managed RCE rows
    if (!function_exists('ce_rce_is_cm_managed')) {
        require_once __DIR__ . '/ce_risk_scoring.php';
    }
    $chkDb = db_open();
    $isCmOwned = ce_rce_is_cm_managed($chkDb, $internal_id, $control_id, $status, false);
    db_close($chkDb);
    if ($isCmOwned) {
        return ['success' => false, 'error' => 'cm_managed_readonly', 'message' => 'Managed by Control Management'];
    }

    $existing_oce = null;
    if (!function_exists('ce_incremental_get_rce_oce')) {
        require_once realpath(__DIR__ . '/ce_incremental.php');
    }
    $existing_oce = ce_incremental_get_rce_oce($internal_id, $control_id, $status);

    $seen = [];
    $ok = ce_upsert_control_effectiveness(
        $internal_id,
        $control_id,
        $oce_l,
        $oce_i,
        $status,
        $seen,
        null,
        null,
        CL_RCE_SOURCE_MANUAL,
        CL_RCE_SOURCE_MANUAL,
        CL_RCE_SOURCE_MANUAL,
        null,
        null,
        null,
        null,
        null,
        null,
        $status === 'current' ? max($oce_l, $oce_i) : null,
        $status === 'planned' ? max($oce_l, $oce_i) : null,
        false
    );

    if (!$ok) {
        return ['success' => false, 'error' => 'save_failed'];
    }

    if (function_exists('field_exists_in_table') && field_exists_in_table('last_assessed_by', 'risk_control_effectiveness')) {
        $uid = (int) ($_SESSION['uid'] ?? 0);
        $db = db_open();
        $cmGuardSql = function_exists('ce_rce_cm_guard_sql') ? ce_rce_cm_guard_sql() : '';
        $stmt = $db->prepare(
            "UPDATE risk_control_effectiveness
             SET last_assessed_by = :uid, last_assessed_at = NOW(), ce_source = 'manual'
             WHERE risk_id = :rid AND control_id = :cid AND status = :status{$cmGuardSql}"
        );
        $stmt->bindValue(':uid', $uid > 0 ? $uid : null, $uid > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
        $stmt->bindValue(':rid', $internal_id, PDO::PARAM_INT);
        $stmt->bindValue(':cid', $control_id, PDO::PARAM_INT);
        $stmt->bindValue(':status', $status, PDO::PARAM_STR);
        $stmt->execute();
        db_close($db);
    }

    if (!function_exists('ce_incremental_get_rce_oce')) {
        require_once realpath(__DIR__ . '/ce_incremental.php');
    }
    if (ce_incremental_enabled()) {
        $old_l = $existing_oce !== null ? (float) ($existing_oce['effectiveness_likelihood'] ?? 0) : null;
        $old_i = $existing_oce !== null ? (float) ($existing_oce['effectiveness_impact'] ?? 0) : null;
        ce_incremental_update($internal_id, $old_l, $old_i, $oce_l, $oce_i, ['status' => $status]);
    } elseif (function_exists('persist_risk_scores_from_ce')) {
        persist_risk_scores_from_ce($display_risk_id);
    }

    return [
        'success' => true,
        'OCE_L' => $oce_l,
        'OCE_I' => $oce_i,
        'risk_id' => $display_risk_id,
        'control_id' => $control_id,
    ];
}

/**
 * Governance metadata update + completeness recalc.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function control_lifecycle_update_governance(int $control_id, array $input): array
{
    global $lang;

    if (!control_lifecycle_rbac_can('control_edit')) {
        return ['success' => false, 'error' => 'forbidden'];
    }

    if ($control_id <= 0) {
        return ['success' => false, 'error' => 'validation'];
    }

    $def = control_lifecycle_load_definition($control_id);
    if ($def === null) {
        return ['success' => false, 'error' => 'not_found'];
    }

    if (function_exists('update_framework_control')) {
        require_once realpath(__DIR__ . '/governance.php');
        update_framework_control($control_id, $input);
    }

    $fresh = control_lifecycle_load_definition($control_id) ?? $def;
    $meta = control_lifecycle_persist_completeness($control_id, array_merge($fresh, $input));

    if ($meta['governance_ready'] && control_lifecycle_schema_ready()) {
        $db = db_open();
        $stmt = $db->prepare(
            "UPDATE framework_controls SET lifecycle_status = 'active' WHERE id = :id AND lifecycle_status = 'draft'"
        );
        $stmt->bindValue(':id', $control_id, PDO::PARAM_INT);
        $stmt->execute();
        db_close($db);
    }

    return [
        'success' => true,
        'control_id' => $control_id,
        'completeness_score' => $meta['completeness_score'],
        'governance_ready' => $meta['governance_ready'],
        'message' => $meta['governance_ready']
            ? ($lang['ControlLifecycleGovernanceReady'] ?? 'Control is governance-ready.')
            : ($lang['ControlLifecycleGovernanceNotReady'] ?? 'Control is not governance-ready yet.'),
    ];
}

/**
 * Suggest OCE hook — NEVER auto-applied. Phase 2-ready.
 *
 * @return array<string, mixed>
 */
function suggest_OCE(int $control_id, ?int $internal_risk_id = null, string $status = 'current'): array
{
    if (!function_exists('ce_suggest_oce')) {
        require_once realpath(__DIR__ . '/ce_control_suggestion_engine.php');
    }

    $risk_id = $internal_risk_id ?? 0;
    if ($risk_id > 0 && function_exists('ce_suggest_oce')) {
        $s = ce_suggest_oce($control_id, $risk_id, $status);

        return [
            'OCE_L' => (float) ($s['CE_L'] ?? $s['suggested_CE_L'] ?? 0),
            'OCE_I' => (float) ($s['CE_I'] ?? $s['suggested_CE_I'] ?? 0),
            'confidence' => (float) ($s['confidence'] ?? 0.6),
            'explanation' => $s['explanation'] ?? [],
            'source' => 'suggestion_hook',
            'auto_apply' => false,
        ];
    }

    $de_info = function_exists('ce_suggest_resolve_de')
        ? ce_suggest_resolve_de($control_id, $status)
        : ['de' => ce_design_get_control_percent($control_id), 'de_l' => 0.5, 'de_i' => 0.5];
    $de = (float) ($de_info['de'] ?? 0.5);
    $factor_l = 0.85;
    $factor_i = 0.75;

    return [
        'OCE_L' => round(max(0.0, min($de_info['de_l'] ?? $de, $de * $factor_l)), 4),
        'OCE_I' => round(max(0.0, min($de_info['de_i'] ?? $de, $de * $factor_i)), 4),
        'confidence' => 0.6,
        'explanation' => ['Suggested from DE with conservative factors — not applied automatically.'],
        'source' => 'suggestion_hook',
        'auto_apply' => false,
    ];
}

/**
 * Row-level validation flags for UI.
 *
 * @param array<string, mixed> $row
 * @return array{oce_missing: bool, draft: bool, de_without_oce: bool, messages: string[]}
 */
function control_lifecycle_validate_row(array $row, ?array $definition = null): array
{
    global $lang;

    $oce_l = (float) ($row['ce_l'] ?? $row['oce_l'] ?? $row['effectiveness_likelihood'] ?? 0);
    $oce_i = (float) ($row['ce_i'] ?? $row['oce_i'] ?? $row['effectiveness_impact'] ?? 0);
    $de = (float) ($row['de'] ?? 0);

    $oce_missing = ($oce_l <= 1e-6 && $oce_i <= 1e-6);
    $draft = ($definition['lifecycle_status'] ?? '') === CL_LIFECYCLE_DRAFT;
    $de_without_oce = ($de > 1e-6 && $oce_missing);

    $messages = [];
    if ($oce_missing) {
        $messages[] = $lang['ControlLifecycleNoCeImpact'] ?? 'OCE not set → no risk reduction.';
    }
    if ($draft) {
        $messages[] = $lang['ControlLifecycleDraftWarning'] ?? 'Control is in draft status.';
    }
    if ($de_without_oce) {
        $messages[] = $lang['ControlLifecycleDeWithoutOce'] ?? 'DE is set but OCE is missing on this risk.';
    }

    return [
        'oce_missing' => $oce_missing,
        'draft' => $draft,
        'de_without_oce' => $de_without_oce,
        'messages' => $messages,
    ];
}

/**
 * Draft controls awaiting governance approval (Quick Create and other drafts).
 *
 * @return array<int, array<string, mixed>>
 */
function control_lifecycle_list_pending_approvals(string $name_filter = '', ?int $user_id = null): array
{
    if (!control_lifecycle_schema_ready()) {
        return [];
    }

    $has_source = function_exists('field_exists_in_table')
        && field_exists_in_table('definition_source', 'framework_controls');

    $db = db_open();
    $sql = "
        SELECT t1.*,
               t2.name AS control_class_name,
               t6.name AS control_owner_name,
               t7.name AS control_maturity_name
        FROM framework_controls t1
        LEFT JOIN control_class t2 ON t1.control_class = t2.value
        LEFT JOIN user t6 ON t1.control_owner = t6.value
        LEFT JOIN control_maturity t7 ON t1.control_maturity = t7.value
        WHERE t1.deleted = 0
          AND t1.lifecycle_status = :status
    ";
    if ($has_source) {
        // Quick Create from Mitigation / Target Risk only.
        $sql .= " AND t1.definition_source = 'quick_create'";
    }
    $sql .= ' ORDER BY t1.id DESC';

    $stmt = $db->prepare($sql);
    $stmt->bindValue(':status', CL_LIFECYCLE_DRAFT, PDO::PARAM_STR);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    db_close($db);

    $uid = $user_id ?? (int) ($_SESSION['uid'] ?? 0);
    $rows = array_values(array_filter($rows, static function (array $row) use ($uid): bool {
        return control_lifecycle_user_can_view_pending_control($row, $uid);
    }));

    $name_filter = trim($name_filter);
    if ($name_filter !== '') {
        $rows = array_values(array_filter($rows, static function (array $row) use ($name_filter): bool {
            return stripos((string) ($row['short_name'] ?? ''), $name_filter) !== false
                || stripos((string) ($row['long_name'] ?? ''), $name_filter) !== false;
        }));
    }

    foreach ($rows as &$row) {
        $meta = control_lifecycle_persist_completeness((int) ($row['id'] ?? 0), $row);
        $row['completeness_score'] = $meta['completeness_score'];
        $row['governance_ready'] = $meta['governance_ready'];
        $row['pending_approver_label'] = control_lifecycle_pending_approver_label($row);
    }
    unset($row);

    return $rows;
}

function control_lifecycle_pending_approvals_count(?int $user_id = null): int
{
    if (!control_lifecycle_schema_ready()) {
        return 0;
    }

    $has_source = function_exists('field_exists_in_table')
        && field_exists_in_table('definition_source', 'framework_controls');
    $db = db_open();
    $sql = 'SELECT id, control_owner FROM framework_controls
            WHERE deleted = 0 AND lifecycle_status = :status';
    if ($has_source) {
        $sql .= " AND definition_source = 'quick_create'";
    }
    $stmt = $db->prepare($sql);
    $stmt->bindValue(':status', CL_LIFECYCLE_DRAFT, PDO::PARAM_STR);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    db_close($db);

    $uid = $user_id ?? (int) ($_SESSION['uid'] ?? 0);

    return count(array_filter($rows, static function (array $row) use ($uid): bool {
        return control_lifecycle_user_can_view_pending_control($row, $uid);
    }));
}

/**
 * Approve a draft control for catalog use (full fields may be supplied via $input).
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function control_lifecycle_approve_control(int $control_id, array $input = []): array
{
    global $lang;

    if ($control_id <= 0 || !control_lifecycle_schema_ready()) {
        return ['success' => false, 'error' => 'validation', 'message' => $lang['InvalidRequest'] ?? 'Invalid request'];
    }

    $def = control_lifecycle_load_definition($control_id);
    if ($def === null) {
        return ['success' => false, 'error' => 'not_found', 'message' => $lang['ControlNotFound'] ?? 'Control not found'];
    }

    if (!control_lifecycle_user_can_approve_control($def)) {
        $owner_id = (int) ($def['control_owner'] ?? 0);
        $uid = (int) ($_SESSION['uid'] ?? 0);
        if ($owner_id > 0 && $owner_id === $uid) {
            return [
                'success' => false,
                'error' => 'separation_of_duties',
                'message' => $lang['ControlPendingOwnerCannotApprove']
                    ?? 'You cannot approve a control that you own.',
            ];
        }

        return ['success' => false, 'error' => 'forbidden', 'message' => $lang['NoPermission'] ?? 'Forbidden'];
    }

    $status = (string) ($def['lifecycle_status'] ?? CL_LIFECYCLE_ACTIVE);
    if ($status !== CL_LIFECYCLE_DRAFT) {
        return [
            'success' => false,
            'error' => 'not_pending',
            'message' => $lang['ControlPendingAlreadyApproved'] ?? 'This control is not pending approval.',
        ];
    }

    // Drop CSRF / meta keys — never pass them into update_framework_control().
    foreach (array_keys($input) as $key) {
        $k = (string) $key;
        if ($k === '' || $k[0] === '_' || stripos($k, 'csrf') !== false) {
            unset($input[$key]);
        }
    }
    unset($input['control_id'], $input['id']);

    if ($input !== [] && function_exists('update_framework_control')) {
        require_once realpath(__DIR__ . '/governance.php');
        // Signature is update_framework_control($control_id, $control).
        update_framework_control($control_id, $input);
    }

    $db = db_open();
    $stmt = $db->prepare(
        "UPDATE framework_controls
         SET lifecycle_status = :active,
             governance_ready = 1
         WHERE id = :id AND deleted = 0 AND lifecycle_status = :draft"
    );
    $stmt->bindValue(':active', CL_LIFECYCLE_ACTIVE, PDO::PARAM_STR);
    $stmt->bindValue(':draft', CL_LIFECYCLE_DRAFT, PDO::PARAM_STR);
    $stmt->bindValue(':id', $control_id, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);

    $fresh = control_lifecycle_load_definition($control_id) ?? $def;
    if ((string) ($fresh['lifecycle_status'] ?? '') !== CL_LIFECYCLE_ACTIVE) {
        return [
            'success' => false,
            'error' => 'approve_failed',
            'message' => $lang['ControlPendingApproveFailed'] ?? 'Could not approve control.',
        ];
    }

    $meta = control_lifecycle_persist_completeness($control_id, $fresh);

    // Keep governance_ready=1 after approve even when completeness < 80.
    $db = db_open();
    $stmt = $db->prepare(
        'UPDATE framework_controls SET governance_ready = 1, lifecycle_status = :active
         WHERE id = :id AND deleted = 0'
    );
    $stmt->bindValue(':active', CL_LIFECYCLE_ACTIVE, PDO::PARAM_STR);
    $stmt->bindValue(':id', $control_id, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);

    if (!function_exists('notification_mark_actioned_for_reference')) {
        $notif = realpath(__DIR__ . '/notifications.php');
        if ($notif && is_readable($notif)) {
            require_once $notif;
        }
    }
    if (function_exists('notification_mark_actioned_for_reference')) {
        notification_mark_actioned_for_reference('control', $control_id);
    }

    return [
        'success' => true,
        'control_id' => $control_id,
        'lifecycle_status' => CL_LIFECYCLE_ACTIVE,
        'governance_ready' => true,
        'completeness_score' => $meta['completeness_score'],
        'message' => $lang['ControlPendingApproved'] ?? 'Control approved successfully.',
    ];
}

/**
 * Catalog lists should hide Quick Create drafts (those live under Pending Approval).
 *
 * @param array<int, array<string, mixed>> $controls
 * @return array<int, array<string, mixed>>
 */
function control_lifecycle_exclude_pending_drafts(array $controls): array
{
    if (!control_lifecycle_schema_ready()) {
        return $controls;
    }

    return array_values(array_filter($controls, static function (array $control): bool {
        return (string) ($control['lifecycle_status'] ?? CL_LIFECYCLE_ACTIVE) !== CL_LIFECYCLE_DRAFT;
    }));
}

/**
 * Governance form completeness badge (HTML fragment).
 */
function control_lifecycle_render_governance_badge(int $control_id): void
{
    global $lang, $escaper;

    if ($control_id <= 0 || !control_lifecycle_schema_ready()) {
        return;
    }

    $def = control_lifecycle_load_definition($control_id);
    if ($def === null) {
        return;
    }

    $meta = control_lifecycle_persist_completeness($control_id, $def);
    $score = (int) ($meta['completeness_score'] ?? 0);
    $ready = !empty($meta['governance_ready']);
    $status = (string) ($def['lifecycle_status'] ?? CL_LIFECYCLE_ACTIVE);
    $ready_label = $ready
        ? ($lang['ControlLifecycleReady'] ?? 'Governance Ready')
        : ($lang['ControlLifecycleNotReady'] ?? 'Not Ready');
    $status_label = $lang['ControlLifecycleStatus_' . $status] ?? ucfirst($status);

    echo "
    <div class='alert alert-light border control-lifecycle-governance-badge mb-3' data-control-id='" . $escaper->escapeHtml((string) $control_id) . "'>
        <div class='d-flex flex-wrap align-items-center gap-3'>
            <div>
                <span class='text-muted small'>" . $escaper->escapeHtml($lang['ControlLifecycleCompleteness'] ?? 'Completeness') . "</span>
                <div class='fw-semibold'>" . $escaper->escapeHtml((string) $score) . "%</div>
            </div>
            <div>
                <span class='badge " . ($ready ? 'bg-success' : 'bg-secondary') . "'>" . $escaper->escapeHtml($ready_label) . "</span>
            </div>
            <div>
                <span class='text-muted small'>" . $escaper->escapeHtml($lang['ControlLifecycleStatus'] ?? 'Lifecycle') . "</span>
                <div>" . $escaper->escapeHtml($status_label) . "</div>
            </div>
        </div>
    </div>
    ";
}
