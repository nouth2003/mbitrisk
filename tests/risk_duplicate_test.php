<?php

declare(strict_types=1);

/**
 * Duplicate Risk feature tests (runs against the live mbrisk DB).
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/risk_duplicate_test.php
 */

define('IN_SIMPLERISK', true);

// Minimal authenticated session (GLOBAL_ADMIN = user 9).
$_SESSION = ['uid' => 9, 'user' => 'admin', 'lang' => 'en'];

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/risk_duplicate.php';

function rd_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

$cleanup = [];
function rd_cleanup(): void
{
    global $cleanup;
    foreach (array_reverse($cleanup) as $internal_id) {
        try {
            if (function_exists('delete_risk')) {
                delete_risk($internal_id);
            }
        } catch (Throwable $e) {
            fwrite(STDOUT, "cleanup risk {$internal_id}: " . $e->getMessage() . "\n");
        }
    }
    $cleanup = [];
}
register_shutdown_function('rd_cleanup');

$db = db_open();

// ── Source snapshot (must remain unchanged at the end) ─────────────────────
$source = risk_duplicate_load_source(1045);
rd_assert($source !== null, 'source risk 1045 loads');
$s = $source['risk'];
$source_snapshot = $db->query('SELECT * FROM risks WHERE id = 1045')->fetch(PDO::FETCH_ASSOC);
$source_scoring_snapshot = $db->query('SELECT * FROM risk_scoring WHERE id = 1045')->fetch(PDO::FETCH_ASSOC);

rd_assert((string) $s['risk_code'] === 'KDL-1045', 'source risk_code is KDL-1045');
rd_assert((string) $s['risk_mode'] === 'RISK_BASED', 'source risk_mode RISK_BASED');
rd_assert((string) $s['calculation_method'] === 'LI_BASED', 'source calculation_method LI_BASED');

// ── TEST 1: basic duplicate (current=reset, target=reset) ──────────────────
$res1 = risk_duplicate_create([
    'source_risk_id' => 1045,
    'subject' => 'DUP_TEST1 ' . $s['subject'],
    'reference_id' => '',
    'assessment' => $s['assessment'],
    'notes' => $s['notes'],
    'regulation' => (int) $s['regulation'],
    'control_number' => (string) $s['control_number'],
    'location' => [],
    'source' => (int) $s['source'],
    'category' => (int) $s['category'],
    'team' => (int) $s['team'],
    'related_teams' => $source['related_teams'],
    'technology' => [],
    'owner' => (int) $s['owner'],
    'additional_stakeholders' => [],
    'risk_catalog_mapping' => [],
    'threat_catalog_mapping' => [],
    'template_group_id' => (string) $s['template_group_id'],
    'confidentiality_impact' => '',
    'integrity_impact' => '',
    'availability_impact' => '',
    'current_assessment' => 'reset',
    'target_assessment' => 'reset',
    'controls' => RISK_DUPLICATE_CTL_NONE,
    'assets_asset_groups' => [],
    'tags' => [],
]);
rd_assert(!empty($res1['success']), 'T1 duplicate succeeds');
$id1 = (int) $res1['risk_id'];
$code1 = (string) $res1['risk_code'];
$cleanup[] = $id1;

$row1 = $db->query('SELECT * FROM risks WHERE id = ' . $id1)->fetch(PDO::FETCH_ASSOC);
rd_assert($row1 !== false, 'T1 new risk row exists');
rd_assert($row1['id'] !== 1045, 'T1 new risk id differs from source');
rd_assert((string) $row1['risk_code'] !== 'KDL-1045' && $row1['risk_code'] !== null && $row1['risk_code'] !== '', 'T1 new risk_code generated');
rd_assert((string) $row1['reference_id'] !== '' && $row1['reference_id'] !== $s['reference_id'], 'T1 new reference_id generated and not copied');
rd_assert($row1['external_id'] === null, 'T1 external_id is NULL (never copied)');
rd_assert((int) $row1['duplicated_from_risk_id'] === 1045, 'T1 duplicated_from_risk_id points to source');
rd_assert($row1['duplicated_at'] !== null, 'T1 duplicated_at set');
rd_assert($row1['status'] !== $source_snapshot['status'] || $row1['approval_status'] !== $source_snapshot['approval_status'], 'T1 workflow state is fresh');

$sc1 = $db->query('SELECT * FROM risk_scoring WHERE id = ' . $id1)->fetch(PDO::FETCH_ASSOC);
rd_assert($sc1 !== false, 'T1 scoring row exists');
rd_assert((int) $sc1['CLASSIC_likelihood'] === (int) $source_scoring_snapshot['CLASSIC_likelihood'], 'T1 inherent likelihood copied');
rd_assert((int) $sc1['CLASSIC_impact'] === (int) $source_scoring_snapshot['CLASSIC_impact'], 'T1 inherent impact copied');
rd_assert(($sc1['current_likelihood'] === null || $sc1['current_likelihood'] === ''), 'T1 current reset -> not inherited');
rd_assert(($sc1['target_likelihood'] === null || $sc1['target_likelihood'] === ''), 'T1 target reset -> not inherited');
rd_assert((string) $row1['risk_mode'] === (string) $s['risk_mode'], 'T1 risk_mode preserved');
rd_assert((string) $row1['calculation_method'] === (string) $s['calculation_method'], 'T1 calculation_method preserved');

// ── TEST 2: modify copied data ──────────────────────────────────────────────
$res2 = risk_duplicate_create([
    'source_risk_id' => 1045,
    'subject' => 'DUP_TEST2 MODIFIED SUBJECT',
    'reference_id' => '',
    'assessment' => 'modified assessment text',
    'notes' => 'modified notes',
    'regulation' => (int) $s['regulation'],
    'control_number' => 'CN-123',
    'location' => [],
    'source' => (int) $s['source'],
    'category' => (int) $s['category'],
    'team' => (int) $s['team'],
    'related_teams' => [],
    'technology' => [],
    'owner' => (int) $s['owner'],
    'additional_stakeholders' => [],
    'risk_catalog_mapping' => [],
    'threat_catalog_mapping' => [],
    'template_group_id' => '',
    'confidentiality_impact' => '3',
    'integrity_impact' => '',
    'availability_impact' => '',
    'current_assessment' => 'reset',
    'target_assessment' => 'reset',
    'controls' => RISK_DUPLICATE_CTL_NONE,
    'assets_asset_groups' => [],
    'tags' => ['tag-a', 'tag-b'],
]);
rd_assert(!empty($res2['success']), 'T2 duplicate succeeds');
$id2 = (int) $res2['risk_id'];
$cleanup[] = $id2;
$row2 = $db->query('SELECT * FROM risks WHERE id = ' . $id2)->fetch(PDO::FETCH_ASSOC);
rd_assert($row2 !== false && (string) $row2['subject'] !== '' , 'T2 risk row exists');
$decrypted2 = try_decrypt($row2['subject']);
rd_assert(strpos((string) $decrypted2, 'DUP_TEST2 MODIFIED SUBJECT') === 0, 'T2 subject modified');
rd_assert(strpos((string) try_decrypt($row2['assessment']), 'modified assessment text') === 0, 'T2 assessment modified');
rd_assert((int) $row2['confidentiality_impact'] === 3, 'T2 confidentiality impact modified');

// ── TEST 3/4: copy current + target assessment (LI_BASED route) ────────────
$res3 = risk_duplicate_create([
    'source_risk_id' => 1045,
    'subject' => 'DUP_TEST3 COPY ASSESS',
    'reference_id' => '',
    'assessment' => $s['assessment'],
    'notes' => '',
    'regulation' => (int) $s['regulation'],
    'control_number' => '',
    'location' => [],
    'source' => (int) $s['source'],
    'category' => (int) $s['category'],
    'team' => (int) $s['team'],
    'related_teams' => [],
    'technology' => [],
    'owner' => (int) $s['owner'],
    'additional_stakeholders' => [],
    'risk_catalog_mapping' => [],
    'threat_catalog_mapping' => [],
    'template_group_id' => '',
    'confidentiality_impact' => '',
    'integrity_impact' => '',
    'availability_impact' => '',
    'current_assessment' => 'copy',
    'target_assessment' => 'copy',
    'controls' => RISK_DUPLICATE_CTL_CURRENT_TARGET,
    'assets_asset_groups' => [],
    'tags' => [],
]);
rd_assert(!empty($res3['success']), 'T3 copy-assess duplicate succeeds');
$id3 = (int) $res3['risk_id'];
$cleanup[] = $id3;
$sc3 = $db->query('SELECT * FROM risk_scoring WHERE id = ' . $id3)->fetch(PDO::FETCH_ASSOC);
rd_assert((int) $sc3['current_likelihood'] === (int) $source_scoring_snapshot['current_likelihood'], 'T3 current likelihood copied');
rd_assert((int) $sc3['current_impact'] === (int) $source_scoring_snapshot['current_impact'], 'T3 current impact copied');
rd_assert((int) $sc3['target_likelihood'] === (int) $source_scoring_snapshot['target_likelihood'], 'T3 target likelihood copied');
rd_assert((int) $sc3['target_impact'] === (int) $source_scoring_snapshot['target_impact'], 'T3 target impact copied');
rd_assert((float) $sc3['current_risk'] === (float) $source_scoring_snapshot['current_risk'], 'T3 current risk score consistent');
rd_assert((float) $sc3['target_risk'] === (float) $source_scoring_snapshot['target_risk'], 'T3 target risk score consistent');

// ── TEST 9: multiple duplicates -> distinct codes ───────────────────────────
$codes = [];
for ($i = 0; $i < 3; $i++) {
    $r = risk_duplicate_create([
        'source_risk_id' => 1045,
        'subject' => 'DUP_TEST9 ' . $i,
        'reference_id' => '',
        'assessment' => 'dup test 9',
        'notes' => '',
        'regulation' => (int) $s['regulation'],
        'control_number' => '',
        'location' => [],
        'source' => (int) $s['source'],
        'category' => (int) $s['category'],
        'team' => (int) $s['team'],
        'related_teams' => [],
        'technology' => [],
        'owner' => (int) $s['owner'],
        'additional_stakeholders' => [],
        'risk_catalog_mapping' => [],
        'threat_catalog_mapping' => [],
        'template_group_id' => '',
        'confidentiality_impact' => '',
        'integrity_impact' => '',
        'availability_impact' => '',
        'current_assessment' => 'reset',
        'target_assessment' => 'reset',
        'controls' => RISK_DUPLICATE_CTL_NONE,
        'assets_asset_groups' => [],
        'tags' => [],
    ]);
    rd_assert(!empty($r['success']), 'T9 dup #' . $i . ' succeeds');
    $cleanup[] = (int) $r['risk_id'];
    $codes[] = (string) $r['risk_code'];
}
rd_assert(count(array_unique($codes)) === 3, 'T9 three distinct risk codes: ' . implode(',', $codes));

// ── Authorization: unauthenticated / non-privileged must fail ───────────────
$_SESSION = ['uid' => 0, 'user' => ''];
$denied = risk_duplicate_create(['source_risk_id' => 1045]);
rd_assert(!empty($denied['success']) === false, 'T12 unauthenticated denied');

// ── Validation: empty subject / missing team must fail ──────────────────────
$_SESSION = ['uid' => 9, 'user' => 'admin'];
$bad = risk_duplicate_create([
    'source_risk_id' => 1045,
    'subject' => '',
    'assessment' => 'x',
    'team' => 0,
    'owner' => 0,
    'regulation' => (int) $s['regulation'],
    'source' => (int) $s['source'],
    'category' => (int) $s['category'],
    'current_assessment' => 'reset',
    'target_assessment' => 'reset',
    'controls' => RISK_DUPLICATE_CTL_NONE,
]);
rd_assert(!empty($bad['success']) === false, 'V1 invalid payload rejected');

// ── Source risk must remain unchanged ───────────────────────────────────────
$after = $db->query('SELECT * FROM risks WHERE id = 1045')->fetch(PDO::FETCH_ASSOC);
rd_assert($after === $source_snapshot, 'T24 source risk row unchanged');
$after_scoring = $db->query('SELECT * FROM risk_scoring WHERE id = 1045')->fetch(PDO::FETCH_ASSOC);
rd_assert($after_scoring === $source_scoring_snapshot, 'T24 source scoring unchanged');
$after_controls = $db->query('SELECT COUNT(*) FROM risk_control_effectiveness WHERE risk_id = 1045')->fetchColumn();
rd_assert((int) $after_controls === 0, 'T24 source controls unchanged');

fwrite(STDOUT, "\nALL DUPLICATE RISK TESTS PASSED\n");