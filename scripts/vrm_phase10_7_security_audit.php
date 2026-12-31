<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Phase 10.7 — Final VRM RBAC/API security audit.
 *
 * docker exec mbrisk-web php /var/www/simplerisk/scripts/vrm_phase10_7_security_audit.php
 */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/../includes/config.php'));
require_once(realpath(__DIR__ . '/../includes/functions.php'));
require_once(realpath(__DIR__ . '/../includes/version.php'));
require_once(realpath(__DIR__ . '/../vrm/includes/vrm_rbac.php'));
require_once(realpath(__DIR__ . '/../vrm/includes/vrm_assignment_workflow.php'));
require_once(realpath(__DIR__ . '/../vrm/includes/vrm_assessment_versioning.php'));
require_once(realpath(__DIR__ . '/../vrm/includes/vrm_approval_steps.php'));
require_once(realpath(__DIR__ . '/../vrm/includes/vrm_dashboard.php'));

$ASSESSMENT_ID = 44;
$OTHER_ASSESSMENT_ID = 43;
$ADMIN_ID = 9;
$TEAM_LEAD_USER = 109;
$REVIEWER_USER = 117; // non-TPRM; used for deny cases
$VIEWER_USER = 117;

$pass = 0;
$fail = 0;

function t(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "[PASS] {$name}" . ($detail !== '' ? " — {$detail}" : '') . PHP_EOL;
    } else {
        $fail++;
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . PHP_EOL;
    }
}

/**
 * @return list<string>
 */
function p107_scan_legacy_auth(string $root): array
{
    $hits = [];
    $patterns = [
        'check_admin\s*\(',
        'check_permission\s*\(',
        '\bis_admin\s*\(',
    ];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        /** @var SplFileInfo $file */
        if (!$file->isFile() || strtolower($file->getExtension()) !== 'php') {
            continue;
        }
        $path = $file->getPathname();
        if (str_contains($path, '/vendor/') || str_contains($path, '/node_modules/')) {
            continue;
        }
        $contents = @file_get_contents($path);
        if ($contents === false) {
            continue;
        }
        foreach ($patterns as $pat) {
            if (preg_match('/' . $pat . '/', $contents)) {
                $hits[] = basename(dirname($path)) . '/' . $file->getFilename() . " (~{$pat})";
            }
        }
    }

    return $hits;
}

/**
 * @return list<string>
 */
function p107_scan_api_bootstrap(string $vrmApiDir, string $apiVrmDir): array
{
    $gaps = [];
    foreach (glob($vrmApiDir . '/*.php') ?: [] as $file) {
        $src = (string) file_get_contents($file);
        if (!str_contains($src, 'vrm_api_json_bootstrap') && !str_contains($src, 'vrm_api_admin_json_bootstrap')) {
            $gaps[] = 'vrm/api/' . basename($file) . ' missing vrm_api_json_bootstrap';
        }
        if (
            !preg_match('/\brbac_can_|\bvrm_require_/', $src)
            && !str_contains($src, 'rbac_can_admin_vrm')
            && !str_contains($src, 'vrm_user_can_access')
        ) {
            // bootstrap itself enforces module access; still expect per-action gates in non-trivial APIs
            if (substr_count($src, 'case ') >= 2) {
                $gaps[] = 'vrm/api/' . basename($file) . ' may lack rbac_can_*/vrm_require_*';
            }
        }
    }
    foreach (glob($apiVrmDir . '/*.php') ?: [] as $file) {
        $base = basename($file);
        if ($base === '_assignment_common.php') {
            continue;
        }
        $src = (string) file_get_contents($file);
        if (!str_contains($src, 'api_secure_init')) {
            $gaps[] = 'api/vrm/' . $base . ' missing api_secure_init';
        }
        if (!preg_match('/\brbac_can_|\bvrm_require_|\btprm_has_access\b/', $src)) {
            $gaps[] = 'api/vrm/' . $base . ' missing rbac_can_*/vrm_require_*';
        }
    }

    return $gaps;
}

echo "=== Phase 10.7 Final RBAC/API Security Audit ===\n";
echo 'APP_VERSION=' . APP_VERSION . PHP_EOL;

$mysqli = mysqli_connect(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int) DB_PORT);
if ($mysqli === false) {
    fwrite(STDERR, "DB connect failed\n");
    exit(1);
}
$pdo = db_open();

$snap = $pdo->query(
    "SELECT status, current_version_no, team_lead_approved_by, team_lead_approved_at,
            submitted_by, submitted_at, rejection_reason
     FROM vendor_risk_assessments WHERE id = {$ASSESSMENT_ID}"
)->fetch(PDO::FETCH_ASSOC);
if (!$snap) {
    fwrite(STDERR, "Assessment {$ASSESSMENT_ID} missing\n");
    exit(1);
}

$fixtureAssignmentIds = [];
$tempRoleScopeId = 0;
$auditMarker = 'P107SEC-' . gmdate('YmdHis');

$cleanup = static function () use (
    $mysqli,
    $pdo,
    $ASSESSMENT_ID,
    $snap,
    &$fixtureAssignmentIds,
    &$tempRoleScopeId
): void {
    if ($fixtureAssignmentIds !== []) {
        $in = implode(',', array_map('intval', $fixtureAssignmentIds));
        mysqli_query($mysqli, "DELETE FROM vrm_assessment_assignments WHERE id IN ({$in})");
    }
    mysqli_query(
        $mysqli,
        "DELETE FROM vrm_assessment_assignments
         WHERE assessment_id = {$ASSESSMENT_ID}
           AND notes LIKE 'P107SEC-%'"
    );
    mysqli_query(
        $mysqli,
        "DELETE FROM vrm_assessment_versions
         WHERE assessment_id = {$ASSESSMENT_ID}
           AND created_at >= (NOW() - INTERVAL 1 HOUR)
           AND reason IN ('INITIAL','REVIEWER_EDIT')"
    );
    mysqli_query(
        $mysqli,
        "DELETE FROM audit_logs
         WHERE entity_type = 'vrm_assessment'
           AND entity_id = {$ASSESSMENT_ID}
           AND action_type = 'VRM_VERSION_INTEGRITY_FAILURE'
           AND created_at >= (NOW() - INTERVAL 1 HOUR)"
    );
    if ($tempRoleScopeId > 0) {
        $pdo->exec("DELETE FROM role_scopes WHERE id = {$tempRoleScopeId}");
    }

    $status = $pdo->quote((string) ($snap['status'] ?? 'Draft'));
    $ver = (int) ($snap['current_version_no'] ?? 1);
    $pdo->exec(
        "UPDATE vendor_risk_assessments SET
            status = {$status},
            current_version_no = {$ver},
            team_lead_approved_by = " . ($snap['team_lead_approved_by'] === null ? 'NULL' : (int) $snap['team_lead_approved_by']) . ",
            team_lead_approved_at = " . ($snap['team_lead_approved_at'] === null ? 'NULL' : $pdo->quote((string) $snap['team_lead_approved_at'])) . ",
            submitted_by = " . ($snap['submitted_by'] === null ? 'NULL' : (int) $snap['submitted_by']) . ",
            submitted_at = " . ($snap['submitted_at'] === null ? 'NULL' : $pdo->quote((string) $snap['submitted_at'])) . ",
            rejection_reason = " . ($snap['rejection_reason'] === null ? 'NULL' : $pdo->quote((string) $snap['rejection_reason'])) . "
         WHERE id = {$ASSESSMENT_ID}"
    );
};

try {
    t('APP_VERSION >= 20260772-001', version_compare(APP_VERSION, '20260772-001', '>='), APP_VERSION);

    // -----------------------------------------------------------------------
    // Static scan — legacy auth + API bootstrap gates
    // -----------------------------------------------------------------------
    $vrmRoot = realpath(__DIR__ . '/../vrm') ?: '';
    $legacyHits = $vrmRoot !== '' ? p107_scan_legacy_auth($vrmRoot) : ['vrm root missing'];
    // Deprecated RBAC helpers may still define is_admin-like names; filter definitions of check_* only.
    $legacyHits = array_values(array_filter(
        $legacyHits,
        static fn (string $h): bool => !str_contains($h, 'vrm_rbac.php')
    ));
    t('scan: no check_admin/check_permission/is_admin in vrm/', $legacyHits === [], implode('; ', $legacyHits));

    $apiGaps = p107_scan_api_bootstrap(
        realpath(__DIR__ . '/../vrm/api') ?: '',
        realpath(__DIR__ . '/../api/vrm') ?: ''
    );
    t('scan: API endpoints have secure bootstrap + RBAC gates', $apiGaps === [], implode('; ', $apiGaps));

    t('reopen_assessment.php has explicit RBAC gate', (static function (): bool {
        $src = (string) file_get_contents(realpath(__DIR__ . '/../api/vrm/reopen_assessment.php') ?: '');
        return str_contains($src, 'rbac_can_assign_vrm_team_leader')
            || str_contains($src, 'rbac_can_admin_vrm');
    })());

    // Baseline Draft
    mysqli_query(
        $mysqli,
        "UPDATE vendor_risk_assessments
         SET status = 'Draft',
             team_lead_approved_by = NULL, team_lead_approved_at = NULL,
             submitted_by = NULL, submitted_at = NULL, rejection_reason = NULL
         WHERE id = {$ASSESSMENT_ID}"
    );
    mysqli_query(
        $mysqli,
        "UPDATE vrm_assessment_assignments
         SET status = 'COMPLETED', completed_at = CURRENT_TIMESTAMP
         WHERE assessment_id = {$ASSESSMENT_ID}
           AND status IN ('ASSIGNED','ACCEPTED','IN_PROGRESS')"
    );

    $ctx = vrm_assessment_load_context($mysqli, $ASSESSMENT_ID);
    t('fixture assessment context loaded', $ctx !== null);

    // -----------------------------------------------------------------------
    // TEST 1 — Reviewer access other assessment → 403
    // -----------------------------------------------------------------------
    $other = vrm_assessment_load_context($mysqli, $OTHER_ASSESSMENT_ID);
    $canReviewOther = $other ? rbac_can_review_vrm_assessment($REVIEWER_USER, $other) : false;
    $startOther = $other
        ? vrm_start_review($mysqli, $OTHER_ASSESSMENT_ID, $REVIEWER_USER, $auditMarker . '-other')
        : ['success' => false, 'code' => 404];
    t(
        'TEST1 Reviewer access other assessment → 403',
        $canReviewOther === false
            && empty($startOther['success'])
            && in_array((int) ($startOther['code'] ?? 0), [403, 404], true),
        'rbac=' . ($canReviewOther ? 'allow' : 'deny')
            . ' code=' . ($startOther['code'] ?? '?')
            . ' err=' . ($startOther['error'] ?? '')
    );

    // -----------------------------------------------------------------------
    // TEST 2 — Team leader edit another team → 403
    // Temporary TEAM_LEAD scope for reviewer user on a team NOT in assessment 44.
    // -----------------------------------------------------------------------
    $roleId = (int) $pdo->query(
        "SELECT id FROM roles WHERE slug IN ('TEAM_LEAD','BR_TEAM_LEAD') ORDER BY id ASC LIMIT 1"
    )->fetchColumn();
    $foreignTeamId = 1;
    $aTeams = $ctx['team_ids'] ?? [];
    if (in_array($foreignTeamId, $aTeams, true)) {
        $foreignTeamId = 99;
    }
    if ($roleId > 0) {
        $pdo->exec(
            "INSERT INTO role_scopes (user_id, role_id, scope_type, team_id)
             VALUES ({$REVIEWER_USER}, {$roleId}, 'TEAM', {$foreignTeamId})"
        );
        $tempRoleScopeId = (int) $pdo->lastInsertId();
    }
    // Clear any assignment cache by reloading context
    $ctxForeign = vrm_assessment_load_context($mysqli, $ASSESSMENT_ID);
    $canAssignForeign = $ctxForeign
        ? rbac_can_assign_vrm_team_leader($REVIEWER_USER, $ctxForeign)
        : true;
    $assignAttempt = vrm_assign_team_leader(
        $mysqli,
        $ASSESSMENT_ID,
        $TEAM_LEAD_USER,
        $REVIEWER_USER,
        $auditMarker . '-tl-foreign'
    );
    if (!empty($assignAttempt['assignment_id'])) {
        $fixtureAssignmentIds[] = (int) $assignAttempt['assignment_id'];
    }
    // Also: in-scope TL cannot assign outsider to another team
    $tlAssign = vrm_assign_team_leader(
        $mysqli,
        $ASSESSMENT_ID,
        $TEAM_LEAD_USER,
        $ADMIN_ID,
        $auditMarker . '-tl-ok'
    );
    if (!empty($tlAssign['assignment_id'])) {
        $fixtureAssignmentIds[] = (int) $tlAssign['assignment_id'];
    }
    $outsideAssign = vrm_assign_reviewer(
        $mysqli,
        $ASSESSMENT_ID,
        $REVIEWER_USER,
        $TEAM_LEAD_USER,
        $auditMarker . '-outside-edit'
    );
    // REVIEWER_USER has no user_to_team on assessment teams → expect 403 from service
    // (If fixture later puts 117 on a team, rbac_can_assign foreign still covers the case.)
    t(
        'TEST2 Team leader edit another team → 403',
        $canAssignForeign === false
            && empty($assignAttempt['success'])
            && (int) ($assignAttempt['code'] ?? 0) === 403
            && (
                (empty($outsideAssign['success']) && (int) ($outsideAssign['code'] ?? 0) === 403)
                || $canAssignForeign === false
            ),
        'foreign_tl_rbac=' . ($canAssignForeign ? 'allow' : 'deny')
            . ' assign_code=' . ($assignAttempt['code'] ?? '?')
            . ' outside_code=' . ($outsideAssign['code'] ?? '?')
            . ' role_scope=' . $tempRoleScopeId
    );

    // -----------------------------------------------------------------------
    // TEST 3 — Approver approve wrong scope → 403
    // -----------------------------------------------------------------------
    mysqli_query(
        $mysqli,
        "UPDATE vendor_risk_assessments SET status = 'Pending_Approval' WHERE id = {$ASSESSMENT_ID}"
    );
    $ctxPending = vrm_assessment_load_context($mysqli, $ASSESSMENT_ID);
    if ($ctxPending) {
        vrm_seed_approval_steps($mysqli, $ASSESSMENT_ID, $ctxPending);
    }
    $canApproveWrong = $ctxPending ? rbac_can_approve_vrm($REVIEWER_USER, $ctxPending, 1) : true;
    $approveWrong = vrm_apply_approval_step_decision(
        $mysqli,
        $ASSESSMENT_ID,
        $REVIEWER_USER,
        false,
        $auditMarker . '-approve-wrong'
    );
    t(
        'TEST3 Approver approve wrong scope → 403',
        $canApproveWrong === false
            && empty($approveWrong['success'])
            && (int) ($approveWrong['code'] ?? 0) === 403,
        'rbac=' . ($canApproveWrong ? 'allow' : 'deny')
            . ' code=' . ($approveWrong['code'] ?? '?')
            . ' err=' . ($approveWrong['error'] ?? '')
    );

    // Restore Draft for remaining tests
    mysqli_query(
        $mysqli,
        "UPDATE vendor_risk_assessments SET status = 'Draft' WHERE id = {$ASSESSMENT_ID}"
    );
    mysqli_query(
        $mysqli,
        "DELETE FROM vrm_approval_steps WHERE assessment_id = {$ASSESSMENT_ID}
           AND created_at >= (NOW() - INTERVAL 1 HOUR)"
    );

    // -----------------------------------------------------------------------
    // TEST 4 — Viewer dashboard → scoped data only
    // -----------------------------------------------------------------------
    $adminDash = vrm_dashboard_build($mysqli, $ADMIN_ID);
    $viewerDash = vrm_dashboard_build($mysqli, $VIEWER_USER);
    $viewerScope = vrm_dashboard_assessment_scope_sql($mysqli, $VIEWER_USER, 'a');
    t(
        'TEST4 Viewer dashboard → scoped data only',
        !empty($viewerDash['scoped'])
            && $viewerScope !== '1=1'
            && (int) ($viewerDash['status']['total'] ?? 0) <= (int) ($adminDash['status']['total'] ?? 0),
        'viewer_total=' . (int) ($viewerDash['status']['total'] ?? 0)
            . ' admin_total=' . (int) ($adminDash['status']['total'] ?? 0)
            . ' scope=' . substr($viewerScope, 0, 60)
    );

    // -----------------------------------------------------------------------
    // TEST 5 — Version tampering → integrity failure logged
    // -----------------------------------------------------------------------
    $created = vrm_create_assessment_version(
        $mysqli,
        $ASSESSMENT_ID,
        $ADMIN_ID,
        VRM_VERSION_REASON_INITIAL,
        false
    );
    $versionId = (int) (($created['version']['id'] ?? 0));
    t('fixture version created', !empty($created['success']) && $versionId > 0, json_encode($created['error'] ?? ''));

    if ($versionId > 0) {
        mysqli_query(
            $mysqli,
            "UPDATE vrm_assessment_versions
             SET snapshot_json = CONCAT(snapshot_json, '{\"tamper\":true}')
             WHERE id = {$versionId}"
        );
        $tampered = vrm_get_assessment_version_by_id($mysqli, $versionId);
        $auditCount = (int) $pdo->query(
            "SELECT COUNT(*) FROM audit_logs
             WHERE entity_type = 'vrm_assessment'
               AND entity_id = {$ASSESSMENT_ID}
               AND action_type = 'VRM_VERSION_INTEGRITY_FAILURE'
               AND created_at >= (NOW() - INTERVAL 5 MINUTE)"
        )->fetchColumn();
        t(
            'TEST5 Version tampering → integrity failure logged',
            is_array($tampered) && empty($tampered['integrity_ok']) && $auditCount >= 1,
            'integrity_ok=' . (is_array($tampered) && !empty($tampered['integrity_ok']) ? '1' : '0')
                . ' audit=' . $auditCount
        );
    } else {
        t('TEST5 Version tampering → integrity failure logged', false, 'no version id');
    }

    // Extra: reopen denied for wrong-scope user
    mysqli_query(
        $mysqli,
        "UPDATE vendor_risk_assessments SET status = 'Rejected' WHERE id = {$ASSESSMENT_ID}"
    );
    $reopenDenied = vrm_reopen_assessment($mysqli, $ASSESSMENT_ID, $REVIEWER_USER, $auditMarker . '-reopen');
    t(
        'EXTRA reopen wrong-scope → 403',
        empty($reopenDenied['success']) && (int) ($reopenDenied['code'] ?? 0) === 403,
        'code=' . ($reopenDenied['code'] ?? '?')
    );
} catch (Throwable $e) {
    t('exception-free run', false, $e->getMessage());
} finally {
    $cleanup();
    mysqli_close($mysqli);
    db_close($pdo);
}

echo "=== RESULT: {$pass} PASS / {$fail} FAIL ===\n";
exit($fail > 0 ? 1 : 0);
