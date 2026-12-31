<?php

declare(strict_types=1);

/**
 * Permission-level Segregation of Duties (within a single role template).
 */

require_once realpath(__DIR__ . '/rbac_unified.php');
require_once realpath(__DIR__ . '/rbac_sod.php');
require_once realpath(__DIR__ . '/rbac_permission_policy.php');

/** Default pairs by permission key when rbac_permission_sod table is empty. */
const RBAC_PERMISSION_SOD_DEFAULT_PAIRS = [
    ['approve_risk', 'submit_risks', 'HIGH', 'Approver cannot also submit risks'],
    ['risk.approve', 'risk.create', 'HIGH', 'Risk approve vs create (SoD)'],
    ['risk.approve.level1', 'risk.create', 'HIGH', 'Level-1 approve vs create (SoD)'],
    ['approve_risk', 'risk.create', 'HIGH', 'Legacy approve vs create'],
    ['admin.users', 'admin.roles', 'HIGH', 'User admin vs role admin'],
];

function rbac_permission_sod_enabled(): bool
{
    if (defined('RBAC_SOD_PERMISSION_ENABLED')) {
        return (bool) RBAC_SOD_PERMISSION_ENABLED;
    }

    return rbac_sod_is_enabled();
}

function rbac_permission_sod_skip_admin_enabled(): bool
{
    return defined('RBAC_SOD_PERMISSION_SKIP_ADMIN') && RBAC_SOD_PERMISSION_SKIP_ADMIN;
}

function rbac_permission_sod_enforce_global_admin(): bool
{
    return defined('RBAC_SOD_PERMISSION_ENFORCE_GLOBAL_ADMIN')
        && RBAC_SOD_PERMISSION_ENFORCE_GLOBAL_ADMIN;
}

function rbac_permission_sod_table_exists(): bool
{
    return rbac_sod_table_exists('rbac_permission_sod');
}

function rbac_permission_sod_baseline_table_exists(): bool
{
    return rbac_sod_table_exists('rbac_permission_sod_baseline');
}

/**
 * @return array{0:int,1:int}
 */
function rbac_permission_sod_canonical_pair(int $id1, int $id2): array
{
    return $id1 <= $id2 ? [$id1, $id2] : [$id2, $id1];
}

/**
 * @return list<array{permission_id_1:int,permission_id_2:int,risk_level:string,description:?string}>
 */
function rbac_permission_sod_load_matrix(): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }

    $pairs = [];
    if (rbac_permission_sod_table_exists()) {
        try {
            $db = db_open();
            $stmt = $db->query(
                'SELECT permission_id_1, permission_id_2, risk_level, description
                 FROM rbac_permission_sod WHERE is_active = 1'
            );
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $pairs[] = [
                    'permission_id_1' => (int) $row['permission_id_1'],
                    'permission_id_2' => (int) $row['permission_id_2'],
                    'risk_level' => strtoupper((string) $row['risk_level']),
                    'description' => $row['description'],
                ];
            }
            db_close($db);
        } catch (Throwable $e) {
            error_log('rbac_permission_sod_load_matrix: ' . $e->getMessage());
        }
    }

    if ($pairs === []) {
        $db = db_open();
        foreach (RBAC_PERMISSION_SOD_DEFAULT_PAIRS as [$k1, $k2, $level, $desc]) {
            $stmt = $db->prepare(
                'SELECT id FROM permissions WHERE `key` = :k LIMIT 1'
            );
            $stmt->execute([':k' => $k1]);
            $id1 = (int) ($stmt->fetchColumn() ?: 0);
            $stmt->execute([':k' => $k2]);
            $id2 = (int) ($stmt->fetchColumn() ?: 0);
            if ($id1 > 0 && $id2 > 0 && $id1 !== $id2) {
                [$a, $b] = rbac_permission_sod_canonical_pair($id1, $id2);
                $pairs[] = [
                    'permission_id_1' => $a,
                    'permission_id_2' => $b,
                    'risk_level' => $level,
                    'description' => $desc,
                ];
            }
        }
        db_close($db);
    }

    $cache = $pairs;

    return $cache;
}

function rbac_permission_sod_is_pair_in_baseline(int $roles_id, int $id1, int $id2): bool
{
    if ($roles_id <= 0 || !rbac_permission_sod_baseline_table_exists()) {
        return false;
    }

    [$a, $b] = rbac_permission_sod_canonical_pair($id1, $id2);

    try {
        $db = db_open();
        $stmt = $db->prepare(
            'SELECT 1 FROM rbac_permission_sod_baseline
             WHERE role_id = :rid AND permission_id_1 = :p1 AND permission_id_2 = :p2 LIMIT 1'
        );
        $stmt->execute([':rid' => $roles_id, ':p1' => $a, ':p2' => $b]);

        return (bool) $stmt->fetchColumn();
    } catch (Throwable $e) {
        return false;
    } finally {
        db_close($db);
    }
}

/**
 * @param list<int> $permission_ids
 * @return list<array<string,mixed>>
 */
function rbac_permission_sod_detect_conflicts(
    int $roles_id,
    array $permission_ids
): array {
    $permission_ids = array_values(array_unique(array_filter(array_map('intval', $permission_ids))));
    if (count($permission_ids) < 2) {
        return [];
    }

    $set = array_flip($permission_ids);
    $matrix = rbac_permission_sod_load_matrix();
    $conflicts = [];

    foreach ($matrix as $rule) {
        $p1 = (int) $rule['permission_id_1'];
        $p2 = (int) $rule['permission_id_2'];
        if (!isset($set[$p1], $set[$p2])) {
            continue;
        }

        $in_baseline = rbac_permission_sod_is_pair_in_baseline($roles_id, $p1, $p2);
        $matrix_risk = strtoupper((string) ($rule['risk_level'] ?? 'HIGH'));

        $conflicts[] = [
            'permission_id_1' => $p1,
            'permission_id_2' => $p2,
            'matrix_risk_level' => $matrix_risk,
            'is_baseline' => $in_baseline,
            'severity' => $in_baseline ? 'LOW' : 'HIGH',
            'classification' => $in_baseline ? 'baseline' : 'new',
            'description' => $rule['description'] ?? null,
        ];
    }

    return $conflicts;
}

function rbac_permission_sod_should_block_conflict(array $conflict, bool $strict): bool
{
    if (!function_exists('rbac_store_strict_mode_enabled')) {
        require_once realpath(__DIR__ . '/rbac_unified_store.php');
    }

    if ($strict || rbac_store_strict_mode_enabled()) {
        return true;
    }

    $mode = rbac_sod_get_mode();
    switch ($mode) {
        case 'HARD':
            return true;
        case 'GRADUAL':
            return ($conflict['severity'] ?? 'HIGH') === 'HIGH';
        case 'OFF':
        case 'SOFT':
        default:
            return false;
    }
}

function rbac_permission_sod_applies_to_role_save(string $role_slug, bool $is_system_admin): bool
{
    if (!rbac_permission_sod_enabled()) {
        return false;
    }

    if ($is_system_admin && rbac_permission_sod_skip_admin_enabled()) {
        return false;
    }

    if (rbac_permission_is_global_admin_slug($role_slug) && !rbac_permission_sod_enforce_global_admin()) {
        return false;
    }

    return true;
}

function rbac_permission_sod_log_violation(
    int $roles_id,
    ?int $business_role_id,
    int $permission_id,
    int $permission_id_2,
    string $reason
): void {
    rbac_permission_log_violation(
        $roles_id,
        $business_role_id,
        $permission_id,
        $reason,
        'SOD_CONFLICT',
        $permission_id_2
    );
}

/**
 * @param list<int> $permission_ids
 * @return list<int>
 * @throws RbacStoreException
 */
function rbac_permission_sod_validate_for_role_save(
    int $roles_id,
    string $role_slug,
    ?int $business_role_id,
    array $permission_ids,
    bool $is_system_admin
): array {
    if (!rbac_permission_sod_applies_to_role_save($role_slug, $is_system_admin)) {
        return $permission_ids;
    }

    $conflicts = rbac_permission_sod_detect_conflicts($roles_id, $permission_ids);
    if ($conflicts === []) {
        return $permission_ids;
    }

    $strict = rbac_store_strict_mode_enabled();
    $autoFilter = rbac_permission_auto_filter_enabled();
    $to_remove = [];

    foreach ($conflicts as $c) {
        $p1 = (int) $c['permission_id_1'];
        $p2 = (int) $c['permission_id_2'];
        $reason = sprintf(
            'SoD conflict: permissions %d and %d (%s)',
            $p1,
            $p2,
            $c['description'] ?? 'segregation of duties'
        );

        rbac_permission_sod_log_violation($roles_id, $business_role_id, $p1, $p2, $reason);

        if (rbac_permission_sod_should_block_conflict($c, $strict)) {
            if ($autoFilter && !$strict) {
                $to_remove[$p2] = true;
                continue;
            }
            throw new RbacStoreException($reason);
        }
    }

    if ($to_remove !== []) {
        $permission_ids = array_values(array_filter(
            $permission_ids,
            static fn (int $id): bool => !isset($to_remove[$id])
        ));
    }

    return $permission_ids;
}

/**
 * @param list<int> $permission_ids assigned or candidate set
 * @return array<string,mixed>
 */
function rbac_permission_sod_format_for_api(
    int $roles_id,
    array $permission_ids
): array {
    $conflicts = rbac_permission_sod_detect_conflicts($roles_id, $permission_ids);
    if ($conflicts === []) {
        return [
            'mode' => rbac_sod_get_mode(),
            'conflicts' => [],
            'by_permission' => [],
            'baseline_count' => 0,
            'new_count' => 0,
        ];
    }

    $db = db_open();
    $names = [];
    $all_ids = [];
    foreach ($conflicts as $c) {
        $all_ids[(int) $c['permission_id_1']] = true;
        $all_ids[(int) $c['permission_id_2']] = true;
    }
    if ($all_ids !== []) {
        $ph = implode(',', array_fill(0, count($all_ids), '?'));
        $stmt = $db->prepare("SELECT id, `key`, name FROM permissions WHERE id IN ($ph)");
        $stmt->execute(array_keys($all_ids));
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $names[(int) $row['id']] = [
                'id' => (int) $row['id'],
                'key' => (string) $row['key'],
                'name' => (string) $row['name'],
            ];
        }
    }
    db_close($db);

    $by_permission = [];
    $baseline_count = 0;
    $new_count = 0;
    $formatted = [];

    foreach ($conflicts as $c) {
        if ($c['is_baseline']) {
            $baseline_count++;
        } else {
            $new_count++;
        }

        $p1 = (int) $c['permission_id_1'];
        $p2 = (int) $c['permission_id_2'];
        $formatted[] = [
            'permission_id_1' => $p1,
            'permission_id_2' => $p2,
            'permission_1' => $names[$p1] ?? ['id' => $p1],
            'permission_2' => $names[$p2] ?? ['id' => $p2],
            'severity' => $c['severity'],
            'is_baseline' => $c['is_baseline'],
            'classification' => $c['classification'],
            'matrix_risk_level' => $c['matrix_risk_level'],
            'description' => $c['description'],
        ];

        foreach ([$p1 => $p2, $p2 => $p1] as $pid => $other) {
            $other_name = $names[$other]['name'] ?? ('#' . $other);
            $by_permission[$pid][] = [
                'permission_id' => $other,
                'permission_name' => $other_name,
                'severity' => $c['severity'],
                'is_baseline' => $c['is_baseline'],
                'reason' => 'Conflict with: ' . $other_name,
            ];
        }
    }

    return [
        'mode' => rbac_sod_get_mode(),
        'conflicts' => $formatted,
        'by_permission' => $by_permission,
        'baseline_count' => $baseline_count,
        'new_count' => $new_count,
    ];
}

/**
 * @return array<string,mixed>
 */
function rbac_permission_sod_status_for_legacy_role(int $legacy_role_id): array
{
    if (!function_exists('rbac_store_resolve_role_id_from_legacy')) {
        require_once realpath(__DIR__ . '/rbac_unified_store.php');
    }

    try {
        $roles_id = rbac_store_resolve_role_id_for_read($legacy_role_id);
        if ($roles_id === null) {
            return rbac_permission_sod_format_for_api(0, []);
        }

        $ids = rbac_store_get_permission_ids_for_legacy_role($legacy_role_id);

        return rbac_permission_sod_format_for_api($roles_id, $ids);
    } catch (Throwable $e) {
        error_log('rbac_permission_sod_status_for_legacy_role: ' . $e->getMessage());

        return rbac_permission_sod_format_for_api(0, []);
    }
}

/**
 * @return array{inserted:int,skipped:int}
 */
function rbac_permission_sod_baseline_capture_role(int $roles_id, bool $truncate_role = false): array
{
    if (!rbac_permission_sod_baseline_table_exists()) {
        return ['inserted' => 0, 'skipped' => 0];
    }

    $db = db_open();
    $stmt = $db->prepare('SELECT permission_id FROM role_permissions WHERE role_id = :rid');
    $stmt->execute([':rid' => $roles_id]);
    $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    $conflicts = rbac_permission_sod_detect_conflicts($roles_id, $ids);

    if ($truncate_role) {
        $db->prepare('DELETE FROM rbac_permission_sod_baseline WHERE role_id = :rid')
            ->execute([':rid' => $roles_id]);
    }

    $ins = $db->prepare(
        'INSERT IGNORE INTO rbac_permission_sod_baseline (role_id, permission_id_1, permission_id_2)
         VALUES (:rid, :p1, :p2)'
    );
    $inserted = 0;
    $skipped = 0;
    foreach ($conflicts as $c) {
        [$a, $b] = rbac_permission_sod_canonical_pair(
            (int) $c['permission_id_1'],
            (int) $c['permission_id_2']
        );
        $ins->execute([':rid' => $roles_id, ':p1' => $a, ':p2' => $b]);
        if ($ins->rowCount() > 0) {
            $inserted++;
        } else {
            $skipped++;
        }
    }
    db_close($db);

    return ['inserted' => $inserted, 'skipped' => $skipped];
}
