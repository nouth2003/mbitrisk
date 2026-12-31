<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once realpath(__DIR__ . '/ce_risk_scoring.php');
require_once realpath(__DIR__ . '/ce_scale.php');

const CE_IMPLICIT_CONTROL_NAME = 'Legacy mitigation';
const CE_IMPLICIT_CONTROL_TYPE = 'Implicit';
const CE_IMPLICIT_DE_FRACTION = 1.0;

/**
 * Import-time implicit controls (virtual placeholders with DE = 1.0).
 */
function ce_implicit_controls_enabled(): bool
{
    if (!function_exists('ce_ui_is_active') || !ce_ui_is_active()) {
        return false;
    }
    if (!function_exists('get_setting')) {
        return true;
    }
    $v = get_setting('ce_import_implicit_controls');

    return $v === '' || $v === '1' || $v === 'true';
}

function ce_implicit_schema_ready(): bool
{
    return function_exists('field_exists_in_table')
        && field_exists_in_table('is_implicit', 'framework_controls')
        && table_exists('risk_implicit_control_map');
}

/**
 * @return int control_type.value for Implicit
 */
function ce_implicit_control_type_id(): int
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }

    $db = db_open();
    $stmt = $db->prepare('SELECT value FROM control_type WHERE name = :name LIMIT 1');
    $name = CE_IMPLICIT_CONTROL_TYPE;
    $stmt->bindValue(':name', $name, PDO::PARAM_STR);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        $cached = (int) $row['value'];
        db_close($db);

        return $cached;
    }

    $stmt = $db->prepare('INSERT INTO control_type (name) VALUES (:name)');
    $stmt->bindValue(':name', $name, PDO::PARAM_STR);
    $stmt->execute();
    $cached = (int) $db->lastInsertId();
    db_close($db);

    return $cached;
}

function ce_implicit_is_control(array $control): bool
{
    if (!empty($control['is_implicit'])) {
        return true;
    }

    return isset($control['control_type_ids'])
        && str_contains(',' . (string) $control['control_type_ids'] . ',', ',' . ce_implicit_control_type_id() . ',');
}

/**
 * @return int[]
 */
function ce_import_linked_control_ids(int $internal_risk_id): array
{
    if ($internal_risk_id <= 0) {
        return [];
    }

    if (!function_exists('ce_control_graph_controls_for_risk')) {
        require_once __DIR__ . '/ce_control_graph_cache.php';
    }
    if (ce_control_graph_enabled()) {
        ce_control_graph_ensure();

        return ce_control_graph_controls_for_risk($internal_risk_id);
    }

    $db = db_open();
    $stmt = $db->prepare("
        SELECT DISTINCT mtc.control_id
        FROM mitigations m
        INNER JOIN mitigation_to_controls mtc ON mtc.mitigation_id = m.id
        INNER JOIN framework_controls fc ON fc.id = mtc.control_id AND fc.deleted = 0
        WHERE m.risk_id = :risk_id AND mtc.control_id > 0
        ORDER BY mtc.control_id ASC
    ");
    $stmt->bindValue(':risk_id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    db_close($db);

    return array_values(array_filter($ids, static fn (int $id): bool => $id > 0));
}

/**
 * Derive operating CE from inherent vs current discrete L/I (DE = 1 → eff = CE).
 *
 * @return array{el: float, ei: float, method: string}
 */
function ce_import_derive_ce_from_levels(int $inherent_l, int $inherent_i, int $current_l, int $current_i): array
{
    $ce_l = 0.0;
    $ce_i = 0.0;

    if ($inherent_l > 0 && $current_l > 0 && $current_l < $inherent_l) {
        $ce_l = max(0.0, min(1.0, 1.0 - ($current_l / $inherent_l)));
    }
    if ($inherent_i > 0 && $current_i > 0 && $current_i < $inherent_i) {
        $ce_i = max(0.0, min(1.0, 1.0 - ($current_i / $inherent_i)));
    }

    return [
        'el' => $ce_l,
        'ei' => $ce_i,
        'method' => 'risk_reduction',
    ];
}

/**
 * Resolve CE for import: explicit columns first, else score-based derivation.
 *
 * @param array<string, mixed> $row
 * @return array{el: float, ei: float, method: string, level_l: ?int, level_i: ?int}
 */
function ce_import_resolve_ce_values(int $internal_risk_id, array $row): array
{
    $level_l = null;
    $level_i = null;

    if (isset($row['ce_el_fraction']) || isset($row['ce_ei_fraction'])) {
        $el = isset($row['ce_el_fraction']) ? max(0.0, min(1.0, (float) $row['ce_el_fraction'])) : 0.0;
        $ei = isset($row['ce_ei_fraction']) ? max(0.0, min(1.0, (float) $row['ce_ei_fraction'])) : 0.0;
        if (isset($row['ce_level_l']) && $row['ce_level_l'] !== '') {
            $level_l = (int) $row['ce_level_l'];
        }
        if (isset($row['ce_level_i']) && $row['ce_level_i'] !== '') {
            $level_i = (int) $row['ce_level_i'];
        }

        return [
            'el' => $el,
            'ei' => $ei,
            'method' => 'import_column',
            'level_l' => $level_l,
            'level_i' => $level_i,
        ];
    }

    $inherent_l = (int) ($row['likelihood'] ?? 0);
    $inherent_i = (int) ($row['impact'] ?? 0);
    $current_l = (int) ($row['current_likelihood'] ?? 0);
    $current_i = (int) ($row['current_impact'] ?? 0);

    if ($internal_risk_id > 0 && ($inherent_l <= 0 || $inherent_i <= 0 || $current_l <= 0 || $current_i <= 0)) {
        $db = db_open();
        $stmt = $db->prepare('
            SELECT CLASSIC_likelihood, CLASSIC_impact, current_likelihood, current_impact
            FROM risk_scoring WHERE id = :id LIMIT 1
        ');
        $stmt->bindValue(':id', $internal_risk_id, PDO::PARAM_INT);
        $stmt->execute();
        $scores = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        db_close($db);

        if ($inherent_l <= 0) {
            $inherent_l = (int) ($scores['CLASSIC_likelihood'] ?? 0);
        }
        if ($inherent_i <= 0) {
            $inherent_i = (int) ($scores['CLASSIC_impact'] ?? 0);
        }
        if ($current_l <= 0) {
            $current_l = (int) ($scores['current_likelihood'] ?? 0);
        }
        if ($current_i <= 0) {
            $current_i = (int) ($scores['current_impact'] ?? 0);
        }
    }

    $derived = ce_import_derive_ce_from_levels($inherent_l, $inherent_i, $current_l, $current_i);

    return [
        'el' => $derived['el'],
        'ei' => $derived['ei'],
        'method' => $derived['method'],
        'level_l' => ce_scale_level_from_percent($derived['el']),
        'level_i' => ce_scale_level_from_percent($derived['ei']),
    ];
}

/**
 * @return array<string, mixed>|null
 */
function ce_import_get_implicit_map(int $internal_risk_id): ?array
{
    if (!ce_implicit_schema_ready() || $internal_risk_id <= 0) {
        return null;
    }

    $db = db_open();
    $stmt = $db->prepare('
        SELECT * FROM risk_implicit_control_map
        WHERE risk_id = :risk_id
        ORDER BY id DESC
        LIMIT 1
    ');
    $stmt->bindValue(':risk_id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    return $row ?: null;
}

/**
 * @param array<string, mixed> $metadata
 */
function ce_import_record_implicit_map(
    int $internal_risk_id,
    int $control_id,
    float $ce_l,
    float $ce_i,
    string $method,
    array $metadata = []
): void {
    if (!ce_implicit_schema_ready() || $internal_risk_id <= 0 || $control_id <= 0) {
        return;
    }

    $json = $metadata !== [] ? json_encode($metadata, JSON_UNESCAPED_UNICODE) : null;

    $db = db_open();
    $stmt = $db->prepare('
        INSERT INTO risk_implicit_control_map
            (risk_id, control_id, source, ce_l_derived, ce_i_derived, derivation_method, import_metadata)
        VALUES
            (:risk_id, :control_id, :source, :ce_l, :ce_i, :method, :meta)
        ON DUPLICATE KEY UPDATE
            ce_l_derived = VALUES(ce_l_derived),
            ce_i_derived = VALUES(ce_i_derived),
            derivation_method = VALUES(derivation_method),
            import_metadata = VALUES(import_metadata),
            updated_at = CURRENT_TIMESTAMP
    ');
    $source = 'import';
    $stmt->bindValue(':risk_id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->bindValue(':control_id', $control_id, PDO::PARAM_INT);
    $stmt->bindValue(':source', $source, PDO::PARAM_STR);
    $stmt->bindValue(':ce_l', $ce_l);
    $stmt->bindValue(':ce_i', $ce_i);
    $stmt->bindValue(':method', $method, PDO::PARAM_STR);
    $stmt->bindValue(':meta', $json, $json === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
    $stmt->execute();
    db_close($db);
}

/**
 * @return int mitigation.id
 */
function ce_import_ensure_mitigation(int $internal_risk_id, int $user_id = 0): int
{
    if (!function_exists('ce_mitigation_ensure_record')) {
        require_once realpath(__DIR__ . '/ce_mitigation_controls_ui.php');
    }

    return ce_mitigation_ensure_record($internal_risk_id, $user_id);
}

/**
 * Create implicit framework control (DE = 1.0, type Implicit).
 *
 * @param array<string, mixed> $metadata
 */
function ce_implicit_create_control(int $internal_risk_id, array $metadata = []): int
{
    if (!ce_implicit_schema_ready()) {
        return 0;
    }

    $existing = ce_import_get_implicit_map($internal_risk_id);
    if ($existing !== null && (int) ($existing['control_id'] ?? 0) > 0) {
        $cid = (int) $existing['control_id'];
        $db = db_open();
        $stmt = $db->prepare('SELECT id FROM framework_controls WHERE id = :id AND deleted = 0 LIMIT 1');
        $stmt->bindValue(':id', $cid, PDO::PARAM_INT);
        $stmt->execute();
        $ok = (bool) $stmt->fetchColumn();
        db_close($db);
        if ($ok) {
            return $cid;
        }
    }

    global $lang;
    $display_id = get_display_risk_id($internal_risk_id);
    $short_name = ($lang['CELegacyMitigationName'] ?? CE_IMPLICIT_CONTROL_NAME) . ' #' . $display_id;
    $control_number = 'IMPLICIT-' . $display_id;
    $description = $lang['CEImplicitControlDescription']
        ?? 'Placeholder control created during risk import. Replace with real controls when available.';
    if ($metadata !== []) {
        $description .= "\n\n" . json_encode($metadata, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    }

    $has_de = field_exists_in_table('ce_design_percent', 'framework_controls');
    $has_split_de = function_exists('ce_design_has_split_de_columns') && ce_design_has_split_de_columns();
    $db = db_open();

    if ($has_split_de) {
        $stmt = $db->prepare("
            INSERT INTO framework_controls
                (short_name, long_name, description, control_number, control_status, ce_design_percent, de_l, de_i, is_implicit)
            VALUES
                (:short_name, :long_name, :description, :control_number, 1, :de, 100, 100, 1)
        ");
        $stmt->bindValue(':de', CE_IMPLICIT_DE_FRACTION);
    } elseif ($has_de) {
        $stmt = $db->prepare("
            INSERT INTO framework_controls
                (short_name, long_name, description, control_number, control_status, ce_design_percent, is_implicit)
            VALUES
                (:short_name, :long_name, :description, :control_number, 1, :de, 1)
        ");
        $stmt->bindValue(':de', CE_IMPLICIT_DE_FRACTION);
    } else {
        $stmt = $db->prepare("
            INSERT INTO framework_controls
                (short_name, long_name, description, control_number, control_status, is_implicit)
            VALUES
                (:short_name, :long_name, :description, :control_number, 1, 1)
        ");
    }

    $stmt->bindValue(':short_name', $short_name, PDO::PARAM_STR);
    $stmt->bindValue(':long_name', $short_name, PDO::PARAM_STR);
    $stmt->bindValue(':description', $description, PDO::PARAM_STR);
    $stmt->bindValue(':control_number', $control_number, PDO::PARAM_STR);
    $stmt->execute();

    $control_id = (int) $db->lastInsertId();

    $type_id = ce_implicit_control_type_id();
    $stmt = $db->prepare('
        INSERT INTO framework_control_type_mappings (control_id, control_type_id)
        VALUES (:control_id, :type_id)
    ');
    $stmt->bindValue(':control_id', $control_id, PDO::PARAM_INT);
    $stmt->bindValue(':type_id', $type_id, PDO::PARAM_INT);
    $stmt->execute();

    db_close($db);

    return $control_id;
}

function ce_implicit_link_to_mitigation(int $mitigation_id, int $control_id): void
{
    if ($mitigation_id <= 0 || $control_id <= 0 || !table_exists('mitigation_to_controls')) {
        return;
    }

    $db = db_open();
    $stmt = $db->prepare('
        SELECT 1 FROM mitigation_to_controls
        WHERE mitigation_id = :mid AND control_id = :cid LIMIT 1
    ');
    $stmt->bindValue(':mid', $mitigation_id, PDO::PARAM_INT);
    $stmt->bindValue(':cid', $control_id, PDO::PARAM_INT);
    $stmt->execute();
    if ($stmt->fetchColumn()) {
        db_close($db);

        return;
    }

    global $lang;
    $details = $lang['CEImplicitControlValidationNote']
        ?? 'Implicit placeholder from import — replace with real controls when available.';

    $stmt = $db->prepare('
        INSERT INTO mitigation_to_controls
            (mitigation_id, control_id, validation_details, validation_owner, validation_mitigation_percent)
        VALUES
            (:mid, :cid, :details, 0, 0)
    ');
    $stmt->bindValue(':mid', $mitigation_id, PDO::PARAM_INT);
    $stmt->bindValue(':cid', $control_id, PDO::PARAM_INT);
    $stmt->bindValue(':details', $details, PDO::PARAM_STR);
    $stmt->execute();
    db_close($db);
}

/**
 * Ensure a virtual implicit control exists for an imported risk with no linked controls.
 *
 * @param array<string, mixed> $row Transformed import row
 * @return int|null Created/existing implicit control_id, or null when skipped
 */
function ce_import_ensure_implicit_control(int $internal_risk_id, array $row, int $user_id = 0): ?int
{
    if ($internal_risk_id <= 0 || !ce_implicit_controls_enabled() || !ce_implicit_schema_ready()) {
        return null;
    }

    if (ce_import_linked_control_ids($internal_risk_id) !== []) {
        return null;
    }

    $mitigation_id = ce_import_ensure_mitigation($internal_risk_id, $user_id);
    if ($mitigation_id <= 0) {
        return null;
    }

    $ce = ce_import_resolve_ce_values($internal_risk_id, $row);
    $metadata = [
        'import_row_keys' => array_keys($row),
        'derivation' => $ce['method'],
    ];

    $control_id = ce_implicit_create_control($internal_risk_id, $metadata);
    if ($control_id <= 0) {
        return null;
    }

    ce_implicit_link_to_mitigation($mitigation_id, $control_id);
    ce_import_record_implicit_map(
        $internal_risk_id,
        $control_id,
        $ce['el'],
        $ce['ei'],
        $ce['method'],
        $metadata
    );

    require_once realpath(__DIR__ . '/ce_risk_scoring_ui.php');

    $seen = [];
    ce_upsert_control_effectiveness(
        $internal_risk_id,
        $control_id,
        $ce['el'],
        $ce['ei'],
        'current',
        $seen,
        $ce['level_l'],
        $ce['level_i'],
        'import_implicit',
        'import_implicit',
        'import_implicit'
    );

    if (function_exists('persist_risk_scores_from_ce')) {
        persist_risk_scores_from_ce(get_display_risk_id($internal_risk_id));
    }

    return $control_id;
}
