<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * P3 — Control Library Normalization (enterprise GRC).
 *
 * Physical SSOT (unchanged — preserves risk scores):
 *   Control Definition  = framework_controls          (global; holds DE)
 *   Control Instance    = risk_control_effectiveness  (per risk; holds OCE)
 *
 * Semantic aliases for analytics / API / docs:
 *   control_definitions     → VIEW over framework_controls
 *   risk_control_instances  → VIEW over risk_control_effectiveness
 *
 * Key principle:
 *   DE = defined once (definition)
 *   OCE = defined per risk (instance)
 *   CE = computed only (never stored)
 */

const CE_P3_DE_CONFLICT_EPS = 0.0001;
const CE_P3_SETTING_ENABLED = 'ce_p3_control_normalization_enabled';

/**
 * Module active when base tables exist (views are optional enhancement).
 */
function ce_p3_normalization_enabled(): bool
{
    if (!function_exists('table_exists')
        || !table_exists('framework_controls')
        || !table_exists('risk_control_effectiveness')
    ) {
        return false;
    }
    if (!function_exists('get_setting')) {
        return true;
    }
    $v = get_setting(CE_P3_SETTING_ENABLED);
    if ($v === null || $v === '' || $v === false) {
        return true;
    }

    return $v === '1';
}

/**
 * Views installed (optional; code works without them).
 */
function ce_p3_views_ready(): bool
{
    return function_exists('table_exists')
        && table_exists('control_definitions')
        && table_exists('risk_control_instances');
}

/**
 * Normalize a control name for match-by-name (trim + fold case).
 */
function ce_p3_normalize_control_name(string $name): string
{
    $name = trim($name);
    if ($name === '') {
        return '';
    }
    if (function_exists('mb_strtolower')) {
        return (string) mb_strtolower($name, 'UTF-8');
    }

    return strtolower($name);
}

/**
 * Fraction compare for DE conflict detection.
 */
function ce_p3_de_values_conflict(?float $existing, ?float $incoming, float $eps = CE_P3_DE_CONFLICT_EPS): bool
{
    if ($incoming === null) {
        return false;
    }
    if ($existing === null) {
        return false;
    }

    return abs($existing - $incoming) > $eps;
}

/**
 * Read current design effectiveness (0–1) for a control definition.
 * Null means "unset" (treated as 0 at compute time — legacy-compatible).
 */
function ce_p3_get_definition_de(int $control_definition_id): ?float
{
    if ($control_definition_id <= 0) {
        return null;
    }
    if (!function_exists('ce_design_get_control_percent')) {
        require_once __DIR__ . '/ce_design_operating.php';
    }
    if (!function_exists('field_exists_in_table')
        || !field_exists_in_table('ce_design_percent', 'framework_controls')
    ) {
        return null;
    }

    $db = db_open();
    $stmt = $db->prepare(
        'SELECT ce_design_percent FROM framework_controls WHERE id = :id AND deleted = 0 LIMIT 1'
    );
    $stmt->bindValue(':id', $control_definition_id, PDO::PARAM_INT);
    $stmt->execute();
    $val = $stmt->fetchColumn();
    db_close($db);

    if ($val === false || $val === null || $val === '') {
        return null;
    }

    return max(0.0, min(1.0, (float) $val));
}

/**
 * Find an existing control definition by short_name / long_name (case-insensitive).
 *
 * @return array{id:int,name:string,design_effectiveness:float|null}|null
 */
function ce_p3_find_definition_by_name(string $name): ?array
{
    $normalized = ce_p3_normalize_control_name($name);
    if ($normalized === '' || !table_exists('framework_controls')) {
        return null;
    }

    $db = db_open();
    $has_de = function_exists('field_exists_in_table')
        && field_exists_in_table('ce_design_percent', 'framework_controls');
    $sql = $has_de
        ? 'SELECT id, short_name, long_name, ce_design_percent FROM framework_controls WHERE deleted = 0 ORDER BY id ASC'
        : 'SELECT id, short_name, long_name FROM framework_controls WHERE deleted = 0 ORDER BY id ASC';
    $stmt = $db->prepare($sql);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    foreach ($rows as $row) {
        $short = ce_p3_normalize_control_name((string) ($row['short_name'] ?? ''));
        $long = ce_p3_normalize_control_name((string) ($row['long_name'] ?? ''));
        if ($short === $normalized || ($long !== '' && $long === $normalized)) {
            $de = null;
            if ($has_de && isset($row['ce_design_percent']) && $row['ce_design_percent'] !== null && $row['ce_design_percent'] !== '') {
                $de = max(0.0, min(1.0, (float) $row['ce_design_percent']));
            }

            return [
                'id' => (int) $row['id'],
                'name' => (string) ($row['short_name'] ?: $row['long_name']),
                'design_effectiveness' => $de,
            ];
        }
    }

    return null;
}

/**
 * Create a global control definition (framework_controls row).
 *
 * @param array{
 *   name?:string,
 *   short_name?:string,
 *   description?:string,
 *   design_effectiveness?:float|null,
 *   de?:float|null,
 *   de_l?:float|null,
 *   de_i?:float|null,
 *   control_owner?:int,
 *   framework_id?:int
 * } $data
 * @return int New definition id (framework_controls.id)
 */
function ce_p3_create_definition(array $data): int
{
    if (!table_exists('framework_controls')) {
        return 0;
    }

    $name = trim((string) ($data['short_name'] ?? $data['name'] ?? ''));
    if ($name === '') {
        return 0;
    }
    $description = (string) ($data['description'] ?? '');
    $owner = (int) ($data['control_owner'] ?? $data['owner'] ?? 0);

    $de = null;
    if (isset($data['design_effectiveness']) && is_numeric($data['design_effectiveness'])) {
        $de = max(0.0, min(1.0, (float) $data['design_effectiveness']));
    } elseif (isset($data['de']) && is_numeric($data['de'])) {
        $de = max(0.0, min(1.0, (float) $data['de']));
    } elseif (isset($data['ce_design_percent']) && is_numeric($data['ce_design_percent'])) {
        $raw = (float) $data['ce_design_percent'];
        $de = ($raw > 1.0 && $raw <= 100.0) ? ($raw / 100.0) : max(0.0, min(1.0, $raw));
    }

    $has_de = function_exists('field_exists_in_table')
        && field_exists_in_table('ce_design_percent', 'framework_controls');

    $db = db_open();
    if ($has_de) {
        $stmt = $db->prepare(
            'INSERT INTO framework_controls
                (short_name, long_name, description, control_owner, control_status, ce_design_percent, deleted)
             VALUES
                (:short_name, :long_name, :description, :owner, 1, :de, 0)'
        );
        $stmt->bindValue(':de', $de);
    } else {
        $stmt = $db->prepare(
            'INSERT INTO framework_controls
                (short_name, long_name, description, control_owner, control_status, deleted)
             VALUES
                (:short_name, :long_name, :description, :owner, 1, 0)'
        );
    }
    $stmt->bindValue(':short_name', $name, PDO::PARAM_STR);
    $stmt->bindValue(':long_name', $name, PDO::PARAM_STR);
    $stmt->bindValue(':description', $description, PDO::PARAM_STR);
    $stmt->bindValue(':owner', $owner > 0 ? $owner : null, $owner > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
    $stmt->execute();
    $id = (int) $db->lastInsertId();
    db_close($db);

    if ($id > 0 && $has_de && ($de !== null || isset($data['de_l']) || isset($data['de_i']))) {
        if (!function_exists('ce_design_persist_control_save')) {
            require_once __DIR__ . '/ce_design_operating.php';
        }
        $payload = [];
        if ($de !== null) {
            $payload['ce_design_percent'] = $de;
        }
        if (isset($data['de_l']) && is_numeric($data['de_l'])) {
            $payload['de_l'] = (float) $data['de_l'];
        }
        if (isset($data['de_i']) && is_numeric($data['de_i'])) {
            $payload['de_i'] = (float) $data['de_i'];
        }
        if ($payload !== []) {
            ce_design_persist_control_save($id, $payload);
        }
    }

    if ($id > 0 && function_exists('update_setting') === false && function_exists('ce_control_graph_reset')) {
        // Intentionally no-op if graph cache helpers differ; soft invalidate below.
    }
    if ($id > 0 && function_exists('ce_control_graph_reset')) {
        require_once __DIR__ . '/ce_control_graph_cache.php';
        ce_control_graph_reset();
    }

    ce_p3_record_id_map($id, $id);

    return $id;
}

/**
 * Resolve definition by name: reuse existing or create new.
 *
 * @return array{id:int, created:bool, reused:bool}
 */
function ce_p3_resolve_definition_by_name(string $name, array $create_data = []): array
{
    $existing = ce_p3_find_definition_by_name($name);
    if ($existing !== null) {
        return [
            'id' => (int) $existing['id'],
            'created' => false,
            'reused' => true,
            'design_effectiveness' => $existing['design_effectiveness'],
        ];
    }

    $payload = array_merge($create_data, [
        'short_name' => $name,
        'name' => $name,
    ]);
    $id = ce_p3_create_definition($payload);

    return [
        'id' => $id,
        'created' => $id > 0,
        'reused' => false,
        'design_effectiveness' => $payload['design_effectiveness'] ?? $payload['de'] ?? null,
    ];
}

/**
 * Apply DE to a definition with conflict policy (Option 1: keep existing, log conflict).
 *
 * @return array{
 *   applied: bool,
 *   conflict: bool,
 *   warning: string|null,
 *   existing: float|null,
 *   incoming: float|null
 * }
 */
function ce_p3_apply_definition_de(
    int $control_definition_id,
    ?float $de,
    ?float $de_l = null,
    ?float $de_i = null,
    bool $force_overwrite = false
): array {
    if ($control_definition_id <= 0) {
        return [
            'applied' => false,
            'conflict' => false,
            'warning' => 'invalid_control_definition_id',
            'existing' => null,
            'incoming' => $de,
        ];
    }
    if ($de === null && $de_l === null && $de_i === null) {
        return [
            'applied' => false,
            'conflict' => false,
            'warning' => null,
            'existing' => null,
            'incoming' => null,
        ];
    }

    if ($de === null && ($de_l !== null || $de_i !== null)) {
        if ($de_l !== null && $de_i !== null) {
            $de = ($de_l + $de_i) / 2.0;
        } else {
            $de = $de_l ?? $de_i;
        }
    }
    if ($de !== null) {
        $de = max(0.0, min(1.0, $de));
    }

    $existing = ce_p3_get_definition_de($control_definition_id);

    // First write wins when empty; conflict when both set and differ.
    if ($existing !== null && ce_p3_de_values_conflict($existing, $de) && !$force_overwrite) {
        $warning = sprintf(
            'DE conflict for control_definition_id=%d: existing=%.4f, incoming=%.4f — kept existing DE',
            $control_definition_id,
            $existing,
            (float) $de
        );
        ce_p3_log_de_conflict($control_definition_id, $existing, (float) $de, $warning);

        return [
            'applied' => false,
            'conflict' => true,
            'warning' => $warning,
            'existing' => $existing,
            'incoming' => $de,
        ];
    }

    if (!function_exists('ce_design_persist_control_save')) {
        require_once __DIR__ . '/ce_design_operating.php';
    }
    $payload = [];
    if ($de_l !== null) {
        $payload['de_l'] = max(0.0, min(1.0, $de_l));
    }
    if ($de_i !== null) {
        $payload['de_i'] = max(0.0, min(1.0, $de_i));
    }
    if ($de !== null) {
        $payload['ce_design_percent'] = $de;
        if (!isset($payload['de_l']) && !isset($payload['de_i'])) {
            // Default mode: do not duplicate scalar into axis columns.
        }
    }
    ce_design_persist_control_save($control_definition_id, $payload);

    return [
        'applied' => true,
        'conflict' => false,
        'warning' => null,
        'existing' => $existing,
        'incoming' => $de,
    ];
}

/**
 * Persist optional conflict log (best-effort; never throws).
 */
function ce_p3_log_de_conflict(int $control_definition_id, float $existing, float $incoming, string $message): void
{
    if (function_exists('write_debug_log')) {
        write_debug_log('[P3 DE conflict] ' . $message);
    }
    if (!function_exists('table_exists') || !table_exists('control_definition_de_conflicts')) {
        return;
    }
    try {
        $db = db_open();
        $stmt = $db->prepare(
            'INSERT INTO control_definition_de_conflicts
                (control_definition_id, existing_de, incoming_de, message, created_at)
             VALUES
                (:cid, :existing, :incoming, :msg, NOW())'
        );
        $stmt->bindValue(':cid', $control_definition_id, PDO::PARAM_INT);
        $stmt->bindValue(':existing', $existing);
        $stmt->bindValue(':incoming', $incoming);
        $stmt->bindValue(':msg', $message, PDO::PARAM_STR);
        $stmt->execute();
        db_close($db);
    } catch (Throwable $e) {
        // Soft-fail: conflict already surfaced via warning return value.
    }
}

/**
 * Identity map (old framework_controls.id → definition id). Kept for migration tooling.
 */
function ce_p3_record_id_map(int $old_control_id, int $definition_id): void
{
    if ($old_control_id <= 0 || $definition_id <= 0) {
        return;
    }
    if (!function_exists('table_exists') || !table_exists('control_definition_id_map')) {
        return;
    }
    try {
        $db = db_open();
        $stmt = $db->prepare(
            'INSERT INTO control_definition_id_map (old_control_id, control_definition_id)
             VALUES (:old, :def)
             ON DUPLICATE KEY UPDATE control_definition_id = VALUES(control_definition_id)'
        );
        $stmt->bindValue(':old', $old_control_id, PDO::PARAM_INT);
        $stmt->bindValue(':def', $definition_id, PDO::PARAM_INT);
        $stmt->execute();
        db_close($db);
    } catch (Throwable $e) {
        // Soft-fail.
    }
}

/**
 * List control definitions (semantic API).
 *
 * @return array<int, array<string, mixed>>
 */
function ce_p3_list_definitions(?string $status = 'active', ?int $limit = 500): array
{
    if (!table_exists('framework_controls')) {
        return [];
    }

    $limit = max(1, min(5000, (int) ($limit ?? 500)));
    $has_de = function_exists('field_exists_in_table')
        && field_exists_in_table('ce_design_percent', 'framework_controls');
    $db = db_open();
    $de_select = $has_de ? 'fc.ce_design_percent AS design_effectiveness' : 'NULL AS design_effectiveness';
    $sql = "SELECT id, short_name AS name, description, control_owner AS owner,
                   {$de_select}, submission_date AS created_at
            FROM framework_controls fc
            WHERE deleted = 0";
    if ($status === 'active' && field_exists_in_table('control_status', 'framework_controls')) {
        $sql .= ' AND control_status = 1';
    }
    $sql .= ' ORDER BY short_name ASC LIMIT ' . $limit;
    $stmt = $db->prepare($sql);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    foreach ($rows as &$row) {
        $row['id'] = (int) ($row['id'] ?? 0);
        $row['owner'] = (int) ($row['owner'] ?? 0);
        if ($row['design_effectiveness'] !== null && $row['design_effectiveness'] !== '') {
            $row['design_effectiveness'] = max(0.0, min(1.0, (float) $row['design_effectiveness']));
        } else {
            $row['design_effectiveness'] = null;
        }
    }
    unset($row);

    return $rows;
}

/**
 * List control instances for a risk (OCE rows + joined definition DE/name).
 *
 * @return array<int, array<string, mixed>>
 */
function ce_p3_list_instances_for_risk(int $internal_risk_id, ?string $status = null): array
{
    if ($internal_risk_id <= 0 || !table_exists('risk_control_effectiveness')) {
        return [];
    }

    $db = db_open();
    $has_de = function_exists('field_exists_in_table')
        && field_exists_in_table('ce_design_percent', 'framework_controls');
    $de_select = $has_de ? 'fc.ce_design_percent AS design_effectiveness' : 'NULL AS design_effectiveness';
    $sql = "
        SELECT
            rce.id,
            rce.risk_id,
            rce.control_id AS control_definition_id,
            rce.status,
            rce.effectiveness_likelihood AS oce_l,
            rce.effectiveness_impact AS oce_i,
            fc.short_name AS control_name,
            {$de_select},
            rce.created_at,
            rce.updated_at
        FROM risk_control_effectiveness rce
        LEFT JOIN framework_controls fc ON fc.id = rce.control_id AND fc.deleted = 0
        WHERE rce.risk_id = :risk_id
          AND rce.control_id IS NOT NULL
          AND rce.control_id > 0
    ";
    if ($status === 'current' || $status === 'planned') {
        $sql .= ' AND rce.status = :status';
    }
    $sql .= ' ORDER BY rce.control_id ASC, rce.status ASC';
    $stmt = $db->prepare($sql);
    $stmt->bindValue(':risk_id', $internal_risk_id, PDO::PARAM_INT);
    if ($status === 'current' || $status === 'planned') {
        $stmt->bindValue(':status', $status, PDO::PARAM_STR);
    }
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    foreach ($rows as &$row) {
        // Phase 2C SEMANTIC LOCK: CE is the stored effectiveness value directly.
        // Design Effectiveness (DE) is informational metadata and is NOT combined
        // into CE (previously 1-(1-DE)(1-OCE)). This keeps analytics identical to
        // the canonical engine CE — no shadow formula.
        $ce_l = max(0.0, min(1.0, (float) ($row['oce_l'] ?? 0)));
        $ce_i = max(0.0, min(1.0, (float) ($row['oce_i'] ?? 0)));
        $de = ($row['design_effectiveness'] !== null && $row['design_effectiveness'] !== '')
            ? max(0.0, min(1.0, (float) $row['design_effectiveness']))
            : null;
        $row['design_effectiveness'] = $de;
        $row['ce_l'] = $ce_l;
        $row['ce_i'] = $ce_i;
        $row['computed_ce_only'] = true;
    }
    unset($row);

    return $rows;
}

/**
 * Analytics helper: how many risks reuse each definition.
 *
 * @return array<int, array{control_definition_id:int,name:string,risk_count:int,avg_oce_l:float,avg_oce_i:float,design_effectiveness:float|null}>
 */
function ce_p3_analytics_control_reuse(int $limit = 100): array
{
    if (!table_exists('risk_control_effectiveness') || !table_exists('framework_controls')) {
        return [];
    }
    $limit = max(1, min(1000, $limit));
    $has_de = function_exists('field_exists_in_table')
        && field_exists_in_table('ce_design_percent', 'framework_controls');
    $de_select = $has_de ? 'fc.ce_design_percent AS design_effectiveness' : 'NULL AS design_effectiveness';
    $de_group = $has_de ? ', fc.ce_design_percent' : '';
    $db = db_open();
    $stmt = $db->prepare("
        SELECT
            rce.control_id AS control_definition_id,
            fc.short_name AS name,
            {$de_select},
            COUNT(DISTINCT rce.risk_id) AS risk_count,
            AVG(rce.effectiveness_likelihood) AS avg_oce_l,
            AVG(rce.effectiveness_impact) AS avg_oce_i
        FROM risk_control_effectiveness rce
        INNER JOIN risks r ON r.id = rce.risk_id
        INNER JOIN framework_controls fc ON fc.id = rce.control_id AND fc.deleted = 0
        WHERE rce.control_id IS NOT NULL
          AND rce.control_id > 0
          AND rce.status = 'current'
        GROUP BY rce.control_id, fc.short_name{$de_group}
        ORDER BY risk_count DESC, fc.short_name ASC
        LIMIT {$limit}
    ");
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    foreach ($rows as &$row) {
        $row['control_definition_id'] = (int) $row['control_definition_id'];
        $row['risk_count'] = (int) $row['risk_count'];
        $row['avg_oce_l'] = round((float) $row['avg_oce_l'], 4);
        $row['avg_oce_i'] = round((float) $row['avg_oce_i'], 4);
        $row['design_effectiveness'] = ($row['design_effectiveness'] !== null && $row['design_effectiveness'] !== '')
            ? max(0.0, min(1.0, (float) $row['design_effectiveness']))
            : null;
    }
    unset($row);

    return $rows;
}
