<?php

// Disable error reporting in production
error_reporting(0);
ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);

// Increase memory limit for export
ini_set('memory_limit', '512M');
set_time_limit(300);

require_once(realpath(__DIR__ . '/../includes/functions.php'));

$debug = (isset($_REQUEST['debug']) && (string)$_REQUEST['debug'] === '1');
$debug_error_log = realpath(__DIR__) . '/simplerisk_export_my_risks_xlsx_error.log';

if ($debug) {
    ini_set('display_errors', '1');
    ini_set('display_startup_errors', '1');
    error_reporting(E_ALL);
    ini_set('log_errors', '1');
    ini_set('error_log', $debug_error_log);
}

register_shutdown_function(function () use ($debug, $debug_error_log) {
    $error = error_get_last();
    if ($error) {
        @file_put_contents(
            $debug_error_log,
            "\n" . date('c') . " " . json_encode($error) . "\n",
            FILE_APPEND
        );
        if ($debug) {
            if (!headers_sent()) {
                header('Content-Type: text/plain; charset=UTF-8');
            }
            echo "\n\nFatal/Shutdown error:\n" . json_encode($error, JSON_UNESCAPED_SLASHES) . "\n";
        }
    }
});

try {

if (!isset($_SESSION)) {
    if (defined('USE_DATABASE_FOR_SESSIONS') && USE_DATABASE_FOR_SESSIONS == "true") {
        session_set_save_handler('sess_open', 'sess_close', 'sess_read', 'sess_write', 'sess_destroy', 'sess_gc');
    }

    $parameters = [
        "lifetime" => 0,
        "path" => "/",
        "domain" => "",
        "secure" => isset($_SERVER["HTTPS"]),
        "httponly" => true,
        "samesite" => "Strict",
    ];
    session_set_cookie_params($parameters);

    session_name('SimpleRisk');
    session_start();
}

// Load language using now-initialized session context
// @phan-suppress-next-line SecurityCheck-PathTraversal
require_once(language_file());

require_once(realpath(__DIR__ . '/../includes/reporting.php'));
require_once(realpath(__DIR__ . '/../includes/cloned_functions.php'));

if (function_exists('session_check')) {
    session_check();
}

$export_all_risks = defined('RISK_XLSX_EXPORT_ALL_RISKS') && RISK_XLSX_EXPORT_ALL_RISKS;
$export_by_team = defined('RISK_XLSX_EXPORT_BY_TEAM') && RISK_XLSX_EXPORT_BY_TEAM;

if (!isset($_SESSION["access"]) || ($_SESSION["access"] != "1" && $_SESSION["access"] != "granted")) {
    if (!headers_sent()) {
        header('Content-Type: text/plain; charset=UTF-8', true, 403);
    }
    echo "Forbidden";
    exit;
}

$user_id = isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0;
if ($user_id <= 0) {
    if (!headers_sent()) {
        header('Content-Type: text/plain; charset=UTF-8', true, 403);
    }
    echo "Forbidden";
    exit;
}

$yes_text = (isset($lang['Yes']) && $lang['Yes'] !== '') ? $lang['Yes'] : 'Yes';
$no_text = (isset($lang['No']) && $lang['No'] !== '') ? $lang['No'] : 'No';

$debug_risk_ids = [4, 5, 6, 8];

$lookup_maps = [
    'user' => [],
    'category' => [],
    'source' => [],
    'frameworks' => [],
    'technology' => [],
    'team' => [],
    'location' => [],
    'close_reason' => [],
];

$closure_dates_by_close_id = [];
$closure_dates_by_risk_id = [];

$category_names_by_risk_id = [];

$risk_mapping_by_risk_id = [];

$location_names_by_risk_id = [];
$team_names_by_risk_id = [];
$technology_names_by_risk_id = [];
$affected_assets_by_risk_id = [];

$closed_by_by_risk_id = [];
$close_reason_by_risk_id = [];
$close_out_by_risk_id = [];

// Username-only exports for selected columns
$owner_username_by_risk_id = [];
$mitigation_owner_username_by_risk_id = [];
$additional_stakeholder_usernames_by_risk_id = [];

// All-risks export additions
$current_mitigation_team_by_risk_id = [];
$treatment_status_by_risk_id = [];
$target_mitigation_owner_username_by_risk_id = [];
$target_mitigation_team_by_risk_id = [];
$treatment_due_date_by_risk_id = [];

try {
    $db_lookup = db_open();
    $tables_to_load = [
        'user' => 'user',
        'category' => 'category',
        'source' => 'source',
        'frameworks' => 'frameworks',
        'technology' => 'technology',
        'team' => 'team',
        'close_reason' => 'close_reason',
    ];
    foreach ($tables_to_load as $key => $table) {
        $stmt = $db_lookup->prepare("SELECT value, name FROM `{$table}`");
        $stmt->execute();
        $pairs = $stmt->fetchAll(\PDO::FETCH_KEY_PAIR);
        if (is_array($pairs)) {
            $lookup_maps[$key] = $pairs;
        }
    }

    // Location table varies between installs; try a few candidates
    foreach (['location', 'site_location', 'locations'] as $location_table) {
        try {
            $stmt = $db_lookup->prepare("SELECT value, name FROM `{$location_table}`");
            $stmt->execute();
            $pairs = $stmt->fetchAll(\PDO::FETCH_KEY_PAIR);
            if (is_array($pairs) && count($pairs) > 0) {
                $lookup_maps['location'] = $pairs;
                break;
            }
        } catch (\Throwable $e) {
            // ignore
        }
    }

    // Source table varies between installs; try a few candidates if source map is empty
    if (!is_array($lookup_maps['source']) || count($lookup_maps['source']) === 0) {
        foreach (['source', 'risk_source', 'risk_sources', 'sources'] as $source_table) {
            try {
                $stmt = $db_lookup->prepare("SELECT value, name FROM `{$source_table}`");
                $stmt->execute();
                $pairs = $stmt->fetchAll(\PDO::FETCH_KEY_PAIR);
                if (is_array($pairs) && count($pairs) > 0) {
                    $lookup_maps['source'] = $pairs;
                    break;
                }
            } catch (\Throwable $e) {
                // ignore
            }
        }
    }

    // Category table varies between installs; try a few candidates if category map is empty
    if (!is_array($lookup_maps['category']) || count($lookup_maps['category']) === 0) {
        foreach (['category', 'risk_category', 'risk_categories', 'categories'] as $category_table) {
            try {
                $stmt = $db_lookup->prepare("SELECT value, name FROM `{$category_table}`");
                $stmt->execute();
                $pairs = $stmt->fetchAll(\PDO::FETCH_KEY_PAIR);
                if (is_array($pairs) && count($pairs) > 0) {
                    $lookup_maps['category'] = $pairs;
                    break;
                }
            } catch (\Throwable $e) {
                // ignore
            }
        }
    }
    db_close($db_lookup);
} catch (\Throwable $e) {
    // ignore lookup failures; we'll fall back to raw values
}

// Define the custom column order as requested
$custom_columns = [
    'id' => 'ID',
    'regulation' => 'Nguyên tắc Kiểm soát',
    'subject' => 'Tên Rủi ro',
    'risk_assessment' => 'Mô tả chi tiết về rủi ro',
    'affected_assets' => 'Tài sản bị ảnh hưởng',
    'CLASSIC_impact' => 'Mức độ tác động ban đầu',
    'CLASSIC_likelihood' => 'Khả năng xảy ra ban đầu',
    'calculated_risk' => 'Rủi ro ban đầu',
    'category' => 'Nhóm Rủi ro',
    'risk_mapping' => 'Danh mục Mối nguy',
    'source' => 'Nguồn gốc Rủi ro',
    'location' => 'Nơi/Địa Điểm',
    'team' => 'Team',
    'owner' => 'Chủ sở hữu Rủi ro',
    'additional_stakeholders' => 'Các bên liên quan khác',
    'confidentiality_impact' => 'Tính bảo mật',
    'integrity_impact' => 'Tính toàn vẹn',
    'availability_impact' => 'Tính sẵn sàng',
    'reference_id' => 'Tham chiếu tới ID bên ngoài',
    'control_number' => 'Số kiểm soát',
    'additional_notes' => 'Các ghi chép thêm',
    'current_impact' => 'Mức độ ảnh hưởng hiện tại',
    'current_likelihood' => 'Khả năng xảy ra hiện tại',
    'current_risk' => 'Rủi ro hiện tại',
    'current_solution' => 'Giải pháp hiện tại',
    'planning_strategy' => 'Chiến lược hoạch định',
    'target_impact' => 'Tác Động Mục Tiêu',
    'target_likelihood' => 'Khả Năng Mục Tiêu',
    'residual_risk_new' => 'Rủi ro kỳ vọng',
    'mitigation_owner' => 'Chịu trách nhiệm giảm thiểu',
    'mitigation_team' => 'Nhóm thực hiện',
    'security_requirements' => 'Yêu cầu an ninh',
    'security_recommendations' => 'Khuyến nghị về an ninh'
];

// Include additional mitigation/treatment fields for custom exports.
// (Used by both "My risks" and "All risks" custom report downloads.)
$custom_columns['current_mitigation_team'] = 'Current mitigation team';
$custom_columns['treatment_status'] = 'Treatment status';
$custom_columns['target_mitigation_owner'] = 'Target mitigation owner';
$custom_columns['target_mitigation_team'] = 'Target mitigation team';
$custom_columns['treatment_due_date'] = 'Due date';

$format_export_value = function ($column_name, $value, $row = []) use (
    $lookup_maps,
    $yes_text,
    $no_text,
    $lang,
    &$closure_dates_by_close_id,
    &$closure_dates_by_risk_id,
    &$category_names_by_risk_id,
    &$risk_mapping_by_risk_id,
    &$location_names_by_risk_id,
    &$team_names_by_risk_id,
    &$technology_names_by_risk_id,
    &$affected_assets_by_risk_id,
    &$closed_by_by_risk_id,
    &$close_reason_by_risk_id,
    &$close_out_by_risk_id,
    &$owner_username_by_risk_id,
    &$mitigation_owner_username_by_risk_id,
    &$additional_stakeholder_usernames_by_risk_id,
    &$current_mitigation_team_by_risk_id,
    &$treatment_status_by_risk_id,
    &$target_mitigation_owner_username_by_risk_id,
    &$target_mitigation_team_by_risk_id,
    &$treatment_due_date_by_risk_id
) {
    if (is_array($value)) {
        $value = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
    if (is_bool($value)) {
        $value = $value ? '1' : '0';
    }

    $value = (string)$value;
    $value = html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $value = trim($value);

    // Common ID -> name mappings
    switch ($column_name) {
        case 'id':
            if ($value === '') {
                return $value;
            }
            // Prefer risk_code; fallback to display risk ID via risk_get_display_id()
            if (is_array($row) && isset($row['risk_code']) && $row['risk_code'] !== '') {
                return (string)$row['risk_code'];
            }
            if (is_numeric($value)) {
                return (string)(risk_get_display_id((int) $value));
            }
            return $value;
        case 'days_open':
            if ($value !== '' && is_numeric($value)) {
                return $value;
            }

            $submission_date = '';
            if (is_array($row) && isset($row['submission_date'])) {
                $submission_date = (string)$row['submission_date'];
            }
            $submission_date = trim($submission_date);
            if ($submission_date === '') {
                return $value;
            }

            try {
                $start = new \DateTime($submission_date);
                $end = new \DateTime('now');
                $diff = $start->diff($end);
                return (string)((int)$diff->format('%a'));
            } catch (\Throwable $e) {
                return $value;
            }
        case 'closure_date':
            // Prefer direct value if already present
            if ($value !== '') {
                return $value;
            }
            // Try resolve by close_id or risk id
            if (is_array($row)) {
                if (isset($row['close_id'])) {
                    $cid = (string)$row['close_id'];
                    if ($cid !== '' && isset($closure_dates_by_close_id[$cid])) {
                        return $closure_dates_by_close_id[$cid];
                    }
                }
                if (isset($row['id'])) {
                    $rid = (string)$row['id'];
                    if ($rid !== '' && isset($closure_dates_by_risk_id[$rid])) {
                        return $closure_dates_by_risk_id[$rid];
                    }
                }
            }
            return $value;
        case 'risk_status':
            // In some queries this comes as a.status (Open/Closed). In cloned query it's `status`.
            if ($value === '' && is_array($row) && isset($row['status'])) {
                $value = trim((string)$row['status']);
            }
            if ($value === 'Closed' && isset($lang['ClosedRisks'])) {
                return $lang['ClosedRisks'];
            }
            if ($value !== '' && $value !== 'Closed' && isset($lang['OpenRisks'])) {
                // Anything not Closed is considered Open in UI
                return $lang['OpenRisks'];
            }
            return $value;
        case 'threat_mapping':
            // Prefer threat_mapping if present, otherwise derive from threat_catalog_mapping.
            // Some queries return threat_mapping as already-resolved names, while others return a CSV of numeric IDs.
            if ($value === '' && is_array($row) && isset($row['threat_catalog_mapping'])) {
                $value = (string)$row['threat_catalog_mapping'];
            }
            $value = trim((string)$value);
            if ($value === '') {
                return $value;
            }
            // If it's not a pure numeric CSV, treat it as already-resolved names.
            if (!preg_match('/^\d+(\s*,\s*\d+)*$/', $value)) {
                return $value;
            }
            if (function_exists('get_names_by_multi_values')) {
                // risks.threat_catalog_mapping stores CSV IDs; we want names
                return (string)get_names_by_multi_values('threat_catalog', $value, false, ', ', true);
            }
            return $value;
        case 'affected_assets':
            if (is_array($row) && isset($row['id'])) {
                $rid = (string)$row['id'];
                if ($rid !== '' && isset($affected_assets_by_risk_id[$rid])) {
                    return $affected_assets_by_risk_id[$rid];
                }
            }
            return $value;
        case 'risk_mapping':
            if (is_array($row) && isset($row['id'])) {
                $rid = (string)$row['id'];
                if ($rid !== '' && isset($risk_mapping_by_risk_id[$rid])) {
                    return $risk_mapping_by_risk_id[$rid];
                }
            }
            return $value;
        case 'category':
            if (is_array($row) && isset($row['id'])) {
                $rid = (string)$row['id'];
                if ($rid !== '' && isset($category_names_by_risk_id[$rid])) {
                    return $category_names_by_risk_id[$rid];
                }
            }
            $raw = $value;
            if (is_array($row)) {
                if (($raw === '' || $raw === '0') && isset($row['category_id'])) {
                    $raw = (string)$row['category_id'];
                }
                if (($raw === '' || $raw === '0') && isset($row['category_for_dropdown'])) {
                    $raw = (string)$row['category_for_dropdown'];
                }
                if (($raw === '' || $raw === '0') && isset($row['category'])) {
                    $raw = (string)$row['category'];
                }
            }
            $raw = trim((string)$raw);

            // Handle "name|id" formats
            if (strpos($raw, '|') !== false) {
                $parts = explode('|', $raw);
                $raw = trim((string)end($parts));
            }
            // Handle "name: id" formats
            if (preg_match('/(\d+)\s*$/', $raw, $m)) {
                $raw_id = $m[1];
            } else {
                $raw_id = $raw;
            }

            if ($raw_id === '' || $raw_id === '0') {
                return (isset($lang['Unassigned']) && $lang['Unassigned'] !== '') ? $lang['Unassigned'] : 'Unassigned';
            }

            if (isset($lookup_maps['category'][$raw_id])) {
                return $lookup_maps['category'][$raw_id];
            }

            if (function_exists('get_name_by_value')) {
                // Try lookup by value
                $resolved = trim((string)get_name_by_value('category', $raw_id, '', false));
                if ($resolved !== '') {
                    return $resolved;
                }
                // Fallback: some installs might use id column
                $resolved = trim((string)get_name_by_value('category', $raw_id, '', true));
                if ($resolved !== '') {
                    return $resolved;
                }
            }

            // Fall back to raw (might already be a name)
            return $raw;
        case 'owner':
            if (is_array($row) && isset($row['id'])) {
                $rid = (string)$row['id'];
                if ($rid !== '' && isset($owner_username_by_risk_id[$rid]) && $owner_username_by_risk_id[$rid] !== '') {
                    return $owner_username_by_risk_id[$rid];
                }
            }
            return $value;
        case 'mitigation_owner':
            if (is_array($row) && isset($row['id'])) {
                $rid = (string)$row['id'];
                if ($rid !== '' && isset($mitigation_owner_username_by_risk_id[$rid]) && $mitigation_owner_username_by_risk_id[$rid] !== '') {
                    return $mitigation_owner_username_by_risk_id[$rid];
                }
            }
            return $value;
        case 'additional_stakeholders':
            if (is_array($row) && isset($row['id'])) {
                $rid = (string)$row['id'];
                if ($rid !== '' && isset($additional_stakeholder_usernames_by_risk_id[$rid])) {
                    return $additional_stakeholder_usernames_by_risk_id[$rid];
                }
            }
            return $value;
        case 'current_mitigation_team':
            if (is_array($row) && isset($row['id'])) {
                $rid = (string)$row['id'];
                if ($rid !== '' && isset($current_mitigation_team_by_risk_id[$rid])) {
                    return $current_mitigation_team_by_risk_id[$rid];
                }
            }
            return $value;
        case 'treatment_status':
            if (is_array($row) && isset($row['id'])) {
                $rid = (string)$row['id'];
                if ($rid !== '' && isset($treatment_status_by_risk_id[$rid])) {
                    return $treatment_status_by_risk_id[$rid];
                }
            }
            return $value;
        case 'target_mitigation_owner':
            if (is_array($row) && isset($row['id'])) {
                $rid = (string)$row['id'];
                if ($rid !== '' && isset($target_mitigation_owner_username_by_risk_id[$rid]) && $target_mitigation_owner_username_by_risk_id[$rid] !== '') {
                    return $target_mitigation_owner_username_by_risk_id[$rid];
                }
            }
            return $value;
        case 'target_mitigation_team':
            if (is_array($row) && isset($row['id'])) {
                $rid = (string)$row['id'];
                if ($rid !== '' && isset($target_mitigation_team_by_risk_id[$rid])) {
                    return $target_mitigation_team_by_risk_id[$rid];
                }
            }
            return $value;
        case 'treatment_due_date':
            if (is_array($row) && isset($row['id'])) {
                $rid = (string)$row['id'];
                if ($rid !== '' && isset($treatment_due_date_by_risk_id[$rid])) {
                    return $treatment_due_date_by_risk_id[$rid];
                }
            }
            return $value;
        case 'submitted_by':
        case 'closed_by':
            if (is_array($row) && isset($row['id'])) {
                $rid = (string)$row['id'];
                if ($rid !== '' && isset($closed_by_by_risk_id[$rid])) {
                    return $closed_by_by_risk_id[$rid];
                }
            }
            return (isset($lookup_maps['user'][$value]) ? $lookup_maps['user'][$value] : $value);
        case 'source':
            return (isset($lookup_maps['source'][$value]) ? $lookup_maps['source'][$value] : $value);
        case 'regulation':
            return (isset($lookup_maps['frameworks'][$value]) ? $lookup_maps['frameworks'][$value] : $value);
        case 'technology':
            if (is_array($row) && isset($row['id'])) {
                $rid = (string)$row['id'];
                if ($rid !== '' && isset($technology_names_by_risk_id[$rid])) {
                    return $technology_names_by_risk_id[$rid];
                }
            }
            return (isset($lookup_maps['technology'][$value]) ? $lookup_maps['technology'][$value] : $value);
        case 'team':
            if (is_array($row) && isset($row['id'])) {
                $rid = (string)$row['id'];
                if ($rid !== '' && isset($team_names_by_risk_id[$rid])) {
                    return $team_names_by_risk_id[$rid];
                }
            }
            return (isset($lookup_maps['team'][$value]) ? $lookup_maps['team'][$value] : $value);
        case 'location':
            if (is_array($row) && isset($row['id'])) {
                $rid = (string)$row['id'];
                if ($rid !== '' && isset($location_names_by_risk_id[$rid])) {
                    return $location_names_by_risk_id[$rid];
                }
            }
            return (isset($lookup_maps['location'][$value]) ? $lookup_maps['location'][$value] : $value);
        case 'close_reason':
            if (is_array($row) && isset($row['id'])) {
                $rid = (string)$row['id'];
                if ($rid !== '' && isset($close_reason_by_risk_id[$rid])) {
                    return $close_reason_by_risk_id[$rid];
                }
            }
            return (isset($lookup_maps['close_reason'][$value]) ? $lookup_maps['close_reason'][$value] : $value);
        case 'mitigation_planned':
        case 'management_review':
            if ($value === '') {
                return $no_text;
            }
            if (is_numeric($value)) {
                return ((int)$value > 0) ? $yes_text : $no_text;
            }
            return $value;
        case 'risk_code':
            // Return risk_code as-is if available
            return $value;
        case 'CLASSIC_likelihood':
        case 'current_likelihood':
        case 'target_likelihood':
            // Map numeric likelihood value (1-5) to its level name.
            if ($value === '' || !is_numeric($value)) {
                return $value;
            }
            $likelihood_name = function_exists('get_name_by_value') ? get_name_by_value('likelihood', (int) $value, '') : '';
            return ($likelihood_name !== '') ? $likelihood_name : $value;
        case 'CLASSIC_impact':
        case 'current_impact':
        case 'target_impact':
            // Map numeric impact value (1-5) to its level name.
            if ($value === '' || !is_numeric($value)) {
                return $value;
            }
            $impact_name = function_exists('get_name_by_value') ? get_name_by_value('impact', (int) $value, '') : '';
            return ($impact_name !== '') ? $impact_name : $value;
        case 'calculated_risk':
        case 'current_risk':
        case 'residual_risk_new':
            // Map numeric risk score to its risk level name.
            if ($value === '' || !is_numeric($value)) {
                return $value;
            }
            if (function_exists('get_risk_level_name_from_levels') && function_exists('get_risk_levels')) {
                $impact = null;
                $likelihood = null;
                if (is_array($row)) {
                    // Provide the matching likelihood/impact so non-score risk level
                    // methods (matrix / likelihood) can resolve correctly.
                    if ($column_name === 'calculated_risk') {
                        $likelihood = $row['CLASSIC_likelihood'] ?? null;
                        $impact = $row['CLASSIC_impact'] ?? null;
                    } elseif ($column_name === 'current_risk') {
                        $likelihood = $row['current_likelihood'] ?? null;
                        $impact = $row['current_impact'] ?? null;
                    } elseif ($column_name === 'residual_risk_new') {
                        $likelihood = $row['target_likelihood'] ?? $row['current_likelihood'] ?? null;
                        $impact = $row['target_impact'] ?? $row['current_impact'] ?? null;
                    }
                    if (is_numeric($likelihood) && is_numeric($impact)) {
                        $impact = (int) $impact;
                        $likelihood = (int) $likelihood;
                    } else {
                        $impact = null;
                        $likelihood = null;
                    }
                }
                $risk_level_name = get_risk_level_name_from_levels((float) $value, get_risk_levels(), $impact, $likelihood);
                return ($risk_level_name !== '') ? $risk_level_name : $value;
            }
            return $value;
        default:
            return $value;
    }
};

$status = isset($_POST['status']) ? (int)$_POST['status'] : 0;
$sort = isset($_POST['sort']) ? (int)$_POST['sort'] : 0;
$group = isset($_POST['group']) ? (int)$_POST['group'] : 0;

// Use custom columns order instead of POST columns
$selected_columns = array_keys($custom_columns);

$column_filters_raw = $_POST['columnFilters'] ?? [];
if (is_string($column_filters_raw)) {
    $decoded = json_decode($column_filters_raw, true);
    if (is_array($decoded)) {
        $column_filters_raw = $decoded;
    }
}
if (!is_array($column_filters_raw)) {
    $column_filters_raw = [];
}

// Normalize to an associative {name: value} map (value is a string; multi-select
// arrays are comma-joined). Accepts both the DataTable form {name: value} and the
// legacy [[name, value], ...] form so the export respects the on-screen filters.
$column_filters = [];
foreach ($column_filters_raw as $key => $item) {
    if (is_int($key) && is_array($item) && count($item) >= 2) {
        // Legacy array-of-pairs form.
        $name = $item[0] ?? '';
        $value = $item[1] ?? '';
    } else {
        $name = $key;
        $value = $item;
    }

    if (!is_string($name) && !is_int($name)) {
        continue;
    }
    $name = trim((string)$name);
    if ($name === '' || !preg_match('/^[a-zA-Z0-9_]+$/', $name)) {
        continue;
    }

    if (is_array($value)) {
        $value = implode(',', array_map('strval', $value));
    }
    if (!is_string($value) && !is_numeric($value)) {
        continue;
    }
    $value = trim((string)$value);
    if ($value === '') {
        continue;
    }

    $column_filters[$name] = $value;
}

// Team / owner filters for the "open risks by team" reports.
$teams_raw = $_POST['teams'] ?? null;
if (is_string($teams_raw)) {
    $teams_raw = array_filter(array_map('trim', explode(',', $teams_raw)));
} elseif (!is_array($teams_raw)) {
    $teams_raw = [];
}
$teams = array_values(array_filter(array_map('intval', (array) $teams_raw)));

$owners_raw = $_POST['owners'] ?? null;
if (is_string($owners_raw)) {
    $owners_raw = array_filter(array_map('trim', explode(',', $owners_raw)));
} elseif (!is_array($owners_raw)) {
    $owners_raw = [];
}
$owners = array_values(array_filter(array_map('intval', (array) $owners_raw)));

$regulations_raw = $_POST['regulations'] ?? null;
if (is_string($regulations_raw)) {
    $regulations_raw = array_filter(array_map('trim', explode(',', $regulations_raw)));
} elseif (!is_array($regulations_raw)) {
    $regulations_raw = [];
}
$regulations = array_values(array_filter(array_map('intval', (array) $regulations_raw)));

// Optional Team / Owner / Control Regulation filters from dynamic_risk_report.php.
$optional_filters = isset($_POST['optional_filters']) && $_POST['optional_filters'];

$rowCount = 0;
$risks = [];
$chunk_size = 1000;
$start = 0;
do {
    $tmp_row_count = 0;
    if ($export_by_team) {
        $chunk = get_risks_by_team_with_filters_cloned($status, $sort, $group, $column_filters, $tmp_row_count, $start, $chunk_size, "", null, "desc", $teams, $owners, $regulations);
    } elseif ($export_all_risks) {
        $chunk = get_all_risks_with_filters_cloned($status, $sort, $group, $column_filters, $tmp_row_count, $start, $chunk_size, "", null, "desc", $teams, $owners, $regulations, $optional_filters);
    } else {
        $chunk = get_my_risks_with_filters_cloned($status, $sort, $group, $column_filters, $tmp_row_count, $start, $chunk_size, "", null, "desc", $teams, $owners, $regulations, $optional_filters);
    }

    // Keep the authoritative total rowCount from the first successful call
    if ($rowCount === 0 && $tmp_row_count > 0) {
        $rowCount = $tmp_row_count;
    }

    if (!is_array($chunk) || count($chunk) === 0) {
        break;
    }

    $risks = array_merge($risks, $chunk);
    $start += $chunk_size;

    // Safety break in case rowCount isn't available for some reason
    if ($rowCount > 0 && count($risks) >= $rowCount) {
        break;
    }
} while (true);

$need_owner_username = in_array('owner', $selected_columns, true);
$need_mitigation_owner_username = in_array('mitigation_owner', $selected_columns, true);
$need_additional_stakeholder_usernames = in_array('additional_stakeholders', $selected_columns, true);

if ($need_owner_username || $need_mitigation_owner_username || $need_additional_stakeholder_usernames) {
    try {
        $risk_ids = [];
        foreach ($risks as $r) {
            if (!is_array($r)) {
                continue;
            }
            if (isset($r['id']) && is_numeric($r['id'])) {
                $risk_ids[] = (int)$r['id'];
            }
        }
        $risk_ids = array_values(array_unique($risk_ids));

        if (count($risk_ids)) {
            $db_users = db_open();

            $placeholders = [];
            $params = [];
            foreach ($risk_ids as $i => $rid) {
                $ph = ':ru' . $i;
                $placeholders[] = $ph;
                $params[$ph] = $rid;
            }
            $in_sql = implode(',', $placeholders);

            if ($need_owner_username) {
                $stmt = $db_users->prepare('SELECT r.id AS risk_id, u.username AS username FROM risks r LEFT JOIN user u ON r.owner = u.value WHERE r.id IN (' . $in_sql . ')');
                foreach ($params as $ph => $v) {
                    $stmt->bindValue($ph, $v, \PDO::PARAM_INT);
                }
                $stmt->execute();
                foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                    $rid = isset($row['risk_id']) ? (string)$row['risk_id'] : '';
                    if ($rid !== '') {
                        $owner_username_by_risk_id[$rid] = (string)($row['username'] ?? '');
                    }
                }
            }

            if ($need_mitigation_owner_username) {
                // Source query uses mitigations.mitigation_owner; match that for export.
                $stmt = $db_users->prepare('SELECT m.risk_id AS risk_id, u.username AS username FROM mitigations m LEFT JOIN user u ON m.mitigation_owner = u.value WHERE m.risk_id IN (' . $in_sql . ')');
                foreach ($params as $ph => $v) {
                    $stmt->bindValue($ph, $v, \PDO::PARAM_INT);
                }
                $stmt->execute();
                foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                    $rid = isset($row['risk_id']) ? (string)$row['risk_id'] : '';
                    if ($rid !== '') {
                        $mitigation_owner_username_by_risk_id[$rid] = (string)($row['username'] ?? '');
                    }
                }
            }

            if ($need_additional_stakeholder_usernames) {
                $stmt = $db_users->prepare('SELECT rtas.risk_id AS risk_id, GROUP_CONCAT(DISTINCT u.username ORDER BY u.username SEPARATOR ", ") AS usernames FROM risk_to_additional_stakeholder rtas JOIN user u ON rtas.user_id = u.value WHERE rtas.risk_id IN (' . $in_sql . ') GROUP BY rtas.risk_id');
                foreach ($params as $ph => $v) {
                    $stmt->bindValue($ph, $v, \PDO::PARAM_INT);
                }
                $stmt->execute();
                foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                    $rid = isset($row['risk_id']) ? (string)$row['risk_id'] : '';
                    if ($rid !== '') {
                        $additional_stakeholder_usernames_by_risk_id[$rid] = (string)($row['usernames'] ?? '');
                    }
                }
            }

            db_close($db_users);
        }
    } catch (\Throwable $e) {
        // ignore
    }
}

$need_current_mitigation_team = in_array('current_mitigation_team', $selected_columns, true);
$need_treatment_status = in_array('treatment_status', $selected_columns, true);
$need_target_mitigation_owner = in_array('target_mitigation_owner', $selected_columns, true);
$need_target_mitigation_team = in_array('target_mitigation_team', $selected_columns, true);
$need_treatment_due_date = in_array('treatment_due_date', $selected_columns, true);

if ($need_current_mitigation_team || $need_treatment_status || $need_target_mitigation_owner || $need_target_mitigation_team || $need_treatment_due_date) {
    try {
        $risk_ids = [];
        foreach ($risks as $r) {
            if (!is_array($r)) {
                continue;
            }
            if (isset($r['id']) && is_numeric($r['id'])) {
                $risk_ids[] = (int)$r['id'];
            }
        }
        $risk_ids = array_values(array_unique($risk_ids));
        if (count($risk_ids)) {
            $db_m = db_open();

            $placeholders = [];
            $params = [];
            foreach ($risk_ids as $i => $rid) {
                $ph = ':rm' . $i;
                $placeholders[] = $ph;
                $params[$ph] = $rid;
            }
            $in_sql = implode(',', $placeholders);

            // Pull target owner username + treatment status/due date from latest mitigation row per risk.
            if ($need_treatment_status || $need_target_mitigation_owner || $need_treatment_due_date) {
                $stmt = $db_m->prepare(
                    'SELECT m.risk_id AS risk_id,
                            u.username AS target_owner_username,
                            m.treatment_status AS treatment_status,
                            m.treatment_due_date AS treatment_due_date
                     FROM mitigations m
                     JOIN (SELECT risk_id, MAX(id) AS max_id FROM mitigations GROUP BY risk_id) mm
                       ON m.risk_id = mm.risk_id AND m.id = mm.max_id
                     LEFT JOIN user u
                       ON u.value = COALESCE(NULLIF(m.target_mitigation_owner, 0), m.treatment_owner)
                     WHERE m.risk_id IN (' . $in_sql . ')'
                );
                foreach ($params as $ph => $v) {
                    $stmt->bindValue($ph, $v, \PDO::PARAM_INT);
                }
                $stmt->execute();
                foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                    $rid = isset($row['risk_id']) ? (string)$row['risk_id'] : '';
                    if ($rid === '') {
                        continue;
                    }
                    if ($need_target_mitigation_owner) {
                        $target_mitigation_owner_username_by_risk_id[$rid] = (string)($row['target_owner_username'] ?? '');
                    }
                    if ($need_treatment_status) {
                        $treatment_status_by_risk_id[$rid] = (string)($row['treatment_status'] ?? '');
                    }
                    if ($need_treatment_due_date) {
                        $treatment_due_date_by_risk_id[$rid] = (string)($row['treatment_due_date'] ?? '');
                    }
                }
            }

            // Current mitigation team: prefer mitigation_to_team lifecycle 'current'
            if ($need_current_mitigation_team) {
                $stmt = $db_m->prepare(
                    'SELECT m.risk_id AS risk_id,
                            GROUP_CONCAT(DISTINCT t.name ORDER BY t.name SEPARATOR ", ") AS team_names
                     FROM mitigations m
                     LEFT JOIN mitigation_to_team mtt
                       ON mtt.mitigation_id = m.id AND mtt.lifecycle_stage = "current"
                     LEFT JOIN team t
                       ON t.value = mtt.team_id
                     WHERE m.risk_id IN (' . $in_sql . ')
                     GROUP BY m.risk_id'
                );
                foreach ($params as $ph => $v) {
                    $stmt->bindValue($ph, $v, \PDO::PARAM_INT);
                }
                $stmt->execute();
                foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                    $rid = isset($row['risk_id']) ? (string)$row['risk_id'] : '';
                    if ($rid !== '') {
                        $current_mitigation_team_by_risk_id[$rid] = (string)($row['team_names'] ?? '');
                    }
                }
            }

            // Target mitigation team: prefer mitigation_to_team lifecycle 'target'
            if ($need_target_mitigation_team) {
                $stmt = $db_m->prepare(
                    'SELECT m.risk_id AS risk_id,
                            GROUP_CONCAT(DISTINCT t.name ORDER BY t.name SEPARATOR ", ") AS team_names
                     FROM mitigations m
                     LEFT JOIN mitigation_to_team mtt
                       ON mtt.mitigation_id = m.id AND mtt.lifecycle_stage = "target"
                     LEFT JOIN team t
                       ON t.value = mtt.team_id
                     WHERE m.risk_id IN (' . $in_sql . ')
                     GROUP BY m.risk_id'
                );
                foreach ($params as $ph => $v) {
                    $stmt->bindValue($ph, $v, \PDO::PARAM_INT);
                }
                $stmt->execute();
                foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                    $rid = isset($row['risk_id']) ? (string)$row['risk_id'] : '';
                    if ($rid !== '') {
                        $target_mitigation_team_by_risk_id[$rid] = (string)($row['team_names'] ?? '');
                    }
                }
            }

            db_close($db_m);
        }
    } catch (\Throwable $e) {
        // ignore
    }
}

$need_risk_mapping = in_array('risk_mapping', $selected_columns, true);
$need_location = in_array('location', $selected_columns, true);
$need_team = in_array('team', $selected_columns, true);
$need_technology = in_array('technology', $selected_columns, true);
$need_affected_assets = in_array('affected_assets', $selected_columns, true);
$need_close_fields = in_array('closed_by', $selected_columns, true) || in_array('close_reason', $selected_columns, true) || in_array('close_out', $selected_columns, true);

if ($need_risk_mapping || $need_location || $need_team || $need_technology || $need_affected_assets || $need_close_fields) {
    try {
        $risk_ids = [];
        foreach ($risks as $r) {
            if (!is_array($r)) {
                continue;
            }
            if (isset($r['id']) && is_numeric($r['id'])) {
                $risk_ids[] = (int)$r['id'];
            }
        }
        $risk_ids = array_values(array_unique($risk_ids));

        if (count($risk_ids)) {
            $db_preload = db_open();

            $placeholders = [];
            $params = [];
            foreach ($risk_ids as $i => $rid) {
                $ph = ':r' . $i;
                $placeholders[] = $ph;
                $params[$ph] = $rid;
            }
            $in_sql = implode(',', $placeholders);

            if ($need_risk_mapping) {
                $stmt = $db_preload->prepare('SELECT r.id AS risk_id, GROUP_CONCAT(DISTINCT rc.name ORDER BY rc.name SEPARATOR ", ") AS names FROM risks r LEFT JOIN risk_catalog rc ON FIND_IN_SET(rc.id, r.risk_catalog_mapping) WHERE r.id IN (' . $in_sql . ') GROUP BY r.id');
                foreach ($params as $ph => $v) {
                    $stmt->bindValue($ph, $v, \PDO::PARAM_INT);
                }
                $stmt->execute();
                foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                    $rid = isset($row['risk_id']) ? (string)$row['risk_id'] : '';
                    if ($rid !== '') {
                        $risk_mapping_by_risk_id[$rid] = (string)($row['names'] ?? '');
                    }
                }
            }

            if ($need_location) {
                $stmt = $db_preload->prepare('SELECT rtl.risk_id, GROUP_CONCAT(DISTINCT l.name ORDER BY l.name SEPARATOR ", ") AS names FROM risk_to_location rtl JOIN location l ON rtl.location_id = l.value WHERE rtl.risk_id IN (' . $in_sql . ') GROUP BY rtl.risk_id');
                foreach ($params as $ph => $v) {
                    $stmt->bindValue($ph, $v, \PDO::PARAM_INT);
                }
                $stmt->execute();
                foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                    $rid = isset($row['risk_id']) ? (string)$row['risk_id'] : '';
                    if ($rid !== '') {
                        $location_names_by_risk_id[$rid] = (string)($row['names'] ?? '');
                    }
                }
            }

            if ($need_team) {
                $stmt = $db_preload->prepare('SELECT r.id AS risk_id, t.name AS names FROM risks r JOIN team t ON r.team_id = t.value WHERE r.id IN (' . $in_sql . ')');
                foreach ($params as $ph => $v) {
                    $stmt->bindValue($ph, $v, \PDO::PARAM_INT);
                }
                $stmt->execute();
                foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                    $rid = isset($row['risk_id']) ? (string)$row['risk_id'] : '';
                    if ($rid !== '') {
                        $team_names_by_risk_id[$rid] = (string)($row['names'] ?? '');
                    }
                }
            }

            if ($need_technology) {
                $stmt = $db_preload->prepare('SELECT rttg.risk_id, GROUP_CONCAT(DISTINCT tech.name ORDER BY tech.name SEPARATOR ", ") AS names FROM risk_to_technology rttg JOIN technology tech ON rttg.technology_id = tech.value WHERE rttg.risk_id IN (' . $in_sql . ') GROUP BY rttg.risk_id');
                foreach ($params as $ph => $v) {
                    $stmt->bindValue($ph, $v, \PDO::PARAM_INT);
                }
                $stmt->execute();
                foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                    $rid = isset($row['risk_id']) ? (string)$row['risk_id'] : '';
                    if ($rid !== '') {
                        $technology_names_by_risk_id[$rid] = (string)($row['names'] ?? '');
                    }
                }
            }

            if ($need_affected_assets) {
                $stmt = $db_preload->prepare('SELECT rta.risk_id, GROUP_CONCAT(DISTINCT a.name ORDER BY a.name SEPARATOR ", ") AS names FROM risks_to_assets rta JOIN assets a ON rta.asset_id = a.id WHERE rta.risk_id IN (' . $in_sql . ') GROUP BY rta.risk_id');
                foreach ($params as $ph => $v) {
                    $stmt->bindValue($ph, $v, \PDO::PARAM_INT);
                }
                $stmt->execute();
                foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                    $rid = isset($row['risk_id']) ? (string)$row['risk_id'] : '';
                    if ($rid !== '') {
                        $affected_assets_by_risk_id[$rid] = (string)($row['names'] ?? '');
                    }
                }
            }

            if ($need_close_fields) {
                $stmt = $db_preload->prepare('SELECT c.risk_id, u.name AS closed_by, cr.name AS close_reason, c.note AS close_out FROM closures c LEFT JOIN user u ON c.user_id = u.value LEFT JOIN close_reason cr ON c.close_reason = cr.value WHERE c.risk_id IN (' . $in_sql . ') ORDER BY c.closure_date DESC');
                foreach ($params as $ph => $v) {
                    $stmt->bindValue($ph, $v, \PDO::PARAM_INT);
                }
                $stmt->execute();
                foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                    $rid = isset($row['risk_id']) ? (string)$row['risk_id'] : '';
                    if ($rid === '') {
                        continue;
                    }
                    if (!isset($closed_by_by_risk_id[$rid])) {
                        $closed_by_by_risk_id[$rid] = (string)($row['closed_by'] ?? '');
                    }
                    if (!isset($close_reason_by_risk_id[$rid])) {
                        $close_reason_by_risk_id[$rid] = (string)($row['close_reason'] ?? '');
                    }
                    if (!isset($close_out_by_risk_id[$rid])) {
                        $note = (string)($row['close_out'] ?? '');
                        if (function_exists('try_decrypt')) {
                            $note = try_decrypt($note);
                        }
                        $note = html_entity_decode(strip_tags($note), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                        $close_out_by_risk_id[$rid] = trim($note);
                    }
                }
            }

            db_close($db_preload);
        }
    } catch (\Throwable $e) {
        // ignore
    }
}

// Preload category names by risk id if needed
if (in_array('category', $selected_columns, true)) {
    try {
        $risk_ids = [];
        foreach ($risks as $r) {
            if (!is_array($r)) {
                continue;
            }
            if (isset($r['id']) && is_numeric($r['id'])) {
                $risk_ids[] = (int)$r['id'];
            }
        }
        $risk_ids = array_values(array_unique($risk_ids));

        if (count($risk_ids)) {
            $db_cat = db_open();
            $placeholders = [];
            $params = [];
            foreach ($risk_ids as $i => $rid) {
                $ph = ':r' . $i;
                $placeholders[] = $ph;
                $params[$ph] = $rid;
            }

            $stmt = $db_cat->prepare('SELECT id, category FROM risks WHERE id IN (' . implode(',', $placeholders) . ')');
            foreach ($params as $ph => $v) {
                $stmt->bindValue($ph, $v, \PDO::PARAM_INT);
            }
            $stmt->execute();
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $rid = isset($row['id']) ? (string)$row['id'] : '';
                $cat = isset($row['category']) ? (string)$row['category'] : '';
                $cat = trim($cat);
                if ($rid === '') {
                    continue;
                }
                if ($cat === '' || $cat === '0') {
                    $category_names_by_risk_id[$rid] = (isset($lang['Unassigned']) && $lang['Unassigned'] !== '') ? $lang['Unassigned'] : 'Unassigned';
                    continue;
                }

                // Normalize category identifier (handle "name|id" and "name: id" formats)
                $cat_id = $cat;
                if (strpos($cat_id, '|') !== false) {
                    $parts = explode('|', $cat_id);
                    $cat_id = trim((string)end($parts));
                }
                if (preg_match('/(\d+)\s*$/', $cat_id, $m)) {
                    $cat_id = $m[1];
                }
                $cat_id = trim((string)$cat_id);
                if ($cat_id === '' || $cat_id === '0') {
                    $category_names_by_risk_id[$rid] = (isset($lang['Unassigned']) && $lang['Unassigned'] !== '') ? $lang['Unassigned'] : 'Unassigned';
                    continue;
                }

                // Prefer preloaded lookup map (value => name)
                if (isset($lookup_maps['category'][$cat_id]) && $lookup_maps['category'][$cat_id] !== '') {
                    $category_names_by_risk_id[$rid] = $lookup_maps['category'][$cat_id];
                    continue;
                }

                // Resolve directly from DB using possible category table names
                $name = '';
                foreach (['category', 'risk_category', 'risk_categories', 'categories'] as $category_table) {
                    try {
                        // Try by value
                        $stmt2 = $db_cat->prepare("SELECT name FROM `{$category_table}` WHERE value = :val LIMIT 1");
                        $stmt2->bindValue(':val', $cat_id, \PDO::PARAM_STR);
                        $stmt2->execute();
                        $name = (string)($stmt2->fetchColumn() ?: '');
                        $name = trim($name);
                        if ($name !== '') {
                            break;
                        }

                        // Try by id
                        $stmt3 = $db_cat->prepare("SELECT name FROM `{$category_table}` WHERE id = :val LIMIT 1");
                        $stmt3->bindValue(':val', $cat_id, \PDO::PARAM_STR);
                        $stmt3->execute();
                        $name = (string)($stmt3->fetchColumn() ?: '');
                        $name = trim($name);
                        if ($name !== '') {
                            break;
                        }
                    } catch (\Throwable $e) {
                        // ignore
                    }
                }

                $category_names_by_risk_id[$rid] = ($name !== '') ? $name : $cat;
            }

            db_close($db_cat);
        }
    } catch (\Throwable $e) {
        // ignore
    }
}

if ($debug) {
    foreach ($debug_risk_ids as $rid) {
        $key = (string)$rid;
        if (isset($category_names_by_risk_id[$key])) {
            error_log('XLSX export debug: risk_id=' . $key . ' category_resolved=' . $category_names_by_risk_id[$key]);
        }
    }
}

// Preload closure dates if needed by selected columns
if (in_array('closure_date', $selected_columns, true)) {
    try {
        $risk_ids = [];
        $close_ids = [];
        foreach ($risks as $r) {
            if (!is_array($r)) {
                continue;
            }
            if (isset($r['id']) && is_numeric($r['id'])) {
                $risk_ids[] = (int)$r['id'];
            }
            if (isset($r['close_id']) && is_numeric($r['close_id'])) {
                $close_ids[] = (int)$r['close_id'];
            }
        }
        $risk_ids = array_values(array_unique($risk_ids));
        $close_ids = array_values(array_unique($close_ids));

        if (count($risk_ids) || count($close_ids)) {
            $db_closure = db_open();

            $where_parts = [];
            $params = [];
            if (count($close_ids)) {
                $placeholders = [];
                foreach ($close_ids as $i => $cid) {
                    $ph = ':c' . $i;
                    $placeholders[] = $ph;
                    $params[$ph] = $cid;
                }
                $where_parts[] = 'id IN (' . implode(',', $placeholders) . ')';
            }

            if (count($risk_ids)) {
                $placeholders = [];
                foreach ($risk_ids as $i => $rid) {
                    $ph = ':r' . $i;
                    $placeholders[] = $ph;
                    $params[$ph] = $rid;
                }
                $where_parts[] = 'risk_id IN (' . implode(',', $placeholders) . ')';
            }

            $sql = 'SELECT id, risk_id, closure_date FROM closures WHERE ' . implode(' OR ', $where_parts) . ' ORDER BY closure_date DESC';
            $stmt = $db_closure->prepare($sql);
            foreach ($params as $ph => $v) {
                $stmt->bindValue($ph, $v, \PDO::PARAM_INT);
            }
            $stmt->execute();
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $cid = isset($row['id']) ? (string)$row['id'] : '';
                $rid = isset($row['risk_id']) ? (string)$row['risk_id'] : '';
                $date = isset($row['closure_date']) ? (string)$row['closure_date'] : '';
                if ($cid !== '' && $date !== '' && !isset($closure_dates_by_close_id[$cid])) {
                    $closure_dates_by_close_id[$cid] = $date;
                }
                if ($rid !== '' && $date !== '' && !isset($closure_dates_by_risk_id[$rid])) {
                    $closure_dates_by_risk_id[$rid] = $date;
                }
            }

            db_close($db_closure);
        }
    } catch (\Throwable $e) {
        // ignore
    }
}

$spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
$sheet = $spreadsheet->getActiveSheet();
$sheet->setTitle($export_by_team ? 'Open Risks by Team' : ($export_all_risks ? 'All Risks' : 'My Risks'));

// Header row - use custom column names and order
$colIndex = 1;
foreach ($selected_columns as $colName) {
    $headerLabel = $custom_columns[$colName] ?? $colName;
    if (function_exists('get_label_by_risk_field_name')) {
        // Use custom label instead of get_label_by_risk_field_name
        // $headerLabel = get_label_by_risk_field_name($colName);
    }
    $headerLabel = trim((string)$headerLabel);
    $headerLabel = strip_tags($headerLabel);
    $headerLabel = html_entity_decode($headerLabel, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    if ($headerLabel === '') {
        $headerLabel = $colName;
    }
    $cell = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIndex) . '1';
    $sheet->setCellValue($cell, $headerLabel);
    $colIndex++;
}

// Data rows
$rowIndex = 2;
foreach ($risks as $risk) {
    if (!is_array($risk)) {
        continue;
    }
    $colIndex = 1;
    foreach ($selected_columns as $colName) {
        $value = $risk[$colName] ?? '';
        $value = $format_export_value($colName, $value, $risk);
        $cell = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIndex) . (string)$rowIndex;
        $sheet->setCellValue($cell, (string)$value);
        $colIndex++;
    }
    $rowIndex++;
}

$filename = ($export_by_team ? 'open_risks_by_team_' : ($export_all_risks ? 'all_risks_' : 'my_risks_')) . date('Y-m-d_His') . '.xlsx';

if (!headers_sent()) {
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: max-age=0');
    header('Pragma: public');
}

$writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
$writer->save('php://output');
exit;

} catch (\Throwable $e) {
    @file_put_contents(
        $debug_error_log,
        "\n" . date('c') . " Exception: " . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n",
        FILE_APPEND
    );

    if (!headers_sent()) {
        header('Content-Type: text/plain; charset=UTF-8', true, 500);
    }

    if ($debug) {
        echo "XLSX export failed:\n" . $e->getMessage() . "\n\n" . $e->getTraceAsString();
    } else {
        echo "XLSX export failed. Please retry with ?debug=1 and check the log: " . basename($debug_error_log);
    }
    exit;
}
