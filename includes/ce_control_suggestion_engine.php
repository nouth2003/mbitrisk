<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once realpath(__DIR__ . '/functions_control_maturity.php');
require_once realpath(__DIR__ . '/ce_design_operating.php');
require_once realpath(__DIR__ . '/ce_scale.php');

const CE_SUGGEST_HIST_MIN_SAMPLE = 5;
const CE_SUGGEST_HIST_BLEND = 0.4;
const CE_SUGGEST_BASE_BLEND = 0.6;

/**
 * Smart CE suggestion engine enabled (default on).
 */
function ce_suggest_engine_enabled(): bool
{
    if (!function_exists('get_setting')) {
        return true;
    }
    $v = get_setting('ce_smart_suggest_enabled');
    if ($v === null || $v === '') {
        return true;
    }

    return $v === '1' || $v === 'true' || $v === 'yes';
}

/**
 * Clamp OCE fraction to [0, max_de].
 */
function ce_suggest_clamp(float $value, float $max_de): float
{
    $max_de = max(0.0, min(1.0, $max_de));

    return max(0.0, min($max_de, round($value, 4)));
}

/**
 * Resolve scalar + split DE for a control.
 *
 * @return array{de: float, de_l: float, de_i: float}
 */
function ce_suggest_resolve_de(int $control_id, string $status = 'current'): array
{
    $de_l = 0.0;
    $de_i = 0.0;
    $de = 0.0;

    if ($control_id > 0 && function_exists('ce_design_get_control_li_fractions')) {
        $li = ce_design_get_control_li_fractions($control_id);
        $de_l = (float) ($li['de_l'] ?? 0.0);
        $de_i = (float) ($li['de_i'] ?? 0.0);
        $de = max($de_l, $de_i, (float) ($li['legacy'] ?? 0.0));
    }

    if ($de <= 1e-6) {
        $de = $status === 'planned'
            ? ce_design_get_target_percent($control_id)
            : ce_design_get_control_percent($control_id);
        if ($de <= 1e-6) {
            $de = 0.5;
        }
        $de_l = $de;
        $de_i = $de;
    }

    return [
        'de' => max(0.0, min(1.0, $de)),
        'de_l' => max(0.0, min(1.0, $de_l > 1e-6 ? $de_l : $de)),
        'de_i' => max(0.0, min(1.0, $de_i > 1e-6 ? $de_i : $de)),
    ];
}

/**
 * @return array{
 *   control_type: string[],
 *   control_class: string,
 *   control_family: string
 * }
 */
function ce_suggest_load_control_metadata(int $control_id): array
{
    $meta = [
        'control_type' => [],
        'control_class' => '',
        'control_family' => '',
    ];

    if ($control_id <= 0) {
        return $meta;
    }

    $control = get_framework_control_by_id($control_id);
    if ($control === []) {
        return $meta;
    }

    $meta['control_class'] = get_control_class($control_id);
    $meta['control_family'] = trim((string) ($control['family_short_name'] ?? ''));

    if (!empty($control['control_type_ids']) && function_exists('get_name_by_value')) {
        foreach (explode(',', (string) $control['control_type_ids']) as $type_id) {
            $type_id = (int) trim($type_id);
            if ($type_id <= 0) {
                continue;
            }
            $name = get_name_by_value('control_type', $type_id);
            if ($name !== '') {
                $meta['control_type'][] = strtolower(trim($name));
            }
        }
    }

    return $meta;
}

/**
 * Historical OCE aggregates for a catalog control (all risks, current status).
 *
 * @return array{avg_CE_L: float, avg_CE_I: float, std_dev_L: float, std_dev_I: float, sample_size: int}
 */
function ce_suggest_load_historical_ce(int $control_id): array
{
    $empty = [
        'avg_CE_L' => 0.0,
        'avg_CE_I' => 0.0,
        'std_dev_L' => 0.0,
        'std_dev_I' => 0.0,
        'sample_size' => 0,
    ];

    if ($control_id <= 0 || !function_exists('table_exists') || !table_exists('risk_control_effectiveness')) {
        return $empty;
    }

    $db = db_open();
    $stmt = $db->prepare("
        SELECT
            AVG(rce.effectiveness_likelihood) AS avg_l,
            AVG(rce.effectiveness_impact) AS avg_i,
            STDDEV(rce.effectiveness_likelihood) AS std_l,
            STDDEV(rce.effectiveness_impact) AS std_i,
            COUNT(*) AS sample_size
        FROM risk_control_effectiveness rce
        INNER JOIN risks r ON r.id = rce.risk_id
        WHERE rce.control_id = :control_id AND rce.status = 'current'
    ");
    $stmt->bindValue(':control_id', $control_id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    if (!$row || (int) ($row['sample_size'] ?? 0) <= 0) {
        return $empty;
    }

    return [
        'avg_CE_L' => max(0.0, min(1.0, (float) ($row['avg_l'] ?? 0.0))),
        'avg_CE_I' => max(0.0, min(1.0, (float) ($row['avg_i'] ?? 0.0))),
        'std_dev_L' => max(0.0, (float) ($row['std_l'] ?? 0.0)),
        'std_dev_I' => max(0.0, (float) ($row['std_i'] ?? 0.0)),
        'sample_size' => (int) ($row['sample_size'] ?? 0),
    ];
}

/**
 * Risk context for suggestion adjustments.
 *
 * @return array{
 *   risk_category: string,
 *   asset_type: string,
 *   team_id: int,
 *   category_id: int
 * }
 */
function ce_suggest_load_risk_context(int $internal_risk_id): array
{
    $ctx = [
        'risk_category' => '',
        'asset_type' => '',
        'team_id' => 0,
        'category_id' => 0,
    ];

    if ($internal_risk_id <= 0) {
        return $ctx;
    }

    if (!function_exists('ce_assistant_load_risk_context')) {
        require_once realpath(__DIR__ . '/ce_risk_assistant.php');
    }
    $assistant = ce_assistant_load_risk_context($internal_risk_id);
    $ctx['asset_type'] = strtolower(trim((string) ($assistant['asset_type'] ?? '')));

    if (function_exists('field_exists_in_table') && field_exists_in_table('category', 'risks')) {
        $db = db_open();
        $stmt = $db->prepare('SELECT category FROM risks WHERE id = :id LIMIT 1');
        $stmt->bindValue(':id', $internal_risk_id, PDO::PARAM_INT);
        $stmt->execute();
        $cat_raw = $stmt->fetchColumn();
        db_close($db);
        $ctx['category_id'] = is_numeric($cat_raw) ? (int) $cat_raw : 0;
        if ($ctx['category_id'] > 0 && function_exists('get_name_by_value')) {
            $ctx['risk_category'] = strtolower(trim((string) get_name_by_value('category', $ctx['category_id'])));
        }
    }

    if ($ctx['risk_category'] === '' && !empty($assistant['category'])) {
        $ctx['risk_category'] = strtolower(trim((string) $assistant['category']));
    }

    if (function_exists('field_exists_in_table') && field_exists_in_table('team', 'risks')) {
        $db = db_open();
        $stmt = $db->prepare('SELECT team FROM risks WHERE id = :id LIMIT 1');
        $stmt->bindValue(':id', $internal_risk_id, PDO::PARAM_INT);
        $stmt->execute();
        $team_raw = $stmt->fetchColumn();
        db_close($db);
        $ctx['team_id'] = is_numeric($team_raw) ? (int) $team_raw : 0;
    }

    return $ctx;
}

/**
 * Control-type heuristic boosts (applied before historical blend).
 *
 * @param string[] $control_types
 * @return array{boost_l: float, boost_i: float, labels: string[]}
 */
function ce_suggest_type_heuristic(array $control_types, string $control_class): array
{
    $boost_l = 0.0;
    $boost_i = 0.0;
    $labels = [];
    $types = array_map('strtolower', $control_types);
    $class = strtolower(trim($control_class));

    if (in_array('preventive', $types, true) || str_contains($class, 'technical')) {
        $boost_l += 0.1;
        $labels[] = 'preventive_type_boost_l';
    }
    if (in_array('detective', $types, true)) {
        $boost_i += 0.1;
        $labels[] = 'detective_type_boost_i';
    }
    if (in_array('corrective', $types, true)) {
        $boost_i += 0.05;
        $labels[] = 'corrective_type_boost_i';
    }
    if (in_array('deterrent', $types, true)) {
        $boost_l += 0.05;
        $labels[] = 'deterrent_type_boost_l';
    }
    if ($class === 'management') {
        $boost_i += 0.05;
        $labels[] = 'management_class_boost_i';
    } elseif ($class === 'operational') {
        $boost_l += 0.03;
        $boost_i += 0.03;
        $labels[] = 'operational_class_boost';
    }

    return ['boost_l' => $boost_l, 'boost_i' => $boost_i, 'labels' => $labels];
}

/**
 * @param array<string, mixed> $risk_ctx
 * @return array{adj_l: float, adj_i: float, labels: string[]}
 */
function ce_suggest_context_adjustment(array $risk_ctx): array
{
    $adj_l = 0.0;
    $adj_i = 0.0;
    $labels = [];
    $category = strtolower(trim((string) ($risk_ctx['risk_category'] ?? '')));
    $asset = strtolower(trim((string) ($risk_ctx['asset_type'] ?? '')));

    if ($category !== '' && (
        str_contains($category, 'it security')
        || str_contains($category, 'information security')
        || str_contains($category, 'cyber')
    )) {
        $adj_l += 0.05;
        $labels[] = 'it_security_category';
    }

    if ($asset !== '' && (
        str_contains($asset, 'manual')
        || str_contains($asset, 'manual_process')
        || str_contains($asset, 'paper')
    )) {
        $adj_l -= 0.1;
        $adj_i -= 0.05;
        $labels[] = 'manual_process_asset';
    }

    return ['adj_l' => $adj_l, 'adj_i' => $adj_i, 'labels' => $labels];
}

/**
 * Build human-readable explanation lines.
 *
 * @param string[] $type_labels
 * @param string[] $context_labels
 */
function ce_suggest_build_explanation(
    bool $used_history,
    int $sample_size,
    array $type_labels,
    array $context_labels
): array {
    global $lang;

    $lines = [];
    $lines[] = $lang['CeSuggestExplainDe'] ?? 'Based on Design Effectiveness (DE)';

    if ($type_labels !== []) {
        $lines[] = $lang['CeSuggestExplainType'] ?? 'Adjusted for control type profile';
    }
    if ($used_history) {
        $lines[] = str_replace(
            '%1',
            (string) $sample_size,
            $lang['CeSuggestExplainHistory'] ?? 'Blended with historical performance (%1 samples)'
        );
    }
    if ($context_labels !== []) {
        $lines[] = $lang['CeSuggestExplainContext'] ?? 'Adjusted for risk context';
    }

    return $lines;
}

/**
 * Core suggestion: OCE_L / OCE_I fractions (0–1).
 *
 * @return array{
 *   CE_L: float,
 *   CE_I: float,
 *   suggested_CE_L: float,
 *   suggested_CE_I: float,
 *   confidence: float,
 *   explanation: string[],
 *   source: string,
 *   de: float,
 *   de_l: float,
 *   de_i: float,
 *   historical_sample_size: int
 * }
 */
function ce_suggest_oce_for_control(int $control_id, int $internal_risk_id, string $status = 'current'): array
{
    $status = ($status === 'planned') ? 'planned' : 'current';
    $de_info = ce_suggest_resolve_de($control_id, $status);
    $de = $de_info['de'];
    $de_l = $de_info['de_l'];
    $de_i = $de_info['de_i'];

    $base_l = $de_l;
    $base_i = $de_i;

    $meta = ce_suggest_load_control_metadata($control_id);
    $type_adj = ce_suggest_type_heuristic($meta['control_type'], $meta['control_class']);
    $base_l += $type_adj['boost_l'];
    $base_i += $type_adj['boost_i'];

    $history = ce_suggest_load_historical_ce($control_id);
    $used_history = $history['sample_size'] >= CE_SUGGEST_HIST_MIN_SAMPLE;
    if ($used_history) {
        $oce_l = CE_SUGGEST_BASE_BLEND * $base_l + CE_SUGGEST_HIST_BLEND * $history['avg_CE_L'];
        $oce_i = CE_SUGGEST_BASE_BLEND * $base_i + CE_SUGGEST_HIST_BLEND * $history['avg_CE_I'];
    } else {
        $oce_l = $base_l;
        $oce_i = $base_i;
    }

    $risk_ctx = ce_suggest_load_risk_context($internal_risk_id);
    $ctx_adj = ce_suggest_context_adjustment($risk_ctx);
    $oce_l += $ctx_adj['adj_l'];
    $oce_i += $ctx_adj['adj_i'];

    $oce_l = ce_suggest_clamp($oce_l, $de_l);
    $oce_i = ce_suggest_clamp($oce_i, $de_i);

    $confidence = 0.45;
    if ($de > 1e-6) {
        $confidence += 0.15;
    }
    if ($type_adj['labels'] !== []) {
        $confidence += 0.1;
    }
    if ($used_history) {
        $confidence += min(0.25, 0.05 * ($history['sample_size'] - CE_SUGGEST_HIST_MIN_SAMPLE + 1));
    }
    if ($ctx_adj['labels'] !== []) {
        $confidence += 0.05;
    }
    $confidence = round(min(0.95, max(0.35, $confidence)), 2);

    $explanation = ce_suggest_build_explanation(
        $used_history,
        $history['sample_size'],
        $type_adj['labels'],
        $ctx_adj['labels']
    );

    return [
        'CE_L' => $oce_l,
        'CE_I' => $oce_i,
        'suggested_CE_L' => $oce_l,
        'suggested_CE_I' => $oce_i,
        'confidence' => $confidence,
        'explanation' => $explanation,
        'source' => 'smart_engine',
        'de' => $de,
        'de_l' => $de_l,
        'de_i' => $de_i,
        'historical_sample_size' => $history['sample_size'],
    ];
}

/**
 * Fallback DE-only pair when engine disabled or fails.
 *
 * @return array{CE_L: float, CE_I: float, confidence: float, source: string, explanation: string[]}
 */
function ce_suggest_fallback_de_only(int $control_id, string $status = 'current'): array
{
    $de_info = ce_suggest_resolve_de($control_id, $status);

    return [
        'CE_L' => $de_info['de_l'],
        'CE_I' => $de_info['de_i'],
        'suggested_CE_L' => $de_info['de_l'],
        'suggested_CE_I' => $de_info['de_i'],
        'confidence' => 0.35,
        'explanation' => ['Based on DE (fallback)'],
        'source' => 'de_fallback',
        'de' => $de_info['de'],
        'de_l' => $de_info['de_l'],
        'de_i' => $de_info['de_i'],
        'historical_sample_size' => 0,
    ];
}

/**
 * Public entry: suggest with engine toggle + safe fallback.
 *
 * @return array<string, mixed>
 */
function ce_suggest_oce(int $control_id, int $internal_risk_id, string $status = 'current'): array
{
    if ($control_id <= 0) {
        return ce_suggest_fallback_de_only($control_id, $status);
    }

    try {
        if (ce_suggest_engine_enabled()) {
            return ce_suggest_oce_for_control($control_id, $internal_risk_id, $status);
        }
    } catch (Throwable $e) {
        error_log('ce_suggest_oce: ' . $e->getMessage());
    }

    return ce_suggest_fallback_de_only($control_id, $status);
}

/**
 * Persist confidence after smart seed (optional column).
 */
function ce_suggest_update_row_confidence(int $internal_risk_id, int $control_id, string $status, float $confidence): void
{
    if ($internal_risk_id <= 0 || $control_id <= 0) {
        return;
    }
    if (!function_exists('field_exists_in_table') || !field_exists_in_table('ce_confidence', 'risk_control_effectiveness')) {
        return;
    }

    $status = ($status === 'planned') ? 'planned' : 'current';
    $cmGuard = (function_exists('field_exists_in_table') && field_exists_in_table('cm_risk_control_assessment_id', 'risk_control_effectiveness'))
        ? ' AND cm_risk_control_assessment_id IS NULL'
        : '';
    $db = db_open();
    $stmt = $db->prepare("
        UPDATE risk_control_effectiveness
        SET ce_confidence = :conf, updated_at = CURRENT_TIMESTAMP
        WHERE risk_id = :risk_id AND control_id = :control_id AND status = :status{$cmGuard}
    ");
    $stmt->bindValue(':conf', max(0.0, min(1.0, $confidence)));
    $stmt->bindValue(':risk_id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->bindValue(':control_id', $control_id, PDO::PARAM_INT);
    $stmt->bindValue(':status', $status, PDO::PARAM_STR);
    $stmt->execute();
    db_close($db);
}

/**
 * POST /api/controls/suggest_ce
 */
function controlSuggestCeResponse(): void
{
    global $lang;

    header('Content-Type: application/json; charset=utf-8');

    if (!is_authenticated() || !has_permission('plan_mitigations')) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'forbidden']);
        exit;
    }

    $raw = file_get_contents('php://input');
    $body = json_decode($raw !== false ? $raw : '', true);
    if (!is_array($body)) {
        $body = $_POST;
    }

    $control_id = (int) ($body['control_id'] ?? 0);
    $risk_id = (int) ($body['risk_id'] ?? $body['risk_display_id'] ?? 0);
    $status = (string) ($body['status'] ?? $body['ce_status'] ?? 'current');

    if ($control_id <= 0 || $risk_id <= 0) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => 'validation',
            'message' => $lang['InvalidRequest'] ?? 'control_id and risk_id are required.',
        ]);
        exit;
    }

    $internal_id = get_internal_risk_id($risk_id);
    if ($internal_id <= 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'invalid_risk']);
        exit;
    }

    $result = ce_suggest_oce($control_id, $internal_id, $status);

    echo json_encode(array_merge(['success' => true], $result));
    exit;
}
