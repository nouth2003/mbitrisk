<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * VRM Assignment Authorization tests.
 *
 * Verifies the "assignment role based" authorization model end to end:
 *  - a user authorized ONLY by an active workflow assignment (TEAM_LEADER /
 *    REVIEWER) gets exactly the capabilities of that assignment;
 *  - COMPLETED / RETURNED assignments grant nothing on their own;
 *  - assignment is NOT a bypass: it never grants assign-reviewer, final
 *    approval, reopen or admin-level capabilities;
 *  - owner / admin / RBAC capabilities are preserved;
 *  - list visibility SQL includes the active-assignment term;
 *  - API endpoints (start/assign/submit/return/reopen) enforce the model
 *    with real HTTP response codes.
 *
 * Run:  docker exec mbrisk-web php /var/www/simplerisk/tests/vrm_assignment_authorization_test.php
 */

if (!defined('IN_SIMPLERISK')) {
    define('IN_SIMPLERISK', true);
}

$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/vrm/includes/vrm_rbac.php';
require_once $root . '/vrm/includes/vrm_api_security.php';
require_once $root . '/vrm/includes/vrm_assignment_workflow.php';
require_once $root . '/vrm/includes/vrm_assessment_lifecycle.php';
require_once $root . '/vrm/includes/vrm_audit.php';
require_once $root . '/vrm/lib/VrmWorkflowService.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

$GLOBALS['__vrm_t_fail'] = 0;
$GLOBALS['__vrm_t_pass'] = 0;

function vrm_t_ok(bool $cond, string $label): void
{
    if ($cond) {
        $GLOBALS['__vrm_t_pass']++;
        fwrite(STDOUT, "PASS  {$label}\n");
    } else {
        $GLOBALS['__vrm_t_fail']++;
        fwrite(STDOUT, "FAIL  {$label}\n");
    }
}

/** @var mysqli */
$db = new mysqli(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int) DB_PORT);
if ($db->connect_errno) {
    fwrite(STDOUT, "FATAL  cannot connect to DB: {$db->connect_error}\n");
    exit(1);
}

// ---------------------------------------------------------------------------
// Fixtures
// ---------------------------------------------------------------------------

// Phantom users — no role_scopes, no user_to_team, no vrm permissions, so the
// ONLY authorization they can ever hold is a workflow assignment row.
const F_OWNER = 990001;
const F_REV = 990002;
const F_TL = 990003;
const F_OTHER = 990004;
const F_REV2 = 990005;
const F_TL2 = 990006;
const ADMIN = 9;
const REAL_REVIEWER = 101;   // bacpn5 — active enabled user, no vrm permission via role_permissions
const REAL_TL = 112;         // tranglt18 — active enabled user

function vrm_t_ensure_users(mysqli $db): void
{
    foreach ([F_OWNER, F_REV, F_TL, F_OTHER, F_REV2, F_TL2] as $uid) {
        $stmt = $db->prepare('SELECT 1 FROM `user` WHERE `value` = ? LIMIT 1');
        $stmt->bind_param('i', $uid);
        $stmt->execute();
        $exists = $stmt->get_result()->fetch_row() !== null;
        $stmt->close();
        if (!$exists) {
            $db->query(
                "INSERT INTO `user` (value, username, name, role_id, salt, password, lang, enabled, email) "
                . "VALUES ({$uid}, 'u{$uid}', 'u{$uid}', 48, 'x', 'x', 'en', 1, 'u{$uid}@test.local')"
            );
        }
    }
}

function vrm_t_make_assessment(mysqli $db, string $status, int $owner = F_OWNER): int
{
    $db->query(
        "INSERT INTO vendor_risk_assessments "
        . "(vendor_id, assessment_name, assessment_year, status, current_version_no, requested_by, "
        . " additional_stakeholder_user_id, risk_template_table_id, created_at, updated_at) "
        . "VALUES (NULL, 'vrm-assignment-authz-test', 2026, '{$status}', 1, {$owner}, {$owner}, NULL, NOW(), NOW())"
    );
    return (int) $db->insert_id;
}

function vrm_t_assign(mysqli $db, int $aid, string $role, int $user, string $status = 'ASSIGNED', int $by = 0): int
{
    $by = $by > 0 ? $by : $user;
    $db->query(
        "INSERT INTO vrm_assessment_assignments "
        . "(assessment_id, assigned_role, assigned_user_id, assigned_by, status, assigned_at, created_at) "
        . "VALUES ({$aid}, '{$role}', {$user}, {$by}, '{$status}', NOW(), NOW())"
    );
    return (int) $db->insert_id;
}

function vrm_t_set_assignment_status(mysqli $db, int $assignment_id, string $status): void
{
    $db->query("UPDATE vrm_assessment_assignments SET status = '{$status}' WHERE id = {$assignment_id}");
}

function vrm_t_add_team_scope(mysqli $db, int $aid, int $team_id): void
{
    $db->query(
        "INSERT INTO vendor_risk_templates "
        . "(title, category, is_active, implementation_team_id, created_at, updated_at) "
        . "VALUES ('vrm-assignment-authz-template', 'authz', 1, {$team_id}, NOW(), NOW())"
    );
    $tid = (int) $db->insert_id;
    $db->query(
        "INSERT INTO vendor_risk_items "
        . "(assessment_id, template_risk_id, title, status, inherent_impact, inherent_likelihood) "
        . "VALUES ({$aid}, {$tid}, 'authz test item', 'Open', 'Low', 'Low')"
    );
}

function vrm_t_ctx(mysqli $db, int $aid): ?array
{
    return vrm_assessment_load_context($db, $aid);
}

function vrm_t_cleanup(mysqli $db, int $aid): void
{
    foreach ([
        'vrm_approval_steps',
        'vrm_assessment_assignment_history',
        'vrm_assessment_assignments',
        'vrm_assessment_sla',
        'vrm_assessment_versions',
        'vrm_risk_item_changes',
        'vrm_signed_documents',
        'vrm_workflow_logs',
    ] as $t) {
        $db->query("DELETE FROM {$t} WHERE assessment_id = {$aid}");
    }
    $db->query("DELETE FROM vendor_risk_items WHERE assessment_id = {$aid}");
    $db->query("DELETE FROM vendor_risk_assessments WHERE id = {$aid}");
    $db->query("DELETE FROM vendor_risk_templates WHERE title = 'vrm-assignment-authz-template'");
}

function vrm_t_cleanup_users(mysqli $db): void
{
    $in = implode(',', [F_OWNER, F_REV, F_TL, F_OTHER, F_REV2, F_TL2]);
    $db->query("DELETE FROM `user` WHERE `value` IN ({$in})");
    $db->query("DELETE FROM role_scopes WHERE user_id IN ({$in})");
    $db->query("DELETE FROM user_to_team WHERE user_id IN ({$in})");
}

vrm_t_ensure_users($db);

// ---------------------------------------------------------------------------
// Matrix helper
// ---------------------------------------------------------------------------
/**
 * @param array<string, bool> $expected keys: view, edit, review, assign_reviewer, review_approval, approve_l1, approve_l2, submit, send_tl, reopen
 */
function vrm_t_matrix(mysqli $db, string $label, int $uid, int $aid, array $expected): void
{
    $ctx = vrm_t_ctx($db, $aid);
    if ($ctx === null) {
        vrm_t_ok(false, "{$label}: context null for aid={$aid}");
        return;
    }
    $checks = [
        'view' => rbac_can_view_vrm_assessment($uid, $ctx),
        'edit' => rbac_can_edit_vrm_assessment($uid, $ctx),
        'review' => rbac_can_review_vrm_assessment($uid, $ctx),
        'assign_reviewer' => rbac_can_assign_vrm_reviewer($uid, $ctx),
        'review_approval' => rbac_can_vrm_review_approval($uid, $ctx),
        'approve_l1' => rbac_can_approve_vrm($uid, $ctx, 1),
        'approve_l2' => rbac_can_approve_vrm($uid, $ctx, 2),
        'submit' => rbac_can_submit_vrm_assessment($uid, $ctx),
        'send_tl' => rbac_can_send_to_vrm_team_leader($uid, $ctx),
        'reopen' => rbac_can_reopen_vrm_assessment($uid, $ctx),
    ];
    foreach ($expected as $k => $want) {
        if (array_key_exists($k, $checks)) {
            vrm_t_ok(($checks[$k] === $want), "{$label}: {$k}=" . ($checks[$k] ? 'true' : 'false') . " expected=" . ($want ? 'true' : 'false'));
        }
    }
}

// ===========================================================================
// Scenario A — REVIEW_IN_PROGRESS, active TL + active REVIEWER
// ===========================================================================
fwrite(STDOUT, "\n=== Scenario A: REVIEW_IN_PROGRESS (owner + active TL + active REVIEWER) ===\n");
$aidA = vrm_t_make_assessment($db, 'REVIEW_IN_PROGRESS');
vrm_t_assign($db, $aidA, 'TEAM_LEADER', F_TL);
vrm_t_assign($db, $aidA, 'REVIEWER', F_REV);

vrm_t_matrix($db, 'A:reviewer(assignment)', F_REV, $aidA, [
    'view' => true,            // active REVIEWER assignment
    'edit' => true,            // active REVIEWER assignment during REVIEW_IN_PROGRESS
    'review' => true,          // active REVIEWER assignment
    'assign_reviewer' => false, // reviewer never assigns
    'review_approval' => false,
    'approve_l1' => false,
    'approve_l2' => false,
    'submit' => false,         // status is not Draft
    'send_tl' => false,
    'reopen' => false,         // not FINAL_APPROVED
]);

vrm_t_matrix($db, 'A:tl(assignment)', F_TL, $aidA, [
    'view' => true,            // active TEAM_LEADER assignment
    'edit' => false,           // TL assignment grants workflow actions, not risk-item edit
    'review' => false,
    'assign_reviewer' => true, // active TEAM_LEADER assignment
    'review_approval' => true,
    'approve_l1' => false,
    'approve_l2' => false,
    'submit' => false,
    'send_tl' => false,
    'reopen' => false,
]);

vrm_t_matrix($db, 'A:owner(not assigned)', F_OWNER, $aidA, [
    'view' => true,            // owner policy preserved
    'edit' => false,           // review phase edit belongs to the active reviewer
    'review' => false,
    'assign_reviewer' => false, // ownership never grants assign-reviewer
    'review_approval' => false,
    'approve_l1' => false,
    'approve_l2' => false,
    'submit' => false,
    'send_tl' => true,         // owner may send to Team Leader
    'reopen' => false,
]);

vrm_t_matrix($db, 'A:outsider(no assignment)', F_OTHER, $aidA, [
    'view' => false,
    'edit' => false,
    'review' => false,
    'assign_reviewer' => false,
    'review_approval' => false,
    'approve_l1' => false,
    'approve_l2' => false,
    'submit' => false,
    'send_tl' => false,
    'reopen' => false,
]);

vrm_t_matrix($db, 'A:admin(no TL assignment)', ADMIN, $aidA, [
    'view' => true,            // admin RBAC preserved
    'edit' => true,            // admin edit preserved
    'review' => true,          // global assignment admin
    'assign_reviewer' => false, // NO admin bypass for assignment workflow
    'review_approval' => false, // NO admin bypass
    'approve_l1' => true,      // admin global approval RBAC preserved (not assignment-granted)
    'approve_l2' => true,
    'submit' => true,          // admin submit RBAC preserved
    'send_tl' => true,         // admin may send to TL
    'reopen' => false,
]);
$ctxA = vrm_t_ctx($db, $aidA);
// Admin approval comes from global RBAC, NOT from assignment (assignment never approves).
vrm_t_ok(rbac_can_approve_vrm(ADMIN, $ctxA, 1), 'A:admin approve=true via global RBAC (preserved)');
vrm_t_ok(!rbac_can_approve_vrm(F_REV, $ctxA, 1), 'A:reviewer approve=false (assignment never approves)');

// ===========================================================================
// Scenario B — Draft, owner only, no assignments
// ===========================================================================
fwrite(STDOUT, "\n=== Scenario B: Draft (owner, no assignments) ===\n");
$aidB = vrm_t_make_assessment($db, 'Draft');

vrm_t_matrix($db, 'B:owner', F_OWNER, $aidB, [
    'view' => true,
    'edit' => true,            // Draft creator edit
    'review' => false,
    'assign_reviewer' => false, // no TL assignment in Draft
    'review_approval' => false,
    'approve_l1' => false,
    'approve_l2' => false,
    'submit' => true,          // Draft creator may submit
    'send_tl' => true,         // creator may send to TL
    'reopen' => false,
]);

vrm_t_matrix($db, 'B:outsider(no assignment)', F_OTHER, $aidB, [
    'view' => false,
    'edit' => false,
    'review' => false,
    'assign_reviewer' => false,
    'review_approval' => false,
    'submit' => false,
    'send_tl' => false,
]);

// ===========================================================================
// Scenario C — Completed reviewer grants nothing on its own
// ===========================================================================
fwrite(STDOUT, "\n=== Scenario C: reviewer row COMPLETED ===\n");
$aidC = vrm_t_make_assessment($db, 'REVIEW_IN_PROGRESS');
$cRevId = vrm_t_assign($db, $aidC, 'REVIEWER', F_REV);
vrm_t_assign($db, $aidC, 'TEAM_LEADER', F_TL);
vrm_t_set_assignment_status($db, $cRevId, 'COMPLETED');

vrm_t_matrix($db, 'C:reviewer(completed)', F_REV, $aidC, [
    'view' => false,           // no team scope / permission; COMPLETED grants nothing
    'edit' => false,
    'review' => false,
    'assign_reviewer' => false,
    'review_approval' => false,
]);
// Owner still intact (requirement: never remove owner rights).
vrm_t_matrix($db, 'C:owner', F_OWNER, $aidC, ['view' => true]);

// ===========================================================================
// Scenario D — RETURNED reviewer grants nothing on its own
// ===========================================================================
fwrite(STDOUT, "\n=== Scenario D: reviewer row RETURNED ===\n");
$aidD = vrm_t_make_assessment($db, 'REVIEW_IN_PROGRESS');
$dRevId = vrm_t_assign($db, $aidD, 'REVIEWER', F_REV);
vrm_t_assign($db, $aidD, 'TEAM_LEADER', F_TL);
vrm_t_set_assignment_status($db, $dRevId, 'RETURNED');

vrm_t_matrix($db, 'D:reviewer(returned)', F_REV, $aidD, [
    'view' => false,
    'edit' => false,
    'review' => false,
]);

// ===========================================================================
// Scenario E — Reassignment: old reviewer loses access, new reviewer gains it
// ===========================================================================
fwrite(STDOUT, "\n=== Scenario E: reviewer reassignment ===\n");
$aidE = vrm_t_make_assessment($db, 'REVIEW_IN_PROGRESS');
$eRev1 = vrm_t_assign($db, $aidE, 'REVIEWER', F_REV);
vrm_t_set_assignment_status($db, $eRev1, 'COMPLETED');   // old reviewer closed
vrm_t_assign($db, $aidE, 'REVIEWER', F_REV2, 'ASSIGNED'); // new reviewer

vrm_t_matrix($db, 'E:old reviewer', F_REV, $aidE, [
    'view' => false, 'edit' => false, 'review' => false,
]);
vrm_t_matrix($db, 'E:new reviewer', F_REV2, $aidE, [
    'view' => true, 'edit' => true, 'review' => true,
]);

// ===========================================================================
// Scenario F — TL reassignment
// ===========================================================================
fwrite(STDOUT, "\n=== Scenario F: TL reassignment ===\n");
$aidF = vrm_t_make_assessment($db, 'REVIEW_IN_PROGRESS');
$fTl1 = vrm_t_assign($db, $aidF, 'TEAM_LEADER', F_TL);
vrm_t_set_assignment_status($db, $fTl1, 'COMPLETED');
vrm_t_assign($db, $aidF, 'TEAM_LEADER', F_TL2, 'ASSIGNED');
vrm_t_assign($db, $aidF, 'REVIEWER', F_REV);

vrm_t_matrix($db, 'F:old TL', F_TL, $aidF, [
    'assign_reviewer' => false, 'review_approval' => false,
]);
vrm_t_matrix($db, 'F:new TL', F_TL2, $aidF, [
    'assign_reviewer' => true, 'review_approval' => true,
]);

// ===========================================================================
// Scenario G — Approval is a separate chain: assignment never approves
// ===========================================================================
fwrite(STDOUT, "\n=== Scenario G: approval chain not granted by assignment ===\n");
$aidG = vrm_t_make_assessment($db, 'REVIEW_IN_PROGRESS');
vrm_t_assign($db, $aidG, 'TEAM_LEADER', F_TL);
vrm_t_assign($db, $aidG, 'REVIEWER', F_REV);
foreach ([F_REV, F_TL, F_OWNER] as $uid) {
    vrm_t_matrix($db, 'G:no-approval', $uid, $aidG, ['approve_l1' => false, 'approve_l2' => false]);
}
vrm_t_ok(!rbac_can_approve_vrm(F_TL, vrm_t_ctx($db, $aidG), 1), 'G:TL assignment never grants approval');

// ===========================================================================
// Scenario H — list visibility SQL (end-to-end count)
// ===========================================================================
fwrite(STDOUT, "\n=== Scenario H: vrm_sql_assessment_visibility ===\n");
$aidH = vrm_t_make_assessment($db, 'REVIEW_IN_PROGRESS');
$hRevId = vrm_t_assign($db, $aidH, 'REVIEWER', F_REV);

$vis = vrm_sql_assessment_visibility($db, F_REV);
vrm_t_ok($vis !== null, 'H:visibility SQL is not null for assignment-only reviewer');
if ($vis !== null) {
    vrm_t_ok(strpos($vis, 'vrm_assessment_assignments') !== false, 'H:visibility SQL contains assignment EXISTS term');
    $n = (int) $db->query("SELECT COUNT(*) c FROM vendor_risk_assessments a WHERE {$vis} AND a.id = {$aidH}")->fetch_assoc()['c'];
    vrm_t_ok($n === 1, "H:assignment-only reviewer sees the assessment in list SQL (count={$n})");
}
$visOther = vrm_sql_assessment_visibility($db, F_OTHER);
if ($visOther !== null) {
    $n = (int) $db->query("SELECT COUNT(*) c FROM vendor_risk_assessments a WHERE {$visOther} AND a.id = {$aidH}")->fetch_assoc()['c'];
    vrm_t_ok($n === 0, "H:outsider does not see the assessment (count={$n})");
}
vrm_t_ok(vrm_sql_assessment_visibility($db, ADMIN) === null, 'H:admin visibility is unrestricted (null)');

// After COMPLETED the assignment no longer grants list visibility.
vrm_t_set_assignment_status($db, $hRevId, 'COMPLETED');
$visDone = vrm_sql_assessment_visibility($db, F_REV);
if ($visDone !== null) {
    $n = (int) $db->query("SELECT COUNT(*) c FROM vendor_risk_assessments a WHERE {$visDone} AND a.id = {$aidH}")->fetch_assoc()['c'];
    vrm_t_ok($n === 0, "H:completed assignment no longer grants list visibility (count={$n})");
}

// ===========================================================================
// Scenario I — service-layer transition gates (function level, 403 codes)
// ===========================================================================
fwrite(STDOUT, "\n=== Scenario I: service transition gates ===\n");
$aidI1 = vrm_t_make_assessment($db, 'ASSIGNED_TO_TEAM_LEADER');
vrm_t_assign($db, $aidI1, 'TEAM_LEADER', F_TL);
vrm_t_assign($db, $aidI1, 'REVIEWER', F_REV);

$r = vrm_start_review($db, $aidI1, F_TL, null);           // TL tries to start review
vrm_t_ok(($r['success'] ?? true) === false && ($r['code'] ?? 0) === 403, 'I:TL cannot start a review (403)');

$r = vrm_start_review($db, $aidI1, F_OTHER, null);        // outsider
vrm_t_ok(($r['success'] ?? true) === false && ($r['code'] ?? 0) === 403, 'I:outsider cannot start a review (403)');

$r = vrm_assign_reviewer($db, $aidI1, F_REV2, F_REV, null); // reviewer (not a TL) tries to assign someone
vrm_t_ok(($r['success'] ?? true) === false && ($r['code'] ?? 0) === 403, 'I:reviewer cannot assign reviewer (403)');

$r = vrm_start_review($db, $aidI1, F_REV, null);          // assigned reviewer — allowed
vrm_t_ok(($r['success'] ?? false) === true, 'I:assigned reviewer can start the review');
vrm_t_ok($r['assignment']['status'] === 'IN_PROGRESS', 'I:reviewer row moved to IN_PROGRESS');

$r = vrm_complete_review($db, $aidI1, F_TL, null);        // TL tries to complete review
vrm_t_ok(($r['success'] ?? true) === false && ($r['code'] ?? 0) === 403, 'I:TL cannot complete review (403)');

$r = vrm_complete_review($db, $aidI1, F_REV, 'done');     // assigned reviewer completes
vrm_t_ok(($r['success'] ?? false) === true, 'I:assigned reviewer can complete the review');

// Assign-reviewer with a non-TL actor and an in-scope assignee.
$aidI2 = vrm_t_make_assessment($db, 'ASSIGNED_TO_TEAM_LEADER');
vrm_t_assign($db, $aidI2, 'TEAM_LEADER', F_TL);
vrm_t_add_team_scope($db, $aidI2, 40);
$r = vrm_assign_reviewer($db, $aidI2, REAL_REVIEWER, F_OTHER, null); // non-TL actor
vrm_t_ok(($r['success'] ?? true) === false && ($r['code'] ?? 0) === 403, 'I:non-TL cannot assign reviewer (403)');

$r = vrm_assign_reviewer($db, $aidI2, REAL_REVIEWER, F_TL, 'authz test'); // active TL assigns in-scope reviewer
vrm_t_ok(($r['success'] ?? false) === true, 'I:active TL can assign an in-scope reviewer');

// ===========================================================================
// Scenario K — reopen is restricted to the TL of record (function level)
// ===========================================================================
fwrite(STDOUT, "\n=== Scenario K: reopen (TL of record only) ===\n");
$aidK = vrm_t_make_assessment($db, 'FINAL_APPROVED');
vrm_t_assign($db, $aidK, 'TEAM_LEADER', F_TL, 'COMPLETED'); // latest TL = "of record"
vrm_t_assign($db, $aidK, 'REVIEWER', F_REV, 'COMPLETED');
vrm_t_matrix($db, 'K:tl-of-record', F_TL, $aidK, ['reopen' => true]);
vrm_t_matrix($db, 'K:owner', F_OWNER, $aidK, ['reopen' => false]);
vrm_t_matrix($db, 'K:reviewer(completed)', F_REV, $aidK, ['reopen' => false]);
vrm_t_matrix($db, 'K:outsider', F_OTHER, $aidK, ['reopen' => false]);
vrm_t_matrix($db, 'K:admin', ADMIN, $aidK, ['reopen' => false]);

// ===========================================================================
// Scenario J — API endpoints (real HTTP codes via subprocess)
// ===========================================================================
fwrite(STDOUT, "\n=== Scenario J: API endpoint HTTP codes ===\n");

$workerPath = '/tmp/vrm_api_worker.php';
file_put_contents($workerPath, <<<'PHP'
<?php
if (!defined('IN_SIMPLERISK')) {
    define('IN_SIMPLERISK', true);
}
$endpoint = $argv[1];
$uid = (int) $argv[2];
$aid = (int) $argv[3];
$assignee = 0;
$tok = '';
for ($i = 4; $i < $argc; $i++) {
    if (strpos($argv[$i], '--assignee=') === 0) {
        $assignee = (int) substr($argv[$i], 11);
    } elseif (strpos($argv[$i], '--tok=') === 0) {
        $tok = (string) substr($argv[$i], 6);
    }
}
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
$_SESSION['uid'] = $uid;
$tok = $tok !== '' ? $tok : bin2hex(random_bytes(4));
$_SESSION['csrf_token'] = 't' . $tok;
$_SESSION['vrm_csrf_token'] = 't' . $tok;
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
$_POST = [
    'csrf_token' => 't' . $tok,
    'assessment_id' => $aid,
    'notes' => 'vrm assignment authorization test',
];
if ($assignee > 0) {
    $_POST['user_id'] = $assignee;
}
$codeFile = "/tmp/vrm_api_code_{$tok}";
$bodyFile = "/tmp/vrm_api_body_{$tok}";
register_shutdown_function(function () use ($codeFile, $bodyFile) {
    $body = '';
    while (ob_get_level() > 0) {
        $body .= (string) ob_get_clean();
    }
    file_put_contents($codeFile, (string) http_response_code());
    file_put_contents($bodyFile, $body);
});
ob_start();
require "/var/www/simplerisk/api/vrm/{$endpoint}.php";
PHP);

function vrm_t_api(mysqli $db, string $label, string $endpoint, int $uid, int $aid, int $expect, int $assignee = 0): void
{
    $tok = bin2hex(random_bytes(4));
    $codeFile = "/tmp/vrm_api_code_{$tok}";
    $bodyFile = "/tmp/vrm_api_body_{$tok}";
    @unlink($codeFile);
    @unlink($bodyFile);
    $cmd = 'php /tmp/vrm_api_worker.php ' . escapeshellarg($endpoint) . ' ' . $uid . ' ' . $aid
        . ' --tok=' . $tok
        . ($assignee > 0 ? ' --assignee=' . $assignee : '');
    exec($cmd . ' >/dev/null 2>&1', $out, $ret);
    $code = is_file($codeFile) ? (int) file_get_contents($codeFile) : 0;
    $body = is_file($bodyFile) ? (string) file_get_contents($bodyFile) : '';
    @unlink($codeFile);
    @unlink($bodyFile);
    vrm_t_ok($code === $expect, "{$label}: HTTP {$code} expected {$expect} body=" . substr(trim($body), 0, 60));
}

// --- start_review ---
$j1 = vrm_t_make_assessment($db, 'ASSIGNED_TO_TEAM_LEADER');
vrm_t_assign($db, $j1, 'TEAM_LEADER', F_TL);
vrm_t_assign($db, $j1, 'REVIEWER', F_REV);
vrm_t_api($db, 'J:start_review reviewer→200', 'start_review', F_REV, $j1, 200);
vrm_t_api($db, 'J:start_review TL→403', 'start_review', F_TL, $j1, 403);
vrm_t_api($db, 'J:start_review owner→403', 'start_review', F_OWNER, $j1, 403);
vrm_t_api($db, 'J:start_review outsider→403', 'start_review', F_OTHER, $j1, 403);
vrm_t_api($db, 'J:start_review admin→403 (no bypass)', 'start_review', ADMIN, $j1, 403);

// --- assign_reviewer (TL assigns in-scope reviewer 101; service requires IN_REVIEW/REVIEW_IN_PROGRESS) ---
$j2 = vrm_t_make_assessment($db, 'REVIEW_IN_PROGRESS');
vrm_t_add_team_scope($db, $j2, 40);
vrm_t_assign($db, $j2, 'TEAM_LEADER', REAL_TL);
vrm_t_api($db, 'J:assign_reviewer TL→200', 'assign_reviewer', REAL_TL, $j2, 200, REAL_REVIEWER);
vrm_t_api($db, 'J:assign_reviewer reviewer→403', 'assign_reviewer', F_REV, $j2, 403, REAL_REVIEWER);
vrm_t_api($db, 'J:assign_reviewer owner→403', 'assign_reviewer', F_OWNER, $j2, 403, REAL_REVIEWER);
vrm_t_api($db, 'J:assign_reviewer outsider→403', 'assign_reviewer', F_OTHER, $j2, 403, REAL_REVIEWER);
vrm_t_api($db, 'J:assign_reviewer admin→403 (no bypass)', 'assign_reviewer', ADMIN, $j2, 403, REAL_REVIEWER);

// --- submit_review (reviewer IN_PROGRESS, TL active, assessment REVIEW_IN_PROGRESS) ---
$j3 = vrm_t_make_assessment($db, 'REVIEW_IN_PROGRESS');
vrm_t_assign($db, $j3, 'TEAM_LEADER', F_TL);
vrm_t_assign($db, $j3, 'REVIEWER', F_REV, 'IN_PROGRESS');
vrm_t_api($db, 'J:submit_review reviewer→200', 'submit_review', F_REV, $j3, 200);
// TL denial needs an untouched REVIEW_IN_PROGRESS fixture (the 200 above advances state).
$j3b = vrm_t_make_assessment($db, 'REVIEW_IN_PROGRESS');
vrm_t_assign($db, $j3b, 'TEAM_LEADER', F_TL);
vrm_t_assign($db, $j3b, 'REVIEWER', F_REV, 'IN_PROGRESS');
vrm_t_api($db, 'J:submit_review TL→403', 'submit_review', F_TL, $j3b, 403);

// --- return_review (TL from PENDING_TEAM_LEADER_APPROVAL) ---
$j4 = vrm_t_make_assessment($db, 'PENDING_TEAM_LEADER_APPROVAL');
vrm_t_assign($db, $j4, 'TEAM_LEADER', F_TL);
vrm_t_assign($db, $j4, 'REVIEWER', F_REV, 'COMPLETED');
vrm_t_api($db, 'J:return_review TL→200', 'return_review', F_TL, $j4, 200);
// Reviewer denial on a fresh PENDING fixture (the 200 above advances state).
$j4b = vrm_t_make_assessment($db, 'PENDING_TEAM_LEADER_APPROVAL');
vrm_t_assign($db, $j4b, 'TEAM_LEADER', F_TL);
vrm_t_assign($db, $j4b, 'REVIEWER', F_REV, 'COMPLETED');
vrm_t_api($db, 'J:return_review reviewer→403', 'return_review', F_REV, $j4b, 403);

// --- reopen_assessment (TL of record only; needs team-scope view to pass require_assessment) ---
$j5 = vrm_t_make_assessment($db, 'FINAL_APPROVED');
vrm_t_add_team_scope($db, $j5, 40);
vrm_t_assign($db, $j5, 'TEAM_LEADER', F_TL, 'COMPLETED'); // latest TL row is the "TL of record"
vrm_t_assign($db, $j5, 'REVIEWER', F_REV, 'COMPLETED');
$db->query(
    "INSERT INTO role_scopes (user_id, role_id, scope_type, team_id, center_id, created_at, updated_at, created_by) "
    . "VALUES (" . F_TL . ", 49, 'TEAM', 40, NULL, NOW(), NOW(), " . F_TL . ")"
);
vrm_t_api($db, 'J:reopen TL-of-record→200', 'reopen_assessment', F_TL, $j5, 200);
// Denials on a fresh FINAL_APPROVED fixture (the 200 above advances state to REVIEW_IN_PROGRESS).
$j5b = vrm_t_make_assessment($db, 'FINAL_APPROVED');
vrm_t_assign($db, $j5b, 'TEAM_LEADER', F_TL, 'COMPLETED');
vrm_t_assign($db, $j5b, 'REVIEWER', F_REV, 'COMPLETED');
vrm_t_api($db, 'J:reopen reviewer→403', 'reopen_assessment', F_REV, $j5b, 403);
vrm_t_api($db, 'J:reopen owner→403', 'reopen_assessment', F_OWNER, $j5b, 403);
vrm_t_api($db, 'J:reopen admin→403 (no bypass)', 'reopen_assessment', ADMIN, $j5b, 403);

// ===========================================================================
// Cleanup
// ===========================================================================
foreach ([$aidA, $aidB, $aidC, $aidD, $aidE, $aidF, $aidG, $aidH, $aidI1, $aidI2, $aidK, $j1, $j2, $j3, $j3b, $j4, $j4b, $j5, $j5b] as $aid) {
    vrm_t_cleanup($db, $aid);
}
vrm_t_cleanup_users($db);
@unlink($workerPath);
$db->close();

$fail = $GLOBALS['__vrm_t_fail'];
$pass = $GLOBALS['__vrm_t_pass'];
fwrite(STDOUT, "\n=== RESULT: {$pass} passed, {$fail} failed ===\n");
exit($fail === 0 ? 0 : 1);
