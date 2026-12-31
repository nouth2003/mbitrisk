<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Project Security Intake (Phase 2).
 *
 * Registration fields + a configurable, deterministic Security Risk
 * Classification engine. The engine reads its rules from the DB tables
 * security_classification_factors / security_classification_tiers, so business
 * rules are configurable policy (not hardcoded). Classification never relies
 * exclusively on a manually selected tier: a manual override is optional and
 * always audited.
 */

require_once(realpath(__DIR__ . '/functions.php'));
require_once(realpath(__DIR__ . '/project_security.php'));

// Canonical intake enum value sets (server-side validation).
$GLOBALS['PROJECT_INTAKE_ENUMS'] = [
    'project_type'      => ['new_development', 'enhancement', 'integration', 'infrastructure', 'other'],
    'internet_exposure' => ['none', 'internal', 'public'],
    'criticality'       => ['low', 'medium', 'high', 'critical'],
    'third_party'       => ['none', 'involved', 'outsourced'],
    'cloud'             => ['none', 'saas', 'paas', 'iaas'],
    'ai_used'           => ['none', 'assisted', 'core'],
    'privileged_access' => ['none', 'limited', 'broad'],
];

// Classification tier codes (also the accepted override values).
$GLOBALS['PROJECT_CLASSIFICATION_TIERS'] = ['low', 'medium', 'high', 'critical'];

/**
 * Allowed values for an intake field.
 *
 * @param string $field
 * @return string[]
 */
function project_intake_allowed_values($field)
{
    $enums = $GLOBALS['PROJECT_INTAKE_ENUMS'] ?? [];
    return isset($enums[$field]) ? $enums[$field] : [];
}

/**
 * Validate + extract intake fields from a request payload.
 *
 * @param array $data raw payload
 * @return array{data:array, errors:array}
 */
function project_intake_extract(array $data)
{
    $out = [];
    $errors = [];

    // Owner fields (user ids).
    foreach (['project_owner', 'technical_owner', 'business_owner', 'consultant'] as $ownerField) {
        if (array_key_exists($ownerField, $data)) {
            $out[$ownerField] = (int) $data[$ownerField];
            if ($out[$ownerField] <= 0) {
                $out[$ownerField] = null;
            }
        }
    }

    // Planned go-live date (YYYY-MM-DD).
    if (array_key_exists('planned_go_live', $data) && $data['planned_go_live'] !== '' && $data['planned_go_live'] !== null) {
        $date = (string) $data['planned_go_live'];
        $dt = DateTime::createFromFormat('Y-m-d', $date);
        if ($dt === false || $dt->format('Y-m-d') !== $date) {
            $errors[] = 'planned_go_live must be a valid YYYY-MM-DD date';
        } else {
            $out['planned_go_live'] = $date;
        }
    }

    // Enum fields.
    $enumFields = ['project_type', 'internet_exposure', 'criticality', 'third_party', 'cloud', 'ai_used', 'privileged_access'];
    foreach ($enumFields as $field) {
        if (array_key_exists($field, $data) && $data[$field] !== '' && $data[$field] !== null) {
            $value = (string) $data[$field];
            if (!in_array($value, project_intake_allowed_values($field), true)) {
                $errors[] = "invalid value for {$field}: {$value}";
            } else {
                $out[$field] = $value;
            }
        }
    }

    // data_classification (int lookup id).
    if (array_key_exists('data_classification', $data)) {
        $out['data_classification'] = (int) $data['data_classification'];
    }

    return ['data' => $out, 'errors' => $errors];
}

/**
 * Persist validated intake fields onto a project row.
 *
 * @param int   $project_id
 * @param array $fields normalized intake fields (from project_intake_extract)
 * @return void
 */
function project_intake_apply($project_id, array $fields)
{
    $project_id = (int) $project_id;
    if ($project_id <= 0 || empty($fields)) {
        return;
    }

    $set = [];
    $params = [':id' => $project_id];
    $known = array_merge(
        array_keys($GLOBALS['PROJECT_INTAKE_ENUMS'] ?? []),
        ['project_owner', 'technical_owner', 'business_owner', 'consultant', 'planned_go_live', 'data_classification']
    );

    foreach ($known as $field) {
        if (!array_key_exists($field, $fields)) {
            continue;
        }
        $value = $fields[$field];
        if (in_array($field, ['project_owner', 'technical_owner', 'business_owner', 'consultant', 'data_classification'], true)) {
            $value = (int) $value;
            if ($value <= 0) {
                $value = null;
            }
        }
        if (in_array($field, ['planned_go_live'], true)) {
            $set[] = "`{$field}` = :{$field}";
            $params[":{$field}"] = $value === null ? null : $value;
            continue;
        }
        $set[] = "`{$field}` = :{$field}";
        $params[":{$field}"] = $value;
    }

    if (!$set) {
        return;
    }

    $db = db_open();
    $stmt = $db->prepare('UPDATE projects SET ' . implode(', ', $set) . ' WHERE value = :id');
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v, $v === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
    }
    $stmt->execute();
    db_close($db);
}

/**
 * Resolve a data_classification lookup id to its canonical name.
 *
 * @param int $id
 * @return string
 */
function project_intake_data_classification_name($id)
{
    $id = (int) $id;
    if ($id <= 0) {
        return '';
    }
    $db = db_open();
    $stmt = $db->prepare('SELECT name FROM data_classification WHERE id = :id');
    $stmt->bindParam(':id', $id, PDO::PARAM_INT);
    $stmt->execute();
    $name = (string) $stmt->fetchColumn();
    db_close($db);
    return $name;
}

/**
 * Deterministic fingerprint of the classification configuration (enabled
 * factors + tiers). Used to reproduce/explain a stored classification result.
 *
 * @param array $factors enabled factor rows
 * @param array $tiers   tier rows
 * @return string
 */
function project_classification_config_fingerprint(array $factors, array $tiers)
{
    $normalized = [
        'factors' => array_map(function ($f) {
            return [$f['factor'] ?? '', $f['factor_value'] ?? '', (int) ($f['points'] ?? 0), (int) ($f['enabled'] ?? 1)];
        }, $factors),
        'tiers' => array_map(function ($t) {
            return [$t['tier_code'] ?? '', (int) ($t['min_points'] ?? 0), (int) ($t['max_points'] ?? 0)];
        }, $tiers),
    ];
    // Order-independent normalization (sort arrays element-wise).
    usort($normalized['factors'], function ($a, $b) { return $a <=> $b; });
    usort($normalized['tiers'], function ($a, $b) { return $a <=> $b; });
    return sha1(json_encode($normalized));
}

/**
 * Validate classification configuration integrity.
 *
 * Checks: duplicate factor/tier codes (schema prevents), tier point ranges,
 * tier overlaps, tier gaps, invalid enum references for enabled factors.
 *
 * @return array{valid:bool, issues:string[]}
 */
function project_classification_config_validate()
{
    $db = db_open();
    $stmt = $db->query('SELECT factor, factor_value, points, enabled FROM security_classification_factors ORDER BY factor ASC, id ASC');
    $factors = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $stmt = $db->query('SELECT tier_code, min_points, max_points, label FROM security_classification_tiers ORDER BY min_points ASC');
    $tiers = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    $issues = [];

    // Tier integrity.
    $tierNames = array_column($tiers, 'tier_code');
    if (count($tierNames) !== count(array_unique($tierNames))) {
        $issues[] = 'duplicate tier_code values';
    }
    $sorted = $tiers;
    usort($sorted, function ($a, $b) { return (int) $a['min_points'] <=> (int) $b['min_points']; });
    $previousMax = -1;
    $first = true;
    $coveredFromZero = false;
    foreach ($sorted as $t) {
        $min = (int) $t['min_points'];
        $max = (int) $t['max_points'];
        if ($min > $max) {
            $issues[] = "tier {$t['tier_code']}: min_points ({$min}) > max_points ({$max})";
        }
        if (!$first && $min !== $previousMax + 1) {
            $issues[] = "tier gap/overlap around {$t['tier_code']} (min {$min}, previous max {$previousMax})";
        }
        if ($first && $min === 0) {
            $coveredFromZero = true;
        }
        $previousMax = $max;
        $first = false;
    }
    if (!$coveredFromZero) {
        $issues[] = 'tier ranges do not start at 0 (points below lowest tier are unclassified)';
    }

    // Factor enum references (enabled factors must use known intake enums).
    $enumMap = $GLOBALS['PROJECT_INTAKE_ENUMS'] ?? [];
    foreach ($factors as $f) {
        if (!(int) $f['enabled']) {
            continue;
        }
        $factor = (string) $f['factor'];
        $value = (string) $f['factor_value'];
        if ($factor === 'data_classification') {
            $allowed = ['Public', 'Internal', 'Confidential', 'Restricted'];
        } else {
            $allowed = $enumMap[$factor] ?? null;
        }
        if ($allowed === null) {
            $issues[] = "factor {$factor} has no known intake enum";
        } elseif (!in_array($value, $allowed, true)) {
            $issues[] = "factor {$factor} value '{$value}' is not a valid intake enum";
        }
    }

    return ['valid' => empty($issues), 'issues' => $issues];
}

/**
 * Deterministic Security Risk Classification engine.
 *
 * Reads enabled rules from security_classification_factors, sums points for
 * every factor whose value matches the supplied profile, and maps the total to
 * a tier via security_classification_tiers. Deterministic for a given config +
 * inputs; rules are configurable policy, not hardcoded.
 *
 * @param array $profile factor => normalized value
 *        e.g. ['internet_exposure' => 'public', 'data_classification' => 'Restricted', ...]
 * @return array{tier:string, label:string, points:int, rules:array, config_fingerprint:string}
 */
function classify_project_security_risk(array $profile)
{
    $db = db_open();

    $stmt = $db->prepare('SELECT factor, factor_value, points FROM security_classification_factors WHERE enabled = 1 ORDER BY id ASC');
    $stmt->execute();
    $rules = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $db->prepare('SELECT tier_code, min_points, max_points, label FROM security_classification_tiers ORDER BY min_points ASC');
    $stmt->execute();
    $tiers = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $fingerprint = project_classification_config_fingerprint($rules, $tiers);

    db_close($db);

    $points = 0;
    $matched = [];
    foreach ($rules as $rule) {
        $factor = (string) $rule['factor'];
        if (!array_key_exists($factor, $profile)) {
            continue;
        }
        if ((string) $profile[$factor] !== (string) $rule['factor_value']) {
            continue;
        }
        $rulePoints = (int) $rule['points'];
        $points += $rulePoints;
        $matched[] = [
            'factor' => $factor,
            'value'  => (string) $rule['factor_value'],
            'points' => $rulePoints,
        ];
    }

    $tier = 'low';
    $label = 'Low';
    foreach ($tiers as $t) {
        if ($points >= (int) $t['min_points'] && $points <= (int) $t['max_points']) {
            $tier = (string) $t['tier_code'];
            $label = (string) ($t['label'] ?? $tier);
            break;
        }
    }

    return [
        'tier'              => $tier,
        'label'             => $label,
        'points'            => $points,
        'rules'             => $matched,
        'config_fingerprint' => $fingerprint,
    ];
}

/**
 * Build the classification profile for a project row.
 *
 * @param array $project project row (must include the intake columns)
 * @return array
 */
function project_intake_profile(array $project)
{
    $dataClassificationId = (int) ($project['data_classification'] ?? 0);
    return [
        'project_type'      => (string) ($project['project_type'] ?? ''),
        'internet_exposure' => (string) ($project['internet_exposure'] ?? ''),
        'data_classification' => project_intake_data_classification_name($dataClassificationId),
        'criticality'       => (string) ($project['criticality'] ?? ''),
        'third_party'       => (string) ($project['third_party'] ?? ''),
        'cloud'             => (string) ($project['cloud'] ?? ''),
        'ai_used'           => (string) ($project['ai_used'] ?? ''),
        'privileged_access' => (string) ($project['privileged_access'] ?? ''),
    ];
}

/**
 * Compute the effective classification for a project row.
 *
 * @param array $project project row
 * @return array{tier:string, label:string, points:int, rules:array, config_fingerprint:string, calculated:string, overridden:bool}
 */
function project_intake_classify(array $project)
{
    $classification = classify_project_security_risk(project_intake_profile($project));

    $override = (string) ($project['classification_override'] ?? '');
    $overridden = $override !== '' && in_array($override, $GLOBALS['PROJECT_CLASSIFICATION_TIERS'] ?? [], true);
    $classification['calculated'] = $classification['tier'];
    if ($overridden) {
        $classification['tier'] = $override;
        $classification['label'] = ucfirst($override);
    }
    $classification['overridden'] = $overridden;
    return $classification;
}

/**
 * Persist the auto-classification result onto a project row, preserving the
 * calculated value separately from any override (Phase 2 hardening).
 *
 * @param int $project_id
 * @return array{tier:string, points:int}
 */
function project_reclassify($project_id)
{
    $project_id = (int) $project_id;
    $project = project_get($project_id);
    if ($project === null) {
        return ['tier' => '', 'points' => 0];
    }

    $classification = project_intake_classify($project);

    // Self-contained, reproducible explanation: factors + points + config
    // fingerprint + tier boundaries used.
    $rulesPayload = [
        'factors'           => $classification['rules'],
        'points'            => $classification['points'],
        'tier'              => $classification['tier'],
        'calculated_tier'   => $classification['calculated'],
        'overridden'        => $classification['overridden'],
        'config_fingerprint' => $classification['config_fingerprint'],
    ];

    $db = db_open();
    $stmt = $db->prepare(
        'UPDATE projects
         SET security_classification = :tier, classification_calculated = :calculated,
             classification_points = :points, classification_rules = :rules,
             classification_config_fingerprint = :fingerprint
         WHERE value = :id'
    );
    $stmt->bindParam(':tier', $classification['tier']);
    $stmt->bindParam(':calculated', $classification['calculated']);
    $stmt->bindParam(':points', $classification['points'], PDO::PARAM_INT);
    $stmt->bindParam(':rules', $jsonRules);
    $jsonRules = json_encode($rulesPayload);
    $stmt->bindParam(':fingerprint', $classification['config_fingerprint']);
    $stmt->bindParam(':id', $project_id, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);

    return ['tier' => $classification['tier'], 'points' => $classification['points']];
}

/**
 * Set (or clear) an explicit classification override. A reason is mandatory
 * when setting. Audited and reversible.
 *
 * @param int    $user_id
 * @param int    $project_id
 * @param string $tier    'low'|'medium'|'high'|'critical' or '' to clear
 * @param string $reason  mandatory when setting
 * @return array{success:bool, error:string|null}
 */
function project_set_classification_override($user_id, $project_id, $tier, $reason = '')
{
    $user_id = (int) $user_id;
    $project_id = (int) $project_id;
    $tier = (string) $tier;
    $reason = trim((string) $reason);

    if ($tier !== '' && !in_array($tier, $GLOBALS['PROJECT_CLASSIFICATION_TIERS'] ?? [], true)) {
        return ['success' => false, 'error' => 'invalid classification override'];
    }
    if ($tier !== '' && $reason === '') {
        return ['success' => false, 'error' => 'override reason is required'];
    }
    $project = project_get($project_id);
    if ($project === null) {
        return ['success' => false, 'error' => 'project not found'];
    }

    $db = db_open();
    if ($tier === '') {
        $stmt = $db->prepare('UPDATE projects SET classification_override = NULL, classification_override_by = NULL, classification_override_at = NULL, classification_override_reason = NULL WHERE value = :id');
    } else {
        $stmt = $db->prepare('UPDATE projects SET classification_override = :tier, classification_override_by = :by, classification_override_at = NOW(), classification_override_reason = :reason WHERE value = :id');
        $stmt->bindParam(':tier', $tier);
        $stmt->bindParam(':by', $user_id, PDO::PARAM_INT);
        $stmt->bindParam(':reason', $reason);
    }
    $stmt->bindParam(':id', $project_id, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);

    // Recompute effective classification so security_classification reflects the override.
    project_reclassify($project_id);

    $message = 'Project ' . $project_id . ' security classification override set to "' . ($tier ?: 'cleared') . '" (reason: ' . ($reason ?: 'n/a') . ') by username "' . ($_SESSION['user'] ?? '') . '".';
    write_log(project_audit_log_object_id($project_id), $user_id, $message, 'project');

    return ['success' => true, 'error' => null];
}

/**
 * Read-only classification configuration (factors + tiers) for the API/UI.
 *
 * @return array{factors:array, tiers:array}
 */
function project_intake_config()
{
    $db = db_open();
    $stmt = $db->query('SELECT factor, factor_value, points, enabled, note FROM security_classification_factors ORDER BY factor ASC, id ASC');
    $factors = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $stmt = $db->query('SELECT tier_code, min_points, max_points, label FROM security_classification_tiers ORDER BY min_points ASC');
    $tiers = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);
    return ['factors' => $factors, 'tiers' => $tiers];
}