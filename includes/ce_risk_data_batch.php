<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * P6.3.6 — request-scoped risk data batch loader (eliminate N+1).
 */

function ce_risk_batch_enabled(): bool
{
    if (!empty($GLOBALS['ce_risk_batch_force'])) {
        return true;
    }
    if (function_exists('get_setting')) {
        $v = get_setting('ce_risk_batch_enabled');
        if ($v === '0') {
            return false;
        }
        if ($v === '1') {
            return true;
        }
    }

    return true;
}

function ce_risk_batch_reset(): void
{
    $GLOBALS['ce_risk_batch_levels'] = null;
    $GLOBALS['ce_risk_batch_levels_by_name'] = null;
    $GLOBALS['ce_risk_batch_ce'] = [];
    $GLOBALS['ce_risk_batch_ce_loaded'] = [];
    $GLOBALS['ce_risk_batch_mitigation'] = [];
    $GLOBALS['ce_risk_batch_mitigation_loaded'] = [];
    $GLOBALS['ce_risk_batch_stats'] = [
        'risk_levels_queries' => 0,
        'ce_batch_loads' => 0,
        'mitigation_batch_loads' => 0,
    ];
}

/**
 * Drop request-scoped CE rows after RCE insert/update/delete so subsequent
 * loads (e.g. sync-controls table HTML) see fresh DB state.
 */
function ce_risk_batch_invalidate_control_effectiveness(?int $internal_risk_id = null): void
{
    if ($internal_risk_id === null || $internal_risk_id <= 0) {
        $GLOBALS['ce_risk_batch_ce'] = [];
        $GLOBALS['ce_risk_batch_ce_loaded'] = [];

        return;
    }

    unset(
        $GLOBALS['ce_risk_batch_ce'][$internal_risk_id],
        $GLOBALS['ce_risk_batch_ce_loaded'][$internal_risk_id]
    );
}

function ce_risk_batch_stats(): array
{
    if (!isset($GLOBALS['ce_risk_batch_stats']) || !is_array($GLOBALS['ce_risk_batch_stats'])) {
        ce_risk_batch_reset();
    }

    return $GLOBALS['ce_risk_batch_stats'];
}

/**
 * @return array<int, array<string, mixed>>
 */
function ce_risk_batch_risk_levels(): array
{
    if (!ce_risk_batch_enabled()) {
        return function_exists('ce_risk_batch_risk_levels_uncached')
            ? ce_risk_batch_risk_levels_uncached()
            : [];
    }

    if (is_array($GLOBALS['ce_risk_batch_levels'] ?? null)) {
        return $GLOBALS['ce_risk_batch_levels'];
    }

    $db = db_open();
    $stmt = $db->prepare('SELECT * FROM `risk_levels` ORDER BY value');
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (function_exists('db_close')) {
        db_close($db);
    }

    $by_name = [];
    foreach ($rows as $row) {
        $name = (string) ($row['name'] ?? '');
        if ($name !== '') {
            $by_name[$name] = $row;
        }
    }

    $GLOBALS['ce_risk_batch_levels'] = $rows;
    $GLOBALS['ce_risk_batch_levels_by_name'] = $by_name;
    $GLOBALS['ce_risk_batch_stats']['risk_levels_queries'] = (int) ($GLOBALS['ce_risk_batch_stats']['risk_levels_queries'] ?? 0) + 1;

    return $rows;
}

/**
 * Uncached loader for fallback when batch disabled.
 *
 * @return array<int, array<string, mixed>>
 */
function ce_risk_batch_risk_levels_uncached(): array
{
    $db = db_open();
    $stmt = $db->prepare('SELECT * FROM `risk_levels` ORDER BY value');
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (function_exists('db_close')) {
        db_close($db);
    }

    return $rows;
}

/**
 * @param mixed $score
 */
function ce_risk_batch_level_by_score($score): string
{
    if ($score === '' || $score === null) {
        return '';
    }
    $score = (float) $score;
    $best = '';
    $bestVal = -1.0;
    foreach (ce_risk_batch_risk_levels() as $level) {
        $val = (float) ($level['value'] ?? 0);
        if ($val <= $score && $val >= $bestVal) {
            $bestVal = $val;
            $best = (string) ($level['name'] ?? '');
        }
    }

    return $best !== '' ? $best : 'Insignificant';
}

/**
 * @param mixed $score
 */
function ce_risk_batch_color_by_score($score): string
{
    if ($score === '' || $score === null) {
        return 'white';
    }
    $score = (float) $score;
    $best = null;
    $bestVal = -1.0;
    foreach (ce_risk_batch_risk_levels() as $level) {
        $val = (float) ($level['value'] ?? 0);
        if ($val <= $score && $val >= $bestVal) {
            $bestVal = $val;
            $best = $level;
        }
    }

    if (!is_array($best) || empty($best['name'])) {
        if (!function_exists('getRiskColor')) {
            require_once realpath(__DIR__ . '/risk_color_config.php');
        }

        return getRiskColor('insignificant');
    }

    if (!function_exists('getRiskColor')) {
        require_once realpath(__DIR__ . '/risk_color_config.php');
    }

    return getRiskColor((string) $best['name']);
}

function ce_risk_batch_color_by_name(string $canonical_name): string
{
    if (!function_exists('getRiskColor')) {
        require_once realpath(__DIR__ . '/risk_color_config.php');
    }

    return getRiskColor($canonical_name);
}

function ce_risk_batch_display_name(string $name): ?string
{
    $var = $name . '_risk';
    if (!empty($GLOBALS[$var])) {
        return (string) $GLOBALS[$var];
    }

    if ($name === 'Insignificant' || $name === '') {
        $GLOBALS[$var] = 'Insignificant';

        return 'Insignificant';
    }

    ce_risk_batch_risk_levels();
    $row = $GLOBALS['ce_risk_batch_levels_by_name'][$name] ?? null;
    $GLOBALS[$var] = isset($row['display_name']) ? (string) $row['display_name'] : null;

    return $GLOBALS[$var];
}

/**
 * Preload CE rows + mitigation ids for internal risk ids (display via risk_get_display_id()).
 *
 * @param array<int, int> $internal_risk_ids
 */
function ce_risk_batch_preload_for_risks(array $internal_risk_ids): void
{
    if (!ce_risk_batch_enabled()) {
        return;
    }

    ce_risk_batch_risk_levels();

    $ids = [];
    foreach ($internal_risk_ids as $id) {
        $id = (int) $id;
        if ($id > 0) {
            $ids[] = $id;
        }
    }
    $ids = array_values(array_unique($ids));
    if ($ids === []) {
        return;
    }

    if (!function_exists('ce_control_graph_preload')) {
        require_once __DIR__ . '/ce_control_graph_cache.php';
    }
    ce_control_graph_preload();

    ce_risk_batch_preload_control_effectiveness($ids);
    ce_risk_batch_preload_mitigation_ids($ids);
}

/**
 * @param array<int, int> $internal_risk_ids
 */
function ce_risk_batch_preload_control_effectiveness(array $internal_risk_ids): void
{
    if ($internal_risk_ids === []) {
        return;
    }
    if (!function_exists('table_exists') || !table_exists('risk_control_effectiveness')) {
        return;
    }

    $pending = [];
    foreach ($internal_risk_ids as $id) {
        $id = (int) $id;
        if ($id > 0 && empty($GLOBALS['ce_risk_batch_ce_loaded'][$id])) {
            $pending[] = $id;
        }
    }
    if ($pending === []) {
        return;
    }

    $db = db_open();
    $select = 'rce.id, rce.risk_id, rce.control_id, rce.effectiveness_likelihood, rce.effectiveness_impact, rce.status';
    $join = '';
    if (table_exists('framework_controls')
        && function_exists('field_exists_in_table')
        && field_exists_in_table('ce_design_percent', 'framework_controls')
    ) {
        $select .= ', fc.ce_design_percent AS design_effectiveness';
        $join = 'LEFT JOIN framework_controls fc ON rce.control_id = fc.id AND (fc.deleted = 0 OR fc.deleted IS NULL)';
    }
    if (function_exists('ce_li_has_split_columns') && ce_li_has_split_columns()) {
        $select .= ', rce.ce_likelihood, rce.ce_impact';
    }
    if (function_exists('field_exists_in_table') && field_exists_in_table('ce_operating_percent', 'risk_control_effectiveness')) {
        $select .= ', rce.ce_operating_percent, rce.ce_target_percent';
    }
    if (function_exists('field_exists_in_table')
        && field_exists_in_table('ce_source', 'risk_control_effectiveness')
        && field_exists_in_table('inferred_from_maturity', 'risk_control_effectiveness')
    ) {
        $select .= ', rce.ce_source, rce.inferred_from_maturity';
    }
    if (function_exists('field_exists_in_table') && field_exists_in_table('ce_confidence', 'risk_control_effectiveness')) {
        $select .= ', rce.ce_confidence';
    }

    $placeholders = implode(',', array_fill(0, count($pending), '?'));
    $stmt = $db->prepare("
        SELECT {$select}
        FROM risk_control_effectiveness rce
        {$join}
        WHERE rce.risk_id IN ({$placeholders})
          AND rce.control_id IS NOT NULL
          AND rce.control_id > 0
        ORDER BY rce.risk_id ASC, rce.id ASC
    ");
    $stmt->execute($pending);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (function_exists('db_close')) {
        db_close($db);
    }

    foreach ($pending as $id) {
        $GLOBALS['ce_risk_batch_ce'][$id] = ['current' => [], 'planned' => []];
        $GLOBALS['ce_risk_batch_ce_loaded'][$id] = true;
    }

    foreach ($rows as $row) {
        if (function_exists('ce_row_apply_legacy_operating_ce')) {
            $row = ce_row_apply_legacy_operating_ce($row);
        }
        $rid = (int) ($row['risk_id'] ?? 0);
        if ($rid <= 0) {
            continue;
        }
        if (empty($GLOBALS['ce_risk_batch_ce'][$rid])) {
            $GLOBALS['ce_risk_batch_ce'][$rid] = ['current' => [], 'planned' => []];
        }
        $status = isset($row['status']) ? (string) $row['status'] : 'current';
        if ($status === 'planned') {
            $GLOBALS['ce_risk_batch_ce'][$rid]['planned'][] = $row;
        } else {
            $GLOBALS['ce_risk_batch_ce'][$rid]['current'][] = $row;
        }
        $GLOBALS['ce_risk_batch_ce_loaded'][$rid] = true;
    }

    $GLOBALS['ce_risk_batch_stats']['ce_batch_loads'] = (int) ($GLOBALS['ce_risk_batch_stats']['ce_batch_loads'] ?? 0) + 1;
}

/**
 * @return array{current: array<int, array<string, mixed>>, planned: array<int, array<string, mixed>>}
 */
function ce_risk_batch_control_effectiveness(int $internal_risk_id): array
{
    $empty = ['current' => [], 'planned' => []];
    if ($internal_risk_id <= 0) {
        return $empty;
    }

    if (!empty($GLOBALS['ce_risk_batch_ce_loaded'][$internal_risk_id])) {
        return $GLOBALS['ce_risk_batch_ce'][$internal_risk_id] ?? $empty;
    }

    ce_risk_batch_preload_control_effectiveness([$internal_risk_id]);

    return $GLOBALS['ce_risk_batch_ce'][$internal_risk_id] ?? $empty;
}

/**
 * @param array<int, int> $internal_risk_ids
 */
function ce_risk_batch_preload_mitigation_ids(array $internal_risk_ids): void
{
    $pending = [];
    foreach ($internal_risk_ids as $id) {
        $id = (int) $id;
        if ($id > 0 && !array_key_exists($id, $GLOBALS['ce_risk_batch_mitigation'] ?? [])) {
            $pending[] = $id;
        }
    }
    if ($pending === []) {
        return;
    }

    if (!function_exists('ce_control_graph_mitigations_loaded')) {
        require_once __DIR__ . '/ce_control_graph_cache.php';
    }
    if (ce_control_graph_enabled()) {
        ce_control_graph_ensure();
        if (ce_control_graph_mitigations_loaded()) {
            foreach ($pending as $id) {
                $mid = ce_control_graph_mitigation_id($id);
                $GLOBALS['ce_risk_batch_mitigation'][$id] = $mid === false ? false : (int) $mid;
                $GLOBALS['ce_risk_batch_mitigation_loaded'][$id] = true;
            }

            return;
        }
    }

    $db = db_open();
    $placeholders = implode(',', array_fill(0, count($pending), '?'));
    $stmt = $db->prepare("SELECT id, risk_id FROM mitigations WHERE risk_id IN ({$placeholders})");
    $stmt->execute($pending);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (function_exists('db_close')) {
        db_close($db);
    }

    foreach ($pending as $id) {
        $GLOBALS['ce_risk_batch_mitigation'][$id] = false;
        $GLOBALS['ce_risk_batch_mitigation_loaded'][$id] = true;
    }
    foreach ($rows as $row) {
        $rid = (int) ($row['risk_id'] ?? 0);
        if ($rid > 0) {
            $GLOBALS['ce_risk_batch_mitigation'][$rid] = (int) ($row['id'] ?? 0);
        }
    }

    $GLOBALS['ce_risk_batch_stats']['mitigation_batch_loads'] = (int) ($GLOBALS['ce_risk_batch_stats']['mitigation_batch_loads'] ?? 0) + 1;
}

/**
 * @return int|false
 */
function ce_risk_batch_mitigation_id(int $internal_risk_id)
{
    if ($internal_risk_id <= 0) {
        return false;
    }
    if (!array_key_exists($internal_risk_id, $GLOBALS['ce_risk_batch_mitigation'] ?? [])) {
        ce_risk_batch_preload_mitigation_ids([$internal_risk_id]);
    }

    $val = $GLOBALS['ce_risk_batch_mitigation'][$internal_risk_id] ?? false;

    return $val === false ? false : (int) $val;
}

/**
 * @param array<string, mixed> $report
 * @return array<string, mixed>
 */
function ce_risk_batch_merge_profiler_report(array $report): array
{
    if (!ce_risk_batch_enabled()) {
        return $report;
    }
    $report['risk_batch_stats'] = ce_risk_batch_stats();

    $risk_levels_hits = 0;
    foreach ($report['db_hotspots'] ?? [] as $h) {
        $q = (string) ($h['query'] ?? '');
        if ($q === 'select:risk_levels') {
            $risk_levels_hits += (int) ($h['count'] ?? 0);
        }
    }
    if ($risk_levels_hits > 2) {
        $report['warnings'][] = 'risk_batch: risk_levels queried ' . $risk_levels_hits . '× (expected ≤2 with batch cache) — check ce_risk_batch_enabled';
    }

    return $report;
}
