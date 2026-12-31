<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Human-readable vendor risk item codes (risk_code) and per-assessment seq_no.
 */

if (!defined('VRM_RISK_CODE_INCLUDED')) {
    define('VRM_RISK_CODE_INCLUDED', true);
}

require_once(realpath(__DIR__ . '/vrm_rbac.php'));

/**
 * Whether vendor_risk_items has seq_no + risk_code (post-migration).
 */
function vrm_vendor_risk_items_supports_risk_code(mysqli $db): bool
{
    return vrm_table_has_column($db, 'vendor_risk_items', 'seq_no')
        && vrm_table_has_column($db, 'vendor_risk_items', 'risk_code');
}

/**
 * Display Risk ID for UI/reporting; falls back to numeric id before backfill.
 *
 * @param array<string,mixed> $row
 */
function vrm_risk_item_display_id(array $row): string
{
    $code = trim((string) ($row['risk_code'] ?? ''));
    if ($code !== '') {
        return $code;
    }

    return (string) (int) ($row['id'] ?? 0);
}

/**
 * Build risk_code string from the assessment creation datetime and the risk sequence no.
 * Format: TPR-YYMMDDHH-NN (e.g. TPR-26081709-01).
 */
function vrm_format_vendor_risk_code(string $createdAt, int $seqNo): string
{
    $ts = strtotime($createdAt);
    if ($ts === false) {
        $ts = time();
    }
    $stamp = date('ymdH', $ts);

    return sprintf('TPR-%s-%02d', $stamp, $seqNo);
}

/**
 * Prefix of risk_code shared by every risk created in the same assessment hour.
 */
function vrm_vendor_risk_code_prefix(string $createdAt): string
{
    $ts = strtotime($createdAt);
    if ($ts === false) {
        $ts = time();
    }

    return 'TPR-' . date('ymdH', $ts);
}

/**
 * Next globally-unique sequence suffix for the given risk_code prefix (risk_code
 * has a global UNIQUE index, so the suffix cannot be per-assessment).
 */
function vrm_next_global_risk_code_seq(mysqli $db, string $prefix): int
{
    $stmt = mysqli_prepare(
        $db,
        "SELECT COALESCE(MAX(CAST(SUBSTRING_INDEX(risk_code, '-', -1) AS UNSIGNED)), 0) AS m
         FROM vendor_risk_items
         WHERE risk_code LIKE CONCAT(?, '-%')"
    );
    if ($stmt === false) {
        return 1;
    }
    mysqli_stmt_bind_param($stmt, 's', $prefix);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    mysqli_stmt_close($stmt);

    return ((int) ($row['m'] ?? 0)) + 1;
}

/**
 * Build the assessment-level code used by UI/reporting.
 *
 * @param array<string,mixed> $assessment
 */
function vrm_assessment_display_id(array $assessment): string
{
    $assessmentId = (int) ($assessment['id'] ?? 0);
    $year = (int) ($assessment['assessment_year'] ?? 0);
    if ($assessmentId <= 0 || $year <= 0) {
        return $assessmentId > 0 ? (string) $assessmentId : '';
    }

    return sprintf('TPM-%d-%03d', $year, $assessmentId);
}

/**
 * Lock assessment row and read its creation datetime for code generation.
 * Caller must hold a transaction.
 */
function vrm_lock_assessment_created_at_for_risk_code(mysqli $db, int $assessmentId): ?string
{
    if ($assessmentId <= 0) {
        return null;
    }
    $col = vrm_table_has_column($db, 'vendor_risk_assessments', 'created_at') ? 'created_at' : 'NULL';
    $stmt = mysqli_prepare($db, "SELECT {$col} AS created_at FROM vendor_risk_assessments WHERE id = ? FOR UPDATE");
    if ($stmt === false) {
        return null;
    }
    mysqli_stmt_bind_param($stmt, 'i', $assessmentId);
    if (!mysqli_stmt_execute($stmt)) {
        mysqli_stmt_close($stmt);

        return null;
    }
    $res = mysqli_stmt_get_result($stmt);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    mysqli_stmt_close($stmt);
    if (!$row) {
        return null;
    }
    $createdAt = trim((string) ($row['created_at'] ?? ''));
    if ($createdAt === '' || $createdAt === '0000-00-00 00:00:00') {
        $createdAt = date('Y-m-d H:i:s');
    }

    return $createdAt;
}

/**
 * Allocate next seq_no and risk_code inside an open transaction (no BEGIN/COMMIT).
 *
 * @return array{seq_no:int,risk_code:string}|null
 */
function vrm_allocate_next_risk_code(mysqli $db, int $assessmentId): ?array
{
    if (!vrm_vendor_risk_items_supports_risk_code($db) || $assessmentId <= 0) {
        return null;
    }

    $createdAt = vrm_lock_assessment_created_at_for_risk_code($db, $assessmentId);
    if ($createdAt === null) {
        return null;
    }

    $prefix = vrm_vendor_risk_code_prefix($createdAt);
    $lockName = 'vrm_risk_code_' . $prefix;
    $lockQ = mysqli_query($db, "SELECT GET_LOCK('{$lockName}', 10)");
    $gotLock = $lockQ && ($lockRow = mysqli_fetch_row($lockQ)) && (int) $lockRow[0] === 1;
    if (!$gotLock) {
        error_log('[VRM] risk_code advisory lock timeout: ' . $lockName);

        return null;
    }

    try {
        $seqNo = vrm_next_global_risk_code_seq($db, $prefix);
        $riskCode = vrm_format_vendor_risk_code($createdAt, $seqNo);

        return ['seq_no' => $seqNo, 'risk_code' => $riskCode];
    } finally {
        mysqli_query($db, "SELECT RELEASE_LOCK('{$lockName}')");
    }
}

/**
 * Allocate seq_no + risk_code in its own transaction (safe for single inserts outside a parent tx).
 *
 * @return array{seq_no:int,risk_code:string}|null
 */
function generateRiskCode(mysqli $db, int $assessmentId): ?array
{
    if (!vrm_vendor_risk_items_supports_risk_code($db)) {
        return null;
    }

    mysqli_begin_transaction($db);
    try {
        $alloc = vrm_allocate_next_risk_code($db, $assessmentId);
        if ($alloc === null) {
            throw new RuntimeException('Failed to allocate risk code');
        }
        if (!mysqli_commit($db)) {
            throw new RuntimeException('Commit failed: ' . mysqli_error($db));
        }

        return $alloc;
    } catch (Throwable $e) {
        mysqli_rollback($db);
        error_log('[VRM] generateRiskCode failed: ' . $e->getMessage());

        return null;
    }
}

/**
 * True if any item in the assessment is missing seq_no or risk_code.
 */
function vrm_assessment_needs_risk_code_backfill(mysqli $db, int $assessmentId): bool
{
    if (!vrm_vendor_risk_items_supports_risk_code($db) || $assessmentId <= 0) {
        return false;
    }
    $stmt = mysqli_prepare(
        $db,
        "SELECT 1 FROM vendor_risk_items
         WHERE assessment_id = ?
           AND (risk_code IS NULL OR risk_code = '' OR seq_no IS NULL OR seq_no < 1)
         LIMIT 1"
    );
    if ($stmt === false) {
        return false;
    }
    mysqli_stmt_bind_param($stmt, 'i', $assessmentId);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $needs = ($res && mysqli_fetch_row($res));
    mysqli_stmt_close($stmt);

    return (bool) $needs;
}

/**
 * Backfill missing codes for an assessment when loading UI/API (idempotent).
 */
function vrm_ensure_assessment_risk_codes(mysqli $db, int $assessmentId): void
{
    if (!vrm_assessment_needs_risk_code_backfill($db, $assessmentId)) {
        return;
    }
    vrm_backfill_risk_codes_for_assessment($db, $assessmentId);
}

/**
 * Backfill seq_no / risk_code for one assessment (ordered by id). Uses transaction + row locks.
 *
 * @return array{updated:int,message?:string}
 */
function vrm_backfill_risk_codes_for_assessment(mysqli $db, int $assessmentId): array
{
    if (!vrm_vendor_risk_items_supports_risk_code($db) || $assessmentId <= 0) {
        return ['updated' => 0, 'message' => 'risk_code columns not available'];
    }

    mysqli_begin_transaction($db);
    try {
        $createdAt = vrm_lock_assessment_created_at_for_risk_code($db, $assessmentId);
        if ($createdAt === null) {
            throw new RuntimeException('Assessment not found: ' . $assessmentId);
        }

        $sel = mysqli_prepare(
            $db,
            'SELECT id, seq_no, risk_code FROM vendor_risk_items WHERE assessment_id = ? ORDER BY id ASC FOR UPDATE'
        );
        if ($sel === false) {
            throw new RuntimeException(mysqli_error($db));
        }
        mysqli_stmt_bind_param($sel, 'i', $assessmentId);
        mysqli_stmt_execute($sel);
        $res = mysqli_stmt_get_result($sel);
        $rows = [];
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $rows[] = $r;
        }
        mysqli_stmt_close($sel);

        $upd = mysqli_prepare(
            $db,
            'UPDATE vendor_risk_items SET seq_no = ?, risk_code = ? WHERE id = ? AND assessment_id = ?'
        );
        if ($upd === false) {
            throw new RuntimeException(mysqli_error($db));
        }

        $prefix = vrm_vendor_risk_code_prefix($createdAt);
        $lockName = 'vrm_risk_code_' . $prefix;
        $lockQ = mysqli_query($db, "SELECT GET_LOCK('{$lockName}', 10)");
        $gotLock = $lockQ && ($lockRow = mysqli_fetch_row($lockQ)) && (int) $lockRow[0] === 1;
        if (!$gotLock) {
            throw new RuntimeException('risk_code advisory lock timeout: ' . $lockName);
        }

        try {
            $seq = vrm_next_global_risk_code_seq($db, $prefix) - 1;
            $updated = 0;
            foreach ($rows as $row) {
                $existingCode = trim((string) ($row['risk_code'] ?? ''));
                $existingSeq = (int) ($row['seq_no'] ?? 0);
                if ($existingCode !== '' && $existingSeq > 0) {
                    continue;
                }
                ++$seq;
                $riskCode = vrm_format_vendor_risk_code($createdAt, $seq);
                $id = (int) $row['id'];
                mysqli_stmt_bind_param($upd, 'isii', $seq, $riskCode, $id, $assessmentId);
                if (!mysqli_stmt_execute($upd)) {
                    throw new RuntimeException(mysqli_stmt_error($upd));
                }
                ++$updated;
            }
        } finally {
            mysqli_query($db, "SELECT RELEASE_LOCK('{$lockName}')");
        }
        mysqli_stmt_close($upd);

        if (!mysqli_commit($db)) {
            throw new RuntimeException('Commit failed: ' . mysqli_error($db));
        }

        return ['updated' => $updated];
    } catch (Throwable $e) {
        mysqli_rollback($db);

        return ['updated' => 0, 'message' => $e->getMessage()];
    }
}

/**
 * Control / mitigation text copied from vendor_risk_templates when cloning.
 *
 * @return array{control: string, mitigation: string, residual_impact: string, residual_likelihood: string}
 */
function vrm_load_vendor_risk_template_clone_extras(mysqli $db, int $templateRiskId): array
{
    $extras = ['control' => '', 'mitigation' => '', 'residual_impact' => '', 'residual_likelihood' => ''];
    if ($templateRiskId <= 0) {
        return $extras;
    }

    $cols = [];
    if (vrm_table_has_column($db, 'vendor_risk_templates', 'current_control_measure')) {
        $cols[] = 'current_control_measure';
    }
    if (vrm_table_has_column($db, 'vendor_risk_templates', 'additional_control_measure')) {
        $cols[] = 'additional_control_measure';
    }
    if (vrm_table_has_column($db, 'vendor_risk_templates', 'residual_impact')) {
        $cols[] = 'residual_impact';
    }
    if (vrm_table_has_column($db, 'vendor_risk_templates', 'residual_likelihood')) {
        $cols[] = 'residual_likelihood';
    }
    if ($cols === []) {
        return $extras;
    }

    $sql = 'SELECT ' . implode(', ', $cols) . ' FROM vendor_risk_templates WHERE id = ? LIMIT 1';
    $stmt = mysqli_prepare($db, $sql);
    if ($stmt === false) {
        return $extras;
    }
    mysqli_stmt_bind_param($stmt, 'i', $templateRiskId);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    mysqli_stmt_close($stmt);
    if (!$row) {
        return $extras;
    }

    $extras['control'] = trim((string) ($row['current_control_measure'] ?? ''));
    $extras['mitigation'] = trim((string) ($row['additional_control_measure'] ?? ''));
    $extras['residual_impact'] = trim((string) ($row['residual_impact'] ?? ''));
    $extras['residual_likelihood'] = trim((string) ($row['residual_likelihood'] ?? ''));

    return $extras;
}

/**
 * Insert one vendor_risk_items row cloned from a template (caller may be inside a transaction).
 *
 * @return array{success:bool, id?:int, message?:string}
 */
function vrm_insert_vendor_risk_item_cloned(
    mysqli $db,
    int $assessmentId,
    int $templateRiskId,
    string $title,
    string $description,
    string $impact,
    string $likelihood,
    string $owner,
    string $implementationTeamName = ''
): array {
    $supportsCode = vrm_vendor_risk_items_supports_risk_code($db);
    $alloc = null;
    if ($supportsCode) {
        $alloc = vrm_allocate_next_risk_code($db, $assessmentId);
        if ($alloc === null) {
            return ['success' => false, 'message' => 'Failed to allocate risk code'];
        }
    }

    $owner = trim($owner);
    $implTeamName = trim($implementationTeamName);
    if ($implTeamName !== '') {
        $tail = 'Team: ' . $implTeamName;
        $owner = $owner !== ''
            ? $owner . ' | ' . $tail
            : $tail;
    }

    $cloneExtras = vrm_load_vendor_risk_template_clone_extras($db, $templateRiskId);
    $control = $cloneExtras['control'];
    $mitigation = $cloneExtras['mitigation'];
    $resImpact = $cloneExtras['residual_impact'] !== '' ? $cloneExtras['residual_impact'] : $impact;
    $resLikelihood = $cloneExtras['residual_likelihood'] !== '' ? $cloneExtras['residual_likelihood'] : $likelihood;
    $hasControlCol = vrm_table_has_column($db, 'vendor_risk_items', 'control');
    $hasMitigationCol = vrm_table_has_column($db, 'vendor_risk_items', 'mitigation');

    if ($supportsCode && $alloc !== null) {
        $cols = [
            'assessment_id', 'seq_no', 'risk_code', 'template_risk_id', 'title', 'description',
            'inherent_impact', 'inherent_likelihood', 'current_impact', 'current_likelihood',
            'residual_impact', 'residual_likelihood', 'status', 'owner',
        ];
        $placeholders = array_fill(0, count($cols), '?');
        $types = 'iisissssssss';
        $values = [
            $assessmentId,
            (int) $alloc['seq_no'],
            (string) $alloc['risk_code'],
            $templateRiskId,
            $title,
            $description,
            $impact,
            $likelihood,
            $impact,
            $likelihood,
            $resImpact,
            $resLikelihood,
        ];
        $statusOpen = 'Open';
        $values[] = $statusOpen;
        $values[] = $owner;
        $types .= 'ss';
        if ($hasControlCol) {
            $cols[] = 'control';
            $placeholders[] = '?';
            $values[] = $control;
            $types .= 's';
        }
        if ($hasMitigationCol) {
            $cols[] = 'mitigation';
            $placeholders[] = '?';
            $values[] = $mitigation;
            $types .= 's';
        }
        $sql = 'INSERT INTO vendor_risk_items (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $placeholders) . ')';
        $stmt = mysqli_prepare($db, $sql);
        if ($stmt === false) {
            return ['success' => false, 'message' => mysqli_error($db)];
        }
        mysqli_stmt_bind_param($stmt, $types, ...$values);
    } else {
        $cols = [
            'assessment_id', 'template_risk_id', 'title', 'description', 'inherent_impact', 'inherent_likelihood',
            'current_impact', 'current_likelihood', 'residual_impact', 'residual_likelihood', 'status', 'owner',
        ];
        $placeholders = array_fill(0, count($cols), '?');
        $types = 'iisssssssss';
        $values = [
            $assessmentId,
            $templateRiskId,
            $title,
            $description,
            $impact,
            $likelihood,
            $impact,
            $likelihood,
            $resImpact,
            $resLikelihood,
        ];
        $statusOpen = 'Open';
        $values[] = $statusOpen;
        $values[] = $owner;
        $types .= 'ss';
        if ($hasControlCol) {
            $cols[] = 'control';
            $placeholders[] = '?';
            $values[] = $control;
            $types .= 's';
        }
        if ($hasMitigationCol) {
            $cols[] = 'mitigation';
            $placeholders[] = '?';
            $values[] = $mitigation;
            $types .= 's';
        }
        $sql = 'INSERT INTO vendor_risk_items (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $placeholders) . ')';
        $stmt = mysqli_prepare($db, $sql);
        if ($stmt === false) {
            return ['success' => false, 'message' => mysqli_error($db)];
        }
        mysqli_stmt_bind_param($stmt, $types, ...$values);
    }

    if (!mysqli_stmt_execute($stmt)) {
        $err = mysqli_stmt_error($stmt);
        mysqli_stmt_close($stmt);

        return ['success' => false, 'message' => $err];
    }
    $newId = (int) mysqli_insert_id($db);
    mysqli_stmt_close($stmt);

    return ['success' => true, 'id' => $newId, 'risk_code' => $alloc['risk_code'] ?? null];
}
