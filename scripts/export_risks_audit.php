<?php
/**
 * Export risks (id, risk_code, subject, assessment, owner, team, regulation)
 * to a CSV for cross-checking against the source Excel import file.
 *
 * Usage:
 *   php scripts/export_risks_audit.php [output.csv]
 *   docker exec mbrisk-web php /var/www/simplerisk/scripts/export_risks_audit.php /var/www/simplerisk/tmp/risks_audit.csv
 */

declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

define('IN_SIMPLERISK', true);
require_once __DIR__ . '/../includes/functions.php';

$out_path = $argv[1] ?? (__DIR__ . '/../tmp/risks_audit.csv');
$out_path = (string) $out_path;

$db = db_open();
$rows = $db->query(
    'SELECT r.id, r.risk_code, r.subject, r.assessment, r.owner, r.team_id, r.regulation
     FROM risks r
     ORDER BY r.id'
)->fetchAll(PDO::FETCH_ASSOC);

// Resolve owner/team/regulation names for easier comparison.
$team_names = [];
foreach ($db->query('SELECT value, name FROM team')->fetchAll(PDO::FETCH_ASSOC) as $t) {
    $team_names[(int) $t['value']] = (string) $t['name'];
}
$user_names = [];
foreach ($db->query('SELECT value, name FROM user')->fetchAll(PDO::FETCH_ASSOC) as $u) {
    $user_names[(int) $u['value']] = (string) $u['name'];
}
$framework_names = [];
foreach ($db->query('SELECT value, name FROM frameworks')->fetchAll(PDO::FETCH_ASSOC) as $f) {
    $framework_names[(int) $f['value']] = (string) $f['name'];
}
db_close($db);

$out = fopen($out_path, 'w');
if ($out === false) {
    fwrite(STDERR, "Cannot write to {$out_path}\n");
    exit(1);
}

fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF)); // UTF-8 BOM for Excel
fputcsv($out, ['id', 'risk_code', 'subject', 'assessment', 'owner_name', 'team_name', 'regulation_name']);

foreach ($rows as $r) {
    $owner = (int) ($r['owner'] ?? 0);
    $team = (int) ($r['team_id'] ?? 0);
    $reg = (int) ($r['regulation'] ?? 0);
    fputcsv($out, [
        (int) $r['id'],
        (string) ($r['risk_code'] ?? ''),
        (string) ($r['subject'] ?? ''),
        (string) ($r['assessment'] ?? ''),
        $owner > 0 ? ($user_names[$owner] ?? '') : '',
        $team > 0 ? ($team_names[$team] ?? '') : '',
        $reg > 0 ? ($framework_names[$reg] ?? '') : '',
    ]);
}

fclose($out);
fwrite(STDOUT, 'Exported ' . count($rows) . ' risks to ' . $out_path . "\n");
