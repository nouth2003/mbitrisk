<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once realpath(__DIR__ . '/functions_control_maturity.php');
require_once realpath(__DIR__ . '/ce_risk_scoring.php');
require_once realpath(__DIR__ . '/ce_scale.php');

/** ce_source: copied from catalog design on link. */
const CE_SOURCE_INHERITED = 'inherited';

/** ce_source: user-edited operating / target. */
const CE_SOURCE_MANUAL = 'manual';

/**
 * Design / operating / target model is enabled (default on after upgrade).
 */
function ce_design_model_enabled(): bool
{
    if (!function_exists('get_setting')) {
        return function_exists('field_exists_in_table')
            && field_exists_in_table('ce_design_percent', 'framework_controls');
    }

    $v = get_setting('ce_design_operating_model');

    return $v === null || $v === '' || $v === '1' || $v === 'true';
}

/**
 * Parse Design CE from form/API (0–100 or 0–1). Empty = null.
 */
function ce_parse_design_percent_from_input($value): ?float
{
    if ($value === null || $value === '') {
        return null;
    }
    if (is_string($value) && trim($value) === '') {
        return null;
    }

    $parsed = ce_scale_parse_input($value);
    if (isset($parsed['error'])) {
        return null;
    }

    return max(0.0, min(1.0, (float) $parsed['percent']));
}

/**
 * Resolve design % for catalog save: de_l/de_i, legacy ce_design_percent, or maturity.
 */
function ce_resolve_design_percent_for_control(array $control): float
{
    $from_l = array_key_exists('de_l', $control) ? ce_parse_design_percent_from_input($control['de_l']) : null;
    $from_i = array_key_exists('de_i', $control) ? ce_parse_design_percent_from_input($control['de_i']) : null;
    if ($from_l !== null || $from_i !== null) {
        return max($from_l ?? 0.0, $from_i ?? 0.0);
    }

    $from_input = null;
    if (array_key_exists('ce_design_percent', $control)) {
        $from_input = ce_parse_design_percent_from_input($control['ce_design_percent']);
    }
    if ($from_input !== null) {
        return $from_input;
    }

    $maturity = (int) ($control['control_current_maturity'] ?? 0);

    return normalize_control_maturity($maturity);
}

/**
 * Show DE (L) / DE (I) on governance control form — only via explicit advanced UI toggle.
 */
function ce_design_split_form_enabled(): bool
{
    return false;
}

function ce_design_has_columns(): bool
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    $cached = function_exists('field_exists_in_table')
        && field_exists_in_table('ce_design_percent', 'framework_controls')
        && field_exists_in_table('ce_operating_percent', 'risk_control_effectiveness');

    return $cached;
}

/**
 * Catalog design CE (0–1). Falls back to maturity when design column empty.
 */
function ce_design_get_control_percent(int $control_id): float
{
    if ($control_id <= 0) {
        return 0.0;
    }

    if (!function_exists('ce_should_defer_control_compute')) {
        require_once __DIR__ . '/ce_compute_deferral.php';
    }
    if (ce_should_defer_control_compute()) {
        ce_deferral_record_skip('control_compute');

        return 0.0;
    }

    if (ce_design_has_columns()) {
        if (!function_exists('ce_control_graph_get_framework_control')) {
            require_once __DIR__ . '/ce_control_graph_cache.php';
        }
        if (!empty($GLOBALS['ce_control_graph']['loaded']) && ce_control_graph_enabled()) {
            $row = ce_control_graph_get_framework_control($control_id);
            if ($row !== [] && isset($row['ce_design_percent']) && $row['ce_design_percent'] !== '' && $row['ce_design_percent'] !== null) {
                return max(0.0, min(1.0, (float) $row['ce_design_percent']));
            }
        } else {
            $db = db_open();
            $stmt = $db->prepare(
                'SELECT ce_design_percent FROM framework_controls WHERE id = :id AND deleted = 0 LIMIT 1'
            );
            $stmt->bindValue(':id', $control_id, PDO::PARAM_INT);
            $stmt->execute();
            $val = $stmt->fetchColumn();
            db_close($db);
            if ($val !== false && $val !== null && $val !== '') {
                return max(0.0, min(1.0, (float) $val));
            }
        }
    }

    return get_default_ce_from_control($control_id, 'current');
}

/**
 * Target design from catalog (desired maturity or design %).
 */
function ce_design_get_target_percent(int $control_id): float
{
    if ($control_id <= 0) {
        return 0.0;
    }

    if (ce_design_has_columns()) {
        $has_source = function_exists('field_exists_in_table')
            && field_exists_in_table('source_proposal_id', 'framework_controls');
        $row = null;
        if (!function_exists('ce_control_graph_get_framework_control')) {
            require_once __DIR__ . '/ce_control_graph_cache.php';
        }
        if (!empty($GLOBALS['ce_control_graph']['loaded']) && ce_control_graph_enabled()) {
            $cached = ce_control_graph_get_framework_control($control_id);
            $row = $cached !== [] ? $cached : null;
        } else {
            $db = db_open();
            $sql = $has_source
                ? 'SELECT ce_design_percent, desired_maturity, source_proposal_id FROM framework_controls WHERE id = :id AND deleted = 0 LIMIT 1'
                : 'SELECT ce_design_percent, desired_maturity FROM framework_controls WHERE id = :id AND deleted = 0 LIMIT 1';
            $stmt = $db->prepare($sql);
            $stmt->bindValue(':id', $control_id, PDO::PARAM_INT);
            $stmt->execute();
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            db_close($db);
        }
        if (is_array($row)) {
            $from_proposal = $has_source && (int) ($row['source_proposal_id'] ?? 0) > 0;
            if ($from_proposal) {
                $li = ce_design_get_control_li_fractions($control_id);
                if ($li['de_l'] > 1e-6 || $li['de_i'] > 1e-6) {
                    return max($li['de_l'], $li['de_i']);
                }
            }
            if (!$from_proposal
                && isset($row['desired_maturity'])
                && (int) $row['desired_maturity'] > 0
            ) {
                return normalize_control_maturity((int) $row['desired_maturity']);
            }
            if ($row['ce_design_percent'] !== null && $row['ce_design_percent'] !== '') {
                return max(0.0, min(1.0, (float) $row['ce_design_percent']));
            }
        }
    }

    return get_default_ce_from_control($control_id, 'target');
}

/**
 * @return array{el: float, ei: float, aggregate: float}
 */
function ce_design_li_from_percent(int $control_id, float $percent): array
{
    $percent = max(0.0, min(1.0, $percent));
    $pair = get_default_ce_li_from_control($control_id, 'current');
    if ($percent > 0.0) {
        [$el, $ei] = derive_ce_li($control_id, $percent);
        $pair = ['el' => $el, 'ei' => $ei];
    }

    return [
        'el' => (float) $pair['el'],
        'ei' => (float) $pair['ei'],
        'aggregate' => $percent > 0.0 ? $percent : max((float) $pair['el'], (float) $pair['ei']),
    ];
}

/**
 * Normalize ce_source to inherited | manual | calculated (+ legacy aliases).
 */
function ce_design_normalize_source(?string $source): string
{
    $source = strtolower(trim((string) $source));
    if ($source === CE_SOURCE_INHERITED || $source === 'maturity' || $source === CE_SOURCE_INFERRED) {
        return CE_SOURCE_INHERITED;
    }
    if ($source === CE_SOURCE_MANUAL || $source === CE_SOURCE_MANUAL_LEGACY || $source === CE_SOURCE_MANUAL_PERCENT) {
        return CE_SOURCE_MANUAL;
    }
    if ($source === CE_SOURCE_CALCULATED || $source === CE_SOURCE_MAPPED_FROM_LEVEL) {
        return CE_SOURCE_CALCULATED;
    }

    return $source !== '' ? $source : CE_SOURCE_INHERITED;
}

/**
 * Fraction used for risk math — ONLY operating (stored EL/EI), never catalog design.
 *
 * @param array<string, mixed> $row
 */
function ce_operating_fraction_for_dimension(array $row, string $dimension): float
{
    $key = ($dimension === 'likelihood') ? 'effectiveness_likelihood' : 'effectiveness_impact';
    $frac = isset($row[$key]) ? (float) $row[$key] : 0.0;

    return max(0.0, min(1.0, $frac));
}

/**
 * Controls for scoring: persisted operating / target rows only (no catalog design injection).
 *
 * @return array{current: array<int, array<string, mixed>>, planned: array<int, array<string, mixed>>}
 */
function ce_scoring_resolve_controls(int $internal_risk_id): array
{
    if ($internal_risk_id <= 0) {
        return ['current' => [], 'planned' => []];
    }

    if (!ce_design_model_enabled()) {
        if (!function_exists('ce_hybrid_resolve_controls_for_scoring')) {
            require_once realpath(__DIR__ . '/ce_hybrid_scoring.php');
        }

        return ce_hybrid_resolve_controls_for_scoring($internal_risk_id);
    }

    $loaded = ce_load_control_effectiveness($internal_risk_id);

    return [
        'current' => $loaded['current'],
        'planned' => $loaded['planned'],
    ];
}

/**
 * Seed operating (current) or target (planned) from catalog design when row missing.
 */
function ce_design_seed_row(int $internal_risk_id, int $control_id, string $status): bool
{
    if (!ce_design_model_enabled() || $internal_risk_id <= 0 || $control_id <= 0) {
        return false;
    }

    if (!function_exists('ce_autofill_get_existing_row')) {
        require_once realpath(__DIR__ . '/ce_autofill.php');
    }

    if (ce_autofill_get_existing_row($internal_risk_id, $control_id, $status) !== null) {
        return false;
    }

    $status = ($status === 'planned') ? 'planned' : 'current';
    $el = 0.0;
    $ei = 0.0;
    $aggregate = 0.0;
    $preserve_exact = false;
    $source_l = CE_SOURCE_INHERITED;
    $source_i = CE_SOURCE_INHERITED;
    $used_smart = false;
    $suggestion = null;

    if ($status === 'planned') {
        if (!function_exists('ce_proposal_ce_li_for_control_id')) {
            require_once realpath(__DIR__ . '/control_proposal_engine.php');
        }
        $proposal_li = ce_proposal_ce_li_for_control_id($control_id);
        if ($proposal_li !== null) {
            $el = $proposal_li['el'];
            $ei = $proposal_li['ei'];
            $aggregate = max($el, $ei);
            $preserve_exact = true;
            $source_l = CE_SOURCE_MANUAL_PERCENT;
            $source_i = CE_SOURCE_MANUAL_PERCENT;
        }
    }

    if (!$preserve_exact) {
        if (function_exists('control_lifecycle_enabled') || file_exists(realpath(__DIR__ . '/control_lifecycle.php'))) {
            require_once realpath(__DIR__ . '/control_lifecycle.php');
        }
        if (function_exists('control_lifecycle_enabled') && control_lifecycle_enabled()) {
            // STRICT: never auto-map DE → OCE. Application layer starts at zero.
            $el = 0.0;
            $ei = 0.0;
            $aggregate = 0.0;
            $source_l = defined('CL_RCE_SOURCE_MANUAL') ? CL_RCE_SOURCE_MANUAL : CE_SOURCE_MANUAL;
            $source_i = $source_l;
        } else {
            if (function_exists('ce_suggest_engine_enabled') || file_exists(realpath(__DIR__ . '/ce_control_suggestion_engine.php'))) {
                require_once realpath(__DIR__ . '/ce_control_suggestion_engine.php');
                if (ce_suggest_engine_enabled()) {
                    $suggestion = ce_suggest_oce($control_id, $internal_risk_id, $status);
                    if (($suggestion['source'] ?? '') === 'smart_engine') {
                        $el = (float) $suggestion['CE_L'];
                        $ei = (float) $suggestion['CE_I'];
                        $aggregate = max($el, $ei);
                        $source_l = CE_SOURCE_INFERRED;
                        $source_i = CE_SOURCE_INFERRED;
                        $used_smart = true;
                    }
                }
            }

            if (!$used_smart) {
                $catalog_li = ce_design_get_control_li_fractions($control_id);
                if ($catalog_li['de_l'] > 1e-6 || $catalog_li['de_i'] > 1e-6) {
                    $el = $catalog_li['de_l'];
                    $ei = $catalog_li['de_i'];
                    $aggregate = max($el, $ei);
                } else {
                    $percent = $status === 'planned'
                        ? ce_design_get_target_percent($control_id)
                        : ce_design_get_control_percent($control_id);
                    $li = ce_design_li_from_percent($control_id, $percent);
                    $el = $li['el'];
                    $ei = $li['ei'];
                    $aggregate = $li['aggregate'];
                }
            }
        }
    }

    $seen = [];
    $ok = ce_upsert_control_effectiveness(
        $internal_risk_id,
        $control_id,
        $el,
        $ei,
        $status,
        $seen,
        null,
        null,
        $source_l,
        $source_l,
        $source_i,
        null,
        null,
        null,
        null,
        null,
        null,
        $status === 'current' ? $aggregate : null,
        $status === 'planned' ? $aggregate : null,
        $preserve_exact
    );

    if ($ok && !empty($used_smart) && isset($suggestion['confidence'])) {
        ce_suggest_update_row_confidence(
            $internal_risk_id,
            $control_id,
            $status,
            (float) $suggestion['confidence']
        );
    }

    return $ok;
}

/**
 * Backfill design % on controls from maturity where null.
 */
function ce_design_backfill_catalog(int $batch_limit = 5000): int
{
    if (!ce_design_has_columns()) {
        return 0;
    }

    $db = db_open();
    $stmt = $db->query("
        SELECT id, control_maturity
        FROM framework_controls
        WHERE deleted = 0 AND (ce_design_percent IS NULL OR ce_design_percent = 0)
        LIMIT " . (int) $batch_limit
    );
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $upd = $db->prepare('UPDATE framework_controls SET ce_design_percent = :p WHERE id = :id');
    $n = 0;
    foreach ($rows as $row) {
        $pct = normalize_control_maturity((int) ($row['control_maturity'] ?? 0));
        $upd->bindValue(':p', $pct);
        $upd->bindValue(':id', (int) $row['id'], PDO::PARAM_INT);
        $upd->execute();
        $n++;
    }
    db_close($db);

    return $n;
}

/**
 * After mitigation controls saved: inherit design → operating for new links.
 *
 * @param int[] $control_ids
 */
function ce_design_after_controls_linked(int $internal_risk_id, array $control_ids): void
{
    if (!ce_design_model_enabled() || $internal_risk_id <= 0) {
        return;
    }

    foreach ($control_ids as $control_id) {
        $control_id = (int) $control_id;
        if ($control_id <= 0) {
            continue;
        }
        ce_design_seed_row($internal_risk_id, $control_id, 'current');
        ce_design_seed_row($internal_risk_id, $control_id, 'planned');
    }
}

/**
 * Split design effectiveness columns (DE_L, DE_I) on framework_controls.
 */
function ce_design_has_split_de_columns(): bool
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    $cached = function_exists('field_exists_in_table')
        && field_exists_in_table('de_l', 'framework_controls')
        && field_exists_in_table('de_i', 'framework_controls');

    return $cached;
}

/**
 * Stored DE value (0–100 percent or 0–1 fraction) → 0–1 fraction.
 *
 * @param mixed $value
 */
function ce_design_stored_percent_to_fraction($value): float
{
    if ($value === null || $value === '') {
        return 0.0;
    }

    $v = (float) $value;
    if ($v > 1.0) {
        return max(0.0, min(1.0, $v / 100.0));
    }

    return max(0.0, min(1.0, $v));
}

/**
 * 0–1 fraction → DECIMAL(5,2) percent stored in de_l / de_i.
 */
function ce_design_fraction_to_stored_percent(float $fraction): float
{
    return round(max(0.0, min(1.0, $fraction)) * 100.0, 2);
}

/**
 * Legacy single DE from row (ce_design_percent or catalog lookup).
 *
 * @param array<string, mixed> $row
 */
function ce_design_legacy_fraction_from_row(array $row): float
{
    if (isset($row['ce_design_percent']) && $row['ce_design_percent'] !== null && $row['ce_design_percent'] !== '') {
        return ce_design_stored_percent_to_fraction($row['ce_design_percent']);
    }

    $control_id = (int) ($row['control_id'] ?? $row['id'] ?? 0);
    if ($control_id > 0) {
        return ce_design_get_control_percent($control_id);
    }

    return 0.0;
}

/**
 * Resolve DE_L / DE_I fractions with backward compatibility from legacy ce_design_percent.
 *
 * @param array<string, mixed> $row
 * @return array{de_l: float, de_i: float, legacy: float}
 */
function ce_design_resolve_li_fractions(array $row, int $control_id = 0): array
{
    $de_l = 0.0;
    $de_i = 0.0;

    if (array_key_exists('de_l', $row) && $row['de_l'] !== null && $row['de_l'] !== '') {
        $de_l = ce_design_stored_percent_to_fraction($row['de_l']);
    }
    if (array_key_exists('de_i', $row) && $row['de_i'] !== null && $row['de_i'] !== '') {
        $de_i = ce_design_stored_percent_to_fraction($row['de_i']);
    }

    $has_explicit_split = array_key_exists('de_l', $row) || array_key_exists('de_i', $row);
    if ($de_l <= 1e-6 && $de_i <= 1e-6 && !$has_explicit_split) {
        $legacy = ce_design_legacy_fraction_from_row($row);
        if ($legacy > 1e-6) {
            $de_l = $legacy;
            $de_i = $legacy;
        }
    }

    return ['de_l' => $de_l, 'de_i' => $de_i, 'legacy' => max($de_l, $de_i)];
}

/**
 * @return array{de_l: float, de_i: float, legacy: float}
 */
function ce_design_get_control_li_fractions(int $control_id): array
{
    if ($control_id <= 0) {
        return ['de_l' => 0.0, 'de_i' => 0.0, 'legacy' => 0.0];
    }

    $row = ['control_id' => $control_id];
    if (ce_design_has_split_de_columns()) {
        $db = db_open();
        $stmt = $db->prepare(
            'SELECT de_l, de_i, ce_design_percent FROM framework_controls WHERE id = :id AND deleted = 0 LIMIT 1'
        );
        $stmt->bindValue(':id', $control_id, PDO::PARAM_INT);
        $stmt->execute();
        $db_row = $stmt->fetch(PDO::FETCH_ASSOC);
        db_close($db);
        if (is_array($db_row)) {
            $row = array_merge($row, $db_row);
        }
    } elseif (ce_design_has_columns()) {
        $row['ce_design_percent'] = ce_design_get_control_percent($control_id);
    }

    return ce_design_resolve_li_fractions($row, $control_id);
}

/**
 * Values for catalog save (fractions + stored percents + deprecated legacy column).
 *
 * @param array<string, mixed> $control
 * @return array{
 *   de_l_fraction: float,
 *   de_i_fraction: float,
 *   de_l_percent: float,
 *   de_i_percent: float,
 *   legacy_fraction: float
 * }
 */
function ce_design_resolve_li_for_control_save(array $control): array
{
    if (!function_exists('ce_de_normalize_control_save')) {
        require_once __DIR__ . '/ce_de_model.php';
    }
    $advanced = ce_de_uses_advanced_split($control);
    $control = ce_de_normalize_control_save($control);

    $scalar = ce_de_parse_fraction($control['ce_design_percent'] ?? $control['design_effectiveness'] ?? null);
    if ($scalar === null) {
        $maturity = (int) ($control['control_current_maturity'] ?? 0);
        $scalar = normalize_control_maturity($maturity);
    }

    if (!$advanced) {
        return [
            'de_l_fraction' => $scalar,
            'de_i_fraction' => $scalar,
            'de_l_percent' => ce_design_fraction_to_stored_percent($scalar),
            'de_i_percent' => ce_design_fraction_to_stored_percent($scalar),
            'legacy_fraction' => $scalar,
            'clear_split' => true,
        ];
    }

    $de_l = array_key_exists('de_l', $control) && $control['de_l'] !== null
        ? ce_parse_design_percent_from_input($control['de_l'])
        : $scalar;
    $de_i = array_key_exists('de_i', $control) && $control['de_i'] !== null
        ? ce_parse_design_percent_from_input($control['de_i'])
        : $scalar;
    $de_l = $de_l ?? $scalar;
    $de_i = $de_i ?? $scalar;
    $legacy_frac = $scalar ?? max($de_l, $de_i);

    return [
        'de_l_fraction' => $de_l,
        'de_i_fraction' => $de_i,
        'de_l_percent' => ce_design_fraction_to_stored_percent($de_l),
        'de_i_percent' => ce_design_fraction_to_stored_percent($de_i),
        'legacy_fraction' => max(0.0, min(1.0, $legacy_frac)),
        'clear_split' => false,
    ];
}

/**
 * Persist DE_L, DE_I and deprecated ce_design_percent after control insert/update.
 */
function ce_design_persist_control_save(int $control_id, array $control): void
{
    if ($control_id <= 0 || !ce_design_has_columns()) {
        return;
    }

    $li = ce_design_resolve_li_for_control_save($control);
    $db = db_open();

    if (ce_design_has_split_de_columns()) {
        $stmt = $db->prepare(
            'UPDATE framework_controls SET de_l = :de_l, de_i = :de_i, ce_design_percent = :legacy WHERE id = :id'
        );
        $stmt->bindValue(':de_l', $li['de_l_percent']);
        $stmt->bindValue(':de_i', $li['de_i_percent']);
        $stmt->bindValue(':legacy', $li['legacy_fraction']);
        $stmt->bindValue(':id', $control_id, PDO::PARAM_INT);
        $stmt->execute();
    } else {
        $stmt = $db->prepare('UPDATE framework_controls SET ce_design_percent = :legacy WHERE id = :id');
        $stmt->bindValue(':legacy', $li['legacy_fraction']);
        $stmt->bindValue(':id', $control_id, PDO::PARAM_INT);
        $stmt->execute();
    }

    db_close($db);
}
