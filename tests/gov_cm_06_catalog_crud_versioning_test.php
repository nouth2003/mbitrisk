<?php
declare(strict_types=1);

// Safety guard: MUST run ONLY on isolated mbrisk_test123
$targetDb = getenv('DB_DATABASE') ?: '';
if ($targetDb !== 'mbrisk_test123') {
    fwrite(STDERR, "TEST SAFETY FAILURE: gov_cm_06_catalog_crud_versioning_test.php MUST run with DB_DATABASE=mbrisk_test123 (got '{$targetDb}').\n");
    exit(2);
}

if (!defined('IN_SIMPLERISK')) {
    define('IN_SIMPLERISK', true);
}

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/cm/CmAuditService.php';
require_once __DIR__ . '/../includes/cm/CmCatalogService.php';

use Cm\CmAuthorizationException;
use Cm\CmCatalogService;
use Cm\CmConflictException;

$passed = 0;
$failed = 0;

function g6_assert(string $label, bool $cond, string $detail = ''): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "PASS: {$label}\n";
    } else {
        $failed++;
        echo "FAIL: {$label}" . ($detail !== '' ? " ({$detail})" : '') . "\n";
    }
}

$db = db_open();
$dbName = (string) $db->query('SELECT DATABASE()')->fetchColumn();
g6_assert('SAFETY: Connected exclusively to mbrisk_test123', $dbName === 'mbrisk_test123', $dbName);

$code = 'GOVCM06-' . time();
$ctrlId = 0;

$cleanup = static function (PDO $db) use (&$ctrlId): void {
    if ($ctrlId > 0) {
        $db->exec("DELETE FROM ce_control_library WHERE id = {$ctrlId}");
    }
};

try {
    // 1. Create control in draft (v1, rv=1)
    $ctrlId = CmCatalogService::createControl($db, [
        'control_id' => $code,
        'title' => 'GOV-CM-06 Test Control v1',
        'description' => 'Initial description',
        'control_objective' => 'Ensure Maker-Checker and Versioning',
        'framework' => 'ISO/IEC 27001:2022',
        'domain' => 'Governance',
    ], 101);
    $row1 = $db->query("SELECT version, row_version, approval_status, created_by FROM ce_control_library WHERE id = {$ctrlId}")->fetch(PDO::FETCH_ASSOC);
    g6_assert('C1: createControl creates v1 draft with rv=1 and created_by=101',
        $ctrlId > 0 && (int) $row1['version'] === 1 && (int) $row1['row_version'] === 1 && $row1['approval_status'] === 'draft' && (int) $row1['created_by'] === 101
    );

    // 2. Maker-Checker SoD: creator (101) BLOCKED from self-approving
    $sodBlocked = false;
    try {
        CmCatalogService::approveControl($db, $ctrlId, 101, 1);
    } catch (CmAuthorizationException $e) {
        $sodBlocked = true;
    }
    g6_assert('C2: Maker-Checker SoD blocks creator (101) from self-approving control', $sodBlocked);

    // 3. Optimistic lock conflict (stale rv=999 -> CmConflictException 409)
    $lockBlocked = false;
    try {
        CmCatalogService::approveControl($db, $ctrlId, 102, 999);
    } catch (CmConflictException $e) {
        $lockBlocked = true;
    }
    g6_assert('C3: Optimistic lock rejects stale row_version with CmConflictException (409)', $lockBlocked);

    // 4. Checker (102) approves -> approved, rv=2
    CmCatalogService::approveControl($db, $ctrlId, 102, 1);
    $row2 = $db->query("SELECT version, row_version, approval_status, approved_by FROM ce_control_library WHERE id = {$ctrlId}")->fetch(PDO::FETCH_ASSOC);
    g6_assert('C4: Checker (102) approves control (approval_status=approved, rv=2)',
        $row2['approval_status'] === 'approved' && (int) $row2['approved_by'] === 102 && (int) $row2['row_version'] === 2
    );

    // 5. Create new version (v1 -> v2) resets to draft, rv=3
    $newVer = CmCatalogService::createNewControlVersion($db, $ctrlId, [
        'title' => 'GOV-CM-06 Test Control v2',
        'description' => 'Updated v2 description',
        'effective_from' => '2026-12-20',
    ], 101, 2);
    $row3 = $db->query("SELECT version, row_version, approval_status, approved_by FROM ce_control_library WHERE id = {$ctrlId}")->fetch(PDO::FETCH_ASSOC);
    g6_assert('C5: createNewControlVersion increments v1->v2 into draft (rv=3)',
        $newVer === 2 && (int) $row3['version'] === 2 && $row3['approval_status'] === 'draft' && $row3['approved_by'] === null && (int) $row3['row_version'] === 3
    );

    // 6. Update draft (rv=3 -> rv=4)
    CmCatalogService::updateControlDraft($db, $ctrlId, ['title' => 'GOV-CM-06 Test Control v2.1'], 101, 3);
    $row4 = $db->query("SELECT title, row_version, approval_status FROM ce_control_library WHERE id = {$ctrlId}")->fetch(PDO::FETCH_ASSOC);
    g6_assert('C6: updateControlDraft updates title and increments rv=4',
        $row4['title'] === 'GOV-CM-06 Test Control v2.1' && (int) $row4['row_version'] === 4 && $row4['approval_status'] === 'draft'
    );

    // 7. Deprecate control (rv=4 -> rv=5, status=inactive, approval_status=deprecated)
    CmCatalogService::deprecateControl($db, $ctrlId, 102, 4);
    $row5 = $db->query("SELECT status, approval_status, row_version FROM ce_control_library WHERE id = {$ctrlId}")->fetch(PDO::FETCH_ASSOC);
    g6_assert('C7: deprecateControl sets deprecated/inactive without deleting row',
        $row5['approval_status'] === 'deprecated' && $row5['status'] === 'inactive' && (int) $row5['row_version'] === 5
    );

    // 8. Verify immutable cm_audit_log captured all 5 actions
    $actions = $db->query("SELECT action FROM cm_audit_log WHERE object_type = 'CONTROL_CATALOG' AND object_id = {$ctrlId} ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
    g6_assert('C8: Immutable cm_audit_log recorded CREATE, APPROVE, NEW_VERSION, UPDATE_DRAFT, DEPRECATE',
        $actions === ['CREATE', 'APPROVE', 'NEW_VERSION', 'UPDATE_DRAFT', 'DEPRECATE'],
        json_encode($actions)
    );

    // 9. Verify governance/ce_control_library.php enforces cm.catalog.view/manage & CmAuditService
    $libSrc = (string) file_get_contents(__DIR__ . '/../governance/ce_control_library.php');
    g6_assert('C9: governance/ce_control_library.php unified onto cm.catalog.view/manage & CmAuditService',
        strpos($libSrc, "rbac_can(\$ce_lib_uid, 'cm.catalog.view')") !== false
        && strpos($libSrc, "rbac_can(\$ce_lib_uid, 'cm.catalog.manage')") !== false
        && strpos($libSrc, 'CmAuditService::record') !== false
    );

} finally {
    $cleanup($db);
    db_close($db);
}

echo "\nSUMMARY: {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
