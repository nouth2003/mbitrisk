#!/usr/bin/env php
<?php

/**
 * RBAC Capability Audit — Role + capability + scope + action (read-only).
 *
 * Usage (from code-mbrisk root):
 *   php scripts/rbac_audit.php
 *   php scripts/rbac_audit.php --json
 *   php scripts/rbac_audit.php --json-only
 *   php scripts/rbac_audit.php --users
 *   php scripts/rbac_audit.php --output=scripts/output/rbac_capability_audit.json
 *
 * Writes: scripts/output/rbac_capability_audit.json
 * Exit: 0 = no CRITICAL, 1 = CRITICAL present
 */

declare(strict_types=1);

$root = realpath(__DIR__ . '/..');
if ($root === false) {
    fwrite(STDERR, "Cannot resolve project root\n");
    exit(1);
}

chdir($root);
$_SERVER['DOCUMENT_ROOT'] = $root;

require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/rbac_unified.php';

/** @var array<string, mixed> $RBAC_POLICY_CONFIG */
$RBAC_POLICY_CONFIG = require __DIR__ . '/rbac_policy.php';
/** @var array<string, mixed> $RBAC_PERMISSION_MAPPING */
$RBAC_PERMISSION_MAPPING = require __DIR__ . '/rbac_permission_mapping.php';
require_once __DIR__ . '/rbac_template_lib.php';

// ---------------------------------------------------------------------------
// CLI
// ---------------------------------------------------------------------------

$argv = $argv ?? [];
$jsonOnly = in_array('--json-only', $argv, true);
$emitJson = $jsonOnly || in_array('--json', $argv, true);
$includeUsers = in_array('--users', $argv, true);
$outputPath = $root . '/scripts/output/rbac_capability_audit.json';
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--output=')) {
        $custom = substr($arg, 9);
        $outputPath = str_starts_with($custom, '/') ? $custom : $root . '/' . ltrim($custom, '/');
    }
}

// ---------------------------------------------------------------------------
// Schema & data load
// ---------------------------------------------------------------------------

/**
 * @param PDO|\CeProfilerPdoProxy $db
 */
function rbac_audit_detect_schema($db): array
{
    $tables = [];
    try {
        $stmt = $db->query('SHOW TABLES');
        while ($row = $stmt->fetch(PDO::FETCH_NUM)) {
            $tables[strtolower((string) $row[0])] = (string) $row[0];
        }
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'Cannot list tables: ' . $e->getMessage()];
    }

    foreach (['roles', 'permissions', 'role_permissions'] as $required) {
        if (!isset($tables[$required])) {
            return ['ok' => false, 'error' => "Missing table: {$required}"];
        }
    }

    $roleCols = rbac_audit_table_columns($db, $tables['roles']);
    $slugCol = null;
    foreach (['slug', 'role_slug', 'code'] as $candidate) {
        if (in_array($candidate, $roleCols, true)) {
            $slugCol = $candidate;
            break;
        }
    }

    return [
        'ok' => true,
        'roles_table' => $tables['roles'],
        'permissions_table' => $tables['permissions'],
        'role_permissions_table' => $tables['role_permissions'],
        'role_scopes_table' => $tables['role_scopes'] ?? null,
        'role_slug_col' => $slugCol,
        'role_name_col' => in_array('name', $roleCols, true) ? 'name' : null,
        'role_admin_col' => in_array('is_system_admin', $roleCols, true) ? 'is_system_admin' : null,
        'permission_key_col' => rbac_audit_permission_key_column($db, $tables['permissions']),
    ];
}

/** @param PDO|\CeProfilerPdoProxy $db */
function rbac_audit_table_columns($db, string $table): array
{
    $cols = [];
    $stmt = $db->query('DESCRIBE `' . str_replace('`', '``', $table) . '`');
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $cols[] = strtolower((string) ($row['Field'] ?? ''));
    }

    return $cols;
}

/** @param PDO|\CeProfilerPdoProxy $db */
function rbac_audit_permission_key_column($db, string $table): string
{
    foreach (['key', 'permission_key', 'slug', 'name'] as $candidate) {
        if (in_array($candidate, rbac_audit_table_columns($db, $table), true)) {
            return $candidate;
        }
    }

    return 'key';
}

function rbac_audit_normalize_role_slug(?string $slug, ?string $name): string
{
    $raw = strtoupper(trim((string) ($slug ?: $name ?: '')));

    return preg_replace('/[^A-Z0-9_]+/', '_', $raw) ?? $raw;
}

function rbac_audit_scope_rank(string|bool $scope): int
{
    if ($scope === false || $scope === '' || $scope === 'false') {
        return 0;
    }
    if ($scope === true) {
        return 1;
    }

    return match (strtoupper((string) $scope)) {
        'OWNED' => 1,
        'TEAM' => 2,
        'CENTER' => 3,
        'GLOBAL' => 4,
        default => 0,
    };
}

function rbac_audit_scope_label(string|bool $scope): string
{
    if ($scope === false || $scope === '' || $scope === 'false') {
        return 'NONE';
    }
    if ($scope === true) {
        return 'ALLOWED';
    }

    return strtoupper((string) $scope);
}

/**
 * @param array<string, mixed> $policyConfig
 */
function rbac_audit_resolve_policy(string $roleSlug, array $policyConfig): ?array
{
    $policies = $policyConfig['policies'] ?? [];
    $aliases = $policyConfig['role_aliases'] ?? [];

    if (isset($policies[$roleSlug])) {
        return $policies[$roleSlug];
    }
    if (isset($aliases[$roleSlug], $policies[$aliases[$roleSlug]])) {
        return $policies[$aliases[$roleSlug]];
    }

    return null;
}

/**
 * @param list<string> $rawPermissionKeys
 * @return array<string, true>
 */
function rbac_audit_perm_set(array $rawPermissionKeys): array
{
    $permSet = [];
    foreach ($rawPermissionKeys as $k) {
        $lk = strtolower(trim($k));
        if ($lk !== '') {
            $permSet[$lk] = true;
        }
    }

    return $permSet;
}

/**
 * @param array<string, true> $permSet
 * @param list<string> $keys
 */
function rbac_audit_perm_has(array $permSet, array $keys): bool
{
    foreach ($keys as $k) {
        if (isset($permSet[strtolower($k)])) {
            return true;
        }
    }

    return false;
}

/**
 * @param array<string, true> $permSet
 * @param array<string, mixed> $mapping
 */
function rbac_audit_has_view_all(array $permSet, array $mapping): bool
{
    return rbac_audit_perm_has($permSet, $mapping['view_all_permission_keys'] ?? []);
}

/**
 * @param array<string, string|bool> $expectedRisk
 * @param array<string, true> $permSet
 * @param array<string, mixed> $mapping
 * @return array<string, string|bool>
 */
function rbac_audit_infer_risk_capabilities(array $expectedRisk, array $permSet, array $mapping): array
{
    $hasViewAll = rbac_audit_has_view_all($permSet, $mapping);
    $hasBaseView = rbac_audit_perm_has($permSet, $mapping['capability_permissions']['risk.view'] ?? []);
    $hasModify = rbac_audit_perm_has($permSet, $mapping['capability_permissions']['risk.edit'] ?? []);
    $hasGlobalEdit = rbac_audit_perm_has($permSet, $mapping['global_edit_signals'] ?? []);

    $expView = $expectedRisk['view'] ?? false;
    $expEdit = $expectedRisk['edit'] ?? false;

    if (!$hasViewAll && !$hasBaseView) {
        $viewScope = false;
    } elseif ($hasViewAll && rbac_audit_scope_rank($expView) >= rbac_audit_scope_rank('TEAM')) {
        $viewScope = is_string($expView) ? strtoupper($expView) : 'GLOBAL';
    } elseif ($hasViewAll) {
        $viewScope = 'GLOBAL';
    } else {
        $viewScope = 'OWNED';
    }

    if (!$hasModify && !$hasGlobalEdit) {
        $editScope = false;
    } elseif ($hasGlobalEdit) {
        $editScope = 'GLOBAL';
    } elseif ($hasModify && $hasViewAll && rbac_audit_scope_rank($expEdit) <= rbac_audit_scope_rank('OWNED')) {
        $editScope = 'GLOBAL';
    } elseif ($hasModify && rbac_audit_scope_rank($expEdit) >= rbac_audit_scope_rank('TEAM')) {
        $editScope = is_string($expEdit) ? strtoupper($expEdit) : 'TEAM';
    } elseif ($hasModify) {
        $editScope = 'OWNED';
    } else {
        $editScope = false;
    }

    $caps = [
        'view' => $viewScope,
        'edit' => $editScope,
        'delete' => false,
        'approve' => false,
        'create' => false,
        'comment' => false,
    ];

    foreach (['delete' => 'risk.delete', 'approve' => 'risk.approve', 'create' => 'risk.create', 'comment' => 'risk.comment'] as $action => $capKey) {
        if (rbac_audit_perm_has($permSet, $mapping['capability_permissions'][$capKey] ?? [])) {
            $caps[$action] = true;
        }
    }

    return $caps;
}

/**
 * @param array<string, string|bool> $expected
 * @param array<string, string|bool> $actual
 * @param array<string, true> $permSet
 * @param array<string, mixed> $mapping
 * @return array{critical: list<string>, warnings: list<string>, accepted: list<string>, status_warnings: list<string>}
 */
function rbac_audit_compare_capabilities(array $expected, array $actual, array $permSet, array $mapping): array
{
    $critical = [];
    $warnings = [];
    $accepted = [];
    $statusWarnings = [];

    $hasViewAll = rbac_audit_has_view_all($permSet, $mapping);
    $hasBaseView = rbac_audit_perm_has($permSet, $mapping['capability_permissions']['risk.view'] ?? []);
    $hasModify = rbac_audit_perm_has($permSet, $mapping['capability_permissions']['risk.edit'] ?? []);
    $hasGlobalEdit = rbac_audit_perm_has($permSet, $mapping['global_edit_signals'] ?? []);

    $expView = $expected['view'] ?? false;
    $expViewRank = rbac_audit_scope_rank($expView);
    if ($hasViewAll && $expViewRank > 0 && $expViewRank <= rbac_audit_scope_rank('OWNED')) {
        $critical[] = 'Unauthorized GLOBAL VIEW capability';
    } elseif ($expViewRank > 0 && ($hasViewAll || $hasBaseView)) {
        $accepted[] = 'risk.view matches policy (' . rbac_audit_scope_label($actual['view'] ?? false) . ')';
    } elseif ($expViewRank > 0) {
        $msg = 'Missing view capability (expected ' . rbac_audit_scope_label($expView) . ')';
        $warnings[] = $msg;
        $statusWarnings[] = $msg;
    }

    $expEdit = $expected['edit'] ?? false;
    if ($expEdit === false && ($hasModify || $hasGlobalEdit)) {
        $critical[] = 'Unauthorized edit capability (expected NONE)';
    } elseif ($hasGlobalEdit && rbac_audit_scope_rank($expEdit) < rbac_audit_scope_rank('GLOBAL')) {
        $critical[] = 'Unauthorized GLOBAL EDIT capability';
    } elseif ($hasModify && $hasViewAll && rbac_audit_scope_rank($expEdit) <= rbac_audit_scope_rank('OWNED')) {
        $critical[] = 'Unauthorized GLOBAL EDIT capability (modify_risks + view_all_risks)';
    } elseif (rbac_audit_scope_rank($expEdit) > 0 && $hasModify) {
        $accepted[] = 'risk.edit matches policy (' . rbac_audit_scope_label($actual['edit'] ?? false) . ')';
    } elseif (rbac_audit_scope_rank($expEdit) > 0) {
        $msg = 'Missing edit capability (expected ' . rbac_audit_scope_label($expEdit) . ')';
        $warnings[] = $msg;
        $statusWarnings[] = $msg;
    }

    foreach (['delete', 'approve', 'create', 'comment'] as $action) {
        $exp = $expected[$action] ?? false;
        $act = $actual[$action] ?? false;

        if ($exp === false && $act === true) {
            $critical[] = "Unauthorized {$action} capability (expected NONE, actual ALLOWED)";
            continue;
        }

        if ($exp === true && $act !== true) {
            $msg = "Missing {$action} capability (expected ALLOWED)";
            $warnings[] = $msg;
            continue;
        }

        if ($exp === true && $act === true) {
            $accepted[] = "{$action} capability matches policy";
        }
    }

    return [
        'critical' => $critical,
        'warnings' => $warnings,
        'accepted' => $accepted,
        'status_warnings' => $statusWarnings,
    ];
}

/**
 * @param array<string, string|bool|null> $riskCaps
 * @return array<string, string|bool>
 */
function rbac_audit_flatten_risk_caps(?array $riskCaps): array
{
    if ($riskCaps === null) {
        return [];
    }
    $flat = [];
    foreach ($riskCaps as $action => $value) {
        $flat['risk.' . $action] = $value;
    }

    return $flat;
}

/**
 * @param list<string> $rawKeys
 * @param array<string, mixed> $mapping
 * @param array<string, string|bool>|null $expectedRisk
 */
function rbac_audit_capability_drift(array $rawKeys, array $mapping, ?array $expectedRisk): array
{
    $mapped = [];
    foreach ($mapping['capability_permissions'] as $keys) {
        foreach ($keys as $k) {
            $mapped[strtolower($k)] = true;
        }
    }
    foreach ($mapping['view_all_permission_keys'] ?? [] as $k) {
        $mapped[strtolower($k)] = true;
    }
    foreach ($mapping['scope_view_permissions'] as $keys) {
        foreach ($keys as $k) {
            $mapped[strtolower($k)] = true;
        }
    }
    foreach ($mapping['global_edit_signals'] ?? [] as $k) {
        $mapped[strtolower($k)] = true;
    }
    $ignore = array_fill_keys(array_map('strtolower', $mapping['drift_ignore'] ?? []), true);

    $drift = [];
    foreach ($rawKeys as $k) {
        $lk = strtolower(trim($k));
        if ($lk === '' || isset($ignore[$lk]) || isset($mapped[$lk])) {
            continue;
        }
        if (str_starts_with($lk, 'vrm.') || str_starts_with($lk, 'governance.')) {
            continue;
        }
        $drift[] = $k;
    }
    sort($drift);

    return $drift;
}

/**
 * @param list<string> $rawKeys
 * @param array<string, mixed> $policyConfig
 * @param string $policyKey
 */
function rbac_audit_sod_violations(array $rawKeys, array $policyConfig, string $policyKey): array
{
    $sod = $policyConfig['sod'][$policyKey] ?? null;
    if ($sod === null) {
        return [];
    }

    $permSet = [];
    foreach ($rawKeys as $k) {
        $permSet[strtolower(trim($k))] = true;
    }

    $violations = [];
    foreach ($sod['forbidden_permissions'] ?? [] as $fk) {
        if (isset($permSet[strtolower($fk)])) {
            $violations[] = "SoD: forbidden permission `{$fk}`";
        }
    }

    return $violations;
}

/**
 * @param array<string, mixed> $schema
 * @param array<string, array{role_id: int, status: string, critical: list<string>}> $roleResults
 */
function rbac_audit_user_impact($db, array $schema, array $roleResults): array
{
    if (empty($schema['role_scopes_table'])) {
        return [];
    }

    $sql = "
        SELECT u.value AS user_id, u.username, r.slug AS role_slug, rs.scope_type
        FROM role_scopes rs
        INNER JOIN user u ON u.value = rs.user_id
        INNER JOIN roles r ON r.id = rs.role_id
        WHERE u.enabled = 1
        ORDER BY u.username
    ";

    try {
        $rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }

    $impact = [];
    $seen = [];
    foreach ($rows as $row) {
        $slug = rbac_audit_normalize_role_slug($row['role_slug'] ?? null, null);
        $roleAudit = $roleResults[$slug] ?? null;
        if ($roleAudit === null || ($roleAudit['status'] ?? '') !== 'CRITICAL') {
            continue;
        }
        $userId = (int) $row['user_id'];
        $dedupeKey = $userId . ':' . $slug;
        if (isset($seen[$dedupeKey])) {
            continue;
        }
        $seen[$dedupeKey] = true;
        $impact[] = [
            'user_id' => $userId,
            'username' => (string) $row['username'],
            'role' => $slug,
            'scope_type' => (string) ($row['scope_type'] ?? ''),
            'violations' => $roleAudit['issues'] ?? [],
            'risk' => 'CRITICAL',
        ];
    }

    return $impact;
}

// ---------------------------------------------------------------------------
// Main
// ---------------------------------------------------------------------------

$db = db_open();
$schema = rbac_audit_detect_schema($db);

if (!$schema['ok']) {
    fwrite(STDERR, 'Schema error: ' . ($schema['error'] ?? 'unknown') . "\n");
    db_close($db);
    exit(1);
}

$slugCol = $schema['role_slug_col'];
$nameCol = $schema['role_name_col'];
$adminCol = $schema['role_admin_col'];
$keyCol = $schema['permission_key_col'];

$slugSelect = $slugCol !== null ? "r.`{$slugCol}` AS role_slug" : 'NULL AS role_slug';
$nameSelect = $nameCol !== null ? "r.`{$nameCol}` AS role_name" : 'NULL AS role_name';
$adminSelect = $adminCol !== null ? "r.`{$adminCol}` AS is_system_admin" : '0 AS is_system_admin';

$sql = "
    SELECT r.id AS role_id, {$slugSelect}, {$nameSelect}, {$adminSelect}, p.`{$keyCol}` AS permission_key
    FROM `{$schema['roles_table']}` r
    LEFT JOIN `{$schema['role_permissions_table']}` rp ON rp.role_id = r.id
    LEFT JOIN `{$schema['permissions_table']}` p ON p.id = rp.permission_id
    ORDER BY r.id, p.`{$keyCol}`
";

$rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);

$roleMap = [];
foreach ($rows as $row) {
    $slug = rbac_audit_normalize_role_slug($row['role_slug'] ?? null, $row['role_name'] ?? null);
    if ($slug === '') {
        $slug = 'ROLE_' . (int) $row['role_id'];
    }

    if (!isset($roleMap[$slug])) {
        $isAdmin = in_array($slug, $RBAC_PERMISSION_MAPPING['admin_wildcard'] ?? [], true)
            || ((int) ($row['is_system_admin'] ?? 0) === 1);

        $roleMap[$slug] = [
            'role_id' => (int) $row['role_id'],
            'slug' => $slug,
            'name' => (string) ($row['role_name'] ?? $slug),
            'is_admin' => $isAdmin,
            'raw_permissions' => [],
        ];
    }

    $raw = trim((string) ($row['permission_key'] ?? ''));
    if ($raw !== '') {
        $roleMap[$slug]['raw_permissions'][] = $raw;
    }
}

$report = [
    'generated_at' => date('c'),
    'audit_model' => 'role_capability_policy',
    'schema' => $schema,
    'roles' => [],
    'accepted' => [],
    'summary' => [
        'roles_scanned' => 0,
        'critical' => 0,
        'warning' => 0,
        'pass' => 0,
        'no_policy' => 0,
    ],
];

$totalCritical = 0;
$totalWarning = 0;
$roleResultsForUsers = [];
$templateDiffReport = rbac_template_build_diff_report($db);

foreach ($roleMap as $slug => $meta) {
    $raw = array_values(array_unique($meta['raw_permissions']));
    sort($raw);

    if ($meta['is_admin']) {
        $status = 'PASS';
        $issues = [];
        $warnings = ['Admin wildcard — all capabilities accepted by design'];
        $statusWarnings = [];
        $accepted = ['Full platform capability (GLOBAL_ADMIN policy)'];
        $expectedRisk = ['view' => 'GLOBAL', 'edit' => 'GLOBAL', 'delete' => 'GLOBAL', 'approve' => 'GLOBAL', 'create' => true, 'comment' => true];
        $actualRisk = $expectedRisk;
        $drift = [];
        $report['summary']['pass']++;
    } else {
        $policy = rbac_audit_resolve_policy($slug, $RBAC_POLICY_CONFIG);
        $policyKey = $RBAC_POLICY_CONFIG['role_aliases'][$slug] ?? $slug;
        $expectedRisk = $policy['risk'] ?? null;
        $permSet = rbac_audit_perm_set($raw);

        $actualRisk = $expectedRisk !== null
            ? rbac_audit_infer_risk_capabilities($expectedRisk, $permSet, $RBAC_PERMISSION_MAPPING)
            : rbac_audit_infer_risk_capabilities(['view' => false, 'edit' => false], $permSet, $RBAC_PERMISSION_MAPPING);
        $drift = rbac_audit_capability_drift($raw, $RBAC_PERMISSION_MAPPING, $expectedRisk);

        if ($expectedRisk === null) {
            $compare = ['critical' => [], 'warnings' => ['No capability policy defined for role'], 'accepted' => [], 'status_warnings' => ['No capability policy defined for role']];
            $sodViolations = [];
            $report['summary']['no_policy']++;
        } else {
            $compare = rbac_audit_compare_capabilities($expectedRisk, $actualRisk, $permSet, $RBAC_PERMISSION_MAPPING);
            $sodViolations = rbac_audit_sod_violations($raw, $RBAC_POLICY_CONFIG, $policyKey);
            if ($sodViolations === [] && isset($RBAC_POLICY_CONFIG['sod'][$slug])) {
                $sodViolations = rbac_audit_sod_violations($raw, $RBAC_POLICY_CONFIG, $slug);
            }
        }

        $issues = array_merge($compare['critical'], $sodViolations);
        $driftWarnings = array_map(
            static fn(string $p): string => "Capability drift: {$p}",
            $drift
        );
        $warnings = array_merge($compare['warnings'], $driftWarnings);
        $statusWarnings = array_merge($compare['status_warnings'] ?? [], $driftWarnings);
        $accepted = $compare['accepted'];

        if ($issues !== []) {
            $status = 'CRITICAL';
            $report['summary']['critical']++;
        } elseif ($statusWarnings !== []) {
            $status = 'WARNING';
            $report['summary']['warning']++;
        } else {
            $status = 'PASS';
            $report['summary']['pass']++;
        }
    }

    $totalCritical += ($status === 'CRITICAL') ? count($issues) : 0;
    $totalWarning += count($warnings);

    $templateRole = $templateDiffReport['roles'][$slug] ?? null;
    $templateMissing = $templateRole['missing'] ?? [];
    $templateExtra = $templateRole['extra'] ?? [];
    $templateRawStatus = $templateRole['status'] ?? 'NOT_MANAGED';
    if ($templateRawStatus === 'NEEDS_NORMALIZATION') {
        $templateStatus = 'WARNING';
    } elseif ($templateRawStatus === 'ALIGNED') {
        $templateStatus = 'PASS';
    } else {
        $templateStatus = $templateRawStatus;
    }

    $roleEntry = [
        'role' => $slug,
        'role_id' => $meta['role_id'],
        'name' => $meta['name'],
        'status' => $status,
        'capability_status' => $status,
        'template_status' => $templateStatus,
        'expected' => array_merge(['risk' => $expectedRisk ?? null], rbac_audit_flatten_risk_caps($expectedRisk)),
        'actual' => array_merge(['risk' => $actualRisk], rbac_audit_flatten_risk_caps($actualRisk)),
        'actual_permissions' => $raw,
        'issues' => $issues,
        'warnings' => $warnings,
        'accepted' => $accepted,
        'drift_permissions' => $drift ?? [],
        'has_policy' => ($expectedRisk ?? null) !== null || $meta['is_admin'],
        'template' => [
            'status' => $templateStatus,
            'missing' => $templateMissing,
            'extra' => $templateExtra,
            'expected_permissions' => $templateRole['expected_permissions'] ?? [],
        ],
    ];

    $report['roles'][$slug] = $roleEntry;
    $roleResultsForUsers[$slug] = $roleEntry;

    if ($status === 'PASS' && $accepted !== []) {
        $report['accepted'][] = $slug . ': ' . ($accepted[0] ?? 'policy match');
    }
}

$report['summary']['roles_scanned'] = count($roleMap);
$report['summary']['issue_count_critical'] = $totalCritical;
$report['summary']['issue_count_warning'] = $totalWarning;
$report['summary']['template_needs_normalization'] = $templateDiffReport['summary']['needs_normalization'] ?? 0;
$report['summary']['template_aligned'] = $templateDiffReport['summary']['aligned'] ?? 0;
$report['template_diff'] = $templateDiffReport;

if ($includeUsers) {
    $report['user_impact'] = rbac_audit_user_impact($db, $schema, $roleResultsForUsers);
}

db_close($db);

$outputDir = dirname($outputPath);
if (!is_dir($outputDir)) {
    mkdir($outputDir, 0755, true);
}
file_put_contents(
    $outputPath,
    json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"
);

// ---------------------------------------------------------------------------
// CLI output
// ---------------------------------------------------------------------------

if (!$jsonOnly) {
    echo "RBAC Capability Audit\n";
    echo str_repeat('=', 60) . "\n";
    echo 'Generated: ' . $report['generated_at'] . "\n";
    echo 'JSON report: ' . $outputPath . "\n\n";

    foreach ($report['roles'] as $slug => $roleData) {
        echo "ROLE: {$slug}\n\n";

        $exp = $roleData['expected']['risk'] ?? [];
        if (is_array($exp) && $exp !== []) {
            echo "Expected:\n\n";
            echo "  Risk View:\n    " . rbac_audit_scope_label($exp['view'] ?? false) . "\n\n";
            echo "  Risk Edit:\n    " . rbac_audit_scope_label($exp['edit'] ?? false) . "\n\n";
        } else {
            echo "Expected:\n  (no policy — admin or unmapped)\n\n";
        }

        echo "Actual permissions:\n";
        foreach ($roleData['actual_permissions'] as $p) {
            echo "  {$p}\n";
        }
        echo "\n";

        $act = $roleData['actual']['risk'] ?? [];
        echo "Inferred capabilities:\n";
        echo '  view: ' . rbac_audit_scope_label($act['view'] ?? false) . "\n";
        echo '  edit: ' . rbac_audit_scope_label($act['edit'] ?? false) . "\n\n";

        echo "Result:\n\n";
        if ($roleData['status'] === 'PASS') {
            echo "  ✔ PASS (capability)\n";
        } elseif ($roleData['status'] === 'CRITICAL') {
            foreach ($roleData['issues'] as $issue) {
                echo "  ❌ CRITICAL: {$issue}\n";
            }
        } else {
            foreach ($roleData['warnings'] as $w) {
                echo "  ⚠ WARNING: {$w}\n";
            }
        }

        $tpl = $roleData['template'] ?? [];
        if (($tpl['status'] ?? 'NOT_MANAGED') !== 'NOT_MANAGED' && ($tpl['status'] ?? '') !== 'PROTECTED') {
            echo "\nTemplate Drift Report\n\n";
            echo '  Capability: ' . ($roleData['capability_status'] ?? $roleData['status']) . "\n";
            echo '  Template:   ' . ($tpl['status'] ?? 'N/A') . "\n";
            if (!empty($tpl['missing'])) {
                echo "\n  Missing:\n";
                foreach ($tpl['missing'] as $m) {
                    echo "    - {$m}\n";
                }
            }
            if (!empty($tpl['extra'])) {
                echo "\n  Extra:\n";
                foreach (array_slice($tpl['extra'], 0, 6) as $e) {
                    echo "    - {$e}\n";
                }
                if (count($tpl['extra']) > 6) {
                    echo '    ... +' . (count($tpl['extra']) - 6) . " more\n";
                }
            }
        }
        echo "\n" . str_repeat('-', 60) . "\n\n";
    }

    echo "Summary\n";
    echo "  Roles scanned:  {$report['summary']['roles_scanned']}\n";
    echo "  PASS:           {$report['summary']['pass']}\n";
    echo "  WARNING roles:  {$report['summary']['warning']}\n";
    echo "  CRITICAL roles: {$report['summary']['critical']}\n";
    echo "  No policy:      {$report['summary']['no_policy']}\n";
    echo "  Template drift: {$report['summary']['template_needs_normalization']} role(s) NEEDS_NORMALIZATION\n\n";

    $criticalRoles = array_keys(array_filter(
        $report['roles'],
        static fn(array $r): bool => $r['status'] === 'CRITICAL'
    ));
    if ($criticalRoles !== []) {
        echo "Critical:\n";
        foreach ($criticalRoles as $cr) {
            echo "  - {$cr}\n";
        }
        echo "\n";
    }

    $passRoles = array_keys(array_filter(
        $report['roles'],
        static fn(array $r): bool => $r['status'] === 'PASS' && !($roleMap[$r['role']]['is_admin'] ?? false)
    ));
    if ($passRoles !== []) {
        echo "Accepted:\n";
        foreach (array_slice($passRoles, 0, 8) as $pr) {
            echo "  - {$pr}\n";
        }
        echo "\n";
    }

    echo ($report['summary']['critical'] > 0 ? "Result: FAIL\n" : "Result: PASS\n");

    if ($includeUsers && !empty($report['user_impact'])) {
        echo "\nUser impact (roles violating capability policy)\n";
        echo str_repeat('-', 60) . "\n";
        foreach ($report['user_impact'] as $userRow) {
            echo 'User: ' . $userRow['username'] . "\n";
            echo 'Role: ' . $userRow['role'] . "\n";
            echo "Violation:\n";
            foreach ($userRow['violations'] as $v) {
                echo "  - {$v}\n";
            }
            echo 'Risk: ' . $userRow['risk'] . "\n\n";
        }
    }
}

if ($emitJson && !$jsonOnly) {
    echo "\n(Full JSON: {$outputPath})\n";
}

if ($jsonOnly) {
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
}

exit($report['summary']['critical'] > 0 ? 1 : 0);
