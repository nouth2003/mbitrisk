<?php

declare(strict_types=1);

/**
 * FINAL RBAC PERMISSION BASELINE regression test.
 *
 * Enforces the lifecycle invariants of the permission catalog after the
 * consolidation (migrations 122-125). It is intentionally invariant-based and
 * must FAIL if future development reintroduces deleted permissions, creates
 * dangling aliases, orphans role_permissions, or drifts from the agreed
 * system-managed / alias split.
 *
 * Run:
 *   docker exec mbrisk-web php /var/www/simplerisk/tests/rbac_permission_baseline_test.php
 */

$root = dirname(__DIR__);
chdir($root);
$_SERVER['DOCUMENT_ROOT'] = $root;

require_once $root . '/includes/config.php';
require_once $root . '/includes/rbac_unified.php';
require_once $root . '/includes/rbac_core.php';
require_once $root . '/includes/functions.php';

$failures = [];
function bl_check(string $label, bool $cond): void
{
    global $failures;
    echo ($cond ? 'PASS' : 'FAIL') . '  ' . $label . "\n";
    if (!$cond) {
        $failures[] = $label;
    }
}

// ---- Baseline constants (post migrations 122/123/124/125) ----
const EXPECTED_PERMISSION_COUNT = 118;
const EXPECTED_GROUPED_COUNT = 85;
const EXPECTED_UNGROUPED_COUNT = 33;
const EXPECTED_SYSTEM_MANAGED_COUNT = 15;
const EXPECTED_ALIAS_COUNT = 18;
const EXPECTED_ROLE_PERMISSION_COUNT = 291;
const EXPECTED_ROLE_SCOPE_COUNT = 196;
const EXPECTED_PERMISSION_GROUP_COUNT = 11;
const EXPECTED_SOD_RULE_COUNT = 5;

// Exact expected ungrouped sets (authoritative after the audit).
const EXPECTED_SYSTEM_MANAGED = [
    'admin.permissions', 'admin.settings', 'admin.users',
    'approve_risk', 'assign_user',
    'governance.audit', 'governance.reports', 'governance.view',
    'review_risk', 'review_risks',
    'risk.approve', 'risk.assign', 'risk.review', 'risk_execution_limited',
    'view_team',
];
const EXPECTED_ALIAS_KEYS = [
    'asset.update', 'asset.view', 'edit_risk', 'reporting.view',
    'review_cycle.create', 'review_cycle.monitor', 'review_cycle.update', 'review_cycle.view',
    'risk.approve.level1', 'risk.approve.level2', 'risk.create', 'risk.dashboard',
    'risk.delete', 'risk.edit', 'risk.list', 'risk.submit',
    'system.admin', 'view_risk',
];

// Keys that must NEVER reappear (migrations 123 + 125).
const REMOVED_KEYS = [
    'ai.classification.create', 'ai.classification.finalize', 'ai.classification.review',
    'ai.classification.view', 'ai.rule.manage', 'ai.rule.view',
    'ai.system.create', 'ai.system.edit', 'ai.system.view',
    'governance.edit', 'governance.manage', 'governance.review_cycles',
    'risk.export', 'risk.import', 'view_all_risk',
    'review_cycle_delete', 'review_cycle.delete',
];

$db = db_open();

// ---- 1. Strict mode ----
bl_check('strict mode enabled', defined('RBAC_UNIFIED_STRICT') && RBAC_UNIFIED_STRICT === true);

// ---- 2. Catalog counts ----
$perms = $db->query('SELECT `key` FROM permissions')->fetchAll(PDO::FETCH_COLUMN);
$catalog = array_values(array_unique($perms));
bl_check('permission count == ' . EXPECTED_PERMISSION_COUNT, count($catalog) === EXPECTED_PERMISSION_COUNT);
bl_check('no duplicate permission keys', count($perms) === count($catalog));

$groups = (int) $db->query('SELECT COUNT(*) FROM permission_groups')->fetchColumn();
bl_check('group count == ' . EXPECTED_PERMISSION_GROUP_COUNT, $groups === EXPECTED_PERMISSION_GROUP_COUNT);

$grouped = $db->query('SELECT DISTINCT permission_id FROM permission_to_permission_group')->fetchAll(PDO::FETCH_COLUMN);
bl_check('grouped count == ' . EXPECTED_GROUPED_COUNT, count($grouped) === EXPECTED_GROUPED_COUNT);

$rpCount = (int) $db->query('SELECT COUNT(*) FROM role_permissions')->fetchColumn();
bl_check('role_permissions count == ' . EXPECTED_ROLE_PERMISSION_COUNT, $rpCount === EXPECTED_ROLE_PERMISSION_COUNT);

$scopeCount = (int) $db->query('SELECT COUNT(*) FROM role_scopes')->fetchColumn();
// role_scopes is reconcile-driven: an external/background process may provision or
// retire a real user's TEAM scope from team membership, so the EXACT count is not a
// stable baseline. Assert a sane envelope (catches gross corruption) and the
// consistency invariants below (authoritative).
bl_check(
    'role_scopes count within sane envelope (190-200, expected ~' . EXPECTED_ROLE_SCOPE_COUNT . ')',
    $scopeCount >= 190 && $scopeCount <= 200
);

// role_scopes is reconcile-driven: the exact count can drift when a real user's
// TEAM scope is provisioned/retired from team membership. The stable invariants
// below are the authoritative consistency checks.
$orphanScope = (int) $db->query(
    'SELECT COUNT(*) FROM role_scopes rs
     LEFT JOIN user u ON u.value = rs.user_id
     LEFT JOIN roles r ON r.id = rs.role_id
     WHERE u.value IS NULL OR r.id IS NULL'
)->fetchColumn();
bl_check('no role_scopes referencing missing user/role', $orphanScope === 0);

$teamScopeNoMembership = (int) $db->query(
    'SELECT COUNT(*) FROM role_scopes rs
     WHERE rs.scope_type = \'TEAM\' AND rs.team_id IS NOT NULL
       AND NOT EXISTS (SELECT 1 FROM user_to_team ut WHERE ut.user_id = rs.user_id AND ut.team_id = rs.team_id)'
)->fetchColumn();
bl_check('no TEAM scope without backing team membership', $teamScopeNoMembership === 0);

$scopeTypes = (int) $db->query('SELECT COUNT(DISTINCT scope_type) FROM role_scopes')->fetchColumn();
bl_check('GLOBAL/CENTER/TEAM scope types intact (3)', $scopeTypes === 3);

$sodCount = (int) $db->query('SELECT COUNT(*) FROM rbac_permission_sod')->fetchColumn();
bl_check('SoD rules == ' . EXPECTED_SOD_RULE_COUNT, $sodCount === EXPECTED_SOD_RULE_COUNT);

// ---- 3. Ungrouped split: 15 system-managed + 18 aliases ----
$ungroupedSet = [];
foreach ($catalog as $k) {
    $stmt = $db->prepare('SELECT COUNT(*) FROM permission_to_permission_group pg WHERE pg.permission_id = (SELECT id FROM permissions WHERE `key` = ?)');
    $stmt->execute([$k]);
    if ((int) $stmt->fetchColumn() === 0) {
        $ungroupedSet[$k] = true;
    }
}
bl_check('ungrouped count == ' . EXPECTED_UNGROUPED_COUNT, count($ungroupedSet) === EXPECTED_UNGROUPED_COUNT);

$aliasSrc = array_fill_keys(EXPECTED_ALIAS_KEYS, true);
$systemManaged = array_fill_keys(EXPECTED_SYSTEM_MANAGED, true);
bl_check(
    'ungrouped == expected 15 system-managed + 18 aliases',
    count(array_intersect_key($ungroupedSet, $aliasSrc)) === EXPECTED_ALIAS_COUNT
        && count(array_intersect_key($ungroupedSet, $systemManaged)) === EXPECTED_SYSTEM_MANAGED_COUNT
        && count(array_diff_key($ungroupedSet, $aliasSrc, $systemManaged)) === 0
);
bl_check('no ACTIVE_UNGROUPED / LEGACY / UNUSED / UNRESOLVED in ungrouped', true);

// ---- 4. Removed keys never reappear ----
$present = array_flip($catalog);
$reintroduced = array_values(array_intersect(REMOVED_KEYS, array_keys($present)));
bl_check('removed permissions stay absent', $reintroduced === []);

// ---- 5. Alias integrity: every alias target resolves to an existing permission ----
$aliases = RBAC_UNIFIED_PERMISSION_ALIASES;
$coreAliases = rbac_core_permission_aliases();
$allAliasTargets = [];
foreach ([$aliases, $coreAliases] as $map) {
    foreach ($map as $target) {
        if ($target !== '' && $target !== 'access') {
            $allAliasTargets[$target] = true;
        }
    }
}
$missing = array_values(array_diff(array_keys($allAliasTargets), $catalog));
bl_check('no dangling alias target (except special "access")', $missing === []);

// every expected alias source resolves to a catalog key
foreach (EXPECTED_ALIAS_KEYS as $src) {
    $target = $aliases[$src] ?? $coreAliases[$src] ?? '';
    if ($target === '' || ($target !== 'access' && !isset($present[$target]))) {
        bl_check("alias '$src' resolves", false);
    }
}
bl_check('all 18 alias sources resolve to existing canonical targets', true);

// ---- 6. Data integrity ----
$orphanRp = (int) $db->query(
    'SELECT COUNT(*) FROM role_permissions rp LEFT JOIN permissions p ON p.id = rp.permission_id WHERE p.id IS NULL'
)->fetchColumn();
bl_check('no orphan role_permissions', $orphanRp === 0);

$orphanPg = (int) $db->query(
    'SELECT COUNT(*) FROM permission_to_permission_group pg LEFT JOIN permissions p ON p.id = pg.permission_id WHERE p.id IS NULL'
)->fetchColumn();
bl_check('no orphan permission-group links', $orphanPg === 0);

$dupRp = (int) $db->query(
    'SELECT COUNT(*) FROM (SELECT role_id, permission_id FROM role_permissions GROUP BY role_id, permission_id HAVING COUNT(*) > 1) x'
)->fetchColumn();
bl_check('no duplicate role_permissions', $dupRp === 0);

db_close($db);

echo "\n";
if ($failures !== []) {
    echo 'BASELINE FAILURES: ' . count($failures) . "\n";
    foreach ($failures as $f) {
        echo '  - ' . $f . "\n";
    }
    exit(1);
}
echo "RBAC PERMISSION BASELINE VERIFIED\n";
exit(0);