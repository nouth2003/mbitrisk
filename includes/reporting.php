<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

// Include required configuration files
require_once(realpath(__DIR__ . '/functions.php'));
require_once(realpath(__DIR__ . '/risk_scoring.php'));

// Ignoring detections related to language files
// @phan-suppress-next-line SecurityCheck-PathTraversal
require_once(language_file());
require_once(realpath(__DIR__ . '/../vendor/autoload.php'));

// Include Laminas Escaper for HTML Output Encoding
$escaper = new simpleriskEscaper();

/**
 * Dynamic risk report page used when a dashboard/overview pie slice is clicked.
 * Widget handlers set $_GET['dynamic_risk_report_page'] before rendering charts.
 */
function dynamic_risk_report_chart_page(): string
{
    if (isset($_GET['dynamic_risk_report_page'])) {
        $page = basename((string)$_GET['dynamic_risk_report_page']);
        if ($page === 'dynamic_risk_report.php' || $page === 'dynamic_my_risk_report.php') {
            return $page;
        }
    }

    return 'dynamic_my_risk_report.php';
}

function dynamic_risk_report_chart_url(string $query = ''): string
{
    $page = dynamic_risk_report_chart_page();
    $params = [];
    if ($query !== '') {
        parse_str(ltrim($query, '?&'), $params);
    }
    $params = array_merge($params, reporting_filter_url_params());
    $built = http_build_query($params);

    return $page . ($built !== '' ? '?' . $built : '');
}

/**
 * Active reporting GET filters for widget AJAX and pie drill-down URLs.
 *
 * @return array<string, string>
 */
function reporting_filter_url_params(): array
{
    $params = [];

    if (isset($_GET['teams']) && (string)$_GET['teams'] !== '') {
        $params['teams'] = (string)$_GET['teams'];
    }

    $lifecycle = reporting_risk_lifecycle_filter_from_request();
    if ($lifecycle !== '') {
        $params['lifecycle'] = $lifecycle;
    }

    if (function_exists('risk_approval_columns_ready') && risk_approval_columns_ready()) {
        $params['approval_status'] = reporting_approval_filter_from_request();
    }

    return $params;
}

/**
 * Build a dynamic risk report URL for a dashboard pie slice (preserves reporting filters).
 */
function dynamic_risk_report_chart_drill_url(int $status, int $group, int $sort, string $slice_value, string $pie_filter = ''): string
{
    $params = [
        'status' => $status,
        'group' => $group,
        'sort' => $sort,
        'group_value' => $slice_value,
    ];

    if ($pie_filter !== '') {
        $params['pie_filter'] = preg_replace('/[^a-z_]/', '', $pie_filter);
    }

    return dynamic_risk_report_chart_url(http_build_query($params));
}

/**
 * Pie drill-down slice from the request (dashboard pie click).
 */
function dynamic_risk_report_get_pie_drill_group_value(): ?string
{
    if (!isset($_GET['group_value'])) {
        return null;
    }

    $value = trim((string)$_GET['group_value']);

    return $value === '' ? null : $value;
}

/**
 * Optional pie drill filter key (e.g. close_reason when group=0).
 */
function dynamic_risk_report_get_pie_drill_filter(): string
{
    if (!isset($_GET['pie_filter'])) {
        return '';
    }

    return preg_replace('/[^a-z_]/', '', (string)$_GET['pie_filter']);
}

/**
 * Value for data-group / AJAX group_value (matches dynamic report SQL binding).
 */
function dynamic_risk_report_pie_drill_data_group_value(int $group, string $slice_value, string $pie_filter = ''): string
{
    if ($pie_filter === 'close_reason') {
        $id = get_value_by_name('close_reason', $slice_value);

        return ($id !== false && $id !== '') ? (string)$id : $slice_value;
    }

    list($group_name,) = get_group_name_for_dynamic_risk($group, 'none');

    if ($group_name === 'none') {
        return $slice_value;
    }

    if (in_array($group_name, ['team', 'technology', 'location'], true)) {
        $id = get_value_by_name($group_name, $slice_value);

        return ($id !== false && $id !== '') ? (string)$id : '';
    }

    if ($group_name === 'owner') {
        $id = get_value_by_name('user', $slice_value);

        return ($id !== false && $id !== '') ? (string)$id : $slice_value;
    }

    return $slice_value;
}

/**
 * Human-readable label for an active pie drill-down filter banner.
 */
function dynamic_risk_report_pie_drill_header_label(int $group, string $slice_value, string $pie_filter = ''): string
{
    global $lang;

    if ($pie_filter === 'close_reason') {
        return localize_dashboard_chart_label($slice_value);
    }

    if ($pie_filter === 'mitigation_planned') {
        return ($lang['MitigationPlanned'] ?? 'Mitigation Planned') . ' = ' . localize_dashboard_chart_label($slice_value);
    }

    if ($pie_filter === 'management_review') {
        return ($lang['ManagementReview'] ?? 'Management Review') . ' = ' . localize_dashboard_chart_label($slice_value);
    }

    if ($pie_filter === 'target_risk_level') {
        return ($lang['TargetRisk'] ?? 'Target Risk') . ' = ' . localize_dashboard_chart_label($slice_value);
    }

    list($group_name,) = get_group_name_for_dynamic_risk($group, 'none');

    if ($group_name === 'lifecycle_stage') {
        return lifecycle_stage_label($slice_value);
    }

    if ($group_name === 'none') {
        return localize_dashboard_chart_label($slice_value);
    }

    return localize_dashboard_chart_label($slice_value);
}

/**
 * Display active pie drill-down filters above the risk table.
 */
function dynamic_risk_report_render_active_pie_filters_banner(int $status, int $group, int $sort): void
{
    global $escaper, $lang;

    $slice = dynamic_risk_report_get_pie_drill_group_value();
    if ($slice === null) {
        return;
    }

    $pie_filter = dynamic_risk_report_get_pie_drill_filter();
    list($group_name,) = get_group_name_for_dynamic_risk($group, 'none');

    $status_labels = [
        0 => $lang['OpenRisks'] ?? 'Open',
        1 => $lang['ClosedRisks'] ?? 'Closed',
        2 => $lang['AllRisks'] ?? 'All',
    ];

    $group_labels = [
        'risk_level' => $lang['RiskLevel'] ?? 'Risk Level',
        'lifecycle_stage' => $lang['Status'] ?? 'Status',
        'status' => $lang['Status'] ?? 'Status',
        'location' => $lang['SiteLocation'] ?? 'Location',
        'source' => $lang['RiskSource'] ?? 'Source',
        'category' => $lang['Category'] ?? 'Category',
        'team' => $lang['Team'] ?? 'Team',
        'technology' => $lang['Technology'] ?? 'Technology',
        'owner' => $lang['Owner'] ?? 'Owner',
        'scoring_method' => $lang['RiskScoringMethod'] ?? 'Scoring Method',
        'regulation' => $lang['ControlRegulation'] ?? 'Regulation',
        'none' => '',
    ];

    $parts = [];
    $parts[] = ($status_labels[$status] ?? (string)$status);

    if ($pie_filter === 'close_reason') {
        $parts[] = ($lang['CloseReason'] ?? 'Close Reason') . ' = ' . dynamic_risk_report_pie_drill_header_label($group, $slice, $pie_filter);
    } elseif ($pie_filter === 'mitigation_planned') {
        $parts[] = dynamic_risk_report_pie_drill_header_label($group, $slice, $pie_filter);
    } elseif ($pie_filter === 'management_review') {
        $parts[] = dynamic_risk_report_pie_drill_header_label($group, $slice, $pie_filter);
    } elseif ($pie_filter === 'target_risk_level') {
        $parts[] = dynamic_risk_report_pie_drill_header_label($group, $slice, $pie_filter);
    } elseif ($group_name !== 'none' && isset($group_labels[$group_name])) {
        $parts[] = $group_labels[$group_name] . ' = ' . dynamic_risk_report_pie_drill_header_label($group, $slice, $pie_filter);
    } else {
        $parts[] = dynamic_risk_report_pie_drill_header_label($group, $slice, $pie_filter);
    }

    $filter_text = implode(', ', $parts);
    $prefix = $lang['ShowingRisksWhere'] ?? 'Showing risks where';

    echo "
        <div class=\"alert alert-info py-2 mb-2 pie-drill-filter-banner\" role=\"status\">
            <strong>{$escaper->escapeHtml($prefix)}:</strong> {$escaper->escapeHtml($filter_text)}
        </div>
    ";
}

/**
 * Hidden fields so dynamic.js AJAX keeps pie drill filters after page load.
 */
function dynamic_risk_report_render_pie_drill_hidden_fields(): void
{
    global $escaper;

    $slice = dynamic_risk_report_get_pie_drill_group_value();
    $pie_filter = dynamic_risk_report_get_pie_drill_filter();

    echo '<input type="hidden" id="pie_filter" value="' . $escaper->escapeHtml($pie_filter) . '">';
    echo '<input type="hidden" id="pie_drill_group_value" value="' . $escaper->escapeHtml($slice ?? '') . '">';
}

/**
 * Drill-down URL for binary overview pies (Open/Closed, Mitigation, Review).
 */
function dynamic_risk_report_binary_pie_drill_url(string $canonical, string $chart_type): ?string
{
    switch ($chart_type) {
        case 'open_closed':
            if ($canonical === 'Open') {
                return dynamic_risk_report_chart_drill_url(0, 0, 0, '');
            }
            if ($canonical === 'Closed') {
                return dynamic_risk_report_chart_drill_url(1, 0, 0, '');
            }
            return null;

        case 'mitigation':
            if (!in_array($canonical, ['Planned', 'Unplanned'], true)) {
                return null;
            }
            return dynamic_risk_report_chart_drill_url(0, 0, 0, $canonical, 'mitigation_planned');

        case 'review':
            if (!in_array($canonical, ['Reviewed', 'Unreviewed'], true)) {
                return null;
            }
            return dynamic_risk_report_chart_drill_url(0, 0, 0, $canonical, 'management_review');

        default:
            return null;
    }
}

/**
 * SQL-level pie drill filters that are not covered by group_value HAVING (e.g. close reason).
 */
function dynamic_risk_report_apply_pie_drill_custom_query(string &$custom_query, array &$bind_params, string &$having_query = '', &$group_value_from_db = ''): void
{
    $pie_filter = '';
    if (isset($_REQUEST['pie_filter'])) {
        $pie_filter = preg_replace('/[^a-z_]/', '', (string)$_REQUEST['pie_filter']);
    }

    if ($pie_filter === '') {
        return;
    }

    $slice = isset($_REQUEST['group_value']) ? trim((string)$_REQUEST['group_value']) : '';

    switch ($pie_filter) {
        case 'close_reason':
            if ($slice === '') {
                return;
            }
            $id = get_value_by_name('close_reason', $slice);
            if ($id !== false && $id !== '') {
                $custom_query .= ' AND o.close_reason = :pie_drill_close_reason';
                $bind_params[':pie_drill_close_reason'] = $id;
            }
            break;

        case 'mitigation_planned':
            if (strcasecmp($slice, 'Planned') === 0) {
                $custom_query .= ' AND p.id IS NOT NULL';
            } elseif (strcasecmp($slice, 'Unplanned') === 0) {
                $custom_query .= ' AND p.id IS NULL';
            }
            break;

        case 'management_review':
            if (strcasecmp($slice, 'Reviewed') === 0) {
                $custom_query .= ' AND a.mgmt_review != 0';
            } elseif (strcasecmp($slice, 'Unreviewed') === 0) {
                $custom_query .= ' AND a.mgmt_review = 0';
            }
            break;

        case 'target_risk_level':
            if ($slice === '') {
                return;
            }
            require_once realpath(__DIR__ . '/ce_risk_scoring.php');
            $ce_target_col = ce_target_risk_column();
            $target_name_expr = str_replace('rs.', 'b.', sql_target_risk_pie_name_case($ce_target_col));
            $having_query .= " AND (({$target_name_expr}) = :group_value OR (:group_value = '' AND ({$target_name_expr}) IS NULL)) ";
            $group_value_from_db = $slice;
            break;
    }
}

/**
 * Render a single grouped dynamic risk table (pie drill-down).
 */
function dynamic_risk_report_render_single_group_table(string $data_group, string $header_title, array $table_columns, array $column_width_overrides = []): void
{
    global $escaper;

    $length = count($table_columns);

    echo "
        <table data-group='{$escaper->escapeHtml($data_group)}' class='table risk-datatable table-bordered table-striped table-condensed table-margin-top mb-0' style='width: 100%'>
            <thead data-group-header-title='{$escaper->escapeHtml($header_title)}' data-group-header-colspan='{$length}'>
                <tr class='main'>
        ";
    get_header_columns(false, $table_columns, $column_width_overrides);
    echo "
                </tr>
                <tr class='filter'>
        ";
    get_header_columns(false, $table_columns, $column_width_overrides);
    echo "
                </tr>
            </thead>
            <tbody>
            </tbody>
        </table>
    ";
}

/**
 * Query string fragment (&teams=...&lifecycle=...&approval_status=...) for widget AJAX.
 */
function reporting_widget_filter_query_string(): string
{
    $params = reporting_filter_url_params();

    return $params ? ('&' . http_build_query($params)) : '';
}

/**
 * Owner-scoped pie charts should query directly by owner instead of team-separation strip helpers.
 */
function pie_chart_use_direct_owner_query($owner_id): bool
{
    return $owner_id !== null && (int)$owner_id > 0;
}

/**
 * Scope for My Reporting pages (reports/index.php, my_overview, my_* reports).
 * Uses the same RBAC filter as /api/reports/my_open_risk (GLOBAL / TEAM / CENTER / owned).
 */
function get_my_reporting_risk_scope_fragment(string $alias, ?int $user_id = null): array
{
    $user_id = $user_id ?? (int)($_SESSION['uid'] ?? 0);
    if ($user_id <= 0) {
        return ['condition' => '0=1', 'params' => []];
    }

    // My Reporting shows only risks owned by the viewing user (not RBAC team scope).
    $safe_alias = preg_replace('/[^a-zA-Z0-9_]/', '', $alias) ?: 'r';
    return ['condition' => $safe_alias . '.owner = ' . $user_id, 'params' => []];
}

/**
 * Team dropdown options for report filters.
 * GLOBAL viewers (e.g. AUDITOR with view_all_risks) see all teams; others see membership only.
 *
 * @return list<array{value:mixed,name:mixed}>
 */
function reporting_team_options_for_user(?int $user_id = null): array
{
    $user_id = $user_id ?? (int) ($_SESSION['uid'] ?? 0);
    if ($user_id <= 0) {
        return function_exists('get_teams_by_login_user') ? get_teams_by_login_user() : [];
    }

    if (!function_exists('rbac_scope_user_may_view_all')) {
        require_once realpath(__DIR__ . '/rbac_scope.php');
    }

    if (rbac_scope_user_may_view_all($user_id)) {
        if (function_exists('get_options_from_table')) {
            return get_options_from_table('team');
        }
        if (function_exists('get_table')) {
            return get_table('team');
        }
    }

    if (function_exists('get_teams_by_user_membership')) {
        return get_teams_by_user_membership($user_id);
    }

    return function_exists('get_teams_by_login_user') ? get_teams_by_login_user() : [];
}

function my_reporting_risk_scope_sql(string $alias, ?int $user_id = null): string
{
    $scope = get_my_reporting_risk_scope_fragment($alias, $user_id);

    return ' AND (' . $scope['condition'] . ')';
}

function pie_chart_use_direct_scope_query($owner_id, $scope_user_id = null): bool
{
    if ($scope_user_id !== null && (int)$scope_user_id > 0) {
        return true;
    }

    return pie_chart_use_direct_owner_query($owner_id);
}

/**
 * Render Risk Lifecycle GET filter dropdown for reporting dashboards.
 */
function render_reporting_lifecycle_filter(?string $selected = null, bool $auto_submit = true, bool $wrap_column = true): void
{
    global $escaper, $lang;

    $selected = strtoupper(trim((string)($selected ?? reporting_risk_lifecycle_filter_from_request())));
    $label = $lang['RiskLifecycle'] ?? 'Risk Lifecycle';
    $onchange = $auto_submit ? ' onchange="this.form.submit()"' : '';

    if ($wrap_column) {
        echo '<div class="col-md-4 col-lg-3">';
    }
    echo '<label class="form-label" for="reporting_lifecycle_filter">' . $escaper->escapeHtml($label) . '</label>';
    echo '<select class="form-select" name="lifecycle" id="reporting_lifecycle_filter"' . $onchange . '>';
    echo '<option value="">' . $escaper->escapeHtml($lang['All'] ?? 'All') . '</option>';
    foreach (reporting_risk_lifecycle_filter_values() as $value) {
        $is_selected = $selected === $value ? ' selected' : '';
        echo '<option value="' . $escaper->escapeHtml($value) . '"' . $is_selected . '>'
            . $escaper->escapeHtml($value) . '</option>';
    }
    echo '</select>';
    if ($wrap_column) {
        echo '</div>';
    }
}

/**
 * Teams visible to the current user, with center metadata for grouped dropdowns.
 *
 * @return array<int, array<string, mixed>>
 */
function get_teams_with_center_for_reporting_filter(?int $user_id = null): array
{
    // When a user id is provided, scope the teams through the RBAC-aware helper
    // (mirrors the scoping used by reports/risks_open_by_team.php). Otherwise fall
    // back to the login user's team list.
    if ($user_id !== null && function_exists('reporting_team_options_for_user')) {
        $teams = reporting_team_options_for_user($user_id);
    } else {
        $teams = get_teams_by_login_user();
    }
    if (empty($teams)) {
        return [];
    }

    $team_ids = array_values(array_unique(array_filter(array_map(
        static fn(array $team): int => (int)($team['value'] ?? 0),
        $teams
    ))));

    if (empty($team_ids)) {
        return [];
    }

    $db = db_open();
    $placeholders = implode(',', array_fill(0, count($team_ids), '?'));
    $stmt = $db->prepare("
        SELECT
            t.value,
            t.name,
            t.center_id,
            c.name AS center_name,
            c.prefix AS center_prefix
        FROM team t
        LEFT JOIN centers c ON t.center_id = c.id
        WHERE t.value IN ({$placeholders})
        ORDER BY c.name, t.name
    ");
    $stmt->execute($team_ids);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    return $rows;
}

/**
 * Active lifecycle filter banner text.
 */
function render_reporting_lifecycle_filter_banner(): void
{
    global $escaper, $lang;

    $active = reporting_risk_lifecycle_filter_from_request();
    if ($active === '') {
        return;
    }

    $template = $lang['ShowingLifecycleRisks'] ?? 'Showing: %s risks';
    echo '<p class="text-muted mb-0 mt-2"><em>'
        . $escaper->escapeHtml(sprintf($template, reporting_risk_lifecycle_filter_label($active)))
        . '</em></p>';
}

/**
 * Render Approval Status GET filter dropdown for reporting dashboards.
 */
function render_reporting_approval_filter(?string $selected = null, bool $auto_submit = true, bool $wrap_column = true): void
{
    global $escaper, $lang;

    if (!function_exists('risk_approval_columns_ready') || !risk_approval_columns_ready()) {
        return;
    }

    $selected = strtoupper(trim((string)($selected ?? reporting_approval_filter_from_request())));
    $label = $lang['ApprovalStatus'] ?? 'Approval Status';
    $onchange = $auto_submit ? ' onchange="this.form.submit()"' : '';

    if ($wrap_column) {
        echo '<div class="col-md-4 col-lg-3">';
    }
    echo '<label class="form-label" for="reporting_approval_filter">' . $escaper->escapeHtml($label) . '</label>';
    echo '<select class="form-select" name="approval_status" id="reporting_approval_filter"' . $onchange . '>';
    foreach (reporting_approval_filter_values() as $value) {
        $is_selected = $selected === $value ? ' selected' : '';
        echo '<option value="' . $escaper->escapeHtml($value) . '"' . $is_selected . '>'
            . $escaper->escapeHtml(reporting_approval_filter_label($value))
            . '</option>';
    }
    echo '</select>';
    if ($wrap_column) {
        echo '</div>';
    }
}

/**
 * Active approval filter banner text.
 */
function render_reporting_approval_filter_banner(): void
{
    global $escaper;

    if (!function_exists('risk_approval_columns_ready') || !risk_approval_columns_ready()) {
        return;
    }

    $approval = reporting_approval_filter_from_request();
    if ($approval === 'ALL') {
        return;
    }

    echo '<p class="text-muted mb-0 mt-2"><em>'
        . $escaper->escapeHtml(reporting_approval_filter_banner_text($approval))
        . '</em></p>';
}

/**
 * Lifecycle + approval AND fragments for reporting queries.
 */
function reporting_risk_report_filter_sql(string $alias = 'a', ?string $lifecycle = null, ?string $approval = null): string
{
    return reporting_risk_lifecycle_filter_sql($alias, $lifecycle)
        . reporting_approval_filter_sql($alias, $approval);
}

/**
 * Pie chart: business lifecycle distribution (status-mapped buckets).
 */
function risk_business_lifecycle_distribution_pie($title = null, $teams = false, $scope_user_id = null)
{
    $element_id = 'risk_business_lifecycle_distribution_pie';
    $scope_user_id = $scope_user_id !== null ? (int)$scope_user_id : null;
    $teams_query = generate_teams_query($teams, 'rtt.team_id');
    $lifecycle_sql = reporting_risk_report_filter_sql('r');
    $lifecycle_case = reporting_risk_business_lifecycle_case_sql('r');

    $db = db_open();
    $sql = "
        SELECT
            r.id,
            {$lifecycle_case} AS name
        FROM
            risks r
        LEFT JOIN
            risk_to_team rtt ON r.id = rtt.risk_id
        WHERE
            {$teams_query}{$lifecycle_sql}";
    if ($scope_user_id !== null && $scope_user_id > 0) {
        $sql .= my_reporting_risk_scope_sql('r', $scope_user_id);
    }
    $sql .= '
        GROUP BY
            r.id
        ORDER BY
            name
    ';

    $stmt = $db->prepare($sql);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    if (team_separation_extra()) {
        require_once realpath(__DIR__ . '/../extras/separation/index.php');
        $rows = strip_no_access_risks($rows);
    }

    $counts = [];
    foreach ($rows as $row) {
        $bucket = (string)($row['name'] ?? 'OTHER');
        if ($bucket === 'OTHER') {
            continue;
        }
        $counts[$bucket] = ($counts[$bucket] ?? 0) + 1;
    }

    $chart = [];
    foreach ($counts as $bucket => $count) {
        $chart[] = ['label' => $bucket, 'data' => $count];
    }

    create_chartjs_pie_code($title, $element_id, $chart);
}

/***********************************
 * FUNCTION SUGGESTED COLORS ARRAY *
 ***********************************/
function suggested_colors_array() {

    // Create an array of suggested colors to use
    $suggested_colors_array = [
        '#4572A7',
        '#AA4643',
        '#89A54E',
        '#80699B',
        '#3D96AE',
        '#DB843D',
        '#92A8CD',
        '#A47D7C',
        '#B5CA92'
    ];

    // Return the array
    return $suggested_colors_array;
    
}

/***********************************
 * FUNCTION RENDER RISK CELL *
 ***********************************/
function render_risk_cell($value, $color, $impact = null, $likelihood = null) {
    global $escaper;
    if (function_exists('coerce_risk_scoring_dimension')) {
        $impact = coerce_risk_scoring_dimension($impact);
        $likelihood = coerce_risk_scoring_dimension($likelihood);
    }
    if (function_exists('get_risk_level_name_from_levels') && function_exists('get_risk_levels')) {
        $risk_level_name = get_risk_level_name_from_levels($value, get_risk_levels(), $impact, $likelihood);
    } else {
        $risk_level_name = get_risk_level_by_method($impact, $likelihood, $value);
    }
    return "<div class='" . $escaper->escapeHtml($color) . "'><div class='risk-cell-holder' style='position:relative;font-size:12px;'>" . $escaper->escapeHtml($risk_level_name) . " <span class='risk-color' style='background-color:" . $escaper->escapeHtml($color) . " !important;width:30px !important;height:20px !important;font-size:12px;display:flex;align-items:center;justify-content:center;border:1px solid #000;'>" . $escaper->escapeHtml($value) . "</span></div></div>";
}

/**
 * Risk score cell from a full risk row and scoring leg (inherent / current / target).
 *
 * @param mixed $value
 * @param string $color
 * @param array $row
 * @param string $which inherent|current|target|residual
 */
function render_risk_cell_for_scoring_leg($value, $color, array $row, string $which = 'inherent')
{
    if (!function_exists('resolve_risk_level_scoring_inputs')) {
        return render_risk_cell($value, $color);
    }

    $inputs = resolve_risk_level_scoring_inputs($row, $which);

    return render_risk_cell($value, $color, $inputs[0], $inputs[1]);
}

function get_owner_risks_by_table($status, $sort=0, $group=0, $table_columns=[], $owner_id=null)
{
    global $lang, $escaper;

    if ($owner_id === null)
    {
        $owner_id = isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0;
    }

    $owner_id = (int)$owner_id;

    if ($owner_id <= 0)
    {
        echo "<div class='alert alert-danger'>" . $escaper->escapeHtml($lang['YouNeedToBeLoggedIn'] ?? 'You need to be logged in.') . "</div>";
        return;
    }

    if (isset($_GET['debug']) && $_GET['debug'] == '1')
    {
        $session_uid = isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0;
        $session_admin = !empty($_SESSION['admin']) ? 1 : 0;
        $session_username = '';
        $session_name = '';
        if (function_exists('get_user_by_id') && $session_uid > 0)
        {
            $u = get_user_by_id($session_uid);
            if (is_array($u))
            {
                $session_username = (string)($u['username'] ?? '');
                $session_name = (string)($u['name'] ?? '');
            }
        }
        $debug_user_line = '';
        if ($session_username !== '' || $session_name !== '')
        {
            $debug_user_line = "<br>session user={$session_username}{$session_name}";
        }
        echo "<div class='alert alert-info mb-2'><strong>Debug</strong><br>session uid={$session_uid}{$debug_user_line}<br>session admin={$session_admin}<br>filter owner_id={$owner_id}</div>";
    }

    // Pagination parameters
    $page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
    $per_page = isset($_GET['per_page']) ? max(10, min(100, (int)$_GET['per_page'])) : 20;
    $offset = ($page - 1) * $per_page;

    $rowCount = 0;
    $scope = get_my_reporting_risk_scope_fragment('a', $owner_id);
    $custom_query = ' AND (' . $scope['condition'] . ') ';
    $bind_params = $scope['params'];

    // Get total count
    $rowCount_for_count = 0;
    $risks_for_count = get_risks_only_dynamic($need_total_count=true, $status, $sort, $group, [], $rowCount_for_count, 0, 0, "", $custom_query, $bind_params, null, "asc", 0, [], [], [], true);
    $total_count = (int)$rowCount_for_count;

    // Get risks for current page
    $rowCount = 0;
    $risks = get_risks_only_dynamic($need_total_count=false, $status, $sort, $group, [], $rowCount, $offset, $per_page, "", $custom_query, $bind_params, null, "asc", 0, [], [], [], true);

    if (!is_array($risks) || count($risks) === 0)
    {
        echo "<div class='alert alert-info'>No risks found for this user.</div>";
        return;
    }

    $total_pages = ceil($total_count / $per_page);
    $showing_from = $offset + 1;
    $showing_to = min($offset + $per_page, $total_count);

    // Pagination UI - Move before table
    if ($total_pages > 1) {
        $current_url = $_SERVER['REQUEST_URI'];
        $url_parts = parse_url($current_url);
        parse_str($url_parts['query'] ?? '', $query_params);
        unset($query_params['page']);

        echo "<div class='mb-2'><small>Showing " . $escaper->escapeHtml($showing_from) . " - " . $escaper->escapeHtml($showing_to) . " of " . $escaper->escapeHtml($total_count) . " risks</small></div>";

        echo "<div class='d-flex align-items-center mt-3'>";
        
        // Pagination controls
        echo "<nav aria-label='Page navigation' class='me-3'>";
        echo "<ul class='pagination justify-content-start mb-0'>";

        // Previous button
        if ($page > 1) {
            $query_params['page'] = $page - 1;
            $prev_url = $url_parts['path'] . '?' . http_build_query($query_params);
            echo "<li class='page-item'><a class='page-link' href='" . $escaper->escapeHtml($prev_url) . "'>Previous</a></li>";
        } else {
            echo "<li class='page-item disabled'><span class='page-link'>Previous</span></li>";
        }

        // Page numbers
        $start_page = max(1, $page - 2);
        $end_page = min($total_pages, $page + 2);

        if ($start_page > 1) {
            $query_params['page'] = 1;
            $first_url = $url_parts['path'] . '?' . http_build_query($query_params);
            echo "<li class='page-item'><a class='page-link' href='" . $escaper->escapeHtml($first_url) . "'>1</a></li>";
            if ($start_page > 2) {
                echo "<li class='page-item disabled'><span class='page-link'>...</span></li>";
            }
        }

        for ($i = $start_page; $i <= $end_page; $i++) {
            $query_params['page'] = $i;
            $page_url = $url_parts['path'] . '?' . http_build_query($query_params);
            if ($i == $page) {
                echo "<li class='page-item active'><span class='page-link'>" . $escaper->escapeHtml($i) . "</span></li>";
            } else {
                echo "<li class='page-item'><a class='page-link' href='" . $escaper->escapeHtml($page_url) . "'>" . $escaper->escapeHtml($i) . "</a></li>";
            }
        }

        if ($end_page < $total_pages) {
            if ($end_page < $total_pages - 1) {
                echo "<li class='page-item disabled'><span class='page-link'>...</span></li>";
            }
            $query_params['page'] = $total_pages;
            $last_url = $url_parts['path'] . '?' . http_build_query($query_params);
            echo "<li class='page-item'><a class='page-link' href='" . $escaper->escapeHtml($last_url) . "'>" . $escaper->escapeHtml($total_pages) . "</a></li>";
        }

        // Next button
        if ($page < $total_pages) {
            $query_params['page'] = $page + 1;
            $next_url = $url_parts['path'] . '?' . http_build_query($query_params);
            echo "<li class='page-item'><a class='page-link' href='" . $escaper->escapeHtml($next_url) . "'>Next</a></li>";
        } else {
            echo "<li class='page-item disabled'><span class='page-link'>Next</span></li>";
        }

        echo "</ul>";
        echo "</nav>";

        // Per page selector
        echo "<small class='ms-3'>Show per page: ";
        foreach ([10, 20, 50, 100] as $pp) {
            $query_params['per_page'] = $pp;
            unset($query_params['page']);
            $pp_url = $url_parts['path'] . '?' . http_build_query($query_params);
            if ($pp == $per_page) {
                echo "<strong>" . $escaper->escapeHtml($pp) . "</strong> ";
            } else {
                echo "<a href='" . $escaper->escapeHtml($pp_url) . "'>" . $escaper->escapeHtml($pp) . "</a> ";
            }
        }
        echo "</small>";
        
        echo "</div>";
    } else {
        echo "<div class='mb-2'><small>Showing " . $escaper->escapeHtml($showing_from) . " - " . $escaper->escapeHtml($showing_to) . " of " . $escaper->escapeHtml($total_count) . " risks</small></div>";
    }

    echo "
        <style>
            #risk-table-container .multiselect-native-select {
                max-width: 600px;
                display: block;
            }
        </style>
    ";

    echo "
        <table class=\"table table-bordered table-striped table-condensed table-margin-top mb-0\" style='width: 100%'>
            <thead>
                <tr class='main'>
    ";
                    get_header_columns(false, $table_columns);
    echo "
                </tr>
            </thead>
            <tbody>
    ";

    $risk_levels = get_risk_levels();

    $debug_recompute = !empty($GLOBALS['risk_score_debug_recompute'])
        || (isset($_REQUEST['debug_recompute']) && (string) $_REQUEST['debug_recompute'] === '1');
    $ssot_bulk = null;
    if ($debug_recompute) {
        if (!function_exists('risk_calculation_prefetch_ssot_bulk')) {
            require_once realpath(__DIR__ . '/risk_calculation.php');
        }
        $ssot_bulk = risk_calculation_prefetch_ssot_bulk($risks);
    } elseif (!function_exists('risk_calculation_datatable_score_values')) {
        require_once realpath(__DIR__ . '/risk_calculation.php');
    }

    $debug_risk_1008_found = false;

    foreach ($risks as $index => $row)
    {
        $risk_db_id = (int)($row['id'] ?? 0);
        $risk_display_id = risk_get_display_id((int) $risk_db_id);

        if (isset($_GET['debug']) && $_GET['debug'] == '1')
        {
            if ($risk_display_id === 1008)
            {
                $debug_risk_1008_found = true;
                $owner_for_dropdown = (string)($row['owner_for_dropdown'] ?? '');
                echo "<div class='alert alert-warning mb-2'><strong>Debug risk {$risk_display_id}</strong><br>owner_for_dropdown={$owner_for_dropdown}</div>";
            }
        }

        $tags = "";
        if (!empty($row['risk_tags']))
        {
            foreach (str_getcsv($row['risk_tags']) as $tag)
            {
                $tags .= "<button class=\"btn btn-secondary btn-sm\" style=\"pointer-events: none;margin: 1px;padding: 4px 12px;\" role=\"button\" aria-disabled=\"true\">" . $escaper->escapeHtml($tag) . "</button>";
            }
        }

        $data_row = [];
        foreach ($table_columns as $column => $enabled)
        {
            if (!$enabled)
            {
                continue;
            }

            if (stripos($column, 'custom_field_') !== false)
            {
                if (customization_extra())
                {
                    require_once(realpath(__DIR__ . '/../extras/customization/index.php'));
                    $field_id = str_replace('custom_field_', '', $column);
                    $custom_values = getCustomFieldValuesByRiskId($risk_db_id);
                    $custom_data_row = "";
                    foreach ($custom_values as $custom_value)
                    {
                        if ($custom_value['field_id'] == $field_id)
                        {
                            $custom_data_row = get_custom_field_name_by_value($field_id, $custom_value['field_type'], $custom_value['encryption'], $custom_value['value']);
                            break;
                        }
                    }
                    $data_row[] = $custom_data_row;
                }
                else
                {
                    $data_row[] = "";
                }
                continue;
            }

            switch ($column)
            {
                case 'id':
                    $data_row[] = render_risk_link($risk_display_id, $row, '', 'text-info', true, false);
                    break;
                case 'risk_status':
                    $data_row[] = $escaper->escapeHtml($row['status'] ?? "");
                    break;
                case 'source':
                case 'category':
                    $raw = (string)($row[$column] ?? '');
                    // Stored as "name---id" for dropdown widgets; display only the name.
                    $name_part = $raw;
                    if ($raw !== '' && strpos($raw, '---') !== false) {
                        $parts = explode('---', $raw, 2);
                        $name_part = $parts[0];
                    }
                    $data_row[] = $escaper->escapeHtml($name_part);
                    break;
                case 'closure_date':
                    $data_row[] = $escaper->escapeHtml(format_datetime($row['closure_date'] ?? "", "", "H:i"));
                    break;
                case 'risk_tags':
                    $data_row[] = $tags;
                    break;
                case 'submission_date':
                    $data_row[] = $escaper->escapeHtml(format_datetime($row['submission_date'] ?? "", "", "H:i"));
                    break;
                case 'affected_assets':
                    $data_row[] = "<div class='affected-asset-cell'>" . ($row['affected_assets'] ?? "") . "</div>";
                    break;
                case 'mitigation_planned':
                    $data_row[] = planned_mitigation($risk_display_id, $row['mitigation_id'] ?? null);
                    break;
                case 'management_review':
                    $data_row[] = management_review($risk_display_id, $row['mgmt_review'] ?? null, $row['next_review_date'] ?? null);
                    break;
                case 'current_risk':
                    $ssot_scores = risk_calculation_datatable_score_values($row, $ssot_bulk);
                    if (function_exists('risk_calculation_maybe_log_consistency')) {
                        risk_calculation_maybe_log_consistency($row, $ssot_scores, 'reporting.datatable', false);
                    }
                    $current_risk_value = $ssot_scores['current'];
                    $current_risk_color = get_risk_color_from_levels_for_scoring($row, $risk_levels, 'current', $current_risk_value);
                    $data_row[] = render_risk_cell(
                        $current_risk_value,
                        $current_risk_color,
                        $row['current_impact'] ?? $row['CLASSIC_impact'] ?? null,
                        $row['current_likelihood'] ?? $row['CLASSIC_likelihood'] ?? null
                    );
                    break;
                case 'residual_risk_new':
                    $ssot_scores = $ssot_scores ?? risk_calculation_datatable_score_values($row, $ssot_bulk);
                    if (function_exists('risk_calculation_maybe_log_consistency')) {
                        risk_calculation_maybe_log_consistency($row, $ssot_scores, 'reporting.datatable.target', false);
                    }
                    $target_risk_value = $ssot_scores['target'];
                    $target_risk_color = get_risk_color_from_levels_for_scoring($row, $risk_levels, 'target', $target_risk_value);
                    $data_row[] = render_risk_cell(
                        $target_risk_value,
                        $target_risk_color,
                        $row['target_impact'] ?? $row['current_impact'] ?? $row['CLASSIC_impact'] ?? null,
                        $row['target_likelihood'] ?? $row['current_likelihood'] ?? $row['CLASSIC_likelihood'] ?? null
                    );
                    break;
                case 'comments':
                case 'risk_assessment':
                case 'additional_notes':
                case 'current_solution':
                case 'security_recommendations':
                case 'security_requirements':
                    $data_row[] = $escaper->purifyHtml($row[$column] ?? "");
                    break;
                case 'calculated_risk':
                case 'calculated_risk_30':
                case 'calculated_risk_60':
                case 'calculated_risk_90':
                case 'residual_risk':
                case 'residual_risk_30':
                case 'residual_risk_60':
                case 'residual_risk_90':
                    $value = $row[$column] ?? "";
                    $which = (strpos((string) $column, 'residual') !== false) ? 'residual' : 'inherent';
                    $color = get_risk_color_from_levels_for_scoring($row, $risk_levels, $which, $value);
                    $inputs = resolve_risk_level_scoring_inputs($row, $which);
                    $data_row[] = render_risk_cell($value, $color, $inputs[0], $inputs[1]);
                    break;
                default:
                    $data_row[] = $escaper->escapeHtml($row[$column] ?? "");
                    break;
            }
        }

        echo "<tr>";
        $col_index = 0;
        foreach ($table_columns as $column => $enabled)
        {
            if (!$enabled)
            {
                continue;
            }
            $align = ($column == "calculated_risk" || $column == "current_risk" || $column == "residual_risk_new") ? "center" : "left";
            echo "<td class='risk-cell' align='{$align}' valign='middle'>" . $data_row[$col_index] . "</td>";
            $col_index++;
        }
        echo "</tr>";
    }

    echo "
            </tbody>
        </table>
    ";
}

/****************************************
 * FUNCTION: GET MY REVIEW NEEDED TABLE *
 ****************************************/
function get_my_review_needed_table() {

    global $lang;
    global $escaper;

    $uid = $_SESSION['uid'] ?? null;
    if (!$uid || !is_numeric($uid)) {
        get_review_needed_table();
        return;
    }

    // My Review Needed shows only risks owned by the current user.
    $risks = get_risks(3);
    $risks = array_values(array_filter($risks, static function (array $risk) use ($uid): bool {
        return (int)($risk['owner_id'] ?? 0) === (int) $uid;
    }));

    // Initialize the reviews array
    $reviews = array();

    // Start with an empty review status;
    $review_status = "";

    $debug_recompute = !empty($GLOBALS['risk_score_debug_recompute'])
        || (isset($_REQUEST['debug_recompute']) && (string) $_REQUEST['debug_recompute'] === '1');
    $ssot_bulk = null;
    if ($debug_recompute) {
        if (!function_exists('risk_calculation_prefetch_ssot_bulk')) {
            require_once realpath(__DIR__ . '/risk_calculation.php');
        }
        $ssot_bulk = risk_calculation_prefetch_ssot_bulk($risks);
    } elseif (!function_exists('risk_calculation_datatable_score_values')) {
        require_once realpath(__DIR__ . '/risk_calculation.php');
    }

    foreach ($risks as $key => $risk) {

        $risk_id = $risk['id'];
        $subject = $risk['subject'];
        $status = $risk['status'];
        $calculated_risk = $risk['calculated_risk'];
        $color = get_risk_color_for_scoring($risk, 'inherent');
        $ssot_scores = risk_calculation_datatable_score_values($risk, $ssot_bulk);
        if (function_exists('risk_calculation_maybe_log_consistency')) {
            risk_calculation_maybe_log_consistency($risk, $ssot_scores, 'reporting.risk_list', false);
        }
        $current_risk_value = $ssot_scores['current'];
        $current_risk_color = get_risk_color_for_scoring($risk, 'current');

        $target_risk_value = $ssot_scores['target'];
        $target_risk_color = get_risk_color_for_scoring($risk, 'residual');
        $risk_level = get_risk_level_name_for_scoring($risk, 'inherent');
        $residual_risk_level = get_risk_level_name_for_scoring($risk, 'residual');
        $dayssince = $risk['days_open'];

        $inherent_inputs = resolve_risk_level_scoring_inputs($risk, 'inherent');
        $current_inputs = resolve_risk_level_scoring_inputs($risk, 'current');
        $residual_inputs = resolve_risk_level_scoring_inputs($risk, 'residual');

        // If next_review_date_uses setting is Residual Risk.
        if (get_setting('next_review_date_uses') == "ResidualRisk") {
           
            $next_review = next_review($residual_risk_level, $risk_id, $risk['next_review'], false);
            $next_review_html = next_review($residual_risk_level, $risk_id, $risk['next_review']);
        
        // If next_review_date_uses setting is Inherent Risk.
        } else {

            $next_review = next_review($risk_level, $risk_id, $risk['next_review'], false);
            $next_review_html = next_review($risk_level, $risk_id, $risk['next_review']);

        }

        // If we have a new review status and its not a date
        if (($next_review != $review_status) && (!preg_match('/\d{4}/', $next_review))) {

            // If its not the first risk
            if ($review_status != "") {

                // End the previous table
                echo "
                        </tbody>
                    </table>
                ";

            }

            // Set the new review status
            $review_status = $next_review;

            // Start the new table
            echo "
                <table class='table table-bordered table-condensed sortable risk-table table-striped'>
                    <thead>
                        <tr>
                            <th bgcolor='#0088CC' colspan='8'><center>{$escaper->escapeHtml($review_status)}</center></th>
                        </tr>
                        <tr>
                            <th align='left' width='50px'>{$escaper->escapeHtml($lang['ID'])}</th>
                            <th align='left' width='50px'>{$escaper->escapeHtml($lang['Status'])}</th>
                            <th align='left' width='500px'>{$escaper->escapeHtml($lang['Subject'])}</th>
                            <th align='center' width='50px'>{$escaper->escapeHtml($lang['InherentRisk'])}</th>
                            <th align='center' width='50px'>{$escaper->escapeHtml($lang['CurrentRisk'])}</th>
                            <th align='center' width='50px'>{$escaper->escapeHtml($lang['TargetRisk'])}</th>
                            <th align='center' width='50px'>{$escaper->escapeHtml($lang['DaysOpen'])}</th>
                            <th align='center' width='50px'>{$escaper->escapeHtml($lang['NextReviewDate'])}</th>
                        </tr>
                    </thead>
                    <tbody>
            ";
        }

        // If the review status is not a date
        if (!preg_match('/\d{4}/', $next_review)) {
            echo "
                        <tr>
                            <td align='left' width='50px'>" . render_risk_link(convert_id($risk_id), $risk, '', 'open-in-new-tab', false, false) . "</td>
                            <td align='left' width='150px'>{$escaper->escapeHtml($status)}</td>
                            <td align='left' width='300px'>{$escaper->escapeHtml($subject)}</td>
                            <td align='center' class='risk-cell' bgcolor='{$escaper->escapeHtml($color)}' width='50px' valign='middle'>
                                " . render_risk_cell($calculated_risk, $color, $inherent_inputs[0], $inherent_inputs[1]) . "
                            </td>
                            <td align='center' class='risk-cell' bgcolor='{$escaper->escapeHtml($current_risk_color)}' width='50px' valign='middle'>
                                " . render_risk_cell($current_risk_value, $current_risk_color, $current_inputs[0], $current_inputs[1]) . "
                            </td>
                            <td align='center' class='risk-cell' bgcolor='{$escaper->escapeHtml($target_risk_color)}' width='50px' valign='middle'>
                                " . render_risk_cell($target_risk_value, $target_risk_color, $residual_inputs[0], $residual_inputs[1]) . "
                            </td>
                            <td align='center' width='100px'>{$escaper->escapeHtml($dayssince)}</td>
                            <td align='center' width='150px'>{$next_review_html}</td>
                        </tr>
            ";
        }

        // We need to close the table that is open after listing all the risks
        if ($review_status != "" && $key == count($risks) - 1) {
            // End the previous table
            echo "
                        </tbody>
                    </table>
            ";
        }
    }
    echo "
                    <script>
                        $(document).ready(function() {
                            $('.risk-table').each(function(i) {
                                $(this).find('thead tr:eq(1)').clone(true).appendTo($(this).find('thead'));
                                $(this).find('thead tr:eq(2) th').each(function(i) {
                                    var title = $(this).text();
                                    $(this).html(''); // To clear the title out of the header cell
                                    $('<input type=\"text\">').addClass('form-control').attr('name', title).attr('placeholder', title).appendTo($(this));
                                    $( 'input, select', this ).on('keyup change', function() {
                                        if ( riskTable.column(i).search() !== this.value ) {
                                            riskTable.column(i).search( this.value ).draw();
                                        }
                                    });
                                });
                                var riskTable = $(this).DataTable({
                                    paging: false,
                                    orderCellsTop: true,
                                    fixedHeader: true,
                                    serverSide: false
                                });
                            });

                        });
                    </script>
    ";
}

/********************************************************************************
 * FUNCTION: CREATE_CHARTJS_PIE_CODE                                            *
 * $title should be the title to display at the top of the pie chart            *
 * $element_id should be a unique element id on the page for the pie chart      *
 * $array should be a multi-dimensional array containing the following indexes: *
 * $array[]['label'] - The label to apply to the pie slice                      *
 * $array[]['data'] - The data to apply to the pie slice                        *
 * $array[]['color'] - The color to apply to the pie slice                      *
 * $array[]['url'] - The URL to apply when the pie slice is clicked             *
 * $width - The width of the created canvas                                     *
 * $height - The height of the created canvas                                   *
 ********************************************************************************/
function create_chartjs_pie_code($title = "", $element_id = "", $array = [], $width = null, $height = null, $show_legend = false) {

    // Escape the title for javascript display
    $title = str_replace("'", "\'", $title);

    // If the array is empty
    if (empty($array)) {

        $labels = [];
        $data = [];

    // Otherwise
    } else {

        // Create the individual arrays
        foreach ($array as $row) {

            // Replace any single quote characters in the label
            $label = str_replace("'", "\'", $row['label']);
            $labels[] = $label;
            $data[] = js_string_escape($row['data']);

        }
    }

    // If the labels and data are not empty
    if (!empty($labels) && !empty($data)) {

        // Convert the values to CSV strings
        $labels = "'" . implode("','", $labels) . "'";
        $data = "'" . implode("','", $data) . "'";

        // Get the background color value
        $backgroundColor = get_background_colors($array);

        // Get the URL switch code
        $disable_chart_slice_click = (isset($_GET['disable_chart_slice_click']) && (string)$_GET['disable_chart_slice_click'] === '1');
        $url_switch_code = $disable_chart_slice_click ? "" : get_url_switch_code($array);

        // Set the width
        if (is_null($width)) {
            $width = "";
        } else {
            $width = "width: {$width};";
        }

        // Set the height
        if (is_null($height)) {
            $height = "";
        } else {
            $height = "height: {$height};";
        }

        $onclick_code = $disable_chart_slice_click ? "" : "
                    // Redirect to another page when clicked
                    var {$element_id}_canvas = document.getElementById('{$element_id}');
                    {$element_id}_canvas.onclick = function(e) {
                        {$element_id}_chartInstance = Chart.getChart({$element_id}_canvas);
                        var slice = {$element_id}_chartInstance.getElementsAtEventForMode(e, 'nearest', {intersect: true}, true);
                        if (!slice.length) return; // Return if not clicked on a slice
                        index = slice[0].index;
                        label = {$element_id}_chartInstance.data.labels[index];
                        {$url_switch_code}
                    }
        ";

        $legend_display = $show_legend ? 'true' : 'false';

        echo "
            <div style='max-width: 100%; margin: 0 auto;'>
                <canvas id='{$element_id}'></canvas>
            </div>
            <div class='save_as_image'>
                <i class='far fa-save' id='{$element_id}_save'></i>
            </div>
            <script>
                $(function() {
                    data = {
                        labels: [{$labels}],
                        datasets: [{
                            data: [{$data}],
                            {$backgroundColor}
                        }],
                    };
                    config = {
                        type: 'pie',
                        data: data,
                        options: {
                            plugins: {
                                title: {
                                    display: true,
                                    text: '{$title}',
                                },
                                legend: {
                                    display: {$legend_display},
                                },
                            },
                        },
                    };
    
                    ctx = document.getElementById('{$element_id}').getContext('2d');
    
                    {$element_id}_chart = new Chart(ctx, config);
                    
                    // Enable download of chart as an image
                    document.getElementById('{$element_id}_save').addEventListener('click',function(){
                        var {$element_id}_link = document.createElement('a');
                        {$element_id}_link.href = {$element_id}_chart.toBase64Image();
                        {$element_id}_link.download = '{$element_id}.png';
                        {$element_id}_link.click();
                    });
                    {$onclick_code}
                });
            </script>
        ";
    } else {
        echo "
            <div class='d-flex flex-column text-center'>
                <strong class='mb-3'>{$title}</strong>
                <strong>No Data Available</strong>
            </div>
        ";
    }
}

/********************************************************************************
 * FUNCTION: CREATE_CHARTJS_MULTI_SERIES_PIE_CODE                                          *
 * $title should be the title to display at the top of the donut chart          *
 * $element_id should be a unique element id on the page for the donut chart    *
 * $array should be a multi-dimensional array containing the following indexes: *
 * $array[]['label'] - The label to apply to the pie slice                      *
 * $array[]['data'] - The data to apply to the pie slice                        *
 * $array[]['color'] - The color to apply to the pie slice                      *
 * $array[]['url'] - The URL to apply when the pie slice is clicked             *
 * $width - The width of the created canvas                                     *
 * $height - The height of the created canvas                                   *
 ********************************************************************************/
function create_chartjs_multi_series_pie_code($title = "", $element_id = "", $dataset_labels = [], $array = [], $width = null, $height = null)
{
    // Escape the title for javascript display
    $title = js_string_escape($title);

    // Set the width
    if (is_null($width))
    {
        $width = "";
    }
    else $width = "width: {$width};";

    // Set the height
    if (is_null($height))
    {
        $height = "";
    }
    else $height = "height: {$height};";

    // If the array is not empty
    if (!empty($array))
    {
        // Begin the script
        echo "
            <div style='{$width}{$height}'>
                <canvas id='{$element_id}'></canvas>
                <div class='d-flex justify-content-end align-items-center'>
                    <i class='far fa-save' id='{$element_id}_save'></i>
                </div>
            </div>
            <script>
                $(function () {
        ";

        // For each dataset in the array
        foreach($array as $index=>$dataset)
        {
            // If the dataset is not empty
            if (!empty($dataset))
            {
                // Reset the label, data and colors arrays
                $slice_labels = [];
                $data = [];
                $colors = [];

                // Create the individual arrays for the dataset
                foreach ($dataset as $row)
                {
                    $slice_labels[] = js_string_escape($row['label']);
                    $data[] = js_string_escape($row['data']);
                    $colors[] = $row['color'];
                }

                // If the data is not empty
                if (!empty($data))
                {
                    // Convert the values to CSV strings
                    $slice_labels = "'" . implode("','", $slice_labels) . "'";
                    $data = "'" . implode("','", $data) . "'";
                    $color = "'" . implode("','", $colors) . "'";

                    // Add the data and colors
                    $dataset_json = "{\n";
                    $dataset_json .= "data: [{$data}],\n";
                    $dataset_json .= "backgroundColor: [{$color}],\n";
                    $dataset_json .= "}\n";
                }

                // Add the json to an array of dataset json
                $datasets_json_array[] = $dataset_json;

                // If this is the inside pie
                if ($index === "inside")
                {
                    echo "
                    var insidePieLabels = [{$slice_labels}];
                    ";
                }
                // If this is the outside pie
                else if ($index === "outside")
                {
                    echo "
                    var outsidePieLabels = [{$slice_labels}];
                    ";
                }
            }
        }

        // Create the datasets json
        $datasets_json = "[" . implode(',', $datasets_json_array) . "]";

        echo "    
                    data = {
                        datasets: {$datasets_json}
                    };
    
                    config = {
                        type: 'pie',
                        data: data,
                        options: {
                            responsive: true,
                            legend: {
                                display: false,
                            },
                            plugins: {
                                title: {
                                    display: true,
                                    text: '{$title}',
                                },
                                tooltip: {
                                    callbacks: {
                                        label: function (tooltipItem) {
                                            var datasetIndex = tooltipItem.datasetIndex;
                                            var dataIndex = tooltipItem.dataIndex;
                                            var value = tooltipItem.formattedValue;
                                            var datasetLabel = tooltipItem.dataset.label;
                                            var sliceLabel;

                                            if (datasetIndex === 0) {
                                                sliceLabel = outsidePieLabels[dataIndex];
                                            } else {
                                                sliceLabel = insidePieLabels[dataIndex];
                                            }
                                            return sliceLabel + ': ' + value;
                                        }
                                    }
                                }
                            },
                        },
                    };
                    ctx = document.getElementById('{$element_id}');

                    {$element_id}_chart = new Chart(ctx, config);
                
                    // Enable download of chart as an image
                    document.getElementById('{$element_id}_save').addEventListener('click',function(){
                        var {$element_id}_link = document.createElement('a');
                        {$element_id}_link.href = {$element_id}_chart.toBase64Image();
                        {$element_id}_link.download = '{$element_id}.png';
                        {$element_id}_link.click();
                    });
                });
            </script>
    ";
    }
    else
    {
        echo "
            <div class='d-flex flex-column text-center'>
                <strong class='mb-3'>{$title}</strong>
                <strong>No Data Available</strong>
            </div>
        ";
    }
}

/********************************************************************************
 * FUNCTION: CREATE_CHARTJS_LINE_CODE                                            *
 * $title should be the title to display at the top of the pie chart            *
 * $element_id should be a unique element id on the page for the pie chart      *
 * $array should be a multi-dimensional array containing the following indexes: *
 * $array[]['label'] - The label to apply to the pie slice                      *
 * $array[]['data'] - The data to apply to the pie slice                        *
 * $array[]['color'] - The color to apply to the pie slice                      *
 * $array[]['url'] - The URL to apply when the pie slice is clicked             *
 * $width - The width of the created canvas                                     *
 * $height - The height of the created canvas                                   *
 ********************************************************************************/
function create_chartjs_line_code($title = "", $element_id = "", $labels = [], $datasets = [], $tooltip = "", $x_axis_title = null, $y_axis_title = null, $y_axis_max = null, $width = null, $height = null) {

    // Escape the title for javascript display
    $title = str_replace("'", "\'", $title);

    // If the labels and datasets are not empty
    if (!empty($labels) && !empty($datasets)) {

        // Set the width
        if (is_null($width)) {
            $width = "";
        } else {
            $width = "width: {$width};";
        }

        // Set the height
        if (is_null($height)) {
            $height = "";
        } else {
            $height = "height: {$height};";
        }

        echo "
            <div style='{$width}{$height}'>
                <canvas id='{$element_id}'></canvas>
                <div class='d-flex justify-content-end align-items-center'>
                    <i class='far fa-save' id='{$element_id}_save'></i>
                </div>
            </div>
            <script>
                $(function() {
        ";

        // Convert the labels to a CSV string
        $labels = "'" . implode("','", $labels) . "'";

        // Begin the data
        echo "
                    data = {
                        labels: [{$labels}],
                        datasets: [
        ";

        // For each of the datasets provided
        foreach ($datasets as $dataset) {

            // Get the values for the dataset
            $label = (isset($dataset['label']) ? "label: '{$dataset['label']}'," : "");
            $data_values = [];
            foreach ((array) ($dataset['data'] ?? []) as $value) {
                // Preserve JS null so Chart.js can span gaps across missing dates
                $data_values[] = ($value === null || $value === '') ? 'null' : $value;
            }
            $data = implode(",", $data_values);
            $display = (isset($dataset['display']) ? "display: {$dataset['display']}," : "");
            $fill = (isset($dataset['fill']) ? "fill: {$dataset['fill']}," : "");
            $borderColor = (isset($dataset['borderColor']) ? "borderColor: '{$dataset['borderColor']}'," : "");
            $backgroundColor = (isset($dataset['backgroundColor']) ? "backgroundColor: '{$dataset['backgroundColor']}'," : "");
            $borderWidth = (isset($dataset['borderWidth']) ? "borderWidth: '{$dataset['borderWidth']}'," : "");
            $tension = (isset($dataset['tension']) ? "tension: '{$dataset['tension']}'," : "");
            $spanGaps = (isset($dataset['spanGaps']) ? "spanGaps: {$dataset['spanGaps']}," : "");
            $pointRadius = (isset($dataset['pointRadius']) ? "pointRadius: {$dataset['pointRadius']}," : "");

            echo "
                            {
                                {$label}
                                data: [{$data}],
                                {$display}
                                {$fill}
                                {$borderColor}
                                {$backgroundColor}
                                {$borderWidth}
                                {$tension}
                                {$spanGaps}
                                {$pointRadius}
                            },
            ";
        }

        // End the data
        echo "
                        ]
                    };
        ";

        // Get the y axis values
        $y_axis = get_y_axis_code($y_axis_title, $y_axis_max);

        echo "
                    config = {
                        type: 'line',
                        data: data,
                        options: {
                            responsive: true,
                            legend: {
                                display: false,
                            },
                            plugins: {
                                title: {
                                    display: true,
                                    text: '{$title}',
                                },
                                {$tooltip}
                            },
                            interaction: {
                                mode: 'index',
                                intersect: false
                            },
                            scales: {
                                x: {
                                    display: true,
                                    title: {
                                        display: true,
                                        text: '{$x_axis_title}'
                                    }
                                },
                                {$y_axis}
                            },
                            elements: {
                                point: {
                                    radius: 0
                                }
                            }
                        },
                    };
                    ctx = document.getElementById('{$element_id}').getContext('2d');

                    {$element_id}_chart = new Chart(ctx, config);
                    
                    // Enable download of chart as an image
                    document.getElementById('{$element_id}_save').addEventListener('click',function(){
                        var {$element_id}_link = document.createElement('a');
                        {$element_id}_link.href = {$element_id}_chart.toBase64Image();
                        {$element_id}_link.download = '{$element_id}.png';
                        {$element_id}_link.click();
                    });
                });
            </script>
        ";
    } else {
        global $lang, $escaper;
        $empty_message = (isset($lang['NoDataAvailable']) && is_object($escaper))
            ? $escaper->escapeHtml($lang['NoDataAvailable'])
            : 'No Data Available';
        echo "
            <div class='d-flex flex-column text-center'>
                <strong class='mb-3'>{$title}</strong>
                <strong>{$empty_message}</strong>
            </div>
        ";
    }
}

/********************************************************************************
 * FUNCTION: CREATE_CHARTJS_BAR_CODE                                            *
 * $title should be the title to display at the top of the pie chart            *
 * $element_id should be a unique element id on the page for the pie chart      *
 * $array should be a multi-dimensional array containing the following indexes: *
 * $array[]['label'] - The label to apply to the pie slice                      *
 * $array[]['data'] - The data to apply to the pie slice                        *
 * $array[]['color'] - The color to apply to the pie slice                      *
 * $array[]['url'] - The URL to apply when the pie slice is clicked             *
 * $width - The width of the created canvas                                     *
 * $height - The height of the created canvas                                   *
 ********************************************************************************/
function create_chartjs_bar_code($title = "", $element_id = "", $labels = [], $datasets = [], $x_axis_title = null, $y_axis_title = null, $width = null, $height = null)
{
    // Escape the title for javascript display
    $title = str_replace("'", "\'", $title);

    // If the labels and datasets are not empty
    if (!empty($labels) && !empty($datasets))
    {
        // Set the width
        if (is_null($width))
        {
            $width = "";
        }
        else $width = "width: {$width};";

        // Set the height
        if (is_null($height))
        {
            $height = "";
        }
        else $height = "height: {$height};";

        echo "
            <div style='{$width}{$height}'>
                <canvas id='{$element_id}'></canvas>
                <div class='d-flex justify-content-end align-items-center'>
                    <i class='far fa-save' id='{$element_id}_save'></i>
                </div>
            </div>
            <script>
                $(function() {
        ";

        // Convert the labels to a CSV string
        $labels = "'" . implode("','", $labels) . "'";

        // Begin the data
        echo "
                    data = {
                        labels: [{$labels}],
                        datasets: [
        ";

        // For each of the datasets provided
        foreach ($datasets as $dataset)
        {
            // Get the values for the dataset
            $label = $dataset['label'];
            $data = implode(",", $dataset['data']);

            echo "
                            {
                                label: '{$label}',
                                data: [{$data}],
                                barThickness: 5,
                            },
            ";
        }

        // End the data
        echo "
                        ]
                    };
        ";

        echo "
                    config = {
                        type: 'bar',
                        data: data,
                        options: {
                            responsive: true,
                            plugins: {
                                title: {
                                    display: true,
                                    text: '{$title}',
                                },
                            },
                            interaction: {
                                mode: 'index',
                                intersect: false
                            },
                            scales: {
                                x: {
                                    display: true,
                                    title: {
                                        display: true,
                                        text: '{$x_axis_title}'
                                    }
                                },
                                y: {
                                    display: true,
                                    title: {
                                        display: true,
                                        text: '{$y_axis_title}'
                                    },
                                    beginAtZero: true
                                }
                            }
                        },
                    };
                    ctx = document.getElementById('{$element_id}').getContext('2d');

                    {$element_id}_chart = new Chart(ctx, config);
                    
                    // Enable download of chart as an image
                    document.getElementById('{$element_id}_save').addEventListener('click',function(){
                        var {$element_id}_link = document.createElement('a');
                        {$element_id}_link.href = {$element_id}_chart.toBase64Image();
                        {$element_id}_link.download = '{$element_id}.png';
                        {$element_id}_link.click();
                    });
                });
            </script>
    ";
    }
    else
    {
        echo "
            <div class='d-flex flex-column text-center'>
                <strong class='mb-3'>{$title}</strong>
                <strong>No Data Available</strong>
            </div>
        ";
    }
}

/********************************************************************************
 * FUNCTION: CREATE_CHARTJS_RADAR_CODE                                          *
 * $title should be the title to display at the top of the pie chart            *
 * $element_id should be a unique element id on the page for the pie chart      *
 * $array should be a multi-dimensional array containing the following indexes: *
 * $array[]['label'] - The label to apply to the pie slice                      *
 * $array[]['data'] - The data to apply to the pie slice                        *
 * $array[]['color'] - The color to apply to the pie slice                      *
 * $array[]['url'] - The URL to apply when the pie slice is clicked             *
 * $width - The width of the created canvas                                     *
 * $height - The height of the created canvas                                   *
 ********************************************************************************/
function create_chartjs_radar_code($title = "", $element_id = "", $labels = [], $datasets = [], $width = null, $height = null) {

    // Escape the title for javascript display
    $title = str_replace("'", "\'", $title);

    // If the labels and datasets are not empty
    if (!empty($labels) && !empty($datasets)) {

        // Set the width
        if (is_null($width)) {
            $width = "";
        } else {
            $width = "width: {$width};";
        }

        // Set the height
        if (is_null($height)) {
            $height = "";
        } else {
            $height = "height: {$height};";
        }

        echo "
            <div style='{$width}{$height}'>
                <canvas id='{$element_id}'></canvas>
                <div class='d-flex justify-content-end align-items-center'>
                    <i class='far fa-save' id='{$element_id}_save'></i>
                </div>
            </div>
            <script>
                $(function() {
        ";

        // Get the maturity levels
        $control_maturity_levels = get_options_from_table("control_maturity");
        echo "
                    var maturity_levels = {
        ";
        foreach($control_maturity_levels as $maturity_level) {
            echo "
                        {$maturity_level['value']}: '{$maturity_level['name']}', 
            ";
        }
        echo "
                    }
        ";

        // Convert the labels to a CSV string
        $labels = "'" . implode("','", $labels) . "'";

        // Begin the data
        echo "
                    data = {
                        labels: [{$labels}],
                        datasets: [
        ";

        // For each of the datasets provided
        foreach ($datasets as $dataset) {
            // Get the values for the dataset
            $label = $dataset['label'];
            $data = implode(",", $dataset['data']);

            echo "
                            {
                                label: '{$label}',
                                data: [{$data}],
                                fill: true
                            },
            ";
        }

        // End the data
        echo "
                        ]
                    };
        ";

        echo "
                    config = {
                        type: 'radar',
                        data: data,
                        options: {
                            responsive: true,
                            scales: {
                                r: {
                                    min: 0,
                                    max: 5,
                                    ticks: {
                                        stepSize: 1,
                                        beginAtZero: true,
                                        callback: function(value, index, values) {
                                            // console.log(value);
                                            return maturity_levels[value] + ' (' + value + ')';
                                        }
                                    }
                                }
                            },
                            plugins: {
                                title: {
                                    display: true,
                                    text: '{$title}',
                                },
                                tooltip: {
                                    mode: 'index'
                                }
                            },
                            elements: {
                                line: {
                                    borderWidth: 3
                                }
                            }
                        },
                    };
                    ctx = document.getElementById('{$element_id}').getContext('2d');

                    {$element_id}_chart = new Chart(ctx, config);
                    
                    // Enable download of chart as an image
                    document.getElementById('{$element_id}_save').addEventListener('click',function(){
                        var {$element_id}_link = document.createElement('a');
                        {$element_id}_link.href = {$element_id}_chart.toBase64Image();
                        {$element_id}_link.download = '{$element_id}.png';
                        {$element_id}_link.click();
                    });
                });
            </script>
        ";

    } else {

        echo "
            <div class='d-flex flex-column text-center'>
                <strong class='mb-3'>{$title}</strong>
                <strong>No Data Available</strong>
            </div>
        ";

    }
}

/********************************************************************************
 * FUNCTION: CREATE_CHARTJS_BUBBLE_CODE                                         *
 * $title should be the title to display at the top of the pie chart            *
 * $element_id should be a unique element id on the page for the pie chart      *
 * $array should be a multi-dimensional array containing the following indexes: *
 * $array[]['label'] - The label to apply to the pie slice                      *
 * $array[]['data'] - The data to apply to the pie slice                        *
 * $array[]['color'] - The color to apply to the pie slice                      *
 * $array[]['url'] - The URL to apply when the pie slice is clicked             *
 * $width - The width of the created canvas                                     *
 * $height - The height of the created canvas                                   *
 ********************************************************************************/
function create_chartjs_bubble_code($title = "", $element_id = "", $datasets = [], $tooltip = [], $x_axis_title = null, $y_axis_title = null, $width = null, $height = null) {

    // Escape the title for javascript display
    $title = str_replace("'", "\'", $title);

    // If the datasets are not empty
    if (!empty($datasets)) {
        // Set the width
        if (is_null($width)) {
            $width = "";
        } else {
            $width = "width: {$width};";
        }

        // Set the height
        if (is_null($height)) {
            $height = "";
        } else {
            $height = "height: {$height};";
        }

        // Create empty arrays
        $colors = [];
        $ids = [];
        $subjects = [];
        $counts = [];

        echo "
            <div style='{$width}{$height}'>
                <canvas id='{$element_id}'></canvas>
                <div class='d-flex justify-content-end align-items-center'>
                    <i class='far fa-save' id='{$element_id}_save'></i>
                </div>
            </div>
            <script>
                $(function () {
        ";

        // Begin the data
        echo "
                    data = {
                        datasets: [
        ";

        // For each of the datasets provided
        foreach ($datasets as $dataset) {

            // Get the values for the dataset
            $x = $dataset['x'];
            $y = $dataset['y'];
            $r = $dataset['r'];
            $scores[] = $dataset['label'];
            $counts[] = $dataset['count'];
            $colors[] = $dataset['color'];

            // Add the ids to the ids array as a string
            $ids[] = "[" . implode(",", $dataset['ids']) . "]";

            // Add the subjects to the subjects array as a string
            $subjects[] = "['" . implode("','", $dataset['subjects']) . "']";

            echo "
                            {
                                data: [{
                                    x: {$x},
                                    y: {$y},
                                    r: {$r},
                                }],
                            },
            ";
        }

        // End the data
        echo "
                        ]
                    };
        ";

        // Create javascript variables for the extra data
        echo "
                    var scores = ['" . implode("','", $scores) . "'];
                    var colors = ['" . implode("','", $colors) . "'];
                    var counts = [" . implode(",", $counts) . "];
                    var ids = [" . implode(",", $ids) . "];
                    var subjects = [" . implode(",", $subjects) . "];
        ";

        // Get the likelihood options
        $likelihoods = get_options_from_table("likelihood");
        foreach ($likelihoods as $key=>$likelihood) {
            // Escape single quotes
            $likelihoods[$key] = str_replace("'", "\'", $likelihood['name']);
        }
        echo "
                    var likelihoods = ['" . implode("','", $likelihoods) . "'];
        ";

        // Get the impact options
        $impacts = get_options_from_table("impact");
        foreach ($impacts as $key=>$impact) {
            // Escape single quotes
            $impacts[$key] = str_replace("'", "\'", $impact['name']);
        }
        echo "
                    var impacts = ['" . implode("','", $impacts) . "'];

                    config = {
                        type: 'bubble',
                        data: data,
                        options: {
                            responsive: true,
                            plugins: {
                                title: {
                                    display: true,
                                    text: '{$title}',
                                },
                                legend: false,
                                {$tooltip}
                            },
                            scales: {
                                x: {
                                    display: true,
                                    title: {
                                        display: true,
                                        text: '{$x_axis_title}'
                                    },
                                    ticks: {
                                        beginAtZero: true,
                                        stepSize: 1,
                                        callback: function(value, index, ticks) {
                                            return likelihoods[value-1];
                                        }
                                    }
                                },
                                y: {
                                    display: true,
                                    title: {
                                        display: true,
                                        text: '{$y_axis_title}'
                                    },
                                    ticks: {
                                        beginAtZero: true,
                                        stepSize: 1,
                                        callback: function(value, index, ticks) {
                                            return impacts[value-1];
                                        }
                                    }
                                }
                            }
                        },
                    };
                    ctx = document.getElementById('{$element_id}').getContext('2d');

                    {$element_id}_chart = new Chart(ctx, config);
                    
                    // For each dataset in the chart
                    var datasets = {$element_id}_chart.config.data.datasets;
                    for (i=0; i<{$element_id}_chart.config.data.datasets.length; i++)
                    {
                        // Get the dataset
                        dataset = {$element_id}_chart.config.data.datasets[i]
                        //console.log(dataset);
                        
                        // Get the color for the dataset
                        color = colors[i];
                        
                        // Get the label for the dataset
                        label = dataset.label;
                        
                        // Update the bubble colors
                        {$element_id}_chart.config.data.datasets[i].backgroundColor = color;
                        {$element_id}_chart.config.data.datasets[i].borderColor = '#000000';
                        //console.log({$element_id}_chart.config.data.datasets[i]);
                    }
                    {$element_id}_chart.update();
                    
                    // Enable download of chart as an image
                    document.getElementById('{$element_id}_save').addEventListener('click',function(){
                        var {$element_id}_link = document.createElement('a');
                        {$element_id}_link.href = {$element_id}_chart.toBase64Image();
                        {$element_id}_link.download = '{$element_id}.png';
                        {$element_id}_link.click();
                    });
                });
            </script>
        ";
    } else {
        echo "
            <div class='d-flex flex-column text-center'>
                <strong class='mb-3'>{$title}</strong>
                <strong>No Data Available</strong>
            </div>
        ";
    }
}

/****************************************************************
 * FUNCTION: CREATE BACKGROUND DATASET                          *
 * Create datasets to fill the background with the risk colors. *
 ****************************************************************/
function create_background_dataset($count)
{
    global $lang, $escaper;

    // Create an empty datasets array
    $datasets = [];

    // Get the risk levels
    $risk_levels = get_risk_levels();

    // Start with the highest risk level first
    $risk_levels = array_reverse($risk_levels);

    // Top of the highest band = chart/score scale max (was hardcoded 10)
    $current_risk_level = defined('RISK_SCORE_MAX') ? (int) RISK_SCORE_MAX : 10;

    // Create a dataset for each risk level
    foreach($risk_levels as $risk_level)
    {
        // Create an empty data array
        $data = [];

        // Create an array populated with the risk level for each count
        for ($i=0; $i<$count; $i++)
        {
            // Set it to the current risk level
            $data[] = $current_risk_level;
        }

        $dataset = [
            "label" => "{$risk_level['display_name']}",
            "data" => $data,
            "fill" => "true",
            "borderColor" => "{$risk_level['color']}",
            "backgroundColor" => "{$risk_level['color']}",
        ];

        // Update the current risk level
        $current_risk_level = $risk_level['value'];

        // Add the dataset to the datasets array
        $datasets[] = $dataset;
    }

    // We need to create the insignificant data
    for ($i=0; $i<$count; $i++)
    {
        // Set it to the current risk level
        $data[$i] = $current_risk_level;
    }

    // Add an insignificant dataset to the datasets array
    $dataset = [
        "label" => "{$escaper->escapeHtml($lang['Insignificant'])}",
        "data" => $data,
        "fill" => "true",
        "borderColor" => "#FFFFFF",
        "backgroundColor" => "#FFFFFF",
    ];
    $datasets[] = $dataset;

    // Reorder the datasets by the lowest level first
    $datasets = array_reverse($datasets);

    // Return the datasets
    return $datasets;
}

/*************************************************************
 * FUNCTION: GET Y AXIS CODE                                 *
 * This function will take in the y axis values and generate *
 * the json for the y axis.
 *************************************************************/
function get_y_axis_code($y_axis_title = null, $y_axis_max = null)
{
    // If the y axis max is not null
    if (!is_null($y_axis_max))
    {
        // Create the y axis max
        $y_axis_max = "max: {$y_axis_max}";
    }
    else $y_axis_max = "";

    // Create the y axis code
    $y_axis_code = "
    y: {
        display: true,
            title: {
                display: true,
                text: '{$y_axis_title}'
        },
        beginAtZero: true,
        {$y_axis_max}
    }
    ";

    // Return the y axis code
    return $y_axis_code;
}

/*******************************************************************
 * FUNCTION: GET URL SWITCH CODE                                   *
 * This function takes in an array used for chart.js and generates *
 * a switch statement so each pie slice can have a unique URL.     *
 *******************************************************************/
function get_url_switch_code($array) {

    // If the array is empty
    if (empty($array)) {
        // Return an empty string
        return "";
    // Otherwise create the url switch code
    } else {
        // Begin the URL switch code
        $url_switch_code = "switch(label){\n";

        // For each element in the array
        foreach ($array as $row) {
            // If we have a label and url
            if (isset($row['label']) && isset($row['url'])) {
                // Get the label and url
                $label = str_replace("'", "\'", $row['label']);
                $url = $row['url'];

                // Create the case statement
                $url_switch_code .= "  case '{$label}':\n";

                // Create the window open statement
                $url_switch_code .= "    window.open('{$url}', '_self');\n";

                // Create the break statement
                $url_switch_code .= "    break;\n";
            }
        }

        // End the URL switch code
        $url_switch_code .= "}\n\n";

        // Return the URL switch code
        return $url_switch_code;
    }
}

/********************************************************************
 * FUNCTION: GET BACKGROUND COLORS                                  *
 *  This function takes in an array used for chart.js and generates *
 *  the backgroundColor parameter if colors were provided.          *
 ********************************************************************/
function get_background_colors($array) {

    // If the array contains colors
    if (isset($array[0]['color'])) {

        // For each item in the array
        foreach ($array as $row) {
            // Add the item to the colors array
            $color = $row['color'] ?? '';
            if (function_exists('risk_color_to_hex') && $color !== null && $color !== '') {
                $colors[] = risk_color_to_hex((string) $color);
            } else {
                $colors[] = $color;
            }
        }

        // Create a CSV string of the colors
        $colors = "'" . implode("','", $colors) . "'";

        // Return the backgroundColor value
        return "backgroundColor: [{$colors}],";

    // If no colors were set return an empty string
    } else {
        return "";
    }
}

/**
 * Slice colors for binary dashboard pies (Open/Closed, Planned/Unplanned, Reviewed/Unreviewed).
 */
function dashboard_binary_chart_color(string $canonical_label): ?string
{
    switch ($canonical_label) {
        case 'Open':
        case 'Planned':
        case 'Reviewed':
            return '#f96384';
        case 'Closed':
        case 'Unplanned':
        case 'Unreviewed':
            return '#36a2eb';
        default:
            return null;
    }
}

/**
 * Group SQL rows and attach colors/labels for binary dashboard pie charts.
 *
 * @param array<int, array{name?: string}> $rows
 * @return array<int, array{label: string, data: int, color: string|null, url: string|null}>
 */
function group_dashboard_binary_pie_slices(array $rows, string $chart_type = 'open_closed'): array
{
    $current_type = '';
    $grouped_array = [];
    $counter = -1;

    foreach ($rows as $row) {
        $name = (string) ($row['name'] ?? '');
        if ($name !== $current_type) {
            $counter++;
            $grouped_array[$counter] = ['canonical' => $name, 'data' => 1];
            $current_type = $name;
        } else {
            if (!isset($grouped_array[$counter]['data'])) {
                $grouped_array[$counter]['data'] = 0;
            }
            $grouped_array[$counter]['data']++;
        }
    }

    foreach ($grouped_array as $index => $row) {
        $canonical = (string) ($row['canonical'] ?? '');
        $grouped_array[$index]['label'] = localize_dashboard_chart_label($canonical);
        $grouped_array[$index]['color'] = dashboard_binary_chart_color($canonical);
        $grouped_array[$index]['url'] = dynamic_risk_report_binary_pie_drill_url($canonical, $chart_type);
        unset($grouped_array[$index]['canonical']);
    }

    return $grouped_array;
}

/****************************
 * FUNCTION: GET OPEN RISKS *
 ****************************/
function get_open_risks($teams = false, $owner_id = null)
{
    $teams_query = generate_teams_query($teams, "rtt.team_id");
    $lifecycle_sql_rsk = reporting_risk_report_filter_sql('rsk');

    // Owner / My Reporting: apply RBAC scope for the viewing user (not hardcoded owner=)
    if ($owner_id !== null && is_numeric($owner_id) && (int)$owner_id > 0)
    {
        // Open the database connection
        $db = db_open();
        $scope_sql = my_reporting_risk_scope_sql('rsk', (int)$owner_id);

        $sql = "
            SELECT
                `rsk`.`id`
            FROM
                `risks` rsk
                LEFT JOIN `risk_to_team` rtt ON `rsk`.`id`=`rtt`.`risk_id`
            WHERE
                " . risk_lifecycle_open_where_sql('rsk') . "
                {$scope_sql}
                AND {$teams_query}{$lifecycle_sql_rsk}
            GROUP BY
                `rsk`.`id`;";

        // Query the database
        $stmt = $db->prepare($sql);
        $stmt->execute();

        // Store the list in the array
        $array = $stmt->fetchAll();

        // Close the database connection
        db_close($db);

        return count($array);
    }

    // If team separation is not enabled
    if (!team_separation_extra())
    {
        // Open the database connection
        $db = db_open();

        $sql = "
            SELECT
                `rsk`.`id`
            FROM
                `risks` rsk
                LEFT JOIN `risk_to_team` rtt ON `rsk`.`id`=`rtt`.`risk_id`
            WHERE
                " . risk_lifecycle_open_where_sql('rsk') . "
                AND {$teams_query}{$lifecycle_sql_rsk}
            GROUP BY
                `rsk`.`id`;";

        // Query the database
        $stmt = $db->prepare($sql);
        $stmt->execute();

        // Store the list in the array
        $array = $stmt->fetchAll();

        // Close the database connection
        db_close($db);
    }
    // Otherwise team separation is enabled
    else
    {
        //Include the team separation extra
        require_once(realpath(__DIR__ . '/../extras/separation/index.php'));

        // Get the open risks stripped
        $array = strip_get_open_risks($teams);
    }

    return count($array);
}

/******************************
 * FUNCTION: GET CLOSED RISKS *
 ******************************/
function get_closed_risks($teams = false, $owner_id = null)
{
    $teams_query = generate_teams_query($teams, "rtt.team_id");
    $lifecycle_sql_rsk = reporting_risk_report_filter_sql('rsk');
    $lifecycle_sql_a = reporting_risk_report_filter_sql('a');
    
    // Owner / My Reporting: apply RBAC scope for the viewing user (not hardcoded owner=)
    if ($owner_id !== null && is_numeric($owner_id) && (int)$owner_id > 0)
    {
        // Open the database connection
        $db = db_open();
        $scope_sql = my_reporting_risk_scope_sql('rsk', (int)$owner_id);

        $sql = "
            SELECT
                `rsk`.`id`
            FROM
                `risks` rsk
                LEFT JOIN `risk_to_team` rtt ON `rsk`.`id`=`rtt`.`risk_id`
            WHERE
                " . risk_lifecycle_closed_where_sql('rsk') . "
                {$scope_sql}
                AND {$teams_query}{$lifecycle_sql_rsk}
            GROUP BY
                `rsk`.`id`;";

        // Query the database
        $stmt = $db->prepare($sql);
        $stmt->execute();

        // Store the list in the array
        $array = $stmt->fetchAll();

        // Close the database connection
        db_close($db);

        return count($array);
    }

    // If team separation is not enabled
    if (!team_separation_extra())
    {
        // Open the database connection
        $db = db_open();

        // Query the database
        $closed_where = risk_lifecycle_closed_where_sql('a');
        $stmt = $db->prepare("SELECT a.id FROM `risks` a LEFT JOIN risk_to_team rtt ON a.id=rtt.risk_id WHERE {$closed_where} AND {$teams_query}{$lifecycle_sql_a} GROUP BY a.id; ");
        $stmt->execute();

        // Store the list in the array
        $array = $stmt->fetchAll();

        // Close the database connection
        db_close($db);
    }
    // Otherwise team separation is enabled
    else    
    {
        //Include the team separation extra
        require_once(realpath(__DIR__ . '/../extras/separation/index.php'));

        // Get the closed risks stripped
        $array = strip_get_closed_risks($teams);
    }

    return count($array);
}

/******************************
 * FUNCTION: GET SUBMITTED RISKS (pending approval KPI) *
 ******************************/
function get_submitted_risks_count($teams = false, $owner_id = null)
{
    if (!function_exists('risk_approval_columns_ready') || !risk_approval_columns_ready()) {
        if (!risk_lifecycle_stage_column_ready()) {
            return 0;
        }
    }

    $teams_query = generate_teams_query($teams, 'rtt.team_id');
    $submitted_where = risk_lifecycle_submitted_where_sql('rsk');
    $open_where = risk_lifecycle_open_where_sql('rsk');

    if ($submitted_where === '0') {
        return 0;
    }

    $db = db_open();

    $sql = "
        SELECT rsk.id
        FROM risks rsk
        LEFT JOIN risk_to_team rtt ON rsk.id = rtt.risk_id
        WHERE {$submitted_where}
          AND {$open_where}
          AND {$teams_query}";

    $params = [];
    if ($owner_id !== null && is_numeric($owner_id) && (int)$owner_id > 0) {
        $sql .= my_reporting_risk_scope_sql('rsk', (int)$owner_id);
    }

    $sql .= ' GROUP BY rsk.id';

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $count = count($stmt->fetchAll(PDO::FETCH_ASSOC));

    db_close($db);

    return $count;
}

/********************************************************************************************
 * FUNCTION: GET RISK COUNT OF RISK LEVEL                                                   *
 * Gets the number of risks of a risk level using the provided scoring                      *
 * $risk_level: possible values are 'Insignificant', 'Low', 'Medium', 'High', 'Very High'   *
 * $scoring: what score should be used 'inherent'(default), 'residual', or 'current'       *
 ********************************************************************************************/
function get_risk_count_of_risk_level($risk_level, $scoring='inherent', $owner_id = null) {

    if (risk_level_method_uses_likelihood()) {
        return get_risk_count_of_risk_level_by_likelihood($risk_level, $scoring, $owner_id);
    }

    if (risk_level_method_uses_hybrid()) {
        return get_risk_count_of_risk_level_by_hybrid($risk_level, $scoring, $owner_id);
    }

    if (risk_level_method_uses_any_matrix()) {
        return get_risk_count_of_risk_level_by_matrix($risk_level, $scoring, $owner_id);
    }

    // Open the database connection
    $db = db_open();

    switch ($risk_level) {
        case "Insignificant":
                $stmt = $db->prepare("SELECT value FROM `risk_levels` WHERE name = 'Low';");
                $stmt->execute();

                $from = 0;
                $to = $stmt->fetchColumn();
            break;
        case "Low":
                $stmt = $db->prepare("SELECT value FROM `risk_levels` WHERE name = 'Low' OR name = 'Medium' ORDER BY value ASC;");
                $stmt->execute();
                $array = $stmt->fetchAll();

                $from = $array[0]['value'];
                $to = $array[1]['value'];
            break;
        case "Medium":
                $stmt = $db->prepare("SELECT value FROM `risk_levels` WHERE name = 'Medium' OR name = 'High' ORDER BY value ASC;");
                $stmt->execute();
                $array = $stmt->fetchAll();

                $from = $array[0]['value'];
                $to = $array[1]['value'];
            break;
        case "High":
                $stmt = $db->prepare("SELECT value FROM `risk_levels` WHERE name = 'High' OR name = 'Very High' ORDER BY value ASC;");
                $stmt->execute();
                $array = $stmt->fetchAll();

                $from = $array[0]['value'];
                $to = $array[1]['value'];
            break;
        case "Very High":
                $stmt = $db->prepare("SELECT value FROM `risk_levels` WHERE name = 'Very High';");
                $stmt->execute();

                $from = $stmt->fetchColumn();
                $to = 99;
            break;
    }

    $separation_query_where = "";
    $separation_query_from = "";

    if (team_separation_extra()) {
        // Include the team separation extra
        require_once(realpath(__DIR__ . '/../extras/separation/index.php'));
        $separation_query_where = " AND ". get_user_teams_query("rsk");
        $separation_query_from = "
            LEFT JOIN `risk_to_team` rtt ON `rsk`.`id` = `rtt`.`risk_id`
            LEFT JOIN `risk_to_additional_stakeholder` rtas ON `rsk`.`id` = `rtas`.`risk_id`
        ";
    }

    // Owner / My Reporting: RBAC scope (not hardcoded owner=)
    $owner_filter_sql = "";
    if ($owner_id !== null && is_numeric($owner_id) && (int)$owner_id > 0) {
        $owner_filter_sql = my_reporting_risk_scope_sql('rsk', (int)$owner_id);
        // For scoped views we do not need to apply team separation logic.
        $separation_query_where = "";
        $separation_query_from = "";
    }

    // Build the queries based on the score we should use
    if ($scoring=='inherent') {
        $sql = "
            SELECT
                COUNT(distinct `rsk`.`id`)
            FROM
                `risk_scoring` scoring
                LEFT JOIN `risks` rsk ON `scoring`.`id` = `rsk`.`id`
                {$separation_query_from}
            WHERE
                `rsk`.`status` != 'Closed'
                ". $separation_query_where ."
                {$owner_filter_sql}
                AND `scoring`.`calculated_risk` >= :from
                AND `scoring`.`calculated_risk` < :to;
        ";
    } elseif ($scoring=='current') {
        $sql = "
            SELECT
                COUNT(distinct `rsk`.`id`)
            FROM
                `risk_scoring` scoring
                LEFT JOIN `risks` rsk ON `scoring`.`id` = `rsk`.`id`
                {$separation_query_from}
            WHERE
                `rsk`.`status` != 'Closed'
                ". $separation_query_where ."
                {$owner_filter_sql}
                AND IF(`scoring`.`current_risk` > 0, `scoring`.`current_risk`, `scoring`.`calculated_risk`) >= :from
                AND IF(`scoring`.`current_risk` > 0, `scoring`.`current_risk`, `scoring`.`calculated_risk`) < :to;
        ";
    } elseif ($scoring=='target' || $scoring=='residual') {
        require_once(realpath(__DIR__ . '/ce_risk_scoring.php'));
        $ce_target_col = ce_target_risk_column();
        $sql = "
            SELECT
                COUNT(distinct `rsk`.`id`)
            FROM
                `risk_scoring` scoring
                LEFT JOIN `risks` rsk ON `scoring`.`id` = `rsk`.`id`
                {$separation_query_from}
            WHERE
                `rsk`.`status` != 'Closed'
                ". $separation_query_where ."
                {$owner_filter_sql}
                AND `scoring`.`{$ce_target_col}` >= :from
                AND `scoring`.`{$ce_target_col}` < :to;
        ";
    } else {
        require_once(realpath(__DIR__ . '/ce_risk_scoring.php'));
        $ce_target_col = ce_target_risk_column();
        $sql = "
            SELECT
                COUNT(distinct `rsk`.`id`)
            FROM
                `risk_scoring` scoring
                LEFT JOIN `risks` rsk ON `scoring`.`id` = `rsk`.`id`
                {$separation_query_from}
            WHERE
                `rsk`.`status` != 'Closed'
                ". $separation_query_where ."
                {$owner_filter_sql}
                AND `scoring`.`{$ce_target_col}` >= :from
                AND `scoring`.`{$ce_target_col}` < :to;
        ";
    }

    $stmt = $db->prepare($sql);
    $stmt->bindParam(":from", $from, PDO::PARAM_STR);
    $stmt->bindParam(":to", $to, PDO::PARAM_STR);
    $stmt->execute();
    $count = $stmt->fetchColumn();

    // Close the database connection
    db_close($db);

    return $count;
}

/****************************
 * FUNCTION: GET RISK TREND *
 ****************************/
function get_risk_trend($title = null, $labels = [], $datasets = []) {

    global $lang, $escaper;

    // Get the opened risks array by month
    $opened_risks = get_opened_risks_array("day");

    $open_dates = empty($opened_risks[0]) ? [] : $opened_risks[0];
    $open_counts = empty($opened_risks[1]) ? [] : $opened_risks[1];

    // Get the closed risks array by month
    $closed_risks = get_closed_risks_array("day");

    $close_dates = empty($closed_risks[0]) ? [] : $closed_risks[0];
    $close_counts = empty($closed_risks[1]) ? [] : $closed_risks[1];

    // The following variables need to be initialized as an error occurs when they aren't.
    $open_risks_dataset = [];
    $closed_risks_dataset = [];
    $trend_dataset = [];

    // If the opened risks array is not empty
    if (!empty($opened_risks[0])) {

        // Setting a minimum date so we don't display data that's older
        // but we still use open/close numbers from those dates
        $min_date = strtotime("1970-01-01");

        // Set the initial values
        $date = strtotime($open_dates[0]);
        $current_time = time();

        $opened_sum = 0;
        $closed_sum = 0;

        // if the original start date of the report would be before 2000-01-01 then ignore those and search for the first valid date
        // but keep track of the opened/closed risks before so the numbers are properly accounted for
        // even if those dates aren't displayed on the chart
        if ($date < $min_date) {

            foreach ($open_dates as $position => $open_date) {

                $date = strtotime($open_date);

                if ($date < $min_date) {
                    $opened_sum += $open_counts[$position];
                } else {
                    break;
                }
            }

            foreach ($close_dates as $position => $close_date) {
                
                if (strtotime($close_date) < $date) {
                    $closed_sum += $close_counts[$position];
                } else {
                    break;
                }
            }
        }

        // For each date from the start date until today
        while ($date <= $current_time) {

            // Add the date to the labels array
            $labels[] = date(get_default_date_format(), $date);

            // Search the open risks array
            $opened_search = array_search(date("Y-m-d", $date), $open_dates);

            // If the current date is in the opened array
            if ($opened_search !== false) {

                $count = $open_counts[$opened_search];
                $opened_sum += $count;

            }

            // Search the closed array for the value
            $closed_search = array_search(date("Y-m-d", $date), $close_dates);

            // If the current date is in the closed array
            if ($closed_search !== false) {

                $count = $close_counts[$closed_search];
                $closed_sum += $count;

            }

            // Create the data arrays
            $opened_risk_data[] = $opened_sum;
            $closed_risk_data[] = $closed_sum;
            $trend_data[] = $opened_sum - $closed_sum;

            // Increment the date one day
            $date = strtotime("+1 day", $date);

        }

        // Create the open risks dataset
        $open_risks_dataset = [
            "label" => "Opened Risks",
            "data" => $opened_risk_data,
            "fill" => "false",
            "borderColor" => "red",
            "borderWidth" => "1",
            "tension" => "0.1"
        ];

        // Create the closed risks dataset
        $closed_risks_dataset = [
            "label" => "Closed Risks",
            "data" => $closed_risk_data,
            "fill" => "false",
            "borderColor" => "blue",
            "borderWidth" => "1",
            "tension" => "0.1"
        ];

        // Create the trend dataset
        $trend_dataset = [
            "label" => "Trend",
            "data" => $trend_data,
            "fill" => "false",
            "borderColor" => "#000000",
            "borderWidth" => "1",
            "tension" => "0.1"
        ];

    }

    // Create an array of the combined datasets
    $datasets = [
        $open_risks_dataset,
        $closed_risks_dataset,
        $trend_dataset
    ];

    // Create the Chart.js line chart
    $element_id = "risk_trend_chart";
    $x_axis_title = $escaper->escapeHtml($lang['Date']);
    $y_axis_title = $escaper->escapeHtml($lang['Count']);
    create_chartjs_line_code($title, $element_id, $labels, $datasets, "", $x_axis_title, $y_axis_title);

}

/******************************
 * FUNCTION: GET REPORT DASHBOARD DROPDOWN SCRIPT *
 ******************************/
function get_report_dashboard_dropdown_script() {

    global $lang, $escaper;

    echo "
        <script type='text/javascript'>
            function submitForm() {
                var brands = $('#teams option:selected');
                var selected = [];
                $(brands).each(function(index, brand){
                    selected.push($(this).val());
                });
                
                $('#team_options').val(selected.join(','));
                $('#risks_dashboard_form').submit();
            }

            $(function(){
                $('#teams').multiselect({
                    allSelectedText: '{$escaper->escapeHtml($lang['AllTeams'])}',
                    buttonWidth: '100%',
                    includeSelectAllOption: true,
                    onChange: submitForm,
                    onSelectAll: submitForm,
                    onDeselectAll: submitForm,
                    enableCaseInsensitiveFiltering: true,
                });
            });
        </script>
    ";

}

/**********************************
 * FUNCTION: OPEN RISK LEVEL PIE *
 * $teams: ex: 1:2:3:4
 **********************************/
function open_risk_level_pie($title = null, $element_id = "open_risk_level_pie", $teams = false, $score_used='inherent', $owner_id = null, $scope_user_id = null) {

    global $lang, $escaper;

    $scope_user_id = $scope_user_id !== null ? (int)$scope_user_id : null;

    // If no teams are selected in a team-filtered dashboard, render empty pie chart.
    // Owner-scoped views (my_overview) pass teams=false and must not short-circuit here.
    if (is_array($teams) && empty($teams) && !pie_chart_use_direct_scope_query($owner_id, $scope_user_id)) {
        $empty_array = [];
        create_chartjs_pie_code($title, $element_id, $empty_array);
        return;
    }

    // Open the database connection
    $db = db_open();

    // Get the risk levels
    $stmt = $db->prepare("
        SELECT 
            * 
        from 
            `risk_levels` 
        ORDER BY 
            value DESC
    ");

    $stmt->execute();

    $risk_levels = $stmt->fetchAll();

    $veryhigh = $risk_levels[0]['value'];
    $high = $risk_levels[1]['value'];
    $medium = $risk_levels[2]['value'];
    $low = $risk_levels[3]['value'];

    $very_high_display_name = $risk_levels[0]['display_name'];
    $high_display_name = $risk_levels[1]['display_name'];
    $medium_display_name = $risk_levels[2]['display_name'];
    $low_display_name = $risk_levels[3]['display_name'];
    $insignificant_display_name = $lang['Insignificant'];

    $teams_query = generate_teams_query($teams, "rtt.team_id");
    $lifecycle_filter_sql = reporting_risk_report_filter_sql('rsk');

    // Build the query parts related to whether we have separation enabled or not
    $separation_query_where = "";
    $separation_query_from = "";

    if (team_separation_extra()) {

        // Include the team separation extra
        require_once(realpath(__DIR__ . '/../extras/separation/index.php'));

        $separation_query_where = " AND ". get_user_teams_query("rsk");
        $separation_query_from = "
            LEFT JOIN `risk_to_additional_stakeholder` rtas ON `rsk`.`id` = `rtas`.`risk_id`
        ";

    }

    // Owner / My Reporting scope filter
    $owner_filter_sql = "";
    $scope_filter_sql = "";
    if ($scope_user_id !== null && $scope_user_id > 0) {
        $scope_filter_sql = my_reporting_risk_scope_sql('rsk', $scope_user_id);
        $separation_query_where = "";
        $separation_query_from = "";
    } elseif ($owner_id !== null && is_numeric($owner_id) && (int)$owner_id > 0) {
        $owner_filter_sql = my_reporting_risk_scope_sql('rsk', (int)$owner_id);
        // For scoped views we do not need to apply team separation logic.
        $separation_query_where = "";
        $separation_query_from = "";
    }

    // Build the inner query that's querying the scores the user requested
    if ($score_used=='inherent') {
        $inner_query = "
            SELECT
                `scoring`.`calculated_risk` as score
            FROM 
                `risk_scoring` scoring
                JOIN `risks` rsk ON `scoring`.`id` = `rsk`.`id`
                LEFT JOIN `risk_to_team` rtt ON `rsk`.`id` = `rtt`.`risk_id`
                {$separation_query_from}
            WHERE
                `rsk`.`status` != 'Closed'
                AND {$teams_query}
                {$separation_query_where}
                {$scope_filter_sql}
                {$owner_filter_sql}
                {$lifecycle_filter_sql}
            GROUP BY
                `rsk`.`id`
        ";
    } elseif ($score_used=='current') {
        $inner_query = "
            SELECT
                IF(`scoring`.`current_risk` > 0, `scoring`.`current_risk`, `scoring`.`calculated_risk`) as score
            FROM 
                `risk_scoring` scoring
                JOIN `risks` rsk ON `scoring`.`id` = `rsk`.`id`
                LEFT JOIN `risk_to_team` rtt ON `rsk`.`id` = `rtt`.`risk_id`
                {$separation_query_from}
            WHERE
                `rsk`.`status` != 'Closed'
                AND {$teams_query}
                {$separation_query_where}
                {$scope_filter_sql}
                {$owner_filter_sql}
                {$lifecycle_filter_sql}
            GROUP BY
                `rsk`.`id`
        ";
    } elseif ($score_used=='target') {
        $target_col = function_exists('ce_target_risk_column') ? ce_target_risk_column() : 'residual_risk_new';
        $inner_query = "
            SELECT
                `scoring`.`{$target_col}` as score
            FROM 
                `risk_scoring` scoring
                JOIN `risks` rsk ON `scoring`.`id` = `rsk`.`id`
                LEFT JOIN `risk_to_team` rtt ON `rsk`.`id` = `rtt`.`risk_id`
                {$separation_query_from}
            WHERE
                `rsk`.`status` != 'Closed'
                AND {$teams_query}
                {$separation_query_where}
                {$scope_filter_sql}
                {$owner_filter_sql}
                {$lifecycle_filter_sql}
            GROUP BY
                `rsk`.`id`
        ";
    } else {
        require_once(realpath(__DIR__ . '/ce_risk_scoring.php'));
        $target_col = ce_target_risk_column();
        $inner_query = "
            SELECT
                `scoring`.`{$target_col}` AS score
            FROM 
                `risk_scoring` scoring
                JOIN `risks` rsk ON `scoring`.`id` = `rsk`.`id`
                LEFT JOIN `risk_to_team` rtt ON `rsk`.`id` = `rtt`.`risk_id`
                {$separation_query_from}
            WHERE
                `rsk`.`status` != 'Closed'
                AND {$teams_query}
                {$separation_query_where}
                {$scope_filter_sql}
                {$owner_filter_sql}
                {$lifecycle_filter_sql}
            GROUP BY
                `rsk`.`id`
        ";
    }

    $likelihood_sql = sql_likelihood_expression_for_scoring($score_used, 'scoring');
    $score_expr = sql_score_expression_for_scoring($score_used, 'scoring');

    if (risk_level_method_uses_likelihood()) {
        $inner_query = "
            SELECT
                {$likelihood_sql} AS score
            FROM
                `risk_scoring` scoring
                JOIN `risks` rsk ON `scoring`.`id` = `rsk`.`id`
                LEFT JOIN `risk_to_team` rtt ON `rsk`.`id` = `rtt`.`risk_id`
                {$separation_query_from}
            WHERE
                `rsk`.`status` != 'Closed'
                AND {$teams_query}
                {$separation_query_where}
                {$scope_filter_sql}
                {$owner_filter_sql}
                {$lifecycle_filter_sql}
            GROUP BY
                `rsk`.`id`
        ";
        $level_case_sql = sql_case_likelihood_column_to_display_labels('`score`');
    } elseif (risk_level_method_uses_hybrid()) {
        $inner_query = "
            SELECT
                {$likelihood_sql} AS likelihood,
                {$score_expr} AS score
            FROM
                `risk_scoring` scoring
                JOIN `risks` rsk ON `scoring`.`id` = `rsk`.`id`
                LEFT JOIN `risk_to_team` rtt ON `rsk`.`id` = `rtt`.`risk_id`
                {$separation_query_from}
            WHERE
                `rsk`.`status` != 'Closed'
                AND {$teams_query}
                {$separation_query_where}
                {$scope_filter_sql}
                {$owner_filter_sql}
                {$lifecycle_filter_sql}
            GROUP BY
                `rsk`.`id`
        ";
        $level_case_sql = sql_hybrid_risk_level_display_from_columns('`score`', '`likelihood`');
    } elseif (risk_level_method_uses_any_matrix()) {
        $impact_sql = sql_impact_expression_for_scoring($score_used, 'scoring');
        $inner_query = "
            SELECT
                {$likelihood_sql} AS likelihood,
                {$impact_sql} AS impact,
                {$score_expr} AS score
            FROM
                `risk_scoring` scoring
                JOIN `risks` rsk ON `scoring`.`id` = `rsk`.`id`
                LEFT JOIN `risk_to_team` rtt ON `rsk`.`id` = `rtt`.`risk_id`
                {$separation_query_from}
            WHERE
                `rsk`.`status` != 'Closed'
                AND {$teams_query}
                {$separation_query_where}
                {$scope_filter_sql}
                {$owner_filter_sql}
                {$lifecycle_filter_sql}
            GROUP BY
                `rsk`.`id`
        ";
        $level_case_sql = sql_matrix_risk_level_display_from_columns('`score`', '`likelihood`', '`impact`');
    } else {
        $level_case_sql = "
            CASE
                WHEN `score` >= :veryhigh THEN :very_high_display_name
                WHEN `score` < :veryhigh AND `score` >= :high THEN :high_display_name
                WHEN `score` < :high AND `score` >= :medium THEN :medium_display_name
                WHEN `score` < :medium AND `score` >= :low THEN :low_display_name
                WHEN `score` < :low AND `score` >= 0 THEN :insignificant_display_name
            END
        ";
    }

    // Assemble the final query
    if (risk_level_method_uses_hybrid()) {
        $select_metrics = "
            MAX(`score`) AS score,
            MAX(`likelihood`) AS likelihood,
        ";
    } elseif (risk_level_method_uses_any_matrix()) {
        $select_metrics = "
            MAX(`score`) AS score,
            MAX(`likelihood`) AS likelihood,
            MAX(`impact`) AS impact,
        ";
    } else {
        $select_metrics = "
            `score`,
        ";
    }

    $sql = "
        SELECT
            {$select_metrics}
            COUNT(*) AS num,
            {$level_case_sql} AS level
        FROM
            ({$inner_query}) AS innr
        GROUP BY
            `level`
        ORDER BY
            `score` DESC;
    ";

    $stmt = $db->prepare($sql);

    if (risk_level_method_uses_score_only_grouping()) {
        $stmt->bindParam(":veryhigh", $veryhigh, PDO::PARAM_STR);
        $stmt->bindParam(":high", $high, PDO::PARAM_STR);
        $stmt->bindParam(":medium", $medium, PDO::PARAM_STR);
        $stmt->bindParam(":low", $low, PDO::PARAM_STR);

        $stmt->bindParam(":very_high_display_name", $very_high_display_name, PDO::PARAM_STR);
        $stmt->bindParam(":high_display_name", $high_display_name, PDO::PARAM_STR);
        $stmt->bindParam(":medium_display_name", $medium_display_name, PDO::PARAM_STR);
        $stmt->bindParam(":low_display_name", $low_display_name, PDO::PARAM_STR);
        $stmt->bindParam(":insignificant_display_name", $insignificant_display_name, PDO::PARAM_STR);
    }

    $stmt->execute();

    // Store the list in the array
    $array = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Close the database connection
    db_close($db);

    // For each row in the array
    foreach ($array as $index=>$row) {

        // Add the pie chart indexes
        $array[$index]['label'] = $row['level'];
        $array[$index]['data'] = $row['num'];
        // Color must match the grouped level label (e.g. THẤP), not MAX(score/L/I) in the bucket.
        if (!function_exists('get_risk_color_from_level_label')) {
            require_once realpath(__DIR__ . '/risk_color_config.php');
        }
        $array[$index]['color'] = get_risk_color_from_level_label((string) ($row['level'] ?? ''));
        $array[$index]['url'] = dynamic_risk_report_chart_drill_url(0, 1, 0, (string)($row['level'] ?? ''));

    }

    // Create the Chart.js pie chart
    create_chartjs_pie_code($title, $element_id, $array);

}

/**********************************
 * FUNCTION: OPEN RISK STATUS PIE *
 **********************************/
function open_risk_status_pie($array, $title = null, $teams = false) {

    // $data needs to be initialized as an error occurs when it isn't.
    $data = [];

    // If the array is not empty
    if (!empty($array)) {

        // Set the sort value
        $sort = risk_lifecycle_pie_group_field();

        // Sort the array
        $array = sort_array($array, $sort);

        // Count the array by lifecycle stage
        $data = count_array_values($array, $sort);

        foreach ($data as $index => $row) {
            $data[$index]['url'] = dynamic_risk_report_chart_drill_url(0, 2, 0, (string)$row[0]);
        }

        $data = encode_data_before_display($data);

    }

    // For each row in the array
    foreach ($data as $index=>$row) {

        // Add the properly formatted data
        $data[$index]['label'] = localize_dashboard_chart_label((string)$row[0]);
        $data[$index]['data'] = $row[1];

    }

    // Create the Chart.js pie chart
    $element_id = "open_risk_status_pie";
    create_chartjs_pie_code($title, $element_id, $data);

}

/************************************
 * FUNCTION: CLOSED RISK REASON PIE *
 ************************************/
function closed_risk_reason_pie($title = null, $teams = false) {

    // If no teams are selected, render empty pie chart
    if (is_array($teams) && empty($teams)) {
        $empty_array = [];
        create_chartjs_pie_code($title, "closed_risk_reason_pie", $empty_array);
        return;
    }

    $teams_query = generate_teams_query($teams, "rtt.team_id");
    $lifecycle_sql_c = reporting_risk_report_filter_sql('c');

    // Open the database connection
    $db = db_open();

    // If the team separation extra is not enabled
    if (!team_separation_extra()) {

        // Query the database
        $stmt = $db->prepare("
            SELECT 
                name, COUNT(*) as num 
            FROM 
                (
                    SELECT 
                        a.close_reason, b.name, MAX(closure_date) 
                    FROM 
                        `risks` c 
                        JOIN `closures` a ON c.close_id = a.id 
                        JOIN `close_reason` b ON a.close_reason = b.value 
                        LEFT JOIN risk_to_team rtt ON c.id = rtt.risk_id 
                    WHERE 
                        c.status = 'Closed' AND {$teams_query}{$lifecycle_sql_c}
                    GROUP BY 
                        a.risk_id 
                    ORDER BY 
                        b.name DESC
                ) AS close 
            GROUP BY 
                name 
            ORDER BY 
                COUNT(*) DESC;
        ");
        $stmt->execute();

        // Store the list in the array
        $array = $stmt->fetchAll(PDO::FETCH_ASSOC);

    } else {

        //Include the team separation extra
        require_once(realpath(__DIR__ . '/../extras/separation/index.php'));

        // Query the database
        $array = strip_no_access_risk_pie('close_reason', $teams);

    }

    // Close the database connection
    db_close($db);

    $data = [];

    // If the array is not empty
    if (!empty($array)) {

        // Create the data array
        foreach ($array as $row) {
            $data[] = array($row['name'], (int)$row['num']);
        }

    }

    // For each row in the array
    foreach ($data as $index=>$row) {

        // Add the properly formatted data
        $data[$index]['label'] = localize_dashboard_chart_label((string)$row[0]);
        $data[$index]['data'] = $row[1];
        $data[$index]['url'] = dynamic_risk_report_chart_drill_url(1, 0, 0, (string)$row[0], 'close_reason');

    }

    // Create the Chart.js pie chart
    $element_id = "closed_risk_reason_pie";
    create_chartjs_pie_code($title, $element_id, $data);
    
}

/************************************
 * FUNCTION: OPEN RISK LOCATION PIE *
 ************************************/
function open_risk_location_pie($array, $title = null) {

    global $escaper, $lang;

    // $data needs to be initialized as an error occurs when it isn't.
    $data = [];

    // If the array is empty
    if (!empty($array)) {

        // Set the sort value
        $sort = "location";

        // Sort the array
        $array = sort_array($array, $sort);

        // Count the array by status
        $data = count_array_values($array, $sort);

    }

    // For each row in the array
    foreach ($data as $index=>$row) {

        // Add the properly formatted data
        $data[$index]['label'] = localize_dashboard_chart_label((string)$row[0]);
        $data[$index]['data'] = $row[1];
        $data[$index]['url'] = dynamic_risk_report_chart_drill_url(0, 3, 0, (string)$row[0]);

    }

    // Create the Chart.js pie chart
    $element_id = "open_risk_location_pie";
    create_chartjs_pie_code($title, $element_id, $data);

}

/**********************************
 * FUNCTION: OPEN RISK SOURCE PIE *
 **********************************/
function open_risk_source_pie($array, $title = null) {

    // $data needs to be initialized as an error occurs when it isn't.
    $data = [];

    // If the array is not empty
    if (!empty($array)) {

        // Set the sort value
        $sort = "source";

        // Sort the array
        $array = sort_array($array, $sort);

        // Count the array by status
        $data = count_array_values($array, $sort);

        foreach ($data as $index => $row) {
            $data[$index]['url'] = dynamic_risk_report_chart_drill_url(0, 4, 0, (string)$row[0]);
        }

        $data = encode_data_before_display($data);

    }

    // For each row in the array
    foreach ($data as $index=>$row) {

        // Add the properly formatted data
        $data[$index]['label'] = localize_dashboard_chart_label((string)$row[0]);
        $data[$index]['data'] = $row[1];

    }

    // Create the Chart.js pie chart
    $element_id = "open_risk_source_pie";
    create_chartjs_pie_code($title, $element_id, $data);

}

/************************************
 * FUNCTION: OPEN RISK CATEGORY PIE *
 ************************************/
function open_risk_category_pie($array, $title = null) {

    // $data needs to be initialized as an error occurs when it isn't.
    $data = [];

    // If the array is not empty
    if (!empty($array)) {

        // Set the sort value
        $sort = "category";

        // Sort the array
        $array = sort_array($array, $sort);

        // Count the array by status
        $data = count_array_values($array, $sort);

        foreach ($data as $index => $row) {
            $data[$index]['url'] = dynamic_risk_report_chart_drill_url(0, 5, 0, (string)$row[0]);
        }

        $data = encode_data_before_display($data);

    }

    // For each row in the array
    foreach ($data as $index=>$row) {

        // Add the properly formatted data
        $data[$index]['label'] = localize_dashboard_chart_label((string)$row[0]);
        $data[$index]['data'] = $row[1];

    }

    // Create the Chart.js pie chart
    $element_id = "open_risk_category_pie";
    create_chartjs_pie_code($title, $element_id, $data);

}

/**************************************
 * FUNCTION: OPEN RISK REGULATION PIE *
 **************************************/
function open_risk_regulation_pie($array, $title = null) {

    $data = [];

    if (!empty($array)) {
        $sort = 'regulation';
        $array = sort_array($array, $sort);
        $data = count_array_values($array, $sort);

        foreach ($data as $index => $row) {
            $data[$index]['url'] = dynamic_risk_report_chart_drill_url(0, 11, 0, (string)$row[0]);
        }

        $data = encode_data_before_display($data);
    }

    foreach ($data as $index => $row) {
        $data[$index]['label'] = localize_dashboard_chart_label((string)$row[0]);
        $data[$index]['data'] = $row[1];
    }

    $element_id = 'open_risk_regulation_pie';
    create_chartjs_pie_code($title, $element_id, $data);
}

/********************************
 * FUNCTION: OPEN RISK TEAM PIE *
 ********************************/
function open_risk_team_pie($array, $title = null) {

    // $data needs to be initialized as an error occurs when it isn't.
    $data = [];

    // If the array is not empty
    if (!empty($array)) {

        // Set the sort value
        $sort = "team";

        // Sort the array
        $array = sort_array($array, $sort);

        // Count the array by status
        $data = count_array_values($array, $sort);

        foreach ($data as $index => $row) {
            $data[$index]['url'] = dynamic_risk_report_chart_drill_url(0, 6, 0, (string)$row[0]);
        }

        $data = encode_data_before_display($data);

    }

    // For each row in the array
    foreach ($data as $index=>$row) {
        
        // Add the properly formatted data
        $data[$index]['label'] = localize_dashboard_chart_label((string)$row[0]);
        $data[$index]['data'] = $row[1];

    }

    // Create the Chart.js pie chart
    $element_id = "open_risk_team_pie";
    create_chartjs_pie_code($title, $element_id, $data);

}

/**************************************
 * FUNCTION: OPEN RISK TECHNOLOGY PIE *
 **************************************/
function open_risk_technology_pie($array, $title = null) {

    // $data needs to be initialized as an error occurs when it isn't.
    $data = [];

    // If the array is not empty
    if (!empty($array)) {

        // Set the sort value
        $sort = "technology";

        // Sort the array
        $array = sort_array($array, $sort);

        // Count the array by status
        $data = count_array_values($array, $sort);

        foreach ($data as $index => $row) {
            $data[$index]['url'] = dynamic_risk_report_chart_drill_url(0, 7, 0, (string)$row[0]);
        }

        $data = encode_data_before_display($data);

    }

    // For each row in the array
    foreach ($data as $index=>$row) {

        // Add the properly formatted data
        $data[$index]['label'] = localize_dashboard_chart_label((string)$row[0]);
        $data[$index]['data'] = $row[1];

    }

    // Create the Chart.js pie chart
    $element_id = "open_risk_technology_pie";
    create_chartjs_pie_code($title, $element_id, $data);

}

/**************************************
 * FUNCTION: OPEN RISK OWNER PIE *
 **************************************/
function open_risk_owner_pie($array, $title = null) {

    // $data needs to be initialized as an error occurs when it isn't.
    $data = [];

    // If the array is not empty
    if (!empty($array)) {

        // Set the sort value
        $sort = "owner";

        // Sort the array
        $array = sort_array($array, $sort);

        // Count the array by status
        $data = count_array_values($array, $sort);

        foreach ($data as $index => $row) {
            $data[$index]['url'] = dynamic_risk_report_chart_drill_url(0, 8, 0, (string)$row[0]);
        }

        $data = encode_data_before_display($data);

    }

    // For each row in the array
    foreach ($data as $index=>$row) {

        // Add the properly formatted data
        $data[$index]['label'] = localize_dashboard_chart_label((string)$row[0]);
        $data[$index]['data'] = $row[1];

    }

    // Create the Chart.js pie chart
    $element_id = "open_risk_owner_pie";
    create_chartjs_pie_code($title, $element_id, $data);

}

/******************************************
 * FUNCTION: OPEN RISK SCORING METHOD PIE *
 ******************************************/
function open_risk_scoring_method_pie($array, $title = null) {

    // $data needs to be initialized as an error occurs when it isn't.
    $data = [];
    
    // If the array is not empty
    if (!empty($array)) {

        // Set the sort value
        $sort = "scoring_method";

        // Sort the array
        $array = sort_array($array, $sort);

        // Count the array by status
        $data = count_array_values($array, $sort);

        foreach ($data as $index => $row) {
            $data[$index]['url'] = dynamic_risk_report_chart_drill_url(0, 10, 0, (string)$row[0]);
        }

        $data = encode_data_before_display($data);

    }

    // For each row in the array
    foreach ($data as $index=>$row) {

        // Add the properly formatted data
        $data[$index]['label'] = localize_dashboard_chart_label((string)$row[0]);
        $data[$index]['data'] = $row[1];

    }

    // Create the Chart.js pie chart
    $element_id = "open_risk_scoring_method_pie";
    create_chartjs_pie_code($title, $element_id, $data);

}

/*********************************
 * FUNCTION: OPEN MITIGATION PIE *
 *********************************/
function open_mitigation_pie($title = null, $owner_id = null, $teams = null, $scope_user_id = null) {

    // Create an element id to use for this chart
    $element_id = "open_mitigation_pie";

    $owner_id = $owner_id !== null ? (int)$owner_id : null;
    $scope_user_id = $scope_user_id !== null ? (int)$scope_user_id : null;

    // Owner / My Reporting scope views always query directly (even when team separation is enabled).
    if (!team_separation_extra() || pie_chart_use_direct_scope_query($owner_id, $scope_user_id)) {

        // Open the database connection
        $db = db_open();

        // Generate teams query condition
        $teams_query = generate_teams_query($teams, "rtt.team_id");
        $lifecycle_sql = reporting_risk_report_filter_sql('r');

        // Query the database
        $sql = "
            SELECT
                r.id,
                CASE
                    WHEN r.mitigation_id = 0 THEN 'Unplanned'
                    WHEN r.mitigation_id != 0 THEN 'Planned'
                END AS name
            FROM
                `risks` r
            LEFT JOIN
                `risk_to_team` rtt ON r.id = rtt.risk_id
            WHERE
                " . risk_lifecycle_open_where_sql('r') . " AND {$teams_query}{$lifecycle_sql}";
        if ($scope_user_id !== null && $scope_user_id > 0) {
            $sql .= my_reporting_risk_scope_sql('r', $scope_user_id);
        } elseif ($owner_id !== null && $owner_id > 0) {
            $sql .= my_reporting_risk_scope_sql('r', $owner_id);
        }
        $sql .= "
            GROUP BY
                r.id
            ORDER BY
                name
        ";

        $stmt = $db->prepare($sql);
        $stmt->execute();

        // Store the list in the array
        $array = $stmt->fetchAll();

        // Close the database connection
        db_close($db);

    // Otherwise team separation is enabled
    } else {

        //Include the team separation extra
        require_once(realpath(__DIR__ . '/../extras/separation/index.php'));

        // Get the open mitigation pie with risks stripped
        $array = strip_open_mitigation_pie();

    }

    $array = group_dashboard_binary_pie_slices($array, 'mitigation');

    // Create the Chart.js pie chart
    create_chartjs_pie_code($title, $element_id, $array);

}

/*****************************
 * FUNCTION: OPEN REVIEW PIE *
 *****************************/
function open_review_pie($title = null, $owner_id = null, $teams = null, $scope_user_id = null) {

    // Create an element id to use for this chart
    $element_id = "open_review_pie";

    $owner_id = $owner_id !== null ? (int)$owner_id : null;
    $scope_user_id = $scope_user_id !== null ? (int)$scope_user_id : null;

    // Owner / My Reporting scope views always query directly (even when team separation is enabled).
    if (!team_separation_extra() || pie_chart_use_direct_scope_query($owner_id, $scope_user_id)) {

        // Open the database connection
        $db = db_open();

        // Generate teams query condition
        $teams_query = generate_teams_query($teams, "rtt.team_id");
        $lifecycle_sql = reporting_risk_report_filter_sql('r');

        // Query the database
        $sql = "
            SELECT
                r.id,
                CASE
                    WHEN r.mgmt_review = 0 THEN 'Unreviewed'
                    WHEN r.mgmt_review != 0 THEN 'Reviewed'
                END AS name
            FROM
                `risks` r
            LEFT JOIN
                `risk_to_team` rtt ON r.id = rtt.risk_id
            WHERE
                " . risk_lifecycle_open_where_sql('r') . " AND {$teams_query}{$lifecycle_sql}";
        if ($scope_user_id !== null && $scope_user_id > 0) {
            $sql .= my_reporting_risk_scope_sql('r', $scope_user_id);
        } elseif ($owner_id !== null && $owner_id > 0) {
            $sql .= my_reporting_risk_scope_sql('r', $owner_id);
        }
        $sql .= "
            GROUP BY
                r.id
            ORDER BY
                name
        ";

        $stmt = $db->prepare($sql);
        $stmt->execute();

        // Store the list in the array
        $array = $stmt->fetchAll();

        // Close the database connection
        db_close($db);

    // Otherwise team separation is enabled
    } else {

        //Include the team separation extra
        require_once(realpath(__DIR__ . '/../extras/separation/index.php'));

        // Get the open review pie with risks stripped
        $array = strip_open_review_pie();

    }

    $array = group_dashboard_binary_pie_slices($array, 'review');

    // Create the Chart.js pie chart
    create_chartjs_pie_code($title, $element_id, $array);

}

/*****************************
 * FUNCTION: OPEN CLOSED PIE *
 *****************************/
function open_closed_pie($title = null, $owner_id = null, $teams = null, $scope_user_id = null) {

    // Create an element id to use for this chart
    $element_id = "open_closed_pie";

    $owner_id = $owner_id !== null ? (int)$owner_id : null;
    $scope_user_id = $scope_user_id !== null ? (int)$scope_user_id : null;

    // Owner / My Reporting scope views always query directly (even when team separation is enabled).
    if (!team_separation_extra() || pie_chart_use_direct_scope_query($owner_id, $scope_user_id)) {

        // Open the database connection
        $db = db_open();

        // Generate teams query condition
        $teams_query = generate_teams_query($teams, "rtt.team_id");
        $lifecycle_sql = reporting_risk_report_filter_sql('r');

        // Query the database
        $closed_case = risk_lifecycle_stage_column_ready()
            ? "WHEN r.lifecycle_stage = 'closed' THEN 'Closed'"
            : "WHEN r.status = \"Closed\" THEN 'Closed'";
        $open_case = risk_lifecycle_stage_column_ready()
            ? "WHEN r.lifecycle_stage != 'closed' THEN 'Open'"
            : "WHEN r.status != \"Closed\" THEN 'Open'";
        $sql = "
            SELECT
                r.id,
                CASE
                    {$closed_case}
                    {$open_case}
                END AS name
            FROM
                `risks` r
            LEFT JOIN
                `risk_to_team` rtt ON r.id = rtt.risk_id
            WHERE {$teams_query}{$lifecycle_sql}";
        if ($scope_user_id !== null && $scope_user_id > 0) {
            $sql .= my_reporting_risk_scope_sql('r', $scope_user_id);
        } elseif ($owner_id !== null && $owner_id > 0) {
            $sql .= my_reporting_risk_scope_sql('r', $owner_id);
        }
        $sql .= "
            GROUP BY
                r.id
            ORDER BY
                name
        ";

        $stmt = $db->prepare($sql);
        $stmt->execute();

        // Store the list in the array
        $array = $stmt->fetchAll();

        // Close the database connection
        db_close($db);

    // Otherwise team separation is enabled
    } else {

        //Include the team separation extra
        require_once(realpath(__DIR__ . '/../extras/separation/index.php'));

        // Get the open pie with risks stripped
        $array = strip_open_closed_pie();

    }

    $array = group_dashboard_binary_pie_slices($array, 'open_closed');

    // Create the Chart.js pie chart
    create_chartjs_pie_code($title, $element_id, $array);

}

/************************************
 * FUNCTION: GET MY OPEN TABLE *
 ************************************/
function get_my_open_table() {

    global $lang;
    global $escaper;

    echo "
        <table id='my-risk-datatable' width='100%' class='risk-datatable table table-bordered table-striped table-condensed'>
            <thead>
                <tr>
                    <th data-name='id' align='left' width='50px' valign='top'>{$escaper->escapeHtml($lang['ID'])}</th>
                    <th data-name='risk_status' align='left' width='150px' valign='top'>{$escaper->escapeHtml($lang['Status'])}</th>
                    <th data-name='subject' align='left' width='300px' valign='top'>{$escaper->escapeHtml($lang['Subject'])}</th>
                    <th data-name='score' align='center' width='65px' valign='top'>{$escaper->escapeHtml($lang['InherentRisk'])}</th>
                    <th data-name='current_risk' align='center' width='65px' valign='top'>{$escaper->escapeHtml($lang['CurrentRisk'])}</th>
                    <th data-name='residual_risk_new' align='center' width='65px' valign='top'>{$escaper->escapeHtml($lang['TargetRisk'])}</th>
                    <th data-name='submission_date' align='center' width='100px' valign='top'>{$escaper->escapeHtml($lang['Submitted'])}</th>
                    <th data-name='owner' align='left' width='150px' valign='top'>{$escaper->escapeHtml($lang['Owner'])}</th>
                    <th data-name='team' align='left' width='150px' valign='top'>{$escaper->escapeHtml($lang['Teams'])}</th>
                </tr>
            </thead>
            <tbody>
            </tbody>
        </table>
        <script>
            $(function() {
                $('#my-risk-datatable thead tr').clone(true).appendTo( '#my-risk-datatable thead' );
                $('#my-risk-datatable thead tr:eq(1) th').each( function (i) {
                    var title = $(this).text();
                    $(this).html('');
                    $('<input type=\"text\" class=\"form-control\">').attr('name', title).attr('placeholder', title).appendTo($(this));
            
                    $( 'input', this ).on( 'keyup change', function () {
                        if ( datatableInstance.column(i).search() !== this.value ) {
                            datatableInstance.column(i).search( this.value ).draw();
                        }
                    } );
                } );
                var datatableInstance = $('#my-risk-datatable').DataTable({
                    bSort: true,
                    orderCellsTop: true,
                    columns: [
                        { name: 'id' },
                        { name: 'risk_status' },
                        { name: 'subject' },
                        { name: 'score' },
                        { name: 'current_risk' },
                        { name: 'residual_risk_new' },
                        { name: 'submission_date' },
                        { name: 'owner' },
                        { name: 'team' }
                    ],
                    createdRow: function(row, data, index){
                        var background = $('.background-class', $(row)).data('background');
                        $(row).find('td').addClass(background)
                    },
                    order: [[3, 'DESC']],
                    ajax: {
                        url: BASE_URL + '/api/reports/my_open_risk' + (window.REPORTS_DEBUG_RECOMPUTE ? '?debug_recompute=1' : ''),
                        type: 'POST',
                        data: function(d) {
                            if (window.REPORTS_DEBUG_RECOMPUTE) {
                                d.debug_recompute = 1;
                            }
                        },
                        error: function(xhr,status,error){
                            retryCSRF(xhr, this);
                        }
                    },
                    columnDefs : [
                        {
                            'targets' : [2,3,4],
                            'className' : 'risk-cell',
                        }
                    ]
                });
            });
        </script>
    ";
}

/****************************************
 * FUNCTION: GET ALL RISKS TABLE *
 ****************************************/
function get_all_risks_table() {

    global $lang;
    global $escaper;

    echo "
        <table id='all-risks-datatable' class='risk-datatable table table-bordered table-striped table-condensed'>
            <thead>
                <tr>
                    <th data-name='risk_code' align='left' width='100px' valign='top'>{$escaper->escapeHtml($lang['RiskCode'])}</th>
                    <th data-name='risk_status' align='left' width='150px' valign='top'>{$escaper->escapeHtml($lang['Status'])}</th>
                    <th data-name='subject' align='left' width='300px' valign='top'>{$escaper->escapeHtml($lang['Subject'])}</th>
                    <th data-name='score' align='center' width='80px' valign='top'>{$escaper->escapeHtml($lang['InherentRisk'])}</th>
                    <th data-name='current_risk' align='center' width='80px' valign='top'>{$escaper->escapeHtml($lang['CurrentRisk'])}</th>
                    <th data-name='residual_risk_new' align='center' width='80px' valign='top'>{$escaper->escapeHtml($lang['TargetRisk'])}</th>
                    <th data-name='submission_date' align='center' width='150px' valign='top'>{$escaper->escapeHtml($lang['Submitted'])}</th>
                    <th data-name='mitigation_planned' align='center' width='150px' valign='top'>{$escaper->escapeHtml($lang['MitigationPlanned'])}</th>
                    <th data-name='management_review' align='center' width='160px' valign='top'>{$escaper->escapeHtml($lang['ManagementReview'])}</th>
                </tr>
            </thead>
            <tbody>
            </tbody>
        </table>
        <script>
            $(document).ready(function(){
                var yes_str = '{$escaper->escapeHtml($lang['Yes'])}';
                var no_str = '{$escaper->escapeHtml($lang['No'])}';
                var PASTDUE_str = '{$escaper->escapeHtml($lang['PASTDUE'])}';
                $('#all-risks-datatable thead tr').clone(true).appendTo( '#all-risks-datatable thead');
                $('#all-risks-datatable thead tr:eq(1) th').each( function (i) {
                    var title = $(this).text();
                    var data_name = $(this).attr('data-name');
                    if(data_name == 'mitigation_planned') {
                        $(this).html( `<select name='mitigation_planned' class='form-control'><option value=''>--</option><option value='` + yes_str + `'>` + yes_str + `</option><option value='` + no_str + `'>` + no_str + '</option></select>' );
                    } else if(data_name == 'management_review') {
                        $(this).html( `<select name='management_review' class='form-control'><option value=''>--</option><option value='` + yes_str + `'>` + yes_str + `</option><option value='` + no_str + `'>` + no_str + `</option><option value='` + PASTDUE_str + `'>` + PASTDUE_str + '</option></select>' );
                    } else {
                        $(this).html(''); // To clear the title out of the header cell
                        $(`<input type='text' class='form-control'>`).attr('name', title).attr('placeholder', title).appendTo($(this));
                    }
            
                    $( 'input, select', this ).on( 'keyup change', function () {
                        if ( riskTable.column(i).search() !== this.value ) {
                            riskTable.column(i).search( this.value ).draw();
                        }
                    });
                });
                var riskTable = $('#all-risks-datatable').DataTable( {
                    bSort: true,
                    orderCellsTop: true,
                    columns: [
                        { name: 'risk_code' },
                        { name: 'risk_status' },
                        { name: 'subject' },
                        { name: 'score' },
                        { name: 'current_risk' },
                        { name: 'residual_risk_new' },
                        { name: 'submission_date' },
                        { name: 'mitigation_planned' },
                        { name: 'management_review' }
                    ],
                    ajax: {
                        url: BASE_URL + '/api/reports/my_open_risk',
                        type: 'POST',
                        error: function(xhr,status,error){
                            retryCSRF(xhr, this);
                        }
                    },
                    columnDefs : [
                        {
                            'targets' : [2,3,4],
                            'className' : 'risk-cell',
                        }
                    ]
                });
            });
        </script>
    ";
}

/*************************************
 * FUNCTION: GET MY CLOSED TABLE *
 *************************************/
function get_my_closed_table() {

    global $lang;
    global $escaper;

    echo "
        <table id='my-closed-risk-datatable' class='risk-datatable table table-bordered table-striped table-condensed'>
            <thead>
                <tr>
                    <th data-name='id' align='left' width='50px' valign='top'>{$escaper->escapeHtml($lang['ID'])}</th>
                    <th data-name='risk_status' align='left' width='150px' valign='top'>{$escaper->escapeHtml($lang['Status'])}</th>
                    <th data-name='subject' align='left' width='300px' valign='top'>{$escaper->escapeHtml($lang['Subject'])}</th>
                    <th data-name='score' align='center' width='80px' valign='top'>{$escaper->escapeHtml($lang['InherentRisk'])}</th>
                    <th data-name='current_risk' align='center' width='80px' valign='top'>{$escaper->escapeHtml($lang['CurrentRisk'])}</th>
                    <th data-name='residual_risk_new' align='center' width='80px' valign='top'>{$escaper->escapeHtml($lang['TargetRisk'])}</th>
                    <th data-name='closure_date' align='center' width='150px' valign='top'>{$escaper->escapeHtml($lang['DateClosed'])}</th>
                    <th data-name='closed_by' align='center' width='150px' valign='top'>{$escaper->escapeHtml($lang['ClosedBy'])}</th>
                    <th data-name='close_reason' align='center' width='150px' valign='top'>{$escaper->escapeHtml($lang['CloseReason'])}</th>
                </tr>
            </thead>
            <tbody>
            </tbody>
        </table>
        <script>
            $(document).ready(function(){
                $('#my-closed-risk-datatable thead tr').clone(true).appendTo( '#my-closed-risk-datatable thead');
                $('#my-closed-risk-datatable thead tr:eq(1) th').each( function (i) {
                    var title = $(this).text();
                    var data_name = $(this).attr('data-name');
                    $(this).html(''); // To clear the title out of the header cell
                    $(`<input type='text' class='form-control'>`).attr('name', title).attr('placeholder', title).appendTo($(this));
            
                    $( 'input', this ).on( 'keyup', function () {
                        if ( riskTable.column(i).search() !== this.value ) {
                            riskTable.column(i).search( this.value ).draw();
                        }
                    });
                });
                var riskTable = $('#my-closed-risk-datatable').DataTable( {
                    bSort: true,
                    orderCellsTop: true,
                    columns: [
                        { data: 'id' },
                        { data: 'risk_status' },
                        { data: 'subject' },
                        { data: 'score' },
                        { data: 'current_risk' },
                        { data: 'residual_risk_new' },
                        { data: 'closure_date' },
                        { data: 'closed_by' },
                        { data: 'close_reason' }
                    ],
                    ajax: {
                        url: BASE_URL + '/api/reports/my_closed_risk',
                        type: 'POST',
                        error: function(xhr,status,error){
                            retryCSRF(xhr, this);
                        }
                    },
                    columnDefs : [
                        {
                            'targets' : [2,3,4],
                            'className' : 'risk-cell',
                        }
                    ]
                });
            });
        </script>
    ";
}

/*************************************
 * FUNCTION: GET REVIEW NEEDED TABLE *
 *************************************/
function get_review_needed_table() {

    global $lang;
    global $escaper;

    // Get risks marked as consider for projects
    $risks = get_risks(3);

    // Initialize the reviews array
    $reviews = array();

    // Start with an empty review status;
    $review_status = "";

    foreach ($risks as $key => $risk) {

        $risk_id = $risk['id'];
        $subject = $risk['subject'];
        $status = $risk['status'];
        $calculated_risk = $risk['calculated_risk'];
        $color = get_risk_color_for_scoring($risk, 'inherent');
        $risk_level = get_risk_level_name_for_scoring($risk, 'inherent');
        $residual_risk_level = get_risk_level_name_for_scoring($risk, 'residual');
        $dayssince = $risk['days_open'];

        // If next_review_date_uses setting is Residual Risk.
        if (get_setting('next_review_date_uses') == "ResidualRisk") {
           
            $next_review = next_review($residual_risk_level, $risk_id, $risk['next_review'], false);
            $next_review_html = next_review($residual_risk_level, $risk_id, $risk['next_review']);
        
        // If next_review_date_uses setting is Inherent Risk.
        } else {

            $next_review = next_review($risk_level, $risk_id, $risk['next_review'], false);
            $next_review_html = next_review($risk_level, $risk_id, $risk['next_review']);

        }

        // If we have a new review status and its not a date
        if (($next_review != $review_status) && (!preg_match('/\d{4}/', $next_review))) {

            // If its not the first risk
            if ($review_status != "") {

                // End the previous table
                echo "
                        </tbody>
                    </table>
                ";

            }

            // Set the new review status
            $review_status = $next_review;

            // Start the new table
            echo "
                <table class='table table-bordered table-condensed sortable risk-table table-striped'>
                    <thead>
                        <tr>
                            <th bgcolor='#0088CC' colspan='6'><center>{$escaper->escapeHtml($review_status)}</center></th>
                        </tr>
                        <tr>
                            <th align='left' width='50px'>{$escaper->escapeHtml($lang['ID'])}</th>
                            <th align='left' width='150px'>{$escaper->escapeHtml($lang['Status'])}</th>
                            <th align='left' width='300px'>{$escaper->escapeHtml($lang['Subject'])}</th>
                            <th align='center' width='100px'>{$escaper->escapeHtml($lang['Risk'])}</th>
                            <th align='center' width='100px'>{$escaper->escapeHtml($lang['DaysOpen'])}</th>
                            <th align='center' width='150px'>{$escaper->escapeHtml($lang['NextReviewDate'])}</th>
                        </tr>
                    </thead>
                    <tbody>
            ";
        }

        // If the review status is not a date
        if (!preg_match('/\d{4}/', $next_review)) {
            echo "
                        <tr>
                            <td align='left' width='50px'>" . render_risk_link(convert_id($risk_id), $risk, '', 'open-in-new-tab', false, false) . "</td>
                            <td align='left' width='150px'>{$escaper->escapeHtml($status)}</td>
                            <td align='left' width='300px'>{$escaper->escapeHtml($subject)}</td>
                            <td align='center' class='risk-cell' bgcolor='{$escaper->escapeHtml($color)}' width='100px'>
                                <div class='risk-cell-holder'>{$escaper->escapeHtml($calculated_risk)}<span class='risk-color' style='background-color:{$color}'></span></div>
                            </td>
                            <td align='center' width='100px'>{$escaper->escapeHtml($dayssince)}</td>
                            <td align='center' width='150px'>{$next_review_html}</td>
                        </tr>
            ";
        }

        // We need to close the table that is open after listing all the risks
        if ($review_status != "" && $key == count($risks) - 1) {
            // End the previous table
            echo "
                        </tbody>
                    </table>
            ";
        }
    }
    echo "
                    <script>
                        $(document).ready(function() {
                            $('.risk-table').each(function(i) {
                                $(this).find('thead tr:eq(1)').clone(true).appendTo($(this).find('thead'));
                                $(this).find('thead tr:eq(2) th').each(function(i) {
                                    var title = $(this).text();
                                    $(this).html(''); // To clear the title out of the header cell
                                    $('<input type=\"text\">').addClass('form-control').attr('name', title).attr('placeholder', title).appendTo($(this));
                                    $( 'input, select', this ).on('keyup change', function() {
                                        if ( riskTable.column(i).search() !== this.value ) {
                                            riskTable.column(i).search( this.value ).draw();
                                        }
                                    });
                                });
                                var riskTable = $(this).DataTable({
                                    paging: false,
                                    orderCellsTop: true,
                                    fixedHeader: true,
                                    serverSide: false
                                });
                            });

                        });
                    </script>
    ";
}

/************************************
 * FUNCTION: GET HIGH RISK REPORT TABLE *
 ************************************/
function get_high_risk_report_table($owner_filter = false)
{
    global $lang;
    global $escaper;
    global $score_used;

    $owner_filter_query = $owner_filter ? '&owner_filter=me' : '';

    echo "
        <table id='high-risk-datatable' width='100%' class='risk-datatable table table-bordered table-striped table-condensed'>
            <thead>
                <tr>
                    <th data-name='id' align='left' width='50px' valign='top'>{$escaper->escapeHtml($lang['ID'])}</th>
                    <th data-name='risk_status' align='left' width='150px' valign='top'>{$escaper->escapeHtml($lang['Status'])}</th>
                    <th data-name='subject' align='left' width='300px' valign='top'>{$escaper->escapeHtml($lang['Subject'])}</th>
                    <th data-name='score' align='center' width='65px' valign='top'>" . 
    ($score_used === 'current' ? $escaper->escapeHtml($lang['CurrentRisk']) : 
     ($score_used === 'target' ? 'Target Risk' : $escaper->escapeHtml($lang['InherentRisk']))) . "</th>
                    <th data-name='current_risk' align='center' width='65px' valign='top'>{$escaper->escapeHtml($lang['CurrentRisk'])}</th>
                    <th data-name='residual_risk_new' align='center' width='65px' valign='top'>{$escaper->escapeHtml($lang['TargetRisk'])}</th>
                    <th data-name='submission_date' align='center' width='100px' valign='top'>{$escaper->escapeHtml($lang['Submitted'])}</th>
                    <th data-name='mitigation_planned' align='center' width='150px' valign='top'>{$escaper->escapeHtml($lang['MitigationPlanned'])}</th>
                    <th data-name='management_review' align='center' width='150px' valign='top'>{$escaper->escapeHtml($lang['ManagementReview'])}</th>
                </tr>
            </thead>
            <tbody>
            </tbody>
        </table>
        <script>
            $(function() {
                var yes_str = '{$escaper->escapeHtml($lang['Yes'])}';
                var no_str = '{$escaper->escapeHtml($lang['No'])}';
                var PASTDUE_str = '{$escaper->escapeHtml($lang['PASTDUE'])}';
                $('#high-risk-datatable thead tr').clone(true).appendTo( '#high-risk-datatable thead' );
                $('#high-risk-datatable thead tr:eq(1) th').each( function (i) {
                    var title = $(this).text();
                    var data_name = $(this).attr('data-name');
                    if(data_name == 'mitigation_planned') {
                        $(this).html( '<select name=\"mitigation_planned\" class=\"form-control\"><option value=\"\">--</option><option value=\"' + yes_str+ '\">' + yes_str + '</option><option value=\"' + no_str + '\">' + no_str + '</option></select>');
                    } else if(data_name == 'management_review') {
                        $(this).html( '<select name=\"management_review\" class=\"form-control\"><option value=\"\">--</option><option value=\"'+yes_str+'\">' + yes_str + '</option><option value=\"'+no_str+'\">' + no_str + '</option><option value=\"' + PASTDUE_str + '\">' + PASTDUE_str + '</option></select>');
                    } else {
                        $(this).html(''); // To clear the title out of the header cell
                        $('<input type=\"text\" class=\"form-control\">').attr('name', title).attr('placeholder', title).appendTo($(this));
                    }
            
                    $( 'input, select', this ).on( 'keyup change', function () {
                        if ( datatableInstance.column(i).search() !== this.value ) {
                            datatableInstance.column(i).search( this.value ).draw();
                        }
                    } );
                } );
                var datatableInstance = $('#high-risk-datatable').DataTable({
                    bSort: true,
                    orderCellsTop: true,
                    columns: [
                        { name: 'id' },
                        { name: 'risk_status' },
                        { name: 'subject' },
                        { name: 'score' },
                        { name: 'current_risk' },
                        { name: 'residual_risk_new' },
                        { name: 'submission_date' },
                        { name: 'mitigation_planned' },
                        { name: 'management_review' }
                    ],
                    createdRow: function(row, data, index){
                        var background = $('.background-class', $(row)).data('background');
                        $(row).find('td').addClass(background)
                    },
                    order: [[3, 'DESC']],
                    ajax: {
                        url: BASE_URL + '/api/reports/high_risk?score_used={$score_used}{$owner_filter_query}',
                        type: 'POST',
                        error: function(xhr,status,error){
                            retryCSRF(xhr, this);
                        }
                    },
                    columnDefs : [
                        {
                            'targets' : [2,3,4],
                            'className' : 'risk-cell',
                        }
                    ]
                });
            });
        </script>
    ";
}

/************************************
 * FUNCTION: GET MEDIUM RISK REPORT TABLE *
 ************************************/
function get_medium_risk_report_table($owner_filter = false)
{
    global $lang;
    global $escaper;
    global $score_used;

    $owner_filter_query = $owner_filter ? '&owner_filter=me' : '';

    echo "
        <table id='medium-risk-datatable' width='100%' class='risk-datatable table table-bordered table-striped table-condensed'>
            <thead>
                <tr>
                    <th data-name='id' align='left' width='50px' valign='top'>{$escaper->escapeHtml($lang['ID'])}</th>
                    <th data-name='risk_status' align='left' width='150px' valign='top'>{$escaper->escapeHtml($lang['Status'])}</th>
                    <th data-name='subject' align='left' width='300px' valign='top'>{$escaper->escapeHtml($lang['Subject'])}</th>
                    <th data-name='score' align='center' width='65px' valign='top'>" . 
    ($score_used === 'current' ? $escaper->escapeHtml($lang['CurrentRisk']) : 
     ($score_used === 'target' ? 'Target Risk' : $escaper->escapeHtml($lang['InherentRisk']))) . "</th>
                    <th data-name='current_risk' align='center' width='65px' valign='top'>{$escaper->escapeHtml($lang['CurrentRisk'])}</th>
                    <th data-name='residual_risk_new' align='center' width='65px' valign='top'>{$escaper->escapeHtml($lang['TargetRisk'])}</th>
                    <th data-name='submission_date' align='center' width='100px' valign='top'>{$escaper->escapeHtml($lang['Submitted'])}</th>
                    <th data-name='mitigation_planned' align='center' width='150px' valign='top'>{$escaper->escapeHtml($lang['MitigationPlanned'])}</th>
                    <th data-name='management_review' align='center' width='150px' valign='top'>{$escaper->escapeHtml($lang['ManagementReview'])}</th>
                </tr>
            </thead>
            <tbody>
            </tbody>
        </table>
        <script>
            $(function() {
                var yes_str = '{$escaper->escapeHtml($lang['Yes'])}';
                var no_str = '{$escaper->escapeHtml($lang['No'])}';
                var PASTDUE_str = '{$escaper->escapeHtml($lang['PASTDUE'])}';
                $('#medium-risk-datatable thead tr').clone(true).appendTo( '#medium-risk-datatable thead' );
                $('#medium-risk-datatable thead tr:eq(1) th').each( function (i) {
                    var title = $(this).text();
                    var data_name = $(this).attr('data-name');
                    if(data_name == 'mitigation_planned') {
                        $(this).html( '<select name=\"mitigation_planned\" class=\"form-control\"><option value=\"\">--</option><option value=\"' + yes_str+ '\">' + yes_str + '</option><option value=\"' + no_str + '\">' + no_str + '</option></select>');
                    } else if(data_name == 'management_review') {
                        $(this).html( '<select name=\"management_review\" class=\"form-control\"><option value=\"\">--</option><option value=\"'+yes_str+'\">' + yes_str + '</option><option value=\"'+no_str+'\">' + no_str + '</option><option value=\"' + PASTDUE_str + '\">' + PASTDUE_str + '</option></select>');
                    } else {
                        $(this).html(''); // To clear the title out of the header cell
                        $('<input type=\"text\" class=\"form-control\">').attr('name', title).attr('placeholder', title).appendTo($(this));
                    }
            
                    $( 'input, select', this ).on( 'keyup change', function () {
                        if ( datatableInstance.column(i).search() !== this.value ) {
                            datatableInstance.column(i).search( this.value ).draw();
                        }
                    } );
                } );
                var datatableInstance = $('#medium-risk-datatable').DataTable({
                    bSort: true,
                    orderCellsTop: true,
                    columns: [
                        { name: 'id' },
                        { name: 'risk_status' },
                        { name: 'subject' },
                        { name: 'score' },
                        { name: 'current_risk' },
                        { name: 'residual_risk_new' },
                        { name: 'submission_date' },
                        { name: 'mitigation_planned' },
                        { name: 'management_review' }
                    ],
                    createdRow: function(row, data, index){
                        var background = $('.background-class', $(row)).data('background');
                        $(row).find('td').addClass(background)
                    },
                    order: [[3, 'DESC']],
                    ajax: {
                        url: BASE_URL + '/api/reports/medium_risk?score_used={$score_used}{$owner_filter_query}',
                        type: 'POST',
                        error: function(xhr,status,error){
                            retryCSRF(xhr, this);
                        }
                    },
                    columnDefs : [
                        {
                            'targets' : [2,3,4],
                            'className' : 'risk-cell',
                        }
                    ]
                });
            });
        </script>
    ";
}

/************************************
 * FUNCTION: GET MY OPEN TABLE *
 ************************************/
function get_recent_commented_table() {

    global $lang;
    global $escaper;

    echo "
        <table id='risk-datatable' width='100%' class='risk-datatable table table-bordered table-striped table-condensed'>
            <thead>
                <tr>
                    <th data-name='id' align='left' width='50px' valign='top'>{$escaper->escapeHtml($lang['ID'])}</th>
                    <th data-name='risk_status' align='left' width='150px' valign='top'>{$escaper->escapeHtml($lang['Status'])}</th>
                    <th data-name='subject' align='left' width='300px' valign='top'>{$escaper->escapeHtml($lang['Subject'])}</th>
                    <th data-name='score' align='center' width='80px' valign='top'>{$escaper->escapeHtml($lang['InherentRisk'])}</th>
                    <th data-name='residual_risk' align='center' width='80px' valign='top'>{$escaper->escapeHtml($lang['ResidualRisk'])}</th>
                    <th data-name='comment_date' align='center' width='150px' valign='top'>{$escaper->escapeHtml($lang['CommentDate'])}</th>
                    <th data-name='comment' align='center' width='150px' valign='top'>{$escaper->escapeHtml($lang['Comment'])}</th>
                </tr>
            </thead>
            <tbody>
            </tbody>
        </table>

        <script>
            $(document).ready(function(){
                $('#risk-datatable thead tr').clone(true).appendTo( '#risk-datatable thead');
                $('#risk-datatable thead tr:eq(1) th').each( function (i) {
                    var title = $(this).text();
                    var data_name = $(this).attr('data-name');
                    if(data_name == 'mitigation_planned') {
                        $(this).html( `<select name='mitigation_planned' class='form-control'><option value=''>--</option><option value='yes'>Yes</option><option value='no'>No</option></select>` );
                    } else if(data_name == 'management_review') {
                        $(this).html( `<select name='management_review' class='form-control'><option value=''>--</option><option value='yes'>Yes</option><option value='no'>No</option></select>`);
                    } else {
                        $(this).html(''); // To clear the title out of the header cell
                        $(`<input type='text' class='form-control'>`).attr('name', title).attr('placeholder', title).appendTo($(this));
                    }
            
                    $( 'input, select', this ).on( 'keyup change', function () {
                        if ( riskTable.column(i).search() !== this.value ) {
                            riskTable.column(i).search( this.value ).draw();
                        }
                    });
                });
                var riskTable = $('#risk-datatable').DataTable( {
                    bSort: true,
                    orderCellsTop: true,
                    ajax: {
                        url: BASE_URL + '/api/reports/recent_commented_risk',
                        type: 'POST',
                        error: function(xhr,status,error){
                            retryCSRF(xhr, this);
                        }
                    },
                    order: [[5, 'desc']],
                    columnDefs : [
                        {
                            'targets' : [3,4],
                            'className' : 'risk-cell',
                        }
                    ]
                });
            });
        </script>
    ";
    
}

/************************************
 * FUNCTION: RISKS AND ASSETS TABLE *
 ************************************/
function risks_and_assets_table($report, $sort_by, $asset_tags_in_array, $projects_in_array) {

    global $lang;
    global $escaper;

    // If team separation is enabled
    if (team_separation_extra()) {

        // Include the team separation extra
        require_once(realpath(__DIR__ . '/../extras/separation/index.php'));

        // Just setting it true so we can later remove the risks
        // the user doesn't have permission to.
        // It's because all grouping type has different logic where its risk id is stored
        $separation = true;

    } else {
        $separation = false;
    }

    $risk_levels = get_risk_levels();

    $rows = get_risks_and_assets_rows($report, $sort_by, $asset_tags_in_array, $projects_in_array);

    // If risks by asset
    if ($report == 0) {
        foreach ($rows as $gr_id => $group) {

            if ($separation) {
                $tmp = [];
                
                foreach ($group as $key => $item) {
                    if (extra_grant_access($_SESSION['uid'], (int)risk_get_display_id((int) $item['risk_id']))) {
                        $tmp[] = $item;
                    }
                }

                if (empty($tmp)) {
                    continue;
                }

                $group = $tmp;
            }
            
            $total_calculated_risk = 0;
            $total_current_risk = 0;
            $total_target_risk = 0;
            $array_current_risk = [];
            $array_target_risk = [];

            $risk_html = "";
            foreach ($group as $row) {

                // Get the variables for the row
                $risk_id = (int)$row['risk_id'];
                $risk_location = (isset($row['risk_location']) ? $row['risk_location'] : "N/A");
                $risk_teams = (isset($row['risk_teams']) ? $row['risk_teams'] : "N/A");
                $status = $row['status'];
                $subject = try_decrypt($row['subject']);
                $scoring = resolve_risk_datatable_scoring_row($row);
                $calculated_risk = round((float) $scoring['inherent'], 2);
                $current_risk = round((float) $scoring['current'], 2);
                $target_risk = round((float) $scoring['target'], 2);
                $scoring_row = $scoring['row'];
                $color1 = get_risk_color_from_levels_for_scoring($scoring_row, $risk_levels, 'inherent', $calculated_risk);
                $color2 = get_risk_color_from_levels_for_scoring($scoring_row, $risk_levels, 'current', $current_risk);
                $color3 = get_risk_color_from_levels_for_scoring($scoring_row, $risk_levels, 'residual', $target_risk);
                $dayssince = $row['days_open'];
                $mitigation_percent = $calculated_risk > 0
                    ? round((1 - $current_risk / (float) $calculated_risk) * 100, 0)
                    : 0;

                // Get the variables for total
                $total_calculated_risk += $calculated_risk;
                $total_current_risk += $current_risk;
                $total_target_risk += $target_risk;
                $array_current_risk[] = $current_risk;
                $array_target_risk[] = $target_risk;

                // Display the individual asset/asset group information
                $risk_html .= "
                    <tr>
                        <td style='width: 100px; min-width: 100px;' align='left'>
                            " . render_risk_link(convert_id($risk_id), $row, '', 'open-in-new-tab', true, false) . "
                        </td>
                        <td align='left' width='150px'>" . $escaper->escapeHtml($status) . "</td>
                        <td align='left' width='300px'>" . $escaper->escapeHtml($subject) . "</td>
                        <td align='left' width='200px'>" . $escaper->escapeHtml($risk_location) . "</td>
                        <td align='left' width='200px'>" . $escaper->escapeHtml($risk_teams) . "</td>
                        <td align='center' class='risk-cell' bgcolor='" . $escaper->escapeHtml($color1) . "' width='100px'>
                            <div class='risk-cell-holder'>" . 
                                $escaper->escapeHtml($calculated_risk) . "<span class='risk-color' style='background-color:" . $escaper->escapeHtml($color1) . "'></span>
                            </div>
                        </td>
                        <td align='center' class='risk-cell' bgcolor='" . $escaper->escapeHtml($color2) . "' width='100px'>
                            <div class='risk-cell-holder'>" . 
                                $escaper->escapeHtml($current_risk) . "<span class='risk-color' style='background-color:" . $escaper->escapeHtml($color2) . "'></span>
                            </div>
                        </td>
                        <td align='center' class='risk-cell' bgcolor='" . $escaper->escapeHtml($color3) . "' width='100px'>
                            <div class='risk-cell-holder'>" . 
                                $escaper->escapeHtml($target_risk) . "<span class='risk-color' style='background-color:" . $escaper->escapeHtml($color3) . "'></span>
                            </div>
                        </td>
                        <td align='center' width='100px'>" . $escaper->escapeHtml($mitigation_percent) . " %</td>
                        <td align='center' width='100px'>" . $escaper->escapeHtml($dayssince) . "</td>
                    </tr>
                ";
            }

            $average_calculated_risk = round($total_calculated_risk / count($group),2);
            $average_current_risk = round($total_current_risk / count($group),2);
            $average_target_risk = round($total_target_risk / count($group),2);
            $highest_current_risk_label = $escaper->escapeHtml($lang['HighestCurrentRisk'] ?? 'Highest Current Risk');
            $average_current_risk_label = $escaper->escapeHtml($lang['AverageCurrentRisk'] ?? 'Average Current Risk');
            $highest_target_risk_label = $escaper->escapeHtml($lang['HighestTargetRisk'] ?? 'Highest Target Risk');
            $average_target_risk_label = $escaper->escapeHtml($lang['AverageTargetRisk'] ?? 'Average Target Risk');

            preg_match('/^([\d]+)_(group|asset)$/', $gr_id, $matches);
            list(, $id, $type) = $matches;

            $name = $type == 'asset' ? try_decrypt($group[0]['name']) : $group[0]['name'];
            $calculated_risk = $group[0]['calculated_risk'];
            $color = get_risk_color_from_levels_for_scoring($group[0], $risk_levels, 'inherent', $calculated_risk);
            $tags = $group[0]['tags'];
            
            // Display the table header
            echo "
                <table class='table table-bordered table-condensed sortable mb-2'>
                    <thead>
                        <tr>
            ";
            if ($type == 'asset') {
                $asset_value = $group[0]['asset_value'];
                $asset_location = isset($group[0]['asset_location']) ? $group[0]['asset_location'] : "N/A";
                $asset_teams = isset($group[0]['asset_teams']) ? $group[0]['asset_teams'] : "N/A";
                echo "
                            <th style='background-color: " . $escaper->escapeHtml($color) . "' colspan='10'>
                                <center>
                                    " . $escaper->escapeHtml($lang['AssetName']) . ":&nbsp;&nbsp;" . $escaper->escapeHtml($name) . "<br />
                                    " . $escaper->escapeHtml($lang['AssetTags']) . ":&nbsp;&nbsp;" . $escaper->escapeHtml($tags) . "<br />
                                    " . $escaper->escapeHtml($lang['AssetValue']) . ":&nbsp;&nbsp;" . $escaper->escapeHtml(get_asset_value_by_id($asset_value)) . "<br />
                                    " . $escaper->escapeHtml($lang['HighestInherentRisk']) . ":&nbsp;&nbsp;" . $escaper->escapeHtml($calculated_risk) ."<br />
                                    " . $escaper->escapeHtml($lang['AverageInherentRisk']) . ":&nbsp;&nbsp;" . $escaper->escapeHtml($average_calculated_risk) ."<br />
                                    {$highest_current_risk_label}:&nbsp;&nbsp;" . $escaper->escapeHtml(max($array_current_risk)) ."<br />
                                    {$average_current_risk_label}:&nbsp;&nbsp;" . $escaper->escapeHtml($average_current_risk) ."<br />
                                    {$highest_target_risk_label}:&nbsp;&nbsp;" . $escaper->escapeHtml(max($array_target_risk)) ."<br />
                                    {$average_target_risk_label}:&nbsp;&nbsp;" . $escaper->escapeHtml($average_target_risk) ."<br />
                                    " . $escaper->escapeHtml($lang['AssetSiteLocation']) . ":&nbsp;&nbsp;" . $escaper->escapeHtml($asset_location) . "<br />
                                    " . $escaper->escapeHtml($lang['AssetTeams']) . ":&nbsp;&nbsp;" . $escaper->escapeHtml($asset_teams) . "<br />
                                </center>
                            </th>
                ";
            } else {
                $max_value = $group[0]['max_value'];
                echo "
                            <th style='background-color: " .$escaper->escapeHtml($color). "' colspan='10'>
                                <center>
                                    " . $escaper->escapeHtml($lang['AssetGroupName']) . ":&nbsp;&nbsp;" . $escaper->escapeHtml($name) . "<br />
                                    " . $escaper->escapeHtml($lang['AssetTags']) . ":&nbsp;&nbsp;" . $escaper->escapeHtml($tags) . "<br />
                                    " . $escaper->escapeHtml($lang['GroupMaximumQuantitativeLoss']) . ":&nbsp;&nbsp;$" . $escaper->escapeHtml(number_format($max_value)) . "<br />
                                    " . $escaper->escapeHtml($lang['HighestInherentRisk']) . ":&nbsp;&nbsp;" . $escaper->escapeHtml($calculated_risk) ."<br />
                                    " . $escaper->escapeHtml($lang['AverageInherentRisk']) . ":&nbsp;&nbsp;" . $escaper->escapeHtml($average_calculated_risk) ."<br />
                                    {$highest_current_risk_label}:&nbsp;&nbsp;" . $escaper->escapeHtml(max($array_current_risk)) ."<br />
                                    {$average_current_risk_label}:&nbsp;&nbsp;" . $escaper->escapeHtml($average_current_risk) ."<br />
                                    {$highest_target_risk_label}:&nbsp;&nbsp;" . $escaper->escapeHtml(max($array_target_risk)) ."<br />
                                    {$average_target_risk_label}:&nbsp;&nbsp;" . $escaper->escapeHtml($average_target_risk) ."<br />
                                </center>
                            </th>
                ";
            }
            echo "
                        </tr>
                        <tr>
                            <th style='width: 100px; min-width: 100px;' align='left'>" . $escaper->escapeHtml($lang['ID']) . "</th>
                            <th align='left' width='150px'>" . $escaper->escapeHtml($lang['Status']) . "</th>
                            <th align='left' width='300px'>" . $escaper->escapeHtml($lang['Subject']) . "</th>
                            <th align='left' width='50px'>" . $escaper->escapeHtml($lang['SiteLocation']) . "</th>
                            <th align='left' width='50px'>" . $escaper->escapeHtml($lang['Teams']) . "</th>
                            <th align='left' width='100px'>" . $escaper->escapeHtml($lang['InherentRisk']) . "</th>
                            <th align='left' width='100px'>" . $escaper->escapeHtml($lang['CurrentRisk']) . "</th>
                            <th align='left' width='100px'>" . $escaper->escapeHtml($lang['TargetRisk']) . "</th>
                            <th align='left' width='100px'>" . $escaper->escapeHtml($lang['MitigationPercent']) . "</th>
                            <th align='left' width='100px'>" . $escaper->escapeHtml($lang['DaysOpen']) . "</th>
                        </tr>
                    </thead>
                    <tbody>" . 
                        $risk_html . "
                    </tbody>
                </table>
            ";
        }
        
    // If assets by risk
    } elseif ($report == 1) {
        foreach ($rows as $risk_id => $group) {

            $status = $group[0]['status'];
            $subject = try_decrypt($group[0]['subject']);
            $calculated_risk = $group[0]['calculated_risk'];

            // Get the risk's asset valuation
            $asset_valuation = asset_valuation_for_risk_id($risk_id);

            // Get the risk color
            $color = get_risk_color_from_levels_for_scoring($group[0], $risk_levels, 'inherent', $calculated_risk);
            $level_name = get_risk_level_name_from_levels_for_scoring($group[0], $risk_levels, 'inherent');

            // Display the table header
            echo "
                <table class='table table-bordered table-condensed sortable mb-2'>
                    <thead>
                        <tr>
                            <th style='background-color:" . $escaper->escapeHtml($color) . "' bgcolor='" . $escaper->escapeHtml($color) . "' colspan='7'>
                                <center>
                                    <font color='#000000'>
                                        " . $escaper->escapeHtml($lang['RiskId']) . ":&nbsp;&nbsp;" . render_risk_link(convert_id($risk_id), $group[0], '', 'open-in-new-tab', true, false) . "
                                        <br />" . $escaper->escapeHtml($lang['Subject']) . ":&nbsp;&nbsp;" . $escaper->escapeHtml($subject) . "
                                        <br />" . $escaper->escapeHtml($lang['InherentRisk']) . ":&nbsp;&nbsp;" . $escaper->escapeHtml($calculated_risk) . "&nbsp;&nbsp;(" . $escaper->escapeHtml($level_name) . ")
                                    </font>
                                </center>
                            </th>
                        </tr>
                        <tr>
                            <th align='left' width='30%'>" . $escaper->escapeHtml($lang['AssetName']) . "</th>
                            <th align='left' width='10%'>" . $escaper->escapeHtml($lang['IPAddress']) . "</th>
                            <th align='left' width='12%'>" . $escaper->escapeHtml($lang['SiteLocation']) . "</th>
                            <th align='left' width='12%'>" . $escaper->escapeHtml($lang['Teams']) . "</th>
                            <th align='left' width='12%'>" . $escaper->escapeHtml($lang['AssetTags']) . "</th>
                            <th align='left' width='12%'>" . $escaper->escapeHtml($lang['AssetGroups']) . "</th>
                            <th align='left' width='12%'>" . $escaper->escapeHtml($lang['AssetValuation']) . "</th>
                        </tr>
                    </thead>
                    <tbody>
            ";

            foreach ($group as $row) {
                // Get the variables for the row
                $asset_id = (int)$row['asset_id'];
                $asset_ip = (isset($row['asset_ip']) ? try_decrypt($row['asset_ip']) : "N/A");
                $asset_ip = ($asset_ip != "" ? $asset_ip : "N/A");
                $asset_name = (isset($row['asset_name']) ? try_decrypt($row['asset_name']) : "N/A");
                $asset_value = $row['asset_value'];
                $asset_location = isset($row['asset_location']) ? $row['asset_location'] : "N/A";
                $asset_teams = isset($row['asset_teams']) ? $row['asset_teams'] : "N/A";
                $tags = isset($row['tags']) ? $row['tags'] : "N/A";
                $asset_groups = isset($row['asset_groups']) ? $row['asset_groups'] : "N/A";

                // Display the individual asset information
                echo "
                        <tr>
                            <td align='left'>" . $escaper->escapeHtml($asset_name) . "</td>
                            <td align='left'>" . $escaper->escapeHtml($asset_ip) . "</td>
                            <td align='left'>" . $escaper->escapeHtml($asset_location) . "</td>
                            <td align='left'>" . $escaper->escapeHtml($asset_teams) . "</td>
                            <td align='left'>" . $escaper->escapeHtml($tags) . "</td>
                            <td align='left'>" . $escaper->escapeHtml($asset_groups) . "</td>
                            <td align='left'>" . $escaper->escapeHtml(get_asset_value_by_id($asset_value)) . "</td>
                        </tr>
                ";
            }

            echo "
                        <tr>
                            <td style='background-color:" . $escaper->escapeHtml($color) . "' bgcolor='" . $escaper->escapeHtml($color) . "' colspan='7'></td>
                        </tr>
                        <tr>
                            <td style='background-color: lightgrey' align='left' width='50px' colspan='6'><b>" . $escaper->escapeHtml($lang['MaximumQuantitativeLoss']) . "</b></td>
                            <td style='background-color: lightgrey' align='left' width='50px'><b>$" . $escaper->escapeHtml(number_format($asset_valuation)) . "</b></td>
                        </tr>
                    </tbody>
                </table>
            ";
        }
    }
}
/************************************************
 * FUNCTION: RETURN RISKS AND ASSETS REPORT SQL *
 ************************************************/
function get_risks_and_assets_rows($report, $sort_by, $asset_tags_in_array, $projects_in_array)
{
    global $lang;
    if($asset_tags_in_array == "all") {
        $tags = get_options_from_table("asset_tags");
        $asset_tags_in_array = array_map(function($tag){ return $tag["value"];}, $tags);
        $asset_tags_in_array[] = "-1";
    }
    $asset_tags = implode(",", $asset_tags_in_array);

    $projects = implode(",", $projects_in_array);

    // If team separation is enabled
    if (team_separation_extra())
    {
        // Include the team separation extra
        require_once(realpath(__DIR__ . '/../extras/separation/index.php'));

        // Just setting it true so we can later remove the risks
        // the user doesn't have permission to.
        // It's because all grouping type has different logic where its risk id is stored
        $separation = true;
    } else {
        $separation = false;
    }
    // Query the database
    $db = db_open();

    if($report == 0){
        $where_in_string = "WHERE 1";
        $bind_params = [];
        if($asset_tags){
            $wheres = [];
            $wheres[] = " FIND_IN_SET(tg.id, :asset_tags) ";
            $bind_params[":asset_tags"] = $asset_tags;
            if(in_array(-1, $asset_tags_in_array)){
                $wheres[] = " tg.id IS NULL ";
            }
            $where_in_string .= " AND (" . implode(" OR", $wheres) . " ) ";
        }
        if($projects){
            $wheres = [];
            $wheres[] = " FIND_IN_SET(u.project_id, :projects) ";
            $bind_params[":projects"] = $projects;
            if(in_array(-1, $projects_in_array)){
                $wheres[] = " p.value IS NULL ";
            }
            $where_in_string .= " AND (" . implode(" OR", $wheres) . " ) ";
        }
        $sql = "
            SELECT
                CONCAT(u.id, '_', u._type) AS gr_id,
                GROUP_CONCAT(DISTINCT `t`.`name` SEPARATOR ', ') AS asset_teams,
                `loc`.`name` AS asset_location,
                rsk_loc.name AS risk_location,
                GROUP_CONCAT(DISTINCT rsk_team.name SEPARATOR ', ') AS risk_teams,
                GROUP_CONCAT(DISTINCT tg.tag ORDER BY tg.tag ASC SEPARATOR ',') as tags,
                p.name AS project, 
                p.status AS project_status_value,
                CASE p.status
                    WHEN 1 THEN '".$lang['ActiveProjects']."'
                    WHEN 2 THEN '".$lang['OnHoldProjects']."'
                    WHEN 3 THEN '".$lang['CompletedProjects']."'
                    WHEN 4 THEN '".$lang['CanceledProjects']."'
                END project_status,
                u.*
            FROM (
                SELECT
                    a.id AS id,
                    r.id AS risk_id,
                    a.id AS asset_id,
                    a.name AS name,
                    a.name AS asset_name,
                    a.value AS asset_value,
                    av.max_value AS max_value,
                    a.location AS asst_location,
                    a.teams AS asst_teams,
                    r.status,
                    r.subject,
                    r.submission_date,
                    r.project_id,
                    rs.calculated_risk,
                    rs.current_risk,
                    rs.target_risk AS residual_risk_new,
                    rs.scoring_method,
                    rs.CLASSIC_likelihood,
                    rs.CLASSIC_impact,
                    rs.current_likelihood,
                    rs.current_impact,
                    rs.target_likelihood,
                    rs.target_impact,
                    rr.next_review,
                    DATEDIFF(IF(r.status != 'Closed', NOW(), o.closure_date) , r.submission_date) days_open,
                    'asset' AS _type
                FROM
                    risks_to_assets rta
                    LEFT JOIN assets a ON rta.asset_id = a.id
                    INNER JOIN `asset_values` av ON `a`.`value` = `av`.`id`
                    LEFT JOIN risks r ON rta.risk_id = r.id
                    LEFT JOIN closures o ON r.close_id = o.id
                    LEFT JOIN risk_scoring rs ON r.id = rs.id
                    LEFT JOIN mgmt_reviews rr ON r.mgmt_review = rr.id
                WHERE
                    status != 'Closed'
                UNION ALL
                SELECT
                    ag.id AS id,
                    r.id AS risk_id,
                    a.id AS asset_id,
                    ag.name AS name,
                    a.name AS asset_name,
                    null AS asset_value,
                    SUM(`av`.`max_value`) as max_value,
                    null AS asst_location,
                    null AS asst_teams,
                    r.status,
                    r.subject,
                    r.submission_date,
                    r.project_id,
                    rs.calculated_risk,
                    rs.current_risk,
                    rs.target_risk AS residual_risk_new,
                    rs.scoring_method,
                    rs.CLASSIC_likelihood,
                    rs.CLASSIC_impact,
                    rs.current_likelihood,
                    rs.current_impact,
                    rs.target_likelihood,
                    rs.target_impact,
                    rr.next_review,
                    DATEDIFF(IF(r.status != 'Closed', NOW(), o.closure_date) , r.submission_date) days_open,
                    'group' AS _type
                FROM
                    risks_to_asset_groups rtag
                    LEFT JOIN asset_groups ag ON ag.id = rtag.asset_group_id
                    LEFT JOIN risks r ON rtag.risk_id = r.id
                    LEFT JOIN closures o ON r.close_id = o.id
                    LEFT JOIN risk_scoring rs ON r.id = rs.id
                    LEFT JOIN mgmt_reviews rr ON r.mgmt_review = rr.id
                    LEFT JOIN `assets_asset_groups` aag on aag.asset_group_id = ag.id
                    INNER JOIN `assets` a ON `aag`.`asset_id` = `a`.`id`
                    INNER JOIN `asset_values` av ON `a`.`value` = `av`.`id`
                WHERE
                    status != 'Closed'
                GROUP BY
                    name, risk_id
            ) u
                LEFT JOIN `location` loc ON `loc`.`value` = `u`.`asst_location`
                LEFT JOIN `team` t ON FIND_IN_SET(`t`.`value`, `u`.`asst_teams`)
                LEFT JOIN risk_to_location rtl on u.risk_id = rtl.risk_id
                LEFT JOIN location rsk_loc on rtl.location_id = rsk_loc.value
                LEFT JOIN risk_to_team rtt on u.risk_id = rtt.risk_id
                LEFT JOIN team rsk_team on rtt.team_id = rsk_team.value
                LEFT JOIN tags_taggees tt ON tt.taggee_id = u.asset_id AND tt.type = 'asset'
                LEFT JOIN tags tg on tg.id = tt.tag_id
                LEFT JOIN projects p FORCE INDEX(PRIMARY) ON u.project_id = p.value
        {$where_in_string}
            GROUP BY
                gr_id, u.risk_id
            ORDER BY
                u.max_value DESC,
                u.name,
                u.calculated_risk DESC,
                u.risk_id;
        ";

        $stmt = $db->prepare($sql);
        $stmt->execute($bind_params);

        // Store the results in the rows array
        $rows = $stmt->fetchAll(PDO::FETCH_GROUP);

        if($sort_by == 0){
            uasort($rows, function($a, $b) {
                 return strcmp(try_decrypt($a[0]['asset_name']), try_decrypt($b[0]['asset_name']));
            });
        } else {
            uasort($rows, function($a, $b) {
                 return ($a[0]['calculated_risk'] > $b[0]['calculated_risk'])?-1:1;
            });
        }
    } else {
        $where_in_string = $separation ? get_user_teams_query("rsk", true) : " WHERE 1 ";

        $bind_params = [];
        if($asset_tags){
            $wheres = [];
            $wheres[] = " FIND_IN_SET(tg.id, :asset_tags) ";
            $bind_params[":asset_tags"] = $asset_tags;
            if(in_array(-1, $asset_tags_in_array)){
                $wheres[] = " tg.id IS NULL ";
            }
            $where_in_string .= " AND (" . implode(" OR", $wheres) . " ) ";
        }
        if($projects){
            $wheres = [];
            $wheres[] = " FIND_IN_SET(u.project_id, :projects) ";
            $bind_params[":projects"] = $projects;
            if(in_array(-1, $projects_in_array)){
                $wheres[] = " p.value IS NULL ";
            }
            $where_in_string .= " AND (" . implode(" OR", $wheres) . " ) ";
        }

        $sql = "
            SELECT
                `u`.`risk_id`,
                `u`.`asset_id`,
                `u`.`asset_ip`,
                `u`.`asset_name`,
                `u`.`asset_value`,
                `loc`.`name` as asset_location,
                `u`.`status`,
                `u`.`subject`,
                `u`.`calculated_risk`,
                `u`.`calculated_risk`,
                p.name AS project, 
                p.status AS project_status_value,
                CASE p.status
                    WHEN 1 THEN '".$lang['ActiveProjects']."'
                    WHEN 2 THEN '".$lang['OnHoldProjects']."'
                    WHEN 3 THEN '".$lang['CompletedProjects']."'
                    WHEN 4 THEN '".$lang['CanceledProjects']."'
                END project_status,
                GROUP_CONCAT(DISTINCT `t`.`name` SEPARATOR ', ') AS asset_teams,
                GROUP_CONCAT(DISTINCT `ag`.`name` SEPARATOR ', ') AS asset_groups,
                GROUP_CONCAT(DISTINCT tg.tag ORDER BY tg.tag ASC SEPARATOR ',') as tags
            from (
                SELECT
                    `r`.`id` as risk_id,
                    `asst`.`id` AS asset_id,
                    `asst`.`ip` AS asset_ip,
                    `asst`.`name` AS asset_name,
                    `asst`.`value` AS asset_value,
                    `asst`.`location` AS asst_location,
                    `asst`.`teams` AS asst_teams,
                    `r`.`status`,
                    `r`.`subject`,
                    `r`.`project_id`,
                    `rs`.`calculated_risk`
                FROM
                    `risks_to_assets` rta
                    INNER JOIN `assets` asst ON `rta`.`asset_id` = `asst`.`id`
                    INNER JOIN `risks` r ON `rta`.`risk_id` = `r`.`id`
                    INNER JOIN `risk_scoring` rs ON `r`.`id` = `rs`.`id`
                WHERE
                    `r`.`status` != 'Closed'
                UNION ALL
                SELECT
                    `r`.`id` as risk_id,
                    `asst`.`id` AS asset_id,
                    `asst`.`ip` AS asset_ip,
                    `asst`.`name` AS asset_name,
                    `asst`.`value` AS asset_value,
                    `asst`.`location` AS asst_location,
                    `asst`.`teams` AS asst_teams,
                    `r`.`status`,
                    `r`.`subject`,
                    `r`.`project_id`,
                    `rs`.`calculated_risk`
                FROM
                    `risks_to_asset_groups` rtag
                    INNER JOIN `assets_asset_groups` aag ON `aag`.`asset_group_id` = `rtag`.`asset_group_id`
                    LEFT JOIN `assets` asst ON `aag`.`asset_id` = `asst`.`id`
                    LEFT JOIN `risks` r ON `rtag`.`risk_id` = `r`.`id`
                    LEFT JOIN `risk_scoring` rs ON `r`.`id` = `rs`.`id`
                WHERE
                    `r`.`status` != 'Closed'
                ) u
                INNER JOIN `risks` rsk ON `rsk`.`id` = `u`.`risk_id`
                LEFT JOIN `location` loc ON `loc`.`value` = `u`.`asst_location`
                LEFT JOIN `team` t ON FIND_IN_SET(`t`.`value`, `u`.`asst_teams`)
                LEFT JOIN `risk_to_team` rtt ON u.risk_id = `rtt`.`risk_id`
                LEFT JOIN `risk_to_additional_stakeholder` rtas ON u.risk_id = `rtas`.`risk_id`
                LEFT JOIN `assets_asset_groups` aag ON `aag`.`asset_id` = `u`.`asset_id`
                LEFT JOIN `asset_groups` ag ON `ag`.`id` = `aag`.`asset_group_id`
                LEFT JOIN `tags_taggees` tt ON tt.taggee_id = `u`.`asset_id` AND tt.type = 'asset'
                LEFT JOIN `tags` tg on tg.id = tt.tag_id
                LEFT JOIN projects p FORCE INDEX(PRIMARY) ON u.project_id = p.value
            {$where_in_string}
            GROUP BY
                `u`.`risk_id`, `u`.`asset_id`
            ORDER BY
                `u`.`calculated_risk` DESC,
                `u`.`risk_id`,
                `u`.`asset_value` DESC,
                `u`.`asset_id`;
        ";

        $stmt = $db->prepare($sql);
        $stmt->execute($bind_params);

        // Store the results in the rows array
        $rows = $stmt->fetchAll(PDO::FETCH_GROUP);
    }

    // Close the database
    db_close($db);
    return $rows;
}
/************************************
 * FUNCTION: RISKS AND ISSUES TABLE *
 ************************************/
function risks_and_issues_table($risk_tags, $start_date, $end_date) {

    global $lang;
    global $escaper;

    echo "
        <div>
            <div class='d-flex align-items-center mb-3'>
                <label class='mb-0' style='width: 100px;'>{$escaper->escapeHtml($lang['Trend'])} :</label>
                <span>{$escaper->escapeHtml($lang['Increasing'])}</span><span class='m-r-20 m-l-10'>&#8593;</span>
                <span>{$escaper->escapeHtml($lang['Decreasing'])}</span><span class='m-r-20 m-l-10'>&#8595;</span>
                <span>{$escaper->escapeHtml($lang['NoChange'])}</span><span class='m-r-20 m-l-10'>&#8596;</span>
            </div>
            <div class='d-flex align-items-center mb-3'>
                <label class='mb-0' style='width: 100px;'>{$escaper->escapeHtml($lang['Status'])} :</label>
    ";

    $risk_levels = get_risk_levels();

    foreach (array_reverse($risk_levels) as $level) {
        $level_color = getRiskColor((string) ($level['name'] ?? ''));
        echo "
                <span class='risk-color1' style='width:20px; height: 20px; position: relative; display:block; float:left; border: 1px solid; background-color:{$escaper->escapeHtml($level_color)}'></span>
                <span class='m-r-20 m-l-10'>({$escaper->escapeHtml($level['display_name'])})</span>
        ";
    }
    echo "
                <span class='risk-color1' style='width:20px; height: 20px; position: relative; display:block; float:left; border: 1px solid; background-color: white'></span>
                <span class='m-r-20 m-l-10'>({$escaper->escapeHtml($lang['Insignificant'])})</span>
            </div>
        </div>
    ";

    $rows = get_risks_and_issues_rows($risk_tags, $start_date, $end_date);

    echo "
        <table class='table table-bordered table-condensed mb-0' style='table-layout:fixed;'>
            <thead>
                <tr>
                    <th width='10%'>{$escaper->escapeHtml($lang['Category'])}</th>
                    <th width='8%'>{$escaper->escapeHtml($lang['Status'])}</th>
                    <th width='8%'>{$escaper->escapeHtml($lang['Trend'])}</th>
                    <th width='74%'>{$escaper->escapeHtml($lang['Details'])}</th>
                </tr>
            </thead>
            <tbody>
    ";

    $categories = [];
    foreach ($rows as $risk) {
        $categories[$risk['category']][] = $risk;
    }

    foreach ($rows as $index => $risk) {
        $color = get_risk_color_for_scoring($risk, 'current');
        $risk_display_id = (int)risk_get_display_id((int) $risk['id']);
        $risk_code = isset($risk['risk_code']) && $risk['risk_code'] !== '' ? (string)$risk['risk_code'] : '';
        if ($risk_code === '' && function_exists('get_risk_code_by_display_id')) {
            $resolved_code = get_risk_code_by_display_id($risk_display_id);
            if ($resolved_code) {
                $risk_code = (string)$resolved_code;
            }
        }
        $risk_label = $risk_code !== '' ? $escaper->escapeHtml($risk_code) : $escaper->escapeHtml((string)$risk_display_id);
        $risk_view_url = $risk_code !== ''
            ? get_risk_url_relative($risk_code, true)
            : get_risk_url_relative($risk_display_id);
        $trend = "";
        if ($risk['residual_risk_start'] == $risk['residual_risk_end']) {
            $trend = "&#8596;";
        } else if ($risk['residual_risk_start'] < $risk['residual_risk_end']) {
            $trend = "&#8593;";
        } else {
            $trend = "&#8595;";
        }
        $details = "
                        <a class='open-in-new-tab font-22' href='{$escaper->escapeHtml($risk_view_url)}' target='_blank'>{$risk_label} : {$escaper->escapeHtml(try_decrypt($risk['subject']))}</a>
                        <ul>
        ";
        if ($risk['assessment']) {
            $details .= "
                            <li>" . $escaper->purifyHtml(try_decrypt($risk['assessment'])) . "</li>
            ";
        }
        if ($risk['notes']) {
            $details .= "
                            <li>" . $escaper->purifyHtml(try_decrypt($risk['notes'])) . "</li>
            ";
        }

        $comments = get_comments($risk_display_id, false);
        if (count($comments) > 0) {
            foreach ($comments as $comment) {
                $details .= "
                            <li>" . format_date($comment['date']) . " [ {$comment['name']} ] : " . $escaper->purifyHtml(try_decrypt($comment['comment'])) . "</li>
                ";
            }
        }
        $details .= "
                        </ul>
        ";
        echo "
                <tr>
        ";
        if ($index == 0 || $rows[$index-1]['category'] != $risk['category']) {
            echo "
                    <td rowspan='" . count($categories[$risk['category']]) . "'>{$escaper->escapeHtml($risk['category_name'])}</td>
            ";
        } 
        echo "
                    <td style='background-color:{$escaper->escapeHtml($color)}'></td>
                    <td style='text-align:center; font-weight:bold; font-size: 30px;'>{$trend}</td>
                    <td style='word-wrap: break-word;'>{$details}</td>
                </tr>
        ";
    }
    echo "
            </tbody>
        </table>
    ";
}

/************************************************
 * FUNCTION: RETURN RISKS AND ISSUES REPORT SQL *
 ************************************************/
function get_risks_and_issues_rows($risk_tags_in_array, $start_date, $end_date)
{
    global $lang;
    if($risk_tags_in_array == "all") {
        $tags = get_options_from_table("asset_tags");
        $risk_tags_in_array = array_map(function($tag){ return $tag["value"];}, $tags);
        $risk_tags_in_array[] = "-1";
    }
    $risk_tags = implode(",", $risk_tags_in_array);

    // Query the database
    $db = db_open();

    $where_in_string = "WHERE 1";
    $bind_params = [];
    if($risk_tags){
        $wheres = [];
        $wheres[] = " FIND_IN_SET(t.tag_id, :risk_tags) ";
        $bind_params[":risk_tags"] = $risk_tags;
        if(in_array(-1, $risk_tags_in_array)){
            $wheres[] = " t.tag_id IS NULL ";
        }
        $where_in_string .= " AND (" . implode(" OR", $wheres) . " ) ";
    }
    $start_date = date("Y-m-d", strtotime($start_date));
    $end_date = date("Y-m-d", strtotime($end_date));

    if (!function_exists('build_scope_condition')) {
        require_once(realpath(__DIR__ . '/rbac_scope.php'));
    }
    $scope_condition = build_scope_condition((int)($_SESSION['uid'] ?? 0));
    if ($scope_condition['condition'] !== '1=1') {
        $scoped_condition = str_replace('r.', 'a.', $scope_condition['condition']);
        $where_in_string .= ' AND ' . $scoped_condition;
    }

    // Only open risks
    $where_in_string .= " AND a.status != 'Closed'";

    $sql = "
        SELECT 
            a.id,
            a.risk_code,
            a.subject,
            a.status,
            a.category,
            a.assessment,
            a.notes,
            b.calculated_risk,
            b.current_risk,
            b.target_risk AS residual_risk_new,
            b.scoring_method,
            b.CLASSIC_likelihood,
            b.CLASSIC_impact,
            b.current_likelihood,
            b.current_impact,
            b.target_likelihood,
            b.target_impact,
            c.name category_name,
            CASE
                WHEN b.current_risk IS NOT NULL AND b.current_risk > 0 THEN b.current_risk
                WHEN b.target_risk IS NOT NULL AND b.target_risk > 0 THEN b.target_risk
                ELSE b.calculated_risk
            END AS residual_risk,
            IFNULL(rsh_s.residual_risk, rsh_e.residual_risk) residual_risk_start,
            rsh_e.residual_risk residual_risk_end
        FROM risks a
        LEFT JOIN risk_scoring b ON a.id = b.id
        LEFT JOIN category c ON a.category = c.value
        LEFT JOIN tags_taggees t ON a.id = t.taggee_id and type = 'risk'
        LEFT JOIN risk_to_additional_stakeholder rtas ON a.id=rtas.risk_id 
        LEFT JOIN risk_to_team rtt on a.id = rtt.risk_id
        LEFT JOIN residual_risk_scoring_history rsh_s ON rsh_s.id = 
            (SELECT id FROM residual_risk_scoring_history sh WHERE sh.risk_id = a.id AND DATE(sh.last_update) >= '{$start_date}' ORDER BY sh.last_update ASC LIMIT 1)
        LEFT JOIN residual_risk_scoring_history rsh_e ON rsh_e.id = 
            (SELECT id FROM residual_risk_scoring_history sh WHERE sh.risk_id = a.id AND DATE(sh.last_update) <= '{$end_date}' ORDER BY sh.last_update DESC LIMIT 1)
        {$where_in_string}
        GROUP BY
            a.id
        ORDER BY a.category, residual_risk DESC, a.submission_date
    ";
    $stmt = $db->prepare($sql);
    foreach($bind_params as $key => $value){
        $stmt->bindParam($key, $value, PDO::PARAM_STR);
    }
    $stmt->execute();

    // Store the results in the rows array
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Close the database
    db_close($db);
    return $rows;
}

/*********************************************
 * FUNCTION: GET GROUP_NAME FOR DYNAMIC RISK *
 *********************************************/
function get_group_name_for_dynamic_risk($group, $sort_name)
{
    // If you want to add a new field for grouping, you have to add it to the risks_unique_column_query_select() function as well
    // Check the group
    switch ($group)
    {
        // None
        case 0:
            $order_query = " ORDER BY " . $sort_name;
            $group_name = "none";
            break;
        // Risk Level
        case 1:
            $order_query = " ORDER BY " . $sort_name;
            $group_name = "risk_level";
            break;
        // Status / lifecycle stage
        case 2:
            if (risk_lifecycle_stage_column_ready()) {
                $order_query = " ORDER BY a.lifecycle_stage," . $sort_name;
                $group_name = "lifecycle_stage";
            } else {
                $order_query = " ORDER BY a.status," . $sort_name;
                $group_name = "status";
            }
            break;
        // Site/Location
        case 3:
            $order_query = " ORDER BY location," . $sort_name;
            $group_name = "location";
            break;
        // Source
        case 4:
            $order_query = " ORDER BY source," . $sort_name;
            $group_name = "source";
            break;
        // Category
        case 5:
            $order_query = " ORDER BY category," . $sort_name;
            $group_name = "category";
            break;
        // Team
        case 6:
            $order_query = " ORDER BY team," . $sort_name;
            $group_name = "team";
            break;
        // Technology
        case 7:
            $order_query = " ORDER BY technology," . $sort_name;
            $group_name = "technology";
            break;
        // Owner
        case 8:
            $order_query = " ORDER BY owner," . $sort_name;
            $group_name = "owner";
            break;
        // Risk Scoring Method
        case 10:
            $order_query = " ORDER BY scoring_method," . $sort_name;
            $group_name = "scoring_method";
            break;
        // Regulation
        case 11:
            $order_query = " ORDER BY regulation," . $sort_name;
            $group_name = "regulation";
            break;
        // Project
        case 12:
            $order_query = " ORDER BY project," . $sort_name;
            $group_name = "project";
            break;
        // Next Step
        case 13:
            $order_query = " ORDER BY next_step," . $sort_name;
            $group_name = "next_step";
            break;
        // Month Submitted
        case 14:
            $order_query = " ORDER BY submission_date DESC," . $sort_name;
            $group_name = "month_submitted";
            break;
        // Default to calculated risk
        default:
            $order_query = " ORDER BY " . $sort_name;
            $group_name = "none";
            break;
    }
    if($sort_name == "none")
        $order_query = "";
    return [$group_name, $order_query];
}

/*********************************************
 * FUNCTION: GET GROUP_NAME FOR DYNAMIC RISK *
 *********************************************/
function get_group_query_for_dynamic_risk($group, &$group_value_from_db, $rename_alias="t1.")
{
    global $lang, $escaper;
    list($group_name, $order_query) = get_group_name_for_dynamic_risk($group, "");

    if($group_name == "none")
    {
        $group_query = " 1 ";
    }
    elseif($group_name == "month_submitted")
    {
        // If month_submit is empty value, set empty string
        if(!$group_value_from_db || stripos($group_value_from_db, "0000-00") !== false)
        {
            $group_value_from_db = "";
        }
        else
        {
            $group_value_from_db =  date('Y-m', strtotime($group_value_from_db))."%"; 
        }
        
        $group_field_name = $rename_alias."submission_date";
        
        $group_query = " {$group_field_name} like :group_value OR :group_value = '' AND ({$group_field_name} IS NULL OR {$group_field_name} = '0000-00-00') ";
    }
    elseif(in_array($group_name, ["location", "team", "technology"]))
    {
        $field_name = $group_name."_values";
        $group_query = " ( FIND_IN_SET(:group_value, {$rename_alias}{$field_name}) OR (:group_value = '' AND {$rename_alias}{$field_name} IS NULL) ) ";
    }
    else
    {
        switch($group_name)
        {
            case "risk_level":
                if (risk_level_method_uses_score_only_grouping() && is_numeric($group_value_from_db)) {
                    $group_value_from_db = get_risk_level_name($group_value_from_db);
                }
                $group_field_name = " {$rename_alias}risk_level_name";
            break;

            default:
                $group_field_name = " {$rename_alias}{$group_name} ";
            break;
        }
        $group_query = " ({$group_field_name} = :group_value OR :group_value = '' AND {$group_field_name} IS NULL) ";
    }
    
    $group_query = "(". $group_query .")";

    return $group_query;
}

/********************************
 * FUNCTION: GET RISKS BY TABLE *
 ********************************/
function get_risks_by_table($status, $sort=0, $group=0, $table_columns=[], array $column_width_overrides = []) {

    global $lang;
    global $escaper;
    
    $rowCount = 0;
    
    // Get group name from $group
    list($group_name, $order_query) = get_group_name_for_dynamic_risk($group, "");
    
    $pie_drill_slice = dynamic_risk_report_get_pie_drill_group_value();
    $pie_drill_filter = dynamic_risk_report_get_pie_drill_filter();
    
    echo "
        <style>
            #risk-table-container .multiselect-native-select {
                max-width: 600px;
                display: block;
            }
        </style>
    ";
    
    // If Group By is not selected or Import/Export extra is disabled, hide download button by group
    if ($group_name == "none" || !import_export_extra()) {

        echo "
        <style>
            .download-by-group {
                display: none;
            }
        </style>
        ";
    }

    // If Import/Export extra is disabled, hide print button by group
    if (!import_export_extra()) {

        echo "
        <style>
            .print-by-group {
                display: none;
            }
        </style>
        ";
    }
    
    // If the group name is none
    if ($pie_drill_slice !== null) {
        $pie_data_group = dynamic_risk_report_pie_drill_data_group_value($group, $pie_drill_slice, $pie_drill_filter);
        $pie_header = dynamic_risk_report_pie_drill_header_label($group, $pie_drill_slice, $pie_drill_filter);
        dynamic_risk_report_render_single_group_table($pie_data_group, $pie_header, $table_columns, $column_width_overrides);
    } elseif ($group_name == "none") {

        // Display the table header
        echo "
        <table name='risks' id='risks' data-group='' class='table risk-datatable table-bordered table-striped table-condensed table-margin-top mb-0' style='width: 100%'>
            <thead>
                <tr class='main'>
        ";
                    // Header columns go here
                    get_header_columns(false, $table_columns, $column_width_overrides);
        echo "
                </tr>
                <tr class='filter'>
        ";
                    // Header columns go here
                    get_header_columns(false, $table_columns, $column_width_overrides);
        echo "
                </tr>
            </thead>
            <tbody>
            </tbody>
        </table>
        ";

    } else {

        // In getting table structures, disregard column_filters
        $risks = get_risks_only_dynamic($need_total_count=false, $status, $sort, 0, [], $rowCount, 0, -1);
        $displayed_group_names = [];

        // For each risk in the risks array
        foreach ($risks as $risk) {

            // We only need these for grouping, it's a waste of time to calculate the rest.
            // In case you add a new grouping add to this list
            // so the $group_value = ${$group_name}; expression can get its value        
            $status = $risk['status'];
            $lifecycle_stage = $risk['lifecycle_stage'] ?? '';
            $scoring_method = get_scoring_method_name($risk['scoring_method']);
            $risk_level = get_risk_level_name_for_scoring($risk, 'inherent');
            $location = $risk['location'];
            $source = $risk['source'];
            $category = $risk['category'];
            $team = $risk['team'];
            $technology = $risk['technology'];
            $owner = $risk['owner'];
            $regulation = try_decrypt($risk['regulation']);
            $project = try_decrypt($risk['project']);
            $next_step = $risk['next_step'];    

            if (!$risk['submission_date'] || stripos($risk['submission_date'], "0000-00-00") !== false) {
                // Set the review date to empty
                $month_submitted = $lang['Unassigned'];
            } else {
                $month_submitted = date('Y F', strtotime($risk['submission_date']));
            }

            // If the group name is not none
            if ($group_name != "none") {

                $initial_group_value = trim(${$group_name} ?? '');
                
                // Check comma splitted group
                if ($group_name == "team" || $group_name == "technology" || $group_name == "location") {

                    if ($initial_group_value) {
                        $group_values_including_empty = str_getcsv($initial_group_value);
                        $group_values = [];
                        foreach ($group_values_including_empty as $val) {
                            // Remove empty values from group_values
                            if ($val) {
                                $group_values[] = $val;
                            }
                        }
                    } else {
                        $group_values = [""];
                    }

                } else {
                    $group_values = [$initial_group_value];
                }

                //$group_value = $group_values[0];

                foreach($group_values as $group_value) {

                    switch ($group_name) {
                        case "risk_level":
                            $group_value_from_db = $risk['calculated_risk'];
                            break;
                        case "month_submitted":
                            $group_value_from_db = $risk['submission_date'];
                            break;
                        // Comma splitted group
                        case "team";
                        case "technology";
                        case "location";
                            $group_value_from_db = get_value_by_name($group_name, $group_value);
                            break;
                        default:
                            $group_value_from_db = $risk[$group_name];
                            break;
                    }
                    
                    // If the selected group value is empty
                    if ($group_value == "") {
                        // Current group is Unassigned
                        $group_value = $lang['Unassigned'];
                    } elseif ($group_name === 'lifecycle_stage') {
                        $group_value = lifecycle_stage_label((string)$group_value);
                    }

                    // If the group is not the current group
                    // if ($group_value != $current_group && !in_array($group_value, $displayed_group_names))
                    if (!in_array($group_value, $displayed_group_names)) {

// If this is not the first group
//                        if ($current_group != "")
//                        {
//                                echo "</tbody>\n";
//                            echo "</table>\n";
//                            echo "<br />\n";
//                        }

                        $displayed_group_names[] = $group_value;

                        $length = count($table_columns);
                        
                        // Display the table header
                        echo "
        <table data-group='{$escaper->escapeHtml($group_value_from_db)}' class='table risk-datatable table-bordered table-striped table-condensed  table-margin-top' style='width: 100%'>
            <thead data-group-header-title='{$escaper->escapeHtml($group_value)}' data-group-header-colspan='{$length}'>
                <tr class='main'>
                        ";

                    // Header columns go here
                    get_header_columns(false, $table_columns, $column_width_overrides);

                        echo "
                </tr>
                <tr class='filter'>
                        ";

                    // Header columns go here
                    get_header_columns(false, $table_columns, $column_width_overrides);

                        echo "
                </tr>
            </thead>
            <tbody>
            </tbody>
        </table>
                        ";
                    }
                }
            }
        }
    }
}

/********************************
 * FUNCTION: GET RISKS BY GROUP *
 ********************************/
function get_risks_by_group($status, $group, $sort, $group_value, $display_columns, $column_filters=[], $orderColumnName=null, $orderDir="asc")
{
    global $lang, $escaper;
    $rowCount = 0;

    // Get group name from $group
    list($group_name, $order_query) = get_group_name_for_dynamic_risk($group, "");

    $displayed_group_names = [];
    // If this is download by group value, set query
    if($group_name != "none" && $group_value !== NULL)
    {
        if($group_name == "month_submitted"){
            if (!$group_value || stripos($group_value, "0000-00-00") !== false)
            {
                // Set the review date to empty
                $group_value = "";
            }
            else
            {
                $group_value = date('Y F', strtotime($group_value)); 
            }
        }else{
            switch($group_name){
                case "risk_level":
                    if (risk_level_method_uses_score_only_grouping()) {
                        $group_value = get_risk_level_name($group_value);
                    }
                break;
            }
        }
    }
    $risks = risks_query($status, $sort, $group, $column_filters, $rowCount, 0, -1, $group_value, "", [], $orderColumnName, $orderDir);
    // if ($group_value == "")
    // {
    //     // Current group is Unassigned
    //     $group_value = $lang['Unassigned'];
    // }
    // Display the table header
    $str = "<table class=\"table risk-datatable table-bordered table-striped table-condensed  table-margin-top\" style='width: 100%'>\n";
    $str .= "<thead>\n";
    if ($group_name != "none"){
        $length = count($display_columns);
        $display_group_name = get_group_name_from_value($group, $group_value);
        $str .= "<tr>\n";
        $str .= "<th bgcolor=\"#0088CC\" colspan=\"{$length}\"><center>". $escaper->escapeHtml($display_group_name) ."</center></th>\n";
        $str .= "</tr>\n";
    }
    $str .= "<tr class='main'>\n";
    $str .= get_print_header_columns($display_columns);
    $str .= "</tr>\n";
    $str .= "</thead>\n";
    $str .= "<tbody>\n";
    $risk_levels = get_risk_levels();
    $rowCount = 0;
    $tr = array();
    foreach($risks as $index=>$row){
        $row['id'] = (int)risk_get_display_id((int) $row['id']);
        
        $tags = "";
        if ($row['risk_tags']) {
            foreach(str_getcsv($row['risk_tags']) as $tag) {
                $tags .= "<button class=\"btn btn-secondary btn-sm\" style=\"pointer-events: none;margin: 1px;padding: 4px 12px;\" role=\"button\" aria-disabled=\"true\">" . $escaper->escapeHtml($tag) . "</button>";
            }
        }

        $data_row = [];

        foreach ($display_columns as $column) {
            if(stripos($column, "custom_field_") === false){
                switch ($column) {
                    default:
                        if(array_key_exists($column, $row)) {
                            $data_row[] = $escaper->escapeHtml($row[$column]);
                        } else {
                            $data_row[] = "";
                        }
                        break;
                    case 'id':
                        $data_row[] = render_risk_link($row['id'], $row, '', 'text-info', true, false);
                        break;
                    case 'risk_status':
                        $data_row[] = $escaper->escapeHtml($row['status']);
                        break;
                    case 'closure_date':
                        $data_row[] = $escaper->escapeHtml(format_datetime($row['closure_date'], "", "H:i"));
                        break;
                    case 'risk_tags':
                        $data_row[] = $tags;
                        break;
                    case 'submission_date':
                        $data_row[] = $escaper->escapeHtml(format_datetime($row['submission_date'], "", "H:i"));
                        break;
                    case 'affected_assets':
                        $data_row[] = "<div class='affected-asset-cell'>{$row['affected_assets']}</div>";
                        break;
                    case 'mitigation_planned':
                        $data_row[] = planned_mitigation($row['id'], $row['mitigation_id']);
                        break;
                    case 'management_review':
                        $data_row[] = management_review($row['id'], $row['mgmt_review'], $row['next_review_date']);
                        break;
                    case 'comments':
                    case 'risk_assessment':
                    case 'additional_notes':
                    case 'current_solution':
                    case 'security_recommendations':
                    case 'security_requirements':
                        $data_row[] = $escaper->purifyHtml($row[$column]);
                        break;
                    case "calculated_risk":
                    case "calculated_risk_30":
                    case "calculated_risk_60":
                    case "calculated_risk_90":
                    case "residual_risk":
                    case "residual_risk_30":
                    case "residual_risk_60":
                    case "residual_risk_90":
                        $color = get_risk_color_from_levels($row[$column], $risk_levels);
                        $data_row[] = "<div class='".$escaper->escapeHtml($color)."'><div class='risk-cell-holder'>" . $escaper->escapeHtml($row[$column]) . "<span class=\"risk-color\" style=\"background-color:" . $escaper->escapeHtml($color) . "\"></span></div></div>";
                        break;                
                }
            } else if(customization_extra()) {
                // Include the extra
                require_once(realpath(__DIR__ . '/../extras/customization/index.php'));
                $field_id = str_replace("custom_field_", "", $column);
                $custom_values = getCustomFieldValuesByRiskId($row['id']);
                $custom_data_row = "";
                foreach($custom_values as $custom_value)
                {
                    // Check if this custom value is for the active field
                    if($custom_value['field_id'] == $field_id){
                        $custom_data_row = get_custom_field_name_by_value($field_id, $custom_value['field_type'], $custom_value['encryption'], $custom_value['value']);
                        break;
                    }
                }
                $data_row[] = $custom_data_row;
                $row["custom_field_".$field_id] = strip_tags($custom_data_row);
            }
        }
        $td = "";
        foreach($data_row as $col){
            $td .= "<td class=\"risk-cell\">".$col."</td>\n";
        }
        $tr[] = array(
            'td' => $td,
            'risk' => $row,
        );
    }
    if(($pos = stripos($orderColumnName, "custom_field_")) !== false){
        usort($tr, function($a, $b) use ($orderDir, $orderColumnName){
            // For identical custom fields we're sorting on the id, so the results' order is not changing
            if ($a['risk'][$orderColumnName] === $b['risk'][$orderColumnName]) {
                return (int)$a['risk']['id'] - (int)$b['risk']['id'];
            }
            if($orderDir == "asc") {
                return strcmp($a['risk'][$orderColumnName], $b['risk'][$orderColumnName]);
            } else {
                return strcmp($b['risk'][$orderColumnName], $a['risk'][$orderColumnName]);
            }
        });
    }
    foreach($tr as $index=>$row){
        $class = $index%2?"odd":"even";
        $str .= "<tr class='{$class}'>\n";
        $str .= $row['td'];
        $str .= "</tr>\n";
    }
    // End the table
    $str .= "</tbody>\n";
    $str .= "</table>\n";
    $str .= "<br />\n";
	echo $str;
}

/********************************
 * FUNCTION: GET HEADER COLUMNS *
 ********************************/
function get_print_header_columns($columns)
{
    global $lang, $escaper;
	$str = "";
    foreach($columns as $column){
        if(stripos($column, "custom_field_") === false){
            $name = get_label_by_risk_field_name($column);
            $width = "";
            if ($column == "id") {
                $width = "width='50px'";
            } elseif ($column == "subject") {
                $width = "width='300px'";
            } elseif ($column == "calculated_risk") {
                $width = "width='65px'";
            } elseif ($column == "current_risk") {
                $width = "width='65px'";
            } elseif ($column == "residual_risk_new") {
                $width = "width='65px'";
            } elseif ($column == "submission_date") {
                $width = "width='100px'";
            } elseif ($column == "mitigation_planned") {
                $width = "width='100px'";
            } elseif ($column == "management_review") {
                $width = "width='100px'";
            } elseif ($column == "risk_status") {
                $width = "width='150px'";
            } elseif ($column == "owner") {
                $width = "width='100px'";
            } elseif ($column == "source") {
                $width = "width='150px'";
            } elseif ($column == "category") {
                $width = "width='150px'";
            } elseif ($column == "team") {
                $width = "width='150px'";
            } elseif ($column == "technology") {
                $width = "width='150px'";
            } elseif ($column == "regulation") {
                $width = "width='150px'";
            } elseif ($column == "project") {
                $width = "width='150px'";
            } elseif ($column == "location") {
                $width = "width='150px'";
            } elseif ($column == "next_step") {
                $width = "width='150px'";
            } elseif ($column == "scoring_method") {
                $width = "width='150px'";
            } else {
                $width = "width='150px'"; // default
            }
            $str .= "<th class='{$column}' data-name='{$column}' align=\"left\" {$width}>". $name ."</th>\n";
        } else {
            // If customization extra is enabled, includes customization fields 
            if(customization_extra()){
                $custom_cols = "";
                
                // Include the extra
                require_once(realpath(__DIR__ . '/../extras/customization/index.php'));
                
                $field_id = str_replace("custom_field_", "", $column);
                $custom_field = get_field_by_id($field_id);
                $label = $escaper->escapeHtml($custom_field['name']);
                $str .= "<th data-name='".$column."' align=\"left\" valign=\"top\">".$label."</th>";
            }
        }
    }
    
    
    return $str;
}

/********************************
 * FUNCTION: GET HEADER COLUMNS *
 ********************************/
function get_header_columns($hide, $selected_columns=[], array $column_width_overrides = []) {

    global $lang;
    global $escaper;

    if ($hide) {
        $display = "display: none;";
    } else {
        $display = "display: table-cell;";
    }

    foreach ($selected_columns as $column=>$status) {
        if (stripos($column, "custom_field_") === false) {
            $name = get_label_by_risk_field_name($column);
            $width = "";
            if (isset($column_width_overrides[$column])) {
                $width = "width='" . preg_replace('/[^0-9a-z%]/', '', (string)$column_width_overrides[$column]) . "'";
            } elseif ($column == "id") {
                $width = "width='50px'";
            } elseif ($column == "subject") {
                $width = "width='350px'";
            } elseif ($column == "calculated_risk") {
                $width = "width='65px'";
            } elseif ($column == "current_risk") {
                $width = "width='65px'";
            } elseif ($column == "residual_risk_new") {
                $width = "width='65px'";
            } elseif ($column == "submission_date") {
                $width = "width='100px'";
            } elseif ($column == "mitigation_planned") {
                $width = "width='100px'";
            } elseif ($column == "management_review") {
                $width = "width='100px'";
            } elseif ($column == "risk_status") {
                $width = "width='150px'";
            } elseif ($column == "owner") {
                $width = "width='50px'";
            } elseif ($column == "source") {
                $width = "width='150px'";
            } elseif ($column == "category") {
                $width = "width='150px'";
            } elseif ($column == "team") {
                $width = "width='150px'";
            } elseif ($column == "technology") {
                $width = "width='150px'";
            } elseif ($column == "regulation") {
                $width = "width='150px'";
            } elseif ($column == "project") {
                $width = "width='150px'";
            } elseif ($column == "location") {
                $width = "width='150px'";
            } elseif ($column == "next_step") {
                $width = "width='150px'";
            } elseif ($column == "scoring_method") {
                $width = "width='150px'";
            } else {
                $width = "width='150px'"; // default
            }
            $align = ($column == "calculated_risk" || $column == "current_risk" || $column == "residual_risk_new") ? "center" : "left";
            echo "
                <th class='{$column}' data-name='{$column}' {$width} " . ($status == true ? "" : "style='{$display}' ") . "align='{$align}' >{$name}</th>
            "; 
        } else {
            // If customization extra is enabled, includes customization fields 
            if (customization_extra()) {
                $custom_cols = "";
                
                // Include the extra
                require_once(realpath(__DIR__ . '/../extras/customization/index.php'));

                $field_id = str_replace("custom_field_", "", $column);
                $custom_field = get_field_by_id($field_id);
                $label = $escaper->escapeHtml($custom_field['name']);
                echo "
                <th class='custom_field_{$field_id}' data-name='{$column}' align='left' width='50px' valign='top'>{$label}</th>
                ";
            }
        }
    }
}

/**********************************
 * FUNCTION: TABLE OF RISK BY TEAM *
 *********************************/
function risk_table_open_by_team($selected_columns=[], array $column_width_overrides = []) {

    global $lang;
    global $escaper;

    // Display the table header
    echo "
        <table data-group='' class='table risk-datatable table-bordered table-striped table-condensed table-margin-top' style='width: 100%'>
            <thead>
                <tr class='main'>
    ";
                    // Header columns go here
                    get_header_columns(false, $selected_columns, $column_width_overrides);
    echo "
                </tr>
                <tr class='filter'>
    ";
                    // Header columns go here
                    get_header_columns(false, $selected_columns, $column_width_overrides);
    echo "
                </tr>
            </thead>
            <tbody>
    ";
    
    // End the table
    echo "
            </tbody>
        </table>
    ";

}

/**********************************
 * FUNCTION: RISKS BY MONTH TABLE *
 **********************************/
function risks_by_month_table($owner_id = null, $scope_user_id = null) {

    global $escaper;
    global $lang;

    // Widgets may pass ?teams=...; default false means "no team filter".
    $teams = false;
    if (isset($_GET['teams'])) {
        $teams = array_filter(explode(',', (string) $_GET['teams']), 'ctype_digit');
    }

    // Get the opened risks array by month
    $opened_risks = get_opened_risks_array("month", $owner_id, $scope_user_id);
    $open_date = $opened_risks[0];
    $open_count = $opened_risks[1];

    // Get the closed risks array by month
    $closed_risks = get_closed_risks_array("month", $owner_id, $scope_user_id);

    $close_date = $closed_risks[0];
    $close_count = $closed_risks[1];

    echo "
        <table class='table table-hover border-bottom border-top mb-0'>
            <thead>
                <tr bgcolor='white'>
                    <th>&nbsp;</th>
    ";

    // For each of the past 12 months
    for ($i = 12; $i >= 0; $i--) {

        // Get the month
        $month = date('Y M', strtotime("first day of -$i month"));

        echo "
                    <th align='center' width='50px'>{$escaper->escapeHtml($month)}</th>
        ";

    }

    echo "
                </tr>
            </thead>
            <tbody>
                <tr bgcolor='white'>
                    <td align='center'>{$escaper->escapeHtml($lang['OpenedRisks'])}</td>
    ";

    // For each of the past 12 months
    for ($i = 12; $i >= 0; $i--) {

        // Get the month
        $month = date('Y-m', strtotime("first day of -$i month"));
        
        // Search the open risks array
        $key = array_search($month, $open_date);

        // If no result was found or the key is null
        if ($key === false || is_null($key)) {

            // Set the value to 0
            $open[$i] = 0;
            
        // Otherwise, use the value found
        } else {
            
            $open[$i] = $open_count[$key];

        }

        echo "
                    <td align='center' width='50px'>{$escaper->escapeHtml($open[$i])}</td>
        ";
    }

    echo "
                </tr>
                <tr bgcolor='white'>
                    <td align='center'>{$escaper->escapeHtml($lang['ClosedRisks'])}</td>
    ";

    // For each of the past 12 months
    for ($i = 12; $i >= 0; $i--) {

        // Get the month
        $month = date('Y-m', strtotime("first day of -$i month"));

        // Search the closed risks array
        $key = array_search($month, $close_date);

        // If no result was found or the key is null
        if ($key === false || is_null($key)) {

            // Set the value to 0
            $close[$i] = 0;

        // Otherwise, use the value found
        } else {

            $close[$i] = $close_count[$key];

        }

        echo "
                    <td align='center' width='50px'>{$escaper->escapeHtml($close[$i])}</td>
        ";

    }

    echo "
                </tr>
                <tr bgcolor='white'>
                    <td align='center'>{$escaper->escapeHtml($lang['RiskTrend'])}</td>
    ";

    // For each of the past 12 months
    for ($i = 12; $i >= 0; $i--) {

        // Subtract the open number from the closed number
        $total[$i] = $open[$i] - $close[$i];

        // If the total is positive
        if ($total[$i] > 0) {

            // Display it in red
            $total_string = "<font color='red'>+{$total[$i]}</font>";

        // If the total is negative
        } else if ($total[$i] < 0) {

            // Display it in green
            $total_string = "<font color='green'>{$total[$i]}</font>";

        // Otherwise the total is 0
        } else {
            $total_string = $total[$i];
        }

        echo "
                    <td align='center' width='50px'>{$total_string}</td>
        ";
    }

    // Reverse the total array
    $total = array_reverse($total);

    // Calculate total open risks per month (absolute as-of month end).
    // This avoids negative totals when a month has more closures than openings.
    $db = db_open();
    $owner_id_int = ($owner_id !== null && is_numeric($owner_id)) ? (int) $owner_id : 0;
    $teams_query = generate_teams_query($teams, 'rtt.team_id');
    $filters_sql = reporting_risk_report_filter_sql('r');

    $owner_sql = ($owner_id_int > 0) ? ' AND r.owner = :owner_id ' : '';

    $stmt = $db->prepare(
        "SELECT
            COUNT(DISTINCT r.id)
         FROM
            risks r
            LEFT JOIN closures c ON r.close_id = c.id
            LEFT JOIN risk_to_team rtt ON r.id = rtt.risk_id
         WHERE
            r.submission_date <= :month_end
            AND (
                r.status != 'Closed'
                OR c.closure_date IS NULL
                OR c.closure_date > :month_end
            )
            AND {$teams_query}
            {$filters_sql}
            {$owner_sql}
        "
    );

    $total_open_risks = [];

    // We render columns from 12 months ago -> current month.
    for ($i = 12; $i >= 0; $i--) {
        $month_end = date('Y-m-t 23:59:59', strtotime("first day of -$i month"));
        $display_index = 12 - $i;

        if ($owner_id_int > 0) {
            $stmt->bindValue(':owner_id', $owner_id_int, PDO::PARAM_INT);
        }
        $stmt->bindValue(':month_end', $month_end, PDO::PARAM_STR);
        $stmt->execute();

        $total_open_risks[$display_index] = max(0, (int) $stmt->fetchColumn());
    }

    db_close($db);
    
    echo "
                </tr>
                <tr bgcolor='white'>
                    <td align='center'>{$escaper->escapeHtml($lang['TotalOpenRisks'])}</td>
    ";

    // For each of the past 12 months
    for ($i = 0; $i <= 12; $i++) {

        // Get the total number of risks
        $total = $total_open_risks[$i];

        echo "
                    <td align='center' width='50px'>{$escaper->escapeHtml($total)}</td>
        ";

    }

    echo "
                </tr>
            </tbody>
        </table>
    ";

}

/*************************************
 * FUNCTION: RETURN REISKS QUERY SQL *
 *************************************/
function risks_query_select($column_filters=[])
{
    global $lang;

    require_once(realpath(__DIR__ . '/ce_risk_scoring.php'));
    $ce_target_col = ce_target_risk_column();
    $ce_target_expr = "b.`{$ce_target_col}`";
    $risk_level_name_sql = sql_inherent_risk_level_display_expression('b');

    $query = "
        a.id, 
        a.risk_code,
        a.status, 
        " . (risk_lifecycle_stage_column_ready() ? "a.lifecycle_stage,\n        " : "") . "
        " . (function_exists('risk_approval_columns_ready') && risk_approval_columns_ready() ? "a.approval_status, a.approval_level, a.approved_by, a.approved_at,\n        " : "") . "
        a.subject, 
        a.reference_id, 
        a.control_number, 
        a.submission_date, 
        a.last_update, 
        a.review_date, 
        a.mgmt_review,
        a.assessment AS risk_assessment, 
        a.notes AS additional_notes, 
        a.confidentiality_impact,
        a.integrity_impact,
        a.availability_impact,
        b.scoring_method, 
        b.calculated_risk, 
        b.current_risk,
        {$ce_target_expr} AS residual_risk_new,
        b.current_likelihood,
        b.current_impact,
        b.target_likelihood,
        b.target_impact,
        b.CLASSIC_likelihood AS CLASSIC_likelihood_value, 
        CONCAT('[',b.CLASSIC_likelihood,'] ', likelihood.name) AS CLASSIC_likelihood,
        b.CLASSIC_impact AS CLASSIC_impact_value, 
        CONCAT('[',b.CLASSIC_impact,'] ', impact.name) AS CLASSIC_impact,
        b.CVSS_AccessVector, 
        b.CVSS_AccessComplexity, 
        b.CVSS_Authentication, 
        b.CVSS_ConfImpact, 
        b.CVSS_IntegImpact, 
        b.CVSS_AvailImpact, 
        b.CVSS_Exploitability, 
        b.CVSS_RemediationLevel, 
        b.CVSS_ReportConfidence , 
        b.CVSS_CollateralDamagePotential, 
        b.CVSS_TargetDistribution, 
        b.CVSS_ConfidentialityRequirement, 
        b.CVSS_IntegrityRequirement, 
        b.CVSS_AvailabilityRequirement, 
        b.DREAD_DamagePotential, 
        b.DREAD_Reproducibility, 
        b.DREAD_Exploitability, 
        b.DREAD_AffectedUsers, 
        b.DREAD_Discoverability, 
        b.OWASP_SkillLevel,
        b.OWASP_Motive,
        b.OWASP_Opportunity, 
        b.OWASP_Size, 
        b.OWASP_EaseOfDiscovery, 
        b.OWASP_EaseOfExploit, 
        b.OWASP_Awareness, 
        b.OWASP_IntrusionDetection, 
        b.OWASP_LossOfConfidentiality, 
        b.OWASP_LossOfIntegrity, 
        b.OWASP_LossOfAvailability, 
        b.OWASP_LossOfAccountability, 
        b.OWASP_FinancialDamage, 
        b.OWASP_ReputationDamage, 
        b.OWASP_NonCompliance, 
        b.OWASP_PrivacyViolation, 
        b.Custom, 
        {$ce_target_expr} AS residual_risk,

       CASE 
            WHEN DATEDIFF(NOW(), `a`.`submission_date`) < 30 THEN '--'
            WHEN NOT(ISNULL(`rsh_lua_30`.`calculated_risk`)) THEN `rsh_lua_30`.`calculated_risk`
            WHEN NOT(ISNULL(`rsh_lua_60`.`calculated_risk`)) THEN `rsh_lua_60`.`calculated_risk`
            WHEN NOT(ISNULL(`rsh_lua_90`.`calculated_risk`)) THEN `rsh_lua_90`.`calculated_risk`
            ELSE `b`.`calculated_risk`
        END AS calculated_risk_30,
        CASE 
            WHEN DATEDIFF(NOW(), `a`.`submission_date`) < 60 THEN '--'
            WHEN NOT(ISNULL(`rsh_lua_60`.`calculated_risk`)) THEN `rsh_lua_60`.`calculated_risk`
            WHEN NOT(ISNULL(`rsh_lua_90`.`calculated_risk`)) THEN `rsh_lua_90`.`calculated_risk`
            ELSE `b`.`calculated_risk`
        END AS calculated_risk_60,
        CASE 
            WHEN DATEDIFF(NOW(), `a`.`submission_date`) < 90 THEN '--'
            WHEN NOT(ISNULL(`rsh_lua_90`.`calculated_risk`)) THEN `rsh_lua_90`.`calculated_risk`
            ELSE `b`.`calculated_risk`
        END AS calculated_risk_90,        
        CASE 
            WHEN DATEDIFF(NOW(), `a`.`submission_date`) < 30 THEN '--'
            WHEN NOT(ISNULL(`rrsh_lua_30`.`residual_risk`)) THEN `rrsh_lua_30`.`residual_risk`
            WHEN NOT(ISNULL(`rrsh_lua_60`.`residual_risk`)) THEN `rrsh_lua_60`.`residual_risk`
            WHEN NOT(ISNULL(`rrsh_lua_90`.`residual_risk`)) THEN `rrsh_lua_90`.`residual_risk`
            ELSE {$ce_target_expr}
        END AS residual_risk_30,
        CASE 
            WHEN DATEDIFF(NOW(), `a`.`submission_date`) < 60 THEN '--'
            WHEN NOT(ISNULL(`rrsh_lua_60`.`residual_risk`)) THEN `rrsh_lua_60`.`residual_risk`
            WHEN NOT(ISNULL(`rrsh_lua_90`.`residual_risk`)) THEN `rrsh_lua_90`.`residual_risk`
            ELSE {$ce_target_expr}
        END AS residual_risk_60,
        CASE 
            WHEN DATEDIFF(NOW(), `a`.`submission_date`) < 90 THEN '--'
            WHEN NOT(ISNULL(`rrsh_lua_90`.`residual_risk`)) THEN `rrsh_lua_90`.`residual_risk`
            ELSE {$ce_target_expr}
        END AS residual_risk_90,

        `associated_rc_entries`.`risk_mapping_risk_event` AS risk_mapping,
        GROUP_CONCAT(DISTINCT `tc`.`name` SEPARATOR ',') AS threat_mapping,

        (
            SELECT
                GROUP_CONCAT(DISTINCT location.name SEPARATOR ',')
            FROM
                location, risk_to_location rtl
            WHERE
                rtl.risk_id=a.id AND rtl.location_id=location.value
        ) AS location,

        d.name AS category, 

        (
            SELECT
                GROUP_CONCAT(DISTINCT team.name  SEPARATOR ',')
            FROM
                team, risk_to_team rtt
            WHERE
                rtt.risk_id=a.id AND rtt.team_id=team.value
        ) AS team,

        (
            SELECT
                GROUP_CONCAT(DISTINCT team.value  SEPARATOR ',')
            FROM
                team, risk_to_team rtt
            WHERE
                rtt.risk_id=a.id AND rtt.team_id=team.value
        ) AS team_values,


        (
            SELECT
                GROUP_CONCAT(DISTINCT u.name SEPARATOR ',')
            FROM
                user u, risk_to_additional_stakeholder rtas
            WHERE
                rtas.risk_id=a.id AND rtas.user_id=u.value
        ) AS additional_stakeholders,


        (
            SELECT
                GROUP_CONCAT(DISTINCT tech.name SEPARATOR ',')
            FROM
                technology tech, risk_to_technology rttg
            WHERE
                rttg.risk_id=a.id AND rttg.technology_id=tech.value
        ) AS technology,

        (
            SELECT
                GROUP_CONCAT(DISTINCT tech.value SEPARATOR ',')
            FROM
                technology tech, risk_to_technology rttg
            WHERE
                rttg.risk_id=a.id AND rttg.technology_id=tech.value
        ) AS technology_values,

        g.name AS owner, 
        i.name AS submitted_by,
        j.name AS regulation, 
        a.regulation regulation_id, 
        k.name AS project, 
        k.status AS project_status_value,
        CASE k.status
            WHEN 1 THEN '".$lang['ActiveProjects']."'
            WHEN 2 THEN '".$lang['OnHoldProjects']."'
            WHEN 3 THEN '".$lang['CompletedProjects']."'
            WHEN 4 THEN '".$lang['CanceledProjects']."'
        END project_status,
        a.project_id,
        lu.name AS reviewer, 
        l.next_review, 
        l.comments, 
        m.name AS next_step, 
        (
            SELECT
                GROUP_CONCAT(DISTINCT rta.asset_id SEPARATOR ',')
            FROM
                risks_to_assets rta
            WHERE
                rta.risk_id=a.id
        ) AS affected_assets,
        (
            SELECT
                GROUP_CONCAT(DISTINCT rtag.asset_group_id SEPARATOR ',')
            FROM
                risks_to_asset_groups rtag
            WHERE
                rtag.risk_id=a.id
        ) AS affected_asset_groups,
        
        o.closure_date, 
        cu.name AS closed_by, 
        cr.name as close_reason, 
        o.note AS close_out, 
        q.name AS planning_strategy,
        p.planning_date, 
        r.name AS mitigation_effort, 
        s.min_value AS mitigation_min_cost, 
        s.max_value AS mitigation_max_cost, 
        s.valuation_level_name, 
        t.name AS mitigation_owner,
        IF(s.valuation_level_name IS NULL OR s.valuation_level_name='', 
            CONCAT('\$', s.min_value, ' to \$', s.max_value),
            CONCAT('\$', s.min_value, ' to \$', s.max_value, '(', s.valuation_level_name, ')')
          ) mitigation_cost,
        (
            SELECT
                GROUP_CONCAT(DISTINCT team.name SEPARATOR ',')
            FROM
                team, mitigation_to_team mtt 
            WHERE
                mtt.mitigation_id=p.id AND mtt.team_id=team.value
        ) AS mitigation_team,

        EXISTS(select 1 from mitigation_accept_users mau WHERE a.id=mau.risk_id) AS mitigation_accepted, 
        p.submission_date AS mitigation_date, 
        
        (
            SELECT
                GROUP_CONCAT(DISTINCT fc.short_name SEPARATOR ',')
            FROM
                `mitigation_to_controls` mtc INNER JOIN framework_controls fc ON mtc.control_id=fc.id AND fc.deleted=0
            WHERE
                mtc.mitigation_id=p.id 
        ) AS mitigation_control_names,
        
        
        v.name AS source, 
        p.id mitigation_id, 
        p.current_solution,
        p.security_recommendations, 
        p.security_requirements, 
        {$risk_level_name_sql} as risk_level_name,

        (
            SELECT
                GROUP_CONCAT(t.tag ORDER BY t.tag ASC SEPARATOR '|')
            FROM
                tags t, tags_taggees tt 
            WHERE
                tt.tag_id = t.id AND tt.taggee_id=a.id AND tt.type='risk'
        ) AS risk_tags,
        DATEDIFF(IF(a.status != 'Closed', NOW(), o.closure_date) , a.submission_date) days_open,
        `associated_rc_entries`.`risk_mapping_risk_grouping`,
        `associated_rc_entries`.`risk_mapping_risk`,
        `associated_rc_entries`.`risk_mapping_description`,
        `associated_rc_entries`.`risk_mapping_function`,
    ";
    $contributing_risks = get_contributing_risks();
    foreach($contributing_risks as $contributing_risk){
        $id = $contributing_risk['id'];
        $query .= "CONCAT('[ ',`cri_data_{$id}`.`value`,' ] ', `cri_data_{$id}`.`name`) AS Contributing_Impact_{$id}, \n";
        $query .= "`cri_data_{$id}`.`value` AS Contributing_Impact_{$id}_value, \n";
    }
    $query .= "CONCAT('[ ',cr_likelihood.value,' ] ', cr_likelihood.name) AS Contributing_Likelihood, cr_likelihood.value AS Contributing_Likelihood_value";

    // If customization extra is enabled, add custom fields 
    if(customization_extra())
    {
        foreach($column_filters as $key => $column_filter)
        {
            if($column_filter && stripos($key, "custom_field_") !== false)
            {
                $custom_field_id = (int)str_replace("custom_field_", "", $key);
                
                if($custom_field_id)
                {
                    $field_alias = $table_alias = "custom_field_".$custom_field_id;
                    
                    $query .= ", {$table_alias}.value AS {$field_alias} ";
                }
            }
        }
    }

    return $query;
}

/*************************************
 * FUNCTION: RETURN REISKS QUERY SQL *
 *************************************/
function risks_unique_column_query_select()
{
    global $lang;
    
    $delimiter = "---";
    $risk_level_name_sql = sql_inherent_risk_level_display_expression('b');
    $lifecycle_stage_select = risk_lifecycle_stage_column_ready() ? "a.lifecycle_stage," : "";
    $approval_select = (function_exists('risk_approval_columns_ready') && risk_approval_columns_ready())
        ? "a.approval_status, a.approval_level, a.approved_by, a.approved_at,"
        : "";

    return "
        /*Risk columns*/
        a.id, 
        a.status,
        {$lifecycle_stage_select}
        {$approval_select}
        `associated_rc_entries`.`risk_mapping_risk_event` AS risk_mapping,
        GROUP_CONCAT(DISTINCT CONCAT(tc.name, '{$delimiter}', tc.id)  SEPARATOR '|') AS threat_mapping,
        (
            SELECT
                GROUP_CONCAT(DISTINCT CONCAT(t.tag, '{$delimiter}', t.id) ORDER BY t.tag ASC SEPARATOR '|')
            FROM
                tags t, tags_taggees tt 
            WHERE
                tt.tag_id = t.id AND tt.taggee_id=a.id AND tt.type='risk'
        ) AS risk_tags,
        
        CONCAT(i.name, '{$delimiter}', i.value) AS submitted_by_for_dropdown,
        CONCAT(v.name, '{$delimiter}', v.value) AS source_for_dropdown, 
        CONCAT(d.name, '{$delimiter}', d.value) AS category_for_dropdown,
        CONCAT(k.name, '{$delimiter}', k.value) AS project_for_dropdown, 
        (
            SELECT
                GROUP_CONCAT(DISTINCT CONCAT(location.name, '{$delimiter}', location.value) SEPARATOR '|')
            FROM
                location, risk_to_location rtl
            WHERE
                rtl.risk_id=a.id AND rtl.location_id=location.value
        ) AS location,
        CONCAT(j.name, '{$delimiter}', j.value) AS regulation_for_dropdown, 
        (
            SELECT
                GROUP_CONCAT(DISTINCT CONCAT(assets.name, '{$delimiter}', assets.id) SEPARATOR ', ')
            FROM
                assets, risks_to_assets rta
            WHERE
                rta.risk_id=a.id AND rta.asset_id=assets.id
        ) AS affected_assets,
        (
            SELECT
                GROUP_CONCAT(DISTINCT CONCAT(asset_groups.name, '{$delimiter}', asset_groups.id) SEPARATOR ', ')
            FROM
                asset_groups, risks_to_asset_groups rtag
            WHERE
                rtag.risk_id=a.id AND rtag.asset_group_id=asset_groups.id
        ) AS affected_asset_groups,
        (
            SELECT
                GROUP_CONCAT(DISTINCT CONCAT(tech.name, '{$delimiter}', tech.value) SEPARATOR '|')
            FROM
                technology tech, risk_to_technology rttg
            WHERE
                rttg.risk_id=a.id AND rttg.technology_id=tech.value
        ) AS technology,
        (
            SELECT
                GROUP_CONCAT(DISTINCT CONCAT(team.name, '{$delimiter}', team.value)  SEPARATOR '|')
            FROM
                team, risk_to_team rtt
            WHERE
                rtt.risk_id=a.id AND rtt.team_id=team.value
        ) AS team,
        (
            SELECT
                GROUP_CONCAT(DISTINCT CONCAT(u.name, '{$delimiter}', u.value) SEPARATOR '|')
            FROM
                user u, risk_to_additional_stakeholder rtas
            WHERE
                rtas.risk_id=a.id AND rtas.user_id=u.value
        ) AS additional_stakeholders,
        CONCAT(g.name, '{$delimiter}', g.value) AS owner_for_dropdown, 
        CONCAT(cu.name, '{$delimiter}', cu.value) AS closed_by_for_dropdown,
        CONCAT(cr.name, '{$delimiter}', cr.value) AS close_reason_for_dropdown,

        /*Mitigation columns*/
        CONCAT(r.name, '{$delimiter}', r.value) AS mitigation_effort_for_dropdown, 
        IF(s.valuation_level_name IS NULL OR s.valuation_level_name='', 
            CONCAT('\$', s.min_value, ' to \$', s.max_value, '{$delimiter}', s.min_value, '-', s.max_value),
            CONCAT('\$', s.min_value, ' to \$', s.max_value, '(', s.valuation_level_name, ')', '{$delimiter}', s.min_value, '-', s.max_value)
          ) mitigation_cost,
        CONCAT(t.name, '{$delimiter}', t.value) AS mitigation_owner_for_dropdown,
        CONCAT(q.name, '{$delimiter}', q.value) AS planning_strategy_for_dropdown,        
        (
            SELECT
                GROUP_CONCAT(DISTINCT CONCAT(team.name, '{$delimiter}', team.value) SEPARATOR '|')
            FROM
                team, mitigation_to_team mtt 
            WHERE
                mtt.mitigation_id=p.id AND mtt.team_id=team.value
        ) AS mitigation_team,
        GROUP_CONCAT(DISTINCT CONCAT(fc.short_name, '{$delimiter}', fc.id) SEPARATOR '|') mitigation_control_names,

        /*Review columns*/
        CONCAT(lu.name, '{$delimiter}', lu.value) AS reviewer_for_dropdown, 
        CONCAT(m.name, '{$delimiter}', m.value) AS next_step_for_dropdown, 

        /*Risk scoring columns*/
        b.scoring_method,

        /*Risk mapping columns*/
        `associated_rc_entries`.`risk_mapping_risk_grouping`,
        `associated_rc_entries`.`risk_mapping_risk`,
        `associated_rc_entries`.`risk_mapping_function`,

        /*Required for grouping*/
        {$risk_level_name_sql} as risk_level_name,
        a.submission_date,
        v.name AS source, 
        d.name AS category,
        (
        	SELECT
        		GROUP_CONCAT(DISTINCT team.value  SEPARATOR ',')
        	FROM
        		team, risk_to_team rtt
        	WHERE
        		rtt.risk_id=a.id AND rtt.team_id=team.value
        ) AS team_values,
        (
        	SELECT
        		GROUP_CONCAT(DISTINCT tech.value SEPARATOR ',')
        	FROM
        		technology tech, risk_to_technology rttg
        	WHERE
        		rttg.risk_id=a.id AND rttg.technology_id=tech.value
        ) AS technology_values,
        g.name AS owner,
        j.name AS regulation,
        k.name AS project,
        m.name AS next_step
    ";
}

/*************************************
 * FUNCTION: RETURN REISKS QUERY SQL *
 *************************************/
function risks_query_from($column_filters=[], $risks_by_team=0, $orderColumnName="", $query_type = 1)
{
    $query = "
            risks a
            LEFT JOIN risk_scoring b ON a.id = b.id
            LEFT JOIN category d ON a.category = d.value
            LEFT JOIN user g ON a.owner = g.value
            LEFT JOIN user i ON a.submitted_by = i.value
            LEFT JOIN frameworks j ON a.regulation = j.value
            LEFT JOIN projects k ON a.project_id = k.value
            LEFT JOIN mgmt_reviews l ON a.mgmt_review = l.id
            LEFT JOIN user lu ON l.reviewer = lu.value
            LEFT JOIN next_step m ON l.next_step = m.value
            LEFT JOIN closures o ON a.close_id = o.id
            LEFT JOIN user cu ON o.user_id = cu.value
            LEFT JOIN close_reason cr ON cr.value = o.close_reason
            LEFT JOIN mitigations p ON a.id = p.risk_id
            LEFT JOIN `mitigation_to_controls` mtc ON p.id = mtc.mitigation_id
            LEFT JOIN framework_controls fc ON mtc.control_id=fc.id AND fc.deleted=0
            LEFT JOIN planning_strategy q ON p.planning_strategy = q.value
            LEFT JOIN mitigation_effort r ON p.mitigation_effort = r.value
            LEFT JOIN asset_values s ON p.mitigation_cost = s.id
            LEFT JOIN user t ON p.mitigation_owner = t.value
            LEFT JOIN source v ON a.source = v.value
            LEFT JOIN threat_catalog tc ON FIND_IN_SET(tc.id, a.threat_catalog_mapping) > 0
            LEFT JOIN `temp_associated_risk_catalog_entries` associated_rc_entries ON `associated_rc_entries`.`risk_id` = `a`.`id`
    ";

    if ($query_type != 3) {
        $query .= "

            LEFT JOIN mitigation_accept_users mau ON a.id=mau.risk_id

            LEFT JOIN `temp_rsh_last_update_age` rsh_lua_30 ON `rsh_lua_30`.`risk_id` = `a`.`id` AND `rsh_lua_30`.`age_range` = '30-60'
            LEFT JOIN `temp_rsh_last_update_age` rsh_lua_60 ON `rsh_lua_60`.`risk_id` = `a`.`id` AND `rsh_lua_60`.`age_range` = '60-90'
            LEFT JOIN `temp_rsh_last_update_age` rsh_lua_90 ON `rsh_lua_90`.`risk_id` = `a`.`id` AND `rsh_lua_90`.`age_range` = '90+'

            LEFT JOIN `temp_rrsh_last_update_age` rrsh_lua_30 ON `rrsh_lua_30`.`risk_id` = `a`.`id` AND `rrsh_lua_30`.`age_range` = '30-60'
            LEFT JOIN `temp_rrsh_last_update_age` rrsh_lua_60 ON `rrsh_lua_60`.`risk_id` = `a`.`id` AND `rrsh_lua_60`.`age_range` = '60-90'
            LEFT JOIN `temp_rrsh_last_update_age` rrsh_lua_90 ON `rrsh_lua_90`.`risk_id` = `a`.`id` AND `rrsh_lua_90`.`age_range` = '90+'
            
        ";
    
        if(!empty($column_filters['location'])){
            $query .= "
            LEFT JOIN risk_to_location rtl ON a.id=rtl.risk_id
            ";
        }
        if(!empty($column_filters['technology'])){
            $query .= "
            LEFT JOIN risk_to_technology rttg ON a.id=rttg.risk_id
            ";
        }
        if(!empty($column_filters['mitigation_team'])){
            $query .= "
            LEFT JOIN mitigation_to_team mtt ON p.id=mtt.mitigation_id
            ";
        }
        if(!empty($column_filters['risk_tags'])){
            $query .= "
            LEFT JOIN tags_taggees tt ON tt.taggee_id = a.id AND tt.type = 'risk'
            ";
        }
        if(!empty($column_filters['affected_assets'])){
            $query .= "
            LEFT JOIN risks_to_assets rta ON a.id = rta.risk_id
            LEFT JOIN risks_to_asset_groups rtag ON a.id = rtag.risk_id
            ";
        }
    
        $contributing_risks = get_contributing_risks();
        foreach($contributing_risks as $contributing_risk) {
            $id = $contributing_risk['id'];
            $query .= "
            LEFT JOIN `temp_contributing_risk_impact_data` cri_data_{$id} ON `cri_data_{$id}`.`risk_scoring_id` = `a`.`id` AND `cri_data_{$id}`.`contributing_risks_id` = {$id}
            ";
        }
    
        $query .= "
            LEFT JOIN contributing_risks_likelihood cr_likelihood ON cr_likelihood.value = b.Contributing_Likelihood
            LEFT JOIN likelihood ON likelihood.value = b.CLASSIC_likelihood
            LEFT JOIN impact ON impact.value = b.CLASSIC_impact
        ";
        
        // If customization extra is enabled, set join tables for custom filters
        if(customization_extra())
        {
            $join_custom_table = false;
            foreach($column_filters as $key => $column_filter)
            {
                if($column_filter && stripos($key, "custom_field_") !== false)
                {
                    $custom_field_id = (int)str_replace("custom_field_", "", $key);
                    
                    if($custom_field_id)
                    {
                        $table_alias = "custom_field_".$custom_field_id;
    
                        $query .= "
                            LEFT JOIN custom_risk_data {$table_alias} ON a.id={$table_alias}.risk_id AND {$table_alias}.field_id={$custom_field_id} AND ( {$table_alias}.review_id=0 OR {$table_alias}.review_id=a.mgmt_review )
                        ";
    
                        if($table_alias == $orderColumnName) $join_custom_table = true;
                    }
                }
            }
            if(!$join_custom_table && stripos((string)$orderColumnName, "custom_field_") !== false){
                $custom_field_id = (int)str_replace("custom_field_", "", $orderColumnName);
                if($custom_field_id)
                {
                    $table_alias = "custom_field_".$custom_field_id;
    
                    $query .= "
                        LEFT JOIN custom_risk_data {$table_alias} ON a.id={$table_alias}.risk_id AND {$table_alias}.field_id={$custom_field_id} AND ( {$table_alias}.review_id=0 OR {$table_alias}.review_id=a.mgmt_review )
                    ";
    
                }
            }
        }
    }
    
    // If the team separation extra is enabled
    $team_separation_extra = team_separation_extra();
    if(!empty($column_filters['team']) || $team_separation_extra || $risks_by_team){
        $query .= "
            LEFT JOIN risk_to_team rtt ON a.id=rtt.risk_id
        ";
    }
    if(!empty($column_filters['additional_stakeholders']) || $team_separation_extra){
        $query .= "
            LEFT JOIN risk_to_additional_stakeholder rtas ON a.id=rtas.risk_id
        ";
    }

     return $query;
}

/**************************************
 * FUNCTION: RETURN DYNAMIC RISKS SQL *
 * query_type: 
 *      1: dynamic risk
 *      3: unique column
 **************************************/
function make_full_risks_sql($query_type, $status, $sort, $group, $column_filters=[], &$group_value_from_db="", &$custom_query="", &$bind_params=[], $having_query="", $orderColumnName="", $orderDir="asc", $risks_by_team=0, $teams=[], $owners=[], $regulations=[], $skip_team_separation=false, $optional_filters=false)
{
    $delimiter = "---";

    dynamic_risk_report_apply_pie_drill_custom_query($custom_query, $bind_params, $having_query, $group_value_from_db);

    $orderDir = strtolower($orderDir) == "asc" ? "ASC" : "DESC";
    // Check the status
    switch ($status)
    {
        // Open risks
        case 0:
                $status_query = " AND " . risk_lifecycle_open_where_sql('a') . " ";
                break;

        // Closed risks
        case 1:
                $status_query = " AND " . risk_lifecycle_closed_where_sql('a') . " ";
                break;

        // All risks
        case 2:
                $status_query = " AND 1 ";
                break;

        // Default to open risks
        default:
                $status_query = " AND " . risk_lifecycle_open_where_sql('a') . " ";
                break;
    }

    // Only apply the approval-status filter when the page explicitly asks for
    // it. Report tables without an approval control (e.g. the dynamic risk
    // report) must match the Excel export, which is not approval-filtered;
    // defaulting to APPROVED here silently hid PENDING_APPROVAL risks.
    $approval_filter = isset($_GET['approval_status'])
        ? reporting_approval_filter_from_request()
        : 'ALL';
    $status_query .= reporting_approval_filter_sql('a', $approval_filter);

    $user_id = isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0;
    if ($user_id > 0 && function_exists('get_risk_scope_filter')) {
        require_once realpath(__DIR__ . '/permissions.php');
        $scope_filter = get_risk_scope_filter($user_id);
        if ($scope_filter !== '1=1') {
            $scope_sql = str_replace(['risks.', '`risks`.'], ['a.', 'a.'], $scope_filter);
            // The generic RBAC scope is built from role scopes (role_scopes / rbac_assignments).
            // For the "My Risks by Team" report, a user must also see risks of the teams they
            // are a member of via user_to_team.
            if ($risks_by_team && function_exists('get_user_teams')) {
                $membership_scope_teams = sanitize_int_array(get_user_teams($user_id));
                if (!empty($membership_scope_teams)) {
                    $scope_sql = '(' . $scope_sql . ' OR a.team_id IN (' . implode(',', $membership_scope_teams) . '))';
                }
            }
            $status_query .= ' AND (' . $scope_sql . ') ';
        }
    }

    // If this is risks_by_teams page, or the dynamic report's optional
    // team/owner/regulation filters are active.
    if ($risks_by_team || $optional_filters)
    {
        $team_querys = array();
        
        $params = array();

        // GLOBAL viewers (AUDITOR etc.) may filter any team; others are limited to membership.
        // (Only applies to the risks_by_teams report — optional filters don't change scope.)
        $may_view_all = false;
        if ($risks_by_team && $user_id > 0) {
            if (!function_exists('rbac_scope_user_may_view_all')) {
                require_once realpath(__DIR__ . '/rbac_scope.php');
            }
            $may_view_all = rbac_scope_user_may_view_all($user_id);
        }

        $allowed_team_ids = [];
        $membership_team_ids = [];
        $session_uid = (int) ($_SESSION['uid'] ?? 0);
        if ($risks_by_team && !$may_view_all && $session_uid > 0) {
            if (function_exists('get_user_teams')) {
                $membership_team_ids = sanitize_int_array(get_user_teams($session_uid));
                $allowed_team_ids = $membership_team_ids;
            }

            // Unified RBAC role scopes (role_scopes / rbac_assignments) also grant team
            // visibility. Merge TEAM scopes and expand CENTER scopes to their member teams
            // so the dropdown allows selecting every team the user has access to.
            if (function_exists('get_user_assignments')) {
                $center_scope_ids = [];
                foreach (get_user_assignments($session_uid) as $assignment) {
                    if (($assignment['scope_type'] ?? '') === 'TEAM' && !empty($assignment['team_id'])) {
                        $allowed_team_ids[] = (int) $assignment['team_id'];
                    } elseif (($assignment['scope_type'] ?? '') === 'CENTER' && !empty($assignment['center_id'])) {
                        $center_scope_ids[] = (int) $assignment['center_id'];
                    }
                }
                $center_scope_ids = array_values(array_unique(array_filter($center_scope_ids)));
                if (!empty($center_scope_ids)) {
                    try {
                        $center_scope_in = implode(',', $center_scope_ids);
                        $db2 = db_open();
                        $qres = $db2->query("SELECT `value` FROM `team` WHERE `center_id` IN ({$center_scope_in})");
                        while ($qrow = $qres->fetch(PDO::FETCH_COLUMN)) {
                            $allowed_team_ids[] = (int) $qrow;
                        }
                        db_close($db2);
                    } catch (Throwable $e) {
                        error_log('[reporting] expand center scope teams: ' . $e->getMessage());
                    }
                }
                $allowed_team_ids = array_values(array_unique(array_filter($allowed_team_ids)));
            }
        }

        // If no teams were selected, default to the user's membership teams (user_to_team);
        // fall back to the full RBAC-visible set when the user has no user_to_team membership.
        // (Only for the risks_by_teams report; optional filters leave empty = no filter.)
        if ($risks_by_team && (!is_array($teams) || count($teams) === 0)) {
            $teams = !empty($membership_team_ids) ? $membership_team_ids : $allowed_team_ids;
        }

        // If at least one team was selected
        if($teams) {

            $team_filter = [];

            if (($position = array_search(0, $teams)) !== false) {
                unset($teams[$position]);
                $team_filter []= "rtt.team_id IS NULL";
            }

            // Sanitize input data
            $teams = sanitize_int_array($teams);

            // Restrict to allowed teams (if available)
            if (!empty($allowed_team_ids)) {
                $teams = array_values(array_intersect($teams, $allowed_team_ids));
            }
            
            // Make sure there's data left after the sanitization
            if (!empty($teams)) {
                $team_filter []= "rtt.team_id IN (" . implode(",", $teams) . ")";
            }
            
            // If there's anything to filter on
            if (!empty($team_filter)) {
                $team_querys []= "(" . implode(" OR ", $team_filter) . ")";
            }
        }

        // If at least one owner was selected
        if($owners){
            $teamsArray = array();
            foreach($owners as $owner){
                $bind_name = "team_owner_param".count($params);
                $params[$bind_name] = $owner;
                $teamsArray[] = "a.owner = :". $bind_name;
            }
            $team_query_string = "(".implode(" OR ", $teamsArray).")";
            array_push($team_querys, $team_query_string);
        }

        // If at least one control regulation was selected
        if ($regulations) {
            $regulations = array_map('strval', (array) $regulations);
            $reg_filter = [];
            if (($position = array_search('0', $regulations, true)) !== false) {
                unset($regulations[$position]);
                $reg_filter[] = "(a.regulation IS NULL OR a.regulation = 0 OR a.regulation = '')";
            }
            $regulations = sanitize_int_array($regulations);
            if (!empty($regulations)) {
                $bind_name = 'team_regulation_param' . count($params);
                $params[$bind_name] = implode(',', $regulations);
                $reg_filter[] = "FIND_IN_SET(a.regulation, :{$bind_name})";
            }
            if (!empty($reg_filter)) {
                $team_querys[] = '(' . implode(' OR ', $reg_filter) . ')';
            }
        }
        $team_query = implode(" AND ", $team_querys);
        if($team_query){
            $custom_query .= " AND (". $team_query . ")";
        } elseif ($risks_by_team && !$may_view_all) {
            $custom_query .= " AND 0 ";
        }
        $bind_params = array_merge($bind_params, $params);
    }
    
    if($custom_query){
        $status_query .= $custom_query;
    }

    $orderDir = (strtolower($orderDir) == "asc") ? "ASC" : "DESC";
    $sort_name = "none";


    switch ($orderColumnName)
    {
        case "id":
            $sort_name = " a.id {$orderDir} ";
            break;
        case "risk_status":
            if (risk_lifecycle_stage_column_ready()) {
                $sort_name = " lifecycle_stage {$orderDir} ";
            } else {
                $sort_name = " status {$orderDir} ";
            }
            break;
        case "subject":
            // If the encryption extra is enabled, sort by order_by_subject field
            if (encryption_extra())
            {
                $sort_name = " a.order_by_subject {$orderDir} ";
            }
            else
            {
                $sort_name = " a.subject {$orderDir} ";
            }

            break;
        case "mitigation_planned":
            $sort_name = " mitigation_id {$orderDir} ";
            break;
        case "mitigation_effort":
            $sort_name = " r.value {$orderDir} ";
            break;
        case "mitigation_cost":
            $sort_name = " mitigation_min_cost {$orderDir} ";
            break;
        case "mitigation_controls":
            $sort_name = " mitigation_control_names {$orderDir} ";
            break;
        case "next_review_date":
            $sort_name = " next_review {$orderDir} ";
            break;
        case "closed_by":
        case "close_reason":
        case "close_out":
            $sort_name = " {$orderColumnName} {$orderDir} ";
            break;
        case "comments":
            if (!encryption_extra())
            {
                $sort_name = " l.comments {$orderDir} ";
            }
            break;
        // Add fields here that are sorted in code to prevent adding sorting logic for them into the query
        case "management_review":
        case "":
        case null:
            $sort_name = "none";
            break;
        default:
            if (preg_match('/^[A-Za-z0-9_]+$/',$orderColumnName)){
                if(stripos($orderColumnName, "custom_field_") !== false){
                    $sort_name = " `{$orderColumnName}`.value {$orderDir} ";
                } else if(stripos($orderColumnName, "Contributing_Impact_") !== false) {
                    $impact_id = str_ireplace("Contributing_Impact_", "", $orderColumnName);
                    $sort_name = " cs_impacts_{$impact_id}.name {$orderDir} ";
                } else if(stripos($orderColumnName, "CLASSIC_") !== false || stripos($orderColumnName, "CVSS_") !== false || stripos($orderColumnName, "DREAD_") !== false || stripos($orderColumnName, "OWASP_") !== false || stripos($orderColumnName, "Contributing_") !== false) {
                    $sort_name = " b.`{$orderColumnName}` {$orderDir} ";
                } else if(stripos($orderColumnName, "calculated_risk_") !== false || stripos($orderColumnName, "residual_risk_") !== false) {
                    $sort_name = "`{$orderColumnName}`+0 {$orderDir} ";
                } else {
                    $orderColumnName = sqli_filter($orderColumnName);
                    $sort_name = "`{$orderColumnName}` {$orderDir}";
                }
            }
            break;
    }
    
    list($group_name, $order_query) = get_group_name_for_dynamic_risk($group, $sort_name);

    $filter_query = "";
    
    // If the team separation extra is enabled
    if (team_separation_extra() && !$skip_team_separation)
    {
        // Include the team separation extra
        require_once(realpath(__DIR__ . '/../extras/separation/index.php'));

        // Get the separation query string
        $separation_query = get_user_teams_query("a", false, true);

        $filter_query .= $separation_query;
    }

    /*
     Added temporary tables to replace some joins that had an impact on performance.
     
     `rrsh_last_update_age_base` - gathering the base data of `residual_risk_scoring_history`and adding additional information like the days since
     the last update(age) and in which age range the history is in.
     `rrsh_last_update_age` - Using the `rrsh_last_update_age_base` table's data but only keeps the latest entry in each range for each risk
     `rsh_last_update_age_base` and `rsh_last_update_age` does the same with the `risk_scoring_history` data
     `risk_scoring_history` - created to replace joining `contributing_risks_impact` and `risk_scoring_contributing_impacts` tables to reduce
     main query's runtime
     */
    // Adding a unique key at the end of the temporary tables so if multiple requests come in they're not deleting eachother's temporary tables
    $unique_key = '_' . time() . '_' . generate_token(5);
    
    $create_temporary_tables = "
        CREATE TABLE `temp_rrsh_last_update_age_base{$unique_key}`
        SELECT
            CASE
                WHEN `lua`.`age` < 30 THEN '-30'
                WHEN `lua`.`age` >= 30 AND `lua`.`age` < 60 THEN '30-60'
                WHEN `lua`.`age` >= 60 AND `lua`.`age` < 90 THEN '60-90'
                WHEN `lua`.`age` >= 90 THEN '90+'
            END AS age_range,
            `lua`.*
        FROM
            (/*(1) Select the base data from the `residual_risk_scoring_history` table plus calculate the age of each entry*/
                SELECT
                    `sh`.`id` AS id,
                    `sh`.`risk_id` AS risk_id,
                    `sh`.`last_update` AS last_update,
                    DATEDIFF(NOW(), `sh`.`last_update`) AS age,
                    `sh`.`residual_risk` AS residual_risk
                FROM
                    `residual_risk_scoring_history` sh
                GROUP BY
                    `sh`.`last_update`
            ) lua;
        /*(4) Create the 'temporary' table for data from the `residual_risk_scoring_history` table*/
        CREATE TABLE `temp_rrsh_last_update_age{$unique_key}`(
            PRIMARY KEY(`risk_id`, `age_range`),
            INDEX (`age_range`, `risk_id`)
        )
        /*(3) Select the latest entry for each age range*/
        SELECT
            `lua`.*
        FROM
            `temp_rrsh_last_update_age_base{$unique_key}` lua
            LEFT JOIN `temp_rrsh_last_update_age_base{$unique_key}` lua2 ON `lua`.`risk_id` = `lua2`.`risk_id` AND `lua`.`age_range` = `lua2`.`age_range` AND `lua`.`last_update` < `lua2`.`last_update`
        WHERE
            `lua2`.`id` IS NULL;
        CREATE TABLE `temp_rsh_last_update_age_base{$unique_key}`
        SELECT
            CASE
                WHEN `lua`.`age` < 30 THEN '-30'
                WHEN `lua`.`age` >= 30 AND `lua`.`age` < 60 THEN '30-60'
                WHEN `lua`.`age` >= 60 AND `lua`.`age` < 90 THEN '60-90'
                WHEN `lua`.`age` >= 90 THEN '90+'
            END AS age_range,
            `lua`.*
        FROM
            (/*(1) Select the base data from the `risk_scoring_history` table plus calculate the age of each entry*/
                SELECT
                    `sh`.`id` AS id,
                    `sh`.`risk_id` AS risk_id,
                    `sh`.`last_update` AS last_update,
                    DATEDIFF(NOW(), `sh`.`last_update`) AS age,
                    `sh`.`calculated_risk` AS calculated_risk
                FROM
                    `risk_scoring_history` sh
                GROUP BY
                    `sh`.`last_update`
            ) lua;
            
        /*(4) Create the 'temporary' table for data from the `risk_scoring_history` table*/
        CREATE TABLE `temp_rsh_last_update_age{$unique_key}`(
            PRIMARY KEY(`risk_id`, `age_range`),
            INDEX (`age_range`, `risk_id`)
        )
        SELECT
            `lua`.*
        FROM
            `temp_rsh_last_update_age_base{$unique_key}` lua
            LEFT JOIN `temp_rsh_last_update_age_base{$unique_key}` lua2 ON `lua`.`risk_id` = `lua2`.`risk_id` AND `lua`.`age_range` = `lua2`.`age_range` AND `lua`.`last_update` < `lua2`.`last_update`
        WHERE
            `lua2`.`id` IS NULL;

        /*Create the 'temporary' table for data from the `risk_scoring_contributing_impacts` and `contributing_risks_impact` tables*/
        CREATE TABLE `temp_contributing_risk_impact_data{$unique_key}`(
            PRIMARY KEY(`risk_scoring_id`, `contributing_risks_id`),
            INDEX (`contributing_risks_id`, `risk_scoring_id`)
        )
        SELECT
            `rs_impacts`.`risk_scoring_id`,
            `cs_impacts`.`contributing_risks_id`,
            `cs_impacts`.`value`,
            `cs_impacts`.`name`
        FROM
        	`risk_scoring_contributing_impacts` rs_impacts
          	LEFT JOIN `contributing_risks_impact` cs_impacts ON `cs_impacts`.`value` = `rs_impacts`.`impact` AND `cs_impacts`.`contributing_risks_id` = `rs_impacts`.`contributing_risk_id`;

        /*Create temporary table for the risk catalog entries grouped by the risk id for easier querying*/
        CREATE TABLE `temp_associated_risk_catalog_entries{$unique_key}`(
            PRIMARY KEY(`risk_id`)
        )
    ";

    // The data in the temp_associated_risk_catalog_entries temporary table depends on the query type
    if ($query_type == 3) { // column unique data
        $create_temporary_tables .= "
        SELECT
            `rsk`.`id` AS risk_id,
            GROUP_CONCAT(DISTINCT CONCAT(`rg`.`name`, '{$delimiter}', `rg`.`value`)  SEPARATOR '|') AS risk_mapping_risk_grouping,
            GROUP_CONCAT(DISTINCT CONCAT(`rc`.`number`, '{$delimiter}', `rc`.`id`)  SEPARATOR '|') AS risk_mapping_risk,
            GROUP_CONCAT(DISTINCT CONCAT(`rc`.`name`, '{$delimiter}', `rc`.`id`)  SEPARATOR '|') AS risk_mapping_risk_event,
            GROUP_CONCAT(DISTINCT CONCAT(`rf`.`name`, '{$delimiter}', `rf`.`value`)  SEPARATOR '|') AS risk_mapping_function
        FROM
            `risks` rsk
            LEFT JOIN `risk_catalog` rc ON FIND_IN_SET(`rc`.`id`, `rsk`.`risk_catalog_mapping`)
            LEFT JOIN `risk_grouping` rg ON `rc`.`grouping` = `rg`.`value`
            LEFT JOIN `risk_function` rf ON `rc`.`function` = `rf`.`value`
        GROUP BY
            `rsk`.`id`;
        ";
    } else {
        $create_temporary_tables .= "
        SELECT
            `rsk`.`id` AS risk_id,
            GROUP_CONCAT(DISTINCT `rc`.`id` SEPARATOR ',') AS risk_mapping_risk_catalog_ids,
            GROUP_CONCAT(`rg`.`name` SEPARATOR ', ') AS risk_mapping_risk_grouping,
            GROUP_CONCAT(DISTINCT `rg`.`value` SEPARATOR ',') AS risk_mapping_risk_grouping_ids,
            GROUP_CONCAT(`rc`.`number` SEPARATOR ', ') AS risk_mapping_risk,
            GROUP_CONCAT(`rc`.`name` SEPARATOR ', ') AS risk_mapping_risk_event,
            GROUP_CONCAT(`rc`.`description` SEPARATOR ', ') AS risk_mapping_description,
            GROUP_CONCAT(`rf`.`name` SEPARATOR ', ') AS risk_mapping_function,
            GROUP_CONCAT(DISTINCT `rf`.`value` SEPARATOR ',') AS risk_mapping_function_ids
        FROM
            `risk_catalog` rc
            LEFT JOIN `risk_grouping` rg ON `rc`.`grouping` = `rg`.`value`
            LEFT JOIN `risk_function` rf ON `rc`.`function` = `rf`.`value`
            LEFT JOIN `risks` rsk ON FIND_IN_SET(`rc`.`id`, `rsk`.`risk_catalog_mapping`)
        WHERE
            `rsk`.`id` IS NOT NULL
        GROUP BY
            `rsk`.`id`;
        ";
    }

    /**
    * Query Type = 1
    *   Return total count
    */
    if($query_type == 1){
        $query = " SELECT SQL_CALC_FOUND_ROWS ".risks_query_select($column_filters);
    }
    /**
    * Query Type = 2
    *   No return total count
    */
    elseif($query_type == 2){
        $query = " SELECT ".risks_query_select($column_filters);
    }
    /**
    * Query Type = 3
    *   Unique column filter
    */
    elseif($query_type == 3){
        $query = " SELECT ".risks_unique_column_query_select();
    }
    
    $having_query .= " AND ".get_group_query_for_dynamic_risk($group, $group_value_from_db, "");

    $query .= " FROM ".risks_query_from($column_filters, ($risks_by_team || ($optional_filters && !empty($teams))), $orderColumnName, $query_type)."\n"
        ." WHERE 1 "
        .$filter_query."\n" 
        .$status_query."\n"
        ." GROUP BY a.id "
        ." HAVING 1 "
        .$having_query."\n"
        .$order_query."\n"
    ;

    // Adding the unique key to the table names in the query
    $query = str_replace('temp_rrsh_last_update_age', "temp_rrsh_last_update_age{$unique_key}", $query);
    $query = str_replace('temp_rsh_last_update_age', "temp_rsh_last_update_age{$unique_key}", $query);
    $query = str_replace('temp_contributing_risk_impact_data', "temp_contributing_risk_impact_data{$unique_key}", $query);
    $query = str_replace('temp_associated_risk_catalog_entries', "temp_associated_risk_catalog_entries{$unique_key}", $query);

    $drop_temporary_tables = "
        /*Drop 'temporary' tables.*/
        DROP TABLE IF EXISTS `temp_rrsh_last_update_age{$unique_key}`;
        DROP TABLE IF EXISTS `temp_rsh_last_update_age{$unique_key}`;
        DROP TABLE IF EXISTS `temp_rrsh_last_update_age_base{$unique_key}`;
        DROP TABLE IF EXISTS `temp_rsh_last_update_age_base{$unique_key}`;
        DROP TABLE IF EXISTS `temp_contributing_risk_impact_data{$unique_key}`;
        DROP TABLE IF EXISTS `temp_associated_risk_catalog_entries{$unique_key}`;
    ";

    return [
        $query,
        $group_name,
        $create_temporary_tables,
        $drop_temporary_tables
    ];
}

/*********************************************
 * FUNCTION: RETURN QUERY TYPE BY PARAMETERS *
 *********************************************/
function get_query_type($need_total_count)
{
    if($need_total_count)
    {
        $query_type = 1;
    }
    else
    {
        $query_type = 2;
    }
    
    return $query_type;
}

/******************************************
 * FUNCTION: GET DATA FOR ONLY DYNAMIC RISK
 ******************************************/
function get_risks_only_dynamic($need_total_count, $status, $sort, $group, $column_filters, &$rowCount, $start=0, $length=10, $group_value_from_db="", $custom_query="", $bind_params=[], $orderColumnName=null, $orderDir="asc", $risks_by_team=0, $teams=[], $owners=[], $regulations=[], $skip_team_separation=false, $optional_filters=false)
{
    global $lang;

    // Allow this to run as long as necessary
    ini_set('max_execution_time', 0);

    // Constants for encrypt column names
    $encrypt_column_names = ["subject", "risk_assessment", "additional_notes", "current_solution", "security_requirements", "security_recommendations", "comments"];
    
    // Requested encrypt column names
    $requested_manual_column_filters = [];
    if($orderColumnName == "management_review") $requested_manual_column_filters['mgmt_review'] = "";

    $havings = [];
    $having_query = "";
    $custom_date_filter = [];
    $date_fields = array("submission_date", "review_date", "planning_date", "mitigation_date", "closure_date");
    // If Column filters exist, make where query
    if($column_filters)
    {
        $wheres = [];
        foreach($column_filters as $name => $column_filter)
        {
            if(!$column_filter) continue;
            $empty_filter = false;
            // If encryption extra is enabled and Column is a encrypted field
            if((encryption_extra() && in_array($name, $encrypt_column_names)) || $name == "next_review_date" || $name == "management_review" || $name == "id" || $name == "project_status" || in_array($name, $date_fields))
            {
                $requested_manual_column_filters[$name] = $column_filter;
            }
            elseif($name == "mitigation_planned")
            {
                if($column_filter[0] == "_empty") {
                    $column_filter[0] = "Mg==";
                    $empty_filter = true;
                }
                $column_filter = array_map("base64_decode", $column_filter);
                $mitigation_wheres = [];
                // If mitigation planned is YES
                if(in_array(1, $column_filter))
                {
                    $mitigation_wheres[] = " p.id IS NOT NULL ";
                }
                // If mitigation planned is NO
                if(in_array(2, $column_filter))
                {
                    $mitigation_wheres[] = " p.id IS NULL ";
                }
                $wheres[] = " (". implode(" OR ", $mitigation_wheres) . ") ";
            }
            elseif($name == "mitigation_accepted")
            {
                if($column_filter[0] == "_empty") {
                    $column_filter[0] = "Mg==";
                    $empty_filter = true;
                }
                $column_filter = array_map("base64_decode", $column_filter);
                $mitigation_wheres = [];
                // If mitigation accepted is YES
                if(in_array(1, $column_filter))
                {
                    $mitigation_wheres[] = " mau.risk_id IS NOT NULL ";
                }
                // If mitigation accepted is NO
                if(in_array(2, $column_filter))
                {
                    $mitigation_wheres[] = " mau.risk_id IS NULL ";
                }
                $wheres[] = " (". implode(" OR ", $mitigation_wheres) . ") ";
            }
            elseif($name == "affected_assets")
            {
                $asset_filters = $group_filters = [];
                if($column_filter[0] == "_empty") {
                    $column_filter[0] = "-asset";
                    $empty_filter = true;
                }
                
                // Get asset and asset group values from column filter values
                foreach($column_filter as $value)
                {
                    if(stripos($value, "asset") !== false)
                    {
                        $asset_filters[] = base64_decode(trim(str_replace("-asset", "", $value)));
                    }
                    elseif(stripos($value, "group") !== false)
                    {
                        $group_filters[] = base64_decode(trim(str_replace("-group", "", $value)));
                    }
                }
                
                $affected_assets_or_wheres = [];
                
                // Create query by asset filters
                if(count($asset_filters) > 0)
                {
                    $bind_param_name = "column_filter_". md5("affected_assets");
                    if($empty_filter) $affected_assets_or_wheres[] = "(FIND_IN_SET(rta.asset_id, :{$bind_param_name}) OR rta.asset_id IS NULL)";
                    else $affected_assets_or_wheres[] = " FIND_IN_SET(rta.asset_id, :{$bind_param_name}) ";
                    $bind_params[$bind_param_name] = implode(",", $asset_filters);
                }
                
                // Create query asset_group filters
                if(count($group_filters) > 0)
                {
                    $bind_param_name = "column_filter_". md5("affected_asset_groups");
                    $affected_assets_or_wheres[] = " FIND_IN_SET(rtag.asset_group_id, :{$bind_param_name}) ";
                    $bind_params[$bind_param_name] = implode(",", $group_filters);
                    $bind_param_name = "column_filter_". md5("affected_asset_ids_from_groups");
                    $affected_assets_or_wheres[] = " FIND_IN_SET(rta.asset_id, :{$bind_param_name}) ";
                    $asset_ids = get_asset_ids_from_groups($group_filters);
                    $bind_params[$bind_param_name] = implode(",", $asset_ids);
                }
                
                if(count($affected_assets_or_wheres) > 0)
                    $wheres[] = " ( " . implode(" OR ", $affected_assets_or_wheres) . " ) ";
                
            }
            elseif($name == "team") {

                $team_filter = [];
                if($column_filter[0] == "_empty") {
                    unset($column_filter[0]);
                    $team_filter []= "rtt.team_id IS NULL";
                }
                
                // Sanitize input data
                $column_filter = sanitize_int_array(array_map("base64_decode", $column_filter));

                if (!empty($column_filter)) {
                    $team_filter []= "rtt.team_id IN (" . implode(",", $column_filter) . ")";
                }
                
                if (!empty($team_filter)) {
                    $wheres []= "(" . implode(" OR ", $team_filter) . ")";
                }
            }
            else
            {
                // DataTables' dynamic column filters often send base64-encoded values.
                // The code below only decodes arrays, but single-select filters can arrive as a scalar string
                // (e.g. owner="OQ==" for user id 9). Decode such scalar values so filters work consistently.
                if (!is_array($column_filter) && is_string($column_filter) && $column_filter !== '') {
                    $candidate = trim($column_filter);
                    // Heuristic: only treat as base64 if it's a valid base64 string and round-trips.
                    if ($candidate !== '' && (strlen($candidate) % 4 === 0)) {
                        $decoded = base64_decode($candidate, true);
                        if ($decoded !== false && $decoded !== '' && base64_encode($decoded) === $candidate) {
                            $column_filter = $decoded;
                        }
                    }
                }

                // If column filter is array, decode base64 filter values
                if(is_array($column_filter))
                {
                    if($column_filter[0] == "_empty") {
                        unset($column_filter[0]);
                        $empty_filter = true;
                    }
                    $column_filter = array_map("base64_decode", $column_filter);

                    // For the status we need the original value there so we can escape the ',' character
                    if (!in_array($name, ['risk_status', 'lifecycle_stage'])) {
                        $column_filter = implode(",", $column_filter);
                    }
                }

                $bind_param_name = "column_filter_". md5($name);

                switch($name){
                    // case "id":
                    //     $wheres[] = display-risk-id filter via risk_parse_input_id() (legacy SQL alias removed);
                    //     $bind_params[$bind_param_name] = $column_filter;
                    // break;
                    case "lifecycle_stage":
                        if (!risk_lifecycle_stage_column_ready()) {
                            break;
                        }
                        if($empty_filter) $wheres[] = "(FIND_IN_SET(a.lifecycle_stage, :{$bind_param_name}) OR a.lifecycle_stage IS NULL)";
                        else $wheres[] = " FIND_IN_SET(a.lifecycle_stage, :{$bind_param_name}) ";
                        $bind_params[$bind_param_name] = is_array($column_filter) ? implode(",", $column_filter) : $column_filter;
                    break;
                    case "approval_status":
                        if (!function_exists('risk_approval_columns_ready') || !risk_approval_columns_ready()) {
                            break;
                        }
                        if($empty_filter) $wheres[] = "(FIND_IN_SET(a.approval_status, :{$bind_param_name}) OR a.approval_status IS NULL)";
                        else $wheres[] = " FIND_IN_SET(a.approval_status, :{$bind_param_name}) ";
                        $bind_params[$bind_param_name] = is_array($column_filter) ? implode(",", $column_filter) : $column_filter;
                    break;
                    case "approval_level":
                        if (!function_exists('risk_approval_columns_ready') || !risk_approval_columns_ready()) {
                            break;
                        }
                        $wheres[] = " FIND_IN_SET(a.approval_level, :{$bind_param_name}) ";
                        $bind_params[$bind_param_name] = is_array($column_filter) ? implode(",", $column_filter) : $column_filter;
                    break;
                    case "risk_status":
                        // What we're doing here is that we're replacing , with | in both the status and in the statuses we're looking for
                        // because FIND_IN_SET() was interpreting the , in the second parameter as a separator
                        if($empty_filter) $wheres[] = "(FIND_IN_SET(REPLACE(a.status, ',', '|'), :{$bind_param_name}) OR a.status IS NULL)";
                        else $wheres[] = " FIND_IN_SET(REPLACE(a.status, ',', '|'), :{$bind_param_name}) ";
                        $bind_params[$bind_param_name] = is_array($column_filter) ? implode(",", array_map(fn($e) => str_replace(',', '|', $e), $column_filter)) : $column_filter;
                    break;
                    case "risk_assessment":
                        $wheres[] = " a.assessment like :{$bind_param_name} ";
                        $bind_params[$bind_param_name] = "%{$column_filter}%";
                    break;
                    case "additional_notes":
                        $wheres[] = " a.notes like :{$bind_param_name} ";
                        $bind_params[$bind_param_name] = "%{$column_filter}%";
                    break;
                    case "reference_id":
                    case "control_number":
                    case "subject":
                        $wheres[] = " a.{$name} like :".$bind_param_name;
                        $bind_params[$bind_param_name] = "%{$column_filter}%";
                    break;
                    case "current_solution":
                    case "security_requirements":
                    case "security_recommendations":
                    case "mitigation_percent":
                        $wheres[] = " p.{$name} like :".$bind_param_name;
                        $bind_params[$bind_param_name] = "%{$column_filter}%";
                    break;
                    case "regulation":
                        if($empty_filter) {
                            // It's possible that the regulation is not empty, just points to an invalid/missing framework, in which case it is considered unassigned
                            $wheres[] = " (FIND_IN_SET(a.regulation, :{$bind_param_name}) OR j.value is null) ";
                            $column_filter .= ",0";
                        } else {
                            $wheres[] = " FIND_IN_SET(a.regulation, :{$bind_param_name}) ";
                        }
                        $bind_params[$bind_param_name] = $column_filter;
                    break;
                    case "source":
                    case "category":
                    case "owner":
                    case "submitted_by":
                        $wheres[] = " FIND_IN_SET(a.{$name}, :{$bind_param_name}) ";
                        if($empty_filter) $column_filter .= ",0";
                        $bind_params[$bind_param_name] = $column_filter;
                    break;
                    case "reviewer":
                        if($empty_filter) $wheres[] = " (FIND_IN_SET(l.{$name}, :{$bind_param_name}) OR l.{$name} IS NULL)";
                        else $wheres[] = " FIND_IN_SET(l.{$name}, :{$bind_param_name}) ";
                        $bind_params[$bind_param_name] = $column_filter;
                    break;
                    case "next_step":
                        if($empty_filter) $wheres[] = " (FIND_IN_SET(l.{$name}, :{$bind_param_name}) OR l.{$name} IS NULL)";
                        else $wheres[] = " FIND_IN_SET(l.{$name}, :{$bind_param_name}) ";
                        $bind_params[$bind_param_name] = $column_filter;
                    break;
                    case "project":
                        $wheres[] = " FIND_IN_SET(a.project_id, :{$bind_param_name}) ";
                        if($empty_filter) $column_filter .= ",0";
                        $bind_params[$bind_param_name] = $column_filter;
                    break;
                    case "location":
                        if($empty_filter) $wheres[] = "(FIND_IN_SET(rtl.location_id, :{$bind_param_name}) OR rtl.location_id IS NULL)";
                        else $wheres[] = " FIND_IN_SET(rtl.location_id, :{$bind_param_name}) ";
                        $bind_params[$bind_param_name] = $column_filter;
                    break;
                    case "additional_stakeholders":
                        if($empty_filter) $wheres[] = "(FIND_IN_SET(rtas.user_id, :{$bind_param_name}) OR rtas.user_id IS NULL)";
                        else $wheres[] = " FIND_IN_SET(rtas.user_id, :{$bind_param_name}) ";
                        $bind_params[$bind_param_name] = $column_filter;
                    break;
                    case "technology":
                        if($empty_filter) $wheres[] = "(FIND_IN_SET(rttg.technology_id, :{$bind_param_name}) OR rttg.technology_id IS NULL)";
                        else $wheres[] = " FIND_IN_SET(rttg.technology_id, :{$bind_param_name}) ";
                        $bind_params[$bind_param_name] = $column_filter;
                    break;
                    case "risk_tags":
                        if($empty_filter) $wheres[] = "(FIND_IN_SET(tt.tag_id, :{$bind_param_name}) OR tt.tag_id IS NULL)";
                        else $wheres[] = " FIND_IN_SET(tt.tag_id, :{$bind_param_name}) ";
                        $bind_params[$bind_param_name] = $column_filter;
                    break;
                    case "scoring_method":
                        if($empty_filter) $wheres[] = "(FIND_IN_SET(b.scoring_method, :{$bind_param_name}) OR b.scoring_method IS NULL)";
                        else $wheres[] = " FIND_IN_SET(b.scoring_method, :{$bind_param_name}) ";
                        $bind_params[$bind_param_name] = $column_filter;
                    break;
                    case "planning_strategy":
                    case "mitigation_effort":
                    case "mitigation_owner":
                        if($empty_filter) $wheres[] = "(FIND_IN_SET(p.{$name}, :{$bind_param_name}) OR p.{$name} IS NULL)";
                        else $wheres[] = " FIND_IN_SET(p.{$name}, :{$bind_param_name}) ";
                        $bind_params[$bind_param_name] = $column_filter;
                    break;
                    case "mitigation_cost":
                        if($empty_filter) $wheres[] = "(FIND_IN_SET(CONCAT(s.min_value, '-', s.max_value), :{$bind_param_name}) OR s.min_value IS NULL OR s.max_value IS NULL)";
                        else $wheres[] = " FIND_IN_SET(CONCAT(s.min_value, '-', s.max_value), :{$bind_param_name}) ";
                        $bind_params[$bind_param_name] = $column_filter;
                    break;
                    case "mitigation_team":
                        if($empty_filter) $wheres[] = $wheres[] = "( FIND_IN_SET(mtt.team_id, :{$bind_param_name}) OR mtt.team_id IS NULL)";
                        else $wheres[] = " FIND_IN_SET(mtt.team_id, :{$bind_param_name}) ";
                        $bind_params[$bind_param_name] = $column_filter;
                    break;
                    case "mitigation_controls":
                        if($empty_filter) $wheres[] = "( FIND_IN_SET(mtc.control_id, :{$bind_param_name}) OR mtc.control_id IS NULL) ";
                        else $wheres[] = " FIND_IN_SET(mtc.control_id, :{$bind_param_name}) ";
                        $bind_params[$bind_param_name] = $column_filter;
                    break;
                    case "submission_date":
                    case "review_date":
                        $wheres[] = " a.{$name} like :{$bind_param_name} ";
                        $bind_params[$bind_param_name] = "%{$column_filter}%";
                    break;
                    case "planning_date":
                        $wheres[] = " p.{$name} like :{$bind_param_name} ";
                        $bind_params[$bind_param_name] = "%{$column_filter}%";
                    break;
                    case "closure_date":
                        $wheres[] = " o.{$name} like :{$bind_param_name} ";
                        $bind_params[$bind_param_name] = "%{$column_filter}%";
                    break;
                    case "mitigation_date":
                        $wheres[] = " p.submission_date like :{$bind_param_name} ";
                        $bind_params[$bind_param_name] = "%{$column_filter}%";
                    break;
                    case "comments":
                        $wheres[] = " l.comments like :{$bind_param_name} ";
                        $bind_params[$bind_param_name] = "%{$column_filter}%";
                    break;
                    case "calculated_risk":
                    case "residual_risk":
                    case "days_open":
                    case "calculated_risk_30":
                    case "calculated_risk_60":
                    case "calculated_risk_90":
                    case "residual_risk_30":
                    case "residual_risk_60":
                    case "residual_risk_90":
                        $operator = get_operator_from_value($column_filters[$name."_operator"]);
                        $havings[] = " {$name} {$operator} :{$bind_param_name} ";
                        $bind_params[$bind_param_name] = $column_filter;
                    break;
                    case "classic_likelihood":
                        $operator = get_operator_from_value($column_filters[$name."_operator"]);
                        $havings[] = " CLASSIC_likelihood_value {$operator} :{$bind_param_name} ";
                        $bind_params[$bind_param_name] = $column_filter;
                    break;
                    case "classic_impact":
                        $operator = get_operator_from_value($column_filters[$name."_operator"]);
                        $havings[] = " CLASSIC_impact_value {$operator} :{$bind_param_name} ";
                        $bind_params[$bind_param_name] = $column_filter;
                    break;
                    case "close_reason":
                        if($empty_filter) $wheres[] = "(FIND_IN_SET(o.close_reason, :{$bind_param_name}) OR o.close_reason IS NULL)";
                        else $wheres[] = " FIND_IN_SET(o.close_reason, :{$bind_param_name}) ";
                        $bind_params[$bind_param_name] = $column_filter;
                    break;
                    case "close_out":
                        $wheres[] = " o.note like :{$bind_param_name} ";
                        $bind_params[$bind_param_name] = "%{$column_filter}%";
                    break;
                    case "closed_by":
                        if($empty_filter) $wheres[] = " (FIND_IN_SET(o.user_id, :{$bind_param_name}) OR o.user_id IS NULL)";
                        else $wheres[] = " FIND_IN_SET(o.user_id, :{$bind_param_name}) ";
                        $bind_params[$bind_param_name] = $column_filter;
                    break;
                    case "threat_mapping":
                        if($empty_filter) $wheres[] = "(FIND_IN_SET(tc.id, :{$bind_param_name}) OR tc.id IS NULL)";
                        else $wheres[] = " FIND_IN_SET(tc.id, :{$bind_param_name}) ";
                        $bind_params[$bind_param_name] = $column_filter;
                    break;

                    /*
                     * Had to solve the filtering for the Risk Category fields this way as they're trying to find multiple IDs in a list of IDs.
                     * Probably can be reworked once the risk's 'risk_catalog_mapping' field will be replaced by a junction table.
                     **/
                    case "risk_mapping":
                    case "risk_mapping_risk":
                        $wheres[] = "(" . ($empty_filter ? "`a`.`risk_catalog_mapping` IS NULL OR `a`.`risk_catalog_mapping` = '' OR " : "") . "
                            (
                                SELECT
                                    COUNT(5)
                                FROM `risk_catalog` rc
                                WHERE
                                    `rc`.`id` IN (" . implode(',', array_map('intval', explode(',', $column_filter))) . ")
                                    AND FIND_IN_SET(`rc`.`id`, `a`.`risk_catalog_mapping`)
                            ) > 0)";
                    break;

                    case "risk_mapping_risk_grouping":
                        
                        $wheres[] = "(" . ($empty_filter ? "`a`.`risk_catalog_mapping` IS NULL OR `a`.`risk_catalog_mapping` = '' OR " : "") . "
                            (
                                SELECT
                                    COUNT(5)
                                FROM `risk_grouping` rg
                                WHERE
                                    `rg`.`value` IN (" . implode(',', array_map('intval', explode(',', $column_filter))) . ")
                                    AND FIND_IN_SET(`rg`.`value`, `associated_rc_entries`.`risk_mapping_risk_grouping_ids`)
                            ) > 0)";
                    break;
                        
                    case "risk_mapping_function":
                        $wheres[] = "(" . ($empty_filter ? "`a`.`risk_catalog_mapping` IS NULL OR `a`.`risk_catalog_mapping` = '' OR " : "") . "
                            (
                                SELECT
                                    COUNT(5)
                                FROM `risk_function` rf
                                WHERE
                                    `rf`.`value` IN (" . implode(',', array_map('intval', explode(',', $column_filter))) . ")
                                    AND FIND_IN_SET(`rf`.`value`, `associated_rc_entries`.`risk_mapping_function_ids`)
                            ) > 0)";
                    break;

                    case "risk_mapping_description":
                        $havings[] = " {$name} like :{$bind_param_name} ";
                        $bind_params[$bind_param_name] = "%{$column_filter}%";
                    break;

                    default:
//                        $wheres[]
                    break;
                }
                if(stripos($name, "Contributing_Impact_") !== false) {
                    if(stripos($name, "_operator") === false) {
                        $impact_id = str_ireplace("Contributing_Impact_", "", $name);
                        $operator = get_operator_from_value($column_filters[$name."_operator"]);
                        $havings[] = " Contributing_Impact_{$impact_id}_value {$operator} :{$bind_param_name} ";
                        $bind_params[$bind_param_name] = $column_filter;
                    }
                } else if(strtolower($name) == "contributing_likelihood"){
                    $operator = get_operator_from_value($column_filters[$name."_operator"]);
                    $havings[] = " Contributing_Likelihood_value {$operator} :{$bind_param_name} ";
                    $bind_params[$bind_param_name] = $column_filter;
                } else if(stripos($name, "CVSS_") !== false || stripos($name, "DREAD_") !== false || stripos($name, "OWASP_") !== false) {
                    $wheres[] = " b.{$name} like :{$bind_param_name} ";
                    $bind_params[$bind_param_name] = "%{$column_filter}%";
                }
            }
        }
        // If customization extra is enabled, add queries for custom fields
        if(customization_extra())
        {
            // Include the extra
            require_once(realpath(__DIR__ . '/../extras/customization/index.php'));
            
            $active_fields = get_all_fields();
            foreach($active_fields as $active_field)
            {
                $empty_filter = false;
                // If this is an active custom field and related filter was submitted, add where condition
                if($active_field['is_basic'] == 0 && !empty($column_filters["custom_field_".$active_field['id']]))
                {
                    $custom_column_name = $custom_table_alias = "custom_field_".$active_field['id'];
                    $column_filter = $column_filters["custom_field_".$active_field['id']];
                    if($active_field['encryption'])
                    {
                        $requested_manual_column_filters[$custom_column_name] = $column_filter;
                    }
                    elseif($active_field['type'] == "dropdown")
                    {
                        // If column filter is array, decode base64 filter values
                        if(is_array($column_filter))
                        {
                            if($column_filter[0] == "_empty") {
                                $column_filter[0] = "MA==";
                                $empty_filter = true;
                            }
                            $column_filter = array_map("base64_decode", $column_filter);
                            $column_filter = implode(",", $column_filter);

                            $bind_param_name = "custom_field_column_filter_".$active_field['id'];
                            if($empty_filter) $wheres[] = "( FIND_IN_SET({$custom_table_alias}.value, :{$bind_param_name}) OR {$custom_table_alias}.value IS NULL)";
                            else $wheres[] = " FIND_IN_SET({$custom_table_alias}.value, :{$bind_param_name}) ";
                            $bind_params[$bind_param_name] = $column_filter;
                        }

                    }
                    elseif($active_field['type'] == "multidropdown" || $active_field['type'] == "user_multidropdown")
                    {
                        // If column filter is array, decode base64 filter values
                        if(is_array($column_filter))
                        {
                            if($column_filter[0] == "_empty") {
                                $column_filter[0] = "MA==";
                                $empty_filter = true;
                            }
                            $column_filter = array_map("base64_decode", $column_filter);
                            
                            $orWheres = [];
                            foreach($column_filter as $fitler_value)
                            {
                                $bind_param_name = "custom_field_column_filter_".$active_field['id'].md5($fitler_value);
                                if($empty_filter) $orWheres[] = " (FIND_IN_SET(:{$bind_param_name}, {$custom_table_alias}.value) OR {$custom_table_alias}.value IS NULL)";
                                else $orWheres[] = " FIND_IN_SET(:{$bind_param_name}, {$custom_table_alias}.value) ";
                                $bind_params[$bind_param_name] = $fitler_value;
                            }
                            
                            $wheres[] = " (" . implode(" OR ", $orWheres) . ") ";

                        }
                    }
                    elseif($active_field['type'] == "shorttext" || $active_field['type'] == "longtext")
                    {
                        $bind_param_name = "custom_field_column_filter_".$active_field['id'];
//                        $wheres[] = " CAST( {$custom_table_alias}.value AS TEXT ) LIKE :{$bind_param_name} ";
                        $wheres[] = " CONVERT( {$custom_table_alias}.value USING utf8 ) LIKE :{$bind_param_name} ";
                        $bind_params[$bind_param_name] = "%".$column_filter."%";
                    }
                    elseif($active_field['type'] == "date"){
                        $custom_date_filter[$custom_column_name] = true;
                        $requested_manual_column_filters[$custom_column_name] = $column_filter;
                    }
                }
            }
        }
        
        if(count($wheres)) $custom_query .= " AND ". implode(" AND ", $wheres);
        if(count($havings)) $having_query .= " AND ". implode(" AND ", $havings);
    }
    $encryption_order = false;
    if(encryption_extra()&&($orderColumnName == "regulation" || $orderColumnName == "subject" || $orderColumnName == "project" || $orderColumnName == "security_requirements" || $orderColumnName == "next_review_date" || $orderColumnName == "comments" || $orderColumnName == "risk_assessment" || $orderColumnName == "additional_notes" || $orderColumnName == "current_solution" || $orderColumnName == "security_recommendations")){
        $encryption_order = true;
        if(isset($column_filters[$orderColumnName])) 
            $requested_manual_column_filters[$orderColumnName] = $column_filters[$orderColumnName];
        else 
            $requested_manual_column_filters[$orderColumnName] = "";
    }
    $query_type = get_query_type($need_total_count);
    
    list($query, $group_name, $create_temporary_tables, $drop_temporary_tables) = make_full_risks_sql($query_type, $status, $sort, $group, $column_filters, $group_value_from_db, $custom_query, $bind_params, $having_query, $orderColumnName, $orderDir, $risks_by_team, $teams, $owners, $regulations, $skip_team_separation, $optional_filters);

    $start = (int)$start;
    $length = (int)$length;
    
    // Query the database
    $db = db_open();

    // Some environments set a session/global SQL_SELECT_LIMIT (commonly 100), which silently caps SELECT results
    // even when the query has no explicit LIMIT. Reset it for this session so DataTables length=-1 can return all rows.
    try {
        $stmt = $db->prepare("SET SESSION SQL_SELECT_LIMIT=DEFAULT");
        $stmt->execute();
    } catch (Throwable $e) {
        // Best-effort only; continue even if not supported.
    }

    // Have to separately create the required temporary tables
    // Note: PDO typically executes only a single statement per prepare/execute.
    // $create_temporary_tables can contain multiple statements, so we must execute them individually.
    if (!empty($create_temporary_tables)) {
        $statements = preg_split('/;\s*(\r?\n|$)/', $create_temporary_tables);
        foreach ($statements as $sql_stmt) {
            $sql_stmt = trim($sql_stmt);
            if ($sql_stmt === '') {
                continue;
            }
            $stmt = $db->prepare($sql_stmt);
            try {
                $stmt->execute();
            } catch (Throwable $e) {
                throw new Exception($e->getMessage() . " | SQL: " . $sql_stmt);
            }
        }
    }

    $stmt = $db->prepare($query);
    //$stmt->bindParam(":orderColumnName", $orderColumnName);

    if($group_name != "none"){
        $stmt->bindParam(":group_value", $group_value_from_db, PDO::PARAM_STR);
    }
    
    if($bind_params){
        // Set params for teams, owners
        foreach($bind_params as $bind_name => $custom_param)
        {
            $stmt->bindParam(":".$bind_name, $bind_params[$bind_name]);
        }
    }

    try {
        $stmt->execute();
    } catch (Throwable $e) {
        // Bubble up the SQL so the caller can identify which clause references an unknown column.
        throw new Exception($e->getMessage() . " | SQL: " . $query);
    }
    
    // Store the results in the risks array
    $risks = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $db->prepare("SELECT FOUND_ROWS();");
    $stmt->execute();
    $rowCount = $stmt->fetchColumn();

    $filtered_risks = [];
    
    $review_levels = get_review_levels();

    // If we're ordering by the 'management_review' column
    if ($orderColumnName === 'management_review') {
        // Calculate the 'management_review' values
        foreach($risks as &$risk) {

            $risk_level = get_risk_level_name_for_scoring($risk, 'inherent');
            $residual_risk_level = get_risk_level_name_for_scoring($risk, 'residual');

            // If next_review_date_uses setting is Residual Risk.
            if(get_setting('next_review_date_uses') == "ResidualRisk")
            {
                $next_review = next_review($residual_risk_level, $risk['id'], $risk['next_review'], false, $review_levels);
            }
            // If next_review_date_uses setting is Inherent Risk.
            else
            {
                $next_review = next_review($risk_level, $risk['id'], $risk['next_review'], false, $review_levels);
            }         
            
            $management_review = management_review(convert_id($risk['id']), $risk['mgmt_review'], $next_review, $is_html = false);
            
            $risk['management_review_text'] = $management_review;
        }
        unset($risk);

        // Sorting by the management review text as the normal 'management_review' field contains html
        usort($risks, function($a, $b) use ($orderDir){
            // For identical management reviews we're sorting on the id, so the results' order is not changing
            if ($a['management_review_text'] === $b['management_review_text']) {
                return (int)$a['id'] - (int)$b['id'];
            }
            if($orderDir == "asc") {
                return strcasecmp($a['management_review_text'], $b['management_review_text']);
            } else {
                return strcasecmp($b['management_review_text'], $a['management_review_text']);
            }
        });
    }

    foreach($risks as $risk)
    {
        $success = true;
        foreach($requested_manual_column_filters as $column_name => $val){
            if(stripos($column_name, "custom_field") !== false)
            {
                if(isset($custom_date_filter[$column_name]) && $custom_date_filter[$column_name] == true){
                    $date_str = format_datetime($risk[$column_name],"","");
                    if(stripos($date_str, $val) === false) {
                        $success = false;
                        break;
                    }
                }
                elseif(empty($risk[$column_name]) || (stripos(try_decrypt($risk[$column_name]), $val) === false)) {
                    $success = false;
                    break;
                }
            }
            elseif($column_name == "id")
            {
                // Match the ID column by either the displayed risk_code
                // (e.g. TTDBCL-1334) or the internal numeric id.
                if( !risk_matches_id_filter($risk, $val) ){
                    $success = false;
                    break;
                }
            }
            elseif($column_name == "subject" || $column_name == "current_solution" || $column_name == "security_recommendations" || $column_name == "security_requirements" || $column_name == "risk_assessment" || $column_name == "additional_notes" || $column_name == "comments")
            {
                if($val != "" &&  stripos(try_decrypt($risk[$column_name]), $val) === false ){
                    $success = false;
                    break;
                }
                if($encryption_order == true) {
                    $risk['encryption_order'] = try_decrypt($risk[$column_name]);
                }
            }
            elseif($column_name == "next_review_date")
            {
                $risk_level = get_risk_level_name_for_scoring($risk, 'inherent');
                $residual_risk_level = get_risk_level_name_for_scoring($risk, 'residual');

                // If next_review_date_uses setting is Residual Risk.
                if(get_setting('next_review_date_uses') == "ResidualRisk")
                {
                    $next_review = next_review($residual_risk_level, $risk['id'], $risk['next_review'], false, $review_levels);
                }
                // If next_review_date_uses setting is Inherent Risk.
                else
                {
                    $next_review = next_review($risk_level, $risk['id'], $risk['next_review'], false, $review_levels);
                }
                
                if($val != "" && stripos($next_review, $val) === false ){
                    $success = false;
                    break;
                }
                if($encryption_order == true) {
                    $risk['encryption_order'] = ($next_review);
                }
            }
            elseif(in_array($column_name,$date_fields))
            {
                if($column_name == "submission_date" || $column_name == "review_date"){
                    $date_str = format_datetime($risk[$column_name],"","H:i");
                } else {
                    $date_str = format_datetime($risk[$column_name],"","");
                }
                if( stripos($date_str, $val) === false ){
                    $success = false;
                    break;
                }
            }
            elseif($column_name == "management_review")
            {
                if($val[0] == "_empty") {$val[0] = "MA==";}
                $risk_level = get_risk_level_name_for_scoring($risk, 'inherent');
                $residual_risk_level = get_risk_level_name_for_scoring($risk, 'residual');

                // If next_review_date_uses setting is Residual Risk.
                if(get_setting('next_review_date_uses') == "ResidualRisk")
                {
                    $next_review = next_review($residual_risk_level, $risk['id'], $risk['next_review'], false, $review_levels);
                }
                // If next_review_date_uses setting is Inherent Risk.
                else
                {
                    $next_review = next_review($risk_level, $risk['id'], $risk['next_review'], false, $review_levels);
                }         
                
                $management_review = management_review(convert_id($risk['id']), $risk['mgmt_review'], $next_review, $is_html = false);
                
                $available_review_texts = [
                    "0" => $lang['Unassigned'],
                    "1" => $lang['Yes'],
                    "2" => $lang['No'],
                    "3" => $lang['PASTDUE'],
                ];
                
                $filter_texts = array_map(function($value) use ($available_review_texts){
                    return $available_review_texts[$value];
                }, array_map("base64_decode", $val));
                if( in_array($management_review, $filter_texts) === false ){
                    $success = false;
                    break;
                }
            }
            elseif($column_name == "regulation" || $column_name == "project"){
                $risk['encryption_order'] = try_decrypt($risk[$column_name]);
            }
            elseif($column_name == "project_status")
            {
                if($val != "" && stripos($risk['project_status'], $val) === false ){
                    $success = false;
                    break;
                }
            }
            elseif($column_name == "owner" || $column_name == "submitted_by" || $column_name == "mitigation_owner")
            {
                if(array_search($risk[$column_name], array_map("base64_decode", $val)) === false){
                    $success = false;
                    break;
                }
            }
        }
        if($success) $filtered_risks[] = $risk;
    }

    if($encryption_order != false) {
        usort($filtered_risks, function($a, $b) use ($orderDir) {
            if($orderDir == "asc") 
                return strcasecmp($a['encryption_order'] ?? '', $b['encryption_order'] ?? '');
            else 
                return strcasecmp($b['encryption_order'] ?? '', $a['encryption_order'] ?? '');
        });
    }

    if (!function_exists('risk_calculation_defer_score_sort_plan')) {
        require_once realpath(__DIR__ . '/risk_calculation.php');
    }
    $defer_score_sort = risk_calculation_defer_score_sort_plan($orderColumnName, null, 'a');
    if (!empty($defer_score_sort['defer'])) {
        risk_calculation_sort_rows_by_ssot($filtered_risks, $defer_score_sort['leg'], $orderDir);
    }

    $risks_by_page = [];
    
    if($length == -1)
    {
        $risks_by_page = $filtered_risks;
    }
    else
    {
        for($i=$start; $i<count($filtered_risks) && $i<$start + $length; $i++){
            $risks_by_page[] = $filtered_risks[$i];
        }
    }
    $rowCount = count($filtered_risks);
    $filtered_risks = $risks_by_page;

    // Do the cleanup of tables that might have been left behind because of failed queries(and the drops not being able to run)
    temp_table_cleanup('dynamic_risk_report');

    // Have to separately drop this request's temporary tables
    if (!empty($drop_temporary_tables)) {
        $statements = preg_split('/;\s*(\r?\n|$)/', $drop_temporary_tables);
        foreach ($statements as $sql_stmt) {
            $sql_stmt = trim($sql_stmt);
            if ($sql_stmt === '') {
                continue;
            }
            $stmt = $db->prepare($sql_stmt);
            $stmt->execute();
        }
    }

    db_close($db);

    return $filtered_risks;
}

/*************************
 * FUNCTION: RISKS QUERY *
 *************************/
function risks_query($status, $sort, $group, $column_filters, &$rowCount, $start=0, $length=10, $group_value_from_db="", $custom_query="", $bind_params=array(), $orderColumnName=null, $orderDir="asc", $risks_by_team=0, $teams=[], $owners=[], $regulations=[], $optional_filters=false)
{
    global $lang, $escaper;

    $risks = get_risks_only_dynamic($need_total_count=true, $status, $sort, $group, $column_filters, $rowCount, $start, $length, $group_value_from_db, $custom_query, $bind_params, $orderColumnName, $orderDir, $risks_by_team, $teams, $owners, $regulations, false, $optional_filters);
    
    // Get group name from $group
    list($group_name, $order_query) = get_group_name_for_dynamic_risk($group, "");
    
    // Initialize the data array
    $data = array();
    
    $risk_levels = get_risk_levels();
    $review_levels = get_review_levels();


    // For each risk in the risks array
    foreach($risks as $risk){
        $risk_id = (int)$risk['id'];

        $row = array();
        foreach ($risk as $field => $value) {
            switch ($field) {
                default:
                    $row[$field] = $value;
                    ${$field} = $value;
                    break;
                case 'source':
                    // Prefer the resolved dropdown value ("name---id") if available; otherwise keep raw.
                    $raw = (string)($risk['source_for_dropdown'] ?? $value);
                    if ($raw !== '' && strpos($raw, '---') !== false) {
                        $parts = explode('---', $raw, 2);
                        $row['source'] = $parts[0];
                    } else {
                        // If we still only have an ID, resolve it to the name.
                        if (is_numeric($raw) && (int)$raw > 0) {
                            $resolved = get_table_value_by_id('source', (int)$raw);
                            if ($resolved === null || $resolved === '') {
                                $resolved = get_name_by_value('source', (int)$raw, $raw);
                                if ($resolved === (string)$raw) {
                                    $resolved = get_name_by_value('source', (int)$raw, $raw, true);
                                }
                            }
                            $row['source'] = ($resolved !== null && $resolved !== '') ? $resolved : $raw;
                        } else {
                            $row['source'] = $raw;
                        }
                    }
                    $source = $row['source'];
                    break;
                case 'category':
                    // Prefer the resolved dropdown value ("name---id") if available; otherwise keep raw.
                    $raw = (string)($risk['category_for_dropdown'] ?? $value);
                    if ($raw !== '' && strpos($raw, '---') !== false) {
                        $parts = explode('---', $raw, 2);
                        $row['category'] = $parts[0];
                    } else {
                        // If we still only have an ID, resolve it to the name.
                        if (is_numeric($raw) && (int)$raw > 0) {
                            $resolved = get_table_value_by_id('category', (int)$raw);
                            if ($resolved === null || $resolved === '') {
                                $resolved = get_name_by_value('category', (int)$raw, $raw);
                                if ($resolved === (string)$raw) {
                                    $resolved = get_name_by_value('category', (int)$raw, $raw, true);
                                }
                            }
                            $row['category'] = ($resolved !== null && $resolved !== '') ? $resolved : $raw;
                        } else {
                            $row['category'] = $raw;
                        }
                    }
                    $category = $row['category'];
                    break;
                case 'subject':
                case 'regulation':
                case 'project':
                case 'comments':
                case 'risk_assessment':
                case 'additional_notes':
                case 'current_solution':
                case 'security_recommendations':
                case 'security_requirements':
                    $row[$field] = try_decrypt($risk[$field]);
                    break;
                case 'review_date':
                    $review_date = $risk['review_date'];
                    // If the risk hasn't been reviewed yet
                    if ($review_date == "0000-00-00 00:00:00")
                    {
                        // Set the review date to empty
                        $review_date = "";
                    } else $review_date = date(get_default_datetime_format("H:i"), strtotime($review_date));
                    $row['review_date'] = $review_date;
                    break;
                case 'scoring_method':
                    $row['scoring_method'] = $scoring_method = get_scoring_method_name($risk['scoring_method']);
                    break;
                case 'affected_assets':
                    // If the affected assets or affected asset groups is not empty
                    if ($risk['affected_assets'] || $risk['affected_asset_groups'])
                    {
                        // Do a lookup for the list of affected assets
                        $affected_assets = implode('', get_list_of_asset_and_asset_group_names(risk_get_display_id((int) $risk_id), true));
                    }
                    else $affected_assets = "";
                    $row['affected_assets'] = $affected_assets;
                    break;
                case 'planning_date':
                    $row['planning_date']  =  format_date($risk['planning_date']);
                    break;
                case 'mitigation_accepted':
                    $row['mitigation_accepted'] = $risk['mitigation_accepted'] ? $escaper->escapeHtml($lang['Yes']) : $escaper->escapeHtml($lang['No']);
                    break;
                case 'mitigation_date':
                    $row['mitigation_date'] = format_date($risk['mitigation_date']);
                    break;
            }
        }
        $row['mitigation_controls'] = $risk['mitigation_control_names'];
        $regulation = $risk['regulation'];
        $project = $risk['project'];

        $row['risk_level'] = $risk_level = get_risk_level_name_from_levels_for_scoring($risk, $risk_levels, 'inherent');
        $row['residual_risk_level'] = get_risk_level_name_from_levels_for_scoring($risk, $risk_levels, 'residual');

        // If next_review_date_uses setting is Residual Risk.
        if(get_setting('next_review_date_uses') == "ResidualRisk")
        {
            $next_review_date = next_review($row['residual_risk_level'], $risk_id, $risk['next_review'], false, $review_levels);
            $next_review_date_html = next_review($row['residual_risk_level'], $risk_id, $risk['next_review'], true, $review_levels);
        }
        // If next_review_date_uses setting is Inherent Risk.
        else
        {
            $next_review_date = next_review($row['risk_level'], $risk_id, $risk['next_review'], false, $review_levels);
            $next_review_date_html = next_review($row['risk_level'], $risk_id, $risk['next_review'], true, $review_levels);
        }

        $row['next_review_date'] = $next_review_date;
        $row['next_review_date_html'] = $next_review_date_html;

        if (!$risk['submission_date'] || stripos($risk['submission_date'], "0000-00-00") !== false)
        {
            // Set the review date to empty
            $month_submitted = $lang['Unassigned'];
        }
        else
        {
            $month_submitted = date('Y F', strtotime($risk['submission_date']));
        }
        $row['month_submitted'] = $month_submitted;


        // If the group name is not none
        if ($group_name != "none")
        {
            $group_value = ${$group_name};

            // If the selected group value is empty
            if ($group_value == "")
            {
                // Current group is Unassigned
                $group_value = $lang['Unassigned'];
            }
        }
        else $group_value = $group_name;
        $row['group_value'] = $group_value;

        // Create the new data array
        $data[] = $row;
    }

    // Return the data array
    return $data;
}

/************************************************
 * FUNCTION: GET DYANMICRISK UNIQUE COLUMN DATA *
 ************************************************/
function get_dynamicrisk_unique_column_data($status, $group, $group_value_from_db="", $custom_query="", $bind_params=array(), $orderColumnName=null, $orderDir="asc", $risks_by_team=0, $teams=[], $owners=[])
{
    // Allow this to run as long as necessary
    ini_set('max_execution_time', 0);

    list($query, $group_name, $create_temporary_tables, $drop_temporary_tables) = make_full_risks_sql(3, $status, -1, $group, [], $group_value_from_db, $custom_query, $bind_params, "", $orderColumnName, $orderDir, $risks_by_team, $teams, $owners);

    // Query the database
    $db = db_open();

    // Have to separately create the required temporary tables
    $stmt = $db->prepare($create_temporary_tables);
    $stmt->execute();

    $stmt = $db->prepare($query);

    if($group_name != "none"){
        $stmt->bindParam(":group_value", $group_value_from_db, PDO::PARAM_STR);
    }

    if($custom_query){
        // Set params for teams, owners, regulations
        foreach($bind_params as $bind_name => $custom_param){
            $stmt->bindParam(":".$bind_name, $bind_params[$bind_name]);
        }
    }
    $stmt->execute();
    // Store the results in the risks array
    $risks = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Do the cleanup of tables that might have been left behind because of failed queries(and the drops not being able to run)
    temp_table_cleanup('dynamic_risk_report');

    // Have to separately drop this request's temporary tables
    $stmt = $db->prepare($drop_temporary_tables);
    $stmt->execute();

    db_close($db);
    
    // Initialize the data array
    $data = array();

    // For each risk in the risks array
    foreach($risks as $risk){

        $data[] = array(
            // Risk columns
            "id" => $risk['id'],
            "risk_status" => $risk['status'],
            "lifecycle_stage" => isset($risk['lifecycle_stage']) ? lifecycle_stage_label((string)$risk['lifecycle_stage']) : '',
            "approval_status" => $risk['approval_status'] ?? '',
            "approval_level" => isset($risk['approval_level']) ? (string)$risk['approval_level'] : '',
            "risk_mapping" =>  $risk['risk_mapping'],
            "threat_mapping" =>  $risk['threat_mapping'],
            "risk_tags" => $risk["risk_tags"],
            "submitted_by" => $risk["submitted_by_for_dropdown"],
            "source" =>  $risk['source_for_dropdown'],
            "category" => $risk['category_for_dropdown'],
            "project" => $risk["project_for_dropdown"],
            "location" => $risk['location'],
            "regulation" => $risk["regulation_for_dropdown"],
            "affected_assets" => $risk["affected_assets"],
            "affected_asset_groups" => $risk["affected_asset_groups"],
            "technology" => $risk["technology"],
            "team" => $risk['team'],
            "additional_stakeholders" => $risk['additional_stakeholders'],
            "owner" => $risk["owner_for_dropdown"],
            "closed_by" => $risk["closed_by_for_dropdown"],
            "close_reason" => $risk["close_reason_for_dropdown"],
            
            // Mitigation columns
            "mitigation_effort" => $risk["mitigation_effort_for_dropdown"],
            "mitigation_cost" => $risk["mitigation_cost"],
            "mitigation_owner" => $risk["mitigation_owner_for_dropdown"],
            "planning_strategy" => $risk["planning_strategy_for_dropdown"],
            "mitigation_team" => $risk["mitigation_team"],
            "mitigation_controls" => $risk["mitigation_control_names"],
            
            // Review columns
            "reviewer" => $risk["reviewer_for_dropdown"],
            "next_step" => $risk["next_step_for_dropdown"],
            
            // Risk scoring columns
            "scoring_method" => $risk['scoring_method'],
            
            // Risk mapping columns
            "risk_mapping_risk_grouping" => $risk["risk_mapping_risk_grouping"],
            "risk_mapping_risk" => $risk["risk_mapping_risk"],
            "risk_mapping_function" => $risk["risk_mapping_function"],
        );
    }

    // Return the data array
    return $data;
}

/***************************
 * FUNCTION: GET PIE ARRAY *
 ***************************/
function get_pie_array($filter = null, $teams = false)
{
    $teams_query = generate_teams_query($teams, "rtt.team_id");
    $open_where = risk_lifecycle_open_where_sql('a');
    $pie_field = risk_lifecycle_pie_group_field();
    $lifecycle_sql = reporting_risk_report_filter_sql('a');
    $lifecycle_sql_c = reporting_risk_report_filter_sql('c');
    
    // Open the database connection
    $db = db_open();

    // Check the filter for the query to use
    switch($filter)
    {
       case 'status':
            $field = $pie_field;
            $stmt = $db->prepare("SELECT a.id, a.{$pie_field} FROM `risks` a LEFT JOIN `risk_to_team` rtt ON a.id=rtt.risk_id WHERE {$open_where} AND {$teams_query}{$lifecycle_sql} GROUP BY a.id ORDER BY a.{$pie_field} DESC");
            $stmt->execute();
            break;
        case 'location':
            $field = "name";
            $stmt = $db->prepare("SELECT a.id, b.name location FROM `risks` a LEFT JOIN `risk_to_team` rtt ON a.id=rtt.risk_id LEFT JOIN `risk_to_location` rtl ON a.id=rtl.risk_id LEFT JOIN `location` b ON rtl.location_id=b.value  WHERE {$open_where} AND {$teams_query}{$lifecycle_sql} GROUP BY a.id ORDER BY b.name DESC");
            $stmt->execute();
            break;
        case 'source':
            $field = "name";
            $stmt = $db->prepare("SELECT a.id, b.name FROM `risks` a LEFT JOIN `risk_to_team` rtt ON a.id=rtt.risk_id LEFT JOIN `source` b ON a.source = b.value WHERE {$open_where} AND {$teams_query}{$lifecycle_sql} GROUP BY a.id ORDER BY b.name DESC");
            $stmt->execute();
            break;
        case 'category':
            $field = "name";
            $stmt = $db->prepare("SELECT id, b.name FROM `risks` a LEFT JOIN `risk_to_team` rtt ON a.id=rtt.risk_id LEFT JOIN `category` b ON a.category = b.value WHERE {$open_where} AND {$teams_query}{$lifecycle_sql} GROUP BY a.id ORDER BY b.name DESC");
            $stmt->execute();
            break;
        case 'regulation':
            $field = "name";
            $stmt = $db->prepare("SELECT a.id, b.name AS regulation FROM `risks` a LEFT JOIN `risk_to_team` rtt ON a.id=rtt.risk_id LEFT JOIN `frameworks` b ON a.regulation = b.value WHERE {$open_where} AND {$teams_query}{$lifecycle_sql} GROUP BY a.id ORDER BY b.name DESC");
            $stmt->execute();
            break;
        case 'team':
            $field = "name";
            $stmt = $db->prepare("SELECT a.id, b.name team FROM `risks` a LEFT JOIN `risk_to_team` rtt ON a.id=rtt.risk_id LEFT JOIN `team` b ON rtt.team_id=b.value WHERE {$open_where} AND {$teams_query}{$lifecycle_sql} GROUP BY a.id ORDER BY b.name DESC");
            $stmt->execute();
            break;
        case 'technology':
            $field = "name";
            $stmt = $db->prepare("SELECT a.id, b.name technology FROM `risks` a LEFT JOIN `risk_to_team` rtt ON a.id=rtt.risk_id LEFT JOIN `risk_to_technology` rttg ON a.id=rttg.risk_id LEFT JOIN `technology` b ON rttg.technology_id=b.value WHERE {$open_where} AND {$teams_query}{$lifecycle_sql} GROUP BY a.id ORDER BY b.name DESC");
            $stmt->execute();
            break;
        case 'owner':
            $field = "name";
            $stmt = $db->prepare("SELECT a.id, b.name FROM `risks` a LEFT JOIN `user` b ON a.owner = b.value WHERE {$open_where} AND {$teams_query}{$lifecycle_sql} GROUP BY a.id ORDER BY b.name DESC");
            $stmt->execute();
            break;
        case 'scoring_method':
            $field = "name";
            $stmt = $db->prepare("SELECT a.id, CASE WHEN scoring_method = 6 THEN 'Contributing Risk' WHEN scoring_method = 5 THEN 'Custom' WHEN scoring_method = 4 THEN 'OWASP' WHEN scoring_method = 3 THEN 'DREAD' WHEN scoring_method = 2 THEN 'CVSS' WHEN scoring_method = 1 THEN 'Classic' END AS name, COUNT(*) AS num FROM `risks` a LEFT JOIN `risk_to_team` rtt ON a.id=rtt.risk_id LEFT JOIN `risk_scoring` b ON a.id = b.id WHERE {$open_where} AND {$teams_query}{$lifecycle_sql} GROUP BY a.id ORDER BY b.scoring_method DESC");
            $stmt->execute();
            break;
        case 'close_reason':
            $field = "name";
            $closed_where = risk_lifecycle_closed_where_sql('c');
            $stmt = $db->prepare("SELECT a.close_reason, a.risk_id as id, b.name, MAX(closure_date) FROM `closures` a JOIN `close_reason` b ON a.close_reason = b.value JOIN `risks` c ON a.risk_id = c.id LEFT JOIN `risk_to_team` rtt ON c.id=rtt.risk_id WHERE {$closed_where} AND {$teams_query}{$lifecycle_sql_c} GROUP BY a.risk_id ORDER BY name DESC;");
            $stmt->execute();
            break;
        default:
            $stmt = $db->prepare("SELECT a.id, a.{$pie_field}, GROUP_CONCAT(DISTINCT b.name separator '; ') AS location, c.name AS source, d.name AS category, GROUP_CONCAT(DISTINCT e.name SEPARATOR ', ') AS team, GROUP_CONCAT(DISTINCT f.name SEPARATOR ', ') AS technology, g.name AS owner, CASE WHEN scoring_method = 6 THEN 'Contributing Risk' WHEN scoring_method = 5 THEN 'Custom' WHEN scoring_method = 4 THEN 'OWASP' WHEN scoring_method = 3 THEN 'DREAD' WHEN scoring_method = 2 THEN 'CVSS' WHEN scoring_method = 1 THEN 'Classic' END AS scoring_method FROM `risks` a LEFT JOIN `risk_to_team` rtt ON a.id=rtt.risk_id LEFT JOIN `team` e ON rtt.team_id=e.value LEFT JOIN `risk_to_location` rtl ON a.id=rtl.risk_id LEFT JOIN `location` b ON rtl.location_id=b.value LEFT JOIN `source` c ON a.source = c.value LEFT JOIN `category` d ON a.category = d.value LEFT JOIN risk_to_technology rttg ON a.id=rttg.risk_id LEFT JOIN `technology` f ON rttg.technology_id=f.value LEFT JOIN `user` g ON a.owner = g.value LEFT JOIN `risk_scoring` i ON a.id = i.id WHERE {$open_where} AND {$teams_query}{$lifecycle_sql} GROUP BY a.id; ");
            $stmt->execute();
            break;
    }

    // Store the list in the array
    $array = $stmt->fetchAll();

    // Close the database connection
    db_close($db);

    // If team separation is enabled
    if (team_separation_extra())
    {
        //Include the team separation extra
        require_once(realpath(__DIR__ . '/../extras/separation/index.php'));

        // Strip out risks the user should not have access to
        $array = strip_no_access_risks($array);
    }

    return $array;
}

/*******************************
 * FUNCTION: GET MY PIE ARRAY *
 *******************************/
function get_my_pie_array($filter = null, $teams = false)
{
    // Get current user ID
    $current_user_id = isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0;
    
    // If no teams are selected, return empty array (no risks to show)
    if (is_array($teams) && empty($teams)) {
        return [];
    }
    
    $teams_query = generate_teams_query($teams, "rtt.team_id");
    $open_where = risk_lifecycle_open_where_sql('a');
    $pie_field = risk_lifecycle_pie_group_field();
    $lifecycle_sql = reporting_risk_report_filter_sql('a');
    $lifecycle_sql_c = reporting_risk_report_filter_sql('c');
    $scope = get_my_reporting_risk_scope_fragment('a', $current_user_id);
    $scope_sql = ' AND (' . $scope['condition'] . ') ';
    $scope_c = get_my_reporting_risk_scope_fragment('c', $current_user_id);
    $scope_sql_c = ' AND (' . $scope_c['condition'] . ') ';
    
    // Open the database connection
    $db = db_open();

    // Check the filter for the query to use
    switch($filter)
    {
       case 'status':
            $field = $pie_field;
            $stmt = $db->prepare("SELECT a.id, a.{$pie_field} FROM `risks` a LEFT JOIN `risk_to_team` rtt ON a.id=rtt.risk_id WHERE {$open_where} {$scope_sql} AND {$teams_query}{$lifecycle_sql} GROUP BY a.id ORDER BY a.{$pie_field} DESC");
            $stmt->execute();
            break;
        case 'location':
            $field = "name";
            $stmt = $db->prepare("SELECT a.id, b.name location FROM `risks` a LEFT JOIN `risk_to_team` rtt ON a.id=rtt.risk_id LEFT JOIN `risk_to_location` rtl ON a.id=rtl.risk_id LEFT JOIN `location` b ON rtl.location_id=b.value  WHERE {$open_where} {$scope_sql} AND {$teams_query}{$lifecycle_sql} GROUP BY a.id ORDER BY b.name DESC");
            $stmt->execute();
            break;
        case 'source':
            $field = "name";
            $stmt = $db->prepare("SELECT a.id, b.name FROM `risks` a LEFT JOIN `risk_to_team` rtt ON a.id=rtt.risk_id LEFT JOIN `source` b ON a.source = b.value WHERE {$open_where} {$scope_sql} AND {$teams_query}{$lifecycle_sql} GROUP BY a.id ORDER BY b.name DESC");
            $stmt->execute();
            break;
        case 'category':
            $field = "name";
            $stmt = $db->prepare("SELECT id, b.name FROM `risks` a LEFT JOIN `risk_to_team` rtt ON a.id=rtt.risk_id LEFT JOIN `category` b ON a.category = b.value WHERE {$open_where} {$scope_sql} AND {$teams_query}{$lifecycle_sql} GROUP BY a.id ORDER BY b.name DESC");
            $stmt->execute();
            break;
        case 'regulation':
            $field = "name";
            $stmt = $db->prepare("SELECT a.id, b.name AS regulation FROM `risks` a LEFT JOIN `risk_to_team` rtt ON a.id=rtt.risk_id LEFT JOIN `frameworks` b ON a.regulation = b.value WHERE {$open_where} {$scope_sql} AND {$teams_query}{$lifecycle_sql} GROUP BY a.id ORDER BY b.name DESC");
            $stmt->execute();
            break;
        case 'team':
            $field = "name";
            $stmt = $db->prepare("SELECT a.id, b.name team FROM `risks` a LEFT JOIN `risk_to_team` rtt ON a.id=rtt.risk_id LEFT JOIN `team` b ON rtt.team_id=b.value WHERE {$open_where} {$scope_sql} AND {$teams_query}{$lifecycle_sql} GROUP BY a.id ORDER BY b.name DESC");
            $stmt->execute();
            break;
        case 'technology':
            $field = "name";
            $stmt = $db->prepare("SELECT a.id, b.name technology FROM `risks` a LEFT JOIN `risk_to_team` rtt ON a.id=rtt.risk_id LEFT JOIN `risk_to_technology` rttg ON a.id=rttg.risk_id LEFT JOIN `technology` b ON rttg.technology_id=b.value WHERE {$open_where} {$scope_sql} AND {$teams_query}{$lifecycle_sql} GROUP BY a.id ORDER BY b.name DESC");
            $stmt->execute();
            break;
        case 'owner':
            $field = "name";
            $stmt = $db->prepare("SELECT a.id, b.name FROM `risks` a LEFT JOIN `user` b ON a.owner = b.value WHERE {$open_where} {$scope_sql} AND {$teams_query}{$lifecycle_sql} GROUP BY a.id ORDER BY b.name DESC");
            $stmt->execute();
            break;
        case 'scoring_method':
            $field = "name";
            $stmt = $db->prepare("SELECT a.id, CASE WHEN scoring_method = 6 THEN 'Contributing Risk' WHEN scoring_method = 5 THEN 'Custom' WHEN scoring_method = 4 THEN 'OWASP' WHEN scoring_method = 3 THEN 'DREAD' WHEN scoring_method = 2 THEN 'CVSS' WHEN scoring_method = 1 THEN 'Classic' END AS name, COUNT(*) AS num FROM `risks` a LEFT JOIN `risk_to_team` rtt ON a.id=rtt.risk_id LEFT JOIN `risk_scoring` b ON a.id = b.id WHERE {$open_where} {$scope_sql} AND {$teams_query}{$lifecycle_sql} GROUP BY a.id ORDER BY b.scoring_method DESC");
            $stmt->execute();
            break;
        case 'close_reason':
            $field = "name";
            $closed_where = risk_lifecycle_closed_where_sql('c');
            $stmt = $db->prepare("SELECT a.close_reason, a.risk_id as id, b.name, MAX(closure_date) FROM `closures` a JOIN `close_reason` b ON a.close_reason = b.value JOIN `risks` c ON a.risk_id = c.id LEFT JOIN `risk_to_team` rtt ON c.id=rtt.risk_id WHERE {$closed_where} {$scope_sql_c} AND {$teams_query}{$lifecycle_sql_c} GROUP BY a.risk_id ORDER BY name DESC;");
            $stmt->execute();
            break;
        default:
            $stmt = $db->prepare("SELECT a.id, a.{$pie_field}, GROUP_CONCAT(DISTINCT b.name separator '; ') AS location, c.name AS source, d.name AS category, GROUP_CONCAT(DISTINCT e.name SEPARATOR ', ') AS team, GROUP_CONCAT(DISTINCT f.name SEPARATOR ', ') AS technology, g.name AS owner, CASE WHEN scoring_method = 6 THEN 'Contributing Risk' WHEN scoring_method = 5 THEN 'Custom' WHEN scoring_method = 4 THEN 'OWASP' WHEN scoring_method = 3 THEN 'DREAD' WHEN scoring_method = 2 THEN 'CVSS' WHEN scoring_method = 1 THEN 'Classic' END AS scoring_method FROM `risks` a LEFT JOIN `risk_to_team` rtt ON a.id=rtt.risk_id LEFT JOIN `team` e ON rtt.team_id=e.value LEFT JOIN `risk_to_location` rtl ON a.id=rtl.risk_id LEFT JOIN `location` b ON rtl.location_id=b.value LEFT JOIN `source` c ON a.source = c.value LEFT JOIN `category` d ON a.category = d.value LEFT JOIN risk_to_technology rttg ON a.id=rttg.risk_id LEFT JOIN `technology` f ON rttg.technology_id=f.value LEFT JOIN `user` g ON a.owner = g.value LEFT JOIN `risk_scoring` i ON a.id = i.id WHERE {$open_where} {$scope_sql} AND {$teams_query}{$lifecycle_sql} GROUP BY a.id; ");
            $stmt->execute();
            break;
    }

    // Store the list in the array
    $array = $stmt->fetchAll();

    // Close the database connection
    db_close($db);

    // If team separation is enabled
    if (team_separation_extra())
    {
        //Include the team separation extra
        require_once(realpath(__DIR__ . '/../extras/separation/index.php'));

        // Strip out risks the user should not have access to
        $array = strip_no_access_risks($array);
    }

    return $array;
}

/************************
 * FUNCTION: SORT ARRAY *
 ************************/
function sort_array($array, $sort)
{
    // Create the sort array
    $sortArray = array();

    // For each risk in the array
    foreach ($array as $risk)
    {
        // For each key value pair in the risk
        foreach ($risk as $key=>$value)
        {
            // If the key is not yet set in the sort array
            if (!isset($sortArray[$key]))
            {
                // Create a new array at that key
                $sortArray[$key] = array();
            }
            // Set the key to the value
            $sortArray[$key][] = $value;
        }
    }
    
    // Sort the array based on the sort value provided
    array_multisort($sortArray[$sort],SORT_ASC,$array);

    // Return the sorted array
    return $array;
}

/********************************
 * FUNCTION: COUNT ARRAY VALUES *
 ********************************/
function count_array_values($array, $sort)
{
    global $lang;

    // Initialize the value and count
    $value = "";
    $value_count = 1;

    // Count the number of risks for each value
    foreach ($array as $risk)
    {
        // Get the current value
        $current_value = $risk[$sort];
        if ($current_value == null) $current_value = $lang['Unassigned'];

        // If the value is not new
        if ($current_value == $value)
        {
            $value_count++;
        }
        else
        {
            // If the value is not empty
            if ($value != "")
            {
                // Add the previous value to the array
                $value_array[] = array($sort=>$value, 'num'=>$value_count);
            }

            // Set the new value and reset the count
            $value = $current_value;
            $value_count = 1;
        }
    }

    // Update the final value
    $value_array[] = array($sort=>$value, 'num'=>$value_count);

    // Create the data array
    foreach ($value_array as $row)
    {
        $data[] = array($row[$sort], (int)$row['num']);
    }

    return $data;
}

/************************************
 * FUNCTION: GET OPENED RISKS ARRAY *
 ************************************/
function get_opened_risks_array($timeframe, $owner_id = null, $scope_user_id = null) {

    $owner_id = $owner_id !== null ? (int)$owner_id : null;
    $scope_user_id = $scope_user_id !== null ? (int)$scope_user_id : null;

    // My Reporting scope (RBAC team/center/view_all_risks)
    if ($scope_user_id !== null && $scope_user_id > 0)
    {
        $db = db_open();
        $scope = get_my_reporting_risk_scope_fragment('risks', $scope_user_id);

        $sql = "
            SELECT
                id, submission_date
            FROM
                risks
            WHERE
                ({$scope['condition']})
                AND status != 'Closed'
            ORDER BY
                submission_date;
        ";

        $stmt = $db->prepare($sql);
        $stmt->execute();

        $array = $stmt->fetchAll();
        db_close($db);
    }
    // If we are filtering by "My Reporting" user id, apply RBAC scope (not hardcoded owner=)
    elseif ($owner_id !== null && $owner_id > 0)
    {
        $db = db_open();
        $scope = get_my_reporting_risk_scope_fragment('risks', $owner_id);

        $sql = "
            SELECT
                id, submission_date
            FROM
                risks
            WHERE
                ({$scope['condition']})
                AND status != 'Closed'
            ORDER BY
                submission_date;
        ";

        $stmt = $db->prepare($sql);
        $stmt->execute();

        $array = $stmt->fetchAll();
        db_close($db);
    }
    // Otherwise, use existing behavior (team separation aware)
    else
    {

    // If team separation is not enabled
    if (!team_separation_extra()) {

        // Open the database connection
        $db = db_open();

        // Query the database
        $stmt = $db->prepare("
            SELECT
                id, submission_date
            FROM
                risks
            ORDER BY
                submission_date;
        ");
        $stmt->execute();

        // Store the list in the array
        $array = $stmt->fetchAll();

        // Close the database connection
        db_close($db);

    // Otherwise team separation is enabled
    } else {

        //Include the team separation extra
        require_once(realpath(__DIR__ . '/../extras/separation/index.php'));

        // Get the opened risks stripped
        $array = strip_get_opened_risks_array();

    }

    }

    // Set the defaults
    $counter = -1;
    $current_date = "";
    $open_date = array();
    $open_count = array();

    // For each row
    foreach ($array as $key=>$row) {

        // If the timeframe is by day
        if ($timeframe === "day") {

            // Set the date to the day
            $date = date('Y-m-d', strtotime($row['submission_date']));

        // If the timeframe is by month
        } else if ($timeframe === "month") {

            // Set the date to the month
            $date = date('Y-m', strtotime($row['submission_date']));

        // If the timeframe is by year
        } else if ($timeframe === "year") {

            // Set the date to the year
            $date = date('Y', strtotime($row['submission_date']));

        }

        // If the date is different from the current date
        if ($current_date != $date) {

            // Increment the counter
            $counter = $counter + 1;

            // Set the current date
            $current_date = $date;

            // Add the date
            $open_date[$counter] = $current_date;

            // Set the open count to 1
            $open_count[$counter] = 1;

            // If this is the first entry
            if ($counter == 0) {

                // Set the open total to 1
                $open_total[$counter] = 1;

            // Otherwise, add the value of this row to the previous value
            } else {

                $open_total[$counter] = $open_total[$counter-1] + 1;

            }
        
        // Otherwise, if the date is the same
        } else {

            // Increment the open count
            $open_count[$counter] = $open_count[$counter] + 1;

            // Update the open total
            $open_total[$counter] = $open_total[$counter] + 1;

        }
    }

    // Return the open date array
    return array($open_date, $open_count);

}

/************************************
 * FUNCTION: GET CLOSED RISKS ARRAY *
 ************************************/
function get_closed_risks_array($timeframe, $owner_id = null, $scope_user_id = null) {

    $owner_id = $owner_id !== null ? (int)$owner_id : null;
    $scope_user_id = $scope_user_id !== null ? (int)$scope_user_id : null;

    // My Reporting scope (RBAC team/center/view_all_risks)
    if ($scope_user_id !== null && $scope_user_id > 0)
    {
        $db = db_open();
        $scope = get_my_reporting_risk_scope_fragment('t1', $scope_user_id);

        $sql = "
            SELECT
                t1.id,
                IFNULL(t2.closure_date, NOW()) closure_date,
                t1.status
            FROM
                `risks` t1
                LEFT JOIN `closures` t2 ON t1.close_id=t2.id
            WHERE
                t1.status = 'Closed'
                AND ({$scope['condition']})
            ORDER BY
                IFNULL(t2.closure_date, NOW());
        ";

        $stmt = $db->prepare($sql);
        $stmt->execute();

        $array = $stmt->fetchAll();
        db_close($db);
    }
    // If we are filtering by "My Reporting" user id, apply RBAC scope (not hardcoded owner=)
    elseif ($owner_id !== null && $owner_id > 0)
    {
        $db = db_open();
        $scope = get_my_reporting_risk_scope_fragment('t1', $owner_id);

        $sql = "
            SELECT
                t1.id,
                IFNULL(t2.closure_date, NOW()) closure_date,
                t1.status
            FROM
                `risks` t1
                LEFT JOIN `closures` t2 ON t1.close_id=t2.id
            WHERE
                t1.status = 'Closed'
                AND ({$scope['condition']})
            ORDER BY
                IFNULL(t2.closure_date, NOW());
        ";

        $stmt = $db->prepare($sql);
        $stmt->execute();

        $array = $stmt->fetchAll();
        db_close($db);
    }
    // Otherwise, use existing behavior (team separation aware)
    else
    {

    // If team separation is not enabled
    if (!team_separation_extra()) {

        // Open the database connection
        $db = db_open();

        // Query the database
        //$stmt = $db->prepare("SELECT a.risk_id as id, a.closure_date, c.status FROM closures a LEFT JOIN risks c ON a.risk_id=c.id WHERE a.closure_date=(SELECT max(b.closure_date) FROM closures b WHERE a.risk_id=b.risk_id) AND c.status='Closed' GROUP BY a.risk_id ORDER BY closure_date;");
        $stmt = $db->prepare("
            SELECT
                t1.id,
                IFNULL(t2.closure_date, NOW()) closure_date,
                t1.status
            FROM
                `risks` t1
                LEFT JOIN `closures` t2 ON t1.close_id=t2.id
            WHERE
                t1.status = 'Closed'
            ORDER BY
                IFNULL(t2.closure_date, NOW());
        ");
        $stmt->execute();

        // Store the list in the array
        $array = $stmt->fetchAll();

        // Close the database connection
        db_close($db);

    // Otherwise team separation is enabled
    } else {

        //Include the team separation extra
        require_once(realpath(__DIR__ . '/../extras/separation/index.php'));

        // Get the closed risks stripped
        $array = strip_get_closed_risks_array();

    }

    }

    // Set the defaults
    $counter = -1;
    $current_date = "";
    $close_date = array();
    $close_count = array();
    
    // For each row
    foreach ($array as $key=>$row) {

        // If the timeframe is by day
        if ($timeframe === "day") {

            // Set the date to the day
            $date = date('Y-m-d', strtotime($row['closure_date']));
        
        // If the timeframe is by month
        } else if ($timeframe === "month") {

            // Set the date to the month
            $date = date('Y-m', strtotime($row['closure_date']));

        // If the timeframe is by year
        } else if ($timeframe === "year") {

            // Set the date to the year
            $date = date('Y', strtotime($row['closure_date']));

        }

        // If the date is different from the current date
        if ($current_date != $date) {

            // Increment the counter
            $counter = $counter + 1;

            // Set the current date
            $current_date = $date;

            // Add the date
            $close_date[$counter] = $current_date;

            // Set the close count to 1
            $close_count[$counter] = 1;

            // If this is the first entry
            if ($counter == 0) {

                // Set the close total to 1
                $close_total[$counter] = 1;

            // Otherwise, add the value of this row to the previous value
            } else {

                $close_total[$counter] = $close_total[$counter-1] + 1;

            }
        
        // Otherwise, if the date is the same
        } else {

            // Increment the closed count
            $close_count[$counter] = $close_count[$counter] + 1;

            // Update the close total
            $close_total[$counter] = $close_total[$counter] + 1;

        }
    }
    
    // Return the close date array
    return array($close_date, $close_count);

}

/****************************************
 * FUNCTION: ENCODE DATA BEFORE DISPLAY *
 ****************************************/
function encode_data_before_display($array)
{
    global $escaper;

    // Create a data array
    $data = array();

    // For each element in the array
    foreach ($array as $element)
    {
        $name = js_string_escape($element[0]);
        $count = $element[1];
        $data[] = array($name, $count);
    }

    // Return the data array
    return $data;
}

/************************************
 * FUNCTION: RISKS AND CONTROLS TABLE *
 ************************************/
function risks_and_control_table($report, $sort_by, $projects, $status) {

    global $lang;
    global $escaper;

    if (count($_POST) > 3) {
        $control_framework = isset($_POST['control_framework']) ? $_POST['control_framework'] : [];
        $control_family = isset($_POST['control_family']) ? $_POST['control_family'] : [];
        $control_class = isset($_POST['control_class']) ? $_POST['control_class'] : [];
        $control_phase = isset($_POST['control_phase']) ? $_POST['control_phase'] : [];
        $control_priority = isset($_POST['control_priority']) ? $_POST['control_priority'] : [];
        $control_owner = isset($_POST['control_owner']) ? $_POST['control_owner'] : [];
    } else {
        $control_framework = "all";
        $control_family = "all";
        $control_class = "all";
        $control_phase = "all";
        $control_priority = "all";
        $control_owner = "all";
    }

    $data = array();


    $filters = array(
      'control_framework' => $control_framework,
      'control_family' => $control_family,
      'control_class' => $control_class,
      'control_phase' => $control_phase,
      'control_priority' => $control_priority,
      'control_owner' => $control_owner,
    );

    $rows = get_risks_and_controls_rows($report, $sort_by, $projects, $status, $filters);
    

    // If team separation is enabled
    if (team_separation_extra()) {

        // Include the team separation extra
        require_once(realpath(__DIR__ . '/../extras/separation/index.php'));

        // Just setting it true so we can later remove the risks
        // the user doesn't have permission to.
        // It's because all grouping type has different logic where its risk id is stored
        $separation = true;

    } else {
        $separation = false;
    }
    
    foreach ($rows as $gr_id => $row) {

        if ($separation) {
            $risks = strip_no_access_risks($row);
        } else {
            $risks = $row;
        }

        // Risks by Controls
        if ( $report == 0 ) {
            $header_color = get_risk_color_for_scoring($risks[0], 'inherent');
            $control_frameworks = get_mapping_control_frameworks($gr_id);
            if (count($control_frameworks)) {
                $cf_table = "
                    <table border='1px' class='table table-bordered mb-2' style='background-color:{$escaper->escapeHtml($header_color)}'>
                        <tr>
                            <th width='50%' style='background-color:{$escaper->escapeHtml($header_color)}'>{$escaper->escapeHtml($lang['Framework'])}</th>
                            <th width='35%' style='background-color:{$escaper->escapeHtml($header_color)}'>{$escaper->escapeHtml($lang['Control'])}</th>
                        </tr>
                ";
                foreach ($control_frameworks as $framework) {
                    $cf_table .= "
                        <tr>
                            <td style='background-color:{$escaper->escapeHtml($header_color)}'>{$escaper->escapeHtml($framework['framework_name'])}</td>
                            <td style='background-color:{$escaper->escapeHtml($header_color)}'>{$escaper->escapeHtml($framework['reference_name'])}</td>
                        </tr>
                    ";
                }
                $cf_table .= "
                    </table>
                ";
            } else {
                $cf_table = "";
            }
            $control_detail = "
                    <div class='moreellipses hide'>" . 
                        $escaper->escapeHtml($lang['ControlNumber']) . ":&nbsp;&nbsp;" . $escaper->escapeHtml($risks[0]['control_number']) . "</br>" . 
                        $escaper->escapeHtml($lang['ControlFrameworks']) . ":&nbsp;&nbsp;" . $cf_table. "</br>" . 
                        $escaper->escapeHtml($lang['ControlFamily']) . ":&nbsp;&nbsp;" . $escaper->escapeHtml($risks[0]['control_family_name']) . "</br>" . 
                        $escaper->escapeHtml($lang['ControlClass']) . ":&nbsp;&nbsp;" . $escaper->escapeHtml($risks[0]['control_class_name']) . "</br>" . 
                        $escaper->escapeHtml($lang['ControlPhase']) . ":&nbsp;&nbsp;" . $escaper->escapeHtml($risks[0]['control_phase_name']) . "</br>" . 
                        $escaper->escapeHtml($lang['ControlPriority']) . ":&nbsp;&nbsp;" . $escaper->escapeHtml($risks[0]['control_priority_name']) . "</br>" . 
                        $escaper->escapeHtml($lang['MitigationPercent']) . ":&nbsp;&nbsp;" . $escaper->escapeHtml($risks[0]['mitigation_percent']) . " %</br>" . 
                        $escaper->escapeHtml($lang['ControlOwner']) . ":&nbsp;&nbsp;" . $escaper->escapeHtml($risks[0]['control_owner_name']) . "</br>" . 
                        $escaper->escapeHtml($lang['Description']) . ":&nbsp;&nbsp;" . $escaper->purifyHtml($risks[0]['control_description']) . "</br>" . 
                        $escaper->escapeHtml($lang['SupplementalGuidance']) . ":&nbsp;&nbsp;" . $escaper->purifyHtml($risks[0]['supplemental_guidance']) . "
                    </div>
                    </br><a href='javascript:void(0)' class='morelink'>" . $escaper->escapeHtml($lang['ShowMore']) . "</a>
            ";

            $control_scoring = resolve_risk_datatable_scoring_row($risks[0]);
            $control_inherent_risk = round((float) $control_scoring['inherent'], 2);
            $control_current_risk = round((float) $control_scoring['current'], 2);
            $control_target_risk = round((float) $control_scoring['target'], 2);

            echo "
                    <table class='table table-bordered table-condensed sortable mb-2'>
                        <thead>
                            <tr>
                                <th colspan='9' style='background-color:" . $escaper->escapeHtml($header_color) . "'>
                                    <center>" . 
                                        $escaper->escapeHtml($lang['ControlLongName']) . ":&nbsp;&nbsp;" . $escaper->escapeHtml($risks[0]['control_long_name']) . "</br>" . 
                                        $escaper->escapeHtml($lang['ControlShortName']) . ":&nbsp;&nbsp;" . $escaper->escapeHtml($risks[0]['control_short_name']) . "</br>" . 
                                        $escaper->escapeHtml($lang['InherentRisk']) . ":&nbsp;&nbsp;" . $escaper->escapeHtml($control_inherent_risk) . "</br>" .
                                        $escaper->escapeHtml($lang['CurrentRisk']) . ":&nbsp;&nbsp;" . $escaper->escapeHtml($control_current_risk) . "</br>" .
                                        $escaper->escapeHtml($lang['TargetRisk']) . ":&nbsp;&nbsp;" . $escaper->escapeHtml($control_target_risk) . 
                                        $control_detail . "
                                    </center>
                                </th>
                            </tr>
                            <tr>
                                <th style='width: 100px; min-width: 100px;' align='left'>" . $escaper->escapeHtml($lang['ID']) . "</th>
                                <th align='left' width='150px'>" . $escaper->escapeHtml($lang['Status']) . "</th>
                                <th align='left' width='300px'>" . $escaper->escapeHtml($lang['Subject']) . "</th>
                                <th align='left' width='200px'>" . $escaper->escapeHtml($lang['SiteLocation']) . "</th>
                                <th align='left' width='200px'>" . $escaper->escapeHtml($lang['Team']) . "</th>
                                <th align='left' width='100px'>" . $escaper->escapeHtml($lang['InherentRisk']) . "</th>
                                <th align='left' width='100px'>" . $escaper->escapeHtml($lang['CurrentRisk']) . "</th>
                                <th align='left' width='100px'>" . $escaper->escapeHtml($lang['TargetRisk']) . "</th>
                                <th align='left' width='100px'>" . $escaper->escapeHtml($lang['DaysOpen']) . "</th>
                            </tr>
                        </thead>
                ";

            foreach ($risks as $risk) {

                $risk_id = convert_id($risk['id']);
                $status = $risk['status'];
                $subject = try_decrypt($risk['subject']);
                $location = (!empty($risk['location']) ? $risk['location'] : "N/A");
                $team = (!empty($risk['team']) ? $risk['team'] : "N/A");

                $scoring = resolve_risk_datatable_scoring_row($risk);
                $calculated_risk = round((float) $scoring['inherent'], 2);
                $current_risk = round((float) $scoring['current'], 2);
                $target_risk = round((float) $scoring['target'], 2);
                $scoring_row = $scoring['row'];
                $color1 = get_risk_color_for_scoring($scoring_row, 'inherent');
                $color2 = get_risk_color_for_scoring($scoring_row, 'current');
                $color3 = get_risk_color_for_scoring($scoring_row, 'residual');
                $dayssince = $risk['days_open'];
                
                // Display the individual asset information
                echo "
                        <tbody>
                            <tr>
                                <td style='width: 100px; min-width: 100px;' align='left'>" . render_risk_link($risk_id, $risk, '', 'open-in-new-tab', false, false) . "</td>
                                <td align='left' width='150px'>" . $escaper->escapeHtml($status) . "</td>
                                <td align='left' width='300px'>" . $escaper->escapeHtml($subject) . "</td>
                                <td align='left' width='200px'>" . $escaper->escapeHtml($location) . "</td>
                                <td align='left' width='200px'>" . $escaper->escapeHtml($team) . "</td>
                                <td align='center' class='risk-cell' bgcolor='" . $escaper->escapeHtml($color1) . "' width='100px'>
                                    <div class='risk-cell-holder'>" . 
                                        $escaper->escapeHtml($calculated_risk) . "<span class='risk-color' style='background-color:" . $escaper->escapeHtml($color1) . "'></span>
                                    </div>
                                </td>
                                <td align='center' class='risk-cell' bgcolor='" . $escaper->escapeHtml($color2) . "' width='100px'>
                                    <div class='risk-cell-holder'>" . 
                                        $escaper->escapeHtml($current_risk) . "<span class='risk-color' style='background-color:" . $escaper->escapeHtml($color2) . "'></span>
                                    </div>
                                </td>
                                <td align='center' class='risk-cell' bgcolor='" . $escaper->escapeHtml($color3) . "' width='100px'>
                                    <div class='risk-cell-holder'>" . 
                                        $escaper->escapeHtml($target_risk) . "<span class='risk-color' style='background-color:" . $escaper->escapeHtml($color3) . "'></span>
                                    </div>
                                </td>
                                <td align='center' width='100px'>" . $dayssince . "</td>
                            </tr>
                ";
            }

            // End the last table
            echo "
                        </tbody>
                    </table>
            ";
        
        // Controls by Risks
        } else if ($report == 1) {

            // Get the variables for the row
            $origin_risk_id = $risks[0]['id'];
            $risk_id = convert_id($origin_risk_id);
            $status = $risks[0]['status'];
            $subject = try_decrypt($risks[0]['subject']);
            $risk_scoring = resolve_risk_datatable_scoring_row($risks[0]);
            $calculated_risk = round((float) $risk_scoring['inherent'], 2);
            $current_risk = round((float) $risk_scoring['current'], 2);
            $target_risk = round((float) $risk_scoring['target'], 2);
            $scoring_row = $risk_scoring['row'];
            
            // Get the risk color
            $color = get_risk_color_for_scoring($scoring_row, 'inherent');

            echo "
                <table width='100%' class='table table-bordered table-condensed mb-2' role='grid' style='width: 100%;'>
                    <tbody>
                        <tr>
                            <th style='background-color:{$escaper->escapeHtml($color)};' bgcolor='{$escaper->escapeHtml($color)}' colspan='5'>
                                <center>
                                    <font color='#000000'>
                                        {$escaper->escapeHtml($lang['RiskId'])}:&nbsp;&nbsp;
                                        " . render_risk_link($risk_id, $risks[0], '', 'open-in-new-tab', false, false) . "
                                        <br />{$escaper->escapeHtml($lang['Subject'])}:&nbsp;&nbsp;{$escaper->escapeHtml($subject)}
                                        <br />{$escaper->escapeHtml($lang['InherentRisk'])}:&nbsp;&nbsp;{$escaper->escapeHtml($calculated_risk)}&nbsp;&nbsp;({$escaper->escapeHtml(get_risk_level_name_for_scoring($scoring_row, 'inherent'))})
                                        <br />{$escaper->escapeHtml($lang['CurrentRisk'])}:&nbsp;&nbsp;{$escaper->escapeHtml($current_risk)}&nbsp;&nbsp;({$escaper->escapeHtml(get_risk_level_name_for_scoring($scoring_row, 'current'))})
                                        <br />{$escaper->escapeHtml($lang['TargetRisk'])}:&nbsp;&nbsp;{$escaper->escapeHtml($target_risk)}&nbsp;&nbsp;({$escaper->escapeHtml(get_risk_level_name_for_scoring($scoring_row, 'residual'))})
                                        <br />{$escaper->escapeHtml($lang['Status'])}:&nbsp;&nbsp;{$escaper->escapeHtml($status)}
                                    </font>
                                </center>
                            </th>
                        </tr>
                        <tr role='row' style='height: 0px;'>
                            <th class='sorting_asc' aria-controls='mitigation-controls-table140955b56e1c6c5879' rowspan='1' colspan='1' style='width: 0px; padding-top: 0px; padding-bottom: 0px; border-top-width: 0px; border-bottom-width: 0px; height: 0px;' aria-sort='ascending' aria-label='&amp;nbsp;: activate to sort column descending'>
                                <div class='dataTables_sizing' style='height:0;overflow:hidden;'>&nbsp;
                                </div>
                            </th>
                        </tr>
                    ";

            foreach ($risks as $gr_id => $control) {
                $control_id = $control['control_id'];
                $control_long_name = $control['control_long_name'];
                $control_long_name = $control['control_long_name'];
                echo '
                        <tr role="row" class="odd">
                            <td class="sorting_1">
                                <div class="control-block item-block clearfix">
                                    <div class="control-block--header clearfix" data-project="">
                                        <a href="#" id="show-' . $origin_risk_id . '-' . $control_id . '" class="show-score" data-control-id="'. $escaper->escapeHtml($control_id) .'" data-risk-id="'. (int)$origin_risk_id .'"  onclick="" style="color: #3f3f3f;"> 
                                            <i class="fa fa-caret-right"></i>&nbsp; 
                                            <strong>' . $escaper->escapeHtml($lang['ControlLongName']) . '</strong>: &nbsp; &nbsp;'. $escaper->escapeHtml($control_long_name) .'
                                        </a>
                                        <a href="#" id="hide-' . $origin_risk_id . '-' . $control_id . '" class="hide-score" style="display: none;color: #3f3f3f; float: left; padding-bottom: 10px;" data-control-id="'. $escaper->escapeHtml($control_id) .'" data-risk-id="'. (int)$origin_risk_id .'" > 
                                            <i class="fa fa-caret-down"></i> &nbsp; 
                                            <strong>' . $escaper->escapeHtml($lang['ControlLongName']) . '</strong>: &nbsp; &nbsp; &nbsp;'. $escaper->escapeHtml($control_long_name) .'
                                        </a>
                                        <div class="control-block--row" id="control-content-' . $origin_risk_id . '-' . $control_id . '" style="display:none"></div>
                                        <input type="text" name="scroll_top" id="scroll_top" style="display:none" value="">
                                    </div>
                                </div>
                            </td>
                        </tr>
                ';
            }

            echo "
                    </tbody>
                </table>
            ";
            
        }
    }

    echo '
        <script>
            var moretext = "' . $escaper->escapeHtml($lang['ShowMore']) . '";
            var lesstext = "' . $escaper->escapeHtml($lang['ShowLess']) . '";
            $(document).ready( function(){
                $(".hide-score").css("display","none");
                $(".show-score").click(function(e){
                    e.preventDefault()
                    var control_id = $(this).data("control-id")
                    var risk_id = $(this).data("risk-id")
                    showControlDetails(control_id, risk_id)
                });
                
                $(".hide-score").click(function(e){
                    e.preventDefault()
                    var control_id = $(this).data("control-id")
                    var risk_id = $(this).data("risk-id")
                    hideControlDetails(control_id, risk_id)
                });
                $(".morelink").click(function(){
                    if($(this).hasClass("less")) {
                        $(this).removeClass("less");
                        $(this).html(moretext);
                    } else {
                        $(this).addClass("less");
                        $(this).html(lesstext);
                    }
                    $(this).parent().find(".moreellipses").toggle();
                    // $(this).prev().toggle();
                    return false;
                });
            });
            
            function showControlDetails( control_id , risk_id ){
            
                $("#show-"+risk_id + "-" +control_id).hide();
                $("#hide-"+risk_id + "-" +control_id).css("display","block");
                $("#control-content-"+risk_id + "-" +control_id).css("display","block");
                var height = $(window).scrollTop();
                
                $.ajax({
                    url: BASE_URL + "/api/mitigation_controls/get_mitigation_control_info",
                    data: { "control_id": control_id, "scroll_top": height },
                    success: function(response){
                        $("#control-content-"+risk_id + "-" +control_id).html(response.data["control_info"]);
                        $("#scroll_top").val(response.data["scroll_top"]);
                    }
                });
            }
            
            function hideControlDetails( control_id , risk_id ){
                var scroll_top = $("#scroll_top").val();
                $("#hide-"+risk_id + "-" +control_id).css("display","none");
                $("#show-"+risk_id + "-" +control_id).show();
                $("#control-content-"+risk_id + "-" +control_id).css("display","none");
            }
            
      </script>
    ';

}
/**************************************************
 * FUNCTION: RETURN RISKS AND CONTROLS REPORT SQL *
 **************************************************/
function get_risks_and_controls_rows($report, $sort_by, $projects, $status, $filters)
{

    $control_framework = $filters['control_framework'];
    $control_family = $filters['control_family'];
    $control_class = $filters['control_class'];
    $control_phase = $filters['control_phase'];
    $control_priority = $filters['control_priority'];
    $control_owner = $filters['control_owner'];
    // Open the database
    $db = db_open();
    $order = "c.calculated_risk DESC";

    switch($status) {
        case 0: // Open
            $where_sql = " AND b.status != 'Closed' ";
            break;
        case 1: // Closed
            $where_sql = " AND b.status = 'Closed' ";
            break;
        case 2:
        default: // All status
            $where_sql = " ";
            break;
    }

    if($projects && is_array($projects)){
        $where = [0];
        $where_ids = [];
        foreach($projects as $val){
            $val = (int)$val;
            if($val)
            {
                // If unassigned option.
                if($val == -1)
                {
                    $where[] = "(b.project_id is NULL OR b.project_id='')";
                }
                else
                {
                    $where_ids[] = $val;
                }
            }
        }
        $where[] = "FIND_IN_SET(b.project_id, '".implode(",", $where_ids)."')";
        $where_sql .= " AND (". implode(" OR ", $where) . ")";
    }
    
    // Risks by Controls
    if($report == 0)
    {
        $select = "SELECT fc.id gr_id, b.*, c.calculated_risk, c.current_risk, c.target_risk AS residual_risk_new, c.scoring_method
                , c.CLASSIC_likelihood, c.CLASSIC_impact, c.current_likelihood, c.current_impact, c.target_likelihood, c.target_impact
                , fc.short_name control_short_name, fc.long_name control_long_name, fc.id control_id
                , fc.control_number, fc.mitigation_percent, fc.description control_description, fc.supplemental_guidance, GROUP_CONCAT(DISTINCT f.name) framework_names, cc.name control_class_name
                , cph.name control_phase_name, cpr.name control_priority_name, cf.name control_family_name, cu.name control_owner_name 
                , GROUP_CONCAT(DISTINCT l.name) location
                , GROUP_CONCAT(DISTINCT t.name) team
                , DATEDIFF(IF(b.status != 'Closed', NOW(), o.closure_date) , b.submission_date) days_open
        ";
        if($sort_by == 0) $order = "fc.long_name";
        else $order = "c.calculated_risk DESC";

        // If control class ID is requested.
        if($control_class && is_array($control_class)){
            $where = [0];
            $where_ids = [];
            foreach($control_class as $val){
                $val = (int)$val;
                if($val)
                {
                    // If unassigned option.
                    if($val == -1)
                    {
                        $where[] = "(cc.value is NULL OR cc.value='')";
                    }
                    else
                    {
                        $where_ids[] = $val;
                    }
                }
            }
            $where[] = "FIND_IN_SET(cc.value, '".implode(",", $where_ids)."')";
            
            $where_sql .= " AND (". implode(" OR ", $where) . ")";
        }
        elseif($control_class == "all"){
            $where_sql .= " AND 1 ";
        }
        else{
            $where_sql .= " AND 0 ";
        }

        // If control phase ID is requested.
        if($control_phase && is_array($control_phase)){
            $where = [0];
            $where_ids = [];
            foreach($control_phase as $val){
                $val = (int)$val;
                if($val)
                {
                    // If unassigned option.
                    if($val == -1)
                    {
                        $where[] = "(cph.value is NULL OR cph.value='')";
                    }
                    else
                    {
                        $where_ids[] = $val;
                    }
                }
            }
            $where[] = "FIND_IN_SET(cph.value, '".implode(",", $where_ids)."')";
            $where_sql .= " AND (". implode(" OR ", $where) . ")";
        }
        elseif($control_class == "all"){
            $where_sql .= " AND 1 ";
        }
        else{
            $where_sql .= " AND 0 ";
        }

        // If control priority ID is requested.
        if($control_priority && is_array($control_priority)){
            $where = [0];
            $where_ids = [];
            foreach($control_priority as $val){
                $val = (int)$val;
                if($val)
                {
                    // If unassigned option.
                    if($val == -1)
                    {
                        $where[] = "(cpr.value is NULL OR cpr.value='')";
                    }
                    else
                    {
                        $where_ids[] = $val;
                    }
                }
            }
            $where[] = "FIND_IN_SET(cpr.value, '".implode(",", $where_ids)."')";
            $where_sql .= " AND (". implode(" OR ", $where) . ")";
        }
        elseif($control_priority == "all"){
            $where_sql .= " AND 1 ";
        }
        else{
            $where_sql .= " AND 0 ";
        }
        
        // If control family ID is requested.
        if($control_family && is_array($control_family)){
            $where = [0];
            $where_ids = [];
            foreach($control_family as $val){
                $val = (int)$val;
                if($val)
                {
                    // If unassigned option.
                    if($val == -1)
                    {
                        $where[] = "(cf.value is NULL OR cf.value='')";
                    }
                    else
                    {
                        $where_ids[] = $val;
                    }
                }
            }
            $where[] = "FIND_IN_SET(cf.value, '".implode(",", $where_ids)."')";
            $where_sql .= " AND (". implode(" OR ", $where) . ")";
        }
        elseif($control_family == "all"){
            $where_sql .= " AND 1 ";
        }
        else{
            $where_sql .= " AND 0 ";
        }
        
        // If control owner ID is requested.
        if($control_owner && is_array($control_owner)){
            $where = [0];
            $where_or_ids = [];
            foreach($control_owner as $val){
                $val = (int)$val;
                if($val)
                {
                    // If unassigned option.
                    if($val == -1)
                    {
                        $where[] = "(cu.value is NULL OR cu.value='')";
                    }
                    else
                    {
                        $where_or_ids[] = $val;
                    }
                }
            }
            $where[] = "FIND_IN_SET(cu.value, '".implode(",", $where_or_ids)."')";
            
            $where_sql .= " AND (". implode(" OR ", $where) . ")";
        }
        elseif($control_owner == "all"){
            $where_sql .= " AND 1 ";
        }
        else{
            $where_sql .= " AND 0 ";
        }
        
        // If control framework ID is requested.
        if($control_framework && is_array($control_framework)){
            $where = [0];
            $where_or_ids = [];
            foreach($control_framework as $val){
                $val = (int)$val;
                if($val)
                {
                    // If unassigned option.
                    if($val == -1)
                    {
                        $where[] = "m.control_id is NULL";
                    }
                    else
                    {
                        $where_or_ids[] = $val;
                    }
                }
            }
            $where[] = "FIND_IN_SET(m_1.framework, '".implode(",", $where_or_ids)."')";
            $where_sql .= " AND (". implode(" OR ", $where) . ")";
        }
        elseif($control_framework == "all"){
            $where_sql .= " AND 1 ";
        }
        else{
            $where_sql .= " AND 0 ";
        }

    }
    // Controls by Risks
    elseif($report == 1)
    {
        $select = "SELECT b.id gr_id, b.*, c.calculated_risk, c.current_risk, c.target_risk AS residual_risk_new, c.scoring_method
                , c.CLASSIC_likelihood, c.CLASSIC_impact, c.current_likelihood, c.current_impact, c.target_likelihood, c.target_impact
                , fc.short_name control_short_name, fc.long_name control_long_name, fc.id control_id
                , GROUP_CONCAT(DISTINCT l.name) location
                , GROUP_CONCAT(DISTINCT t.name) team
                , DATEDIFF(IF(b.status != 'Closed', NOW(), o.closure_date) , b.submission_date) days_open
        ";
    }
    // Check the report
    $query = $select."
        FROM mitigations a 
            INNER JOIN risks b ON a.risk_id = b.id 
            INNER JOIN `mitigation_to_controls` mtc ON a.id=mtc.mitigation_id
            INNER JOIN framework_controls fc ON mtc.control_id=fc.id AND fc.deleted=0
            LEFT JOIN risk_scoring c ON b.id = c.id 
            LEFT JOIN risk_to_location rtl ON b.id=rtl.risk_id
            LEFT JOIN location l ON rtl.location_id=l.value
            LEFT JOIN risk_to_team rtt ON b.id=rtt.risk_id
            LEFT JOIN team t ON rtt.team_id=t.value
            LEFT JOIN closures o ON b.close_id = o.id
            LEFT JOIN `framework_control_mappings` m on fc.id=m.control_id
            LEFT JOIN `framework_control_mappings` m_1 on fc.id=m_1.control_id
            LEFT JOIN `frameworks` f on m.framework=f.value AND f.status=1
            LEFT JOIN `control_phase` cph on fc.control_phase=cph.value
            LEFT JOIN `control_class` cc on fc.control_class=cc.value
            LEFT JOIN `control_priority` cpr on fc.control_priority=cpr.value
            LEFT JOIN `family` cf on fc.family=cf.value
            LEFT JOIN `user` cu on fc.control_owner=cu.value
            LEFT JOIN projects p FORCE INDEX(PRIMARY) ON b.project_id = p.value
        WHERE 1 {$where_sql}
           GROUP BY 
            b.id, fc.id
    ORDER BY
        {$order}, c.calculated_risk DESC
        ;
    ";

    $stmt = $db->prepare($query);
    $stmt->execute();
    // Store the results in the rows array
    $rows = $stmt->fetchAll(PDO::FETCH_GROUP|PDO::FETCH_ASSOC);

    // Close the database
    db_close($db);

    return $rows;
}
/*******************************
 * FUNCTION: GET CONTROLS NAME *
 *******************************/
function get_control_number( $control_numbers )
{
    if ( $control_numbers ) {

        $control_number = str_getcsv($control_numbers);
        return $control_number;

    } else {
        return false;
    }
    
}

/**********************************
 * FUNCTION: GET IMPACTS COUNT *
 **********************************/
function get_impacts_count()
{
    $db = db_open();
    $stmt = $db->prepare("SELECT count(*) as count FROM impact");
    $stmt->execute();

    // Store the list in the array
    $array = $stmt->fetchAll();

    // Close the database connection
    db_close($db);

    return count($array)?intval($array[0]['count']):0;
}

/**********************************
 * FUNCTION: GET LIKELIHOODS COUNT *
 **********************************/
function get_likelihoods_count()
{
    $db = db_open();
    $stmt = $db->prepare("SELECT count(*) as count FROM likelihood");
    $stmt->execute();

    // Store the list in the array
    $array = $stmt->fetchAll();

    // Close the database connection
    db_close($db);

    return count($array)?intval($array[0]['count']):0;
}

function get_risks_by_appetite($type, $start, $length, $orderColumn, $orderDir, $column_filters = []) {

    if (!team_separation_extra()) 
    {
        $separation_query = "";
    } 
    else 
    {
        // Include the team separation extra
        require_once(realpath(__DIR__ . '/../extras/separation/index.php'));

        $separation_query = " AND ". get_user_teams_query("a");
    }
    $bind_params = [];
    $manual_column_filters = [];
    $having_query = "";
    $target_col = 'residual_risk_new';
    if (function_exists('field_exists_in_table') && field_exists_in_table('target_risk', 'risk_scoring')) {
        $target_col = 'target_risk';
    }
    foreach($column_filters as $name => $column_filter){
        if($name == "calculated_risk"){
            $separation_query .= " AND b.calculated_risk LIKE :calculated_risk ";
            $bind_params[$name] = "%{$column_filter}%";
        } elseif($name == "residual_risk"){
            $having_query .= " AND residual_risk LIKE :residual_risk ";
            $bind_params[$name] = "%{$column_filter}%";
        } elseif($name == "current_risk"){
            $separation_query .= " AND b.current_risk LIKE :current_risk ";
            $bind_params[$name] = "%{$column_filter}%";
        } elseif($name == "target_risk"){
            $separation_query .= " AND b.{$target_col} LIKE :target_risk ";
            $bind_params[$name] = "%{$column_filter}%";
        } else{
            $manual_column_filters[$name] = $column_filter;
        }
    }

    // DataTables column index → SQL orderable column.
    // Table columns: risk_code, subject, calculated_risk, current_risk, target_risk, risk_status, owner, team, submission_date
    $orderColumns = [
        0 => 'a.id', // risk_code is rendered link; keep stable fallback
        1 => 'subject',
        2 => 'calculated_risk',
        3 => 'current_risk',
        4 => 'target_risk',
        5 => 'a.id', // status label (localized) - disabled in UI
        6 => 'a.id', // owner - disabled in UI
        7 => 'a.id', // team - disabled in UI
        8 => 'submission_date',
    ];
    $orderColumn = $orderColumns[$orderColumn] ?? 'calculated_risk';
    if($orderColumn == "subject" && encryption_extra()) $orderColumn = "order_by_subject";
    if ($orderColumn === 'target_risk') {
        $orderColumn = $target_col;
    }
    $user_order_dir = $orderDir;

    if (!function_exists('risk_calculation_defer_score_sort_plan')) {
        require_once realpath(__DIR__ . '/risk_calculation.php');
    }
    $defer_column = $orderColumn;
    if (in_array($orderColumn, [$target_col, 'target_risk', 'residual_risk_new'], true)) {
        $defer_column = 'target_risk';
    }
    $defer_score_sort = risk_calculation_defer_score_sort_plan($defer_column, null, 'a');
    $sql_order_column = $orderColumn;
    $sql_order_dir = $orderDir;
    if (!empty($defer_score_sort['defer'])) {
        $sql_order_column = 'a.id';
        $sql_order_dir = 'ASC';
    } elseif ($orderColumn === 'current_risk'
        && function_exists('field_exists_in_table')
        && field_exists_in_table('risk_score_current', 'risks')
    ) {
        $sql_order_column = 'COALESCE(a.risk_score_current, b.current_risk, 0)';
    } elseif (in_array($orderColumn, [$target_col, 'target_risk', 'residual_risk_new'], true)
        && function_exists('field_exists_in_table')
        && field_exists_in_table('risk_score_target', 'risks')
    ) {
        $sql_order_column = 'COALESCE(a.risk_score_target, b.' . $target_col . ', 0)';
    }

    $denorm_select = '';
    if (function_exists('field_exists_in_table') && field_exists_in_table('risk_score_current', 'risks')) {
        $denorm_select .= ', MAX(a.risk_score_current) AS risk_score_current';
    }
    if (function_exists('field_exists_in_table') && field_exists_in_table('risk_score_target', 'risks')) {
        $denorm_select .= ', MAX(a.risk_score_target) AS risk_score_target';
    }

    $lifecycle_sql = reporting_risk_lifecycle_filter_sql('a');
    $approval_sql = reporting_approval_filter_sql('a');

    // Make the big query
    $query = "
        SELECT
            a.id,
            MAX(a.risk_code) AS risk_code,
            MAX(a.status) AS risk_status,
            a.subject,
            MAX(a.submission_date) AS submission_date,
            MAX(owner_u.name) AS risk_owner,
            GROUP_CONCAT(DISTINCT t.name SEPARATOR ', ') AS risk_team,
            b.calculated_risk,
            b.current_risk,
            b.{$target_col} AS residual_risk_new,
            b.scoring_method,
            b.CLASSIC_impact,
            b.CLASSIC_likelihood,
            b.current_impact,
            b.current_likelihood,
            b.target_impact,
            b.target_likelihood
            {$denorm_select},
            CASE
                WHEN a.risk_score_current IS NOT NULL AND a.risk_score_current > 0 THEN a.risk_score_current
                WHEN b.current_risk IS NOT NULL AND b.current_risk > 0 THEN b.current_risk
                WHEN a.risk_score_target IS NOT NULL AND a.risk_score_target > 0 THEN a.risk_score_target
                WHEN b.{$target_col} IS NOT NULL AND b.{$target_col} > 0 THEN b.{$target_col}
                ELSE COALESCE(b.calculated_risk, 0)
            END as residual_risk
        FROM
            risks a
            LEFT JOIN risk_scoring b ON a.id = b.id
            LEFT JOIN `risk_to_team` rtt on a.id=rtt.risk_id
            LEFT JOIN `team` t ON rtt.team_id = t.value
            LEFT JOIN `user` owner_u ON a.owner = owner_u.value
            LEFT JOIN `risk_to_additional_stakeholder` rtas on a.id=rtas.risk_id
        WHERE a.status != \"Closed\"
            {$separation_query}{$lifecycle_sql}{$approval_sql}
        GROUP BY
            a.id
        HAVING
            " . ($type === 'out' ? "residual_risk > :risk_appetite" : ($type === 'in' ? "residual_risk <= :risk_appetite" : "1 = 1")) . "
            {$having_query}
        ORDER BY
           {$sql_order_column} {$sql_order_dir} 
        ";

    $limitQuery = ($length == -1 || !empty($defer_score_sort['defer'])) ? "" : "Limit {$start}, {$length}";

    $query = "
        SELECT SQL_CALC_FOUND_ROWS t1.*
        FROM (
            {$query}
        ) t1
    ";
    if(!$manual_column_filters)  $query .= $limitQuery;
    $risk_appetite = get_setting("risk_appetite", 0);

    // Query the database
    $db = db_open();

    $stmt = $db->prepare($query);
    if ($type === 'in' || $type === 'out') {
        $stmt->bindParam(":risk_appetite", $risk_appetite, PDO::PARAM_STR);
    }
    foreach($bind_params as $name => $bind_param){
        $stmt->bindParam(":{$name}", $bind_param);
    }

    $stmt->execute();

    // Store the results in the risks array
    $risks = $stmt->fetchAll();

    if (!empty($defer_score_sort['defer'])) {
        $sorted = risk_calculation_apply_deferred_score_sort_and_page(
            $risks,
            $defer_score_sort['leg'],
            $user_order_dir,
            $manual_column_filters ? 0 : $start,
            ($manual_column_filters || $length == -1) ? 0 : $length
        );
        $risks = $sorted['rows'];
        if (!$manual_column_filters) {
            $rowCount = $sorted['total'];
        }
    }

    $stmt = $db->prepare("SELECT FOUND_ROWS();");
    $stmt->execute();
    $rowCount = $stmt->fetchColumn();

    db_close($db);
    $risk_levels = get_risk_levels();

    $debug_recompute = !empty($GLOBALS['risk_score_debug_recompute'])
        || (isset($_REQUEST['debug_recompute']) && (string) $_REQUEST['debug_recompute'] === '1');
    $ssot_bulk = null;
    if ($debug_recompute) {
        if (!function_exists('risk_calculation_prefetch_ssot_bulk')) {
            require_once realpath(__DIR__ . '/risk_calculation.php');
        }
        $ssot_bulk = risk_calculation_prefetch_ssot_bulk($risks);
    } elseif (!function_exists('risk_calculation_datatable_score_values')) {
        require_once realpath(__DIR__ . '/risk_calculation.php');
    }

    $data = array();
    
    foreach($risks as $risk){
        $risk_id = (int)risk_get_display_id((int) $risk['id']);
        $risk_code = (string)($risk['risk_code'] ?? '');
        $subject = try_decrypt($risk['subject']);
        $ssot_scores = risk_calculation_datatable_score_values($risk, $ssot_bulk);
        if (function_exists('risk_calculation_maybe_log_consistency')) {
            risk_calculation_maybe_log_consistency($risk, $ssot_scores, 'reporting.appetite', false);
        }

        $risk_row = $risk;
        if ($ssot_scores['inherent'] !== null) {
            $risk_row['calculated_risk'] = $ssot_scores['inherent'];
        }
        if ($ssot_scores['current'] !== null) {
            $risk_row['current_risk'] = $ssot_scores['current'];
        }
        if ($ssot_scores['target'] !== null) {
            $risk_row['residual_risk_new'] = $ssot_scores['target'];
            if ($target_col === 'target_risk') {
                $risk_row['target_risk'] = $ssot_scores['target'];
            }
        }

        $scoring = resolve_risk_datatable_scoring_row($risk_row);
        $calculated_risk = $scoring['inherent'];
        $current_risk_value = $scoring['current'];
        $target_risk_value = $scoring['target'];

        $risk_owner_name = (string)($risk['risk_owner'] ?? '');
        $risk_team_name = (string)($risk['risk_team'] ?? '');
        $risk_status = (string)($risk['risk_status'] ?? '');
        $residual_risk = (float)$risk['residual_risk'];
        $success = true;
        foreach($manual_column_filters as $column_name => $val){
            if($column_name == "id") {
                // Match the ID column by either the displayed risk_code
                // (e.g. TTDBCL-1334) or the internal numeric id.
                if( !risk_matches_id_filter($risk, $val) ){
                    $success = false;
                    break;
                }
            } else if($column_name == "subject") {
                if( stripos($subject, $val) === false ){
                    $success = false;
                    break;
                }
            } else if($column_name == "risk_code") {
                if (stripos((string)$risk_code, (string)$val) === false) {
                    $success = false;
                    break;
                }
            } else if($column_name == "current_risk") {
                if (stripos((string)$current_risk_value, (string)$val) === false) {
                    $success = false;
                    break;
                }
            } else if($column_name == "target_risk") {
                if (stripos((string)$target_risk_value, (string)$val) === false) {
                    $success = false;
                    break;
                }
            } else if($column_name == "risk_status") {
                if (stripos($risk_status, (string)$val) === false
                    && stripos(localize_dashboard_chart_label($risk_status), (string)$val) === false) {
                    $success = false;
                    break;
                }
            } else if($column_name == "owner") {
                if (stripos($risk_owner_name, (string)$val) === false) {
                    $success = false;
                    break;
                }
            } else if($column_name == "team") {
                if (stripos($risk_team_name, (string)$val) === false) {
                    $success = false;
                    break;
                }
            }
        }
        if($success){
            $scoring_row = $scoring['row'];
            $color = get_risk_color_from_levels_for_scoring($scoring_row, $risk_levels, 'inherent', $calculated_risk);
            $residual_color = get_risk_color_from_levels_for_scoring($scoring_row, $risk_levels, 'current', $residual_risk);
            $current_color = get_risk_color_from_levels_for_scoring($scoring_row, $risk_levels, 'current', $current_risk_value);
            $target_color = get_risk_color_from_levels_for_scoring($scoring_row, $risk_levels, 'residual', $target_risk_value);

            // Create the new data array
            $data[] = array(
                "id" => $risk_id,
                "risk_code" => $risk_code,
                "subject" => $subject,
                "calculated_risk" => $calculated_risk,
                "current_risk" => $current_risk_value,
                "target_risk" => $target_risk_value,
                "residual_risk" => $residual_risk,
                "residual_risk_new" => $target_risk_value,
                "risk_status" => $risk_status,
                "risk_owner" => $risk_owner_name,
                "risk_team" => $risk_team_name,
                "submission_date" => $risk['submission_date'] ?? null,
                "scoring_method" => $risk['scoring_method'] ?? null,
                "CLASSIC_impact" => $risk['CLASSIC_impact'] ?? null,
                "CLASSIC_likelihood" => $risk['CLASSIC_likelihood'] ?? null,
                "current_impact" => $risk['current_impact'] ?? null,
                "current_likelihood" => $risk['current_likelihood'] ?? null,
                "target_impact" => $risk['target_impact'] ?? null,
                "target_likelihood" => $risk['target_likelihood'] ?? null,
                "color" => $color,
                "current_color" => $current_color,
                "target_color" => $target_color,
                "residual_color" => $residual_color,
            );
        }
    }
    if($manual_column_filters){
        $datas_by_page = [];
        if($length == -1)
        {
            $datas_by_page = $data;
        }
        else
        {
            for($i=$start; $i<count($data) && $i<$start + $length; $i++){
                $datas_by_page[] = $data[$i];
            }
        }
        $rowCount = count($data);
    } else {
        $datas_by_page = $data;
    }
    

    // Return the data array
    return array(
        "data" => $datas_by_page,
        "recordsTotal" => $rowCount,
        "recordsFiltered" => count($datas_by_page),
    );
}

function display_appetite_datatable($within=true) {

    global $lang, $escaper;

    $type = ($within ? "in" : "out");
    $tableID = ($within ? "within" : "outside") . "-appetite-table";

    echo "
        <div class='table-container' data-id='{$tableID}'>
            <table id='{$tableID}' width='100%' data-type='{$type}' class='risk-datatable table table-bordered table-striped table-condensed'>
                <thead>
                    <tr>
                        <th data-name='id' align='left' valign='top'>{$escaper->escapeHtml($lang['ID'])}</th>
                        <th data-name='subject' align='left' valign='top'>{$escaper->escapeHtml($lang['Subject'])}</th>
                        <th data-name='calculated_risk' align='center' valign='top'>{$escaper->escapeHtml($lang['InherentRisk'])}</th>
                        <th data-name='current_risk' align='center' valign='top'>{$escaper->escapeHtml($lang['CurrentRisk'])}</th>
                        <th data-name='target_risk' align='center' valign='top'>{$escaper->escapeHtml($lang['TargetRisk'])}</th>
                    </tr>
                </thead>
                <tbody>
                </tbody>
            </table>
        </div>
    ";

}

function display_appetite_datatable_script() {
    echo "
        <script>
            function activateDatatable(id) {
                var raw_table = $('#' + id);
                //$('#'+id+' thead .filter').show();
                $('#'+id+' thead tr').clone(true).appendTo( '#'+id+' thead' );
                $('#'+id+' thead tr:eq(1) th').each( function (i) {
                    var title = $(this).text();
                    $(this).html(''); // To clear the title out of the header cell
                    $('<input type=\"text\" class=\"form-control\">').attr('name', title).attr('placeholder', title).appendTo($(this));
            
                    $( 'input', this ).on( 'keyup change', function () {
                        if ( riskDatatable.column(i).search() !== this.value ) {
                            riskDatatable.column(i).search( this.value ).draw();
                        }
                    } );
                } );
                var appetite_type = raw_table.data('type');
                var riskDatatable = raw_table.DataTable({
                    scrollX: true,
                    bSort: true,
                    orderCellsTop: true,
                    ajax: {
                        url: BASE_URL + '/api/reports/appetite?type=' + appetite_type,
                        type: 'get'
                    },
                    order: [[2, 'desc']],
                    columnDefs : [
                        {
                            'targets' : [0],
                            'width' : '10%',                            
                        },
                        {
                            'targets' : [2, 3, 4],
                            'className' : 'risk-cell',
                            'width' : '12%'
                        }
                    ]
                });
            }

            $(document).ready(function(){
                activateDatatable('outside-appetite-table');
                activateDatatable('within-appetite-table');
            });
        </script>
    ";

}

function display_dashboard_risks_datatable() {

    global $lang, $escaper;

    echo "
        <div class='table-container' data-id='dashboard-risks-table'>
            <table id='dashboard-risks-table' width='100%' data-type='all' class='risk-datatable table table-bordered table-striped table-condensed'>
                <thead>
                    <tr>
                        <th data-name='risk_code' align='left' valign='top'>{$escaper->escapeHtml($lang['RiskCode'])}</th>
                        <th data-name='subject' align='left' valign='top'>{$escaper->escapeHtml($lang['Subject'])}</th>
                        <th data-name='calculated_risk' align='center' valign='top'>{$escaper->escapeHtml($lang['InherentRisk'])}</th>
                        <th data-name='current_risk' align='center' valign='top'>{$escaper->escapeHtml($lang['CurrentRisk'])}</th>
                        <th data-name='target_risk' align='center' valign='top'>{$escaper->escapeHtml($lang['TargetRisk'])}</th>
                        <th data-name='risk_status' align='left' valign='top'>{$escaper->escapeHtml($lang['Status'])}</th>
                        <th data-name='owner' align='left' valign='top'>{$escaper->escapeHtml($lang['Owner'])}</th>
                        <th data-name='team' align='left' valign='top'>{$escaper->escapeHtml($lang['Team'])}</th>
                        <th data-name='submission_date' align='left' valign='top'>{$escaper->escapeHtml($lang['SubmissionDate'] ?? 'Submission Date')}</th>
                    </tr>
                </thead>
                <tbody>
                </tbody>
            </table>
        </div>
    ";
}

function display_dashboard_risks_datatable_script() {
    $ajax_query = http_build_query(array_merge(
        ['type' => 'all'],
        reporting_filter_url_params()
    ));

    echo "
        <script>
            $(document).ready(function(){
                var raw_table = $('#dashboard-risks-table');
                $('#dashboard-risks-table thead tr').clone(true).appendTo('#dashboard-risks-table thead');
                $('#dashboard-risks-table thead tr:eq(1) th').each(function (i) {
                    var title = $(this).text();
                    $(this).html('');
                    $('<input type=\"text\" class=\"form-control\">').attr('name', title).attr('placeholder', title).appendTo($(this));

                    $('input', this).on('keyup change', function () {
                        if (dashboardRisksDatatable.column(i).search() !== this.value) {
                            dashboardRisksDatatable.column(i).search(this.value).draw();
                        }
                    });
                });

                var dashboardRisksDatatable = raw_table.DataTable({
                    scrollX: true,
                    bSort: true,
                    orderCellsTop: true,
                    ajax: {
                        url: BASE_URL + '/api/reports/appetite?{$ajax_query}',
                        type: 'get'
                    },
                    order: [[2, 'desc']],
                    columnDefs: [
                        {
                            targets: [0],
                            width: '12%',
                        },
                        {
                            targets: [1],
                            width: '28%',
                        },
                        {
                            targets: [2, 3, 4],
                            className: 'risk-cell',
                            width: '7.5%'
                        },
                        // Make Owner / Team / Submission Date wider and consistent.
                        // Submission Date was added later; set all three to the same width,
                        // using +20% over the previous implicit/default width.
                        {
                            targets: [6, 7, 8],
                            width: '12%',
                        },
                        {
                            // Keep Submission Date (col 8) sortable
                            targets: [0, 1, 3, 4, 5, 6, 7],
                            orderable: false
                        }
                    ]
                });
            });
        </script>
    ";

}

function display_user_management_reports_datatable($type) {
    
    global $lang, $escaper;
    
    echo "
        <div class='table-container' data-id='{$type}-table'>
            <table id='{$type}-table' width='100%' data-type='{$type}' class='table risk-datatable table-bordered table-striped table-condensed table-margin-top' style='width: 100%'>
                <thead>
                    <tr>";
    if ($type === "users_of_teams") {
        echo "
                        <th data-name='name' align='left' valign='top' width='20%'>" . $escaper->escapeHtml($lang['TeamNames']) . "</th>
                        <th data-name='users' align='left' valign='top' width='80%'>" . $escaper->escapeHtml($lang['UsersHeader']) . "</th>";
    } elseif ($type === "teams_of_users") {
        echo "
                        <th data-name='name' align='left' valign='top' width='20%'>" . $escaper->escapeHtml($lang['Name']) . "</th>
                        <th data-name='username' align='left' valign='top' width='10%'>" . $escaper->escapeHtml($lang['Username']) . "</th>
                        <th data-name='status' align='left' valign='top' width='10%'>" . $escaper->escapeHtml($lang['Status']) . "</th>
                        <th data-name='teams' align='left' valign='top' width='60%'>" . $escaper->escapeHtml($lang['TeamsHeader']) . "</th>";
    } elseif ($type === "users_of_permissions") {
        echo "
                        <th data-name='name' align='left' valign='top' width='20%'>" . $escaper->escapeHtml($lang['Permissions']) . "</th>
                        <th data-name='users' align='left' valign='top' width='80%'>" . $escaper->escapeHtml($lang['UsersHeader']) . "</th>";
    } elseif ($type === "permissions_of_users") {
        echo "
                        <th data-name='name' align='left' valign='top' width='20%'>" . $escaper->escapeHtml($lang['Name']) . "</th>
                        <th data-name='username' align='left' valign='top' width='10%'>" . $escaper->escapeHtml($lang['Username']) . "</th>
                        <th data-name='status' align='left' valign='top' width='10%'>" . $escaper->escapeHtml($lang['Status']) . "</th>
                        <th data-name='permissions' align='left' valign='top' width='60%'>" . $escaper->escapeHtml($lang['Permissions']) . "</th>";
    } elseif ($type === "users_of_roles") {
        echo "
                        <th data-name='name' align='left' valign='top' width='20%'>" . $escaper->escapeHtml($lang['Roles']) . "</th>
                        <th data-name='users' align='left' valign='top' width='80%'>" . $escaper->escapeHtml($lang['UsersHeader']) . "</th>";
    }

    echo "
                    </tr>
                    <tr class='filter' style='display: none'>";
    if ($type === "users_of_teams") {
        echo "
                        <th data-name='teams' align='left' valign='top' width='20%'></th>
                        <th data-name='users' align='left' valign='top' width='80%'></th>";
    } elseif ($type === "teams_of_users") {
        echo "
                        <th data-name='users' align='left' valign='top' width='20%'></th>
                        <th data-name='usernames' align='left' valign='top' width='10%'></th>
                        <th data-name='statuses' align='left' valign='top' width='10%'></th>
                        <th data-name='teams' align='left' valign='top' width='60%'></th>";
    } elseif ($type === "users_of_permissions") {
        echo "
                        <th data-name='permissions' align='left' valign='top' width='20%'></th>
                        <th data-name='users' align='left' valign='top' width='80%'></th>";
    } elseif ($type === "permissions_of_users") {
        echo "
                        <th data-name='users' align='left' valign='top' width='20%'></th>
                        <th data-name='usernames' align='left' valign='top' width='10%'></th>
                        <th data-name='statuses' align='left' valign='top' width='10%'></th>
                        <th data-name='permissions' align='left' valign='top' width='60%'></th>";
    } elseif ($type === "users_of_roles") {
        echo "
                        <th data-name='roles' align='left' valign='top' width='20%'></th>
                        <th data-name='users' align='left' valign='top' width='80%'></th>";
    }
    
    echo "
                    </tr>
                </thead>
                <tbody>
                </tbody>
            </table>
        </div>
    ";
}

function get_user_management_reports_report_data($type, $mode = 'normal', $start = 0, $length = -1, $orderColumn = 0, $orderDir = 'asc', $filters = []) {
    
    $separation = team_separation_extra();
    
    if ($separation && ($type === 'users_of_teams' || $type === 'teams_of_users')) {
        return get_user_management_reports_report_data_separation($type, $mode, $start, $length, $orderColumn, $orderDir, $filters);
    }

    // $orderColumns = array(
    //     'users_of_permissions' => [''], // No ordering on the permission names as they're added to the results from PHP code so it's ordered there
    //     'permissions_of_users' => ['`u`.`name`', '`u`.`username`', '`u`.`enabled`'],
    //     'users_of_roles' => ['`users_roles`.`r_name`']
    // );
    $orderColumns = array(
        'users_of_permissions' => [2], // No ordering on the permission names as they're added to the results from PHP code so it's ordered there
        'permissions_of_users' => [2, 3, 4],
        'users_of_roles' => [2]
    );
    $orderColumn = $orderColumns[$type][$orderColumn];

    if ($type === "permissions_of_users") {

        $filter_where_part = "";

        // If we're requesting just the names
        if ($mode === 'normal') {

            if (!empty($filters) && isset($filters['users']) && isset($filters['usernames']) && isset($filters['statuses']) && isset($filters['permissions'])) {

                $filter_where_part .= "WHERE
                    `u`.`value` IN (" . implode(',', array_map('intval', $filters['users'])) . ")
                    AND `u`.`value` IN (" . implode(',', array_map('intval', $filters['usernames'])) . ")
                    AND `u`.`enabled` IN (" . implode(',', array_map('intval', $filters['statuses'])) . ")";

                $filter_where_parts = [];

                // If the permission filter for '<No Permission>' is set, meaning we should display users who have no permission
                // the placeholder value must be removed and the filter condition added
                if (($key = array_search(-1, $filters['permissions'])) !== false) {
                    unset($filters['permissions'][$key]);
                    $filter_where_parts[] = '`perms`.`name` IS NULL';
                }
                if (count($filters['permissions'])) {
                    $filter_where_parts[] = "`perms`.`id` IN (" . implode(',', array_map('intval', $filters['permissions'])) . ")";                    
                }
                $filter_where_part .= "
                    AND (" . implode(' OR ', $filter_where_parts) . ")";
                
                // Generating the group_concat this way to make sure to only display the permissions that are filtered for
                $permissions_select = "GROUP_CONCAT(`perms`.`name` ORDER BY `perms`.`name` ASC SEPARATOR ', ') AS permissions";
                    

            } else {
                // If there's a filter that has no item selected then we're not returning a single result
                return array(
                    "data" => [],
                    "recordsTotal" => 0,
                    "recordsFiltered" => 0,
                );
            }
        } else { // If we're requesting all the data to be able to populate the unique table columns
            $permissions_select = "
                    CONCAT(
                        '[',
                        IF(
                            `perms`.`id` IS NOT NULL,
                            GROUP_CONCAT(
                                JSON_OBJECT(
                                    'value', `perms`.`id`,
                                    'name', `perms`.`name`
                                )
                                SEPARATOR ','
                            ),
                            ''
                        ),
                        ']'
                    ) AS permissions
                ";
        }
        
        $query = "
            SELECT
                `u`.`value` AS value,
                `u`.`name` AS name,
                `u`.`username` AS username,
                `u`.`enabled` AS status,
                {$permissions_select}
            FROM
                `user` u
                LEFT JOIN `permission_to_user` p2u ON `u`.`value` = `p2u`.`user_id`
                LEFT JOIN `permissions` perms ON `p2u`.`permission_id` = `perms`.`id`
                {$filter_where_part}
            GROUP BY
                `u`.`value`
            ORDER BY
               :orderColumn {$orderDir}
        ";

    } elseif ($type === "users_of_permissions") {

        $filter_where_part = "";
        // If we're requesting just the names
        if ($mode === 'normal') {
            
            if (!empty($filters) && isset($filters['permissions']) && isset($filters['users'])) {

                $users_select = "GROUP_CONCAT(DISTINCT concat(`u`.`name`, '(', `u`.`username`, ')') SEPARATOR ', ') AS users";

                $permission_filter_parts = [];
                // Removing the unnecessary marker value(-1)
                if (($key = array_search(-1, $filters['permissions'])) !== false) {
                    unset($filters['permissions'][$key]);
                    $permission_filter_parts[] = "`perms`.`id` IS NULL";
                }
                
                if ($filters['permissions']) {
                    $permission_filter_parts[] = "`perms`.`id` IN (" . implode(",", array_map('intval', $filters['permissions'])) . ")";
                }

                $filter_where_part = "
                    WHERE
                        (" . implode(' OR ', $permission_filter_parts) . ")
                        AND `u`.`value` IN (" . implode(',', array_map('intval', $filters['users'])) . ")";

            } else {
                // If there's a filter that has no item selected then we're not returning a single result
                return array(
                    "data" => [],
                    "recordsTotal" => 0,
                    "recordsFiltered" => 0,
                );
            }
        } else { // If we're requesting all the data to be able to populate the unique table columns
            $users_select = "
                CONCAT(
                    '[',
                    IF(
                        `u`.`name` IS NOT NULL,
                        GROUP_CONCAT(
                            JSON_OBJECT(
                                'value', `u`.`value`,
                                'name', `u`.`name`
                            )
                            SEPARATOR ','
                        ),
                        ''
                    ),
                    ']'
                ) AS users
            ";
        }

        $query = "
            SELECT
                `perms`.`id`,
                `perms`.`name`,
                {$users_select}
            FROM
            	`user` u
            	LEFT JOIN permission_to_user p2u ON u.value = p2u.user_id
                LEFT JOIN permissions perms ON p2u.permission_id = perms.id
            {$filter_where_part}
            GROUP BY
                `perms`.`name`
            ORDER BY
               :orderColumn {$orderDir}
        ";
                    
    } elseif ($type === "users_of_roles") {

        $filter_where_part = "";
        
        // If we're requesting just the names
        if ($mode === 'normal') {
            $users_select = "GROUP_CONCAT(DISTINCT concat(`users_roles`.`name`, '(', `users_roles`.`username`, ')') SEPARATOR ', ') AS users";
            
            if (!empty($filters) && isset($filters['roles']) && isset($filters['users'])) {
                
                $filter_where_part = "
                    WHERE
                        ";
                
                $filter_for_users_without_roles = false;
                $filter_for_roles_without_users = false;
                
                // Removing the unnecessary marker value(-1)
                if (($key = array_search(-1, $filters['roles'])) !== false) {
                    unset($filters['roles'][$key]);
                    $filter_for_users_without_roles = true;
                }
                
                if (($key = array_search(-1, $filters['users'])) !== false) {
                    unset($filters['users'][$key]);
                    $filter_for_roles_without_users = true;
                }
                
                // Create the filtering query parts accordingly
                if ($filters['roles']) {
                    $filter_where_part .= "
                        (`users_roles`.`r_value` IN (" . implode(',', array_map('intval', $filters['roles'])) . ") " . ($filter_for_roles_without_users ? "OR `users_roles`.`r_value` IS NULL" : "") . ")";
                } else {
                    $filter_where_part .= "`users_roles`.`r_value` IS NULL";
                }

                if ($filters['users']) {
                    $filter_where_part .= "
                        AND (`users_roles`.`value` IN (" . implode(',', array_map('intval', $filters['users'])) . ")" . ($filter_for_users_without_roles ? "OR `users_roles`.`value` IS NULL" : "") . ")";
                } else {
                    $filter_where_part .= " AND `users_roles`.`value` IS NULL";
                }
            } else {
                // If there's a filter that has no item selected then we're not returning a single result
                return array(
                    "data" => [],
                    "recordsTotal" => 0,
                    "recordsFiltered" => 0,
                );
            }
        } else { // If we're requesting all the data to be able to populate the unique table columns
            $users_select = "
                CONCAT(
                    '[',
                    IF(
                        `users_roles`.`name` IS NOT NULL,
                        GROUP_CONCAT(
                            JSON_OBJECT(
                                'value', `users_roles`.`value`,
                                'name', `users_roles`.`name`
                            )
                            SEPARATOR ','
                        ),
                        ''
                    ),
                    ']'
                ) AS users";
        }

        $query = "
            SELECT
                `users_roles`.`r_value` AS value,
                `users_roles`.`r_name` AS name,
                {$users_select}
            FROM
                (SELECT `user_business_roles`.`value` AS r_value, `user_business_roles`.`name` AS r_name, `user`.* FROM `user_business_roles` LEFT JOIN `user` ON `user_business_roles`.`value` = `user`.`role_id`
                UNION ALL
                SELECT `user_business_roles`.`value` AS r_value, `user_business_roles`.`name` AS r_name, `user`.* FROM `user_business_roles` RIGHT JOIN `user` ON `user_business_roles`.`value` = `user`.`role_id` WHERE `user_business_roles`.`value` IS NULL) users_roles
            {$filter_where_part}
            GROUP BY
                `users_roles`.`r_name`
            ORDER BY
               :orderColumn {$orderDir}
        ";
    }
    $db = db_open();
    
    if ($mode === 'normal') {
        $limitQuery = $length == -1 ? "" : "Limit :start, :length";
        
        $query = "
            SELECT SQL_CALC_FOUND_ROWS t1.*
            FROM (
                {$query}
            ) t1
            {$limitQuery}
        ";

        $db = db_open();

        $stmt = $db->prepare($query);
        $stmt->bindParam(":orderColumn", $orderColumn, PDO::PARAM_INT);
        if($length != -1){
            $stmt->bindParam(":start", $start, PDO::PARAM_INT);
            $stmt->bindParam(":length", $length, PDO::PARAM_INT);
        }
        $stmt->execute();
        
        // Store the results in an array
        $data = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        $stmt = $db->prepare("SELECT FOUND_ROWS();");
        $stmt->execute();
        $rowCount = $stmt->fetchColumn();
        
        db_close($db);
        
        // Return the result with the additional data
        return array(
            "data" => $data,
            "recordsTotal" => $rowCount,
            "recordsFiltered" => count($data),
        );
    } else { // If we just need the raw data to be able to populate the unique column filters

        $stmt = $db->prepare($query);
        $stmt->bindParam(":orderColumn", $orderColumn, PDO::PARAM_INT);
        $stmt->execute();
        
        // Store the results in an array
        $data = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        db_close($db);
        
        // Return the raw result array
        return $data;
    }
}

/**
 * Date formats for risk average / open-count reports.
 *
 * @return array{0: string, 1: string, 2: string} programmatic format, display format, normalized timeframe
 */
function reports_risk_timeframe_formats(string $timeframe): array
{
    switch ($timeframe) {
        case 'month':
            return ['Y-m-01', 'F Y', 'month'];
        case 'year':
            return ['Y-01-01', 'Y', 'year'];
        case 'day':
        default:
            return ['Y-m-d', get_default_date_format(), 'day'];
    }
}

/**
 * Fetch risk scoring history rows for average-over-time reports.
 *
 * @return array<int, array<string, mixed>>
 */
function get_reports_risk_scoring_history_rows(string $type, $risk_id = null): array
{
    $db = db_open();
    $internal_id = null;

    if ($risk_id !== null) {
        $internal_id = connectivity_visualizer_resolve_risk_internal_id($risk_id);
    }

    $array = [];

    switch ($type) {
        case 'inherent':
            if ($internal_id !== null) {
                $sql = 'SELECT rsh.risk_id as id, rsh.calculated_risk, rsh.last_update
                    FROM risk_scoring_history rsh
                    WHERE risk_id = :id
                    ORDER BY rsh.last_update';
            } else {
                $sql = 'SELECT rsh.risk_id as id, rsh.calculated_risk, rsh.last_update
                    FROM risk_scoring_history rsh
                    ORDER BY rsh.last_update';
            }
            break;
        case 'residual':
            if ($internal_id !== null) {
                $sql = 'SELECT rrsh.risk_id as id, rrsh.residual_risk as calculated_risk, rrsh.last_update
                    FROM residual_risk_scoring_history rrsh
                    WHERE risk_id = :id
                    ORDER BY rrsh.last_update';
            } else {
                $sql = 'SELECT rrsh.risk_id as id, rrsh.residual_risk as calculated_risk, rrsh.last_update
                    FROM residual_risk_scoring_history rrsh
                    ORDER BY rrsh.last_update';
            }
            break;
        case 'current':
            if ($internal_id !== null) {
                $sql = 'SELECT crsh.risk_id as id, crsh.current_risk as calculated_risk, crsh.last_update
                    FROM current_risk_scoring_history crsh
                    WHERE risk_id = :id
                    ORDER BY crsh.last_update';
            } else {
                $sql = 'SELECT crsh.risk_id as id, crsh.current_risk as calculated_risk, crsh.last_update
                    FROM current_risk_scoring_history crsh
                    ORDER BY crsh.last_update';
            }
            break;
        case 'target':
            if ($internal_id !== null) {
                $sql = 'SELECT trsh.risk_id as id, trsh.target_risk as calculated_risk, trsh.last_update
                    FROM target_risk_scoring_history trsh
                    WHERE risk_id = :id
                    ORDER BY trsh.last_update';
            } else {
                $sql = 'SELECT trsh.risk_id as id, trsh.target_risk as calculated_risk, trsh.last_update
                    FROM target_risk_scoring_history trsh
                    ORDER BY trsh.last_update';
            }
            break;
        default:
            db_close($db);
            return [];
    }

    $stmt = $db->prepare($sql);
    if ($internal_id !== null) {
        $stmt->bindParam(':id', $internal_id, PDO::PARAM_INT);
    }
    $stmt->execute();
    $array = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if ($type === 'residual' && empty($array)) {
        if ($internal_id !== null) {
            $sql = 'SELECT crsh.risk_id as id, crsh.current_risk as calculated_risk, crsh.last_update
                FROM current_risk_scoring_history crsh
                WHERE risk_id = :id
                ORDER BY crsh.last_update';
        } else {
            $sql = 'SELECT crsh.risk_id as id, crsh.current_risk as calculated_risk, crsh.last_update
                FROM current_risk_scoring_history crsh
                ORDER BY crsh.last_update';
        }

        $stmt = $db->prepare($sql);
        if ($internal_id !== null) {
            $stmt->bindParam(':id', $internal_id, PDO::PARAM_INT);
        }
        $stmt->execute();
        $array = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    if (team_separation_extra()) {
        require_once(realpath(__DIR__ . '/../extras/separation/index.php'));
        $array = strip_no_access_risks($array);
    }

    db_close($db);

    return $array;
}

/**
 * Build average score series for risk average reports.
 *
 * @param array<int, array<string, mixed>> $rows
 * @return array{dates: string[], averages: float[]}
 */
function reports_risk_build_average_series(array $rows, string $programmatic_formatting, string $formatting, string $timeframe): array
{
    if (empty($rows)) {
        return ['dates' => [], 'averages' => []];
    }

    $risk_ids = [];
    $risk_scores = [];
    $dates = [];
    $averages = [];
    $total = 0;
    $selected_last_update = null;
    $array_index = -1;

    foreach ($rows as $row) {
        $id = $row['id'];
        $calculated_risk = $row['calculated_risk'];
        $last_update = $row['last_update'];
        $formatted_last_update = date($programmatic_formatting, strtotime($last_update));
        $found = array_search($id, $risk_ids);

        if ($found !== false) {
            $total -= $risk_scores[$found];
            $total += $calculated_risk;
            $risk_scores[$found] = $calculated_risk;
        } else {
            $risk_ids[] = $id;
            $risk_scores[] = $calculated_risk;
            $total += $calculated_risk;
        }

        if ($selected_last_update != $formatted_last_update) {
            $average = round(($total / count($risk_ids)), 2);
            $array_index++;
            $dates[$array_index] = $formatted_last_update;
            $averages[$array_index] = $average;
            $selected_last_update = $formatted_last_update;
        } else {
            $averages[$array_index] = round(($total / count($risk_ids)), 2);
        }
    }

    $labels = [];
    $data = [];
    $average = $averages[0];

    for ($date = $dates[0]; $date <= date($programmatic_formatting, time()); $date = date($programmatic_formatting, strtotime("+1 {$timeframe}", strtotime($date)))) {
        $labels[] = date($formatting, strtotime($date));
        $found = array_search($date, $dates);
        if ($found !== false) {
            $average = $averages[$found];
        }
        $data[] = $average;
    }

    return [
        'dates' => $labels,
        'averages' => $data,
    ];
}

/**
 * Average inherent/residual risk scores over time (direct DB, no HTTP).
 *
 * @return array{dates: string[], averages: float[]}
 */
function get_reports_risk_average_chart_data(string $type, string $timeframe = 'day', $risk_id = null): array
{
    [$programmatic_formatting, $formatting, $timeframe] = reports_risk_timeframe_formats($timeframe);
    $rows = get_reports_risk_scoring_history_rows($type, $risk_id);

    return reports_risk_build_average_series($rows, $programmatic_formatting, $formatting, $timeframe);
}

/**
 * Open risk count over time (direct DB, no HTTP).
 *
 * @return array{dates: string[], counts: int[]}
 */
function get_reports_risk_open_count_chart_data(string $timeframe = 'day'): array
{
    [$programmatic_formatting, $formatting, $timeframe] = reports_risk_timeframe_formats($timeframe);

    $db = db_open();
    // Only lifecycle events needed for open-count — never load the full audit_log
    // (can be 100k–1M+ rows and OOM the 256MB PHP limit).
    $sql = "SELECT risk_id AS id, message, timestamp
            FROM audit_log
            WHERE message LIKE 'A new risk ID \"%'
               OR message LIKE 'Risk ID \"% was marked as closed by username \"%'
               OR message LIKE 'Risk ID \"% was reopened by username \"%'
            ORDER BY timestamp";
    $stmt = $db->prepare($sql);
    $stmt->execute();

    $new_pattern = '/^A new risk ID "(?P<id>\d+)" was submitted by username "(?P<username>.*)".*/';
    $closed_pattern = '/^Risk ID "(?P<id>\d+)" was marked as closed by username "(?P<username>.*)".*/';
    $reopened_pattern = '/^Risk ID "(?P<id>\d+)" was reopened by username "(?P<username>.*)".*/';

    $count = 0;
    $selected_timestamp = null;
    $array_index = -1;
    $dates = [];
    $counts = [];
    $team_sep = team_separation_extra();
    if ($team_sep) {
        require_once(realpath(__DIR__ . '/../extras/separation/index.php'));
    }

    // Stream rows — keep only the aggregated series in memory.
    while ($log = $stmt->fetch(PDO::FETCH_ASSOC)) {
        if ($team_sep) {
            $filtered = strip_no_access_risks([$log]);
            if ($filtered === []) {
                continue;
            }
        }

        $timestamp = $log['timestamp'];
        $message = try_decrypt($log['message']);
        $formatted_timestamp = date($programmatic_formatting, strtotime($timestamp));

        if (preg_match($new_pattern, $message)) {
            $count++;
        } elseif (preg_match($closed_pattern, $message)) {
            $count--;
        } elseif (preg_match($reopened_pattern, $message)) {
            $count++;
        } else {
            continue;
        }

        if ($selected_timestamp != $formatted_timestamp && $count > 0) {
            $array_index++;
            $dates[$array_index] = $formatted_timestamp;
            $counts[$array_index] = $count;
            $selected_timestamp = $formatted_timestamp;
        } elseif ($selected_timestamp == $formatted_timestamp) {
            $counts[$array_index] = $count;
        }
    }

    db_close($db);

    if (empty($dates)) {
        return ['dates' => [], 'counts' => []];
    }

    $labels = [];
    $data = [];
    $count = $counts[0];

    for ($date = $dates[0]; $date <= date($programmatic_formatting, time()); $date = date($programmatic_formatting, strtotime("+1 {$timeframe}", strtotime($date)))) {
        $labels[] = date($formatting, strtotime($date));
        $found = array_search($date, $dates);
        if ($found !== false) {
            $count = $counts[$found];
        }
        $data[] = $count;
    }

    return [
        'dates' => $labels,
        'counts' => $data,
    ];
}

/**
 * Resolve risks.id for connectivity visualizer (internal id or legacy display id).
 */
function connectivity_visualizer_resolve_risk_internal_id($risk_ref): int
{
    $id = is_array($risk_ref) ? (int) ($risk_ref['id'] ?? 0) : (int) $risk_ref;
    if ($id <= 0) {
        return 0;
    }
    if (function_exists('check_risk_by_id') && check_risk_by_id($id)) {
        return $id;
    }
    $legacy_internal = risk_parse_input_id($id);
    if ($legacy_internal > 0 && function_exists('check_risk_by_id') && check_risk_by_id($legacy_internal)) {
        return $legacy_internal;
    }

    return $id;
}

/**
 * User-visible risk label for connectivity visualizer nodes/dropdown.
 */
function connectivity_visualizer_risk_display_label(array $risk): string
{
    $internal_id = (int) ($risk['id'] ?? 0);
    $risk_code = isset($risk['risk_code']) && (string) $risk['risk_code'] !== ''
        ? (string) $risk['risk_code']
        : null;
    if (function_exists('format_risk_public_identifier')) {
        return format_risk_public_identifier($risk_code, $internal_id);
    }

    return (string) $internal_id;
}

/**
 * Risk node label with public id + subject.
 */
function connectivity_visualizer_risk_node_label(array $risk, bool $truncate = false): string
{
    $label = connectivity_visualizer_risk_display_label($risk);
    $subject = (string) ($risk['subject'] ?? '');
    $text = '[' . $label . '] ' . $subject;
    if ($truncate && strlen($text) > 50) {
        return substr($text, 0, 50) . '...';
    }

    return $text;
}

/*****************************************
 * FUNCTION: GET CONNECTIVITY VISUALIZER *
 *****************************************/
function get_connectivity_visualizer() {

    global $lang, $escaper;

    echo "
        <div class='card-body my-2 border'>
    ";

    // Begin the filter by form
    echo "
            <form name='filter' method='post' action=''>
    ";

    // Create a filter by
    echo "
                <label>" . $escaper->escapeHtml($lang['FilterBy']) . " :</label>
    ";
    // If no filter was posted
    if (!isset($_POST['filter'])) {
        // Set the filter option to None Selected
        $filter = 0;
    } else {
        $filter = (int)$_POST['filter'];
    }

    // If no selected was posted
    if (!isset($_POST['selected'])) {
        // Set the selected option to None Selected
        $selected = 0;
    } else {
        $selected = (int)$_POST['selected'];
    }

    // Create the dropdown
    echo "
                <select name='filter' onchange='javascript: submit()' class='form-select'>
                    <option value='0'" . ($filter == 0 ? " selected" : "") . ">" . $escaper->escapeHtml($lang['NoneSelected']) . "</option>
                    <option value='1'" . ($filter == 1 ? " selected" : "") . ">" . $escaper->escapeHtml($lang['Risk']) . "</option>
                    <option value='2'" . ($filter == 2 ? " selected" : "") . ">" . $escaper->escapeHtml($lang['Asset']) . "</option>
                    <option value='3'" . ($filter == 3 ? " selected" : "") . ">" . $escaper->escapeHtml($lang['Framework']) . "</option>
                    <option value='4'" . ($filter == 4 ? " selected" : "") . ">" . $escaper->escapeHtml($lang['Control']) . "</option>
                    <option value='5'" . ($filter == 5 ? " selected" : "") . ">" . $escaper->escapeHtml($lang['Test']) . "</option>
                    <option value='6'" . ($filter == 6 ? " selected" : "") . ">" . $escaper->escapeHtml($lang['Document']) . "</option>
                </select>
    ";

    // If the filter is not zero
    if ($filter != 0) {

        // Create an empty array
        $array = [];

        // Script to make dropdown searchable
        echo "
                <script>
                    $(document).ready(function() {
                        $('.searchable-single-select-dropdown').select2();
                    });
                </script>
                
                <label class='mt-3'>" . $escaper->escapeHtml($lang['Selected']) . " :</label>
        ";

        // Create the dropdown
        echo "
                <select style='height: 235px;' class='searchable-single-select-dropdown form-select' name='selected' onchange='javascript: submit()'>
                    <option value='0'" . ($selected == 0 ? " selected" : "") . ">" . $escaper->escapeHtml($lang['NoneSelected']) . "</option>
        ";

        // Get the query based on the filter
        switch ($filter) {

            // If the filter is risks
            case 1:
                // Get the risks (direct DB — avoids HTTP self-call failures on /api/v2/risks)
                $type = "risk";
                $risks = get_risks(0, 'id', 'asc');

                // For each of the risks
                foreach ($risks as $risk) {
                    $internal_id = (int) $risk['id'];
                    $display_label = connectivity_visualizer_risk_display_label($risk);
                    $node_label = connectivity_visualizer_risk_node_label($risk);
                    $color = get_risk_color_for_scoring($risk, 'inherent');
                    echo "
                    <option value='" . $escaper->escapeHtml($internal_id) . "'" . ($selected == $internal_id ? " selected" : "") . ">[" . $escaper->escapeHtml($display_label) . "] " . $escaper->escapeHtml($risk['subject']) . "</option>
                    ";
                    $array[] = [
                        "id" => $internal_id,
                        "node_id" => "risk_id_" . $internal_id,
                        "node_name" => $node_label,
                        "color" => $color,
                    ];
                }
                break;
            case 2:
                // Get the verified assets
                $type = "asset";
                $endpoint = "/api/v2/assets?verified=true";
                $assets = call_simplerisk_api_endpoint($endpoint);
                $assets = $assets['assets'];

                // For each of the assets
                foreach ($assets as $asset) {
                    echo "
                    <option value='" . $escaper->escapeHtml($asset['id']) . "'" . ($selected == $asset['id'] ? " selected" : "") . ">" . $escaper->escapeHtml($asset['name']) . "</option>
                    ";
                    $array[] = [
                        "id" => $escaper->escapeHtml($asset['id']),
                        "node_id" => "asset_id_" . $escaper->escapeHtml($asset['id']),
                        "node_name" => $escaper->escapeHtml($asset['name']),
                        "color" => "#f7dc6f",
                    ];
                }
                break;
            case 3:
                // Get the frameworks
                $type = "framework";
                $endpoint = "/api/v2/governance/frameworks";
                $frameworks = call_simplerisk_api_endpoint($endpoint);
                $frameworks = $frameworks['frameworks'];

                // For each of the frameworks
                foreach ($frameworks as $framework) {
                    echo "
                    <option value='" . $escaper->escapeHtml($framework['value']) . "'" . ($selected == $framework['value'] ? " selected" : "") . ">" . $escaper->escapeHtml($framework['name']) . "</option>
                    ";
                    $array[] = [
                        "id" => $escaper->escapeHtml($framework['value']),
                        "node_id" => "framework_id_" . $escaper->escapeHtml($framework['value']),
                        "node_name" => $escaper->escapeHtml($framework['name']),
                        "color" => "#4a235a",
                    ];
                }
                break;
            case 4:
                // Get the controls
                $type = "control";
                $endpoint = "/api/v2/governance/controls";
                $controls = call_simplerisk_api_endpoint($endpoint);
                $controls = $controls['controls'];

                // For each of the controls
                foreach ($controls as $control) {
                    echo "
                    <option value='" . $escaper->escapeHtml($control['id']) . "'" . ($selected == $control['id'] ? " selected" : "") . ">" . $escaper->escapeHtml($control['long_name']) . "</option>
                    ";
                    $array[] = [
                        "id" => $escaper->escapeHtml($control['id']),
                        "node_id" => "control_id_" . $escaper->escapeHtml($control['id']),
                        "node_name" => $escaper->escapeHtml($control['long_name']),
                        "color" => "#154360",
                    ];
                }
                break;
            case 5:
                // Get the tests
                $type = "test";
                $endpoint = "/api/v2/compliance/tests";
                $tests = call_simplerisk_api_endpoint($endpoint);
                $tests = $tests['tests'];

                // For each of the tests
                foreach ($tests as $test) {
                    echo "
                    <option value='" . $escaper->escapeHtml($test['id']) . "'" . ($selected == $test['id'] ? " selected" : "") . ">" . $escaper->escapeHtml($test['name']) . "</option>
                    ";
                    $array[] = [
                        "id" => $escaper->escapeHtml($test['id']),
                        "node_id" => "test_id_" . $escaper->escapeHtml($test['id']),
                        "node_name" => $escaper->escapeHtml($test['name']),
                        "color" => "#2e86c1",
                    ];
                }
                break;
            case 6:
                // Get the documents
                $type = "document";
                $endpoint = "/api/v2/governance/documents";
                $documents = call_simplerisk_api_endpoint($endpoint);
                $documents = $documents['documents'];

                // For each of the documents
                foreach ($documents as $document) {
                    echo "
                    <option value='" . $escaper->escapeHtml($document['id']) . "'" . ($selected == $document['id'] ? " selected" : "") . ">" . $escaper->escapeHtml($document['document_name']) . "</option>
                    ";
                    $array[] = [
                        "id" => $escaper->escapeHtml($document['id']),
                        "node_id" => "document_id_" . $escaper->escapeHtml($document['id']),
                        "node_name" => $escaper->escapeHtml($document['document_name']),
                        "color" => "#a2d9ce",
                    ];
                }
                break;
            default:
                $type = "unknown";
                $selected = 0;
                break;
        }
    }
    echo "
                </select>
            </form>
        </div>
    ";
    if ($filter != 0) {
        // Display the connectivity information
        connectivity_visualizer($type, $selected, $array);
    }
}

/*************************************
 * FUNCTION: CONNECTIVITY VISUALIZER *
 *************************************/
function connectivity_visualizer($type, $id, $array) {

    global $escaper, $lang;

    // If the id provided is not 0 (None Selected)
    if ($id != 0) {

        // Get the associations based on the type
        switch ($type) {
            case "risk":
                $associations = connectivity_visualizer_associations_risk($id);
                $found = (!empty($associations['frameworks']) || !empty($associations['controls']) || !empty($associations['documents']) || !empty($associations['tests']) || !empty($associations['test_results']) || !empty($associations['assets']));
                break;
            case "asset":
                $associations = connectivity_visualizer_associations_asset($id);
                $found = (!empty($associations['frameworks']) || !empty($associations['controls']) || !empty($associations['documents']) || !empty($associations['tests']) || !empty($associations['test_results']) || !empty($associations['risks']));
                break;
            case "framework":
                $associations = connectivity_visualizer_associations_framework($id);
                $found = (!empty($associations['risks']) || !empty($associations['controls']) || !empty($associations['documents']) || !empty($associations['tests']) || !empty($associations['test_results']) || !empty($associations['assets']));
                break;
            case "control":
                $associations = connectivity_visualizer_associations_control($id);
                $found = (!empty($associations['frameworks']) || !empty($associations['risks']) || !empty($associations['documents']) || !empty($associations['tests']) || !empty($associations['test_results']) || !empty($associations['assets']));
                break;
            case "test":
                $associations = connectivity_visualizer_associations_test($id);
                $found = (!empty($associations['frameworks']) || !empty($associations['controls']) || !empty($associations['documents']) || !empty($associations['risks']) || !empty($associations['test_results']) || !empty($associations['assets']));
                break;
            case "document":
                $associations = connectivity_visualizer_associations_document($id);
                $found = (!empty($associations['frameworks']) || !empty($associations['controls']) || !empty($associations['risks']) || !empty($associations['tests']) || !empty($associations['test_results']) || !empty($associations['assets']));
                break;
            default:
                $associations = [];
                $found = false;
                break;
        }

        // If we found associations, or risk selected — show graph (center node at minimum)
        $key = array_search($id, array_column($array, 'id'));
        if ($found || ($type === 'risk' && $key !== false)) {
            $selected_array = $array[$key];

            // Display the connectivity visualizer
            connectivity_visualizer_display($type, $id, $selected_array, $associations);
            
        // If no associations were found
        } else {
            echo "
                <div class='card-body my-2 border'>
                    <font style='font-weight: bold; color: red;'>" . $escaper->escapeHtml($lang['ThereAreNoConnectionsAssociatedWithTheSelectedValue']) . "</font>
                </div>
            ";
        }
    }
}

/*********************************************
 * FUNCTION: CONNECTIVITY VISUALIZER DISPLAY *
 *********************************************/
function connectivity_visualizer_display($type, $id, $selected_array, $associations) {

    global $escaper, $lang;

    // Create an array of nodes and edges we have already added to prevent duplicates
    $added_nodes = [];
    $added_edges = [];

    // Add the primary node to the graph
    $node_id = $selected_array['node_id'];
    $node_name = $selected_array['node_name'];
    $color = $selected_array['color'];

    // If the name is longer than 50 characters
    if (strlen($node_name) > 50) {
        // Truncate the name to 50 characters
        $node_name = substr($node_name, 0, 50) . "...";
    }

    $added_nodes[] = [
        "node_id" => $node_id,
        "node_name" => $node_name,
        "size" => 20,
        "color" => $color,
    ];

    // Create an accordion div
    echo "
        <div class='accordion my-2'>
            <div class='accordion-item' id='filter-selections-container'>
                <h2 class='accordion-header'>
                    <button type='button' class='accordion-button collapsed' data-bs-toggle='collapse' data-bs-target='#filter-selections-accordion-body'>
                        " . $escaper->escapeHtml($lang['ShowAssociationData']) . "
                    </button>
                </h2>
                <div id='filter-selections-accordion-body' class='accordion-collapse collapse'>
                    <div class='accordion-body card-body'>
                        <div class='row'>
                            <div class='col-4'><h6>" . $escaper->escapeHtml($lang['Type']) . "</h6></div>
                            <div class='col-4'><h6>" . $escaper->escapeHtml($lang['Name']) . "</h6></div>
                            <div class='col-4'><h6>" . $escaper->escapeHtml($lang['Association']) . "</h6></div>
                        </div>
    ";

    // Iterate through the associations
    foreach ($associations as $key => $association) {
        // Iterate through the nodes to add the nodes
        foreach ($association as $node) {
            // Get the node details
            $node_id = $node['node_id'];
            $node_name = $node['node_name'];
            $connected_node_id = $node['connected_node_id'];
            $color = $node['color'];

            // If we haven't already created this node
            if (!in_array($node_id, array_column($added_nodes, "node_id"))) {
                // Add the node to the graph
                $added_nodes[] = [
                    "node_id" => $node_id,
                    "node_name" => $node_name,
                    "size" => 10,
                    "color" => $color,
                ];

                // Add the node to the table
                echo "
                        <div class='row'>
                            <div class='col-4'>{$key}</div>
                            <div class='col-4'>{$node_name}</div>
                            <div class='col-4'>{$node_id} => {$connected_node_id}</div>
                        </div>
                ";
            }

            // If the current edge does not overlap with an existing edge
            $edge1 = in_array($connected_node_id, array_column($added_edges, $node_id));
            $edge2 = in_array($node_id, array_column($added_edges, $connected_node_id));
            if (!$edge1 && !$edge2) {
                // Add the edge to the added_edges array
                $added_edges[] = [
                    "node_id" => $node_id,
                    "connected_node_id" => $connected_node_id,
                ];
            }
        }
    }
    
    echo "
                    </div>
                </div>
            </div>
        </div>
    ";

    // Display the graphology graph
    echo "
        <div class='card-body my-2 border'>
            <div id='connectivity_visualizer' style='height: 500px;'></div>
            <script type='module'>
                import {circular} from 'https://cdn.jsdelivr.net/npm/graphology-layout@0.6.1/+esm';

                // Create a graphology graph
                const graph = new graphology.Graph();
    ";

    // For each of the added nodes
    foreach ($added_nodes as $node) {
        // Display the node
        $node_id = $node['node_id'];
        $node_name = $node['node_name'];
        $size = $node['size'];
        $color = $node['color'];
        echo "
                graph.addNode(\"{$node_id}\", { label: \"{$node_name}\", x: Math.random(), y: Math.random(), size: {$size}, color: \"{$color}\" });
        ";
    }

    // For each of the added edges
    foreach ($added_edges as $edge) {
        // Display the edge
        $node_id = $edge['node_id'];
        $connected_node_id = $edge['connected_node_id'];
        echo "
                graph.addEdge(\"{$node_id}\", \"{$connected_node_id}\", { size: 1, color: \"black\" });
        ";
    }

    echo "              
                // Set a circular layout of the graph
                circular.assign(graph);
                
                // Instantiate sigma.js and render the graph
                const sigmaInstance = new Sigma(graph, document.getElementById(\"connectivity_visualizer\"));
                
            </script>
        </div>
    ";
}

/*******************************************************
 * FUNCTION: CONNECTIVITY VISUALIZER ASSOCIATIONS RISK *
 *******************************************************/
function connectivity_visualizer_associations_risk($id)
{
    // Create the default empty arrays
    $asset_associations = [];
    $control_associations = [];
    $framework_associations = [];
    $test_associations = [];
    $document_associations = [];
    $test_result_associations = [];

    // If a value has been selected
    if (!is_null($id))
    {
        $asset_associations = get_asset_connectivity_for_risk($id);
        $control_associations = get_control_connectivity_for_risk($id);
    }

    // For each control association — direct PHP (avoid HTTP self-call failures)
    foreach ($control_associations as $value)
    {
        $control_id = $value['control_id'];
        $framework_associations = array_merge(
            (array) $framework_associations,
            (array) get_framework_connectivity_for_control($control_id)
        );
        $test_associations = array_merge(
            (array) $test_associations,
            (array) get_test_connectivity_for_control($control_id)
        );
        $document_associations = array_merge(
            (array) $document_associations,
            (array) get_document_connectivity_for_control($control_id)
        );
    }

    // For each test association
    foreach ($test_associations as $value)
    {
        $test_id = $value['test_id'];
        $test_result_associations = array_merge(
            (array) $test_result_associations,
            (array) get_results_connectivity_for_test($test_id)
        );
    }

    // Merge the association arrays
    $associations = [
        "assets" => $asset_associations,
        "controls" => $control_associations,
        "frameworks" => $framework_associations,
        "tests" => $test_associations,
        "documents" => $document_associations,
        "test_results" => $test_result_associations,
    ];

    // Return the associations
    return $associations;
}

/********************************************************
 * FUNCTION: CONNECTIVITY VISUALIZER ASSOCIATIONS ASSET *
 ********************************************************/
function connectivity_visualizer_associations_asset($id)
{
    // Create the default empty arrays
    $risk_associations = [];
    $control_associations = [];
    $framework_associations = [];
    $test_associations = [];
    $document_associations = [];
    $test_result_associations = [];

    // If a value has been selected
    if (!is_null($id))
    {
        // Get the associations for the risk
        $endpoint = "/api/v2/assets/associations?id={$id}";
        $associations = call_simplerisk_api_endpoint($endpoint);
        $risk_associations = $associations['risks'];
    }

    // For each risk association
    foreach ($risk_associations as $value)
    {
        // Get the risk id
        $risk_id = $value['risk_id'];

        // Get the associations for the control
        $endpoint = "/api/v2/risks/associations?id={$risk_id}";
        $associations = call_simplerisk_api_endpoint($endpoint);
        $control_associations = array_merge((array)$control_associations, (array)$associations['controls']);
    }

    // For each control association
    foreach ($control_associations as $value)
    {
        // Get the control id
        $control_id = $value['control_id'];

        // Get the associations for the control
        $endpoint = "/api/v2/governance/controls/associations?id={$control_id}";
        $associations = call_simplerisk_api_endpoint($endpoint);
        $framework_associations = array_merge((array)$framework_associations, (array)$associations['frameworks']);
        $test_associations = array_merge((array)$test_associations, (array)$associations['tests']);
        $document_associations = array_merge((array)$document_associations, (array)$associations['documents']);
    }

    // For each test association
    foreach ($test_associations as $value)
    {
        // Get the test id
        $test_id = $value['test_id'];

        // Get the associations for the test result
        $endpoint = "/api/v2/compliance/tests/associations?id={$test_id}";
        $associations = call_simplerisk_api_endpoint($endpoint);
        $test_result_associations = array_merge((array)$test_result_associations, (array)$associations['test_results']);
    }

    // Merge the association arrays
    $associations = [
        "risks" => $risk_associations,
        "controls" => $control_associations,
        "frameworks" => $framework_associations,
        "tests" => $test_associations,
        "documents" => $document_associations,
        "test_results" => $test_result_associations,
    ];

    // Return the associations
    return $associations;
}

/************************************************************
 * FUNCTION: CONNECTIVITY VISUALIZER ASSOCIATIONS FRAMEWORK *
 ************************************************************/
function connectivity_visualizer_associations_framework($id)
{
    // Create the default empty arrays
    $control_associations = [];
    $test_associations = [];
    $document_associations = [];
    $risk_associations = [];
    $test_result_associations = [];
    $asset_associations = [];

    // If a value has been selected
    if (!is_null($id))
    {
        // Get the associations for the framework
        $endpoint = "/api/v2/governance/frameworks/associations?id={$id}";
        $associations = call_simplerisk_api_endpoint($endpoint);
        $control_associations = $associations['controls'];
    }

    // For each control association
    foreach ($control_associations as $value)
    {
        // Get the control id
        $control_id = $value['control_id'];

        // Get the associations for the control
        $endpoint = "/api/v2/governance/controls/associations?id={$control_id}";
        $associations = call_simplerisk_api_endpoint($endpoint);
        $test_associations = array_merge((array)$test_associations, (array)$associations['tests']);
        $document_associations = array_merge((array)$document_associations, (array)$associations['documents']);
        $risk_associations = array_merge((array)$risk_associations, (array)$associations['risks']);
    }

    // For each test association
    foreach ($test_associations as $value)
    {
        // Get the test id
        $test_id = $value['test_id'];

        // Get the associations for the test result
        $endpoint = "/api/v2/compliance/tests/associations?id={$test_id}";
        $associations = call_simplerisk_api_endpoint($endpoint);
        $test_result_associations = array_merge((array)$test_result_associations, (array)$associations['test_results']);
    }

    // For each risk association
    foreach ($risk_associations as $value)
    {
        // Get the risk id
        $risk_id = $value['risk_id'];

        // Get the associations for the risk
        $endpoint = "/api/v2/risks/associations?id={$risk_id}";
        $associations = call_simplerisk_api_endpoint($endpoint);
        $asset_associations = array_merge((array)$asset_associations, (array)$associations['assets']);
    }

    // Merge the association arrays
    $associations = [
        "assets" => $asset_associations,
        "controls" => $control_associations,
        "tests" => $test_associations,
        "documents" => $document_associations,
        "test_results" => $test_result_associations,
        "risks" => $risk_associations,
    ];

    // Return the associations
    return $associations;
}

/**********************************************************
 * FUNCTION: CONNECTIVITY VISUALIZER ASSOCIATIONS CONTROL *
 **********************************************************/
function connectivity_visualizer_associations_control($id)
{
    // Create the default empty arrays
    $framework_associations = [];
    $test_associations = [];
    $document_associations = [];
    $risk_associations = [];
    $test_result_associations = [];
    $asset_associations = [];

    // If a value has been selected
    if (!is_null($id))
    {
        // Get the associations for the control
        $endpoint = "/api/v2/governance/controls/associations?id={$id}";
        $associations = call_simplerisk_api_endpoint($endpoint);
        $framework_associations = $associations['frameworks'];
        $test_associations = $associations['tests'];
        $document_associations = $associations['documents'];
        $risk_associations = $associations['risks'];
    }

    // For each test association
    foreach ($test_associations as $value)
    {
        // Get the test id
        $test_id = $value['test_id'];

        // Get the associations for the test result
        $endpoint = "/api/v2/compliance/tests/associations?id={$test_id}";
        $associations = call_simplerisk_api_endpoint($endpoint);
        $test_result_associations = array_merge((array)$test_result_associations, (array)$associations['test_results']);
    }

    // For each risk association
    foreach ($risk_associations as $value)
    {
        // Get the risk id
        $risk_id = $value['risk_id'];

        // Get the associations for the risk
        $endpoint = "/api/v2/risks/associations?id={$risk_id}";
        $associations = call_simplerisk_api_endpoint($endpoint);
        $asset_associations = array_merge((array)$asset_associations, (array)$associations['assets']);
    }

    // Merge the association arrays
    $associations = [
        "assets" => $asset_associations,
        "frameworks" => $framework_associations,
        "tests" => $test_associations,
        "documents" => $document_associations,
        "test_results" => $test_result_associations,
        "risks" => $risk_associations,
    ];

    // Return the associations
    return $associations;
}

/*******************************************************
 * FUNCTION: CONNECTIVITY VISUALIZER ASSOCIATIONS TEST *
 *******************************************************/
function connectivity_visualizer_associations_test($id)
{
    // Create the default empty arrays
    $framework_associations = [];
    $control_associations = [];
    $document_associations = [];
    $risk_associations = [];
    $test_result_associations = [];
    $asset_associations = [];

    // If a value has been selected
    if (!is_null($id))
    {
        // Get the associations for the test
        $endpoint = "/api/v2/compliance/tests/associations?id={$id}";
        $associations = call_simplerisk_api_endpoint($endpoint);
        $test_result_associations = $associations['test_results'];
        $control_associations = $associations['controls'];
    }

    // For each control association
    foreach ($control_associations as $value)
    {
        // Get the control id
        $control_id = $value['control_id'];

        // Get the associations for the control
        $endpoint = "/api/v2/governance/controls/associations?id={$control_id}";
        $associations = call_simplerisk_api_endpoint($endpoint);
        $framework_associations = array_merge((array)$framework_associations, (array)$associations['frameworks']);
        $document_associations = array_merge((array)$document_associations, (array)$associations['documents']);
        $risk_associations = array_merge((array)$risk_associations, (array)$associations['risks']);
    }

    // For each risk association
    foreach ($risk_associations as $value)
    {
        // Get the risk id
        $risk_id = $value['risk_id'];

        // Get the associations for the risk
        $endpoint = "/api/v2/risks/associations?id={$risk_id}";
        $associations = call_simplerisk_api_endpoint($endpoint);
        $asset_associations = array_merge((array)$asset_associations, (array)$associations['assets']);
    }

    // Merge the association arrays
    $associations = [
        "assets" => $asset_associations,
        "frameworks" => $framework_associations,
        "test_results" => $test_result_associations,
        "documents" => $document_associations,
        "controls" => $control_associations,
        "risks" => $risk_associations,
    ];

    // Return the associations
    return $associations;
}

/***********************************************************
 * FUNCTION: CONNECTIVITY VISUALIZER ASSOCIATIONS DOCUMENT *
 ***********************************************************/
function connectivity_visualizer_associations_document($id)
{
    // Create the default empty arrays
    $framework_associations = [];
    $control_associations = [];
    $test_associations = [];
    $risk_associations = [];
    $test_result_associations = [];
    $asset_associations = [];

    // If a value has been selected
    if (!is_null($id))
    {
        // Get the associations for the document
        $endpoint = "/api/v2/governance/documents/associations?id={$id}";
        $associations = call_simplerisk_api_endpoint($endpoint);
        $control_associations = $associations['controls'];
    }

    // For each control association
    foreach ($control_associations as $value)
    {
        // Get the control id
        $control_id = $value['control_id'];

        // Get the associations for the control
        $endpoint = "/api/v2/governance/controls/associations?id={$control_id}";
        $associations = call_simplerisk_api_endpoint($endpoint);
        $framework_associations = array_merge((array)$framework_associations, (array)$associations['frameworks']);
        $test_associations = array_merge((array)$test_associations, (array)$associations['tests']);
        $risk_associations = array_merge((array)$risk_associations, (array)$associations['risks']);
    }

    // For each risk association
    foreach ($risk_associations as $value)
    {
        // Get the risk id
        $risk_id = $value['risk_id'];

        // Get the associations for the risk
        $endpoint = "/api/v2/risks/associations?id={$risk_id}";
        $associations = call_simplerisk_api_endpoint($endpoint);
        $asset_associations = array_merge((array)$asset_associations, (array)$associations['assets']);
    }

    // For each test association
    foreach ($test_associations as $value)
    {
        // Get the test id
        $test_id = $value['test_id'];

        // Get the associations for the test result
        $endpoint = "/api/v2/compliance/tests/associations?id={$test_id}";
        $associations = call_simplerisk_api_endpoint($endpoint);
        $test_result_associations = array_merge((array)$test_result_associations, (array)$associations['test_results']);
    }

    // Merge the association arrays
    $associations = [
        "assets" => $asset_associations,
        "frameworks" => $framework_associations,
        "test_results" => $test_result_associations,
        "tests" => $test_associations,
        "controls" => $control_associations,
        "risks" => $risk_associations,
    ];

    // Return the associations
    return $associations;
}

/*********************************************
 * FUNCTION: GET ASSET CONNECTIVITY FOR RISK *
 *********************************************/
function get_asset_connectivity_for_risk($risk_id)
{
    global $lang, $escaper;

    $id = connectivity_visualizer_resolve_risk_internal_id($risk_id);

    // Open the database connection
    $db = db_open();

    // Create an empty array to track assets we have already added
    $assets_added = [];

    // Get the assets
    $stmt = $db->prepare("SELECT DISTINCT id, name FROM assets a LEFT JOIN risks_to_assets rta ON a.id = rta.asset_id WHERE rta.risk_id = :risk_id AND verified=1;");
    $stmt->bindParam(":risk_id", $id, PDO::PARAM_INT);
    $stmt->execute();

    // Store the list in the array
    $array = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // For each item in the array
    foreach ($array as $value)
    {
        // Get the asset name and id
        $asset_id = $value['id'];
        $asset_name = try_decrypt($value['name']);

        // Create the asset to risk association
        $associations[] =[
            "risk_id" => $id,
            "asset_id" => $asset_id,
            "asset_name" => $asset_name,
            "node_id" => "asset_id_{$asset_id}",
            "node_name" => $asset_name,
            "connected_node_id" => "risk_id_{$id}",
            "color" => "#f7dc6f",
        ];

        // Track the added asset id
        $assets_added[] = $asset_id;
    }

    // Get the asset groups
    $stmt = $db->prepare("SELECT DISTINCT a.id, a.name FROM risks_to_asset_groups rtag LEFT JOIN risks r ON rtag.risk_id = r.id LEFT JOIN assets_asset_groups aag ON aag.asset_group_id = rtag.asset_group_id LEFT JOIN assets a ON a.id = aag.asset_id WHERE rtag.risk_id = :risk_id;");
    $stmt->bindParam(":risk_id", $id, PDO::PARAM_INT);
    $stmt->execute();

    // Store the list in the array
    $array = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // For each item in the array
    foreach ($array as $value)
    {
        // Get the asset name and id
        $asset_id = $value['id'];
        $asset_name = try_decrypt($value['name']);

        // If the asset name is not empty or null
        if ($asset_name != null && $asset_name != '')
        {
            // If the asset has not already been added
            if (!in_array($asset_id, $assets_added))
            {
                // Add the association
                $associations[] = [
                    "risk_id" => $id,
                    "asset_id" => $asset_id,
                    "asset_name" => $asset_name,
                    "node_id" => "asset_id_{$asset_id}",
                    "node_name" => $asset_name,
                    "connected_node_id" => "risk_id_{$id}",
                    "color" => "#f7dc6f",
                ];

                // Track the added asset id
                $assets_added[] = $asset_id;
            }
        }
    }

    // Close the database connection
    db_close($db);

    // Return the associations
    return $associations ?? [];
}

/***********************************************
 * FUNCTION: GET CONTROL CONNECTIVITY FOR RISK *
 ***********************************************/
function get_control_connectivity_for_risk($risk_id)
{
    global $lang, $escaper;

    $id = connectivity_visualizer_resolve_risk_internal_id($risk_id);
    $associations = [];
    $controls_seen = [];

    $append_control = static function (?int $control_id, ?string $control_name) use (&$associations, &$controls_seen, $risk_id, $id) {
        if ($control_id === null || $control_id <= 0 || $control_name === null || $control_name === '') {
            return;
        }
        if (isset($controls_seen[$control_id])) {
            return;
        }
        $controls_seen[$control_id] = true;
        $associations[] = [
            'risk_id' => $risk_id,
            'control_id' => $control_id,
            'control_name' => $control_name,
            'node_id' => "control_id_{$control_id}",
            'node_name' => $control_name,
            'connected_node_id' => "risk_id_{$id}",
            'color' => '#154360',
        ];
    };

    $db = db_open();

    $stmt = $db->prepare("
        SELECT DISTINCT fc.id, fc.short_name
        FROM mitigations m
        LEFT JOIN mitigation_to_controls mtc ON m.id = mtc.mitigation_id
        LEFT JOIN framework_controls fc ON mtc.control_id = fc.id AND fc.deleted = 0
        WHERE m.risk_id = :risk_id
    ");
    $stmt->bindParam(':risk_id', $id, PDO::PARAM_INT);
    $stmt->execute();
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $value) {
        $append_control(isset($value['id']) ? (int) $value['id'] : null, $value['short_name'] ?? null);
    }

    if (function_exists('table_exists') && table_exists('risk_control_effectiveness')) {
        $stmt = $db->prepare("
            SELECT DISTINCT fc.id, fc.short_name
            FROM risk_control_effectiveness rce
            INNER JOIN framework_controls fc ON fc.id = rce.control_id AND fc.deleted = 0
            WHERE rce.risk_id = :risk_id
              AND rce.control_id IS NOT NULL
              AND rce.control_id > 0
        ");
        $stmt->bindParam(':risk_id', $id, PDO::PARAM_INT);
        $stmt->execute();
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $value) {
            $append_control(isset($value['id']) ? (int) $value['id'] : null, $value['short_name'] ?? null);
        }
    }

    db_close($db);

    return $associations;
}

/*********************************************
 * FUNCTION: GET RISK CONNECTIVITY FOR ASSET *
 *********************************************/
function get_risk_connectivity_for_asset($asset_id)
{
    global $lang, $escaper;

    // Open the database connection
    $db = db_open();

    // Get the assets
    $stmt = $db->prepare("SELECT DISTINCT r.id, r.subject, rs.calculated_risk FROM risks r LEFT JOIN risk_scoring rs ON r.id = rs.id LEFT JOIN risks_to_assets rta ON r.id = rta.risk_id WHERE rta.asset_id = :asset_id;");
    $stmt->bindParam(":asset_id", $asset_id, PDO::PARAM_INT);
    $stmt->execute();

    // Store the list in the array
    $array = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // If team separation is enabled
    if (team_separation_extra())
    {
        //Include the team separation extra
        require_once(realpath(__DIR__ . '/../extras/separation/index.php'));

        // Strip risks that the user shouldn't have access to
        $array = strip_no_access_risks($array, null, "id");
    }

    // For each item in the array
    foreach ($array as $value)
    {
        $internal_id = (int) $value['id'];
        $subject = connectivity_visualizer_risk_node_label($value, true);
        $color = get_risk_color_for_scoring($value, 'inherent');

        // Create the risk to asset association
        $associations[] = [
            "asset_id" => $asset_id,
            "risk_id" => $internal_id,
            "risk_name" => $subject,
            "node_id" => "risk_id_{$internal_id}",
            "node_name" => $subject,
            "connected_node_id" => "asset_id_{$asset_id}",
            "color" => $color,
        ];
    }

    // Close the database connection
    db_close($db);

    // Return the associations
    return $associations ?? [];
}

/****************************************************
 * FUNCTION: GET FRAMEWORK CONNECTIVITY FOR CONTROL *
 ****************************************************/
function get_framework_connectivity_for_control($control_id)
{
    global $lang, $escaper;

    // Open the database connection
    $db = db_open();

    // Get the frameworks for this control
    $stmt = $db->prepare("SELECT DISTINCT f.value, f.name FROM framework_control_mappings fcm LEFT JOIN frameworks f ON f.value = fcm.framework WHERE fcm.control_id = :control_id;");
    $stmt->bindParam(":control_id", $control_id, PDO::PARAM_INT);
    $stmt->execute();

    // Store the list in the array
    $frameworks = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // For each framework
    foreach ($frameworks as $value)
    {
        // Get the framework name and id
        $framework_id = $value['value'];
        $framework_name = try_decrypt($value['name']);

        // Display the connectivity to frameworks
        $associations[] = [
            "control_id" => $control_id,
            "framework_id" => $framework_id,
            "framework_name" => $framework_name,
            "node_id" => "framework_id_{$framework_id}",
            "node_name" => $framework_name,
            "connected_node_id" => "control_id_{$control_id}",
            "color" => "#4a235a",
        ];
    }

    // Close the database connection
    db_close($db);

    // Return the associations
    return $associations ?? [];
}

/***********************************************
 * FUNCTION: GET RISK CONNECTIVITY FOR CONTROL *
 ***********************************************/
function get_risk_connectivity_for_control($control_id)
{
    global $lang, $escaper;

    // Open the database connection
    $db = db_open();

    // Get the risks for this control
    $stmt = $db->prepare("SELECT DISTINCT r.id, r.subject, rs.calculated_risk FROM risks r LEFT JOIN risk_scoring rs ON r.id = rs.id LEFT JOIN mitigations m ON r.id = m.risk_id LEFT JOIN mitigation_to_controls mtc ON m.id = mtc.mitigation_id WHERE mtc.control_id = :control_id;");
    $stmt->bindParam(":control_id", $control_id, PDO::PARAM_INT);
    $stmt->execute();

    // Store the list in the array
    $risks = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // If team separation is enabled
    if (team_separation_extra())
    {
        //Include the team separation extra
        require_once(realpath(__DIR__ . '/../extras/separation/index.php'));

        // Strip risks that the user shouldn't have access to
        $risks = strip_no_access_risks($risks, null, "id");
    }

    // For each risk
    foreach ($risks as $value)
    {
        $internal_id = (int) $value['id'];
        $subject = connectivity_visualizer_risk_node_label($value, true);
        $color = get_risk_color_for_scoring($value, 'inherent');

        // Display the connectivity to risks
        $associations[] = [
            "control_id" => $control_id,
            "risk_id" => $internal_id,
            "risk_name" => $subject,
            "node_id" => "risk_id_{$internal_id}",
            "node_name" => $subject,
            "connected_node_id" => "control_id_{$control_id}",
            "color" => $color,
        ];
    }

    // Close the database connection
    db_close($db);

    // Return the associations
    return $associations ?? [];
}

/***********************************************
 * FUNCTION: GET TEST CONNECTIVITY FOR CONTROL *
 ***********************************************/
function get_test_connectivity_for_control($control_id)
{
    global $lang, $escaper;

    // Open the database connection
    $db = db_open();

    // Get the tests for this control
    $stmt = $db->prepare("SELECT DISTINCT fct.id, fct.name FROM framework_control_tests fct WHERE fct.framework_control_id = :control_id;");
    $stmt->bindParam(":control_id", $control_id, PDO::PARAM_INT);
    $stmt->execute();

    // Store the list in the array
    $tests = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // For each test
    foreach ($tests as $value)
    {
        // Get the test name and id
        $test_id = $value['id'];
        $test_name = $value['name'];

        // Display the connectivity to tests
        $associations[] = [
            "control_id" => $control_id,
            "test_id" => $test_id,
            "test_name" => $test_name,
            "node_id" => "test_id_{$test_id}",
            "node_name" => $test_name,
            "connected_node_id" => "control_id_{$control_id}",
            "color" => "#2e86c1",
        ];
    }

    // Close the database connection
    db_close($db);

    // Return the associations
    return $associations ?? [];
}

/****************************************************
 * FUNCTION: GET CONTROL CONNECTIVITY FOR FRAMEWORK *
 ****************************************************/
function get_control_connectivity_for_framework($framework_id)
{
    global $lang, $escaper;

    // Open the database connection
    $db = db_open();

    // Get the controls for this framework
    $stmt = $db->prepare("SELECT DISTINCT fc.id, fc.short_name FROM framework_controls fc LEFT JOIN framework_control_mappings fcm ON fc.id = fcm.control_id WHERE fcm.framework = :framework_id;");
    $stmt->bindParam(":framework_id", $framework_id, PDO::PARAM_INT);
    $stmt->execute();

    // Store the list in the array
    $controls = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // For each control
    foreach ($controls as $value)
    {
        // Get the control name and id
        $control_id = $value['id'];
        $control_name = $value['short_name'];

        // Display the connectivity to frameworks
        $associations[] = [
            "framework_id" => $framework_id,
            "control_id" => $control_id,
            "control_name" => $control_name,
            "node_id" => "control_id_{$control_id}",
            "node_name" => $control_name,
            "connected_node_id" => "framework_id_{$framework_id}",
            "color" => "#154360",
        ];
    }

    // Close the database connection
    db_close($db);

    // Return the associations
    return $associations ?? [];
}

/***********************************************
 * FUNCTION: GET CONTROL CONNECTIVITY FOR TEST *
 ***********************************************/
function get_control_connectivity_for_test($test_id)
{
    global $lang, $escaper;

    // Open the database connection
    $db = db_open();

    // Get the controls for this framework
    $stmt = $db->prepare("SELECT DISTINCT fc.id, fc.short_name FROM framework_controls fc LEFT JOIN framework_control_tests fct ON fc.id = fct.framework_control_id WHERE fct.id = :test_id;");
    $stmt->bindParam(":test_id", $test_id, PDO::PARAM_INT);
    $stmt->execute();

    // Store the list in the array
    $controls = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // For each control
    foreach ($controls as $value)
    {
        // Get the control name and id
        $control_id = $value['id'];
        $control_name = $value['short_name'];

        // Display the connectivity to tests
        $associations[] = [
            "test_id" => $test_id,
            "control_id" => $control_id,
            "control_name" => $control_name,
            "node_id" => "control_id_{$control_id}",
            "node_name" => $control_name,
            "connected_node_id" => "test_id_{$test_id}",
            "color" => "#154360",
        ];
    }

    // Close the database connection
    db_close($db);

    // Return the associations
    return $associations ?? [];
}

/***************************************************
 * FUNCTION: GET CONTROL CONNECTIVITY FOR DOCUMENT *
 ***************************************************/
function get_control_connectivity_for_document($document_id)
{
    global $lang, $escaper;

    // Open the database connection
    $db = db_open();

    // Get the list of control ids for the document
    $stmt = $db->prepare("SELECT DISTINCT control_ids FROM documents WHERE id = :document_id;");
    $stmt->bindParam(":document_id", $document_id, PDO::PARAM_INT);
    $stmt->execute();
    $control_ids_array = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $control_ids = $control_ids_array[0]['control_ids'];

    // If the control_ids is not null
    if ($control_ids != null)
    {
        // Get the controls for this document
        $stmt = $db->prepare("SELECT DISTINCT fc.id, fc.short_name FROM framework_controls fc WHERE FIND_IN_SET(fc.id, '" . $control_ids . "');");
        $stmt->execute();

        // Store the list in the array
        $controls = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // For each control
        foreach ($controls as $value)
        {
            // Get the control name and id
            $control_id = $value['id'];
            $control_name = $value['short_name'];

            // Display the connectivity to documents
            $associations[] = [
                "document_id" => $document_id,
                "control_id" => $control_id,
                "control_name" => $control_name,
                "node_id" => "control_id_{$control_id}",
                "node_name" => $control_name,
                "connected_node_id" => "document_id_{$document_id}",
                "color" => "#154360",
            ];
        }
    }

    // Close the database connection
    db_close($db);

    // Return the associations
    return $associations ?? [];
}

/***************************************************
 * FUNCTION: GET DOCUMENT CONNECTIVITY FOR CONTROL *
 ***************************************************/
function get_document_connectivity_for_control($control_id)
{
    global $lang, $escaper;

    // Open the database connection
    $db = db_open();

    // Get the list of documents with this control id
    $stmt = $db->prepare("SELECT DISTINCT d.id, d.document_name FROM documents d WHERE FIND_IN_SET(:control_id, d.control_ids);");
    $stmt->bindParam(":control_id", $control_id, PDO::PARAM_INT);
    $stmt->execute();

    // Store the list in the array
    $documents = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // For each document
    foreach ($documents as $value)
    {
        // Get the document name and id
        $document_id = $value['id'];
        $document_name = $value['document_name'];

        // Display the connectivity to documents
        $associations[] = [
            "control_id" => $control_id,
            "document_id" => $document_id,
            "document_name" => $document_name,
            "node_id" => "document_id_{$document_id}",
            "node_name" => $document_name,
            "connected_node_id" => "control_id_{$control_id}",
            "color" => "#a2d9ce",
        ];
    }

    // Close the database connection
    db_close($db);

    // Return the associations
    return $associations ?? [];
}

/***********************************************
 * FUNCTION: GET RESULTS CONNECTIVITY FOR TEST *
 ***********************************************/
function get_results_connectivity_for_test($test_id)
{
    global $lang, $escaper;

    // Open the database connection
    $db = db_open();

    // Get the controls for this framework
    $stmt = $db->prepare("SELECT DISTINCT fctr.id, fctr.test_result, fctr.test_date FROM framework_control_test_results fctr LEFT JOIN framework_control_test_audits fcta ON fctr.test_audit_id = fcta.id LEFT JOIN framework_control_tests fct ON fct.id = fcta.test_id WHERE fct.id = :test_id;");
    $stmt->bindParam(":test_id", $test_id, PDO::PARAM_INT);
    $stmt->execute();

    // Store the list in the array
    $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // For each test result
    foreach ($results as $value)
    {
        // Get the result name and id
        $result_id = $value['id'];
        $result_name = $value['test_result'];
        $result_date = $value['test_date'];

        // Get the color based on the test result
        switch ($result_name)
        {
            case "Pass":
                $color = "#66CC00";
                break;
            case "Fail":
                $color = "#FF0000";
                break;
            default:
                $color = "#D3D3D3";
                break;
        }

        // Display the connectivity to results
        $associations[] = [
            "test_id" => $test_id,
            "test_result_id" => $result_id,
            "test_result_name" => $result_date . " [" . $result_name . "]",
            "node_id" => "test_result_id_{$result_id}",
            "node_name" => $result_date . " [" . $result_name . "]",
            "connected_node_id" => "test_id_{$test_id}",
            "color" => $color,
        ];
    }

    // Close the database connection
    db_close($db);

    // Return the associations
    return $associations ?? [];
}

/***************************************************
 * FUNCTION: DISPLAY CONTROL MATURITY SPIDER CHART *
 ***************************************************/
function display_control_maturity_spider_chart($framework_id) {
    
	global $escaper, $lang;

	// Get the control gap information for this framework
	$control_gaps = get_control_gaps($framework_id, "all_maturity", "control_family", "asc");

	// Create an empty current category
	$current_category = "null";

	// Create an empty categories array
	$categories = [];

	// Create an empty categories count array
	$categories_count = [];

	// Create an empty categories current maturity sum array
	$categories_current_maturity_sum = [];

	// Create an empty categories desired maturity sum array
	$categories_desired_maturity_sum = [];

	// Get the list of control gaps
	foreach ($control_gaps as $value) {

	    // Escaping it here as it's used later both as key and value and wanted to make sure that they match
        // Also, passing null to the third parameter of str_replace is deprecated, so using an empty string instead
	    $value['family_short_name'] = str_replace("'", "\'", $value['family_short_name'] ?? '');

		// If this is not the current category
		if ($value['family_short_name'] != $current_category) {

			// Add the family to the category array
			$categories[] = $value['family_short_name'];

			// Set the count for this family to one
			$categories_count[$value['family_short_name']] = 1;

			// Put the first value in the categories current maturity sum array
			$categories_current_maturity_sum[$value['family_short_name']] = $value['control_maturity'];

			// Put the first value in the categories desired maturity sum array
			$categories_desired_maturity_sum[$value['family_short_name']] = $value['desired_maturity'];

			// Set the new current category
			$current_category = $value['family_short_name'];

        // If the category hasn't changed
		} else {

			// Increment the count
			$categories_count[$value['family_short_name']] = $categories_count[$value['family_short_name']] + 1;

			// Increment the current maturity sum
			$categories_current_maturity_sum[$value['family_short_name']] = $categories_current_maturity_sum[$value['family_short_name']] + $value['control_maturity'];

			// Increment the desired maturity sum
			$categories_desired_maturity_sum[$value['family_short_name']] = $categories_desired_maturity_sum[$value['family_short_name']] + $value['desired_maturity'];

		}

	}

	// Create the empty data arrays
	$categories_current_maturity_average = [];
	$categories_desired_maturity_average = [];

	// For each category
	foreach ($categories as $key => $value) {

		// Average = sum / value
		$current_maturity_average = $categories_current_maturity_sum[$value] / $categories_count[$value];
		$desired_maturity_average = $categories_desired_maturity_sum[$value] / $categories_count[$value];
		$categories_current_maturity_average[] = round($current_maturity_average, 1);
		$categories_desired_maturity_average[] = round($desired_maturity_average, 1);

	}

	// Create the Current Maturity dataset
    $current_maturity_label = str_replace("'", "\'", $lang['CurrentControlMaturity']);
    $current_maturity_dataset = [
        "label" => $current_maturity_label,
        "data" => empty($categories_current_maturity_average) ? [] : $categories_current_maturity_average,
    ];

	// Create the Desired Maturity dataset
    $desired_maturity_label = str_replace("'", "\'", $lang['DesiredControlMaturity']);
    $desired_maturity_dataset = [
        "label" => $desired_maturity_label,
        "data" => empty($categories_desired_maturity_average) ? [] : $categories_desired_maturity_average,
    ];

    // Create the combined datasets array
    $datasets = [
        $current_maturity_dataset,
        $desired_maturity_dataset
    ];

    $title = $escaper->escapeHtml($lang['CurrentVsDesiredMaturity']);
    $element_id = "control_maturity_spider_chart";
    create_chartjs_radar_code($title, $element_id, $categories, $datasets);

}

/*********************************************
 * FUNCTION: GET GROUP NAME FROM GROUP VALUE *
 *********************************************/
function get_group_name_from_value($group, $group_value)
{
    global $escaper, $lang;
    // Check the group
    switch ($group)
    {
        default:
            $group_name = $group_value;
            break;
        // Team
        case 6:
            $group_name = get_table_value_by_id("team", $group_value);
            break;
        // Technology
        case 7:
            $group_name = get_table_value_by_id("technology", $group_value);
            break;
        // Risk Scoring Method
        case 10:
            $group_name = get_table_value_by_id("scoring_methods", $group_value);
            break;
        case 11: // Regulation
        case 12: // Project
            $group_name = try_decrypt($group_value);
            break;
    }
    return $group_name?$group_name:$lang['Unassigned'];
}

/**
 * Open risks by approval status (Approved / Pending Approval / Rejected).
 */
function open_risk_approval_status_pie($title = null, $element_id = 'open_risk_approval_status_pie', $teams = false, $owner_id = null): void
{
    global $lang;

    if ($title === null || $title === '') {
        $title = $lang['TotalRisk'] ?? 'Total Risk';
    }

    if (is_array($teams) && empty($teams)) {
        create_chartjs_pie_code($title, $element_id, []);
        return;
    }

    if (!function_exists('risk_approval_columns_ready') || !risk_approval_columns_ready()) {
        create_chartjs_pie_code($title, $element_id, []);
        return;
    }

    require_once realpath(__DIR__ . '/risk_approval.php');

    $owner_id = ($owner_id !== null && (int)$owner_id > 0) ? (int)$owner_id : null;
    $chart = risk_approval_build_status_pie_chart_data($teams, $owner_id, true, $owner_id !== null);
    create_chartjs_pie_code($title, $element_id, $chart);
}

/*******************************
 * FUNCTION: TARGET RISK LEVEL PIE *
 *******************************/
function target_risk_level_pie($title = null, $owner_id = null, $teams = null, $scope_user_id = null) {

    require_once(realpath(__DIR__ . '/ce_risk_scoring.php'));
    $ce_target_col = ce_target_risk_column();

    // Create an element id to use for this chart
    $element_id = "target_risk_level_pie";

    $owner_id = $owner_id !== null ? (int)$owner_id : null;
    $scope_user_id = $scope_user_id !== null ? (int)$scope_user_id : null;
    $owner_filter_sql = ($owner_id !== null && $owner_id > 0) ? my_reporting_risk_scope_sql('r', $owner_id) : '';
    $scope_filter_sql = ($scope_user_id !== null && $scope_user_id > 0) ? my_reporting_risk_scope_sql('r', $scope_user_id) : '';
    if ($scope_filter_sql !== '') {
        $owner_filter_sql = '';
    }

    // If team separation is not enabled
    if (!team_separation_extra()) {

        // Open the database connection
        $db = db_open();

        // Generate teams query condition
        $teams_query = generate_teams_query($teams, "rtt.team_id");
        $lifecycle_sql = reporting_risk_report_filter_sql('r');

        $target_name_case = sql_target_risk_pie_name_case($ce_target_col);

        // Query the database for target risk levels
        $sql = "
            SELECT
                r.id,
                rs.`{$ce_target_col}` AS target_risk_score,
                {$target_name_case} AS name
            FROM
                `risks` r
            LEFT JOIN
                `risk_scoring` rs ON r.id = rs.id
            LEFT JOIN
                `risk_to_team` rtt ON r.id = rtt.risk_id
            WHERE
                r.status != 'Closed'{$scope_filter_sql}{$owner_filter_sql}{$lifecycle_sql} AND {$teams_query}
            GROUP BY
                r.id
            ORDER BY
                name
        ";

        $stmt = $db->prepare($sql);
        $stmt->execute();

        // Store the list in the array
        $array = $stmt->fetchAll();

        // Close the database connection
        db_close($db);

    // Otherwise team separation is enabled
    } else {

        // Open the database connection
        $db = db_open();

        // Generate teams query condition
        $teams_query = generate_teams_query($teams, "rtt.team_id");
        $lifecycle_sql = reporting_risk_report_filter_sql('r');

        $target_name_case = sql_target_risk_pie_name_case($ce_target_col);

        // Query the database for target risk levels with owner filtering
        $sql = "
            SELECT
                r.id,
                rs.`{$ce_target_col}` AS target_risk_score,
                {$target_name_case} AS name
            FROM
                `risks` r
            LEFT JOIN
                `risk_scoring` rs ON r.id = rs.id
            LEFT JOIN
                `risk_to_team` rtt ON r.id = rtt.risk_id
            WHERE
                r.status != 'Closed'{$scope_filter_sql}{$owner_filter_sql}{$lifecycle_sql} AND {$teams_query}
            GROUP BY
                r.id
            ORDER BY
                name
        ";

        $stmt = $db->prepare($sql);
        $stmt->execute();

        // Store the list in the array
        $array = $stmt->fetchAll();

        // Close the database connection
        db_close($db);

        if ($owner_filter_sql === '' && $scope_filter_sql === '') {
            //Include the team separation extra
            require_once(realpath(__DIR__ . '/../extras/separation/index.php'));

            // Strip out risks the user should not have access to
            $array = strip_no_access_risks($array);
        }

    }

    // Set the defaults
    $current_type = "";
    $grouped_array = array();
    $counter = -1;

    foreach ($array as $row) {

        // If the row name is not the current row
        if ($row['name'] != $current_type) {

            // Increment the counter
            $counter = $counter + 1;

            // Add the value to the grouped array
            $grouped_array[$counter]['canonical'] = (string) $row['name'];
            $grouped_array[$counter]['data'] = 1;

            // Set the current type
            $current_type = $row['name'];

        } else {

            if (!isset($grouped_array[$counter]['data'])) {
                $grouped_array[$counter]['data'] = 0;
            }

            // Add the value to the grouped array
            $grouped_array[$counter]['canonical'] = (string) $row['name'];
            $grouped_array[$counter]['data'] = $grouped_array[$counter]['data'] + 1;

        }
    }

    $array = $grouped_array;

    // For each row in the array
    foreach ($array as $index=>$row) {

        $canonical = (string) ($row['canonical'] ?? '');
        $array[$index]['label'] = localize_dashboard_chart_label($canonical);
        $array[$index]['color'] = getRiskColor($canonical);
        $array[$index]['url'] = dynamic_risk_report_chart_drill_url(0, 0, 0, $canonical, 'target_risk_level');
        unset($array[$index]['canonical']);
    }

    // Create the Chart.js pie chart
    create_chartjs_pie_code($title, $element_id, $array);

}

?>