<?php

declare(strict_types=1);

/**
 * Full permission catalog regression tests.
 *
 * Verifies the invariants established by the full Business Role Management audit:
 *   1. No duplicate permission keys.
 *   2. No broken permission alias targets (every RBAC_UNIFIED_PERMISSION_ALIASES
 *      target exists in the catalog).
 *   3. Confirmed-dead / legacy-alias-only permissions remain removed (migration 123)
 *      and the canonical VRM set remains present (migration 122).
 *   4. No fully-orphaned permissions: every catalog row has at least one of
 *      (group link, role assignment, code/config/alias reference).
 *   5. No orphan role_permissions / permission_group links.
 *   6. Role -> role_permissions -> role_scopes -> effective propagation still works.
 *
 * Run:
 *   docker exec mbrisk-web php /var/www/simplerisk/tests/rbac_permission_catalog_test.php
 */

$root = dirname(__DIR__);
chdir($root);
$_SERVER['DOCUMENT_ROOT'] = $root;

require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/rbac_unified.php';
require_once $root . '/includes/rbac_unified_store.php';
require_once $root . '/includes/permissions.php';

$failures = [];
function cat_check(string $label, bool $cond): void
{
    global $failures;
    echo ($cond ? 'PASS' : 'FAIL') . '  ' . $label . "\n";
    if (!$cond) {
        $failures[] = $label;
    }
}

/** Export RBAC_UNIFIED_PERMISSION_ALIASES targets. */
function rbac_unified_permission_aliases_export(): array
{
    return RBAC_UNIFIED_PERMISSION_ALIASES;
}

/** Keys referenced by config.php allowlists / baseline / protected maps. */
function rbac_permission_config_referenced_keys(): array
{
    static $keys = null;
    if ($keys !== null) {
        return $keys;
    }
    $config = rbac_unified_permission_config_keys();

    return $config;
}

/** Read permission keys referenced by config.php (allowlist/baseline/protected). */
function rbac_unified_permission_config_keys(): array
{
    $db = db_open();
    $catalogKeys = $db->query('SELECT `key` FROM permissions')->fetchAll(PDO::FETCH_COLUMN);
    db_close($db);

    $cfg = (string) @file_get_contents(dirname(__DIR__) . '/includes/config.php');
    $refs = [];
    foreach ($catalogKeys as $k) {
        if (strpos($cfg, "'" . $k . "'") !== false) {
            $refs[] = $k;
        }
    }

    return $refs;
}

// ---- load catalog ----
$db = db_open();
$perms = $db->query('SELECT id, `key`, name FROM permissions ORDER BY `key`')->fetchAll(PDO::FETCH_ASSOC);
$catalog = [];
foreach ($perms as $p) {
    $catalog[$p['key']] = (int) $p['id'];
}

// 1. duplicate keys
$dup = count($perms) - count(array_unique(array_column($perms, 'key')));
cat_check('catalog: no duplicate permission keys', $dup === 0);
cat_check('catalog: permission count is 118 (after migrations 123 + 125)', count($catalog) === 118);

// 2. alias targets exist
$aliasOk = true;
$aliases = rbac_unified_permission_aliases_export();
foreach ($aliases as $target) {
    if ($target === '') {
        continue;
    }
    if (!isset($catalog[$target]) && $target !== 'access') {
        $aliasOk = false;
        echo "FAIL  alias target missing from catalog: $target\n";
    }
}
cat_check('aliases: every RBAC_UNIFIED_PERMISSION_ALIASES target exists in catalog', $aliasOk);

// 3. removed keys stay removed; canonical VRM keys present
$removed = [
    'ai.classification.create', 'ai.classification.finalize', 'ai.classification.review',
    'ai.classification.view', 'ai.rule.manage', 'ai.rule.view',
    'ai.system.create', 'ai.system.edit', 'ai.system.view',
    'governance.edit', 'governance.manage', 'governance.review_cycles',
    'risk.export', 'risk.import', 'view_all_risk',
    'review_cycle_delete', 'review_cycle.delete',
];
$stillPresent = array_values(array_intersect($removed, array_keys($catalog)));
cat_check('catalog: migration-123/125 removed keys stay absent', $stillPresent === []);

$vrmCanonical = [
    'vrm.assessment.view', 'vrm.assessment.create', 'vrm.assessment.edit', 'vrm.assessment.submit',
    'vrm.assessment.approve_l1', 'vrm.assessment.approve_l2', 'vrm.assessment.reject',
    'vrm.assessment.assign_team_leader', 'vrm.assessment.assign_reviewer',
    'vrm.assessment.review', 'vrm.assessment.submit_review',
    'vrm.template.admin', 'vrm.vendor.catalog_edit',
    'thirdparty.template.view', 'thirdparty.templateset.view',
    'thirdparty.report.view', 'thirdparty.audit.view', 'tprm_access',
];
$missingVrm = array_values(array_diff($vrmCanonical, array_keys($catalog)));
cat_check('catalog: canonical VRM permissions present (migration 122)', $missingVrm === []);

// 4. no fully-orphaned permission (has group OR role OR code/config/alias reference)
$grouped = $db->query('SELECT permission_id FROM permission_to_permission_group')->fetchAll(PDO::FETCH_COLUMN);
$grouped = array_flip(array_map('intval', $grouped));
$inRoles = $db->query('SELECT permission_id FROM role_permissions')->fetchAll(PDO::FETCH_COLUMN);
$inRoles = array_flip(array_map('intval', $inRoles));

// code/config reference list (keys referenced outside tests)
$configKeys = rbac_permission_config_referenced_keys();
$orphan = [];
foreach ($perms as $p) {
    $id = (int) $p['id'];
    $key = $p['key'];
    if (isset($grouped[$id]) || isset($inRoles[$id])) {
        continue;
    }
    if (in_array($key, $configKeys, true)) {
        continue;
    }
    $orphan[] = $key;
}
cat_check('catalog: no fully-orphaned permissions (group/role/config/code/alias)', $orphan === []);

// 5. no orphan junction rows
$orphanRp = $db->query(
    'SELECT COUNT(*) FROM role_permissions rp LEFT JOIN permissions p ON p.id = rp.permission_id WHERE p.id IS NULL'
)->fetchColumn();
$orphanPg = $db->query(
    'SELECT COUNT(*) FROM permission_to_permission_group pg LEFT JOIN permissions p ON p.id = pg.permission_id WHERE p.id IS NULL'
)->fetchColumn();
cat_check('data integrity: no orphan role_permissions rows', (int) $orphanRp === 0);
cat_check('data integrity: no orphan permission-group links', (int) $orphanPg === 0);

// 6. role propagation for a representative permission still works
$uid = (int) $db->query(
    'SELECT u.value FROM user u
     INNER JOIN role_scopes rs ON rs.user_id = u.value
     INNER JOIN roles r ON r.legacy_business_role_value = u.role_id
     WHERE u.enabled = 1 AND u.role_id = 20 AND r.slug = \'RISK_OWNER\'
     LIMIT 1'
)->fetchColumn();
db_close($db);
if ($uid > 0) {
    cat_check('propagation: RISK_OWNER effective set contains vrm.assessment.view', rbac_can($uid, 'vrm.assessment.view'));
    cat_check('propagation: RISK_OWNER effective set contains riskmanagement', rbac_can($uid, 'riskmanagement'));
} else {
    echo "SKIP  propagation (no RISK_OWNER user found)\n";
}

echo "\n";
if ($failures !== []) {
    echo 'FAILURES: ' . count($failures) . "\n";
    foreach ($failures as $f) {
        echo '  - ' . $f . "\n";
    }
    exit(1);
}
echo "ALL PERMISSION CATALOG TESTS PASSED\n";
exit(0);