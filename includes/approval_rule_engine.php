<?php


require_once(realpath(__DIR__ . '/risk_id_helper.php'));
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Configuration-driven approval rule engine (decoupled from risk lifecycle status).
 */

const RISK_APPROVAL_CHAIN_STATUS_WAITING = 'waiting';
const RISK_APPROVAL_CHAIN_STATUS_PENDING = 'pending';
const RISK_APPROVAL_CHAIN_STATUS_APPROVED = 'approved';
const RISK_APPROVAL_CHAIN_STATUS_REJECTED = 'rejected';
const RISK_APPROVAL_CHAIN_STATUS_SKIPPED = 'skipped';

/**
 * Raised when leader_only role resolution finds no team leader (strict mode).
 */
class ApprovalRuleResolutionException extends RuntimeException
{
}

function approval_rule_config(): array
{
    static $config = null;

    if ($config === null) {
        $path = realpath(__DIR__ . '/../config/approval.php');
        $config = ($path && is_readable($path)) ? (require $path) : [];
        if (!is_array($config)) {
            $config = [];
        }
    }

    return $config;
}

function approval_rules_table_ready(): bool
{
    static $ready = null;

    if ($ready === null) {
        $ready = function_exists('table_exists') && table_exists('approval_rules');
    }

    return $ready;
}

function risk_approvals_table_ready(): bool
{
    static $ready = null;

    if ($ready === null) {
        $ready = function_exists('table_exists') && table_exists('risk_approvals');
    }

    return $ready;
}

function approval_rule_logs_table_ready(): bool
{
    static $ready = null;

    if ($ready === null) {
        $ready = function_exists('table_exists') && table_exists('approval_rule_logs');
    }

    return $ready;
}

function approval_rule_engine_enabled(): bool
{
    return approval_rules_table_ready() && risk_approvals_table_ready();
}

function approval_rule_levels_table_ready(): bool
{
    static $ready = null;

    if ($ready === null) {
        $ready = function_exists('table_exists') && table_exists('approval_rule_levels');
    }

    return $ready;
}

function approval_business_role_team_assignments_table_ready(): bool
{
    static $ready = null;

    if ($ready === null) {
        $ready = function_exists('table_exists') && table_exists('user_business_role_team_assignments');
    }

    return $ready;
}

/**
 * Config-driven resolution mode for a business role name (e.g. RISK_TEAM → leader_only).
 */
function approval_business_role_resolution_mode(?array $role_row): string
{
    if (empty($role_row['role_name'])) {
        return 'all_members';
    }

    $config = approval_rule_config();
    $modes = $config['role_resolution'] ?? [];
    $role_name = strtoupper(trim((string)$role_row['role_name']));

    foreach ($modes as $configured_name => $mode) {
        if (strtoupper(trim((string)$configured_name)) === $role_name) {
            return (string)$mode;
        }
    }

    return 'all_members';
}

function approval_business_role_uses_leader_only(?array $role_row): bool
{
    return approval_business_role_resolution_mode($role_row) === 'leader_only';
}

function approval_rule_leader_only_strict(): bool
{
    $config = approval_rule_config();

    return !empty($config['leader_only_strict']);
}

/**
 * User ids from per-team assignments (user_business_role_team_assignments).
 *
 * @return int[]
 */
function approval_rule_fetch_team_role_assignment_user_ids(
    int $business_role_id,
    int $team_id,
    string $position = 'leader'
): array {
    if ($business_role_id <= 0 || $team_id <= 0 || !approval_business_role_team_assignments_table_ready()) {
        return [];
    }

    $position = strtolower(trim($position));
    if ($position === '') {
        $position = 'leader';
    }

    $db = db_open();
    $stmt = $db->prepare(
        "SELECT DISTINCT ubra.user_id
         FROM user_business_role_team_assignments ubra
         INNER JOIN user u ON u.value = ubra.user_id AND u.enabled = 1
         WHERE ubra.business_role_id = :role_id
           AND ubra.team_id = :team_id
           AND ubra.position = :position"
    );
    $stmt->bindParam(':role_id', $business_role_id, PDO::PARAM_INT);
    $stmt->bindParam(':team_id', $team_id, PDO::PARAM_INT);
    $stmt->bindParam(':position', $position, PDO::PARAM_STR);
    $stmt->execute();
    $user_ids = array_values(array_unique(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [])));
    db_close($db);

    return $user_ids;
}

/**
 * Enforce leader_only resolution outcome (strict = no member fallback).
 *
 * @return int[]
 * @throws ApprovalRuleResolutionException
 */
function approval_rule_finalize_leader_only_approvers(
    array $role_row,
    array $context,
    array $user_ids
): array {
    if (!approval_business_role_uses_leader_only($role_row)) {
        return $user_ids;
    }

    if (!empty($user_ids)) {
        return $user_ids;
    }

    $team_id = (int)($context['team_id'] ?? 0);
    $role_name = (string)($role_row['role_name'] ?? 'RISK_TEAM');
    $owner = (int)($context['owner'] ?? 0);

    if ($owner > 0 && !approval_business_role_is_risk_owner($role_row)) {
        $message = 'No eligible TEAM LEADER found for team_id ' . $team_id
            . ' (role: ' . $role_name . '). Risk owner cannot self-approve.';
        if (approval_rule_leader_only_strict()) {
            throw new ApprovalRuleResolutionException($message);
        }

        return [];
    }

    $message = 'No TEAM LEADER found for team_id: ' . $team_id . ' (role: ' . $role_name . ')';
    if (approval_rule_leader_only_strict()) {
        throw new ApprovalRuleResolutionException($message);
    }

    $config = approval_rule_config();
    if (!empty($config['leader_only_allow_member_fallback']) && $team_id > 0) {
        $business_role_id = (int)($role_row['id'] ?? 0);
        if ($business_role_id > 0) {
            return approval_rule_fetch_user_ids_by_role($business_role_id, $team_id);
        }
    }

    return [];
}

/**
 * Teams configured as RISK_TEAM with zero leader assignments.
 *
 * @return array<int, array{team_id:int, team_name:string}>
 */
function approval_rule_teams_missing_leaders(?int $business_role_id = null): array
{
    require_once realpath(__DIR__ . '/org_structure.php');

    return org_structure_teams_missing_leaders();
}

/**
 * Team lead user ids from RBAC role_scopes (supports multiple co-leaders).
 *
 * @return int[]
 */
function approval_rule_fetch_team_lead_user_ids_from_rbac(int $team_id): array
{
    require_once realpath(__DIR__ . '/org_structure.php');

    return org_structure_team_leader_user_ids_from_rbac($team_id);
}

/**
 * Team leader user ids for a business role on a specific team.
 *
 * @return int[]
 */
function approval_rule_fetch_team_leader_user_ids(int $business_role_id, int $team_id): array
{
    if ($business_role_id <= 0 || $team_id <= 0) {
        return [];
    }

    require_once realpath(__DIR__ . '/org_structure.php');

    $config = approval_rule_config();
    $source = (string)($config['team_leader_source'] ?? 'org_structure');

    if ($source === 'assignments') {
        $user_ids = approval_rule_fetch_team_role_assignment_user_ids($business_role_id, $team_id, 'leader');
        if (!empty($user_ids)) {
            return $user_ids;
        }
    }

    return org_structure_team_leader_user_ids($team_id);
}

/**
 * Whether user is a configured team leader for role+team (leader_only roles).
 */
function approval_rule_user_is_team_leader_for_role(int $user_id, int $business_role_id, int $team_id): bool
{
    if ($user_id <= 0 || $business_role_id <= 0 || $team_id <= 0) {
        return false;
    }

    require_once realpath(__DIR__ . '/org_structure.php');

    return org_structure_user_is_team_leader($user_id, $team_id);
}

/**
 * Business role catalog table (Business Role Management UI).
 * user_business_roles is canonical in this codebase; business_roles may exist empty from legacy rename.
 */
function approval_business_role_catalog_table(): string
{
    if (function_exists('table_exists')) {
        if (table_exists('user_business_roles')) {
            return 'user_business_roles';
        }
        if (table_exists('business_roles')) {
            return 'business_roles';
        }
    }

    return 'user_business_roles';
}

/**
 * All business roles for admin dropdowns.
 */
function approval_get_all_business_roles(): array
{
    $table = approval_business_role_catalog_table();
    if (!function_exists('table_exists') || !table_exists($table)) {
        return [];
    }

    $db = db_open();
    $stmt = $db->query("SELECT `value` AS id, `name` AS role_name FROM `{$table}` ORDER BY `name` ASC");
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    db_close($db);

    return $rows;
}

/**
 * Resolve business role id by exact name (for defaults / migration).
 */
function approval_business_role_id_by_name(string $role_name): int
{
    $role_name = trim($role_name);
    if ($role_name === '') {
        return 0;
    }

    $table = approval_business_role_catalog_table();
    if (!function_exists('table_exists') || !table_exists($table)) {
        return 0;
    }

    $db = db_open();
    $stmt = $db->prepare("SELECT `value` FROM `{$table}` WHERE `name` = :name LIMIT 1");
    $stmt->bindParam(':name', $role_name, PDO::PARAM_STR);
    $stmt->execute();
    $id = (int)($stmt->fetchColumn() ?: 0);
    db_close($db);

    return $id;
}

/**
 * Load business role row by id (user_business_roles.value).
 */
function approval_get_business_role_by_id(int $business_role_id): ?array
{
    if ($business_role_id <= 0) {
        return null;
    }

    $table = approval_business_role_catalog_table();
    if (!function_exists('table_exists') || !table_exists($table)) {
        return null;
    }

    $db = db_open();
    $stmt = $db->prepare("SELECT `value` AS id, `name` AS role_name FROM `{$table}` WHERE `value` = :id LIMIT 1");
    $stmt->bindParam(':id', $business_role_id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    db_close($db);

    return $row;
}

/**
 * Whether role name represents the risk owner (contextual, not user.role_id).
 */
function approval_business_role_is_risk_owner(?array $role_row): bool
{
    if (empty($role_row['role_name'])) {
        return false;
    }

    $config = approval_rule_config();
    $expected = strtolower(trim((string)($config['risk_owner_role_name'] ?? 'Risk Owner')));

    return strtolower(trim((string)$role_row['role_name'])) === $expected;
}

/**
 * Levels configured for a rule (from approval_rule_levels).
 */
function get_rule_levels($rule): array
{
    if (is_array($rule) && !empty($rule['levels']) && is_array($rule['levels'])) {
        return $rule['levels'];
    }

    $rule_id = is_array($rule) ? (int)($rule['id'] ?? 0) : (int)$rule;
    if ($rule_id <= 0 || !approval_rule_levels_table_ready()) {
        return approval_rule_default_levels_from_config();
    }

    $db = db_open();
    $stmt = $db->prepare(
        'SELECT id, rule_id, level, business_role_id, created_at
         FROM approval_rule_levels
         WHERE rule_id = :rule_id
         ORDER BY level ASC'
    );
    $stmt->bindParam(':rule_id', $rule_id, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    db_close($db);

    if (empty($rows) && is_array($rule) && function_exists('field_exists_in_table')
        && field_exists_in_table('approver_level_1_role', 'approval_rules')) {
        for ($lvl = 1; $lvl <= 3; $lvl++) {
            $col = 'approver_level_' . $lvl . '_role';
            if (empty($rule[$col])) {
                continue;
            }
            $role_id = approval_business_role_id_by_name((string)$rule[$col]);
            if ($role_id > 0) {
                $rows[] = ['level' => $lvl, 'business_role_id' => $role_id];
            }
        }
    }

    return $rows;
}

/**
 * Default level rows from config when no rule matches.
 */
function approval_rule_default_levels_from_config(): array
{
    $config = approval_rule_config();
    $levels = [];

    for ($i = 1; $i <= max(1, (int)($config['default_levels'] ?? 1)); $i++) {
        $role_id = (int)($config['default_business_role_level_' . $i] ?? 0);
        if ($role_id <= 0) {
            $name_key = 'default_business_role_level_' . $i . '_name';
            $role_id = approval_business_role_id_by_name((string)($config[$name_key] ?? ''));
        }
        if ($role_id > 0) {
            $levels[] = [
                'level' => $i,
                'business_role_id' => $role_id,
            ];
        }
    }

    return $levels;
}

/**
 * Users with a business role, optionally scoped to a team.
 * Supports user_to_team junction (current schema) and legacy user.teams column.
 *
 * @return int[]
 */
function approval_rule_fetch_user_ids_by_role(int $business_role_id, int $team_id = 0): array
{
    if ($business_role_id <= 0) {
        return [];
    }

    $db = db_open();
    $params = [':role_id' => $business_role_id];

    if ($team_id > 0 && function_exists('table_exists') && table_exists('user_to_team')) {
        $sql = "
            SELECT DISTINCT u.value
            FROM user u
            LEFT JOIN user_to_team u2t ON u2t.user_id = u.value
            WHERE u.enabled = 1
              AND u.role_id = :role_id
              AND (u.admin = 1 OR u2t.team_id = :team_id)
        ";
        $params[':team_id'] = $team_id;
    } elseif (
        $team_id > 0
        && function_exists('field_exists_in_table')
        && field_exists_in_table('teams', 'user')
    ) {
        $sql = "
            SELECT DISTINCT u.value
            FROM user u
            WHERE u.enabled = 1
              AND u.role_id = :role_id
              AND (
                FIND_IN_SET(:team_id, REPLACE(u.teams, ':', ','))
                OR u.teams = 'all'
                OR u.admin = 1
              )
        ";
        $params[':team_id'] = $team_id;
    } else {
        $sql = "
            SELECT u.value
            FROM user u
            WHERE u.enabled = 1 AND u.role_id = :role_id
        ";
    }

    $stmt = $db->prepare($sql);
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->execute();
    $user_ids = array_values(array_unique(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [])));
    db_close($db);

    return $user_ids;
}

/**
 * Resolve users assigned to a business role for approval.
 *
 * leader_only roles (e.g. RISK_TEAM): ONLY team leader(s) for risk.team_id — never all role members.
 *
 * @return int[]
 * @throws ApprovalRuleResolutionException when leader_only_strict and no leader exists
 */
function resolve_approvers_by_business_role(int $business_role_id, array $context): array
{
    if ($business_role_id <= 0) {
        return [];
    }

    static $role_user_cache = [];
    $team_id = (int)($context['team_id'] ?? 0);
    $owner = (int)($context['owner'] ?? 0);

    $role_row = approval_get_business_role_by_id($business_role_id);
    if ($role_row === null) {
        return [];
    }

    if (approval_business_role_is_risk_owner($role_row)) {
        return $owner > 0 ? [$owner] : [];
    }

    $leader_only = approval_business_role_uses_leader_only($role_row);
    $cache_key = $business_role_id . ':' . $team_id . ':' . ($leader_only ? 'leader' : 'all') . ':' . $owner;

    if (isset($role_user_cache[$cache_key])) {
        return $role_user_cache[$cache_key];
    }

    if ($leader_only) {
        $config = approval_rule_config();
        if ($team_id <= 0 && !empty($config['leader_only_requires_team'])) {
            $user_ids = [];
        } else {
            $user_ids = approval_rule_fetch_team_leader_user_ids($business_role_id, $team_id);
        }
    } else {
        $user_ids = approval_rule_fetch_user_ids_by_role($business_role_id, $team_id);
    }

    if ($owner > 0 && !approval_business_role_is_risk_owner($role_row)) {
        $user_ids = array_values(array_filter($user_ids, static fn(int $uid): bool => $uid !== $owner));
    }

    $user_ids = approval_rule_finalize_leader_only_approvers($role_row, $context, $user_ids);
    $role_user_cache[$cache_key] = $user_ids;

    return $user_ids;
}

/**
 * Last-resort approvers when rule levels resolve empty — leaders only for RISK_TEAM.
 *
 * @return int[]
 */
function approval_rule_resolve_chain_fallback_approvers(array $context): array
{
    $display_id = (int)($context['display_id'] ?? 0);
    if ($display_id <= 0 && !empty($context['internal_id'])) {
        $display_id = risk_get_display_id((int) $context['internal_id']);
    }

    if ($display_id <= 0) {
        return [];
    }

    require_once realpath(__DIR__ . '/approval_resolver.php');
    try {
        return resolveTeamLeaderApprovers($display_id);
    } catch (ApprovalRuleResolutionException $e) {
        return [];
    }
}

/**
 * Validate user still holds required business role for chain row (RBAC alignment).
 */
function approval_rule_user_can_approve_at_level(int $user_id, int $internal_risk_id, int $level): bool
{
    if ($user_id <= 0 || $internal_risk_id <= 0 || $level <= 0 || !risk_approvals_table_ready()) {
        return false;
    }

    if (!risk_approval_chain_user_can_approve($user_id, $internal_risk_id, $level)) {
        return false;
    }

    $db = db_open();
    $stmt = $db->prepare(
        "SELECT business_role_id FROM risk_approvals
         WHERE risk_id = :risk_id AND approver_id = :user_id AND level = :level
           AND status = :pending LIMIT 1"
    );
    $pending = RISK_APPROVAL_CHAIN_STATUS_PENDING;
    $stmt->bindParam(':risk_id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
    $stmt->bindParam(':level', $level, PDO::PARAM_INT);
    $stmt->bindParam(':pending', $pending, PDO::PARAM_STR);
    $stmt->execute();
    $business_role_id = (int)($stmt->fetchColumn() ?: 0);
    db_close($db);

    if ($business_role_id <= 0) {
        return true;
    }

    $role_row = approval_get_business_role_by_id($business_role_id);
    if ($role_row === null) {
        return true;
    }

    if (approval_business_role_is_risk_owner($role_row)) {
        $context = approval_rule_normalize_risk_context(risk_get_display_id((int) $internal_risk_id));
        return (int)($context['owner'] ?? 0) === $user_id;
    }

    if (approval_business_role_uses_leader_only($role_row)) {
        $context = approval_rule_normalize_risk_context(risk_get_display_id((int) $internal_risk_id));
        $team_id = (int)($context['team_id'] ?? 0);

        return approval_rule_user_is_team_leader_for_role($user_id, $business_role_id, $team_id);
    }

    $db = db_open();
    $stmt = $db->prepare('SELECT role_id FROM user WHERE value = :user_id AND enabled = 1 LIMIT 1');
    $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
    $stmt->execute();
    $current_role = (int)($stmt->fetchColumn() ?: 0);
    db_close($db);

    return $current_role === $business_role_id;
}

/**
 * @deprecated Use resolve_approvers_by_business_role()
 */
function resolve_approvers_by_role(string $role, array $context): array
{
    $role_id = approval_business_role_id_by_name($role);
    if ($role_id <= 0) {
        return [];
    }

    return resolve_approvers_by_business_role($role_id, $context);
}

/**
 * Normalize risk array for rule matching (internal id, score, category, team, assets).
 */
function approval_rule_normalize_risk_context($risk): array
{
    $passed_numeric_id = null;

    if (is_numeric($risk)) {
        $passed_numeric_id = (int)$risk;
        $rows = function_exists('get_risk_by_id') ? get_risk_by_id($passed_numeric_id) : [];
        $risk = !empty($rows[0]) ? $rows[0] : ['id' => $passed_numeric_id];
    }

    if (!is_array($risk)) {
        return [];
    }

    if (function_exists('risk_approval_resolve_internal_id')) {
        require_once realpath(__DIR__ . '/risk_approval.php');
        $internal_id = risk_approval_resolve_internal_id($risk);
    } elseif (function_exists('get_internal_risk_id') && $passed_numeric_id !== null) {
        require_once realpath(__DIR__ . '/ce_risk_scoring.php');
        $internal_id = (int)get_internal_risk_id($passed_numeric_id);
    } else {
        $raw_id = (int)($risk['id'] ?? 0);
        $internal_id = risk_parse_input_id($raw_id);
    }

    if ($internal_id <= 0 && $passed_numeric_id !== null && function_exists('get_internal_risk_id')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring.php');
        $internal_id = (int)get_internal_risk_id($passed_numeric_id);
    }

    if (function_exists('get_display_risk_id')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring.php');
        $display_id = (int)get_display_risk_id($internal_id);
    } else {
        $display_id = $internal_id > 0 ? risk_get_display_id((int) $internal_id) : 0;
    }

    if ($internal_id > 0 && empty($risk['team_id']) && empty($risk['team']) && empty($risk['owner'])) {
        $rows = function_exists('get_risk_by_id') ? get_risk_by_id($display_id) : [];
        if (!empty($rows[0]) && is_array($rows[0])) {
            $risk = array_merge($risk, $rows[0]);
        }
    }

    $score = null;
    foreach (['calculated_risk', 'current_risk', 'residual_risk', 'score'] as $key) {
        if (isset($risk[$key]) && $risk[$key] !== '' && $risk[$key] !== null) {
            $score = (float)$risk[$key];
            break;
        }
    }

    if ($score === null && $internal_id > 0) {
        $db = db_open();
        $stmt = $db->prepare('SELECT calculated_risk FROM risk_scoring WHERE id = :id LIMIT 1');
        $stmt->bindParam(':id', $internal_id, PDO::PARAM_INT);
        $stmt->execute();
        $fetched = $stmt->fetchColumn();
        db_close($db);
        if ($fetched !== false && $fetched !== null && $fetched !== '') {
            $score = (float)$fetched;
        }
    }

    $team_id = (int)($risk['team_id'] ?? $risk['team'] ?? 0);
    if ($team_id <= 0 && $internal_id > 0) {
        $db = db_open();
        $stmt = $db->prepare('SELECT team_id FROM risks WHERE id = :id LIMIT 1');
        $stmt->bindParam(':id', $internal_id, PDO::PARAM_INT);
        $stmt->execute();
        $team_id = (int)($stmt->fetchColumn() ?: 0);
        db_close($db);
    }

    $category = isset($risk['category']) ? (int)$risk['category'] : 0;
    if ($category <= 0 && $internal_id > 0) {
        $db = db_open();
        $stmt = $db->prepare('SELECT category FROM risks WHERE id = :id LIMIT 1');
        $stmt->bindParam(':id', $internal_id, PDO::PARAM_INT);
        $stmt->execute();
        $category = (int)($stmt->fetchColumn() ?: 0);
        db_close($db);
    }

    $asset_ids = [];
    if ($internal_id > 0 && function_exists('table_exists') && table_exists('risks_to_assets')) {
        $db = db_open();
        $stmt = $db->prepare('SELECT asset_id FROM risks_to_assets WHERE risk_id = :risk_id');
        $stmt->bindParam(':risk_id', $internal_id, PDO::PARAM_INT);
        $stmt->execute();
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $asset_id) {
            $asset_id = (int)$asset_id;
            if ($asset_id > 0) {
                $asset_ids[] = $asset_id;
            }
        }
        db_close($db);
    }

    return [
        'display_id' => $display_id,
        'internal_id' => $internal_id,
        'owner' => (int)($risk['owner'] ?? 0),
        'team_id' => $team_id,
        'center_id' => (int)($risk['center_id'] ?? 0),
        'category' => $category,
        'score' => $score ?? 0.0,
        'asset_ids' => array_values(array_unique($asset_ids)),
        'status' => (string)($risk['status'] ?? ''),
        'raw' => $risk,
    ];
}

/**
 * Score specificity for rule ordering (higher = more specific).
 */
function approval_rule_specificity_score(array $rule, array $context): int
{
    $score = 0;

    if (!empty($rule['team_id'])) {
        $score += 8;
    }
    if (!empty($rule['risk_category'])) {
        $score += 4;
    }
    if (!empty($rule['asset_id'])) {
        $score += 4;
    }
    if ($rule['min_risk_score'] !== null && $rule['min_risk_score'] !== '') {
        $score += 2;
    }
    if ($rule['max_risk_score'] !== null && $rule['max_risk_score'] !== '') {
        $score += 2;
    }

    return $score;
}

/**
 * Whether a rule matches the risk context.
 */
function approval_rule_matches_context(array $rule, array $context): bool
{
    $risk_score = (float)($context['score'] ?? 0);

    if ($rule['min_risk_score'] !== null && $rule['min_risk_score'] !== '' && $risk_score < (float)$rule['min_risk_score']) {
        return false;
    }
    if ($rule['max_risk_score'] !== null && $rule['max_risk_score'] !== '' && $risk_score > (float)$rule['max_risk_score']) {
        return false;
    }

    if (!empty($rule['risk_category']) && (int)$rule['risk_category'] !== (int)($context['category'] ?? 0)) {
        return false;
    }

    if (!empty($rule['team_id']) && (int)$rule['team_id'] !== (int)($context['team_id'] ?? 0)) {
        return false;
    }

    if (!empty($rule['asset_id'])) {
        $asset_ids = $context['asset_ids'] ?? [];
        if (!in_array((int)$rule['asset_id'], $asset_ids, true)) {
            return false;
        }
    }

    if (!empty($rule['condition_json'])) {
        $decoded = json_decode((string)$rule['condition_json'], true);
        if (is_array($decoded) && !approval_rule_evaluate_condition_json($decoded, $context)) {
            return false;
        }
    }

    return true;
}

/**
 * Lightweight JSON condition evaluator (AND / OR groups).
 */
function approval_rule_evaluate_condition_json(array $node, array $context): bool
{
    if (isset($node['and']) && is_array($node['and'])) {
        foreach ($node['and'] as $child) {
            if (is_array($child) && !approval_rule_evaluate_condition_json($child, $context)) {
                return false;
            }
        }
        return true;
    }

    if (isset($node['or']) && is_array($node['or'])) {
        foreach ($node['or'] as $child) {
            if (is_array($child) && approval_rule_evaluate_condition_json($child, $context)) {
                return true;
            }
        }
        return false;
    }

    $field = (string)($node['field'] ?? '');
    $op = (string)($node['op'] ?? 'eq');
    $expected = $node['value'] ?? null;

    $actual = null;
    switch ($field) {
        case 'score':
            $actual = $context['score'] ?? 0;
            break;
        case 'category':
            $actual = $context['category'] ?? 0;
            break;
        case 'team_id':
            $actual = $context['team_id'] ?? 0;
            break;
        case 'owner':
            $actual = $context['owner'] ?? 0;
            break;
        default:
            return true;
    }

    switch ($op) {
        case 'gt':
            return (float)$actual > (float)$expected;
        case 'gte':
            return (float)$actual >= (float)$expected;
        case 'lt':
            return (float)$actual < (float)$expected;
        case 'lte':
            return (float)$actual <= (float)$expected;
        case 'neq':
            return (string)$actual !== (string)$expected;
        case 'eq':
        default:
            return (string)$actual === (string)$expected;
    }
}

/**
 * Fetch active rules ordered by priority then specificity.
 */
function approval_rule_fetch_active_rules(): array
{
    if (!approval_rules_table_ready()) {
        return [];
    }

    $db = db_open();
    $stmt = $db->query('SELECT * FROM approval_rules WHERE is_active = 1 ORDER BY priority DESC, id ASC');
    $rules = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    db_close($db);

    return $rules;
}

/**
 * Match the best applicable approval rule for a risk.
 */
function get_applicable_approval_rule($risk): ?array
{
    if (!approval_rules_table_ready()) {
        return null;
    }

    $context = approval_rule_normalize_risk_context($risk);
    if ($context['internal_id'] <= 0) {
        return null;
    }

    $rules = approval_rule_fetch_active_rules();
    $candidates = [];

    foreach ($rules as $rule) {
        if (!approval_rule_matches_context($rule, $context)) {
            continue;
        }
        $rule['_specificity'] = approval_rule_specificity_score($rule, $context);
        $candidates[] = $rule;
    }

    if (empty($candidates)) {
        return null;
    }

    usort($candidates, static function (array $a, array $b): int {
        $prio = (int)($b['priority'] ?? 0) <=> (int)($a['priority'] ?? 0);
        if ($prio !== 0) {
            return $prio;
        }
        return (int)($b['_specificity'] ?? 0) <=> (int)($a['_specificity'] ?? 0);
    });

    return $candidates[0];
}

/**
 * Build default rule array from config when no DB rule matches.
 */
function approval_rule_default_rule(): array
{
    $config = approval_rule_config();
    $levels = approval_rule_default_levels_from_config();

    return [
        'id' => null,
        'name' => 'Default Approval',
        'required_levels' => max(1, count($levels) ?: (int)($config['default_levels'] ?? 1)),
        'levels' => $levels,
        'priority' => -1,
        'is_active' => 1,
    ];
}

/**
 * Persist rule match trace.
 */
function approval_rule_log_match(int $internal_risk_id, ?int $rule_id, array $context, ?array $rule = null): void
{
    if (!approval_rule_logs_table_ready()) {
        return;
    }

    $payload = [
        'score' => $context['score'] ?? null,
        'category' => $context['category'] ?? null,
        'team_id' => $context['team_id'] ?? null,
        'asset_ids' => $context['asset_ids'] ?? [],
        'rule_name' => $rule['name'] ?? 'default',
        'required_levels' => $rule['required_levels'] ?? count(get_rule_levels($rule ?? [])),
        'levels' => array_map(static function (array $level): array {
            $role = approval_get_business_role_by_id((int)($level['business_role_id'] ?? 0));
            return [
                'level' => (int)($level['level'] ?? 0),
                'business_role_id' => (int)($level['business_role_id'] ?? 0),
                'business_role_name' => $role['role_name'] ?? null,
            ];
        }, get_rule_levels($rule ?? [])),
    ];

    $now = date('Y-m-d H:i:s');
    $db = db_open();
    $stmt = $db->prepare(
        'INSERT INTO approval_rule_logs (risk_id, rule_id, matched_conditions, created_at)
         VALUES (:risk_id, :rule_id, :matched_conditions, :created_at)'
    );
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
    $stmt->bindParam(':risk_id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->bindValue(':rule_id', $rule_id, $rule_id === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
    $stmt->bindParam(':matched_conditions', $json, PDO::PARAM_STR);
    $stmt->bindParam(':created_at', $now, PDO::PARAM_STR);
    $stmt->execute();
    db_close($db);
}

/**
 * Remove existing chain rows for a risk.
 */
function approval_rule_clear_chain($db, int $internal_risk_id): void
{
    if (!risk_approvals_table_ready()) {
        return;
    }

    $stmt = $db->prepare('DELETE FROM risk_approvals WHERE risk_id = :risk_id');
    $stmt->bindParam(':risk_id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();
}

/**
 * Create default approval chain using config fallback.
 */
function create_default_approval_chain($db, int $internal_risk_id, array $context): array
{
    return build_approval_chain(risk_get_display_id((int) $internal_risk_id), true, $db);
}

/**
 * Build / rebuild approval chain for a risk.
 */
function build_approval_chain(int $display_risk_id, bool $activate = true, $db = null): array
{
    if (!approval_rule_engine_enabled()) {
        return ['success' => false, 'message' => 'Approval rule engine not available'];
    }

    $internal_id = risk_parse_input_id($display_risk_id);
    if ($internal_id <= 0) {
        return ['success' => false, 'message' => 'Invalid risk id'];
    }

    $owns_db = ($db === null);
    if ($owns_db) {
        $db = db_open();
    }

    $context = approval_rule_normalize_risk_context($display_risk_id);
    $rule = get_applicable_approval_rule($context['raw'] ?? $display_risk_id);
    if (!$rule) {
        $rule = approval_rule_default_rule();
    }

    approval_rule_log_match($internal_id, isset($rule['id']) ? (int)$rule['id'] : null, $context, $rule);

    approval_rule_clear_chain($db, $internal_id);

    $levels = get_rule_levels($rule);
    if (empty($levels)) {
        if ($owns_db) {
            db_close($db);
        }
        return ['success' => false, 'message' => 'Approval rule has no levels configured'];
    }

    $required_levels = max(1, (int)max(array_column($levels, 'level')));
    $rule_id = isset($rule['id']) ? (int)$rule['id'] : null;
    $now = date('Y-m-d H:i:s');
    $inserted = 0;

    foreach ($levels as $level_row) {
        $level = (int)($level_row['level'] ?? 0);
        $business_role_id = (int)($level_row['business_role_id'] ?? 0);
        if ($level <= 0 || $business_role_id <= 0) {
            continue;
        }

        $role_row = approval_get_business_role_by_id($business_role_id);
        $display_id = (int)($context['display_id'] ?? $display_risk_id);

        try {
            if ($role_row !== null && approval_business_role_uses_leader_only($role_row)) {
                require_once realpath(__DIR__ . '/approval_resolver.php');
                $approvers = resolveTeamLeaderApprovers($display_risk_id);
            } else {
                $approvers = resolve_approvers_by_business_role($business_role_id, $context);
            }
        } catch (ApprovalRuleResolutionException $e) {
            if ($owns_db) {
                db_close($db);
            }

            return ['success' => false, 'message' => $e->getMessage()];
        }

        if (empty($approvers)) {
            continue;
        }

        $row_status = ($activate && $level === 1)
            ? RISK_APPROVAL_CHAIN_STATUS_PENDING
            : RISK_APPROVAL_CHAIN_STATUS_WAITING;

        foreach ($approvers as $approver_id) {
            if (function_exists('field_exists_in_table') && field_exists_in_table('business_role_id', 'risk_approvals')) {
                $stmt = $db->prepare(
                    'INSERT INTO risk_approvals
                        (risk_id, rule_id, business_role_id, approver_id, level, status, created_at)
                     VALUES
                        (:risk_id, :rule_id, :business_role_id, :approver_id, :level, :status, :created_at)'
                );
                $stmt->bindParam(':business_role_id', $business_role_id, PDO::PARAM_INT);
            } else {
                $stmt = $db->prepare(
                    'INSERT INTO risk_approvals
                        (risk_id, rule_id, approver_id, level, status, created_at)
                     VALUES
                        (:risk_id, :rule_id, :approver_id, :level, :status, :created_at)'
                );
            }
            $stmt->bindParam(':risk_id', $internal_id, PDO::PARAM_INT);
            $stmt->bindValue(':rule_id', $rule_id, $rule_id === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $stmt->bindParam(':approver_id', $approver_id, PDO::PARAM_INT);
            $stmt->bindParam(':level', $level, PDO::PARAM_INT);
            $stmt->bindParam(':status', $row_status, PDO::PARAM_STR);
            $stmt->bindParam(':created_at', $now, PDO::PARAM_STR);
            $stmt->execute();
            $inserted++;
        }
    }

    if ($inserted === 0) {
        $fallback_approvers = approval_rule_resolve_chain_fallback_approvers($context);
        foreach ($fallback_approvers as $approver_id) {
            $row_status = $activate ? RISK_APPROVAL_CHAIN_STATUS_PENDING : RISK_APPROVAL_CHAIN_STATUS_WAITING;
            if (function_exists('field_exists_in_table') && field_exists_in_table('business_role_id', 'risk_approvals')) {
                $risk_team_role_id = function_exists('approval_business_role_id_by_name')
                    ? (int)approval_business_role_id_by_name('RISK_TEAM')
                    : 0;
                $stmt = $db->prepare(
                    'INSERT INTO risk_approvals
                        (risk_id, rule_id, business_role_id, approver_id, level, status, created_at)
                     VALUES
                        (:risk_id, :rule_id, :business_role_id, :approver_id, 1, :status, :created_at)'
                );
                $stmt->bindValue(':business_role_id', $risk_team_role_id > 0 ? $risk_team_role_id : null, $risk_team_role_id > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
            } else {
                $stmt = $db->prepare(
                    'INSERT INTO risk_approvals
                        (risk_id, rule_id, approver_id, level, status, created_at)
                     VALUES
                        (:risk_id, :rule_id, :approver_id, 1, :status, :created_at)'
                );
            }
            $stmt->bindParam(':risk_id', $internal_id, PDO::PARAM_INT);
            $stmt->bindValue(':rule_id', $rule_id, $rule_id === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $stmt->bindParam(':approver_id', $approver_id, PDO::PARAM_INT);
            $stmt->bindParam(':status', $row_status, PDO::PARAM_STR);
            $stmt->bindParam(':created_at', $now, PDO::PARAM_STR);
            $stmt->execute();
            $inserted++;
        }
    }

    if ($inserted === 0) {
        if ($owns_db) {
            db_close($db);
        }
        return ['success' => false, 'message' => 'No approvers resolved for matched rule'];
    }

    if ($owns_db) {
        db_close($db);
    }

    return [
        'success' => true,
        'rule_id' => $rule_id,
        'rule_name' => $rule['name'] ?? 'Default',
        'required_levels' => $required_levels,
        'approver_rows' => $inserted,
        'activated' => $activate,
    ];
}

/**
 * Called when a risk is first persisted (logs applicable rule; chain built on submit).
 */
function approval_rule_engine_on_risk_created(int $internal_risk_id): void
{
    if (!approval_rule_engine_enabled() || $internal_risk_id <= 0) {
        return;
    }

    $context = approval_rule_normalize_risk_context(risk_get_display_id((int) $internal_risk_id));
    $rule = get_applicable_approval_rule($context['raw'] ?? (risk_get_display_id((int) $internal_risk_id)));
    if (!$rule) {
        $rule = approval_rule_default_rule();
    }
    approval_rule_log_match($internal_risk_id, isset($rule['id']) ? (int)$rule['id'] : null, $context, $rule);
}

function risk_approval_chain_exists(int $internal_risk_id): bool
{
    if (!risk_approvals_table_ready() || $internal_risk_id <= 0) {
        return false;
    }

    $db = db_open();
    $stmt = $db->prepare('SELECT COUNT(*) FROM risk_approvals WHERE risk_id = :risk_id');
    $stmt->bindParam(':risk_id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $count = (int)$stmt->fetchColumn();
    db_close($db);

    return $count > 0;
}

function risk_approval_chain_max_level(int $internal_risk_id): int
{
    if (!risk_approvals_table_ready() || $internal_risk_id <= 0) {
        return 0;
    }

    $db = db_open();
    $stmt = $db->prepare('SELECT MAX(level) FROM risk_approvals WHERE risk_id = :risk_id');
    $stmt->bindParam(':risk_id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $max = (int)$stmt->fetchColumn();
    db_close($db);

    return $max;
}

/**
 * Whether user is an active pending approver at level for this risk.
 */
function risk_approval_chain_user_can_approve(int $user_id, int $internal_risk_id, int $level): bool
{
    if (!risk_approvals_table_ready() || $user_id <= 0 || $internal_risk_id <= 0 || $level <= 0) {
        return false;
    }

    $db = db_open();
    $stmt = $db->prepare(
        "SELECT COUNT(*) FROM risk_approvals
         WHERE risk_id = :risk_id AND approver_id = :user_id AND level = :level
           AND status = :status"
    );
    $pending = RISK_APPROVAL_CHAIN_STATUS_PENDING;
    $stmt->bindParam(':risk_id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
    $stmt->bindParam(':level', $level, PDO::PARAM_INT);
    $stmt->bindParam(':status', $pending, PDO::PARAM_STR);
    $stmt->execute();
    $count = (int)$stmt->fetchColumn();
    db_close($db);

    return $count > 0;
}

/**
 * Mark approver action and advance chain if level complete.
 *
 * @return array{level_complete:bool,all_complete:bool,next_level:int}
 */
function risk_approval_chain_record_action($db, int $internal_risk_id, int $user_id, int $level, string $action, ?string $comments = null): array
{
    $result = ['level_complete' => false, 'all_complete' => false, 'next_level' => 0];

    if (!risk_approvals_table_ready()) {
        return $result;
    }

    $now = date('Y-m-d H:i:s');
    $chain_status = $action === 'approve'
        ? RISK_APPROVAL_CHAIN_STATUS_APPROVED
        : RISK_APPROVAL_CHAIN_STATUS_REJECTED;

    $stmt = $db->prepare(
        "UPDATE risk_approvals
         SET status = :status, acted_at = :acted_at, comments = :comments
         WHERE risk_id = :risk_id AND approver_id = :user_id AND level = :level
           AND status = :pending"
    );
    $pending = RISK_APPROVAL_CHAIN_STATUS_PENDING;
    $stmt->bindParam(':status', $chain_status, PDO::PARAM_STR);
    $stmt->bindParam(':acted_at', $now, PDO::PARAM_STR);
    $stmt->bindParam(':comments', $comments, PDO::PARAM_STR);
    $stmt->bindParam(':risk_id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
    $stmt->bindParam(':level', $level, PDO::PARAM_INT);
    $stmt->bindParam(':pending', $pending, PDO::PARAM_STR);
    $stmt->execute();

    if ($action === 'reject') {
        $stmt = $db->prepare(
            "UPDATE risk_approvals SET status = :rejected
             WHERE risk_id = :risk_id AND status IN (:pending, :waiting)"
        );
        $waiting = RISK_APPROVAL_CHAIN_STATUS_WAITING;
        $stmt->bindParam(':rejected', $chain_status, PDO::PARAM_STR);
        $stmt->bindParam(':risk_id', $internal_risk_id, PDO::PARAM_INT);
        $stmt->bindParam(':pending', $pending, PDO::PARAM_STR);
        $stmt->bindParam(':waiting', $waiting, PDO::PARAM_STR);
        $stmt->execute();
        return $result;
    }

    // Business role levels: one approver satisfies the level; skip peer pending rows.
    $skipped = RISK_APPROVAL_CHAIN_STATUS_SKIPPED;
    $skip_comment = 'Level satisfied by another approver';
    $stmt = $db->prepare(
        "UPDATE risk_approvals
         SET status = :skipped, acted_at = :acted_at, comments = :comments
         WHERE risk_id = :risk_id AND level = :level AND status = :pending AND approver_id != :user_id"
    );
    $stmt->bindParam(':skipped', $skipped, PDO::PARAM_STR);
    $stmt->bindParam(':acted_at', $now, PDO::PARAM_STR);
    $stmt->bindParam(':comments', $skip_comment, PDO::PARAM_STR);
    $stmt->bindParam(':risk_id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->bindParam(':level', $level, PDO::PARAM_INT);
    $stmt->bindParam(':pending', $pending, PDO::PARAM_STR);
    $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
    $stmt->execute();

    $result['level_complete'] = true;
    $max_level = risk_approval_chain_max_level($internal_risk_id);

    if ($level >= $max_level) {
        $result['all_complete'] = true;
        return $result;
    }

    $next_level = $level + 1;
    $result['next_level'] = $next_level;

    $stmt = $db->prepare(
        "UPDATE risk_approvals SET status = :pending
         WHERE risk_id = :risk_id AND level = :level AND status = :waiting"
    );
    $waiting = RISK_APPROVAL_CHAIN_STATUS_WAITING;
    $stmt->bindParam(':pending', $pending, PDO::PARAM_STR);
    $stmt->bindParam(':risk_id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->bindParam(':level', $next_level, PDO::PARAM_INT);
    $stmt->bindParam(':waiting', $waiting, PDO::PARAM_STR);
    $stmt->execute();

    return $result;
}

/**
 * CRUD helpers for admin UI.
 */
function approval_rule_get_all(): array
{
    if (!approval_rules_table_ready()) {
        return [];
    }

    $db = db_open();
    $stmt = $db->query('SELECT * FROM approval_rules ORDER BY priority DESC, name ASC');
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    db_close($db);

    foreach ($rows as &$row) {
        $row['levels'] = get_rule_levels($row);
        $row['level_labels'] = approval_rule_format_level_labels($row['levels']);
    }
    unset($row);

    return $rows;
}

function approval_rule_format_level_labels(array $levels): string
{
    $parts = [];
    foreach ($levels as $level_row) {
        $role = approval_get_business_role_by_id((int)($level_row['business_role_id'] ?? 0));
        $label = $role['role_name'] ?? ('Role #' . (int)($level_row['business_role_id'] ?? 0));
        $parts[] = 'L' . (int)($level_row['level'] ?? 0) . ': ' . $label;
    }

    return implode('; ', $parts);
}

function approval_rule_get_by_id(int $rule_id): ?array
{
    if (!approval_rules_table_ready() || $rule_id <= 0) {
        return null;
    }

    $db = db_open();
    $stmt = $db->prepare('SELECT * FROM approval_rules WHERE id = :id');
    $stmt->bindParam(':id', $rule_id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    db_close($db);

    if ($row) {
        $row['levels'] = get_rule_levels($row);
    }

    return $row;
}

/**
 * Parse level rows from admin POST (level_num[], business_role_id[]).
 */
function approval_rule_parse_level_rows_from_post(array $data): array
{
    $levels = [];
    $level_nums = $data['level_num'] ?? [];
    $role_ids = $data['business_role_id'] ?? [];

    if (!is_array($level_nums) || !is_array($role_ids)) {
        return [];
    }

    foreach ($level_nums as $index => $level_num) {
        $level = (int)$level_num;
        $role_id = isset($role_ids[$index]) ? (int)$role_ids[$index] : 0;
        if ($level <= 0 || $role_id <= 0) {
            continue;
        }
        $levels[] = [
            'level' => $level,
            'business_role_id' => $role_id,
        ];
    }

    usort($levels, static fn(array $a, array $b): int => $a['level'] <=> $b['level']);

    return $levels;
}

function approval_rule_save_levels($db, int $rule_id, array $levels): void
{
    if (!approval_rule_levels_table_ready() || $rule_id <= 0) {
        return;
    }

    $stmt = $db->prepare('DELETE FROM approval_rule_levels WHERE rule_id = :rule_id');
    $stmt->bindParam(':rule_id', $rule_id, PDO::PARAM_INT);
    $stmt->execute();

    $now = date('Y-m-d H:i:s');
    $insert = $db->prepare(
        'INSERT INTO approval_rule_levels (rule_id, level, business_role_id, created_at)
         VALUES (:rule_id, :level, :business_role_id, :created_at)'
    );

    foreach ($levels as $level_row) {
        $level = (int)($level_row['level'] ?? 0);
        $role_id = (int)($level_row['business_role_id'] ?? 0);
        if ($level <= 0 || $role_id <= 0) {
            continue;
        }
        $insert->bindParam(':rule_id', $rule_id, PDO::PARAM_INT);
        $insert->bindParam(':level', $level, PDO::PARAM_INT);
        $insert->bindParam(':business_role_id', $role_id, PDO::PARAM_INT);
        $insert->bindParam(':created_at', $now, PDO::PARAM_STR);
        $insert->execute();
    }
}

function approval_rule_save(array $data): array
{
    if (!approval_rules_table_ready()) {
        return ['success' => false, 'message' => 'Approval rules table not available'];
    }

    $id = isset($data['id']) ? (int)$data['id'] : 0;
    $name = trim((string)($data['name'] ?? ''));
    if ($name === '') {
        return ['success' => false, 'message' => 'Rule name is required'];
    }

    $levels = approval_rule_parse_level_rows_from_post($data);
    if (empty($levels)) {
        return ['success' => false, 'message' => 'At least one approval level with a business role is required'];
    }

    $required_levels = max(1, (int)max(array_column($levels, 'level')));

    $now = date('Y-m-d H:i:s');
    $fields = [
        'name' => $name,
        'min_risk_score' => $data['min_risk_score'] !== '' && $data['min_risk_score'] !== null ? (float)$data['min_risk_score'] : null,
        'max_risk_score' => $data['max_risk_score'] !== '' && $data['max_risk_score'] !== null ? (float)$data['max_risk_score'] : null,
        'risk_category' => !empty($data['risk_category']) ? (int)$data['risk_category'] : null,
        'team_id' => !empty($data['team_id']) ? (int)$data['team_id'] : null,
        'asset_id' => !empty($data['asset_id']) ? (int)$data['asset_id'] : null,
        'required_levels' => $required_levels,
        'priority' => (int)($data['priority'] ?? 0),
        'condition_json' => trim((string)($data['condition_json'] ?? '')) ?: null,
        'is_active' => !empty($data['is_active']) ? 1 : 0,
    ];

    $db = db_open();

    if ($id > 0) {
        $stmt = $db->prepare(
            'UPDATE approval_rules SET
                name = :name, min_risk_score = :min_risk_score, max_risk_score = :max_risk_score,
                risk_category = :risk_category, team_id = :team_id, asset_id = :asset_id,
                required_levels = :required_levels,
                priority = :priority, condition_json = :condition_json,
                is_active = :is_active, updated_at = :updated_at
             WHERE id = :id'
        );
        $stmt->bindParam(':id', $id, PDO::PARAM_INT);
        $stmt->bindParam(':updated_at', $now, PDO::PARAM_STR);
    } else {
        $stmt = $db->prepare(
            'INSERT INTO approval_rules
                (name, min_risk_score, max_risk_score, risk_category, team_id, asset_id,
                 required_levels, priority, condition_json, is_active, created_at)
             VALUES
                (:name, :min_risk_score, :max_risk_score, :risk_category, :team_id, :asset_id,
                 :required_levels, :priority, :condition_json, :is_active, :created_at)'
        );
        $stmt->bindParam(':created_at', $now, PDO::PARAM_STR);
    }

    foreach ($fields as $key => $value) {
        if (in_array($key, ['min_risk_score', 'max_risk_score', 'risk_category', 'team_id', 'asset_id', 'condition_json'], true) && $value === null) {
            $stmt->bindValue(':' . $key, null, PDO::PARAM_NULL);
        } elseif ($key === 'is_active') {
            $stmt->bindValue(':' . $key, (int)$value, PDO::PARAM_INT);
        } elseif (in_array($key, ['required_levels', 'priority', 'risk_category', 'team_id', 'asset_id'], true)) {
            $stmt->bindValue(':' . $key, (int)$value, PDO::PARAM_INT);
        } elseif (in_array($key, ['min_risk_score', 'max_risk_score'], true)) {
            $stmt->bindValue(':' . $key, $value, PDO::PARAM_STR);
        } else {
            $stmt->bindValue(':' . $key, (string)$value, PDO::PARAM_STR);
        }
    }

    $stmt->execute();
    $new_id = $id > 0 ? $id : (int)$db->lastInsertId();

    approval_rule_save_levels($db, $new_id, $levels);
    db_close($db);

    return ['success' => true, 'id' => $new_id];
}

function approval_rule_delete(int $rule_id): bool
{
    if (!approval_rules_table_ready() || $rule_id <= 0) {
        return false;
    }

    $db = db_open();
    if (approval_rule_levels_table_ready()) {
        $stmt = $db->prepare('DELETE FROM approval_rule_levels WHERE rule_id = :rule_id');
        $stmt->bindParam(':rule_id', $rule_id, PDO::PARAM_INT);
        $stmt->execute();
    }
    $stmt = $db->prepare('DELETE FROM approval_rules WHERE id = :id');
    $stmt->bindParam(':id', $rule_id, PDO::PARAM_INT);
    $ok = $stmt->execute();
    db_close($db);

    return (bool)$ok;
}

function approval_rule_seed_defaults($db): void
{
    if (!approval_rules_table_ready() || !approval_rule_levels_table_ready()) {
        return;
    }

    $stmt = $db->query('SELECT COUNT(*) FROM approval_rules');
    if ((int)$stmt->fetchColumn() > 0) {
        return;
    }

    $risk_manager_id = approval_business_role_id_by_name('Risk Manager');
    $ciso_id = approval_business_role_id_by_name('CISO');
    $team_lead_id = approval_business_role_id_by_name('Team Lead');
    if ($team_lead_id <= 0) {
        $team_lead_id = approval_business_role_id_by_name('Team Manager');
    }

    $now = date('Y-m-d H:i:s');
    $samples = [
        ['Low Risk — Single Approval', 1, 10, 1, 10, $team_lead_id > 0 ? $team_lead_id : $risk_manager_id],
        ['High Risk — Two Levels', 15, 25, 2, 20, $risk_manager_id, $ciso_id > 0 ? $ciso_id : $team_lead_id],
    ];

    $insert_rule = $db->prepare(
        'INSERT INTO approval_rules
            (name, min_risk_score, max_risk_score, required_levels, priority, is_active, created_at)
         VALUES
            (:name, :min_score, :max_score, :levels, :priority, 1, :created_at)'
    );

    $insert_level = $db->prepare(
        'INSERT INTO approval_rule_levels (rule_id, level, business_role_id, created_at)
         VALUES (:rule_id, :level, :business_role_id, :created_at)'
    );

    foreach ($samples as $sample) {
        if (count($sample) === 6) {
            [$name, $min, $max, $level_count, $priority, $role1] = $sample;
            $level_roles = [1 => $role1];
        } else {
            [$name, $min, $max, $level_count, $priority, $role1, $role2] = $sample;
            $level_roles = [1 => $role1, 2 => $role2];
        }

        $insert_rule->bindValue(':name', $name, PDO::PARAM_STR);
        $insert_rule->bindValue(':min_score', $min, PDO::PARAM_STR);
        $insert_rule->bindValue(':max_score', $max, PDO::PARAM_STR);
        $insert_rule->bindValue(':levels', $level_count, PDO::PARAM_INT);
        $insert_rule->bindValue(':priority', $priority, PDO::PARAM_INT);
        $insert_rule->bindValue(':created_at', $now, PDO::PARAM_STR);
        $insert_rule->execute();

        $rule_id = (int)$db->lastInsertId();
        foreach ($level_roles as $lvl => $role_id) {
            if ((int)$role_id <= 0) {
                continue;
            }
            $insert_level->bindValue(':rule_id', $rule_id, PDO::PARAM_INT);
            $insert_level->bindValue(':level', (int)$lvl, PDO::PARAM_INT);
            $insert_level->bindValue(':business_role_id', (int)$role_id, PDO::PARAM_INT);
            $insert_level->bindValue(':created_at', $now, PDO::PARAM_STR);
            $insert_level->execute();
        }
    }
}

/**
 * List team role assignments (leaders + members) for admin UI.
 */
function approval_rule_list_team_role_assignments(?int $business_role_id = null, ?int $team_id = null): array
{
    if (!approval_business_role_team_assignments_table_ready()) {
        return [];
    }

    $business_role_id = $business_role_id ?? approval_business_role_id_by_name('RISK_TEAM');
    if ($business_role_id <= 0) {
        return [];
    }

    $where = ['ubra.business_role_id = :role_id'];
    $params = [':role_id' => $business_role_id];

    if ($team_id !== null && $team_id > 0) {
        $where[] = 'ubra.team_id = :team_id';
        $params[':team_id'] = $team_id;
    }

    $db = db_open();
    $stmt = $db->prepare(
        'SELECT ubra.id, ubra.user_id, ubra.team_id, ubra.position, ubra.created_at,
                u.name AS user_name, t.name AS team_name
         FROM user_business_role_team_assignments ubra
         LEFT JOIN user u ON u.value = ubra.user_id
         LEFT JOIN team t ON t.value = ubra.team_id
         WHERE ' . implode(' AND ', $where) . '
         ORDER BY t.name ASC, ubra.position ASC, u.name ASC'
    );
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    db_close($db);

    foreach ($rows as &$row) {
        if (!empty($row['user_name']) && function_exists('try_decrypt')) {
            $row['user_name'] = try_decrypt($row['user_name']);
        }
        if (!empty($row['team_name']) && function_exists('try_decrypt')) {
            $row['team_name'] = try_decrypt($row['team_name']);
        }
    }
    unset($row);

    return $rows;
}

/**
 * Save or update per-team leader/member assignment.
 */
function approval_rule_save_team_role_assignment(
    int $user_id,
    int $business_role_id,
    int $team_id,
    string $position = 'leader'
): bool {
    if ($user_id <= 0 || $business_role_id <= 0 || $team_id <= 0 || !approval_business_role_team_assignments_table_ready()) {
        return false;
    }

    $position = in_array(strtolower($position), ['leader', 'member'], true) ? strtolower($position) : 'member';
    $now = date('Y-m-d H:i:s');

    $db = db_open();
    $stmt = $db->prepare(
        'INSERT INTO user_business_role_team_assignments
            (user_id, business_role_id, team_id, position, created_at)
         VALUES (:user_id, :role_id, :team_id, :position, :created_at)
         ON DUPLICATE KEY UPDATE position = VALUES(position)'
    );
    $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
    $stmt->bindParam(':role_id', $business_role_id, PDO::PARAM_INT);
    $stmt->bindParam(':team_id', $team_id, PDO::PARAM_INT);
    $stmt->bindParam(':position', $position, PDO::PARAM_STR);
    $stmt->bindParam(':created_at', $now, PDO::PARAM_STR);
    $ok = $stmt->execute();
    db_close($db);

    return (bool)$ok;
}

/**
 * Save leader/member assignments for multiple users on one team.
 *
 * @return array{saved:int, failed:int}
 */
function approval_rule_save_team_role_assignments(
    array $user_ids,
    int $business_role_id,
    int $team_id,
    string $position = 'leader'
): array {
    $saved = 0;
    $failed = 0;

    foreach (array_unique(array_map('intval', $user_ids)) as $user_id) {
        if ($user_id <= 0) {
            continue;
        }

        if (approval_rule_save_team_role_assignment($user_id, $business_role_id, $team_id, $position)) {
            $saved++;
        } else {
            $failed++;
        }
    }

    return ['saved' => $saved, 'failed' => $failed];
}

/**
 * Re-seed RISK_TEAM leader rows from RBAC + team.team_leader_user_id (upgrade helper).
 */
function approval_rule_reseed_risk_team_leaders($db): void
{
    if (!approval_business_role_team_assignments_table_ready()) {
        return;
    }

    $risk_team_role_id = approval_business_role_id_by_name('RISK_TEAM');
    if ($risk_team_role_id <= 0) {
        return;
    }

    $now = date('Y-m-d H:i:s');
    $insert = $db->prepare(
        'INSERT IGNORE INTO user_business_role_team_assignments
            (user_id, business_role_id, team_id, position, created_at)
         VALUES (:user_id, :business_role_id, :team_id, :position, :created_at)'
    );

    if (table_exists('role_scopes') && table_exists('roles')) {
        if (!function_exists('rbac_scope_team_lead_slug_sql_in')) {
            require_once realpath(__DIR__ . '/rbac_scope.php');
        }
        $team_lead_slugs = rbac_scope_team_lead_slug_sql_in();
        $stmt = $db->query("
            SELECT DISTINCT rs.user_id, rs.team_id
            FROM role_scopes rs
            INNER JOIN roles r ON r.id = rs.role_id
            WHERE rs.scope_type = 'TEAM'
              AND rs.team_id IS NOT NULL AND rs.team_id > 0
              AND rs.user_id IS NOT NULL AND rs.user_id > 0
              AND r.slug IN ({$team_lead_slugs})
        ");
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $insert->bindValue(':user_id', (int)$row['user_id'], PDO::PARAM_INT);
            $insert->bindValue(':business_role_id', $risk_team_role_id, PDO::PARAM_INT);
            $insert->bindValue(':team_id', (int)$row['team_id'], PDO::PARAM_INT);
            $insert->bindValue(':position', 'leader', PDO::PARAM_STR);
            $insert->bindValue(':created_at', $now, PDO::PARAM_STR);
            $insert->execute();
        }
    }

    if (field_exists_in_table('team_leader_user_id', 'team')) {
        $stmt = $db->query(
            'SELECT value AS team_id, team_leader_user_id AS user_id
             FROM team WHERE team_leader_user_id IS NOT NULL AND team_leader_user_id > 0'
        );
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $insert->bindValue(':user_id', (int)$row['user_id'], PDO::PARAM_INT);
            $insert->bindValue(':business_role_id', $risk_team_role_id, PDO::PARAM_INT);
            $insert->bindValue(':team_id', (int)$row['team_id'], PDO::PARAM_INT);
            $insert->bindValue(':position', 'leader', PDO::PARAM_STR);
            $insert->bindValue(':created_at', $now, PDO::PARAM_STR);
            $insert->execute();
        }
    }
}
