<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Project ↔ Risk relationship (P6 — Complete CE/Risk Integration).
 *
 * Reuses the canonical SimpleRisk Risk/Control/CE/Treatment engine. project_risks
 * stores only the relationship (project_id, risk_id, type) — never duplicated risk
 * data, scores, CE, controls, or treatments. The project layer READS canonical
 * stored values (risk_scoring, risk_control_effectiveness, mitigations);
 * it NEVER recomputes CE and never calls compute_ce_pipeline()/get_risk_scores().
 *
 * RBAC: project scope (project_in_user_scope) + risk scope (user_can_access_risk_in_scope).
 * Audit: canonical audit_log under the project object id (log_type 'project').
 */

require_once(realpath(__DIR__ . '/functions.php'));
require_once(realpath(__DIR__ . '/rbac_unified.php'));
require_once(realpath(__DIR__ . '/project_security.php'));

// Canonical risk-level rank (from risk_levels) — same mapping the app uses.
$GLOBALS['PROJECT_RISK_LEVEL_RANK'] = [
    'insignificant' => 0,
    'low'           => 1,
    'medium'        => 2,
    'high'          => 3,
    'very high'     => 4,
];

/**
 * Relationship type validation.
 *
 * @param string $type
 * @return bool
 */
function project_risk_type_valid($type)
{
    return in_array((string) $type, ['project_specific', 'linked', 'inherited'], true);
}

/**
 * Canonical production-ready risk creation via submit_risk() (same pattern as
 * Phase 3 project_assessment_generate_risks). Returns the new risk id.
 *
 * @param int   $user_id
 * @param int   $project_id
 * @param array $data subject (required), subject/risk metadata, owner, team
 * @return array{risk_id:int|null, error:string|null}
 */
function project_risk_submit_new($user_id, $project_id, array $data)
{
    $user_id = (int) $user_id;
    $project_id = (int) $project_id;
    $subject = trim((string) ($data['subject'] ?? ''));
    if ($subject === '') {
        return ['risk_id' => null, 'error' => 'subject is required'];
    }
    $project = project_get($project_id);
    if ($project === null) {
        return ['risk_id' => null, 'error' => 'project not found'];
    }
    $owner = (int) ($data['owner'] ?? 0) ?: (int) ($project['project_owner'] ?? 0) ?: (int) ($project['business_owner'] ?? 0);
    $teamId = (int) ($data['team_id'] ?? 0) ?: (int) ($project['team_id'] ?? 0);

    $referenceId = 'PRJ-' . $project_id . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
    $assessment = 'Project Security Risk (project #' . $project_id . ')';
    $notes = 'Created from Project Management for project #' . $project_id . '.' . (string) ($data['notes'] ?? '');

    $riskId = submit_risk(
        'new',
        $subject,
        $referenceId,
        0, '', '', 0, 0,
        $teamId, '',
        $owner,
        $assessment,
        $notes,
        $project_id,
        $user_id,
        false,
        [],
        [],
        [],
        '',
        true,
        [],
        0,
        'RISK_BASED',
        'LI_BASED',
        0
    );
    if (!is_numeric($riskId) || (int) $riskId <= 0) {
        return ['risk_id' => null, 'error' => 'failed to create risk'];
    }
    $riskId = (int) $riskId;

    // Initialize the canonical classic scoring row so the Risk Management page can
    // persist inherent L/I edits (a risk without a risk_scoring row cannot be updated
    // by update_risk_scoring). Same pattern as Phase 3 risk generation.
    $baseline = $GLOBALS['PROJECT_CLASSIFICATION_RISK_BASELINE'] ?? [];
    $tier = strtolower((string) ($project['security_classification'] ?? 'low'));
    $defaultLi = $baseline[$tier] ?? ['likelihood' => 2, 'impact' => 2];
    $likelihood = (int) ($data['likelihood'] ?? 0);
    $impact = (int) ($data['impact'] ?? 0);
    if ($likelihood < 1 || $likelihood > 10) {
        $likelihood = (int) ($defaultLi['likelihood'] ?? 2);
    }
    if ($impact < 1 || $impact > 10) {
        $impact = (int) ($defaultLi['impact'] ?? 2);
    }
    if (function_exists('submit_risk_scoring')) {
        submit_risk_scoring($riskId, 1, $likelihood, $impact);
    }
    // Initialize the canonical LI scoring context (current = target = inherent) so the
    // Risk/CE engine (compute_ce_pipeline / risk_version_compute_li_scores) can recompute
    // current/target risk when controls change — matching production RISK_BASED risks.
    $db2 = db_open();
    $db2->exec(
        'UPDATE risk_scoring SET current_likelihood = ' . (int) $likelihood . ', current_impact = ' . (int) $impact .
        ', target_likelihood = ' . (int) $likelihood . ', target_impact = ' . (int) $impact .
        ' WHERE id = ' . (int) $riskId
    );
    db_close($db2);
    return ['risk_id' => $riskId, 'error' => null];
}

/**
 * Audit a project-risk event (canonical audit_log under the project object id).
 *
 * @param int    $project_id
 * @param int    $user_id
 * @param string $action  created|linked|unlinked
 * @param int    $risk_id
 * @return void
 */
function project_risk_audit($project_id, $user_id, $action, $risk_id)
{
    $message = 'Project risk ' . $action . ' (risk_id ' . (int) $risk_id . ') by username "' . ($_SESSION['user'] ?? '') . '".';
    write_log(project_audit_log_object_id((int) $project_id), (int) $user_id, $message, 'project');
}

/**
 * Link an existing risk to a project. Duplicate-proof (UNIQUE + app check).
 * Unlinking/linking never modifies the risk itself.
 *
 * @param int    $user_id
 * @param int    $project_id
 * @param int    $risk_id
 * @param string $type project_specific|linked|inherited
 * @return array{id:int|null, error:string|null, duplicate:bool}
 */
function project_risk_link($user_id, $project_id, $risk_id, $type = 'linked')
{
    $user_id = (int) $user_id;
    $project_id = (int) $project_id;
    $risk_id = (int) $risk_id;

    $project = project_get($project_id);
    if ($project === null) {
        return ['id' => null, 'error' => 'project not found', 'duplicate' => false];
    }
    if (!project_in_user_scope($user_id, $project)) {
        return ['id' => null, 'error' => 'project out of user scope', 'duplicate' => false];
    }
    if ($risk_id <= 0) {
        return ['id' => null, 'error' => 'invalid risk_id', 'duplicate' => false];
    }
    if (!project_risk_type_valid($type)) {
        return ['id' => null, 'error' => 'invalid relationship_type', 'duplicate' => false];
    }
    // Risk must exist and be within the user's risk scope (RBAC).
    if (!user_can_access_risk_in_scope($user_id, $risk_id)) {
        return ['id' => null, 'error' => 'risk out of user scope', 'duplicate' => false];
    }

    $db = db_open();
    // Duplicate prevention (application-level).
    $stmt = $db->prepare('SELECT id FROM project_risks WHERE project_id = :pid AND risk_id = :rid LIMIT 1');
    $stmt->bindParam(':pid', $project_id, PDO::PARAM_INT);
    $stmt->bindParam(':rid', $risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $existing = (int) $stmt->fetchColumn();
    if ($existing > 0) {
        db_close($db);
        return ['id' => $existing, 'error' => 'This risk is already linked to the project.', 'duplicate' => true];
    }

    try {
        $stmt = $db->prepare(
            'INSERT INTO project_risks (project_id, risk_id, relationship_type, is_primary, created_by)
             VALUES (:pid, :rid, :type, 0, :by)'
        );
        $stmt->bindParam(':pid', $project_id, PDO::PARAM_INT);
        $stmt->bindParam(':rid', $risk_id, PDO::PARAM_INT);
        $stmt->bindParam(':type', $type);
        $stmt->bindParam(':by', $user_id, PDO::PARAM_INT);
        $stmt->execute();
        $id = (int) $db->lastInsertId();
    } catch (Throwable $e) {
        $id = 0;
    }
    db_close($db);

    if ($id > 0) {
        project_risk_audit($project_id, $user_id, 'linked', $risk_id);
    }
    return ['id' => $id > 0 ? $id : null, 'error' => null, 'duplicate' => false];
}

/**
 * Create a Security Risk for the project (canonical engine) and link it.
 *
 * @param int   $user_id
 * @param int   $project_id
 * @param array $data subject + optional risk fields
 * @return array{project_risk_id:int|null, risk_id:int|null, error:string|null}
 */
function project_risk_create($user_id, $project_id, array $data)
{
    $user_id = (int) $user_id;
    $project_id = (int) $project_id;

    $project = project_get($project_id);
    if ($project === null) {
        return ['project_risk_id' => null, 'risk_id' => null, 'error' => 'project not found'];
    }
    if (!project_in_user_scope($user_id, $project)) {
        return ['project_risk_id' => null, 'risk_id' => null, 'error' => 'project out of user scope'];
    }

    $created = project_risk_submit_new($user_id, $project_id, $data);
    if ($created['error'] !== null || ($created['risk_id'] ?? 0) <= 0) {
        return ['project_risk_id' => null, 'risk_id' => null, 'error' => $created['error'] ?? 'failed to create risk'];
    }
    $riskId = (int) $created['risk_id'];

    // Link as the primary project-specific risk of this project.
    $link = project_risk_link($user_id, $project_id, $riskId, 'project_specific');
    if (($link['error'] ?? null) !== null) {
        return ['project_risk_id' => null, 'risk_id' => $riskId, 'error' => $link['error']];
    }
    project_risk_audit($project_id, $user_id, 'created', $riskId);
    return ['project_risk_id' => $link['id'], 'risk_id' => $riskId, 'error' => null];
}

/**
 * Unlink a risk from a project. Only removes the relationship; the risk remains
 * in Risk Management untouched.
 *
 * @param int $user_id
 * @param int $project_id
 * @param int $risk_id
 * @return array{success:bool, error:string|null}
 */
function project_risk_unlink($user_id, $project_id, $risk_id)
{
    $user_id = (int) $user_id;
    $project_id = (int) $project_id;
    $risk_id = (int) $risk_id;

    $project = project_get($project_id);
    if ($project === null) {
        return ['success' => false, 'error' => 'project not found'];
    }
    if (!project_in_user_scope($user_id, $project)) {
        return ['success' => false, 'error' => 'project out of user scope'];
    }

    $db = db_open();
    $stmt = $db->prepare('SELECT id FROM project_risks WHERE project_id = :pid AND risk_id = :rid LIMIT 1');
    $stmt->bindParam(':pid', $project_id, PDO::PARAM_INT);
    $stmt->bindParam(':rid', $risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $id = (int) $stmt->fetchColumn();
    if ($id <= 0) {
        db_close($db);
        return ['success' => false, 'error' => 'risk is not linked to this project'];
    }
    $stmt = $db->prepare('DELETE FROM project_risks WHERE id = :id');
    $stmt->bindParam(':id', $id, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);

    project_risk_audit($project_id, $user_id, 'unlinked', $risk_id);
    return ['success' => true, 'error' => null];
}

/**
 * Build the batched project-risk listing (SQL-side; no N+1).
 *
 * @param int   $user_id
 * @param int   $project_id
 * @param array $filters risk_level, status, treatment_status
 * @return array{risks:array, total:int}
 */
function project_risk_list($user_id, $project_id, array $filters = [])
{
    $user_id = (int) $user_id;
    $project_id = (int) $project_id;

    $project = project_get($project_id);
    if ($project === null || !project_in_user_scope($user_id, $project)) {
        return ['risks' => [], 'total' => 0];
    }

    $rank = $GLOBALS['PROJECT_RISK_LEVEL_RANK'] ?? [];
    $where = ['pr.project_id = :pid'];
    $params = [':pid' => $project_id];

    if (!empty($filters['risk_level'])) {
        $where[] = 'rs.current_risk >= (SELECT rl.value FROM risk_levels rl WHERE rl.name = :f_level ORDER BY rl.value DESC LIMIT 1)';
        $params[':f_level'] = (string) $filters['risk_level'];
    }
    if (!empty($filters['status'])) {
        $where[] = 'r.status = :f_status';
        $params[':f_status'] = (string) $filters['status'];
    }
    if (!empty($filters['treatment_status'])) {
        $where[] = 'm.treatment_status = :f_mit_status';
        $params[':f_mit_status'] = (string) $filters['treatment_status'];
    }

    $db = db_open();
    $whereSql = 'WHERE ' . implode(' AND ', $where);
    $sql = "SELECT pr.id AS relationship_id, pr.relationship_type, pr.is_primary, pr.created_at AS linked_at,
                   r.id AS risk_id, r.subject, r.status, r.owner, r.team_id, r.center_id,
                   u.name AS owner_name, t.name AS team_name,
                   rs.calculated_risk AS inherent_risk, rs.current_risk, rs.target_risk,
                   rs.product_l, rs.product_i, rs.ce_l_target, rs.ce_i_target,
                   r.ce_total_l, r.ce_total_i,
                   m.treatment_strategy, m.treatment_status, m.treatment_owner, m.treatment_due_date,
                   mu.name AS treatment_owner_name,
                   (SELECT COUNT(*) FROM risk_control_effectiveness rce WHERE rce.risk_id = r.id AND rce.status = 'current') AS current_controls,
                   (SELECT COUNT(*) FROM risk_control_effectiveness rce WHERE rce.risk_id = r.id AND rce.status = 'planned') AS planned_controls
            FROM project_risks pr
            INNER JOIN risks r ON r.id = pr.risk_id
            LEFT JOIN `user` u ON u.value = r.owner
            LEFT JOIN team t ON t.value = r.team_id
            LEFT JOIN risk_scoring rs ON rs.id = r.id
            LEFT JOIN (SELECT m1.* FROM mitigations m1 JOIN (SELECT risk_id, MAX(id) mid FROM mitigations GROUP BY risk_id) m2 ON m2.mid = m1.id) m ON m.risk_id = r.id
            LEFT JOIN `user` mu ON mu.value = m.treatment_owner
            {$whereSql}
            ORDER BY r.id ASC";
    $stmt = $db->prepare($sql);
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Batch-load controls + treatments (two queries, not per-risk).
    $riskIds = [];
    foreach ($rows as $row) {
        $riskIds[] = (int) $row['risk_id'];
    }
    $controls = [];
    if ($riskIds) {
        $in = implode(',', array_map('intval', array_unique($riskIds)));
        $stmt = $db->query(
            "SELECT rce.risk_id, rce.control_id, rce.status, rce.lifecycle_status, rce.ce_operating_percent, rce.ce_target_percent,
                    fc.short_name, fc.long_name
             FROM risk_control_effectiveness rce
             LEFT JOIN framework_controls fc ON fc.id = rce.control_id
             WHERE rce.risk_id IN ({$in})
             ORDER BY rce.risk_id, rce.control_id"
        );
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $ctl) {
            $controls[(int) $ctl['risk_id']][] = $ctl;
        }
    }
    db_close($db);

    $risks = [];
    foreach ($rows as $row) {
        $riskId = (int) $row['risk_id'];
        $currentCeL = null;
        $currentCeI = null;
        $targetCeL = null;
        $targetCeI = null;
        if (isset($row['ce_total_l']) && $row['ce_total_l'] !== null) {
            $currentCeL = round((float) $row['ce_total_l'], 1);
        } elseif (isset($row['product_l']) && $row['product_l'] !== null) {
            $currentCeL = round((1 - (float) $row['product_l']) * 100, 1);
        }
        if (isset($row['ce_total_i']) && $row['ce_total_i'] !== null) {
            $currentCeI = round((float) $row['ce_total_i'], 1);
        } elseif (isset($row['product_i']) && $row['product_i'] !== null) {
            $currentCeI = round((1 - (float) $row['product_i']) * 100, 1);
        }
        if (isset($row['ce_l_target']) && $row['ce_l_target'] !== null) {
            $targetCeL = round((float) $row['ce_l_target'] * 100, 1);
        }
        if (isset($row['ce_i_target']) && $row['ce_i_target'] !== null) {
            $targetCeI = round((float) $row['ce_i_target'] * 100, 1);
        }

        $currentLevel = '';
        if (isset($row['current_risk']) && $row['current_risk'] !== null) {
            $currentLevel = strtolower((string) map_score_to_level((string) $row['current_risk']));
        }
        $targetLevel = '';
        if (isset($row['target_risk']) && $row['target_risk'] !== null) {
            $targetLevel = strtolower((string) map_score_to_level((string) $row['target_risk']));
        }

        $risks[] = [
            'relationship_id'   => (int) $row['relationship_id'],
            'relationship_type' => (string) $row['relationship_type'],
            'is_primary'        => (int) $row['is_primary'],
            'risk_id'           => $riskId,
            'subject'           => $row['subject'] ? (string) try_decrypt((string) $row['subject']) : '',
            'status'            => (string) ($row['status'] ?? ''),
            'owner'             => (int) ($row['owner'] ?? 0),
            'owner_name'        => (string) ($row['owner_name'] ?? ''),
            'team_name'         => (string) ($row['team_name'] ?? ''),
            'inherent_risk'     => isset($row['inherent_risk']) ? (float) $row['inherent_risk'] : null,
            'current_risk'      => isset($row['current_risk']) ? (float) $row['current_risk'] : null,
            'target_risk'       => isset($row['target_risk']) ? (float) $row['target_risk'] : null,
            'current_risk_level' => $currentLevel,
            'target_risk_level'  => $targetLevel,
            'current_ce_l'      => $currentCeL,
            'current_ce_i'      => $currentCeI,
            'target_ce_l'       => $targetCeL,
            'target_ce_i'       => $targetCeI,
            'current_controls'  => (int) ($row['current_controls'] ?? 0),
            'planned_controls'  => (int) ($row['planned_controls'] ?? 0),
            'controls'          => $controls[$riskId] ?? [],
            'treatment_strategy' => (string) ($row['treatment_strategy'] ?? ''),
            'treatment_status'   => (string) ($row['treatment_status'] ?? ''),
            'treatment_owner'    => (int) ($row['treatment_owner'] ?? 0),
            'treatment_owner_name' => (string) ($row['treatment_owner_name'] ?? ''),
            'treatment_due_date' => (string) ($row['treatment_due_date'] ?? ''),
        ];
    }

    return ['risks' => $risks, 'total' => count($risks)];
}

/**
 * Single project-risk detail (same batched reader, filtered to one risk).
 *
 * @param int $user_id
 * @param int $project_id
 * @param int $risk_id
 * @return array|null
 */
function project_risk_get($user_id, $project_id, $risk_id)
{
    $list = project_risk_list($user_id, (int) $project_id, []);
    foreach ($list['risks'] as $row) {
        if ((int) $row['risk_id'] === (int) $risk_id) {
            return $row;
        }
    }
    return null;
}

/**
 * Scope-aware owner candidates for the project-risk form.
 *
 * @param int $user_id
 * @return array list of ['id'=>int,'name'=>string]
 */
function project_risk_owner_options($user_id)
{
    $user_id = (int) $user_id;
    $isGlobal = false;
    $teamIds = [];
    $centerIds = [];
    foreach (rbac_unified_load_user_scopes($user_id) as $s) {
        $t = $s['scope_type'] ?? '';
        if ($t === 'GLOBAL') {
            $isGlobal = true;
        } elseif ($t === 'TEAM') {
            $teamIds[] = (int) ($s['team_id'] ?? 0);
        } elseif ($t === 'CENTER') {
            $centerIds[] = (int) ($s['center_id'] ?? 0);
        }
    }
    $db = db_open();
    if ($isGlobal) {
        $stmt = $db->query("SELECT DISTINCT u.value AS id, u.name FROM `user` u JOIN role_scopes rs ON rs.user_id = u.value ORDER BY u.name ASC");
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $clauses = [];
        if ($teamIds) {
            $clauses[] = "(rs.scope_type = 'TEAM' AND rs.team_id IN (" . implode(',', array_map('intval', array_unique($teamIds))) . "))";
        }
        if ($centerIds) {
            $clauses[] = "(rs.scope_type = 'CENTER' AND rs.center_id IN (" . implode(',', array_map('intval', array_unique($centerIds))) . "))";
        }
        $rows = [];
        if ($clauses) {
            $stmt = $db->prepare("SELECT DISTINCT u.value AS id, u.name FROM `user` u JOIN role_scopes rs ON rs.user_id = u.value WHERE " . implode(' OR ', $clauses) . " ORDER BY u.name ASC");
            $stmt->execute();
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
    }
    db_close($db);
    return $rows;
}

/**
 * Initialize / repair the canonical CE scoring context for a project-linked risk so the
 * Risk/CE engine can recompute current/target risk when controls change.
 *
 * For every risk linked to the project: ensure a risk_scoring row exists (classic L/I,
 * baseline when absent), set risk_mode=RISK_BASED (LI scorable), and seed the current/
 * target L/I from the classic inherent values. Reads/writes only scoring-context columns
 * on existing risk rows — never CE results or control data.
 *
 * @param int $user_id
 * @param int $project_id
 * @return array{repaired:int, errors:array}
 */
function project_risk_repair_ce_context($user_id, $project_id)
{
    $user_id = (int) $user_id;
    $project_id = (int) $project_id;
    $project = project_get($project_id);
    if ($project === null || !project_in_user_scope($user_id, $project)) {
        return ['repaired' => 0, 'errors' => ['project out of user scope']];
    }
    $tier = strtolower((string) ($project['security_classification'] ?? 'low'));
    $baseline = $GLOBALS['PROJECT_CLASSIFICATION_RISK_BASELINE'] ?? [];
    $defaultLi = $baseline[$tier] ?? ['likelihood' => 2, 'impact' => 2];

    $db = db_open();
    $stmt = $db->prepare(
        'SELECT pr.risk_id FROM project_risks pr INNER JOIN risks r ON r.id = pr.risk_id WHERE pr.project_id = :pid'
    );
    $stmt->bindParam(':pid', $project_id, PDO::PARAM_INT);
    $stmt->execute();
    $riskIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN, 0));

    $errors = [];
    $repaired = 0;
    foreach ($riskIds as $riskId) {
        try {
            $row = $db->query('SELECT CLASSIC_likelihood, CLASSIC_impact, current_likelihood, current_impact FROM risk_scoring WHERE id = ' . $riskId)->fetch(PDO::FETCH_ASSOC);
            $likelihood = (int) ($row ? ($row['current_likelihood'] ?: $row['CLASSIC_likelihood']) : 0);
            $impact = (int) ($row ? ($row['current_impact'] ?: $row['CLASSIC_impact']) : 0);
            if ($likelihood < 1 || $likelihood > 10) {
                $likelihood = (int) ($defaultLi['likelihood'] ?? 2);
            }
            if ($impact < 1 || $impact > 10) {
                $impact = (int) ($defaultLi['impact'] ?? 2);
            }
            if (!is_array($row)) {
                // No scoring row: create one (canonical classic).
                if (function_exists('submit_risk_scoring')) {
                    submit_risk_scoring($riskId, 1, $likelihood, $impact);
                }
            }
            $db->exec('UPDATE risk_scoring SET current_likelihood = ' . (int) $likelihood . ', current_impact = ' . (int) $impact . ', target_likelihood = ' . (int) $likelihood . ', target_impact = ' . (int) $impact . ' WHERE id = ' . (int) $riskId);
            $db->exec('UPDATE risks SET risk_mode = "RISK_BASED" WHERE id = ' . (int) $riskId);
            $repaired++;
        } catch (Throwable $e) {
            $errors[] = 'risk ' . $riskId . ': ' . $e->getMessage();
        }
    }
    db_close($db);
    return ['repaired' => $repaired, 'errors' => $errors];
}

/**
 * Server-side search of linkable risks within the user's risk scope (no full load).
 *
 * @param int    $user_id
 * @param int    $project_id
 * @param string $term search by risk id or subject
 * @param int    $limit
 * @return array
 */
function project_risk_search($user_id, $project_id, $term = '', $limit = 20)
{
    $user_id = (int) $user_id;
    $project_id = (int) $project_id;
    $project = project_get($project_id);
    if ($project === null || !project_in_user_scope($user_id, $project)) {
        return [];
    }

    $scope = get_risk_scope_query_fragment($user_id, 'r');
    $where = [$scope['condition'] === '1=1' ? '1=1' : '(' . $scope['condition'] . ')'];
    $params = [];

    $term = trim((string) $term);
    if (is_numeric($term)) {
        $where[] = 'r.id = :term';
        $params[':term'] = (int) $term;
    } elseif ($term !== '') {
        // Subjects are stored encrypted; exact-encrypted matching is unsupported — limit to id search.
        $where[] = '1=0';
    }

    // Exclude already-linked risks.
    $where[] = 'r.id NOT IN (SELECT pr.risk_id FROM project_risks pr WHERE pr.project_id = :pid)';
    $params[':pid'] = $project_id;

    $db = db_open();
    $sql = "SELECT r.id AS risk_id, r.subject, r.status, r.owner, u.name AS owner_name
            FROM risks r LEFT JOIN `user` u ON u.value = r.owner
            WHERE " . implode(' AND ', $where) . "
            ORDER BY r.id ASC LIMIT " . max(1, (int) $limit);
    $stmt = $db->prepare($sql);
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    foreach ($rows as &$row) {
        $row['subject'] = $row['subject'] ? (string) try_decrypt((string) $row['subject']) : '';
    }
    return $rows;
}