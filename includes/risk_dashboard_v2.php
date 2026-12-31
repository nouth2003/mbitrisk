<?php


require_once(realpath(__DIR__ . '/risk_id_helper.php'));
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * 3-layer risk dashboard: OFFICIAL / PIPELINE / OVERDUE.
 */

require_once realpath(__DIR__ . '/risk_approval.php');
require_once realpath(__DIR__ . '/reporting.php');
require_once realpath(__DIR__ . '/risk_analytics.php');

const RISK_DASHBOARD_V2_LAYER_OFFICIAL = 'OFFICIAL';
const RISK_DASHBOARD_V2_LAYER_PIPELINE = 'PIPELINE';
const RISK_DASHBOARD_V2_LAYER_OVERDUE = 'OVERDUE';
const RISK_DASHBOARD_V2_LAYER_ALL = 'ALL';

const RISK_DASHBOARD_V2_CACHE_TTL = 300;

/**
 * @return string[]
 */
function risk_dashboard_v2_layer_values(): array
{
    return [
        RISK_DASHBOARD_V2_LAYER_OFFICIAL,
        RISK_DASHBOARD_V2_LAYER_PIPELINE,
        RISK_DASHBOARD_V2_LAYER_OVERDUE,
        RISK_DASHBOARD_V2_LAYER_ALL,
    ];
}

function risk_dashboard_v2_layer_from_request(): string
{
    $layer = isset($_GET['layer']) ? strtoupper(trim((string)$_GET['layer'])) : '';

    return in_array($layer, risk_dashboard_v2_layer_values(), true)
        ? $layer
        : RISK_DASHBOARD_V2_LAYER_OFFICIAL;
}

/**
 * Maps spec risk_status values to approval_status (primary) with status fallback.
 */
function risk_dashboard_v2_official_sql(string $alias = 'r'): string
{
    $a = preg_replace('/[^a-zA-Z0-9_]/', '', $alias) ?: 'r';

    if (risk_approval_columns_ready()) {
        return "UPPER(TRIM(COALESCE({$a}.approval_status, ''))) = 'APPROVED'";
    }

    return "LOWER(TRIM({$a}.status)) NOT IN ('closed')";
}

function risk_dashboard_v2_pipeline_sql(string $alias = 'r'): string
{
    $a = preg_replace('/[^a-zA-Z0-9_]/', '', $alias) ?: 'r';

    if (risk_approval_columns_ready()) {
        return "UPPER(TRIM(COALESCE({$a}.approval_status, ''))) IN ('PENDING_APPROVAL', 'PENDING', 'REJECTED', 'DRAFT', 'ESCALATED')";
    }

    return "LOWER(TRIM({$a}.status)) IN ('new', 'imported', 'reopened')";
}

function risk_dashboard_v2_overdue_sql(string $alias = 'r'): string
{
    $a = preg_replace('/[^a-zA-Z0-9_]/', '', $alias) ?: 'r';
    $parts = [];

    if (function_exists('table_exists') && table_exists('approval_steps') && table_exists('approval_instances')) {
        $parts[] = "EXISTS (
            SELECT 1 FROM approval_instances ai
            INNER JOIN approval_steps s ON s.approval_instance_id = ai.id
            WHERE ai.risk_id = {$a}.id
              AND UPPER(TRIM(ai.status)) = 'PENDING'
              AND UPPER(TRIM(s.status)) = 'PENDING'
              AND s.due_date IS NOT NULL
              AND s.due_date < NOW()
        )";
    }

    if (field_exists_in_table('approval_due_date', 'risks')) {
        $parts[] = "({$a}.approval_due_date IS NOT NULL AND {$a}.approval_due_date < NOW())";
    }

    if (field_exists_in_table('mitigation_due_date', 'risks')) {
        $parts[] = "({$a}.mitigation_due_date IS NOT NULL AND {$a}.mitigation_due_date < NOW())";
    } elseif (table_exists('mitigations')) {
        $parts[] = "EXISTS (
            SELECT 1 FROM mitigations m
            WHERE m.risk_id = {$a}.id
              AND m.planning_date IS NOT NULL
              AND m.planning_date != '0000-00-00'
              AND m.planning_date < CURDATE()
        )";
    }

    if (field_exists_in_table('next_review_date', 'risks')) {
        $parts[] = "({$a}.next_review_date IS NOT NULL AND {$a}.next_review_date < CURDATE())";
    } elseif (table_exists('mgmt_reviews')) {
        $parts[] = "EXISTS (
            SELECT 1 FROM mgmt_reviews mr
            WHERE mr.risk_id = {$a}.id
              AND mr.next_review IS NOT NULL
              AND mr.next_review != ''
              AND mr.next_review != '0000-00-00'
              AND mr.next_review < CURDATE()
        )";
    }

    return !empty($parts) ? '(' . implode(' OR ', $parts) . ')' : '0=1';
}

function risk_dashboard_v2_layer_sql(string $layer, string $alias = 'r'): string
{
    switch (strtoupper($layer)) {
        case RISK_DASHBOARD_V2_LAYER_OFFICIAL:
            return risk_dashboard_v2_official_sql($alias);
        case RISK_DASHBOARD_V2_LAYER_PIPELINE:
            return risk_dashboard_v2_pipeline_sql($alias);
        case RISK_DASHBOARD_V2_LAYER_OVERDUE:
            return risk_dashboard_v2_overdue_sql($alias);
        case RISK_DASHBOARD_V2_LAYER_ALL:
            return '1=1';
        default:
            return risk_dashboard_v2_official_sql($alias);
    }
}

function risk_dashboard_v2_scope_sql(string $alias = 'r', ?int $user_id = null): string
{
    $user_id = $user_id ?? (int)($_SESSION['uid'] ?? 0);
    if ($user_id <= 0) {
        return ' AND 0=1';
    }

    if (function_exists('rbac_can') && rbac_can($user_id, 'view_all_risks')) {
        return '';
    }

    $scope = get_risk_scope_query_fragment($user_id, $alias);

    return $scope['condition'] === '1=1' ? '' : ' AND (' . $scope['condition'] . ')';
}

function risk_dashboard_v2_team_separation_sql(string $alias = 'r'): array
{
    if (!function_exists('team_separation_extra') || !team_separation_extra()) {
        return ['from' => '', 'where' => ''];
    }

    require_once realpath(__DIR__ . '/../extras/separation/index.php');

    return [
        'from' => "
            LEFT JOIN risk_to_team rtt_sep ON {$alias}.id = rtt_sep.risk_id
            LEFT JOIN risk_to_additional_stakeholder rtas_sep ON {$alias}.id = rtas_sep.risk_id
        ",
        'where' => ' AND ' . get_user_teams_query($alias),
    ];
}

/**
 * @return array<int, array<string, mixed>>
 */
function risk_dashboard_v2_query_risks(string $layer, ?int $user_id = null): array
{
    $user_id = $user_id ?? (int)($_SESSION['uid'] ?? 0);
    $alias = 'r';
    $layer_sql = risk_dashboard_v2_layer_sql($layer, $alias);
    $scope_sql = risk_dashboard_v2_scope_sql($alias, $user_id);
    $sep = risk_dashboard_v2_team_separation_sql($alias);

    $db = db_open();
    $sql = "
        SELECT
            {$alias}.id AS internal_id,
            {$alias}.risk_code,
            {$alias}.subject,
            {$alias}.status,
            {$alias}.owner,
            {$alias}.submission_date,
            {$alias}.approval_status,
            rs.calculated_risk,
            rs.current_risk,
            rs.CLASSIC_likelihood,
            rs.CLASSIC_impact,
            rs.current_likelihood,
            rs.current_impact,
            u.name AS owner_name
        FROM risks {$alias}
        INNER JOIN risk_scoring rs ON {$alias}.id = rs.id
        LEFT JOIN user u ON {$alias}.owner = u.value
        {$sep['from']}
        WHERE {$alias}.status != 'Closed'
          AND ({$layer_sql})
          {$scope_sql}
          {$sep['where']}
        GROUP BY {$alias}.id
        ORDER BY {$alias}.id DESC
    ";

    $stmt = $db->prepare($sql);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    if ($rows !== []) {
        $debug_recompute = !empty($GLOBALS['risk_score_debug_recompute'])
            || (isset($_REQUEST['debug_recompute']) && (string) $_REQUEST['debug_recompute'] === '1');
        $has_denorm = function_exists('field_exists_in_table')
            && field_exists_in_table('risk_score_current', 'risks');
        if ($debug_recompute || !$has_denorm) {
            if (!function_exists('risk_calculation_apply_ssot_to_risk_rows')) {
                require_once realpath(__DIR__ . '/risk_calculation.php');
            }
            foreach ($rows as &$row) {
                if (!isset($row['id']) && isset($row['internal_id'])) {
                    $row['id'] = (int) $row['internal_id'];
                }
            }
            unset($row);
            risk_calculation_apply_ssot_to_risk_rows($rows);
        }
    }

    return $rows;
}

function get_official_risks(?int $user_id = null): array
{
    return risk_dashboard_v2_query_risks(RISK_DASHBOARD_V2_LAYER_OFFICIAL, $user_id);
}

function get_pipeline_risks(?int $user_id = null): array
{
    return risk_dashboard_v2_query_risks(RISK_DASHBOARD_V2_LAYER_PIPELINE, $user_id);
}

function get_overdue_risks(?int $user_id = null): array
{
    return risk_dashboard_v2_query_risks(RISK_DASHBOARD_V2_LAYER_OVERDUE, $user_id);
}

function risk_dashboard_v2_can_view_layer(string $layer, ?int $user_id = null): bool
{
    $user_id = $user_id ?? (int)($_SESSION['uid'] ?? 0);
    if ($user_id <= 0) {
        return false;
    }

    $layer = strtoupper(trim($layer));

    if (in_array($layer, [RISK_DASHBOARD_V2_LAYER_OFFICIAL, RISK_DASHBOARD_V2_LAYER_ALL], true)) {
        return true;
    }

    if ($layer === RISK_DASHBOARD_V2_LAYER_PIPELINE) {
        if (function_exists('rbac_can') && rbac_can($user_id, 'reporting_admin_access')) {
            return true;
        }
        if (function_exists('get_user_pending_approval_count') && get_user_pending_approval_count($user_id) > 0) {
            return true;
        }
        $pipeline_rows = get_pipeline_risks($user_id);
        foreach ($pipeline_rows as $row) {
            if ((int)($row['owner'] ?? 0) === $user_id) {
                return true;
            }
            $internal_id = (int)($row['internal_id'] ?? 0);
            $display_id = function_exists('get_display_risk_id')
                ? get_display_risk_id($internal_id)
                : (risk_get_display_id((int) $internal_id));
            if (function_exists('is_user_approver') && is_user_approver($user_id, $display_id)) {
                return true;
            }
        }

        return false;
    }

    if ($layer === RISK_DASHBOARD_V2_LAYER_OVERDUE) {
        if (function_exists('rbac_can') && rbac_can($user_id, 'system_admin')) {
            return true;
        }
        if (function_exists('rbac_can') && rbac_can($user_id, 'reporting_admin_access')) {
            return true;
        }
        if (function_exists('is_risk_supervisor_role') && is_risk_supervisor_role($user_id)) {
            return true;
        }
        if (function_exists('is_risk_mgmt_viewer_role') && is_risk_mgmt_viewer_role($user_id)) {
            return true;
        }

        return false;
    }

    return true;
}

function risk_dashboard_v2_cache_key(string $suffix, ?int $user_id = null): string
{
    $user_id = $user_id ?? (int)($_SESSION['uid'] ?? 0);

    return 'risk_dashboard_v2_' . $suffix . '_' . $user_id;
}

/**
 * APCu dashboard cache is bypassed when V2 scoring is active (scores are computed, not cached columns).
 */
function risk_dashboard_v2_cache_enabled(): bool
{
    if (!function_exists('risk_calculation_should_defer_score_sort_to_php')) {
        require_once realpath(__DIR__ . '/risk_calculation.php');
    }

    return !risk_calculation_should_defer_score_sort_to_php();
}

/**
 * Clear dashboard APCu entries (all users or one user).
 */
function risk_dashboard_v2_cache_invalidate(?int $user_id = null): void
{
    if (!function_exists('apcu_delete') || !function_exists('apcu_enabled') || !apcu_enabled()) {
        return;
    }

    if ($user_id !== null && $user_id > 0) {
        apcu_delete(risk_dashboard_v2_cache_key('official_pie_ssot', $user_id));
        apcu_delete(risk_dashboard_v2_cache_key('official', $user_id));

        return;
    }

    if (class_exists('APCUIterator', false)) {
        try {
            $iter = new APCUIterator('/^risk_dashboard_v2_/', APC_ITER_KEY);
            foreach ($iter as $entry) {
                if (!empty($entry['key'])) {
                    apcu_delete($entry['key']);
                }
            }
        } catch (Throwable $e) {
            // APCu iterator unavailable — safe no-op
        }
    }
}

/**
 * @return mixed|null
 */
function risk_dashboard_v2_cache_get(string $key)
{
    if (!risk_dashboard_v2_cache_enabled()) {
        return null;
    }

    if (function_exists('apcu_fetch') && apcu_enabled()) {
        $cached = apcu_fetch($key, $success);
        if ($success) {
            return $cached;
        }
    }

    return null;
}

function risk_dashboard_v2_cache_set(string $key, $data, int $ttl = RISK_DASHBOARD_V2_CACHE_TTL): void
{
    if (!risk_dashboard_v2_cache_enabled()) {
        return;
    }

    if (function_exists('apcu_store') && apcu_enabled()) {
        apcu_store($key, $data, $ttl);
    }
}

/**
 * @param array<int, array<string, mixed>> $rows
 * @return array<int, array<string, mixed>>
 */
function risk_dashboard_v2_rows_to_analytics_risks(array $rows): array
{
    $out = [];
    $debug_recompute = !empty($GLOBALS['risk_score_debug_recompute'])
        || (isset($_REQUEST['debug_recompute']) && (string) $_REQUEST['debug_recompute'] === '1');
    $bulk = [];

    if ($rows !== [] && $debug_recompute) {
        if (!function_exists('risk_calculation_prefetch_ssot_bulk')) {
            require_once realpath(__DIR__ . '/risk_calculation.php');
        }
        $prefetch_rows = [];
        foreach ($rows as $row) {
            $internal_id = (int) ($row['internal_id'] ?? 0);
            if ($internal_id > 0) {
                $prefetch_rows[] = ['id' => $internal_id];
            }
        }
        if ($prefetch_rows !== []) {
            $bulk = risk_calculation_prefetch_ssot_bulk($prefetch_rows);
        }
    }

    foreach ($rows as $row) {
        $internal_id = (int)($row['internal_id'] ?? 0);
        $display_id = function_exists('get_display_risk_id')
            ? get_display_risk_id($internal_id)
            : (risk_get_display_id((int) $internal_id));
        $risk_code = (string)($row['risk_code'] ?? '');
        $public_id = function_exists('format_risk_public_identifier')
            ? format_risk_public_identifier($risk_code, $internal_id)
            : (string)$display_id;

        $inherent_l = max(0, (int)($row['CLASSIC_likelihood'] ?? 0));
        $inherent_i = max(0, (int)($row['CLASSIC_impact'] ?? 0));
        $inherent_score = (float)($row['calculated_risk'] ?? 0);

        $current_l = (int)($row['current_likelihood'] ?? 0);
        $current_i = (int)($row['current_impact'] ?? 0);
        $current_score = (float)($row['current_risk'] ?? 0);

        if ($current_l < 1 || $current_i < 1) {
            $current_l = $inherent_l;
            $current_i = $inherent_i;
            $current_score = $inherent_score;
        }

        $inherent_fb = [
            'likelihood' => $inherent_l,
            'impact' => $inherent_i,
            'score' => $inherent_score,
        ];
        $current_fb = [
            'likelihood' => $current_l,
            'impact' => $current_i,
            'score' => $current_score > 0 ? $current_score : $inherent_score,
        ];

        if ($debug_recompute && $bulk !== []) {
            $inherent_pos = risk_calculation_heatmap_leg_position($display_id, 'inherent', $inherent_fb, $bulk);
            $current_pos = risk_calculation_heatmap_leg_position($display_id, 'current', $current_fb, $bulk);
        } else {
            $inherent_pos = $inherent_fb;
            $current_pos = $current_fb;
        }

        $out[] = [
            'internal_id' => $internal_id,
            'display_id' => $display_id,
            'risk_id' => $display_id,
            'risk_code' => $risk_code,
            'public_id' => $public_id,
            'subject' => function_exists('try_decrypt') ? try_decrypt($row['subject'] ?? '') : (string)($row['subject'] ?? ''),
            'inherent' => $inherent_pos,
            'current' => $current_pos,
            'residual_source' => ($current_pos['likelihood'] !== $inherent_pos['likelihood']
                || $current_pos['impact'] !== $inherent_pos['impact']) ? 'control_effectiveness' : 'inherent',
        ];
    }

    return $out;
}

/**
 * Canonical risk levels for pie buckets (severity order).
 *
 * @return list<string>
 */
function risk_dashboard_v2_pie_level_order(): array
{
    return ['Very High', 'High', 'Medium', 'Low', 'Insignificant'];
}

/**
 * @return array<string, array{label:string, data:int, color:string}>
 */
function risk_dashboard_v2_init_level_pie_buckets(): array
{
    if (!function_exists('getRiskColor')) {
        require_once realpath(__DIR__ . '/risk_color_config.php');
    }

    $buckets = [];
    foreach (risk_dashboard_v2_pie_level_order() as $canonical) {
        $buckets[$canonical] = [
            'label' => resolve_risk_level_display_label($canonical),
            'data' => 0,
            'color' => getRiskColor($canonical),
        ];
    }

    return $buckets;
}

/**
 * @param array<int, array<string, mixed>> $rows
 * @return array{total:int, high:int, pie:array<int,array{label:string,data:int,color:string}>}
 */
function risk_dashboard_v2_official_kpi_and_pie(array $rows): array
{
    $risk_levels = get_risk_levels();
    $high_threshold = (float)($risk_levels[1]['value'] ?? 0);
    $buckets = risk_dashboard_v2_init_level_pie_buckets();

    $high_count = 0;

    foreach ($rows as $row) {
        $impact = (int)($row['CLASSIC_impact'] ?? 0);
        $likelihood = (int)($row['CLASSIC_likelihood'] ?? 0);
        $score = (float)($row['calculated_risk'] ?? 0);
        if ($score <= 0 && $impact > 0 && $likelihood > 0) {
            $score = calculate_risk_score($impact, $likelihood);
        }

        $canonical = get_risk_level($impact, $likelihood, $score);
        if ($canonical === '' || !isset($buckets[$canonical])) {
            $canonical = 'Insignificant';
        }
        $buckets[$canonical]['data']++;

        if ($score >= $high_threshold) {
            $high_count++;
        }
    }

    $pie = [];
    foreach (risk_dashboard_v2_pie_level_order() as $canonical) {
        if ($buckets[$canonical]['data'] > 0) {
            $pie[] = $buckets[$canonical];
        }
    }

    return [
        'total' => count($rows),
        'high' => $high_count,
        'pie' => $pie,
    ];
}

/**
 * @return array{total:int, high:int, pie:array, heatmap:array, analytics_rows:array}
 */
function risk_dashboard_v2_official_bundle(?int $user_id = null): array
{
    $user_id = $user_id ?? (int)($_SESSION['uid'] ?? 0);
    $cache_key = risk_dashboard_v2_cache_key('official_pie_ssot', $user_id);
    $cached = risk_dashboard_v2_cache_get($cache_key);
    if (is_array($cached)) {
        return $cached;
    }

    $rows = get_official_risks($user_id);
    $kpi = risk_dashboard_v2_official_kpi_and_pie($rows);
    $analytics_rows = risk_dashboard_v2_rows_to_analytics_risks($rows);
    $heatmap = risk_analytics_build_heatmap_grid($analytics_rows, 'inherent');

    $bundle = array_merge($kpi, [
        'heatmap' => $heatmap,
        'analytics_rows' => $analytics_rows,
    ]);

    risk_dashboard_v2_cache_set($cache_key, $bundle);

    return $bundle;
}

function risk_dashboard_v2_pipeline_display_status(array $row): string
{
    $approval = strtoupper(trim((string)($row['approval_status'] ?? '')));
    if ($approval === 'REJECTED') {
        return 'REJECTED';
    }
    if (in_array($approval, ['PENDING', 'DRAFT', 'ESCALATED'], true)) {
        $status = strtolower(trim((string)($row['status'] ?? '')));
        return in_array($status, ['new', 'imported'], true) ? 'NEW' : 'IN_REVIEW';
    }

    return $approval !== '' ? $approval : strtoupper((string)($row['status'] ?? ''));
}

/**
 * @return array{pending_count:int, rows:array<int,array<string,mixed>>}
 */
function risk_dashboard_v2_pipeline_bundle(?int $user_id = null): array
{
    $rows = get_pipeline_risks($user_id);
    $pending_count = 0;
    $table = [];

    foreach ($rows as $row) {
        $approval = strtoupper(trim((string)($row['approval_status'] ?? '')));
        if (in_array($approval, ['PENDING', 'DRAFT', 'ESCALATED'], true)) {
            $pending_count++;
        }

        $internal_id = (int)($row['internal_id'] ?? 0);
        $display_id = function_exists('get_display_risk_id')
            ? get_display_risk_id($internal_id)
            : (risk_get_display_id((int) $internal_id));

        $table[] = [
            'id' => $display_id,
            'status' => risk_dashboard_v2_pipeline_display_status($row),
            'owner' => function_exists('try_decrypt') ? try_decrypt($row['owner_name'] ?? '') : (string)($row['owner_name'] ?? ''),
            'submission_date' => function_exists('format_date')
                ? format_date($row['submission_date'] ?? '', '')
                : (string)($row['submission_date'] ?? ''),
        ];
    }

    return [
        'pending_count' => $pending_count,
        'rows' => $table,
    ];
}

/**
 * @return array{approval_overdue:int, mitigation_overdue:int, review_overdue:int, rows:array}
 */
function risk_dashboard_v2_overdue_bundle(?int $user_id = null): array
{
    $user_id = $user_id ?? (int)($_SESSION['uid'] ?? 0);
    $rows = get_overdue_risks($user_id);

    $approval_overdue = 0;
    $mitigation_overdue = 0;
    $review_overdue = 0;
    $detail_rows = [];

    $db = db_open();
    foreach ($rows as $row) {
        $internal_id = (int)($row['internal_id'] ?? 0);
        $flags = [
            'approval' => false,
            'mitigation' => false,
            'review' => false,
        ];

        if (table_exists('approval_steps') && table_exists('approval_instances')) {
            $stmt = $db->prepare(
                "SELECT COUNT(*) FROM approval_instances ai
                 INNER JOIN approval_steps s ON s.approval_instance_id = ai.id
                 WHERE ai.risk_id = :rid AND UPPER(TRIM(ai.status)) = 'PENDING'
                   AND UPPER(TRIM(s.status)) = 'PENDING'
                   AND s.due_date IS NOT NULL AND s.due_date < NOW()"
            );
            $stmt->bindValue(':rid', $internal_id, PDO::PARAM_INT);
            $stmt->execute();
            if ((int)$stmt->fetchColumn() > 0) {
                $flags['approval'] = true;
                $approval_overdue++;
            }
        }

        if (table_exists('mitigations')) {
            $stmt = $db->prepare(
                "SELECT COUNT(*) FROM mitigations m
                 WHERE m.risk_id = :rid AND m.planning_date IS NOT NULL
                   AND m.planning_date != '0000-00-00' AND m.planning_date < CURDATE()"
            );
            $stmt->bindValue(':rid', $internal_id, PDO::PARAM_INT);
            $stmt->execute();
            if ((int)$stmt->fetchColumn() > 0) {
                $flags['mitigation'] = true;
                $mitigation_overdue++;
            }
        }

        if (table_exists('mgmt_reviews')) {
            $stmt = $db->prepare(
                "SELECT COUNT(*) FROM mgmt_reviews mr
                 WHERE mr.risk_id = :rid AND mr.next_review IS NOT NULL
                   AND mr.next_review != '' AND mr.next_review != '0000-00-00'
                   AND mr.next_review < CURDATE()"
            );
            $stmt->bindValue(':rid', $internal_id, PDO::PARAM_INT);
            $stmt->execute();
            if ((int)$stmt->fetchColumn() > 0) {
                $flags['review'] = true;
                $review_overdue++;
            }
        }

        $display_id = function_exists('get_display_risk_id')
            ? get_display_risk_id($internal_id)
            : (risk_get_display_id((int) $internal_id));

        $detail_rows[] = [
            'id' => $display_id,
            'subject' => function_exists('try_decrypt') ? try_decrypt($row['subject'] ?? '') : (string)($row['subject'] ?? ''),
            'flags' => $flags,
        ];
    }
    db_close($db);

    return [
        'approval_overdue' => $approval_overdue,
        'mitigation_overdue' => $mitigation_overdue,
        'review_overdue' => $review_overdue,
        'rows' => $detail_rows,
    ];
}

function risk_dashboard_v2_layer_label(string $layer): string
{
    global $lang;

    $map = [
        RISK_DASHBOARD_V2_LAYER_OFFICIAL => $lang['RiskDashboardV2Official'] ?? 'Official',
        RISK_DASHBOARD_V2_LAYER_PIPELINE => $lang['RiskDashboardV2Pipeline'] ?? 'Pipeline',
        RISK_DASHBOARD_V2_LAYER_OVERDUE => $lang['RiskDashboardV2Overdue'] ?? 'Overdue',
        RISK_DASHBOARD_V2_LAYER_ALL => $lang['All'] ?? 'All',
    ];

    return $map[strtoupper($layer)] ?? $layer;
}

function risk_dashboard_v2_layer_url(string $layer): string
{
    $params = $_GET;
    $params['layer'] = $layer;

    return 'risk_dashboard_v2.php?' . http_build_query($params);
}

function risk_dashboard_v2_render_layer_toggle(string $active_layer): void
{
    global $escaper;

    echo '<div class="btn-group mb-3 risk-dashboard-v2-toggle" role="group" aria-label="Dashboard layer">';
    foreach (risk_dashboard_v2_layer_values() as $layer) {
        if (!risk_dashboard_v2_can_view_layer($layer)) {
            continue;
        }
        $active = strtoupper($active_layer) === $layer ? ' active' : '';
        $class = 'btn btn-outline-secondary';
        if ($layer === RISK_DASHBOARD_V2_LAYER_OFFICIAL) {
            $class = 'btn btn-outline-primary';
        } elseif ($layer === RISK_DASHBOARD_V2_LAYER_PIPELINE) {
            $class = 'btn btn-outline-warning';
        } elseif ($layer === RISK_DASHBOARD_V2_LAYER_OVERDUE) {
            $class = 'btn btn-outline-danger';
        }
        echo '<a href="' . $escaper->escapeHtml(risk_dashboard_v2_layer_url($layer)) . '" class="' . $class . $active . '">'
            . $escaper->escapeHtml(risk_dashboard_v2_layer_label($layer)) . '</a>';
    }
    echo '</div>';
}

function risk_dashboard_v2_render_official_section(array $bundle): void
{
    global $escaper, $lang;

    echo '<section class="risk-dashboard-v2-section risk-dashboard-v2-official mb-4">';
    echo '<h4 class="text-primary">' . $escaper->escapeHtml($lang['RiskDashboardV2OfficialSection'] ?? 'Official Risks') . '</h4>';
    echo '<div class="row g-3 mb-3">';
    echo '<div class="col-md-3"><div class="card border-primary"><div class="card-body text-center">';
    echo '<div class="text-muted small">' . $escaper->escapeHtml($lang['TotalRisks'] ?? 'Total Risks') . '</div>';
    echo '<div class="fs-2 fw-bold text-primary">' . (int)$bundle['total'] . '</div></div></div></div>';
    echo '<div class="col-md-3"><div class="card border-success"><div class="card-body text-center">';
    echo '<div class="text-muted small">' . $escaper->escapeHtml($lang['HighRisks'] ?? 'High Risks') . '</div>';
    echo '<div class="fs-2 fw-bold text-success">' . (int)$bundle['high'] . '</div></div></div></div>';
    echo '</div>';

    echo '<div class="row g-3">';
    echo '<div class="col-lg-5">';
    if (!empty($bundle['pie'])) {
        create_chartjs_pie_code(
            $lang['RiskLevel'] ?? 'Risk Level',
            'risk_dashboard_v2_official_pie',
            $bundle['pie']
        );
    } else {
        echo '<p class="text-muted">' . $escaper->escapeHtml($lang['NoDataAvailable'] ?? 'No data available') . '</p>';
    }
    echo '</div><div class="col-lg-7">';
    risk_analytics_render_heatmap(
        $bundle['heatmap'],
        'risk_dashboard_v2_official_heatmap',
        $lang['RiskHeatmapInherent'] ?? 'Inherent Risk Heatmap'
    );
    echo '</div></div></section>';
}

function risk_dashboard_v2_render_pipeline_section(array $bundle): void
{
    global $escaper, $lang;

    echo '<section class="risk-dashboard-v2-section risk-dashboard-v2-pipeline mb-4">';
    echo '<h4 class="text-warning">' . $escaper->escapeHtml($lang['RiskDashboardV2PipelineSection'] ?? 'Pipeline') . '</h4>';
    echo '<p class="mb-3"><span class="badge bg-warning text-dark fs-6">'
        . $escaper->escapeHtml($lang['PendingApprovals'] ?? 'Pending Approvals')
        . ': <strong>' . (int)$bundle['pending_count'] . '</strong></span></p>';

    echo '<div class="table-responsive"><table class="table table-bordered table-striped table-condensed">';
    echo '<thead class="table-warning"><tr>';
    echo '<th>' . $escaper->escapeHtml($lang['ID'] ?? 'ID') . '</th>';
    echo '<th>' . $escaper->escapeHtml($lang['Status'] ?? 'Status') . '</th>';
    echo '<th>' . $escaper->escapeHtml($lang['Owner'] ?? 'Owner') . '</th>';
    echo '<th>' . $escaper->escapeHtml($lang['Submitted'] ?? 'Submitted') . '</th>';
    echo '</tr></thead><tbody>';

    if (empty($bundle['rows'])) {
        echo '<tr><td colspan="4" class="text-muted text-center">'
            . $escaper->escapeHtml($lang['NoDataAvailable'] ?? 'No data available') . '</td></tr>';
    } else {
        foreach ($bundle['rows'] as $row) {
            echo '<tr><td>' . $escaper->escapeHtml((string)$row['id']) . '</td>';
            echo '<td>' . $escaper->escapeHtml((string)$row['status']) . '</td>';
            echo '<td>' . $escaper->escapeHtml((string)$row['owner']) . '</td>';
            echo '<td>' . $escaper->escapeHtml((string)$row['submission_date']) . '</td></tr>';
        }
    }
    echo '</tbody></table></div></section>';
}

function risk_dashboard_v2_render_overdue_section(array $bundle): void
{
    global $escaper, $lang;

    echo '<section class="risk-dashboard-v2-section risk-dashboard-v2-overdue mb-4">';
    echo '<h4 class="text-danger">' . $escaper->escapeHtml($lang['RiskDashboardV2OverdueSection'] ?? 'Overdue') . '</h4>';
    echo '<div class="row g-3 mb-3">';
    echo '<div class="col-md-4"><div class="card border-danger bg-danger-subtle"><div class="card-body">';
    echo '<div class="fw-bold text-danger">' . $escaper->escapeHtml($lang['ApprovalOverdue'] ?? 'Approval Overdue') . '</div>';
    echo '<div class="fs-3 text-danger">' . (int)$bundle['approval_overdue'] . '</div></div></div></div>';
    echo '<div class="col-md-4"><div class="card border-danger bg-danger-subtle"><div class="card-body">';
    echo '<div class="fw-bold text-danger">' . $escaper->escapeHtml($lang['MitigationOverdue'] ?? 'Mitigation Overdue') . '</div>';
    echo '<div class="fs-3 text-danger">' . (int)$bundle['mitigation_overdue'] . '</div></div></div></div>';
    echo '<div class="col-md-4"><div class="card border-danger bg-danger-subtle"><div class="card-body">';
    echo '<div class="fw-bold text-danger">' . $escaper->escapeHtml($lang['ReviewOverdue'] ?? 'Review Overdue') . '</div>';
    echo '<div class="fs-3 text-danger">' . (int)$bundle['review_overdue'] . '</div></div></div></div>';
    echo '</div>';

    if (!empty($bundle['rows'])) {
        echo '<ul class="list-group">';
        foreach ($bundle['rows'] as $row) {
            $tags = [];
            if (!empty($row['flags']['approval'])) {
                $tags[] = $lang['ApprovalOverdue'] ?? 'Approval';
            }
            if (!empty($row['flags']['mitigation'])) {
                $tags[] = $lang['MitigationOverdue'] ?? 'Mitigation';
            }
            if (!empty($row['flags']['review'])) {
                $tags[] = $lang['ReviewOverdue'] ?? 'Review';
            }
            echo '<li class="list-group-item list-group-item-danger d-flex justify-content-between align-items-center">';
            echo '<span><strong>' . $escaper->escapeHtml((string)$row['id']) . '</strong> — '
                . $escaper->escapeHtml((string)$row['subject']) . '</span>';
            echo '<span class="badge bg-danger">' . $escaper->escapeHtml(implode(', ', $tags)) . '</span>';
            echo '</li>';
        }
        echo '</ul>';
    }
    echo '</section>';
}

function risk_dashboard_v2_render_page(string $active_layer): void
{
    global $lang, $escaper;

    $active_layer = strtoupper($active_layer);
    if (!risk_dashboard_v2_can_view_layer($active_layer)) {
        $active_layer = RISK_DASHBOARD_V2_LAYER_OFFICIAL;
    }

    echo '<style>
        .risk-dashboard-v2-toggle .btn.active { font-weight: 600; }
        .risk-dashboard-v2-official .card { border-width: 2px; }
        .risk-dashboard-v2-pipeline .table-warning th { background: #fff3cd; }
        .risk-dashboard-v2-overdue .card { border-width: 2px; }
        .risk-dashboard-v2 .risk-heatmap-title { text-align: center; }
        .risk-dashboard-v2 .risk-heatmap-legend-badge,
        .risk-dashboard-v2 .risk-heatmap-legend .badge {
            color: #212529 !important;
        }
        .risk-dashboard-v2 .risk-heatmap-chart {
            width: 100%;
            max-width: 100%;
            overflow: hidden;
        }
        .risk-dashboard-v2 .risk-heatmap-chart-body {
            display: flex;
            flex-direction: row;
            align-items: stretch;
            gap: 0.35rem;
            width: 100%;
        }
        .risk-dashboard-v2 .risk-heatmap-grid {
            display: grid;
            grid-template-columns: 48px repeat(5, minmax(72px, 1fr));
            grid-template-rows: 32px repeat(5, minmax(64px, 1fr));
            gap: 3px;
            flex: 1 1 auto;
            min-width: 0;
            max-width: 100%;
            margin-bottom: 0.25rem;
        }
        .risk-dashboard-v2 .risk-heatmap-corner { grid-column: 1; grid-row: 1; }
        .risk-dashboard-v2 .risk-heatmap-axis-x { text-align: center; font-weight: 600; font-size: 0.85rem; align-self: end; }
        .risk-dashboard-v2 .risk-heatmap-axis-y { display: flex; align-items: center; justify-content: center; font-weight: 600; font-size: 0.85rem; }
        .risk-dashboard-v2 .risk-heatmap-cell {
            border: 1px solid rgba(0,0,0,0.15);
            border-radius: 4px;
            min-height: 64px;
            cursor: pointer;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            padding: 4px;
            color: #212529;
        }
        .risk-dashboard-v2 .risk-heatmap-count { font-size: 1.35rem; font-weight: 700; }
        .risk-dashboard-v2 .risk-heatmap-level { font-size: 0.75rem; opacity: 0.85; }
        .risk-dashboard-v2 .risk-heatmap-axis-label-x {
            text-align: center;
            font-weight: 600;
            width: 100%;
            padding-left: 1.75rem;
        }
        .risk-dashboard-v2 .risk-heatmap-axis-label-y {
            flex: 0 0 auto;
            display: flex;
            align-items: center;
            justify-content: center;
            writing-mode: vertical-rl;
            transform: rotate(180deg);
            font-weight: 600;
            white-space: nowrap;
            font-size: 0.85rem;
            line-height: 1;
            padding: 0.15rem 0;
        }
    </style>';

    echo '<div class="card-body border my-2 risk-dashboard-v2">';
    echo '<div class="d-flex flex-wrap justify-content-between align-items-center mb-2">';
    echo '<h3 class="mb-0">' . $escaper->escapeHtml($lang['RiskDashboardV2Title'] ?? 'Risk Dashboard') . '</h3>';
    echo '<span class="text-muted small">' . $escaper->escapeHtml($lang['RiskDashboardV2Subtitle'] ?? 'Official · Pipeline · Overdue') . '</span>';
    echo '</div>';

    risk_dashboard_v2_render_layer_toggle($active_layer);

    $show_official = in_array($active_layer, [RISK_DASHBOARD_V2_LAYER_OFFICIAL, RISK_DASHBOARD_V2_LAYER_ALL], true);
    $show_pipeline = in_array($active_layer, [RISK_DASHBOARD_V2_LAYER_PIPELINE, RISK_DASHBOARD_V2_LAYER_ALL], true)
        && risk_dashboard_v2_can_view_layer(RISK_DASHBOARD_V2_LAYER_PIPELINE);
    $show_overdue = in_array($active_layer, [RISK_DASHBOARD_V2_LAYER_OVERDUE, RISK_DASHBOARD_V2_LAYER_ALL], true)
        && risk_dashboard_v2_can_view_layer(RISK_DASHBOARD_V2_LAYER_OVERDUE);

    if ($show_official) {
        risk_dashboard_v2_render_official_section(risk_dashboard_v2_official_bundle());
    }
    if ($show_pipeline) {
        risk_dashboard_v2_render_pipeline_section(risk_dashboard_v2_pipeline_bundle());
    }
    if ($show_overdue) {
        risk_dashboard_v2_render_overdue_section(risk_dashboard_v2_overdue_bundle());
    }

    echo '</div>';
}
