<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once realpath(__DIR__ . '/vrm_lang.php');
require_once realpath(__DIR__ . '/vrm_risk_code.php');
require_once realpath(__DIR__ . '/vrm_risk_score.php');

if (!function_exists('vrm_export_table_has_column')) {
    function vrm_export_table_has_column(mysqli $db, string $table, string $column): bool
    {
        static $cache = [];
        $key = $table . '.' . $column;
        if (array_key_exists($key, $cache)) {
            return $cache[$key];
        }
        $t = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
        $c = mysqli_real_escape_string($db, $column);
        $q = mysqli_query($db, "SHOW COLUMNS FROM `{$t}` LIKE '{$c}'");
        $cache[$key] = ($q && mysqli_num_rows($q) > 0);

        return $cache[$key];
    }
}

if (!function_exists('vrm_export_first_text')) {
    function vrm_export_first_text(mixed ...$candidates): string
    {
        foreach ($candidates as $candidate) {
            if ($candidate === null) {
                continue;
            }
            if (!is_scalar($candidate)) {
                return (string) json_encode($candidate, JSON_UNESCAPED_UNICODE);
            }
            $value = trim((string) $candidate);
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }
}

if (!function_exists('vrm_export_bootstrap_language')) {
    function vrm_export_bootstrap_language(): void
    {
        if (function_exists('simplerisk_reload_language')) {
            simplerisk_reload_language();
        }
    }
}

if (!function_exists('vrm_export_assessment_column_label')) {
    function vrm_export_assessment_column_label(string $columnKey): string
    {
        static $map = [
            'risk_code' => ['RiskID', 'Risk ID'],
            'title' => ['Subject', 'Risk subject'],
            'description' => ['Description', 'Description'],
            'current_control_measure' => ['VrmCurrentControlMeasures', 'Current control measures'],
            'inherent_risk_score' => ['VrmInherentRiskShort', 'Inherent risk'],
            'additional_control_measure' => ['VrmAdditionalMitigationMeasures', 'Additional mitigation measures'],
            'implementation_team' => ['VrmImplementationTeam', 'Implementation responsibility (team)'],
            'coordinator_team' => ['VrmCoordinatorTeam', 'Trách nhiệm phối hợp'],
            'residual_risk_score' => ['VrmResidualRiskShort', 'Residual risk'],
        ];
        $pair = $map[$columnKey] ?? [$columnKey, $columnKey];

        return vrm_lang($pair[0], $pair[1]);
    }
}

if (!function_exists('vrm_export_risk_item_cell_string')) {
    function vrm_export_risk_item_cell_string(array $row, string $exportColumn): string
    {
        $value = null;
        switch ($exportColumn) {
            case 'current_control_measure':
                return vrm_export_first_text(
                    $row['current_control_measure'] ?? null,
                    $row['control'] ?? null,
                    $row['tmpl_ccm'] ?? null
                );
            case 'additional_control_measure':
                return vrm_export_first_text(
                    $row['additional_control_measure'] ?? null,
                    $row['mitigation'] ?? null,
                    $row['tmpl_acm'] ?? null
                );
            case 'implementation_team':
                $fromOwner = '';
                $ownerRaw = (string) ($row['owner'] ?? '');
                if ($ownerRaw !== '') {
                    if (preg_match('/^\s*Team:\s*(.+?)(?=\s*\|\s*ETA:|$)/us', $ownerRaw, $matches)) {
                        $fromOwner = trim($matches[1]);
                    } elseif (preg_match('/\|\s*Team:\s*([^|]+?)(?=\s*\|\s*ETA:|$)/u', $ownerRaw, $matches)) {
                        $fromOwner = trim($matches[1]);
                    }
                }

                return vrm_export_first_text(
                    $row['implementation_team_name'] ?? null,
                    $row['item_team_name'] ?? null,
                    $row['tmpl_implementation_team_name'] ?? null,
                    $fromOwner !== '' ? $fromOwner : null
                );
            case 'coordinator_team':
                return (string) ($row['coordinator_responsibility'] ?? '');
            case 'inherent_risk_score':
                return vrm_score25_to_five_level_label($row['inherent_risk_score'] ?? 0);
            case 'residual_risk_score':
                return vrm_score25_to_five_level_label($row['residual_risk_score'] ?? 0);
            case 'template_risk_id':
                $value = $row['template_risk_id'] ?? $row['risk_template_id'] ?? '';
                break;
            case 'id':
            case 'risk_code':
                $value = vrm_risk_item_display_id($row);
                break;
            default:
                $value = $row[$exportColumn] ?? '';
        }

        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (!is_scalar($value)) {
            return (string) json_encode($value, JSON_UNESCAPED_UNICODE);
        }

        return (string) $value;
    }
}

/**
 * Build the canonical assessment export dataset shared by Excel and PDF.
 *
 * @return array{
 *   columns:list<string>,
 *   headers:array<string,string>,
 *   items:list<array<string,mixed>>,
 *   rows:list<array<string,string>>,
 *   load_error:string
 * }
 */
function vrm_export_assessment_data(mysqli $db, int $assessmentId): array
{
    if (!function_exists('vrm_resolve_coordinator_responsibility')) {
        require_once realpath(__DIR__ . '/vrm_vendor_risk_item_display.php');
    }

    $items = [];
    $exportLoadError = '';
    $tplSelect = ['rt.category AS template_category'];
    if (vrm_export_table_has_column($db, 'vendor_risk_templates', 'implementation_team_id')) {
        $tplSelect[] = 'rt.implementation_team_id AS tmpl_impl_team_id';
    }
    if (vrm_export_table_has_column($db, 'vendor_risk_templates', 'implementation_time')) {
        $tplSelect[] = 'rt.implementation_time AS tmpl_impl_time';
    }
    if (vrm_export_table_has_column($db, 'vendor_risk_templates', 'current_control_measure')) {
        $tplSelect[] = 'rt.current_control_measure AS tmpl_ccm';
    }
    if (vrm_export_table_has_column($db, 'vendor_risk_templates', 'additional_control_measure')) {
        $tplSelect[] = 'rt.additional_control_measure AS tmpl_acm';
    }
    $teamJoins = '';
    if (vrm_export_table_has_column($db, 'vendor_risk_items', 'implementation_team_id')) {
        $teamJoins .= ' LEFT JOIN `team` ri_impl_team ON ri_impl_team.`value` = ri.implementation_team_id ';
        $tplSelect[] = 'ri_impl_team.name AS implementation_team_name';
    }
    if (vrm_export_table_has_column($db, 'vendor_risk_items', 'team_id')) {
        $teamJoins .= ' LEFT JOIN `team` ri_team ON ri_team.`value` = ri.team_id ';
        $tplSelect[] = 'ri_team.name AS item_team_name';
    }
    if (vrm_export_table_has_column($db, 'vendor_risk_templates', 'implementation_team_id')) {
        $teamJoins .= ' LEFT JOIN `team` tmpl_impl_team ON tmpl_impl_team.`value` = rt.implementation_team_id ';
        $tplSelect[] = 'tmpl_impl_team.name AS tmpl_implementation_team_name';
    }
    $riskSql = 'SELECT ri.*, ' . implode(', ', $tplSelect) . '
         FROM vendor_risk_items ri
         LEFT JOIN vendor_risk_templates rt ON ri.template_risk_id = rt.id'
         . $teamJoins . '
         WHERE ri.assessment_id = ?
         ORDER BY rt.category, ri.title, ri.id';
    $rstmt = mysqli_prepare($db, $riskSql);
    if ($rstmt === false) {
        $exportLoadError = (string) mysqli_error($db);
        $riskSql = 'SELECT ri.*, rt.category AS template_category
         FROM vendor_risk_items ri
         LEFT JOIN vendor_risk_templates rt ON ri.template_risk_id = rt.id
         WHERE ri.assessment_id = ?
         ORDER BY rt.category, ri.title, ri.id';
        $rstmt = mysqli_prepare($db, $riskSql);
    }
    if ($rstmt !== false) {
        mysqli_stmt_bind_param($rstmt, 'i', $assessmentId);
        mysqli_stmt_execute($rstmt);
        $rres = mysqli_stmt_get_result($rstmt);
        if ($rres) {
            while ($row = mysqli_fetch_assoc($rres)) {
                vrm_augment_vendor_risk_item_row_scores($row);
                vrm_resolve_coordinator_responsibility($db, $row);
                $items[] = $row;
            }
        }
        mysqli_stmt_close($rstmt);
    } elseif ($exportLoadError === '') {
        $exportLoadError = (string) mysqli_error($db);
    }

    $columns = [
        'risk_code',
        'title',
        'description',
        'current_control_measure',
        'inherent_risk_score',
        'additional_control_measure',
        'implementation_team',
        'coordinator_team',
        'residual_risk_score',
    ];

    $headers = [];
    foreach ($columns as $column) {
        $headers[$column] = vrm_export_assessment_column_label($column);
    }

    $rows = [];
    foreach ($items as $item) {
        $exportRow = [];
        foreach ($columns as $column) {
            $exportRow[$column] = vrm_export_risk_item_cell_string($item, $column);
        }
        $rows[] = $exportRow;
    }

    return [
        'columns' => $columns,
        'headers' => $headers,
        'items' => $items,
        'rows' => $rows,
        'load_error' => $exportLoadError,
    ];
}
