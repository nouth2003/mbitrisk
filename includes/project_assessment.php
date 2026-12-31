<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Project Security Assessment (Phase 3).
 *
 * Assessment templates -> project risks -> Governance controls.
 *
 * Architectural rules honored:
 *   - NO second control library: template items map to framework_controls via
 *     framework_control_mappings (and control_number fallback).
 *   - NO second risk model: generated risks use the canonical submit_risk() +
 *     submit_risk_scoring() on the existing `risks`/`risk_scoring` tables.
 *   - Control assignment reuses the CE planned-control mechanism
 *     (risk_control_effectiveness.status='planned') — assignment only, no CE
 *     computation here.
 *   - Profiles are configurable lookup data, not hardcoded.
 */

require_once(realpath(__DIR__ . '/functions.php'));
require_once(realpath(__DIR__ . '/project_security.php'));
require_once(realpath(__DIR__ . '/project_intake.php'));

// Baseline likelihood/impact per security classification tier (used when a
// template item does not specify defaults). Deterministic.
$GLOBALS['PROJECT_CLASSIFICATION_RISK_BASELINE'] = [
    'low'      => ['likelihood' => 2, 'impact' => 2],
    'medium'   => ['likelihood' => 4, 'impact' => 4],
    'high'     => ['likelihood' => 6, 'impact' => 6],
    'critical' => ['likelihood' => 8, 'impact' => 8],
];

/**
 * List enabled security profiles.
 *
 * @return array
 */
function project_profiles_list()
{
    $db = db_open();
    $stmt = $db->query('SELECT code, name, description FROM project_security_profiles WHERE enabled = 1 ORDER BY id ASC');
    $profiles = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);
    return $profiles;
}

/**
 * Validate a set of profile codes against the profile lookup.
 *
 * @param array $codes
 * @return array{valid:array, invalid:array}
 */
function project_profiles_validate(array $codes)
{
    $codes = array_values(array_unique(array_filter(array_map('strval', $codes))));
    $db = db_open();
    $stmt = $db->prepare('SELECT code FROM project_security_profiles WHERE enabled = 1');
    $stmt->execute();
    $validCodes = $stmt->fetchAll(PDO::FETCH_COLUMN, 0);
    db_close($db);
    return [
        'valid'   => array_values(array_intersect($codes, $validCodes)),
        'invalid' => array_values(array_diff($codes, $validCodes)),
    ];
}

/**
 * Get a project's profile codes.
 *
 * @param int $project_id
 * @return string[]
 */
function project_get_profiles($project_id)
{
    $project_id = (int) $project_id;
    $db = db_open();
    $stmt = $db->prepare('SELECT profile_code FROM project_security_profile_links WHERE project_id = :project_id ORDER BY profile_code ASC');
    $stmt->bindParam(':project_id', $project_id, PDO::PARAM_INT);
    $stmt->execute();
    $profiles = $stmt->fetchAll(PDO::FETCH_COLUMN, 0);
    db_close($db);
    return $profiles;
}

/**
 * Replace a project's profile set.
 *
 * @param int   $project_id
 * @param array $codes
 * @return array{success:bool, error:string|null}
 */
function project_set_profiles($project_id, array $codes)
{
    $project_id = (int) $project_id;
    if (project_get($project_id) === null) {
        return ['success' => false, 'error' => 'project not found'];
    }
    $validation = project_profiles_validate($codes);
    if (!empty($validation['invalid'])) {
        return ['success' => false, 'error' => 'invalid profile codes: ' . implode(', ', $validation['invalid'])];
    }

    $db = db_open();
    $stmt = $db->prepare('DELETE FROM project_security_profile_links WHERE project_id = :project_id');
    $stmt->bindParam(':project_id', $project_id, PDO::PARAM_INT);
    $stmt->execute();
    $insert = $db->prepare('INSERT INTO project_security_profile_links (project_id, profile_code) VALUES (:project_id, :code)');
    foreach ($validation['valid'] as $code) {
        $insert->bindParam(':project_id', $project_id, PDO::PARAM_INT);
        $insert->bindParam(':code', $code);
        $insert->execute();
    }
    db_close($db);
    return ['success' => true, 'error' => null];
}

/**
 * List assessment templates (optionally only enabled).
 *
 * @param bool $enabledOnly
 * @return array
 */
function project_assessment_templates_list($enabledOnly = true)
{
    $db = db_open();
    $sql = 'SELECT id, code, name, description, enabled, version, created_by, created_at FROM project_assessment_templates';
    if ($enabledOnly) {
        $sql .= ' WHERE enabled = 1';
    }
    $sql .= ' ORDER BY name ASC';
    $templates = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);
    return $templates;
}

/**
 * Load a template with its items.
 *
 * @param int $template_id
 * @return array|null
 */
function project_assessment_template_get($template_id)
{
    $template_id = (int) $template_id;
    $db = db_open();
    $stmt = $db->prepare('SELECT id, code, name, description, enabled, version FROM project_assessment_templates WHERE id = :id');
    $stmt->bindParam(':id', $template_id, PDO::PARAM_INT);
    $stmt->execute();
    $template = $stmt->fetch(PDO::FETCH_ASSOC);
    if (empty($template)) {
        db_close($db);
        return null;
    }
    $stmt = $db->prepare(
        'SELECT id, item_type, title, description, profile, framework_id, control_reference,
                default_likelihood, default_impact, severity, sort_order
         FROM project_assessment_template_items WHERE template_id = :template_id ORDER BY sort_order ASC, id ASC'
    );
    $stmt->bindParam(':template_id', $template_id, PDO::PARAM_INT);
    $stmt->execute();
    $template['items'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);
    return $template;
}

/**
 * Set (or clear) the template on an assessment.
 *
 * @param int         $user_id
 * @param int         $assessment_id
 * @param int|null    $template_id null to clear
 * @return array{success:bool, error:string|null}
 */
function project_assessment_set_template($user_id, $assessment_id, $template_id)
{
    $user_id = (int) $user_id;
    $assessment_id = (int) $assessment_id;
    $template_id = $template_id === null ? null : (int) $template_id;

    $assessment = project_assessment_get($assessment_id);
    if ($assessment === null) {
        return ['success' => false, 'error' => 'assessment not found'];
    }
    if ($template_id !== null && project_assessment_template_get($template_id) === null) {
        return ['success' => false, 'error' => 'template not found'];
    }

    $db = db_open();
    $stmt = $db->prepare('UPDATE project_security_assessments SET template_id = :template_id WHERE id = :id');
    $stmt->bindValue(':template_id', $template_id, $template_id === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
    $stmt->bindParam(':id', $assessment_id, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);

    $message = 'Assessment ' . $assessment_id . ' template set to "' . ($template_id ?? 'none') . '" by username "' . ($_SESSION['user'] ?? '') . '".';
    write_log(project_audit_log_object_id((int) $assessment['project_id']), $user_id, $message, 'project');
    return ['success' => true, 'error' => null];
}

/**
 * Resolve a Governance control for a template item.
 *
 * Primary: framework_control_mappings (framework + reference_name).
 * Fallback: framework_controls.control_number.
 *
 * @param int|null    $framework_id
 * @param string|null $control_reference
 * @return int|null
 */
function project_assessment_resolve_control($framework_id, $control_reference)
{
    $framework_id = (int) $framework_id;
    $control_reference = trim((string) $control_reference);
    if ($framework_id <= 0 || $control_reference === '') {
        return null;
    }

    $db = db_open();
    if (function_exists('table_exists') && table_exists('framework_control_mappings')) {
        $stmt = $db->prepare(
            'SELECT control_id FROM framework_control_mappings
             WHERE framework = :framework_id AND reference_name = :ref
             ORDER BY control_id ASC LIMIT 1'
        );
        $stmt->bindParam(':framework_id', $framework_id, PDO::PARAM_INT);
        $stmt->bindParam(':ref', $control_reference);
        $stmt->execute();
        $controlId = (int) $stmt->fetchColumn();
        if ($controlId > 0) {
            db_close($db);
            return $controlId;
        }
    }

    if (function_exists('table_exists') && table_exists('framework_controls')) {
        $stmt = $db->prepare('SELECT id FROM framework_controls WHERE control_number = :ref AND deleted = 0 ORDER BY id ASC LIMIT 1');
        $stmt->bindParam(':ref', $control_reference);
        $stmt->execute();
        $controlId = (int) $stmt->fetchColumn();
        db_close($db);
        return $controlId > 0 ? $controlId : null;
    }

    db_close($db);
    return null;
}

/**
 * Assign a Governance control to a risk as a PLANNED control (CE target).
 * Idempotent (UNIQUE risk_id, control_id, status).
 *
 * @param int $risk_id
 * @param int $control_id
 * @return bool
 */
function project_assessment_assign_control($risk_id, $control_id)
{
    $risk_id = (int) $risk_id;
    $control_id = (int) $control_id;
    if ($risk_id <= 0 || $control_id <= 0) {
        return false;
    }

    $db = db_open();
    $stmt = $db->prepare(
        "INSERT INTO risk_control_effectiveness
            (risk_id, control_id, effectiveness_likelihood, effectiveness_impact, status, lifecycle_status, ce_source)
         VALUES (:risk_id, :control_id, 0, 0, 'planned', 'draft', 'manual')
         ON DUPLICATE KEY UPDATE control_id = control_id"
    );
    $stmt->bindParam(':risk_id', $risk_id, PDO::PARAM_INT);
    $stmt->bindParam(':control_id', $control_id, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);
    return true;
}

/**
 * Determine the likelihood/impact for a generated risk.
 *
 * @param array $item      template item
 * @param string $tier     project security classification
 * @return array{likelihood:int, impact:int}
 */
function project_assessment_risk_li(array $item, $tier)
{
    $likelihood = (int) ($item['default_likelihood'] ?? 0);
    $impact = (int) ($item['default_impact'] ?? 0);
    $baseline = $GLOBALS['PROJECT_CLASSIFICATION_RISK_BASELINE'][$tier] ?? $GLOBALS['PROJECT_CLASSIFICATION_RISK_BASELINE']['low'];

    if ($likelihood < 1 || $likelihood > 10) {
        $likelihood = (int) $baseline['likelihood'];
    }
    if ($impact < 1 || $impact > 10) {
        $impact = (int) $baseline['impact'];
    }
    return ['likelihood' => $likelihood, 'impact' => $impact];
}

/**
 * Generate risks for an assessment from its template, honoring the project's
 * profiles. Idempotent: one risk per template item per assessment.
 *
 * @param int $user_id
 * @param int $assessment_id
 * @return array{created:int, existing:int, unresolved:int, risk_ids:int[]}
 */
function project_assessment_generate_risks($user_id, $assessment_id)
{
    $user_id = (int) $user_id;
    $assessment_id = (int) $assessment_id;

    $assessment = project_assessment_get($assessment_id);
    if ($assessment === null) {
        return ['created' => 0, 'existing' => 0, 'unresolved' => 0, 'risk_ids' => [], 'error' => 'assessment not found'];
    }
    $project = project_get((int) $assessment['project_id']);
    if ($project === null) {
        return ['created' => 0, 'existing' => 0, 'unresolved' => 0, 'risk_ids' => [], 'error' => 'project not found'];
    }
    $template_id = (int) ($assessment['template_id'] ?? 0);
    if ($template_id <= 0) {
        return ['created' => 0, 'existing' => 0, 'unresolved' => 0, 'risk_ids' => [], 'error' => 'assessment has no template'];
    }
    $template = project_assessment_template_get($template_id);
    if ($template === null) {
        return ['created' => 0, 'existing' => 0, 'unresolved' => 0, 'risk_ids' => [], 'error' => 'template not found'];
    }

    $projectProfiles = project_get_profiles((int) $project['value']);
    $tier = (string) ($project['security_classification'] ?? 'low');

    $db = db_open();
    $stmt = $db->prepare('SELECT template_item_id FROM project_assessment_to_risks WHERE assessment_id = :assessment_id');
    $stmt->bindParam(':assessment_id', $assessment_id, PDO::PARAM_INT);
    $stmt->execute();
    $alreadyGenerated = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN, 0));

    $created = 0;
    $existing = 0;
    $unresolved = 0;
    $riskIds = [];

    foreach ($template['items'] as $item) {
        $itemId = (int) $item['id'];

        // Profile applicability: item applies when tagged ALL or matching one of
        // the project's profiles.
        $itemProfile = (string) ($item['profile'] ?? 'ALL');
        if ($itemProfile !== 'ALL' && !in_array($itemProfile, $projectProfiles, true)) {
            continue;
        }

        if (in_array($itemId, $alreadyGenerated, true)) {
            $existing++;
            continue;
        }

        $li = project_assessment_risk_li($item, $tier);
        $owner = (int) ($project['project_owner'] ?? 0) ?: (int) ($project['business_owner'] ?? 0);
        $teamId = (int) ($project['team_id'] ?? 0);
        $referenceId = 'PSA-' . $assessment_id . '-' . $itemId;
        $assessmentText = '[' . strtoupper((string) $item['item_type']) . '] ' . (string) $item['title'];
        $notes = 'Generated from assessment #' . $assessment_id . ' template item #' . $itemId
            . ' (profile ' . $itemProfile . ', classification ' . $tier . '). '
            . (string) $item['description'];

        $riskId = submit_risk(
            'new',
            (string) $item['title'],
            $referenceId,
            0, '', '', 0, 0,
            $teamId, '',
            $owner,
            $assessmentText,
            $notes,
            (int) $project['value'],
            $user_id,
            false,
            [],
            [],
            [],
            '',
            true,
            [],
            0,
            'CONTROL_BASED',
            null,
            0
        );
        if (!is_numeric($riskId) || (int) $riskId <= 0) {
            continue;
        }
        $riskId = (int) $riskId;

        submit_risk_scoring($riskId, '5', (string) $li['likelihood'], (string) $li['impact']);

        // Assign mapped Governance control as a planned (target) control and
        // record the explicit resolution status (Phase 3 hardening).
        $controlId = null;
        $resolution = 'not_required';
        if ((string) ($item['control_reference'] ?? '') !== '' && (int) ($item['framework_id'] ?? 0) > 0) {
            $controlId = project_assessment_resolve_control($item['framework_id'] ?? null, $item['control_reference'] ?? null);
            $resolution = $controlId !== null ? 'resolved' : 'unresolved';
        }
        if ($resolution === 'resolved') {
            project_assessment_assign_control($riskId, $controlId);
        } elseif ($resolution === 'unresolved') {
            $unresolved++;
        }

        $stmt = $db->prepare(
            'INSERT INTO project_assessment_to_risks (assessment_id, risk_id, template_item_id, control_resolution, control_id)
             VALUES (:assessment_id, :risk_id, :template_item_id, :resolution, :control_id)'
        );
        $stmt->bindParam(':assessment_id', $assessment_id, PDO::PARAM_INT);
        $stmt->bindParam(':risk_id', $riskId, PDO::PARAM_INT);
        $stmt->bindParam(':template_item_id', $itemId, PDO::PARAM_INT);
        $stmt->bindParam(':resolution', $resolution);
        $stmt->bindValue(':control_id', $controlId, $controlId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->execute();

        $created++;
        $riskIds[] = $riskId;
    }

    db_close($db);

    $message = 'Assessment ' . $assessment_id . ' risk generation produced ' . $created . ' new risks (existing: ' . $existing . ') for project ' . $project['value'] . ' by username "' . ($_SESSION['user'] ?? '') . '".';
    write_log(project_audit_log_object_id((int) $project['value']), $user_id, $message, 'project');

    return [
        'created'     => $created,
        'existing'    => $existing,
        'unresolved'  => $unresolved,
        'risk_ids'    => $riskIds,
        'error'       => null,
    ];
}

/**
 * List risks generated for an assessment.
 *
 * @param int $assessment_id
 * @return array
 */
function project_assessment_risks($assessment_id)
{
    $assessment_id = (int) $assessment_id;
    $db = db_open();
    $stmt = $db->prepare(
        'SELECT r.id, r.subject, r.status, r.owner, r.project_id, r.submission_date,
                rs.CLASSIC_likelihood, rs.CLASSIC_impact, rs.current_risk, rs.target_risk,
                rs.calculated_risk,
                patr.template_item_id, patr.control_resolution, patr.control_id
         FROM project_assessment_to_risks patr
         INNER JOIN risks r ON r.id = patr.risk_id
         LEFT JOIN risk_scoring rs ON rs.id = r.id
         WHERE patr.assessment_id = :assessment_id
         ORDER BY r.id ASC'
    );
    $stmt->bindParam(':assessment_id', $assessment_id, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);
    foreach ($rows as &$row) {
        if (!empty($row['subject'])) {
            $row['subject'] = try_decrypt($row['subject']);
        }
    }
    return $rows;
}