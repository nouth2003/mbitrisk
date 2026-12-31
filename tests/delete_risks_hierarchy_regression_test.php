<?php
/**
 * Phase 2.1 regression test for Delete Risks hierarchy filtering and the
 * DataTables loading-state defect.
 *
 * Runs ONLY against mbrisk_test123. Uses synthetic Block/Center/Team/Risk rows
 * and resets the isolated DB at the end. It deletes no real Risk.
 */

require_once realpath(__DIR__ . '/test_db_bootstrap.php');
require_once realpath(__DIR__ . '/../includes/org_scope.php');
require_once realpath(__DIR__ . '/../vendor/autoload.php');

test_db_guard();
test_db_reset();

$_SESSION['uid'] = 9;
$_SESSION['user'] = 'phase0_test_admin';
$_SESSION['admin'] = 1;

if (!isset($GLOBALS['lang']) || !is_array($GLOBALS['lang'])) {
    $GLOBALS['lang'] = [];
}
$GLOBALS['lang'] += [
    'ID' => 'ID',
    'Subject' => 'Subject',
    'Status' => 'Status',
    'Team' => 'Team',
    'Owner' => 'Owner',
    'InherentRisk' => 'Inherent Risk',
    'CurrentRisk' => 'Current Risk',
    'TargetRisk' => 'Target Risk',
    'SubmissionDate' => 'Submission Date',
    'ShowingRisksPage' => 'Showing %d-%d of %d matching Risks',
    'FilteredResultTruncatedWarning' => 'Only the current page is displayed. Use the pagination controls to review all matching Risks.',
];
$GLOBALS['escaper'] = new Laminas\Escaper\Escaper('utf-8');

$failures = 0;
$checks = 0;

function drh_check(string $name, bool $ok, string $detail = ''): void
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

/**
 * Mirror the page's GET -> filter construction, including fail-closed rules.
 */
function drh_filters_from_get(array $get): array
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

    $rawBlock = isset($get['org_block_id']) ? trim((string) $get['org_block_id']) : '';
    if ($selection['present']
        && $rawBlock !== ''
        && $rawBlock !== 'unresolved'
        && !ctype_digit($rawBlock)) {
        $validation['valid'] = false;
        $validation['team_ids'] = [];
        $validation['errors'][] = 'Invalid Division selection.';
    }

    if (!$validation['valid']) {
        $validation['team_ids'] = [];
    }

    $units = $get['org_units'] ?? [];
    if (!is_array($units)) {
        $units = $units === '' ? [] : [$units];
    }
    $units = array_values(array_filter(array_map('strval', $units), static function ($unit) {
        return (bool) preg_match('/^(center|direct):\d+$/', trim($unit));
    }));
    foreach ($selection['center_ids'] as $centerId) {
        $units[] = 'center:' . (int) $centerId;
    }
    foreach ($selection['direct_team_ids'] as $teamId) {
        $units[] = 'direct:' . (int) $teamId;
    }
    $units = array_values(array_unique($units));

    return [
        'team_id' => [],
        'org_filter_active' => $selection['present'],
        'resolved_team_id' => $validation['valid'] ? $validation['team_ids'] : [],
        'org_validation' => $validation,
        'org_block_id' => $selection['block_id'],
        'org_all_division' => $selection['all_division'],
        'org_unresolved' => $selection['unresolved'],
        'org_units' => $units,
        'org_center_ids' => $selection['center_ids'],
        'org_direct_team_ids' => $selection['direct_team_ids'],
        'org_department_ids' => $selection['department_ids'],
        'regulation' => 0,
        'risk_id' => '',
        'page' => 1,
    ];
}

// ── Synthetic hierarchy ────────────────────────────────────────────────────
$block = test_db_insert_block(900001, 'PHASE21 BLOCK', 'P21BLK');
$centerA = test_db_insert_center(900002, $block, 'PHASE21 CENTER A', 'P21CA');
$centerB = test_db_insert_center(900003, $block, 'PHASE21 CENTER B', 'P21CB');
$centerEmpty = test_db_insert_center(900004, $block, 'PHASE21 CENTER EMPTY', 'P21CE');

$directTeam = test_db_insert_team(900010, $block, 'PHASE21 DIRECT TEAM');
$teamA1 = test_db_insert_team(900011, $centerA, 'PHASE21 TEAM A1');
$teamA2 = test_db_insert_team(900012, $centerA, 'PHASE21 TEAM A2');
$teamB1 = test_db_insert_team(900013, $centerB, 'PHASE21 TEAM B1');

$directRisk = test_db_insert_risk($directTeam, $block, 'PHASE21 DIRECT RISK');
$riskA1 = test_db_insert_risk($teamA1, $centerA, 'PHASE21 RISK A1');
$riskA2 = test_db_insert_risk($teamA2, $centerA, 'PHASE21 RISK A2');
$riskB1 = test_db_insert_risk($teamB1, $centerB, 'PHASE21 RISK B1');

// ── Division only ──────────────────────────────────────────────────────────
$division = drh_filters_from_get(['org_block_id' => (string) $block]);
$divisionIds = get_delete_risk_filtered_ids($division);
sort($divisionIds);
$expectedDivision = [$directRisk, $riskA1, $riskA2, $riskB1];
sort($expectedDivision);
drh_check('Division includes direct Teams and child-Center Teams', $divisionIds === $expectedDivision, 'ids=' . implode(',', $divisionIds));

// ── Center only ────────────────────────────────────────────────────────────
$centerOnly = drh_filters_from_get([
    'org_block_id' => (string) $block,
    'org_units' => ['center:' . $centerA],
]);
$centerOnlyIds = get_delete_risk_filtered_ids($centerOnly);
sort($centerOnlyIds);
$expectedCenterA = [$riskA1, $riskA2];
sort($expectedCenterA);
drh_check('Center includes all Teams under that Center', $centerOnlyIds === $expectedCenterA, 'ids=' . implode(',', $centerOnlyIds));

// ── Center + Department narrowing ──────────────────────────────────────────
$centerDept = drh_filters_from_get([
    'org_block_id' => (string) $block,
    'org_units' => ['center:' . $centerA],
    'org_department_ids' => [(string) $teamA1],
]);
$centerDeptIds = get_delete_risk_filtered_ids($centerDept);
drh_check('Department narrows its own Center to the exact Team', $centerDeptIds === [$riskA1], 'ids=' . implode(',', $centerDeptIds));

// ── Multiple Centers ───────────────────────────────────────────────────────
$multiCenter = drh_filters_from_get([
    'org_block_id' => (string) $block,
    'org_units' => ['center:' . $centerA, 'center:' . $centerB],
]);
$multiCenterIds = get_delete_risk_filtered_ids($multiCenter);
sort($multiCenterIds);
$expectedMulti = [$riskA1, $riskA2, $riskB1];
sort($expectedMulti);
drh_check('Multiple Centers form a union of their Teams', $multiCenterIds === $expectedMulti, 'ids=' . implode(',', $multiCenterIds));

// ── Multiple Centers with Department narrowing in only one Center ──────────
$multiNarrowed = drh_filters_from_get([
    'org_block_id' => (string) $block,
    'org_units' => ['center:' . $centerA, 'center:' . $centerB],
    'org_department_ids' => [(string) $teamA1],
]);
$multiNarrowedIds = get_delete_risk_filtered_ids($multiNarrowed);
sort($multiNarrowedIds);
$expectedNarrowed = [$riskA1, $riskB1];
sort($expectedNarrowed);
drh_check(
    'Department narrowing affects only its Center; other selected Centers stay complete',
    $multiNarrowedIds === $expectedNarrowed,
    'ids=' . implode(',', $multiNarrowedIds)
);

// ── Empty Center resolves to zero, never all Risks ─────────────────────────
$emptyCenter = drh_filters_from_get([
    'org_block_id' => (string) $block,
    'org_units' => ['center:' . $centerEmpty],
]);
drh_check('Empty Center is a valid selection with zero Teams', $emptyCenter['org_validation']['valid'] === true && $emptyCenter['resolved_team_id'] === []);
drh_check('Empty Center returns zero Risks, not all Risks', get_delete_risk_filtered_ids($emptyCenter) === []);

$emptyWhereParams = [];
$emptyWhere = build_delete_risk_filter_where($emptyCenter, $emptyWhereParams, true);
drh_check('Active filter with zero Teams emits fail-closed SQL', strpos($emptyWhere, '1=0') !== false, $emptyWhere);

// ── Invalid combinations fail closed ───────────────────────────────────────
$invalidDept = drh_filters_from_get([
    'org_block_id' => (string) $block,
    'org_units' => ['center:' . $centerB],
    'org_department_ids' => [(string) $teamA1],
]);
drh_check('Department outside the selected Center is invalid', $invalidDept['org_validation']['valid'] === false);
drh_check('Invalid Department/Center returns zero Risks', get_delete_risk_filtered_ids($invalidDept) === []);

$invalidCenter = drh_filters_from_get([
    'org_block_id' => (string) $block,
    'org_units' => ['center:999999'],
]);
drh_check('Unknown Center is invalid', $invalidCenter['org_validation']['valid'] === false);
drh_check('Unknown Center returns zero Risks', get_delete_risk_filtered_ids($invalidCenter) === []);

$invalidToken = drh_filters_from_get([
    'org_block_id' => (string) $block,
    'org_units' => ['center:not-a-number'],
]);
drh_check('Malformed token is invalid', $invalidToken['org_validation']['valid'] === false);
drh_check('Malformed token returns zero Risks', get_delete_risk_filtered_ids($invalidToken) === []);

$mixedInvalid = drh_filters_from_get([
    'org_block_id' => (string) $block,
    'org_units' => ['center:' . $centerA, 'bogus:1'],
]);
drh_check('Mixed valid + invalid token fails closed', get_delete_risk_filtered_ids($mixedInvalid) === []);

$missingDivision = drh_filters_from_get([
    'org_units' => ['center:' . $centerA],
    'org_department_ids' => [(string) $teamA1],
]);
drh_check('Center/Department without Division is invalid', $missingDivision['org_validation']['valid'] === false);
drh_check('Center/Department without Division returns zero Risks', get_delete_risk_filtered_ids($missingDivision) === []);

$invalidRoot = drh_filters_from_get([
    'org_block_id' => 'abc',
    'org_units' => ['center:' . $centerA],
]);
drh_check('Invalid Division token fails closed', get_delete_risk_filtered_ids($invalidRoot) === []);

// ── Legacy team_id[] remains functional ────────────────────────────────────
$legacy = [
    'team_id' => [$teamA1],
    'org_filter_active' => false,
    'resolved_team_id' => [],
    'regulation' => 0,
    'risk_id' => '',
    'page' => 1,
];
drh_check('Legacy team_id[] still filters to the exact Team', get_delete_risk_filtered_ids($legacy) === [$riskA1]);

// ── Pagination after hierarchical filtering ────────────────────────────────
$pageBlock = test_db_insert_block(900101, 'PHASE21 PAGE BLOCK', 'P21PB');
$pageCenter = test_db_insert_center(900102, $pageBlock, 'PHASE21 PAGE CENTER', 'P21PC');
$pageTeam = test_db_insert_team(900103, $pageCenter, 'PHASE21 PAGE TEAM');

$db = db_open();
try {
    $insert = $db->prepare("
        INSERT INTO risks
            (status, subject, source, category, owner, assessment, notes,
             team_id, center_id, calculation_method, submitted_by,
             submission_date, last_update, risk_catalog_mapping, threat_catalog_mapping)
        VALUES
            ('New', :subject, 1, 1, 9, '', '',
             :team_id, :center_id, 'LI_BASED', 9,
             NOW(), NOW(), '', '')
    ");
    for ($i = 1; $i <= 101; $i++) {
        $insert->execute([
            ':subject' => 'PHASE21 PAGE RISK ' . $i,
            ':team_id' => $pageTeam,
            ':center_id' => $pageCenter,
        ]);
    }
} finally {
    db_close($db);
}

$pageFilters = drh_filters_from_get([
    'org_block_id' => (string) $pageBlock,
    'org_units' => ['center:' . $pageCenter],
    'page' => '2',
]);
$pageFilters['page'] = 2;

ob_start();
get_delete_risk_table($pageFilters);
$pageHtml = (string) ob_get_clean();

drh_check('Paginated hierarchy page reports 101-101 of 101', strpos($pageHtml, 'Showing 101-101 of 101') !== false, 'missing expected summary');
drh_check('Paginated hierarchy page renders one row', substr_count($pageHtml, 'name=\'risks[]\'') === 1, 'row inputs=' . substr_count($pageHtml, 'name=\'risks[]\''));
drh_check('Pagination links preserve organization parameters', strpos($pageHtml, 'org_block_id=' . $pageBlock) !== false && strpos($pageHtml, 'org_units%5B0%5D=center%3A' . $pageCenter) !== false, 'pagination URL did not preserve filters');
drh_check('Paginated hierarchy page is not stuck in a loading placeholder', strpos($pageHtml, 'Loading...') === false);

// ── Exact client-side regression guard ─────────────────────────────────────
$deleteRisksSource = file_get_contents(realpath(__DIR__ . '/../admin/delete_risks.php'));
$initPos = strpos((string) $deleteRisksSource, "$('#zero_config').DataTable(");
$initBlock = $initPos !== false ? substr((string) $deleteRisksSource, $initPos, 900) : '';
drh_check('Delete Risks DataTable init exists', $initPos !== false);
drh_check('Delete Risks DataTable disables serverSide Ajax', strpos($initBlock, 'serverSide: false') !== false);
drh_check('Delete Risks DataTable disables processing placeholder', strpos($initBlock, 'processing: false') !== false);
drh_check('Delete Risks DataTable does not force serverSide true', strpos($initBlock, 'serverSide: true') === false);

$headerSource = file_get_contents(realpath(__DIR__ . '/../header.php'));
drh_check('Global DataTables default still provides server-side tables for AJAX pages', strpos((string) $headerSource, 'serverSide: true') !== false);

test_db_reset();
echo "\n{$checks} checks, {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
