<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once __DIR__ . '/ce_control_library_db.php';

/**
 * Metadata catalog for AI / compliance helpers.
 * Uses ce_control_library (DB) as the single source of truth.
 *
 * @return array<string, array<string, mixed>>
 */
function ce_iso_control_library(): array
{
    static $library = null;
    if ($library !== null) {
        return $library;
    }

    $library = [];
    if (function_exists('table_exists') && table_exists('ce_control_library')) {
        foreach (get_control_library(null, null, 'active') as $row) {
            $ref = (string) ($row['control_id'] ?? '');
            if ($ref === '') {
                continue;
            }
            $library[$ref] = ce_iso_control_library_row_to_legacy_meta($row);
        }
    }

    return $library;
}

/**
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function ce_iso_control_library_row_to_legacy_meta(array $row): array
{
    $cia = (array) ($row['cia'] ?? []);
    $affects = [];
    if (ce_control_library_level_rank((string) ($cia['C'] ?? 'medium')) >= 2) {
        $affects[] = 'C';
    }
    if (ce_control_library_level_rank((string) ($cia['I'] ?? 'medium')) >= 2) {
        $affects[] = 'I';
    }
    if (ce_control_library_level_rank((string) ($cia['A'] ?? 'medium')) >= 2) {
        $affects[] = 'A';
    }

    return [
        'name' => (string) ($row['title'] ?? $row['name'] ?? ''),
        'title' => (string) ($row['title'] ?? $row['name'] ?? ''),
        'description' => (string) ($row['description'] ?? ''),
        'framework' => (string) ($row['framework'] ?? ''),
        'domain' => (string) ($row['domain'] ?? ''),
        'category' => (string) ($row['category'] ?? ''),
        'type' => (string) ($row['category'] ?? 'preventive'),
        'affects' => $affects,
        'cia' => $cia,
        'categories' => (array) ($row['tags'] ?? []),
        'tags' => (array) ($row['tags'] ?? []),
        'threats' => array_map(
            static function ($threat): string {
                if (is_array($threat)) {
                    return (string) ($threat['name'] ?? '');
                }

                return (string) $threat;
            },
            (array) ($row['threats'] ?? [])
        ),
        'ai_summary' => (string) ($row['ai_summary'] ?? ''),
        'ai_keywords' => (array) ($row['ai_keywords'] ?? []),
        'maps_to_risk_categories' => (array) ($row['tags'] ?? []),
    ];
}

/**
 * @return array<string, array<string, mixed>>
 */
function ce_iso_control_library_static_data(): array
{
    return ce_iso_control_library();
}

/**
 * @return array<string, mixed>|null
 */
function ce_iso_control_get(string $control_ref): ?array
{
    $lib = ce_iso_control_library();

    return $lib[$control_ref] ?? null;
}

/**
 * Map framework_controls.control_number to ISO ref when possible.
 */
function ce_iso_normalize_control_ref(string $control_number): string
{
    $n = trim($control_number);
    if (preg_match('/A\.\d+\.\d+/i', $n, $m)) {
        return 'ISO27001-' . $m[0];
    }

    return $n;
}
