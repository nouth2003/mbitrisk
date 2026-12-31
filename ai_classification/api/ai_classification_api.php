<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/../includes/ai_classification_api_bootstrap.php'));
require_once(realpath(__DIR__ . '/../includes/ai_classification_engine.php'));
require_once(realpath(__DIR__ . '/../includes/ai_classification_questions.php'));

/* ------------------------------------------------------------------ *
 * Helpers — must be defined before the dispatch switch below, because
 * in HTTP mode each request only reaches the relevant 'case' (the
 * definitions must already exist, unlike in tests where the whole file
 * is included repeatedly in one process).
 * ------------------------------------------------------------------ */

if (!function_exists('ai_classify_api_get_answers')) {
/**
 * @return array<int, array<string, mixed>>
 */
function ai_classify_api_get_answers(PDO $db, int $assessmentId): array
{
    $stmt = $db->prepare(
        'SELECT a.*, q.question_text, q.category, q.wizard_step, q.sort_order
         FROM ai_classification_answers a
         LEFT JOIN ai_classification_questions q ON q.id = a.question_id
         WHERE a.assessment_id = :aid
         ORDER BY q.wizard_step ASC, q.sort_order ASC, a.id ASC'
    );
    $stmt->execute([':aid' => $assessmentId]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
}

if (!function_exists('ai_classify_api_get_evidence')) {
/**
 * @return array<int, array<string, mixed>>
 */
function ai_classify_api_get_evidence(PDO $db, int $assessmentId): array
{
    $stmt = $db->prepare(
        'SELECT e.*, a.question_code, a.answer
         FROM ai_classification_evidence e
         LEFT JOIN ai_classification_answers a ON a.id = e.answer_id
         WHERE e.assessment_id = :aid
         ORDER BY e.id ASC'
    );
    $stmt->execute([':aid' => $assessmentId]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
}

if (!function_exists('ai_classify_api_get_assessment_row')) {
/**
 * @return array<string, mixed>|null
 */
function ai_classify_api_get_assessment_row(PDO $db, int $assessmentId): ?array
{
    $stmt = $db->prepare('SELECT * FROM ai_classification_assessments WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $assessmentId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row === false ? null : $row;
}
}

if (!function_exists('ai_classify_api_missing_required_evidence')) {
/**
 * List question codes whose YES answer is missing at least one evidence row.
 *
 * @param array<string, string> $answerMap
 * @return list<string>
 */
function ai_classify_api_missing_required_evidence(PDO $db, int $assessmentId, array $answerMap): array
{
    $missing = [];

    $evidenceStmt = $db->prepare(
        'SELECT e.answer_id FROM ai_classification_evidence e
         WHERE e.assessment_id = :aid'
    );
    $evidenceStmt->execute([':aid' => $assessmentId]);
    $answerIdsWithEvidence = [];
    while ($row = $evidenceStmt->fetch(PDO::FETCH_ASSOC)) {
        $answerIdsWithEvidence[(int) $row['answer_id']] = true;
    }

    $answerStmt = $db->prepare(
        'SELECT id, question_code, answer FROM ai_classification_answers WHERE assessment_id = :aid'
    );
    $answerStmt->execute([':aid' => $assessmentId]);
    while ($a = $answerStmt->fetch(PDO::FETCH_ASSOC)) {
        $answer = strtoupper((string) $a['answer']);
        if ($answer !== 'YES') {
            continue;
        }
        if (!isset($answerIdsWithEvidence[(int) $a['id']])) {
            $missing[] = (string) $a['question_code'];
        }
    }

    return $missing;
}
}

$ctx = ai_classify_api_json_bootstrap(AI_CLASSIFY_PERM_VIEW);
$db = $ctx['db'];
$action = $ctx['action'];
$user_id = $ctx['user_id'];

header('Content-Type: application/json; charset=UTF-8');

switch ($action) {
    /* ------------------------------------------------------------------ *
     * SYSTEMS
     * ------------------------------------------------------------------ */
    case 'list_teams':
        ai_classify_authorize(AI_CLASSIFY_PERM_VIEW);
        $stmt = $db->query('SELECT value AS id, name FROM team ORDER BY name ASC');
        $teams = $stmt->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode(['success' => true, 'data' => $teams]);
        break;

    case 'list_systems':
        ai_classify_authorize(AI_CLASSIFY_PERM_VIEW);
        $search = ai_classify_sanitize_string($_GET['search'] ?? '', 255);
        $sql = 'SELECT s.*,
                       (SELECT COUNT(*) FROM ai_classification_assessments a
                        WHERE a.ai_system_id = s.id) AS assessment_count,
                       (SELECT a.classification_result FROM ai_classification_assessments a
                        WHERE a.ai_system_id = s.id
                        ORDER BY a.id DESC LIMIT 1) AS latest_classification,
                       (SELECT u.name FROM ai_classification_assessments a
                        LEFT JOIN user u ON u.value = a.assessed_by
                        WHERE a.ai_system_id = s.id
                        ORDER BY a.id DESC LIMIT 1) AS latest_assessed_by,
                       (SELECT a.assessed_at FROM ai_classification_assessments a
                        WHERE a.ai_system_id = s.id
                        ORDER BY a.assessed_at DESC, a.id DESC LIMIT 1) AS latest_assessed_at
                FROM ai_systems s';
        $params = [];
        if ($search !== '') {
            $sql .= ' WHERE s.name LIKE :q OR s.business_function LIKE :q OR s.owner_name LIKE :q';
            $params[':q'] = '%' . $search . '%';
        }
        $sql .= ' ORDER BY latest_assessed_at DESC, s.id DESC';
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode(['success' => true, 'data' => $rows]);
        break;

    case 'get_system':
        ai_classify_authorize(AI_CLASSIFY_PERM_VIEW);
        $id = ai_classify_sanitize_int($_GET['system_id'] ?? $_POST['system_id'] ?? 0, 1);
        $stmt = $db->prepare('SELECT * FROM ai_systems WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            ai_classify_deny_json('System not found', 404);
        }
        echo json_encode(['success' => true, 'data' => $row]);
        break;

    case 'create_system':
        ai_classify_authorize(AI_CLASSIFY_PERM_CREATE);
        $name = ai_classify_sanitize_string($_POST['name'] ?? '', 255);
        if ($name === '') {
            ai_classify_deny_json('System name is required', 422);
        }

        $environment = ai_classify_sanitize_string($_POST['environment'] ?? '', 64);
        $ownerTeam = ai_classify_sanitize_string($_POST['owner_team'] ?? '', 255);
        $description = ai_classify_sanitize_string($_POST['description'] ?? '', 5000);
        $purposesRaw = is_array($_POST['purposes'] ?? null) ? $_POST['purposes'] : [];
        $purposes = [];
        foreach ($purposesRaw as $p) {
            $p = strtolower(ai_classify_sanitize_string($p, 64));
            if (in_array($p, ['banking', 'credit'], true)) {
                $purposes[] = $p;
            }
        }
        $purposes = array_values(array_unique($purposes));

        $stmt = $db->prepare(
            'INSERT INTO ai_systems
                (name, description, owner_user_id, purpose, environment, owner_name,
                 metadata, lifecycle_status, created_by, updated_by)
             VALUES (:name, :description, :owner_user_id, :purpose, :environment, :owner_name,
                     :metadata, \'active\', :created_by, :created_by)'
        );
        $stmt->execute([
            ':name' => $name,
            ':description' => $description,
            ':owner_user_id' => $user_id,
            ':purpose' => $purposes !== [] ? implode(',', $purposes) : null,
            ':environment' => $environment,
            ':owner_name' => $ownerTeam,
            ':metadata' => json_encode(['purposes' => $purposes]),
            ':created_by' => $user_id,
        ]);
        $systemId = (int) $db->lastInsertId();

        echo json_encode(['success' => true, 'data' => ['id' => $systemId]]);
        break;

    case 'update_system':
        ai_classify_authorize(AI_CLASSIFY_PERM_EDIT);
        $id = ai_classify_sanitize_int($_POST['system_id'] ?? 0, 1);
        $name = ai_classify_sanitize_string($_POST['name'] ?? '', 255);
        if ($name === '') {
            ai_classify_deny_json('System name is required', 422);
        }
        $stmt = $db->prepare('UPDATE ai_systems SET name = :name, updated_by = :uid WHERE id = :id');
        $stmt->execute([':name' => $name, ':uid' => $user_id, ':id' => $id]);
        echo json_encode(['success' => true]);
        break;

    /* ------------------------------------------------------------------ *
     * ASSESSMENTS
     * ------------------------------------------------------------------ */
    case 'list_assessments':
        ai_classify_authorize(AI_CLASSIFY_PERM_VIEW);
        $systemId = ai_classify_sanitize_int($_GET['system_id'] ?? 0, 0);
        $sql = 'SELECT a.*, s.name AS system_name,
                       s.business_function, s.business_unit,
                       u.name AS assessed_by_name
                FROM ai_classification_assessments a
                INNER JOIN ai_systems s ON s.id = a.ai_system_id
                LEFT JOIN user u ON u.value = a.assessed_by';
        $params = [];
        if ($systemId > 0) {
            $sql .= ' WHERE a.ai_system_id = :sid';
            $params[':sid'] = $systemId;
        }
        $sql .= ' ORDER BY a.assessment_version DESC, a.id DESC';
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode(['success' => true, 'data' => $rows]);
        break;

    case 'get_assessment':
        ai_classify_authorize(AI_CLASSIFY_PERM_VIEW);
        $id = ai_classify_sanitize_int($_GET['assessment_id'] ?? $_POST['assessment_id'] ?? 0, 1);
        $stmt = $db->prepare(
            'SELECT a.*, s.name AS system_name,
                    rsv.version_label, rsv.id AS rsv_id,
                    CONCAT(s.business_function, \' \', s.business_unit) AS system_context
             FROM ai_classification_assessments a
             INNER JOIN ai_systems s ON s.id = a.ai_system_id
             INNER JOIN ai_classification_rule_set_versions rsv ON rsv.id = a.rule_set_version_id
             WHERE a.id = :id LIMIT 1'
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            ai_classify_deny_json('Assessment not found', 404);
        }
        $row['answers'] = ai_classify_api_get_answers($db, $id);
        $row['evidence'] = ai_classify_api_get_evidence($db, $id);

        echo json_encode(['success' => true, 'data' => $row]);
        break;

    case 'create_assessment':
        ai_classify_authorize(AI_CLASSIFY_PERM_CREATE);
        $systemId = ai_classify_sanitize_int($_POST['system_id'] ?? 0, 1);
        $stmt = $db->prepare('SELECT id FROM ai_systems WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $systemId]);
        if ($stmt->fetchColumn() === false) {
            ai_classify_deny_json('System not found', 404);
        }

        $ruleSet = ai_classify_load_active_rule_set($db);
        if ($ruleSet === null) {
            ai_classify_deny_json('No active rule set configured', 422);
        }

        $regulationId = 0;
        $regVerId = 0;
        $stmt = $db->query(
            'SELECT rv.id AS regulation_version_id, rv.regulation_id
             FROM ai_regulation_versions rv
             INNER JOIN ai_regulations r ON r.id = rv.regulation_id
             WHERE rv.status = \'active\' AND r.status = \'active\'
             ORDER BY rv.id ASC LIMIT 1'
        );
        if ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $regulationId = (int) $r['regulation_id'];
            $regVerId = (int) $r['regulation_version_id'];
        }

        // Append-only: compute the next version for this system and link to the
        // previous snapshot so historical assessments are never recomputed.
        $prevStmt = $db->prepare(
            'SELECT id FROM ai_classification_assessments
             WHERE ai_system_id = :sid
             ORDER BY id DESC LIMIT 1'
        );
        $prevStmt->execute([':sid' => $systemId]);
        $previousId = (int) $prevStmt->fetchColumn();

        $verStmt = $db->prepare('SELECT MAX(assessment_version) FROM ai_classification_assessments WHERE ai_system_id = :sid');
        $verStmt->execute([':sid' => $systemId]);
        $nextVersion = ((int) $verStmt->fetchColumn()) + 1;

        $stmt = $db->prepare(
            'INSERT INTO ai_classification_assessments
                (ai_system_id, assessment_version, previous_assessment_id, regulation_id,
                 regulation_version_id, rule_set_version_id, classification_result, status,
                 created_by)
             VALUES (:sid, :ver, :prev, :rid, :rvid, :rsvid, NULL, \'Draft\', :uid)'
        );
        $stmt->execute([
            ':sid' => $systemId,
            ':ver' => $nextVersion,
            ':prev' => $previousId > 0 ? $previousId : null,
            ':rid' => $regulationId,
            ':rvid' => $regVerId,
            ':rsvid' => $ruleSet['rule_set_version_id'],
            ':uid' => $user_id,
        ]);
        $assessmentId = (int) $db->lastInsertId();

        echo json_encode(['success' => true, 'data' => ['id' => $assessmentId]]);
        break;

    /* ------------------------------------------------------------------ *
     * ANSWERS + EVIDENCE + CLASSIFY
     * ------------------------------------------------------------------ */
    case 'save_answers':
        ai_classify_authorize(AI_CLASSIFY_PERM_EDIT);
        $assessmentId = ai_classify_sanitize_int($_POST['assessment_id'] ?? 0, 1);
        $assessment = ai_classify_api_get_assessment_row($db, $assessmentId);
        if ($assessment === null) {
            ai_classify_deny_json('Assessment not found', 404);
        }
        if (strtoupper((string) $assessment['status']) !== 'DRAFT') {
            ai_classify_deny_json('Only draft assessments can be edited', 422);
        }

        $answersRaw = $_POST['answers'] ?? [];
        if (!is_array($answersRaw)) {
            ai_classify_deny_json('Invalid answers payload', 422);
        }

        $db->beginTransaction();
        try {
            $stmt = $db->prepare('DELETE FROM ai_classification_answers WHERE assessment_id = :aid');
            $stmt->execute([':aid' => $assessmentId]);

            $ins = $db->prepare(
                'INSERT INTO ai_classification_answers
                    (assessment_id, question_code, answer, evidence_notes, answered_by, answered_at, question_id)
                 VALUES (:aid, :qcode, :answer, :notes, :uid, NOW(), :qid)'
            );
            $questions = ai_question_load_by_code($db);
            foreach ($answersRaw as $code => $value) {
                $code = ai_classify_sanitize_string($code, 64);
                if ($code === '' || !isset($questions[$code])) {
                    continue;
                }
                $answer = strtoupper(ai_classify_sanitize_string($value, 16));
                if (!in_array($answer, ['YES', 'NO'], true)) {
                    continue;
                }
                $qid = (int) ($questions[$code]['id'] ?? 0);
                $ins->execute([
                    ':aid' => $assessmentId,
                    ':qcode' => $code,
                    ':answer' => $answer,
                    ':notes' => null,
                    ':uid' => $user_id,
                    ':qid' => $qid,
                ]);
            }
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            ai_classify_deny_json('Failed to save answers: ' . $e->getMessage(), 500);
        }

        echo json_encode(['success' => true, 'data' => ['answers' => ai_classify_api_get_answers($db, $assessmentId)]]);
        break;

    case 'add_evidence':
        ai_classify_authorize(AI_CLASSIFY_PERM_EDIT);
        $assessmentId = ai_classify_sanitize_int($_POST['assessment_id'] ?? 0, 1);
        $questionCode = ai_classify_sanitize_string($_POST['question_code'] ?? '', 64);
        $answerId = ai_classify_sanitize_int($_POST['answer_id'] ?? 0, 0);

        $assessment = ai_classify_api_get_assessment_row($db, $assessmentId);
        if ($assessment === null) {
            ai_classify_deny_json('Assessment not found', 404);
        }
        if (strtoupper((string) $assessment['status']) !== 'DRAFT') {
            ai_classify_deny_json('Only draft assessments can collect evidence', 422);
        }

        $evidenceType = ai_classify_sanitize_string($_POST['evidence_type'] ?? 'comment', 32);
        if (!in_array($evidenceType, ['comment', 'file', 'url', 'document'], true)) {
            ai_classify_deny_json('Invalid evidence type', 422);
        }
        $comment = ai_classify_sanitize_string($_POST['comment_text'] ?? '', 5000);
        $url = ai_classify_sanitize_string($_POST['url'] ?? '', 5000);
        $docRef = ai_classify_sanitize_string($_POST['document_ref'] ?? '', 255);
        if ($evidenceType === 'comment' && $comment === '') {
            ai_classify_deny_json('Comment text is required', 422);
        }
        if ($evidenceType === 'url' && ($url === '' || !filter_var($url, FILTER_VALIDATE_URL))) {
            ai_classify_deny_json('A valid URL is required', 422);
        }

        $stmt = $db->prepare(
            'INSERT INTO ai_classification_evidence
                (answer_id, assessment_id, evidence_type, comment_text, url, document_ref,
                 file_name, file_unique_name, file_type, file_size, file_content, uploaded_by)
             VALUES (:aid, :assess_id, :etype, :comment, :url, :docref, NULL, NULL, NULL, NULL, NULL, :uid)'
        );
        $stmt->execute([
            ':aid' => $answerId,
            ':assess_id' => $assessmentId,
            ':etype' => $evidenceType,
            ':comment' => $comment,
            ':url' => $url,
            ':docref' => $docRef,
            ':uid' => $user_id,
        ]);

        echo json_encode(['success' => true, 'data' => ['evidence_id' => (int) $db->lastInsertId()]]);
        break;

    case 'submit':
        ai_classify_authorize(AI_CLASSIFY_PERM_ASSESS);
        $assessmentId = ai_classify_sanitize_int($_POST['assessment_id'] ?? 0, 1);
        $assessment = ai_classify_api_get_assessment_row($db, $assessmentId);
        if ($assessment === null) {
            ai_classify_deny_json('Assessment not found', 404);
        }
        if (strtoupper((string) $assessment['status']) !== 'DRAFT') {
            ai_classify_deny_json('Only draft assessments can be submitted', 422);
        }

        $answers = ai_classify_api_get_answers($db, $assessmentId);
        $answerMap = [];
        foreach ($answers as $a) {
            $answerMap[(string) $a['question_code']] = (string) $a['answer'];
        }

        $missing = ai_classify_api_missing_required_evidence($db, $assessmentId, $answerMap);
        if ($missing !== []) {
            ai_classify_deny_json('Evidence required for YES answers', 422, ['missing_evidence' => $missing]);
        }

        $ruleSet = ai_classify_load_active_rule_set($db);
        if ($ruleSet === null) {
            ai_classify_deny_json('No active rule set configured', 422);
        }

        $result = ai_classify_deterministic($ruleSet, $answerMap);
        $ruleResults = $result['rule_results'];

        $db->beginTransaction();
        try {
            $stmt = $db->prepare(
                'UPDATE ai_classification_assessments
                 SET classification_result = :level,
                     matched_rule = :rule,
                     rule_version_label = :label,
                     status = \'Classified\',
                     assessed_by = :uid,
                     assessed_at = NOW(),
                     submitted_at = NOW(),
                     explanation = :explanation
                 WHERE id = :id'
            );
            $stmt->execute([
                ':level' => $result['risk_level'],
                ':rule' => $result['matched_rule'],
                ':label' => $result['rule_version_label'],
                ':uid' => $user_id,
                ':id' => $assessmentId,
                ':explanation' => json_encode($ruleResults),
            ]);

            $del = $db->prepare('DELETE FROM ai_classification_rule_results WHERE assessment_id = :aid');
            $del->execute([':aid' => $assessmentId]);

            $ins = $db->prepare(
                'INSERT INTO ai_classification_rule_results
                    (assessment_id, rule_id, rule_code, rule_type, evaluated_result, triggered, reason, evidence, evaluated_at)
                 VALUES (:aid, :rid, :rcode, :rtype, :result, :triggered, :reason, NULL, NOW())'
            );
            foreach ($ruleResults as $code => $matched) {
                $rule = $ruleSet['rules'][$code] ?? null;
                $ins->execute([
                    ':aid' => $assessmentId,
                    ':rid' => $rule['rule_id'] ?? null,
                    ':rcode' => $code,
                    ':rtype' => $rule['rule_type'] ?? '',
                    ':result' => $matched ? 'TRIGGERED' : 'NOT_TRIGGERED',
                    ':triggered' => $matched ? 1 : 0,
                    ':reason' => $matched ? 'Condition group evaluation passed' : 'Condition group evaluation failed',
                ]);
            }
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            ai_classify_deny_json('Failed to finalize assessment: ' . $e->getMessage(), 500);
        }

        echo json_encode([
            'success' => true,
            'data' => [
                'assessment_id' => $assessmentId,
                'classification_result' => $result['risk_level'],
                'matched_rule' => $result['matched_rule'],
                'rule_version_label' => $result['rule_version_label'],
                'rule_results' => $result['rule_results'],
            ],
        ]);
        break;

    /* ------------------------------------------------------------------ *
     * QUESTIONS (admin)
     * ------------------------------------------------------------------ */
    case 'list_questions':
        ai_classify_authorize(AI_CLASSIFY_PERM_ADMIN);
        $step = ai_classify_sanitize_int($_GET['step'] ?? 0, 0);
        $sql = 'SELECT q.*, rsv.version_label
                FROM ai_classification_questions q
                LEFT JOIN ai_classification_rule_set_versions rsv ON rsv.id = q.rule_set_version_id';
        $params = [];
        if ($step > 0) {
            $sql .= ' WHERE q.wizard_step = :step';
            $params[':step'] = $step;
        }
        $sql .= ' ORDER BY q.wizard_step ASC, q.sort_order ASC, q.id ASC';
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $questions = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $steps = [];
        $stmt = $db->query('SELECT DISTINCT wizard_step FROM ai_classification_questions ORDER BY wizard_step ASC');
        while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $steps[] = (int) $r['wizard_step'];
        }

        echo json_encode(['success' => true, 'data' => ['questions' => $questions, 'steps' => $steps]]);
        break;

    case 'create_question':
        ai_classify_authorize(AI_CLASSIFY_PERM_ADMIN);
        $questionCode = ai_classify_sanitize_string($_POST['question_code'] ?? '', 64);
        $questionText = ai_classify_sanitize_string($_POST['question_text'] ?? '', 5000);
        if ($questionCode === '' || $questionText === '') {
            ai_classify_deny_json('Question code and text are required', 422);
        }

        $stmt = $db->query(
            'SELECT rsv.id
             FROM ai_classification_rule_set_versions rsv
             INNER JOIN ai_classification_rule_sets rs ON rs.id = rsv.rule_set_id
             WHERE rsv.status = \'active\' AND rs.status = \'active\'
             ORDER BY rsv.id ASC LIMIT 1'
        );
        $rsvId = (int) $stmt->fetchColumn();
        if ($rsvId <= 0) {
            ai_classify_deny_json('No active rule set version configured', 422);
        }

        $dup = $db->prepare('SELECT COUNT(*) FROM ai_classification_questions WHERE question_code = :code');
        $dup->execute([':code' => $questionCode]);
        if ((int) $dup->fetchColumn() > 0) {
            ai_classify_deny_json('Question code already exists', 422);
        }

        $category = ai_classify_sanitize_string($_POST['category'] ?? '', 64);
        $promptKey = ai_classify_sanitize_string($_POST['prompt_key'] ?? '', 64);
        $wizardStep = ai_classify_sanitize_int($_POST['wizard_step'] ?? 1, 1);
        $sortOrder = ai_classify_sanitize_int($_POST['sort_order'] ?? 0, 0);
        $answerType = ai_classify_sanitize_string($_POST['answer_type'] ?? 'YES_NO', 16);
        if ($answerType === '') {
            $answerType = 'YES_NO';
        }
        $status = ai_classify_sanitize_string($_POST['status'] ?? 'active', 16);
        if (!in_array($status, ['active', 'inactive'], true)) {
            $status = 'active';
        }
        $description = ai_classify_sanitize_string($_POST['description'] ?? '', 5000);
        $evidenceRequired = !empty($_POST['evidence_required']) ? 1 : 0;
        $allowNa = !empty($_POST['allow_na']) ? 1 : 0;
        $allowUnknown = !empty($_POST['allow_unknown']) ? 1 : 0;

        $stmt = $db->prepare(
            'INSERT INTO ai_classification_questions
                (rule_set_version_id, question_code, category, prompt_key, wizard_step, sort_order,
                 answer_type, status, question_text, description, evidence_required, version,
                 allow_na, allow_unknown)
             VALUES (:rsv, :code, :cat, :pk, :step, :sort, :atype, :status, :text, :desc, :ev, \'1.0.0\',
                     :na, :un)'
        );
        $stmt->execute([
            ':rsv' => $rsvId,
            ':code' => $questionCode,
            ':cat' => $category,
            ':pk' => $promptKey,
            ':step' => $wizardStep,
            ':sort' => $sortOrder,
            ':atype' => $answerType,
            ':status' => $status,
            ':text' => $questionText,
            ':desc' => $description,
            ':ev' => $evidenceRequired,
            ':na' => $allowNa,
            ':un' => $allowUnknown,
        ]);

        echo json_encode(['success' => true, 'data' => ['id' => (int) $db->lastInsertId()]]);
        break;

    case 'update_question':
        ai_classify_authorize(AI_CLASSIFY_PERM_ADMIN);
        $id = ai_classify_sanitize_int($_POST['id'] ?? 0, 1);
        $questionCode = ai_classify_sanitize_string($_POST['question_code'] ?? '', 64);
        $questionText = ai_classify_sanitize_string($_POST['question_text'] ?? '', 5000);
        if ($questionCode === '' || $questionText === '') {
            ai_classify_deny_json('Question code and text are required', 422);
        }

        $category = ai_classify_sanitize_string($_POST['category'] ?? '', 64);
        $promptKey = ai_classify_sanitize_string($_POST['prompt_key'] ?? '', 64);
        $wizardStep = ai_classify_sanitize_int($_POST['wizard_step'] ?? 1, 1);
        $sortOrder = ai_classify_sanitize_int($_POST['sort_order'] ?? 0, 0);
        $answerType = ai_classify_sanitize_string($_POST['answer_type'] ?? 'YES_NO', 16);
        if ($answerType === '') {
            $answerType = 'YES_NO';
        }
        $status = ai_classify_sanitize_string($_POST['status'] ?? 'active', 16);
        if (!in_array($status, ['active', 'inactive'], true)) {
            $status = 'active';
        }
        $description = ai_classify_sanitize_string($_POST['description'] ?? '', 5000);
        $evidenceRequired = !empty($_POST['evidence_required']) ? 1 : 0;
        $allowNa = !empty($_POST['allow_na']) ? 1 : 0;
        $allowUnknown = !empty($_POST['allow_unknown']) ? 1 : 0;

        $stmt = $db->prepare(
            'UPDATE ai_classification_questions
             SET question_code = :code, question_text = :text, category = :cat, prompt_key = :pk,
                 wizard_step = :step, sort_order = :sort, answer_type = :atype, status = :status,
                 description = :desc, evidence_required = :ev, allow_na = :na, allow_unknown = :un
             WHERE id = :id'
        );
        $stmt->execute([
            ':code' => $questionCode,
            ':text' => $questionText,
            ':cat' => $category,
            ':pk' => $promptKey,
            ':step' => $wizardStep,
            ':sort' => $sortOrder,
            ':atype' => $answerType,
            ':status' => $status,
            ':desc' => $description,
            ':ev' => $evidenceRequired,
            ':na' => $allowNa,
            ':un' => $allowUnknown,
            ':id' => $id,
        ]);

        echo json_encode(['success' => true]);
        break;

    case 'delete_question':
        ai_classify_authorize(AI_CLASSIFY_PERM_ADMIN);
        $id = ai_classify_sanitize_int($_POST['id'] ?? 0, 1);
        $stmt = $db->prepare('DELETE FROM ai_classification_questions WHERE id = :id');
        $stmt->execute([':id' => $id]);

        echo json_encode(['success' => true]);
        break;

    case 'set_question_step':
        ai_classify_authorize(AI_CLASSIFY_PERM_ADMIN);
        $id = ai_classify_sanitize_int($_POST['id'] ?? 0, 1);
        $wizardStep = ai_classify_sanitize_int($_POST['wizard_step'] ?? 1, 1);
        $stmt = $db->prepare('UPDATE ai_classification_questions SET wizard_step = :step WHERE id = :id');
        $stmt->execute([':step' => $wizardStep, ':id' => $id]);

        echo json_encode(['success' => true]);
        break;

    /* ------------------------------------------------------------------ *
     * RULES (admin)
     * ------------------------------------------------------------------ */
    case 'list_rules':
        ai_classify_authorize(AI_CLASSIFY_PERM_ADMIN);
        $stmt = $db->query(
            'SELECT r.*, rsv.version_label
             FROM ai_classification_rules r
             LEFT JOIN ai_classification_rule_set_versions rsv ON rsv.id = r.rule_set_version_id
             ORDER BY r.priority ASC, r.id ASC'
        );
        $rules = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $groupsByRule = [];
        $stmt = $db->query('SELECT id, rule_id, parent_group_id, group_logic, sort_order FROM ai_classification_condition_groups ORDER BY sort_order ASC, id ASC');
        while ($g = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $groupsByRule[(int) $g['rule_id']][] = $g;
        }

        $condsByGroup = [];
        $stmt = $db->query('SELECT id, rule_id, condition_group_id, condition_type, answer_code, operator, expected_value, sub_rule_code, sort_order FROM ai_classification_rule_conditions ORDER BY condition_group_id ASC, sort_order ASC, id ASC');
        while ($c = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $condsByGroup[(int) $c['condition_group_id']][] = $c;
        }

        foreach ($rules as &$r) {
            $rid = (int) $r['id'];
            $r['groups'] = [];
            foreach (($groupsByRule[$rid] ?? []) as $g) {
                if (($g['parent_group_id'] ?? null) !== null) {
                    continue;
                }
                $gid = (int) $g['id'];
                $g['conditions'] = $condsByGroup[$gid] ?? [];
                $r['groups'][] = $g;
            }
        }
        unset($r);

        echo json_encode(['success' => true, 'data' => ['rules' => $rules]]);
        break;

    case 'save_rule':
        ai_classify_authorize(AI_CLASSIFY_PERM_ADMIN);
        $id = ai_classify_sanitize_int($_POST['id'] ?? 0, 0);
        $ruleCode = ai_classify_sanitize_string($_POST['rule_code'] ?? '', 64);
        $ruleName = ai_classify_sanitize_string($_POST['rule_name'] ?? '', 255);
        if ($ruleCode === '' || $ruleName === '') {
            ai_classify_deny_json('Rule code and name are required', 422);
        }
        $riskLevel = strtoupper(ai_classify_sanitize_string($_POST['risk_level'] ?? 'HIGH', 16));
        if (!in_array($riskLevel, ['HIGH', 'MEDIUM', 'LOW'], true)) {
            $riskLevel = 'HIGH';
        }
        $ruleType = strtoupper(ai_classify_sanitize_string($_POST['rule_type'] ?? 'HIGH', 32));
        if (!in_array($ruleType, ['HIGH', 'MEDIUM_TRIGGER', 'MEDIUM_EXCLUSION'], true)) {
            $ruleType = 'HIGH';
        }
        $ruleKind = strtoupper(ai_classify_sanitize_string($_POST['rule_kind'] ?? 'TRIGGER', 16));
        $priority = ai_classify_sanitize_int($_POST['priority'] ?? 100, 0);
        $status = ai_classify_sanitize_string($_POST['status'] ?? 'active', 16);
        if (!in_array($status, ['active', 'inactive'], true)) {
            $status = 'active';
        }
        $description = ai_classify_sanitize_string($_POST['description'] ?? '', 5000);

        if ($id > 0) {
            $stmt = $db->prepare(
                'UPDATE ai_classification_rules
                 SET rule_code = :code, rule_name = :name, risk_level = :level, rule_type = :type,
                     rule_kind = :kind, priority = :prio, status = :status, description = :desc
                 WHERE id = :id'
            );
            $stmt->execute([
                ':code' => $ruleCode,
                ':name' => $ruleName,
                ':level' => $riskLevel,
                ':type' => $ruleType,
                ':kind' => $ruleKind,
                ':prio' => $priority,
                ':status' => $status,
                ':desc' => $description,
                ':id' => $id,
            ]);
            $newId = $id;
        } else {
            $stmt = $db->query(
                'SELECT rsv.id
                 FROM ai_classification_rule_set_versions rsv
                 INNER JOIN ai_classification_rule_sets rs ON rs.id = rsv.rule_set_id
                 WHERE rsv.status = \'active\' AND rs.status = \'active\'
                 ORDER BY rsv.id ASC LIMIT 1'
            );
            $rsvId = (int) $stmt->fetchColumn();
            if ($rsvId <= 0) {
                ai_classify_deny_json('No active rule set version configured', 422);
            }
            $stmt = $db->prepare(
                'INSERT INTO ai_classification_rules
                    (rule_set_version_id, rule_code, rule_name, risk_level, rule_type, rule_kind, description, priority, version, status)
                 VALUES (:rsv, :code, :name, :level, :type, :kind, :desc, :prio, \'1.0.0\', :status)'
            );
            $stmt->execute([
                ':rsv' => $rsvId,
                ':code' => $ruleCode,
                ':name' => $ruleName,
                ':level' => $riskLevel,
                ':type' => $ruleType,
                ':kind' => $ruleKind,
                ':desc' => $description,
                ':prio' => $priority,
                ':status' => $status,
            ]);
            $newId = (int) $db->lastInsertId();
        }

        echo json_encode(['success' => true, 'data' => ['id' => $newId]]);
        break;

    case 'delete_rule':
        ai_classify_authorize(AI_CLASSIFY_PERM_ADMIN);
        $id = ai_classify_sanitize_int($_POST['id'] ?? 0, 1);
        $stmt = $db->prepare('DELETE FROM ai_classification_rules WHERE id = :id');
        $stmt->execute([':id' => $id]);

        echo json_encode(['success' => true]);
        break;

    case 'save_group':
        ai_classify_authorize(AI_CLASSIFY_PERM_ADMIN);
        $id = ai_classify_sanitize_int($_POST['id'] ?? 0, 0);
        $ruleId = ai_classify_sanitize_int($_POST['rule_id'] ?? 0, 1);
        $logic = strtoupper(ai_classify_sanitize_string($_POST['group_logic'] ?? 'ALL', 8));
        if (!in_array($logic, ['ALL', 'ANY', 'NONE'], true)) {
            $logic = 'ALL';
        }
        $sortOrder = ai_classify_sanitize_int($_POST['sort_order'] ?? 0, 0);

        if ($id > 0) {
            $stmt = $db->prepare('UPDATE ai_classification_condition_groups SET group_logic = :logic, sort_order = :sort WHERE id = :id');
            $stmt->execute([':logic' => $logic, ':sort' => $sortOrder, ':id' => $id]);
            $newId = $id;
        } else {
            $stmt = $db->prepare('INSERT INTO ai_classification_condition_groups (rule_id, group_logic, sort_order) VALUES (:rid, :logic, :sort)');
            $stmt->execute([':rid' => $ruleId, ':logic' => $logic, ':sort' => $sortOrder]);
            $newId = (int) $db->lastInsertId();
        }

        echo json_encode(['success' => true, 'data' => ['id' => $newId]]);
        break;

    case 'delete_group':
        ai_classify_authorize(AI_CLASSIFY_PERM_ADMIN);
        $id = ai_classify_sanitize_int($_POST['id'] ?? 0, 1);
        $stmt = $db->prepare('DELETE FROM ai_classification_condition_groups WHERE id = :id');
        $stmt->execute([':id' => $id]);

        echo json_encode(['success' => true]);
        break;

    case 'save_condition':
        ai_classify_authorize(AI_CLASSIFY_PERM_ADMIN);
        $id = ai_classify_sanitize_int($_POST['id'] ?? 0, 0);
        $ruleId = ai_classify_sanitize_int($_POST['rule_id'] ?? 0, 1);
        $groupId = ai_classify_sanitize_int($_POST['condition_group_id'] ?? 0, 0);
        $condType = strtoupper(ai_classify_sanitize_string($_POST['condition_type'] ?? 'ANSWER', 16));
        if (!in_array($condType, ['ANSWER', 'RULE'], true)) {
            $condType = 'ANSWER';
        }
        $answerCode = ai_classify_sanitize_string($_POST['answer_code'] ?? '', 64);
        $operator = strtoupper(ai_classify_sanitize_string($_POST['operator'] ?? 'EQ', 16));
        if (!in_array($operator, ['EQ', 'NEQ', 'IN', 'NOT_IN'], true)) {
            $operator = 'EQ';
        }
        $expectedValue = strtoupper(ai_classify_sanitize_string($_POST['expected_value'] ?? '', 16));
        $subRuleCode = ai_classify_sanitize_string($_POST['sub_rule_code'] ?? '', 64);
        $sortOrder = ai_classify_sanitize_int($_POST['sort_order'] ?? 0, 0);

        $params = [
            ':rid' => $ruleId,
            ':gid' => $groupId > 0 ? $groupId : null,
            ':ctype' => $condType,
            ':acode' => $condType === 'ANSWER' ? $answerCode : null,
            ':op' => $operator,
            ':eval' => $condType === 'ANSWER' ? ($expectedValue !== '' ? $expectedValue : null) : null,
            ':srule' => $condType === 'RULE' ? $subRuleCode : null,
            ':sort' => $sortOrder,
        ];

        if ($id > 0) {
            $stmt = $db->prepare(
                'UPDATE ai_classification_rule_conditions
                 SET rule_id = :rid, condition_group_id = :gid, condition_type = :ctype,
                     answer_code = :acode, operator = :op, expected_value = :eval,
                     sub_rule_code = :srule, sort_order = :sort
                 WHERE id = :id'
            );
            $params[':id'] = $id;
            $stmt->execute($params);
            $newId = $id;
        } else {
            $stmt = $db->prepare(
                'INSERT INTO ai_classification_rule_conditions
                    (rule_id, condition_group_id, condition_type, answer_code, operator, expected_value, sub_rule_code, sort_order)
                 VALUES (:rid, :gid, :ctype, :acode, :op, :eval, :srule, :sort)'
            );
            $stmt->execute($params);
            $newId = (int) $db->lastInsertId();
        }

        echo json_encode(['success' => true, 'data' => ['id' => $newId]]);
        break;

    case 'delete_condition':
        ai_classify_authorize(AI_CLASSIFY_PERM_ADMIN);
        $id = ai_classify_sanitize_int($_POST['id'] ?? 0, 1);
        $stmt = $db->prepare('DELETE FROM ai_classification_rule_conditions WHERE id = :id');
        $stmt->execute([':id' => $id]);

        echo json_encode(['success' => true]);
        break;

    /* ------------------------------------------------------------------ *
     * WIZARD METADATA
     * ------------------------------------------------------------------ */
    case 'wizard_meta':
        ai_classify_authorize(AI_CLASSIFY_PERM_VIEW);
        $grouped = ai_question_load_grouped($db);

        $steps = array_keys($grouped);
        sort($steps, SORT_NUMERIC);

        $questions = [];
        foreach ($steps as $step) {
            foreach (($grouped[$step] ?? []) as $q) {
                $questions[] = $q;
            }
        }

        echo json_encode([
            'success' => true,
            'data' => [
                'steps' => $steps,
                'questions' => $questions,
            ],
        ]);
        break;

    default:
        ai_classify_deny_json('Unknown action', 400);
}