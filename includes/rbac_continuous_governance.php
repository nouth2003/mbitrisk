<?php

declare(strict_types=1);

/**
 * RBAC Continuous Governance engine — read-only health checks.
 */

require_once realpath(__DIR__ . '/../scripts/rbac_template_lib.php');

/** @return array<string, mixed> */
function rbac_governance_policy_config(): array
{
    static $cfg = null;
    if ($cfg === null) {
        $cfg = require realpath(__DIR__ . '/../scripts/rbac_policy.php');
    }

    return $cfg;
}

function rbac_governance_normalize_slug(?string $slug): string
{
    return rbac_template_normalize_slug($slug);
}

function rbac_governance_scope_rank(string $scope): int
{
    return match (strtoupper($scope)) {
        'OWNED' => 1,
        'TEAM' => 2,
        'CENTER' => 3,
        'GLOBAL' => 4,
        default => 0,
    };
}

function rbac_governance_resolve_policy_slug(string $slug): string
{
    $aliases = rbac_governance_policy_config()['role_aliases'] ?? [];

    return $aliases[$slug] ?? $slug;
}

function rbac_governance_expected_max_scope(string $roleSlug): ?int
{
    $slug = rbac_governance_resolve_policy_slug($roleSlug);
    $view = rbac_governance_policy_config()['policies'][$slug]['risk']['view'] ?? false;
    if ($view === false || $view === true) {
        return $view === true ? 4 : null;
    }

    return rbac_governance_scope_rank((string) $view);
}

/**
 * @param PDO|\CeProfilerPdoProxy $db
 * @return array{critical: list<array<string, mixed>>, warnings: list<array<string, mixed>>, status: string}
 */
function rbac_governance_check_permission_escalation($db): array
{
    /** @var array<string, mixed> $mapping */
    $mapping = require realpath(__DIR__ . '/../scripts/rbac_permission_mapping.php');
    $policy = rbac_governance_policy_config();

    $critical = [];
    $warnings = [];

    $sql = '
        SELECT r.slug AS role_slug, p.`key` AS permission_key
        FROM roles r
        INNER JOIN role_permissions rp ON rp.role_id = r.id
        INNER JOIN permissions p ON p.id = rp.permission_id
        ORDER BY r.slug, p.`key`
    ';
    $rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    $byRole = [];
    foreach ($rows as $row) {
        $slug = rbac_governance_normalize_slug($row['role_slug'] ?? '');
        $byRole[$slug][] = (string) $row['permission_key'];
    }

    $viewAllKeys = $mapping['view_all_permission_keys'] ?? ['view_all_risks'];
    $editKeys = $mapping['capability_permissions']['risk.edit'] ?? ['modify_risks'];

    foreach ($byRole as $slug => $keys) {
        $policySlug = rbac_governance_resolve_policy_slug($slug);
        $risk = $policy['policies'][$policySlug]['risk'] ?? null;
        if ($risk === null) {
            continue;
        }

        $expView = $risk['view'] ?? false;
        $expEdit = $risk['edit'] ?? false;
        $permSet = array_fill_keys(array_map('strtolower', $keys), true);

        $hasViewAll = false;
        foreach ($viewAllKeys as $vk) {
            if (isset($permSet[strtolower($vk)])) {
                $hasViewAll = true;
                break;
            }
        }

        if ($hasViewAll && rbac_governance_scope_rank((string) $expView) <= rbac_governance_scope_rank('OWNED')) {
            $critical[] = [
                'type' => 'permission_escalation',
                'role' => $slug,
                'permission' => 'view_all_risks',
                'message' => "{$slug} has GLOBAL view permission but policy expects OWNED-only view",
            ];
        }

        $hasModify = false;
        foreach ($editKeys as $ek) {
            if (isset($permSet[strtolower($ek)])) {
                $hasModify = true;
                break;
            }
        }

        if ($hasModify && $expEdit === false) {
            $critical[] = [
                'type' => 'permission_escalation',
                'role' => $slug,
                'permission' => 'modify_risks',
                'message' => "{$slug} has edit permission but policy expects edit=NONE",
            ];
        }

        foreach ($policy['sod'][$policySlug]['forbidden_permissions'] ?? [] as $fk) {
            if (isset($permSet[strtolower($fk)])) {
                $critical[] = [
                    'type' => 'permission_escalation',
                    'role' => $slug,
                    'permission' => $fk,
                    'message' => "SoD forbidden permission `{$fk}` on {$slug}",
                ];
            }
        }
    }

    return [
        'critical' => $critical,
        'warnings' => $warnings,
        'status' => $critical === [] ? 'PASS' : 'FAIL',
    ];
}

/**
 * @param PDO|\CeProfilerPdoProxy $db
 */
function rbac_governance_check_scope_integrity($db): array
{
    $critical = [];
    $warnings = [];

    $sql = '
        SELECT u.username, UPPER(r.slug) AS role_slug, rs.scope_type, rs.user_id
        FROM role_scopes rs
        INNER JOIN roles r ON r.id = rs.role_id
        INNER JOIN user u ON u.value = rs.user_id
        WHERE u.enabled = 1
        ORDER BY u.username, role_slug
    ';
    $rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as $row) {
        $roleSlug = rbac_governance_normalize_slug($row['role_slug'] ?? '');
        $scopeType = strtoupper((string) ($row['scope_type'] ?? ''));
        $maxScope = rbac_governance_expected_max_scope($roleSlug);
        if ($maxScope === null || $maxScope > rbac_governance_scope_rank('OWNED')) {
            continue;
        }

        $actualRank = rbac_governance_scope_rank($scopeType);
        if ($actualRank > $maxScope) {
            $severity = $actualRank >= rbac_governance_scope_rank('GLOBAL') ? 'CRITICAL' : 'WARNING';
            $entry = [
                'type' => 'scope_mismatch',
                'severity' => $severity,
                'user_id' => (int) $row['user_id'],
                'username' => (string) $row['username'],
                'role' => $roleSlug,
                'scope_type' => $scopeType,
                'expected_max' => $maxScope,
                'message' => "User {$row['username']} has {$roleSlug} scope {$scopeType} exceeding policy ceiling OWNED",
            ];
            if ($severity === 'CRITICAL') {
                $critical[] = $entry;
            } else {
                $warnings[] = $entry;
            }
        }
    }

    return [
        'critical' => $critical,
        'warnings' => $warnings,
        'status' => $critical === [] ? 'PASS' : 'FAIL',
    ];
}

/**
 * @param PDO|\CeProfilerPdoProxy $db
 */
function rbac_governance_check_template_drift($db): array
{
    $diff = rbac_template_build_diff_report($db);
    $critical = [];
    $warnings = [];

    foreach ($diff['roles'] as $slug => $role) {
        if (($role['status'] ?? '') !== 'NEEDS_NORMALIZATION') {
            continue;
        }
        if (!empty($role['missing'])) {
            $warnings[] = [
                'type' => 'template_drift',
                'role' => $slug,
                'missing' => $role['missing'],
                'message' => "{$slug} missing canonical permissions",
            ];
        }
        if (!empty($role['extra'])) {
            $warnings[] = [
                'type' => 'template_drift',
                'role' => $slug,
                'extra' => array_slice($role['extra'], 0, 20),
                'message' => "{$slug} has extra permissions outside canonical template",
            ];
        }
    }

    return [
        'critical' => $critical,
        'warnings' => $warnings,
        'status' => ($diff['summary']['needs_normalization'] ?? 0) === 0 ? 'PASS' : 'WARNING',
        'summary' => $diff['summary'],
    ];
}

/**
 * @param PDO|\CeProfilerPdoProxy $db
 * @return array<string, mixed>
 */
function rbac_governance_run_continuous_audit($db): array
{
    require_once realpath(__DIR__ . '/rbac_sod_governance.php');

    $escalation = rbac_governance_check_permission_escalation($db);
    $scope = rbac_governance_check_scope_integrity($db);
    $template = rbac_governance_check_template_drift($db);
    $sod = rbac_sod_governance_detect_all($db);

    $critical = array_merge(
        $escalation['critical'],
        $scope['critical'],
        $template['critical'],
        $sod['critical']
    );
    $warnings = array_merge(
        $escalation['warnings'],
        $scope['warnings'],
        $template['warnings'],
        $sod['warnings']
    );

    $overall = $critical === [] ? 'PASS' : 'FAIL';

    return [
        'timestamp' => date('c'),
        'status' => $overall,
        'critical' => count($critical),
        'warnings' => count($warnings),
        'checks' => [
            'permission_escalation' => $escalation['status'],
            'scope_integrity' => $scope['status'],
            'template_drift' => $template['status'],
            'sod_conflicts' => $sod['status'],
        ],
        'findings' => [
            'critical' => $critical,
            'warnings' => $warnings,
        ],
        'sod_violations' => $sod['violations'],
        'template_summary' => $template['summary'] ?? [],
    ];
}

/**
 * @param PDO|\CeProfilerPdoProxy $db
 */
function rbac_governance_store_audit_run($db, array $report, string $reportFile, string $executedBy = 'system'): int
{
    if (!rbac_governance_table_exists($db, 'rbac_audit_runs')) {
        return 0;
    }

    $stmt = $db->prepare(
        'INSERT INTO rbac_audit_runs
            (run_time, status, critical_count, warning_count, report_file, executed_by, summary_json)
         VALUES (NOW(), :status, :critical, :warnings, :file, :by, :json)'
    );
    $stmt->execute([
        ':status' => $report['status'] ?? 'FAIL',
        ':critical' => (int) ($report['critical'] ?? 0),
        ':warnings' => (int) ($report['warnings'] ?? 0),
        ':file' => $reportFile,
        ':by' => $executedBy,
        ':json' => json_encode($report, JSON_UNESCAPED_SLASHES),
    ]);

    return (int) $db->lastInsertId();
}

/** @param PDO|\CeProfilerPdoProxy $db */
function rbac_governance_table_exists($db, string $table): bool
{
    $stmt = $db->prepare('SHOW TABLES LIKE :t');
    $stmt->execute([':t' => $table]);
    $rows = $stmt->fetchAll(PDO::FETCH_NUM);
    $stmt->closeCursor();

    return $rows !== [];
}

/**
 * @param PDO|\CeProfilerPdoProxy $db
 * @return array<string, mixed>
 */
function rbac_governance_dashboard_snapshot($db): array
{
    $auditPath = realpath(__DIR__ . '/../scripts/output/rbac_continuous_audit.json');
    if ($auditPath && is_file($auditPath)) {
        $cached = json_decode((string) file_get_contents($auditPath), true);
        if (is_array($cached) && isset($cached['status'])) {
            $audit = $cached;
        }
    }
    if (!isset($audit)) {
        $audit = rbac_governance_run_continuous_audit($db);
    }

    $sodOpen = count($audit['sod_violations'] ?? []);
    $pendingReviews = 0;
    $completedPct = 0;

    if (rbac_governance_table_exists($db, 'rbac_access_reviews')) {
        $pendingReviews = (int) $db->query(
            "SELECT COUNT(*) FROM rbac_access_reviews WHERE decision IS NULL OR decision = ''"
        )->fetchColumn();
        $total = (int) $db->query('SELECT COUNT(*) FROM rbac_access_reviews')->fetchColumn();
        $done = (int) $db->query(
            "SELECT COUNT(*) FROM rbac_access_reviews WHERE decision IS NOT NULL AND decision != ''"
        )->fetchColumn();
        $completedPct = $total > 0 ? (int) round(($done / $total) * 100) : 0;
    }

    $openExceptions = 0;
    if (rbac_governance_table_exists($db, 'rbac_exceptions')) {
        $openExceptions = (int) $db->query(
            "SELECT COUNT(*) FROM rbac_exceptions WHERE status = 'APPROVED' AND expires_at > NOW()"
        )->fetchColumn();
    }

    $roleCompliance = [];
    $diff = rbac_template_build_diff_report($db);
    foreach ($diff['roles'] as $slug => $role) {
        if (in_array($role['status'] ?? '', ['PROTECTED', 'NOT_MANAGED'], true)) {
            continue;
        }
        $roleCompliance[$slug] = ($role['status'] ?? '') === 'ALIGNED' ? 'PASS' : 'WARNING';
    }

    return [
        'health' => [
            'critical' => (int) ($audit['critical'] ?? 0),
            'warnings' => (int) ($audit['warnings'] ?? 0),
            'status' => $audit['status'] ?? 'UNKNOWN',
        ],
        'role_compliance' => $roleCompliance,
        'sod_violations_open' => $sodOpen,
        'access_review' => [
            'pending' => $pendingReviews,
            'completed_percent' => $completedPct,
        ],
        'exceptions_active' => $openExceptions,
        'last_audit' => $audit,
    ];
}
