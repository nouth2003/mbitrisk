<?php
// G4-R Package 1 residual R2 — 157-snapshot scale & integrity simulation (mbrisk_test123 only).
declare(strict_types=1);

require_once realpath(__DIR__ . '/../../tests/test_db_bootstrap.php');
require_once realpath(__DIR__ . '/../../includes/review_cycles.php');
require_once realpath(__DIR__ . '/../../includes/review_cycle_retention.php');

test_db_guard();
if (DB_DATABASE !== 'mbrisk_test123') { fwrite(STDERR, "Refusing outside mbrisk_test123.\n"); exit(1); }

$_SESSION['uid'] = 9; $_SESSION['user'] = 'phase0_test_admin'; $_SESSION['role'] = 'admin';

$checks = 0; $fail = 0;
function chk(string $n, bool $ok, string $d = ''): void {
    global $checks, $fail; $checks++;
    echo ($ok ? 'PASS' : 'FAIL') . "  {$n}" . ($d !== '' && !$ok ? " — {$d}" : '') . "\n";
    if (!$ok) { $fail++; }
}

test_db_reset();
$db = db_open();

// ── Fixture: 5 cycles, 157 snapshots, risks, logs, approvals ──
$dist = [900201 => 60, 900202 => 40, 900203 => 30, 900204 => 17, 900205 => 10];
$riskStart = 900101;
$snapId = 900001;

$db->prepare("INSERT INTO centers (id, name, unit_type, parent_center_id, prefix) VALUES (900002,'P1 Center','CENTER',NULL,'P1C')")->execute();
$db->prepare("INSERT INTO team (value, name, center_id) VALUES (900003,'P1 Team',900002)")->execute();

foreach ($dist as $cycleId => $n) {
    $status = ($cycleId === 900201) ? 'Approved' : 'Draft';
    $db->prepare("INSERT INTO risk_review_cycles (id,cycle_name,year,center_id,center_name,status,created_by_user_id,created_by_username) VALUES (:id,'P1 Cycle :id',2026,900002,'P1 Center',:s,9,'p1')")->execute([':id'=>$cycleId, ':s'=>$status]);
    $db->prepare("INSERT INTO risk_review_cycle_logs (review_cycle_id,action,description,user_id,username,role) VALUES (:c,'seed','seed',9,'p1','admin')")->execute([':c'=>$cycleId]);
    for ($i = 0; $i < $n; $i++) {
        $risk = $riskStart + $i;
        $db->prepare("INSERT INTO risks (id,status,subject,source,category,owner,assessment,notes,team_id,center_id,calculation_method,submitted_by,submission_date,last_update,risk_catalog_mapping,threat_catalog_mapping) VALUES (:r,'New',:s,1,1,9,'','',900003,900002,'LI_BASED',9,NOW(),NOW(),'','')")->execute([':r'=>$risk, ':s'=>"P1 Risk {$risk}"]);
        $db->prepare("INSERT INTO risk_review_snapshots (id,review_cycle_id,risk_id,risk_code,prefix_code,risk_name,risk_category,created_by_user_id,snapshot_timestamp) VALUES (:s,:c,:r,:code,'P1',:name,'Ops',9,NOW())")->execute([':s'=>$snapId++, ':c'=>$cycleId, ':r'=>$risk, ':code'=>"R-{$risk}", ':name'=>"P1 Risk {$risk}"]);
        $db->prepare("INSERT INTO review_cycle_risks (review_cycle_id,risk_id,added_by,team_id,center_id) VALUES (:c,:r,9,900003,900002)")->execute([':c'=>$cycleId, ':r'=>$risk]);
        $db->prepare("INSERT INTO review_cycle_risk_approvals (review_cycle_id,risk_id,approval_level,reviewer_id,status,created_at,created_by) VALUES (:c,:r,1,9,'Pending',NOW(),9)")->execute([':c'=>$cycleId, ':r'=>$risk]);
    }
    $riskStart += $n;
}

$snapTotal = (int)$db->query("SELECT COUNT(*) FROM risk_review_snapshots WHERE review_cycle_id IN (900201,900202,900203,900204,900205)")->fetchColumn();
chk("fixture: 157 snapshots created", $snapTotal === 157, "got {$snapTotal}");
chk("fixture: 5 cycles", (int)$db->query("SELECT COUNT(*) FROM risk_review_cycles WHERE id BETWEEN 900201 AND 900205")->fetchColumn() === 5);

// Baseline: full snapshot content hash per cycle + global.
$baseline = [];
foreach ($dist as $cycleId => $n) {
    $baseline["cycle_{$cycleId}"] = rc_retention_snapshot_state($db, $cycleId, false);
}
$baseline["global"] = rc_retention_snapshot_state($db, 0, false); // (unused; per-cycle only)
chk("baseline: cycle 900201 has 60 snapshots", $baseline["cycle_900201"]['count'] === 60);
echo "BASELINE_JSON=" . json_encode($baseline) . "\n";

// ── SCALE-01: full archive of the 60-snapshot Approved cycle ──
echo "== SCALE-01 full archive ==\n";
$t0 = microtime(true);
$ar = rc_retention_archive_cycle($db, 900201, 9, 'scale01');
$tArch = microtime(true) - $t0;
chk("SCALE-01 archive success", !empty($ar['success']));
chk("SCALE-01 60 snapshots archived", (int)$ar['snapshots'] === 60);
$arch = rc_retention_snapshot_state($db, 900201, true);
chk("SCALE-01 archive count == source", $arch['count'] === $baseline["cycle_900201"]['count']);
chk("SCALE-01 archive hash == source (content/ID/timestamp)", $arch['hash'] === $baseline["cycle_900201"]['hash']);
chk("SCALE-01 source snapshots NOT deleted (archive-only)", (int)$db->query("SELECT COUNT(*) FROM risk_review_snapshots WHERE review_cycle_id=900201")->fetchColumn() === 60);

// ── SCALE-02: multi-cycle deletion (900202=40 + 900203=30) ──
echo "== SCALE-02 multi-cycle delete ==\n";
$t0 = microtime(true);
$db->beginTransaction();
$r1 = rc_retention_delete_cycle($db, 900202, 9, 'scale02', null, null, false);
$r2 = rc_retention_delete_cycle($db, 900203, 9, 'scale02', null, null, false);
$db->commit();
$tDel = microtime(true) - $t0;
chk("SCALE-02 both deletes succeed", !empty($r1['success']) && !empty($r2['success']));
chk("SCALE-02 40+30 archived", (int)$db->query("SELECT COUNT(*) FROM risk_review_snapshot_archive WHERE review_cycle_id IN (900202,900203)")->fetchColumn() === 70);
chk("SCALE-02 no cross-cycle contamination (900201 archive-only still 60)", (int)$db->query("SELECT COUNT(*) FROM risk_review_snapshot_archive WHERE review_cycle_id=900201")->fetchColumn() === 60);
chk("SCALE-02 live cycles removed", (int)$db->query("SELECT COUNT(*) FROM risk_review_cycles WHERE id IN (900202,900203)")->fetchColumn() === 0);
chk("SCALE-02 unique operation ids", ($r1['operation_id'] ?? '') !== ($r2['operation_id'] ?? '') && !empty($r1['operation_id']) && !empty($r2['operation_id']));

// ── SCALE-03: partial archive failure (archive table missing) ──
echo "== SCALE-03 partial archive failure ==\n";
$db->exec('RENAME TABLE review_cycle_risk_approval_archive TO review_cycle_risk_approval_archive_bak');
$blocked = false;
try { rc_retention_delete_cycle($db, 900204, 9, 'scale03', null, null, true); } catch (Throwable $e) { $blocked = true; }
$db->exec('RENAME TABLE review_cycle_risk_approval_archive_bak TO review_cycle_risk_approval_archive');
chk("SCALE-03 fails closed (archive table missing)", $blocked);
chk("SCALE-03 source intact (17 snapshots)", (int)$db->query("SELECT COUNT(*) FROM risk_review_snapshots WHERE review_cycle_id=900204")->fetchColumn() === 17);
chk("SCALE-03 cycle not deleted", (int)$db->query("SELECT COUNT(*) FROM risk_review_cycles WHERE id=900204")->fetchColumn() === 1);

// ── SCALE-04: digest mismatch (corrupt pre-existing archive row) ──
echo "== SCALE-04 digest mismatch ==\n";
$firstSnap = (int)$db->query("SELECT id FROM risk_review_snapshots WHERE review_cycle_id=900205 ORDER BY id LIMIT 1")->fetchColumn();
$db->prepare("INSERT INTO risk_review_snapshot_archive (original_snapshot_id, review_cycle_id, original_risk_id, risk_name, created_at, created_by_user_id, archived_at, archived_by, operation_id) VALUES (:sid, 900205, 900248, 'CORRUPT-NAME', NOW(), 9, NOW(), 9, 'corrupt')")->execute([':sid'=>$firstSnap]);
$mismatch = false;
try { rc_retention_delete_cycle($db, 900205, 9, 'scale04', null, null, true); } catch (Throwable $e) { $mismatch = true; }
chk("SCALE-04 digest mismatch detected -> fail closed", $mismatch);
chk("SCALE-04 source snapshots intact", (int)$db->query("SELECT COUNT(*) FROM risk_review_snapshots WHERE review_cycle_id=900205")->fetchColumn() === 10);
chk("SCALE-04 no operation committed", (int)$db->query("SELECT COUNT(*) FROM review_cycle_archive_operation WHERE cycle_id=900205 AND action='delete' AND status='completed'")->fetchColumn() === 0);
$db->exec("DELETE FROM risk_review_snapshot_archive WHERE operation_id='corrupt'");

// ── SCALE-05: concurrency (2 independent connections, same cycle) ──
echo "== SCALE-05 concurrency ==\n";
// fresh cycle 900206 with 5 snapshots
$db->prepare("INSERT INTO risk_review_cycles (id,cycle_name,year,center_id,center_name,status,created_by_user_id,created_by_username) VALUES (900206,'P1 C6',2026,900002,'P1 Center','Draft',9,'p1')")->execute();
for ($i = 0; $i < 5; $i++) {
    $r = 900301 + $i;
    $db->prepare("INSERT INTO risks (id,status,subject,source,category,owner,assessment,notes,team_id,center_id,calculation_method,submitted_by,submission_date,last_update,risk_catalog_mapping,threat_catalog_mapping) VALUES (:r,'New',:s,1,1,9,'','',900003,900002,'LI_BASED',9,NOW(),NOW(),'','')")->execute([':r'=>$r, ':s'=>"P1 R{$r}"]);
    $db->prepare("INSERT INTO risk_review_snapshots (id,review_cycle_id,risk_id,risk_code,prefix_code,risk_name,risk_category,created_by_user_id,snapshot_timestamp) VALUES (:s,900206,:r,'C','P1',:n,'Ops',9,NOW())")->execute([':s'=>900500+$i, ':r'=>$r, ':n'=>"R{$r}"]);
}
$dsn = 'mysql:host=' . DB_HOSTNAME . ';port=' . DB_PORT . ';dbname=mbrisk_test123;charset=utf8mb4';
$A = new PDO($dsn, DB_USERNAME, DB_PASSWORD, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$B = new PDO($dsn, DB_USERNAME, DB_PASSWORD, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$A->exec('SET SESSION innodb_lock_wait_timeout = 5');
$B->exec('SET SESSION innodb_lock_wait_timeout = 5');
$okA = false; $okB = false;
try { $a = rc_retention_delete_cycle($A, 900206, 9, 'scale05', null, null, true); $okA = !empty($a['success']); } catch (Throwable $e) { $okA = false; }
try { $b = rc_retention_delete_cycle($B, 900206, 9, 'scale05', null, null, true); $okB = !empty($b['success']); } catch (Throwable $e) { $okB = false; }
chk("SCALE-05 exactly one delete succeeds", ($okA xor $okB));
chk("SCALE-05 no duplicate archive rows (5 snapshots, not 10)", (int)$db->query("SELECT COUNT(*) FROM risk_review_snapshot_archive WHERE review_cycle_id=900206")->fetchColumn() === 5);
chk("SCALE-05 cycle deleted once", (int)$db->query("SELECT COUNT(*) FROM risk_review_cycles WHERE id=900206")->fetchColumn() === 0);

// ── SCALE-06: performance (archive 60 + delete 40 already timed above) ──
echo "== SCALE-06 performance ==\n";
printf("  archive 60-snapshot cycle: %.3f s\n", $tArch);
printf("  delete 70-snapshot (2 cycles): %.3f s\n", $tDel);

// ── D2 preservation at scale (Approved 60 -> Draft) ──
echo "== D2 at scale (60 snapshots) ==\n";
$db->prepare("INSERT INTO risk_review_cycles (id,cycle_name,year,center_id,center_name,status,created_by_user_id,created_by_username) VALUES (900207,'P1 C7',2026,900002,'P1 Center','Approved',9,'p1')")->execute();
for ($i = 0; $i < 60; $i++) {
    $r = 900401 + $i;
    $db->prepare("INSERT INTO risks (id,status,subject,source,category,owner,assessment,notes,team_id,center_id,calculation_method,submitted_by,submission_date,last_update,risk_catalog_mapping,threat_catalog_mapping) VALUES (:r,'New',:s,1,1,9,'','',900003,900002,'LI_BASED',9,NOW(),NOW(),'','')")->execute([':r'=>$r, ':s'=>"P1 R{$r}"]);
    $db->prepare("INSERT INTO risk_review_snapshots (id,review_cycle_id,risk_id,risk_code,prefix_code,risk_name,risk_category,created_by_user_id,snapshot_timestamp) VALUES (:s,900207,:r,'D','P1',:n,'Ops',9,NOW())")->execute([':s'=>900600+$i, ':r'=>$r, ':n'=>"R{$r}"]);
}
$beforeD2 = rc_retention_snapshot_state($db, 900207, false);
$d2 = transition_review_cycle(900207, 'Draft', 'scale d2', true);
$afterD2 = rc_retention_snapshot_state($db, 900207, false);
chk("D2 scale: transition success", !empty($d2['success']));
chk("D2 scale: 60 snapshots preserved (count+digest)", $afterD2['count'] === 60 && $afterD2['hash'] === $beforeD2['hash']);
chk("D2 scale: status Draft", $db->query("SELECT status FROM risk_review_cycles WHERE id=900207")->fetchColumn() === 'Draft');
chk("D2 scale: atomic audit event", (int)$db->query("SELECT COUNT(*) FROM risk_review_cycle_logs WHERE review_cycle_id=900207 AND action='admin_override' AND previous_status='Approved' AND new_status='Draft' AND operation_id IS NOT NULL")->fetchColumn() === 1);

echo "\n{$checks} checks, {$fail} failure(s)\n";
// cleanup
test_db_reset();
exit($fail === 0 ? 0 : 1);
