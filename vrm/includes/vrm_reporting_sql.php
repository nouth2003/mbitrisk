<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Shared SQL fragments for VRM reporting (vendor enum → 1–5 and L×I score 1–25).
 * Keeps reporting queries consistent and auditable.
 */

declare(strict_types=1);

/**
 * SQL expression: map vendor impact/likelihood enum label to integer 1–5.
 *
 * @param string $column_ref Column or expression, e.g. "ri.residual_impact"
 */
function vrm_sql_vendor_enum_to_int(string $column_ref): string
{
    return "(CASE {$column_ref}
        WHEN 'Very Low' THEN 1
        WHEN 'Low' THEN 2
        WHEN 'Medium' THEN 3
        WHEN 'High' THEN 4
        WHEN 'Very High' THEN 5
        ELSE 0 END)";
}

/**
 * SQL: ROUND( impact_num * likelihood_num, 2 ) using vendor enums (raw 1–25 score).
 */
function vrm_sql_raw25_product(string $impact_col, string $likelihood_col): string
{
    $i = vrm_sql_vendor_enum_to_int($impact_col);
    $l = vrm_sql_vendor_enum_to_int($likelihood_col);
    return "ROUND(({$i}) * ({$l}), 2)";
}

/**
 * SQL CASE: raw score or 0 when either side is NULL (for scalar row scores).
 */
function vrm_sql_raw25_score_zero_if_null(string $impact_col, string $likelihood_col): string
{
    $p = vrm_sql_raw25_product($impact_col, $likelihood_col);
    return "CASE WHEN {$impact_col} IS NOT NULL AND {$likelihood_col} IS NOT NULL THEN {$p} ELSE 0 END";
}

/**
 * SQL CASE: raw score inside AVG, or NULL when incomplete (for aggregates).
 */
function vrm_sql_raw25_score_null_if_incomplete(string $impact_col, string $likelihood_col): string
{
    $p = vrm_sql_raw25_product($impact_col, $likelihood_col);
    return "CASE WHEN {$impact_col} IS NOT NULL AND {$likelihood_col} IS NOT NULL THEN {$p} ELSE NULL END";
}

/**
 * @return list<string>
 */
function vrm_reporting_allowed_categories(): array
{
    require_once realpath(__DIR__ . '/vrm_template_categories.php');

    $names = vrm_risk_template_category_names();
    foreach (vrm_risk_template_category_names_in_use() as $name) {
        if (vrm_is_retired_risk_template_category($name) || in_array($name, $names, true)) {
            continue;
        }
        $names[] = $name;
    }

    if ($names !== []) {
        return $names;
    }

    return array_map(
        static fn(array $c): string => (string) $c['value'],
        vrm_risk_template_categories_fallback()
    );
}

/**
 * Options for report category &lt;select&gt; filters (value + localized label).
 *
 * @return list<array{value: string, label: string, slug: string}>
 */
function vrm_reporting_category_filter_options(): array
{
    require_once realpath(__DIR__ . '/vrm_lang.php');
    require_once realpath(__DIR__ . '/vrm_template_categories.php');

    vrm_ensure_template_category_table();

    $options = [];
    foreach (vrm_risk_template_categories() as $cat) {
        $value = (string) ($cat['value'] ?? '');
        if ($value === '' || vrm_is_retired_risk_template_category($value)) {
            continue;
        }
        $label = !empty($cat['label_key'])
            ? vrm_lang((string) $cat['label_key'], $value)
            : $value;
        $options[] = [
            'value' => $value,
            'label' => $label,
            'slug' => (string) ($cat['slug'] ?? vrm_template_category_slug($value)),
        ];
    }

    return $options;
}

/**
 * @return list<string>
 */
function vrm_reporting_allowed_assessment_statuses(): array
{
    return ['Approved', 'Submitted', 'Draft', 'Rejected'];
}

/**
 * Parse and whitelist reporting filter fields from merged request (GET + POST).
 *
 * @param array<string, mixed> $req
 * @return array{vendor_id: int|null, assessment_year: int|null, category: string|null, status: string|null}
 */
function vrm_reporting_parse_filters(array $req): array
{
    $vendor_id = null;
    if (isset($req['vendor_id']) && $req['vendor_id'] !== '' && (int) $req['vendor_id'] > 0) {
        $vendor_id = (int) $req['vendor_id'];
    }
    $assessment_year = null;
    if (isset($req['assessment_year']) && $req['assessment_year'] !== '' && (int) $req['assessment_year'] > 0) {
        $assessment_year = (int) $req['assessment_year'];
    }
    $category = null;
    if (!empty($req['category']) && is_string($req['category'])
        && in_array($req['category'], vrm_reporting_allowed_categories(), true)) {
        $category = $req['category'];
    }
    $status = null;
    if (!empty($req['status']) && is_string($req['status'])
        && in_array($req['status'], vrm_reporting_allowed_assessment_statuses(), true)) {
        $status = $req['status'];
    }

    return [
        'vendor_id' => $vendor_id,
        'assessment_year' => $assessment_year,
        'category' => $category,
        'status' => $status,
    ];
}
