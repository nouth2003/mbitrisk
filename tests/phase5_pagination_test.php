<?php
/**
 * Phase 5 isolated bounded-pagination test (V-06).
 *
 * Runs ONLY against mbrisk_test123. Uses synthetic Team/Risk fixtures.
 * Defines DELETE_RISKS_MAX_PAGE=2 so the cap can be tested with 250 Risks.
 */

require_once realpath(__DIR__ . '/test_db_bootstrap.php');
require_once realpath(__DIR__ . '/../includes/org_scope.php');
require_once realpath(__DIR__ . '/../vendor/autoload.php');

if (!defined('DELETE_RISKS_MAX_PAGE')) {
    define('DELETE_RISKS_MAX_PAGE', 2);
}

test_db_guard();
test_db_reset();

$failures = 0;
$checks = 0;

function p5p_check(string $name, bool $ok, string $detail = ''): void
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
    'FilteredResultTruncatedWarning' => 'Only the current page is displayed.',
    'DeleteRisksPaginationLimited' => 'Deep pagination is limited.',
];
$GLOBALS['escaper'] = new Laminas\Escaper\Escaper('utf-8');

$block = test_db_insert_block(900001, 'PHASE5 PAGE BLOCK', 'P5PB');
$center = test_db_insert_center(900002, $block, 'PHASE5 PAGE CENTER', 'P5PC');
$team = test_db_insert_team(900003, $center, 'PHASE5 PAGE TEAM');

$db = db_open();
try {
    $db->beginTransaction();
    $stmt = $db->prepare("
        INSERT INTO risks
            (status, subject, source, category, owner, assessment, notes,
             team_id, center_id, calculation_method, submitted_by,
             submission_date, last_update, risk_catalog_mapping, threat_catalog_mapping)
        VALUES
            ('New', :subject, 1, 1, 9, '', '',
             :team_id, :center_id, 'LI_BASED', 9,
             NOW(), NOW(), '', '')
    ");
    for ($i = 1; $i <= 250; $i++) {
        $stmt->execute([
            ':subject' => 'PHASE5 PAGE RISK ' . $i,
            ':team_id' => $team,
            ':center_id' => $center,
        ]);
    }
    $db->commit();
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    db_close($db);
    throw $e;
}
db_close($db);

$filters = [
    'team_id' => [$team],
    'org_filter_active' => false,
    'resolved_team_id' => [],
    'org_validation' => ['valid' => true, 'errors' => [], 'team_ids' => []],
    'regulation' => 0,
    'risk_id' => '',
    'page' => 3,
];

ob_start();
get_delete_risk_table($filters);
$page3Html = (string) ob_get_clean();

p5p_check('Requested page beyond the cap is clamped to the last allowed page', strpos($page3Html, 'Showing 101-200 of 250') !== false, 'missing clamped summary');
p5p_check('Bounded page renders the allowed page size', substr_count($page3Html, "name='risks[]'") === 100, 'rows=' . substr_count($page3Html, "name='risks[]'"));
p5p_check('Bounded page shows a deep-pagination warning', strpos($page3Html, 'Deep pagination is limited') !== false);
p5p_check('Bounded pagination does not link to a page beyond the cap', strpos($page3Html, 'page=3') === false);

$filters['page'] = 1;
ob_start();
get_delete_risk_table($filters);
$page1Html = (string) ob_get_clean();

p5p_check('First page remains available', strpos($page1Html, 'Showing 1-100 of 250') !== false);
p5p_check('First page has no cap warning', strpos($page1Html, 'Deep pagination is limited') === false);

test_db_reset();
echo "\n{$checks} checks, {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
