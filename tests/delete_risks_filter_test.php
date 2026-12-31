<?php
/**
 * Read-only validation tests for Delete Risks filtering and deletion gating.
 *
 * Run inside Docker:
 *   docker exec mbrisk-web php /var/www/simplerisk/tests/delete_risks_filter_test.php
 */

require_once realpath(__DIR__ . '/../includes/functions.php');
require_once realpath(__DIR__ . '/../includes/org_scope.php');

$failures = 0;
$checks = 0;

function check_case(string $name, bool $ok, string $detail = ''): void
{
    global $failures, $checks;
    $checks++;
    if ($ok) {
        echo "PASS: {$name}\n";
        return;
    }
    $failures++;
    echo "FAIL: {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
}

function filters_from_get(array $get): array
{
    $selection = org_scope_selection_from_request($get);
    $validation = org_scope_validate_selection(
        $selection['tokens'],
        $selection['block_id'],
        $selection['unresolved']
    );
    if (!empty($selection['incomplete_hierarchy'])) {
        $validation['valid'] = false;
        $validation['team_ids'] = [];
        $validation['errors'][] = 'A Division is required for Center/Department selection.';
    }
    if (!$validation['valid']) {
        $validation['team_ids'] = [];
    }
    $units = $get['org_units'] ?? [];
    if (!is_array($units)) {
        $units = $units === '' ? [] : [$units];
    }

    return [
        'team_id' => [],
        'org_filter_active' => $selection['present'],
        'resolved_team_id' => $validation['valid'] ? $validation['team_ids'] : [],
        'org_validation' => $validation,
        'org_block_id' => $selection['block_id'],
        'org_all_division' => $selection['all_division'],
        'org_unresolved' => $selection['unresolved'],
        'org_units' => array_values(array_filter(array_map('strval', $units), static fn($u) => (bool)preg_match('/^(center|direct):\d+$/', trim($u)))),
        'org_center_ids' => $selection['center_ids'],
        'org_direct_team_ids' => $selection['direct_team_ids'],
        'org_department_ids' => $selection['department_ids'],
        'regulation' => 0,
        'risk_id' => '',
        'page' => 1,
    ];
}

$itAll = filters_from_get(['org_block_id' => '12']);
$itAllIds = get_delete_risk_filtered_ids($itAll);
check_case('IT Division filtered IDs count', count($itAllIds) === 568, 'count=' . count($itAllIds));
check_case('IT Division filtered IDs unique', count($itAllIds) === count(array_unique($itAllIds)));

$itDirect = filters_from_get(['org_block_id' => '12', 'org_direct_block' => 1]);
$itDirectIds = get_delete_risk_filtered_ids($itDirect);
check_case('IT Division direct count', count($itDirectIds) === 22, 'count=' . count($itDirectIds));

$dataAll = filters_from_get(['org_block_id' => '11']);
$dataAllIds = get_delete_risk_filtered_ids($dataAll);
check_case('Data Division filtered IDs count', count($dataAllIds) === 27, 'count=' . count($dataAllIds));

$center2 = filters_from_get(['org_block_id' => '12', 'org_units' => ['center:2']]);
$center2Ids = get_delete_risk_filtered_ids($center2);
check_case('IT Center 2 filtered IDs count', count($center2Ids) === 68, 'count=' . count($center2Ids));

$center2Team41 = filters_from_get([
    'org_block_id' => '12',
    'org_units' => ['center:2'],
    'org_department_ids' => ['41'],
]);
$center2Team41Ids = get_delete_risk_filtered_ids($center2Team41);
check_case('Center 2 narrowed to Team 41 count', count($center2Team41Ids) === 16, 'count=' . count($center2Team41Ids));

$legacy41 = get_delete_risk_filtered_ids([
    'team_id' => [41],
    'org_filter_active' => false,
    'regulation' => 0,
    'risk_id' => '',
]);
check_case('Legacy team_id[]=41 remains functional', count($legacy41) === 16, 'count=' . count($legacy41));

$invalidActive = get_delete_risk_filtered_ids([
    'team_id' => [],
    'org_filter_active' => true,
    'resolved_team_id' => [],
    'regulation' => 0,
    'risk_id' => '',
]);
check_case('Active org filter with no Teams returns zero, not all', count($invalidActive) === 0);

$noFilter = get_delete_risk_filtered_ids([
    'team_id' => [],
    'org_filter_active' => false,
    'regulation' => 0,
    'risk_id' => '',
]);
check_case('No filter preserves all-Risks behavior', count($noFilter) === 598, 'count=' . count($noFilter));

$crossDivision = filters_from_get(['org_block_id' => '12', 'org_units' => ['center:19']]);
check_case('Cross-division Center 19 under BLOCK 12 returns zero', get_delete_risk_filtered_ids($crossDivision) === []);

$crossDivisionDept = filters_from_get([
    'org_block_id' => '12',
    'org_units' => ['center:2'],
    'org_department_ids' => ['65'],
]);
check_case('Cross-division Team 65 under Center 2 returns zero', get_delete_risk_filtered_ids($crossDivisionDept) === []);

$mixedInvalid = filters_from_get([
    'org_block_id' => '12',
    'org_units' => ['center:2', 'bogus'],
]);
check_case('Mixed valid + invalid token fails closed', get_delete_risk_filtered_ids($mixedInvalid) === []);
check_case('Mixed invalid validation has empty Team IDs', $mixedInvalid['org_validation']['team_ids'] === []);

$mixedInvalidLarge = filters_from_get([
    'org_block_id' => '12',
    'org_units' => ['center:3', 'bogus'],
]);
check_case('Mixed invalid Center 3 + bogus fails closed', get_delete_risk_filtered_ids($mixedInvalidLarge) === []);

$incomplete = filters_from_get(['org_units' => ['center:2']]);
check_case('Center-only URL fails closed', get_delete_risk_filtered_ids($incomplete) === []);
check_case('Center-only URL is marked invalid', $incomplete['org_validation']['valid'] === false);

$blockDepartmentOnly = filters_from_get([
    'org_block_id' => '12',
    'org_department_ids' => ['41'],
]);
check_case('BLOCK + Department-only remains valid', count(get_delete_risk_filtered_ids($blockDepartmentOnly)) === 16);

$invalidDirect = filters_from_get([
    'org_block_id' => '12',
    'org_units' => ['direct:53'],
]);
check_case('Cross-division direct unit fails closed', get_delete_risk_filtered_ids($invalidDirect) === []);

$invalidRoot = filters_from_get(['org_block_id' => 'abc', 'org_units' => ['center:2']]);
check_case('Invalid root + valid Center fails closed', get_delete_risk_filtered_ids($invalidRoot) === []);

// Deletion gate simulation: a posted ID outside the active filter must be rejected.
$posted = [$center2Ids[0], $itDirectIds[0]];
$allowedLookup = array_fill_keys($center2Ids, true);
$outside = array_values(array_filter($posted, static fn($id) => !isset($allowedLookup[(int)$id])));
check_case('Cross-filter posted Risk is rejected', !empty($outside));
$postedAllAllowed = [$center2Ids[0]];
$outsideAllAllowed = array_values(array_filter($postedAllAllowed, static fn($id) => !isset($allowedLookup[(int)$id])));
check_case('In-filter posted Risk is accepted', empty($outsideAllAllowed));

// RBAC intersection: find a non-GLOBAL user and verify the selected IT scope
// cannot grant Risks outside that user's existing scope.
$db = db_open();
$restrictedUserId = (int) ($db->query("
    SELECT rs.user_id
    FROM role_scopes rs
    GROUP BY rs.user_id
    HAVING SUM(rs.scope_type = 'GLOBAL') = 0
    ORDER BY rs.user_id ASC
    LIMIT 1
")->fetchColumn() ?: 0);
db_close($db);

if ($restrictedUserId > 0) {
    $previousUid = $_SESSION['uid'] ?? null;
    $_SESSION['uid'] = $restrictedUserId;
    $restrictedItAll = get_delete_risk_filtered_ids($itAll);
    $_SESSION['uid'] = $previousUid;

    check_case('RBAC-restricted IT result is a subset of selected IT scope', empty(array_diff($restrictedItAll, $itAllIds)));
    check_case('RBAC-restricted IT result is not the full 568', count($restrictedItAll) < count($itAllIds), 'authorized=' . count($restrictedItAll));
} else {
    echo "SKIP: no non-GLOBAL user available for RBAC intersection test\n";
}

echo "\n{$checks} checks, {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
