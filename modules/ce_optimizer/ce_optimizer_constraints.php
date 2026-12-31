<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once __DIR__ . '/ce_optimizer_core.php';

/**
 * Load hard constraints from framework_controls + API overrides.
 *
 * @param array<int, array<string, mixed>> $candidates keyed by control_id
 * @param array<int, array<string, mixed>> $existing current portfolio controls
 * @return array<string, mixed>
 */
function ce_opt_constraints_build(array $candidates, array $existing, array $overrides = []): array
{
    if (!function_exists('get_framework_control')) {
        require_once dirname(__DIR__, 2) . '/includes/governance.php';
    }
    if (!function_exists('field_exists_in_table')) {
        require_once dirname(__DIR__, 2) . '/includes/functions.php';
    }

    $has_requires = field_exists_in_table('requires_control_id', 'framework_controls');
    $has_excludes = field_exists_in_table('excludes_control_id', 'framework_controls');
    $enforce_deps = ($overrides['enforce_dependencies'] ?? true) !== false;
    $enforce_excl = ($overrides['enforce_exclusions'] ?? true) !== false;

    $dependencies = (array) ($overrides['dependencies'] ?? []);
    $mutex_pairs = [];

    $all_ids = array_unique(array_merge(
        array_keys($candidates),
        array_map(static fn ($c) => (int) ($c['control_id'] ?? 0), $existing)
    ));

    foreach ($all_ids as $cid) {
        if ($cid <= 0) {
            continue;
        }
        $fc = get_framework_control((int) $cid);
        if (!is_array($fc)) {
            continue;
        }
        if ($enforce_deps && $has_requires && !empty($fc['requires_control_id'])) {
            $req = (int) $fc['requires_control_id'];
            if ($req > 0) {
                $dependencies[$cid] = isset($dependencies[$cid])
                    ? array_values(array_unique(array_merge((array) $dependencies[$cid], [$req])))
                    : [$req];
            }
        }
        if ($enforce_excl && $has_excludes && !empty($fc['excludes_control_id'])) {
            $ex = (int) $fc['excludes_control_id'];
            if ($ex > 0) {
                $mutex_pairs[] = [$cid, $ex];
            }
        }
    }

    $mutual_exclusion = (array) ($overrides['mutual_exclusion'] ?? []);
    foreach ($mutex_pairs as $pair) {
        $mutual_exclusion[] = $pair;
    }

    $group_caps = (array) ($overrides['group_caps'] ?? []);
    if (!empty($overrides['apply_group_caps']) && $group_caps === []) {
        foreach (array_merge($candidates, $existing) as $c) {
            if (!is_array($c)) {
                continue;
            }
            $group = (string) ($c['dependency_group'] ?? $c['group'] ?? '');
            if ($group !== '' && !isset($group_caps[$group])) {
                $group_caps[$group] = 1;
            }
        }
    }

    return array_merge($overrides, [
        'dependencies' => $dependencies,
        'mutual_exclusion' => $mutual_exclusion,
        'group_caps' => $group_caps,
    ]);
}

/**
 * Expand selection with required dependencies (DAG closure).
 *
 * @param int[] $selected_ids
 * @param array<int, array<string, mixed>> $candidates
 * @return array{ids: int[], added: int[], cost_extra: float}
 */
function ce_opt_constraints_expand_dependencies(
    array $selected_ids,
    array $candidates,
    array $constraints
): array {
    $deps = (array) ($constraints['dependencies'] ?? []);
    $ids = array_values(array_unique(array_map('intval', $selected_ids)));
    $added = [];
    $cost_extra = 0.0;
    $changed = true;

    while ($changed) {
        $changed = false;
        foreach ($ids as $cid) {
            $required = $deps[$cid] ?? $deps[(string) $cid] ?? [];
            if (!is_array($required)) {
                $required = [$required];
            }
            foreach ($required as $req) {
                $req = (int) $req;
                if ($req <= 0 || in_array($req, $ids, true)) {
                    continue;
                }
                $ids[] = $req;
                $added[] = $req;
                $changed = true;
                if (isset($candidates[$req])) {
                    $cost_extra += ce_optimizer_resolve_cost($candidates[$req]);
                }
            }
        }
    }

    return ['ids' => $ids, 'added' => $added, 'cost_extra' => $cost_extra];
}

/**
 * Check mutual exclusion and dependency rules.
 *
 * @param int[] $selected_ids
 * @param array<int, array<string, mixed>> $candidates
 */
function ce_opt_constraints_selection_valid(array $selected_ids, array $candidates, array $constraints): bool
{
    if (!function_exists('ce_optimizer_constraints_ok')) {
        require_once __DIR__ . '/ce_optimizer_solver.php';
    }

    return ce_optimizer_constraints_ok($selected_ids, $candidates, $constraints);
}

/**
 * Resolve group cap: max k controls per dependency_group.
 *
 * @param int[] $selected_ids
 */
function ce_opt_constraints_group_ok(array $selected_ids, array $candidates, array $constraints): bool
{
    $caps = (array) ($constraints['group_caps'] ?? []);
    if ($caps === []) {
        return true;
    }

    $counts = [];
    foreach ($selected_ids as $cid) {
        $group = (string) ($candidates[$cid]['dependency_group'] ?? $candidates[$cid]['group'] ?? '');
        if ($group === '') {
            continue;
        }
        $counts[$group] = ($counts[$group] ?? 0) + 1;
        $cap = isset($caps[$group]) ? (int) $caps[$group] : PHP_INT_MAX;
        if ($counts[$group] > $cap) {
            return false;
        }
    }

    return true;
}
