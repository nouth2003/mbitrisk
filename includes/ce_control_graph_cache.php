<?php


/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/risk_id_helper.php'));

/**
 * P6.3.7 — request-scoped control relationship graph (eliminate N+1).
 */

function ce_control_graph_enabled(): bool
{
    if (!empty($GLOBALS['ce_control_graph_force'])) {
        return true;
    }
    if (function_exists('get_setting')) {
        $v = get_setting('ce_control_graph_cache_enabled');
        if ($v === '0') {
            return false;
        }
        if ($v === '1') {
            return true;
        }
    }

    return true;
}

function ce_control_graph_reset(): void
{
    $GLOBALS['ce_mitigation_by_display_cache'] = [];
    $GLOBALS['ce_autofill_control_ids_cache'] = [];
    $GLOBALS['ce_control_graph'] = [
        'loaded' => false,
        'controls_by_id' => [],
        'framework_to_controls' => [],
        'mitigation_controls' => [],
        'mitigations_by_id' => [],
        'mitigations_by_risk' => [],
        'mitigations_for_risk' => [],
    ];
    $GLOBALS['ce_control_graph_stats'] = [
        'preload_queries' => 0,
        'controls_count' => 0,
        'mitigation_links' => 0,
        'mitigations_count' => 0,
    ];
}

function ce_control_graph_stats(): array
{
    if (!isset($GLOBALS['ce_control_graph_stats']) || !is_array($GLOBALS['ce_control_graph_stats'])) {
        ce_control_graph_reset();
    }

    return $GLOBALS['ce_control_graph_stats'];
}

function ce_control_graph_ensure(): void
{
    if (!ce_control_graph_enabled()) {
        return;
    }
    if (!empty($GLOBALS['ce_control_graph']['loaded'])) {
        return;
    }
    ce_control_graph_preload();
}

/**
 * Batch-load control graph once per request.
 */
function ce_control_graph_preload(): void
{
    if (!ce_control_graph_enabled()) {
        return;
    }
    if (!empty($GLOBALS['ce_control_graph']['loaded'])) {
        return;
    }

    if (!isset($GLOBALS['ce_control_graph']) || !is_array($GLOBALS['ce_control_graph'])) {
        ce_control_graph_reset();
    }

    $graph = &$GLOBALS['ce_control_graph'];
    if (!isset($GLOBALS['ce_control_graph_stats']) || !is_array($GLOBALS['ce_control_graph_stats'])) {
        ce_control_graph_reset();
    }
    $queries = 0;

    if (!function_exists('table_exists')) {
        $graph['loaded'] = true;

        return;
    }

    $db = db_open();

    if (table_exists('framework_controls')) {
        if (!function_exists('get_framework_controls_compute')) {
            require_once realpath(__DIR__ . '/governance.php');
        }
        foreach (get_framework_controls_compute(false) as $control) {
            $cid = (int) ($control['id'] ?? 0);
            if ($cid > 0) {
                $graph['controls_by_id'][$cid] = $control;
            }
        }
        ++$queries;
        $GLOBALS['ce_control_graph_stats']['controls_count'] = count($graph['controls_by_id']);
    }

    if (table_exists('framework_control_mappings')) {
        $stmt = $db->prepare('SELECT framework, control_id FROM framework_control_mappings');
        $stmt->execute();
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $fw = (int) ($row['framework'] ?? 0);
            $cid = (int) ($row['control_id'] ?? 0);
            if ($fw > 0 && $cid > 0) {
                $graph['framework_to_controls'][$fw][] = $cid;
            }
        }
        ++$queries;
    }

    if (table_exists('mitigation_to_controls')) {
        $stmt = $db->prepare(
            'SELECT mitigation_id, control_id, validation_details, validation_owner, validation_mitigation_percent
             FROM mitigation_to_controls'
        );
        $stmt->execute();
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $mid = (int) ($row['mitigation_id'] ?? 0);
            $cid = (int) ($row['control_id'] ?? 0);
            if ($mid > 0 && $cid > 0) {
                if (!isset($graph['mitigation_controls'][$mid])) {
                    $graph['mitigation_controls'][$mid] = [];
                }
                $graph['mitigation_controls'][$mid][$cid] = $row;
                ++$GLOBALS['ce_control_graph_stats']['mitigation_links'];
            }
        }
        ++$queries;
    }

    if (table_exists('mitigations')) {
        $stmt = $db->prepare('SELECT * FROM mitigations');
        $stmt->execute();
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $mid = (int) ($row['id'] ?? 0);
            $rid = (int) ($row['risk_id'] ?? 0);
            if ($mid > 0) {
                $graph['mitigations_by_id'][$mid] = $row;
            }
            if ($rid > 0) {
                if (!isset($graph['mitigations_for_risk'][$rid])) {
                    $graph['mitigations_for_risk'][$rid] = [];
                }
                $graph['mitigations_for_risk'][$rid][] = $row;
                if (!isset($graph['mitigations_by_risk'][$rid])) {
                    $graph['mitigations_by_risk'][$rid] = $row;
                }
            }
        }
        ++$queries;
        $GLOBALS['ce_control_graph_stats']['mitigations_count'] = count($graph['mitigations_by_id']);
    }

    ce_risk_batch_hydrate_mitigation_from_graph();

    if (function_exists('db_close')) {
        db_close($db);
    }

    $GLOBALS['ce_control_graph_stats']['preload_queries'] = $queries;
    $graph['loaded'] = true;
}

/**
 * Refresh mitigation_to_controls links in the request graph after a save.
 */
function ce_control_graph_refresh_mitigation_controls(int $mitigation_id): void
{
    if ($mitigation_id <= 0) {
        return;
    }

    if (!function_exists('get_risk_id_by_mitigation_id')) {
        return;
    }

    $internal_risk_id = (int) get_risk_id_by_mitigation_id($mitigation_id);
    if ($internal_risk_id > 0) {
        unset($GLOBALS['ce_autofill_control_ids_cache'][$internal_risk_id]);
        if (!function_exists('get_display_risk_id')) {
            require_once realpath(__DIR__ . '/ce_risk_scoring.php');
        }
        unset($GLOBALS['ce_mitigation_by_display_cache'][get_display_risk_id($internal_risk_id)]);
    }

    if (!ce_control_graph_enabled()) {
        return;
    }

    if (empty($GLOBALS['ce_control_graph']['loaded'])) {
        ce_control_graph_ensure();
    }

    $graph = &$GLOBALS['ce_control_graph'];
    unset($graph['mitigation_controls'][$mitigation_id]);

    if (!function_exists('table_exists') || !table_exists('mitigation_to_controls')) {
        return;
    }

    $db = db_open();
    $stmt = $db->prepare(
        'SELECT mitigation_id, control_id, validation_details, validation_owner, validation_mitigation_percent
         FROM mitigation_to_controls WHERE mitigation_id = :mitigation_id'
    );
    $stmt->bindValue(':mitigation_id', $mitigation_id, PDO::PARAM_INT);
    $stmt->execute();
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $cid = (int) ($row['control_id'] ?? 0);
        if ($cid > 0) {
            $graph['mitigation_controls'][$mitigation_id][$cid] = $row;
        }
    }
    db_close($db);
}

/**
 * @param mixed $control_ids
 * @return array<int, array<string, mixed>>
 */
function ce_control_graph_get_framework_controls($control_ids = false): array
{
    if (!ce_control_graph_enabled()) {
        if (!function_exists('get_framework_controls_compute')) {
            require_once realpath(__DIR__ . '/governance.php');
        }

        return get_framework_controls_compute($control_ids);
    }

    ce_control_graph_ensure();
    $by_id = $GLOBALS['ce_control_graph']['controls_by_id'] ?? [];
    if ($by_id === []) {
        return get_framework_controls_compute($control_ids);
    }

    if ($control_ids === false) {
        return array_values($by_id);
    }

    $order = [];
    foreach (explode(',', (string) $control_ids) as $control_id) {
        $control_id = (int) $control_id;
        if ($control_id > 0) {
            $order[] = $control_id;
        }
    }
    if ($order === []) {
        return [];
    }

    $controls = [];
    foreach ($order as $cid) {
        if (isset($by_id[$cid])) {
            $controls[] = $by_id[$cid];
        }
    }

    return $controls;
}

/**
 * @return array<string, mixed>|array{}
 */
function ce_control_graph_get_framework_control(int $control_id): array
{
    if ($control_id <= 0) {
        return [];
    }

    if (!ce_control_graph_enabled()) {
        return ce_control_graph_get_framework_control_compute($control_id);
    }

    ce_control_graph_ensure();
    $row = $GLOBALS['ce_control_graph']['controls_by_id'][$control_id] ?? null;

    return is_array($row) ? $row : [];
}

/**
 * @return array<string, mixed>|array{}
 */
function ce_control_graph_get_framework_control_compute(int $control_id): array
{
    if (!function_exists('get_framework_control_compute')) {
        require_once realpath(__DIR__ . '/governance.php');
    }

    $control = get_framework_control_compute($control_id);

    return is_array($control) ? $control : [];
}

function ce_control_graph_control_exists(int $control_id): bool
{
    if ($control_id <= 0) {
        return false;
    }

    if (!ce_control_graph_enabled()) {
        return ce_control_graph_control_exists_compute($control_id);
    }

    ce_control_graph_ensure();

    if (isset($GLOBALS['ce_control_graph']['controls_by_id'][$control_id])) {
        return true;
    }

    // A control created after the request-scoped graph was loaded (e.g. an
    // implicit placeholder from LI→CE conversion) is not in the cache yet.
    // Fall back to a direct lookup so a fresh control is never rejected.
    return ce_control_graph_control_exists_compute($control_id);
}

function ce_control_graph_control_exists_compute(int $control_id): bool
{
    if ($control_id <= 0 || !function_exists('table_exists') || !table_exists('framework_controls')) {
        return false;
    }

    $db = db_open();
    $stmt = $db->prepare('SELECT id FROM framework_controls WHERE id = :id AND deleted = 0 LIMIT 1');
    $stmt->bindValue(':id', $control_id, PDO::PARAM_INT);
    $stmt->execute();
    $ok = (bool) $stmt->fetchColumn();
    if (function_exists('db_close')) {
        db_close($db);
    }

    return $ok;
}

/**
 * @return int|false
 */
function ce_control_graph_normalize_risk_id(int $risk_id): int
{
    if (risk_is_valid_display_risk_id($risk_id) && function_exists('get_internal_risk_id')) {
        return (int) get_internal_risk_id($risk_id);
    }

    return $risk_id;
}

/**
 * @return array<string, mixed>|null
 */
function ce_control_graph_mitigation_row_for_risk(int $risk_id): ?array
{
    $internal = ce_control_graph_normalize_risk_id($risk_id);
    if ($internal <= 0) {
        return null;
    }

    if (!ce_control_graph_enabled()) {
        return null;
    }

    ce_control_graph_ensure();
    $row = $GLOBALS['ce_control_graph']['mitigations_by_risk'][$internal] ?? null;

    return is_array($row) ? $row : null;
}

/**
 * @return int|false
 */
function ce_control_graph_mitigation_id(int $internal_risk_id)
{
    $internal_risk_id = ce_control_graph_normalize_risk_id($internal_risk_id);
    if ($internal_risk_id <= 0) {
        return false;
    }

    if (!ce_control_graph_enabled()) {
        return false;
    }

    ce_control_graph_ensure();
    $row = $GLOBALS['ce_control_graph']['mitigations_by_risk'][$internal_risk_id] ?? null;
    if (!is_array($row)) {
        return false;
    }
    $id = (int) ($row['id'] ?? 0);

    return $id > 0 ? $id : false;
}

/**
 * @return array<int, int>
 */
function ce_control_graph_controls_for_mitigation(int $mitigation_id): array
{
    if ($mitigation_id <= 0) {
        return [];
    }

    ce_control_graph_ensure();
    $map = $GLOBALS['ce_control_graph']['mitigation_controls'][$mitigation_id] ?? [];
    $ids = [];
    foreach (array_keys($map) as $cid) {
        $cid = (int) $cid;
        if ($cid > 0 && ce_control_graph_control_exists($cid)) {
            $ids[] = $cid;
        }
    }
    sort($ids);

    return $ids;
}

/**
 * @return array<int, int>
 */
function ce_control_graph_controls_for_risk(int $internal_risk_id): array
{
    $internal_risk_id = ce_control_graph_normalize_risk_id($internal_risk_id);
    if ($internal_risk_id <= 0) {
        return [];
    }

    if (!isset($GLOBALS['ce_autofill_control_ids_cache']) || !is_array($GLOBALS['ce_autofill_control_ids_cache'])) {
        $GLOBALS['ce_autofill_control_ids_cache'] = [];
    }
    if (array_key_exists($internal_risk_id, $GLOBALS['ce_autofill_control_ids_cache'])) {
        return $GLOBALS['ce_autofill_control_ids_cache'][$internal_risk_id];
    }

    $mid = ce_control_graph_mitigation_id($internal_risk_id);
    $ids = $mid === false
        ? []
        : array_values(array_unique(ce_control_graph_controls_for_mitigation((int) $mid)));

    $GLOBALS['ce_autofill_control_ids_cache'][$internal_risk_id] = $ids;

    return $ids;
}

/**
 * P6.3.7b — unified mitigation rows for a risk (internal or display id).
 *
 * @return array<int, array<string, mixed>>
 */
function ce_get_mitigations_for_risk(int $risk_id): array
{
    if (!ce_control_graph_enabled()) {
        return ce_get_mitigations_for_risk_compute($risk_id);
    }

    ce_control_graph_ensure();
    $internal = ce_control_graph_normalize_risk_id($risk_id);
    if ($internal <= 0) {
        return [];
    }

    return $GLOBALS['ce_control_graph']['mitigations_for_risk'][$internal] ?? [];
}

/**
 * @return array<int, array<string, mixed>>
 */
function ce_get_mitigations_for_risk_compute(int $risk_id): array
{
    $internal = ce_control_graph_normalize_risk_id($risk_id);
    if ($internal <= 0 || !function_exists('table_exists') || !table_exists('mitigations')) {
        return [];
    }

    $db = db_open();
    $stmt = $db->prepare('SELECT * FROM mitigations WHERE risk_id = :risk_id');
    $stmt->bindValue(':risk_id', $internal, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (function_exists('db_close')) {
        db_close($db);
    }

    return is_array($rows) ? $rows : [];
}

/**
 * True when graph preload completed (risk absent vs present is authoritative).
 */
function ce_control_graph_mitigations_loaded(): bool
{
    return ce_control_graph_enabled() && !empty($GLOBALS['ce_control_graph']['loaded']);
}

/**
 * Build get_mitigation_by_id()-shaped rows from graph (no mitigations table query).
 *
 * @return array<int, array<string, mixed>>|false
 */
function ce_control_graph_mitigation_by_id_rows(int $display_id)
{
    if ($display_id <= 0) {
        return false;
    }

    ce_control_graph_ensure();
    $internal = risk_parse_input_id($display_id);
    if ($internal <= 0) {
        return false;
    }

    $row = $GLOBALS['ce_control_graph']['mitigations_by_risk'][$internal] ?? null;
    if (!is_array($row)) {
        return false;
    }

    $mid = (int) ($row['id'] ?? 0);
    if ($mid <= 0) {
        return false;
    }

    $built = $row;
    $built['mitigation_controls'] = implode(',', ce_control_graph_controls_for_mitigation($mid));
    $built['id'] = $internal;
    $built['mitigation_id'] = $mid;

    if (function_exists('get_name_by_value')) {
        $built['planning_strategy_name'] = get_name_by_value('planning_strategy', (int) ($row['planning_strategy'] ?? 0));
        $built['mitigation_effort_name'] = get_name_by_value('mitigation_effort', (int) ($row['mitigation_effort'] ?? 0));
        $built['current_mitigation_owner_name'] = get_name_by_value('user', (int) ($row['current_mitigation_owner'] ?? 0));
        $built['target_mitigation_owner_name'] = get_name_by_value('user', (int) ($row['target_mitigation_owner'] ?? 0));
        $built['submitted_by_name'] = get_name_by_value('user', (int) ($row['submitted_by'] ?? 0));
    } else {
        $built['planning_strategy_name'] = '';
        $built['mitigation_effort_name'] = '';
        $built['current_mitigation_owner_name'] = '';
        $built['target_mitigation_owner_name'] = '';
        $built['submitted_by_name'] = '';
    }

    $built['mitigation_min_cost'] = '';
    $built['mitigation_max_cost'] = '';
    if (!function_exists('ownership_hydrate_mitigation_row_teams')) {
        require_once realpath(__DIR__ . '/ce_ownership.php');
    }
    ownership_hydrate_mitigation_row_teams($built, $mid);

    return [$built];
}

/**
 * Push graph mitigation ids into ce_risk_batch cache (avoid duplicate SELECT).
 */
function ce_risk_batch_hydrate_mitigation_from_graph(): void
{
    if (!function_exists('ce_risk_batch_enabled') || !ce_risk_batch_enabled()) {
        return;
    }
    if (empty($GLOBALS['ce_control_graph']['loaded'])) {
        return;
    }

    if (!isset($GLOBALS['ce_risk_batch_mitigation']) || !is_array($GLOBALS['ce_risk_batch_mitigation'])) {
        $GLOBALS['ce_risk_batch_mitigation'] = [];
    }

    foreach ($GLOBALS['ce_control_graph']['mitigations_by_risk'] ?? [] as $rid => $row) {
        $rid = (int) $rid;
        $mid = is_array($row) ? (int) ($row['id'] ?? 0) : 0;
        if ($rid > 0 && $mid > 0) {
            $GLOBALS['ce_risk_batch_mitigation'][$rid] = $mid;
            $GLOBALS['ce_risk_batch_mitigation_loaded'][$rid] = true;
        }
    }
}

/**
 * @return array<int, int>
 */
function ce_control_graph_controls_for_framework(int $framework_id): array
{
    if ($framework_id <= 0) {
        return [];
    }

    ce_control_graph_ensure();
    $ids = $GLOBALS['ce_control_graph']['framework_to_controls'][$framework_id] ?? [];

    return array_values(array_unique(array_map('intval', $ids)));
}

/**
 * @return array<string, mixed>|false
 */
function ce_control_graph_mitigation_to_control(int $mitigation_id, int $control_id)
{
    if ($mitigation_id <= 0 || $control_id <= 0) {
        return false;
    }

    if (!ce_control_graph_enabled()) {
        return false;
    }

    ce_control_graph_ensure();

    return $GLOBALS['ce_control_graph']['mitigation_controls'][$mitigation_id][$control_id] ?? false;
}

/**
 * @param array<string, mixed> $report
 * @return array<string, mixed>
 */
function ce_control_graph_merge_profiler_report(array $report): array
{
    if (!ce_control_graph_enabled()) {
        return $report;
    }

    $stats = ce_control_graph_stats();
    $stats['loaded'] = !empty($GLOBALS['ce_control_graph']['loaded']);
    $report['control_graph_stats'] = $stats;

    foreach (['framework_controls', 'mitigations', 'mitigation_to_controls'] as $table) {
        $hits = 0;
        foreach ($report['db_hotspots'] ?? [] as $h) {
            if ((string) ($h['query'] ?? '') === 'select:' . $table) {
                $hits += (int) ($h['count'] ?? 0);
            }
        }
        if ($hits > 1) {
            $report['warnings'][] = 'control_graph: ' . $table . ' queried ' . $hits . '× (expected ≤1 with graph cache)';
        }
    }

    return $report;
}
