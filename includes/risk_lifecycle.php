<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Business-level risk lifecycle derived from approval_status + technical status.
 */

function risk_lifecycle_stage_column_ready(): bool
{
    static $ready = null;

    if ($ready === null) {
        $ready = function_exists('field_exists_in_table')
            && field_exists_in_table('lifecycle_stage', 'risks');
    }

    return $ready;
}

/**
 * Derive lifecycle stage from approval workflow + technical status (single source of truth).
 */
function derive_lifecycle_stage(string $status, ?string $approval_status = null, ?int $approval_level = null): string
{
    switch ($status) {
        case 'Closed':
            return 'closed';
        case 'Reopened':
            return 'reopened';
        case 'Treated':
            return 'treated';
        case 'Mitigation Planned':
            return 'active';
        case 'Mgmt Reviewed':
            return 'approved';
    }

    if (function_exists('risk_approval_columns_ready') && risk_approval_columns_ready()) {
        $approval = strtoupper(trim((string)$approval_status));

        if ($approval === 'PENDING' || $approval === 'DRAFT') {
            return 'submitted';
        }
        if ($approval === 'APPROVED') {
            return 'approved';
        }
        if ($approval === 'REJECTED') {
            return 'draft';
        }
    }

    return 'draft';
}

/**
 * Legacy status-only mapping (fallback when approval columns absent).
 * Untreated no longer maps to submitted.
 */
function map_status_to_lifecycle(string $status): string
{
    return derive_lifecycle_stage($status, null, null);
}

/**
 * Human-readable lifecycle stage label for dashboards and reports.
 */
function lifecycle_stage_label(string $stage): string
{
    global $lang;

    static $labels = [
        'draft' => 'Draft',
        'submitted' => 'Submitted',
        'approved' => 'Approved',
        'active' => 'Active',
        'treated' => 'Treated',
        'closed' => 'Closed',
        'reopened' => 'Reopened',
    ];

    $lang_keys = [
        'draft' => 'LifecycleDraft',
        'submitted' => 'LifecycleSubmitted',
        'approved' => 'LifecycleApproved',
        'active' => 'LifecycleActive',
        'treated' => 'LifecycleTreated',
        'closed' => 'LifecycleClosed',
        'reopened' => 'LifecycleReopened',
    ];

    $normalized = strtolower(trim($stage));

    if (isset($lang_keys[$normalized], $lang[$lang_keys[$normalized]])) {
        return $lang[$lang_keys[$normalized]];
    }

    return $labels[$normalized] ?? ucfirst($normalized);
}

/**
 * SQL condition for open (non-closed) risks.
 */
function risk_lifecycle_open_where_sql(string $alias = 'a'): string
{
    if (risk_lifecycle_stage_column_ready()) {
        return "{$alias}.lifecycle_stage != 'closed'";
    }

    return "{$alias}.status != \"Closed\"";
}

/**
 * SQL condition for closed risks.
 */
function risk_lifecycle_closed_where_sql(string $alias = 'a'): string
{
    if (risk_lifecycle_stage_column_ready()) {
        return "{$alias}.lifecycle_stage = 'closed'";
    }

    return "{$alias}.status = \"Closed\"";
}

/**
 * SQL condition for submitted (pending approval) risks.
 */
function risk_lifecycle_submitted_where_sql(string $alias = 'a'): string
{
    if (function_exists('risk_approval_columns_ready') && risk_approval_columns_ready()) {
        if (function_exists('risk_approval_status_sql_pending_condition')) {
            require_once realpath(__DIR__ . '/risk_approval_status.php');

            return risk_approval_status_sql_pending_condition($alias);
        }
        $safe_alias = preg_replace('/[^a-zA-Z0-9_]/', '', $alias);

        return "UPPER(TRIM({$safe_alias}.approval_status)) = 'PENDING_APPROVAL'";
    }

    if (risk_lifecycle_stage_column_ready()) {
        return "{$alias}.lifecycle_stage = 'submitted'";
    }

    return '0';
}

/**
 * Field name used when grouping pie charts by lifecycle/status.
 */
function risk_lifecycle_pie_group_field(): string
{
    return risk_lifecycle_stage_column_ready() ? 'lifecycle_stage' : 'status';
}

/**
 * SELECT fragment for lifecycle pie charts.
 */
function risk_lifecycle_pie_select_sql(string $alias = 'a'): string
{
    $field = risk_lifecycle_pie_group_field();

    return "{$alias}.{$field}";
}

/**
 * @deprecated Use sync_lifecycle_from_approval_and_status() in risk_approval.php
 */
function sync_risk_lifecycle_stage($db, int $risk_id, ?string $status = null): void
{
    if (function_exists('sync_lifecycle_from_approval_and_status')) {
        sync_lifecycle_from_approval_and_status($db, $risk_id, $status);
        return;
    }

    if (!risk_lifecycle_stage_column_ready()) {
        return;
    }

    if ($status === null) {
        $stmt = $db->prepare('SELECT status FROM risks WHERE id = :id');
        $stmt->bindParam(':id', $risk_id, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return;
        }

        $status = (string)$row['status'];
    }

    $lifecycle_stage = derive_lifecycle_stage($status);

    $stmt = $db->prepare('UPDATE risks SET lifecycle_stage = :lifecycle_stage WHERE id = :id');
    $stmt->bindParam(':lifecycle_stage', $lifecycle_stage, PDO::PARAM_STR);
    $stmt->bindParam(':id', $risk_id, PDO::PARAM_INT);
    $stmt->execute();
}

/**
 * Backfill lifecycle_stage for all risks (used by upgrade migration).
 */
function risk_lifecycle_backfill_all($db): void
{
    if (function_exists('risk_approval_backfill_lifecycle')) {
        risk_approval_backfill_lifecycle($db);
        return;
    }

    if (!risk_lifecycle_stage_column_ready()) {
        return;
    }

    $stmt = $db->query('SELECT id, status FROM risks');
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $update = $db->prepare('UPDATE risks SET lifecycle_stage = :lifecycle_stage WHERE id = :id');

    foreach ($rows as $row) {
        $lifecycle = derive_lifecycle_stage((string)$row['status']);
        $update->bindParam(':lifecycle_stage', $lifecycle, PDO::PARAM_STR);
        $update->bindParam(':id', $row['id'], PDO::PARAM_INT);
        $update->execute();
    }
}

/**
 * Business lifecycle filter values (mapped from risks.status).
 *
 * @return string[]
 */
function reporting_risk_lifecycle_filter_values(): array
{
    return ['IDENTIFIED', 'ASSESSED', 'PLANNED', 'TREATED', 'MONITORED', 'CLOSED'];
}

/**
 * Active lifecycle filter from ?lifecycle= GET (empty = all).
 */
function reporting_risk_lifecycle_filter_from_request(): string
{
    $lifecycle = isset($_GET['lifecycle']) ? strtoupper(trim((string)$_GET['lifecycle'])) : '';
    if ($lifecycle === '' || $lifecycle === 'ALL') {
        return '';
    }

    return in_array($lifecycle, reporting_risk_lifecycle_filter_values(), true) ? $lifecycle : '';
}

/**
 * SQL condition for a business lifecycle bucket (status-based, case-insensitive).
 */
function getLifecycleCondition($lifecycle, string $alias = ''): string
{
    $safe_alias = $alias !== '' ? preg_replace('/[^a-zA-Z0-9_]/', '', $alias) . '.' : '';
    $status_lower = 'LOWER(' . $safe_alias . 'status)';

    switch (strtoupper(trim((string)$lifecycle))) {
        case 'IDENTIFIED':
            return "{$status_lower} IN ('new','reopened','imported')";
        case 'ASSESSED':
            return "{$status_lower} = 'mgmt reviewed'";
        case 'PLANNED':
            return "{$status_lower} = 'mitigation planned'";
        case 'TREATED':
            return "{$status_lower} = 'treated'";
        case 'MONITORED':
            return "{$status_lower} = 'untreated'";
        case 'CLOSED':
            return "{$status_lower} = 'closed'";
        default:
            return '1=1';
    }
}

/**
 * AND (...) fragment for pie/dashboard queries.
 */
function reporting_risk_lifecycle_filter_sql(string $alias = 'a', ?string $lifecycle = null): string
{
    $lifecycle = $lifecycle ?? reporting_risk_lifecycle_filter_from_request();
    if ($lifecycle === '') {
        return '';
    }

    $condition = getLifecycleCondition($lifecycle, $alias);

    return $condition === '1=1' ? '' : ' AND (' . $condition . ')';
}

/**
 * CASE expression mapping risks.status → business lifecycle bucket.
 */
function reporting_risk_business_lifecycle_case_sql(string $alias = 'a'): string
{
    $safe_alias = preg_replace('/[^a-zA-Z0-9_]/', '', $alias);
    $status_lower = 'LOWER(' . $safe_alias . '.status)';

    return "CASE
        WHEN {$status_lower} IN ('new','reopened','imported') THEN 'IDENTIFIED'
        WHEN {$status_lower} = 'mgmt reviewed' THEN 'ASSESSED'
        WHEN {$status_lower} = 'mitigation planned' THEN 'PLANNED'
        WHEN {$status_lower} = 'treated' THEN 'TREATED'
        WHEN {$status_lower} = 'untreated' THEN 'MONITORED'
        WHEN {$status_lower} = 'closed' THEN 'CLOSED'
        ELSE 'OTHER'
    END";
}

/**
 * Human-readable label for the active lifecycle filter.
 */
function reporting_risk_lifecycle_filter_label(?string $lifecycle = null): string
{
    $lifecycle = strtoupper(trim((string)($lifecycle ?? reporting_risk_lifecycle_filter_from_request())));

    return $lifecycle !== '' ? $lifecycle : 'ALL';
}
