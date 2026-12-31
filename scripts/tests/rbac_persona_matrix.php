#!/usr/bin/env php
<?php

/**
 * RBAC persona capability matrix regression tests.
 *
 * Usage: php scripts/tests/rbac_persona_matrix.php [--json]
 */

declare(strict_types=1);

$root = realpath(__DIR__ . '/../..');
if ($root === false) {
    fwrite(STDERR, "Cannot resolve project root\n");
    exit(1);
}

chdir($root);
$_SERVER['DOCUMENT_ROOT'] = $root;

require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/rbac_unified.php';
require_once $root . '/includes/rbac_middleware.php';
require_once $root . '/scripts/rbac_template_lib.php';

$jsonOut = in_array('--json', $argv ?? [], true);

function persona_find_user($db, string $roleSlug): int
{
    $stmt = $db->prepare(
        'SELECT u.value FROM role_scopes rs
         INNER JOIN roles r ON r.id = rs.role_id
         INNER JOIN user u ON u.value = rs.user_id AND u.enabled = 1
         WHERE UPPER(r.slug) = :slug
         ORDER BY rs.id ASC LIMIT 1'
    );
    $stmt->execute([':slug' => rbac_template_normalize_slug($roleSlug)]);
    $uid = (int) $stmt->fetchColumn();
    if ($uid > 0) {
        return $uid;
    }

    $stmt = $db->prepare('SELECT value FROM user WHERE username = :u AND enabled = 1 LIMIT 1');
    $stmt->execute([':u' => strtolower($roleSlug)]);

    return (int) $stmt->fetchColumn();
}

function persona_risk_resource($db, int $ownerId, bool $foreign): array
{
    if ($foreign) {
        $stmt = $db->prepare(
            'SELECT id, owner, team_id, center_id, submitted_by FROM risks
             WHERE owner != :uid AND owner > 0 ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute([':uid' => $ownerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return ['type' => 'risk', 'id' => 1, 'owner' => $ownerId + 1, 'team_id' => 0, 'center_id' => 0, 'submitted_by' => 0];
        }
    } else {
        $stmt = $db->prepare(
            'SELECT id, owner, team_id, center_id, submitted_by FROM risks
             WHERE owner = :uid ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute([':uid' => $ownerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            return [
                'type' => 'risk',
                'id' => (int) $row['id'],
                'owner' => (int) $row['owner'],
                'team_id' => (int) ($row['team_id'] ?? 0),
                'center_id' => (int) ($row['center_id'] ?? 0),
                'submitted_by' => (int) ($row['submitted_by'] ?? 0),
            ];
        }

        return [
            'type' => 'risk',
            'id' => 999999,
            'owner' => $ownerId,
            'team_id' => 0,
            'center_id' => 0,
            'submitted_by' => $ownerId,
        ];
    }

    return [
        'type' => 'risk',
        'id' => (int) $row['id'],
        'owner' => (int) $row['owner'],
        'team_id' => (int) ($row['team_id'] ?? 0),
        'center_id' => (int) ($row['center_id'] ?? 0),
        'submitted_by' => (int) ($row['submitted_by'] ?? 0),
    ];
}

function persona_case(string $name, bool $ok, string $detail = ''): array
{
    return ['name' => $name, 'status' => $ok ? 'PASS' : 'FAIL', 'detail' => $detail];
}

function persona_role_has($db, string $roleSlug, string $permission): bool
{
    $stmt = $db->prepare(
        'SELECT 1 FROM roles r
         INNER JOIN role_permissions rp ON rp.role_id = r.id
         INNER JOIN permissions p ON p.id = rp.permission_id
         WHERE UPPER(r.slug) = :slug AND p.`key` = :k LIMIT 1'
    );
    $stmt->execute([
        ':slug' => rbac_template_normalize_slug($roleSlug),
        ':k' => $permission,
    ]);

    return (bool) $stmt->fetchColumn();
}

function persona_role_lacks($db, string $roleSlug, string $permission): bool
{
    return !persona_role_has($db, $roleSlug, $permission);
}

$db = db_open();
$results = [];

// GLOBAL_ADMIN
$adminUid = persona_find_user($db, 'GLOBAL_ADMIN');
if ($adminUid <= 0) {
    $adminUid = (int) $db->query('SELECT value FROM user WHERE admin = 1 AND enabled = 1 LIMIT 1')->fetchColumn();
}
$foreign = persona_risk_resource($db, $adminUid > 0 ? $adminUid : 1, true);
$results['GLOBAL_ADMIN'] = [
    'user_id' => $adminUid,
    'tests' => [
        persona_case('view all', RBACMiddleware::check($adminUid, 'risk.view', $foreign), 'GLOBAL view'),
        persona_case('edit all', RBACMiddleware::check($adminUid, 'risk.edit', $foreign), 'GLOBAL edit'),
        persona_case('approve', rbac_can($adminUid, 'approve_risk') || rbac_can($adminUid, 'risk.approve'), 'approve permission'),
    ],
];

// RISK_MANAGER
$mgrUid = persona_find_user($db, 'RISK_MANAGER');
if ($mgrUid <= 0) {
    $mgrUid = 101;
}
$results['RISK_MANAGER'] = [
    'user_id' => $mgrUid,
    'tests' => [
        persona_case('view GLOBAL', rbac_can($mgrUid, 'view_all_risks'), 'view_all_risks'),
        persona_case('edit TEAM signal', rbac_can($mgrUid, 'modify_risks'), 'modify_risks present'),
        persona_case('approve TEAM signal', rbac_can($mgrUid, 'approve_level1') || rbac_can($mgrUid, 'risk.approve'), 'approve keys'),
    ],
];

// CENTER_DIRECTOR
$cdUid = persona_find_user($db, 'CENTER_DIRECTOR');
if ($cdUid <= 0) {
    $cdUid = $mgrUid;
}
$results['CENTER_DIRECTOR'] = [
    'user_id' => $cdUid,
    'tests' => [
        persona_case('view CENTER signal', rbac_can($cdUid, 'view_all_risks'), 'view_all_risks + scope'),
        persona_case('edit CENTER signal', rbac_can($cdUid, 'modify_risks'), 'modify_risks present'),
    ],
];

// AUDITOR
$audUid = persona_find_user($db, 'AUDITOR');
if ($audUid <= 0) {
    $audUid = (int) $db->query("SELECT value FROM user WHERE username = 'auditor' LIMIT 1")->fetchColumn();
}
$results['AUDITOR'] = [
    'user_id' => $audUid,
    'tests' => [
        persona_case('view GLOBAL', rbac_can($audUid, 'view_all_risks'), 'view_all_risks'),
        persona_case('edit DENY', !rbac_can($audUid, 'modify_risks'), 'no modify_risks'),
        persona_case('approve DENY', !rbac_can($audUid, 'approve_risk') && !rbac_can($audUid, 'approve_level1'), 'no approve'),
    ],
];

// REVIEWER (RISK_REVIEWER_L1)
$revUid = persona_find_user($db, 'RISK_REVIEWER_L1');
$reviewerTests = $revUid > 0 ? [
    persona_case('view GLOBAL', rbac_can($revUid, 'view_all_risks'), 'view_all_risks'),
    persona_case('comment ALLOW', rbac_can($revUid, 'comment_risk_management'), 'comment'),
    persona_case('edit DENY', !rbac_can($revUid, 'modify_risks'), 'no modify_risks'),
] : [
    persona_case('view GLOBAL (role template)', persona_role_has($db, 'RISK_REVIEWER_L1', 'view_all_risks')),
    persona_case('comment ALLOW (role template)', persona_role_has($db, 'RISK_REVIEWER_L1', 'comment_risk_management')),
    persona_case('edit DENY (role template)', persona_role_lacks($db, 'RISK_REVIEWER_L1', 'modify_risks')),
];
$results['REVIEWER'] = [
    'user_id' => $revUid,
    'tests' => $reviewerTests,
];

// RISK_OWNER — demo1
$ownerUid = (int) $db->query("SELECT value FROM user WHERE username = 'demo1' AND enabled = 1 LIMIT 1")->fetchColumn();
$ownRes = persona_risk_resource($db, $ownerUid, false);
$forRes = persona_risk_resource($db, $ownerUid, true);
$results['RISK_OWNER'] = [
    'user_id' => $ownerUid,
    'tests' => [
        persona_case('view own ALLOW', RBACMiddleware::check($ownerUid, 'risk.view', $ownRes)),
        persona_case('edit own ALLOW', RBACMiddleware::check($ownerUid, 'risk.edit', $ownRes)),
        persona_case('foreign DENY', !RBACMiddleware::check($ownerUid, 'risk.view', $forRes) && !RBACMiddleware::check($ownerUid, 'risk.edit', $forRes)),
    ],
];

// USER
$userUid = persona_find_user($db, 'USER');
$userTests = $userUid > 0 ? (function () use ($db, $userUid): array {
    $userOwn = persona_risk_resource($db, $userUid, false);
    $userFor = persona_risk_resource($db, $userUid, true);

    return [
        persona_case('view own ALLOW', RBACMiddleware::check($userUid, 'risk.view', $userOwn)),
        persona_case('view all DENY', !rbac_can($userUid, 'view_all_risks')),
        persona_case('edit DENY', !RBACMiddleware::check($userUid, 'risk.edit', $userFor)),
    ];
})() : [
    persona_case('view own keys (role template)', persona_role_has($db, 'USER', 'view_risk') || persona_role_has($db, 'USER', 'risk.view')),
    persona_case('view all DENY (role template)', persona_role_lacks($db, 'USER', 'view_all_risks')),
    persona_case('edit DENY (role template)', persona_role_lacks($db, 'USER', 'modify_risks')),
];
$results['USER'] = [
    'user_id' => $userUid,
    'tests' => $userTests,
];

db_close($db);

$failed = 0;
foreach ($results as $persona => $block) {
    foreach ($block['tests'] as $t) {
        if ($t['status'] === 'FAIL') {
            $failed++;
        }
    }
}

$report = [
    'generated_at' => date('c'),
    'personas' => $results,
    'summary' => [
        'status' => $failed === 0 ? 'PASS' : 'FAIL',
        'failed' => $failed,
    ],
];

if ($jsonOut) {
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
} else {
    echo "RBAC Persona Matrix\n";
    echo str_repeat('=', 60) . "\n";
    foreach ($results as $persona => $block) {
        echo "\n{$persona} (uid {$block['user_id']})\n";
        foreach ($block['tests'] as $t) {
            $icon = $t['status'] === 'PASS' ? '✔' : '❌';
            echo "  {$icon} {$t['name']}: {$t['status']}";
            if ($t['detail'] !== '') {
                echo " — {$t['detail']}";
            }
            echo "\n";
        }
    }
    echo "\nResult: {$report['summary']['status']}\n";
}

exit($failed > 0 ? 1 : 0);
