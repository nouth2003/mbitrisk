<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Project / Application Security Foundation (Phase 1).
 *
 * Provides the minimal domain model for the Project -> Security Assessment
 * lifecycle, reusing the unified RBAC scope model (GLOBAL/CENTER/TEAM) and the
 * canonical audit-log infrastructure. No parallel risk / CE / control / RBAC
 * models are introduced here.
 */

require_once(realpath(__DIR__ . '/functions.php'));
require_once(realpath(__DIR__ . '/rbac_unified.php'));
require_once(realpath(__DIR__ . '/project_intake.php'));

// Canonical project lifecycle stages (Phase 1 foundation).
define('PROJECT_LIFECYCLE_DRAFT', 'draft');
define('PROJECT_LIFECYCLE_ACTIVE', 'active');
define('PROJECT_LIFECYCLE_COMPLETED', 'completed');
define('PROJECT_LIFECYCLE_CLOSED', 'closed');

// Canonical project security assessment statuses (Phase 1 states only).
define('PROJECT_ASSESSMENT_STATUS_NOT_STARTED', 'not_started');
define('PROJECT_ASSESSMENT_STATUS_IN_ASSESSMENT', 'in_assessment');
define('PROJECT_ASSESSMENT_STATUS_IN_REVIEW', 'in_review');
define('PROJECT_ASSESSMENT_STATUS_APPROVED', 'approved');
define('PROJECT_ASSESSMENT_STATUS_REJECTED', 'rejected');
define('PROJECT_ASSESSMENT_STATUS_CLOSED', 'closed');

// Allowed assessment state transitions (Phase 1; no approval/gate semantics).
$GLOBALS['PROJECT_ASSESSMENT_TRANSITIONS'] = [
    'not_started'  => ['in_assessment', 'closed'],
    'in_assessment'=> ['in_review', 'closed'],
    'in_review'    => ['approved', 'rejected', 'in_assessment', 'closed'],
    'approved'     => ['in_review', 'closed'],
    'rejected'     => ['in_assessment', 'in_review', 'closed'],
    'closed'       => ['in_assessment', 'in_review'],
];

/**
 * Canonical audit-log object id for projects (namespace apart from risks and
 * compliance objects which use +1000).
 *
 * @param int $project_id
 * @return int
 */
function project_audit_log_object_id($project_id)
{
    return (int) $project_id + 2000;
}

/**
 * Load a project row by id (decrypted name).
 *
 * @param int $project_id
 * @return array|null
 */
function project_get($project_id)
{
    $project_id = (int) $project_id;
    if ($project_id <= 0) {
        return null;
    }
    $db = db_open();
    $stmt = $db->prepare("SELECT * FROM projects WHERE value = :id");
    $stmt->bindParam(":id", $project_id, PDO::PARAM_INT);
    $stmt->execute();
    $project = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    if (empty($project)) {
        return null;
    }
    if (!empty($project['name'])) {
        $project['name'] = try_decrypt($project['name']);
    }
    return $project;
}

/**
 * List projects within the actor's unified scope (GLOBAL/CENTER/TEAM).
 *
 * @param int   $user_id
 * @param array $filters optional: lifecycle_stage, center_id, team_id, search
 * @return array
 */
function project_list($user_id, array $filters = [])
{
    $user_id = (int) $user_id;
    $db = db_open();

    $where = [];
    $params = [];

    if (function_exists('project_scope_sql_filter')) {
        $scope = project_scope_sql_filter($user_id, 'p');
        if ($scope['sql'] !== '') {
            $where[] = $scope['sql'];
        }
    }

    if (!empty($filters['lifecycle_stage'])) {
        $where[] = 'p.lifecycle_stage = :lifecycle_stage';
        $params[':lifecycle_stage'] = (string) $filters['lifecycle_stage'];
    }
    if (!empty($filters['center_id'])) {
        $where[] = 'p.center_id = :center_id';
        $params[':center_id'] = (int) $filters['center_id'];
    }
    if (!empty($filters['team_id'])) {
        $where[] = 'p.team_id = :team_id';
        $params[':team_id'] = (int) $filters['team_id'];
    }
    if (!empty($filters['search'])) {
        $where[] = 'p.name LIKE :search';
        $params[':search'] = '%' . $filters['search'] . '%';
    }

    $sql = "SELECT p.* FROM projects p";
    if ($where) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY p.`order` ASC, p.value ASC';

    $stmt = $db->prepare($sql);
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $stmt->execute();
    $projects = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    foreach ($projects as &$project) {
        if (!empty($project['name'])) {
            $project['name'] = try_decrypt($project['name']);
        }
    }
    return $projects;
}

/**
 * Build a SQL scope filter fragment for the projects table.
 *
 * GLOBAL scope -> no filter. Otherwise returns a clause matching projects
 * whose team or center is inside the actor's TEAM/CENTER scopes. Actors
 * without any scope match nothing (non-GLOBAL, no scope data -> hidden).
 *
 * @param int    $user_id
 * @param string $alias  table alias for projects (default 'p')
 * @return array{sql:string, params:array}
 */
function project_scope_sql_filter($user_id, $alias = 'p')
{
    $user_id = (int) $user_id;
    $alias = preg_replace('/[^A-Za-z0-9_]/', '', $alias);

    $scopes = rbac_unified_load_user_scopes($user_id);
    $team_ids = [];
    $center_ids = [];
    foreach ($scopes as $scope) {
        $type = $scope['scope_type'] ?? '';
        if ($type === 'GLOBAL') {
            return ['sql' => '', 'params' => []];
        }
        if ($type === 'TEAM') {
            $team_ids[] = (int) ($scope['team_id'] ?? 0);
        } elseif ($type === 'CENTER') {
            $center_ids[] = (int) ($scope['center_id'] ?? 0);
        }
    }

    $clauses = [];
    if ($team_ids) {
        $clauses[] = "{$alias}.team_id IN (" . implode(',', array_map('intval', array_filter($team_ids))) . ")";
    }
    if ($center_ids) {
        $clauses[] = "{$alias}.center_id IN (" . implode(',', array_map('intval', array_filter($center_ids))) . ")";
    }
    if (!$clauses) {
        return ['sql' => '0', 'params' => []];
    }
    return ['sql' => '(' . implode(' OR ', $clauses) . ')', 'params' => []];
}

/**
 * Object-level scope check for a single project (reuses rbac_can_access_scope).
 *
 * @param int   $user_id
 * @param array $project project row (must include value, center_id, team_id)
 * @return bool
 */
function project_in_user_scope($user_id, $project)
{
    $user_id = (int) $user_id;
    if ($user_id <= 0 || empty($project)) {
        return false;
    }
    $resource = [
        'id'        => (int) ($project['value'] ?? 0),
        'center_id' => (int) ($project['center_id'] ?? 0),
        'team_id'   => (int) ($project['team_id'] ?? 0),
    ];
    return rbac_can_access_scope($user_id, $resource);
}

/**
 * Resolve a project's team/center from input, deriving center from team when
 * only the team is provided (and the team belongs to a known center).
 *
 * @param array $data payload (center_id, team_id)
 * @return array{center_id:int|null, team_id:int|null, error:string|null}
 */
function project_resolve_scope(array $data)
{
    $center_id = isset($data['center_id']) ? (int) $data['center_id'] : 0;
    $team_id = isset($data['team_id']) ? (int) $data['team_id'] : 0;

    if ($team_id > 0) {
        $team_center_id = 0;
        if (function_exists('get_center_id_for_team')) {
            $team_center_id = (int) get_center_id_for_team($team_id);
        }
        if ($team_center_id <= 0) {
            return ['center_id' => null, 'team_id' => null, 'error' => 'Invalid team_id'];
        }
        if ($center_id > 0 && $center_id !== $team_center_id) {
            return ['center_id' => null, 'team_id' => null, 'error' => 'team_id does not belong to center_id'];
        }
        $center_id = $team_center_id;
    } elseif ($center_id > 0) {
        $team_id = 0; // center-scoped project, no team
    }

    return [
        'center_id' => $center_id > 0 ? $center_id : null,
        'team_id'   => $team_id > 0 ? $team_id : null,
        'error'     => null,
    ];
}

/**
 * Create a project.
 *
 * @param int   $user_id actor
 * @param array $data    name (required), center_id, team_id, lifecycle_stage,
 *                       business_owner, consultant, data_classification, due_date,
 *                       + security-intake fields (project_owner, technical_owner,
 *                         project_type, planned_go_live, internet_exposure,
 *                         criticality, third_party, cloud, ai_used, privileged_access)
 * @return array{id:int|null, error:string|null}
 */
function project_create($user_id, array $data)
{
    $user_id = (int) $user_id;
    $name = trim((string) ($data['name'] ?? ''));
    if ($name === '') {
        return ['id' => null, 'error' => 'name is required'];
    }

    // Validate security-intake fields up-front (Phase 2): reject invalid values.
    $intake = project_intake_extract($data);
    if (!empty($intake['errors'])) {
        return ['id' => null, 'error' => implode('; ', $intake['errors'])];
    }

    $lifecycle = (string) ($data['lifecycle_stage'] ?? PROJECT_LIFECYCLE_DRAFT);
    if (!in_array($lifecycle, [PROJECT_LIFECYCLE_DRAFT, PROJECT_LIFECYCLE_ACTIVE, PROJECT_LIFECYCLE_COMPLETED, PROJECT_LIFECYCLE_CLOSED], true)) {
        $lifecycle = PROJECT_LIFECYCLE_DRAFT;
    }

    $scope = project_resolve_scope($data);
    if ($scope['error'] !== null) {
        return ['id' => null, 'error' => $scope['error']];
    }

    $business_owner = isset($data['business_owner']) ? (int) $data['business_owner'] : 0;
    $consultant = isset($data['consultant']) ? (int) $data['consultant'] : 0;
    $data_classification = isset($data['data_classification']) ? (int) $data['data_classification'] : 0;
    $due_date = isset($data['due_date']) && $data['due_date'] !== '' ? (string) $data['due_date'] : null;

    $db = db_open();
    $stmt = $db->prepare(
        "INSERT INTO projects (name, status, center_id, team_id, lifecycle_stage, due_date, consultant, business_owner, data_classification)
         VALUES (:name, 1, :center_id, :team_id, :lifecycle_stage, :due_date, :consultant, :business_owner, :data_classification)"
    );
    $stmt->bindParam(':name', $encrypted_name);
    $encrypted_name = try_encrypt($name);
    $stmt->bindValue(':center_id', $scope['center_id'], $scope['center_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
    $stmt->bindValue(':team_id', $scope['team_id'], $scope['team_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
    $stmt->bindParam(':lifecycle_stage', $lifecycle);
    $stmt->bindValue(':due_date', $due_date, $due_date === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
    $stmt->bindParam(':consultant', $consultant, PDO::PARAM_INT);
    $stmt->bindParam(':business_owner', $business_owner, PDO::PARAM_INT);
    $stmt->bindParam(':data_classification', $data_classification, PDO::PARAM_INT);
    $stmt->execute();
    $project_id = (int) $db->lastInsertId();
    db_close($db);

    if ($project_id > 0) {
        // Apply security-intake fields (Phase 2) and compute the deterministic
        // security risk classification.
        if (!empty($intake['data'])) {
            project_intake_apply($project_id, $intake['data']);
        }
        project_reclassify($project_id);

        $message = 'Project "' . $name . '" was created by username "' . ($_SESSION['user'] ?? '') . '".';
        write_log(project_audit_log_object_id($project_id), $user_id, $message, 'project');
    }
    return ['id' => $project_id, 'error' => null];
}

/**
 * Update a project (partial update).
 *
 * @param int   $user_id actor (must be authorized + in scope by the caller)
 * @param int   $project_id
 * @param array $data     updatable fields
 * @return array{success:bool, error:string|null}
 */
function project_update($user_id, $project_id, array $data)
{
    $user_id = (int) $user_id;
    $project_id = (int) $project_id;
    $project = project_get($project_id);
    if ($project === null) {
        return ['success' => false, 'error' => 'project not found'];
    }

    $set = [];
    $params = [':id' => $project_id];

    if (array_key_exists('name', $data)) {
        $name = trim((string) $data['name']);
        if ($name === '') {
            return ['success' => false, 'error' => 'name cannot be empty'];
        }
        $set[] = 'name = :name';
        $params[':name'] = try_encrypt($name);
    }
    if (array_key_exists('lifecycle_stage', $data)) {
        $lifecycle = (string) $data['lifecycle_stage'];
        if (!in_array($lifecycle, [PROJECT_LIFECYCLE_DRAFT, PROJECT_LIFECYCLE_ACTIVE, PROJECT_LIFECYCLE_COMPLETED, PROJECT_LIFECYCLE_CLOSED], true)) {
            return ['success' => false, 'error' => 'invalid lifecycle_stage'];
        }
        $set[] = 'lifecycle_stage = :lifecycle_stage';
        $params[':lifecycle_stage'] = $lifecycle;
    }
    if (array_key_exists('center_id', $data) || array_key_exists('team_id', $data)) {
        $scope = project_resolve_scope([
            'center_id' => $data['center_id'] ?? $project['center_id'] ?? 0,
            'team_id'   => $data['team_id'] ?? $project['team_id'] ?? 0,
        ]);
        if ($scope['error'] !== null) {
            return ['success' => false, 'error' => $scope['error']];
        }
        $set[] = 'center_id = :center_id';
        $set[] = 'team_id = :team_id';
        $params[':center_id'] = $scope['center_id'] === null ? null : $scope['center_id'];
        $params[':team_id'] = $scope['team_id'] === null ? null : $scope['team_id'];
    }
    foreach (['business_owner', 'consultant', 'data_classification'] as $intField) {
        if (array_key_exists($intField, $data)) {
            $set[] = "`{$intField}` = :{$intField}";
            $params[":{$intField}"] = (int) $data[$intField];
        }
    }
    if (array_key_exists('due_date', $data)) {
        $set[] = 'due_date = :due_date';
        $params[':due_date'] = $data['due_date'] === '' ? null : (string) $data['due_date'];
    }

    // Security-intake fields (Phase 2): validate and merge into the UPDATE.
    $intake = project_intake_extract($data);
    if (!empty($intake['errors'])) {
        return ['success' => false, 'error' => implode('; ', $intake['errors'])];
    }
    $intakeSet = [];
    foreach ($intake['data'] as $intakeField => $intakeValue) {
        // business_owner/consultant/data_classification are already handled above.
        if (in_array($intakeField, ['business_owner', 'consultant', 'data_classification'], true)) {
            continue;
        }
        if (in_array($intakeField, ['project_owner', 'technical_owner'], true)) {
            $intakeValue = (int) $intakeValue > 0 ? (int) $intakeValue : null;
        }
        $intakeSet[] = "`{$intakeField}` = :{$intakeField}";
        $params[":{$intakeField}"] = $intakeValue;
    }
    $set = array_merge($set, $intakeSet);

    if (!$set) {
        return ['success' => false, 'error' => 'no fields to update'];
    }

    $db = db_open();
    $stmt = $db->prepare('UPDATE projects SET ' . implode(', ', $set) . ' WHERE value = :id');
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v, $v === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
    }
    $stmt->execute();
    db_close($db);

    // Recompute the deterministic security classification when intake factors change.
    project_reclassify($project_id);

    $message = 'Project "' . ($project['name'] ?? '') . '" (id ' . $project_id . ') was updated by username "' . ($_SESSION['user'] ?? '') . '".';
    write_log(project_audit_log_object_id($project_id), $user_id, $message, 'project');
    return ['success' => true, 'error' => null];
}

/**
 * Delete a project (cascades to its security assessments via FK).
 *
 * @param int $user_id
 * @param int $project_id
 * @return array{success:bool, error:string|null}
 */
function project_delete($user_id, $project_id)
{
    $user_id = (int) $user_id;
    $project_id = (int) $project_id;
    $project = project_get($project_id);
    if ($project === null) {
        return ['success' => false, 'error' => 'project not found'];
    }

    $db = db_open();
    $stmt = $db->prepare('DELETE FROM projects WHERE value = :id');
    $stmt->bindParam(':id', $project_id, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);

    $message = 'Project "' . ($project['name'] ?? '') . '" (id ' . $project_id . ') was deleted by username "' . ($_SESSION['user'] ?? '') . '".';
    write_log(project_audit_log_object_id($project_id), $user_id, $message, 'project');
    return ['success' => true, 'error' => null];
}

/**
 * Load one project security assessment.
 *
 * @param int $assessment_id
 * @return array|null
 */
function project_assessment_get($assessment_id)
{
    $assessment_id = (int) $assessment_id;
    if ($assessment_id <= 0) {
        return null;
    }
    $db = db_open();
    $stmt = $db->prepare('SELECT * FROM project_security_assessments WHERE id = :id');
    $stmt->bindParam(':id', $assessment_id, PDO::PARAM_INT);
    $stmt->execute();
    $assessment = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);
    return $assessment ?: null;
}

/**
 * List assessments for a project.
 *
 * @param int $project_id
 * @return array
 */
function project_assessment_list($project_id)
{
    $project_id = (int) $project_id;
    $db = db_open();
    $stmt = $db->prepare('SELECT * FROM project_security_assessments WHERE project_id = :project_id ORDER BY id DESC');
    $stmt->bindParam(':project_id', $project_id, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);
    return $rows;
}

/**
 * Create a project security assessment.
 *
 * @param int   $user_id
 * @param int   $project_id
 * @param array $data assessment_type, status, assessor_id, reviewer_id
 * @return array{id:int|null, error:string|null}
 */
function project_assessment_create($user_id, $project_id, array $data)
{
    $user_id = (int) $user_id;
    $project_id = (int) $project_id;
    if (project_get($project_id) === null) {
        return ['id' => null, 'error' => 'project not found'];
    }

    $type = (string) ($data['assessment_type'] ?? 'security');
    if ($type === '') {
        $type = 'security';
    }
    $status = (string) ($data['status'] ?? PROJECT_ASSESSMENT_STATUS_NOT_STARTED);
    if (!in_array($status, [
        PROJECT_ASSESSMENT_STATUS_NOT_STARTED,
        PROJECT_ASSESSMENT_STATUS_IN_ASSESSMENT,
        PROJECT_ASSESSMENT_STATUS_IN_REVIEW,
        PROJECT_ASSESSMENT_STATUS_APPROVED,
        PROJECT_ASSESSMENT_STATUS_REJECTED,
        PROJECT_ASSESSMENT_STATUS_CLOSED,
    ], true)) {
        $status = PROJECT_ASSESSMENT_STATUS_NOT_STARTED;
    }
    $assessor_id = isset($data['assessor_id']) ? (int) $data['assessor_id'] : $user_id;
    $reviewer_id = isset($data['reviewer_id']) ? (int) $data['reviewer_id'] : 0;
    $template_id = isset($data['template_id']) ? (int) $data['template_id'] : 0;
    if ($template_id > 0 && function_exists('project_assessment_template_get')
        && project_assessment_template_get($template_id) === null) {
        return ['id' => null, 'error' => 'template not found'];
    }

    $db = db_open();
    $stmt = $db->prepare(
        'INSERT INTO project_security_assessments (project_id, assessment_type, status, version, assessor_id, reviewer_id, template_id, started_at)
         VALUES (:project_id, :assessment_type, :status, 1, :assessor_id, :reviewer_id, :template_id, NOW())'
    );
    $stmt->bindParam(':project_id', $project_id, PDO::PARAM_INT);
    $stmt->bindParam(':assessment_type', $type);
    $stmt->bindParam(':status', $status);
    $stmt->bindParam(':assessor_id', $assessor_id, PDO::PARAM_INT);
    $stmt->bindValue(':reviewer_id', $reviewer_id > 0 ? $reviewer_id : null, $reviewer_id > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
    $stmt->bindValue(':template_id', $template_id > 0 ? $template_id : null, $template_id > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
    $stmt->execute();
    $id = (int) $db->lastInsertId();
    db_close($db);

    if ($id > 0) {
        $message = 'Project security assessment (id ' . $id . ') created for project ' . $project_id . ' by username "' . ($_SESSION['user'] ?? '') . '".';
        write_log(project_audit_log_object_id($project_id), $user_id, $message, 'project');
    }
    return ['id' => $id, 'error' => null];
}

/**
 * Whether an assessment status transition is allowed (Phase 1 set).
 *
 * @param string $from
 * @param string $to
 * @return bool
 */
function project_assessment_transition_allowed($from, $to)
{
    $transitions = $GLOBALS['PROJECT_ASSESSMENT_TRANSITIONS'] ?? [];
    return isset($transitions[$from]) && in_array($to, $transitions[$from], true);
}

/**
 * Update an assessment (metadata + guarded status transition).
 *
 * @param int   $user_id
 * @param int   $assessment_id
 * @param array $data
 * @return array{success:bool, error:string|null}
 */
function project_assessment_update($user_id, $assessment_id, array $data)
{
    $user_id = (int) $user_id;
    $assessment_id = (int) $assessment_id;
    $assessment = project_assessment_get($assessment_id);
    if ($assessment === null) {
        return ['success' => false, 'error' => 'assessment not found'];
    }

    $set = [];
    $params = [':id' => $assessment_id];

    if (array_key_exists('status', $data)) {
        $to = (string) $data['status'];
        if (!project_assessment_transition_allowed((string) $assessment['status'], $to)) {
            return ['success' => false, 'error' => 'invalid status transition ' . $assessment['status'] . ' -> ' . $to];
        }
        $set[] = 'status = :status';
        $params[':status'] = $to;
        if ($to === PROJECT_ASSESSMENT_STATUS_IN_ASSESSMENT && $assessment['started_at'] === null) {
            $set[] = 'started_at = NOW()';
        }
        if ($to === PROJECT_ASSESSMENT_STATUS_IN_REVIEW && $assessment['completed_at'] === null) {
            $set[] = 'completed_at = NOW()';
        }
        if ($to === PROJECT_ASSESSMENT_STATUS_APPROVED && $assessment['approved_at'] === null) {
            $set[] = 'approved_at = NOW()';
        }
        if ($to === PROJECT_ASSESSMENT_STATUS_CLOSED && $assessment['completed_at'] === null) {
            $set[] = 'completed_at = NOW()';
        }
    }
    if (array_key_exists('assessor_id', $data)) {
        $set[] = 'assessor_id = :assessor_id';
        $params[':assessor_id'] = (int) $data['assessor_id'];
    }
    if (array_key_exists('reviewer_id', $data)) {
        $set[] = 'reviewer_id = :reviewer_id';
        $params[':reviewer_id'] = (int) $data['reviewer_id'];
    }
    if (array_key_exists('assessment_type', $data)) {
        $set[] = 'assessment_type = :assessment_type';
        $params[':assessment_type'] = (string) $data['assessment_type'];
    }
    if (array_key_exists('template_id', $data)) {
        $templateId = (int) $data['template_id'];
        if ($templateId > 0 && function_exists('project_assessment_template_get')
            && project_assessment_template_get($templateId) === null) {
            return ['success' => false, 'error' => 'template not found'];
        }
        $set[] = 'template_id = :template_id';
        $params[':template_id'] = $templateId > 0 ? $templateId : null;
    }

    if (!$set) {
        return ['success' => false, 'error' => 'no fields to update'];
    }

    $db = db_open();
    $stmt = $db->prepare('UPDATE project_security_assessments SET ' . implode(', ', $set) . ' WHERE id = :id');
    foreach ($params as $k => $v) {
        if ($k === ':template_id' && $v === null) {
            $stmt->bindValue($k, null, PDO::PARAM_NULL);
        } else {
            $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
    }
    $stmt->execute();
    db_close($db);

    $message = 'Project security assessment (id ' . $assessment_id . ') updated by username "' . ($_SESSION['user'] ?? '') . '".';
    write_log(project_audit_log_object_id((int) $assessment['project_id']), $user_id, $message, 'project');
    return ['success' => true, 'error' => null];
}

/**
 * Submit an assessment for review (in_assessment -> in_review).
 * A not_started assessment is advanced to in_assessment first so the
 * transition set stays strict and auditable.
 *
 * @param int $user_id
 * @param int $assessment_id
 * @return array{success:bool, error:string|null}
 */
function project_assessment_submit($user_id, $assessment_id)
{
    $assessment = project_assessment_get($assessment_id);
    if ($assessment === null) {
        return ['success' => false, 'error' => 'assessment not found'];
    }
    $from = (string) $assessment['status'];
    if ($from === PROJECT_ASSESSMENT_STATUS_NOT_STARTED) {
        $started = project_assessment_update($user_id, $assessment_id, ['status' => PROJECT_ASSESSMENT_STATUS_IN_ASSESSMENT]);
        if (!($started['success'] ?? false)) {
            return $started;
        }
    }
    return project_assessment_update($user_id, $assessment_id, ['status' => PROJECT_ASSESSMENT_STATUS_IN_REVIEW]);
}

/**
 * Project Management listing — paginated, server-side filtered/sorted, with
 * resolved owner/team/center names (SQL-side LEFT JOINs; no N+1).
 *
 * Uses the canonical project scope model (project_scope_sql_filter). Sorting and
 * filters are allowlisted; all parameters are bound. Reuses the canonical
 * projects table and lifecycle — no parallel project domain.
 *
 * @param int    $user_id
 * @param array  $filters   lifecycle_stage, classification, project_type,
 *                          center_id, team_id, project_owner, search (project id)
 * @param int    $page      1-based page
 * @param int    $page_size capped at 500
 * @param string $sort      allowlisted sort field (value|name|lifecycle_stage|classification|planned_go_live|project_type|project_owner|team|center)
 * @param string $direction asc|desc
 * @return array{projects:array, total:int, page:int, page_size:int, pages:int}
 */
function project_list_management($user_id, array $filters = [], $page = 1, $page_size = 50, $sort = 'value', $direction = 'ASC')
{
    $user_id = (int) $user_id;
    $page = max(1, (int) $page);
    $page_size = max(1, (int) $page_size);
    if ($page_size > 500) {
        $page_size = 500;
    }
    $offset = ($page - 1) * $page_size;

    $where = [];
    $params = [];

    $scope = project_scope_sql_filter($user_id, 'p');
    if ($scope['sql'] !== '') {
        $where[] = $scope['sql'];
    }

    // Allowlisted string filters (bound).
    foreach (['lifecycle_stage' => 'p.lifecycle_stage', 'classification' => 'p.security_classification', 'project_type' => 'p.project_type'] as $key => $col) {
        if (isset($filters[$key]) && $filters[$key] !== '') {
            $where[] = "{$col} = :f_{$key}";
            $params[":f_{$key}"] = (string) $filters[$key];
        }
    }
    // Allowlisted integer filters (bound).
    foreach (['center_id' => 'p.center_id', 'team_id' => 'p.team_id', 'project_owner' => 'p.project_owner'] as $key => $col) {
        if (isset($filters[$key]) && $filters[$key] !== '') {
            $where[] = "{$col} = :f_{$key}";
            $params[":f_{$key}"] = (int) $filters[$key];
        }
    }
    if (!empty($filters['search'])) {
        // Project names are encrypted; search is matched against the project id only.
        $where[] = 'p.value = :f_search';
        $params[':f_search'] = (int) $filters['search'];
    }

    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    // Sort allowlist (client field -> canonical SQL expression).
    $allow = [
        'value'           => 'p.value',
        'name'            => 'p.name',
        'lifecycle_stage' => 'p.lifecycle_stage',
        'classification'  => 'p.security_classification',
        'planned_go_live' => 'p.planned_go_live',
        'project_type'    => 'p.project_type',
        'project_owner'   => 'po.name',
        'team'            => 'p.team_id',
        'center'          => 'p.center_id',
    ];
    $field = preg_replace('/[^A-Za-z0-9_.]/', '', (string) $sort);
    $canonical = $allow[$field] ?? 'p.value';
    $canonical = preg_replace('/[^A-Za-z0-9_.`]/', '', $canonical);
    $direction = strtoupper((string) $direction) === 'DESC' ? 'DESC' : 'ASC';

    $db = db_open();

    $stmt = $db->prepare("SELECT COUNT(*) FROM projects p {$whereSql}");
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->execute();
    $total = (int) $stmt->fetchColumn();

    $sql = "SELECT p.value AS id, p.name, p.lifecycle_stage, p.security_classification AS classification,
                   p.project_type, p.planned_go_live, p.center_id, p.team_id,
                   p.project_owner, p.technical_owner, p.business_owner, p.data_classification,
                   p.internet_exposure, p.criticality, p.third_party, p.cloud, p.ai_used, p.privileged_access,
                   p.status, p.due_date,
                   po.name AS project_owner_name, to2.name AS technical_owner_name, bo.name AS business_owner_name,
                   t.name AS team_name, c.name AS center_name
            FROM projects p
            LEFT JOIN `user` po ON po.value = p.project_owner
            LEFT JOIN `user` to2 ON to2.value = p.technical_owner
            LEFT JOIN `user` bo ON bo.value = p.business_owner
            LEFT JOIN team t ON t.value = p.team_id
            LEFT JOIN centers c ON c.id = p.center_id
            {$whereSql}
            ORDER BY {$canonical} {$direction}
            LIMIT {$page_size} OFFSET {$offset}";
    $stmt = $db->prepare($sql);
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->execute();
    $projects = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    foreach ($projects as &$project) {
        if (!empty($project['name'])) {
            $project['name'] = try_decrypt($project['name']);
        }
    }

    return [
        'projects'  => $projects,
        'total'     => $total,
        'page'      => $page,
        'page_size' => $page_size,
        'pages'     => $page_size > 0 ? (int) ceil($total / $page_size) : 0,
    ];
}