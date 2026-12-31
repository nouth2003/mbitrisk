<?php


require_once(realpath(__DIR__ . '/risk_id_helper.php'));
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Canonical approval_status layer — single source of truth for risks.approval_status.
 *
 * Stored values: DRAFT | PENDING_APPROVAL | APPROVED | REJECTED
 */

const RISK_APPROVAL_STATUS_DRAFT = 'DRAFT';
const RISK_APPROVAL_STATUS_PENDING_APPROVAL = 'PENDING_APPROVAL';
const RISK_APPROVAL_STATUS_APPROVED = 'APPROVED';
const RISK_APPROVAL_STATUS_REJECTED = 'REJECTED';

/** @return string[] */
function risk_approval_status_valid_values(): array
{
    return [
        RISK_APPROVAL_STATUS_DRAFT,
        RISK_APPROVAL_STATUS_PENDING_APPROVAL,
        RISK_APPROVAL_STATUS_APPROVED,
        RISK_APPROVAL_STATUS_REJECTED,
    ];
}

function risk_approval_status_schema_ready(): bool
{
    return function_exists('field_exists_in_table')
        && field_exists_in_table('approval_status', 'risks');
}

/**
 * Normalize any raw/imported/legacy value to a canonical approval_status.
 */
function risk_normalize_approval_status($raw_status): string
{
    $key = strtolower(trim((string) $raw_status));

    if ($key === '' || $key === 'null') {
        return RISK_APPROVAL_STATUS_DRAFT;
    }

    $map = [
        'draft' => RISK_APPROVAL_STATUS_DRAFT,

        'pending' => RISK_APPROVAL_STATUS_PENDING_APPROVAL,
        'pending approval' => RISK_APPROVAL_STATUS_PENDING_APPROVAL,
        'pending_approval' => RISK_APPROVAL_STATUS_PENDING_APPROVAL,
        'waiting' => RISK_APPROVAL_STATUS_PENDING_APPROVAL,
        'escalated' => RISK_APPROVAL_STATUS_PENDING_APPROVAL,

        'approved' => RISK_APPROVAL_STATUS_APPROVED,
        'done' => RISK_APPROVAL_STATUS_APPROVED,
        'approve' => RISK_APPROVAL_STATUS_APPROVED,

        'rejected' => RISK_APPROVAL_STATUS_REJECTED,
        'denied' => RISK_APPROVAL_STATUS_REJECTED,
        'reject' => RISK_APPROVAL_STATUS_REJECTED,
    ];

    if (isset($map[$key])) {
        return $map[$key];
    }

    $upper = strtoupper(str_replace(' ', '_', $key));
    if (in_array($upper, risk_approval_status_valid_values(), true)) {
        return $upper;
    }

    // Legacy DB value before migration.
    if ($upper === 'PENDING') {
        return RISK_APPROVAL_STATUS_PENDING_APPROVAL;
    }

    return RISK_APPROVAL_STATUS_DRAFT;
}

/**
 * Whether a raw spreadsheet value looks like approval status (not lifecycle status).
 */
function risk_raw_looks_like_approval_status(?string $raw): bool
{
    $key = strtolower(trim((string) $raw));
    if ($key === '') {
        return false;
    }

    $approval_tokens = [
        'draft', 'pending', 'pending approval', 'pending_approval', 'waiting',
        'approved', 'done', 'approve', 'rejected', 'denied', 'reject', 'escalated',
    ];

    return in_array($key, $approval_tokens, true);
}

/**
 * @return string DRAFT|PENDING_APPROVAL|APPROVED|REJECTED
 */
function risk_get_approval_status(int $risk_id): string
{
    if ($risk_id <= 0 || !risk_approval_status_schema_ready()) {
        return RISK_APPROVAL_STATUS_DRAFT;
    }

    $internal_id = risk_parse_input_id($risk_id);

    $db = db_open();
    $stmt = $db->prepare('SELECT approval_status FROM risks WHERE id = :id LIMIT 1');
    $stmt->bindValue(':id', $internal_id, PDO::PARAM_INT);
    $stmt->execute();
    $raw = $stmt->fetchColumn();
    db_close($db);

    return risk_normalize_approval_status(is_string($raw) ? $raw : '');
}

function risk_set_approval_status(int $risk_id, string $status, ?PDO $db = null): bool
{
    if ($risk_id <= 0 || !risk_approval_status_schema_ready()) {
        return false;
    }

    $internal_id = risk_parse_input_id($risk_id);
    $normalized = risk_normalize_approval_status($status);

    $own_db = $db === null;
    if ($own_db) {
        $db = db_open();
    }

    $stmt = $db->prepare('UPDATE risks SET approval_status = :approval_status WHERE id = :id');
    $stmt->bindValue(':approval_status', $normalized, PDO::PARAM_STR);
    $stmt->bindValue(':id', $internal_id, PDO::PARAM_INT);
    $ok = $stmt->execute();

    if ($ok && $own_db && function_exists('sync_lifecycle_from_approval_and_status')) {
        sync_lifecycle_from_approval_and_status($db, $internal_id);
        db_close($db);
    }

    return (bool) $ok;
}

function risk_is_pending_approval(int $risk_id): bool
{
    return risk_get_approval_status($risk_id) === RISK_APPROVAL_STATUS_PENDING_APPROVAL;
}

function risk_is_draft_approval(int $risk_id): bool
{
    return risk_get_approval_status($risk_id) === RISK_APPROVAL_STATUS_DRAFT;
}

function risk_is_approved_approval(int $risk_id): bool
{
    return risk_get_approval_status($risk_id) === RISK_APPROVAL_STATUS_APPROVED;
}

function risk_is_rejected_approval(int $risk_id): bool
{
    return risk_get_approval_status($risk_id) === RISK_APPROVAL_STATUS_REJECTED;
}

/**
 * SQL fragment: risk row is awaiting approval decision.
 */
function risk_approval_status_sql_pending_condition(string $alias = 'r'): string
{
    $safe_alias = preg_replace('/[^a-zA-Z0-9_]/', '', $alias) ?: 'r';
    $col = "{$safe_alias}.approval_status";

    return "(
        {$col} = '" . RISK_APPROVAL_STATUS_PENDING_APPROVAL . "'
        OR {$col} = 'PENDING'
        OR {$col} = 'ESCALATED'
    )";
}

/**
 * Reporting filter dropdown values.
 *
 * @return string[]
 */
function risk_approval_status_reporting_filter_values(): array
{
    return [
        RISK_APPROVAL_STATUS_DRAFT,
        RISK_APPROVAL_STATUS_PENDING_APPROVAL,
        RISK_APPROVAL_STATUS_APPROVED,
        RISK_APPROVAL_STATUS_REJECTED,
        'ALL',
    ];
}

function risk_approval_status_reporting_filter_label(string $value): string
{
    global $lang;

    $value = risk_normalize_approval_status($value);
    if ($value === 'ALL') {
        return $lang['All'] ?? 'All';
    }

    $labels = [
        RISK_APPROVAL_STATUS_DRAFT => $lang['ApprovalDraft'] ?? 'Draft',
        RISK_APPROVAL_STATUS_PENDING_APPROVAL => $lang['ApprovalPending'] ?? 'Pending Approval',
        RISK_APPROVAL_STATUS_APPROVED => $lang['ApprovalApproved'] ?? 'Approved',
        RISK_APPROVAL_STATUS_REJECTED => $lang['ApprovalRejected'] ?? 'Rejected',
    ];

    return $labels[$value] ?? $value;
}

/**
 * SQL condition for reporting approval_status filter.
 */
function risk_approval_status_reporting_filter_condition(string $filter, string $alias = ''): string
{
    if (!risk_approval_status_schema_ready()) {
        return '1=1';
    }

    $safe_alias = $alias !== '' ? preg_replace('/[^a-zA-Z0-9_]/', '', $alias) . '.' : '';
    $filter = strtoupper(trim($filter));

    if ($filter === 'ALL' || $filter === '') {
        return '1=1';
    }

    $canonical = risk_normalize_approval_status($filter);

    if ($canonical === RISK_APPROVAL_STATUS_PENDING_APPROVAL) {
        return risk_approval_status_sql_pending_condition($alias !== '' ? $alias : 'r');
    }

    return "{$safe_alias}approval_status = '" . $canonical . "'";
}

/**
 * Default approval_status for newly imported risks when spreadsheet provides no value.
 */
function risk_import_default_approval_status(): string
{
    return RISK_APPROVAL_STATUS_PENDING_APPROVAL;
}
