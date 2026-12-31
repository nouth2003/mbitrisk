<?php
/**
 * Phase 3 read-only Team 31 acceptance check.
 *
 * This test intentionally runs against the shared business database because
 * Team 31 exists there. It performs SELECTs only and writes nothing.
 *
 * Run:
 *   docker exec mbrisk-web php /var/www/simplerisk/tests/team31_acceptance_test.php
 */

require_once realpath(__DIR__ . '/../includes/functions.php');

if (DB_DATABASE !== 'mbriskdata') {
    fwrite(STDERR, "This read-only acceptance test must run against mbriskdata, not " . DB_DATABASE . ".\n");
    exit(1);
}

$failures = 0;
$checks = 0;

function t31_check(string $name, bool $ok, string $detail = ''): void
{
    global $failures, $checks;
    $checks++;
    if ($ok) {
        echo "PASS: {$name}\n";
        return;
    }
    $failures++;
    echo "FAIL: {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
}

$db = db_open();
try {
    $stmt = $db->prepare('SELECT value, name, center_id FROM team WHERE value = 31 LIMIT 1');
    $stmt->execute();
    $team = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

    $count = static function (PDO $db, string $table, string $where): int {
        return (int) $db->query("SELECT COUNT(*) FROM `{$table}` WHERE {$where}")->fetchColumn();
    };

    $memberships = $count($db, 'user_to_team', 'team_id = 31');
    $roleScopes = $count($db, 'role_scopes', 'team_id = 31');
    $risks = $count($db, 'risks', 'team_id = 31');
    $riskToTeam = $count($db, 'risk_to_team', 'team_id = 31');
    $mitigationToTeam = $count($db, 'mitigation_to_team', 'team_id = 31');
    $itemsToTeams = $count($db, 'items_to_teams', 'team_id = 31');
    $riskTeamRelations = $count($db, 'risk_team_relations', 'team_id = 31');

    $auditExists = (bool) $db->query("SHOW TABLES LIKE 'team_audit_log'")->fetchColumn();
    $team31AuditDeletes = 0;
    $team31AuditRestores = 0;
    if ($auditExists) {
        $team31AuditDeletes = $count($db, 'team_audit_log', "team_id = 31 AND action = 'DELETE'");
        $team31AuditRestores = $count($db, 'team_audit_log', "team_id = 31 AND action = 'RESTORE'");
    }
} finally {
    db_close($db);
}

t31_check('Team 31 exists', !empty($team));
t31_check('Team 31 name matches the accepted baseline', ($team['name'] ?? '') === 'Phòng CNTT miền Trung', (string) ($team['name'] ?? ''));
t31_check('Team 31 center matches the accepted baseline', (int) ($team['center_id'] ?? 0) === 3, 'center=' . (string) ($team['center_id'] ?? ''));
t31_check('Team 31 has 12 accepted memberships', $memberships === 12, 'memberships=' . $memberships);
t31_check('Team 31 has 7 accepted role scopes', $roleScopes === 7, 'role_scopes=' . $roleScopes);
t31_check('Team 31 owns no Risks', $risks === 0, 'risks=' . $risks);
t31_check('Team 31 has no risk_to_team rows', $riskToTeam === 0, 'rows=' . $riskToTeam);
t31_check('Team 31 has no mitigation_to_team rows', $mitigationToTeam === 0, 'rows=' . $mitigationToTeam);
t31_check('Team 31 has no items_to_teams rows', $itemsToTeams === 0, 'rows=' . $itemsToTeams);
t31_check('Team 31 has no risk_team_relations rows', $riskTeamRelations === 0, 'rows=' . $riskTeamRelations);
t31_check('Team audit table exists', $auditExists === true);
t31_check('No fabricated Team 31 DELETE audit event', $team31AuditDeletes === 0, 'rows=' . $team31AuditDeletes);
t31_check('No fabricated Team 31 RESTORE audit event', $team31AuditRestores === 0, 'rows=' . $team31AuditRestores);

$acceptanceFile = dirname(__DIR__) . '/TEAM_31_RESTORATION_ACCEPTANCE.md';
t31_check('Team 31 acceptance record exists', is_file($acceptanceFile));
if (is_file($acceptanceFile)) {
    $acceptance = (string) file_get_contents($acceptanceFile);
    t31_check('Acceptance record states semantic-only restoration', stripos($acceptance, 'semantic-only') !== false);
    t31_check('Acceptance record documents that exact recovery is impossible', stripos($acceptance, 'exact recovery possible') !== false && stripos($acceptance, 'no') !== false);
    t31_check('Acceptance record references the Team audit controls', stripos($acceptance, 'Team CRUD audit') !== false);
}

echo "\n{$checks} checks, {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
