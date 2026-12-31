<?php


/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/risk_id_helper.php'));

/** @deprecated Use ce_mitigation_table_colspan() */
const CE_MITIGATION_TABLE_COLSPAN = 9;

require_once realpath(__DIR__ . '/ce_risk_mode.php');
require_once realpath(__DIR__ . '/ce_normalized_linear.php');
require_once realpath(__DIR__ . '/ce_risk_scoring_ui.php');
require_once realpath(__DIR__ . '/ce_de_ce_relationship.php');
require_once realpath(__DIR__ . '/ce_aggregation.php');
require_once realpath(__DIR__ . '/ce_autofill.php');
require_once realpath(__DIR__ . '/ce_likelihood_impact.php');
require_once realpath(__DIR__ . '/ce_ui/ce_ui_feature_flags.php');

/**
 * Unified mitigation controls + DE/CE table (replaces split CE accordion + mitigation controls datatable).
 */
function ce_mitigation_unified_ui_enabled(): bool
{
    return function_exists('ce_ui_is_active') && ce_ui_is_active();
}

/**
 * CE production engine owns residual scores — do not write legacy L/I assessments from UI.
 */
function ce_mitigation_skip_legacy_assessment_writes(): bool
{
    if (!ce_mitigation_unified_ui_enabled()) {
        return false;
    }

    return !function_exists('ce_uses_control_level_scoring') || ce_uses_control_level_scoring();
}

/**
 * Derived scalar CE from per-axis fractions (complementary, display-only).
 */
function ce_mitigation_derived_scalar_ce(float $ce_l, float $ce_i): float
{
    $ce_l = max(0.0, min(1.0, $ce_l));
    $ce_i = max(0.0, min(1.0, $ce_i));

    return 1.0 - ((1.0 - $ce_l) * (1.0 - $ce_i));
}

/**
 * @return array<int, array<string, mixed>>
 */
function ce_mitigation_build_rows(int $internal_id, $mitigation_controls, int $mitigation_id, string $status = 'current'): array
{
    $rows = ce_ui_merged_control_rows($internal_id, $mitigation_controls, $status, $mitigation_id);
    if (!function_exists('get_framework_controls')) {
        require_once realpath(__DIR__ . '/governance.php');
    }

    $control_ids = array_map(static fn ($r) => (int) $r['control_id'], $rows);
    $catalog = [];
    if ($control_ids !== []) {
        $ids_csv = implode(',', array_filter($control_ids, static fn ($id) => $id > 0));
        if ($ids_csv !== '') {
            foreach (get_framework_controls($ids_csv) as $c) {
                $catalog[(int) $c['id']] = $c;
            }
        }
    }

    $mtc = [];
    if ($mitigation_id > 0 && table_exists('mitigation_to_controls')) {
        if (!function_exists('ce_control_graph_mitigation_to_control')) {
            require_once realpath(__DIR__ . '/ce_control_graph_cache.php');
        }
        if (ce_control_graph_enabled()) {
            ce_control_graph_ensure();
            foreach ($control_ids as $cid) {
                $cid = (int) $cid;
                $row = ce_control_graph_mitigation_to_control($mitigation_id, $cid);
                if (is_array($row) && $row !== []) {
                    $mtc[$cid] = $row;
                }
            }
        } else {
            $db = db_open();
            $ph = implode(',', array_fill(0, count($control_ids), '?'));
            if ($ph !== '') {
                $stmt = $db->prepare(
                    "SELECT control_id, validation_details, validation_owner, validation_mitigation_percent
                     FROM mitigation_to_controls WHERE mitigation_id = ? AND control_id IN ({$ph})"
                );
                $stmt->execute(array_merge([$mitigation_id], $control_ids));
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $m) {
                    $mtc[(int) $m['control_id']] = $m;
                }
            }
            db_close($db);
        }
    }

    $ce_rows = ce_ui_index_by_control_id(ce_ui_db_control_rows($internal_id, $status));

    foreach ($rows as &$row) {
        $cid = (int) $row['control_id'];
        $cat = $catalog[$cid] ?? [];
        $row['control_type_name'] = '';
        if (!empty($cat['control_type_ids'])) {
            $row['control_type_name'] = (string) ($cat['control_class_name'] ?? '');
            if (function_exists('get_name_by_value') && $cat['control_type_ids']) {
                $types = explode(',', (string) $cat['control_type_ids']);
                $names = [];
                foreach ($types as $tv) {
                    $n = get_name_by_value('control_type', (int) $tv);
                    if ($n) {
                        $names[] = $n;
                    }
                }
                if ($names !== []) {
                    $row['control_type_name'] = implode(', ', $names);
                }
            }
        }
        if ($row['control_type_name'] === '' && !empty($cat['control_class_name'])) {
            $row['control_type_name'] = (string) $cat['control_class_name'];
        }
        $row['control_owner_name'] = (string) ($cat['control_owner_name'] ?? '');
        $row['description'] = (string) ($cat['description'] ?? '');
        $row['control_origin'] = (string) ($cat['control_origin'] ?? '');
        if (!empty($cat['control_number'])) {
            $row['control_number'] = (string) $cat['control_number'];
        }
        if (!empty($cat['short_name']) && empty($row['control_name'])) {
            $row['control_name'] = (string) $cat['short_name'];
        }
        $row['validation_details'] = isset($mtc[$cid]['validation_details']) ? try_decrypt((string) $mtc[$cid]['validation_details']) : '';
        $row['control_status_label'] = ((int) ($cat['control_status'] ?? 1)) === 1
            ? ($GLOBALS['lang']['Active'] ?? 'Active')
            : ($GLOBALS['lang']['Inactive'] ?? 'Inactive');
        $row['is_implicit'] = !empty($cat['is_implicit']);

        if (!empty($cat['de_l']) || (isset($cat['de_l']) && $cat['de_l'] !== '')) {
            $row['de_l'] = $cat['de_l'];
        }
        if (!empty($cat['de_i']) || (isset($cat['de_i']) && $cat['de_i'] !== '')) {
            $row['de_i'] = $cat['de_i'];
        }
        if (!isset($row['ce_design_percent']) && isset($cat['ce_design_percent'])) {
            $row['ce_design_percent'] = $cat['ce_design_percent'];
        }

        $row = ce_row_apply_legacy_operating_ce($row);
        // Phase 2C SEMANTIC LOCK: CE is the stored effectiveness value directly.
        $ce_l = ce_row_control_effectiveness_likelihood($row);
        $ce_i = ce_row_control_effectiveness_impact($row);
        $row['ce_likelihood'] = $ce_l;
        $row['ce_impact'] = $ce_i;
        $assess = ce_de_ce_row_assessment($row, $status);
        $row['de'] = $assess['de'];
        $row['de_l'] = $assess['de_l'];
        $row['de_i'] = $assess['de_i'];
        $row['ce_l'] = $ce_l;
        $row['ce_i'] = $ce_i;
        $row['oce_l'] = $ce_l;
        $row['oce_i'] = $ce_i;
        $de_scalar = ce_row_design_effectiveness_fraction([
            'design_effectiveness' => $assess['de'],
            'ce_design_percent' => $row['ce_design_percent'] ?? null,
            'de_l' => $assess['de_l'],
            'de_i' => $assess['de_i'],
        ]);
        // Phase 2C: the effective CE shown in the UI IS the stored CE. Design
        // Effectiveness is informational metadata only and never combined into CE
        // (previously effective = 1 - (1 - DE) * (1 - OCE)).
        $row['effective_l'] = $ce_l;
        $row['effective_i'] = $ce_i;
        $row['computed_ce_l'] = $ce_l;
        $row['computed_ce_i'] = $ce_i;
        $row['de_zero'] = !empty($assess['de_zero']);
        $row['de_zero_l'] = !empty($assess['de_zero_l']);
        $row['de_zero_i'] = !empty($assess['de_zero_i']);
        // Inconsistency flags (Option 2 / complementary model).
        $row['exceeds_l'] = $assess['exceeds_l'];
        $row['exceeds_i'] = $assess['exceeds_i'];
        $row['large_gap_l'] = $assess['large_gap_l'];
        $row['large_gap_i'] = $assess['large_gap_i'];
        $row['de_strong_oce_weak_l'] = ($de_scalar > 0.8 && $ce_l < 0.3);
        $row['de_strong_oce_weak_i'] = ($de_scalar > 0.8 && $ce_i < 0.3);
        $row['de_weak_oce_strong_l'] = ($de_scalar < 0.3 && $ce_l > 0.7);
        $row['de_weak_oce_strong_i'] = ($de_scalar < 0.3 && $ce_i > 0.7);
        $row['exceeds_de'] = $assess['exceeds_l'] || $assess['exceeds_i'];
        $row['large_gap'] = $assess['large_gap_l'] || $assess['large_gap_i']
            || !empty($row['de_strong_oce_weak_l']) || !empty($row['de_strong_oce_weak_i'])
            || !empty($row['de_weak_oce_strong_l']) || !empty($row['de_weak_oce_strong_i']);

        $db_row = $ce_rows[$cid] ?? null;
        $row['last_assessment'] = '';
        $row['updated_at'] = $db_row['updated_at'] ?? null;
        $row['ce_level_l'] = isset($db_row['ce_level_l']) ? (int) $db_row['ce_level_l'] : ce_scale_level_from_percent((float) $row['ce_l']);
        $row['ce_level_i'] = isset($db_row['ce_level_i']) ? (int) $db_row['ce_level_i'] : ce_scale_level_from_percent((float) $row['ce_i']);
        $row['ce_source_l'] = isset($db_row['ce_source_l']) ? (string) $db_row['ce_source_l'] : '';
        $row['ce_source_i'] = isset($db_row['ce_source_i']) ? (string) $db_row['ce_source_i'] : '';
        $row['ce_justification_l'] = isset($db_row['ce_justification_l']) ? (string) $db_row['ce_justification_l'] : '';
        $row['ce_justification_i'] = isset($db_row['ce_justification_i']) ? (string) $db_row['ce_justification_i'] : '';
        $has_evidence = trim((string) ($row['validation_details'] ?? '')) !== '';
        $row['has_evidence'] = $has_evidence;
        $row['ce_stale'] = ce_scale_is_stale(isset($db_row['updated_at']) ? (string) $db_row['updated_at'] : null);
        $row['ce_needs_justification'] = ce_scale_requires_justification((float) $row['ce_l'], $has_evidence)
            || ce_scale_requires_justification((float) $row['ce_i'], $has_evidence);
        if ($db_row && isset($db_row['updated_at']) && $db_row['updated_at']) {
            if (function_exists('format_datetime')) {
                $row['last_assessment'] = format_datetime($db_row['updated_at']);
            } elseif (function_exists('format_date')) {
                $row['last_assessment'] = format_date($db_row['updated_at']);
            } else {
                $row['last_assessment'] = (string) $db_row['updated_at'];
            }
        }
        $row['ce_suggest_hint'] = null;
        $row['lifecycle_validation'] = null;
        if (!function_exists('control_lifecycle_enabled')) {
            require_once realpath(__DIR__ . '/control_lifecycle.php');
        }
        if (control_lifecycle_enabled()) {
            $def = control_lifecycle_load_definition($cid);
            if (is_array($def)) {
                $row['lifecycle_status'] = (string) ($def['lifecycle_status'] ?? CL_LIFECYCLE_ACTIVE);
                $row['governance_ready'] = !empty($def['governance_ready']);
                $row['lifecycle_validation'] = control_lifecycle_validate_row($row, $def);
            }
            if ($internal_id > 0 && $row['ce_l'] <= 1e-6 && $row['ce_i'] <= 1e-6) {
                $row['ce_suggest_hint'] = suggest_OCE($cid, $internal_id, $status);
            }
        } elseif ($internal_id > 0 && is_array($db_row)) {
            $ce_src = strtolower((string) ($db_row['ce_source'] ?? ''));
            if ($ce_src === 'inferred' || $ce_src === (defined('CE_SOURCE_INFERRED') ? CE_SOURCE_INFERRED : 'inferred')) {
                if (!function_exists('ce_suggest_engine_enabled')) {
                    require_once realpath(__DIR__ . '/ce_control_suggestion_engine.php');
                }
                if (ce_suggest_engine_enabled()) {
                    $hint = ce_suggest_oce($cid, $internal_id, $status);
                    if (($hint['source'] ?? '') === 'smart_engine') {
                        $row['ce_suggest_hint'] = $hint;
                    }
                }
            }
        }
        if ($row['ce_l'] <= 0.0 && $row['ce_i'] <= 0.0 && $db_row === null) {
            $row['status_key'] = 'unassessed';
        } elseif ($row['exceeds_de']) {
            $row['status_key'] = 'exceeds';
        } elseif (!empty($row['ce_stale'])) {
            $row['status_key'] = 'stale';
        } elseif (!empty($row['ce_needs_justification'])) {
            $row['status_key'] = 'justification';
        } elseif ($row['large_gap']) {
            $row['status_key'] = 'gap';
        } else {
            $row['status_key'] = 'ok';
        }
    }
    unset($row);

    if ($status === 'planned') {
        if (!function_exists('ce_target_ce_proposal_apply_display_overlay')) {
            require_once realpath(__DIR__ . '/ce_target_ce_proposal.php');
        }
        ce_target_ce_proposal_apply_display_overlay($rows, $internal_id);
    }

    return $rows;
}

/**
 * @param array<int, array<string, mixed>> $rows
 * @return array<string, mixed>
 */
function ce_mitigation_compute_summary(int $internal_id, array $rows, string $status = 'current'): array
{
    $status = ($status === 'planned') ? 'planned' : 'current';
    $control_rows = [];
    foreach ($rows as $r) {
        if ((int) ($r['control_id'] ?? 0) <= 0) {
            continue;
        }
        $control_rows[] = [
            'control_id' => (int) $r['control_id'],
            'effectiveness_likelihood' => (float) ($r['effectiveness_likelihood'] ?? 0),
            'effectiveness_impact' => (float) ($r['effectiveness_impact'] ?? 0),
            'status' => $status,
            'ce_design_percent' => $r['de'] ?? null,
            'de_l' => $r['de_l'] ?? null,
            'de_i' => $r['de_i'] ?? null,
        ];
    }

    $mit_l = (float) ce_compute_ce($control_rows, 'likelihood', ['mode' => CE_COMPUTE_MODE_PRODUCT]);
    $mit_i = (float) ce_compute_ce($control_rows, 'impact', ['mode' => CE_COMPUTE_MODE_PRODUCT]);
    $total_mitigation = max($mit_l, $mit_i);

    $scores = get_risk_scores_by_internal_id($internal_id);
    $inherent_score = (float) ($scores['inherent']['score_display'] ?? $scores['inherent']['score'] ?? 0);
    $residual_score = (float) ($scores['current']['score_display'] ?? $scores['current']['score'] ?? $inherent_score);
    if ($status === 'planned' && isset($scores['target'])) {
        $residual_score = (float) ($scores['target']['score_display'] ?? $scores['target']['score'] ?? $residual_score);
    }

    $n = count($rows);
    $sum_de = 0.0;
    $sum_ce_l = 0.0;
    $sum_ce_i = 0.0;
    foreach ($rows as $r) {
        $sum_de += (float) ($r['de'] ?? 0);
        $sum_ce_l += (float) ($r['ce_l'] ?? 0);
        $sum_ce_i += (float) ($r['ce_i'] ?? 0);
    }

    $summary = [
        'control_count' => $n,
        'total_mitigation_percent' => $total_mitigation,
        'total_mitigation_l' => $mit_l,
        'total_mitigation_i' => $mit_i,
        'inherent_score' => $inherent_score,
        'residual_score' => $residual_score,
        'avg_de' => $n > 0 ? $sum_de / $n : 0.0,
        'avg_ce_l' => $n > 0 ? $sum_ce_l / $n : 0.0,
        'avg_ce_i' => $n > 0 ? $sum_ce_i / $n : 0.0,
    ];

    if ($scores !== false) {
        $leg_key = $status === 'planned' ? 'target' : 'current';
        $leg = $scores[$leg_key] ?? [];
        $summary['likelihood'] = (int) ($leg['L'] ?? 0);
        $summary['impact'] = (int) ($leg['I'] ?? 0);
        $summary['residual_score'] = (float) ($leg['score_display'] ?? $leg['score'] ?? $residual_score);
        $level_disp = ce_risk_leg_level_display(
            (int) $summary['likelihood'],
            (int) $summary['impact'],
            (float) $summary['residual_score']
        );
        $summary['risk_level'] = (string) $level_disp['level'];
        $summary['color_l'] = ce_summary_axis_indicator_color($summary['likelihood'], 'likelihood');
        $summary['color_i'] = ce_summary_axis_indicator_color($summary['impact'], 'impact');
        $summary['color_score'] = ce_summary_score_indicator_color(
            $summary['likelihood'],
            $summary['impact'],
            $summary['residual_score']
        );
        $summary['color_level'] = $summary['color_score'];
        if (!function_exists('ce_layered_format_ordinal_display')) {
            require_once __DIR__ . '/ce_layered_3d_matrix.php';
        }
        $summary['l_display'] = $summary['likelihood'] > 0
            ? ce_layered_format_ordinal_display($summary['likelihood'], 'likelihood')
            : '—';
        $summary['i_display'] = $summary['impact'] > 0
            ? ce_layered_format_ordinal_display($summary['impact'], 'impact')
            : '—';
        $inh = $scores['inherent'] ?? [];
        $summary['inherent_score'] = (float) ($inh['score_display'] ?? $inh['score'] ?? $inherent_score);
        if (!empty($leg['norm_model'])) {
            $summary['norm_model'] = true;
            $summary['norm_L_display'] = ce_norm_format_axis_display(
                (float) ($leg['norm_L_current'] ?? 0),
                (string) ($leg['norm_L_label'] ?? '')
            );
            $summary['norm_I_display'] = ce_norm_format_axis_display(
                (float) ($leg['norm_I_current'] ?? 0),
                (string) ($leg['norm_I_label'] ?? '')
            );
            $summary['norm_score_label'] = (string) ($leg['norm_score_label'] ?? '');
        }
    }

    return $summary;
}

/**
 * Merge recalculated risk/CE into mitigation panel summary (P6.5b).
 *
 * @param array<string, mixed> $summary
 * @param array<string, mixed> $risk_payload
 * @return array<string, mixed>
 */
function ce_mitigation_summary_apply_risk_recalc(array $summary, array $risk_payload, string $status = 'current'): array
{
    if (empty($risk_payload['ok'])) {
        return $summary;
    }

    $status = ($status === 'planned') ? 'planned' : 'current';
    if ($status === 'planned') {
        $summary['total_mitigation_l'] = (float) ($risk_payload['ce_target_l'] ?? $summary['total_mitigation_l'] ?? 0);
        $summary['total_mitigation_i'] = (float) ($risk_payload['ce_target_i'] ?? $summary['total_mitigation_i'] ?? 0);
        $summary['residual_score'] = (float) ($risk_payload['target_risk'] ?? $summary['residual_score'] ?? 0);
        $summary['likelihood'] = (int) ($risk_payload['target_likelihood'] ?? $summary['likelihood'] ?? 0);
        $summary['impact'] = (int) ($risk_payload['target_impact'] ?? $summary['impact'] ?? 0);
    } else {
        $summary['total_mitigation_l'] = (float) ($risk_payload['ce_current_l'] ?? $summary['total_mitigation_l'] ?? 0);
        $summary['total_mitigation_i'] = (float) ($risk_payload['ce_current_i'] ?? $summary['total_mitigation_i'] ?? 0);
        $summary['residual_score'] = (float) ($risk_payload['current_risk'] ?? $summary['residual_score'] ?? 0);
        $summary['likelihood'] = (int) ($risk_payload['current_likelihood'] ?? $summary['likelihood'] ?? 0);
        $summary['impact'] = (int) ($risk_payload['current_impact'] ?? $summary['impact'] ?? 0);
    }

    $summary['inherent_score'] = (float) ($risk_payload['inherent_risk'] ?? $summary['inherent_score'] ?? 0);
    $summary['current_risk'] = (float) ($risk_payload['current_risk'] ?? 0);
    $summary['target_risk'] = (float) ($risk_payload['target_risk'] ?? 0);
    $summary['ce_current_l'] = (float) ($risk_payload['ce_current_l'] ?? 0);
    $summary['ce_current_i'] = (float) ($risk_payload['ce_current_i'] ?? 0);
    $summary['ce_target_l'] = (float) ($risk_payload['ce_target_l'] ?? 0);
    $summary['ce_target_i'] = (float) ($risk_payload['ce_target_i'] ?? 0);

    $level_disp = ce_risk_leg_level_display(
        (int) $summary['likelihood'],
        (int) $summary['impact'],
        (float) $summary['residual_score']
    );
    $summary['risk_level'] = (string) $level_disp['level'];
    $summary['color_l'] = ce_summary_axis_indicator_color((int) $summary['likelihood'], 'likelihood');
    $summary['color_i'] = ce_summary_axis_indicator_color((int) $summary['impact'], 'impact');
    $summary['color_score'] = ce_summary_score_indicator_color(
        (int) $summary['likelihood'],
        (int) $summary['impact'],
        (float) $summary['residual_score']
    );
    $summary['color_level'] = $summary['color_score'];

    return $summary;
}

/**
 * Recent DE/CE audit lines for expandable row.
 *
 * @return array<int, array<string, mixed>>
 */
function ce_mitigation_fetch_audit_logs(int $internal_id, int $control_id, int $limit = 8): array
{
    if ($internal_id <= 0 || $control_id <= 0 || !table_exists('ce_effectiveness_audit_log')) {
        return [];
    }

    $has_de = field_exists_in_table('design_percent', 'ce_effectiveness_audit_log');
    $cols = $has_de
        ? 'created_at, dimension, design_percent, operating_percent, effective_percent, de_deviation, severity, justification'
        : 'created_at, dimension, new_percent, deviation, severity, justification';

    $db = db_open();
    $stmt = $db->prepare(
        "SELECT {$cols} FROM ce_effectiveness_audit_log
         WHERE risk_id = :rid AND control_id = :cid
         ORDER BY created_at DESC LIMIT " . (int) $limit
    );
    $stmt->bindValue(':rid', $internal_id, PDO::PARAM_INT);
    $stmt->bindValue(':cid', $control_id, PDO::PARAM_INT);
    $stmt->execute();
    $out = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    return $out ?: [];
}

/**
 * @return array<string, mixed>
 */
function ce_mitigation_save_control_ce(
    int $display_risk_id,
    int $control_id,
    ?float $ce_l_percent = null,
    ?float $ce_i_percent = null,
    string $justification_l = '',
    string $justification_i = '',
    ?float $legacy_ce_percent = null,
    ?int $ce_level_l = null,
    ?int $ce_level_i = null,
    string $authority_l = 'percent',
    string $authority_i = 'percent',
    ?string $basis_l = null,
    ?string $basis_i = null,
    string $status = 'current',
    ?int $reason_id = null,
    ?string $evidence_url = null,
    ?string $basis_likelihood = null,
    ?string $basis_impact = null,
    ?float $de_l_percent = null,
    ?float $de_i_percent = null
): array {
    global $lang;

    $status = ($status === 'planned') ? 'planned' : 'current';
    $internal_id = get_internal_risk_id($display_risk_id);
    if ($internal_id <= 0 || $control_id <= 0) {
        return ['ok' => false, 'error' => 'invalid_params'];
    }

    if ($status === 'current') {
        if (!function_exists('ce_control_lifecycle_block_current_mutation')) {
            require_once realpath(__DIR__ . '/ce_control_lifecycle.php');
        }
        $block = ce_control_lifecycle_block_current_mutation($internal_id);
        if ($block !== null) {
            return ['ok' => false, 'error' => 'permission_denied', 'message' => $block];
        }
    }

    if ($legacy_ce_percent !== null && $ce_l_percent === null && $ce_i_percent === null) {
        $ce_l_percent = $legacy_ce_percent;
        $ce_i_percent = $legacy_ce_percent;
        if ($justification_i === '' && $justification_l !== '') {
            $justification_i = $justification_l;
        }
    }
    if ($ce_l_percent === null || $ce_i_percent === null) {
        return ['ok' => false, 'error' => 'invalid_params'];
    }

    if ($ce_l_percent > 1.0 && $ce_l_percent <= 100.0) {
        $ce_l_percent = $ce_l_percent / 100.0;
    }
    if ($ce_i_percent > 1.0 && $ce_i_percent <= 100.0) {
        $ce_i_percent = $ce_i_percent / 100.0;
    }
    $ce_l_percent = max(0.0, min(1.0, (float) $ce_l_percent));
    $ce_i_percent = max(0.0, min(1.0, (float) $ce_i_percent));

    // Optional DE inputs (percent or fraction) — persist to framework_controls, never store computed CE.
    $normalize_de = static function (?float $v): ?float {
        if ($v === null) {
            return null;
        }
        if ($v > 1.0 && $v <= 100.0) {
            $v = $v / 100.0;
        }
        if ($v < 0.0 || $v > 1.0) {
            return null;
        }

        return max(0.0, min(1.0, $v));
    };
    $de_l_frac = $normalize_de($de_l_percent);
    $de_i_frac = $normalize_de($de_i_percent);
    if (($de_l_percent !== null && $de_l_frac === null) || ($de_i_percent !== null && $de_i_frac === null)) {
        return ['ok' => false, 'error' => 'invalid_de', 'message' => $lang['CEInvalidDE'] ?? 'Design Effectiveness must be between 0 and 1 (or 0–100%).'];
    }

    if ($status === 'planned') {
        if (!function_exists('ce_target_ce_proposal_block_direct_writes')) {
            require_once realpath(__DIR__ . '/ce_target_ce_proposal.php');
        }
        if (ce_target_ce_proposal_block_direct_writes()) {
            return [
                'ok' => false,
                'error' => 'target_ce_proposal_required',
                'requires_proposal' => true,
                'message' => $lang['CeTargetProposalDirectWriteBlocked']
                    ?? 'Target CE changes require a proposal and approval.',
            ];
        }
        if (!function_exists('ce_control_lifecycle_block_invalid_target_changes')) {
            require_once realpath(__DIR__ . '/ce_control_lifecycle.php');
        }
        $loaded = ce_load_control_effectiveness($internal_id);
        $current_by_id = ce_ui_index_by_control_id($loaded['current']);
        $baseline_l = isset($current_by_id[$control_id])
            ? (float) ($current_by_id[$control_id]['effectiveness_likelihood'] ?? 0)
            : 0.0;
        $baseline_i = isset($current_by_id[$control_id])
            ? (float) ($current_by_id[$control_id]['effectiveness_impact'] ?? 0)
            : 0.0;
        $block = ce_control_lifecycle_block_invalid_target_changes(
            'target',
            CE_TAB_TARGET_RISK,
            $ce_l_percent,
            $ce_i_percent,
            $baseline_l,
            $baseline_i
        );
        if ($block !== null) {
            return ['ok' => false, 'error' => 'permission_denied', 'message' => $block];
        }
    }

    $justification_l = trim($justification_l);
    $justification_i = trim($justification_i);
    $shared_high_justification = $justification_l !== '' ? $justification_l : $justification_i;
    if ($shared_high_justification !== '') {
        if ($justification_l === '') {
            $justification_l = $shared_high_justification;
        }
        if ($justification_i === '') {
            $justification_i = $shared_high_justification;
        }
    }

    $parsed = ce_scale_reconcile_dimension_input([
        'effectiveness_likelihood' => $ce_l_percent * 100.0,
        'ce_level_l' => $ce_level_l,
        'ce_authority_l' => $authority_l,
        'ce_justification_l' => $justification_l,
    ], 'likelihood');
    $parsed_i = ce_scale_reconcile_dimension_input([
        'effectiveness_impact' => $ce_i_percent * 100.0,
        'ce_level_i' => $ce_level_i,
        'ce_authority_i' => $authority_i,
        'ce_justification_i' => $justification_i,
    ], 'impact');

    $has_evidence = false;
    $mitigation_id = (int) get_mitigation_id($internal_id);
    if ($mitigation_id > 0 && table_exists('mitigation_to_controls')) {
        $mtc = get_mitigation_to_controls($mitigation_id, $control_id);
        if (!empty($mtc[0]['validation_details']) && trim(try_decrypt((string) $mtc[0]['validation_details'])) !== '') {
            $has_evidence = true;
        }
    }
    if (ce_scale_requires_justification((float) $parsed['percent'], $has_evidence) && trim($justification_l) === '') {
        return [
            'ok' => false,
            'error' => 'justification_required',
            'message' => $lang['CEScaleHighCeJustification'] ?? 'Justification required for CE > 70% without evidence',
        ];
    }
    if (ce_scale_requires_justification((float) $parsed_i['percent'], $has_evidence) && trim($justification_i) === '') {
        return [
            'ok' => false,
            'error' => 'justification_required',
            'message' => $lang['CEScaleHighCeJustification'] ?? 'Justification required for CE > 70% without evidence',
        ];
    }

    $basis_l = $basis_l ?? CE_BASIS_SELF;
    $basis_i = $basis_i ?? CE_BASIS_SELF;
    if (!in_array($basis_l, [CE_BASIS_TESTED, CE_BASIS_SELF, CE_BASIS_ASSUMED], true)) {
        $basis_l = CE_BASIS_SELF;
    }
    if (!in_array($basis_i, [CE_BASIS_TESTED, CE_BASIS_SELF, CE_BASIS_ASSUMED], true)) {
        $basis_i = CE_BASIS_SELF;
    }

    $values = [
        'effectiveness_likelihood' => $parsed['percent'] * 100.0,
        'effectiveness_impact' => $parsed_i['percent'] * 100.0,
        'ce_level_l' => $parsed['level'],
        'ce_level_i' => $parsed_i['level'],
        'ce_justification_l' => $justification_l,
        'ce_justification_i' => $justification_i !== '' ? $justification_i : $justification_l,
    ];

    $post_row = ce_ui_parse_post_row_values($values, $internal_id);
    if ($post_row === null) {
        return ['ok' => false, 'error' => 'validation_failed', 'messages' => ce_ui_get_governance_errors()];
    }

    $de_check = ce_de_ce_validate_row($control_id, (float) $post_row['el'], (float) $post_row['ei'], $status, $values);
    if (!empty($de_check['requires_de_justification_l']) && empty($de_check['has_de_justification_l'])) {
        return [
            'ok' => false,
            'error' => 'justification_required',
            'message' => $lang['CEDeExceedsDesignLikelihood'] ?? 'Operating CE (Likelihood) exceeds design effectiveness',
        ];
    }
    if (!empty($de_check['requires_de_justification_i']) && empty($de_check['has_de_justification_i'])) {
        return [
            'ok' => false,
            'error' => 'justification_required',
            'message' => $lang['CEDeExceedsDesignImpact'] ?? 'Operating CE (Impact) exceeds design effectiveness',
        ];
    }

    if (!function_exists('ce_change_control_with_context')) {
        require_once realpath(__DIR__ . '/ce_change_control.php');
    }
    $change_justification = trim($justification_l);
    if (trim($justification_i) !== '' && $change_justification !== trim($justification_i)) {
        $change_justification = $change_justification !== ''
            ? $change_justification . ' / ' . trim($justification_i)
            : trim($justification_i);
    }

    $seen = [];
    $basis_likelihood = $basis_likelihood !== null ? trim($basis_likelihood) : '';
    $basis_impact = $basis_impact !== null ? trim($basis_impact) : '';

    $ok = ce_change_control_with_context([
        'risk_id' => $internal_id,
        'control_id' => $control_id,
        'source' => CE_CHANGE_SOURCE_UI,
        'context' => ce_change_control_status_context($status),
        'justification' => $change_justification !== '' ? $change_justification : null,
        'reason_id' => $reason_id,
        'evidence_url' => $evidence_url !== null && trim($evidence_url) !== '' ? trim($evidence_url) : null,
        'basis_likelihood' => $basis_likelihood !== '' ? $basis_likelihood : null,
        'basis_impact' => $basis_impact !== '' ? $basis_impact : null,
        'user_id' => (int) ($_SESSION['uid'] ?? 0),
    ], static function () use (
        $internal_id,
        $control_id,
        $post_row,
        $status,
        &$seen,
        $basis_l,
        $basis_i,
        $de_l_frac,
        $de_i_frac
    ): bool {
        // Persist DE to catalog definition (framework_controls); OCE goes to risk_control_effectiveness.
        // Conflict policy: keep existing DE when incoming differs (P3 Option 1).
        // Computed CE is never stored.
        if ($de_l_frac !== null || $de_i_frac !== null) {
            if (!function_exists('ce_p3_apply_definition_de')) {
                require_once __DIR__ . '/ce_control_normalization.php';
            }
            $de_scalar = null;
            if ($de_l_frac !== null && $de_i_frac !== null) {
                $de_scalar = max($de_l_frac, $de_i_frac);
            } elseif ($de_l_frac !== null) {
                $de_scalar = $de_l_frac;
            } else {
                $de_scalar = $de_i_frac;
            }
            // Mitigation UI intentionally overwrites when the user edits DE on this control.
            ce_p3_apply_definition_de($control_id, $de_scalar, $de_l_frac, $de_i_frac, true);
        }

        return ce_upsert_control_effectiveness(
            $internal_id,
            $control_id,
            (float) $post_row['el'],
            (float) $post_row['ei'],
            $status,
            $seen,
            $post_row['ce_level_l'] ?? null,
            $post_row['ce_level_i'] ?? null,
            $post_row['ce_source'] ?? null,
            $basis_l,
            $basis_i,
            $post_row['ce_justification_l'] ?? null,
            $post_row['ce_justification_i'] ?? null,
            $post_row['ce_deviation_l'] ?? null,
            $post_row['ce_deviation_i'] ?? null,
            $post_row['ce_governance_l'] ?? null,
            $post_row['ce_governance_i'] ?? null
        );
    });

    if (!$ok) {
        if (!function_exists('ce_change_control_get_last_error')) {
            require_once realpath(__DIR__ . '/ce_change_control.php');
        }
        $cc_err = ce_change_control_get_last_error();
        if (is_array($cc_err)) {
            if (!function_exists('ce_lifecycle_format_gate_error')) {
                require_once realpath(__DIR__ . '/ce_lifecycle_control.php');
            }
            if (function_exists('ce_lifecycle_format_gate_error')
                && in_array((string) ($cc_err['code'] ?? ''), [
                    'CE_PENDING_APPROVAL',
                    'CE_LOCKED_UNDER_REVIEW',
                    'CE_FINALIZED_LOCK',
                    'CE_LOCKED_APPROVED',
                ], true)
            ) {
                $payload = ce_lifecycle_format_gate_error($cc_err);
                if (($cc_err['code'] ?? '') === 'CE_PENDING_APPROVAL') {
                    return array_merge($payload, [
                        'ok' => true,
                        'message' => (string) ($cc_err['message'] ?? ($lang['CEPendingApproval'] ?? 'CE change submitted for approval.')),
                    ]);
                }

                return $payload;
            }

            return ce_change_control_format_save_error($cc_err);
        }

        return ['ok' => false, 'error' => 'upsert_failed'];
    }

    if (ce_de_ce_relationship_enabled()) {
        $assess = $de_check['assessment'] ?? ce_de_ce_row_assessment([
            'control_id' => $control_id,
            'effectiveness_likelihood' => $post_row['el'],
            'effectiveness_impact' => $post_row['ei'],
        ], $status);
        ce_de_ce_audit_log($internal_id, $control_id, $status, 'likelihood', (float) $assess['de_l'], (float) $assess['ce_l'], (float) $assess['effective_l'], $justification_l);
        ce_de_ce_audit_log($internal_id, $control_id, $status, 'impact', (float) $assess['de_i'], (float) $assess['ce_i'], (float) $assess['effective_i'], $justification_i !== '' ? $justification_i : $justification_l);
    }

    ce_autofill_mark_manual($internal_id, [$control_id], $status);

    if ($status === 'planned') {
        ce_clear_manual_target_override_if_disabled($internal_id);
    }

    if (!function_exists('ce_recalculate_risk_from_controls')) {
        require_once realpath(__DIR__ . '/ce_risk_calculator.php');
    }
    if (function_exists('ce_lifecycle_sync_enabled') && ce_lifecycle_sync_enabled()) {
        if (!function_exists('ce_recalculate_full')) {
            require_once realpath(__DIR__ . '/ce_lifecycle_sync.php');
        }
        $risk_recalc = ce_recalculate_full($internal_id, true);
    } else {
        $risk_recalc = ce_recalculate_risk_from_controls($internal_id, true);
    }

    $mitigation_id = (int) get_mitigation_id($internal_id);
    $mitigation_controls = '';
    $rows = ce_mitigation_build_rows($internal_id, $mitigation_controls, $mitigation_id, $status);
    $summary = ce_mitigation_compute_summary($internal_id, $rows, $status);
    $summary = ce_mitigation_summary_apply_risk_recalc($summary, $risk_recalc, $status);

    $lifecycle = null;
    if (function_exists('ce_lifecycle_build_ui_snapshot') && function_exists('ce_lifecycle_sync_enabled') && ce_lifecycle_sync_enabled()) {
        $lifecycle = ce_lifecycle_build_ui_snapshot($internal_id, $risk_recalc);
    }

    return [
        'ok' => true,
        'warnings' => $de_check['warnings'] ?? [],
        'summary' => $summary,
        'risk_scores' => $risk_recalc,
        'lifecycle' => $lifecycle,
        'row' => ce_mitigation_row_to_json(ce_mitigation_find_row($rows, $control_id)),
    ];
}

/**
 * @param array<int, array<string, mixed>> $rows
 * @return array<string, mixed>|null
 */
function ce_mitigation_find_row(array $rows, int $control_id): ?array
{
    foreach ($rows as $r) {
        if ((int) ($r['control_id'] ?? 0) === $control_id) {
            return $r;
        }
    }

    return null;
}

/**
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function ce_mitigation_row_to_json(array $row): array
{
    return [
        'control_id' => (int) $row['control_id'],
        'de' => round((float) ($row['de'] ?? 0) * 100.0, 1),
        'de_l' => round((float) ($row['de_l'] ?? 0) * 100.0, 1),
        'de_i' => round((float) ($row['de_i'] ?? 0) * 100.0, 1),
        'ce_l' => round((float) ($row['ce_l'] ?? 0) * 100.0, 1),
        'ce_i' => round((float) ($row['ce_i'] ?? 0) * 100.0, 1),
        'effective_l' => round((float) ($row['effective_l'] ?? 0) * 100.0, 1),
        'effective_i' => round((float) ($row['effective_i'] ?? 0) * 100.0, 1),
        'eff_l' => round((float) ($row['effective_l'] ?? 0) * 100.0, 1),
        'eff_i' => round((float) ($row['effective_i'] ?? 0) * 100.0, 1),
        'exceeds_de' => !empty($row['exceeds_de']),
        'exceeds_l' => !empty($row['exceeds_l']),
        'exceeds_i' => !empty($row['exceeds_i']),
        'large_gap' => !empty($row['large_gap']),
        'de_zero' => !empty($row['de_zero']),
        'de_zero_l' => !empty($row['de_zero_l']),
        'de_zero_i' => !empty($row['de_zero_i']),
        'is_implicit' => !empty($row['is_implicit']),
        'status_key' => (string) ($row['status_key'] ?? 'ok'),
        'ce_display' => ce_mitigation_combined_ce_label(
            (float) ($row['ce_l'] ?? 0),
            (float) ($row['ce_i'] ?? 0),
            (int) ($row['ce_level_l'] ?? 0),
            (int) ($row['ce_level_i'] ?? 0),
            false
        ),
        'ce_level_l' => (int) ($row['ce_level_l'] ?? ce_scale_level_from_percent((float) ($row['ce_l'] ?? 0))),
        'ce_level_i' => (int) ($row['ce_level_i'] ?? ce_scale_level_from_percent((float) ($row['ce_i'] ?? 0))),
    ];
}

/**
 * Resolve submitted_by for auto-created mitigation rows (session → risk → default admin).
 */
function ce_mitigation_resolve_submitted_by(int $internal_risk_id, int $user_id = 0): int
{
    if ($user_id > 0) {
        return $user_id;
    }
    if (isset($_SESSION['uid']) && (int) $_SESSION['uid'] > 0) {
        return (int) $_SESSION['uid'];
    }
    if ($internal_risk_id > 0) {
        $db = db_open();
        $stmt = $db->prepare('SELECT submitted_by, owner FROM risks WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $internal_risk_id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        db_close($db);
        foreach (['submitted_by', 'owner'] as $col) {
            $v = (int) ($row[$col] ?? 0);
            if ($v > 0) {
                return $v;
            }
        }
    }

    return 1;
}

/**
 * Keep batch/graph mitigation caches in sync after creating a row.
 */
function ce_mitigation_register_created_record(int $internal_risk_id, int $mitigation_id): void
{
    if ($internal_risk_id <= 0 || $mitigation_id <= 0) {
        return;
    }

    if (!isset($GLOBALS['ce_risk_batch_mitigation']) || !is_array($GLOBALS['ce_risk_batch_mitigation'])) {
        $GLOBALS['ce_risk_batch_mitigation'] = [];
    }
    $GLOBALS['ce_risk_batch_mitigation'][$internal_risk_id] = $mitigation_id;
    $GLOBALS['ce_risk_batch_mitigation_loaded'][$internal_risk_id] = true;

    if (!function_exists('ce_control_graph_enabled')) {
        require_once realpath(__DIR__ . '/ce_control_graph_cache.php');
    }
    if (ce_control_graph_enabled()) {
        if (!isset($GLOBALS['ce_control_graph']) || !is_array($GLOBALS['ce_control_graph'])) {
            $GLOBALS['ce_control_graph'] = [];
        }
        if (!isset($GLOBALS['ce_control_graph']['mitigations_by_risk'])
            || !is_array($GLOBALS['ce_control_graph']['mitigations_by_risk'])) {
            $GLOBALS['ce_control_graph']['mitigations_by_risk'] = [];
        }
        $GLOBALS['ce_control_graph']['mitigations_by_risk'][$internal_risk_id] = [
            'id' => $mitigation_id,
            'risk_id' => $internal_risk_id,
        ];
    }

    if (function_exists('get_display_risk_id')) {
        $display_id = (int) get_display_risk_id($internal_risk_id);
        if ($display_id > 0
            && isset($GLOBALS['ce_mitigation_by_display_cache'])
            && is_array($GLOBALS['ce_mitigation_by_display_cache'])) {
            unset($GLOBALS['ce_mitigation_by_display_cache'][$display_id]);
        }
    }
}

/**
 * Insert a minimal mitigations shell (no delete/recreate, no status side-effects).
 */
function ce_mitigation_insert_minimal_record(int $internal_risk_id, int $submitted_by): int
{
    if ($internal_risk_id <= 0 || $submitted_by <= 0) {
        return 0;
    }

    if (!function_exists('try_encrypt')) {
        require_once realpath(__DIR__ . '/functions.php');
    }

    $mitigation_id = 0;
    $db = db_open();
    try {
        $stmt = $db->prepare('SELECT id FROM mitigations WHERE risk_id = :risk_id LIMIT 1');
        $stmt->execute([':risk_id' => $internal_risk_id]);
        $existing = (int) $stmt->fetchColumn();
        if ($existing > 0) {
            $mitigation_id = $existing;
        } else {
            $owner = 0;
            $oStmt = $db->prepare('SELECT owner FROM risks WHERE id = :id LIMIT 1');
            $oStmt->execute([':id' => $internal_risk_id]);
            $owner = (int) $oStmt->fetchColumn();

            $empty = try_encrypt('');
            if (!function_exists('ownership_lifecycle_columns_ready')) {
                require_once realpath(__DIR__ . '/ce_ownership.php');
            }
            if (ownership_lifecycle_columns_ready()) {
                $ins = $db->prepare(
                    'INSERT INTO mitigations (
                        risk_id, planning_strategy, mitigation_effort, mitigation_cost,
                        mitigation_owner, current_mitigation_owner, target_mitigation_owner,
                        current_solution, security_requirements, security_recommendations,
                        submitted_by, planning_date, submission_date
                    ) VALUES (
                        :risk_id, :planning_strategy, :mitigation_effort, :mitigation_cost,
                        :mitigation_owner, :current_mitigation_owner, :target_mitigation_owner,
                        :current_solution, :security_requirements, :security_recommendations,
                        :submitted_by, :planning_date, :submission_date
                    )'
                );
                $ins->execute([
                    ':risk_id' => $internal_risk_id,
                    ':planning_strategy' => 0,
                    ':mitigation_effort' => 0,
                    ':mitigation_cost' => 1,
                    ':mitigation_owner' => $owner,
                    ':current_mitigation_owner' => $owner > 0 ? $owner : null,
                    ':target_mitigation_owner' => null,
                    ':current_solution' => $empty,
                    ':security_requirements' => $empty,
                    ':security_recommendations' => $empty,
                    ':submitted_by' => $submitted_by,
                    ':planning_date' => date('Y-m-d'),
                    ':submission_date' => date('Y-m-d H:i:s'),
                ]);
            } else {
                $ins = $db->prepare(
                    'INSERT INTO mitigations (
                        risk_id, planning_strategy, mitigation_effort, mitigation_cost, mitigation_owner,
                        current_solution, security_requirements, security_recommendations,
                        submitted_by, planning_date, submission_date
                    ) VALUES (
                        :risk_id, :planning_strategy, :mitigation_effort, :mitigation_cost, :mitigation_owner,
                        :current_solution, :security_requirements, :security_recommendations,
                        :submitted_by, :planning_date, :submission_date
                    )'
                );
                $ins->execute([
                    ':risk_id' => $internal_risk_id,
                    ':planning_strategy' => 0,
                    ':mitigation_effort' => 0,
                    ':mitigation_cost' => 1,
                    ':mitigation_owner' => $owner,
                    ':current_solution' => $empty,
                    ':security_requirements' => $empty,
                    ':security_recommendations' => $empty,
                    ':submitted_by' => $submitted_by,
                    ':planning_date' => date('Y-m-d'),
                    ':submission_date' => date('Y-m-d H:i:s'),
                ]);
            }
            $mitigation_id = (int) $db->lastInsertId();
        }

        if ($mitigation_id > 0) {
            $now = date('Y-m-d H:i:s');
            $upd = $db->prepare(
                'UPDATE risks SET mitigation_id = :mid, last_update = :lu WHERE id = :rid'
            );
            $upd->execute([
                ':mid' => $mitigation_id,
                ':lu' => $now,
                ':rid' => $internal_risk_id,
            ]);
        }
    } catch (Throwable $e) {
        error_log('ce_mitigation_insert_minimal_record: ' . $e->getMessage());
        $mitigation_id = 0;
    }
    db_close($db);

    if ($mitigation_id > 0) {
        ce_mitigation_register_created_record($internal_risk_id, $mitigation_id);
    }

    return $mitigation_id;
}

/**
 * Lookup mitigation.id by internal risks.id (bypasses display-id normalization in get_mitigation_id).
 */
function ce_mitigation_lookup_id(int $internal_risk_id): int
{
    if ($internal_risk_id <= 0) {
        return 0;
    }

    if (function_exists('get_display_risk_id')) {
        $from_display = (int) get_mitigation_id(get_display_risk_id($internal_risk_id));
        if ($from_display > 0) {
            return $from_display;
        }
    }

    $db = db_open();
    $stmt = $db->prepare('SELECT id FROM mitigations WHERE risk_id = :risk_id LIMIT 1');
    $stmt->execute([':risk_id' => $internal_risk_id]);
    $id = (int) $stmt->fetchColumn();
    db_close($db);

    return $id > 0 ? $id : 0;
}

/**
 * Ensure a mitigations row exists for this risk (required before linking controls).
 */
function ce_mitigation_ensure_record(int $internal_risk_id, int $user_id = 0): int
{
    $mitigation_id = ce_mitigation_lookup_id($internal_risk_id);
    if ($mitigation_id > 0) {
        return $mitigation_id;
    }

    $submitted_by = ce_mitigation_resolve_submitted_by($internal_risk_id, $user_id);
    $mitigation_id = ce_mitigation_insert_minimal_record($internal_risk_id, $submitted_by);
    if ($mitigation_id > 0) {
        return $mitigation_id;
    }

    return ce_mitigation_lookup_id($internal_risk_id);
}

/**
 * @return int[]
 */
function ce_mitigation_parse_sync_control_ids(): array
{
    if (!function_exists('ce_control_lifecycle_parse_sync_control_ids')) {
        require_once realpath(__DIR__ . '/ce_control_lifecycle.php');
    }

    return ce_control_lifecycle_parse_sync_control_ids();
}

/**
 * Sync planned (target) controls only — does not touch mitigation_to_controls or current CE.
 *
 * @param int[] $control_ids
 * @return array<string, mixed>
 */
function ce_mitigation_sync_planned_controls(int $display_risk_id, array $control_ids): array
{
    global $lang;

    if (!has_permission('plan_mitigations') || is_risk_mgmt_viewer_role()) {
        return ['ok' => false, 'error' => 'permission_denied'];
    }

    $internal_id = get_internal_risk_id($display_risk_id);
    if ($internal_id <= 0) {
        return ['ok' => false, 'error' => 'invalid_risk'];
    }

    $mitigation_id = ce_mitigation_ensure_record($internal_id);
    if ($mitigation_id <= 0) {
        return ['ok' => false, 'error' => 'no_mitigation'];
    }

    $control_ids = array_values(array_unique(array_filter(array_map('intval', $control_ids), static function (int $id): bool {
        return $id > 0;
    })));

    if (!function_exists('ce_target_synthetic_control_ids')) {
        require_once realpath(__DIR__ . '/ce_control_helper.php');
    }
    if (function_exists('ce_target_synthetic_control_ids')) {
        $control_ids = array_values(array_unique(array_merge(
            $control_ids,
            ce_target_synthetic_control_ids($internal_id)
        )));
    }

    if (!function_exists('ce_control_lifecycle_validate_target_control_ids')) {
        require_once realpath(__DIR__ . '/ce_control_lifecycle.php');
    }
    $duplicate = ce_control_lifecycle_validate_target_control_ids($internal_id, $control_ids, $mitigation_id);
    if ($duplicate !== null) {
        return [
            'ok' => false,
            'error' => (string) ($duplicate['error'] ?? CE_LIFECYCLE_ERR_DUPLICATE_TARGET),
            'message' => (string) ($duplicate['message'] ?? ''),
            'duplicate_ids' => (array) ($duplicate['duplicate_ids'] ?? []),
        ];
    }

    if (!file_exists(realpath(__DIR__ . '/ce_risk_scoring_ui.php'))) {
        return ['ok' => false, 'error' => 'exception', 'message' => 'CE scoring UI module is not available.'];
    }
    require_once realpath(__DIR__ . '/ce_risk_scoring_ui.php');

    if (!function_exists('ce_change_control_push_context')) {
        require_once realpath(__DIR__ . '/ce_change_control.php');
    }
    ce_change_control_push_context(ce_change_control_sync_meta($internal_id, 'planned'));

    if (!function_exists('ce_risk_bust_score_caches')) {
        require_once realpath(__DIR__ . '/ce_risk_calculator.php');
    }
    ce_risk_bust_score_caches($display_risk_id);

    try {
        ce_ui_ensure_control_effectiveness_rows($internal_id, $control_ids, 'planned');
        ce_ui_prune_controls($internal_id, $control_ids, 'planned');
        ce_clear_manual_target_override_if_disabled($internal_id);

        if (!function_exists('ce_recalculate_risk_from_controls')) {
            require_once realpath(__DIR__ . '/ce_risk_calculator.php');
        }
        if (function_exists('ce_lifecycle_sync_enabled') && ce_lifecycle_sync_enabled()) {
            if (!function_exists('ce_recalculate_full')) {
                require_once realpath(__DIR__ . '/ce_lifecycle_sync.php');
            }
            $risk_recalc = ce_recalculate_full($internal_id, true);
        } else {
            $risk_recalc = ce_recalculate_risk_from_controls($internal_id, true);
        }

        $planned_csv = $control_ids !== [] ? implode(',', $control_ids) : '';
        $current_ids = ce_ui_load_control_ids_from_mitigation($mitigation_id);
        $mitigation_controls_csv = $current_ids !== [] ? implode(',', $current_ids) : '';

        if (function_exists('ce_target_build_planning_rows')) {
            $rows = ce_target_build_planning_rows($internal_id, $mitigation_controls_csv, $mitigation_id);
            if (function_exists('ce_target_merge_contributions_into_rows')
                && function_exists('ce_target_contribution_map_for_risk')
            ) {
                $rows = ce_target_merge_contributions_into_rows(
                    $rows,
                    ce_target_contribution_map_for_risk($display_risk_id)
                );
            }
            $summary = ce_mitigation_compute_summary($internal_id, array_values(array_filter(
                $rows,
                static fn (array $r): bool => function_exists('ce_target_row_is_planned_layer')
                    ? ce_target_row_is_planned_layer($r)
                    : (($r['control_source'] ?? '') === 'target')
            )), 'planned');
            $table_body_html = ce_target_render_planning_table_body($rows, true, $internal_id);
        } else {
            $rows = ce_mitigation_build_rows($internal_id, $planned_csv, $mitigation_id, 'planned');
            $summary = ce_mitigation_compute_summary($internal_id, $rows, 'planned');
            $can_edit = true;
            $controls_readonly = false;

            ob_start();
            if ($rows === []) {
                global $escaper;
                echo "<tr><td colspan='" . ce_mitigation_table_colspan() . "' class='text-muted text-center'>" . $escaper->escapeHtml($lang['NoMitigationControlsForCE'] ?? 'No mitigation controls linked.') . "</td></tr>";
            } else {
                foreach ($rows as $row) {
                    ce_mitigation_render_table_row($row, $can_edit, $internal_id, $controls_readonly, 'planned');
                }
            }
            $table_body_html = ob_get_clean();
        }

        $summary = ce_mitigation_summary_apply_risk_recalc($summary, $risk_recalc, 'planned');
    } catch (Throwable $e) {
        error_log('ce_mitigation_sync_planned_controls: ' . $e->getMessage());

        return [
            'ok' => false,
            'error' => 'exception',
            'message' => $e->getMessage(),
        ];
    } finally {
        if (function_exists('ce_change_control_pop_context')) {
            ce_change_control_pop_context();
        }
    }

    return [
        'ok' => true,
        'summary' => $summary,
        'table_body_html' => $table_body_html,
        'control_ids' => $control_ids,
        'risk_scores' => $risk_recalc,
        'lifecycle' => function_exists('ce_lifecycle_build_ui_snapshot')
            ? ce_lifecycle_build_ui_snapshot($internal_id, $risk_recalc)
            : null,
    ];
}

/**
 * Sync mitigation_to_controls from multiselect, prune orphan CE rows, recompute risk scores.
 *
 * @param int[] $control_ids
 * @return array<string, mixed>
 */
function ce_mitigation_sync_linked_controls(
    int $display_risk_id,
    array $control_ids,
    string $status = 'current',
    string $tab_context = 'mitigation'
): array {
    global $lang;

    if (!has_permission('plan_mitigations') || is_risk_mgmt_viewer_role()) {
        return ['ok' => false, 'error' => 'permission_denied'];
    }

    $internal_id = get_internal_risk_id($display_risk_id);
    if ($internal_id <= 0) {
        return ['ok' => false, 'error' => 'invalid_risk'];
    }

    $mitigation_id = ce_mitigation_ensure_record($internal_id);
    if ($mitigation_id <= 0) {
        return ['ok' => false, 'error' => 'no_mitigation'];
    }

    if (!function_exists('ce_control_lifecycle_resolve_sync_path')) {
        require_once realpath(__DIR__ . '/ce_control_lifecycle.php');
    }

    $ctx = ce_control_lifecycle_normalize_context($tab_context, $status);
    $tab_context = $ctx['tab_context'];
    $status = $ctx['status'];

    $sync_path = ce_control_lifecycle_resolve_sync_path($tab_context, $status);
    $forbidden = ce_control_lifecycle_forbidden_message($sync_path);
    if ($forbidden !== null) {
        return ['ok' => false, 'error' => 'permission_denied', 'message' => $forbidden];
    }

    $control_ids = ce_control_lifecycle_filter_control_ids($control_ids);

    if ($sync_path === CE_SYNC_PLANNED_TARGET) {
        return ce_mitigation_sync_planned_controls($display_risk_id, $control_ids);
    }

    $block = ce_control_lifecycle_block_current_mutation($internal_id);
    if ($block !== null) {
        return ['ok' => false, 'error' => 'permission_denied', 'message' => $block];
    }

    if (!function_exists('ce_change_control_push_context')) {
        require_once realpath(__DIR__ . '/ce_change_control.php');
    }
    ce_change_control_push_context(ce_change_control_sync_meta($internal_id, $status));

    try {
        if (save_mitigation_controls($mitigation_id, $control_ids, []) === false) {
            return [
                'ok' => false,
                'error' => 'permission_denied',
                'message' => ce_control_lifecycle_block_current_mutation($internal_id)
                    ?? ($lang['SaveFailed'] ?? 'Save failed.'),
            ];
        }

        if (!function_exists('ce_ui_ensure_control_effectiveness_rows')) {
            require_once realpath(__DIR__ . '/ce_risk_scoring_ui.php');
        }
        ce_ui_ensure_control_effectiveness_rows($internal_id, $control_ids, 'current');

        if (!function_exists('ce_recalculate_risk_from_controls')) {
            require_once realpath(__DIR__ . '/ce_risk_calculator.php');
        }
        if (function_exists('ce_lifecycle_sync_enabled') && ce_lifecycle_sync_enabled()) {
            if (!function_exists('ce_recalculate_full')) {
                require_once realpath(__DIR__ . '/ce_lifecycle_sync.php');
            }
            $risk_recalc = ce_recalculate_full($internal_id, true);
        } else {
            $risk_recalc = ce_recalculate_risk_from_controls($internal_id, true);
        }

        $controls_csv = $control_ids !== [] ? implode(',', $control_ids) : '';
        $rows = ce_mitigation_build_rows($internal_id, $controls_csv, $mitigation_id, $status);
        $summary = ce_mitigation_compute_summary($internal_id, $rows, $status);
        $summary = ce_mitigation_summary_apply_risk_recalc($summary, $risk_recalc, $status);
        $can_edit = true;
        $controls_readonly = false;

        ob_start();
        if ($rows === []) {
            global $escaper;
            echo "<tr><td colspan='" . ce_mitigation_table_colspan() . "' class='text-muted text-center'>" . $escaper->escapeHtml($lang['NoMitigationControlsForCE'] ?? 'No mitigation controls linked.') . "</td></tr>";
        } else {
            foreach ($rows as $row) {
                ce_mitigation_render_table_row($row, $can_edit, $internal_id, $controls_readonly, $status);
            }
        }
        $table_body_html = ob_get_clean();
    } catch (Throwable $e) {
        error_log('ce_mitigation_sync_linked_controls: ' . $e->getMessage());

        return [
            'ok' => false,
            'error' => 'exception',
            'message' => $e->getMessage(),
        ];
    } finally {
        if (function_exists('ce_change_control_pop_context')) {
            ce_change_control_pop_context();
        }
    }

    return [
        'ok' => true,
        'summary' => $summary,
        'table_body_html' => $table_body_html,
        'control_ids' => $control_ids,
        'risk_scores' => $risk_recalc,
        'lifecycle' => function_exists('ce_lifecycle_build_ui_snapshot')
            ? ce_lifecycle_build_ui_snapshot($internal_id, $risk_recalc)
            : null,
    ];
}

/**
 * Whether CE (L/I) inputs may be edited in the unified controls table (distinct from can_edit guard flag).
 *
 * @param array<string, mixed> $ctx
 */
function ce_mitigation_panel_can_edit_ce(array $ctx): bool
{
    $mode = (string) ($ctx['mode'] ?? 'view');
    if ($mode !== 'edit') {
        return false;
    }
    if (empty($ctx['user_can_edit'])) {
        return false;
    }
    if (!empty($ctx['controls_readonly']) || !empty($ctx['controls_approval_locked'])) {
        return false;
    }

    $status = (string) ($ctx['status'] ?? 'current');
    $internal_id = (int) ($ctx['internal_id'] ?? 0);
    if ($internal_id > 0 && function_exists('ce_lifecycle_sync_enabled') && ce_lifecycle_sync_enabled()) {
        if (!function_exists('ce_lifecycle_enforce_edit_lock')) {
            require_once realpath(__DIR__ . '/ce_lifecycle_sync.php');
        }
        $lock = ce_lifecycle_enforce_edit_lock($internal_id);
        if ($status === 'planned' && empty($lock['allow_mitigation'])) {
            return false;
        }
        if ($status === 'current' && empty($lock['allow_current'])) {
            return false;
        }
    }

    return true;
}

/**
 * @param array<string, mixed> $row
 */
function ce_mitigation_row_allows_ce_edit(array $row, bool $can_edit_ce, bool $controls_readonly = false): bool
{
    if (!$can_edit_ce || $controls_readonly) {
        return false;
    }
    if (isset($row['row_editable']) && $row['row_editable'] === false) {
        return false;
    }

    return true;
}

/**
 * @return array<string, mixed>|null
 */
function ce_mitigation_unified_panel_context(
    int $risk_display_id,
    $mitigation_controls,
    int $mitigation_id,
    string $mode = 'view',
    string $status = 'current',
    string $tab_context = 'mitigation'
): ?array {
    if (!ce_mitigation_unified_ui_enabled()) {
        return null;
    }

    $internal_id = get_internal_risk_id($risk_display_id);
    if ($internal_id <= 0) {
        return null;
    }

    $import_locked = false;
    if (function_exists('risk_import_mode_is_imported')) {
        if (!function_exists('risk_import_mode_schema_ready')) {
            require_once realpath(__DIR__ . '/risk_import_mode.php');
        }
        $import_locked = risk_import_mode_is_imported($internal_id);
    }

    $mode = ($mode === 'edit') ? 'edit' : 'view';
    $status = ($status === 'planned') ? 'planned' : 'current';
    $tab_context = ($tab_context === 'target_risk') ? 'target_risk' : 'mitigation';

    if (function_exists('ce_guard_resolve_ui_for_render')) {
        require_once realpath(__DIR__ . '/ce_guard.php');
    }
    if (function_exists('ce_guard_snapshot_apply_panel_context')) {
        require_once realpath(__DIR__ . '/ce_guard_snapshot.php');
    }

    $guard_ui = function_exists('ce_guard_ui_resolve_state')
        ? ce_guard_ui_resolve_state($risk_display_id, $tab_context, $status, $mode)
        : (function_exists('ce_guard_resolve_ui_for_render')
            ? ce_guard_resolve_ui_for_render($risk_display_id, $tab_context, $status, $mode)
            : null);

    if (is_array($guard_ui)) {
        $can_edit = !empty($guard_ui['can_edit']);
        $user_can_edit = !empty($guard_ui['user_can_edit']);
        $controls_readonly = !empty($guard_ui['controls_readonly']);
        $controls_approval_locked = !empty($guard_ui['controls_approval_locked']);
        if ($import_locked) {
            $can_edit = false;
            $controls_readonly = true;
        }
    } else {
        $user_can_edit = has_permission('plan_mitigations') && !is_risk_mgmt_viewer_role() && !risk_view_only_mode((int) $risk_display_id);
        $can_edit = $mode === 'edit' && $user_can_edit;
        $controls_readonly = ($tab_context === 'target_risk' && $status === 'current');
        if ($controls_readonly) {
            $can_edit = false;
        }
        $controls_approval_locked = false;
        if ($import_locked) {
            $can_edit = false;
            $controls_readonly = true;
        }
        if ($status === 'current' && $tab_context !== 'target_risk') {
            if (!function_exists('ce_control_lifecycle_current_controls_locked')) {
                require_once realpath(__DIR__ . '/ce_control_lifecycle.php');
            }
            if (ce_control_lifecycle_current_controls_locked($internal_id)) {
                $can_edit = false;
                $controls_approval_locked = true;
            }
        }
    }

    $defer_summary = false;
    if (!function_exists('ce_hydration_should_defer_section')) {
        require_once realpath(__DIR__ . '/ce_hydration.php');
    }
    if (function_exists('ce_hydration_should_defer_section')) {
        $defer_summary = ce_hydration_should_defer_section('summary', $mode);
    }

    if (
        function_exists('ce_light_render_is_active')
        && ce_light_render_is_active()
        && $mode !== 'edit'
        && $defer_summary
    ) {
        $rows = [];
        $summary = [
            'control_count' => 0,
            'total_mitigation_percent' => 0.0,
            'total_mitigation_l' => 0.0,
            'total_mitigation_i' => 0.0,
            'inherent_score' => 0,
            'residual_score' => 0,
            'likelihood' => 0,
            'impact' => 0,
        ];
    } else {
        $rows = ce_mitigation_build_rows($internal_id, $mitigation_controls, $mitigation_id, $status);
        $summary = ce_mitigation_compute_summary($internal_id, $rows, $status);
    }

    // Target Risk SSOT: no planned RCE rows → show current controls as read-only inheritance.
    $planned_fallback_current = false;
    if ($status === 'planned' && $tab_context === 'target_risk') {
        $planned_db_rows = function_exists('ce_ui_db_control_rows')
            ? ce_ui_db_control_rows($internal_id, 'planned')
            : [];
        $planned_fallback_current = ($planned_db_rows === [] && $rows !== []);
        if ($planned_fallback_current) {
            $can_edit = false;
            $controls_readonly = true;
        }
        if (function_exists('error_log')) {
            $current_n = count(function_exists('ce_ui_db_control_rows') ? ce_ui_db_control_rows($internal_id, 'current') : []);
            error_log(sprintf(
                '[CE_CONTROLS_UI] risk_id=%d display_id=%d current=%d planned=%d ui_rows=%d planned_fallback_current=%d',
                $internal_id,
                $risk_display_id,
                $current_n,
                count($planned_db_rows),
                count($rows),
                $planned_fallback_current ? 1 : 0
            ));
        }
    }

    $panel_prefix = $status === 'planned' ? 'target-ce-unified-r' : 'mitigation-ce-unified-r';
    if ($tab_context === 'target_risk' && $status === 'current') {
        $panel_prefix = 'target-current-readonly-r';
    }

    $ctx = [
        'risk_display_id' => $risk_display_id,
        'mitigation_controls' => $mitigation_controls,
        'mitigation_id' => $mitigation_id,
        'internal_id' => $internal_id,
        'mode' => $mode,
        'status' => $status,
        'tab_context' => $tab_context,
        'controls_readonly' => $controls_readonly,
        'controls_approval_locked' => $controls_approval_locked,
        'user_can_edit' => $user_can_edit,
        'can_edit' => $can_edit,
        'lifecycle_phase' => ($status === 'planned') ? 'planned' : 'current',
        'planned_fallback_current' => $planned_fallback_current,
        'rows' => $rows,
        'summary' => $summary,
        'panel_id' => $panel_prefix . $risk_display_id,
    ];
    $ctx['can_edit_ce'] = ce_mitigation_panel_can_edit_ce($ctx);

    return $ctx;
}

/**
 * Inherent risk metadata for mitigation / risk-flow card (DE, L₀, I₀, score).
 *
 * @return array{de: float|int, l0: int, i0: int, score: int, level: string, color: string}
 */
function ce_mitigation_gather_inherent_meta(int $risk_display_id): array
{
    $empty = ['de' => 0, 'l0' => 0, 'i0' => 0, 'score' => 0, 'level' => '', 'color' => '#dee2e6'];

    if ($risk_display_id <= 0 || !function_exists('get_risk_scores')) {
        return $empty;
    }

    $scores = get_risk_scores($risk_display_id);
    if ($scores === false) {
        return $empty;
    }

    if (!function_exists('riskLevel')) {
        require_once __DIR__ . '/risk_calculation.php';
    }

    $inh = $scores['inherent'] ?? [];
    $l0 = (int) ($inh['L'] ?? 0);
    $i0 = (int) ($inh['I'] ?? 0);
    $inherent_score = (int) round((float) ($inh['score_display'] ?? $inh['score'] ?? 0));
    $inherent_disp = ce_risk_leg_level_display($l0, $i0, (float) $inherent_score);
    $inherent_level = (string) $inherent_disp['level'];

    $internal_id = get_internal_risk_id($risk_display_id);
    $de = $inherent_score;
    if ($internal_id > 0 && function_exists('db_open')) {
        $db = db_open();
        $stmt = $db->prepare('SELECT calculated_risk, CLASSIC_likelihood, CLASSIC_impact FROM risk_scoring WHERE id = :id LIMIT 1');
        $stmt->bindValue(':id', $internal_id, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        db_close($db);
        if (isset($row['calculated_risk']) && (float) $row['calculated_risk'] > 0) {
            $de = round((float) $row['calculated_risk'], 2);
        }
        if ($l0 <= 0 && isset($row['CLASSIC_likelihood'])) {
            $l0 = (int) $row['CLASSIC_likelihood'];
        }
        if ($i0 <= 0 && isset($row['CLASSIC_impact'])) {
            $i0 = (int) $row['CLASSIC_impact'];
        }
    }

    $color = ce_summary_score_indicator_color($l0, $i0, (float) $inherent_score);

    return [
        'de' => $de,
        'l0' => $l0,
        'i0' => $i0,
        'score' => $inherent_score,
        'level' => $inherent_level,
        'color' => $color,
    ];
}

/**
 * Current risk metadata for target risk-flow card (L, I, score).
 *
 * @return array{l: int, i: int, score: int, level: string, color: string}
 */
function ce_mitigation_gather_current_meta(int $risk_display_id): array
{
    $empty = ['l' => 0, 'i' => 0, 'score' => 0, 'level' => '', 'color' => '#dee2e6'];

    if ($risk_display_id <= 0 || !function_exists('get_risk_scores')) {
        return $empty;
    }

    $scores = get_risk_scores($risk_display_id);
    if ($scores === false) {
        return $empty;
    }

    if (!function_exists('riskLevel')) {
        require_once __DIR__ . '/risk_calculation.php';
    }

    $cur = $scores['current'] ?? [];
    $l = (int) ($cur['L'] ?? 0);
    $i = (int) ($cur['I'] ?? 0);
    $score = (int) round((float) ($cur['score_display'] ?? $cur['score'] ?? 0));
    $level_disp = ce_risk_leg_level_display($l, $i, (float) $score);
    $level = (string) $level_disp['level'];

    return [
        'l' => $l,
        'i' => $i,
        'score' => $score,
        'level' => $level,
        'color' => ce_summary_score_indicator_color($l, $i, (float) $score),
    ];
}

function ce_mitigation_format_fraction(float $fraction, int $decimals = 2): string
{
    return number_format(max(0.0, min(1.0, $fraction)), $decimals);
}

function ce_mitigation_delta_score_class(int $delta): string
{
    if ($delta === 0) {
        return 'risk-flow-delta--flat';
    }

    return $delta < 0 ? 'risk-flow-delta--down' : 'risk-flow-delta--up';
}

function ce_mitigation_mini_bar_html(
    float $from_score,
    float $to_score,
    int $max = 25,
    string $from_marker_class = 'risk-flow-mini-bar__marker--inh',
    string $to_marker_class = 'risk-flow-mini-bar__marker--cur',
    string $from_title = 'Inherent',
    string $to_title = 'Current'
): string {
    global $escaper;

    $from_pct = $max > 0 ? min(100.0, max(0.0, ($from_score / $max) * 100.0)) : 0.0;
    $to_pct = $max > 0 ? min(100.0, max(0.0, ($to_score / $max) * 100.0)) : 0.0;
    $from_color = ce_summary_score_indicator_color(
        (int) max(1, round($from_score / max(1, $max) * 5)),
        (int) max(1, round($from_score / max(1, $max) * 5)),
        $from_score
    );
    $to_color = ce_summary_score_indicator_color(
        (int) max(1, round($to_score / max(1, $max) * 5)),
        (int) max(1, round($to_score / max(1, $max) * 5)),
        $to_score
    );

    return "
        <div class='risk-flow-mini-bar' title='" . $escaper->escapeHtml('Risk score 1–' . $max) . "'>
            <div class='risk-flow-mini-bar__track'>
                <span class='risk-flow-mini-bar__marker " . $escaper->escapeHtml($from_marker_class) . "'
                    style='left:" . $escaper->escapeHtml((string) $from_pct) . "%;background-color:" . $escaper->escapeHtml($from_color) . ";'
                    title='" . $escaper->escapeHtml($from_title) . "'></span>
                <span class='risk-flow-mini-bar__marker " . $escaper->escapeHtml($to_marker_class) . "'
                    style='left:" . $escaper->escapeHtml((string) $to_pct) . "%;background-color:" . $escaper->escapeHtml($to_color) . ";'
                    title='" . $escaper->escapeHtml($to_title) . "'></span>
            </div>
        </div>
    ";
}

/**
 * Top controls by effective CE (derived scalar), for risk-flow card summary only.
 *
 * @param array<int, array<string, mixed>> $rows
 * @return array<int, array<string, mixed>>
 */
function ce_mitigation_top_controls_by_effectiveness(array $rows, int $limit = 3): array
{
    if ($rows === [] || $limit <= 0) {
        return [];
    }

    $eligible = array_values(array_filter($rows, static function (array $row): bool {
        return empty($row['de_zero']);
    }));

    usort($eligible, static function (array $a, array $b): int {
        $eff_a = ce_mitigation_derived_scalar_ce(
            (float) ($a['effective_l'] ?? 0),
            (float) ($a['effective_i'] ?? 0)
        );
        $eff_b = ce_mitigation_derived_scalar_ce(
            (float) ($b['effective_l'] ?? 0),
            (float) ($b['effective_i'] ?? 0)
        );

        return $eff_b <=> $eff_a;
    });

    return array_slice($eligible, 0, $limit);
}

/**
 * Single top-control line in risk-flow card (name + effective CE only).
 *
 * @param array<string, mixed> $row
 */
function ce_mitigation_render_risk_flow_top_control_item(array $row): void
{
    global $escaper;

    $cid = (int) ($row['control_id'] ?? 0);
    $label = trim((string) ($row['control_number'] ?? '') . ' ' . (string) ($row['control_name'] ?? ''));
    if ($label === '') {
        $label = '#' . $cid;
    }

    $eff_l = (float) ($row['effective_l'] ?? 0);
    $eff_i = (float) ($row['effective_i'] ?? 0);
    $eff_scalar = ce_mitigation_derived_scalar_ce($eff_l, $eff_i);
    $eff_tip = ce_mitigation_eff_tooltip_text(
        (float) ($row['de_l'] ?? 0),
        (float) ($row['de_i'] ?? 0),
        (float) ($row['ce_l'] ?? 0),
        (float) ($row['ce_i'] ?? 0),
        $eff_l,
        $eff_i
    );

    echo "
        <li class='risk-flow-top-control-item d-flex justify-content-between align-items-start gap-2 py-1'
            data-control-id='" . $cid . "'>
            <span class='risk-flow-top-control-name' title='" . $escaper->escapeHtml($label) . "'>"
        . $escaper->escapeHtml($label) . "
            </span>
            <span class='risk-flow-top-control-eff flex-shrink-0 "
        . $escaper->escapeHtml(ce_mitigation_eff_band_class($eff_scalar)) . "' title='"
        . $escaper->escapeHtml($eff_tip) . "'>"
        . $escaper->escapeHtml(ce_mitigation_format_fraction($eff_scalar)) . "
            </span>
        </li>
    ";
}

/**
 * L/I indicator HTML for risk-flow card column (layered/norm aware).
 *
 * @param array<string, mixed>|null $leg
 */
function ce_mitigation_risk_flow_lia_indicator_html($leg, int $ordinal, string $axis): string
{
    if (is_array($leg)) {
        if (!empty($leg['layered_model']) && function_exists('ce_layered_format_ordinal_display')) {
            $ord = (int) ($axis === 'likelihood'
                ? ($leg['L_final'] ?? $leg['L'] ?? $ordinal)
                : ($leg['I_final'] ?? $leg['I'] ?? $ordinal));
            $disp = ce_layered_format_ordinal_display($ord, $axis);

            return ce_render_lia_level_indicator($ord, $axis, $disp);
        }
        if (!empty($leg['norm_model']) && function_exists('ce_layered_format_ordinal_display')) {
            $ord = (int) ($axis === 'likelihood' ? ($leg['L'] ?? $ordinal) : ($leg['I'] ?? $ordinal));
            $disp = ce_layered_format_ordinal_display($ord, $axis);

            return ce_render_lia_level_indicator($ord, $axis, $disp);
        }
    }

    if ($ordinal > 0) {
        return ce_render_lia_level_indicator($ordinal, $axis);
    }

    return "<span class='text-muted'>—</span>";
}

/**
 * Whether L/I in the risk-flow card is editable (LI_BASED; mitigation current or target-risk planned).
 */
function ce_mitigation_risk_flow_lia_edit_enabled(
    int $internal_risk_id,
    string $phase,
    string $mode,
    string $tab_context = 'mitigation'
): bool {
    if ($mode !== 'edit' || $internal_risk_id <= 0) {
        return false;
    }
    if ($phase === 'current' && $tab_context !== 'mitigation') {
        return false;
    }
    if ($phase === 'planned' && $tab_context !== 'target_risk') {
        return false;
    }
    if ($phase !== 'current' && $phase !== 'planned') {
        return false;
    }
    if ($phase === 'planned' && $tab_context === 'target_risk') {
        if (!function_exists('risk_target_li_edit_enabled')) {
            require_once realpath(__DIR__ . '/risk_target_treatment.php');
        }

        return risk_target_li_edit_enabled($internal_risk_id);
    }
    if ($phase === 'current' && $tab_context === 'mitigation') {
        if (!function_exists('risk_current_li_edit_enabled')) {
            require_once realpath(__DIR__ . '/risk_reassessment.php');
        }

        return risk_current_li_edit_enabled($internal_risk_id);
    }
    if (!function_exists('risk_reassessment_ui_enabled')) {
        require_once realpath(__DIR__ . '/risk_reassessment.php');
    }

    return risk_reassessment_ui_enabled($internal_risk_id);
}

/**
 * Current / target L and I column in the risk-flow card split row.
 *
 * @param array<string, mixed>|false $risk_scores
 */
function ce_mitigation_render_risk_flow_lia_panel(
    int $l_ord,
    int $i_ord,
    string $phase = 'current',
    $risk_scores = false,
    string $mode = 'view',
    int $internal_risk_id = 0,
    string $tab_context = 'mitigation'
): void {
    global $lang, $escaper;

    $score_phase = ($phase === 'planned') ? 'target' : 'current';
    if ($phase === 'planned') {
        $panel_title = $lang['TargetRisk'] ?? 'Target Risk';
    } else {
        $panel_title = $lang['CurrentRisk'] ?? 'Current Risk';
    }
    $likelihood_label = $lang['Likelihood'] ?? 'Likelihood';
    $impact_label = $lang['Impact'] ?? 'Impact';

    $leg = (is_array($risk_scores) && isset($risk_scores[$score_phase]) && is_array($risk_scores[$score_phase]))
        ? $risk_scores[$score_phase]
        : null;
    $lia_edit = ce_mitigation_risk_flow_lia_edit_enabled($internal_risk_id, $phase, $mode, $tab_context);
    $l_value = (is_array($leg) && isset($leg['L'])) ? (int) $leg['L'] : $l_ord;
    $i_value = (is_array($leg) && isset($leg['I'])) ? (int) $leg['I'] : $i_ord;
    $l_html = ce_mitigation_risk_flow_lia_indicator_html($leg, $l_ord, 'likelihood');
    $i_html = ce_mitigation_risk_flow_lia_indicator_html($leg, $i_ord, 'impact');

    $likelihood_field = ($phase === 'planned') ? 'target_likelihood' : 'current_likelihood';
    $impact_field = ($phase === 'planned') ? 'target_impact' : 'current_impact';
    $reason_field = ($phase === 'planned') ? 'target_risk_adjustment_reason' : 'reassessment_reason';
    $reason_label = ($phase === 'planned')
        ? ($lang['TargetRiskAdjustmentReason'] ?? 'Target risk adjustment reason')
        : ($lang['ReassessmentReason'] ?? 'Reassessment reason');
    $reason_hint = ($phase === 'planned')
        ? ($lang['TargetRiskAdjustmentReasonHint'] ?? 'Required when changing target likelihood or impact.')
        : ($lang['ReassessmentReasonHint'] ?? 'Required when changing current likelihood or impact.');
    $reason_id = ($phase === 'planned') ? 'risk-flow-target-adjustment-reason' : 'risk-flow-reassessment-reason';
    $evidence_id = ($phase === 'planned') ? 'risk-flow-target-adjustment-evidence' : '';
    $evidence_label = $lang['TargetRiskAdjustmentEvidence'] ?? 'Evidence';
    $evidence_hint = $lang['TargetRiskAdjustmentEvidenceHint'] ?? 'Supporting evidence for target L/I change (e.g. audit report, assessment).';

    $panel_class = 'risk-flow-lia-panel h-100' . ($lia_edit ? ' risk-flow-lia-panel--edit' : '');

    echo "
        <div class='" . $escaper->escapeHtml($panel_class) . "'
            data-original-likelihood='" . $escaper->escapeHtml((string) $l_value) . "'
            data-original-impact='" . $escaper->escapeHtml((string) $i_value) . "'>
            <button class='btn btn-sm btn-light border w-100 text-start risk-flow-lia-toggle pe-none'
                type='button' aria-expanded='true' tabindex='-1'>
                <span class='fw-semibold'>" . $escaper->escapeHtml($panel_title) . "</span>
            </button>
            <div class='collapse show risk-flow-lia-collapse'>
                <div class='risk-flow-lia-body border border-top-0 rounded-bottom bg-white p-2'>
    ";

    if ($lia_edit) {
        echo "
                    <div class='d-flex flex-wrap align-items-center gap-2 mb-2 risk-flow-lia-line risk-flow-lia-line--row'>
                        <span class='text-muted small'>" . $escaper->escapeHtml($likelihood_label) . ":</span>
                        <div class='risk-flow-lia-likelihood flex-grow-1' style='min-width: 5rem; max-width: 8rem;'>" . create_dropdown('likelihood', $l_value, $likelihood_field, false, false, true) . "</div>
                        <span class='text-muted small'>" . $escaper->escapeHtml($impact_label) . ":</span>
                        <div class='risk-flow-lia-impact flex-grow-1' style='min-width: 5rem; max-width: 8rem;'>" . create_dropdown('impact', $i_value, $impact_field, false, false, true) . "</div>
                    </div>
                    <div class='risk-flow-lia-line'>
                        <label class='text-muted small d-block mb-1' for='" . $escaper->escapeHtml($reason_id) . "'>" . $escaper->escapeHtml($reason_label) . "</label>
                        <textarea class='form-control form-control-sm' id='" . $escaper->escapeHtml($reason_id) . "' name='" . $escaper->escapeHtml($reason_field) . "' rows='2' placeholder='" . $escaper->escapeHtml($reason_hint) . "'></textarea>
                    </div>
        ";
        if ($phase === 'planned') {
            echo "
                    <div class='risk-flow-lia-line mt-2'>
                        <label class='text-muted small d-block mb-1' for='" . $escaper->escapeHtml($evidence_id) . "'>" . $escaper->escapeHtml($evidence_label) . "</label>
                        <textarea class='form-control form-control-sm' id='" . $escaper->escapeHtml($evidence_id) . "' name='target_risk_adjustment_evidence' rows='2' placeholder='" . $escaper->escapeHtml($evidence_hint) . "'></textarea>
                    </div>
            ";
        }
    } else {
        echo "
                    <div class='d-flex flex-wrap align-items-center gap-2 risk-flow-lia-line risk-flow-lia-line--row'>
                        <span class='text-muted small'>" . $escaper->escapeHtml($likelihood_label) . ":</span>
                        <span class='risk-flow-lia-likelihood'>" . $l_html . "</span>
                        <span class='text-muted small ms-1'>" . $escaper->escapeHtml($impact_label) . ":</span>
                        <span class='risk-flow-lia-impact'>" . $i_html . "</span>
                    </div>
        ";
    }

    echo "
                </div>
            </div>
        </div>
    ";
}

/**
 * Compact "Risk Flow Card" — mitigation: inherent → current; target: current → target.
 *
 * @param array<string, mixed> $ctx     Panel context from ce_mitigation_unified_panel_context()
 * @param array<string, mixed> $options show_explain, show_gap, show_degradation (P0.4 flow-card unification)
 */
function ce_mitigation_render_risk_flow_card(array $ctx, array $options = []): void
{
    global $lang, $escaper;

    $summary = (array) ($ctx['summary'] ?? []);
    $rows = (array) ($ctx['rows'] ?? []);
    $risk_display_id = (int) ($ctx['risk_display_id'] ?? 0);
    $panel_id = (string) ($ctx['panel_id'] ?? '');
    $phase = (($ctx['status'] ?? 'current') === 'planned') ? 'planned' : 'current';

    $to_score = (int) round((float) ($summary['residual_score'] ?? 0));
    $to_level = (string) ($summary['risk_level'] ?? '');
    $to_l = (int) ($summary['likelihood'] ?? 0);
    $to_i = (int) ($summary['impact'] ?? 0);
    $to_color = (string) ($summary['color_score'] ?? ce_summary_score_indicator_color($to_l, $to_i, (float) $to_score));

    $inh_meta = [];
    if ($phase === 'planned') {
        $cur_meta = ce_mitigation_gather_current_meta($risk_display_id);
        $from_score = (int) ($cur_meta['score'] ?? 0);
        $from_level = (string) ($cur_meta['level'] ?? '');
        $from_l = (int) ($cur_meta['l'] ?? 0);
        $from_i = (int) ($cur_meta['i'] ?? 0);
        $from_color = (string) ($cur_meta['color'] ?? '#dee2e6');
        $from_label = $lang['CurrentRisk'] ?? 'Current Risk';
        $to_label = $lang['TargetRisk'] ?? 'Target Risk';
        $controls_title = $lang['TargetControlEffectiveness'] ?? 'Target Control Effectiveness';
        $mit_label = $lang['TargetCeTotalMitigation'] ?? 'Total target CE';
        $formula_mit = $lang['TargetCeFormulaNote']
            ?? 'Target CE = planned control effectiveness aggregated per axis; score = L×I (1–25).';
        $controls_count_label = $lang['TargetControls'] ?? 'Target controls';
        $empty_controls = $lang['NoMitigationControlsForCE'] ?? 'No mitigation controls linked.';
    } else {
        $inh_meta = ce_mitigation_gather_inherent_meta($risk_display_id);
        $from_score = (int) ($inh_meta['score'] ?? 0);
        $from_level = (string) ($inh_meta['level'] ?? '');
        $from_l = (int) ($inh_meta['l0'] ?? 0);
        $from_i = (int) ($inh_meta['i0'] ?? 0);
        $from_color = (string) ($inh_meta['color'] ?? '#dee2e6');
        $from_label = $lang['InherentRisk'] ?? 'Inherent Risk';
        $to_label = $lang['CurrentRisk'] ?? 'Current Risk';
        $controls_title = $lang['CurrentControlEffectiveness'] ?? 'Current Control Effectiveness';
        $mit_label = $lang['MitigationCeTotalMitigation'] ?? 'Mitigation';
        $formula_mit = $lang['MitigationCeFormulaNote']
            ?? 'Total mitigation = 1 − Π(1 − effective CE); effective = DE × CE per control.';
        $controls_count_label = $lang['MitigationCeControlCount'] ?? 'Controls';
        $empty_controls = $lang['NoMitigationControlsForCE'] ?? 'No mitigation controls linked.';
    }

    $from_pill_class = $phase === 'planned' ? 'risk-flow-score-pill--cur' : 'risk-flow-score-pill--inh';
    $to_pill_class = $phase === 'planned' ? 'risk-flow-score-pill--tgt' : 'risk-flow-score-pill--cur';
    $from_score_extra_class = $phase === 'planned' ? 'risk-flow-cur-score-value' : 'risk-flow-inh-score-value';
    $from_level_class = $phase === 'planned' ? 'risk-flow-cur-level' : 'risk-flow-inh-level';
    $to_level_class = $phase === 'planned' ? 'risk-flow-tgt-level' : 'risk-flow-cur-level';
    if ($phase === 'planned') {
        $mini_bar_html = ce_mitigation_mini_bar_html(
            (float) $from_score,
            (float) $to_score,
            25,
            'risk-flow-mini-bar__marker--cur',
            'risk-flow-mini-bar__marker--tgt',
            $from_label,
            $to_label
        );
    } else {
        $mini_bar_html = ce_mitigation_mini_bar_html((float) $from_score, (float) $to_score);
    }

    $delta = $to_score - $from_score;
    $delta_class = ce_mitigation_delta_score_class($delta);
    $delta_sign = $delta > 0 ? '+' : '';

    $mit_l = (float) ($summary['total_mitigation_l'] ?? 0);
    $mit_i = (float) ($summary['total_mitigation_i'] ?? 0);
    $mit_total = (float) ($summary['total_mitigation_percent'] ?? 0);
    $derived_scalar = ce_mitigation_derived_scalar_ce($mit_l, $mit_i);
    $count = (int) ($summary['control_count'] ?? 0);

    $formula_derived = $lang['DerivedCEScalarHint'] ?? '1 − (1−CE_L)(1−CE_I); display only';
    $top_controls_label = $lang['RiskFlowTopControlsByEff'] ?? 'Top controls by effectiveness';
    $collapse_id = 'risk-flow-controls-' . $escaper->escapeHtml($panel_id);

    $audit_tab = function_exists('ce_panel_audit_tab_from_context')
        ? ce_panel_audit_tab_from_context((string) ($ctx['tab_context'] ?? 'mitigation'), (string) ($ctx['status'] ?? 'current'))
        : 'mitigation_risk';
    $summary_marker = function_exists('ce_panel_audit_marker')
        ? ce_panel_audit_marker(ce_panel_audit_panel_key($audit_tab, 'summary'))
        : '';
    $effectiveness_marker = function_exists('ce_panel_audit_marker')
        ? ce_panel_audit_marker(ce_panel_audit_panel_key($audit_tab, 'effectiveness'))
        : '';
    $score_panel_id = function_exists('ce_panel_audit_panel_key')
        ? ce_panel_audit_panel_key($audit_tab, 'score')
        : 'risk_score';

    $l_from_html = $from_l > 0 ? ce_render_lia_level_indicator($from_l, 'likelihood') : '—';
    $l_to_html = $to_l > 0 ? ce_render_lia_level_indicator($to_l, 'likelihood') : '—';
    $i_from_html = $from_i > 0 ? ce_render_lia_level_indicator($from_i, 'impact') : '—';
    $i_to_html = $to_i > 0 ? ce_render_lia_level_indicator($to_i, 'impact') : '—';

    $manual_target_li_attr = '';
    $manual_current_li_attr = '';
    if ($phase === 'planned') {
        $internal_for_li = (int) ($ctx['internal_id'] ?? 0);
        if ($internal_for_li > 0) {
            if (!function_exists('risk_fetch_scoring_row_for_li')) {
                require_once realpath(__DIR__ . '/risk_import_mode.php');
            }
            $li_row = risk_fetch_scoring_row_for_li($internal_for_li);
            if (is_array($li_row) && !empty($li_row['manual_override_target'])) {
                $manual_target_li_attr = " data-manual-target-li='1'";
            }
        }
    } elseif ($phase === 'current') {
        $internal_for_li = (int) ($ctx['internal_id'] ?? 0);
        if ($internal_for_li > 0) {
            if (!function_exists('risk_fetch_scoring_row_for_li')) {
                require_once realpath(__DIR__ . '/risk_import_mode.php');
            }
            $li_row = risk_fetch_scoring_row_for_li($internal_for_li);
            if (is_array($li_row) && !empty($li_row['manual_override_current'])) {
                $manual_current_li_attr = " data-manual-current-li='1'";
            }
        }
    }

    echo "
        <div class='risk-flow-card mitigation-ce-summary-panel' data-ce-phase='" . $escaper->escapeHtml($phase) . "'" . $manual_target_li_attr . $manual_current_li_attr . $summary_marker . ">
            <div class='risk-flow-card__header d-flex flex-wrap align-items-center gap-2 mb-1'>
                <div class='risk-flow-card__scores flex-grow-1'>
                    <span class='risk-flow-score-pill risk-flow-score-pill--from " . $escaper->escapeHtml($from_pill_class) . "'
                        style='background-color:" . $escaper->escapeHtml($from_color) . ";'
                        title='" . $escaper->escapeHtml($from_label) . "'>
                        <span class='risk-flow-from-score-value " . $escaper->escapeHtml($from_score_extra_class) . "'>" . $escaper->escapeHtml((string) $from_score) . "</span>
                        <span class='risk-flow-score-level'>(<span class='risk-flow-from-level " . $escaper->escapeHtml($from_level_class) . "'>" . $escaper->escapeHtml($from_level) . "</span>)</span>
                    </span>
                    <span class='risk-flow-arrow mx-1' aria-hidden='true'>→</span>
                    <span class='risk-flow-score-pill risk-flow-score-pill--to " . $escaper->escapeHtml($to_pill_class) . "'
                        style='background-color:" . $escaper->escapeHtml($to_color) . ";'
                        title='" . $escaper->escapeHtml($to_label) . "'>
                        <span class='risk-flow-to-score-value risk-flow-cur-score-value mitigation-ce-val-residual'>" . $escaper->escapeHtml((string) $to_score) . "</span>
                        <span class='risk-flow-score-level'>(<span class='risk-flow-to-level " . $escaper->escapeHtml($to_level_class) . "'>" . $escaper->escapeHtml($to_level) . "</span>)</span>
                    </span>
                </div>
                <span class='badge bg-light text-dark border risk-flow-control-count'>
                    <span class='mitigation-ce-val-count'>" . (int) $count . "</span>
                    " . $escaper->escapeHtml($controls_count_label) . "
                </span>
                " . $mini_bar_html . "
            </div>

            <div class='risk-flow-card__subline text-muted small mb-2'>
                <span class='risk-flow-lia-inline d-inline-flex align-items-center gap-1'>L:
                    <span class='risk-flow-l-from'>" . $l_from_html . "</span>
                    <span aria-hidden='true'>→</span>
                    <span class='risk-flow-l-to'>" . $l_to_html . "</span></span>
                <span class='mx-2'>|</span>
                <span class='risk-flow-lia-inline d-inline-flex align-items-center gap-1'>I:
                    <span class='risk-flow-i-from'>" . $i_from_html . "</span>
                    <span aria-hidden='true'>→</span>
                    <span class='risk-flow-i-to'>" . $i_to_html . "</span></span>
                <span class='mx-2'>|</span>
                <span class='risk-flow-delta " . $escaper->escapeHtml($delta_class) . "'>
                    Δ Score: <span class='risk-flow-delta-score'>" . $escaper->escapeHtml($delta_sign . (string) $delta) . "</span>
                </span>
            </div>
    ";

    $risk_scores = ($risk_display_id > 0 && function_exists('get_risk_scores'))
        ? get_risk_scores($risk_display_id)
        : false;

    if ($risk_scores !== false && $phase !== 'planned') {
        // Current Risk tab: explain stays in the split column.
        // Target Risk explain summary is rendered below as a sibling of Gap / Decision
        // so vertical spacing matches those panels.
        echo "
            <div class='row g-2 risk-flow-card__split align-items-stretch'>
                <div class='col-12'>
        ";
        ce_render_current_risk_explain_panel($risk_scores, [
            'inline' => true,
            'collapse_id' => 'risk-flow-current-explain-' . $panel_id,
            'audit_panel' => $score_panel_id,
        ]);
        echo "
                </div>
            </div>
        ";
    }

    // FEATURE FLAG (P0.4): absorb gap / degradation / explain into flow card
    if ($options !== [] && ce_ui_unification_enabled() && ce_use_unified_flow_card()) {
        $show_explain = !empty($options['show_explain'])
            && !ce_ui_should_use_unified_simulation();
        $show_gap = !empty($options['show_gap']);
        $show_degradation = !empty($options['show_degradation']);

        // Target explain summary + gap + decision share the same collapsed-block rhythm.
        if ($phase === 'planned' && $risk_scores !== false) {
            echo "<div class='collapsed-block risk-flow-card__explain-summary mt-2'>";
            ce_render_target_risk_explain_summary_panel($risk_scores, [
                'collapsed' => true,
                'collapse_id' => 'risk-flow-target-explain-summary-' . $panel_id,
                'audit_panel' => $score_panel_id,
            ]);
            echo '</div>';
        }

        if ($show_explain && $phase === 'planned' && $risk_display_id > 0) {
            echo "<div class='collapsed-block risk-flow-card__explain mt-2'>";
            if (function_exists('ce_render_phase6_target_optimization_panel')) {
                ce_render_phase6_target_optimization_panel($risk_display_id, ['nested' => true]);
            }
            echo '</div>';
        }

        if ($show_gap && $phase === 'planned' && $risk_display_id > 0) {
            $gapPanel = realpath(__DIR__ . '/../modules/risk/components/target_gap_panel.php');
            if ($gapPanel !== false) {
                require_once $gapPanel;
            }
            if (function_exists('ce_render_target_gap_panel')) {
                echo "<div class='collapsed-block risk-flow-card__gap mt-2'>";
                ce_render_target_gap_panel($risk_display_id);
                echo '</div>';
            }
        }

        if ($show_degradation && $risk_scores !== false && function_exists('ce_render_degradation_warning_panel')) {
            echo "<div class='collapsed-block risk-flow-card__degradation mt-2'>";
            ce_render_degradation_warning_panel($risk_scores);
            echo '</div>';
        }
    } elseif ($phase === 'planned' && $risk_scores !== false) {
        // Unified flow card off: keep explain summary in-card without sibling gap/decision.
        echo "<div class='collapsed-block risk-flow-card__explain-summary mt-2'>";
        ce_render_target_risk_explain_summary_panel($risk_scores, [
            'collapsed' => true,
            'collapse_id' => 'risk-flow-target-explain-summary-' . $panel_id,
            'audit_panel' => $score_panel_id,
        ]);
        echo '</div>';
    }

    echo "
        </div>
    ";
}

/**
 * @deprecated Use ce_mitigation_render_risk_flow_card() via display_mitigation_ce_summary_top().
 */
function display_mitigation_inherent_risk_section(int $risk_display_id): void
{
    // Retained for backward compatibility; no standalone output.
}

/**
 * Section wrapper heading for CE blocks (current or planned).
 */
function display_mitigation_ce_section_heading(string $phase): void
{
    global $lang, $escaper;

    $phase = ($phase === 'planned') ? 'planned' : 'current';
    $title = $phase === 'planned'
        ? ($lang['TargetControlEffectiveness'] ?? 'Target Control Effectiveness')
        : ($lang['CurrentControlEffectiveness'] ?? 'Current Control Effectiveness');
    $hint = $phase === 'planned'
        ? ($lang['TargetRiskPlannedControlsHint']
            ?? 'Target reflects the future posture: current controls plus planned target controls (union). Planned CE alone does not drive the score.')
        : ($lang['MitigationCeDrivesRiskHint']
            ?? 'Current Risk is calculated from Operating Control Effectiveness (OCE). Design Effectiveness is informational.');

    echo "
        <section class='mitigation-section mitigation-section-ce mb-2' data-ce-phase='" . $escaper->escapeHtml($phase) . "'>
            <div class='d-flex flex-wrap align-items-center gap-2 mb-2'>
                <h5 class='h6 fw-semibold mb-0'>" . $escaper->escapeHtml($title) . "</h5>
                <span class='text-muted small'><i class='fa fa-info-circle'></i> " . $escaper->escapeHtml($hint) . "</span>
            </div>
    ";
}

function display_mitigation_ce_section_end(): void
{
    echo '</section>';
}

/**
 * Mitigation metadata block (solution, owner, planning) — no scoring inputs.
 */
function display_mitigation_details_section_begin(): void
{
    global $lang, $escaper;

    echo "
        <section class='mitigation-section mitigation-section-details mb-3'>
            <h5 class='h6 fw-semibold mb-2'>" . $escaper->escapeHtml($lang['MitigationDetails'] ?? 'Mitigation Details') . "</h5>
    ";
}

function display_mitigation_details_section_end(): void
{
    echo '</section>';
}

/**
 * Imported-risk notice + convert-to-control-based action (outside hydrated summary).
 */
/**
 * @deprecated Replaced by risk_mitigation_render_status_bar() on Mitigation Current.
 */
function ce_mitigation_render_import_convert_banner(int $risk_display_id): void
{
    // Stacked import/CE banners were replaced by the ultra-compact status bar.
}

/**
 * Emit convert banner when unified CE mitigation UI is active.
 */
function ce_mitigation_maybe_render_import_convert_banner_at_tab_top(int $risk_display_id): void
{
    if ($risk_display_id <= 0) {
        return;
    }
    if (!function_exists('ce_ui_is_active')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring_ui.php');
    }
    if (!ce_ui_is_active()) {
        return;
    }
    if (!ce_mitigation_unified_ui_enabled()) {
        return;
    }

    ce_mitigation_render_import_convert_banner($risk_display_id);
}

/**
 * CE summary cards (Total mitigation, Residual risk, Controls) at the top of the mitigation tab.
 */
function display_mitigation_ce_summary_top(
    int $risk_display_id,
    $mitigation_controls,
    int $mitigation_id,
    string $mode = 'view',
    string $status = 'current',
    ?callable $after_risk_flow_card = null,
    string $tab_context = 'mitigation'
): void {
    if (function_exists('ce_hydration_should_defer_section')
        && ce_hydration_should_defer_section('summary', $mode)) {
        $action = (string) ($GLOBALS['ce_edit_action'] ?? '');
        ce_hydration_emit_section_placeholder('summary', $risk_display_id, $tab_context, $mode, [
            'status' => $status,
            'action' => $action,
        ]);

        return;
    }

    $ctx = ce_mitigation_unified_panel_context($risk_display_id, $mitigation_controls, $mitigation_id, $mode, $status, $tab_context);
    if ($ctx === null) {
        return;
    }

    global $escaper;

    if (!function_exists('log_debug')) {
        require_once __DIR__ . '/risk_calculation.php';
    }
    $scores = get_risk_scores_by_internal_id((int) $ctx['internal_id']);
    if ($scores !== false) {
        log_debug([
            'page' => $status === 'planned' ? 'target_risk' : 'mitigation',
            'risk_id' => $risk_display_id,
            'current_risk' => (float) ($scores['current']['score_display'] ?? $scores['current']['score'] ?? 0),
            'target_risk' => (float) ($scores['target']['score_display'] ?? $scores['target']['score'] ?? 0),
            'current_L' => (int) ($scores['current']['L'] ?? 0),
            'current_I' => (int) ($scores['current']['I'] ?? 0),
            'target_L' => (int) ($scores['target']['L'] ?? 0),
            'target_I' => (int) ($scores['target']['I'] ?? 0),
        ]);
    }

    ce_mitigation_unified_assets_emit_once();

    $summary_complete_attr = ($scores !== false) ? " data-ce-summary-complete='1'" : '';

    $wrapper_class = $status === 'planned' ? 'target-ce-summary-top' : 'mitigation-ce-summary-top';
    echo "<div class='" . $escaper->escapeHtml($wrapper_class) . " mb-3' data-ce-panel-id='" . $escaper->escapeHtml((string) $ctx['panel_id']) . "'" . $summary_complete_attr . ">";

    $flow_card_options = [];
    if (ce_ui_unification_enabled() && ce_use_unified_flow_card()) {
        $flow_card_options = [
            'show_explain' => true,
            'show_gap' => ($status === 'planned'),
            'show_degradation' => true,
        ];
    }
    ce_mitigation_render_risk_flow_card($ctx, $flow_card_options);

    if ($after_risk_flow_card !== null) {
        $after_risk_flow_card();
    }

    // When Treatment sub-tabs exist, DI lives in Decision Intelligence (not summary).
    // Skip Mitigation embed too so only one panel is rendered per page.
    $skip_embedded_di = false;
    if (!function_exists('risk_treatment_subtabs_enabled')) {
        $treatmentUi = realpath(__DIR__ . '/risk_treatment_ui.php');
        if ($treatmentUi !== false) {
            require_once $treatmentUi;
        }
    }
    if (function_exists('risk_treatment_subtabs_enabled') && risk_treatment_subtabs_enabled()) {
        $skip_embedded_di = ($tab_context === 'target_risk' || $tab_context === 'mitigation');
    }
    if (!$skip_embedded_di) {
        if (!function_exists('ce_maybe_render_embedded_ai_decision_panel')) {
            $aiPanelUi = realpath(__DIR__ . '/ce_ai/ce_risk_decision_panel_ui.php');
            if ($aiPanelUi !== false) {
                require_once $aiPanelUi;
            }
        }
        if (function_exists('ce_maybe_render_embedded_ai_decision_panel')) {
            ce_maybe_render_embedded_ai_decision_panel($risk_display_id, $scores !== false ? $scores : false);
        }
    }

    // Treatment stacked panels: Controls + Decision Intelligence render above degradation policy.
    $defer_intel_for_treatment_panels = (in_array($tab_context, ['target_risk', 'mitigation'], true)
        && function_exists('risk_treatment_subtabs_enabled')
        && risk_treatment_subtabs_enabled());
    if ($scores !== false && !$defer_intel_for_treatment_panels) {
        // FEATURE FLAG (P0.1): intelligence panels render on primary tab only
        if (ce_ui_should_render_summary_intelligence($tab_context)) {
            ce_render_summary_intelligence_panels(
                $risk_display_id,
                $scores,
                $mitigation_controls,
                $mitigation_id,
                $mode,
                $status,
                $tab_context
            );
        }
    }

    echo '</div>';
}

/**
 * Intelligence panels under CE summary (degradation policy first).
 *
 * @param array<string, mixed>|false $scores
 */
function ce_render_summary_intelligence_panels(
    int $risk_display_id,
    $scores,
    $mitigation_controls = null,
    int $mitigation_id = 0,
    string $mode = 'view',
    string $status = 'current',
    string $tab_context = 'mitigation'
): void {
    global $escaper;

    // FEATURE FLAG (P0.1): skip intelligence on non-primary tab
    if (!ce_ui_should_render_summary_intelligence($tab_context)) {
        return;
    }

    if (function_exists('ce_hydration_should_defer_intelligence')
        && ce_hydration_should_defer_intelligence($mode)) {
        if (!function_exists('ce_hydration_emit_section_placeholder')) {
            require_once realpath(__DIR__ . '/ce_hydration.php');
        }
        ce_hydration_emit_section_placeholder('intelligence', $risk_display_id, $tab_context, $mode, [
            'status' => $status,
            'action' => 'summary-intel',
        ]);

        return;
    }

    if ($scores === false) {
        if (!function_exists('get_risk_scores')) {
            require_once realpath(__DIR__ . '/risk_calculation.php');
        }
        if (function_exists('get_risk_scores')) {
            $scores = get_risk_scores($risk_display_id);
        }
    }
    if ($scores === false) {
        return;
    }

    echo "<div class='ce-intelligence-panels' data-risk-id='" . $escaper->escapeHtml((string) $risk_display_id) . "'>";
    // FEATURE FLAG (P0.4): degradation absorbed into flow card when unified
    if (!ce_ui_should_skip_standalone_gap_degradation()) {
        ce_render_degradation_warning_panel($scores);
    }
    // FEATURE FLAG (P0.3): AI assistant merged into Decision Intelligence
    if (!ce_ui_should_skip_ai_assistant_panel()) {
        ce_render_ai_assistant_panel($scores);
    }
    if (!function_exists('ce_render_p5_risk_controls_panel')) {
        require_once realpath(__DIR__ . '/ce_p5_ui.php');
    }
    if ($tab_context !== 'target_risk' || !ce_mitigation_unified_ui_enabled()) {
        ce_render_p5_risk_controls_panel($scores, $tab_context);
    }
    // FEATURE FLAG (P1): unified Compliance & Evidence panel
    if (ce_use_unified_compliance_panel()) {
        if (!function_exists('ce_render_compliance_unified_panel')) {
            require_once realpath(__DIR__ . '/ce_ui/ce_compliance_unified_panel.php');
        }
        if (function_exists('ce_render_compliance_unified_panel')) {
            ce_render_compliance_unified_panel($risk_display_id);
        }
    } else {
        ce_render_compliance_dashboard_panel($scores);
        ce_render_soa_panel($scores);
        ce_render_evidence_tracker_panel($scores);
    }
    ce_render_risk_trend_panel($scores);
    if ($status === 'current' && $mode === 'view') {
        if (!function_exists('display_ce_optimizer_panel')) {
            require_once realpath(__DIR__ . '/../modules/ce_optimizer/ce_optimizer_ui.php');
        }
        display_ce_optimizer_panel($risk_display_id, $mitigation_controls, $mitigation_id);
    }
    echo '</div>';
}

/**
 * Target Risk tab: implementation plan + maturity-based recommended controls (view and edit).
 */
function ce_render_target_control_plan_styles_once(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    echo "
        <style>
            .ce-target-plan-rec-row > [class*='col-'] > .risk-flow-editor-wrap {
                height: 100%;
            }
            .ce-target-plan-rec-row .ce-implementation-plan-panel .risk-flow-panel-body,
            .ce-target-plan-rec-row .ce-recommendations-panel .risk-flow-panel-body {
                max-height: 28rem;
                overflow-y: auto;
            }
            @media (max-width: 991.98px) {
                .ce-target-plan-rec-row .ce-implementation-plan-panel .risk-flow-panel-body,
                .ce-target-plan-rec-row .ce-recommendations-panel .risk-flow-panel-body {
                    max-height: none;
                }
            }
            /* Half of prior mt-2: 0.25rem between Target Risk stacked panels */
            #target_risk .risk-flow-editor-wrap,
            #target_risk .risk-flow-intel-wrap,
            #target_risk .treatment-decision-intel,
            #target_risk .panel-simulation-unified,
            #target_risk .ce-control-recommendations,
            #target_risk .ce-intelligence-panels > .card,
            #target_risk .ce-intelligence-panels > .risk-flow-editor-wrap,
            #target_risk .ce-intelligence-panels > .risk-flow-intel-wrap,
            #target_risk .ce-intelligence-panels--nested > .risk-flow-editor-wrap,
            #target_risk .ce-intelligence-panels--nested > .risk-flow-intel-wrap,
            #target_risk .ce-intelligence-panels--nested > .panel-simulation-unified,
            #target_risk .treatment-controls-scope > .card,
            #target_risk .treatment-controls-scope > .risk-flow-editor-wrap,
            #target_risk .treatment-controls-scope > .ce-control-recommendations,
            #target_risk .ce-target-plan-rec-row,
            #target_risk .ce-target-ce-proposals-panel,
            #target_risk .ce-proposals-panel,
            #target_risk .ce-compliance-panel,
            #target_risk .ce-intel-panel--audit-timeline-target,
            #target_risk .ce-intel-panel--risk-trend,
            #target_risk .ce-intel-panel--decision-intelligence {
                margin-top: 0.25rem !important;
                margin-bottom: 0 !important;
            }
            #target_risk .ce-intelligence-panels,
            #target_risk .ce-intelligence-panels--nested {
                margin: 0 !important;
                padding: 0 !important;
            }
            /* Avoid double gap: mount/row already carries spacing */
            #target_risk .ce-target-plan-rec-row .risk-flow-editor-wrap,
            #target_risk .treatment-decision-intel > .risk-flow-intel-wrap,
            #target_risk .treatment-decision-intel > .risk-flow-editor-wrap,
            #target_risk .risk-flow-card > .collapsed-block .risk-flow-intel-wrap,
            #target_risk .risk-flow-card > .collapsed-block .risk-flow-editor-wrap {
                margin-top: 0 !important;
                margin-bottom: 0 !important;
            }
        </style>
    ";
}

/**
 * CE Change Proposals + Control Proposals (inside planned CE panel).
 */
function ce_render_target_proposal_panels(int $risk_display_id, bool $can_edit_proposals = true): void
{
    if (!function_exists('ce_ui_is_active')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring_ui.php');
    }
    if (!ce_ui_is_active()) {
        return;
    }

    if (!function_exists('display_ce_target_ce_proposals_panel')) {
        require_once realpath(__DIR__ . '/ce_target_ce_proposal_ui.php');
    }
    if (!function_exists('display_ce_control_proposals_panel')) {
        require_once realpath(__DIR__ . '/ce_proposal_ui.php');
    }
    display_ce_target_ce_proposals_panel($risk_display_id, $can_edit_proposals);
    display_ce_control_proposals_panel($risk_display_id, $can_edit_proposals);

    if (!function_exists('ce_render_target_ce_proposal_assets_once')) {
        require_once realpath(__DIR__ . '/ce_target_ce_proposal_ui.php');
    }
    ce_render_target_ce_proposal_assets_once($risk_display_id);

    if ($can_edit_proposals) {
        if (!function_exists('ce_render_control_proposal_assets_once')) {
            require_once realpath(__DIR__ . '/ce_proposal_ui.php');
        }
        ce_render_control_proposal_assets_once($risk_display_id);
    }
}

/**
 * P6.1b lifecycle workflow: P7 Suggested (proposals live in planned CE panel).
 */
function ce_render_target_lifecycle_workflow_panels(int $risk_display_id, bool $can_edit_proposals = true): void
{
    if (!function_exists('ce_ui_is_active')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring_ui.php');
    }
    if (!ce_ui_is_active()) {
        return;
    }

    if (!function_exists('display_ce_p7_suggested_controls_panel')) {
        require_once realpath(__DIR__ . '/ce_p7_suggestions_ui.php');
    }
    display_ce_p7_suggested_controls_panel($risk_display_id, $can_edit_proposals);
}

/**
 * Supplementary Target tab panels (implementation plan + maturity recommendations).
 */
function ce_render_target_supplementary_plan_panels(
    int $risk_display_id,
    $mitigation_controls,
    int $mitigation_id
): void {
    if (!function_exists('ce_ui_is_active')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring_ui.php');
    }
    if (!ce_ui_is_active()) {
        return;
    }
    if (!function_exists('display_ce_implementation_plan_panel')) {
        require_once realpath(__DIR__ . '/ce_control_actions_ui.php');
    }
    if (!function_exists('display_ce_control_recommendations_panel')) {
        require_once realpath(__DIR__ . '/ce_control_recommendations_ui.php');
    }

    ce_render_target_control_plan_styles_once();

    echo "
        <div class='row g-0 mb-0 ce-target-plan-rec-row'>
            <div class='" . (ce_use_unified_control_recommendations() ? 'col-12' : 'col-lg-6') . " ce-target-plan-col'>
    ";
    display_ce_implementation_plan_panel($risk_display_id);
    echo "
            </div>
    ";

    // FEATURE FLAG (P1): recommendations merged into unified panel (rendered from risk_treatment_ui)
    if (!ce_use_unified_control_recommendations()) {
        echo "
            <div class='col-lg-6 ce-target-rec-col'>
        ";
        display_ce_control_recommendations_panel($risk_display_id, $mitigation_controls, $mitigation_id);
        echo "
            </div>
        ";
    }

    echo "
        </div>
    ";
}

function ce_render_target_control_plan_panels(
    int $risk_display_id,
    $mitigation_controls,
    int $mitigation_id
): void {
    $can_edit_proposals = function_exists('has_permission') && has_permission('plan_mitigations');
    ce_render_target_proposal_panels($risk_display_id, $can_edit_proposals);
    ce_render_target_lifecycle_workflow_panels($risk_display_id, $can_edit_proposals);
    ce_render_target_supplementary_plan_panels($risk_display_id, $mitigation_controls, $mitigation_id);
}

/**
 * Target Risk — V2 simulation analysis (Scenario / Sensitivity / Optimizer).
 * Rendered inside Edit planned control effectiveness, above CE change proposals.
 */
function ce_render_target_v2_simulation_analysis_panel(int $risk_display_id, array $options = []): void
{
    global $lang, $escaper;

    if ($risk_display_id <= 0) {
        return;
    }

    if (!function_exists('get_risk_scores')) {
        require_once __DIR__ . '/ce_risk_scoring.php';
    }
    $scores = get_risk_scores($risk_display_id);
    if ($scores === false) {
        return;
    }

    $risk_id = (int) ($scores['risk_id'] ?? $risk_display_id);
    $title = $lang['V2SimulationAnalysisPanel'] ?? 'Risk simulation analysis';
    $hint = $lang['SimulationNotSavedHint'] ?? '(Simulation not saved)';
    $nested = !empty($options['nested']);
    $wrap_extra_class = $nested ? 'ce-v2-simulation-panel' : '';

    ce_render_intel_collapsible_panel(
        'v2-simulation-analysis',
        $risk_id,
        $title,
        static function () use ($scores): void {
            ce_render_v2_simulation_scores_payload($scores);
            echo '<div class="ce-v2-simulation-analysis-body">';
            echo '<div class="v2-scenario-compare-host"></div>';
            echo '<div class="v2-sensitivity-host"></div>';
            echo '<div class="v2-optimizer-host"></div>';
            echo '</div>';
        },
        '<span class="text-muted small ms-2">' . $escaper->escapeHtml($hint) . '</span>',
        '',
        $wrap_extra_class
    );
}

/**
 * Phase 6 — Target Risk optimization panel (marginal impact, explain, simulation).
 */
function ce_render_phase6_target_optimization_panel(int $risk_display_id, array $options = []): void
{
    global $lang, $escaper;

    if ($risk_display_id <= 0) {
        return;
    }

    if (!function_exists('ce_phase6_risk_intelligence_package')) {
        require_once __DIR__ . '/ce_phase6_optimization.php';
    }
    if (!function_exists('ce_risk_audit_explain_render_table')) {
        require_once __DIR__ . '/ce_risk_audit_explain.php';
    }

    $pkg = ce_phase6_risk_intelligence_package($risk_display_id);
    if (empty($pkg['ok'])) {
        return;
    }

    $panel_id = 'ce-phase6-opt-' . (int) $risk_display_id;
    $api_base = (defined('BASE_URL') ? rtrim((string) BASE_URL, '/') : '') . '/api/risk';
    $csrf = (string) ($_SESSION['csrf_token'] ?? '');
    $scores = (array) ($pkg['scores'] ?? []);
    $cur_score = (float) ($scores['current_score'] ?? 0);
    $tgt_score = (float) ($scores['target_score'] ?? 0);
    $explain = (array) ($pkg['explanation'] ?? []);
    $summary = (array) ($explain['summary'] ?? []);
    $breakdown_pct = (array) ($explain['breakdown_percentages'] ?? []);
    $narrative = (string) ($explain['narrative'] ?? '');
    $audit_note = (string) ($explain['audit_note'] ?? '');
    $dominance_note = (string) ($explain['baseline_dominance_note'] ?? '');
    $top = (array) ($pkg['top_controls'] ?? []);
    $audit_controls = (array) ($explain['audit_controls'] ?? $pkg['audit_controls'] ?? []);
    $baseline = (array) ($scores['target_baseline'] ?? $explain['breakdown']['baseline'] ?? []);
    $ce_values = (array) ($explain['ce_values'] ?? []);
    $inh_score = (int) ($summary['inherent_score'] ?? $explain['breakdown']['inherent']['score'] ?? 0);
    $title = $lang['Phase6TargetOptimizationTitle'] ?? 'Control Optimization & CE Explain';
    $header_hint = sprintf(
        '%d → %d · %s %d / %s %d',
        $inh_score,
        (int) ($summary['target_score'] ?? round($tgt_score)),
        $lang['CurrentRisk'] ?? 'Current',
        (int) round($cur_score),
        $lang['TargetRisk'] ?? 'Target',
        (int) round($tgt_score)
    );

    $wrap_extra_class = 'ce-phase6-opt-panel';
    $wrap_extra_attrs = " id='" . $escaper->escapeHtml($panel_id) . "'"
        . " data-risk-id='" . (int) $risk_display_id . "'"
        . " data-api-base='" . $escaper->escapeHtml($api_base) . "'"
        . " data-csrf='" . $escaper->escapeHtml($csrf) . "'";
    $header_suffix = "<span class='text-muted small ms-2 ce-p6-header-hint'>" . $escaper->escapeHtml($header_hint) . '</span>';

    ce_render_intel_collapsible_panel(
        'phase6-opt',
        $risk_display_id,
        $title,
        static function () use (
            $escaper,
            $lang,
            $inh_score,
            $summary,
            $tgt_score,
            $breakdown_pct,
            $cur_score,
            $ce_values,
            $explain,
            $baseline,
            $audit_controls,
            $top,
            $narrative,
            $dominance_note,
            $audit_note
        ): void {
            echo "<div class='ce-p6-audit-summary mb-2'>";
            echo "<div><strong>" . $escaper->escapeHtml($lang['Phase6AuditSummary'] ?? 'Audit summary') . ":</strong> "
                . $escaper->escapeHtml(sprintf(
                    '%d → %d (%s)',
                    $inh_score,
                    (int) ($summary['target_score'] ?? round($tgt_score)),
                    (string) ($summary['flow'] ?? 'Inherent → Current → Target')
                )) . '</div>';
            echo "<div class='text-muted'>" . $escaper->escapeHtml($lang['Phase6ReductionBreakdown'] ?? 'Reduction by layer') . ': '
                . $escaper->escapeHtml(sprintf(
                    'Current %.1f%% | Baseline %.1f%% | Planned %.1f%%',
                    (float) ($breakdown_pct['current_pct'] ?? 0),
                    (float) ($breakdown_pct['baseline_pct'] ?? 0),
                    (float) ($breakdown_pct['planned_pct'] ?? 0)
                )) . '</div></div>';
            echo "<div class='row g-2 mb-2'>";
            echo "<div class='col-md-4'><div class='text-muted'>" . $escaper->escapeHtml($lang['CurrentRisk'] ?? 'Current Risk')
                . "</div><div class='fs-5 fw-bold ce-p6-cur-score'>" . $escaper->escapeHtml((string) round($cur_score)) . '</div></div>';
            echo "<div class='col-md-4'><div class='text-muted'>" . $escaper->escapeHtml($lang['TargetRisk'] ?? 'Target Risk')
                . "</div><div class='fs-5 fw-bold ce-p6-tgt-score'>" . $escaper->escapeHtml((string) round($tgt_score)) . '</div></div>';
            echo "<div class='col-md-4'><div class='text-muted'>" . $escaper->escapeHtml($lang['Phase6ScoreTrend'] ?? 'Trend')
                . "</div><div class='fs-6 ce-p6-trend'>" . $escaper->escapeHtml(sprintf('%+.0f', $tgt_score - $cur_score)) . '</div></div>';
            echo '</div>';
            echo "<div class='ce-p6-breakdown mb-2'><div><strong>" . $escaper->escapeHtml($lang['Phase6CeBreakdown'] ?? 'CE Breakdown') . ":</strong></div><ul class='mb-0 ps-3'>";
            echo '<li>' . $escaper->escapeHtml($lang['CurrentEffectiveness'] ?? 'Current CE') . ': L '
                . $escaper->escapeHtml(number_format((float) ($ce_values['CE_current_L'] ?? $explain['breakdown']['current']['CE_L'] ?? 0) * 100, 0)) . '%, I '
                . $escaper->escapeHtml(number_format((float) ($ce_values['CE_current_I'] ?? $explain['breakdown']['current']['CE_I'] ?? 0) * 100, 0)) . '%</li>';
            echo '<li>' . $escaper->escapeHtml($lang['TargetCeBaselineLabel'] ?? 'CE baseline') . ': L '
                . $escaper->escapeHtml(number_format((float) ($baseline['CE_L'] ?? $explain['breakdown']['baseline']['CE_L'] ?? 0) * 100, 0)) . '%, I '
                . $escaper->escapeHtml(number_format((float) ($baseline['CE_I'] ?? $explain['breakdown']['baseline']['CE_I'] ?? 0) * 100, 0)) . '%</li>';
            echo "<li class='text-muted'>" . $escaper->escapeHtml($lang['VirtualBaselineControlHint'] ?? 'Virtual audit control (not in DB)') . ': '
                . $escaper->escapeHtml($lang['VirtualBaselineControlName'] ?? '[TGT][BASELINE] Migrated Risk Posture') . '</li>';
            echo '<li>' . $escaper->escapeHtml($lang['TargetCePlannedRealLabel'] ?? 'CE planned (real)') . ': L '
                . $escaper->escapeHtml(number_format((float) ($ce_values['CE_planned_real_L'] ?? $explain['breakdown']['planned_real']['CE_L'] ?? 0) * 100, 0)) . '%, I '
                . $escaper->escapeHtml(number_format((float) ($ce_values['CE_planned_real_I'] ?? $explain['breakdown']['planned_real']['CE_I'] ?? 0) * 100, 0)) . '%</li>';
            echo '</ul></div>';

            if ($audit_controls !== []) {
                echo "<div class='ce-p6-audit-controls mb-2'><strong>" . $escaper->escapeHtml($lang['Phase6ControlContributionTable'] ?? 'Control contribution table') . ":</strong>";
                if (function_exists('ce_risk_audit_explain_render_table')) {
                    ce_risk_audit_explain_render_table($explain);
                }
                echo '</div>';
            } elseif ($top !== []) {
                echo "<div class='ce-p6-top-controls mb-2'><strong>" . $escaper->escapeHtml($lang['Phase6TopControls'] ?? 'Top controls by impact') . ":</strong><ul class='mb-0 ps-3'>";
                foreach ($top as $row) {
                    echo '<li>' . $escaper->escapeHtml((string) ($row['control_name'] ?? ''))
                        . ' — Δ' . $escaper->escapeHtml((string) ($row['delta_score'] ?? 0)) . '</li>';
                }
                echo '</ul></div>';
            }

            if ($narrative !== '') {
                echo "<pre class='ce-p6-explain bg-light border rounded p-2 mb-2' style='white-space:pre-wrap'>"
                    . $escaper->escapeHtml($narrative) . '</pre>';
            }
            if ($dominance_note !== '') {
                echo "<div class='alert alert-warning py-1 px-2 mb-2 ce-p6-dominance-note'>" . $escaper->escapeHtml($dominance_note) . '</div>';
            }
            if ($audit_note !== '') {
                echo "<div class='text-muted mb-2 ce-p6-audit-note'><em>" . $escaper->escapeHtml($audit_note) . '</em></div>';
            }
            echo "<div class='d-flex flex-wrap gap-2 align-items-end ce-p6-sim-row'>";
            echo "<div><label class='form-label mb-0'>" . $escaper->escapeHtml($lang['Phase6SimCeL'] ?? 'Sim CE L') . "</label>";
            echo "<input type='range' class='form-range ce-p6-sim-l' min='0' max='100' value='50' style='width:120px'></div>";
            echo "<div><label class='form-label mb-0'>" . $escaper->escapeHtml($lang['Phase6SimCeI'] ?? 'Sim CE I') . "</label>";
            echo "<input type='range' class='form-range ce-p6-sim-i' min='0' max='100' value='50' style='width:120px'></div>";
            echo "<div><label class='form-label mb-0'>" . $escaper->escapeHtml($lang['Phase6Budget'] ?? 'Budget') . "</label>";
            echo "<input type='number' class='form-control form-control-sm ce-p6-budget' value='100' min='1' step='1' style='width:90px'></div>";
            echo "<button type='button' class='btn btn-sm btn-outline-primary ce-p6-run-opt'>"
                . $escaper->escapeHtml($lang['Phase6Optimize'] ?? 'Optimize') . '</button>';
            echo "</div><div class='ce-p6-opt-result text-muted mt-2'></div>";
        },
        $header_suffix,
        '',
        $wrap_extra_class,
        $wrap_extra_attrs
    );

    ce_render_phase6_panel_script_once();
}

function ce_render_phase6_panel_script_once(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    echo "<script>
    (function(){
        function postJson(url, body, csrf) {
            return fetch(url, {
                method: 'POST',
                headers: {'Content-Type':'application/json','X-CSRF-Token': csrf || ''},
                credentials: 'same-origin',
                body: JSON.stringify(body || {})
            }).then(function(r){ return r.json(); });
        }
        document.addEventListener('click', function(e){
            var btn = e.target.closest('.ce-p6-run-opt');
            if (!btn) return;
            var panel = btn.closest('.ce-phase6-opt-panel');
            if (!panel) return;
            var rid = parseInt(panel.getAttribute('data-risk-id') || '0', 10);
            var base = panel.getAttribute('data-api-base') || '/api/risk';
            var csrf = panel.getAttribute('data-csrf') || '';
            var budget = parseFloat(panel.querySelector('.ce-p6-budget')?.value || '100');
            var out = panel.querySelector('.ce-p6-opt-result');
            if (out) out.textContent = '…';
            postJson(base + '/optimize-controls', {risk_id: rid, budget: budget}, csrf).then(function(res){
                if (!out) return;
                var data = res && res.data ? res.data : res;
                var sel = (data.optimization && data.optimization.selected) || [];
                if (!sel.length) { out.textContent = 'No controls fit budget.'; return; }
                out.textContent = 'Selected ' + sel.length + ' — Δscore ' + (data.optimization.total_delta_score || 0);
            }).catch(function(){ if (out) out.textContent = 'Optimize failed.'; });
        });
    })();
    </script>";
}

/**
 * Target Risk tab: summary cards (mirrors mitigation tab, planned CE / target score).
 */
function display_target_ce_summary_top(
    int $risk_display_id,
    $mitigation_controls,
    int $mitigation_id,
    string $mode = 'view',
    ?callable $after_risk_flow_card = null
): void {
    display_mitigation_ce_summary_top(
        $risk_display_id,
        $mitigation_controls,
        $mitigation_id,
        $mode,
        'planned',
        $after_risk_flow_card,
        'target_risk'
    );
}

/**
 * @deprecated Tab nav removed; intelligence panels render inline. What-if is below Edit control effectiveness.
 */
function ce_render_risk_intelligence_nav(array $scores, string $phase, int $risk_display_id): void
{
}

function ce_render_whatif_script_once(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    global $lang;
    $sim_labels = [
        'low' => (string) ($lang['Low'] ?? 'Low'),
        'medium' => (string) ($lang['Medium'] ?? 'Medium'),
        'high' => (string) ($lang['High'] ?? 'High'),
        'withinAppetite' => (string) ($lang['WithinAppetite'] ?? 'Within appetite'),
        'aboveAppetite' => (string) ($lang['AboveAppetite'] ?? 'Above appetite'),
    ];

    echo "
        <script>
        (function() {
            if (window.ceP6SimulationBound) return;
            window.ceP6SimulationBound = true;
            var ceP6SimLabels = " . json_encode($sim_labels, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ";

            function ceSnapToLevel(v) {
                if (v >= 4.5) return 5;
                if (v >= 3.5) return 4;
                if (v >= 2.5) return 3;
                if (v >= 1.5) return 2;
                return 1;
            }

            function ceSimulateScore(l0, i0, ceL, ceI) {
                var cl = ceSnapToLevel(l0 * (1 - ceL));
                var ci = ceSnapToLevel(i0 * (1 - ceI));
                return { L: cl, I: ci, score: cl * ci };
            }

            function ceAppetiteClass(score, threshold) {
                if (score <= threshold) return 'text-success';
                if (score <= threshold + 3) return 'text-warning';
                return 'text-danger';
            }

            var CE_LIA_COLORS = window.CE_LIA_INDICATOR_COLORS || " . ce_lia_indicator_colors_json() . ";

            function ceLiaIndicatorHtml(value, axis) {
                var map = CE_LIA_COLORS[axis] || {};
                var val = parseInt(value, 10);
                if (val < 1) {
                    return \"<span class='lia-level-indicator lia-level-indicator--plain'>—</span>\";
                }
                var bg = map[String(val)] || '#dee2e6';
                return \"<span class='lia-level-indicator' style='background-color:\" + bg + \";' data-lia-value='\" + val + \"'>\" + val + '</span>';
            }

            function ceLiaPairHtml(l, i) {
                return ceLiaIndicatorHtml(l, 'likelihood')
                    + \"<span class='ce-lia-pair-sep'>×</span>\"
                    + ceLiaIndicatorHtml(i, 'impact');
            }

            function ceScoreIndicatorHtml(score, l, i, color) {
                var val = parseInt(score, 10);
                var lVal = parseInt(l, 10);
                var iVal = parseInt(i, 10);
                if (val < 1 || lVal < 1 || iVal < 1) {
                    return \"<span class='lia-level-indicator lia-level-indicator--plain ce-score-indicator'>—</span>\";
                }
                var map = window.CE_SCORE_CELL_COLORS || {};
                var bg = color || map[String(lVal) + 'x' + String(iVal)] || '#dee2e6';
                return \"<span class='lia-level-indicator ce-score-indicator' style='background-color:\" + bg + \";' data-score-value='\" + val + \"'>\" + val + '</span>';
            }

            function ceApplySimulation(panel, ceL, ceI) {
                var l0 = parseInt(panel.dataset.classicL || '4', 10);
                var i0 = parseInt(panel.dataset.classicI || '5', 10);
                var cur = parseInt(panel.dataset.currentScore || '0', 10);
                var tgt = parseInt(panel.dataset.targetScore || '0', 10);
                var threshold = parseFloat(panel.dataset.appetiteThreshold || '8');
                var minL = parseFloat(panel.dataset.minCeL || '0');
                var minI = parseFloat(panel.dataset.minCeI || '0');
                if (panel.dataset.nonDegradation === '1') {
                    ceL = Math.max(minL, ceL);
                    ceI = Math.max(minI, ceI);
                }
                ceL = Math.max(0, Math.min(1, ceL));
                ceI = Math.max(0, Math.min(1, ceI));
                var sim = ceSimulateScore(l0, i0, ceL, ceI);
                var set = function(sel, val) { var el = panel.querySelector(sel); if (el) el.textContent = val; };
                var setHtml = function(sel, html) { var el = panel.querySelector(sel); if (el) el.innerHTML = html; };
                set('.ce-whatif-ce-l', String(Math.round(ceL * 100)));
                set('.ce-whatif-ce-i', String(Math.round(ceI * 100)));
                set('.ce-whatif-l-val', Math.round(ceL * 100) + '%');
                set('.ce-whatif-i-val', Math.round(ceI * 100) + '%');
                setHtml('.ce-whatif-score', ceScoreIndicatorHtml(sim.score, sim.L, sim.I));
                setHtml('.ce-whatif-li', ceLiaPairHtml(sim.L, sim.I));
                set('.ce-whatif-delta-cur', (sim.score - cur > 0 ? '+' : '') + (sim.score - cur));
                set('.ce-whatif-delta-tgt', (sim.score - tgt > 0 ? '+' : '') + (sim.score - tgt));
                var lvl = sim.score <= 6
                    ? (ceP6SimLabels.low || 'Low')
                    : (sim.score <= 12 ? (ceP6SimLabels.medium || 'Medium') : (ceP6SimLabels.high || 'High'));
                set('.ce-whatif-level', lvl);
                var cls = ceAppetiteClass(sim.score, threshold);
                var badge = panel.querySelector('.ce-whatif-appetite-badge');
                if (badge) {
                    badge.className = 'badge ce-whatif-appetite-badge ' + cls;
                    badge.textContent = sim.score <= threshold
                        ? (ceP6SimLabels.withinAppetite || 'Within appetite')
                        : (ceP6SimLabels.aboveAppetite || 'Above appetite');
                }
                try {
                    var rid = parseInt(panel.dataset.riskId || '0', 10);
                    if (rid > 0) {
                        sessionStorage.setItem('ceMitigationSimulation_' + rid, JSON.stringify({
                            ce_l: ceL, ce_i: ceI, CE_L: ceL, CE_I: ceI,
                            score: sim.score, L: sim.L, I: sim.I, ts: Date.now()
                        }));
                    }
                } catch (err) {}
            }

            document.addEventListener('input', function(e) {
                if (!e.target.matches('.ce-whatif-slider')) return;
                var panel = e.target.closest('.ce-whatif-panel');
                if (!panel) return;
                var ceL = parseFloat(panel.querySelector('.ce-whatif-ce-l')?.value || 0) / 100;
                var ceI = parseFloat(panel.querySelector('.ce-whatif-ce-i')?.value || 0) / 100;
                ceApplySimulation(panel, ceL, ceI);
            });

            document.addEventListener('click', function(e) {
                var btn = e.target.closest('.ce-whatif-preset');
                if (!btn) return;
                var panel = btn.closest('.ce-whatif-panel');
                if (!panel) return;
                var ceL = parseFloat(btn.dataset.ceL || '0');
                var ceI = parseFloat(btn.dataset.ceI || '0');
                var lSlider = panel.querySelector('.ce-whatif-ce-l');
                var iSlider = panel.querySelector('.ce-whatif-ce-i');
                if (lSlider) lSlider.value = String(Math.round(ceL * 100));
                if (iSlider) iSlider.value = String(Math.round(ceI * 100));
                ceApplySimulation(panel, ceL, ceI);
            });

            document.addEventListener('change', function(e) {
                if (!e.target.matches('.ce-whatif-explain-toggle')) return;
                var panel = e.target.closest('.ce-p6-simulation-wrap');
                if (!panel) return;
                var basic = panel.querySelector('.ce-p6-explain-basic');
                var ai = panel.querySelector('.ce-p6-explain-ai');
                if (basic) basic.classList.toggle('d-none', e.target.checked);
                if (ai) ai.classList.toggle('d-none', !e.target.checked);
            });
        })();
        </script>
    ";
}

/**
 * Inherent → Current → Target movement strip.
 *
 * @param array<string, mixed> $scores
 */
function ce_render_risk_movement_panel(array $scores, bool $embedded = false): void
{
    global $lang, $escaper;

    $delta = (array) ($scores['delta'] ?? []);
    $inh = (int) ($delta['inherent_score'] ?? round((float) ($scores['inherent']['score'] ?? 0)));
    $cur = (int) ($delta['current_score'] ?? round((float) ($scores['current']['score'] ?? 0)));
    $tgt = (int) ($delta['target_score'] ?? round((float) ($scores['target']['score'] ?? 0)));
    $title = $lang['RiskMovement'] ?? 'Risk Movement';

    $chain_html = "
                <div class='fw-semibold mb-1'>" . $escaper->escapeHtml($title) . "</div>
                <div class='ce-movement-chain font-monospace'>
                    " . $escaper->escapeHtml($lang['InherentRisk'] ?? 'Inherent') . "
                    <span class='fw-bold'>" . (int) $inh . "</span>
                    <span class='mx-1'>→</span>
                    " . $escaper->escapeHtml($lang['CurrentRisk'] ?? 'Current') . "
                    <span class='fw-bold'>" . (int) $cur . "</span>
                    <span class='mx-1'>→</span>
                    " . $escaper->escapeHtml($lang['TargetRisk'] ?? 'Target') . "
                    <span class='fw-bold'>" . (int) $tgt . "</span>
                </div>
    ";

    if ($embedded) {
        echo "
        <div class='ce-movement-panel mb-2 pb-2 border-bottom small'>
            {$chain_html}
        </div>
    ";

        return;
    }

    echo "
        <div class='card border mt-2 ce-movement-panel'>
            <div class='card-body py-2 px-3 small'>
                {$chain_html}
            </div>
        </div>
    ";
}

/**
 * Delta badges vs inherent and target.
 *
 * @param array<string, mixed> $scores
 */
function ce_render_delta_badges_panel(array $scores): void
{
    global $lang, $escaper;

    $delta = (array) ($scores['delta'] ?? []);
    $d_ci = (int) ($delta['current_vs_inherent'] ?? 0);
    $d_tc = (int) ($delta['target_vs_current'] ?? 0);

    $badge_ci = ce_intelligence_delta_badge_html($d_ci, $lang['VsInherent'] ?? 'vs inherent');
    $badge_tc = ce_intelligence_delta_badge_html($d_tc, $lang['VsCurrent'] ?? 'vs current');

    echo "
        <div class='card border mt-2 ce-delta-panel'>
            <div class='card-body py-2 px-3 small d-flex flex-wrap gap-2'>
                <span class='text-muted me-1'>" . $escaper->escapeHtml($lang['CurrentRisk'] ?? 'Current') . ":</span> {$badge_ci}
                <span class='text-muted ms-2 me-1'>" . $escaper->escapeHtml($lang['TargetRisk'] ?? 'Target') . ":</span> {$badge_tc}
            </div>
        </div>
    ";
}

function ce_intelligence_delta_badge_html(int $delta, string $context): string
{
    global $escaper, $lang;

    if ($delta < 0) {
        $icon = '↓';
        $cls = 'text-success';
        $text = sprintf($lang['RiskReducedBy'] ?? 'Reduced by %d', abs($delta));
    } elseif ($delta > 0) {
        $icon = '↑';
        $cls = 'text-danger';
        $text = sprintf($lang['RiskIncreasedBy'] ?? 'Increased by %d', $delta);
    } else {
        $icon = '→';
        $cls = 'text-muted';
        $text = $lang['RiskNoChange'] ?? 'No change';
    }

    return "<span class='badge bg-light border {$cls}' title='" . $escaper->escapeHtml($context) . "'>"
        . $escaper->escapeHtml($icon . ' ' . $text) . '</span>';
}

/**
 * Intelligence panel: collapsed by default (mirrors Edit control effectiveness).
 *
 * @param callable(): void $render_body
 */
function ce_render_intel_empty_notice(string $message): void
{
    global $escaper;

    echo "<p class='text-muted small mb-0 ce-intel-empty-notice'>" . $escaper->escapeHtml($message) . '</p>';
}

function ce_render_intel_collapsible_panel(
    string $panel_slug,
    int $risk_display_id,
    string $title,
    callable $render_body,
    string $header_suffix_html = '',
    string $body_extra_attrs = '',
    string $wrap_extra_class = '',
    string $wrap_extra_attrs = ''
): void {
    global $escaper;

    $safe_slug = preg_replace('/[^a-z0-9_-]/i', '-', $panel_slug) ?? 'panel';
    $collapse_id = 'ce-intel-' . $safe_slug . '-' . $risk_display_id;
    $extra_attrs = $body_extra_attrs !== '' ? ' ' . $body_extra_attrs : '';
    $wrap_class = trim('risk-flow-intel-wrap mt-2 mb-0 ce-intel-panel--' . $safe_slug . ' ' . $wrap_extra_class);

    echo "
        <div class='" . $escaper->escapeHtml($wrap_class) . "'" . $wrap_extra_attrs . ">
            <button class='btn btn-sm btn-outline-secondary w-100 text-start risk-flow-intel-toggle collapsed'
                type='button' data-bs-toggle='collapse' data-bs-target='#" . $escaper->escapeHtml($collapse_id) . "'
                aria-expanded='false' aria-controls='" . $escaper->escapeHtml($collapse_id) . "'>
                <i class='fa fa-chevron-right risk-flow-chevron me-1'></i>
                <span class='fw-semibold'>" . $escaper->escapeHtml($title) . "</span>"
        . $header_suffix_html . "
            </button>
            <div class='collapse' id='" . $escaper->escapeHtml($collapse_id) . "'>
                <div class='ce-intel-panel-body border border-top-0 rounded-bottom bg-white p-2 small'" . $extra_attrs . ">
    ";
    $render_body();
    echo "
                </div>
            </div>
        </div>
    ";
}

/**
 * Collapsible panel chrome matching "Edit planned control effectiveness".
 *
 * @param callable(): void $render_body
 */
function ce_render_risk_flow_editor_panel(
    string $panel_slug,
    int $risk_display_id,
    string $title,
    callable $render_body,
    string $header_suffix_html = '',
    bool $expanded = false,
    string $wrap_extra_class = '',
    string $wrap_extra_attrs = ''
): void {
    global $escaper;

    $safe_slug = preg_replace('/[^a-z0-9_-]/i', '-', $panel_slug) ?? 'panel';
    $collapse_id = 'risk-flow-panel-' . $safe_slug . '-' . $risk_display_id;
    $toggle_collapsed = $expanded ? '' : ' collapsed';
    $collapse_show = $expanded ? ' show' : '';
    $aria_expanded = $expanded ? 'true' : 'false';
    $wrap_class = trim('risk-flow-editor-wrap mt-2 mb-0 ' . $wrap_extra_class);

    echo "
        <div class='" . $escaper->escapeHtml($wrap_class) . "'" . $wrap_extra_attrs . ">
            <button class='btn btn-sm btn-outline-secondary w-100 text-start risk-flow-editor-toggle{$toggle_collapsed}'
                type='button' data-bs-toggle='collapse' data-bs-target='#" . $escaper->escapeHtml($collapse_id) . "'
                aria-expanded='" . $aria_expanded . "' aria-controls='" . $escaper->escapeHtml($collapse_id) . "'>
                <i class='fa fa-chevron-right risk-flow-chevron me-1'></i>
                <span class='fw-semibold'>" . $escaper->escapeHtml($title) . "</span>"
        . $header_suffix_html . "
            </button>
            <div class='collapse{$collapse_show}' id='" . $escaper->escapeHtml($collapse_id) . "'>
                <div class='risk-flow-panel-body border border-top-0 rounded-bottom bg-white p-2 small'>
    ";
    $render_body();
    echo "
                </div>
            </div>
        </div>
    ";
}

/**
 * Build Target Risk Decision state from scores + policy (P2 Decision Warning Engine).
 *
 * @param array<string, mixed> $scores
 * @return array{
 *   state: string,
 *   delta: int,
 *   policy_allow: bool,
 *   current_score: float|null,
 *   target_score: float|null,
 *   alert_class: string,
 *   message: string,
 *   cause: string,
 *   ctas: list<string>
 * }
 */
function ce_build_target_risk_decision(array $scores): array
{
    global $lang;

    $delta_block = (array) ($scores['delta'] ?? []);
    $delta = (int) ($delta_block['target_vs_current'] ?? 0);

    $current_score = $scores['current']['score_display']
        ?? $scores['current']['score']
        ?? null;
    $target_score = $scores['target']['score_display']
        ?? $scores['target']['score']
        ?? null;
    if ($current_score !== null) {
        $current_score = (float) $current_score;
    }
    if ($target_score !== null) {
        $target_score = (float) $target_score;
    }

    if (!function_exists('ce_target_degradation_allowed')) {
        require_once realpath(__DIR__ . '/ce_target_policy.php');
    }
    $policy_allow = function_exists('ce_target_degradation_allowed')
        ? ce_target_degradation_allowed()
        : false;

    if ($delta > 0 && !$policy_allow) {
        $state = 'blocked';
        $alert_class = 'alert-danger';
        $message = $lang['TargetRiskDecisionBlocked']
            ?? 'Planned controls reduce effectiveness, but system policy prevents risk increase.';
        $cause = $lang['TargetRiskDecisionCauseWeakerCe']
            ?? 'Planned CE weaker than current / OCE drop / control rollback';
        $ctas = [
            $lang['TargetRiskDecisionCtaReviewCe'] ?? 'Review control effectiveness',
            $lang['TargetRiskDecisionCtaCheckPolicy'] ?? 'Check policy configuration',
        ];
    } elseif ($delta > 0 && $policy_allow) {
        $state = 'allowed';
        $alert_class = 'alert-warning';
        $message = $lang['TargetRiskDecisionAllowed']
            ?? 'Target risk is higher than current due to weaker planned controls.';
        $cause = $lang['TargetRiskDecisionCauseWeakerCe']
            ?? 'Planned CE weaker than current / OCE drop / control rollback';
        $ctas = [
            $lang['TargetRiskDecisionCtaStrengthen'] ?? 'Strengthen planned controls',
            $lang['TargetRiskDecisionCtaAccept'] ?? 'Accept risk increase (business decision)',
        ];
    } elseif ($delta < 0) {
        $state = 'improved';
        $alert_class = 'alert-success';
        $tpl = $lang['TargetRiskDecisionImproved']
            ?? 'Target risk improves versus current (Δ {delta}).';
        $message = str_replace('{delta}', (string) $delta, $tpl);
        $cause = $lang['TargetRiskDecisionCauseImproved']
            ?? 'Planned posture reduces risk versus current';
        $ctas = [];
    } else {
        $state = 'stable';
        $alert_class = 'alert-success';
        $message = $lang['TargetRiskDecisionStable']
            ?? ($lang['CETargetDegradationNone'] ?? 'No target risk degradation detected.');
        $cause = $lang['TargetRiskDecisionCauseStable']
            ?? 'Target and current scores are aligned';
        $ctas = [];
    }

    return [
        'state' => $state,
        'delta' => $delta,
        'policy_allow' => $policy_allow,
        'current_score' => $current_score,
        'target_score' => $target_score,
        'alert_class' => $alert_class,
        'message' => $message,
        'cause' => $cause,
        'ctas' => $ctas,
    ];
}

/**
 * P2 Decision Warning Engine — replaces passive degradation notice when enabled.
 *
 * @param array<string, mixed> $scores
 */
function ce_render_target_risk_decision_panel(array $scores): void
{
    global $lang, $escaper;

    if ($scores === []) {
        ce_render_intel_empty_notice($lang['CETargetDegradationNone'] ?? 'No target risk degradation detected.');

        return;
    }

    $decision = ce_build_target_risk_decision($scores);
    $title = $lang['TargetRiskDecisionTitle'] ?? 'Target Risk Decision';
    $risk_id = (int) ($scores['risk_id'] ?? 0);

    // Optional AI / extension hook (P3-ready). Soft-fail if WordPress-style filters absent.
    if (function_exists('apply_filters')) {
        $decision = apply_filters('ce_target_risk_decision_insight', $decision, $scores);
        if (!is_array($decision)) {
            $decision = ce_build_target_risk_decision($scores);
        }
    }

    ce_render_intel_collapsible_panel(
        'target-risk-decision',
        $risk_id,
        $title,
        static function () use ($escaper, $lang, $decision): void {
            $icon = match ($decision['state']) {
                'blocked' => 'fa-ban',
                'allowed' => 'fa-exclamation-triangle',
                default => 'fa-check-circle',
            };
            echo "<div class='alert " . $escaper->escapeHtml($decision['alert_class'])
                . " py-2 px-3 small mb-2 ce-target-risk-decision' role='alert' data-state='"
                . $escaper->escapeHtml($decision['state']) . "'>";
            echo "<i class='fa " . $escaper->escapeHtml($icon) . " me-1'></i> "
                . $escaper->escapeHtml($decision['message']);
            echo '</div>';

            echo "<div class='ce-decision-explain small mb-2'>";
            echo '<div><strong>'
                . $escaper->escapeHtml($lang['TargetRiskDecisionExplain'] ?? 'Delta = Target Score − Current Score')
                . '</strong></div>';
            $cur_lbl = $lang['TargetRiskDecisionCurrent'] ?? 'Current';
            $tgt_lbl = $lang['TargetRiskDecisionTarget'] ?? 'Target';
            $d_lbl = $lang['TargetRiskDecisionDelta'] ?? 'Delta';
            $cur_v = $decision['current_score'] !== null ? (string) $decision['current_score'] : '—';
            $tgt_v = $decision['target_score'] !== null ? (string) $decision['target_score'] : '—';
            $delta_v = ($decision['delta'] > 0 ? '+' : '') . (string) $decision['delta'];
            echo '<div>' . $escaper->escapeHtml($cur_lbl) . ': <code>' . $escaper->escapeHtml($cur_v) . '</code>'
                . ' → ' . $escaper->escapeHtml($tgt_lbl) . ': <code>' . $escaper->escapeHtml($tgt_v) . '</code>'
                . ' · ' . $escaper->escapeHtml($d_lbl) . ': <code>' . $escaper->escapeHtml($delta_v) . '</code></div>';
            echo '<div class="text-muted">' . $escaper->escapeHtml((string) $decision['cause']) . '</div>';
            echo '</div>';

            if (!empty($decision['ctas']) && is_array($decision['ctas'])) {
                echo "<ul class='small mb-2 ce-decision-ctas'>";
                foreach ($decision['ctas'] as $cta) {
                    echo '<li>' . $escaper->escapeHtml((string) $cta) . '</li>';
                }
                echo '</ul>';
            }

            $policy_line = !empty($decision['policy_allow'])
                ? ($lang['TargetRiskDecisionPolicyAllowed'] ?? 'System Policy: Target risk degradation is Allowed')
                : ($lang['TargetRiskDecisionPolicyNotAllowed'] ?? 'System Policy: Target risk degradation is Not Allowed');
            $policy_hint = !empty($decision['policy_allow'])
                ? ($lang['TargetRiskDecisionPolicyOnHint'] ?? 'Target risk may increase if planned control effectiveness is weaker than current.')
                : ($lang['TargetRiskDecisionPolicyOffHint'] ?? 'Planned controls weaker than current are ignored when computing target.');
            echo "<div class='ce-policy-note text-muted small'>";
            echo $escaper->escapeHtml($policy_line);
            echo '<br>' . $escaper->escapeHtml($policy_hint);
            echo '</div>';
        }
    );
}

/**
 * Warning when target risk increased (degradation).
 * When Decision Warning Engine is enabled, delegates to ce_render_target_risk_decision_panel().
 *
 * @param array<string, mixed> $scores
 */
function ce_render_degradation_warning_panel(array $scores): void
{
    global $lang, $escaper;

    if (function_exists('ce_use_decision_warning_engine') && ce_use_decision_warning_engine()) {
        ce_render_target_risk_decision_panel($scores);

        return;
    }

    $delta = (array) ($scores['delta'] ?? []);
    $has_degradation = (int) ($delta['target_vs_current'] ?? 0) > 0;
    $msg = $lang['TargetRiskDegradationWarning']
        ?? 'Target risk increased due to reduced control effectiveness';
    $ok_msg = $lang['CETargetDegradationNone'] ?? 'No target risk degradation detected.';
    $title = $lang['CETargetDegradationTitle'] ?? 'Target risk degradation policy';

    ce_render_intel_collapsible_panel(
        'degradation-warning',
        (int) ($scores['risk_id'] ?? 0),
        $title,
        static function () use ($escaper, $has_degradation, $msg, $ok_msg): void {
            if ($has_degradation) {
                echo "
                <div class='alert alert-warning py-2 px-3 small mb-0 ce-degradation-warning' role='alert'>
                    <i class='fa fa-exclamation-triangle me-1'></i> " . $escaper->escapeHtml($msg) . "
                </div>
            ";
            } else {
                ce_render_intel_empty_notice($ok_msg);
            }
        }
    );
}

/**
 * P6 intelligence sections (sensitivity, ranking, scenarios, recommendations).
 *
 * @param array<string, mixed> $scores
 */
function ce_render_p6_simulation_intel_body(array $scores): void
{
    global $lang, $escaper;

    $di = (array) ($scores['decision_intelligence'] ?? []);
    if ($di === []) {
        return;
    }

    $sensitivity = (array) ($di['sensitivity'] ?? []);
    if ($sensitivity !== []) {
        echo "<div class='mb-2'><strong>" . $escaper->escapeHtml($lang['SensitivityAnalysis'] ?? 'Sensitivity analysis') . ":</strong><ul class='mb-0 ps-3'>";
        foreach ($sensitivity as $row) {
            echo '<li>' . $escaper->escapeHtml((string) ($row['summary'] ?? '')) . '</li>';
        }
        echo '</ul><div class="text-muted mt-1">' . $escaper->escapeHtml((string) ($di['sensitivity_conclusion'] ?? '')) . '</div></div>';
    }

    $contrib = (array) ($di['control_contributions'] ?? []);
    if ($contrib !== []) {
        ce_render_control_contribution_breakdown($contrib);
        $msg = (string) ($di['contribution_messaging']['message'] ?? '');
        if ($msg !== '') {
            echo "<p class='small text-muted mb-2'>" . $escaper->escapeHtml($msg) . '</p>';
        }
    } else {
        $ranking = (array) ($di['control_ranking'] ?? []);
        if ($ranking !== []) {
            echo "<div class='mb-2'><strong>" . $escaper->escapeHtml($lang['ControlContribution'] ?? 'Control contribution') . ":</strong><ol class='mb-0 ps-3'>";
            foreach (array_slice($ranking, 0, 5) as $row) {
                echo '<li>' . $escaper->escapeHtml((string) ($row['name'] ?? ''))
                    . ' → <span class="text-success">−' . $escaper->escapeHtml((string) abs((int) ($row['risk_delta'] ?? 0))) . ' risk</span></li>';
            }
            echo '</ol></div>';
        }
    }

    $low = (array) ($di['low_value_controls'] ?? []);
    if ($low !== []) {
        echo "<div class='mb-2 text-muted'><strong>" . $escaper->escapeHtml($lang['LowValueControls'] ?? 'Low value controls') . ":</strong><ul class='mb-0 ps-3'>";
        foreach ($low as $row) {
            echo '<li>' . $escaper->escapeHtml((string) ($row['name'] ?? '')) . ' — '
                . $escaper->escapeHtml((string) ($row['flag'] ?? '')) . '</li>';
        }
        echo '</ul></div>';
    }

    $scenarios = (array) ($di['scenarios'] ?? []);
    if ($scenarios !== []) {
        echo "<div class='mb-2'><strong>" . $escaper->escapeHtml($lang['WhatIfScenarios'] ?? 'What-if scenarios') . ":</strong><ul class='mb-0 ps-3'>";
        foreach ($scenarios as $row) {
            echo '<li>' . $escaper->escapeHtml((string) ($row['summary'] ?? '')) . '</li>';
        }
        echo '</ul></div>';
    }

    $options = (array) ($di['recommendation_options'] ?? []);
    if ($options !== []) {
        echo "<div class='mb-2'><strong>" . $escaper->escapeHtml($lang['RecommendedPaths'] ?? 'Recommended paths to acceptable risk') . ":</strong><ul class='mb-0 ps-3'>";
        foreach ($options as $opt) {
            $within = !empty($opt['within_appetite']) ? ' ✓' : '';
            echo '<li>' . $escaper->escapeHtml((string) ($opt['label'] ?? '')) . ': '
                . $escaper->escapeHtml((string) ($opt['summary'] ?? '')) . $escaper->escapeHtml($within) . '</li>';
        }
        echo '</ul></div>';
    }

    $ai = (array) ($scores['ai_explain'] ?? []);
    $sections = (array) ($ai['sections'] ?? []);
    if ($sections !== []) {
        echo "<div class='ce-p6-explain-ai d-none mt-2 border-top pt-2'>";
        echo "<strong>" . $escaper->escapeHtml($lang['AIExplainMode'] ?? 'AI Explain Mode') . ":</strong>";
        echo "<pre class='small mb-0 mt-1' style='white-space:pre-wrap'>"
            . $escaper->escapeHtml((string) ($ai['narrative'] ?? '')) . '</pre></div>';
    }
}

/**
 * What-if CE sliders (collapsed accordion, mirrors Edit control effectiveness).
 *
 * @param array<string, mixed> $scores
 */
function ce_render_whatif_panel(
    array $scores,
    string $phase = 'current',
    string $panel_dom_id = '',
    bool $inline_column = false
): void {
    global $lang, $escaper;

    $audit = (array) ($scores['audit'] ?? []);
    $delta = (array) ($scores['delta'] ?? []);
    $classicL = (int) ($scores['inherent']['L'] ?? 4);
    $classicI = (int) ($scores['inherent']['I'] ?? 5);
    $ce_l = (float) ($audit['CE_current_L'] ?? 0.5);
    $ce_i = (float) ($audit['CE_current_I'] ?? 0.5);
    if ($phase === 'planned') {
        $tgt = (array) ($scores['target'] ?? []);
        $ce_l = (float) ($tgt['CE_total_L'] ?? $ce_l);
        $ce_i = (float) ($tgt['CE_total_I'] ?? $ce_i);
    }
    $cur_score = (int) ($delta['current_score'] ?? 0);
    $tgt_score = (int) ($delta['target_score'] ?? 0);
    $risk_id = (int) ($scores['risk_id'] ?? 0);
    $base_score = (int) ($phase === 'planned' ? $tgt_score : $cur_score);

    if ($panel_dom_id === '') {
        $panel_dom_id = ($phase === 'planned' ? 'target-ce-unified-r' : 'mitigation-ce-unified-r') . $risk_id;
    }
    $collapse_id = 'risk-flow-whatif-' . $panel_dom_id;
    $toggle_label = $lang['SimulationPanel'] ?? 'Risk Simulation';
    $di = (array) ($scores['decision_intelligence'] ?? []);
    $presets = (array) ($di['presets'] ?? []);
    $appetite_threshold = (float) ($di['appetite_threshold'] ?? ($scores['appetite']['threshold'] ?? 8));
    $audit_ce_l = (float) ($audit['CE_current_L'] ?? $ce_l);
    $audit_ce_i = (float) ($audit['CE_current_I'] ?? $ce_i);
    $non_degradation = empty($scores['policy']['degradation_allowed']);

    ce_render_whatif_script_once();

    $render_sliders = static function () use (
        $escaper,
        $lang,
        $classicL,
        $classicI,
        $cur_score,
        $tgt_score,
        $risk_id,
        $ce_l,
        $ce_i,
        $base_score,
        $presets,
        $appetite_threshold,
        $audit_ce_l,
        $audit_ce_i,
        $non_degradation,
        $scores,
        $phase
    ): void {
        $within_appetite = $base_score <= $appetite_threshold;
        $appetite_cls = $within_appetite ? 'text-success' : ($base_score <= $appetite_threshold + 3 ? 'text-warning' : 'text-danger');
        $level = $base_score <= 6
            ? ($lang['Low'] ?? 'Low')
            : ($base_score <= 12 ? ($lang['Medium'] ?? 'Medium') : ($lang['High'] ?? 'High'));
        $base_leg = $phase === 'planned' ? ((array) ($scores['target'] ?? [])) : ((array) ($scores['current'] ?? []));
        $base_l = (int) ($base_leg['L'] ?? 0);
        $base_i = (int) ($base_leg['I'] ?? 0);
        $base_score_html = ce_render_score_indicator($base_score, $base_l, $base_i);

        echo "
                <div class='ce-whatif-panel'
                    data-classic-l='" . (int) $classicL . "'
                    data-classic-i='" . (int) $classicI . "'
                    data-current-score='" . (int) $cur_score . "'
                    data-target-score='" . (int) $tgt_score . "'
                    data-risk-id='" . (int) $risk_id . "'
                    data-appetite-threshold='" . $escaper->escapeHtml((string) $appetite_threshold) . "'
                    data-min-ce-l='" . $escaper->escapeHtml((string) $audit_ce_l) . "'
                    data-min-ce-i='" . $escaper->escapeHtml((string) $audit_ce_i) . "'
                    data-non-degradation='" . ($non_degradation ? '1' : '0') . "'>
                    <div class='d-flex flex-wrap gap-1 mb-2'>
        ";
        foreach ($presets as $key => $preset) {
            if (!is_array($preset)) {
                continue;
            }
            echo "<button type='button' class='btn btn-outline-secondary btn-sm ce-whatif-preset'
                data-ce-l='" . $escaper->escapeHtml((string) ($preset['CE_L'] ?? 0)) . "'
                data-ce-i='" . $escaper->escapeHtml((string) ($preset['CE_I'] ?? 0)) . "'>"
                . $escaper->escapeHtml((string) ($preset['label'] ?? $key)) . '</button>';
        }
        echo "
                    </div>
                    <div class='mb-2'>
                        <label class='form-label mb-0'>CE " . $escaper->escapeHtml($lang['Likelihood'] ?? 'L') . "
                            <span class='ce-whatif-l-val'>" . round($ce_l * 100) . "%</span></label>
                        <input type='range' class='form-range ce-whatif-slider ce-whatif-ce-l' min='0' max='100' step='1'
                            value='" . (int) round($ce_l * 100) . "' />
                    </div>
                    <div class='mb-2'>
                        <label class='form-label mb-0'>CE " . $escaper->escapeHtml($lang['Impact'] ?? 'I') . "
                            <span class='ce-whatif-i-val'>" . round($ce_i * 100) . "%</span></label>
                        <input type='range' class='form-range ce-whatif-slider ce-whatif-ce-i' min='0' max='100' step='1'
                            value='" . (int) round($ce_i * 100) . "' />
                    </div>
                    <div class='mb-2 p-2 rounded border bg-light'>
                        <div>" . $escaper->escapeHtml($lang['SimulatedRisk'] ?? 'Simulated') . ":
                            <span class='ce-whatif-score'>" . $base_score_html . "</span>
                            <span class='text-muted ms-1'>(<span class='ce-whatif-li'>—</span>)</span>
                            <span class='ms-2 badge ce-whatif-appetite-badge " . $escaper->escapeHtml($appetite_cls) . "'>"
                            . $escaper->escapeHtml($within_appetite ? ($lang['WithinAppetite'] ?? 'Within appetite') : ($lang['AboveAppetite'] ?? 'Above appetite'))
                            . "</span>
                        </div>
                        <div class='text-muted'>" . $escaper->escapeHtml($lang['RiskLevel'] ?? 'Level') . ":
                            <span class='ce-whatif-level'>" . $escaper->escapeHtml($level) . "</span>
                            <span class='ms-2'>" . $escaper->escapeHtml($lang['VsCurrent'] ?? 'vs current') . ":
                                <span class='ce-whatif-delta-cur'>0</span></span>
                            <span class='ms-2'>" . $escaper->escapeHtml($lang['VsTarget'] ?? 'vs target') . ":
                                <span class='ce-whatif-delta-tgt'>0</span></span>
                        </div>
                    </div>
                    <div class='form-check form-switch mb-2'>
                        <input class='form-check-input ce-whatif-explain-toggle' type='checkbox' id='ce-explain-toggle-" . (int) $risk_id . "'>
                        <label class='form-check-label' for='ce-explain-toggle-" . (int) $risk_id . "'>"
                            . $escaper->escapeHtml($lang['AIExplainMode'] ?? 'AI Explain Mode') . "</label>
                    </div>
                    <div class='ce-p6-explain-basic'>
        ";
        ce_render_p6_simulation_intel_body($scores);
        echo "
                    </div>
                </div>
        ";
    };

    if ($inline_column) {
        echo "
        <div class='mitigation-whatif-inline h-100 ce-p6-simulation-wrap'>
            <h6 class='fw-semibold small mb-2'>" . $escaper->escapeHtml($toggle_label) . "</h6>
            <div class='border rounded bg-white p-2 small'>
        ";
        ce_render_risk_movement_panel($scores, true);
        $render_sliders();
        echo "
            </div>
        </div>
        ";

        return;
    }

    echo "
        <div class='risk-flow-whatif-wrap mt-2 ce-p6-simulation-wrap'>
            <button class='btn btn-sm btn-outline-secondary w-100 text-start risk-flow-whatif-toggle collapsed'
                type='button' data-bs-toggle='collapse' data-bs-target='#" . $escaper->escapeHtml($collapse_id) . "'
                aria-expanded='false' aria-controls='" . $escaper->escapeHtml($collapse_id) . "'>
                <i class='fa fa-chevron-right risk-flow-chevron me-1'></i>
                " . $escaper->escapeHtml($toggle_label) . "
            </button>
            <div class='collapse' id='" . $escaper->escapeHtml($collapse_id) . "'>
                <div class='risk-flow-panel-body border border-top-0 rounded-bottom bg-white p-2 small'>
        ";
    ce_render_risk_movement_panel($scores, true);
    $render_sliders();
    echo "
                </div>
            </div>
        </div>
    ";
}

/**
 * AI Assistant: ISO control recommendations + smart advice.
 *
 * @param array<string, mixed> $scores
 */
function ce_render_ai_assistant_panel(array $scores): void
{
    global $lang, $escaper;

    $recs = (array) ($scores['control_recommendations'] ?? []);
    $smart = (array) ($scores['smart_advice'] ?? []);
    if (!function_exists('ce_risk_ai_explain_as_text')) {
        require_once realpath(__DIR__ . '/ce_risk_simulation.php');
    }
    $ai = ce_risk_ai_explain_as_text($scores['ai_explain'] ?? '');
    $has_content = ($recs !== [] || $ai !== '' || !empty($smart['summary']) || !empty($smart['actions']));
    $empty_msg = $lang['AIRiskAssistantEmpty'] ?? 'No AI recommendations available for this risk yet.';

    $title = $lang['AIRiskAssistant'] ?? 'AI Risk Assistant';
    $risk_id = (int) ($scores['risk_id'] ?? 0);

    ce_render_intel_collapsible_panel(
        'ai-assistant',
        $risk_id,
        $title,
        static function () use ($escaper, $lang, $ai, $smart, $recs, $has_content, $empty_msg): void {
            if (!$has_content) {
                ce_render_intel_empty_notice($empty_msg);

                return;
            }
            if ($ai !== '') {
                echo "<p class='mb-2'>" . $escaper->escapeHtml($ai) . "</p>";
            }
            if (!empty($smart['summary'])) {
                echo "<p class='fw-semibold mb-1'>" . $escaper->escapeHtml((string) $smart['summary']) . "</p>";
            }
            $actions = (array) ($smart['actions'] ?? []);
            if ($actions !== []) {
                echo "<ul class='mb-2 ps-3'>";
                foreach ($actions as $act) {
                    echo '<li>' . $escaper->escapeHtml((string) $act) . '</li>';
                }
                echo '</ul>';
            }

            if ($recs !== []) {
                echo "<div class='fw-semibold mb-1'>" . $escaper->escapeHtml($lang['RecommendedControls'] ?? 'Recommended controls') . "</div>";
                echo "<div class='table-responsive'><table class='table table-sm mb-0'><thead><tr>
                    <th>" . $escaper->escapeHtml($lang['Control'] ?? 'Control') . "</th>
                    <th>" . $escaper->escapeHtml($lang['ExpectedEffect'] ?? 'Expected effect') . "</th>
                    <th>" . $escaper->escapeHtml($lang['Priority'] ?? 'Priority') . "</th>
                    </tr></thead><tbody>";
                foreach (array_slice($recs, 0, 5) as $rec) {
                    $eff = (array) ($rec['expected_effect'] ?? []);
                    echo '<tr><td><span class="text-muted">' . $escaper->escapeHtml((string) ($rec['control_id'] ?? '')) . '</span> '
                        . $escaper->escapeHtml((string) ($rec['name'] ?? ''))
                        . '<div class="text-muted fst-italic">' . $escaper->escapeHtml((string) ($rec['reason'] ?? '')) . '</div></td><td>L '
                        . $escaper->escapeHtml((string) round(((float) ($eff['CE_L'] ?? 0)) * 100)) . '%, I '
                        . $escaper->escapeHtml((string) round(((float) ($eff['CE_I'] ?? 0)) * 100)) . '%</td><td>'
                        . $escaper->escapeHtml((string) ($rec['priority'] ?? '')) . '</td></tr>';
                }
                echo '</tbody></table></div>';
            }
        }
    );
}

/**
 * Compliance dashboard: audit readiness, gaps, alerts.
 *
 * @param array<string, mixed> $scores
 */
function ce_render_compliance_dashboard_panel(array $scores): void
{
    global $lang, $escaper;

    // FEATURE FLAG (P1): merged into unified compliance panel
    if (function_exists('ce_use_unified_compliance_panel') && ce_use_unified_compliance_panel()) {
        return;
    }

    $audit = (array) ($scores['audit_readiness'] ?? []);
    $empty_msg = $lang['ComplianceDashboardEmpty'] ?? 'Compliance metrics will appear when controls and evidence are linked to this risk.';

    $score = (int) ($audit['score'] ?? 0);
    $level = (string) ($audit['level'] ?? '');
    $gaps = (int) ($audit['gaps'] ?? 0);
    $alerts = (array) ($scores['compliance_alerts'] ?? []);
    $advice = (array) ($scores['audit_advice'] ?? []);

    $level_cls = $score >= 80 ? 'text-success' : ($score >= 60 ? 'text-warning' : 'text-danger');
    $title = $lang['ComplianceDashboard'] ?? 'Compliance dashboard';
    $header_suffix = "
                <span class='text-muted ms-2 {$level_cls}'>" . $escaper->escapeHtml($lang['AuditReadiness'] ?? 'Audit readiness')
        . ': ' . (int) $score . '%</span>';

    ce_render_intel_collapsible_panel(
        'compliance-dashboard',
        (int) ($scores['risk_id'] ?? 0),
        $title,
        static function () use ($escaper, $lang, $score, $level, $gaps, $alerts, $advice, $level_cls, $audit, $empty_msg): void {
            if ($audit === []) {
                ce_render_intel_empty_notice($empty_msg);

                return;
            }
            echo "
                <div class='d-flex flex-wrap justify-content-between align-items-center mb-2'>
                    <span class='{$level_cls} fw-bold'>" . $escaper->escapeHtml($lang['AuditReadiness'] ?? 'Audit readiness') . ": {$score}% ({$level})</span>
                </div>
                <div class='mb-1'>" . $escaper->escapeHtml($lang['ControlGaps'] ?? 'Control gaps') . ": <strong>{$gaps}</strong>
                    · " . $escaper->escapeHtml($lang['Alerts'] ?? 'Alerts') . ": <strong>" . count($alerts) . "</strong></div>
            ";

            if (!empty($advice['summary'])) {
                echo "<p class='mb-1 text-muted'>" . $escaper->escapeHtml((string) $advice['summary']) . "</p>";
            }
            if ($alerts !== []) {
                echo "<ul class='mb-0 ps-3'>";
                foreach (array_slice($alerts, 0, 5) as $alert) {
                    echo '<li class="text-' . ($alert['severity'] === 'high' ? 'danger' : 'warning') . '">'
                        . $escaper->escapeHtml((string) ($alert['message'] ?? $alert['type'] ?? '')) . '</li>';
                }
                echo '</ul>';
            }
        },
        $header_suffix
    );
}

/**
 * Statement of Applicability table.
 *
 * @param array<string, mixed> $scores
 */
function ce_render_soa_panel(array $scores): void
{
    global $lang, $escaper;

    // FEATURE FLAG (P1): merged into unified compliance panel
    if (function_exists('ce_use_unified_compliance_panel') && ce_use_unified_compliance_panel()) {
        return;
    }

    $soa = (array) ($scores['SoA'] ?? []);
    $empty_msg = $lang['StatementOfApplicabilityEmpty'] ?? 'No Statement of Applicability entries for this risk yet.';

    $title = $lang['StatementOfApplicability'] ?? 'Statement of Applicability (SoA)';
    $header_suffix = "<span class='text-muted ms-2'>(" . count($soa) . ")</span>";

    ce_render_intel_collapsible_panel(
        'soa',
        (int) ($scores['risk_id'] ?? 0),
        $title,
        static function () use ($escaper, $lang, $soa, $empty_msg): void {
            if ($soa === []) {
                ce_render_intel_empty_notice($empty_msg);

                return;
            }
            echo "
                    <div class='table-responsive'>
                        <table class='table table-sm mb-0'>
                            <thead><tr>
                                <th>" . $escaper->escapeHtml($lang['Control'] ?? 'Control') . "</th>
                                <th>" . $escaper->escapeHtml($lang['Applicable'] ?? 'Applicable') . "</th>
                                <th>" . $escaper->escapeHtml($lang['Implemented'] ?? 'Implemented') . "</th>
                                <th class='text-end'>" . $escaper->escapeHtml($lang['Effectiveness'] ?? 'Eff.') . "</th>
                                <th>" . $escaper->escapeHtml($lang['Justification'] ?? 'Justification') . "</th>
                            </tr></thead><tbody>
            ";

            foreach ($soa as $row) {
                $impl = !empty($row['implemented']) ? '✓' : '—';
                $eff = round(((float) ($row['effectiveness'] ?? 0)) * 100);
                echo '<tr><td>' . $escaper->escapeHtml((string) ($row['control_id'] ?? '')) . ' '
                    . $escaper->escapeHtml((string) ($row['name'] ?? '')) . '</td><td>✓</td><td>'
                    . $escaper->escapeHtml($impl) . '</td><td class="text-end">' . $eff . '%</td><td class="text-muted">'
                    . $escaper->escapeHtml((string) ($row['justification'] ?? '')) . '</td></tr>';
            }

            echo '</tbody></table></div>';
        },
        $header_suffix
    );
}

/**
 * Evidence tracker per control.
 *
 * @param array<string, mixed> $scores
 */
function ce_render_evidence_tracker_panel(array $scores): void
{
    global $lang, $escaper;

    // FEATURE FLAG (P1): merged into unified compliance panel
    if (function_exists('ce_use_unified_compliance_panel') && ce_use_unified_compliance_panel()) {
        return;
    }

    $evidence = (array) ($scores['evidence'] ?? []);
    $empty_msg = $lang['EvidenceTrackerEmpty'] ?? 'No evidence records linked to controls for this risk.';

    $title = $lang['EvidenceTracker'] ?? 'Evidence tracker';
    $header_suffix = "<span class='text-muted ms-2'>(" . count($evidence) . ")</span>";

    ce_render_intel_collapsible_panel(
        'evidence',
        (int) ($scores['risk_id'] ?? 0),
        $title,
        static function () use ($escaper, $lang, $evidence, $empty_msg): void {
            if ($evidence === []) {
                ce_render_intel_empty_notice($empty_msg);

                return;
            }
            echo "
                    <div class='table-responsive'>
                        <table class='table table-sm mb-0'>
                            <thead><tr>
                                <th>" . $escaper->escapeHtml($lang['Control'] ?? 'Control') . "</th>
                                <th>" . $escaper->escapeHtml($lang['Type'] ?? 'Type') . "</th>
                                <th>" . $escaper->escapeHtml($lang['LastUpdated'] ?? 'Updated') . "</th>
                                <th>" . $escaper->escapeHtml($lang['Status'] ?? 'Status') . "</th>
                            </tr></thead><tbody>
            ";

            foreach ($evidence as $e) {
                $st = (string) ($e['status'] ?? 'missing');
                $st_cls = $st === 'valid' ? 'text-success' : ($st === 'expired' ? 'text-danger' : 'text-muted');
                echo '<tr><td>' . $escaper->escapeHtml((string) ($e['control_id'] ?? '')) . '</td><td>'
                    . $escaper->escapeHtml((string) ($e['evidence_type'] ?? '')) . '</td><td>'
                    . $escaper->escapeHtml((string) ($e['last_updated'] ?? '—')) . '</td><td class="' . $st_cls . '">'
                    . $escaper->escapeHtml($st) . '</td></tr>';
            }

            echo '</tbody></table></div>';
        },
        $header_suffix
    );
}

/**
 * Risk trend mini-chart (history table + forecast).
 *
 * @param array<string, mixed> $scores
 */
function ce_render_risk_trend_panel(array $scores): void
{
    global $lang, $escaper;

    $trend = (array) ($scores['trend'] ?? []);
    $history = (array) ($trend['history'] ?? []);
    $empty_msg = $lang['RiskTrendEmpty'] ?? 'Risk trend history will appear after multiple scoring updates.';

    $dir = (string) ($trend['direction'] ?? 'stable');
    $velocity = (float) ($trend['velocity'] ?? 0);
    $forecast = (int) ($trend['forecast_30d'] ?? 0);
    $title = $lang['RiskTrendPanel'] ?? ($lang['RiskTrend'] ?? 'Risk trend');
    $header_suffix = "
                <span class='text-muted ms-2'>" . $escaper->escapeHtml($lang['Direction'] ?? 'Direction') . ":
                    <strong>" . $escaper->escapeHtml($dir) . "</strong></span>";

    ce_render_intel_collapsible_panel(
        'risk-trend',
        (int) ($scores['risk_id'] ?? 0),
        $title,
        static function () use ($escaper, $lang, $dir, $velocity, $forecast, $history, $empty_msg): void {
            if ($history === []) {
                ce_render_intel_empty_notice($empty_msg);

                return;
            }
            echo "
                <div class='mb-1'>
                    " . $escaper->escapeHtml($lang['Direction'] ?? 'Direction') . ":
                    <strong>" . $escaper->escapeHtml($dir) . "</strong>
                    · " . $escaper->escapeHtml($lang['Velocity'] ?? 'Velocity') . ": "
                . $escaper->escapeHtml((string) $velocity) . "/day
                    · " . $escaper->escapeHtml($lang['Forecast30d'] ?? '30d forecast') . ":
                    <strong>" . (int) $forecast . "</strong>
                </div>
                <div class='d-flex align-items-end gap-1 ce-trend-bars' style='height:48px;'>
            ";

            $max = max(1.0, ...array_map(static fn ($p) => (float) ($p['score'] ?? 0), $history));
            foreach ($history as $p) {
                $h = max(4, (int) round(((float) ($p['score'] ?? 0) / $max) * 44));
                echo "<span class='bg-primary opacity-75 rounded-top' style='width:8px;height:" . (int) $h . "px' title='"
                    . $escaper->escapeHtml((string) ($p['date'] ?? '')) . ': ' . $escaper->escapeHtml((string) ($p['score'] ?? ''))
                    . "'></span>";
            }

            echo '</div>';
        },
        $header_suffix
    );
}

/**
 * Portfolio priority top-N (management view); call from dashboard separately.
 */
function ce_render_portfolio_priority_panel(int $limit = 10): void
{
    global $lang, $escaper;

    if (!function_exists('get_portfolio_risk_priority')) {
        require_once __DIR__ . '/ce_risk_assistant.php';
    }

    $rows = get_portfolio_risk_priority($limit);
    if ($rows === []) {
        return;
    }

    echo "
        <div class='card border mb-3 ce-portfolio-priority-panel'>
            <div class='card-body py-2 px-3'>
                <h6 class='fw-semibold'>" . $escaper->escapeHtml($lang['PortfolioPriority'] ?? 'Top risks to address') . "</h6>
                <div class='table-responsive'><table class='table table-sm mb-0'>
                    <thead><tr>
                        <th>" . $escaper->escapeHtml($lang['Risk'] ?? 'Risk') . "</th>
                        <th class='text-end'>" . $escaper->escapeHtml($lang['Priority'] ?? 'Priority') . "</th>
                        <th>" . $escaper->escapeHtml($lang['Reason'] ?? 'Reason') . "</th>
                    </tr></thead><tbody>
    ";

    foreach ($rows as $row) {
        echo '<tr><td><a href="management/view.php?id=' . (int) ($row['risk_id'] ?? 0) . '">#'
            . (int) ($row['risk_id'] ?? 0) . '</a></td><td class="text-end">'
            . $escaper->escapeHtml((string) ($row['priority_score'] ?? '')) . '</td><td class="small">'
            . $escaper->escapeHtml((string) ($row['reason'] ?? '')) . '</td></tr>';
    }

    echo '</tbody></table></div></div></div>';
}

/**
 * Control Effectiveness layers: current, planned Δ, total (target tab) or current only.
 *
 * @param array<string, mixed> $scores get_risk_scores() result
 */
function ce_render_ce_layers_panel(array $scores, string $phase = 'current'): void
{
    global $lang, $escaper;

    if (!function_exists('ce_format_ce_percent')) {
        require_once __DIR__ . '/ce_target_policy.php';
    }

    $audit = (array) ($scores['audit'] ?? []);
    $target = (array) ($scores['target'] ?? []);
    $is_planned = ($phase === 'planned');

    $ce_cur_l = (float) ($audit['CE_current_L'] ?? 0);
    $ce_cur_i = (float) ($audit['CE_current_I'] ?? 0);
    $ce_inc_l = (float) ($target['CE_incremental_L'] ?? $audit['CE_incremental_L'] ?? 0);
    $ce_inc_i = (float) ($target['CE_incremental_I'] ?? $audit['CE_incremental_I'] ?? 0);
    $ce_tot_l = (float) ($target['CE_total_L'] ?? $target['CE_L'] ?? $audit['CE_target_L'] ?? $ce_cur_l);
    $ce_tot_i = (float) ($target['CE_total_I'] ?? $target['CE_I'] ?? $audit['CE_target_I'] ?? $ce_cur_i);

    $title = $lang['ControlEffectivenessLayers'] ?? 'Control Effectiveness';
    $lbl_current = $lang['CELayerCurrent'] ?? 'Current';
    $lbl_planned = $lang['CELayerPlannedDelta'] ?? 'Planned';
    $lbl_total = $lang['CELayerTotal'] ?? 'Total';
    $lbl_l = $lang['Likelihood'] ?? 'Likelihood';
    $lbl_i = $lang['Impact'] ?? 'Impact';

    echo "
        <div class='card border mt-2 ce-layers-panel'>
            <div class='card-body py-2 px-3'>
                <h6 class='card-title mb-2 small fw-semibold'>" . $escaper->escapeHtml($title) . "</h6>
                <div class='row g-2 small'>
                    <div class='col-md-6'>
                        <div class='fw-semibold text-muted mb-1'>" . $escaper->escapeHtml($lbl_l) . "</div>
                        <div>" . $escaper->escapeHtml($lbl_current) . ": <span class='ce-layer-cur-l'>" . $escaper->escapeHtml(ce_format_ce_percent($ce_cur_l)) . "</span></div>
    ";

    if ($is_planned) {
        echo "
                        <div>" . $escaper->escapeHtml($lbl_planned) . ": <span class='ce-layer-inc-l'>" . $escaper->escapeHtml(ce_format_signed_ce_delta($ce_inc_l)) . "</span></div>
                        <div>" . $escaper->escapeHtml($lbl_total) . ": <span class='ce-layer-tot-l fw-semibold'>" . $escaper->escapeHtml(ce_format_ce_percent($ce_tot_l)) . "</span></div>
        ";
    } else {
        echo "
                        <div>" . $escaper->escapeHtml($lbl_total) . ": <span class='ce-layer-tot-l fw-semibold'>" . $escaper->escapeHtml(ce_format_ce_percent($ce_cur_l)) . "</span></div>
        ";
    }

    echo "
                    </div>
                    <div class='col-md-6'>
                        <div class='fw-semibold text-muted mb-1'>" . $escaper->escapeHtml($lbl_i) . "</div>
                        <div>" . $escaper->escapeHtml($lbl_current) . ": <span class='ce-layer-cur-i'>" . $escaper->escapeHtml(ce_format_ce_percent($ce_cur_i)) . "</span></div>
    ";

    if ($is_planned) {
        echo "
                        <div>" . $escaper->escapeHtml($lbl_planned) . ": <span class='ce-layer-inc-i'>" . $escaper->escapeHtml(ce_format_signed_ce_delta($ce_inc_i)) . "</span></div>
                        <div>" . $escaper->escapeHtml($lbl_total) . ": <span class='ce-layer-tot-i fw-semibold'>" . $escaper->escapeHtml(ce_format_ce_percent($ce_tot_i)) . "</span></div>
        ";
    } else {
        echo "
                        <div>" . $escaper->escapeHtml($lbl_total) . ": <span class='ce-layer-tot-i fw-semibold'>" . $escaper->escapeHtml(ce_format_ce_percent($ce_cur_i)) . "</span></div>
        ";
    }

    echo "
                    </div>
                </div>
            </div>
        </div>
    ";
}

/**
 * P6.3 — Control contribution breakdown table.
 *
 * @param array<int, array<string, mixed>> $contributions
 */
function ce_render_control_contribution_breakdown(array $contributions, string $wrapper_class = 'mb-2'): void
{
    global $lang, $escaper;

    if ($contributions === []) {
        return;
    }

    if (!function_exists('ce_proposal_status_label')) {
        require_once realpath(__DIR__ . '/control_proposal_engine.php');
    }

    $title = $lang['ControlContributionBreakdown'] ?? 'Control Contribution Breakdown';
    $col_control = $lang['Control'] ?? 'Control';
    $col_source = $lang['Source'] ?? 'Source';
    $col_type = $lang['Type'] ?? 'Type';
    $col_delta = $lang['RiskReductionDelta'] ?? 'Δ Risk';
    $col_impact = $lang['Impact'] ?? 'Impact';

    echo "
        <div class='" . $escaper->escapeHtml($wrapper_class) . " ce-contribution-breakdown'>
            <strong>" . $escaper->escapeHtml($title) . "</strong>
            <div class='table-responsive mt-1'>
                <table class='table table-bordered table-sm mb-0 small'>
                    <thead>
                        <tr>
                            <th>" . $escaper->escapeHtml($col_control) . "</th>
                            <th class='text-center'>" . $escaper->escapeHtml($col_source) . "</th>
                            <th class='text-center'>" . $escaper->escapeHtml($col_type) . "</th>
                            <th class='text-center'>" . $escaper->escapeHtml($col_delta) . "</th>
                            <th class='text-center'>" . $escaper->escapeHtml($col_impact) . "</th>
                        </tr>
                    </thead>
                    <tbody>
    ";

    foreach ($contributions as $row) {
        $delta = (int) ($row['delta_risk'] ?? 0);
        $effective = !empty($row['effective']) || $delta > 0;
        $axis = (string) ($row['impact_axis'] ?? 'likelihood');
        $impact_label = $axis === 'impact'
            ? ($lang['Impact'] ?? 'Impact')
            : ($lang['Likelihood'] ?? 'Likelihood');
        if (!$effective) {
            $impact_label = $lang['NoEffect'] ?? 'No effect';
        }
        $delta_html = $delta > 0
            ? '<span class="text-success">−' . $escaper->escapeHtml((string) $delta) . '</span>'
            : '<span class="text-muted">0</span>';
        $source = (string) ($row['source'] ?? '');
        if ($source === 'proposed') {
            $status_key = (string) ($row['proposal_status'] ?? '');
            $status_txt = function_exists('ce_proposal_status_label')
                ? ce_proposal_status_label($status_key)
                : $status_key;
            $source_label = ($lang['ProposedControl'] ?? 'Proposed')
                . ($status_txt !== '' ? ' (' . $status_txt . ')' : '');
        } elseif ($source === 'target') {
            $source_label = $lang['TargetRisk'] ?? 'Target';
        } else {
            $source_label = $lang['CurrentRisk'] ?? 'Current';
        }

        echo "
                        <tr>
                            <td>" . $escaper->escapeHtml((string) ($row['name'] ?? '')) . "</td>
                            <td class='text-center'>" . $escaper->escapeHtml($source_label) . "</td>
                            <td class='text-center'>" . $escaper->escapeHtml((string) ($row['type'] ?? '')) . "</td>
                            <td class='text-center'>" . $delta_html . "</td>
                            <td class='text-center text-muted'>" . $escaper->escapeHtml($impact_label) . "</td>
                        </tr>
        ";
    }

    echo "
                    </tbody>
                </table>
            </div>
        </div>
    ";
}

/**
 * V2 score explain / calculation panel.
 * Compact mode uses the same chrome + Risk Assessment Summary as Explain Risk Calculation.
 *
 * @param array<string, mixed> $trace score_explain payload
 * @param array<string, mixed>|null $scores full get_risk_scores() package (preferred for compact UI)
 */
function ce_render_v2_score_explain_trace(array $trace, bool $compact = false, ?array $scores = null): void
{
    global $lang, $escaper;

    $fmt_pct = static function (float $fraction): string {
        return number_format($fraction * 100.0, 1) . '%';
    };

    $inh = (array) ($trace['inherent'] ?? []);
    $cur = (array) ($trace['current'] ?? []);
    $tgt = (array) ($trace['target'] ?? []);
    $title = $lang['V2ScoreExplainTitle'] ?? 'V2 score calculation';
    $agg_label = $lang['V2CeAggregateMode'] ?? 'CE aggregation';
    $agg_mode = (string) ($trace['ce_aggregate_mode'] ?? 'multiplicative');
    $collapse_id = 'v2-score-explain-' . md5(json_encode([
        (string) ($inh['score'] ?? ''),
        (string) ($cur['score'] ?? ''),
        (string) ($tgt['score'] ?? ''),
        $agg_mode,
    ]));

    // Prefer a simple Risk Assessment Summary for residual compact callers (not the top Summary panel).
    if ($compact && is_array($scores) && $scores !== []) {
        if (function_exists('ce_mitigation_unified_assets_emit_once')) {
            ce_mitigation_unified_assets_emit_once();
        }
        $toggle_class = 'collapsed';
        $collapse_class = 'collapse';
        echo "
        <div class='risk-flow-explain-panel ce-explain-panel v2-score-explain-panel'>
            <button class='btn btn-sm btn-light border w-100 text-start risk-flow-explain-toggle " . $escaper->escapeHtml($toggle_class) . "' type='button'
                data-bs-toggle='collapse' data-bs-target='#" . $escaper->escapeHtml($collapse_id) . "'
                aria-expanded='false' aria-controls='" . $escaper->escapeHtml($collapse_id) . "'>
                <i class='fa fa-chevron-right risk-flow-chevron me-1'></i>
                <span class='fw-semibold'>" . $escaper->escapeHtml($title) . "</span>
            </button>
            <div class='" . $escaper->escapeHtml($collapse_class) . "' id='" . $escaper->escapeHtml($collapse_id) . "'>
                <div class='risk-flow-explain-body border border-top-0 rounded-bottom bg-white p-2 small'>
        ";
        ce_render_risk_assessment_summary($scores, 'inherent_current');
        echo "
                </div>
            </div>
        </div>
        ";

        return;
    }

    $inherent_line = sprintf(
        'L₀=%d, I₀=%d → score %s',
        (int) ($inh['L0'] ?? 0),
        (int) ($inh['I0'] ?? 0),
        $escaper->escapeHtml((string) ($inh['score'] ?? ''))
    );
    $current_line = sprintf(
        'CE_L=%s, CE_I=%s, DE=%s → L %s→%d, I %s→%d → score %s',
        $escaper->escapeHtml($fmt_pct((float) ($cur['CE_L'] ?? 0))),
        $escaper->escapeHtml($fmt_pct((float) ($cur['CE_I'] ?? 0))),
        $escaper->escapeHtml($fmt_pct((float) ($cur['DE'] ?? 0))),
        $escaper->escapeHtml((string) ($cur['continuous_L'] ?? '')),
        (int) ($cur['L_snapped'] ?? 0),
        $escaper->escapeHtml((string) ($cur['continuous_I'] ?? '')),
        (int) ($cur['I_snapped'] ?? 0),
        $escaper->escapeHtml((string) ($cur['score'] ?? ''))
    );
    $target_line = sprintf(
        '%s | CE_L=%s, CE_I=%s, DE=%s → L %s→%d, I %s→%d → score %s',
        $escaper->escapeHtml($lang['V2SequentialFromCurrent'] ?? 'sequential from current'),
        $escaper->escapeHtml($fmt_pct((float) ($tgt['CE_L'] ?? 0))),
        $escaper->escapeHtml($fmt_pct((float) ($tgt['CE_I'] ?? 0))),
        $escaper->escapeHtml($fmt_pct((float) ($tgt['DE'] ?? 0))),
        $escaper->escapeHtml((string) ($tgt['continuous_L'] ?? '')),
        (int) ($tgt['L_snapped'] ?? 0),
        $escaper->escapeHtml((string) ($tgt['continuous_I'] ?? '')),
        (int) ($tgt['I_snapped'] ?? 0),
        $escaper->escapeHtml((string) ($tgt['score'] ?? ''))
    );

    if ($compact) {
        // Fallback chrome matching Explain Risk Calculation when full scores payload is unavailable.
        echo "
        <div class='risk-flow-explain-panel ce-explain-panel v2-score-explain-panel'>
            <button class='btn btn-sm btn-light border w-100 text-start risk-flow-explain-toggle collapsed' type='button'
                data-bs-toggle='collapse' data-bs-target='#" . $escaper->escapeHtml($collapse_id) . "'
                aria-expanded='false' aria-controls='" . $escaper->escapeHtml($collapse_id) . "'>
                <i class='fa fa-chevron-right risk-flow-chevron me-1'></i>
                <span class='fw-semibold'>" . $escaper->escapeHtml($title) . "</span>
            </button>
            <div class='collapse' id='" . $escaper->escapeHtml($collapse_id) . "'>
                <div class='risk-flow-explain-body border border-top-0 rounded-bottom bg-white p-2 small'>
                    <div class='text-muted mb-2'>" . $escaper->escapeHtml($agg_label) . ': '
            . $escaper->escapeHtml($agg_mode) . "</div>
                    <div class='mb-2'><strong>" . $escaper->escapeHtml($lang['InherentRisk'] ?? 'Inherent') . ':</strong> ' . $inherent_line . "</div>
                    <div class='mb-2'><strong>" . $escaper->escapeHtml($lang['CurrentRisk'] ?? 'Current') . ':</strong><br>' . $current_line . "</div>
                    <div class='mb-0'><strong>" . $escaper->escapeHtml($lang['TargetRisk'] ?? 'Target') . ':</strong><br>' . $target_line . "</div>
                </div>
            </div>
        </div>
        ";

        return;
    }

    echo "
        <div class='v2-score-explain-trace mb-2'>
            <div class='fw-semibold mb-1'>" . $escaper->escapeHtml($title) . "</div>
            <div class='text-muted mb-2'>" . $escaper->escapeHtml($agg_label) . ': '
        . $escaper->escapeHtml($agg_mode) . "</div>
            <div class='mb-1'><strong>" . $escaper->escapeHtml($lang['InherentRisk'] ?? 'Inherent') . ':</strong> ' . $inherent_line . "</div>
            <div class='mb-1'><strong>" . $escaper->escapeHtml($lang['CurrentRisk'] ?? 'Current') . ':</strong><br>' . $current_line . "</div>
            <div class='mb-1'><strong>" . $escaper->escapeHtml($lang['TargetRisk'] ?? 'Target') . ':</strong><br>' . $target_line . "</div>
        </div>
    ";
}

/**
 * Risk level label + badge color for a scored leg (respects configured risk level method).
 *
 * @return array{level: string, color: string}
 */
function ce_risk_leg_level_display(int $likelihood, int $impact, float $score): array
{
    if ($likelihood >= 1 && $impact >= 1 && $score > 0) {
        if (!function_exists('get_risk_level_by_method')) {
            require_once __DIR__ . '/risk_level_method.php';
        }

        return [
            'level' => get_risk_level_by_method($impact, $likelihood, $score),
            'color' => get_risk_color_by_method($impact, $likelihood, $score),
        ];
    }

    if (!function_exists('riskLevel')) {
        require_once __DIR__ . '/risk_calculation.php';
    }
    $level = riskLevel($score);

    return [
        'level' => $level,
        'color' => ce_risk_assessment_level_color($level),
    ];
}

/**
 * Extract inherent vs current metrics for Risk Assessment Summary dashboard.
 *
 * @return array<string, mixed>|null
 */
function ce_risk_assessment_summary_metrics(array $scores): ?array
{
    $inh_leg = (array) ($scores['inherent'] ?? []);
    $cur_leg = (array) ($scores['current'] ?? []);

    $inh_l = (int) ($inh_leg['L'] ?? 0);
    $inh_i = (int) ($inh_leg['I'] ?? 0);
    $cur_l = (int) ($cur_leg['L'] ?? 0);
    $cur_i = (int) ($cur_leg['I'] ?? 0);

    if ($inh_l < 1 || $inh_i < 1 || $cur_l < 1 || $cur_i < 1) {
        return null;
    }

    if (!function_exists('riskLevel')) {
        require_once __DIR__ . '/risk_calculation.php';
    }

    $inh_score = (int) round((float) ($inh_leg['score_display'] ?? $inh_leg['score'] ?? 0));
    $cur_score = (int) round((float) ($cur_leg['score_display'] ?? $cur_leg['score'] ?? 0));
    $inh_level_disp = ce_risk_leg_level_display($inh_l, $inh_i, (float) $inh_score);
    $cur_level_disp = ce_risk_leg_level_display($cur_l, $cur_i, (float) $cur_score);

    return [
        'inh' => [
            'l' => $inh_l,
            'i' => $inh_i,
            'score' => $inh_score,
            'level' => (string) $inh_level_disp['level'],
            'score_color' => ce_summary_score_indicator_color($inh_l, $inh_i, (float) $inh_score),
            'level_color' => (string) $inh_level_disp['color'],
        ],
        'cur' => [
            'l' => $cur_l,
            'i' => $cur_i,
            'score' => $cur_score,
            'level' => (string) $cur_level_disp['level'],
            'score_color' => ce_summary_score_indicator_color($cur_l, $cur_i, (float) $cur_score),
            'level_color' => (string) $cur_level_disp['color'],
        ],
        'delta_score' => $cur_score - $inh_score,
        'delta_l' => $cur_l - $inh_l,
        'delta_i' => $cur_i - $inh_i,
    ];
}

/**
 * Extract current vs target metrics for Risk Assessment Summary dashboard.
 *
 * @return array<string, mixed>|null
 */
function ce_risk_assessment_summary_metrics_current_target(array $scores): ?array
{
    $cur_leg = (array) ($scores['current'] ?? []);
    $tgt_leg = (array) ($scores['target'] ?? []);

    $cur_l = (int) ($cur_leg['L'] ?? 0);
    $cur_i = (int) ($cur_leg['I'] ?? 0);
    $tgt_l = (int) ($tgt_leg['L'] ?? 0);
    $tgt_i = (int) ($tgt_leg['I'] ?? 0);

    if ($cur_l < 1 || $cur_i < 1 || $tgt_l < 1 || $tgt_i < 1) {
        return null;
    }

    $cur_score = (int) round((float) ($cur_leg['score_display'] ?? $cur_leg['score'] ?? 0));
    $tgt_score = (int) round((float) ($tgt_leg['score_display'] ?? $tgt_leg['score'] ?? 0));
    $cur_level_disp = ce_risk_leg_level_display($cur_l, $cur_i, (float) $cur_score);
    $tgt_level_disp = ce_risk_leg_level_display($tgt_l, $tgt_i, (float) $tgt_score);

    return [
        'cur' => [
            'l' => $cur_l,
            'i' => $cur_i,
            'score' => $cur_score,
            'level' => (string) $cur_level_disp['level'],
            'score_color' => ce_summary_score_indicator_color($cur_l, $cur_i, (float) $cur_score),
            'level_color' => (string) $cur_level_disp['color'],
        ],
        'tgt' => [
            'l' => $tgt_l,
            'i' => $tgt_i,
            'score' => $tgt_score,
            'level' => (string) $tgt_level_disp['level'],
            'score_color' => ce_summary_score_indicator_color($tgt_l, $tgt_i, (float) $tgt_score),
            'level_color' => (string) $tgt_level_disp['color'],
        ],
        'delta_score' => $tgt_score - $cur_score,
        'delta_l' => $tgt_l - $cur_l,
        'delta_i' => $tgt_i - $cur_i,
    ];
}

/**
 * Extract applied control effectiveness (DE, CE-L, CE-I) from scores payload.
 *
 * @return array{de: float, ce_l: float, ce_i: float}
 */
function ce_risk_assessment_summary_controls(array $scores): array
{
    $cur_leg = (array) ($scores['current'] ?? []);
    $ce = (array) ($scores['ce'] ?? []);
    $de = (array) ($scores['de'] ?? []);
    $ce_current = (array) ($ce['current'] ?? []);
    $trace = (array) ($scores['score_explain'] ?? []);
    $trace_cur = (array) ($trace['current'] ?? []);

    return [
        'de' => (float) ($de['current'] ?? $cur_leg['DE'] ?? $trace_cur['DE'] ?? 0),
        'ce_l' => (float) ($ce_current['L'] ?? $cur_leg['CE_L'] ?? $trace_cur['CE_L'] ?? 0),
        'ce_i' => (float) ($ce_current['I'] ?? $cur_leg['CE_I'] ?? $trace_cur['CE_I'] ?? 0),
    ];
}

/**
 * Extract Target CE for Calculation Summary (risk-level, Phase 4 SSOT).
 *
 * Binds CE_L_target / CE_I_target from scores — never control-level OCE.
 * DE is not used in Target Risk math (returned as 0 for API shape stability).
 *
 * @return array{de: float, ce_l: float, ce_i: float, ce_l_target: float, ce_i_target: float}
 */
function ce_risk_assessment_summary_controls_target(array $scores): array
{
    $tgt_leg = (array) ($scores['target'] ?? []);
    $ce = (array) ($scores['ce'] ?? []);
    $ce_target = (array) ($ce['target'] ?? []);
    $pipe = (array) ($scores['ce_pipeline'] ?? []);
    $trace = (array) ($scores['score_explain'] ?? []);
    $trace_tgt = (array) ($trace['target'] ?? []);

    $ce_l = (float) ($scores['CE_L_target']
        ?? $pipe['CE_L_target']
        ?? $ce_target['L']
        ?? $tgt_leg['CE_L_target']
        ?? $tgt_leg['CE_L']
        ?? $trace_tgt['CE_L']
        ?? 0);
    $ce_i = (float) ($scores['CE_I_target']
        ?? $pipe['CE_I_target']
        ?? $ce_target['I']
        ?? $tgt_leg['CE_I_target']
        ?? $tgt_leg['CE_I']
        ?? $trace_tgt['CE_I']
        ?? 0);

    return [
        'de' => 0.0,
        'ce_l' => $ce_l,
        'ce_i' => $ce_i,
        'ce_l_target' => $ce_l,
        'ce_i_target' => $ce_i,
    ];
}

function ce_risk_assessment_format_percent(float $fraction): string
{
    return number_format(max(0.0, min(1.0, $fraction)) * 100.0, 1) . '%';
}

/**
 * Interpolate green (#00CD00) → red (#FF0000) for effectiveness slider fill.
 */
function ce_risk_assessment_percent_slider_color(float $fraction): string
{
    $fraction = max(0.0, min(1.0, $fraction));
    $r = (int) round(255 * $fraction);
    $g = (int) round(205 * (1.0 - $fraction));

    return sprintf('#%02X%02X00', $r, $g);
}

/**
 * Control Applied metric row with mini bar (same track style as risk-flow card).
 */
function ce_risk_assessment_control_slider_html(
    string $icon_class,
    string $title,
    float $fraction,
    string $tooltip = ''
): string {
    global $escaper;

    $fraction = max(0.0, min(1.0, $fraction));
    $pct_label = ce_risk_assessment_format_percent($fraction);
    $pct_pos = number_format($fraction * 100.0, 1, '.', '');
    $marker_color = ce_risk_assessment_percent_slider_color($fraction);
    $meter_label = $title . ': ' . $pct_label;
    $tip = $tooltip !== '' ? $tooltip : $title;
    $title_attr = $tip !== ''
        ? " title='" . $escaper->escapeHtml($tip) . "'"
        : '';

    return "
        <div class='ras-control-metric'" . $title_attr . ">
            <div class='ras-control-metric__label'>
                <div class='ras-control-metric__title-row'>
                    <i class='fa " . $escaper->escapeHtml($icon_class) . " ras-control-metric__icon' aria-hidden='true'></i>
                    <div class='ras-control-metric__title'>" . $escaper->escapeHtml($title) . "</div>
                </div>
            </div>
            <div class='ras-control-metric__slider'>
                <div class='ras-control-mini-bar' role='meter'
                    aria-valuenow='" . $escaper->escapeHtml($pct_pos) . "'
                    aria-valuemin='0' aria-valuemax='100'
                    aria-label='" . $escaper->escapeHtml($meter_label) . "'>
                    <div class='risk-flow-mini-bar risk-flow-mini-bar--control'>
                        <div class='risk-flow-mini-bar__track'>
                            <span class='risk-flow-mini-bar__marker risk-flow-mini-bar__marker--cur'
                                style='left:" . $escaper->escapeHtml($pct_pos) . "%;background-color:"
        . $escaper->escapeHtml($marker_color) . ";'
                                title='" . $escaper->escapeHtml($pct_label) . "'></span>
                        </div>
                    </div>
                    <span class='ras-control-mini-bar__pct'>" . $escaper->escapeHtml($pct_label) . "</span>
                </div>
            </div>
        </div>
    ";
}

/**
 * Risk level badge color from config/risk_colors.php (via getRiskColor).
 */
function ce_risk_assessment_level_color(string $level_label): string
{
    if ($level_label === '') {
        return '#dee2e6';
    }

    if (!function_exists('getRiskColor')) {
        require_once __DIR__ . '/risk_color_config.php';
    }

    if (function_exists('risk_level_canonical_name_from_label')) {
        return getRiskColor(risk_level_canonical_name_from_label($level_label));
    }

    return getRiskColor($level_label);
}

/**
 * @return array{icon: string, text: string, class: string}
 */
function ce_risk_assessment_format_change(int $delta, string $unit_singular, string $unit_plural, string $no_change_label): array
{
    if ($delta === 0) {
        return [
            'icon' => 'fa-minus',
            'text' => $no_change_label,
            'class' => 'ras-change--flat',
        ];
    }

    if ($delta < 0) {
        $n = abs($delta);
        $unit = $n === 1 ? $unit_singular : $unit_plural;

        return [
            'icon' => 'fa-arrow-down',
            'text' => '↓ ' . $n . ' ' . $unit,
            'class' => 'ras-change--improved',
        ];
    }

    $unit = $delta === 1 ? $unit_singular : $unit_plural;

    return [
        'icon' => 'fa-arrow-up',
        'text' => '↑ ' . $delta . ' ' . $unit,
        'class' => 'ras-change--worse',
    ];
}

function ce_risk_assessment_badge_text_color(string $hex): string
{
    $hex = ltrim($hex, '#');
    if (strlen($hex) === 3) {
        $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
    }
    if (strlen($hex) !== 6) {
        return '#111827';
    }

    $r = hexdec(substr($hex, 0, 2));
    $g = hexdec(substr($hex, 2, 2));
    $b = hexdec(substr($hex, 4, 2));
    $luminance = (0.299 * $r + 0.587 * $g + 0.114 * $b) / 255;

    return $luminance > 0.62 ? '#111827' : '#ffffff';
}

function ce_risk_assessment_soft_badge_html(string $label, string $bg_color = ''): string
{
    global $escaper;

    if ($label === '') {
        return "<span class='ras-level-badge ras-level-badge--muted'>—</span>";
    }

    $bg = $bg_color !== '' ? $bg_color : ce_risk_assessment_level_color($label);
    $text = ce_risk_assessment_badge_text_color($bg);

    return "<span class='ras-level-badge' style='background-color:" . $escaper->escapeHtml($bg)
        . ';color:' . $escaper->escapeHtml($text) . ";'>"
        . $escaper->escapeHtml($label) . '</span>';
}

/**
 * @param array{icon: string, text: string, class: string} $change
 */
function ce_risk_assessment_kpi_card_html(
    string $icon_class,
    string $title,
    string $value,
    array $change,
    bool $value_is_html = false
): string {
    global $escaper;

    $value_html = $value_is_html ? $value : $escaper->escapeHtml($value);

    return "
        <div class='ras-kpi-card'>
            <div class='ras-kpi-card__label'>
                <div class='ras-kpi-card__title-row'>
                    <i class='fa " . $escaper->escapeHtml($icon_class) . " ras-kpi-card__icon' aria-hidden='true'></i>
                    <div class='ras-kpi-card__title'>" . $escaper->escapeHtml($title) . "</div>
                </div>
            </div>
            <div class='ras-kpi-card__value'>" . $value_html . "</div>
            <div class='ras-kpi-card__change " . $escaper->escapeHtml($change['class']) . "'>
                <i class='fa " . $escaper->escapeHtml($change['icon']) . "' aria-hidden='true'></i>
                <span>" . $escaper->escapeHtml($change['text']) . "</span>
            </div>
        </div>
    ";
}

/**
 * Modern enterprise Risk Assessment Summary (inherent vs current) for Explain panel.
 *
 * @param array{show_title?: bool} $options
 */
function ce_render_risk_assessment_summary(array $scores, string $pair = 'inherent_current', array $options = []): void
{
    global $lang, $escaper;

    $pair = $pair === 'current_target' ? 'current_target' : 'inherent_current';
    $show_title = !array_key_exists('show_title', $options) || !empty($options['show_title']);
    $metrics = $pair === 'current_target'
        ? ce_risk_assessment_summary_metrics_current_target($scores)
        : ce_risk_assessment_summary_metrics($scores);
    if ($metrics === null) {
        return;
    }

    if ($pair === 'current_target') {
        $from = (array) $metrics['cur'];
        $to = (array) $metrics['tgt'];
    } else {
        $from = (array) $metrics['inh'];
        $to = (array) $metrics['cur'];
    }
    $delta_score = (int) $metrics['delta_score'];
    $delta_l = (int) $metrics['delta_l'];
    $delta_i = (int) $metrics['delta_i'];

    $no_change = $lang['RiskNoChange'] ?? 'No change';
    $title = $pair === 'current_target'
        ? ($lang['RiskAssessmentSummaryCurrentTarget'] ?? 'Risk Assessment Summary — Current → Target')
        : ($lang['RiskAssessmentSummaryInherentCurrent'] ?? 'Risk Assessment Summary — Inherent → Current');
    $before = $pair === 'current_target'
        ? ($lang['CurrentRisk'] ?? 'Current Risk')
        : ($lang['BeforeMitigation'] ?? 'Before mitigation');
    $after = $pair === 'current_target'
        ? ($lang['TargetRisk'] ?? 'Target Risk')
        : ($lang['AfterMitigation'] ?? 'After mitigation');
    $mitigation_label = $pair === 'current_target'
        ? ($lang['TargetPlanning'] ?? $lang['TargetRisk'] ?? 'Target planning')
        : ($lang['Mitigation'] ?? 'Mitigation');
    $improvement_title = $lang['ChangeSummary'] ?? 'Change Summary';
    $change_risk_score_title = $pair === 'current_target'
        ? ($lang['CurrentToTargetRisk'] ?? 'Current Risk → Target Risk')
        : ($lang['InherentToCurrentRisk'] ?? ($lang['ChangeRiskScore'] ?? 'Inherent Risk → Current Risk'));
    $controls_title = $pair === 'current_target'
        ? ($lang['TargetEffectiveness'] ?? 'Target Effectiveness')
        : ($lang['ControlApplied'] ?? 'Control Applied');
    $de_label = $lang['DesignEffectiveness'] ?? 'Design effectiveness (DE)';
    // Current summary may still show axis CE; Target summary uses Target CE only (no OCE_L/OCE_I).
    $ce_l_label = $pair === 'current_target'
        ? ($lang['TargetEffectivenessLikelihood'] ?? 'Target Effectiveness (Likelihood)')
        : ($lang['CurrentEffectivenessLikelihood'] ?? ($lang['OperationalEffectivenessL'] ?? 'Current Effectiveness (Likelihood)'));
    $ce_i_label = $pair === 'current_target'
        ? ($lang['TargetEffectivenessImpact'] ?? 'Target Effectiveness (Impact)')
        : ($lang['CurrentEffectivenessImpact'] ?? ($lang['OperationalEffectivenessI'] ?? 'Current Effectiveness (Impact)'));
    // Strip legacy OCE_* risk-level labels if a locale still ships them.
    $ce_l_label = str_replace(['(OCE_L)', 'OCE_L', 'OCE (L)'], '', $ce_l_label);
    $ce_i_label = str_replace(['(OCE_I)', 'OCE_I', 'OCE (I)'], '', $ce_i_label);
    $ce_l_label = trim(preg_replace('/\s{2,}/', ' ', $ce_l_label) ?? $ce_l_label);
    $ce_i_label = trim(preg_replace('/\s{2,}/', ' ', $ce_i_label) ?? $ce_i_label);
    $score_label = $lang['Score'] ?? 'Score';
    $likelihood_label = $lang['Likelihood'] ?? 'Likelihood';
    $impact_label = $lang['Impact'] ?? 'Impact';
    $risk_rating_label = $lang['RiskLevel'] ?? 'Risk Rating';
    $point_singular = $lang['RiskAssessmentPoint'] ?? 'point';
    $point_plural = $lang['RiskAssessmentPoints'] ?? 'points';
    $level_singular = $lang['RiskAssessmentLevel'] ?? 'level';
    $level_plural = $lang['RiskAssessmentLevels'] ?? 'levels';

    $score_change = ce_risk_assessment_format_change($delta_score, $point_singular, $point_plural, $no_change);
    $l_change = ce_risk_assessment_format_change($delta_l, $level_singular, $level_plural, $no_change);
    $i_change = ce_risk_assessment_format_change($delta_i, $level_singular, $level_plural, $no_change);
    $rating_change = ($from['level'] === $to['level'])
        ? ['icon' => 'fa-minus', 'text' => $no_change, 'class' => 'ras-change--flat']
        : ['icon' => 'fa-arrow-right', 'text' => (string) $from['level'] . ' → ' . (string) $to['level'], 'class' => 'ras-change--neutral'];

    $from_formula = 'L' . (int) $from['l'] . ' × I' . (int) $from['i'];
    $to_formula = 'L' . (int) $to['l'] . ' × I' . (int) $to['i'];
    $from_score_style = ' style="color:' . $escaper->escapeHtml((string) $from['score_color']) . ';"';
    $to_score_style = ' style="color:' . $escaper->escapeHtml((string) $to['score_color']) . ';"';

    $rating_kpi_value = ce_risk_assessment_soft_badge_html((string) $from['level'], (string) $from['level_color'])
        . " <span class='ras-kpi-arrow' aria-hidden='true'>→</span> "
        . ce_risk_assessment_soft_badge_html((string) $to['level'], (string) $to['level_color']);

    $controls = $pair === 'current_target'
        ? ce_risk_assessment_summary_controls_target($scores)
        : ce_risk_assessment_summary_controls($scores);

    $title_html = $show_title
        ? "<h6 class='ras-dashboard__title'>" . $escaper->escapeHtml($title) . '</h6>'
        : '';

    // Phase 4: Target RAS shows Target CE (risk-level) — never OCE/DE at risk summary.
    $controls_block = '';
    if ($pair === 'current_target') {
        $ce_l_val = (float) ($controls['ce_l_target'] ?? $controls['ce_l']);
        $ce_i_val = (float) ($controls['ce_i_target'] ?? $controls['ce_i']);
        $ce_tip = $lang['TargetCeAggregatedTooltip']
            ?? 'Aggregated effectiveness of planned controls for this risk dimension.';

        $tgt_leg = (array) ($scores['target'] ?? []);
        $manual_target = !empty($scores['policy']['manual_override_target'])
            || ((string) ($tgt_leg['source'] ?? '') === 'manual_override_target');
        $migrated_ce = ((string) ($scores['policy']['target_ce_source'] ?? '') === 'migrated_manual')
            || ((string) ($tgt_leg['source'] ?? '') === 'v2_target_migrated_manual_ce')
            || ((string) ($tgt_leg['source'] ?? '') === 'migrated_manual_ce');
        $baseline_ce = !empty($scores['target_baseline'])
            || ((string) ($scores['policy']['target_ce_source'] ?? '') === 'target_baseline')
            || ((string) ($tgt_leg['source'] ?? '') === 'target_baseline_ce')
            || ((string) ($tgt_leg['source'] ?? '') === 'v2_target_baseline_ce');

        $status_banner = '';
        if ($manual_target) {
            $status_banner = "<div class='alert alert-warning py-1 px-2 small mb-2 ras-target-override-banner' role='status'>"
                . $escaper->escapeHtml(
                    $lang['TargetManualOverrideExplainer']
                        ?? 'Target Likelihood/Impact is manually overridden and is NOT calculated from Target Effectiveness. The CE values below are informational only.'
                )
                . '</div>';
        } elseif ($baseline_ce) {
            $status_banner = "<div class='alert alert-info py-1 px-2 small mb-2 ras-target-baseline-banner' role='status'>"
                . $escaper->escapeHtml(
                    $lang['TargetCeBaselineExplainer']
                        ?? 'Target CE baseline from migration (multiplicative). Real planned controls add further reduction.'
                )
                . ' '
                . $escaper->escapeHtml(
                    $lang['VirtualBaselineControlAuditNote']
                        ?? 'Audit: [TGT][BASELINE] Migrated Risk Posture is virtual explain-only — not stored in DB and does not affect scoring.'
                )
                . '</div>';
        } elseif ($migrated_ce) {
            $status_banner = "<div class='alert alert-info py-1 px-2 small mb-2 ras-target-migrated-banner' role='status'>"
                . $escaper->escapeHtml(
                    $lang['TargetDerivedFromLegacyManual']
                        ?? 'Target derived from legacy manual input (migrated to Target CE).'
                )
                . '</div>';
        }

        $planned_note = $lang['TargetRiskPlannedControlsNote']
            ?? 'Based on planned controls. Current controls and Design Effectiveness are not used in Target Risk.';
        $planned_note_block = "<div class='alert alert-info py-1 px-2 small mt-2 mb-0 ras-target-planned-note' role='status'>"
            . $escaper->escapeHtml($planned_note)
            . '</div>';

        $baseline_block = '';
        if ($baseline_ce) {
            $tb = (array) ($scores['target_baseline'] ?? []);
            $audit = (array) ($scores['audit'] ?? []);
            $bl = (float) ($tb['CE_L'] ?? $audit['CE_baseline_L'] ?? 0);
            $bi = (float) ($tb['CE_I'] ?? $audit['CE_baseline_I'] ?? 0);
            $pl = (float) ($tb['CE_planned_real_L'] ?? $audit['CE_planned_real_L'] ?? 0);
            $pi = (float) ($tb['CE_planned_real_I'] ?? $audit['CE_planned_real_I'] ?? 0);
            $baseline_label = $lang['TargetCeBaselineLabel'] ?? 'CE baseline (migration)';
            $planned_real_label = $lang['TargetCePlannedRealLabel'] ?? 'CE planned (real controls)';
            $baseline_block = "
                <div class='ras-baseline-breakdown mt-2'>
                    " . ce_risk_assessment_control_slider_html(
                        'fa-layer-group',
                        $baseline_label,
                        $bl,
                        $lang['TargetCeBaselineTooltip'] ?? 'Stored target CE baseline from L/I migration.'
                    ) . "
                    " . ce_risk_assessment_control_slider_html(
                        'fa-tasks',
                        $planned_real_label,
                        $pl,
                        $lang['TargetCePlannedRealTooltip'] ?? 'Additional CE from real planned controls only.'
                    ) . "
                </div>";
            if ($pi > 0.0001 && abs($pi - $pl) > 0.0001) {
                $baseline_block .= ce_risk_assessment_control_slider_html(
                    'fa-tasks',
                    $lang['TargetEffectivenessImpact'] ?? 'Target Effectiveness (Impact)',
                    $pi,
                    $lang['TargetCePlannedRealTooltip'] ?? ''
                );
            }
        }

        $controls_block = "
                <div class='ras-top-split__controls'>
                    <h6 class='ras-section-label ras-section-label--inline'>" . $escaper->escapeHtml($controls_title) . "</h6>
                    " . $status_banner . "
                    <div class='ras-control-list'>
                        " . ce_risk_assessment_control_slider_html(
                            'fa-signal',
                            $ce_l_label,
                            $ce_l_val,
                            $ce_tip
                        ) . "
                        " . ce_risk_assessment_control_slider_html(
                            'fa-bolt',
                            $ce_i_label,
                            $ce_i_val,
                            $ce_tip
                        ) . "
                        " . $baseline_block . "
                        " . $planned_note_block . "
                    </div>
                </div>
        ";
    } else {
        $controls_block = "
                <div class='ras-top-split__controls'>
                    <h6 class='ras-section-label ras-section-label--inline'>" . $escaper->escapeHtml($controls_title) . "</h6>
                    <div class='ras-control-list'>
                        " . ce_risk_assessment_control_slider_html('fa-drafting-compass', $de_label, (float) $controls['de']) . "
                        " . ce_risk_assessment_control_slider_html('fa-signal', $ce_l_label, (float) $controls['ce_l']) . "
                        " . ce_risk_assessment_control_slider_html('fa-bolt', $ce_i_label, (float) $controls['ce_i']) . "
                    </div>
                </div>
        ";
    }

    echo "
        <section class='ras-dashboard mb-3' aria-label='" . $escaper->escapeHtml($title) . "'>
            " . $title_html . "

            <div class='ras-top-split ras-top-split--3col'>
                <div class='ras-top-split__risks'>
                    <h6 class='ras-section-label ras-section-label--inline'>" . $escaper->escapeHtml($change_risk_score_title) . "</h6>
                    <div class='ras-compare-row ras-compare-row--compact'>
                        <article class='ras-risk-card ras-risk-card--inherent ras-risk-card--compact'>
                            <header class='ras-risk-card__head'>
                                <div class='ras-risk-card__title'>" . $escaper->escapeHtml(
                                    $pair === 'current_target'
                                        ? ($lang['CurrentRisk'] ?? 'Current Risk')
                                        : ($lang['InherentRisk'] ?? 'Inherent Risk')
                                ) . "</div>
                                <div class='ras-risk-card__subtitle'>" . $escaper->escapeHtml($before) . "</div>
                            </header>
                            <div class='ras-risk-card__score'" . $from_score_style . '>' . (int) $from['score'] . "</div>
                            <div class='ras-risk-card__badge-wrap'>"
        . ce_risk_assessment_soft_badge_html((string) $from['level'], (string) $from['level_color']) . "</div>
                            <div class='ras-risk-card__formula'>" . $escaper->escapeHtml($from_formula) . "</div>
                        </article>

                        <div class='ras-compare-bridge' aria-hidden='true'>
                            <i class='fa fa-long-arrow-right ras-compare-bridge__icon'></i>
                            <span class='ras-compare-bridge__label'>" . $escaper->escapeHtml($mitigation_label) . "</span>
                        </div>

                        <article class='ras-risk-card ras-risk-card--current ras-risk-card--compact'>
                            <header class='ras-risk-card__head'>
                                <div class='ras-risk-card__title'>" . $escaper->escapeHtml(
                                    $pair === 'current_target'
                                        ? ($lang['TargetRisk'] ?? 'Target Risk')
                                        : ($lang['CurrentRisk'] ?? 'Current Risk')
                                ) . "</div>
                                <div class='ras-risk-card__subtitle'>" . $escaper->escapeHtml($after) . "</div>
                            </header>
                            <div class='ras-risk-card__score ras-risk-card__score--current'" . $to_score_style . '>' . (int) $to['score'] . "</div>
                            <div class='ras-risk-card__badge-wrap'>"
        . ce_risk_assessment_soft_badge_html((string) $to['level'], (string) $to['level_color']) . "</div>
                            <div class='ras-risk-card__formula'>" . $escaper->escapeHtml($to_formula) . "</div>
                        </article>
                    </div>
                </div>

                " . $controls_block . "

                <div class='ras-top-split__changes'>
                    <h6 class='ras-section-label ras-section-label--inline'>" . $escaper->escapeHtml($improvement_title) . "</h6>
                    <div class='ras-kpi-list'>
                        " . ce_risk_assessment_kpi_card_html(
                            'fa-signal',
                            $likelihood_label,
                            (int) $from['l'] . ' → ' . (int) $to['l'],
                            $l_change
                        ) . "
                        " . ce_risk_assessment_kpi_card_html(
                            'fa-bolt',
                            $impact_label,
                            (int) $from['i'] . ' → ' . (int) $to['i'],
                            $i_change
                        ) . "
                        " . ce_risk_assessment_kpi_card_html(
                            'fa-line-chart',
                            $score_label,
                            (int) $from['score'] . ' → ' . (int) $to['score'],
                            $score_change
                        ) . "
                        " . ce_risk_assessment_kpi_card_html(
                            'fa-shield',
                            $risk_rating_label,
                            $rating_kpi_value,
                            $rating_change,
                            true
                        ) . "
                    </div>
                </div>
            </div>
        </section>
    ";
}

/**
 * Prepare scores payload for V2 simulation UI (Scenario / Sensitivity / Optimizer).
 *
 * @param array<string, mixed> $scores
 * @return array<string, mixed>|null
 */
function ce_target_v2_simulation_prepare_payload(array $scores): ?array
{
    $current = (array) ($scores['current'] ?? []);
    $target = (array) ($scores['target'] ?? []);
    if ($current === [] || $target === []) {
        return null;
    }

    $prepared = $scores;
    if (!empty($prepared['score_explain']) && is_array($prepared['score_explain'])) {
        return $prepared;
    }

    if (!function_exists('v2_build_score_trace')) {
        require_once __DIR__ . '/ce_risk_scoring_v2.php';
    }

    $audit = (array) ($scores['audit'] ?? []);
    if (empty($prepared['ce']) || !is_array($prepared['ce'])) {
        $prepared['ce'] = [
            'current' => [
                'L' => (float) ($audit['CE_current_L'] ?? $current['CE_L'] ?? $scores['CE_L_current'] ?? 0),
                'I' => (float) ($audit['CE_current_I'] ?? $current['CE_I'] ?? $scores['CE_I_current'] ?? 0),
            ],
            'target' => [
                'L' => (float) ($scores['CE_L_target'] ?? $audit['CE_L_target'] ?? $target['CE_L'] ?? $target['CE_total_L'] ?? 0),
                'I' => (float) ($scores['CE_I_target'] ?? $audit['CE_I_target'] ?? $target['CE_I'] ?? $target['CE_total_I'] ?? 0),
            ],
        ];
    }
    if (empty($prepared['de']) || !is_array($prepared['de'])) {
        $prepared['de'] = [
            'current' => (float) ($current['DE'] ?? $audit['DE_current'] ?? 0),
            'target' => 0.0,
        ];
    }

    foreach (['inherent', 'current', 'target'] as $leg_key) {
        if (empty($prepared[$leg_key]) || !is_array($prepared[$leg_key])) {
            continue;
        }
        if (!isset($prepared[$leg_key]['continuous_L'])) {
            $prepared[$leg_key]['continuous_L'] = (float) ($prepared[$leg_key]['L'] ?? 0);
        }
        if (!isset($prepared[$leg_key]['continuous_I'])) {
            $prepared[$leg_key]['continuous_I'] = (float) ($prepared[$leg_key]['I'] ?? 0);
        }
    }

    if (($prepared['engine'] ?? '') === '') {
        $prepared['engine'] = 'v2';
    }

    $prepared['score_explain'] = v2_build_score_trace($prepared);

    if (empty($prepared['risk_id'])) {
        $prepared['risk_id'] = (int) ($prepared['display_risk_id'] ?? $scores['risk_id'] ?? 0);
    }

    return $prepared;
}

/**
 * Emit JSON payload for V2 simulation modules (not gated on pre-existing score_explain).
 *
 * @param array<string, mixed> $scores
 */
function ce_render_v2_simulation_scores_payload(array $scores): void
{
    $prepared = ce_target_v2_simulation_prepare_payload($scores);
    if ($prepared === null) {
        return;
    }

    $json = json_encode(
        $prepared,
        JSON_UNESCAPED_UNICODE
            | JSON_PRESERVE_ZERO_FRACTION
            | JSON_HEX_TAG
            | JSON_HEX_AMP
            | JSON_HEX_APOS
            | JSON_HEX_QUOT
    );
    if (is_string($json) && $json !== '') {
        echo "<script type='application/json' class='v2-risk-scores-payload'>" . $json . '</script>';
    }
}

function ce_render_risk_explain_emit_scores_payload(array $scores): void
{
    if (empty($scores['score_explain']) || !is_array($scores['score_explain'])) {
        return;
    }

    $json = json_encode(
        $scores,
        JSON_UNESCAPED_UNICODE
            | JSON_PRESERVE_ZERO_FRACTION
            | JSON_HEX_TAG
            | JSON_HEX_AMP
            | JSON_HEX_APOS
            | JSON_HEX_QUOT
    );
    if (is_string($json) && $json !== '') {
        echo "<script type='application/json' class='v2-risk-scores-payload'>" . $json . '</script>';
    }
}

/**
 * @deprecated Prefer ce_render_current_risk_explain_panel_body / ce_render_target_risk_explain_panel_body.
 */
function ce_render_risk_explain_panel_body(array $scores, array $explain, string $summary_pair = 'inherent_current'): void
{
    $summary_pair = $summary_pair === 'current_target' ? 'current_target' : 'inherent_current';
    if ($summary_pair === 'current_target') {
        ce_render_target_risk_explain_panel_body($scores, $explain);
    } else {
        ce_render_current_risk_explain_panel_body($scores, $explain);
    }
}

/**
 * Current Risk tab — Explain Risk Calculation body (Inherent → Current only).
 *
 * @param array<string, mixed> $scores
 * @param array<string, mixed> $explain
 */
function ce_render_current_risk_explain_panel_body(array $scores, array $explain = []): void
{
    ce_render_risk_explain_emit_scores_payload($scores);
    ce_render_risk_assessment_summary($scores, 'inherent_current');
}

/**
 * Target Risk tab — Explain Risk Calculation body (Current → Target only).
 *
 * @param array<string, mixed> $scores
 * @param array<string, mixed> $explain
 */
function ce_render_target_risk_explain_panel_body(array $scores, array $explain = []): void
{
    ce_render_risk_explain_emit_scores_payload($scores);
    ce_render_risk_assessment_summary($scores, 'current_target');
}

/**
 * Top-of-page Explain Risk Calculation Summary (independent from tab Explain panels).
 * Contains both Inherent→Current and Current→Target Risk Assessment Summaries.
 *
 * @param array<string, mixed> $scores get_risk_scores() result
 * @param array{collapsed?: bool, collapse_id?: string} $options
 */
function ce_render_risk_explain_summary_panel(array $scores, array $options = []): void
{
    global $lang, $escaper;

    if ($scores === []) {
        return;
    }

    if (function_exists('ce_mitigation_unified_assets_emit_once')) {
        ce_mitigation_unified_assets_emit_once();
    }

    $collapsed = array_key_exists('collapsed', $options) ? (bool) $options['collapsed'] : true;
    $collapse_id = (string) ($options['collapse_id'] ?? ('ce-risk-explain-summary-' . (int) ($scores['risk_id'] ?? 0)));
    $title = $lang['ExplainRiskCalculationSummary'] ?? 'Explain Risk Calculation Summary';
    $toggle_class = $collapsed ? 'collapsed' : '';
    $collapse_class = $collapsed ? 'collapse' : 'collapse show';
    $expanded = $collapsed ? 'false' : 'true';

    echo "
        <div class='risk-flow-explain-panel ce-explain-summary-panel'>
            <button class='btn btn-sm btn-light border w-100 text-start risk-flow-explain-toggle " . $escaper->escapeHtml($toggle_class) . "' type='button'
                data-bs-toggle='collapse' data-bs-target='#" . $escaper->escapeHtml($collapse_id) . "'
                aria-expanded='" . $escaper->escapeHtml($expanded) . "' aria-controls='" . $escaper->escapeHtml($collapse_id) . "'>
                <i class='fa fa-chevron-right risk-flow-chevron me-1'></i>
                <span class='fw-semibold'>" . $escaper->escapeHtml($title) . "</span>
            </button>
            <div class='" . $escaper->escapeHtml($collapse_class) . "' id='" . $escaper->escapeHtml($collapse_id) . "'>
                <div class='risk-flow-explain-body ce-explain-summary-body border border-top-0 rounded-bottom bg-white p-2 small'>
    ";
    ce_render_risk_assessment_summary($scores, 'inherent_current', ['show_title' => false]);
    echo "<hr class='ce-explain-summary-divider my-3' aria-hidden='true'>";
    ce_render_risk_assessment_summary($scores, 'current_target', ['show_title' => false]);
    echo "
                </div>
            </div>
        </div>
    ";
}

/**
 * Target Risk — Explain Target Risk Calculation Summary (Current → Target only).
 * Uses the same collapsible chrome as Target Gap Analysis (intel panel).
 *
 * @param array<string, mixed> $scores get_risk_scores() result
 * @param array{collapsed?: bool, collapse_id?: string, inline?: bool, audit_panel?: string} $options
 */
function ce_render_target_risk_explain_summary_panel(array $scores, array $options = []): void
{
    global $lang;

    if ($scores === []) {
        return;
    }

    if (function_exists('ce_mitigation_unified_assets_emit_once')) {
        ce_mitigation_unified_assets_emit_once();
    }

    $risk_display_id = (int) ($scores['risk_id'] ?? $scores['display_id'] ?? 0);
    if ($risk_display_id <= 0) {
        return;
    }

    $audit_panel = (string) ($options['audit_panel'] ?? '');
    $score_marker = ($audit_panel !== '' && function_exists('ce_panel_audit_marker'))
        ? ce_panel_audit_marker($audit_panel)
        : '';
    $title = $lang['ExplainTargetRiskCalculationSummary'] ?? 'Explain Target Risk Calculation Summary';

    // Match Target Gap Analysis: outline-secondary intel collapsible (collapsed by default).
    ce_render_intel_collapsible_panel(
        'target-explain-summary',
        $risk_display_id,
        $title,
        static function () use ($scores): void {
            echo "<div class='ce-target-explain-summary-body'>";
            ce_render_risk_assessment_summary($scores, 'current_target', ['show_title' => false]);
            echo '</div>';
        },
        '',
        '',
        'ce-target-explain-summary-panel',
        $score_marker
    );
}

/**
 * Current Risk tab — Explain Risk Calculation (clone; edit independently from Target).
 *
 * @param array<string, mixed> $scores
 * @param array{inline?: bool, collapsed?: bool, collapse_id?: string, audit_panel?: string} $options
 */
function ce_render_current_risk_explain_panel(array $scores, array $options = []): void
{
    global $lang, $escaper;

    if (!function_exists('ce_build_risk_calculation_explain')) {
        require_once __DIR__ . '/ce_target_policy.php';
    }

    $inline = !empty($options['inline']);
    $collapsed = array_key_exists('collapsed', $options) ? (bool) $options['collapsed'] : true;
    $collapse_id = (string) ($options['collapse_id'] ?? ('ce-current-risk-explain-' . (int) ($scores['risk_id'] ?? 0)));
    $audit_panel = (string) ($options['audit_panel'] ?? '');
    $score_marker = function_exists('ce_panel_audit_marker') ? ce_panel_audit_marker($audit_panel) : '';
    $title = $lang['ExplainCurrentRiskCalculation'] ?? ($lang['ExplainRiskCalculation'] ?? 'Explain Risk Calculation');
    $explain = (array) ($scores['explain'] ?? ce_build_risk_calculation_explain($scores));
    $toggle_class = $collapsed ? 'collapsed' : '';
    $collapse_class = $collapsed ? 'collapse' : 'collapse show';
    $expanded = $collapsed ? 'false' : 'true';

    if ($inline) {
        echo "
        <div class='risk-flow-explain-panel ce-current-risk-explain-panel ce-explain-panel h-100'" . $score_marker . ">
            <button class='btn btn-sm btn-light border w-100 text-start risk-flow-explain-toggle " . $escaper->escapeHtml($toggle_class) . "' type='button'
                data-bs-toggle='collapse' data-bs-target='#" . $escaper->escapeHtml($collapse_id) . "'
                aria-expanded='" . $escaper->escapeHtml($expanded) . "' aria-controls='" . $escaper->escapeHtml($collapse_id) . "'>
                <i class='fa fa-chevron-right risk-flow-chevron me-1'></i>
                <span class='fw-semibold'>" . $escaper->escapeHtml($title) . "</span>
            </button>
            <div class='" . $escaper->escapeHtml($collapse_class) . "' id='" . $escaper->escapeHtml($collapse_id) . "'>
                <div class='risk-flow-explain-body ce-current-risk-explain-body border border-top-0 rounded-bottom bg-white p-2 small'>
        ";
        ce_render_current_risk_explain_panel_body($scores, $explain);
        echo "
                </div>
            </div>
        </div>
        ";

        return;
    }

    echo "
        <div class='card border mt-2 ce-current-risk-explain-panel ce-explain-panel'" . $score_marker . ">
            <button class='btn btn-sm btn-light border w-100 text-start " . $escaper->escapeHtml($toggle_class) . "' type='button'
                data-bs-toggle='collapse' data-bs-target='#" . $escaper->escapeHtml($collapse_id) . "'
                aria-expanded='" . $escaper->escapeHtml($expanded) . "'>
                <i class='fa fa-chevron-right me-1'></i>
                <span class='fw-semibold'>" . $escaper->escapeHtml($title) . "</span>
            </button>
            <div class='" . $escaper->escapeHtml($collapse_class) . "' id='" . $escaper->escapeHtml($collapse_id) . "'>
                <div class='card-body py-2 px-3 small ce-current-risk-explain-body'>
    ";
    ce_render_current_risk_explain_panel_body($scores, $explain);
    echo "
                </div>
            </div>
        </div>
    ";
}

/**
 * Target Risk tab — Explain Risk Calculation (clone; edit independently from Current).
 *
 * @param array<string, mixed> $scores
 * @param array{inline?: bool, collapsed?: bool, collapse_id?: string, audit_panel?: string} $options
 */
function ce_render_target_risk_explain_panel(array $scores, array $options = []): void
{
    global $lang, $escaper;

    if (!function_exists('ce_build_risk_calculation_explain')) {
        require_once __DIR__ . '/ce_target_policy.php';
    }

    $inline = !empty($options['inline']);
    $collapsed = array_key_exists('collapsed', $options) ? (bool) $options['collapsed'] : true;
    $collapse_id = (string) ($options['collapse_id'] ?? ('ce-target-risk-explain-' . (int) ($scores['risk_id'] ?? 0)));
    $audit_panel = (string) ($options['audit_panel'] ?? '');
    $score_marker = function_exists('ce_panel_audit_marker') ? ce_panel_audit_marker($audit_panel) : '';
    $title = $lang['ExplainTargetRiskCalculation'] ?? ($lang['ExplainRiskCalculation'] ?? 'Explain Risk Calculation');
    $explain = (array) ($scores['explain'] ?? ce_build_risk_calculation_explain($scores));
    $toggle_class = $collapsed ? 'collapsed' : '';
    $collapse_class = $collapsed ? 'collapse' : 'collapse show';
    $expanded = $collapsed ? 'false' : 'true';

    if ($inline) {
        echo "
        <div class='risk-flow-explain-panel ce-target-risk-explain-panel ce-explain-panel h-100'" . $score_marker . ">
            <button class='btn btn-sm btn-light border w-100 text-start risk-flow-explain-toggle " . $escaper->escapeHtml($toggle_class) . "' type='button'
                data-bs-toggle='collapse' data-bs-target='#" . $escaper->escapeHtml($collapse_id) . "'
                aria-expanded='" . $escaper->escapeHtml($expanded) . "' aria-controls='" . $escaper->escapeHtml($collapse_id) . "'>
                <i class='fa fa-chevron-right risk-flow-chevron me-1'></i>
                <span class='fw-semibold'>" . $escaper->escapeHtml($title) . "</span>
            </button>
            <div class='" . $escaper->escapeHtml($collapse_class) . "' id='" . $escaper->escapeHtml($collapse_id) . "'>
                <div class='risk-flow-explain-body ce-target-risk-explain-body border border-top-0 rounded-bottom bg-white p-2 small'>
        ";
        ce_render_target_risk_explain_panel_body($scores, $explain);
        echo "
                </div>
            </div>
        </div>
        ";

        return;
    }

    echo "
        <div class='card border mt-2 ce-target-risk-explain-panel ce-explain-panel'" . $score_marker . ">
            <button class='btn btn-sm btn-light border w-100 text-start " . $escaper->escapeHtml($toggle_class) . "' type='button'
                data-bs-toggle='collapse' data-bs-target='#" . $escaper->escapeHtml($collapse_id) . "'
                aria-expanded='" . $escaper->escapeHtml($expanded) . "'>
                <i class='fa fa-chevron-right me-1'></i>
                <span class='fw-semibold'>" . $escaper->escapeHtml($title) . "</span>
            </button>
            <div class='" . $escaper->escapeHtml($collapse_class) . "' id='" . $escaper->escapeHtml($collapse_id) . "'>
                <div class='card-body py-2 px-3 small ce-target-risk-explain-body'>
    ";
    ce_render_target_risk_explain_panel_body($scores, $explain);
    echo "
                </div>
            </div>
        </div>
    ";
}

/**
 * @deprecated Prefer ce_render_current_risk_explain_panel / ce_render_target_risk_explain_panel.
 *
 * @param array<string, mixed> $scores get_risk_scores() result
 * @param array{inline?: bool, collapsed?: bool, collapse_id?: string, summary_pair?: string, audit_panel?: string} $options
 */
function ce_render_risk_explain_panel(array $scores, array $options = []): void
{
    $summary_pair = (string) ($options['summary_pair'] ?? 'inherent_current');
    if ($summary_pair === 'current_target') {
        ce_render_target_risk_explain_panel($scores, $options);
    } else {
        ce_render_current_risk_explain_panel($scores, $options);
    }
}

/**
 * Matrix cell color for a single likelihood or impact ordinal (1–5).
 */
function ce_summary_axis_indicator_color(int $ordinal, string $axis): string
{
    if (!function_exists('get_classic_risk_formula_cell')) {
        require_once __DIR__ . '/risk_level_method.php';
    }

    $ordinal = (int) $ordinal;
    if ($ordinal < 1) {
        return '#dee2e6';
    }

    $max = 5;
    $cell = $axis === 'impact'
        ? get_classic_risk_formula_cell($ordinal, $max)
        : get_classic_risk_formula_cell($max, $ordinal);

    return (string) ($cell['color'] ?? '#dee2e6');
}

/**
 * Colored cell for a single L or I ordinal (1–5), matching Classic Risk Formula heatmap.
 */
function ce_render_lia_level_indicator(int $ordinal, string $axis = 'likelihood', string $display = ''): string
{
    global $escaper;

    $val = (int) $ordinal;
    if ($display === '' && $val >= 1) {
        $display = (string) $val;
    }
    if ($val < 1 || $display === '') {
        return "<span class='lia-level-indicator lia-level-indicator--plain'>—</span>";
    }

    $bg = ce_summary_axis_indicator_color($val, $axis);

    return "<span class='lia-level-indicator' style='background-color:" . $escaper->escapeHtml($bg) . ";'"
        . " title='" . $escaper->escapeHtml($display) . "'"
        . " data-lia-value='" . $val . "' data-lia-axis='" . $escaper->escapeHtml($axis) . "'>"
        . $escaper->escapeHtml($display) . '</span>';
}

/**
 * L × I pair as two colored ordinal cells.
 */
function ce_render_lia_pair_indicators(int $l, int $i, string $separator = '×'): string
{
    return ce_render_lia_level_indicator($l, 'likelihood')
        . "<span class='ce-lia-pair-sep'>" . $separator . '</span>'
        . ce_render_lia_level_indicator($i, 'impact');
}

/**
 * @return string JSON map likelihood/impact → hex color for levels 1–5
 */
function ce_lia_indicator_colors_json(): string
{
    $map = ['likelihood' => [], 'impact' => []];
    for ($i = 1; $i <= 5; $i++) {
        $map['likelihood'][(string) $i] = ce_summary_axis_indicator_color($i, 'likelihood');
        $map['impact'][(string) $i] = ce_summary_axis_indicator_color($i, 'impact');
    }

    return json_encode($map, JSON_UNESCAPED_UNICODE) ?: '{}';
}

/**
 * @return string JSON map "LxI" → heatmap hex color for score cells (1–25 grid).
 */
function ce_score_cell_colors_json(): string
{
    $map = [];
    for ($l = 1; $l <= 5; $l++) {
        for ($i = 1; $i <= 5; $i++) {
            $score = $l * $i;
            $map["{$l}x{$i}"] = ce_summary_score_indicator_color($l, $i, (float) $score);
        }
    }

    return json_encode($map, JSON_UNESCAPED_UNICODE) ?: '{}';
}

/**
 * Colored heatmap cell for a risk score (1–25), using L/I for matrix color lookup.
 */
function ce_render_score_indicator(int $score, int $likelihood, int $impact, string $display = ''): string
{
    global $escaper;

    $val = (int) $score;
    if ($display === '' && $val >= 1) {
        $display = (string) $val;
    }
    if ($val < 1 || $display === '' || $likelihood < 1 || $impact < 1) {
        return "<span class='lia-level-indicator lia-level-indicator--plain ce-score-indicator'>—</span>";
    }

    $bg = ce_summary_score_indicator_color($likelihood, $impact, (float) $val);

    return "<span class='lia-level-indicator ce-score-indicator' style='background-color:" . $escaper->escapeHtml($bg) . ";'"
        . " title='" . $escaper->escapeHtml($display) . "'"
        . " data-score-value='" . $val . "' data-score-l='" . $likelihood . "' data-score-i='" . $impact . "'>"
        . $escaper->escapeHtml($display) . '</span>';
}

/**
 * Colored heatmap cell for risk level label (same matrix color as score).
 */
function ce_render_risk_level_indicator(string $level, int $likelihood, int $impact, float $score): string
{
    global $escaper;

    $level = trim($level);
    if ($level === '' || $likelihood < 1 || $impact < 1 || $score < 1) {
        return "<span class='lia-level-indicator lia-level-indicator--plain ce-level-indicator'>—</span>";
    }

    $bg = ce_summary_score_indicator_color($likelihood, $impact, $score);

    return "<span class='lia-level-indicator ce-level-indicator' style='background-color:" . $escaper->escapeHtml($bg) . ";'"
        . " title='" . $escaper->escapeHtml($level) . "'>"
        . $escaper->escapeHtml($level) . '</span>';
}

/**
 * Risk score color from L × I (1–25).
 */
function ce_summary_score_indicator_color(int $likelihood, int $impact, float $score): string
{
    if (!function_exists('get_risk_color_by_method')) {
        require_once __DIR__ . '/risk_level_method.php';
    }

    if ($score <= 0 || $likelihood < 1 || $impact < 1) {
        return '#dee2e6';
    }

    $color = get_risk_color_by_method($impact, $likelihood, $score);

    return $color !== '' ? $color : '#dee2e6';
}

function ce_target_lia_swatch_html(string $color, string $title = ''): string
{
    global $escaper;

    $color = $color !== '' ? $color : '#dee2e6';
    $title_attr = $title !== '' ? " title='" . $escaper->escapeHtml($title) . "'" : '';

    return "<span class='ce-target-lia-swatch'" . $title_attr
        . " style='background-color:" . $escaper->escapeHtml($color) . ";'></span>";
}

function ce_target_lia_item_html(
    string $row_class,
    string $swatches_html,
    string $label,
    string $value,
    bool $value_is_html = false
): string {
    global $escaper;

    $value_html = $value_is_html ? $value : $escaper->escapeHtml($value);
    $swatch_col = $swatches_html !== ''
        ? "<span class='ce-target-lia-swatch-col'>" . $swatches_html . '</span>'
        : "<span class='ce-target-lia-swatch-col ce-target-lia-swatch-col--empty' aria-hidden='true'></span>";

    return "
        <div class='ce-target-lia-item " . $escaper->escapeHtml($row_class) . "'>
            " . $swatch_col . "
            <span class='ce-target-lia-body'>
                <span class='ce-target-lia-label text-muted'>" . $escaper->escapeHtml($label) . ":</span>
                <span class='ce-target-lia-value'>" . $value_html . "</span>
            </span>
        </div>
    ";
}

/**
 * L/I/Score summary column with vertically aligned color swatches.
 *
 * @param array<string, mixed> $summary
 */
function ce_render_summary_lia_column_html(array $summary, string $comparison_html = ''): string
{
    global $lang;

    $likelihood = (int) ($summary['likelihood'] ?? 0);
    $impact = (int) ($summary['impact'] ?? 0);
    $score = (int) round((float) ($summary['residual_score'] ?? 0));
    $risk_level = (string) ($summary['risk_level'] ?? '');
    $l_disp = (string) ($summary['l_display'] ?? ($likelihood > 0 ? (string) $likelihood : '—'));
    $i_disp = (string) ($summary['i_display'] ?? ($impact > 0 ? (string) $impact : '—'));
    $color_l = (string) ($summary['color_l'] ?? ce_summary_axis_indicator_color($likelihood, 'likelihood'));
    $color_i = (string) ($summary['color_i'] ?? ce_summary_axis_indicator_color($impact, 'impact'));
    $color_score = (string) ($summary['color_score'] ?? ce_summary_score_indicator_color($likelihood, $impact, (float) $score));
    $color_level = (string) ($summary['color_level'] ?? $color_score);

    $rows = ce_target_lia_item_html(
        'mitigation-ce-val-l',
        '',
        $lang['Likelihood'] ?? 'Likelihood',
        ce_render_lia_level_indicator($likelihood, 'likelihood', $l_disp),
        true
    );
    $rows .= ce_target_lia_item_html(
        'mitigation-ce-val-i',
        '',
        $lang['Impact'] ?? 'Impact',
        ce_render_lia_level_indicator($impact, 'impact', $i_disp),
        true
    );
    $rows .= ce_target_lia_item_html(
        'mitigation-ce-val-score',
        '',
        $lang['RiskScore'] ?? 'Risk Score',
        ce_render_score_indicator($score, $likelihood, $impact, (string) $score),
        true
    );
    $rows .= ce_target_lia_item_html(
        'mitigation-ce-val-level',
        '',
        $lang['RiskLevel'] ?? 'Risk Level',
        $risk_level !== ''
            ? ce_render_risk_level_indicator($risk_level, $likelihood, $impact, (float) $score)
            : '—',
        $risk_level !== ''
    );

    return "
        <div class='ce-target-lia-stack'>
            " . $comparison_html . "
            " . $rows . "
        </div>
    ";
}

/**
 * @param array<string, mixed> $summary
 */
function ce_render_target_summary_lia_column_html(array $summary, int $risk_display_id): string
{
    $comparison_html = $risk_display_id > 0 ? ce_current_target_comparison_html($risk_display_id) : '';

    return ce_render_summary_lia_column_html($summary, $comparison_html);
}

/**
 * @param array<string, mixed> $summary
 */
function ce_render_current_summary_lia_column_html(array $summary, int $risk_display_id): string
{
    $comparison_html = $risk_display_id > 0 ? ce_inherent_current_comparison_html($risk_display_id) : '';

    return ce_render_summary_lia_column_html($summary, $comparison_html);
}

/**
 * Inherent → Current risk comparison (Mitigation L/I/Score column).
 */
function ce_inherent_current_comparison_html(int $risk_display_id): string
{
    global $lang, $escaper;

    if ($risk_display_id <= 0 || !function_exists('get_risk_scores')) {
        return '';
    }

    $scores = get_risk_scores($risk_display_id);
    if ($scores === false) {
        return '';
    }

    if (!function_exists('riskLevel')) {
        require_once __DIR__ . '/risk_calculation.php';
    }

    $inh_leg = $scores['inherent'] ?? [];
    $cur_leg = $scores['current'] ?? [];
    $inh_l = (int) ($inh_leg['L'] ?? 0);
    $inh_i = (int) ($inh_leg['I'] ?? 0);
    $cur_l = (int) ($cur_leg['L'] ?? 0);
    $cur_i = (int) ($cur_leg['I'] ?? 0);
    $inh = (int) round((float) ($inh_leg['score_display'] ?? $inh_leg['score'] ?? 0));
    $cur = (int) round((float) ($cur_leg['score_display'] ?? $cur_leg['score'] ?? 0));
    $inh_level = (string) ce_risk_leg_level_display($inh_l, $inh_i, (float) $inh)['level'];
    $cur_level = (string) ce_risk_leg_level_display($cur_l, $cur_i, (float) $cur)['level'];
    $label = $lang['InherentToCurrentRisk'] ?? 'Inherent Risk → Current Risk';

    return "
        <div class='ce-target-lia-item ce-inherent-current-comparison mitigation-ce-val-comparison border-bottom pb-2 mb-2'>
            <span class='ce-target-lia-swatch-col ce-target-lia-swatch-col--empty' aria-hidden='true'></span>
            <span class='ce-target-lia-body small'>
                <span class='ce-target-lia-label text-muted'>" . $escaper->escapeHtml($label) . ":</span>
                <span class='ce-target-lia-value d-inline-flex align-items-center flex-wrap gap-1'>
                    " . ce_render_score_indicator($inh, $inh_l, $inh_i) . "
                    <span class='text-muted'>(" . $escaper->escapeHtml($inh_level) . ")</span>
                    <span aria-hidden='true'>→</span>
                    " . ce_render_score_indicator($cur, $cur_l, $cur_i) . "
                    <span class='text-muted'>(" . $escaper->escapeHtml($cur_level) . ")</span>
                </span>
            </span>
        </div>
    ";
}

/**
 * Current → Target risk comparison (embedded in Target L/I/Score column).
 */
function ce_current_target_comparison_html(int $risk_display_id): string
{
    global $lang, $escaper;

    if ($risk_display_id <= 0 || !function_exists('get_risk_scores')) {
        return '';
    }

    $scores = get_risk_scores($risk_display_id);
    if ($scores === false) {
        return '';
    }

    if (!function_exists('riskLevel')) {
        require_once __DIR__ . '/risk_calculation.php';
    }

    $cur_leg = $scores['current'] ?? [];
    $tgt_leg = $scores['target'] ?? [];
    $cur_l = (int) ($cur_leg['L'] ?? 0);
    $cur_i = (int) ($cur_leg['I'] ?? 0);
    $tgt_l = (int) ($tgt_leg['L'] ?? 0);
    $tgt_i = (int) ($tgt_leg['I'] ?? 0);
    $cur = (int) round((float) ($cur_leg['score_display'] ?? $cur_leg['score'] ?? 0));
    $tgt = (int) round((float) ($tgt_leg['score_display'] ?? $tgt_leg['score'] ?? 0));
    $cur_level = (string) ce_risk_leg_level_display($cur_l, $cur_i, (float) $cur)['level'];
    $tgt_level = (string) ce_risk_leg_level_display($tgt_l, $tgt_i, (float) $tgt)['level'];
    $label = $lang['CurrentToTargetRisk'] ?? 'Current Risk → Target Risk';

    return "
        <div class='ce-target-lia-item ce-current-target-comparison mitigation-ce-val-comparison border-bottom pb-2 mb-2'>
            <span class='ce-target-lia-swatch-col ce-target-lia-swatch-col--empty' aria-hidden='true'></span>
            <span class='ce-target-lia-body small'>
                <span class='ce-target-lia-label text-muted'>" . $escaper->escapeHtml($label) . ":</span>
                <span class='ce-target-lia-value d-inline-flex align-items-center flex-wrap gap-1'>
                    " . ce_render_score_indicator($cur, $cur_l, $cur_i) . "
                    <span class='text-muted'>(" . $escaper->escapeHtml($cur_level) . ")</span>
                    <span aria-hidden='true'>→</span>
                    " . ce_render_score_indicator($tgt, $tgt_l, $tgt_i) . "
                    <span class='text-muted'>(" . $escaper->escapeHtml($tgt_level) . ")</span>
                </span>
            </span>
        </div>
    ";
}

/**
 * @deprecated Use ce_current_target_comparison_html() embedded in summary column.
 */
function ce_render_current_target_comparison(int $risk_display_id): void
{
    echo ce_current_target_comparison_html($risk_display_id);
}

function ce_mitigation_unified_panel_begin(array $ctx): void
{
    global $escaper;

    ce_mitigation_unified_assets_emit_once();

    $status = (string) ($ctx['status'] ?? 'current');
    $tab_context = (string) ($ctx['tab_context'] ?? 'mitigation');
    $controls_readonly = !empty($ctx['controls_readonly']);
    $controls_approval_locked = !empty($ctx['controls_approval_locked']);
    $user_can_edit = !empty($ctx['user_can_edit']);
    $lifecycle_phase = (string) ($ctx['lifecycle_phase'] ?? ($status === 'planned' ? 'planned' : 'current'));
    $guard_hash_attr = '';
    if (function_exists('ce_state_reconcile_panel_guard_hash_attr')) {
        require_once realpath(__DIR__ . '/ce_state_reconcile.php');
        $guard_hash_attr = ce_state_reconcile_panel_guard_hash_attr($ctx);
    }
    $audit_tab = function_exists('ce_panel_audit_tab_from_context')
        ? ce_panel_audit_tab_from_context((string) ($ctx['tab_context'] ?? 'mitigation'), (string) ($ctx['status'] ?? 'current'))
        : 'mitigation_risk';
    $controls_marker = function_exists('ce_panel_audit_marker')
        ? ce_panel_audit_marker(ce_panel_audit_panel_key($audit_tab, 'controls'))
        : '';
    $can_edit_ce = !empty($ctx['can_edit_ce']);
    $target_ce_proposal_workflow = false;
    if ($status === 'planned' && $tab_context === 'target_risk') {
        if (!function_exists('ce_target_ce_proposal_enabled')) {
            require_once realpath(__DIR__ . '/ce_target_ce_proposal.php');
        }
        $target_ce_proposal_workflow = ce_target_ce_proposal_enabled();
    }
    echo "<div id='" . $escaper->escapeHtml((string) $ctx['panel_id']) . "' class='mitigation-ce-unified-panel"
        . ($controls_readonly ? ' mitigation-ce-readonly-panel' : '')
        . ($can_edit_ce ? '' : ' mitigation-ce-guard-readonly')
        . "' data-risk-id='" . (int) $ctx['risk_display_id']
        . "' data-mode='" . $escaper->escapeHtml((string) $ctx['mode'])
        . "' data-ce-status='" . $escaper->escapeHtml($status)
        . "' data-tab-context='" . $escaper->escapeHtml($tab_context)
        . "' data-lifecycle-phase='" . $escaper->escapeHtml($lifecycle_phase)
        . "' data-controls-readonly='" . ($controls_readonly ? '1' : '0')
        . "' data-controls-approval-locked='" . ($controls_approval_locked ? '1' : '0')
        . "' data-user-can-edit='" . ($user_can_edit ? '1' : '0')
        . "' data-can-edit='" . (!empty($ctx['can_edit']) ? '1' : '0')
        . "' data-can-edit-ce='" . ($can_edit_ce ? '1' : '0') . "'"
        . " data-target-ce-proposal-workflow='" . ($target_ce_proposal_workflow ? '1' : '0') . "'"
        . $guard_hash_attr . $controls_marker . '>';
}

function ce_mitigation_unified_assets_emit_once(): void
{
    static $loaded = false;
    if ($loaded) {
        return;
    }
    $loaded = true;
    echo ce_mitigation_unified_styles();
    // Target Risk stacked-panel mt-2 rhythm (also used by proposals / DI / compliance).
    if (function_exists('ce_render_target_control_plan_styles_once')) {
        ce_render_target_control_plan_styles_once();
    }
    if (!function_exists('ce_target_ce_proposal_enabled')) {
        require_once realpath(__DIR__ . '/ce_target_ce_proposal.php');
    }
    if (ce_target_ce_proposal_enabled()) {
        if (!function_exists('ce_render_target_ce_proposal_modal_once')) {
            require_once realpath(__DIR__ . '/ce_target_ce_proposal_ui.php');
        }
        ce_render_target_ce_proposal_modal_once(0);
        echo "<script>window.CE_TARGET_CE_PROPOSAL_ENABLED = true;</script>\n";
        echo "<script>window.CE_TARGET_CE_PROPOSAL_CAN_APPROVE = "
            . (ce_target_ce_proposal_can_approve() ? 'true' : 'false') . ";</script>\n";
        echo "<script>(function(){function m(){var el=document.getElementById('ceTargetCeProposalModal');if(el&&el.parentNode!==document.body){document.body.appendChild(el);}}if(document.readyState==='loading'){document.addEventListener('DOMContentLoaded',m);}else{m();}})();</script>\n";
    }
}

/**
 * @param array<string, mixed> $ctx
 */
/**
 * Drift warning + import CE actions shown above the unified table (current, view).
 */
function ce_mitigation_unified_panel_view_extras(int $risk_display_id, int $internal_id, array $rows, string $mode): void
{
    global $lang, $escaper;

    if ($mode !== 'view' || $rows === []) {
        return;
    }

    if (file_exists(realpath(__DIR__ . '/ce_drift.php'))) {
        require_once realpath(__DIR__ . '/ce_drift.php');
        display_ce_drift_warning_panel($internal_id);
    }

}

function ce_mitigation_unified_panel_render_controls_table(array $ctx): void
{
    global $lang, $escaper;

    $mitigation_controls = $ctx['mitigation_controls'];
    $can_edit_ce = !empty($ctx['can_edit_ce']);
    $user_can_edit = !empty($ctx['user_can_edit']);
    $controls_readonly = !empty($ctx['controls_readonly']);
    $controls_approval_locked = !empty($ctx['controls_approval_locked']);
    $tab_context = (string) ($ctx['tab_context'] ?? 'mitigation');
    $rows = (array) ($ctx['rows'] ?? []);
    $internal_id = (int) $ctx['internal_id'];
    $risk_display_id = (int) ($ctx['risk_display_id'] ?? 0);
    $mode = (string) ($ctx['mode'] ?? 'view');
    $panel_status = (string) ($ctx['status'] ?? 'current');
    $uses_de = ce_risk_mode_uses_de();
    // Phase 3: DE is control-detail metadata only on Target Risk — hide at risk-level table.
    $show_de_column = $uses_de && $panel_status !== 'planned';
    $panel_dom_id = (string) ($ctx['panel_id'] ?? '');
    $colspan = $show_de_column
        ? ce_mitigation_table_colspan()
        : (ce_risk_mode_uses_de() ? max(8, ce_mitigation_table_colspan() - 1) : ce_mitigation_table_colspan());
    if ($panel_status === 'current' && $mode === 'view') {
        if (!function_exists('ce_mitigation_table_colspan_total')) {
            require_once realpath(__DIR__ . '/../modules/ce_optimizer/ce_optimizer_ui.php');
        }
        $colspan = ce_mitigation_table_colspan_total();
    }

    if ($controls_readonly) {
        $table_title = $lang['CurrentControlsUnifiedTitle'] ?? 'Current controls (read-only)';
    } elseif ($panel_status === 'planned') {
        $table_title = $lang['TargetControlsUnifiedTitle'] ?? 'Target controls & planned effectiveness';
    } else {
        $table_title = $lang['MitigationControlsUnifiedTitle'] ?? 'Mitigation controls & current effectiveness';
    }
    $editor_collapse_id = 'risk-flow-editor-' . $panel_dom_id;
    $editor_toggle = $panel_status === 'planned'
        ? ($lang['RiskFlowEditorTogglePlanned'] ?? 'Edit planned control effectiveness')
        : ($lang['RiskFlowEditorToggle'] ?? 'Edit current control effectiveness');

    if ($panel_status === 'current' || $panel_status === 'planned') {
        echo "
        <div class='risk-flow-editor-wrap mt-2' id='ce-editor-anchor-" . $escaper->escapeHtml($panel_dom_id) . "'>
            <button class='btn btn-sm btn-outline-secondary w-100 text-start risk-flow-editor-toggle'
                type='button' data-bs-toggle='collapse' data-bs-target='#" . $escaper->escapeHtml($editor_collapse_id) . "'
                aria-expanded='true' aria-controls='" . $escaper->escapeHtml($editor_collapse_id) . "'>
                <i class='fa fa-chevron-right risk-flow-chevron me-1'></i>
                <span class='fw-semibold'>" . $escaper->escapeHtml($editor_toggle) . "</span>
            </button>
            <div class='collapse show' id='" . $escaper->escapeHtml($editor_collapse_id) . "'>
                <div class='risk-flow-panel-body border border-top-0 rounded-bottom bg-white p-2 small'>
        ";
    }

    echo "
        <div class='visually-hidden'>" . $escaper->escapeHtml($table_title) . "</div>
    ";

    if ($controls_readonly) {
        $readonly_tip = !empty($ctx['planned_fallback_current'])
            ? ($lang['NoPlannedEffectiveness']
                ?? 'No planned effectiveness — showing Current Risk controls as read-only. Edit planned values after creating planned effectiveness, or add target controls.')
            : ($lang['CurrentControlsMitigationTabOnly']
                ?? 'Current controls can only be edited in the Mitigation tab');
        echo "
        <div class='alert alert-light border small py-2 mb-2 mitigation-ce-readonly-notice'>
            <i class='fa fa-lock text-muted me-1' aria-hidden='true'></i>
            <span>" . $escaper->escapeHtml($readonly_tip) . "</span>
        </div>
        ";
    } elseif ($controls_approval_locked) {
        $lock_tip = $lang['CurrentControlsLockedAfterApproval']
            ?? 'Current controls and effectiveness are locked after review-cycle approval.';
        echo "
        <div class='alert alert-warning border small py-2 mb-2 mitigation-ce-approval-lock-notice'>
            <i class='fa fa-lock text-warning me-1' aria-hidden='true'></i>
            <span>" . $escaper->escapeHtml($lock_tip) . "</span>
        </div>
        ";
    }

    if ($panel_status === 'current' && $mode === 'edit' && $tab_context !== 'target_risk' && $user_can_edit && function_exists('display_mitigation_controls_edit')) {
        $add_marker = function_exists('ce_panel_audit_marker')
            ? ce_panel_audit_marker(ce_panel_audit_panel_key('mitigation_risk', 'add_control'))
            : '';
        $guard_disabled = !$user_can_edit || $controls_approval_locked || $controls_readonly;
        echo "<div class='mb-2 mitigation-ce-link-controls"
            . ($guard_disabled ? ' mitigation-ce-guard-disabled' : '')
            . "'" . $add_marker
            . " data-guard-disabled='" . ($guard_disabled ? '1' : '0') . "'>";
        display_mitigation_controls_edit($mitigation_controls, 'mitigation-meta');
        echo '</div>';
    }

    if ($panel_status === 'planned' && $mode === 'edit' && $tab_context === 'target_risk' && $user_can_edit && !$controls_readonly && function_exists('display_target_controls_edit')) {
        if (!function_exists('ce_target_unified_planning_picker_active')) {
            require_once realpath(__DIR__ . '/ce_target_planning_controls.php');
        }
        if (!ce_target_unified_planning_picker_active()) {
            $target_controls_csv = $mitigation_controls;
            if (function_exists('ce_target_picker_planned_controls_csv')) {
                if (!function_exists('ce_target_build_planning_rows')) {
                    require_once realpath(__DIR__ . '/ce_target_planning_controls.php');
                }
                $target_controls_csv = ce_target_picker_planned_controls_csv($internal_id, $mitigation_controls);
            } elseif (function_exists('ce_ui_planned_controls_csv')) {
                if (!function_exists('ce_ui_resolve_planned_control_ids')) {
                    require_once realpath(__DIR__ . '/ce_risk_scoring_ui.php');
                }
                $target_controls_csv = ce_ui_planned_controls_csv($internal_id, $mitigation_controls);
            }
            if (!function_exists('ce_control_lifecycle_current_control_ids')) {
                require_once realpath(__DIR__ . '/ce_control_lifecycle.php');
            }
            $exclude_current = ce_control_lifecycle_current_control_ids($internal_id, $mitigation_id);
            echo "<div class='mb-2 mitigation-ce-link-controls'>";
            display_target_controls_edit($target_controls_csv, 'mitigation-meta', $exclude_current);
            echo "</div>";
        }
    }

    if ($panel_status === 'current' && $tab_context !== 'target_risk') {
        ce_mitigation_unified_panel_view_extras($risk_display_id, $internal_id, $rows, $mode);
    }

    $show_maturity_import = ($panel_status === 'current' && $tab_context !== 'target_risk' && $mode === 'view' && $rows !== []);
    $sync_label = $lang['ImportCEFromMaturity'] ?? 'Import CE from Control Maturity';

    echo "
        <div class='row g-2 align-items-center mb-2 mitigation-ce-toolbar-row'>
            <div class='col mitigation-ce-toolbar-left'>
                <div class='d-flex flex-wrap gap-2 align-items-center mitigation-ce-toolbar'>
                    <input type='search' class='form-control form-control-sm mitigation-ce-filter'
                        placeholder='" . $escaper->escapeHtml($lang['MitigationCeFilterPlaceholder'] ?? 'Filter controls…') . "' />
                    <span class='text-muted small'>" . $escaper->escapeHtml($lang['MitigationCeSortHint'] ?? 'Click column headers to sort') . "</span>
                    <label class='form-check form-check-inline mb-0 small mitigation-ce-toggle-eff"
                        . ($panel_status === 'planned' ? " d-none" : "") . "'>
                        <input type='checkbox' class='form-check-input mitigation-ce-show-eff' />
                        " . $escaper->escapeHtml($lang['MitigationCeShowEffectiveColumns'] ?? 'Show effective (DE×CE)') . "
                    </label>
                    <span class='text-muted small mitigation-ce-scale-help' title='" . $escaper->escapeHtml(ce_scale_guidance_text()) . "'>
                        <i class='fa fa-info-circle'></i> " . $escaper->escapeHtml($lang['CEScaleGuidanceShort'] ?? 'CE scale') . "
                    </span>
                </div>
            </div>
    ";

    if ($show_maturity_import) {
        echo "
            <div class='col-12 col-md-auto mitigation-ce-toolbar-right text-md-end'>
                <button type='button' class='btn btn-sm btn-outline-primary sync-ce-from-maturity-btn'
                    data-risk-id='" . $escaper->escapeHtml((string) $risk_display_id) . "'>
                    " . $escaper->escapeHtml($sync_label) . "
                </button>
            </div>
        ";
        if (function_exists('display_ce_sync_from_maturity_script')) {
            display_ce_sync_from_maturity_script();
        }
    }

    echo "
        </div>
    ";

    if ($show_de_column && ce_de_ce_relationship_enabled()) {
        echo "
        <div class='alert alert-light border small py-2 mb-2'>
            " . $escaper->escapeHtml($lang['CEDeOceLegendBodyPhase2C']
            ?? ($lang['CEDeOceLegendBody']
            ?? 'Design Effectiveness is informational. Risk scores use Operating Control Effectiveness (OCE) only.')) . "
        </div>
        ";
    } elseif ($panel_status === 'planned') {
        if (!empty($ctx['planned_fallback_current'])) {
            echo "
        <div class='alert alert-info border small py-2 mb-2'>
            " . $escaper->escapeHtml($lang['NoPlannedEffectiveness']
                ?? 'No planned effectiveness — showing Current Risk controls as read-only.') . "
        </div>
        ";
        } else {
            echo "
        <div class='alert alert-light border small py-2 mb-2'>
            " . $escaper->escapeHtml($lang['TargetRiskPlannedControlsNote']
            ?? 'Based on planned controls. Current controls and Design Effectiveness are not used in Target Risk.') . "
        </div>
        ";
        }
    }

    echo "<div class='table-responsive'><table class='table table-bordered table-sm mitigation-ce-unified-table' data-show-de='"
        . ($show_de_column ? '1' : '0') . "'>";
    echo "<thead><tr>";
    echo "<th style='width:28px'></th>";
    echo "<th data-sort='name' class='mitigation-ce-col-control'>" . $escaper->escapeHtml($lang['Control'] ?? 'Control') . "</th>";
    echo "<th data-sort='owner'>" . $escaper->escapeHtml($lang['ControlOwner'] ?? 'Control Owner') . "</th>";
    if ($show_de_column) {
        $de_label = $lang['DesignEffectiveness'] ?? 'Design Effectiveness (DE)';
        $de_tip = $lang['DesignEffectivenessHelp'] ?? 'Design quality of the control (0–100%).';
        echo "<th class='text-center mitigation-ce-col-de' data-sort='de' title='" . $escaper->escapeHtml($de_tip) . "'>" . $escaper->escapeHtml($de_label) . "</th>";
    }
    $oce_help = $lang['CEOperatingOCEHelp']
        ?? 'Operational Effectiveness (OCE) — enter as % 0–100';
    $ce_computed_help = $panel_status === 'planned'
        ? ($lang['TargetCePlannedOceHelp'] ?? 'Planned Operating Control Effectiveness used for Target Risk (no DE).')
        : ($lang['CEComputedHelp']
            ?? 'Control Effectiveness used in Current Risk scoring comes from Operating CE (OCE).');
    echo "<th class='text-center' data-sort='ce_l' title='" . $escaper->escapeHtml($oce_help) . "'>" . $escaper->escapeHtml($lang['CEOperatingOCEL'] ?? ($lang['OperationalEffectivenessL'] ?? 'OCE (L)')) . "</th>";
    echo "<th class='text-center' data-sort='ce_i' title='" . $escaper->escapeHtml($oce_help) . "'>" . $escaper->escapeHtml($lang['CEOperatingOCEI'] ?? ($lang['OperationalEffectivenessI'] ?? 'OCE (I)')) . "</th>";
    echo "<th class='text-center mitigation-ce-col-eff' data-sort='eff_l' title='" . $escaper->escapeHtml($ce_computed_help) . "'>" . $escaper->escapeHtml($lang['CEComputedCEL'] ?? 'CE (L)') . "</th>";
    echo "<th class='text-center mitigation-ce-col-eff' data-sort='eff_i' title='" . $escaper->escapeHtml($ce_computed_help) . "'>" . $escaper->escapeHtml($lang['CEComputedCEI'] ?? 'CE (I)') . "</th>";
    if ($panel_status === 'current' && $mode === 'view') {
        if (!function_exists('ce_optimizer_render_table_headers')) {
            require_once realpath(__DIR__ . '/../modules/ce_optimizer/ce_optimizer_ui.php');
        }
        ce_optimizer_set_table_columns(true);
        ce_optimizer_render_table_headers();
    }
    echo "<th data-sort='status'>" . $escaper->escapeHtml($lang['Status'] ?? 'Status') . "</th>";
    echo "</tr></thead><tbody>";

    if ($rows === []) {
        echo "<tr><td colspan='" . (int) $colspan . "' class='text-muted text-center'>" . $escaper->escapeHtml($lang['NoMitigationControlsForCE'] ?? 'No mitigation controls linked.') . "</td></tr>";
    }

    if (!function_exists('ce_optimizer_set_table_columns')) {
        require_once realpath(__DIR__ . '/../modules/ce_optimizer/ce_optimizer_ui.php');
    }
    ce_optimizer_set_table_columns($panel_status === 'current' && $mode === 'view');

    foreach ($rows as $row) {
        ce_mitigation_render_table_row($row, $can_edit_ce, $internal_id, $controls_readonly, $panel_status);
    }

    echo "</tbody></table></div>";

    if ($internal_id > 0 && $panel_status === 'current') {
        if (function_exists('ce_hydration_should_defer_intelligence')
            && ce_hydration_should_defer_intelligence($mode)) {
            if (!function_exists('ce_hydration_emit_section_placeholder')) {
                require_once realpath(__DIR__ . '/ce_hydration.php');
            }
            ce_hydration_emit_section_placeholder('intelligence', $risk_display_id, $tab_context, $mode, [
                'status' => $panel_status,
                'action' => 'controls-audit',
            ]);
        } else {
            echo "<div class='ce-intelligence-panels ce-intelligence-panels--nested'>";
            if (!function_exists('ce_governance_render_risk_audit_panel')) {
                require_once realpath(__DIR__ . '/ce_governance.php');
            }
            ce_governance_render_risk_audit_panel($internal_id, $risk_display_id, 'current');
            echo '</div>';
        }
    }

    if ($panel_status === 'current' || $panel_status === 'planned') {
        echo '
                </div>
            </div>
        </div>';
    }
}

function ce_mitigation_unified_panel_end(): void
{
    echo "</div>";
    // Scripts + #ceChangeModal load once from viewhtml.php (display_mitigation_ce_unified_script).
    // Do not emit here — hydration HTML is injected via replaceWith() and nested modals break pointer-events.
}

/**
 * Mitigation tab: unified controls table (summary cards render at tab top via display_mitigation_ce_summary_top).
 *
 * @param callable|null $between_summary_and_table Optional HTML before the controls table (e.g. solution + L/I row).
 */
function display_mitigation_unified_controls_panel(
    int $risk_display_id,
    $mitigation_controls,
    int $mitigation_id,
    string $mode = 'view',
    ?callable $between_summary_and_table = null,
    string $status = 'current',
    string $tab_context = 'mitigation'
): void {
    $ctx = ce_mitigation_unified_panel_context($risk_display_id, $mitigation_controls, $mitigation_id, $mode, $status, $tab_context);
    if ($ctx === null) {
        return;
    }

    ce_mitigation_unified_panel_begin($ctx);
    if ($between_summary_and_table !== null) {
        $between_summary_and_table();
    }
    ce_mitigation_unified_panel_render_controls_table($ctx);
    ce_mitigation_unified_panel_end();
}

/**
 * @param array<string, mixed> $summary
 */
function ce_mitigation_render_summary_panel(array $summary, string $phase = 'current', int $risk_display_id = 0): void
{
    global $lang, $escaper;

    $phase = ($phase === 'planned') ? 'planned' : 'current';
    $mit_pct = number_format((float) $summary['total_mitigation_percent'] * 100.0, 1);
    $mit_l_pct = number_format((float) ($summary['total_mitigation_l'] ?? 0) * 100.0, 1);
    $mit_i_pct = number_format((float) ($summary['total_mitigation_i'] ?? 0) * 100.0, 1);
    $derived_scalar = ce_mitigation_derived_scalar_ce(
        (float) ($summary['total_mitigation_l'] ?? 0),
        (float) ($summary['total_mitigation_i'] ?? 0)
    );
    $derived_scalar_pct = number_format($derived_scalar * 100.0, 1);
    $residual = (string) (int) round((float) $summary['residual_score']);
    $inherent = (string) (int) round((float) $summary['inherent_score']);
    $likelihood = (int) ($summary['likelihood'] ?? 0);
    $impact = (int) ($summary['impact'] ?? 0);
    $risk_level = (string) ($summary['risk_level'] ?? '');
    $l_disp = $likelihood > 0 && function_exists('ce_layered_format_ordinal_display')
        ? ce_layered_format_ordinal_display($likelihood, 'likelihood')
        : ($likelihood > 0 ? (string) $likelihood : '—');
    $i_disp = $impact > 0 && function_exists('ce_layered_format_ordinal_display')
        ? ce_layered_format_ordinal_display($impact, 'impact')
        : ($impact > 0 ? (string) $impact : '—');
    $avg_de = number_format((float) ($summary['avg_de'] ?? 0) * 100.0, 1);
    $avg_ce_l = (float) ($summary['avg_ce_l'] ?? 0);
    $avg_ce_i = (float) ($summary['avg_ce_i'] ?? 0);
    $avg_ce = number_format((($avg_ce_l + $avg_ce_i) / 2.0) * 100.0, 1);
    $count = (int) $summary['control_count'];
    $total_label = $phase === 'planned'
        ? ($lang['TargetCeTotalMitigation'] ?? 'Total target CE')
        : ($lang['MitigationCeTotalMitigation'] ?? 'Total mitigation');
    $risk_label = $phase === 'planned'
        ? ($lang['TargetRisk'] ?? 'Target Risk')
        : ($lang['CurrentRisk'] ?? 'Current Risk');
    $controls_label = $phase === 'planned'
        ? ($lang['TargetControls'] ?? 'Target controls')
        : ($lang['MitigationCeControlCount'] ?? 'Controls');
    $formula_note = $phase === 'planned'
        ? ($lang['TargetCeFormulaNote'] ?? 'Target CE = planned control effectiveness aggregated per axis; score = L×I (1–25).')
        : ($lang['MitigationCeFormulaNote'] ?? 'Total mitigation = 1 − Π(1 − CE); CE = 1 − (1 − DE)×(1 − OCE) per control.');

    $lia_title = $phase === 'planned'
        ? ($lang['TargetRiskLia'] ?? 'Target L / I / Score')
        : ($lang['CurrentRiskLia'] ?? 'Current L / I / Score');
    $lia_col_class = $phase === 'planned' ? 'target-ce-summary-lia-col' : 'current-ce-summary-lia-col';
    $lia_col_html = $phase === 'planned'
        ? ce_render_target_summary_lia_column_html($summary, $risk_display_id)
        : ce_render_current_summary_lia_column_html($summary, $risk_display_id);

    echo "
        <div class='row g-2 mb-3 mitigation-ce-summary-panel' data-ce-phase='" . $escaper->escapeHtml($phase) . "'>
            <div class='col-lg-2 col-md-4 col-6'><div class='card border-0 bg-light h-100'><div class='card-body py-2 px-3'>
                <div class='text-muted small'>" . $escaper->escapeHtml($lang['AggregatedCEL'] ?? 'Aggregated CE (L)') . "</div>
                <div class='fs-5 fw-semibold mitigation-ce-val-total-mit-l'>" . $escaper->escapeHtml($mit_l_pct) . "%</div>
            </div></div></div>
            <div class='col-lg-2 col-md-4 col-6'><div class='card border-0 bg-light h-100'><div class='card-body py-2 px-3'>
                <div class='text-muted small'>" . $escaper->escapeHtml($lang['AggregatedCEI'] ?? 'Aggregated CE (I)') . "</div>
                <div class='fs-5 fw-semibold mitigation-ce-val-total-mit-i'>" . $escaper->escapeHtml($mit_i_pct) . "%</div>
            </div></div></div>
            <div class='col-lg-2 col-md-4 col-6'><div class='card border-0 bg-light h-100'><div class='card-body py-2 px-3'>
                <div class='text-muted small'>" . $escaper->escapeHtml($lang['DerivedCEScalar'] ?? 'CE (derived)') . "</div>
                <div class='fs-6 fw-semibold text-muted mitigation-ce-val-derived-scalar' title='" . $escaper->escapeHtml($lang['DerivedCEScalarHint'] ?? '1 − (1−CE_L)(1−CE_I); display only') . "'>" . $escaper->escapeHtml($derived_scalar_pct) . "%</div>
            </div></div></div>
            <div class='col-lg-2 col-md-4 col-6'><div class='card border-0 bg-light h-100'><div class='card-body py-2 px-3'>
                <div class='text-muted small'>" . $escaper->escapeHtml($total_label) . "</div>
                <div class='fs-5 fw-semibold mitigation-ce-val-total-mit'>" . $escaper->escapeHtml($mit_pct) . "%</div>
            </div></div></div>
            <div class='col-lg-3 col-md-4 col-6'><div class='card border-0 bg-light h-100'><div class='card-body py-2 px-3'>
                <div class='text-muted small'>" . $escaper->escapeHtml($controls_label) . "</div>
                <div class='fs-5 fw-semibold mitigation-ce-val-count'>" . (int) $count . "</div>
                <div class='text-muted small'>" . $escaper->escapeHtml(sprintf($lang['MitigationCeAvgDeCe'] ?? 'Avg DE %1$s%% · CE %2$s%%', $avg_de, $avg_ce)) . "</div>
            </div></div></div>
            <div class='col-lg-3 col-md-4 col-12'><div class='card border-0 bg-light h-100'><div class='card-body py-2 px-3 small text-muted'>
                " . $escaper->escapeHtml($formula_note) . "
            </div></div></div>
            <div class='col-lg-3 col-md-12 col-12 " . $escaper->escapeHtml($lia_col_class) . "'><div class='card border-0 bg-light h-100'><div class='card-body py-2 px-3'>
                <div class='text-muted small fw-semibold mb-2'>" . $escaper->escapeHtml($lia_title) . "</div>
                " . $lia_col_html . "
            </div></div></div>
        </div>
    ";
}

function ce_mitigation_de_zero_warning_text(): string
{
    global $lang;

    return (string) ($lang['CEDeZeroNoEffect'] ?? 'Control has no impact because it is not properly designed');
}

function ce_mitigation_de_zero_assessment_label(): string
{
    global $lang;

    return (string) ($lang['CEDeZeroAssessmentOnly'] ?? 'Assessment only – No Effect');
}

function ce_mitigation_de_zero_tooltip_text(): string
{
    global $lang;

    return (string) ($lang['CEDeZeroTooltip']
        ?? 'Design Effectiveness (DE) is 0%, so this control does not reduce risk. Operating CE values are kept for assessment only.');
}

function ce_mitigation_eff_tooltip_dimension(string $axis, float $de, float $ce, float $eff): string
{
    global $lang;

    $de_p = number_format($de * 100.0, 1);
    $oce_p = number_format($ce * 100.0, 1);
    $eff_p = number_format($eff * 100.0, 1);

    return sprintf(
        $lang['MitigationCeComputedTooltipAxis']
            ?? 'CE(%1$s) = 1 − (1 − %2$s%%)×(1 − %3$s%%) = %4$s%%',
        $axis,
        $de_p,
        $oce_p,
        $eff_p
    );
}

function ce_mitigation_eff_tooltip_text(float $de_l, float $de_i, float $ce_l, float $ce_i, float $eff_l, float $eff_i): string
{
    global $lang;

    $header = $lang['MitigationCeComputedExplain']
        ?? "Control Effectiveness is computed from:\nDesign (DE) × Operational (OCE)\nusing complementary probability model";

    return $header . "\n"
        . ce_mitigation_eff_tooltip_dimension('L', $de_l, $ce_l, $eff_l) . "\n"
        . ce_mitigation_eff_tooltip_dimension('I', $de_i, $ce_i, $eff_i);
}

function ce_mitigation_eff_band_class(float $effective_fraction): string
{
    $pct = $effective_fraction * 100.0;
    if ($pct <= 30.0) {
        return 'mitigation-ce-eff-band-low';
    }
    if ($pct <= 70.0) {
        return 'mitigation-ce-eff-band-medium';
    }

    return 'mitigation-ce-eff-band-high';
}

function ce_mitigation_combined_ce_label(
    float $ce_l,
    float $ce_i,
    ?int $level_l = null,
    ?int $level_i = null,
    bool $de_zero = false
): string {
    global $lang;

    if ($de_zero) {
        $fmt = $lang['CEDeZeroCeReferenceFormat'] ?? 'L %1$s%% · I %2$s%% (reference)';

        return sprintf($fmt, number_format($ce_l * 100.0, 1), number_format($ce_i * 100.0, 1));
    }

    return ce_scale_format_combined_display($ce_l, $ce_i, $level_l, $level_i);
}

/**
 * @param array<string, mixed> $row
 */
function ce_mitigation_render_effective_cell(array $row, string $dimension): void
{
    global $escaper;

    $is_l = ($dimension === 'likelihood');
    $de = (float) ($is_l ? ($row['de_l'] ?? 0) : ($row['de_i'] ?? 0));
    $oce = (float) ($is_l ? ($row['ce_l'] ?? 0) : ($row['ce_i'] ?? 0));
    $eff = (float) ($is_l ? ($row['effective_l'] ?? 0) : ($row['effective_i'] ?? 0));

    $pct = number_format($eff * 100.0, 1);
    $band = ce_mitigation_eff_band_class($eff);
    $axis = $is_l ? 'L' : 'I';
    $tip = ce_mitigation_eff_tooltip_dimension($axis, $de, $oce, $eff);
    echo "<span class='" . $escaper->escapeHtml($band) . " mitigation-ce-computed' title='" . $escaper->escapeHtml($tip) . "'>"
        . $escaper->escapeHtml($pct) . "%</span>";
}

/**
 * @param array<string, mixed> $row
 */
function ce_mitigation_render_table_row(
    array $row,
    bool $can_edit_ce,
    int $internal_id,
    bool $controls_readonly = false,
    string $rce_status = 'current'
): void {
    global $lang, $escaper;

    if (!defined('CE_LIFECYCLE_DRAFT')) {
        require_once realpath(__DIR__ . '/ce_lifecycle_control.php');
    }

    $row_can_edit = ce_mitigation_row_allows_ce_edit($row, $can_edit_ce, $controls_readonly);
    $lifecycle_status = CE_LIFECYCLE_DRAFT;
    $pending_approval = false;
    $lifecycle_locked = false;

    if ($internal_id > 0 && function_exists('ce_get_lifecycle_status')) {
        $cid_pre = (int) ($row['control_id'] ?? 0);
        if ($cid_pre > 0) {
            $lifecycle_status = ce_get_lifecycle_status($internal_id, $cid_pre, $rce_status);
            $pending_approval = function_exists('ce_change_request_pending_for_control')
                && ce_change_request_pending_for_control($internal_id, $cid_pre);
            $ctx = function_exists('ce_change_control_status_context')
                ? ce_change_control_status_context($rce_status)
                : ($rce_status === 'planned' ? 'target' : 'current');
            $lc = ce_lifecycle_can_edit_ce($lifecycle_status, $ctx);
            if (empty($lc['allow'])) {
                $lifecycle_locked = true;
                $row_can_edit = false;
            }
        }
    }

    $cid = (int) $row['control_id'];
    $label = trim((string) ($row['control_number'] ?? '') . ' ' . (string) ($row['control_name'] ?? ''));
    if ($label === '') {
        $label = '#' . $cid;
    }

    $row_class = '';
    if (!empty($row['exceeds_de'])) {
        $row_class = 'ce-de-exceeds';
    } elseif (!empty($row['large_gap'])) {
        $row_class = 'ce-de-large-gap';
    }

    $de_l_pct = number_format((float) ($row['de_l'] ?? 0) * 100.0, 1);
    $de_i_pct = number_format((float) ($row['de_i'] ?? 0) * 100.0, 1);
    $de_raw = (float) ($row['de'] ?? 0);
    if ($de_raw > 1.0) {
        $de_scalar_pct = number_format($de_raw, 1);
    } elseif ($de_raw > 0.0) {
        $de_scalar_pct = number_format($de_raw * 100.0, 1);
    } else {
        if (!function_exists('ce_resolve_design_effectiveness')) {
            require_once realpath(__DIR__ . '/ce_de_model.php');
        }
        $de_scalar_pct = number_format(ce_resolve_design_effectiveness($row) * 100.0, 1);
    }
    $stored_ce_l = (float) ($row['stored_ce_l'] ?? $row['ce_l'] ?? 0);
    $stored_ce_i = (float) ($row['stored_ce_i'] ?? $row['ce_i'] ?? 0);
    $display_ce_l = !empty($row['target_ce_proposal_pending']) && isset($row['proposal_ce_l'])
        ? (float) $row['proposal_ce_l']
        : $stored_ce_l;
    $display_ce_i = !empty($row['target_ce_proposal_pending']) && isset($row['proposal_ce_i'])
        ? (float) $row['proposal_ce_i']
        : $stored_ce_i;
    $stored_ce_l_pct = number_format($stored_ce_l * 100.0, 1);
    $stored_ce_i_pct = number_format($stored_ce_i * 100.0, 1);
    $ce_l_pct = number_format($display_ce_l * 100.0, 1);
    $ce_i_pct = number_format($display_ce_i * 100.0, 1);
    $eff_l_pct = number_format($display_ce_l * 100.0, 1);
    $eff_i_pct = number_format($display_ce_i * 100.0, 1);
    $level_l = (int) ($row['ce_level_l'] ?? ce_scale_level_from_percent($display_ce_l));
    $level_i = (int) ($row['ce_level_i'] ?? ce_scale_level_from_percent($display_ce_i));
    $de_l_tip = $lang['CEDesignDELHelp'] ?? 'Design effectiveness — likelihood';
    $de_i_tip = $lang['CEDesignDEIHelp'] ?? 'Design effectiveness — impact';
    $ce_tip = ce_scale_guidance_text();

    $status_key = (string) ($row['status_key'] ?? 'ok');
    $status_badge = ce_mitigation_status_badge($status_key, !empty($row['exceeds_de']));

    $warn_parts = [];
    if (!empty($row['exceeds_l'])) {
        $warn_parts[] = $lang['CEDeExceedsDesignLikelihood'] ?? 'OCE (L) > DE (L)';
    }
    if (!empty($row['exceeds_i'])) {
        $warn_parts[] = $lang['CEDeExceedsDesignImpact'] ?? 'OCE (I) > DE (I)';
    }
    if (!empty($row['de_strong_oce_weak_l']) || !empty($row['de_strong_oce_weak_i'])) {
        $warn_parts[] = $lang['CEDeStrongOceWeak'] ?? 'Design strong but operation weak';
    }
    if (!empty($row['de_weak_oce_strong_l']) || !empty($row['de_weak_oce_strong_i'])) {
        $warn_parts[] = $lang['CEDeWeakOceStrong'] ?? 'Operation high but design weak (unstable control)';
    }
    $warn_icon = $warn_parts !== []
        ? " <i class='fa fa-exclamation-triangle text-warning' title='" . $escaper->escapeHtml(implode('; ', $warn_parts)) . "'></i>"
        : '';

    echo "<tr class='mitigation-ce-data-row " . $escaper->escapeHtml($row_class) . "'"
        . " data-control-id='" . $cid . "'"
        . " data-name='" . $escaper->escapeHtml(mb_strtolower($label)) . "'"
        . " data-de='" . $escaper->escapeHtml($de_scalar_pct) . "'"
        . " data-de-l='" . $escaper->escapeHtml($de_l_pct) . "'"
        . " data-de-i='" . $escaper->escapeHtml($de_i_pct) . "'"
        . " data-ce-l='" . $escaper->escapeHtml($ce_l_pct) . "'"
        . " data-ce-i='" . $escaper->escapeHtml($ce_i_pct) . "'"
        . " data-ce-committed-l='" . $escaper->escapeHtml($stored_ce_l_pct) . "'"
        . " data-ce-committed-i='" . $escaper->escapeHtml($stored_ce_i_pct) . "'"
        . " data-eff-l='" . $escaper->escapeHtml($eff_l_pct) . "'"
        . " data-eff-i='" . $escaper->escapeHtml($eff_i_pct) . "'";
    if (!empty($row['target_ce_proposal_pending'])) {
        echo " data-target-ce-proposal-pending='1'"
            . " data-target-ce-proposal-status='" . $escaper->escapeHtml((string) ($row['target_ce_proposal_status'] ?? '')) . "'";
    }
    if (!empty($row['ce_suggest_hint']) && is_array($row['ce_suggest_hint'])) {
        $hint_conf = round((float) ($row['ce_suggest_hint']['confidence'] ?? 0) * 100);
        echo " data-ce-suggest-confidence='" . $escaper->escapeHtml((string) $hint_conf) . "'"
            . " data-ce-suggest-source='smart_engine'";
    }
    echo ">";
    echo "<td class='text-center'><button type='button' class='btn btn-sm btn-link p-0 mitigation-ce-expand' aria-expanded='false' data-control-id='" . $cid . "'><i class='fa fa-chevron-right'></i></button></td>";
    echo "<td class='mitigation-ce-col-control'>";
    if ($controls_readonly) {
        $readonly_tip = $lang['CurrentControlsMitigationTabOnly']
            ?? 'Current controls can only be edited in the Mitigation tab';
        echo "<i class='fa fa-lock text-muted me-1' title='" . $escaper->escapeHtml($readonly_tip) . "' aria-hidden='true'></i>";
    }
    echo $escaper->escapeHtml($label) . $warn_icon;
    if (!empty($row['lifecycle_validation']) && is_array($row['lifecycle_validation'])) {
        $lv = $row['lifecycle_validation'];
        if (!empty($lv['draft'])) {
            $draft_lbl = $lang['ControlLifecycleStatus_draft'] ?? 'Draft';
            echo " <span class='badge bg-info text-dark control-lifecycle-row-badge' title='"
                . $escaper->escapeHtml($lang['ControlLifecycleDraftWarning'] ?? '') . "'>"
                . $escaper->escapeHtml($draft_lbl) . '</span>';
        }
        if (!empty($lv['oce_missing']) || !empty($lv['de_without_oce'])) {
            $warn_lbl = $lang['ControlLifecycleNoOceShort'] ?? 'No OCE';
            $tip = implode('; ', array_map('strval', (array) ($lv['messages'] ?? [])));
            $badge_class = !empty($lv['de_without_oce']) ? 'bg-warning text-dark' : 'bg-secondary';
            echo " <span class='badge " . $badge_class . " control-lifecycle-row-badge' title='" . $escaper->escapeHtml($tip) . "'>"
                . $escaper->escapeHtml($warn_lbl) . '</span>';
        }
    }
    if (!empty($row['ce_suggest_hint']) && is_array($row['ce_suggest_hint'])) {
        $hint = $row['ce_suggest_hint'];
        $conf_pct = (int) round((float) ($hint['confidence'] ?? 0) * 100);
        $explain = implode(' · ', array_map('strval', (array) ($hint['explanation'] ?? [])));
        $hint_label = $lang['CeSuggestHintLabel']
            ?? 'Suggested based on historical data and control profile';
        $conf_label = str_replace(
            '%1',
            (string) $conf_pct,
            $lang['CeSuggestConfidence'] ?? 'Confidence: %1%'
        );
        echo "<div class='ce-suggest-hint small text-muted mt-1' title='" . $escaper->escapeHtml($explain) . "'>"
            . "<span class='ce-suggest-hint-icon' aria-hidden='true'>&#10022;</span> "
            . $escaper->escapeHtml($hint_label)
            . " <span class='ce-suggest-hint-conf'>" . $escaper->escapeHtml($conf_label) . "</span>"
            . "</div>";
    }
    if (!empty($row['is_implicit'])) {
        $implicit_tip = $lang['CEImplicitControlHint'] ?? 'Placeholder from import — replace with a real control when available.';
        echo " <span class='badge bg-secondary mitigation-ce-implicit-badge' title='" . $escaper->escapeHtml($implicit_tip) . "'>"
            . $escaper->escapeHtml($lang['CEImplicitControlLabel'] ?? 'Implicit') . '</span>';
    }
    if (!empty($row['target_ce_proposal_pending'])) {
        if (!defined('CE_TARGET_CE_PROPOSAL_STATUS_DRAFT')) {
            require_once realpath(__DIR__ . '/ce_target_ce_proposal.php');
        }
        $proposal_status = (string) ($row['target_ce_proposal_status'] ?? CE_TARGET_CE_PROPOSAL_STATUS_DRAFT);
        $pending_lbl = $lang['CeTargetProposalPendingBadge'] ?? 'Pending approval';
        $pending_tip = str_replace(
            ['%1', '%2', '%3', '%4'],
            [$stored_ce_l_pct, $stored_ce_i_pct, $ce_l_pct, $ce_i_pct],
            $lang['CeTargetProposalPendingTip']
                ?? 'Stored target CE: %1% / %2%. Proposed: %3% / %4%. Approve the proposal to apply.'
        );
        $badge_class = $proposal_status === CE_TARGET_CE_PROPOSAL_STATUS_SUBMITTED
            ? 'bg-info text-dark'
            : 'bg-warning text-dark';
        echo " <span class='badge " . $escaper->escapeHtml($badge_class) . " ce-target-proposal-pending-badge' title='"
            . $escaper->escapeHtml($pending_tip) . "'>" . $escaper->escapeHtml($pending_lbl) . '</span>';
    }
    echo "</td>";
    $owner_name = trim((string) ($row['control_owner_name'] ?? ''));
    echo "<td class='mitigation-ce-owner small'>" . ($owner_name !== '' ? $escaper->escapeHtml($owner_name) : "<span class='text-muted'>—</span>") . "</td>";
    $show_de_column = ce_risk_mode_uses_de() && $rce_status !== 'planned';
    if ($show_de_column) {
        $de_tip = $lang['DesignEffectivenessHelp'] ?? 'Design quality of the control (0–100%).';
        echo "<td class='text-center mitigation-ce-de-scalar mitigation-ce-col-de'>";
        echo "<span class='text-muted' title='" . $escaper->escapeHtml($de_tip) . "'>" . $escaper->escapeHtml($de_scalar_pct) . "%</span>";
        echo "</td>";
    }

    $oce_l_tip = $escaper->escapeHtml(($lang['CEOperatingOCELHelp'] ?? 'Operational Effectiveness — Likelihood') . "\n\n" . ce_scale_guidance_text());
    $oce_i_tip = $escaper->escapeHtml(($lang['CEOperatingOCEIHelp'] ?? 'Operational Effectiveness — Impact') . "\n\n" . ce_scale_guidance_text());
    echo "<td class='text-center mitigation-ce-ce-l-cell'>";
    if ($lifecycle_locked && !$controls_readonly) {
        echo "<i class='fa fa-lock text-muted me-1 ce-lifecycle-lock' title='" . $escaper->escapeHtml($lang['CELifecycleLocked'] ?? 'CE locked by lifecycle') . "'></i>";
    }
    if ($row_can_edit) {
        $input_l_class = 'form-control form-control-sm text-center mitigation-ce-input mitigation-ce-input-l';
        if (!empty($row['target_ce_proposal_pending']) && isset($row['proposal_ce_l'])) {
            $input_l_class .= ' border-info';
        }
        echo "<div class='d-flex flex-wrap justify-content-center align-items-center gap-1 mitigation-ce-ce-edit-l' title='" . $oce_l_tip . "'>";
        echo "<input type='number' class='" . $escaper->escapeHtml($input_l_class) . "' min='0' max='100' step='0.1' value='" . $escaper->escapeHtml($ce_l_pct) . "' data-control-id='" . $cid . "' data-dimension='likelihood' data-de-l='" . $escaper->escapeHtml($de_l_pct) . "' />";
        echo "<select class='form-select form-select-sm mitigation-ce-level-select mitigation-ce-level-l' data-control-id='" . $cid . "' data-dimension='likelihood' style='max-width:110px'>";
        echo ce_ui_level_select_options($level_l);
        echo "</select></div>";
    } else {
        echo "<span title='" . $oce_l_tip . "'>" . $escaper->escapeHtml(ce_scale_format_display((float) ($row['ce_l'] ?? 0), $level_l)) . "</span>";
    }
    echo "</td>";

    echo "<td class='text-center mitigation-ce-ce-i-cell'>";
    if ($lifecycle_locked && !$controls_readonly) {
        echo "<i class='fa fa-lock text-muted me-1 ce-lifecycle-lock' title='" . $escaper->escapeHtml($lang['CELifecycleLocked'] ?? 'CE locked by lifecycle') . "'></i>";
    }
    if ($row_can_edit) {
        $input_i_class = 'form-control form-control-sm text-center mitigation-ce-input mitigation-ce-input-i';
        if (!empty($row['target_ce_proposal_pending']) && isset($row['proposal_ce_i'])) {
            $input_i_class .= ' border-info';
        }
        echo "<div class='d-flex flex-wrap justify-content-center align-items-center gap-1 mitigation-ce-ce-edit-i' title='" . $oce_i_tip . "'>";
        echo "<input type='number' class='" . $escaper->escapeHtml($input_i_class) . "' min='0' max='100' step='0.1' value='" . $escaper->escapeHtml($ce_i_pct) . "' data-control-id='" . $cid . "' data-dimension='impact' data-de-i='" . $escaper->escapeHtml($de_i_pct) . "' />";
        echo "<select class='form-select form-select-sm mitigation-ce-level-select mitigation-ce-level-i' data-control-id='" . $cid . "' data-dimension='impact' style='max-width:110px'>";
        echo ce_ui_level_select_options($level_i);
        echo "</select></div>";
        echo "<input type='hidden' class='mitigation-ce-authority-l' value='percent' data-control-id='" . $cid . "' />";
        echo "<input type='hidden' class='mitigation-ce-authority-i' value='percent' data-control-id='" . $cid . "' />";
    } else {
        echo "<span title='" . $oce_i_tip . "'>" . $escaper->escapeHtml(ce_scale_format_display((float) ($row['ce_i'] ?? 0), $level_i)) . "</span>";
    }
    echo "</td>";

    echo "<td class='text-center fw-semibold mitigation-ce-col-eff mitigation-ce-effective-l'>";
    ce_mitigation_render_effective_cell($row, 'likelihood');
    echo "</td>";
    echo "<td class='text-center fw-semibold mitigation-ce-col-eff mitigation-ce-effective-i'>";
    ce_mitigation_render_effective_cell($row, 'impact');
    echo "</td>";
    if ($rce_status === 'current') {
        if (!function_exists('ce_optimizer_table_columns_active')) {
            require_once realpath(__DIR__ . '/../modules/ce_optimizer/ce_optimizer_ui.php');
        }
        if (ce_optimizer_ui_enabled() && ce_optimizer_table_columns_active()) {
            ce_optimizer_render_table_cells($cid);
        }
    }
    echo "<td class='mitigation-ce-status'>";
    if (function_exists('ce_lifecycle_badge_html')) {
        echo ce_lifecycle_badge_html($lifecycle_status, $pending_approval) . ' ';
    }
    echo $status_badge . "</td>";
    echo "</tr>";

    echo "<tr class='mitigation-ce-detail-row d-none' data-detail-for='" . $cid . "'><td colspan='"
        . (int) (function_exists('ce_mitigation_table_colspan_total') && ce_optimizer_table_columns_active() && $rce_status === 'current'
            ? ce_mitigation_table_colspan_total()
            : (ce_risk_mode_uses_de() && $rce_status !== 'planned'
                ? ce_mitigation_table_colspan()
                : max(8, ce_mitigation_table_colspan() - (ce_risk_mode_uses_de() ? 1 : 0))))
        . "' class='bg-light'>";
    ce_mitigation_render_expand_panel($row, $internal_id, $row_can_edit);
    echo "</td></tr>";
}

function ce_mitigation_status_badge(string $key, bool $exceeds): string
{
    global $lang, $escaper;

    $map = [
        'ok' => ['bg-success', $lang['MitigationCeStatusOk'] ?? 'Assessed'],
        'de_zero' => ['bg-danger', $lang['MitigationCeStatusDeZero'] ?? 'No Effect'],
        'exceeds' => ['bg-warning text-dark', $lang['MitigationCeStatusExceeds'] ?? 'CE > DE'],
        'gap' => ['bg-info text-dark', $lang['MitigationCeStatusGap'] ?? 'Large gap'],
        'stale' => ['bg-secondary', $lang['MitigationCeStatusStale'] ?? 'Stale'],
        'justification' => ['bg-danger', $lang['MitigationCeStatusJustification'] ?? 'Evidence required'],
        'unassessed' => ['bg-secondary', $lang['MitigationCeStatusUnassessed'] ?? 'Unassessed'],
    ];
    $m = $map[$key] ?? $map['ok'];

    return "<span class='badge " . $escaper->escapeHtml($m[0]) . "'>" . $escaper->escapeHtml($m[1]) . "</span>";
}

/**
 * @param array<string, mixed> $row
 */
function ce_mitigation_render_expand_panel(array $row, int $internal_id, bool $can_edit): void
{
    global $lang, $escaper;

    $cid = (int) $row['control_id'];
    $de_l_pct = number_format((float) ($row['de_l'] ?? 0) * 100.0, 1);
    $de_i_pct = number_format((float) ($row['de_i'] ?? 0) * 100.0, 1);
    $eff_l_pct = number_format((float) ($row['effective_l'] ?? 0) * 100.0, 1);
    $eff_i_pct = number_format((float) ($row['effective_i'] ?? 0) * 100.0, 1);

    echo "<div class='mitigation-ce-expand-breakdown mb-3 p-2 border rounded bg-white'>";
    echo "<strong class='small d-block mb-2'>" . $escaper->escapeHtml($lang['MitigationCeExpandBreakdown'] ?? 'Effectiveness breakdown') . "</strong>";
    echo "<div class='row g-2 small mitigation-ce-breakdown-metrics'>";
    if (ce_risk_mode_uses_de()) {
        echo "<div class='col-6 col-md'><span class='text-muted'>" . $escaper->escapeHtml($lang['CEDesignDELShort'] ?? 'DE (L)') . "</span><div class='fw-semibold mitigation-ce-detail-de-l'>" . $escaper->escapeHtml($de_l_pct) . "%</div></div>";
        echo "<div class='col-6 col-md'><span class='text-muted'>" . $escaper->escapeHtml($lang['CEDesignDEIShort'] ?? 'DE (I)') . "</span><div class='fw-semibold mitigation-ce-detail-de-i'>" . $escaper->escapeHtml($de_i_pct) . "%</div></div>";
    }
    echo "<div class='col-6 col-md'><span class='text-muted'>" . $escaper->escapeHtml($lang['CEOperatingOCEL'] ?? ($lang['CEOperatingCEL'] ?? 'OCE (L)')) . "</span><div class='fw-semibold mitigation-ce-detail-ce-l'>";
    echo $escaper->escapeHtml(ce_scale_format_display((float) ($row['ce_l'] ?? 0), (int) ($row['ce_level_l'] ?? 0)));
    echo "</div></div>";
    echo "<div class='col-6 col-md'><span class='text-muted'>" . $escaper->escapeHtml($lang['CEOperatingOCEI'] ?? ($lang['CEOperatingCEI'] ?? 'OCE (I)')) . "</span><div class='fw-semibold mitigation-ce-detail-ce-i'>";
    echo $escaper->escapeHtml(ce_scale_format_display((float) ($row['ce_i'] ?? 0), (int) ($row['ce_level_i'] ?? 0)));
    echo "</div></div>";
    $scalar_ce = ce_mitigation_derived_scalar_ce((float) ($row['effective_l'] ?? $row['ce_l'] ?? 0), (float) ($row['effective_i'] ?? $row['ce_i'] ?? 0));
    echo "<div class='col-6 col-md'><span class='text-muted'>" . $escaper->escapeHtml($lang['DerivedCEScalar'] ?? 'CE (derived)') . "</span>";
    echo "<div class='fw-semibold mitigation-ce-detail-scalar' title='" . $escaper->escapeHtml($lang['CEComputedReadOnlyHint'] ?? 'Computed from DE + OCE; not editable') . "'>"
        . $escaper->escapeHtml(number_format($scalar_ce * 100.0, 1)) . "%</div>";
    echo "</div>";
    echo "<div class='col-6 col-md'><span class='text-muted'>" . $escaper->escapeHtml($lang['CEComputedCEL'] ?? ($lang['CEEffectiveCEL'] ?? 'CE (L)')) . "</span><div class='fw-semibold mitigation-ce-detail-eff-l " . $escaper->escapeHtml(ce_mitigation_eff_band_class((float) ($row['effective_l'] ?? 0))) . "'>";
    echo $escaper->escapeHtml($eff_l_pct) . "%";
    echo "</div></div>";
    echo "<div class='col-6 col-md'><span class='text-muted'>" . $escaper->escapeHtml($lang['CEComputedCEI'] ?? ($lang['CEEffectiveCEI'] ?? 'CE (I)')) . "</span><div class='fw-semibold mitigation-ce-detail-eff-i " . $escaper->escapeHtml(ce_mitigation_eff_band_class((float) ($row['effective_i'] ?? 0))) . "'>";
    echo $escaper->escapeHtml($eff_i_pct) . "%";
    echo "</div></div>";
    echo "</div>";
    echo "<p class='small text-muted mb-0 mt-2 mitigation-ce-contribution-explain'>";
    echo $escaper->escapeHtml(ce_mitigation_eff_tooltip_text(
        (float) ($row['de_l'] ?? 0),
        (float) ($row['de_i'] ?? 0),
        (float) ($row['ce_l'] ?? 0),
        (float) ($row['ce_i'] ?? 0),
        (float) ($row['effective_l'] ?? 0),
        (float) ($row['effective_i'] ?? 0)
    ));
    echo "</p>";
    // Mini bar visualization (DE / OCE / CE)
    $bar = static function (float $frac): string {
        $pct = (int) round(max(0.0, min(1.0, $frac)) * 10.0);
        return str_repeat('█', $pct) . str_repeat('░', 10 - $pct);
    };
    $de_bar = max((float) ($row['de_l'] ?? 0), (float) ($row['de_i'] ?? 0));
    $oce_bar = max((float) ($row['ce_l'] ?? 0), (float) ($row['ce_i'] ?? 0));
    $ce_bar = max((float) ($row['effective_l'] ?? 0), (float) ($row['effective_i'] ?? 0));
    echo "<pre class='small text-muted mb-0 mt-2 mitigation-ce-mini-bars' aria-hidden='true'>";
    echo $escaper->escapeHtml('DE  ' . $bar($de_bar)) . "\n";
    echo $escaper->escapeHtml('OCE ' . $bar($oce_bar)) . "\n";
    echo $escaper->escapeHtml('CE  ' . $bar($ce_bar));
    echo "</pre>";
    echo "</div>";

    $basis_l = (string) ($row['ce_source_l'] ?? CE_BASIS_SELF);
    $basis_i = (string) ($row['ce_source_i'] ?? CE_BASIS_SELF);
    if ($can_edit) {
        echo "<div class='row g-2 mt-2 small'>";
        echo "<div class='col-md-6'><label class='form-label small mb-0'>" . $escaper->escapeHtml($lang['CEScaleBasisL'] ?? 'Assessment basis (L)') . "</label>";
        echo "<select class='form-select form-select-sm mitigation-ce-basis-l' data-control-id='" . $cid . "'>";
        foreach ([CE_BASIS_TESTED => $lang['CEScaleBasisTested'] ?? 'Tested', CE_BASIS_SELF => $lang['CEScaleBasisSelf'] ?? 'Self-assessed', CE_BASIS_ASSUMED => $lang['CEScaleBasisAssumed'] ?? 'Assumed'] as $val => $lbl) {
            $sel = ($basis_l === $val) ? ' selected' : '';
            echo "<option value='" . $escaper->escapeHtml($val) . "'" . $sel . ">" . $escaper->escapeHtml($lbl) . "</option>";
        }
        echo "</select></div>";
        echo "<div class='col-md-6'><label class='form-label small mb-0'>" . $escaper->escapeHtml($lang['CEScaleBasisI'] ?? 'Assessment basis (I)') . "</label>";
        echo "<select class='form-select form-select-sm mitigation-ce-basis-i' data-control-id='" . $cid . "'>";
        foreach ([CE_BASIS_TESTED => $lang['CEScaleBasisTested'] ?? 'Tested', CE_BASIS_SELF => $lang['CEScaleBasisSelf'] ?? 'Self-assessed', CE_BASIS_ASSUMED => $lang['CEScaleBasisAssumed'] ?? 'Assumed'] as $val => $lbl) {
            $sel = ($basis_i === $val) ? ' selected' : '';
            echo "<option value='" . $escaper->escapeHtml($val) . "'" . $sel . ">" . $escaper->escapeHtml($lbl) . "</option>";
        }
        echo "</select></div></div>";
    }

    if ($can_edit && !empty($row['ce_suggest_hint']) && is_array($row['ce_suggest_hint'])) {
        $apply_label = $lang['ControlLifecycleUseSuggestedOce'] ?? 'Use suggested effectiveness?';
        echo "<div class='mt-2 control-lifecycle-suggest-apply-wrap'>";
        echo "<button type='button' class='btn btn-sm btn-outline-primary control-lifecycle-suggest-apply'"
            . " data-control-id='" . $cid . "'>"
            . $escaper->escapeHtml($apply_label) . '</button>';
        echo "</div>";
    }

    if ($can_edit) {
        if (!function_exists('ce_governance_render_change_fields')) {
            require_once realpath(__DIR__ . '/ce_governance.php');
        }
        ce_governance_render_change_fields($cid, true);
    }

    if ($can_edit) {
        if (!function_exists('ce_render_enhancement_scope_panel')) {
            require_once realpath(__DIR__ . '/ce_control_enhancement.php');
        }
        ce_render_enhancement_scope_panel($cid, true);
        ce_render_enhancement_global_modal_once();
    }

    if ($can_edit) {
        $just_l = trim((string) ($row['ce_justification_l'] ?? ''));
        $just_i = trim((string) ($row['ce_justification_i'] ?? ''));
        $high_just = $just_l !== '' ? $just_l : $just_i;
        $show_high_just = ce_scale_requires_justification((float) ($row['ce_l'] ?? 0), !empty($row['has_evidence']))
            || ce_scale_requires_justification((float) ($row['ce_i'] ?? 0), !empty($row['has_evidence']));
        echo "<div class='mt-2 mitigation-ce-high-just-wrap" . ($show_high_just ? '' : ' d-none') . "'>";
        echo "<label class='form-label small'>" . $escaper->escapeHtml($lang['CEScaleHighCeJustification'] ?? 'Justification required for CE > 70% without evidence') . "</label>";
        echo "<textarea class='form-control form-control-sm mitigation-ce-high-justification' rows='2' data-control-id='" . $cid . "' placeholder='" . $escaper->escapeHtml($lang['CEJustificationRequired'] ?? '') . "'>" . $escaper->escapeHtml($high_just) . "</textarea></div>";
    }

    $desc = trim(strip_tags((string) ($row['description'] ?? '')));
    $evidence = trim((string) ($row['validation_details'] ?? ''));
    $last = (string) ($row['last_assessment'] ?? '');

    echo "<div class='row'><div class='col-md-4'><strong>" . $escaper->escapeHtml($lang['Description'] ?? 'Description') . "</strong><p class='small mb-0'>";
    echo $desc !== '' ? nl2br($escaper->escapeHtml($desc)) : '<span class="text-muted">—</span>';
    echo "</p></div><div class='col-md-4'><strong>" . $escaper->escapeHtml($lang['MitigationCeEvidence'] ?? 'Evidence') . "</strong><p class='small mb-0'>";
    echo $evidence !== '' ? nl2br($escaper->escapeHtml($evidence)) : '<span class="text-muted">—</span>';
    echo "</p></div><div class='col-md-4'><strong>" . $escaper->escapeHtml($lang['MitigationCeLastAssessment'] ?? 'Last assessment') . "</strong><p class='small mb-0'>";
    echo $last !== '' ? $escaper->escapeHtml($last) : '<span class="text-muted">—</span>';
    echo "</p></div></div>";

    if ($can_edit && !empty($row['exceeds_l'])) {
        echo "<div class='mt-2'><label class='form-label small'>" . $escaper->escapeHtml($lang['CEDeJustificationLikelihood'] ?? 'Justification if CE (L) > DE') . "</label>";
        echo "<textarea class='form-control form-control-sm mitigation-ce-de-justification-l' rows='2' data-control-id='" . $cid . "' placeholder='" . $escaper->escapeHtml($lang['CEJustificationRequired'] ?? '') . "'></textarea></div>";
    }
    if ($can_edit && !empty($row['exceeds_i'])) {
        echo "<div class='mt-2'><label class='form-label small'>" . $escaper->escapeHtml($lang['CEDeJustificationImpact'] ?? 'Justification if CE (I) > DE') . "</label>";
        echo "<textarea class='form-control form-control-sm mitigation-ce-de-justification-i' rows='2' data-control-id='" . $cid . "' placeholder='" . $escaper->escapeHtml($lang['CEJustificationRequired'] ?? '') . "'></textarea></div>";
    }

    $logs = ce_mitigation_fetch_audit_logs($internal_id, $cid);
    echo "<div class='mt-2'><strong class='small'>" . $escaper->escapeHtml($lang['MitigationCeAuditLog'] ?? 'Audit log') . "</strong>";
    if ($logs === []) {
        echo "<p class='small text-muted mb-0'>" . $escaper->escapeHtml($lang['MitigationCeNoAudit'] ?? 'No audit entries yet.') . "</p>";
    } else {
        echo "<ul class='small mb-0 ps-3'>";
        foreach ($logs as $log) {
            $line = ce_mitigation_format_audit_line($log);
            echo "<li>" . $escaper->escapeHtml($line) . "</li>";
        }
        echo "</ul>";
    }
    echo "</div>";
}

/**
 * @param array<string, mixed> $log
 */
function ce_mitigation_format_audit_line(array $log): string
{
    $at = isset($log['created_at']) ? (string) $log['created_at'] : '';
    $dim = (string) ($log['dimension'] ?? '');
    if (isset($log['effective_percent']) && $log['effective_percent'] !== null) {
        return sprintf(
            '%s %s: DE %s%% CE %s%% → effective %s%% (%s)',
            $at,
            $dim,
            number_format((float) ($log['design_percent'] ?? 0) * 100, 1),
            number_format((float) ($log['operating_percent'] ?? 0) * 100, 1),
            number_format((float) $log['effective_percent'] * 100, 1),
            (string) ($log['severity'] ?? '')
        );
    }

    return sprintf(
        '%s %s: %s%% (%s)',
        $at,
        $dim,
        number_format((float) ($log['new_percent'] ?? 0) * 100, 1),
        (string) ($log['severity'] ?? '')
    );
}

function ce_mitigation_unified_styles(): string
{
    if (!function_exists('get_risk_color_by_level')) {
        require_once __DIR__ . '/risk_color_helper.php';
    }
    $risk_low = get_risk_color_by_level('low');
    $risk_medium = get_risk_color_by_level('medium');
    $risk_high = get_risk_color_by_level('very_high');

    return "
        <style>
            :root {
                --risk-color-low: {$risk_low};
                --risk-color-medium: {$risk_medium};
                --risk-color-high: {$risk_high};
            }
            .mitigation-ce-unified-panel { font-size: 13px; }
            .mitigation-ce-unified-table th { cursor: pointer; user-select: none; white-space: nowrap; }
            .mitigation-ce-unified-table th.sorted-asc::after { content: ' ▲'; font-size: 10px; }
            .mitigation-ce-unified-table th.sorted-desc::after { content: ' ▼'; font-size: 10px; }
            /* Edit control effectiveness: the mitigation table does not show Status. */
            .mitigation-ce-unified-panel[data-tab-context='mitigation'][data-ce-status='current']
                .mitigation-ce-unified-table th[data-sort='status'],
            .mitigation-ce-unified-panel[data-tab-context='mitigation'][data-ce-status='current']
                .mitigation-ce-unified-table td.mitigation-ce-status {
                display: none;
            }
            /* Control name column ~3× prior squeezed width (~8rem → 24rem) */
            .mitigation-ce-unified-table th.mitigation-ce-col-control,
            .mitigation-ce-unified-table td.mitigation-ce-col-control {
                min-width: 24rem;
                width: 28%;
                max-width: 40rem;
                white-space: normal;
                word-break: normal;
                overflow-wrap: break-word;
                hyphens: none;
                vertical-align: middle;
            }
            .mitigation-ce-unified-table th.mitigation-ce-col-control {
                white-space: nowrap;
            }
            .mitigation-ce-unified-panel tr.ce-de-exceeds td { background-color: rgba(255, 193, 7, 0.12); }
            .mitigation-ce-eff-band-low { color: #842029; font-weight: 600; }
            .mitigation-ce-eff-band-medium { color: #664d03; font-weight: 600; }
            .mitigation-ce-eff-band-high { color: #0f5132; font-weight: 600; }
            .mitigation-ce-unified-panel tr.ce-de-large-gap td { background-color: rgba(13, 202, 240, 0.08); }
            .mitigation-ce-ce-informational { opacity: 0.92; }
            .mitigation-ce-no-effect-label { display: inline-block; max-width: 9rem; line-height: 1.2; font-weight: 600; }
            .mitigation-ce-input { max-width: 56px; margin: 0; padding-left: 0.2rem; padding-right: 0.2rem; }
            .mitigation-ce-de-input { max-width: 56px; margin: 0; padding-left: 0.2rem; padding-right: 0.2rem; }
            .mitigation-ce-computed { cursor: help; }
            .mitigation-ce-mini-bars { font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace; line-height: 1.35; }
            .mitigation-ce-input.saving { opacity: 0.6; }
            .mitigation-ce-ce-combined { cursor: help; border-bottom: 1px dotted rgba(0,0,0,.35); white-space: nowrap; }
            .mitigation-ce-ce-edit { cursor: help; }
            .mitigation-ce-col-eff { display: none; }
            .mitigation-ce-unified-panel.mitigation-ce-show-efficient .mitigation-ce-col-eff { display: table-cell; }
            .mitigation-ce-toggle-eff {
                display: inline-flex;
                align-items: center;
                gap: 0.35rem;
                white-space: nowrap;
            }
            .mitigation-ce-toggle-eff .form-check-input {
                margin-top: 0;
                margin-bottom: 0;
                float: none;
                flex-shrink: 0;
            }
            .mitigation-ce-expand-breakdown .fw-semibold { font-size: 14px; }
            .mitigation-ce-scale-help { cursor: help; white-space: nowrap; }
            .mitigation-ce-level-select { font-size: 11px; padding: 0.1rem 0.25rem; }
            .mitigation-ce-link-controls { text-align: left; }
            .mitigation-ce-link-controls .form-group { margin-bottom: 0.5rem; text-align: left; }
            .mitigation-ce-link-controls .row > [class*='col-'] { text-align: left; }
            .mitigation-ce-link-controls .mitigation-controls-inline-row {
                display: flex;
                flex-wrap: nowrap;
                align-items: center;
                gap: 0;
                width: 100%;
            }
            .mitigation-ce-link-controls .mitigation-controls-inline-row .mitigation-controls-label {
                flex: 0 0 20%;
                max-width: 20%;
                display: flex;
                align-items: center;
                align-self: center;
                font-size: 14px;
                text-align: left;
            }
            .mitigation-ce-link-controls .mitigation-controls-inline-row .mitigation-controls-label label {
                font-size: 14px;
            }
            .mitigation-ce-link-controls .mitigation-controls-inline-row .mitigation-controls-field {
                flex: 0 0 80%;
                max-width: 80%;
                min-width: 0;
                text-align: right;
            }
            .mitigation-ce-link-controls .mitigation-controls-inline-row .mitigation-controls-field > * {
                width: 100%;
                max-width: 100%;
            }
            .mitigation-ce-link-controls .mitigation-controls-inline-row .mitigation-controls-field .btn-group,
            .mitigation-ce-link-controls .mitigation-controls-inline-row .mitigation-controls-field .multiselect-native-select {
                width: 100% !important;
                max-width: 100%;
                display: block;
                text-align: left;
            }
            .mitigation-ce-link-controls .mitigation-controls-inline-row .mitigation-controls-field .btn-group > .multiselect {
                width: 100%;
                max-width: 100%;
                text-align: left;
                justify-content: flex-start;
            }
            .mitigation-ce-link-controls .mitigation-controls-inline-row .mitigation-controls-field select.mitigation_controls,
            .mitigation-ce-link-controls .mitigation-controls-inline-row .mitigation-controls-field select.target_controls {
                width: 100%;
                max-width: 100%;
            }
            .mitigation-ce-link-controls .ce-mitigation-control-picker-row {
                display: flex;
                align-items: center;
                gap: 0.35rem;
                width: 100%;
                flex-wrap: nowrap;
            }
            .mitigation-ce-link-controls .ce-mitigation-control-picker {
                flex: 1 1 auto;
                min-width: 0;
            }
            .mitigation-ce-link-controls .ce-mitigation-control-picker .multiselect-native-select,
            .mitigation-ce-link-controls .ce-mitigation-control-picker .btn-group {
                width: 100% !important;
                max-width: 100%;
            }
            .mitigation-ce-link-controls .ce-quick-create-action {
                flex: 0 0 auto;
            }
            .mitigation-ce-link-controls .ce-quick-create-btn-compact {
                font-size: 0.8125rem;
                font-weight: 600;
                line-height: 1;
                padding: 0.35rem 0.5rem;
                min-width: 2rem;
            }
            .ce-suggest-hint {
                line-height: 1.25;
                max-width: 22rem;
            }
            .ce-suggest-hint-icon {
                opacity: 0.85;
            }
            .ce-suggest-hint-conf {
                white-space: nowrap;
            }
            tr.mitigation-ce-data-row[data-ce-user-edited='1'] .ce-suggest-hint {
                display: none !important;
            }
            .mitigation-ce-link-controls .mitigation-controls-inline-row .mitigation-controls-field > .ce-mitigation-control-picker-row {
                width: 100%;
            }
            .mitigation-ce-link-controls .mitigation-controls-inline-row .mitigation-controls-field > .ce-mitigation-control-picker-row > * {
                width: auto;
            }
            .mitigation-ce-toolbar-row { width: 100%; }
            .mitigation-ce-toolbar-row .mitigation-ce-toolbar-left { min-width: 0; }
            .mitigation-ce-toolbar-row .mitigation-ce-toolbar {
                width: 100%;
            }
            .mitigation-ce-toolbar-row .mitigation-ce-filter {
                flex: 1 1 160px;
                min-width: 140px;
                max-width: 280px;
            }
            .mitigation-ce-toolbar-row .mitigation-ce-toolbar-right {
                flex-shrink: 0;
            }
            @media (min-width: 768px) {
                .mitigation-ce-toolbar-row .mitigation-ce-toolbar-right {
                    margin-left: auto;
                }
            }
            .mitigation-effort-top,
            .mitigation-effort-top-row { text-align: left; }
            .mitigation-effort-top label { text-align: left; }
            .mitigation-current-solution-row .mitigation-current-meta { margin-bottom: 0 !important; padding-bottom: 0 !important; border-bottom: none; }
            .target-solution-plan-row .mitigation-current-meta { margin-bottom: 0 !important; padding-bottom: 0 !important; border-bottom: none; }
            .current-mitigation-meta,
            .target-planning-meta,
            .current-mitigation-meta .mitigation-tab-grid-row,
            .target-planning-meta .mitigation-tab-grid-row,
            .current-mitigation-meta .mitigation-tab-solution,
            .target-planning-meta .mitigation-tab-solution,
            .mitigation-current-owner-team-row,
            .target-planning-meta-row {
                width: 100%;
                max-width: 100%;
            }
            .mitigation-current-owner-team-row > .col,
            .target-planning-meta-row > .col {
                min-width: 0;
            }
            .mitigation-current-owner-team-row .form-select,
            .mitigation-current-owner-team-row .form-control,
            .mitigation-current-owner-team-row .mitigation-current-solution-display,
            .target-planning-meta-row .form-select,
            .target-planning-meta-row .form-control,
            .target-planning-meta-row .mitigation-current-solution-display {
                width: 100%;
                max-width: 100%;
                box-sizing: border-box;
            }
            .mitigation-current-solution-row,
            .mitigation-current-solution-row .mitigation-current-meta,
            .mitigation-current-solution-row .mitigation-tab-grid-row,
            .mitigation-current-solution-row .mitigation-tab-solution,
            .target-solution-plan-row,
            .target-solution-plan-row .mitigation-tab-grid-row,
            .target-solution-plan-row .mitigation-tab-solution {
                width: 100%;
                max-width: 100%;
            }
            .mitigation-current-solution-row .mitigation-tab-grid-row > .mitigation-tab-solution,
            .target-solution-plan-row .mitigation-tab-grid-row > .mitigation-tab-solution {
                flex: 0 0 100%;
                max-width: 100%;
                width: 100%;
            }
            .mitigation-current-solution-row .mitigation-tab-solution textarea,
            .mitigation-current-solution-row .mitigation-tab-solution .form-control,
            .mitigation-current-solution-row .mitigation-tab-solution .mitigation-current-solution-display,
            .mitigation-current-solution-row .mitigation-tab-solution .mce-tinymce,
            .mitigation-current-solution-row .mitigation-tab-solution .tox-tinymce,
            .target-solution-plan-row .mitigation-tab-solution textarea,
            .target-solution-plan-row .mitigation-tab-solution .form-control,
            .target-solution-plan-row .mitigation-tab-solution .mitigation-current-solution-display,
            .target-solution-plan-row .mitigation-tab-solution .mce-tinymce,
            .target-solution-plan-row .mitigation-tab-solution .tox-tinymce {
                width: 100% !important;
                max-width: 100%;
                box-sizing: border-box;
            }
            .mitigation-whatif-below-panel { width: 100%; max-width: 100%; }
            .mitigation-ce-unified-panel .mitigation-current-meta { border-bottom: 1px solid var(--bs-border-color, #dee2e6); text-align: left; }
            .mitigation-current-meta .row > [class*='col-'] { text-align: left; }
            .mitigation-tab-solution { flex: 0 0 auto; width: 100%; max-width: 100%; }
            .mitigation-tab-solution textarea,
            .mitigation-tab-solution .form-control,
            .mitigation-tab-solution .mce-tinymce { width: 100% !important; max-width: 100%; }
            .mitigation-current-solution-row .mitigation-current-solution-display:not(.mitigation-current-solution-display-view),
            .target-solution-plan-row .mitigation-current-solution-display:not(.mitigation-current-solution-display-view) {
                min-height: 233px;
                max-height: 233px;
                overflow-y: auto;
                word-break: normal;
                overflow-wrap: break-word;
                white-space: normal;
                hyphens: none;
                line-height: 1.35;
                padding-top: 0.5rem !important;
                padding-bottom: 0.5rem !important;
            }
            .mitigation-current-solution-display-view {
                min-height: auto;
                max-height: none;
                height: auto;
                overflow-y: visible;
                word-break: normal;
                overflow-wrap: break-word;
                white-space: normal;
                hyphens: none;
                line-height: 1.35;
                padding-top: 0.5rem !important;
                padding-bottom: 0.5rem !important;
            }
            .mitigation-current-solution-row .mitigation-current-solution-display *,
            .target-solution-plan-row .mitigation-current-solution-display * {
                word-break: normal;
                overflow-wrap: break-word;
            }
            .mitigation-current-solution-row .mitigation-current-solution-display p,
            .mitigation-current-solution-row .mitigation-current-solution-display li,
            .target-solution-plan-row .mitigation-current-solution-display p,
            .target-solution-plan-row .mitigation-current-solution-display li {
                margin-top: 0;
                margin-bottom: 0.35em;
                line-height: 1.35;
            }
            .mitigation-current-solution-row .mitigation-current-solution-display > *:last-child,
            .target-solution-plan-row .mitigation-current-solution-display > *:last-child {
                margin-bottom: 0;
            }
            .mitigation-current-solution-row textarea.mitigation-current-solution-field,
            .mitigation-current-solution-row .mitigation-current-solution-field.form-control {
                min-height: 4.5em !important;
                max-height: none !important;
                height: auto !important;
                overflow-y: hidden;
                word-break: normal;
                overflow-wrap: break-word;
                white-space: pre-wrap;
                line-height: 1.35;
                field-sizing: content;
                resize: none;
            }
            .target-solution-plan-row textarea.mitigation-current-solution-field,
            .target-solution-plan-row .mitigation-current-solution-field.form-control {
                min-height: 94px !important;
                max-height: 94px !important;
                word-break: normal;
                overflow-wrap: break-word;
                white-space: pre-wrap;
                line-height: 1.35;
            }
            .mitigation-current-owner-team-row .mitigation-current-solution-display,
            .target-planning-meta-row .mitigation-current-solution-display {
                min-height: auto;
                max-height: none;
                overflow-y: visible;
                white-space: normal;
            }
            /* TinyMCE autoresize sets inline height — never override with height:!important */
            .mitigation-current-solution-row .mitigation-tab-solution .tox-tinymce {
                max-height: none !important;
            }
            .mitigation-tab-solution .tox-tinymce .tox-edit-area { background-color: #f8f9fa !important; }
            .mitigation-tab-likelihood-impact { flex: 0 0 auto; }
            @media (min-width: 768px) {
                .mitigation-tab-grid-row > .mitigation-tab-solution { flex: 0 0 75%; max-width: 75%; }
                .mitigation-tab-grid-row > .mitigation-tab-likelihood-impact { flex: 0 0 25%; max-width: 25%; }
                .target-risk-meta .mitigation-tab-grid-row > .mitigation-tab-solution,
                .target-planning-meta .mitigation-tab-grid-row > .mitigation-tab-solution,
                .current-mitigation-meta .mitigation-tab-grid-row > .mitigation-tab-solution,
                .mitigation-current-solution-row .mitigation-tab-grid-row > .mitigation-tab-solution {
                    flex: 0 0 100%;
                    max-width: 100%;
                    width: 100%;
                }
            }
            .mitigation-tab-likelihood-impact .mitigation-tab-lia-inner {
                display: flex;
                flex-direction: column;
                justify-content: center;
                gap: 0.5rem;
                width: 100%;
            }
            .mitigation-tab-likelihood-impact .mitigation-lia-row {
                display: flex;
                align-items: center;
                justify-content: space-between;
                width: 100%;
                margin-bottom: 0 !important;
                flex-wrap: nowrap;
                gap: 0.35rem;
            }
            .mitigation-tab-likelihood-impact .mitigation-lia-label {
                flex: 0 1 auto;
                flex-shrink: 0;
                white-space: nowrap;
                margin-right: 0 !important;
                text-align: left;
            }
            .mitigation-tab-likelihood-impact .mitigation-lia-field {
                flex: 0 0 auto;
                max-width: 55%;
                text-align: right;
            }
            .mitigation-tab-likelihood-impact .mitigation-lia-field .form-control,
            .mitigation-tab-likelihood-impact .mitigation-lia-field select { width: 100%; max-width: 100%; }
            .lia-level-indicator {
                display: inline-block;
                min-width: 2rem;
                padding: 0.15rem 0.4rem;
                border: 1px solid rgba(0,0,0,.2);
                border-radius: 0.25rem;
                color: #000;
                font-size: 0.8125rem;
                line-height: 1.2;
                font-weight: 600;
                text-align: center;
                white-space: nowrap;
                box-sizing: border-box;
                vertical-align: middle;
            }
            .lia-level-indicator--plain {
                background: transparent !important;
                border-color: #dee2e6;
                font-weight: normal;
                color: #6c757d;
            }
            .ce-lia-pair-sep {
                display: inline-block;
                margin: 0 0.15rem;
                color: #6c757d;
                font-size: 0.75rem;
                vertical-align: middle;
            }
            .risk-flow-lia-inline .lia-level-indicator {
                min-width: 1.75rem;
                padding: 0.1rem 0.3rem;
                font-size: 0.75rem;
            }
            .ce-target-planning-panel .lia-level-indicator {
                min-width: 2rem;
            }
            .ce-score-indicator {
                min-width: 2.25rem;
            }
            .ce-level-indicator {
                min-width: 3.5rem;
                max-width: 6.5rem;
                overflow: hidden;
                text-overflow: ellipsis;
            }
            .ce-tp-compare-score .lia-level-indicator,
            .ce-tp-metric-row dd .lia-level-indicator {
                vertical-align: middle;
            }
            .risk-badge {
                display: inline-block;
                padding: 0.35rem 0.65rem;
                border-radius: 0.35rem;
                font-weight: 700;
                font-size: 0.95rem;
                color: #fff;
            }
            .ce-target-lia-stack { font-size: 0.8125rem; }
            .ce-target-lia-item {
                display: flex;
                align-items: flex-start;
                gap: 0.4rem;
                margin-bottom: 0.35rem;
                line-height: 1.35;
            }
            .ce-target-lia-swatch-col {
                flex: 0 0 14px;
                width: 14px;
                min-width: 14px;
                display: flex;
                flex-direction: column;
                align-items: center;
                justify-content: flex-start;
                padding-top: 0.2rem;
                gap: 2px;
            }
            .ce-target-lia-swatch-col--pair {
                flex-direction: row;
                flex-wrap: wrap;
                justify-content: center;
                gap: 2px;
                padding-top: 0.15rem;
            }
            .ce-target-lia-swatch {
                display: block;
                width: 10px;
                height: 10px;
                min-width: 10px;
                min-height: 10px;
                border-radius: 2px;
                border: 1px solid rgba(0, 0, 0, 0.2);
                box-sizing: border-box;
            }
            .ce-target-lia-body {
                flex: 1 1 auto;
                min-width: 0;
            }
            .ce-target-lia-label { margin-right: 0.2rem; }
            .ce-target-lia-value { font-weight: 500; }
            .ce-layered-calc-details {
                white-space: pre-wrap;
                font-size: 0.8rem;
                background: #f8f9fa;
                border: 1px solid #dee2e6;
                border-radius: 0.25rem;
                padding: 0.5rem 0.75rem;
            }
            .ce-layered-matrix-mini { max-width: 220px; }
            .ce-layered-matrix-cell--active { outline: 2px solid #212529; font-weight: 700; }
            .risk-flow-card {
                border: 1px solid var(--bs-border-color, #dee2e6);
                border-radius: 0.5rem;
                background: #f8f9fa;
                padding: 0.75rem 1rem;
                word-break: normal;
                overflow-wrap: break-word;
                hyphens: none;
            }
            /* Override .risk-details { word-break: break-all } from custom.scss */
            .risk-details .risk-flow-card,
            .risk-details .target-ce-summary-top,
            .risk-details .mitigation-ce-summary-top,
            .risk-details .mitigation-ce-summary-panel,
            .risk-details .mitigation-ce-unified-panel,
            .risk-details .mitigation-ce-unified-table,
            .risk-details .mitigation-ce-unified-table th,
            .risk-details .mitigation-ce-unified-table td,
            .risk-details .ce-target-planning-table,
            .risk-details .treatment-panel,
            .risk-details .treatment-stacked-panels {
                word-break: normal;
                overflow-wrap: break-word;
                hyphens: none;
            }
            .risk-details .risk-flow-card label,
            .risk-details .risk-flow-card .text-muted,
            .risk-details .risk-flow-card .btn {
                overflow-wrap: break-word;
                word-break: normal;
            }
            .risk-flow-score-pill {
                display: inline-block;
                padding: 0.25rem 0.55rem;
                border-radius: 0.35rem;
                font-weight: 700;
                font-size: 0.95rem;
                color: #212529;
                line-height: 1.3;
            }
            .risk-flow-score-pill .risk-flow-score-level {
                font-weight: 600;
                font-size: 0.8rem;
                opacity: 0.95;
            }
            .risk-flow-arrow { font-weight: 700; color: #6c757d; }
            .risk-flow-delta--flat { color: #6c757d; }
            .risk-flow-delta--down { color: #198754; font-weight: 600; }
            .risk-flow-delta--up { color: #dc3545; font-weight: 600; }
            .risk-flow-mini-bar { flex: 0 0 120px; max-width: 140px; min-width: 90px; }
            .risk-flow-mini-bar__track {
                position: relative;
                height: 6px;
                border-radius: 3px;
                background: linear-gradient(90deg, var(--risk-color-low) 0%, var(--risk-color-medium) 50%, var(--risk-color-high) 100%);
                opacity: 0.85;
            }
            .risk-flow-mini-bar__marker {
                position: absolute;
                top: -3px;
                width: 10px;
                height: 12px;
                margin-left: -5px;
                border-radius: 2px;
                border: 1px solid rgba(0,0,0,.25);
                box-sizing: border-box;
            }
            .risk-flow-mini-bar__marker--inh { z-index: 1; opacity: 0.75; }
            .risk-flow-mini-bar__marker--cur { z-index: 2; box-shadow: 0 0 0 2px #fff; }
            .risk-flow-mini-bar__marker--tgt { z-index: 2; box-shadow: 0 0 0 2px #fff; }
            .risk-flow-score-pill--tgt { color: #212529; }
            .risk-flow-chevron {
                display: inline-block;
                transition: transform 0.15s ease;
                width: 0.9em;
                text-align: center;
            }
            .risk-flow-controls-toggle:not(.collapsed) .risk-flow-chevron,
            .risk-flow-explain-toggle:not(.collapsed) .risk-flow-chevron,
            .risk-flow-editor-toggle:not(.collapsed) .risk-flow-chevron,
            .risk-flow-whatif-toggle:not(.collapsed) .risk-flow-chevron,
            .risk-flow-intel-toggle:not(.collapsed) .risk-flow-chevron {
                transform: rotate(90deg);
            }
            .ce-audit-timeline-scroll {
                overflow-x: auto;
                -webkit-overflow-scrolling: touch;
            }
            .ce-audit-timeline-table {
                min-width: 72rem;
                table-layout: fixed;
                width: max-content;
            }
            .ce-audit-timeline-table th,
            .ce-audit-timeline-table td {
                vertical-align: top;
                font-size: 11px;
            }
            .ce-audit-timeline-table .ce-audit-col-control,
            .ce-audit-timeline-table .ce-audit-col-evidence {
                width: 14rem;
                min-width: 14rem;
                max-width: 14rem;
                word-break: normal;
                overflow-wrap: break-word;
                hyphens: none;
            }
            .ce-audit-timeline-table .ce-audit-col-ce {
                width: 6.5rem;
                min-width: 6.5rem;
            }
            .ce-audit-timeline-table .ce-audit-col-reason {
                width: 9rem;
                min-width: 9rem;
            }
            .ce-audit-timeline-table .ce-audit-col-basis {
                width: 10rem;
                min-width: 10rem;
                word-break: normal;
                overflow-wrap: break-word;
                hyphens: none;
            }
            .ce-audit-timeline-table .ce-audit-col-user {
                width: 8rem;
                min-width: 8rem;
            }
            .ce-audit-timeline-table .ce-audit-col-date {
                width: 9.5rem;
                min-width: 9.5rem;
            }
            .risk-flow-whatif-wrap .collapse,
            .risk-flow-intel-wrap .collapse,
            .risk-flow-editor-wrap .collapse { padding-top: 0.5rem; }
            .risk-flow-panel-body,
            .ce-intel-panel-body {
                text-align: left;
            }
            .risk-flow-editor-wrap .risk-flow-editor-toggle,
            .risk-flow-whatif-wrap .risk-flow-whatif-toggle {
                border-bottom-left-radius: 0;
                border-bottom-right-radius: 0;
            }
            .risk-flow-editor-wrap .risk-flow-editor-toggle:not(.collapsed),
            .risk-flow-whatif-wrap .risk-flow-whatif-toggle:not(.collapsed) {
                border-bottom-color: transparent;
            }
            /*
             * Mitigation + Target Risk tabs — uniform compact vertical rhythm.
             * Flex gap replaces Bootstrap mt-2/mb-3 on individual wrappers.
             */
            .mitigation-stacked-panels,
            .treatment-stacked-panels {
                display: flex;
                flex-direction: column;
                gap: 0.375rem;
            }
            .mitigation-stacked-panels > .mitigation-panel,
            .mitigation-stacked-panels > .treatment-decision-intel,
            .mitigation-stacked-panels > .mitigation-whatif-below-panel,
            .mitigation-stacked-panels > .ce-intelligence-panels,
            .treatment-stacked-panels > .treatment-panel,
            .treatment-stacked-panels > .treatment-decision-intel,
            .treatment-stacked-panels > .ce-intelligence-panels {
                margin-top: 0 !important;
                margin-bottom: 0 !important;
            }
            #mitigation-risk {
                display: flex;
                flex-direction: column;
                gap: 0.375rem;
            }
            #mitigation-risk > .mitigation-ce-summary-top,
            #mitigation-risk > #mitigation-controls,
            #mitigation-controls .mitigation-ce-unified-panel,
            #mitigation-controls .risk-flow-editor-wrap,
            #mitigation-controls .risk-flow-intel-wrap,
            .mitigation-stacked-panels .mitigation-whatif-below-panel .risk-flow-whatif-wrap,
            .mitigation-stacked-panels .treatment-decision-intel > .risk-flow-intel-wrap {
                margin-top: 0 !important;
                margin-bottom: 0 !important;
            }
            #treatment-controls-scope {
                display: flex;
                flex-direction: column;
                gap: 0.375rem;
            }
            #treatment-controls-scope > .risk-flow-editor-wrap,
            #treatment-controls-scope > .ce-target-plan-rec-row,
            #treatment-controls-scope .ce-target-planning-panel-wrap .risk-flow-editor-wrap,
            #treatment-controls-scope .risk-flow-editor-wrap,
            #treatment-controls-scope .risk-flow-intel-wrap {
                margin-top: 0 !important;
                margin-bottom: 0 !important;
            }
            #treatment-controls-scope > .ce-target-plan-rec-row > [class*='col-'] > .risk-flow-editor-wrap {
                margin-top: 0 !important;
                margin-bottom: 0 !important;
            }
            .ce-intelligence-panels {
                display: flex;
                flex-direction: column;
                gap: 0.375rem;
                margin-top: 0.375rem;
            }
            .mitigation-stacked-panels > .ce-intelligence-panels,
            .treatment-stacked-panels > .ce-intelligence-panels {
                margin-top: 0 !important;
            }
            .ce-intelligence-panels > .risk-flow-intel-wrap {
                margin-top: 0 !important;
                margin-bottom: 0 !important;
            }
            .risk-flow-panel-body > .ce-intelligence-panels {
                margin-top: 0.375rem;
            }
            .treatment-decision-intel > .risk-flow-intel-wrap {
                margin-top: 0 !important;
                margin-bottom: 0 !important;
            }
            .risk-flow-top-controls,
            .risk-flow-top-controls-list { width: 100%; }
            .risk-flow-top-controls-list { font-size: 0.8125rem; }
            .risk-flow-top-control-item { width: 100%; }
            .risk-flow-top-control-name {
                flex: 1 1 auto;
                min-width: 0;
                white-space: normal;
                word-break: normal;
                overflow-wrap: break-word;
                hyphens: none;
                line-height: 1.35;
            }
            .risk-flow-top-control-eff {
                flex: 0 0 auto;
                min-width: 2.75rem;
                text-align: right;
                padding-top: 0.05rem;
            }
            .risk-flow-editor-wrap .accordion-button.risk-flow-editor-toggle {
                font-size: 0.875rem;
                padding: 0.35rem 0.75rem;
            }
            .risk-flow-editor-wrap .accordion-button.risk-flow-editor-toggle:not(.collapsed) .risk-flow-chevron {
                transform: rotate(90deg);
            }
            .mitigation-ce-readonly-panel .mitigation-ce-input,
            .mitigation-ce-readonly-panel .mitigation-ce-level-select,
            .mitigation-ce-readonly-panel .mitigation-ce-basis-l,
            .mitigation-ce-readonly-panel .mitigation-ce-basis-i,
            .mitigation-ce-readonly-panel .mitigation-ce-high-justification,
            .mitigation-ce-readonly-panel .mitigation-ce-scalar-sync {
                pointer-events: none;
            }
            .mitigation-ce-readonly-notice .fa-lock {
                opacity: 0.75;
            }
            .ce-target-planning-panel-wrap { margin-top: 0.5rem; }
            .ce-target-planning-table tr.ce-target-row--current td {
                background-color: rgba(108, 117, 125, 0.06);
            }
            .ce-target-planning-table tr.ce-target-row--target td {
                background-color: rgba(13, 110, 253, 0.04);
            }
            /* Planned CE table: Control + CE (L/I) column widths */
            .ce-target-planning-table th.mitigation-ce-col-control,
            .ce-target-planning-table td.mitigation-ce-col-control {
                min-width: 24rem;
                width: 28%;
                max-width: 40rem;
                word-break: normal;
                overflow-wrap: break-word;
                hyphens: none;
            }
            .ce-target-planning-table th.mitigation-ce-col-ce,
            .ce-target-planning-table td.mitigation-ce-col-ce {
                min-width: 7rem;
                width: 6%;
                white-space: nowrap;
                word-break: normal;
            }
            .ce-target-planning-table .mitigation-ce-input {
                max-width: 56px;
            }
            .ce-target-planning-table .mitigation-ce-level-select {
                max-width: 110px;
                white-space: nowrap;
            }
            .ce-target-planning-table td,
            .ce-target-planning-table th {
                word-break: normal;
                overflow-wrap: break-word;
                hyphens: none;
            }
            .ce-target-layer-divider td {
                font-size: 0.75rem;
                letter-spacing: 0.02em;
            }
            .risk-flow-card__split { margin-top: 0.25rem; }
            /* Uniform gap between Explain Summary / Target Gap / Target Risk Decision */
            .risk-flow-card > .collapsed-block {
                margin-top: 0.5rem;
            }
            .risk-flow-card > .collapsed-block .risk-flow-intel-wrap,
            .risk-flow-card > .collapsed-block .risk-flow-editor-wrap {
                margin-top: 0 !important;
                margin-bottom: 0 !important;
            }
            .risk-flow-card__split > [class*='col-'] {
                display: flex;
                flex-direction: column;
                min-width: 0;
            }
            .risk-flow-card__split .risk-flow-card__controls { flex: 1 1 auto; }
            .risk-flow-controls-toggle,
            .risk-flow-explain-toggle,
            .risk-flow-lia-toggle,
            .risk-flow-card__subline,
            .risk-flow-explain-body,
            .mitigation-ce-summary-panel .text-muted.small,
            .mitigation-ce-summary-panel .card-body,
            .ce-contribution-breakdown th,
            .ce-contribution-breakdown td {
                word-break: normal;
                overflow-wrap: break-word;
                hyphens: none;
            }
            .risk-flow-controls-toggle,
            .risk-flow-explain-toggle,
            .risk-flow-lia-toggle {
                white-space: normal;
            }
            .risk-flow-card__split .risk-flow-agg-line {
                display: block;
                margin-left: 0 !important;
                margin-top: 0.25rem;
            }
            .risk-flow-explain-body.font-monospace {
                white-space: pre-wrap;
                word-break: normal;
                overflow-wrap: break-word;
            }
            .risk-flow-explain-panel,
            .risk-flow-lia-panel { min-height: 100%; min-width: 0; max-width: 100%; }
            .risk-flow-lia-line--row {
                row-gap: 0.35rem;
            }
            .risk-flow-lia-line--row .risk-flow-lia-likelihood select,
            .risk-flow-lia-line--row .risk-flow-lia-impact select {
                width: 100%;
            }
            .risk-flow-lia-panel--edit select {
                font-size: 0.875rem;
                padding: 0.2rem 1.75rem 0.2rem 0.5rem;
            }
            .risk-flow-lia-panel--edit textarea {
                font-size: 0.875rem;
            }
            .risk-flow-lia-toggle { cursor: default; }
            .risk-flow-lia-body,
            .risk-flow-lia-line {
                font-size: inherit;
                line-height: inherit;
            }
            .risk-flow-explain-body {
                max-height: none;
                overflow-y: visible;
                overflow-x: hidden;
                min-width: 0;
            }
            .ce-explain-detail {
                max-height: 360px;
                overflow-y: auto;
                font-size: 0.8125rem;
            }
            .ras-dashboard {
                font-family: system-ui, -apple-system, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif;
                font-size: 0.875rem;
                line-height: 1.45;
                color: #1f2937;
                min-width: 0;
                max-width: 100%;
                width: 100%;
            }
            .view-score-explain-row,
            .view-score-explain,
            .view-score-explain-summary,
            .view-score-explain .ce-explain-summary-panel,
            .view-score-explain .ce-explain-summary-body,
            .view-score-explain .ras-dashboard,
            .view-score-explain .ras-top-split {
                width: 100%;
                max-width: 100%;
                box-sizing: border-box;
            }
            .ce-explain-summary-panel {
                width: 100%;
                max-width: 100%;
            }
            .ce-target-explain-summary-panel {
                width: 100%;
                max-width: 100%;
            }
            .ce-explain-summary-body .ras-dashboard,
            .ce-target-explain-summary-body .ras-dashboard {
                margin-bottom: 0;
            }
            .ce-explain-summary-divider {
                border: 0;
                border-top: 1px solid #e5e7eb;
                opacity: 1;
            }
            .risk-flow-card .ce-target-explain-summary-panel,
            .risk-flow-card .ce-target-explain-summary-body,
            .risk-flow-card .ce-intel-panel--target-explain-summary,
            .risk-flow-card .ce-current-risk-explain-panel {
                width: 100%;
                max-width: 100%;
            }
            .risk-flow-card .risk-flow-explain-panel,
            .risk-flow-card .risk-flow-explain-body,
            .risk-flow-card .ras-dashboard,
            .risk-flow-card .ras-top-split {
                width: 100%;
                max-width: 100%;
            }
            .ras-dashboard__title {
                font-size: 0.9375rem;
                font-weight: 600;
                margin: 0 0 0.75rem;
                color: #111827;
            }
            .ras-section-label {
                font-size: 0.8125rem;
                font-weight: 600;
                color: #6b7280;
                text-transform: uppercase;
                letter-spacing: 0.04em;
                margin: 1rem 0 0.5rem;
            }
            .ras-section-label--inline {
                margin: 0 0 0.35rem;
                width: 100%;
                text-align: center;
            }
            .ras-top-split {
                display: grid;
                grid-template-columns: minmax(0, 48fr) minmax(0, 50fr);
                gap: 0.4rem;
                align-items: stretch;
                min-width: 0;
                max-width: 100%;
                width: 100%;
                box-sizing: border-box;
            }
            .ras-top-split--3col {
                grid-template-columns: minmax(0, 35fr) minmax(0, 30fr) minmax(0, 45fr);
            }
            .ras-top-split__risks,
            .ras-top-split__controls,
            .ras-top-split__changes {
                min-width: 0;
                max-width: 100%;
                display: flex;
                flex-direction: column;
                align-items: stretch;
                justify-content: flex-start;
                text-align: center;
                overflow: hidden;
            }
            .ras-top-split__risks {
                justify-content: flex-start;
            }
            .ras-top-split--3col .ras-compare-bridge__label {
                display: none;
            }
            .ras-top-split--3col .ras-compare-bridge {
                min-width: 1.25rem;
            }
            .ras-top-split__risks .ras-compare-row {
                flex: 1 1 auto;
                min-height: 0;
            }
            .ras-compare-row {
                display: flex;
                align-items: stretch;
                justify-content: center;
                gap: 0.35rem;
                width: 100%;
            }
            .ras-compare-row--compact .ras-compare-bridge {
                min-width: 1.25rem;
                padding: 0;
                align-self: center;
            }
            .ras-risk-card {
                flex: 1 1 0;
                min-width: 0;
                background: #fff;
                border: 1px solid #e5e7eb;
                border-radius: 16px;
                box-shadow: 0 1px 3px rgba(15, 23, 42, 0.06), 0 1px 2px rgba(15, 23, 42, 0.04);
                padding: 1rem 1.1rem;
                text-align: center;
            }
            /* Explain calculation: dark fill for Inherent/Current info columns */
            .ras-risk-card--inherent,
            .ras-risk-card--current {
                background:rgb(234, 234, 234);
                border-color:rgb(234, 234, 234);
            }
            .ras-risk-card--inherent .ras-risk-card__title,
            .ras-risk-card--current .ras-risk-card__title {
                color:rgb(0, 0, 0);
            }
            .ras-risk-card--inherent .ras-risk-card__subtitle,
            .ras-risk-card--current .ras-risk-card__subtitle,
            .ras-risk-card--inherent .ras-risk-card__formula,
            .ras-risk-card--current .ras-risk-card__formula {
                color:rgb(0, 0, 0);
            }
            .ras-risk-card--compact {
                padding: 0.45rem 0.4rem;
                border-radius: 10px;
                align-self: stretch;
                flex: 1 1 0;
                height: 100%;
                min-height: 0;
                display: flex;
                flex-direction: column;
                justify-content: center;
                gap: 0.15rem;
            }
            .ras-risk-card__head { margin-bottom: 0.25rem; }
            .ras-risk-card--compact .ras-risk-card__head { margin-bottom: 0; }
            .ras-risk-card__title {
                font-size: 0.9375rem;
                font-weight: 600;
                color: #111827;
            }
            .ras-risk-card--compact .ras-risk-card__title {
                font-size: 0.6875rem;
            }
            .ras-risk-card__subtitle {
                font-size: 0.75rem;
                color: #9ca3af;
                margin-top: 0.1rem;
            }
            .ras-risk-card--compact .ras-risk-card__subtitle {
                font-size: 0.5625rem;
            }
            .ras-risk-card__score {
                font-size: 2.5rem;
                font-weight: 700;
                line-height: 1.1;
                margin: 0.35rem 0 0.25rem;
            }
            .ras-risk-card--compact .ras-risk-card__score {
                font-size: 1.5rem;
                margin: 0;
            }
            .ras-risk-card__badge-wrap { margin-bottom: 0.35rem; }
            .ras-risk-card--compact .ras-risk-card__badge-wrap { margin-bottom: 0; }
            .ras-level-badge {
                display: inline-block;
                padding: 0.2rem 0.55rem;
                border-radius: 5.6px;
                font-size: 0.6875rem;
                font-weight: 600;
                line-height: 1.3;
                border: 1px solid rgba(0, 0, 0, 0.08);
                max-width: 100%;
                overflow: hidden;
                text-overflow: ellipsis;
                white-space: nowrap;
                vertical-align: middle;
            }
            .ras-level-badge--muted {
                color: #6b7280;
                background: #f3f4f6;
                border-color: #e5e7eb;
            }
            .ras-risk-card__formula {
                font-size: 0.8125rem;
                color: #6b7280;
            }
            .ras-risk-card--compact .ras-risk-card__formula {
                font-size: 0.625rem;
                margin-bottom: 0;
            }
            .ras-risk-card--compact .ras-level-badge {
                font-size: 0.625rem;
                padding: 0.12rem 0.4rem;
            }
            .ras-compare-bridge {
                flex: 0 0 auto;
                display: flex;
                flex-direction: column;
                align-items: center;
                justify-content: center;
                gap: 0.25rem;
                padding: 0 0.15rem;
                color: #9ca3af;
                min-width: 3.5rem;
            }
            .ras-compare-bridge__icon {
                font-size: 1.25rem;
                color: #6b7280;
            }
            .ras-compare-row--compact .ras-compare-bridge__icon {
                font-size: 1rem;
            }
            .ras-compare-bridge__label {
                font-size: 0.6875rem;
                font-weight: 600;
                text-transform: uppercase;
                letter-spacing: 0.04em;
            }
            .ras-compare-row--compact .ras-compare-bridge__label {
                font-size: 0.5625rem;
            }
            .ras-kpi-list,
            .ras-control-list {
                display: flex;
                flex-direction: column;
                gap: 0.3rem;
                width: 100%;
                max-width: 100%;
                min-width: 0;
                flex: 1 1 auto;
                box-sizing: border-box;
                overflow: hidden;
            }
            .ras-kpi-list > .ras-kpi-card,
            .ras-control-list > .ras-control-metric {
                width: 100%;
                min-width: 0;
            }
            .ras-kpi-grid {
                display: grid;
                grid-template-columns: repeat(4, minmax(0, 1fr));
                gap: 0.65rem;
            }
            .ras-kpi-card__value .ras-level-badge {
                font-size: 0.5625rem;
                padding: 0.1rem 0.28rem;
                border-radius: 5.6px;
                max-width: none;
                overflow: visible;
                text-overflow: clip;
                white-space: nowrap;
            }
            .ras-kpi-arrow {
                color: #9ca3af;
                font-size: 0.6875rem;
                margin: 0 0.05rem;
            }
            .ras-control-metric {
                display: grid;
                grid-template-columns: minmax(0, 1fr) minmax(0, 1.2fr);
                align-items: center;
                column-gap: 0.3rem;
                min-width: 0;
                max-width: 100%;
                box-sizing: border-box;
                background: #fff;
                border: 1px solid #e5e7eb;
                border-radius: 10px;
                padding: 0.35rem 0.4rem;
                box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04);
                text-align: left;
            }
            .ras-control-metric__label {
                min-width: 0;
            }
            .ras-control-metric__title-row {
                display: flex;
                align-items: flex-start;
                gap: 0.3rem;
            }
            .ras-control-metric__icon {
                color: #9ca3af;
                font-size: 0.6875rem;
                line-height: 1.2;
                flex-shrink: 0;
                margin-top: 0.05rem;
            }
            .ras-control-metric__title {
                font-size: 0.5625rem;
                font-weight: 600;
                color: #9ca3af;
                text-transform: uppercase;
                letter-spacing: 0.02em;
                line-height: 1.2;
            }
            .ras-control-metric__slider {
                min-width: 0;
            }
            .ras-control-mini-bar {
                display: flex;
                align-items: center;
                gap: 0.3rem;
                width: 100%;
                min-width: 0;
            }
            .ras-control-mini-bar .risk-flow-mini-bar--control {
                flex: 1 1 auto;
                max-width: none;
                min-width: 0;
            }
            .ras-control-mini-bar__pct {
                font-size: 0.625rem;
                font-weight: 700;
                color: #111827;
                min-width: 2.35rem;
                text-align: right;
                white-space: nowrap;
                flex: 0 0 auto;
            }
            .ras-kpi-card {
                display: grid;
                grid-template-columns: minmax(3.75rem, 26%) minmax(0, 1fr) minmax(0, 1fr);
                align-items: center;
                column-gap: 0.3rem;
                min-width: 0;
                max-width: 100%;
                box-sizing: border-box;
                background: #fff;
                border: 1px solid #e5e7eb;
                border-radius: 10px;
                padding: 0.35rem 0.4rem;
                box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04);
                text-align: left;
            }
            .ras-kpi-card__label {
                grid-column: 1;
                min-width: 0;
                display: flex;
                align-items: center;
            }
            .ras-kpi-card__title-row {
                display: flex;
                align-items: center;
                gap: 0.35rem;
            }
            .ras-kpi-card__icon {
                color: #9ca3af;
                font-size: 0.75rem;
                line-height: 1;
                flex-shrink: 0;
            }
            .ras-kpi-card__title {
                font-size: 0.625rem;
                font-weight: 600;
                color: #9ca3af;
                text-transform: uppercase;
                letter-spacing: 0.02em;
                line-height: 1.2;
            }
            .ras-kpi-card__value {
                grid-column: 2;
                font-size: 0.8125rem;
                font-weight: 700;
                color: #111827;
                display: flex;
                flex-wrap: wrap;
                align-items: center;
                justify-content: center;
                gap: 0.1rem;
                line-height: 1.25;
                min-width: 0;
                text-align: center;
            }
            .ras-kpi-card__change {
                grid-column: 3;
                font-size: 0.625rem;
                font-weight: 500;
                display: flex;
                align-items: center;
                justify-content: flex-end;
                gap: 0.2rem;
                text-align: right;
                line-height: 1.25;
                min-width: 0;
            }
            .ras-kpi-card__change span {
                min-width: 0;
                overflow-wrap: anywhere;
            }
            .ras-kpi-card__value--compact {
                font-size: 0.8125rem;
                font-weight: 600;
                line-height: 1.3;
            }
            .ras-change--improved, .ras-td--improved { color: #15803d; }
            .ras-change--worse, .ras-td--worse { color: #dc2626; }
            .ras-change--flat { color: #9ca3af; }
            .ras-change--neutral { color: #6b7280; }
            .ras-table-wrap {
                margin-top: 1rem;
                border: 1px solid #e5e7eb;
                border-radius: 12px;
                overflow: hidden;
                box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04);
            }
            .ras-compare-table {
                margin-bottom: 0;
                font-size: 0.8125rem;
            }
            .ras-compare-table thead th {
                background: #f9fafb;
                color: #6b7280;
                font-weight: 600;
                font-size: 0.6875rem;
                text-transform: uppercase;
                letter-spacing: 0.03em;
                border-bottom: 1px solid #e5e7eb;
            }
            .ras-compare-table tbody th {
                font-weight: 600;
                color: #374151;
                background: #fff;
            }
            .ras-compare-table td,
            .ras-compare-table th {
                padding: 0.55rem 0.75rem;
                vertical-align: middle;
            }
            @media (max-width: 991.98px) {
                .ras-top-split,
                .ras-top-split--3col {
                    grid-template-columns: 1fr;
                }
                .ras-top-split__risks,
                .ras-top-split__controls,
                .ras-top-split__changes {
                    max-width: 100%;
                }
            }
            @media (max-width: 767.98px) {
                .ras-compare-row {
                    flex-direction: column;
                    align-items: stretch;
                }
                .ras-compare-bridge {
                    flex-direction: row;
                    padding: 0.25rem 0;
                }
                .ras-compare-bridge__icon { transform: rotate(90deg); }
            }
            @media (max-width: 575.98px) {
                .ras-kpi-card {
                    grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
                    row-gap: 0.35rem;
                }
                .ras-control-metric {
                    grid-template-columns: 1fr;
                    row-gap: 0.2rem;
                }
                .ras-control-mini-bar__pct {
                    min-width: 2rem;
                }
                .ras-kpi-card__label {
                    grid-column: 1;
                    grid-row: 1;
                }
                .ras-kpi-card__value {
                    grid-column: 2;
                    grid-row: 1;
                    justify-content: flex-end;
                    text-align: right;
                }
                .ras-kpi-card__change {
                    grid-column: 1 / -1;
                    grid-row: 2;
                    justify-content: flex-start;
                    text-align: left;
                }
                .ras-risk-card--compact .ras-risk-card__score { font-size: 1.35rem; }
            }
            @media (max-width: 767.98px) {
                .risk-flow-card__split .risk-flow-explain-panel,
                .risk-flow-card__split .risk-flow-lia-panel { margin-top: 0.5rem; }
            }
        </style>
    ";
}

function display_mitigation_ce_unified_script(): void
{
    global $lang;

    static $once = false;
    if ($once) {
        return;
    }
    $once = true;
    require_once realpath(__DIR__ . '/control_quick_create.php');
    $ver = defined('APP_VERSION') ? APP_VERSION : '1';
    $src = defined('BASE_URL') ? (BASE_URL . '/js/simplerisk/pages/mitigation_ce.js') : '/js/simplerisk/pages/mitigation_ce.js';
    $src .= '?v=' . rawurlencode($ver);
    echo "<script>window.MITIGATION_CE_SCALE=" . json_encode(ce_scale_get_definitions(), JSON_UNESCAPED_UNICODE) . ";";
    echo "window.CE_LIA_INDICATOR_COLORS=" . ce_lia_indicator_colors_json() . ";";
    echo "window.CE_SCORE_CELL_COLORS=" . ce_score_cell_colors_json() . ";";
    echo "window.MITIGATION_CE_USES_DE=" . (ce_risk_mode_uses_de() ? 'true' : 'false') . ";";
    if (!function_exists('control_lifecycle_enabled')) {
        require_once realpath(__DIR__ . '/control_lifecycle.php');
    }
    echo "window.CONTROL_LIFECYCLE_ENABLED=" . (control_lifecycle_enabled() ? 'true' : 'false') . ";";
    echo "window.MITIGATION_CE_LANG=" . json_encode([
        'deZeroNoEffect' => ce_mitigation_de_zero_warning_text(),
        'deZeroAssessmentOnly' => ce_mitigation_de_zero_assessment_label(),
        'deZeroTooltip' => ce_mitigation_de_zero_tooltip_text(),
        'deZeroCeInformational' => $lang['CEDeZeroCeInformational'] ?? 'CE shown for reference only — not counted as effectiveness',
        'deZeroCeReferenceFormat' => $lang['CEDeZeroCeReferenceFormat'] ?? 'L %1$s%% · I %2$s%% (reference)',
        'highCeJustification' => $lang['CEScaleHighCeJustification'] ?? 'Justification required for CE > 70% without evidence',
        'ceChangeModalRequired' => $lang['CEChangeModalRequired'] ?? 'Please complete all required fields before saving.',
        'ceBasisRequired' => $lang['CEBasisRequired'] ?? 'Assessment basis for likelihood and impact is required.',
        'computedExplain' => $lang['MitigationCeComputedExplain']
            ?? "Control Effectiveness is computed from:\nDesign (DE) × Operational (OCE)\nusing complementary probability model",
        'deStrongOceWeak' => $lang['CEDeStrongOceWeak'] ?? 'Design strong but operation weak',
        'deWeakOceStrong' => $lang['CEDeWeakOceStrong'] ?? 'Operation high but design weak (unstable control)',
        'status' => [
            'ok' => $lang['MitigationCeStatusOk'] ?? 'Assessed',
            'de_zero' => $lang['MitigationCeStatusDeZero'] ?? 'No Effect',
            'exceeds' => $lang['MitigationCeStatusExceeds'] ?? 'OCE > DE',
            'gap' => $lang['MitigationCeStatusGap'] ?? 'Large gap',
            'stale' => $lang['MitigationCeStatusStale'] ?? 'Stale (>12 mo)',
            'justification' => $lang['MitigationCeStatusJustification'] ?? 'Evidence required',
            'unassessed' => $lang['MitigationCeStatusUnassessed'] ?? 'Unassessed',
        ],
        'controlQuickCreateCan' => function_exists('control_quick_create_user_can') ? control_quick_create_user_can() : false,
        'controlQuickCreateNetworkError' => $lang['ControlQuickCreateFailed'] ?? 'Could not create control.',
        'ceSuggestHintLabel' => $lang['CeSuggestHintLabel'] ?? 'Suggested based on historical data and control profile',
        'ceSuggestConfidence' => $lang['CeSuggestConfidence'] ?? 'Confidence: %1%',
        'ceSuggestApplyFailed' => $lang['CeSuggestApplyFailed'] ?? 'Could not load CE suggestion.',
        'controlLifecycleCreated' => $lang['ControlLifecycleCreated'] ?? 'Control created',
        'controlLifecycleNotEffective' => $lang['ControlLifecycleNotEffectiveYet'] ?? 'Not effective yet',
        'controlLifecycleNoCeImpact' => $lang['ControlLifecycleNoCeImpact'] ?? 'OCE not set → no risk reduction',
        'controlLifecycleSetOce' => $lang['ControlLifecycleSetOce'] ?? 'Set OCE',
        'controlLifecycleCompleteControl' => $lang['ControlLifecycleCompleteControl'] ?? 'Complete Control',
        'controlLifecycleUseSuggestedOce' => $lang['ControlLifecycleUseSuggestedOce'] ?? 'Use suggested effectiveness?',
        'controlLifecycleDeOptional' => $lang['ControlLifecycleDeOptional'] ?? 'Optional — complete in Governance later',
    ], JSON_UNESCAPED_UNICODE) . ";";
    if (!function_exists('ce_list_change_reasons')) {
        require_once realpath(__DIR__ . '/ce_governance.php');
    }
    echo "window.CE_CHANGE_REASONS=" . json_encode(
        function_exists('ce_list_change_reasons') ? ce_list_change_reasons() : [],
        JSON_UNESCAPED_UNICODE
    ) . ";</script>";
    if (function_exists('ce_governance_emit_change_modal_once')) {
        ce_governance_emit_change_modal_once();
    }
    if (function_exists('control_quick_create_render_modal_once')) {
        control_quick_create_render_modal_once();
    }
    echo "<script src='" . htmlspecialchars($src, ENT_QUOTES, 'UTF-8') . "'></script>";
    $scenario_src = defined('BASE_URL') ? (BASE_URL . '/js/simplerisk/pages/risk_scenarios_v2.js') : '/js/simplerisk/pages/risk_scenarios_v2.js';
    $scenario_src .= '?v=' . rawurlencode($ver);
    echo "<script src='" . htmlspecialchars($scenario_src, ENT_QUOTES, 'UTF-8') . "'></script>";
    $sens_src = defined('BASE_URL') ? (BASE_URL . '/js/simplerisk/pages/risk_sensitivity_v2.js') : '/js/simplerisk/pages/risk_sensitivity_v2.js';
    $sens_src .= '?v=' . rawurlencode($ver);
    echo "<script src='" . htmlspecialchars($sens_src, ENT_QUOTES, 'UTF-8') . "'></script>";
    $opt_src = defined('BASE_URL') ? (BASE_URL . '/js/simplerisk/pages/risk_optimizer_v2.js') : '/js/simplerisk/pages/risk_optimizer_v2.js';
    $opt_src .= '?v=' . rawurlencode($ver);
    echo "<script src='" . htmlspecialchars($opt_src, ENT_QUOTES, 'UTF-8') . "'></script>";
    if (!function_exists('ce_optimizer_emit_script_once')) {
        require_once realpath(__DIR__ . '/../modules/ce_optimizer/ce_optimizer_ui.php');
    }
    ce_optimizer_emit_script_once();
    if (function_exists('ce_hydration_emit_script_once')) {
        ce_hydration_emit_script_once();
    }
    $scoring_src = defined('BASE_URL') ? (BASE_URL . '/js/simplerisk/pages/ce_scoring.js') : '/js/simplerisk/pages/ce_scoring.js';
    $scoring_src .= '?v=' . rawurlencode($ver);
    echo "<script src='" . htmlspecialchars($scoring_src, ENT_QUOTES, 'UTF-8') . "'></script>";
    echo "<script>window.CE_PANEL_AUDIT_ENABLED=" . (function_exists('ce_panel_audit_enabled') && ce_panel_audit_enabled() ? 'true' : 'false') . ";";
    echo "window.CE_PANEL_AUDIT_RECOVERY=" . (function_exists('ce_panel_audit_enabled') && ce_panel_audit_enabled() ? 'true' : 'false') . ";</script>";
    if (function_exists('ce_panel_audit_emit_script_once')) {
        require_once realpath(__DIR__ . '/ce_panel_audit.php');
        ce_panel_audit_emit_script_once();
    }
}

require_once realpath(__DIR__ . '/ce_target_planning_controls.php');
