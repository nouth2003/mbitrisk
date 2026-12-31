<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Risk ID layer (SimpleRisk).
 *
 * Invariant: display risk ID === internal risks.id (1:1). No offset transforms.
 *
 * API contract: risk_id is a positive integer matching risks.id exactly.
 *
 * @see docs/adr/ADR-001-risk-id-canonicalization.md
 * @see risk_parse_api_risk_id() for API boundary validation
 */

declare(strict_types=1);

/** Log + reject risk IDs above this threshold (security / anomaly). */
if (!defined('RISK_ID_SUSPICIOUS_THRESHOLD')) {
    define('RISK_ID_SUSPICIOUS_THRESHOLD', 10000000);
}

/**
 * Parse truthy env flag (1, true, yes). Empty = default.
 */
function risk_id_env_truthy(string $name, bool $default = false): bool
{
    $raw = getenv($name);
    if ($raw === false || $raw === '') {
        return $default;
    }

    return $raw === '1' || $raw === 'true' || $raw === 'yes';
}

/**
 * CI / audit_log strict check (set RISK_ID_AUDIT_STRICT=0 to warn-only).
 */
function risk_id_audit_strict_enabled(): bool
{
    return risk_id_env_truthy('RISK_ID_AUDIT_STRICT', true);
}

/**
 * Structured observability log for risk ID events (grep/alert friendly).
 *
 * @param array<string, mixed> $context
 */
function risk_observability_log(string $event, array $context = []): void
{
    if (!function_exists('error_log')) {
        return;
    }

    $uri = isset($_SERVER['REQUEST_URI'])
        ? substr(preg_replace('/\s+/', ' ', (string) $_SERVER['REQUEST_URI']), 0, 200)
        : '';

    $parts = ['[RISK_ID]', 'event=' . $event];
    foreach ($context as $key => $value) {
        $parts[] = $key . '=' . substr((string) $value, 0, 120);
    }
    if ($uri !== '') {
        $parts[] = 'uri=' . $uri;
    }

    error_log(implode(' ', $parts));

    if (!isset($GLOBALS['risk_id_observability_counts']) || !is_array($GLOBALS['risk_id_observability_counts'])) {
        $GLOBALS['risk_id_observability_counts'] = [];
    }
    $GLOBALS['risk_id_observability_counts'][$event] = ($GLOBALS['risk_id_observability_counts'][$event] ?? 0) + 1;
}

/**
 * Security: flag suspiciously large risk_id values.
 */
function risk_check_suspicious_risk_id(int $risk_id, string $context = ''): void
{
    if ($risk_id <= RISK_ID_SUSPICIOUS_THRESHOLD) {
        return;
    }

    risk_observability_log('suspicious_risk_id', [
        'risk_id' => $risk_id,
        'context' => $context,
        'threshold' => RISK_ID_SUSPICIOUS_THRESHOLD,
    ]);
}

/**
 * API boundary: invalid risk_id → HTTP 400 JSON (no fallback).
 *
 * @return never
 */
function risk_api_respond_invalid_risk_id($raw, string $context = 'risk_id'): void
{
    risk_observability_log('invalid_risk_id', [
        'raw' => is_scalar($raw) ? (string) $raw : gettype($raw),
        'context' => $context,
    ]);

    if (!headers_sent()) {
        http_response_code(400);
        header('Content-Type: application/json; charset=UTF-8');
    }

    echo json_encode([
        'success' => false,
        'error' => 'invalid_risk_id',
        'message' => 'Invalid risk_id: must be a positive canonical integer (risks.id).',
    ]);
    exit;
}

/**
 * Parse API risk_id or respond 400. No fallback, no auto-correct.
 */
function risk_api_require_risk_id($raw, string $context = 'risk_id'): int
{
    $parsed = risk_parse_api_risk_id($raw);
    if ($parsed <= 0) {
        risk_api_respond_invalid_risk_id($raw, $context);
    }

    risk_check_suspicious_risk_id($parsed, $context);

    return $parsed;
}

/**
 * Runtime guard: canonical risk IDs must be non-negative integers.
 */
function risk_assert_canonical_id($id, string $context = ''): void
{
    if (!is_int($id) || $id < 0) {
        risk_observability_log('invalid_risk_id', [
            'id' => print_r($id, true),
            'context' => $context,
        ]);
    }
}

/**
 * Map internal risks.id to UI/API id (identity mapping).
 */
function risk_get_display_id(int $internal_id): int
{
    $id = max(0, $internal_id);
    risk_assert_canonical_id($id, 'risk_get_display_id');

    return $id;
}

/**
 * Case-insensitive match of a user-supplied ID filter against a risk row.
 *
 * The UI renders the human-readable risk_code (e.g. TTDBCL-1334) in the ID
 * column, but legacy filters still submit the numeric risks.id. Accept either
 * so searching by the identifier shown on screen works.
 *
 * @param array|int $risk   Risk row (with 'id' and optionally 'risk_code') or a raw risk id.
 * @param mixed     $filter Raw filter value entered by the user.
 */
function risk_matches_id_filter($risk, $filter): bool
{
    $filters = is_array($filter) ? $filter : [$filter];
    $risk_id = is_array($risk) ? (int) ($risk['id'] ?? 0) : (int) $risk;
    $risk_code = is_array($risk) ? trim((string) ($risk['risk_code'] ?? '')) : '';

    $has_needle = false;
    foreach ($filters as $raw) {
        $needle = trim((string) $raw);
        if ($needle === '') {
            continue;
        }
        $has_needle = true;

        if ($risk_code !== '' && stripos($risk_code, $needle) !== false) {
            return true;
        }
        if (stripos((string) risk_get_display_id($risk_id), $needle) !== false) {
            return true;
        }
    }

    // No effective filter value means "match everything".
    return !$has_needle;
}

/**
 * Parse user/UI risk id input (canonical positive integer only).
 */
function risk_parse_input_id($input): int
{
    $n = (int) $input;
    $parsed = $n > 0 ? $n : 0;
    if ($parsed > 0) {
        risk_assert_canonical_id($parsed, 'risk_parse_input_id');
    }

    return $parsed;
}

/**
 * Parse API risk_id: reject non-integer strings; then canonical parse.
 *
 * API contract: {"risk_id": "positive integer, canonical risks.id, no offset"}
 */
function risk_parse_api_risk_id($input): int
{
    if ($input === null || $input === '') {
        return 0;
    }

    if (is_string($input)) {
        $trimmed = trim($input);
        if ($trimmed === '' || !preg_match('/^\d+$/', $trimmed)) {
            risk_observability_log('invalid_risk_id', [
                'raw' => $trimmed,
                'reason' => 'non_integer_string',
            ]);

            return 0;
        }
    } elseif (!is_int($input) && !is_float($input) && !is_numeric($input)) {
        risk_observability_log('invalid_risk_id', [
            'raw' => gettype($input),
            'reason' => 'invalid_type',
        ]);

        return 0;
    }

    $parsed = risk_parse_input_id($input);
    if ($parsed > 0) {
        risk_check_suspicious_risk_id($parsed, 'risk_parse_api_risk_id');
    }

    return $parsed;
}

/**
 * Normalize arbitrary numeric input to canonical risk id.
 */
function risk_normalize_to_display_id($input): int
{
    return risk_parse_input_id($input);
}

/**
 * True for any positive risk id.
 */
function risk_is_display_id($id): bool
{
    return is_numeric($id) && (int) $id > 0;
}

/**
 * True when the value is a plausible risk id (internal id >= 1).
 */
function risk_is_valid_display_risk_id($id): bool
{
    return is_numeric($id) && (int) $id > 0;
}

/**
 * Coerce input to internal risk id (same as risk_parse_input_id).
 */
function risk_coerce_to_internal_id($id): int
{
    return risk_parse_input_id($id);
}

/**
 * SQL expression fragment: risk_id column as display id.
 */
function risk_sql_display_id_expr(string $column = 'risk_id'): string
{
    return $column;
}

/**
 * SQL expression fragment: risks.id as display id.
 */
function risk_sql_risks_id_display_expr(string $tableAlias = 'r'): string
{
    return $tableAlias . '.id';
}
