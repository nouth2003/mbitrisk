<?php

declare(strict_types=1);

/**
 * Shared helpers for RBAC template diff, audit, and migration 114.
 */

/** @return array<string, mixed> */
function rbac_template_config(): array
{
    static $config = null;
    if ($config === null) {
        $config = require __DIR__ . '/rbac_canonical_templates.php';
    }

    return $config;
}

/** @return array<string, string> */
function rbac_template_role_aliases(): array
{
    static $aliases = null;
    if ($aliases === null) {
        $aliases = require __DIR__ . '/rbac_role_aliases.php';
    }

    return $aliases;
}

function rbac_template_normalize_slug(?string $slug): string
{
    return strtoupper(trim((string) $slug));
}

function rbac_template_resolve_base_slug(string $slug): string
{
    $slug = rbac_template_normalize_slug($slug);
    $aliases = rbac_template_role_aliases();

    return $aliases[$slug] ?? $slug;
}

/**
 * Expand logical template tokens to concrete catalog permission keys.
 *
 * @param list<string>|string $templateTokens
 * @param array<string, true>|null $catalogSet lowercase catalog keys that exist
 * @return list<string>
 */
function rbac_template_expand_tokens(array|string $templateTokens, ?array $catalogSet = null): array
{
    if ($templateTokens === '*' || $templateTokens === ['*']) {
        if ($catalogSet === null) {
            return ['*'];
        }

        return array_keys($catalogSet);
    }

    $config = rbac_template_config();
    $aliases = $config['permission_aliases'] ?? [];
    $expanded = [];

    foreach ($templateTokens as $token) {
        $token = trim($token);
        if ($token === '') {
            continue;
        }
        if ($token === '*') {
            continue;
        }

        if (isset($aliases[$token])) {
            foreach ($aliases[$token] as $catalogKey) {
                if ($catalogSet === null || isset($catalogSet[strtolower($catalogKey)])) {
                    $expanded[] = $catalogKey;
                }
            }
            continue;
        }

        if ($catalogSet === null || isset($catalogSet[strtolower($token)])) {
            $expanded[] = $token;
        }
    }

    $expanded = array_values(array_unique($expanded));
    sort($expanded);

    return $expanded;
}

/**
 * @return list<string>|null null when role has no managed template
 */
function rbac_template_expected_keys(string $roleSlug, ?array $catalogSet = null): ?array
{
    $slug = rbac_template_normalize_slug($roleSlug);
    $config = rbac_template_config();

    if (in_array($slug, $config['protected_roles'] ?? [], true) && $slug !== 'GLOBAL_ADMIN') {
        return null;
    }

    $baseSlug = rbac_template_resolve_base_slug($slug);
    $tokens = $config['templates'][$baseSlug] ?? $config['templates'][$slug] ?? null;
    if ($tokens === null) {
        return null;
    }

    $keys = rbac_template_expand_tokens($tokens, $catalogSet);
    $extensions = $config['role_extensions'][$slug] ?? [];
    foreach ($extensions as $ext) {
        if ($catalogSet === null || isset($catalogSet[strtolower($ext)])) {
            $keys[] = $ext;
        }
    }

    $keys = array_values(array_unique($keys));
    sort($keys);

    return $keys;
}

/**
 * @param list<string> $current
 * @param list<string> $expected
 * @return array{
 *   missing: list<string>,
 *   extra: list<string>,
 *   matched: list<string>,
 *   status: string
 * }
 */
function rbac_template_compare_lists(array $current, array $expected): array
{
    $current = array_values(array_unique($current));
    $expected = array_values(array_unique($expected));
    sort($current);
    sort($expected);

    $missing = array_values(array_diff($expected, $current));
    $extra = array_values(array_diff($current, $expected));
    $matched = array_values(array_intersect($current, $expected));

    $status = 'ALIGNED';
    if ($missing !== [] || $extra !== []) {
        $status = 'NEEDS_NORMALIZATION';
    }

    return [
        'missing' => $missing,
        'extra' => $extra,
        'matched' => $matched,
        'status' => $status,
    ];
}

/**
 * @param PDO|\CeProfilerPdoProxy $db
 * @return array<string, true>
 */
function rbac_template_load_catalog($db): array
{
    $set = [];
    $stmt = $db->query('SELECT `key` FROM permissions ORDER BY `key`');
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $k = strtolower(trim((string) ($row['key'] ?? '')));
        if ($k !== '') {
            $set[$k] = true;
        }
    }

    return $set;
}

/**
 * @param PDO|\CeProfilerPdoProxy $db
 * @return array<string, array{role_id: int, slug: string, permissions: list<string>}>
 */
function rbac_template_load_role_permissions($db): array
{
    $map = [];
    $sql = '
        SELECT r.id AS role_id, r.slug AS role_slug, p.`key` AS permission_key
        FROM roles r
        LEFT JOIN role_permissions rp ON rp.role_id = r.id
        LEFT JOIN permissions p ON p.id = rp.permission_id
        ORDER BY r.slug, p.`key`
    ';
    foreach ($db->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $slug = rbac_template_normalize_slug($row['role_slug'] ?? '');
        if ($slug === '') {
            $slug = 'ROLE_' . (int) $row['role_id'];
        }
        if (!isset($map[$slug])) {
            $map[$slug] = [
                'role_id' => (int) $row['role_id'],
                'slug' => $slug,
                'permissions' => [],
            ];
        }
        $key = trim((string) ($row['permission_key'] ?? ''));
        if ($key !== '') {
            $map[$slug]['permissions'][] = $key;
        }
    }

    foreach ($map as &$meta) {
        $meta['permissions'] = array_values(array_unique($meta['permissions']));
        sort($meta['permissions']);
    }
    unset($meta);

    return $map;
}

/**
 * @param PDO|\CeProfilerPdoProxy $db
 * @return array<string, mixed>
 */
function rbac_template_build_diff_report($db): array
{
    $config = rbac_template_config();
    $catalog = rbac_template_load_catalog($db);
    $roles = rbac_template_load_role_permissions($db);
    $report = [
        'generated_at' => date('c'),
        'roles' => [],
        'summary' => [
            'roles_compared' => 0,
            'aligned' => 0,
            'needs_normalization' => 0,
            'protected' => 0,
            'not_managed' => 0,
        ],
    ];

    $compareSlugs = array_unique(array_merge(
        array_keys($roles),
        $config['normalization_targets'] ?? []
    ));
    sort($compareSlugs);

    foreach ($compareSlugs as $slug) {
        $current = $roles[$slug]['permissions'] ?? [];
        $expected = rbac_template_expected_keys($slug, $catalog);

        if ($expected === null) {
            $status = in_array($slug, $config['protected_roles'] ?? [], true) ? 'PROTECTED' : 'NOT_MANAGED';
            $report['roles'][$slug] = [
                'role' => $slug,
                'role_id' => $roles[$slug]['role_id'] ?? null,
                'status' => $status,
                'current_permissions' => $current,
                'expected_permissions' => [],
                'missing' => [],
                'extra' => [],
            ];
            $report['summary'][$status === 'PROTECTED' ? 'protected' : 'not_managed']++;
            continue;
        }

        $cmp = rbac_template_compare_lists($current, $expected);
        $report['roles'][$slug] = [
            'role' => $slug,
            'role_id' => $roles[$slug]['role_id'] ?? null,
            'status' => $cmp['status'],
            'current_permissions' => $current,
            'expected_permissions' => $expected,
            'missing' => $cmp['missing'],
            'extra' => $cmp['extra'],
            'matched' => $cmp['matched'],
        ];
        $report['summary']['roles_compared']++;
        if ($cmp['status'] === 'ALIGNED') {
            $report['summary']['aligned']++;
        } else {
            $report['summary']['needs_normalization']++;
        }
    }

    return $report;
}
