<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/vrm_rbac.php'));
require_once(realpath(__DIR__ . '/vrm_ui_access.php'));
require_once(realpath(__DIR__ . '/vrm_audit.php'));

/**
 * Log unauthorized or suspicious API access.
 */
function vrm_log_security_anomaly(string $event, array $context = []): void
{
    $payload = array_merge([
        'user_id' => (int)($_SESSION['uid'] ?? 0),
        'ip' => $_SERVER['REMOTE_ADDR'] ?? null,
        'uri' => $_SERVER['REQUEST_URI'] ?? null,
    ], $context);

    error_log('[VRM SECURITY] ' . $event . ' ' . json_encode($payload));

    if (function_exists('log_rbac_warning')) {
        log_rbac_warning($event, $payload);
    }
}

/**
 * Standard log line for rejected RBAC access (user_id + action + entity_id).
 */
function vrm_log_unauthorized_access(string $action, $entity_id = null, array $extra = []): void
{
    vrm_log_security_anomaly('Unauthorized access attempt', array_merge([
        'action' => $action,
        'entity_id' => $entity_id,
    ], $extra));
}

/**
 * Load assessment context; deny with 403 if not viewable.
 *
 * @return array<string, mixed>
 */
function vrm_require_view_assessment(mysqli $db, int $user_id, int $assessment_id, string $action): array
{
    $assessment_id = vrm_sanitize_int($assessment_id, 1);
    $ctx = vrm_assessment_load_context($db, $assessment_id);
    if ($ctx === null || !rbac_can_view_vrm_assessment($user_id, $ctx)) {
        vrm_log_unauthorized_access($action, $assessment_id, ['entity_type' => 'vrm_assessment']);
        vrm_rbac_deny_json('Assessment not found', 404);
    }

    return $ctx;
}

/**
 * PDO fragment: limit audit rows to assessments/items visible to user.
 */
function vrm_audit_visibility_sql(int $user_id): ?string
{
    if ((rbac_can($user_id, 'system_admin') || rbac_can($user_id, 'vrm.template.admin'))) {
        return null;
    }

    $uid = (int) $user_id;
    $parts = [];

    $parts[] = "al.user_id = {$uid}";

    $mysqli = @mysqli_connect(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int) DB_PORT);
    if ($mysqli) {
        $vis = vrm_sql_assessment_visibility($mysqli, $user_id, 'va');
        mysqli_close($mysqli);
        if ($vis !== null) {
            $parts[] = "(al.entity_type = 'vrm_assessment' AND al.entity_id IN (
                SELECT va.id FROM vendor_risk_assessments va WHERE {$vis}
            ))";
            $parts[] = "(al.entity_type = 'vendor_risk_item' AND al.entity_id IN (
                SELECT ri.id FROM vendor_risk_items ri
                INNER JOIN vendor_risk_assessments va ON va.id = ri.assessment_id
                WHERE {$vis}
            ))";
        }
    }

    return '(' . implode(' OR ', $parts) . ')';
}

function vrm_sanitize_int($value, int $min = 0, int $max = PHP_INT_MAX): int
{
    $n = (int)$value;

    if ($n < $min) {
        return $min;
    }
    if ($n > $max) {
        return $max;
    }

    return $n;
}

function vrm_sanitize_string($value, int $max_len = 5000): string
{
    $s = trim((string)$value);
    if (strlen($s) > $max_len) {
        $s = substr($s, 0, $max_len);
    }

    return $s;
}

function vrm_csrf_token(): string
{
    vrm_ensure_session_for_vrm();

    // Canonical VRM CSRF token — created once per session and never rotated
    // for the lifetime of the session. The VRM page renders this token and the
    // VRM APIs validate it; keeping it stable is what guarantees the browser
    // token and the API-request session token stay in sync.
    if (!isset($_SESSION['vrm_csrf_token'])
        || !is_string($_SESSION['vrm_csrf_token'])
        || $_SESSION['vrm_csrf_token'] === '') {
        $_SESSION['vrm_csrf_token'] = bin2hex(random_bytes(32));
    }

    // One-way alignment: keep the legacy shared $_SESSION['csrf_token'] pointing
    // at the canonical VRM token. The app-level generate_csrf_token() may rotate
    // csrf_token independently, so VRM validation must always rely on
    // vrm_csrf_token as the source of truth (see vrm_csrf_token_valid()).
    $_SESSION['csrf_token'] = $_SESSION['vrm_csrf_token'];
    $_SESSION['csrf_token_time'] = time();

    return (string) $_SESSION['vrm_csrf_token'];
}

function vrm_csrf_token_field(): string
{
    $t = htmlspecialchars(vrm_csrf_token(), ENT_QUOTES, 'UTF-8');

    return '<input type="hidden" name="csrf_token" value="' . $t . '">';
}

/**
 * Single canonical VRM CSRF validation policy (constant-time).
 *
 * @return bool True when $sent matches the canonical session-bound token.
 *
 * The canonical VRM token is $_SESSION['vrm_csrf_token'] — it is created once
 * per session by vrm_csrf_token() and never rotates. $_SESSION['csrf_token'] is
 * accepted only as a legacy alias and NEVER as a second independently-rotating
 * token: it is honoured either when the canonical token has not been
 * established yet (app-token-only session) or when it is still aligned with
 * the canonical token. This prevents generate_csrf_token()'s hourly rotation
 * from being accepted as an alternative VRM token.
 */
function vrm_csrf_token_valid(string $sent): bool
{
    $expected_vrm = (string) ($_SESSION['vrm_csrf_token'] ?? '');

    if ($expected_vrm !== '' && hash_equals($expected_vrm, $sent)) {
        return true;
    }

    $expected_app = (string) ($_SESSION['csrf_token'] ?? '');
    if ($expected_app === '') {
        return false;
    }

    // Canonical VRM token not established yet → the shared app token is the
    // only session-bound token available (legacy compatibility).
    if ($expected_vrm === '') {
        return hash_equals($expected_app, $sent);
    }

    // Canonical token established → accept the app token only while it is still
    // aligned with the canonical token (no independent rotation).
    return hash_equals($expected_app, $expected_vrm) && hash_equals($expected_app, $sent);
}

/**
 * Verify CSRF on mutating API requests (POST).
 */
function vrm_verify_csrf(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        return;
    }

    vrm_ensure_session_for_vrm();

    $sent = (string) ($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');

    if ($sent !== '' && vrm_csrf_token_valid($sent)) {
        return;
    }

    // csrf-magic.js (jQuery.ajax hook) injects __csrf_magic on POST requests.
    $csrf_magic_name = $GLOBALS['csrf']['input-name'] ?? '__csrf_magic';
    if (!empty($_POST[$csrf_magic_name]) && function_exists('csrf_check')) {
        if (csrf_check(false)) {
            return;
        }
    }

    vrm_log_security_anomaly('csrf_validation_failed', [
        'action' => $_POST['action'] ?? '',
        'reason' => $sent === '' ? 'missing' : 'mismatch',
    ]);
    vrm_rbac_deny_json('Invalid or missing CSRF token', 403);
}

/**
 * Validate CSRF for HTML form POST (non-terminating).
 */
function vrm_validate_post_csrf(?string $token = null): bool
{
    vrm_ensure_session_for_vrm();

    $sent = (string) ($token ?? $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if ($sent === '') {
        $magic = $GLOBALS['csrf']['input-name'] ?? '__csrf_magic';
        $sent = (string) ($_POST[$magic] ?? '');
    }

    if ($sent !== '' && vrm_csrf_token_valid($sent)) {
        return true;
    }

    $magic = $GLOBALS['csrf']['input-name'] ?? '__csrf_magic';
    if (!empty($_POST[$magic]) && function_exists('csrf_check')) {
        return csrf_check(false);
    }

    return false;
}

/**
 * User may view VRM audit logs.
 */
function rbac_can_view_audit_logs(int $user_id): bool
{
    vrm_rbac_bootstrap();

    if (!function_exists('vrm_user_has_thirdparty_read_capability')) {
        require_once realpath(__DIR__ . '/vrm_ui_access.php');
    }

    return vrm_user_has_thirdparty_read_capability($user_id, VRM_CAP_THIRDPARTY_AUDIT_VIEW);
}

function vrm_require_vendor_catalog_view(int $user_id): void
{
    if (tprm_has_access($user_id)) {
        return;
    }

    if ((rbac_can($user_id, 'system_admin') || rbac_can($user_id, 'vrm.template.admin'))
        || rbac_can($user_id, 'vrm.assessment.view')) {
        return;
    }
    if (vrm_user_has_any_rbac_assignment($user_id) || vrm_has_permission($user_id, VRM_PERM_VIEW)) {
        return;
    }
    vrm_log_unauthorized_access('vendor_catalog_view', null);
    vrm_rbac_deny_json('Vendor catalog access denied', 403);
}

function vrm_require_vendor_catalog_edit(int $user_id): void
{
    if (tprm_has_access($user_id)) {
        return;
    }

    if ((rbac_can($user_id, 'system_admin') || rbac_can($user_id, 'vrm.template.admin'))
        || rbac_can($user_id, 'vrm.vendor.catalog_edit')) {
        return;
    }
    if (!function_exists('rbac_sidebar_is_system_admin')) {
        require_once(realpath(__DIR__ . '/../../includes/sidebar_visibility.php'));
    }
    if (rbac_sidebar_is_system_admin($user_id)) {
        return;
    }
    if (rbac_can_admin_vrm($user_id)) {
        return;
    }
    if (vrm_has_permission($user_id, VRM_PERM_VENDOR_EDIT)
        || vrm_has_permission($user_id, VRM_PERM_CREATE)
        || vrm_has_permission($user_id, VRM_PERM_EDIT)) {
        return;
    }
    vrm_log_unauthorized_access('vendor_catalog_edit', null);
    vrm_rbac_deny_json('Vendor catalog edit denied', 403);
}

/**
 * Resolve vendor owner display name for a user id (user.value).
 */
function vrm_vendor_owner_display_name(mysqli $db, int $user_id): string
{
    if ($user_id <= 0) {
        return '';
    }

    $stmt = mysqli_prepare($db, 'SELECT `name` FROM `user` WHERE `value` = ? LIMIT 1');
    if ($stmt === false) {
        return '';
    }
    mysqli_stmt_bind_param($stmt, 'i', $user_id);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    mysqli_stmt_close($stmt);

    $name = trim((string) ($row['name'] ?? ''));

    return $name !== '' ? $name : ('User ' . $user_id);
}

/**
 * Default owner for vendor create — session user when request omits owner.
 */
function vrm_vendor_default_owner(mysqli $db, int $user_id, ?string $requested_owner = null): string
{
    $requested = trim((string) ($requested_owner ?? ''));
    if ($requested !== '') {
        return vrm_sanitize_string($requested, 100);
    }

    return vrm_sanitize_string(vrm_vendor_owner_display_name($db, $user_id), 100);
}

/**
 * Find vendor by exact name (case-insensitive, any status).
 *
 * @return array<string, mixed>|null
 */
function vrm_vendor_find_by_name(mysqli $db, string $name): ?array
{
    $name = trim($name);
    if ($name === '') {
        return null;
    }

    $stmt = mysqli_prepare(
        $db,
        'SELECT id, name, service_type, criticality, owner, status, created_by_user_id
         FROM vendors
         WHERE LOWER(name) = LOWER(?)
         LIMIT 1'
    );
    if ($stmt === false) {
        return null;
    }
    mysqli_stmt_bind_param($stmt, 's', $name);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    mysqli_stmt_close($stmt);

    return is_array($row) ? $row : null;
}

/**
 * SQL: global active vendor catalog.
 *
 * Vendor visibility is deliberately independent of assessment ownership and
 * assignments. Access to assessments remains scoped by
 * vrm_sql_assessment_visibility().
 */
function vrm_sql_vendor_visibility(mysqli $db, int $user_id, string $vendor_alias = 'v'): ?string
{
    $va = preg_replace('/[^a-zA-Z0-9_]/', '', $vendor_alias) ?: 'v';

    return "{$va}.status = 'Active'";
}

/**
 * User may read an active vendor master record from the global catalog.
 */
function vrm_user_can_access_vendor(mysqli $db, int $user_id, int $vendor_id): bool
{
    if ($vendor_id <= 0) {
        return false;
    }

    $vis = vrm_sql_vendor_visibility($db, $user_id, 'v');

    $stmt = mysqli_prepare(
        $db,
        "SELECT v.id FROM vendors v WHERE v.id = ? AND ({$vis}) LIMIT 1"
    );
    if ($stmt === false) {
        return false;
    }
    mysqli_stmt_bind_param($stmt, 'i', $vendor_id);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $ok = $res && mysqli_fetch_assoc($res);
    mysqli_stmt_close($stmt);

    return (bool) $ok;
}

/**
 * @return never
 */
function vrm_require_vendor_access(mysqli $db, int $user_id, int $vendor_id, string $action = 'view'): void
{
    if (vrm_user_can_access_vendor($db, $user_id, $vendor_id)) {
        return;
    }

    vrm_log_unauthorized_access($action . '_vendor', $vendor_id, ['entity_type' => 'vendor']);
    vrm_rbac_deny_json('Vendor not found', 404);
}

/**
 * Simple rate limit for approval mutations (per user, 30/min).
 */
function vrm_rate_limit_approval(int $user_id): void
{
    $key = 'vrm_approval_rl_' . $user_id;
    $now = time();
    if (!isset($_SESSION[$key]) || !is_array($_SESSION[$key])) {
        $_SESSION[$key] = ['start' => $now, 'count' => 0];
    }
    $bucket = &$_SESSION[$key];
    if ($now - (int)$bucket['start'] > 60) {
        $bucket = ['start' => $now, 'count' => 0];
    }
    $bucket['count'] = (int)$bucket['count'] + 1;
    if ($bucket['count'] > 30) {
        vrm_log_security_anomaly('approval_rate_limit_exceeded', ['user_id' => $user_id]);
        vrm_rbac_deny_json('Too many approval requests. Please wait and try again.', 429);
    }
}

/**
 * User may access a team_id (risks.team_id / team.value semantics).
 * Allows TPRM/admin, VRM team roles, or SimpleRisk user_to_team membership.
 */
function vrm_user_can_access_team_id(int $user_id, int $team_id): bool
{
    if ($team_id <= 0) {
        return false;
    }

    if (function_exists('tprm_has_access') && tprm_has_access($user_id)) {
        return true;
    }

    if ((rbac_can($user_id, 'system_admin') || rbac_can($user_id, 'vrm.template.admin'))) {
        return true;
    }

    if (vrm_user_has_role_on_teams($user_id, ['COORDINATOR', 'RISK_COORDINATOR', 'TEAM_LEAD', 'GLOBAL_ADMIN'], [$team_id])) {
        return true;
    }

    // Assessment owners often have user_to_team membership without COORDINATOR role.
    if (function_exists('get_user_teams')) {
        $member_teams = sanitize_int_array(get_user_teams($user_id));
        if (in_array($team_id, $member_teams, true)) {
            return true;
        }
    }

    return false;
}

/**
 * Load risk item row after access check (prevents IDOR).
 *
 * @return array<string, mixed>
 */
function vrm_require_risk_item_access(mysqli $db, int $user_id, int $risk_item_id, string $capability): array
{
    $risk_item_id = vrm_sanitize_int($risk_item_id, 1);
    if ($risk_item_id <= 0) {
        vrm_log_security_anomaly('invalid_risk_item_id', ['risk_item_id' => $risk_item_id]);
        vrm_rbac_deny_json('Invalid risk item', 400);
    }

    $stmt = mysqli_prepare($db, 'SELECT * FROM vendor_risk_items WHERE id = ? LIMIT 1');
    if ($stmt === false) {
        vrm_rbac_deny_json('Database error', 500);
    }
    mysqli_stmt_bind_param($stmt, 'i', $risk_item_id);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    mysqli_stmt_close($stmt);

    if (!$row) {
        vrm_rbac_deny_json('Risk item not found', 404);
    }

    $assessment_id = (int)($row['assessment_id'] ?? 0);
    $assessment = vrm_require_assessment_access($db, $user_id, $assessment_id, $capability === 'edit' ? 'edit' : 'view');

    $item_team = (int)($row['team_id'] ?? 0);
    if ($item_team <= 0) {
        $item_team = (int)($row['implementation_team_id'] ?? 0);
    }

    if ($item_team > 0 && !(rbac_can($user_id, 'system_admin') || rbac_can($user_id, 'vrm.template.admin'))) {
        $assessment_teams = $assessment['team_ids'] ?? [];
        $on_assessment = in_array($item_team, $assessment_teams, true);
        $on_assignment = vrm_user_can_access_team_id($user_id, $item_team);
        $creator = vrm_user_is_assessment_creator($user_id, $assessment);

        if (!$on_assessment && !$on_assignment && !$creator
            && !rbac_can_view_vrm_assessment($user_id, $assessment)) {
            vrm_log_unauthorized_access('risk_item_access', $risk_item_id, [
                'entity_type' => 'vendor_risk_item',
                'team_id' => $item_team,
                'reason' => 'cross_team',
            ]);
            vrm_rbac_deny_json('Access denied for this risk item team scope', 403);
        }
    }

    if ($capability === 'edit' && !rbac_can_edit_vrm_assessment($user_id, $assessment)) {
        vrm_log_unauthorized_access('risk_item_edit', $risk_item_id, [
            'entity_type' => 'vendor_risk_item',
            'assessment_id' => $assessment_id,
        ]);
        vrm_rbac_deny_json('Assessment is not editable', 403);
    }

    $row['_assessment'] = $assessment;

    return $row;
}

/**
 * SQL predicate: vendor_risk_items row matches one of the team IDs (schema-aware).
 * Returns null when the database has no team linkage columns on vendor_risk_items.
 */
function vrm_sql_vendor_risk_item_team_predicate(mysqli $db, string $ri_alias, string $team_id_in_list): ?string
{
    $conds = [];
    if (vrm_table_has_column($db, 'vendor_risk_items', 'team_id')) {
        $conds[] = "({$ri_alias}.team_id IS NOT NULL AND {$ri_alias}.team_id > 0 AND {$ri_alias}.team_id IN ({$team_id_in_list}))";
    }
    if (vrm_table_has_column($db, 'vendor_risk_items', 'implementation_team_id')) {
        $conds[] = "({$ri_alias}.implementation_team_id IS NOT NULL AND {$ri_alias}.implementation_team_id > 0 AND {$ri_alias}.implementation_team_id IN ({$team_id_in_list}))";
    }
    if (vrm_table_has_column($db, 'vendor_risk_items', 'linked_risk_id')) {
        $conds[] = "EXISTS (
            SELECT 1 FROM risks r
            WHERE r.id = {$ri_alias}.linked_risk_id AND r.team_id IN ({$team_id_in_list})
        )";
    }

    if ($conds === []) {
        return null;
    }

    return '(' . implode(' OR ', $conds) . ')';
}

/**
 * SQL fragment AND (...) for assessment visibility, or null if unrestricted.
 */
function vrm_sql_assessment_visibility(mysqli $db, int $user_id, string $alias = 'a'): ?string
{
    if (tprm_has_access($user_id)) {
        return null;
    }

    if (vrm_user_is_risk_team_role($user_id)) {
        return null;
    }

    if ((rbac_can($user_id, 'system_admin') || rbac_can($user_id, 'vrm.template.admin'))) {
        return null;
    }

    foreach (vrm_get_user_rbac_assignments($user_id) as $a) {
        if (($a['scope_type'] ?? '') === 'GLOBAL' && vrm_has_permission($user_id, VRM_PERM_VIEW)) {
            return null;
        }
    }

    $uid = (int)$user_id;
    $parts = ["{$alias}.requested_by = {$uid}"];

    // Assignment is an official authorization source: active workflow assignments
    // (TEAM_LEADER / REVIEWER) grant list visibility. Single EXISTS subquery — no
    // per-assessment lookups, so list/dashboard/reporting stay O(1) per user.
    if (vrm_table_exists($db, 'vrm_assessment_assignments')) {
        $parts[] = "EXISTS (
            SELECT 1 FROM vrm_assessment_assignments aa
            WHERE aa.assessment_id = {$alias}.id
              AND aa.assigned_user_id = {$uid}
              AND aa.assigned_role IN ('TEAM_LEADER','REVIEWER')
              AND aa.status IN ('ASSIGNED','ACCEPTED','IN_PROGRESS')
        )";
    }

    $team_ids = vrm_all_team_ids_from_assignments($user_id);
    if (!empty($team_ids)) {
        $in = implode(',', array_map('intval', $team_ids));
        $team_pred = vrm_sql_vendor_risk_item_team_predicate($db, 'ri', $in);
        if ($team_pred !== null) {
            $parts[] = "EXISTS (
                SELECT 1 FROM vendor_risk_items ri
                WHERE ri.assessment_id = {$alias}.id AND {$team_pred}
            )";
        }
    }

    $assignments = vrm_get_user_rbac_assignments($user_id);
    $center_ids = [];
    foreach ($assignments as $a) {
        if (($a['role'] ?? '') === 'CENTER_DIRECTOR' && !empty($a['center_id'])) {
            $center_ids[] = (int)$a['center_id'];
        }
    }
    if (!empty($center_ids) && vrm_table_has_column($db, 'team', 'center_id')) {
        $cin = implode(',', array_unique($center_ids));
        if (vrm_table_has_column($db, 'vendor_risk_items', 'team_id')
            || vrm_table_has_column($db, 'vendor_risk_items', 'implementation_team_id')) {
            $parts[] = "EXISTS (
                SELECT 1 FROM vendor_risk_items ri
                INNER JOIN team t ON t.value = COALESCE(NULLIF(ri.team_id, 0), ri.implementation_team_id)
                WHERE ri.assessment_id = {$alias}.id AND t.center_id IN ({$cin})
            )";
        } elseif (vrm_table_has_column($db, 'vendor_risk_items', 'linked_risk_id')) {
            $parts[] = "EXISTS (
                SELECT 1 FROM vendor_risk_items ri
                INNER JOIN risks r ON r.id = ri.linked_risk_id
                INNER JOIN team t ON t.value = r.team_id
                WHERE ri.assessment_id = {$alias}.id AND t.center_id IN ({$cin})
            )";
        }
    }

    if (vrm_table_exists($db, 'vrm_approval_history')) {
        $parts[] = "EXISTS (
            SELECT 1 FROM vrm_approval_history h
            WHERE h.assessment_id = {$alias}.id AND h.approver_id = {$uid}
        )";
    }

    if (count($parts) === 0) {
        return '0=1';
    }

    return '(' . implode(' OR ', $parts) . ')';
}

/**
 * Filter list of assessments to those visible to user (reporting JSON paths).
 *
 * @param array<int, array<string, mixed>> $rows
 * @return array<int, array<string, mixed>>
 */
function vrm_filter_assessments_for_user(mysqli $db, int $user_id, array $rows): array
{
    if (tprm_has_access($user_id)) {
        return $rows;
    }

    if ((rbac_can($user_id, 'system_admin') || rbac_can($user_id, 'vrm.template.admin'))) {
        return $rows;
    }

    $out = [];
    foreach ($rows as $row) {
        $ctx = vrm_assessment_load_context($db, (int)($row['id'] ?? 0));
        if ($ctx && rbac_can_view_vrm_assessment($user_id, $ctx)) {
            $out[] = $row;
        }
    }

    return $out;
}

/**
 * Allowed keys for risk item mass assignment.
 */
function vrm_risk_item_allowed_fields(): array
{
    return [
        'title', 'description', 'inherent_impact', 'inherent_likelihood',
        'residual_impact', 'residual_likelihood', 'control', 'mitigation',
        'owner', 'status', 'team_id', 'implementation_team_id',
        'current_impact', 'current_likelihood', 'coordinator_team_ids',
    ];
}

function vrm_pick_allowed_fields(array $source, array $allowed): array
{
    $out = [];
    foreach ($allowed as $key) {
        if (array_key_exists($key, $source)) {
            $out[$key] = $source[$key];
        }
    }

    return $out;
}
