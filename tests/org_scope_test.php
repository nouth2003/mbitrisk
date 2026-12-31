<?php
/**
 * Reproducible resolver checks for the organizational hierarchy.
 *
 * Run inside Docker:
 *   docker exec mbrisk-web php /var/www/simplerisk/tests/org_scope_test.php
 *
 * This test is read-only. It compares resolver output with direct SQL and
 * verifies the locally observed baseline when those IDs/data are present.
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

function db_team_ids_for_block(int $blockId): array
{
    $db = db_open();
    try {
        $stmt = $db->prepare("
            SELECT DISTINCT t.value
            FROM team t
            LEFT JOIN centers c ON c.id = t.center_id
            WHERE t.center_id = :block_id OR c.parent_center_id = :block_id
            ORDER BY t.value
        ");
        $stmt->execute([':block_id' => $blockId]);
        return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []));
    } finally {
        db_close($db);
    }
}

function db_team_ids_for_center(int $centerId): array
{
    $db = db_open();
    try {
        $stmt = $db->prepare("SELECT value FROM team WHERE center_id = :center_id ORDER BY value");
        $stmt->execute([':center_id' => $centerId]);
        return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []));
    } finally {
        db_close($db);
    }
}

function db_risk_count_for_teams(array $teamIds): int
{
    if (empty($teamIds)) {
        return 0;
    }
    $db = db_open();
    try {
        $ids = implode(',', array_map('intval', $teamIds));
        return (int) $db->query("SELECT COUNT(*) FROM risks WHERE team_id IN ({$ids})")->fetchColumn();
    } finally {
        db_close($db);
    }
}

check_case('hierarchy metadata available', org_scope_hierarchy_available());

$tree = org_scope_get_tree();
check_case('tree contains at least one BLOCK', count($tree['blocks'] ?? []) > 0, 'blocks=' . count($tree['blocks'] ?? []));

$db = db_open();
$blocks = $db->query("SELECT id, name FROM centers WHERE unit_type = 'BLOCK' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) ?: [];
$centers = $db->query("SELECT id, name FROM centers WHERE unit_type = 'CENTER' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) ?: [];
$teams = $db->query("SELECT value, name FROM team ORDER BY value")->fetchAll(PDO::FETCH_ASSOC) ?: [];
db_close($db);

foreach ($blocks as $block) {
    $blockId = (int)$block['id'];
    $actual = org_scope_team_ids_for_block($blockId);
    $expected = db_team_ids_for_block($blockId);
    check_case("BLOCK {$blockId} resolver matches SQL", $actual === $expected, 'actual=' . count($actual) . ' expected=' . count($expected));
    check_case("BLOCK {$blockId} Team IDs unique", count($actual) === count(array_unique($actual)));
}

foreach ($centers as $center) {
    $centerId = (int)$center['id'];
    $actual = org_scope_team_ids_for_center($centerId);
    $expected = db_team_ids_for_center($centerId);
    check_case("CENTER {$centerId} resolver matches SQL", $actual === $expected, 'actual=' . count($actual) . ' expected=' . count($expected));
}

foreach ($teams as $team) {
    $teamId = (int)$team['value'];
    $validation = org_scope_validate_selection(['team:' . $teamId]);
    check_case("TEAM {$teamId} resolves to itself", $validation['valid'] && $validation['team_ids'] === [$teamId]);
}

// Invalid / namespace checks.
$invalidCenterAsCenter = org_scope_validate_selection(['center:12']);
check_case('BLOCK ID rejected as Center namespace', !$invalidCenterAsCenter['valid']);
$invalidCenterAsCenter = org_scope_validate_selection(['center:11']);
check_case('BLOCK ID 11 rejected as Center namespace', !$invalidCenterAsCenter['valid']);
$invalidTeam = org_scope_validate_selection(['team:99999999']);
check_case('Unknown Team rejected', !$invalidTeam['valid']);
$duplicate = org_scope_validate_selection(['team:41', 'team:41', 'center:2']);
check_case('Duplicate tokens deduplicated', $duplicate['valid'] && count($duplicate['team_ids']) === count(array_unique($duplicate['team_ids'])));
check_case('Empty selection valid and empty', org_scope_validate_selection([])['valid'] && org_scope_validate_selection([])['team_ids'] === []);

// Observed local baseline (informational when data exists).
$known = [
    'IT Division all' => [['block:12'], 568],
    'IT Division direct' => [['direct-block:12'], 22],
    'Data Division all' => [['block:11'], 27],
    'Data Division direct' => [['direct-block:11'], 7],
    'IT Center 2' => [['center:2'], 68],
    'Team 41' => [['team:41'], 16],
    'IT Center 2 + Center 3' => [['center:2', 'center:3'], 202],
    'Team 51' => [['direct:51'], 22],
    'Team 53' => [['direct:53'], 7],
    'Center 2 narrowed to Team 41' => [['center:2', 'team:41'], 16],
];

foreach ($known as $label => [$selection, $expectedCount]) {
    $validation = org_scope_validate_selection($selection);
    $count = db_risk_count_for_teams($validation['team_ids']);
    check_case("baseline: {$label}", $validation['valid'] && $count === $expectedCount, "count={$count} expected={$expectedCount}");
}

// Context-aware hierarchy coherence tests.
$contextCases = [
    'BLOCK 12 + Center 2' => [['center:2'], 12, false, true, 68],
    'BLOCK 12 + Center 19 (cross-division)' => [['center:19'], 12, false, false, 0],
    'BLOCK 12 + Center 2 + Team 41' => [['center:2', 'team:41'], 12, false, true, 16],
    'BLOCK 12 + Center 2 + Team 65 (cross-division)' => [['center:2', 'team:65'], 12, false, false, 0],
    'BLOCK 12 + Team 41 (department-only under block)' => [['team:41'], 12, false, true, 16],
    'BLOCK 12 + direct Team 53 (cross-division)' => [['direct:53'], 12, false, false, 0],
    'BLOCK 12 + Center 2 + bogus' => [['center:2', 'bogus'], 12, false, false, 0],
    'Unresolved + Center 23' => [['center:23'], null, true, true, 3],
    'Unresolved + Center 2 (resolved division center)' => [['center:2'], null, true, false, 0],
    'Center 2 + Center 3 + Team 41' => [['center:2', 'center:3', 'team:41'], 12, false, true, 150],
    'Center 2 + Center 3 + Team 41 + Team 30' => [['center:2', 'center:3', 'team:41', 'team:30'], 12, false, true, 28],
    'Center 2 + Center 3 + Team 30' => [['center:2', 'center:3', 'team:30'], 12, false, true, 80],
];

foreach ($contextCases as $label => [$tokens, $blockId, $unresolved, $expectedValid, $expectedRisks]) {
    $validation = org_scope_validate_selection($tokens, $blockId, $unresolved);
    $actualRisks = db_risk_count_for_teams($validation['team_ids']);
    check_case(
        'context: ' . $label,
        $validation['valid'] === $expectedValid && $actualRisks === $expectedRisks,
        'valid=' . ($validation['valid'] ? '1' : '0') . " risks={$actualRisks} expected={$expectedRisks} errors=" . implode(';', $validation['errors'])
    );
    if (!$validation['valid']) {
        check_case('context fail-closed team_ids empty: ' . $label, $validation['team_ids'] === []);
    }
}

$incomplete = org_scope_selection_from_request(['org_units' => ['center:2']]);
check_case('incomplete hierarchy detected for center-only URL', !empty($incomplete['incomplete_hierarchy']));

echo "\n{$checks} checks, {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
