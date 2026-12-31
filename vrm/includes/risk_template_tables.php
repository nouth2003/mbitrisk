<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Risk Template Tables (Template Sets) — mysqli helpers.
 * Templates are rows in vendor_risk_templates; risk_template_id in items points there.
 *
 * Phase 4: membership changes bump `version`; assessments store snapshots only (clone at create).
 */

if (!defined('VRM_RISK_TEMPLATE_TABLES_INCLUDED')) {
    define('VRM_RISK_TEMPLATE_TABLES_INCLUDED', true);
}

require_once(realpath(__DIR__ . '/vrm_risk_code.php'));

/**
 * Count linked vendor templates for a set.
 */
function count_templates_in_table(mysqli $db, int $tableId): int
{
    if ($tableId <= 0) {
        return 0;
    }
    $stmt = mysqli_prepare($db, 'SELECT COUNT(*) AS c FROM risk_template_table_items WHERE table_id = ?');
    if ($stmt === false) {
        return 0;
    }
    mysqli_stmt_bind_param($stmt, 'i', $tableId);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    if ($res && ($row = mysqli_fetch_assoc($res))) {
        return (int) $row['c'];
    }

    return 0;
}

/** Increment logical version when set membership / ordering changes (existing assessments unchanged). */
function bump_risk_template_table_version(mysqli $db, int $id): bool
{
    if ($id <= 0) {
        return false;
    }
    $stmt = mysqli_prepare($db, 'UPDATE risk_template_tables SET version = version + 1 WHERE id = ?');
    if ($stmt === false) {
        return false;
    }
    mysqli_stmt_bind_param($stmt, 'i', $id);
    mysqli_stmt_execute($stmt);

    return mysqli_stmt_affected_rows($stmt) > 0;
}

/**
 * @param list<int> $templateIds
 * @return array{ok:bool, message?:string}
 */
function vendor_risk_template_ids_all_exist(mysqli $db, array $templateIds): array
{
    $chk = mysqli_prepare($db, 'SELECT 1 FROM vendor_risk_templates WHERE id = ? LIMIT 1');
    if ($chk === false) {
        return ['ok' => false, 'message' => mysqli_error($db)];
    }
    foreach ($templateIds as $tid) {
        mysqli_stmt_bind_param($chk, 'i', $tid);
        mysqli_stmt_execute($chk);
        $res = mysqli_stmt_get_result($chk);
        if (!$res || !mysqli_fetch_assoc($res)) {
            return ['ok' => false, 'message' => 'Risk template id not found: ' . $tid];
        }
    }

    return ['ok' => true];
}

/** @return string|null */
function vrm_tt_optional_string($v): ?string
{
    if ($v === null) {
        return null;
    }
    $s = trim((string) $v);

    return $s === '' ? null : $s;
}

/**
 * @return array{success:bool, id?:int, message?:string}
 */
function create_risk_template_table(mysqli $db, array $data): array
{
    $name = trim((string) ($data['name'] ?? ''));
    if ($name === '') {
        return ['success' => false, 'message' => 'Name is required'];
    }
    $description = vrm_tt_optional_string($data['description'] ?? null);
    $criticality = vrm_tt_optional_string($data['criticality'] ?? null);
    $vendorType = vrm_tt_optional_string($data['vendor_type'] ?? null);
    $status = ($data['status'] ?? 'active') === 'inactive' ? 'inactive' : 'active';
    $version = isset($data['version']) ? (int) $data['version'] : 1;
    if ($version < 1) {
        $version = 1;
    }

    $q = 'INSERT INTO risk_template_tables (name, description, criticality, vendor_type, status, version) VALUES (?, ?, ?, ?, ?, ?)';
    $stmt = mysqli_prepare($db, $q);
    if ($stmt === false) {
        return ['success' => false, 'message' => mysqli_error($db)];
    }
    mysqli_stmt_bind_param($stmt, 'sssssi', $name, $description, $criticality, $vendorType, $status, $version);
    if (!mysqli_stmt_execute($stmt)) {
        return ['success' => false, 'message' => mysqli_stmt_error($stmt)];
    }
    $id = (int) mysqli_insert_id($db);

    return ['success' => true, 'id' => $id, 'message' => 'Template table created'];
}

/**
 * @return array{success:bool, message?:string}
 */
function update_risk_template_table(mysqli $db, int $id, array $data): array
{
    if ($id <= 0) {
        return ['success' => false, 'message' => 'Invalid id'];
    }
    $name = trim((string) ($data['name'] ?? ''));
    if ($name === '') {
        return ['success' => false, 'message' => 'Name is required'];
    }
    $description = vrm_tt_optional_string($data['description'] ?? null);
    $criticality = vrm_tt_optional_string($data['criticality'] ?? null);
    $vendorType = vrm_tt_optional_string($data['vendor_type'] ?? null);
    $status = ($data['status'] ?? 'active') === 'inactive' ? 'inactive' : 'active';
    $version = isset($data['version']) ? (int) $data['version'] : 1;
    if ($version < 1) {
        $version = 1;
    }

    $q = 'UPDATE risk_template_tables SET name = ?, description = ?, criticality = ?, vendor_type = ?, status = ?, version = ? WHERE id = ?';
    $stmt = mysqli_prepare($db, $q);
    if ($stmt === false) {
        return ['success' => false, 'message' => mysqli_error($db)];
    }
    mysqli_stmt_bind_param($stmt, 'sssssii', $name, $description, $criticality, $vendorType, $status, $version, $id);
    if (!mysqli_stmt_execute($stmt)) {
        return ['success' => false, 'message' => mysqli_stmt_error($stmt)];
    }
    if (mysqli_stmt_affected_rows($stmt) < 1 && get_risk_template_table_by_id($db, $id) === null) {
        return ['success' => false, 'message' => 'Template table not found'];
    }

    return ['success' => true, 'message' => 'Template table updated'];
}

/**
 * @return array{success:bool, message?:string}
 */
function delete_risk_template_table(mysqli $db, int $id): array
{
    if ($id <= 0) {
        return ['success' => false, 'message' => 'Invalid id'];
    }
    $stmt = mysqli_prepare($db, 'DELETE FROM risk_template_tables WHERE id = ?');
    if ($stmt === false) {
        return ['success' => false, 'message' => mysqli_error($db)];
    }
    mysqli_stmt_bind_param($stmt, 'i', $id);
    if (!mysqli_stmt_execute($stmt)) {
        return ['success' => false, 'message' => mysqli_stmt_error($stmt)];
    }
    if (mysqli_stmt_affected_rows($stmt) < 1) {
        return ['success' => false, 'message' => 'Template table not found'];
    }

    return ['success' => true, 'message' => 'Template table deleted'];
}

/**
 * @return list<array<string,mixed>>
 */
function get_risk_template_tables(mysqli $db, bool $activeOnly = false, bool $withTemplateCount = false): array
{
    if ($withTemplateCount) {
        $q = 'SELECT t.*, (SELECT COUNT(*) FROM risk_template_table_items i WHERE i.table_id = t.id) AS template_count FROM risk_template_tables t';
        if ($activeOnly) {
            $q .= " WHERE t.status = 'active'";
        }
        $q .= ' ORDER BY t.name';
    } else {
        $q = 'SELECT * FROM risk_template_tables';
        if ($activeOnly) {
            $q .= " WHERE status = 'active'";
        }
        $q .= ' ORDER BY name';
    }
    $rows = [];
    $res = mysqli_query($db, $q);
    if ($res) {
        while ($row = mysqli_fetch_assoc($res)) {
            $rows[] = $row;
        }
    }

    return $rows;
}

/**
 * @return array<string,mixed>|null
 */
function get_risk_template_table_by_id(mysqli $db, int $id): ?array
{
    if ($id <= 0) {
        return null;
    }
    $stmt = mysqli_prepare($db, 'SELECT * FROM risk_template_tables WHERE id = ?');
    if ($stmt === false) {
        return null;
    }
    mysqli_stmt_bind_param($stmt, 'i', $id);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    if ($res && ($row = mysqli_fetch_assoc($res))) {
        return $row;
    }

    return null;
}

/**
 * @return array{success:bool, message?:string}
 */
function add_template_to_table(mysqli $db, int $tableId, int $riskTemplateId, int $orderIndex = 0, bool $isMandatory = true): array
{
    if ($tableId <= 0 || $riskTemplateId <= 0) {
        return ['success' => false, 'message' => 'Invalid table or template id'];
    }
    $m = $isMandatory ? 1 : 0;
    $q = 'INSERT INTO risk_template_table_items (table_id, risk_template_id, order_index, is_mandatory) VALUES (?, ?, ?, ?)
          ON DUPLICATE KEY UPDATE order_index = VALUES(order_index), is_mandatory = VALUES(is_mandatory)';
    $stmt = mysqli_prepare($db, $q);
    if ($stmt === false) {
        return ['success' => false, 'message' => mysqli_error($db)];
    }
    mysqli_stmt_bind_param($stmt, 'iiii', $tableId, $riskTemplateId, $orderIndex, $m);
    if (!mysqli_stmt_execute($stmt)) {
        return ['success' => false, 'message' => mysqli_stmt_error($stmt)];
    }

    return ['success' => true, 'message' => 'Template linked'];
}

/**
 * Next order_index for appending a row to a set.
 */
function risk_template_table_next_order_index(mysqli $db, int $tableId): int
{
    if ($tableId <= 0) {
        return 0;
    }
    $stmt = mysqli_prepare($db, 'SELECT COALESCE(MAX(order_index), -1) + 1 AS n FROM risk_template_table_items WHERE table_id = ?');
    if ($stmt === false) {
        return 0;
    }
    mysqli_stmt_bind_param($stmt, 'i', $tableId);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    if ($res && ($row = mysqli_fetch_assoc($res))) {
        return (int) $row['n'];
    }

    return 0;
}

/**
 * Add template to end of set (order_index = max + 1).
 *
 * @return array{success:bool, message?:string}
 */
function add_template_to_table_append(mysqli $db, int $tableId, int $riskTemplateId, bool $isMandatory = true): array
{
    $next = risk_template_table_next_order_index($db, $tableId);

    return add_template_to_table($db, $tableId, $riskTemplateId, $next, $isMandatory);
}

/**
 * @return array{success:bool, message?:string}
 */
function remove_template_from_table(mysqli $db, int $tableId, int $riskTemplateId): array
{
    if ($tableId <= 0 || $riskTemplateId <= 0) {
        return ['success' => false, 'message' => 'Invalid table or template id'];
    }
    if (count_templates_in_table($db, $tableId) <= 1) {
        return ['success' => false, 'message' => 'A template set must keep at least one risk template'];
    }
    $stmt = mysqli_prepare($db, 'DELETE FROM risk_template_table_items WHERE table_id = ? AND risk_template_id = ?');
    if ($stmt === false) {
        return ['success' => false, 'message' => mysqli_error($db)];
    }
    mysqli_stmt_bind_param($stmt, 'ii', $tableId, $riskTemplateId);
    mysqli_stmt_execute($stmt);
    if (mysqli_stmt_affected_rows($stmt) < 1) {
        return ['success' => false, 'message' => 'Item not found in set'];
    }

    return ['success' => true, 'message' => 'Template removed'];
}

/**
 * Ordered rows with joined template fields.
 *
 * @return list<array<string,mixed>>
 */
function get_templates_by_table(mysqli $db, int $tableId): array
{
    if ($tableId <= 0) {
        return [];
    }
    $resExtra = '';
    if (function_exists('vrm_table_has_column')) {
        if (vrm_table_has_column($db, 'vendor_risk_templates', 'residual_impact')) {
            $resExtra .= ', t.residual_impact';
        }
        if (vrm_table_has_column($db, 'vendor_risk_templates', 'residual_likelihood')) {
            $resExtra .= ', t.residual_likelihood';
        }
    }
    $q = 'SELECT i.id AS item_id, i.table_id, i.risk_template_id, i.order_index, i.is_mandatory,
                  t.title, t.description, t.category, t.default_impact, t.default_likelihood' . $resExtra . ', t.is_active
           FROM risk_template_table_items i
           INNER JOIN vendor_risk_templates t ON t.id = i.risk_template_id
           WHERE i.table_id = ?
           ORDER BY i.order_index ASC, i.id ASC';
    $stmt = mysqli_prepare($db, $q);
    if ($stmt === false) {
        return [];
    }
    mysqli_stmt_bind_param($stmt, 'i', $tableId);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $rows = [];
    if ($res) {
        while ($row = mysqli_fetch_assoc($res)) {
            $rows[] = $row;
        }
    }

    return $rows;
}

/**
 * Replace all items for a table (unique template ids, first occurrence wins order).
 *
 * @param list<int> $riskTemplateIdsOrdered
 * @return array{success:bool, message?:string}
 */
function set_table_templates(mysqli $db, int $tableId, array $riskTemplateIdsOrdered): array
{
    if ($tableId <= 0) {
        return ['success' => false, 'message' => 'Invalid table id'];
    }
    $seen = [];
    $ordered = [];
    foreach ($riskTemplateIdsOrdered as $tid) {
        $tid = (int) $tid;
        if ($tid <= 0 || isset($seen[$tid])) {
            continue;
        }
        $seen[$tid] = true;
        $ordered[] = $tid;
    }
    if (count($ordered) < 1) {
        return ['success' => false, 'message' => 'Add at least one risk template to the set'];
    }

    $existCheck = vendor_risk_template_ids_all_exist($db, $ordered);
    if (empty($existCheck['ok'])) {
        return ['success' => false, 'message' => $existCheck['message'] ?? 'Invalid template reference'];
    }

    mysqli_begin_transaction($db);
    try {
        $del = mysqli_prepare($db, 'DELETE FROM risk_template_table_items WHERE table_id = ?');
        if ($del === false) {
            throw new RuntimeException(mysqli_error($db));
        }
        mysqli_stmt_bind_param($del, 'i', $tableId);
        mysqli_stmt_execute($del);

        $ins = mysqli_prepare($db, 'INSERT INTO risk_template_table_items (table_id, risk_template_id, order_index, is_mandatory) VALUES (?, ?, ?, 1)');
        if ($ins === false) {
            throw new RuntimeException(mysqli_error($db));
        }
        $idx = 0;
        foreach ($ordered as $tid) {
            mysqli_stmt_bind_param($ins, 'iii', $tableId, $tid, $idx);
            if (!mysqli_stmt_execute($ins)) {
                throw new RuntimeException(mysqli_stmt_error($ins));
            }
            ++$idx;
        }
        mysqli_commit($db);
    } catch (Throwable $e) {
        mysqli_rollback($db);

        return ['success' => false, 'message' => $e->getMessage()];
    }

    return ['success' => true, 'message' => 'Templates saved'];
}

/**
 * Display name for default risk owner: user who created the assessment (requested_by → user.name).
 */
function vrm_assessment_default_risk_owner(mysqli $db, int $assessmentId): string
{
    if ($assessmentId <= 0) {
        return '';
    }
    $stmt = mysqli_prepare(
        $db,
        'SELECT u.name AS n FROM vendor_risk_assessments a LEFT JOIN `user` u ON a.requested_by = u.value WHERE a.id = ? LIMIT 1'
    );
    if ($stmt === false) {
        return '';
    }
    mysqli_stmt_bind_param($stmt, 'i', $assessmentId);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $row = $res ? mysqli_fetch_assoc($res) : null;

    return trim((string) ($row['n'] ?? ''));
}

/**
 * Clone templates from a set into vendor_risk_items (keeps template_risk_id for UI: Template vs Custom).
 *
 * @return array{success:bool, count?:int, message?:string}
 */
function apply_template_table_to_assessment(mysqli $db, int $tableId, int $assessmentId, int $vendorId, int $implementationTeamId = 0): array
{
    if ($tableId <= 0 || $assessmentId <= 0) {
        return ['success' => false, 'message' => 'Invalid table or assessment'];
    }
    require_once(realpath(__DIR__ . '/vrm_assessment_editable.php'));
    $guardTpl = vrm_risk_items_assessment_edit_guard_message($db, $assessmentId);
    if ($guardTpl !== null) {
        return ['success' => false, 'message' => $guardTpl];
    }
    $table = get_risk_template_table_by_id($db, $tableId);
    if (!$table || ($table['status'] ?? '') !== 'active') {
        return ['success' => false, 'message' => 'Template set not found or inactive'];
    }

    $items = get_templates_by_table($db, $tableId);
    if (count($items) < 1) {
        return ['success' => false, 'message' => 'Template set has no templates'];
    }

    $defaultOwner = vrm_assessment_default_risk_owner($db, $assessmentId);
    $defaultTeamName = '';
    if ($implementationTeamId > 0) {
        $q = @mysqli_prepare($db, 'SELECT name FROM team WHERE `value` = ? LIMIT 1');
        if ($q) {
            mysqli_stmt_bind_param($q, 'i', $implementationTeamId);
            mysqli_stmt_execute($q);
            $qr = mysqli_stmt_get_result($q);
            $qrRow = $qr ? mysqli_fetch_assoc($qr) : null;
            mysqli_stmt_close($q);
            if ($qrRow) {
                $defaultTeamName = trim((string) ($qrRow['name'] ?? ''));
            }
        }
    }

    $count = 0;
    foreach ($items as $row) {
        if (empty($row['is_active'])) {
            continue;
        }
        $tid = (int) ($row['risk_template_id'] ?? 0);
        if ($tid <= 0) {
            continue;
        }
        $title = $row['title'] ?? '';
        $desc = $row['description'] ?? '';
        $imp = $row['default_impact'] ?? 'Medium';
        $like = $row['default_likelihood'] ?? 'Medium';
        $insResult = vrm_insert_vendor_risk_item_cloned(
            $db,
            $assessmentId,
            $tid,
            $title,
            $desc,
            $imp,
            $like,
            $defaultOwner,
            $defaultTeamName
        );
        if (empty($insResult['success'])) {
            return ['success' => false, 'message' => $insResult['message'] ?? 'Insert failed'];
        }
        ++$count;
    }
    if ($count < 1) {
        return ['success' => false, 'message' => 'No active templates in this set could be cloned'];
    }

    return ['success' => true, 'count' => $count, 'message' => 'Risks generated'];
}

/**
 * Legacy: clone all active vendor_risk_templates (previous default behaviour).
 *
 * @return array{success:bool, count?:int, message?:string}
 */
function apply_all_active_vendor_templates_to_assessment(mysqli $db, int $assessmentId): array
{
    if ($assessmentId <= 0) {
        return ['success' => false, 'message' => 'Invalid assessment'];
    }
    require_once(realpath(__DIR__ . '/vrm_assessment_editable.php'));
    $guardAll = vrm_risk_items_assessment_edit_guard_message($db, $assessmentId);
    if ($guardAll !== null) {
        return ['success' => false, 'message' => $guardAll];
    }
    $defaultOwner = vrm_assessment_default_risk_owner($db, $assessmentId);

    $tplStmt = mysqli_prepare(
        $db,
        'SELECT id, title, description, default_impact, default_likelihood
         FROM vendor_risk_templates WHERE is_active = 1 ORDER BY category, title, id'
    );
    if ($tplStmt === false) {
        return ['success' => false, 'message' => mysqli_error($db)];
    }
    mysqli_stmt_execute($tplStmt);
    $tplRes = mysqli_stmt_get_result($tplStmt);

    $count = 0;
    while ($tplRes && ($tpl = mysqli_fetch_assoc($tplRes))) {
        $tid = (int) ($tpl['id'] ?? 0);
        if ($tid <= 0) {
            continue;
        }
        $insResult = vrm_insert_vendor_risk_item_cloned(
            $db,
            $assessmentId,
            $tid,
            (string) ($tpl['title'] ?? ''),
            (string) ($tpl['description'] ?? ''),
            (string) ($tpl['default_impact'] ?? 'Medium'),
            (string) ($tpl['default_likelihood'] ?? 'Medium'),
            $defaultOwner
        );
        if (empty($insResult['success'])) {
            mysqli_stmt_close($tplStmt);

            return ['success' => false, 'message' => $insResult['message'] ?? 'Insert failed'];
        }
        ++$count;
    }
    mysqli_stmt_close($tplStmt);

    return ['success' => true, 'count' => $count];
}
