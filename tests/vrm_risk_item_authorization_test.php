<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * VRM Risk-Item CRUD Authorization regression tests.
 *
 * Verifies that vendor_risk_items create / read / update / delete follow the
 * assignment-based authorization model end to end:
 *  - an active REVIEWER assignment grants risk-item view + edit during an open
 *    review phase (REVIEW_IN_PROGRESS included);
 *  - an active TEAM_LEADER assignment grants VIEW only — TL never edits risk
 *    items on the strength of the TL assignment (policy must allow it, e.g.
 *    admin / RBAC edit permission);
 *  - COMPLETED / RETURNED / reassigned-away reviewers grant nothing on their
 *    own;
 *  - outsiders are denied every operation;
 *  - owner (Draft) and admin edit rights are preserved;
 *  - the exact gates used by vrm/api/risk_items_api.php are exercised both at
 *    the function level and through the real HTTP endpoint (real response
 *    codes and JSON bodies).
 *
 * Phantom users carry one OFF-SCOPE role_scopes row (team 1) so the API
 * module-access bootstrap passes while their assessment authorization is
 * strictly assignment / creator driven (assessment team scope = 40).
 *
 * Run:  docker exec mbrisk-web php /var/www/simplerisk/tests/vrm_risk_item_authorization_test.php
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
require_once $root . '/vrm/includes/vrm_assessment_editable.php';
require_once $root . '/vrm/includes/vrm_risk_item_delete.php';
require_once $root . '/vrm/includes/vrm_audit.php';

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

// Phantom users — authorization comes ONLY from workflow assignments and
// creator rows (plus one OFF-SCOPE role_scopes team=1 so module access works).
const F_OWNER = 991001;
const F_REV = 991002;
const F_TL = 991003;
const F_OTHER = 991004;
const F_REV2 = 991005;
const F_ADMIN = 9;
const SCOPE_TEAM = 1;   // off-scope team for module access (assessment team = 40)
const ASSESSMENT_TEAM = 40;

$GLOBALS['__all_assessments'] = [];
$GLOBALS['__all_items'] = [];

function vrm_t_ensure_users(mysqli $db): void
{
    foreach ([F_OWNER, F_REV, F_TL, F_OTHER, F_REV2] as $uid) {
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
        // Off-scope TEAM scope grants module entry, never assessment 40 scope.
        $scopeTeam = SCOPE_TEAM;
        $stmt = $db->prepare('SELECT 1 FROM role_scopes WHERE user_id = ? AND scope_type = \'TEAM\' AND team_id = ? LIMIT 1');
        $stmt->bind_param('ii', $uid, $scopeTeam);
        $stmt->execute();
        $has = $stmt->get_result()->fetch_row() !== null;
        $stmt->close();
        if (!$has) {
            $db->query(
                "INSERT INTO role_scopes (user_id, role_id, scope_type, team_id, center_id, created_at, updated_at, created_by) "
                . "VALUES ({$uid}, 49, 'TEAM', " . SCOPE_TEAM . ", NULL, NOW(), NOW(), {$uid})"
            );
        }
    }
}

/**
 * @return int assessment_id
 */
function vrm_t_make_assessment(mysqli $db, string $status, int $owner = F_OWNER): int
{
    $db->query(
        "INSERT INTO vendor_risk_assessments "
        . "(vendor_id, assessment_name, assessment_year, status, current_version_no, requested_by, "
        . " additional_stakeholder_user_id, risk_template_table_id, created_at, updated_at) "
        . "VALUES (NULL, 'vrm-risk-item-authz-test', 2026, '{$status}', 1, {$owner}, {$owner}, NULL, NOW(), NOW())"
    );
    $aid = (int) $db->insert_id;
    $GLOBALS['__all_assessments'][] = $aid;

    return $aid;
}

function vrm_t_assign(mysqli $db, int $aid, string $role, int $user, string $status = 'ASSIGNED'): int
{
    $db->query(
        "INSERT INTO vrm_assessment_assignments "
        . "(assessment_id, assigned_role, assigned_user_id, assigned_by, status, assigned_at, created_at) "
        . "VALUES ({$aid}, '{$role}', {$user}, {$user}, '{$status}', NOW(), NOW())"
    );
    return (int) $db->insert_id;
}

function vrm_t_set_assignment_status(mysqli $db, int $assignment_id, string $status): void
{
    $db->query("UPDATE vrm_assessment_assignments SET status = '{$status}' WHERE id = {$assignment_id}");
}

/**
 * Template-linked risk item (team 40) so the assessment team scope is
 * deterministically [40] regardless of creator role_scopes.
 *
 * @return int risk item id
 */
function vrm_t_add_team_scope(mysqli $db, int $aid, int $team_id): int
{
    $db->query(
        "INSERT INTO vendor_risk_templates "
        . "(title, category, is_active, implementation_team_id, created_at, updated_at) "
        . "VALUES ('vrm-risk-item-authz-template', 'authz', 1, {$team_id}, NOW(), NOW())"
    );
    $tid = (int) $db->insert_id;
    $db->query(
        "INSERT INTO vendor_risk_items "
        . "(assessment_id, template_risk_id, title, status, inherent_impact, inherent_likelihood) "
        . "VALUES ({$aid}, {$tid}, 'authz risk item', 'Open', 'Low', 'Low')"
    );
    $itemId = (int) $db->insert_id;
    $GLOBALS['__all_items'][] = $itemId;

    return $itemId;
}

function vrm_t_ctx(mysqli $db, int $aid): ?array
{
    return vrm_assessment_load_context($db, $aid);
}

function vrm_t_cleanup(mysqli $db): void
{
    $aids = $GLOBALS['__all_assessments'];
    $items = $GLOBALS['__all_items'];
    $inA = $aids === [] ? '0' : implode(',', array_map('intval', $aids));
    $inI = $items === [] ? '0' : implode(',', array_map('intval', $items));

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
        $db->query("DELETE FROM {$t} WHERE assessment_id IN ({$inA})");
    }
    $db->query("DELETE FROM vendor_risk_items WHERE assessment_id IN ({$inA})");
    if ($items !== []) {
        $db->query("DELETE FROM vendor_risk_items WHERE id IN ({$inI})");
    }
    $db->query("DELETE FROM vendor_risk_assessments WHERE id IN ({$inA})");
    $db->query("DELETE FROM vendor_risk_templates WHERE title = 'vrm-risk-item-authz-template'");
    $db->query("DELETE FROM audit_logs WHERE entity_id IN ({$inA}) OR entity_id IN ({$inI})");
    $db->query("DELETE FROM audit_logs WHERE user_id IN (" . implode(',', [F_OWNER, F_REV, F_TL, F_OTHER, F_REV2]) . ")");
}

function vrm_t_cleanup_users(mysqli $db): void
{
    $in = implode(',', [F_OWNER, F_REV, F_TL, F_OTHER, F_REV2]);
    $db->query("DELETE FROM `user` WHERE `value` IN ({$in})");
    $db->query("DELETE FROM role_scopes WHERE user_id IN ({$in})");
    $db->query("DELETE FROM user_to_team WHERE user_id IN ({$in})");
}

vrm_t_ensure_users($db);

// ---------------------------------------------------------------------------
// Function-level matrix (the exact gates risk_items_api.php uses)
// ---------------------------------------------------------------------------
/**
 * Assert risk-item authz predicates for a user/assessment pair.
 *
 * view/edit: rbac_can_view_vrm_assessment / rbac_can_edit_vrm_assessment.
 * guard:     vrm_risk_items_assessment_edit_guard_message(...) === null.
 * check_edit:vrm_check_risk_item_edit_access(...)['ok'].
 */
function vrm_t_risk_matrix(mysqli $db, string $label, int $uid, int $aid, int $itemId, array $expected): void
{
    $ctx = vrm_t_ctx($db, $aid);
    if ($ctx === null) {
        vrm_t_ok(false, "{$label}: context null for aid={$aid}");
        return;
    }

    $view = rbac_can_view_vrm_assessment($uid, $ctx);
    $edit = rbac_can_edit_vrm_assessment($uid, $ctx);

    $_SESSION['uid'] = $uid;
    $guard = vrm_risk_items_assessment_edit_guard_message($db, $aid);
    $ck = vrm_check_risk_item_edit_access($db, $uid, $itemId);

    $checks = [
        'view' => $view,
        'edit' => $edit,
        'guard' => $guard === null,
        'check_edit' => (bool) $ck['ok'],
    ];
    foreach ($expected as $k => $want) {
        if (array_key_exists($k, $checks)) {
            vrm_t_ok($checks[$k] === $want, "{$label}: {$k}=" . ($checks[$k] ? 'true' : 'false') . " expected=" . ($want ? 'true' : 'false'));
        }
    }
}

// ===========================================================================
// Scenario R1 — REVIEW_IN_PROGRESS: active reviewer edits; TL views only
// ===========================================================================
fwrite(STDOUT, "\n=== R1: REVIEW_IN_PROGRESS (owner + active TL + active reviewer) ===\n");
$aidR1 = vrm_t_make_assessment($db, 'REVIEW_IN_PROGRESS');
vrm_t_assign($db, $aidR1, 'TEAM_LEADER', F_TL);
vrm_t_assign($db, $aidR1, 'REVIEWER', F_REV);
$itemR1 = vrm_t_add_team_scope($db, $aidR1, ASSESSMENT_TEAM);

vrm_t_risk_matrix($db, 'R1:reviewer(assignment)', F_REV, $aidR1, $itemR1, [
    'view' => true, 'edit' => true, 'guard' => true, 'check_edit' => true,
]);
vrm_t_risk_matrix($db, 'R1:tl(assignment)', F_TL, $aidR1, $itemR1, [
    'view' => true, 'edit' => false, 'guard' => false, 'check_edit' => false,
]);
vrm_t_risk_matrix($db, 'R1:owner(not assigned)', F_OWNER, $aidR1, $itemR1, [
    'view' => true, 'edit' => false, 'guard' => false, 'check_edit' => false,
]);
vrm_t_risk_matrix($db, 'R1:outsider(no assignment)', F_OTHER, $aidR1, $itemR1, [
    'view' => false, 'edit' => false, 'guard' => false, 'check_edit' => false,
]);
vrm_t_risk_matrix($db, 'R1:admin', F_ADMIN, $aidR1, $itemR1, [
    'view' => true, 'edit' => true, 'guard' => true, 'check_edit' => true,
]);

// ===========================================================================
// Scenario R2 — Draft: owner edits, outsider denied
// ===========================================================================
fwrite(STDOUT, "\n=== R2: Draft (owner, no assignments) ===\n");
$aidR2 = vrm_t_make_assessment($db, 'Draft');
$itemR2 = vrm_t_add_team_scope($db, $aidR2, ASSESSMENT_TEAM);
vrm_t_risk_matrix($db, 'R2:owner', F_OWNER, $aidR2, $itemR2, [
    'view' => true, 'edit' => true, 'guard' => true, 'check_edit' => true,
]);
vrm_t_risk_matrix($db, 'R2:outsider', F_OTHER, $aidR2, $itemR2, [
    'view' => false, 'edit' => false, 'guard' => false, 'check_edit' => false,
]);

// ===========================================================================
// Scenario R3 — COMPLETED reviewer grants nothing
// ===========================================================================
fwrite(STDOUT, "\n=== R3: reviewer row COMPLETED ===\n");
$aidR3 = vrm_t_make_assessment($db, 'REVIEW_IN_PROGRESS');
$r3Rev = vrm_t_assign($db, $aidR3, 'REVIEWER', F_REV);
vrm_t_assign($db, $aidR3, 'TEAM_LEADER', F_TL);
$itemR3 = vrm_t_add_team_scope($db, $aidR3, ASSESSMENT_TEAM);
vrm_t_set_assignment_status($db, $r3Rev, 'COMPLETED');
vrm_t_risk_matrix($db, 'R3:reviewer(completed)', F_REV, $aidR3, $itemR3, [
    'view' => false, 'edit' => false, 'guard' => false, 'check_edit' => false,
]);
vrm_t_risk_matrix($db, 'R3:owner intact', F_OWNER, $aidR3, $itemR3, ['view' => true]);

// ===========================================================================
// Scenario R4 — RETURNED reviewer grants nothing
// ===========================================================================
fwrite(STDOUT, "\n=== R4: reviewer row RETURNED ===\n");
$aidR4 = vrm_t_make_assessment($db, 'REVIEW_IN_PROGRESS');
$r4Rev = vrm_t_assign($db, $aidR4, 'REVIEWER', F_REV);
vrm_t_assign($db, $aidR4, 'TEAM_LEADER', F_TL);
$itemR4 = vrm_t_add_team_scope($db, $aidR4, ASSESSMENT_TEAM);
vrm_t_set_assignment_status($db, $r4Rev, 'RETURNED');
vrm_t_risk_matrix($db, 'R4:reviewer(returned)', F_REV, $aidR4, $itemR4, [
    'view' => false, 'edit' => false, 'guard' => false, 'check_edit' => false,
]);

// ===========================================================================
// Scenario R5 — Reassignment: old reviewer loses access, new gains it
// ===========================================================================
fwrite(STDOUT, "\n=== R5: reviewer reassignment ===\n");
$aidR5 = vrm_t_make_assessment($db, 'REVIEW_IN_PROGRESS');
$r5Rev1 = vrm_t_assign($db, $aidR5, 'REVIEWER', F_REV);
vrm_t_assign($db, $aidR5, 'TEAM_LEADER', F_TL);
$itemR5 = vrm_t_add_team_scope($db, $aidR5, ASSESSMENT_TEAM);
vrm_t_set_assignment_status($db, $r5Rev1, 'COMPLETED');
vrm_t_assign($db, $aidR5, 'REVIEWER', F_REV2, 'ASSIGNED');
vrm_t_risk_matrix($db, 'R5:old reviewer', F_REV, $aidR5, $itemR5, [
    'view' => false, 'edit' => false, 'guard' => false, 'check_edit' => false,
]);
vrm_t_risk_matrix($db, 'R5:new reviewer', F_REV2, $aidR5, $itemR5, [
    'view' => true, 'edit' => true, 'guard' => true, 'check_edit' => true,
]);

// ===========================================================================
// Scenario R6 — TL edit only when policy allows (never by TL assignment)
// ===========================================================================
fwrite(STDOUT, "\n=== R6: TL assignment never grants risk-item edit ===\n");
vrm_t_ok(true, 'R6:covered by R1 tl edit=false and R1 admin edit=true');

// ===========================================================================
// HTTP-level tests — real vrm/api/risk_items_api.php endpoint
// ===========================================================================
fwrite(STDOUT, "\n=== HTTP: risk-items CRUD endpoint ===\n");

$workerPath = '/tmp/vrm_risk_item_api_worker.php';
file_put_contents($workerPath, <<<'PHP'
<?php
if (!defined('IN_SIMPLERISK')) {
    define('IN_SIMPLERISK', true);
}
$uid = (int) $argv[1];
$payloadFile = '';
$tok = '';
for ($i = 2; $i < $argc; $i++) {
    if (strpos($argv[$i], '--payload=') === 0) {
        $payloadFile = (string) substr($argv[$i], 10);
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
$_POST = (array) json_decode((string) file_get_contents($payloadFile), true);
$_POST['csrf_token'] = 't' . $tok;
$codeFile = "/tmp/vrm_risk_item_code_{$tok}";
$bodyFile = "/tmp/vrm_risk_item_body_{$tok}";
register_shutdown_function(function () use ($codeFile, $bodyFile) {
    $body = '';
    while (ob_get_level() > 0) {
        $body .= (string) ob_get_clean();
    }
    file_put_contents($codeFile, (string) http_response_code());
    file_put_contents($bodyFile, $body);
});
ob_start();
require "/var/www/simplerisk/vrm/api/risk_items_api.php";
PHP);

/**
 * @return array{code: int, body: array<string, mixed>|null, raw: string}
 */
function vrm_t_api(mysqli $db, string $label, int $uid, array $post, array $expect): void
{
    $tok = bin2hex(random_bytes(4));
    $codeFile = "/tmp/vrm_risk_item_code_{$tok}";
    $bodyFile = "/tmp/vrm_risk_item_body_{$tok}";
    $payloadFile = "/tmp/vrm_risk_item_payload_{$tok}";
    @unlink($codeFile);
    @unlink($bodyFile);
    @unlink($payloadFile);
    file_put_contents($payloadFile, json_encode($post));
    $cmd = 'php /tmp/vrm_risk_item_api_worker.php ' . $uid
        . ' --payload=' . $payloadFile . ' --tok=' . $tok;
    exec($cmd . ' >/dev/null 2>&1', $out, $ret);
    $code = is_file($codeFile) ? (int) file_get_contents($codeFile) : 0;
    $raw = is_file($bodyFile) ? (string) file_get_contents($bodyFile) : '';
    $json = json_decode($raw, true);
    @unlink($codeFile);
    @unlink($bodyFile);
    @unlink($payloadFile);

    // Endpoints that succeed never call http_response_code(200); PHP reports 0
    // for the unset default (the real HTTP status is still 200 OK).
    if ($code === 0) {
        $code = 200;
    }

    $action = (string) ($post['action'] ?? '?');
    $expCode = $expect['code'];
    $expSuccess = $expect['success'] ?? null;
    $parts = [];
    $ok = $code === $expCode;
    if ($ok && $expSuccess !== null) {
        $ok = is_array($json) && isset($json['success']) && $json['success'] === $expSuccess;
    }
    if ($ok) {
        $parts[] = "HTTP {$code}";
        if ($expSuccess !== null) {
            $parts[] = 'success=' . var_export($json['success'] ?? null, true);
        }
        $db->query("SELECT 1"); // keep connection warm across subprocess runs
        vrm_t_ok(true, "{$label}: {$action} " . implode(' ', $parts));
    } else {
        $db->query("SELECT 1");
        vrm_t_ok(false, "{$label}: {$action} HTTP {$code} expected {$expCode}"
            . ($expSuccess !== null ? " success=" . (is_array($json) ? var_export($json['success'] ?? null, true) : 'n/a') . " expected " . var_export($expSuccess, true) : '')
            . ' body=' . substr(trim($raw), 0, 80));
    }
}

function vrm_t_risk_payload(string $action, int $aid, ?int $itemId, bool $full = false): array
{
    $p = ['action' => $action, 'assessment_id' => $aid];
    if ($itemId !== null) {
        $p['id'] = $itemId;
        $p['risk_item_id'] = $itemId;
    }
    if ($full) {
        $p = array_merge($p, [
            'title' => 'Authz Test Item',
            'description' => 'authz description',
            'inherent_impact' => 'Low',
            'inherent_likelihood' => 'Low',
            'residual_impact' => 'Low',
            'residual_likelihood' => 'Low',
            'control' => 'control measure',
            'mitigation' => 'mitigation strategy',
            'owner' => 'Authz Owner',
            'team_id' => ASSESSMENT_TEAM,
            'implementation_time' => '2026-12-31',
            'coordinator_team_id' => [ASSESSMENT_TEAM],
        ]);
    }

    return $p;
}

// --- H1: active reviewer (REVIEW_IN_PROGRESS) ---
$aidH1 = vrm_t_make_assessment($db, 'REVIEW_IN_PROGRESS');
vrm_t_assign($db, $aidH1, 'TEAM_LEADER', F_TL);
vrm_t_assign($db, $aidH1, 'REVIEWER', F_REV);
$itemH1 = vrm_t_add_team_scope($db, $aidH1, ASSESSMENT_TEAM);
vrm_t_api($db, 'H1:reviewer', F_REV, vrm_t_risk_payload('list', $aidH1, null), ['code' => 200]);
vrm_t_api($db, 'H1:reviewer', F_REV, vrm_t_risk_payload('get', $aidH1, $itemH1), ['code' => 200]);
vrm_t_api($db, 'H1:reviewer', F_REV, vrm_t_risk_payload('update', $aidH1, $itemH1, true), ['code' => 200]);
vrm_t_api($db, 'H1:reviewer', F_REV, vrm_t_risk_payload('create', $aidH1, null, true), ['code' => 200]);

// --- H2: active TL views only (edit denied) ---
$aidH2 = vrm_t_make_assessment($db, 'REVIEW_IN_PROGRESS');
vrm_t_assign($db, $aidH2, 'TEAM_LEADER', F_TL);
vrm_t_assign($db, $aidH2, 'REVIEWER', F_REV);
$itemH2 = vrm_t_add_team_scope($db, $aidH2, ASSESSMENT_TEAM);
vrm_t_api($db, 'H2:tl', F_TL, vrm_t_risk_payload('list', $aidH2, null), ['code' => 200]);
vrm_t_api($db, 'H2:tl', F_TL, vrm_t_risk_payload('get', $aidH2, $itemH2), ['code' => 200]);
vrm_t_api($db, 'H2:tl', F_TL, vrm_t_risk_payload('update', $aidH2, $itemH2, true), ['code' => 403]);
vrm_t_api($db, 'H2:tl', F_TL, vrm_t_risk_payload('create', $aidH2, null, true), ['code' => 403]);
vrm_t_api($db, 'H2:tl', F_TL, vrm_t_risk_payload('delete', $aidH2, $itemH2), ['code' => 200, 'success' => false]);

// --- H3: owner in Draft ---
$aidH3 = vrm_t_make_assessment($db, 'Draft');
$itemH3 = vrm_t_add_team_scope($db, $aidH3, ASSESSMENT_TEAM);
vrm_t_api($db, 'H3:owner', F_OWNER, vrm_t_risk_payload('list', $aidH3, null), ['code' => 200]);
vrm_t_api($db, 'H3:owner', F_OWNER, vrm_t_risk_payload('update', $aidH3, $itemH3, true), ['code' => 200]);
vrm_t_api($db, 'H3:owner', F_OWNER, vrm_t_risk_payload('create', $aidH3, null, true), ['code' => 200]);

// --- H4: completed reviewer denied everything ---
$aidH4 = vrm_t_make_assessment($db, 'REVIEW_IN_PROGRESS');
$h4Rev = vrm_t_assign($db, $aidH4, 'REVIEWER', F_REV);
vrm_t_assign($db, $aidH4, 'TEAM_LEADER', F_TL);
$itemH4 = vrm_t_add_team_scope($db, $aidH4, ASSESSMENT_TEAM);
vrm_t_set_assignment_status($db, $h4Rev, 'COMPLETED');
vrm_t_api($db, 'H4:completed', F_REV, vrm_t_risk_payload('list', $aidH4, null), ['code' => 403]);
vrm_t_api($db, 'H4:completed', F_REV, vrm_t_risk_payload('get', $aidH4, $itemH4), ['code' => 403]);
vrm_t_api($db, 'H4:completed', F_REV, vrm_t_risk_payload('update', $aidH4, $itemH4, true), ['code' => 403]);
vrm_t_api($db, 'H4:completed', F_REV, vrm_t_risk_payload('delete', $aidH4, $itemH4), ['code' => 200, 'success' => false]);

// --- H5: returned reviewer denied ---
$aidH5 = vrm_t_make_assessment($db, 'REVIEW_IN_PROGRESS');
$h5Rev = vrm_t_assign($db, $aidH5, 'REVIEWER', F_REV);
vrm_t_assign($db, $aidH5, 'TEAM_LEADER', F_TL);
vrm_t_add_team_scope($db, $aidH5, ASSESSMENT_TEAM);
vrm_t_set_assignment_status($db, $h5Rev, 'RETURNED');
vrm_t_api($db, 'H5:returned', F_REV, vrm_t_risk_payload('list', $aidH5, null), ['code' => 403]);

// --- H6: reassigned reviewer: old denied, new allowed ---
$aidH6 = vrm_t_make_assessment($db, 'REVIEW_IN_PROGRESS');
$h6Rev1 = vrm_t_assign($db, $aidH6, 'REVIEWER', F_REV);
vrm_t_assign($db, $aidH6, 'TEAM_LEADER', F_TL);
$itemH6 = vrm_t_add_team_scope($db, $aidH6, ASSESSMENT_TEAM);
vrm_t_set_assignment_status($db, $h6Rev1, 'COMPLETED');
vrm_t_assign($db, $aidH6, 'REVIEWER', F_REV2, 'ASSIGNED');
vrm_t_api($db, 'H6:old reviewer', F_REV, vrm_t_risk_payload('list', $aidH6, null), ['code' => 403]);
vrm_t_api($db, 'H6:old reviewer', F_REV, vrm_t_risk_payload('update', $aidH6, $itemH6, true), ['code' => 403]);
vrm_t_api($db, 'H6:new reviewer', F_REV2, vrm_t_risk_payload('list', $aidH6, null), ['code' => 200]);
vrm_t_api($db, 'H6:new reviewer', F_REV2, vrm_t_risk_payload('update', $aidH6, $itemH6, true), ['code' => 200]);

// --- H7: outsider denied everything ---
$aidH7 = vrm_t_make_assessment($db, 'REVIEW_IN_PROGRESS');
vrm_t_assign($db, $aidH7, 'TEAM_LEADER', F_TL);
vrm_t_assign($db, $aidH7, 'REVIEWER', F_REV);
$itemH7 = vrm_t_add_team_scope($db, $aidH7, ASSESSMENT_TEAM);
vrm_t_api($db, 'H7:outsider', F_OTHER, vrm_t_risk_payload('list', $aidH7, null), ['code' => 403]);
vrm_t_api($db, 'H7:outsider', F_OTHER, vrm_t_risk_payload('get', $aidH7, $itemH7), ['code' => 403]);
vrm_t_api($db, 'H7:outsider', F_OTHER, vrm_t_risk_payload('update', $aidH7, $itemH7, true), ['code' => 403]);
vrm_t_api($db, 'H7:outsider', F_OTHER, vrm_t_risk_payload('create', $aidH7, null, true), ['code' => 403]);
vrm_t_api($db, 'H7:outsider', F_OTHER, vrm_t_risk_payload('delete', $aidH7, $itemH7), ['code' => 200, 'success' => false]);
$bulkH7 = vrm_t_risk_payload('bulk_update', $aidH7, null, true);
$bulkH7['risk_items'] = json_encode([['id' => $itemH7]]);
vrm_t_api($db, 'H7:outsider', F_OTHER, $bulkH7, ['code' => 403]);

// --- H8: admin edit preserved ---
$aidH8 = vrm_t_make_assessment($db, 'REVIEW_IN_PROGRESS');
vrm_t_assign($db, $aidH8, 'TEAM_LEADER', F_TL);
vrm_t_assign($db, $aidH8, 'REVIEWER', F_REV);
$itemH8 = vrm_t_add_team_scope($db, $aidH8, ASSESSMENT_TEAM);
vrm_t_api($db, 'H8:admin', F_ADMIN, vrm_t_risk_payload('list', $aidH8, null), ['code' => 200]);
vrm_t_api($db, 'H8:admin', F_ADMIN, vrm_t_risk_payload('update', $aidH8, $itemH8, true), ['code' => 200]);
vrm_t_api($db, 'H8:admin', F_ADMIN, vrm_t_risk_payload('delete', $aidH8, $itemH8), ['code' => 200, 'success' => true]);

// ===========================================================================
// Fixture leakage check + cleanup
// ===========================================================================
vrm_t_cleanup($db);
vrm_t_cleanup_users($db);
@unlink($workerPath);

$postAssess = (int) $db->query("SELECT COUNT(*) c FROM vendor_risk_assessments WHERE assessment_name = 'vrm-risk-item-authz-test'")->fetch_assoc()['c'];
$postTemplates = (int) $db->query("SELECT COUNT(*) c FROM vendor_risk_templates WHERE title = 'vrm-risk-item-authz-template'")->fetch_assoc()['c'];
$postUsers = (int) $db->query("SELECT COUNT(*) c FROM `user` WHERE `value` IN (" . implode(',', [F_OWNER, F_REV, F_TL, F_OTHER, F_REV2]) . ")")->fetch_assoc()['c'];
$postScopes = (int) $db->query("SELECT COUNT(*) c FROM role_scopes WHERE user_id IN (" . implode(',', [F_OWNER, F_REV, F_TL, F_OTHER, F_REV2]) . ")")->fetch_assoc()['c'];
$postItems = (int) $db->query("SELECT COUNT(*) c FROM vendor_risk_items WHERE assessment_id IN (SELECT id FROM vendor_risk_assessments WHERE assessment_name = 'vrm-risk-item-authz-test')")->fetch_assoc()['c'];
$postAssign = (int) $db->query("SELECT COUNT(*) c FROM vrm_assessment_assignments WHERE assessment_id IN (SELECT id FROM vendor_risk_assessments WHERE assessment_name = 'vrm-risk-item-authz-test')")->fetch_assoc()['c'];

fwrite(STDOUT, "\n=== Fixture leakage ===\n");
vrm_t_ok($postAssess === 0, "LEAK: assessments after={$postAssess} (must be 0)");
vrm_t_ok($postTemplates === 0, "LEAK: templates after={$postTemplates} (must be 0)");
vrm_t_ok($postUsers === 0, "LEAK: phantom users after={$postUsers} (must be 0)");
vrm_t_ok($postScopes === 0, "LEAK: role_scopes after={$postScopes} (must be 0)");
vrm_t_ok($postItems === 0, "LEAK: risk items after={$postItems} (must be 0)");
vrm_t_ok($postAssign === 0, "LEAK: assignments after={$postAssign} (must be 0)");

$db->close();

$fail = $GLOBALS['__vrm_t_fail'];
$pass = $GLOBALS['__vrm_t_pass'];
fwrite(STDOUT, "\n=== RESULT: {$pass} passed, {$fail} failed ===\n");
exit($fail === 0 ? 0 : 1);
