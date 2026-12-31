<?php

declare(strict_types=1);

/**
 * Governance-layer SoD detection — policy file + existing rbac_sod engine.
 */

require_once realpath(__DIR__ . '/rbac_sod.php');

/** @return list<array<string, mixed>> */
function rbac_sod_governance_load_policy(): array
{
    static $policy = null;
    if ($policy === null) {
        $path = realpath(__DIR__ . '/../scripts/rbac_sod_policy.php');
        $policy = $path ? require $path : [];
    }

    return $policy;
}

function rbac_sod_governance_normalize_slug(string $slug): string
{
    return strtoupper(trim($slug));
}

/**
 * @param list<string> $userSlugs uppercase role slugs assigned to user
 * @return list<array<string, mixed>>
 */
function rbac_sod_governance_check_user_roles(int $user_id, array $userSlugs): array
{
    $violations = [];
    $normalized = [];
    foreach ($userSlugs as $s) {
        $normalized[rbac_sod_governance_normalize_slug($s)] = true;
    }

    foreach (rbac_sod_governance_load_policy() as $rule) {
        foreach ($rule['deny_roles'] ?? [] as $pair) {
            if (count($pair) < 2) {
                continue;
            }
            $a = rbac_sod_governance_normalize_slug($pair[0]);
            $b = rbac_sod_governance_normalize_slug($pair[1]);
            if (isset($normalized[$a], $normalized[$b])) {
                $violations[] = [
                    'user_id' => $user_id,
                    'rule' => $rule['name'] ?? 'SoD conflict',
                    'role_1' => $a,
                    'role_2' => $b,
                    'severity' => $rule['severity'] ?? 'HIGH',
                    'message' => ($rule['name'] ?? 'Conflict') . ": {$a} + {$b}",
                ];
            }
        }
    }

    return $violations;
}

/**
 * @param PDO|\CeProfilerPdoProxy $db
 * @return array{status:string, critical:list<array>, warnings:list<array>, violations:list<array>}
 */
function rbac_sod_governance_detect_all($db): array
{
    $critical = [];
    $warnings = [];
    $violations = [];

    $rows = $db->query(
        'SELECT rs.user_id, u.username, UPPER(r.slug) AS role_slug
         FROM role_scopes rs
         INNER JOIN roles r ON r.id = rs.role_id
         INNER JOIN user u ON u.value = rs.user_id AND u.enabled = 1
         ORDER BY rs.user_id'
    )->fetchAll(PDO::FETCH_ASSOC);

    $byUser = [];
    foreach ($rows as $row) {
        $uid = (int) $row['user_id'];
        if (!isset($byUser[$uid])) {
            $byUser[$uid] = ['username' => (string) $row['username'], 'roles' => []];
        }
        $byUser[$uid]['roles'][] = (string) $row['role_slug'];
    }

    foreach ($byUser as $uid => $meta) {
        $roles = array_values(array_unique($meta['roles']));
        $policyHits = rbac_sod_governance_check_user_roles($uid, $roles);
        foreach ($policyHits as $hit) {
            $hit['username'] = $meta['username'];
            $violations[] = $hit;
            if (($hit['severity'] ?? '') === 'CRITICAL') {
                $critical[] = $hit;
            } else {
                $warnings[] = $hit;
            }
        }
    }

    $seenExisting = [];
    foreach (rbac_detect_sod_violations(null) as $existing) {
        $key = ($existing['user_id'] ?? 0) . '|' . ($existing['pair_key'] ?? ($existing['role_1'] ?? '') . '|' . ($existing['role_2'] ?? ''));
        if (isset($seenExisting[$key])) {
            continue;
        }
        $seenExisting[$key] = true;
        $violations[] = $existing;
        $sev = strtoupper((string) ($existing['rule_severity'] ?? $existing['severity'] ?? 'HIGH'));
        if ($sev === 'HIGH' || $sev === 'CRITICAL') {
            $critical[] = $existing;
        } else {
            $warnings[] = $existing;
        }
    }

    return [
        'status' => $critical === [] ? 'PASS' : 'FAIL',
        'critical' => $critical,
        'warnings' => $warnings,
        'violations' => $violations,
    ];
}

/**
 * Simulate SoD for test user role set (no DB write).
 *
 * @param list<string> $roles
 * @return list<array<string, mixed>>
 */
function rbac_sod_governance_simulate_roles(array $roles): array
{
    return rbac_sod_governance_check_user_roles(0, $roles);
}
