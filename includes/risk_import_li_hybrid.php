<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/risk_id_helper.php'));

/**
 * LI-based hybrid import: store explicit current/target L/I, defer CE until conversion.
 */

require_once realpath(__DIR__ . '/risk_import_mode.php');
require_once realpath(__DIR__ . '/risk_target_treatment.php');

/**
 * Resolve treatment strategy from import row (treatment_strategy preferred over planning_strategy).
 */
function risk_import_hybrid_resolve_strategy(array $row): string
{
    $raw = '';
    if (isset($row['treatment_strategy']) && $row['treatment_strategy'] !== '') {
        $raw = (string) $row['treatment_strategy'];
    } elseif (isset($row['planning_strategy']) && $row['planning_strategy'] !== '') {
        $raw = (string) $row['planning_strategy'];
    }

    return risk_target_treatment_normalize($raw);
}

/**
 * @return int|null
 */
function risk_import_hybrid_parse_li_level($value): ?int
{
    if ($value === null || $value === '') {
        return null;
    }
    if (!is_numeric($value)) {
        return null;
    }
    $level = (int) $value;

    return ($level >= 1 && $level <= 5) ? $level : null;
}

/**
 * Whether the row explicitly supplies a likelihood/impact pair (not inferred).
 */
function risk_import_hybrid_row_has_explicit_pair(array $row, string $likelihood_field, string $impact_field): bool
{
    return risk_import_hybrid_parse_li_level($row[$likelihood_field] ?? null) !== null
        && risk_import_hybrid_parse_li_level($row[$impact_field] ?? null) !== null;
}

/**
 * Extract ONLY explicitly provided L/I levels (1–5). No inheritance, no defaults.
 *
 * @return array{
 *   inherent: array{0: ?int, 1: ?int},
 *   current: array{0: ?int, 1: ?int},
 *   target: array{0: ?int, 1: ?int},
 *   has_inherent: bool,
 *   has_current: bool,
 *   has_target: bool
 * }
 */
function risk_import_hybrid_extract_explicit_legs(array $row): array
{
    $inhL = risk_import_hybrid_parse_li_level($row['likelihood'] ?? null);
    $inhI = risk_import_hybrid_parse_li_level($row['impact'] ?? null);
    $curL = risk_import_hybrid_parse_li_level($row['current_likelihood'] ?? $row['current_l'] ?? null);
    $curI = risk_import_hybrid_parse_li_level($row['current_impact'] ?? $row['current_i'] ?? null);
    $tgtL = risk_import_hybrid_parse_li_level($row['target_likelihood'] ?? $row['target_l'] ?? null);
    $tgtI = risk_import_hybrid_parse_li_level($row['target_impact'] ?? $row['target_i'] ?? null);

    return [
        'inherent' => [$inhL, $inhI],
        'current' => [$curL, $curI],
        'target' => [$tgtL, $tgtI],
        'has_inherent' => ($inhL !== null && $inhI !== null),
        'has_current' => ($curL !== null && $curI !== null),
        'has_target' => ($tgtL !== null && $tgtI !== null),
    ];
}

/**
 * Resolve inherent / current / target classic legs from explicit L/I columns only (no CE).
 *
 * NOTE: Missing current/target still inherit for strategy *preview* compatibility.
 * Persistence must use risk_import_hybrid_extract_explicit_legs() + strict validation
 * so scores are never silently defaulted.
 *
 * @return array{
 *   inherent: array{0: int, 1: int},
 *   current: array{0: int, 1: int},
 *   target: array{0: int, 1: int}
 * }
 */
function risk_import_hybrid_resolve_legs_bundle(array $row): array
{
    if (!class_exists('RiskModelEngine')) {
        require_once realpath(__DIR__ . '/import/RiskModelEngine.php');
    }

    [$inhL, $inhI] = RiskModelEngine::resolveClassicLegsFromRow($row);

    $curL = risk_import_hybrid_parse_li_level($row['current_likelihood'] ?? $row['current_l'] ?? null);
    $curI = risk_import_hybrid_parse_li_level($row['current_impact'] ?? $row['current_i'] ?? null);
    if ($curL === null || $curI === null) {
        $curL = $curL ?? $inhL;
        $curI = $curI ?? $inhI;
    }

    $tgtL = risk_import_hybrid_parse_li_level($row['target_likelihood'] ?? $row['target_l'] ?? null);
    $tgtI = risk_import_hybrid_parse_li_level($row['target_impact'] ?? $row['target_i'] ?? null);
    if ($tgtL === null || $tgtI === null) {
        $tgtL = $tgtL ?? $curL;
        $tgtI = $tgtI ?? $curI;
    }

    return [
        'inherent' => [$inhL, $inhI],
        'current' => [$curL, $curI],
        'target' => [$tgtL, $tgtI],
    ];
}

/**
 * Validate strategy rules for LI-based import. Rejects invalid explicit target L/I (strict).
 *
 * @param array<string, mixed> $row
 * @param array{inherent: array{0:int,1:int}, current: array{0:int,1:int}, target: array{0:int,1:int}} $legs
 * @return array{valid: bool, errors: array<int, string>, warnings: array<int, string>, strategy: string, legs: array<string, array{0:int,1:int}>}
 */
function risk_import_hybrid_validate_strategy_li(array $row, array $legs): array
{
    $strategy = risk_import_hybrid_resolve_strategy($row);
    $errors = [];
    $warnings = [];
    [$curL, $curI] = $legs['current'];
    [$tgtL, $tgtI] = $legs['target'];
    $explicit_target = risk_import_hybrid_row_has_explicit_pair($row, 'target_likelihood', 'target_impact');

    switch ($strategy) {
        case RISK_TREATMENT_AVOID:
            if ($explicit_target && ($tgtL !== 1 || $tgtI !== 1)) {
                $errors[] = "Strategy 'avoid' requires target_likelihood=1 and target_impact=1 (got {$tgtL}/{$tgtI}).";
            }
            $legs['target'] = [1, 1];
            break;

        case RISK_TREATMENT_ACCEPT:
        case RISK_TREATMENT_TRANSFER:
            if ($explicit_target && ($tgtL !== $curL || $tgtI !== $curI)) {
                if ($tgtL <= $curL && $tgtI <= $curI) {
                    $warnings[] = "Strategy '{$strategy}' changed to 'mitigate': target L/I ({$tgtL}/{$tgtI}) is lower than current L/I ({$curL}/{$curI}).";
                    $strategy = RISK_TREATMENT_MITIGATE;
                    $legs['target'] = [$tgtL, $tgtI];
                    break;
                }
                $errors[] = "Strategy '{$strategy}' requires target L/I to match current L/I ({$curL}/{$curI}); got {$tgtL}/{$tgtI}.";
            }
            $legs['target'] = [$curL, $curI];
            break;

        case RISK_TREATMENT_MITIGATE:
        default:
            if ($tgtL > $curL || $tgtI > $curI) {
                $errors[] = "Mitigate strategy requires target L/I ({$tgtL}/{$tgtI}) to be <= current L/I ({$curL}/{$curI}).";
            }
            break;
    }

    return [
        'valid' => $errors === [],
        'errors' => $errors,
        'warnings' => $warnings,
        'strategy' => $strategy,
        'legs' => $legs,
    ];
}

/**
 * Full row validation for hybrid LI import (preview + execute).
 *
 * @param array<string, mixed> $row
 * @return array{valid: bool, errors: array<int, string>, warnings: array<int, string>, strategy: string, legs: array<string, array{0:int,1:int}>|null}
 */
function risk_import_hybrid_validate_row(array $row): array
{
    $warnings = [];
    $ce_keys = [
        'oce_l', 'oce_i', 'target_ce_l', 'target_ce_i',
        'ce_current', 'ce_target', 'ce_likelihood', 'ce_impact',
        'ce_target_likelihood', 'ce_target_impact',
    ];
    foreach ($ce_keys as $key) {
        if (isset($row[$key]) && $row[$key] !== '' && $row[$key] !== null) {
            $warnings[] = "Column '{$key}' is ignored in LI-based hybrid import; use current/target L/I columns instead.";
            break;
        }
    }

    $legs = risk_import_hybrid_resolve_legs_bundle($row);
    $strategy_result = risk_import_hybrid_validate_strategy_li($row, $legs);

    return [
        'valid' => $strategy_result['valid'],
        'errors' => $strategy_result['errors'],
        'warnings' => array_merge($warnings, $strategy_result['warnings'] ?? []),
        'strategy' => $strategy_result['strategy'],
        'legs' => $strategy_result['legs'],
    ];
}

/**
 * Persist treatment_strategy on mitigations for an imported risk.
 */
function risk_import_hybrid_persist_treatment_strategy(int $internal_risk_id, string $strategy): bool
{
    if ($internal_risk_id <= 0 || !function_exists('field_exists_in_table')
        || !field_exists_in_table('treatment_strategy', 'mitigations')) {
        return true;
    }

    $strategy = risk_target_treatment_normalize($strategy);

    if (!function_exists('ce_import_ensure_mitigation')) {
        require_once realpath(__DIR__ . '/ce_implicit_controls.php');
    }
    $mitigation_id = ce_import_ensure_mitigation($internal_risk_id, 0);
    if ($mitigation_id <= 0) {
        return false;
    }

    $db = db_open();
    $stmt = $db->prepare('UPDATE mitigations SET treatment_strategy = :strategy WHERE risk_id = :risk_id');
    $stmt->bindValue(':strategy', $strategy, PDO::PARAM_STR);
    $stmt->bindValue(':risk_id', $internal_risk_id, PDO::PARAM_INT);
    $ok = $stmt->execute();
    db_close($db);

    return (bool) $ok;
}

/**
 * Whether this risk is eligible for LI → CE conversion.
 */
function risk_import_hybrid_can_convert_to_ce(int $internal_risk_id): bool
{
    if ($internal_risk_id <= 0 || !risk_import_mode_schema_ready()) {
        return false;
    }

    return risk_mode_is_risk_based($internal_risk_id)
        || risk_calculation_method_is_li_based($internal_risk_id);
}

/**
 * Convert an imported LI-based risk to CE_BASED control scoring.
 *
 * @return array{success: bool, message: string, control_id?: int}
 */
function convert_risk_to_ce_based(int $internal_risk_id, int $user_id = 0): array
{
    if ($internal_risk_id <= 0) {
        return ['success' => false, 'message' => 'Invalid risk id.'];
    }

    if (!risk_import_hybrid_can_convert_to_ce($internal_risk_id)) {
        return ['success' => false, 'message' => 'Risk is not in LI-based imported mode.'];
    }

    if (!function_exists('risk_fetch_scoring_row_for_li')) {
        require_once realpath(__DIR__ . '/risk_import_mode.php');
    }
    $scoring = risk_fetch_scoring_row_for_li($internal_risk_id);
    if ($scoring === false) {
        return ['success' => false, 'message' => 'Missing risk_scoring row.'];
    }

    if (!function_exists('ce_import_linked_control_ids')) {
        require_once realpath(__DIR__ . '/ce_implicit_controls.php');
    }
    $linked = ce_import_linked_control_ids($internal_risk_id);
    $implicit_id = 0;
    if (function_exists('ce_import_get_implicit_map')) {
        $map = ce_import_get_implicit_map($internal_risk_id);
        $implicit_id = (int) ($map['control_id'] ?? 0);
    }
    foreach ($linked as $cid) {
        if ($implicit_id > 0 && (int) $cid === $implicit_id) {
            continue;
        }
        if (function_exists('ce_implicit_is_control')) {
            $db = db_open();
            $stmt = $db->prepare('SELECT id, is_implicit FROM framework_controls WHERE id = :id AND deleted = 0 LIMIT 1');
            $stmt->bindValue(':id', (int) $cid, PDO::PARAM_INT);
            $stmt->execute();
            $ctrl = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
            db_close($db);
            if (!empty($ctrl['is_implicit'])) {
                continue;
            }
        }

        return [
            'success' => false,
            'message' => 'Risk has non-implicit linked controls; resolve or unlink before CE conversion.',
        ];
    }

    $classicL = max(1, min(5, (int) ($scoring['CLASSIC_likelihood'] ?? 1)));
    $classicI = max(1, min(5, (int) ($scoring['CLASSIC_impact'] ?? 1)));
    $curL = max(1, min(5, (int) ($scoring['current_likelihood'] ?? $classicL)));
    $curI = max(1, min(5, (int) ($scoring['current_impact'] ?? $classicI)));
    $tgtL = max(1, min(5, (int) ($scoring['target_likelihood'] ?? $curL)));
    $tgtI = max(1, min(5, (int) ($scoring['target_impact'] ?? $curI)));

    $strategy = risk_treatment_get_strategy($internal_risk_id);

    if (!function_exists('ce_import_derive_ce_from_levels')) {
        require_once realpath(__DIR__ . '/ce_implicit_controls.php');
    }
    if (!function_exists('ce_upsert_control_effectiveness')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring.php');
    }

    $current_ce = ce_import_derive_ce_from_levels($classicL, $classicI, $curL, $curI);
    $target_ce = ce_import_derive_ce_from_levels($classicL, $classicI, $tgtL, $tgtI);

    $db = db_open();
    $db->beginTransaction();

    try {
        $mitigation_id = ce_import_ensure_mitigation($internal_risk_id, $user_id);
        if ($mitigation_id <= 0) {
            throw new RuntimeException('Could not ensure mitigation record.');
        }

        $control_id = $implicit_id;
        if ($control_id <= 0) {
            $control_id = ce_implicit_create_control($internal_risk_id, ['source' => 'li_to_ce_conversion']);
            if ($control_id <= 0) {
                throw new RuntimeException('Could not create synthetic control.');
            }
            ce_implicit_link_to_mitigation($mitigation_id, $control_id);
        }

        if (!function_exists('CE_SOURCE_CALCULATED')) {
            require_once realpath(__DIR__ . '/ce_scale.php');
        }
        $ce_source = CE_SOURCE_CALCULATED;
        $seen = [];

        if (!function_exists('strategy_guard_set_bypass')) {
            require_once realpath(__DIR__ . '/risk_strategy_guard.php');
        }
        strategy_guard_set_bypass(true);

        $ok_current = ce_upsert_control_effectiveness(
            $internal_risk_id,
            $control_id,
            $current_ce['el'],
            $current_ce['ei'],
            'current',
            $seen,
            null,
            null,
            $ce_source,
            $ce_source,
            $ce_source,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            true
        );
        if (!$ok_current) {
            throw new RuntimeException('Failed to write current control effectiveness.');
        }

        $write_planned = ($strategy === RISK_TREATMENT_MITIGATE)
            && ($tgtL !== $curL || $tgtI !== $curI || $target_ce['el'] > 0 || $target_ce['ei'] > 0);

        if ($write_planned) {
            if (function_exists('strategy_guard_before_ce_planned_write')) {
                strategy_guard_set_bypass(false);
                $block = strategy_guard_before_ce_planned_write($internal_risk_id);
                strategy_guard_set_bypass(true);
                if ($block !== null) {
                    throw new RuntimeException($block);
                }
            }

            $seen_planned = [];
            $ok_planned = ce_upsert_control_effectiveness(
                $internal_risk_id,
                $control_id,
                $target_ce['el'],
                $target_ce['ei'],
                'planned',
                $seen_planned,
                null,
                null,
                $ce_source,
                $ce_source,
                $ce_source,
                null,
                null,
                null,
                null,
                null,
                null,
                null,
                null,
                true
            );
            if (!$ok_planned) {
                throw new RuntimeException('Failed to write planned control effectiveness.');
            }
        }

        strategy_guard_set_bypass(false);

        if (field_exists_in_table('manual_override_current', 'risk_scoring')) {
            $stmt = $db->prepare('
                UPDATE risk_scoring
                SET manual_override_current = 0, manual_override_target = 0
                WHERE id = :id
            ');
            $stmt->bindValue(':id', $internal_risk_id, PDO::PARAM_INT);
            $stmt->execute();
        }

        $sets = ['risk_mode = :mode'];
        $params = [
            ':mode' => RISK_MODE_CONTROL_BASED,
            ':id' => $internal_risk_id,
        ];
        if (risk_calculation_method_schema_ready()) {
            $sets[] = 'calculation_method = :calculation_method';
            $params[':calculation_method'] = RISK_CALC_METHOD_CE_BASED;
        }
        $sets[] = 'ce_source = :ce_source';
        $sets[] = 'te_source = :te_source';
        $params[':ce_source'] = RISK_CE_SOURCE_CONTROL;
        $params[':te_source'] = RISK_CE_SOURCE_CONTROL;
        if (field_exists_in_table('is_migrated', 'risks')) {
            $sets[] = 'is_migrated = 1';
        }

        $stmt = $db->prepare('UPDATE risks SET ' . implode(', ', $sets) . ' WHERE id = :id');
        foreach ($params as $key => $value) {
            $type = $key === ':id' ? PDO::PARAM_INT : PDO::PARAM_STR;
            $stmt->bindValue($key, $value, $type);
        }
        $stmt->execute();

        ce_import_record_implicit_map(
            $internal_risk_id,
            $control_id,
            $current_ce['el'],
            $current_ce['ei'],
            'li_to_ce_conversion',
            [
                'target_ce_l' => $target_ce['el'],
                'target_ce_i' => $target_ce['ei'],
                'strategy' => $strategy,
            ]
        );

        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        if (function_exists('strategy_guard_set_bypass')) {
            strategy_guard_set_bypass(false);
        }
        db_close($db);

        return ['success' => false, 'message' => $e->getMessage()];
    }

    db_close($db);

    if (function_exists('ce_cache_invalidate_by_risk')) {
        require_once realpath(__DIR__ . '/ce_event_state_cache.php');
        ce_cache_invalidate_by_risk(risk_get_display_id((int) $internal_risk_id));
    }
    if (function_exists('persist_risk_scores_from_ce')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring.php');
        persist_risk_scores_from_ce(risk_get_display_id((int) $internal_risk_id));
    }

    if (function_exists('audit_log_treatment_event')) {
        require_once realpath(__DIR__ . '/risk_treatment_audit.php');
        audit_log_treatment_event($internal_risk_id, 'risk_converted_to_ce_based', [
            'control_id' => $control_id,
            'strategy' => $strategy,
            'user_id' => $user_id,
        ]);
    } elseif ($user_id > 0 && function_exists('write_log')) {
        write_log(risk_get_display_id((int) $internal_risk_id), $user_id, 'Converted imported LI-based risk to CE-based scoring.', 'risk');
    }

    return [
        'success' => true,
        'message' => 'Risk converted to CE-based scoring.',
        'control_id' => $control_id,
    ];
}

/**
 * @deprecated Replaced by risk_mitigation_render_status_bar().
 */
function risk_import_hybrid_render_ce_inactive_notice(int $internal_risk_id): string
{
    return '';
}
