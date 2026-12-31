<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Per-risk dual calculation mode: RISK_BASED (spreadsheet) vs CONTROL_BASED (CE).
 */

const RISK_MODE_CONTROL_BASED = 'CONTROL_BASED';
const RISK_MODE_RISK_BASED = 'RISK_BASED';

const RISK_CALC_METHOD_CE_BASED = 'CE_BASED';
const RISK_CALC_METHOD_LI_BASED = 'LI_BASED';

/** @deprecated Use RISK_MODE_RISK_BASED */
const RISK_CALC_MODE_IMPORTED = 'RISK_BASED';
/** @deprecated Use RISK_MODE_CONTROL_BASED */
const RISK_CALC_MODE_CONTROL_BASED = 'CONTROL_BASED';

const RISK_CE_SOURCE_IMPORTED = 'IMPORTED';
const RISK_CE_SOURCE_CONTROL = 'CONTROL';

/** @deprecated Use RISK_CE_SOURCE_IMPORTED */
const RISK_CE_SOURCE_MANUAL_IMPORT = 'IMPORTED';

/**
 * Whether dual-mode schema columns exist on risks.
 */
function risk_import_mode_schema_ready(): bool
{
    return function_exists('field_exists_in_table')
        && field_exists_in_table('risk_mode', 'risks');
}

/**
 * Whether calculation_method column exists on risks.
 *
 * Uses the real schema probe (not render-safe field_exists stub, which returns true
 * during light render and would cause SELECTs against a missing column).
 */
function risk_calculation_method_schema_ready(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }

    if (!function_exists('ce_field_exists_in_table_compute')) {
        if (file_exists(__DIR__ . '/functions.php')) {
            require_once __DIR__ . '/functions.php';
        }
    }

    if (function_exists('ce_field_exists_in_table_compute')) {
        $ready = (bool) ce_field_exists_in_table_compute('calculation_method', 'risks');
    } elseif (function_exists('field_exists_in_table')) {
        $ready = (bool) field_exists_in_table('calculation_method', 'risks');
    } else {
        $ready = false;
    }

    return $ready;
}

/**
 * @return string RISK_BASED|CONTROL_BASED
 */
function risk_normalize_mode_value(?string $raw): string
{
    if ($raw === RISK_MODE_RISK_BASED || $raw === 'IMPORTED') {
        return RISK_MODE_RISK_BASED;
    }

    return RISK_MODE_CONTROL_BASED;
}

/**
 * @return string CE_BASED|LI_BASED
 */
function risk_normalize_calculation_method_value(?string $raw): string
{
    if ($raw === RISK_CALC_METHOD_LI_BASED) {
        return RISK_CALC_METHOD_LI_BASED;
    }
    return RISK_CALC_METHOD_CE_BASED;
}

/**
 * @return string RISK_BASED|CONTROL_BASED
 */
function risk_get_calculation_mode(int $internal_risk_id): string
{
    if ($internal_risk_id <= 0 || !risk_import_mode_schema_ready()) {
        return RISK_MODE_CONTROL_BASED;
    }

    $db = db_open();
    $stmt = $db->prepare('SELECT risk_mode FROM risks WHERE id = :id LIMIT 1');
    $stmt->bindValue(':id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $mode = $stmt->fetchColumn();
    db_close($db);

    return is_string($mode) ? risk_normalize_mode_value($mode) : RISK_MODE_CONTROL_BASED;
}

/** Alias for risk_get_calculation_mode */
function risk_get_mode(int $internal_risk_id): string
{
    return risk_get_calculation_mode($internal_risk_id);
}

function risk_mode_is_risk_based(int $internal_risk_id): bool
{
    return risk_get_mode($internal_risk_id) === RISK_MODE_RISK_BASED;
}

function risk_mode_is_control_based(int $internal_risk_id): bool
{
    return risk_get_mode($internal_risk_id) === RISK_MODE_CONTROL_BASED;
}

/**
 * @return string CE_BASED|LI_BASED
 */
function risk_get_calculation_method(int $internal_risk_id): string
{
    if ($internal_risk_id <= 0) {
        return RISK_CALC_METHOD_CE_BASED;
    }

    // Backward compatible: if schema isn't ready, infer from risk_mode.
    if (!risk_calculation_method_schema_ready()) {
        return risk_mode_is_risk_based($internal_risk_id) ? RISK_CALC_METHOD_LI_BASED : RISK_CALC_METHOD_CE_BASED;
    }

    $db = db_open();
    try {
        $stmt = $db->prepare('SELECT calculation_method, risk_mode FROM risks WHERE id = :id LIMIT 1');
        $stmt->bindValue(':id', $internal_risk_id, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        db_close($db);

        return risk_mode_is_risk_based($internal_risk_id) ? RISK_CALC_METHOD_LI_BASED : RISK_CALC_METHOD_CE_BASED;
    }
    db_close($db);

    if (!$row) {
        return RISK_CALC_METHOD_CE_BASED;
    }

    $mode = is_string($row['risk_mode'] ?? null) ? risk_normalize_mode_value($row['risk_mode']) : RISK_MODE_CONTROL_BASED;
    $method = is_string($row['calculation_method'] ?? null)
        ? risk_normalize_calculation_method_value($row['calculation_method'])
        : ($mode === RISK_MODE_RISK_BASED ? RISK_CALC_METHOD_LI_BASED : RISK_CALC_METHOD_CE_BASED);

    // Invariant: RISK_BASED cannot be CE_BASED.
    if ($mode === RISK_MODE_RISK_BASED && $method !== RISK_CALC_METHOD_LI_BASED) {
        return RISK_CALC_METHOD_LI_BASED;
    }

    return $method;
}

function risk_calculation_method_is_li_based(int $internal_risk_id): bool
{
    return risk_get_calculation_method($internal_risk_id) === RISK_CALC_METHOD_LI_BASED;
}

function risk_calculation_method_is_ce_based(int $internal_risk_id): bool
{
    return risk_get_calculation_method($internal_risk_id) === RISK_CALC_METHOD_CE_BASED;
}

/** @deprecated Use risk_mode_is_risk_based() */
function risk_import_mode_is_imported(int $internal_risk_id): bool
{
    return risk_mode_is_risk_based($internal_risk_id);
}

/**
 * Mark a risk as RISK_BASED (spreadsheet-owned scores, no CE controls).
 */
function risk_import_mode_mark_imported(
    int $internal_risk_id,
    string $batch_id = '',
    string $note = '',
    string $external_id = ''
): bool {
    if ($internal_risk_id <= 0 || !risk_import_mode_schema_ready()) {
        return false;
    }

    $sets = [
        'risk_mode = :mode',
        // Imported risks are spreadsheet-owned L/I, so they must be LI_BASED.
        ...(risk_calculation_method_schema_ready() ? ['calculation_method = :calculation_method'] : []),
        'ce_source = :ce_source',
        'te_source = :te_source',
        'import_batch_id = :batch_id',
        'import_note = :import_note',
    ];
    $params = [
        ':mode' => RISK_MODE_RISK_BASED,
        ':ce_source' => RISK_CE_SOURCE_IMPORTED,
        ':te_source' => RISK_CE_SOURCE_IMPORTED,
        ':batch_id' => $batch_id !== '' ? $batch_id : null,
        ':import_note' => $note !== '' ? $note : null,
        ':id' => $internal_risk_id,
    ];
    if (risk_calculation_method_schema_ready()) {
        $params[':calculation_method'] = RISK_CALC_METHOD_LI_BASED;
    }

    if ($external_id !== '' && field_exists_in_table('external_id', 'risks')) {
        $sets[] = 'external_id = :external_id';
        $params[':external_id'] = $external_id;
    }

    $db = db_open();
    $stmt = $db->prepare('UPDATE risks SET ' . implode(', ', $sets) . ' WHERE id = :id');
    foreach ($params as $key => $value) {
        if ($key === ':id') {
            $stmt->bindValue($key, $value, PDO::PARAM_INT);
        } elseif ($value === null) {
            $stmt->bindValue($key, $value, PDO::PARAM_NULL);
        } else {
            $stmt->bindValue($key, $value, PDO::PARAM_STR);
        }
    }
    $ok = $stmt->execute();
    db_close($db);

    if ($ok && function_exists('risk_versions_schema_ready') && risk_versions_schema_ready()) {
        if (!function_exists('risk_version_create_from_existing')) {
            require_once realpath(__DIR__ . '/risk_versions.php');
        }
        if (!function_exists('RISK_VERSION_SCORING_MODE_HYBRID_IMPORT')) {
            require_once realpath(__DIR__ . '/risk_version_scoring.php');
        }
        $scoring = function_exists('risk_fetch_scoring_row_for_li')
            ? risk_fetch_scoring_row_for_li($internal_risk_id)
            : [];

        $classic_l = max(1, min(5, (int) ($scoring['CLASSIC_likelihood'] ?? 1)));
        $classic_i = max(1, min(5, (int) ($scoring['CLASSIC_impact'] ?? 1)));
        $cur_l = max(1, min(5, (int) ($scoring['current_likelihood'] ?? $classic_l)));
        $cur_i = max(1, min(5, (int) ($scoring['current_impact'] ?? $classic_i)));
        $tgt_l = max(1, min(5, (int) ($scoring['target_likelihood'] ?? $cur_l)));
        $tgt_i = max(1, min(5, (int) ($scoring['target_impact'] ?? $cur_i)));

        $import_auto_approve = function_exists('get_setting')
            && (string) get_setting('import_version_auto_approve', '0') === '1';

        risk_version_create_from_existing(
            $internal_risk_id,
            [
                'risk_mode' => RISK_MODE_RISK_BASED,
                'calculation_method' => RISK_CALC_METHOD_LI_BASED,
                'scoring_mode' => RISK_VERSION_SCORING_MODE_HYBRID_IMPORT,
                'scoring_source' => RISK_VERSION_SCORING_SOURCE_IMPORT,
                'requires_ce_rebuild' => 1,
                'initial_likelihood' => $classic_l,
                'initial_impact' => $classic_i,
                'residual_likelihood' => $cur_l,
                'residual_impact' => $cur_i,
                'current_likelihood' => $cur_l,
                'current_impact' => $cur_i,
                'target_likelihood' => $tgt_l,
                'target_impact' => $tgt_i,
                'approval_status' => $import_auto_approve
                    ? RISK_VERSION_APPROVAL_APPROVED
                    : RISK_VERSION_APPROVAL_DRAFT,
            ],
            0,
            'Hybrid LI import',
            RISK_VERSION_SOURCE_IMPORT,
            true
        );

        if (function_exists('audit_log_treatment_event')) {
            require_once realpath(__DIR__ . '/risk_treatment_audit.php');
            audit_log_treatment_event($internal_risk_id, TREATMENT_AUDIT_IMPORT_LI_APPLIED, [
                'batch_id' => $batch_id,
                'initial' => ['L' => $classic_l, 'I' => $classic_i],
                'residual' => ['L' => $cur_l, 'I' => $cur_i],
                'target' => ['L' => $tgt_l, 'I' => $tgt_i],
            ]);
        }
    }

    return (bool) $ok;
}

/**
 * Mark a CE-pipeline import risk as CONTROL_BASED / CE_BASED.
 *
 * Unlike risk_import_mode_mark_imported(), this must NOT force LI_BASED —
 * otherwise persist_risk_scores_from_ce() / get_risk_scores() take the LI route
 * and current/target CE scores stay empty.
 */
function risk_import_mode_mark_ce_imported(
    int $internal_risk_id,
    string $batch_id = '',
    string $note = '',
    string $external_id = ''
): bool {
    if ($internal_risk_id <= 0 || !risk_import_mode_schema_ready()) {
        return false;
    }

    $sets = [
        'risk_mode = :mode',
        ...(risk_calculation_method_schema_ready() ? ['calculation_method = :calculation_method'] : []),
        'ce_source = :ce_source',
        'te_source = :te_source',
        'import_batch_id = :batch_id',
        'import_note = :import_note',
    ];
    $params = [
        ':mode' => RISK_MODE_CONTROL_BASED,
        ':ce_source' => RISK_CE_SOURCE_CONTROL,
        ':te_source' => RISK_CE_SOURCE_CONTROL,
        ':batch_id' => $batch_id !== '' ? $batch_id : null,
        ':import_note' => $note !== '' ? $note : null,
        ':id' => $internal_risk_id,
    ];
    if (risk_calculation_method_schema_ready()) {
        $params[':calculation_method'] = RISK_CALC_METHOD_CE_BASED;
    }
    if (field_exists_in_table('is_migrated', 'risks')) {
        $sets[] = 'is_migrated = 1';
    }
    if ($external_id !== '' && field_exists_in_table('external_id', 'risks')) {
        $sets[] = 'external_id = :external_id';
        $params[':external_id'] = $external_id;
    }

    $db = db_open();
    $stmt = $db->prepare('UPDATE risks SET ' . implode(', ', $sets) . ' WHERE id = :id');
    foreach ($params as $key => $value) {
        if ($key === ':id') {
            $stmt->bindValue($key, $value, PDO::PARAM_INT);
        } elseif ($value === null) {
            $stmt->bindValue($key, $value, PDO::PARAM_NULL);
        } else {
            $stmt->bindValue($key, $value, PDO::PARAM_STR);
        }
    }
    $ok = $stmt->execute();
    db_close($db);

    if ($ok && field_exists_in_table('manual_override_current', 'risk_scoring')) {
        $db2 = db_open();
        $stmt2 = $db2->prepare(
            'UPDATE risk_scoring
             SET manual_override_current = 0, manual_override_target = 0
             WHERE id = :id'
        );
        $stmt2->bindValue(':id', $internal_risk_id, PDO::PARAM_INT);
        $stmt2->execute();
        db_close($db2);
    }

    return (bool) $ok;
}

/**
 * Switch RISK_BASED risk to CONTROL_BASED CE aggregation (derives CE from stored L/I).
 */
function risk_import_mode_convert_to_control_based(int $internal_risk_id, int $user_id = 0): bool
{
    if ($internal_risk_id <= 0 || !risk_import_mode_schema_ready()) {
        return false;
    }

    if (!risk_mode_is_risk_based($internal_risk_id) && !risk_calculation_method_is_li_based($internal_risk_id)) {
        return true;
    }

    if (!function_exists('convert_li_to_ce_version')) {
        require_once realpath(__DIR__ . '/risk_version_scoring.php');
    }

    $result = convert_li_to_ce_version($internal_risk_id, $user_id);

    return !empty($result['success']);
}

/**
 * Set risk_mode and calculation_method together (single source of truth).
 *
 * Rules:
 * - RISK_BASED always forces LI_BASED
 * - CONTROL_BASED defaults to CE_BASED unless explicitly overridden
 */
function risk_set_mode_and_method(
    int $internal_risk_id,
    string $risk_mode,
    ?string $calculation_method = null,
    int $user_id = 0
): bool {
    if ($internal_risk_id <= 0 || !risk_import_mode_schema_ready()) {
        return false;
    }

    $risk_mode = risk_normalize_mode_value($risk_mode);

    if ($risk_mode === RISK_MODE_RISK_BASED) {
        $calculation_method = RISK_CALC_METHOD_LI_BASED;
    } else {
        $calculation_method = risk_normalize_calculation_method_value($calculation_method);
    }

    $sets = ['risk_mode = :risk_mode'];
    $params = [
        ':risk_mode' => $risk_mode,
        ':id' => $internal_risk_id,
    ];

    if (risk_calculation_method_schema_ready()) {
        $sets[] = 'calculation_method = :calculation_method';
        $params[':calculation_method'] = $calculation_method;
    }

    // Keep CE sources aligned with mode semantics.
    if ($risk_mode === RISK_MODE_RISK_BASED) {
        $sets[] = 'ce_source = :ce_source';
        $sets[] = 'te_source = :te_source';
        $params[':ce_source'] = RISK_CE_SOURCE_IMPORTED;
        $params[':te_source'] = RISK_CE_SOURCE_IMPORTED;
    } else {
        $sets[] = 'ce_source = :ce_source';
        $sets[] = 'te_source = :te_source';
        $params[':ce_source'] = RISK_CE_SOURCE_CONTROL;
        $params[':te_source'] = RISK_CE_SOURCE_CONTROL;
        if (field_exists_in_table('is_migrated', 'risks')) {
            $sets[] = 'is_migrated = 1';
        }
    }

    $db = db_open();
    $stmt = $db->prepare('UPDATE risks SET ' . implode(', ', $sets) . ' WHERE id = :id');
    foreach ($params as $key => $value) {
        if ($key === ':id') {
            $stmt->bindValue($key, $value, PDO::PARAM_INT);
        } elseif ($value === null) {
            $stmt->bindValue($key, $value, PDO::PARAM_NULL);
        } else {
            $stmt->bindValue($key, $value, PDO::PARAM_STR);
        }
    }
    $ok = $stmt->execute();
    db_close($db);

    if ($ok && $risk_mode === RISK_MODE_CONTROL_BASED && field_exists_in_table('manual_override_current', 'risk_scoring')) {
        $db2 = db_open();
        $stmt2 = $db2->prepare('
            UPDATE risk_scoring
            SET manual_override_current = 0, manual_override_target = 0
            WHERE id = :id
        ');
        $stmt2->bindValue(':id', $internal_risk_id, PDO::PARAM_INT);
        $stmt2->execute();
        db_close($db2);
    }

    if ($ok && $risk_mode === RISK_MODE_CONTROL_BASED && $calculation_method === RISK_CALC_METHOD_CE_BASED && function_exists('persist_risk_scores_from_ce')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring.php');
        persist_risk_scores_from_ce(risk_get_display_id((int) $internal_risk_id));
    }

    if ($ok && $calculation_method === RISK_CALC_METHOD_LI_BASED) {
        if (!function_exists('risk_calculation_refresh_after_li_update')) {
            require_once realpath(__DIR__ . '/risk_calculation.php');
        }
        risk_calculation_refresh_after_li_update(risk_get_display_id((int) $internal_risk_id));
    }

    if ($ok && $user_id > 0 && function_exists('write_log')) {
        $msg = 'Set risk mode to ' . $risk_mode;
        if (risk_calculation_method_schema_ready()) {
            $msg .= ' with calculation method ' . $calculation_method;
        }
        write_log(risk_get_display_id((int) $internal_risk_id), $user_id, $msg);
    }

    return (bool) $ok;
}

/**
 * Find internal risk id by external_id (falls back to reference_id).
 */
function risk_find_by_external_id(string $external_id): int
{
    $external_id = trim($external_id);
    if ($external_id === '') {
        return 0;
    }

    $db = db_open();

    if (field_exists_in_table('external_id', 'risks')) {
        $stmt = $db->prepare('SELECT id FROM risks WHERE external_id = :eid LIMIT 1');
        $stmt->bindValue(':eid', $external_id, PDO::PARAM_STR);
        $stmt->execute();
        $id = (int) $stmt->fetchColumn();
        if ($id > 0) {
            db_close($db);
            return $id;
        }
    }

    $stmt = $db->prepare('SELECT id FROM risks WHERE reference_id = :ref LIMIT 1');
    $stmt->bindValue(':ref', $external_id, PDO::PARAM_STR);
    $stmt->execute();
    $id = (int) $stmt->fetchColumn();
    db_close($db);

    return $id;
}

/**
 * Classic L×I score for RISK_BASED risks (no control effectiveness).
 */
function risk_mode_score_from_legs(int $likelihood, int $impact): float
{
    if (!function_exists('ce_score_from_discrete')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring.php');
    }

    return ce_score_from_discrete($likelihood, $impact);
}

/**
 * @return array{current: float, target: float}
 */
function risk_mode_scores_from_legs(int $current_l, int $current_i, int $target_l, int $target_i): array
{
    return [
        'current' => risk_mode_score_from_legs($current_l, $current_i),
        'target' => risk_mode_score_from_legs($target_l, $target_i),
    ];
}

/**
 * Whether scoring for this risk uses stored L/I (not CE aggregation).
 */
function risk_scoring_uses_stored_li(int $internal_risk_id, ?array $scoring_row = null): bool
{
    if ($internal_risk_id <= 0) {
        return false;
    }

    if (risk_calculation_method_is_li_based($internal_risk_id)) {
        return true;
    }

    if ($scoring_row !== null
        && field_exists_in_table('manual_override_current', 'risk_scoring')
        && !empty($scoring_row['manual_override_current'])
        && ($scoring_row['current_likelihood'] ?? '') !== ''
        && ($scoring_row['current_impact'] ?? '') !== '') {
        return true;
    }

    return false;
}

/**
 * Fetch risk_scoring row for L/I scoring paths.
 *
 * @return array<string, mixed>|false
 */
function risk_fetch_scoring_row_for_li(int $internal_risk_id)
{
    if ($internal_risk_id <= 0) {
        return false;
    }

    if (!function_exists('ce_target_risk_column')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring.php');
    }

    $target_col = ce_target_risk_column();
    $extra = '';
    if (field_exists_in_table('manual_override_current', 'risk_scoring')) {
        $extra .= ', rs.manual_override_current';
    }
    if (field_exists_in_table('manual_override_target', 'risk_scoring')) {
        $extra .= ', rs.manual_override_target';
    }

    $db = db_open();
    $stmt = $db->prepare("
        SELECT
            rs.calculated_risk,
            rs.scoring_method,
            rs.CLASSIC_likelihood,
            rs.CLASSIC_impact,
            rs.current_likelihood,
            rs.current_impact,
            rs.target_likelihood,
            rs.target_impact,
            rs.current_risk,
            rs.target_risk AS residual_risk_new,
            rs.{$target_col} AS target_risk_stored
            {$extra}
        FROM risk_scoring rs
        WHERE rs.id = :id
        LIMIT 1
    ");
    $stmt->bindValue(':id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    return $row ?: false;
}

/**
 * Align stored current_risk / target_risk with discrete L×I legs (all LI_BASED risks).
 */
/**
 * @deprecated Use risk_calculation_refresh_after_li_update() — thin alias for legacy callers.
 */
function risk_li_reconcile_stored_scores(int $internal_risk_id): bool
{
    if ($internal_risk_id <= 0 || !risk_scoring_uses_stored_li($internal_risk_id)) {
        return false;
    }

    if (!function_exists('risk_calculation_refresh_after_li_update')) {
        require_once realpath(__DIR__ . '/risk_calculation.php');
    }

    return risk_calculation_refresh_after_li_update(risk_get_display_id((int) $internal_risk_id));
}

/**
 * Align stored current_risk / target_risk with discrete L×I legs (RISK_BASED only).
 */
function risk_mode_reconcile_stored_scores(int $internal_risk_id): bool
{
    if ($internal_risk_id <= 0 || !risk_mode_is_risk_based($internal_risk_id)) {
        return false;
    }

    return risk_li_reconcile_stored_scores($internal_risk_id);
}

/**
 * Build get_risk_scores payload from stored L/I (no CE recompute).
 *
 * @param array<string, mixed> $scoring_row risk_scoring row
 * @return array<string, mixed>|false
 */
function risk_build_scores_from_stored_li(int $internal_risk_id, int $display_id, array $scoring_row)
{
    if (!function_exists('ce_build_leg')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring.php');
    }

    $is_imported = risk_mode_is_risk_based($internal_risk_id);
    $risk_mode = risk_get_mode($internal_risk_id);
    $calc_method = risk_get_calculation_method($internal_risk_id);

    $classicL = max(1, min(5, (int) ($scoring_row['CLASSIC_likelihood'] ?? 1)));
    $classicI = max(1, min(5, (int) ($scoring_row['CLASSIC_impact'] ?? 1)));
    $curL = max(1, min(5, (int) ($scoring_row['current_likelihood'] ?? $classicL)));
    $curI = max(1, min(5, (int) ($scoring_row['current_impact'] ?? $classicI)));
    $tgtL = max(1, min(5, (int) ($scoring_row['target_likelihood'] ?? $curL)));
    $tgtI = max(1, min(5, (int) ($scoring_row['target_impact'] ?? $curI)));

    $leg_scores = risk_mode_scores_from_legs($curL, $curI, $tgtL, $tgtI);
    $current_score = $leg_scores['current'];
    $target_score = $leg_scores['target'];
    $inherent_score = risk_mode_score_from_legs($classicL, $classicI);

    $use_norm = function_exists('ce_normalized_linear_enabled') && ce_normalized_linear_enabled();
    if ($use_norm && function_exists('ce_norm_build_leg')) {
        $inherent = ce_norm_build_leg($classicL, $classicI, 0.0, 0.0, false);
        $current = ce_norm_build_leg($curL, $curI, 0.0, 0.0, false);
        $target = ce_norm_build_leg($tgtL, $tgtI, 0.0, 0.0, false);
    } else {
        $inherent = ce_build_leg($classicL, $classicI, 0.0, 0.0, false);
        $current = ce_build_leg($curL, $curI, 0.0, 0.0, false);
        $target = ce_build_leg($tgtL, $tgtI, 0.0, 0.0, false);
    }

    $stored_inherent = isset($scoring_row['calculated_risk']) ? (float) $scoring_row['calculated_risk'] : 0.0;
    if ($stored_inherent > 0) {
        $inherent['score'] = $stored_inherent;
        $inherent['score_display'] = $stored_inherent;
    } else {
        $inherent['score'] = $inherent_score;
        $inherent['score_display'] = $inherent_score;
    }

    $current['score'] = $current_score;
    $current['score_display'] = $current_score;
    $target['score'] = $target_score;
    $target['score_display'] = $target_score;

    $inherent['source'] = $is_imported ? 'imported' : 'inherent';
    $current['source'] = 'stored_li';
    $target['source'] = 'stored_li';

    $controls_meta = [
        'current_count' => 0,
        'planned_count' => 0,
        'current_db_count' => 0,
        'planned_db_count' => 0,
    ];
    if (!$is_imported && function_exists('ce_load_control_effectiveness')) {
        $controls = ce_load_control_effectiveness($internal_risk_id);
        $controls_meta = [
            'current_count' => count($controls['current'] ?? []),
            'planned_count' => count($controls['planned'] ?? []),
            'current_db_count' => count($controls['current'] ?? []),
            'planned_db_count' => count($controls['planned'] ?? []),
        ];
    }

    return [
        'risk_id' => $display_id,
        'internal_id' => $internal_risk_id,
        'calculation_method' => $calc_method,
        'calculation_mode' => $risk_mode,
        'risk_mode' => $risk_mode,
        'inherent' => $inherent,
        'current' => $current,
        'target' => $target,
        'controls' => $controls_meta,
        'policy' => [
            'degradation_allowed' => !$is_imported,
            'import_locked' => $is_imported,
            'using_stored_li' => true,
            'using_imported_values' => $is_imported,
        ],
    ];
}

/**
 * Build get_risk_scores payload from stored RISK_BASED values (no CE recompute).
 *
 * @param array<string, mixed> $scoring_row risk_scoring row
 * @return array<string, mixed>|false
 */
function risk_import_mode_build_scores_from_stored(int $internal_risk_id, int $display_id, array $scoring_row)
{
    $built = risk_build_scores_from_stored_li($internal_risk_id, $display_id, $scoring_row);
    if ($built === false) {
        return false;
    }

    if (risk_mode_is_risk_based($internal_risk_id)) {
        $built['current']['source'] = 'imported_manual';
        $built['target']['source'] = 'imported_manual';
        $built['inherent']['source'] = 'imported';
    }

    return $built;
}

/**
 * Build scores from stored L/I when calculation_method or legacy manual override applies.
 *
 * @param array<string, mixed>|null $scoring_row
 * @return array<string, mixed>|false
 */
function risk_try_build_stored_li_scores(int $internal_risk_id, int $display_id, ?array $scoring_row = null)
{
    if (!function_exists('risk_version_resolve_scoring_route')) {
        require_once realpath(__DIR__ . '/risk_version_scoring.php');
    }

    if ($scoring_row === null) {
        $scoring_row = risk_fetch_scoring_row_for_li($internal_risk_id);
    }
    if ($scoring_row === false) {
        return false;
    }

    $version_ctx = [];
    if (function_exists('risk_versions_schema_ready') && risk_versions_schema_ready()) {
        require_once realpath(__DIR__ . '/risk_versions.php');
        $version_ctx = risk_version_get_scoring_context($internal_risk_id);
        $scoring_row = risk_version_overlay_li_from_version($scoring_row, $version_ctx);
    }

    try {
        $route = risk_version_resolve_scoring_route($internal_risk_id, $version_ctx, $scoring_row);
    } catch (RuntimeException $e) {
        if (function_exists('strategy_guard_strict_mode') && strategy_guard_strict_mode()) {
            throw $e;
        }

        return false;
    }

    if ($route['route'] !== 'li') {
        return false;
    }

    if (!risk_scoring_uses_stored_li($internal_risk_id, $scoring_row)) {
        return false;
    }

    if (risk_mode_is_risk_based($internal_risk_id)) {
        return risk_import_mode_build_scores_from_stored($internal_risk_id, $display_id, $scoring_row);
    }

    return risk_build_scores_from_stored_li($internal_risk_id, $display_id, $scoring_row);
}

/**
 * Render "Using imported values" notice for score panels.
 */
function risk_mode_render_import_values_notice(array $scores): string
{
    if (empty($scores['policy']['import_locked'])
        && empty($scores['policy']['using_imported_values'])
        && empty($scores['policy']['using_stored_li'])) {
        return '';
    }

    global $lang, $escaper;
    if (!empty($scores['policy']['using_stored_li']) && empty($scores['policy']['using_imported_values'])) {
        $label = $lang['UsingStoredLIValues'] ?? 'Using stored Likelihood × Impact values';
    } else {
        $label = $lang['UsingImportedValues'] ?? 'Using imported values';
    }

    if (!isset($escaper)) {
        return '<p class="text-muted small mb-0 mt-2">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</p>';
    }

    return '<p class="text-muted small mb-0 mt-2">' . $escaper->escapeHtml($label) . '</p>';
}

/**
 * Render dual-mode badge HTML (Imported Risk | Control-Based Risk).
 */
function risk_import_mode_render_badge(int $internal_risk_id): string
{
    return risk_mode_render_badge($internal_risk_id);
}

/**
 * Render risk mode badge for the current risk.
 */
function risk_mode_render_badge(int $internal_risk_id): string
{
    if ($internal_risk_id <= 0 || !risk_import_mode_schema_ready()) {
        return '';
    }

    global $lang, $escaper;

    $method_badge = '';
    if (risk_calculation_method_schema_ready()) {
        $method = risk_get_calculation_method($internal_risk_id);
        if ($method === RISK_CALC_METHOD_LI_BASED) {
            $m_label = $lang['CalculationMethodLIBased'] ?? 'L/I-based';
            $m_title = $lang['CalculationMethodLIBasedTitle'] ?? 'Risk score uses stored Likelihood/Impact values';
            $m_class = 'bg-light text-dark border';
        } else {
            $m_label = $lang['CalculationMethodCEBased'] ?? 'CE-based';
            $m_title = $lang['CalculationMethodCEBasedTitle'] ?? 'Risk score is calculated from control effectiveness';
            $m_class = 'bg-dark';
        }

        if (!isset($escaper)) {
            $method_badge = '<span class="badge ' . $m_class . ' ms-2" title="' . htmlspecialchars($m_title, ENT_QUOTES, 'UTF-8') . '">'
                . htmlspecialchars($m_label, ENT_QUOTES, 'UTF-8') . '</span>';
        } else {
            $method_badge = '<span class="badge ' . $m_class . ' ms-2" title="' . $escaper->escapeHtml($m_title) . '">'
                . $escaper->escapeHtml($m_label) . '</span>';
        }
    }

    if (risk_mode_is_risk_based($internal_risk_id)) {
        $label = $lang['ImportHybridLIBasedBadge'] ?? 'LI-Based (Imported)';
        $title = $lang['ImportHybridLIBasedBadgeTitle']
            ?? 'Scores from imported L/I; control effectiveness inactive until conversion';
        $class = 'bg-info text-dark';
    } else {
        $label = $lang['ControlBasedRiskBadge'] ?? 'Control-Based Risk';
        $title = $lang['ControlBasedRiskBadgeTitle'] ?? 'Scores calculated from control effectiveness';
        $class = 'bg-secondary';
    }

    if (!isset($escaper)) {
        return '<span class="badge ' . $class . ' ms-2" title="' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '">'
            . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</span>' . $method_badge;
    }

    return '<span class="badge ' . $class . ' ms-2" title="' . $escaper->escapeHtml($title) . '">'
        . $escaper->escapeHtml($label) . '</span>' . $method_badge;
}

/**
 * CSRF hidden input for POST forms (csrf-magic).
 */
function risk_import_mode_csrf_field(): string
{
    if (!function_exists('csrf_get_tokens')) {
        return '';
    }
    if (function_exists('csrf_init')) {
        csrf_init();
    }

    $name = $GLOBALS['csrf']['input-name'] ?? '__csrf_magic';
    $tokens = csrf_get_tokens();
    global $escaper;
    $name_attr = isset($escaper) ? $escaper->escapeHtml($name) : htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
    $token_attr = isset($escaper) ? $escaper->escapeHtml($tokens) : htmlspecialchars($tokens, ENT_QUOTES, 'UTF-8');

    return '<input type="hidden" name="' . $name_attr . '" value="' . $token_attr . '">';
}

/**
 * Stable DOM id for the detached convert POST form (must not nest inside tab forms).
 */
function risk_import_mode_convert_form_id(int $display_risk_id): string
{
    return 'risk-import-convert-form-' . max(0, $display_risk_id);
}

/**
 * Emit the convert POST form once per page (place outside mitigation/target tab forms).
 */
function risk_import_mode_render_convert_form(int $display_risk_id): void
{
    if ($display_risk_id <= 0) {
        return;
    }

    static $emitted = [];
    if (isset($emitted[$display_risk_id])) {
        return;
    }
    $emitted[$display_risk_id] = true;

    $internal_id = function_exists('get_internal_risk_id')
        ? (int) get_internal_risk_id($display_risk_id)
        : risk_parse_input_id($display_risk_id);
    if ($internal_id <= 0 || !risk_mode_is_risk_based($internal_id)) {
        return;
    }

    global $escaper;
    $form_id = risk_import_mode_convert_form_id($display_risk_id);
    $action = (defined('BASE_URL') ? BASE_URL : '') . '/management/convert_import_risk.php';
    $id_attr = isset($escaper)
        ? $escaper->escapeHtml((string) $display_risk_id)
        : htmlspecialchars((string) $display_risk_id, ENT_QUOTES, 'UTF-8');

    echo "<form id='" . (isset($escaper) ? $escaper->escapeHtml($form_id) : htmlspecialchars($form_id, ENT_QUOTES, 'UTF-8'))
        . "' method='post' action='" . (isset($escaper) ? $escaper->escapeHtml($action) : htmlspecialchars($action, ENT_QUOTES, 'UTF-8'))
        . "' class='d-none' aria-hidden='true'>"
        . risk_import_mode_csrf_field()
        . "<input type='hidden' name='convert_to_control_based' value='1'>"
        . "<input type='hidden' name='risk_id' value='" . $id_attr . "'>"
        . '</form>';
}

/**
 * Render convert-to-control-based button (view mode).
 */
function risk_import_mode_render_convert_action(int $display_risk_id, int $internal_risk_id): string
{
    if (!risk_mode_is_risk_based($internal_risk_id)) {
        return '';
    }
    if (function_exists('has_permission') && (!has_permission('plan_mitigations') || is_risk_mgmt_viewer_role())) {
        return '';
    }

    global $lang, $escaper;
    $confirm = $lang['ConvertToControlBasedConfirm']
        ?? 'Convert this risk to control-based scoring? Imported values will be replaced when controls are added.';
    $button = $lang['ConvertToControlBased'] ?? 'Convert to Control-Based';
    $confirm_js = isset($escaper)
        ? $escaper->escapeJs($confirm)
        : addslashes($confirm);
    $form_id = risk_import_mode_convert_form_id($display_risk_id);
    $form_id_attr = isset($escaper)
        ? $escaper->escapeHtml($form_id)
        : htmlspecialchars($form_id, ENT_QUOTES, 'UTF-8');

    return '<button type="submit" form="' . $form_id_attr
        . '" class="btn btn-outline-secondary btn-sm ms-2"'
        . " onclick=\"return confirm('" . $confirm_js . "');\">"
        . (isset($escaper) ? $escaper->escapeHtml($button) : htmlspecialchars($button, ENT_QUOTES, 'UTF-8'))
        . '</button>';
}

/**
 * Compact status-bar CTA for Convert to CE (same form + permissions as convert action).
 */
function risk_import_mode_render_convert_status_cta(int $display_risk_id, int $internal_risk_id): string
{
    if (!risk_mode_is_risk_based($internal_risk_id)) {
        return '';
    }
    if (function_exists('has_permission') && (!has_permission('plan_mitigations') || is_risk_mgmt_viewer_role())) {
        return '';
    }

    global $lang, $escaper;
    $confirm = $lang['ConvertToControlBasedConfirm']
        ?? 'Convert this risk to control-based scoring? Imported values will be replaced when controls are added.';
    $button = $lang['RiskStatusBarConvertToCe'] ?? 'Convert to CE';
    $confirm_js = isset($escaper) ? $escaper->escapeJs($confirm) : addslashes($confirm);
    $form_id = risk_import_mode_convert_form_id($display_risk_id);
    $form_id_attr = isset($escaper) ? $escaper->escapeHtml($form_id) : htmlspecialchars($form_id, ENT_QUOTES, 'UTF-8');
    $label = isset($escaper) ? $escaper->escapeHtml($button) : htmlspecialchars($button, ENT_QUOTES, 'UTF-8');

    return '<button type="submit" form="' . $form_id_attr
        . '" class="risk-status-bar-cta"'
        . " onclick=\"return confirm('" . $confirm_js . "');\">"
        . $label
        . '</button>';
}
