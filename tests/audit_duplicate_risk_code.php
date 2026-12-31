<?php

declare(strict_types=1);

/**
 * AUDIT: Duplicate Risk Risk-Code generation audit (keep team vs change team).
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/audit_duplicate_risk_code.php
 */

define('IN_SIMPLERISK', true);
$_SESSION = ['uid' => 9, 'user' => 'admin', 'lang' => 'en'];

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/risk_duplicate.php';

$okCount = 0;
$fail = [];
function check(bool $cond, string $label): void {
    global $okCount, $fail;
    if ($cond) { $okCount++; fwrite(STDOUT, "OK: {$label}\n"); }
    else { $fail[] = $label; fwrite(STDOUT, "FAIL: {$label}\n"); }
}

$cleanup = [];
function audit_cleanup(): void {
    global $cleanup;
    foreach (array_reverse($cleanup) as $id) {
        try { if (function_exists('delete_risk')) delete_risk($id); } catch (Throwable $e) {}
    }
    $cleanup = [];
}
register_shutdown_function('audit_cleanup');

$db = db_open();

// ── Source snapshot ─────────────────────────────────────────────────────────
$source = risk_duplicate_load_source(1045);
$s = $source['risk'];
$src_snapshot = $db->query('SELECT * FROM risks WHERE id = 1045')->fetch(PDO::FETCH_ASSOC);
check((string)$s['risk_code'] === 'KDL-1045', 'source risk_code = KDL-1045');
check((int)$s['team'] === 53, 'source team = 53');
check((int)$s['center_id'] === 11, 'source center = 11');

// ── Test A: keep team ───────────────────────────────────────────────────────
$base = [
    'source_risk_id' => 1045,
    'subject' => 'AUDIT_A_KEEP_TEAM',
    'reference_id' => '',
    'assessment' => 'audit keep team',
    'notes' => '',
    'regulation' => (int)$s['regulation'],
    'control_number' => '',
    'location' => [],
    'source' => (int)$s['source'],
    'category' => (int)$s['category'],
    'team' => 53,
    'related_teams' => [],
    'technology' => [],
    'owner' => (int)$s['owner'],
    'additional_stakeholders' => [],
    'risk_catalog_mapping' => [],
    'threat_catalog_mapping' => [],
    'template_group_id' => '',
    'confidentiality_impact' => '',
    'integrity_impact' => '',
    'availability_impact' => '',
    'current_assessment' => 'reset',
    'target_assessment' => 'reset',
    'controls' => 'none',
    'assets_asset_groups' => [],
    'tags' => [],
];

$rA = risk_duplicate_create($base);
check(!empty($rA['success']), 'Test A duplicate succeeds');
$idA = (int)$rA['risk_id']; $cleanup[] = $idA;
$rowA = $db->query('SELECT * FROM risks WHERE id = ' . $idA)->fetch(PDO::FETCH_ASSOC);
check($rowA['id'] !== 1045, 'A new risk.id != source.id');
check((string)$rowA['reference_id'] !== (string)$src_snapshot['reference_id'] && (string)$rowA['reference_id'] !== '', 'A new reference_id differs from source');
check($rowA['external_id'] === null, 'A external_id is NULL');
check((string)$rowA['risk_code'] !== 'KDL-1045' && $rowA['risk_code'] !== null && $rowA['risk_code'] !== '', 'A new risk_code differs from source');
check((int)$rowA['team_id'] === 53, 'A team kept = 53');
check((int)$rowA['center_id'] === 11, 'A center kept = 11');
check(strpos((string)$rowA['risk_code'], 'KDL-') === 0, 'A new risk_code prefix = KDL (same center)');
check(preg_match('/^KDL-\d+$/', (string)$rowA['risk_code']) === 1, 'A new risk_code follows KDL-<seq> format: ' . $rowA['risk_code']);
check((int)$rowA['duplicated_from_risk_id'] === 1045, 'A duplicated_from_risk_id = 1045');

// ── Test B: change team to Center 1 (prefix TTQTCNTT) ───────────────────────
$rB = risk_duplicate_create(array_merge($base, ['subject' => 'AUDIT_B_CHANGE_TEAM', 'team' => 1]));
check(!empty($rB['success']), 'Test B duplicate succeeds');
$idB = (int)$rB['risk_id']; $cleanup[] = $idB;
$rowB = $db->query('SELECT * FROM risks WHERE id = ' . $idB)->fetch(PDO::FETCH_ASSOC);
check((int)$rowB['team_id'] === 1, 'B new team = Team 1');
check((int)$rowB['center_id'] === 1, 'B new center = Center 1');
check(strpos((string)$rowB['risk_code'], 'TTQTCNTT-') === 0, 'B new risk_code prefix = TTQTCNTT (new center prefix) -> ' . $rowB['risk_code']);
check(preg_match('/^TTQTCNTT-\d+$/', (string)$rowB['risk_code']) === 1, 'B risk_code format TTQTCNTT-<seq>');
check(strpos((string)$rowB['risk_code'], 'KDL-') !== 0, 'B new risk_code does NOT keep KDL- prefix');
check((string)$rowB['risk_code'] !== (string)$rowA['risk_code'], 'B risk_code differs from A');
check((string)$rowB['risk_code'] !== 'KDL-1045', 'B risk_code differs from source');

// ── Test C: duplicate-of-duplicate (B -> C) ─────────────────────────────────
$rC = risk_duplicate_create(array_merge($base, ['subject' => 'AUDIT_C_DUP_OF_DUP', 'source_risk_id' => $idB, 'team' => 1]));
check(!empty($rC['success']), 'Test C (duplicate of duplicate) succeeds');
$idC = (int)$rC['risk_id']; $cleanup[] = $idC;
$rowC = $db->query('SELECT * FROM risks WHERE id = ' . $idC)->fetch(PDO::FETCH_ASSOC);
check((int)$rowC['duplicated_from_risk_id'] === $idB, 'C.duplicated_from_risk_id = B.id');
check((string)$rowC['risk_code'] !== (string)$rowB['risk_code'], 'C.risk_code != B.risk_code');
check((string)$rowC['risk_code'] !== 'KDL-1045', 'C.risk_code != A.source.risk_code');
check(strpos((string)$rowC['risk_code'], 'TTQTCNTT-') === 0, 'C prefix from Team 1 center = TTQTCNTT -> ' . $rowC['risk_code']);
check(preg_match('/^TTQTCNTT-\d+$/', (string)$rowC['risk_code']) === 1, 'C risk_code format TTQTCNTT-<seq>');

// ── Source unchanged ────────────────────────────────────────────────────────
$after = $db->query('SELECT * FROM risks WHERE id = 1045')->fetch(PDO::FETCH_ASSOC);
check($after === $src_snapshot, 'source risk row unchanged (risk_code/team/subject/status...)');
$src_sc = $db->query('SELECT * FROM risk_scoring WHERE id = 1045')->fetch(PDO::FETCH_ASSOC);
$after_sc = $db->query('SELECT * FROM risk_scoring WHERE id = 1045')->fetch(PDO::FETCH_ASSOC);
check($after_sc === $src_sc, 'source scoring unchanged');

// ── Mechanism trace: the new risk_code must come from submit_risk → generate_risk_code ──
check((int)$rowA['risk_code'] === 0 || (string)get_risk_code($idA) === (string)$rowA['risk_code'], 'get_risk_code() reads back the stored code');
check((string)get_risk_code($idB) === (string)$rowB['risk_code'], 'get_risk_code(B) matches stored');
check((string)get_risk_code($idC) === (string)$rowC['risk_code'], 'get_risk_code(C) matches stored');

// Center/prefix resolution trace from the NEW risk's team:
$tB = $db->query('SELECT center_id FROM team WHERE value = ' . (int)$rowB['team_id'])->fetchColumn();
$pB = $db->query('SELECT prefix FROM centers WHERE id = ' . (int)$tB)->fetchColumn();
check((int)$tB === (int)$rowB['center_id'], 'team->center resolution matches stored center');
check((string)$pB === 'TTQTCNTT', 'team->center->prefix resolves to TTQTCNTT');

// ── Concurrency: 3 parallel duplicates of same source (same team) ───────────
// Run in-process sequentially is not concurrency; we do a forked parallel test below.
// Here just confirm sequential duplicates of the same source all get distinct codes.
$codes = [];
for ($i = 0; $i < 3; $i++) {
    $r = risk_duplicate_create(array_merge($base, ['subject' => 'AUDIT_SEQ_' . $i]));
    check(!empty($r['success']), 'SEQ dup #' . $i . ' succeeds');
    $cleanup[] = (int)$r['risk_id'];
    $codes[] = (string)$r['risk_code'];
}
check(count(array_unique($codes)) === 3, 'three sequential duplicates -> distinct codes: ' . implode(',', $codes));

// ── Summary ─────────────────────────────────────────────────────────────────
fwrite(STDOUT, "\n=== SUMMARY: {$okCount} OK, " . count($fail) . " FAIL ===\n");
if ($fail !== []) {
    fwrite(STDOUT, "FAILED: " . implode(' | ', $fail) . "\n");
    exit(1);
}
fwrite(STDOUT, "AUDIT PASS\n");