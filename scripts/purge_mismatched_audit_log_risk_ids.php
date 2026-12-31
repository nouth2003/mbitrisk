<?php
/**
 * Purge audit_log rows whose message embeds a different risk ID than audit_log.risk_id.
 *
 * This cleans up legacy/incorrect writes where an old (pre-canonical) risk id ended up in the message,
 * causing "wrong risk" entries to show up in the Audit Trail panel.
 *
 * Usage:
 *   php scripts/purge_mismatched_audit_log_risk_ids.php --risk_id=5451
 *   php scripts/purge_mismatched_audit_log_risk_ids.php --all
 *
 * Notes:
 * - Only deletes rows where a numeric id can be parsed from the message AND it differs from audit_log.risk_id.
 * - Does not delete rows that do not mention a risk id in the message.
 */

require_once realpath(__DIR__ . '/../includes/functions.php');

function arg_value(string $name): ?string
{
    foreach ($GLOBALS['argv'] ?? [] as $arg) {
        if (strpos($arg, "--{$name}=") === 0) {
            return substr($arg, strlen("--{$name}="));
        }
    }
    return null;
}

function has_flag(string $name): bool
{
    foreach ($GLOBALS['argv'] ?? [] as $arg) {
        if ($arg === "--{$name}") {
            return true;
        }
    }
    return false;
}

function parse_embedded_risk_id(string $message): ?int
{
    // Common legacy formats: Risk ID "123", risk ID '123', risk id 123, risk #123
    if (preg_match('/\brisk\s*id\s*["\']?\s*(\d{1,12})\s*["\']?/i', $message, $m)) {
        return (int) $m[1];
    }
    if (preg_match('/\brisk\s*#\s*(\d{1,12})\b/i', $message, $m)) {
        return (int) $m[1];
    }
    return null;
}

$risk_id_arg = arg_value('risk_id');
$all = has_flag('all');

if (!$all && ($risk_id_arg === null || !preg_match('/^\d+$/', $risk_id_arg))) {
    fwrite(STDERR, "Usage: php scripts/purge_mismatched_audit_log_risk_ids.php --risk_id=5451 | --all\n");
    exit(2);
}

$db = db_open();

$where = '';
$params = [];
if (!$all) {
    $where = 'WHERE risk_id = :risk_id';
    $params[':risk_id'] = (int) $risk_id_arg;
}

$del = $db->prepare('DELETE FROM audit_log WHERE `timestamp` = :ts AND risk_id = :risk_id AND user_id = :user_id AND log_type = :log_type');

// Stream rows to avoid loading a huge audit_log into memory.
$stmt = $db->prepare("SELECT `timestamp`, risk_id, user_id, log_type, message FROM audit_log {$where} ORDER BY `timestamp` ASC");
$stmt->execute($params);

$deleted = 0;
$scanned = 0;
$last_print = 0;
$progress_every = 2000;

while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    $scanned++;
    $ts = (string) ($row['timestamp'] ?? '');
    $risk_id = (int) ($row['risk_id'] ?? 0);
    $user_id = (int) ($row['user_id'] ?? 0);
    $log_type = (string) ($row['log_type'] ?? '');
    $message = (string) (function_exists('try_decrypt') ? try_decrypt($row['message'] ?? '') : ($row['message'] ?? ''));
    $embedded = parse_embedded_risk_id($message);

    if ($embedded !== null && $embedded > 0 && $risk_id > 0 && $embedded !== $risk_id) {
        $del->execute([
            ':ts' => $ts,
            ':risk_id' => $risk_id,
            ':user_id' => $user_id,
            ':log_type' => $log_type,
        ]);
        $deleted++;
    }

    if ($scanned - $last_print >= $progress_every) {
        $last_print = $scanned;
        echo "Scanned {$scanned} rows, deleted {$deleted}...\n";
    }
}

if ($scanned === 0) {
    echo "No audit_log rows found.\n";
    db_close($db);
    exit(0);
}

if ($deleted === 0) {
    echo "No mismatched audit_log rows found.\n";
    db_close($db);
    exit(0);
}

db_close($db);

echo "Deleted {$deleted} mismatched audit_log rows.\n";

