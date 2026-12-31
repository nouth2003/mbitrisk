<?php

declare(strict_types=1);

/**
 * End-to-end API flow test for AI Classification (uses the real API file + DB).
 *
 * Boots like the migration scripts, injects an authenticated session, and
 * drives the JSON API through: create_system -> create_assessment ->
 * save_answers -> add_evidence -> submit -> list_assessments -> get_assessment.
 * Security gates (evidence enforcement / CSRF / RBAC) are asserted in-process.
 *
 * Run:
 *   docker exec mbrisk-web php /var/www/simplerisk/tests/ai_classification_api_flow_test.php
 */

$root = realpath(__DIR__ . '/..');
chdir($root);
$_SERVER['DOCUMENT_ROOT'] = $root;

require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';

function ai_flow_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    echo "OK: {$label}\n";
}

// Authenticated actor: admin (value=9) — real user with GLOBAL_ADMIN.
// Start a real session first so the API bootstrap's session_start() does not
// reset our injected uid (add_session_check re-enters harmlessly).
$_SERVER['SCRIPT_NAME'] = '/ai_classification/api/ai_classification_api.php';
$_SERVER['REQUEST_URI'] = '/ai_classification/api/ai_classification_api.php';
if (session_status() === PHP_SESSION_NONE) {
    session_name('SimpleRisk');
    session_start();
}
$_SESSION['uid'] = 9;
$_SESSION['LAST_ACTIVITY'] = time();
$_SESSION['CREATED'] = time();

$apiFile = $root . '/ai_classification/api/ai_classification_api.php';

function ai_flow_call(array $post, array $get = []): array
{
    global $apiFile;
    $_GET = $get;
    $_POST = array_merge($post, ['csrf_token' => 'cli-flow-test-token']);
    $_SERVER['REQUEST_METHOD'] = 'POST';

    $_SESSION['ai_classify_csrf_token'] = 'cli-flow-test-token';

    ob_start();
    include $apiFile;
    $raw = (string) ob_get_clean();

    return json_decode($raw, true) ?: ['success' => false, 'message' => 'non-JSON', 'raw' => $raw];
}

// ---------------------------------------------------------------------------
// Positive flow (default invocation).
//   Security gates are covered in-process below: evidence enforcement via
//   ai_classify_api_missing_required_evidence(), CSRF via ai_classify_validate_post_csrf(),
//   RBAC via ai_classify_has_permission() / ai_classify_user_can_access_module().
// ---------------------------------------------------------------------------

// 1. Create a system (unique name so reruns are distinguishable).
$suffix = substr(bin2hex(random_bytes(4)), 0, 8);
$sys = ai_flow_call(['action' => 'create_system', 'name' => 'FlowTest AI ' . $suffix, 'provider' => 'TestCo']);
ai_flow_assert(!empty($sys['success']), 'create_system success');
$systemId = (int) ($sys['data']['id'] ?? 0);
ai_flow_assert($systemId > 0, 'create_system returns id');

// 2. Create assessment.
$ass = ai_flow_call(['action' => 'create_assessment', 'system_id' => $systemId]);
ai_flow_assert(!empty($ass['success']), 'create_assessment success');
$assessmentId = (int) ($ass['data']['id'] ?? 0);
ai_flow_assert($assessmentId > 0, 'create_assessment returns id');

// 3. Save HIGH-banking answers (all YES -> HIGH) with MEDIUM-01 = NO.
$answers = [
    'HIGH-BANK-01' => 'YES', 'HIGH-BANK-02' => 'YES', 'HIGH-BANK-03' => 'YES',
    'HIGH-CREDIT-01' => 'NO', 'HIGH-CREDIT-02' => 'NO', 'HIGH-CREDIT-03' => 'NO',
    'MEDIUM-01' => 'NO',
];
$saved = ai_flow_call(['action' => 'save_answers', 'assessment_id' => $assessmentId, 'answers' => $answers]);
ai_flow_assert(!empty($saved['success']), 'save_answers success');

// 4. Add evidence for the YES answers.
$ans = $saved['data']['answers'] ?? [];
$evCount = 0;
foreach ($ans as $a) {
    if (strtoupper((string) $a['answer']) === 'YES') {
        $ev = ai_flow_call(['action' => 'add_evidence', 'assessment_id' => $assessmentId, 'answer_id' => (int) $a['id'], 'question_code' => $a['question_code'], 'evidence_type' => 'comment', 'comment_text' => 'Evidence for ' . $a['question_code']]);
        ai_flow_assert(!empty($ev['success']), 'add_evidence for ' . $a['question_code']);
        $evCount++;
    }
}
ai_flow_assert($evCount === 3, 'evidence added for all 3 YES answers');

// 5. Submit -> expect HIGH.
$submit = ai_flow_call(['action' => 'submit', 'assessment_id' => $assessmentId]);
ai_flow_assert(!empty($submit['success']), 'submit success');
ai_flow_assert(($submit['data']['classification_result'] ?? '') === 'HIGH', 'submit classifies HIGH');
ai_flow_assert(($submit['data']['matched_rule'] ?? '') === 'HIGH', 'matched rule is HIGH composite');

// 6. Rule results persisted.
$db = db_open();
$stmt = $db->prepare('SELECT rule_code, triggered FROM ai_classification_rule_results WHERE assessment_id = :aid ORDER BY id');
$stmt->execute([':aid' => $assessmentId]);
$results = $stmt->fetchAll(PDO::FETCH_ASSOC);
ai_flow_assert(count($results) === 4, 'all 4 rule results persisted');
$triggered = array_filter($results, static fn($r) => (int) $r['triggered'] === 1);
ai_flow_assert(count($triggered) === 2, 'exactly 2 rules triggered (HIGH + HIGH_BANKING_TRANSACTION)');

// 7. Status updated to Classified.
$stmt = $db->prepare('SELECT status, classification_result, matched_rule, rule_version_label FROM ai_classification_assessments WHERE id = :aid');
$stmt->execute([':aid' => $assessmentId]);
$row = $stmt->fetch(PDO::FETCH_ASSOC);
ai_flow_assert(($row['status'] ?? '') === 'Classified', 'assessment status = Classified');
ai_flow_assert(($row['rule_version_label'] ?? '') === '1.0.0', 'rule version label = 1.0.0');

// 8. Append-only: a second assessment on the same system gets version 2.
$ass3 = ai_flow_call(['action' => 'create_assessment', 'system_id' => $systemId]);
ai_flow_assert(!empty($ass3['success']), 'create_assessment v2 success');
$assessmentId3 = (int) ($ass3['data']['id'] ?? 0);
$stmt = $db->prepare('SELECT assessment_version, previous_assessment_id FROM ai_classification_assessments WHERE id = :aid');
$stmt->execute([':aid' => $assessmentId3]);
$v2 = $stmt->fetch(PDO::FETCH_ASSOC);
ai_flow_assert((int) ($v2['assessment_version'] ?? 0) === 2, 'append-only version increments to 2');
ai_flow_assert((int) ($v2['previous_assessment_id'] ?? 0) === $assessmentId, 'append-only links to previous assessment');

// 9. list_assessments for the system includes both.
$list = ai_flow_call(['action' => 'list_assessments'], ['system_id' => $systemId]);
ai_flow_assert(!empty($list['success']), 'list_assessments success');
$found = array_filter($list['data'] ?? [], static fn($a) => (int) $a['id'] === $assessmentId);
ai_flow_assert(count($found) === 1, 'list_assessments includes the new assessment');

// 10. get_assessment returns answers + evidence.
$get = ai_flow_call(['action' => 'get_assessment', 'assessment_id' => $assessmentId]);
ai_flow_assert(!empty($get['success']), 'get_assessment success');
ai_flow_assert(count($get['data']['answers'] ?? []) >= 3, 'get_assessment returns answers');
ai_flow_assert(count($get['data']['evidence'] ?? []) === 3, 'get_assessment returns evidence');

// 11. wizard_meta returns exactly the spec questions grouped by step.
$meta = ai_flow_call(['action' => 'wizard_meta']);
ai_flow_assert(!empty($meta['success']), 'wizard_meta success');
ai_flow_assert(count($meta['data']['questions'] ?? []) === 12, 'wizard_meta returns 12 questions');
$steps = $meta['data']['steps'] ?? [];
sort($steps);
ai_flow_assert($steps === [1, 2, 3, 4, 5], 'wizard_meta steps = 1..5');

// 12. Evidence gate: a YES answer with no evidence is flagged (in-process check).
$db2 = db_open();
$draft = ai_flow_call(['action' => 'create_assessment', 'system_id' => $systemId]);
$draftId = (int) ($draft['data']['id'] ?? 0);
ai_flow_call(['action' => 'save_answers', 'assessment_id' => $draftId, 'answers' => ['HIGH-BANK-01' => 'YES', 'HIGH-BANK-02' => 'NO', 'HIGH-BANK-03' => 'NO', 'MEDIUM-01' => 'NO']]);
require_once $root . '/ai_classification/includes/ai_classification_questions.php';
$draftAnswers = ai_classify_api_get_answers($db2, $draftId);
$draftMap = [];
foreach ($draftAnswers as $a) {
    $draftMap[(string) $a['question_code']] = (string) $a['answer'];
}
$missing = ai_classify_api_missing_required_evidence($db2, $draftId, $draftMap);
ai_flow_assert(in_array('HIGH-BANK-01', $missing, true), 'missing_evidence lists HIGH-BANK-01 (no evidence)');

// 13. CSRF: a mismatched token must fail validation (in-process, non-terminating).
$_SESSION['ai_classify_csrf_token'] = 'real-token';
require_once $root . '/ai_classification/includes/ai_classification_api_security.php';
ai_flow_assert(ai_classify_validate_post_csrf('wrong-token') === false, 'CSRF mismatch fails validation');
ai_flow_assert(ai_classify_validate_post_csrf('real-token') === true, 'CSRF match passes validation');

// 14. RBAC: permission checks via rbac_can for real users.
require_once $root . '/ai_classification/includes/ai_classification_rbac.php';
ai_flow_assert(ai_classify_has_permission(9, AI_CLASSIFY_PERM_VIEW) === true, 'admin has ai_classification.view');
ai_flow_assert(ai_classify_has_permission(101, AI_CLASSIFY_PERM_VIEW) === false, 'regular user lacks ai_classification.view');
ai_flow_assert(ai_classify_user_can_access_module(9) === true, 'admin can access module');
ai_flow_assert(ai_classify_user_can_access_module(101) === false, 'regular user cannot access module');

// 15. Cleanup: remove systems + assessments created by this test.
$db2->exec("DELETE FROM ai_classification_assessments WHERE ai_system_id IN (SELECT id FROM ai_systems WHERE name LIKE 'FlowTest AI %')");
$db2->exec("DELETE FROM ai_systems WHERE name LIKE 'FlowTest AI %'");

// 16. Regression: helper functions must exist when the API file is loaded fresh
// for a single action (HTTP mode). In HTTP, each action is its own process and
// execution never falls through to the bottom of the file, so the helpers must
// be defined before the dispatch switch. We verify by checking the function
// bodies are present in the file text BEFORE the switch statement.
$apiSrc = file_get_contents($apiFile);
$switchPos = strpos($apiSrc, 'switch ($action)');
ai_flow_assert($switchPos !== false, 'api file contains dispatch switch');
foreach (['ai_classify_api_get_assessment_row', 'ai_classify_api_get_answers', 'ai_classify_api_missing_required_evidence'] as $fn) {
    $defPos = strpos($apiSrc, 'function ' . $fn);
    ai_flow_assert($defPos !== false && $defPos < $switchPos, "helper $fn defined before switch in $apiFile");
}

echo "All AI Classification API flow tests passed.\n";