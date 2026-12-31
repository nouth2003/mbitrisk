<?php
/**
 * Phase 6 read-only manifest / Center 23 / runbook verification.
 *
 * Runs against the shared business database because the manifest describes
 * the local organization. Performs SELECTs only.
 *
 * Run:
 *   docker exec mbrisk-web php /var/www/simplerisk/tests/phase6_manifest_center23_test.php
 */

require_once realpath(__DIR__ . '/../includes/functions.php');

if (DB_DATABASE !== 'mbriskdata') {
    fwrite(STDERR, "This read-only verification must run against mbriskdata.\n");
    exit(1);
}

$failures = 0;
$checks = 0;

function p6mc_check(string $name, bool $ok, string $detail = ''): void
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

$manifestPath = realpath(__DIR__ . '/../database/migrations/135_organization_hierarchy_mapping.json');
$manifest = is_file((string) $manifestPath)
    ? json_decode((string) file_get_contents((string) $manifestPath), true)
    : null;

p6mc_check('Organization manifest exists and parses', is_array($manifest));
$units = is_array($manifest) ? ($manifest['units'] ?? []) : [];
p6mc_check('Manifest contains 16 units', is_array($units) && count($units) === 16, 'units=' . (is_array($units) ? count($units) : 0));

$ids = [];
$blocks = 0;
foreach ($units as $unit) {
    $ids[] = (int) ($unit['id'] ?? 0);
    if (($unit['unit_type'] ?? '') === 'BLOCK') {
        $blocks++;
    }
}
p6mc_check('Manifest unit IDs are unique', count($ids) === count(array_unique($ids)));
p6mc_check('Manifest contains exactly two BLOCKs', $blocks === 2, 'blocks=' . $blocks);

$db = db_open();
try {
    $mismatches = [];
    foreach ($units as $unit) {
        $id = (int) ($unit['id'] ?? 0);
        $stmt = $db->prepare('SELECT id, name, prefix, unit_type, parent_center_id FROM centers WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $mismatches[] = "id {$id} missing";
            continue;
        }
        $expectedParent = $unit['parent_center_id'] ?? null;
        $actualParent = $row['parent_center_id'] !== null ? (int) $row['parent_center_id'] : null;
        if ((string) $row['name'] !== (string) ($unit['name'] ?? '')
            || (string) $row['prefix'] !== (string) ($unit['prefix'] ?? '')
            || (string) $row['unit_type'] !== (string) ($unit['unit_type'] ?? '')
            || (int) $actualParent !== (int) $expectedParent) {
            $mismatches[] = "id {$id} differs";
        }
    }
    p6mc_check('Manifest matches current Center name/prefix/type/parent', $mismatches === [], implode('; ', $mismatches));

    $center23 = $db->prepare('SELECT id, name, unit_type, parent_center_id FROM centers WHERE id = 23 LIMIT 1');
    $center23->execute();
    $c23 = $center23->fetch(PDO::FETCH_ASSOC) ?: [];
    p6mc_check('Center 23 exists', !empty($c23));
    p6mc_check('Center 23 remains unresolved (no parent)', empty($c23['parent_center_id']));
    p6mc_check('Center 23 is not assigned to Division 11 or 12', !in_array((int) ($c23['parent_center_id'] ?? 0), [11, 12], true));

    $c23Risks = (int) $db->query('SELECT COUNT(*) FROM risks WHERE center_id = 23')->fetchColumn();
    echo "INFO: Center 23 risk count = {$c23Risks}\n";
} finally {
    db_close($db);
}

$runbook = realpath(__DIR__ . '/../docs/engineering/TEAM_RBAC_RESTORATION_RUNBOOK.md');
p6mc_check('Team/RBAC restoration runbook exists', is_file((string) $runbook));
if (is_file((string) $runbook)) {
    $text = (string) file_get_contents((string) $runbook);
    foreach (['team_audit_log', 'rbac_scope_audit', 'Team 31', 'Center 23', 'backup'] as $needle) {
        p6mc_check('Runbook covers ' . $needle, stripos($text, $needle) !== false);
    }
}

echo "\n{$checks} checks, {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
