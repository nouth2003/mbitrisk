<?php
declare(strict_types=1);

/**
 * R1-H Stage 1: Database & Concurrency Test Suite (DB-01 .. DB-11)
 * Target: STRICTLY isolated `mbrisk_test123` ONLY. Refuses to run on `mbriskdata`.
 */

$dbHost = getenv('TEST_DB_HOST') ?: 'mbrisk-db';
$dbPort = getenv('TEST_DB_PORT') ?: '3306';
$dbName = getenv('TEST_DB_NAME') ?: 'mbrisk_test123';
$dbUser = getenv('TEST_DB_USER') ?: 'root';
$dbPass = getenv('TEST_DB_PASS') ?: '';

if ($dbName !== 'mbrisk_test123') {
    fwrite(STDERR, "FATAL: Refusing to run outside mbrisk_test123 (got {$dbName})\n");
    exit(2);
}

function connectTestDb(string $host, string $port, string $name, string $user, string $pass): PDO
{
    $dsn = "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4";
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $actual = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
    if ($actual !== 'mbrisk_test123') {
        throw new RuntimeException("SAFETY ABORT: Connected to {$actual}, expected mbrisk_test123");
    }
    return $pdo;
}

// Worker mode for concurrent tests DB-08 and DB-10
if (($argv[1] ?? '') === '--worker-db08') {
    $cid = (int) ($argv[2] ?? 0);
    $tid = (int) ($argv[3] ?? 0);
    $pdo = connectTestDb($dbHost, $dbPort, $dbName, $dbUser, $dbPass);
    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("INSERT INTO cm_control_team_owners (library_control_id, team_id, ownership_type, status, created_by) VALUES (:c, :t, 'PRIMARY', 'ACTIVE', 1)");
        $stmt->execute([':c' => $cid, ':t' => $tid]);
        $pdo->commit();
        echo "OK\n";
        exit(0);
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $code = (int) ($e->errorInfo[1] ?? 0);
        echo "ERR:{$code}\n";
        exit(0);
    }
}

if (($argv[1] ?? '') === '--worker-db10') {
    $pdo = connectTestDb($dbHost, $dbPort, $dbName, $dbUser, $dbPass);
    $pdo->beginTransaction();
    $row = $pdo->query("SELECT prefix, pad_length, last_value FROM cm_code_sequences WHERE sequence_key = 'SECURITY_CONTROL' FOR UPDATE")->fetch();
    $next = ((int) $row['last_value']) + 1;
    $pdo->prepare("UPDATE cm_code_sequences SET last_value = :v WHERE sequence_key = 'SECURITY_CONTROL'")->execute([':v' => $next]);
    $pdo->commit();
    echo $row['prefix'] . '-' . str_pad((string) $next, (int) $row['pad_length'], '0', STR_PAD_LEFT) . "\n";
    exit(0);
}

$pdo = connectTestDb($dbHost, $dbPort, $dbName, $dbUser, $dbPass);

// Pick existing valid control_id and 4 distinct valid team IDs
$ctrlId = (int) $pdo->query('SELECT id FROM ce_control_library ORDER BY id ASC LIMIT 1')->fetchColumn();
$teamIds = array_map('intval', $pdo->query('SELECT value FROM team ORDER BY value ASC LIMIT 4')->fetchAll(PDO::FETCH_COLUMN));
if ($ctrlId <= 0 || count($teamIds) < 4) {
    throw new RuntimeException('Insufficient baseline rows in mbrisk_test123');
}
[$t1, $t2, $t3, $t4] = $teamIds;

$results = [];
$assert = static function (string $id, bool $cond, string $detail) use (&$results): void {
    $results[] = ['id' => $id, 'pass' => $cond, 'detail' => $detail];
    echo ($cond ? "[PASS]" : "[FAIL]") . " {$id}: {$detail}\n";
};

// Ensure clean slate on cm_control_team_owners for test control
$pdo->prepare('DELETE FROM cm_control_team_owners WHERE library_control_id = :c')->execute([':c' => $ctrlId]);

// DB-01: FK enforcement on library_control_id
try {
    $pdo->exec("INSERT INTO cm_control_team_owners (library_control_id, team_id, ownership_type, status, created_by) VALUES (99999999, {$t1}, 'PRIMARY', 'ACTIVE', 1)");
    $assert('DB-01', false, 'Expected FK error 1452 on invalid library_control_id');
} catch (PDOException $e) {
    $errNo = (int) ($e->errorInfo[1] ?? 0);
    $assert('DB-01', $errNo === 1452, "FK rejected invalid library_control_id (err={$errNo})");
}

// DB-02: FK enforcement on team_id
try {
    $pdo->exec("INSERT INTO cm_control_team_owners (library_control_id, team_id, ownership_type, status, created_by) VALUES ({$ctrlId}, 99999999, 'PRIMARY', 'ACTIVE', 1)");
    $assert('DB-02', false, 'Expected FK error 1452 on invalid team_id');
} catch (PDOException $e) {
    $errNo = (int) ($e->errorInfo[1] ?? 0);
    $assert('DB-02', $errNo === 1452, "FK rejected invalid team_id (err={$errNo})");
}

// DB-03: Exactly one active PRIMARY per Control
$pdo->exec("INSERT INTO cm_control_team_owners (library_control_id, team_id, ownership_type, status, created_by) VALUES ({$ctrlId}, {$t1}, 'PRIMARY', 'ACTIVE', 1)");
try {
    $pdo->exec("INSERT INTO cm_control_team_owners (library_control_id, team_id, ownership_type, status, created_by) VALUES ({$ctrlId}, {$t2}, 'PRIMARY', 'ACTIVE', 1)");
    $assert('DB-03', false, 'Expected 1062 duplicate active PRIMARY');
} catch (PDOException $e) {
    $errNo = (int) ($e->errorInfo[1] ?? 0);
    $assert('DB-03', $errNo === 1062, "uq_cto_active_primary blocked 2nd active PRIMARY (err={$errNo})");
}

// DB-04: No duplicate active Team per Control
try {
    $pdo->exec("INSERT INTO cm_control_team_owners (library_control_id, team_id, ownership_type, status, created_by) VALUES ({$ctrlId}, {$t1}, 'SUPPORTING', 'ACTIVE', 1)");
    $assert('DB-04', false, 'Expected 1062 duplicate active pair');
} catch (PDOException $e) {
    $errNo = (int) ($e->errorInfo[1] ?? 0);
    $assert('DB-04', $errNo === 1062, "uq_cto_active_pair blocked duplicate active Team on same Control (err={$errNo})");
}

// DB-05: Multiple active SUPPORTING Teams allowed
$pdo->exec("INSERT INTO cm_control_team_owners (library_control_id, team_id, ownership_type, status, created_by) VALUES ({$ctrlId}, {$t2}, 'SUPPORTING', 'ACTIVE', 1), ({$ctrlId}, {$t3}, 'SUPPORTING', 'ACTIVE', 1), ({$ctrlId}, {$t4}, 'SUPPORTING', 'ACTIVE', 1)");
$supCnt = (int) $pdo->query("SELECT COUNT(*) FROM cm_control_team_owners WHERE library_control_id = {$ctrlId} AND status = 'ACTIVE' AND ownership_type = 'SUPPORTING' AND active_primary_key IS NULL")->fetchColumn();
$assert('DB-05', $supCnt === 3, "3 active SUPPORTING Teams coexist with NULL active_primary_key (cnt={$supCnt})");

// DB-06: Historical retention & re-assignment (end T1 -> assign T2 -> end T2 -> re-assign T1)
$pdo->exec("UPDATE cm_control_team_owners SET status = 'ENDED', effective_to = NOW(), ended_by = 1 WHERE library_control_id = {$ctrlId} AND team_id IN ({$t1}, {$t2}) AND status = 'ACTIVE'");
$pdo->exec("INSERT INTO cm_control_team_owners (library_control_id, team_id, ownership_type, status, created_by) VALUES ({$ctrlId}, {$t2}, 'PRIMARY', 'ACTIVE', 1)");
$pdo->exec("UPDATE cm_control_team_owners SET status = 'ENDED', effective_to = NOW(), ended_by = 1 WHERE library_control_id = {$ctrlId} AND team_id = {$t2} AND status = 'ACTIVE'");
$pdo->exec("INSERT INTO cm_control_team_owners (library_control_id, team_id, ownership_type, status, created_by) VALUES ({$ctrlId}, {$t1}, 'PRIMARY', 'ACTIVE', 1)");
$histCnt = (int) $pdo->query("SELECT COUNT(*) FROM cm_control_team_owners WHERE library_control_id = {$ctrlId} AND ownership_type = 'PRIMARY'")->fetchColumn();
$assert('DB-06', $histCnt === 3, "Full PRIMARY history retained + re-assignment allowed (rows={$histCnt})");

// DB-07: CHECK TABLE & generated column metadata
$chk = $pdo->query('CHECK TABLE cm_control_team_owners')->fetch();
$assert('DB-07', ($chk['Msg_text'] ?? '') === 'OK', 'CHECK TABLE cm_control_team_owners = ' . ($chk['Msg_text'] ?? 'UNKNOWN'));

// DB-08: Concurrent PRIMARY assignment race (2 parallel PHP processes)
$pdo->prepare('DELETE FROM cm_control_team_owners WHERE library_control_id = :c')->execute([':c' => $ctrlId]);
$procs = [];
$pipes = [];
foreach ([$t1, $t2] as $idx => $tid) {
    $cmd = sprintf('php %s --worker-db08 %d %d', escapeshellarg(__FILE__), $ctrlId, $tid);
    $procs[$idx] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$idx]);
}
$outs = [];
foreach ($procs as $idx => $proc) {
    $outs[$idx] = trim((string) stream_get_contents($pipes[$idx][1]));
    fclose($pipes[$idx][1]);
    fclose($pipes[$idx][2]);
    proc_close($proc);
}
sort($outs);
$assert('DB-08', $outs === ['ERR:1062', 'OK'], 'Concurrent PRIMARY race resolved cleanly: ' . implode(', ', $outs));

// DB-09: Atomic Control + Primary Owner transaction rollback
$beforeCtrlCnt = (int) $pdo->query('SELECT COUNT(*) FROM ce_control_library')->fetchColumn();
try {
    $pdo->beginTransaction();
    $pdo->exec("INSERT INTO ce_control_library (control_id, title, domain, control_class, status, framework, category, control_type, is_custom, version, effective_from, approval_status, created_by, row_version, created_at) VALUES ('SC-999999', 'Rollback Test', 'General', 'General', 'active', 'Enterprise', 'Operational', 'preventive', 1, 1, CURDATE(), 'draft', 1, 1, NOW())");
    $newCid = (int) $pdo->lastInsertId();
    // Force failure with invalid team_id
    $pdo->exec("INSERT INTO cm_control_team_owners (library_control_id, team_id, ownership_type, status, created_by) VALUES ({$newCid}, 99999999, 'PRIMARY', 'ACTIVE', 1)");
    $pdo->commit();
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}
$afterCtrlCnt = (int) $pdo->query('SELECT COUNT(*) FROM ce_control_library')->fetchColumn();
$assert('DB-09', $beforeCtrlCnt === $afterCtrlCnt, "Rollback left zero orphaned controls (before={$beforeCtrlCnt}, after={$afterCtrlCnt})");

// DB-10: 10 concurrent sessions allocating global SC-XXXXXX via FOR UPDATE
$procs10 = [];
$pipes10 = [];
for ($i = 0; $i < 10; $i++) {
    $cmd = sprintf('php %s --worker-db10', escapeshellarg(__FILE__));
    $procs10[$i] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes10[$i]);
}
$codes = [];
foreach ($procs10 as $i => $proc) {
    $codes[] = trim((string) stream_get_contents($pipes10[$i][1]));
    fclose($pipes10[$i][1]);
    fclose($pipes10[$i][2]);
    proc_close($proc);
}
sort($codes);
$expectedCodes = ['SC-000004','SC-000005','SC-000006','SC-000007','SC-000008','SC-000009','SC-000010','SC-000011','SC-000012','SC-000013'];
$assert('DB-10', $codes === $expectedCodes, '10 concurrent SC allocations produced exact unique sequence: ' . $codes[0] . '..' . $codes[9]);

// DB-11: Duplicate SC code prevention on ce_control_library.control_id
try {
    $pdo->exec("INSERT INTO ce_control_library (control_id, title, domain, control_class, status, framework, category, control_type, is_custom, version, effective_from, approval_status, created_by, row_version, created_at) VALUES ('SC-000001', 'Dup Test', 'General', 'General', 'active', 'Enterprise', 'Operational', 'preventive', 1, 1, CURDATE(), 'draft', 1, 1, NOW())");
    $assert('DB-11', false, 'Expected 1062 duplicate control_id SC-000001');
} catch (PDOException $e) {
    $errNo = (int) ($e->errorInfo[1] ?? 0);
    $assert('DB-11', $errNo === 1062, "ce_control_library UNIQUE blocked duplicate SC-000001 (err={$errNo})");
}

// Reset synthetic test state in mbrisk_test123 cleanly
$pdo->prepare('DELETE FROM cm_control_team_owners WHERE library_control_id = :c')->execute([':c' => $ctrlId]);
$pdo->exec("UPDATE cm_code_sequences SET last_value = 3 WHERE sequence_key = 'SECURITY_CONTROL'");

$failed = array_filter($results, static fn(array $r): bool => !$r['pass']);
echo "\nSUMMARY: " . (count($results) - count($failed)) . '/' . count($results) . " PASSED\n";
exit(count($failed) === 0 ? 0 : 1);
