<?php

declare(strict_types=1);

/**
 * Phase 1 SSOT BASELINE CONTRACT (LOCKED) — mandatory release gate.
 *
 * Regression contract — MUST NOT break. Invoked by scripts/risk_ssot_release_gate.php
 * and CI before every release. Any failure blocks deployment.
 *
 * API truths:
 *   get_risk_scores(int $display_risk_id)           — display risk ID (risk_get_display_id())
 *   risk_calculation_persist_risks_score_cache(...) — internal risks.id ONLY (no id conversion)
 *   Cache: current_risk_cached, target_risk_cached, score_last_calculated_at, risk_calculation_version
 *
 * Run:
 *   php scripts/risk_ssot_release_gate.php
 *   docker exec mbrisk-web php /var/www/simplerisk/scripts/risk_ssot_release_gate.php
 */

if (!defined('IN_SIMPLERISK')) {
    define('IN_SIMPLERISK', true);
}

$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/risk_calculation.php';
require_once $root . '/includes/ce_risk_scoring.php';
require_once $root . '/includes/risk_li_audit.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
$_SESSION['uid'] = 1;
$_SESSION['user'] = 'ssot_full_lifecycle_test';

$fixture_internal = 0;
$fixture_display = 0;
$part_results = [];
$current_part = '';
$current_part_failures = 0;

function ssot_fl_frac_to_discrete(float $fraction): int
{
    return max(1, min(5, (int) round($fraction * 5)));
}

function ssot_fl_expected_score(int $l, int $i): float
{
    return (float) calculateRisk($l, $i);
}

function ssot_fl_begin_part(string $label): void
{
    global $current_part, $current_part_failures;
    $current_part = $label;
    $current_part_failures = 0;
}

function ssot_fl_assert(bool $cond, string $detail = ''): void
{
    global $current_part_failures;
    if (!$cond) {
        $current_part_failures++;
        if ($detail !== '') {
            echo "  ! {$detail}" . PHP_EOL;
        }
    }
}

function ssot_fl_end_part(): void
{
    global $part_results, $current_part, $current_part_failures;
    $ok = $current_part_failures === 0;
    $part_results[$current_part] = $ok;
    echo ($ok ? '[PASS]' : '[FAIL]') . ' ' . $current_part . PHP_EOL;
}

/**
 * Part K — codebase contract (K1–K4).
 */
function ssot_fl_scan_codebase_contract(string $root): void
{
    $scan_files = [
        'includes/display.php',
        'includes/reporting.php',
        'includes/api.php',
        'reports/dynamic_risk_report.php',
    ];

    // K1 — forbidden legacy scoring in contract surfaces.
    foreach ($scan_files as $rel) {
        $path = $root . '/' . $rel;
        if (!is_file($path)) {
            ssot_fl_assert(false, "K1: {$rel} missing");

            continue;
        }
        $src = (string) file_get_contents($path);
        ssot_fl_assert(
            strpos($src, 'calculate_risk_score(') === false,
            "K1: {$rel} — NO calculate_risk_score()"
        );
    }

    // K2 — display layer must call get_risk_scores() directly.
    $display_path = $root . '/includes/display.php';
    if (is_file($display_path)) {
        $display_src = (string) file_get_contents($display_path);
        ssot_fl_assert(
            strpos($display_src, 'get_risk_scores(') !== false,
            'K2: display.php MUST call get_risk_scores()'
        );
    }

    // K3 — reporting/API chain-of-trust (no alternate scoring logic).
    foreach (['includes/reporting.php', 'includes/api.php'] as $rel) {
        $path = $root . '/' . $rel;
        if (!is_file($path)) {
            continue;
        }
        $src = (string) file_get_contents($path);
        $uses_ssot_chain = strpos($src, 'risk_calculation_datatable_score_values(') !== false
            || strpos($src, 'risk_calculation_prefetch_ssot_bulk(') !== false
            || strpos($src, 'get_risk_scores(') !== false;
        ssot_fl_assert($uses_ssot_chain, "K3: {$rel} uses SSOT helper chain");
        ssot_fl_assert(
            strpos($src, 'calculate_risk_score(') === false,
            "K3: {$rel} — no alternative scoring logic"
        );
    }

    $calc_path = $root . '/includes/risk_calculation.php';
    if (is_file($calc_path)) {
        $calc_src = (string) file_get_contents($calc_path);
        ssot_fl_assert(
            strpos($calc_src, 'function risk_calculation_ssot_leg_scores') !== false
            && strpos($calc_src, 'get_risk_scores($display_risk_id)') !== false,
            'K3: ssot_leg_scores → get_risk_scores chain intact'
        );
        ssot_fl_assert(
            strpos($calc_src, 'function risk_calculation_datatable_score_values') !== false
            && strpos($calc_src, 'risk_calculation_ssot_leg_scores(') !== false,
            'K3: datatable_score_values → ssot_leg_scores chain intact'
        );
    }

    // K4 — dynamic report delegates; must not compute scores locally.
    $dynamic_path = $root . '/reports/dynamic_risk_report.php';
    if (is_file($dynamic_path)) {
        $dynamic_src = (string) file_get_contents($dynamic_path);
        ssot_fl_assert(
            strpos($dynamic_src, 'reporting.php') !== false,
            'K4: dynamic_risk_report.php delegates via reporting.php'
        );
        ssot_fl_assert(
            strpos($dynamic_src, 'get_risk_scores(') === false,
            'K4: dynamic_risk_report.php MUST NOT call get_risk_scores()'
        );
        ssot_fl_assert(
            strpos($dynamic_src, 'risk_calculation_datatable_score_values(') === false,
            'K4: dynamic_risk_report.php MUST NOT compute scores'
        );
    }
}

/**
 * Part I — scan persist_risks_score_cache for forbidden display-id offset logic.
 */
function ssot_fl_assert_persist_internal_id_only(): void
{
    $rf = new ReflectionFunction('risk_calculation_persist_risks_score_cache');
    $lines = file($rf->getFileName(), FILE_IGNORE_NEW_LINES);
    if ($lines === false) {
        ssot_fl_assert(false, 'cannot read risk_calculation.php for persist contract');

        return;
    }
    $body = implode("\n", array_slice($lines, $rf->getStartLine() - 1, $rf->getEndLine() - $rf->getStartLine() + 1));
    // Static guard: persist layer must not embed raw display-offset literals (boundaries use risk_id_helper).
    ssot_fl_assert(
        strpos($body, '>= 1000') === false && strpos($body, '- 1000') === false,
        'persist_risks_score_cache: no raw display-offset literals in persist path'
    );
    ssot_fl_assert(
        strpos($body, ':id') !== false && strpos($body, '$internal_risk_id') !== false,
        'persist_risks_score_cache: binds WHERE id to internal_risk_id'
    );
}

/**
 * @return array{internal: int, display: int}
 */
function ssot_fl_create_li_only(array $legs): array
{
    $db = db_open();
    $subject = 'SSOT Lifecycle ' . bin2hex(random_bytes(6));

    $risk_cols = [
        'status', 'subject', 'reference_id', 'regulation', 'control_number', 'source', 'category', 'owner',
        'assessment', 'notes', 'risk_catalog_mapping', 'threat_catalog_mapping', 'team_id', 'center_id',
        'project_id', 'submitted_by', 'submission_date', 'last_update', 'template_group_id',
    ];
    $risk_vals = [
        ':status' => 'New',
        ':subject' => $subject,
        ':reference_id' => '',
        ':regulation' => 0,
        ':control_number' => '',
        ':source' => 0,
        ':category' => 0,
        ':owner' => 0,
        ':assessment' => '',
        ':notes' => '',
        ':risk_catalog_mapping' => '',
        ':threat_catalog_mapping' => '',
        ':team_id' => 0,
        ':center_id' => 0,
        ':project_id' => 0,
        ':submitted_by' => 1,
        ':submission_date' => date('Y-m-d H:i:s'),
        ':last_update' => date('Y-m-d H:i:s'),
        ':template_group_id' => 0,
    ];

    if (field_exists_in_table('risk_mode', 'risks')) {
        $risk_cols[] = 'risk_mode';
        $risk_vals[':risk_mode'] = RISK_MODE_RISK_BASED;
    }
    if (field_exists_in_table('calculation_method', 'risks')) {
        $risk_cols[] = 'calculation_method';
        $risk_vals[':calculation_method'] = RISK_CALC_METHOD_LI_BASED;
    }

    $placeholders = array_map(static fn ($c) => ':' . $c, $risk_cols);
    $sql = 'INSERT INTO risks (`' . implode('`, `', $risk_cols) . '`) VALUES (' . implode(', ', $placeholders) . ')';
    $stmt = $db->prepare($sql);
    foreach ($risk_vals as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $stmt->execute();
    $internal = (int) $db->lastInsertId();

    $stmt = $db->prepare(
        'INSERT INTO risk_scoring (
            id, scoring_method, calculated_risk,
            CLASSIC_likelihood, CLASSIC_impact,
            current_likelihood, current_impact,
            target_likelihood, target_impact
         ) VALUES (
            :id, 1, 0,
            :classic_l, :classic_i,
            :current_l, :current_i,
            :target_l, :target_i
         )'
    );
    $stmt->bindValue(':id', $internal, PDO::PARAM_INT);
    foreach (['classic_l', 'classic_i', 'current_l', 'current_i', 'target_l', 'target_i'] as $key) {
        $stmt->bindValue(':' . $key, $legs[$key], PDO::PARAM_INT);
    }
    $stmt->execute();
    db_close($db);

    return ['internal' => $internal, 'display' => risk_get_display_id((int) $internal)];
}

function ssot_fl_fetch_scoring_row(int $internal): array
{
    $db = db_open();
    $stmt = $db->prepare('SELECT * FROM risk_scoring WHERE id = :id LIMIT 1');
    $stmt->bindValue(':id', $internal, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    db_close($db);

    return $row;
}

function ssot_fl_fetch_risks_cache(int $internal): array
{
    if (!field_exists_in_table('current_risk_cached', 'risks')) {
        return [];
    }
    $db = db_open();
    $stmt = $db->prepare(
        'SELECT current_risk_cached, target_risk_cached, score_last_calculated_at, risk_calculation_version
         FROM risks WHERE id = :id LIMIT 1'
    );
    $stmt->bindValue(':id', $internal, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    db_close($db);

    return $row;
}

function ssot_fl_count_audit_rows(int $internal): int
{
    if (!risk_li_audit_schema_ready()) {
        return 0;
    }
    $db = db_open();
    $stmt = $db->prepare('SELECT COUNT(*) FROM risk_li_audit_log WHERE risk_id = :id');
    $stmt->bindValue(':id', $internal, PDO::PARAM_INT);
    $stmt->execute();
    $count = (int) $stmt->fetchColumn();
    db_close($db);

    return $count;
}

function ssot_fl_update_current_legs(int $internal, int $l, int $i): void
{
    $db = db_open();
    $stmt = $db->prepare(
        'UPDATE risk_scoring SET current_likelihood = :l, current_impact = :i WHERE id = :id'
    );
    $stmt->bindValue(':id', $internal, PDO::PARAM_INT);
    $stmt->bindValue(':l', $l, PDO::PARAM_INT);
    $stmt->bindValue(':i', $i, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);
}

function ssot_fl_cleanup(int $internal): void
{
    if ($internal <= 0) {
        return;
    }
    $db = db_open();
    if (risk_li_audit_schema_ready()) {
        $stmt = $db->prepare('DELETE FROM risk_li_audit_log WHERE risk_id = :id');
        $stmt->bindValue(':id', $internal, PDO::PARAM_INT);
        $stmt->execute();
    }
    $stmt = $db->prepare('DELETE FROM risk_scoring WHERE id = :id');
    $stmt->bindValue(':id', $internal, PDO::PARAM_INT);
    $stmt->execute();
    $stmt = $db->prepare('DELETE FROM risks WHERE id = :id');
    $stmt->bindValue(':id', $internal, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);
}

// Leg mapping: 0.7 → 4, 0.5 → 3, 0.3 → 2
$classic_l = ssot_fl_frac_to_discrete(0.7);
$classic_i = ssot_fl_frac_to_discrete(0.7);
$current_l_initial = ssot_fl_frac_to_discrete(0.7);
$current_i_initial = ssot_fl_frac_to_discrete(0.7);
$current_l_updated = ssot_fl_frac_to_discrete(0.5);
$current_i_updated = ssot_fl_frac_to_discrete(0.5);
$target_l = ssot_fl_frac_to_discrete(0.3);
$target_i = ssot_fl_frac_to_discrete(0.3);

$initial_legs = [
    'classic_l' => $classic_l,
    'classic_i' => $classic_i,
    'current_l' => $current_l_initial,
    'current_i' => $current_i_initial,
    'target_l' => $target_l,
    'target_i' => $target_i,
];

echo "=== Phase 1 SSOT RELEASE GATE (Contract A–K) ===\n\n";

// -------------------------------------------------------------------------
// A — Risk Creation (L/I Only)
// -------------------------------------------------------------------------
ssot_fl_begin_part('A — Risk creation');

$fixture = ssot_fl_create_li_only($initial_legs);
$fixture_internal = $fixture['internal'];
$fixture_display = $fixture['display'];

register_shutdown_function(static function (): void {
    global $fixture_internal;
    ssot_fl_cleanup($fixture_internal);
});

$scoring_a = ssot_fl_fetch_scoring_row($fixture_internal);
ssot_fl_assert($fixture_internal > 0, 'risk exists');
ssot_fl_assert(
    (int) ($scoring_a['CLASSIC_likelihood'] ?? 0) === $classic_l
    && (int) ($scoring_a['CLASSIC_impact'] ?? 0) === $classic_i,
    'only inherent L/I stored (4×4 from 0.7)'
);
ssot_fl_assert((int) ($scoring_a['calculated_risk'] ?? -1) === 0, 'no score authority on create');
if (field_exists_in_table('current_risk', 'risk_scoring')) {
    $stored = $scoring_a['current_risk'] ?? null;
    ssot_fl_assert(
        $stored === null || $stored === '' || (float) $stored === 0.0,
        'current_risk not stored on create'
    );
}
if (field_exists_in_table('residual_risk_new', 'risk_scoring')) {
    $stored = $scoring_a['residual_risk_new'] ?? null;
    ssot_fl_assert(
        $stored === null || $stored === '' || (float) $stored === 0.0,
        'target/residual score not stored on create'
    );
}

ssot_fl_end_part();

// -------------------------------------------------------------------------
// B — SSOT Calculation
// -------------------------------------------------------------------------
ssot_fl_begin_part('B — SSOT scoring');

$scores_b = get_risk_scores($fixture_display);
$expected_inherent = ssot_fl_expected_score($classic_l, $classic_i);
$expected_current_initial = ssot_fl_expected_score($current_l_initial, $current_i_initial);
$expected_target = ssot_fl_expected_score($target_l, $target_i);

ssot_fl_assert(is_array($scores_b), 'get_risk_scores(display_id) returns payload');
if (is_array($scores_b)) {
    ssot_fl_assert(
        abs((float) ($scores_b['inherent']['score'] ?? -1) - $expected_inherent) < 0.01,
        "inherent {$classic_l}×{$classic_i} = {$expected_inherent}"
    );
    ssot_fl_assert(
        abs((float) ($scores_b['current']['score'] ?? -1) - $expected_current_initial) < 0.01,
        "current {$current_l_initial}×{$current_i_initial} = {$expected_current_initial}"
    );
    ssot_fl_assert(
        abs((float) ($scores_b['target']['score'] ?? -1) - $expected_target) < 0.01,
        "target {$target_l}×{$target_i} = {$expected_target}"
    );
    ssot_fl_assert(
        (int) ($scoring_a['calculated_risk'] ?? 0) === 0,
        'scores computed dynamically — no DB score dependency'
    );
}

ssot_fl_end_part();

// -------------------------------------------------------------------------
// C — Cache Persistence
// -------------------------------------------------------------------------
ssot_fl_begin_part('C — Cache persistence');

ssot_fl_assert_persist_internal_id_only();

$scores_for_cache = is_array($scores_b) ? $scores_b : get_risk_scores($fixture_display);
$persist_c = risk_calculation_persist_risks_score_cache($fixture_internal, $scores_for_cache);
$cache_c = ssot_fl_fetch_risks_cache($fixture_internal);

ssot_fl_assert($persist_c, 'persist(internal_id, scores) succeeded');
if ($cache_c !== []) {
    ssot_fl_assert(
        abs((float) ($cache_c['current_risk_cached'] ?? -1) - $expected_current_initial) < 0.01,
        'current_risk_cached populated'
    );
    ssot_fl_assert(
        abs((float) ($cache_c['target_risk_cached'] ?? -1) - $expected_target) < 0.01,
        'target_risk_cached populated (not residual_risk_cached)'
    );
    ssot_fl_assert($cache_c['score_last_calculated_at'] !== null, 'score_last_calculated_at updated');
    ssot_fl_assert(
        ($cache_c['risk_calculation_version'] ?? '') === RISK_CALCULATION_VERSION,
        'risk_calculation_version stored'
    );
}

ssot_fl_end_part();

// -------------------------------------------------------------------------
// D — Current L/I Change
// -------------------------------------------------------------------------
ssot_fl_begin_part('D — L/I recalculation');

$before_d = risk_li_audit_fetch_legs($fixture_internal);
ssot_fl_update_current_legs($fixture_internal, $current_l_updated, $current_i_updated);
$after_d = risk_li_audit_fetch_legs($fixture_internal);

if (function_exists('risk_li_audit_log_legs_delta')) {
    risk_li_audit_log_legs_delta($fixture_internal, $before_d, $after_d, 1);
}

risk_calculation_invalidate_score_cache($fixture_display);
$scores_d = get_risk_scores($fixture_display);
$expected_current_updated = ssot_fl_expected_score($current_l_updated, $current_i_updated);

ssot_fl_assert(is_array($scores_d), 'get_risk_scores after L/I mutation');
if (is_array($scores_d)) {
    ssot_fl_assert(
        abs((float) ($scores_d['current']['score'] ?? -1) - $expected_current_updated) < 0.01,
        "recalculated current {$current_l_updated}×{$current_i_updated} = {$expected_current_updated}"
    );
    ssot_fl_assert(
        abs((float) ($scores_d['current']['score'] ?? 0) - $expected_current_initial) > 0.01,
        'current score differs from Part B'
    );
}

ssot_fl_end_part();

// -------------------------------------------------------------------------
// E — Cache Refresh
// -------------------------------------------------------------------------
ssot_fl_begin_part('E — Cache refresh');

$cache_before_e = ssot_fl_fetch_risks_cache($fixture_internal);
usleep(1_100_000);
$persist_e = risk_calculation_persist_risks_score_cache($fixture_internal, $scores_d);
$cache_e = ssot_fl_fetch_risks_cache($fixture_internal);

ssot_fl_assert($persist_e, 're-persist succeeded');
if ($cache_e !== []) {
    ssot_fl_assert(
        abs((float) ($cache_e['current_risk_cached'] ?? -1) - $expected_current_updated) < 0.01,
        'cache reflects new score'
    );
    ssot_fl_assert($cache_e['score_last_calculated_at'] !== null, 'timestamp present');
    if (($cache_before_e['score_last_calculated_at'] ?? null) !== null) {
        ssot_fl_assert(
            (string) $cache_e['score_last_calculated_at'] >= (string) $cache_before_e['score_last_calculated_at'],
            'score_last_calculated_at refreshed'
        );
    }
}

ssot_fl_end_part();

// -------------------------------------------------------------------------
// F — Audit Trail Integrity
// -------------------------------------------------------------------------
ssot_fl_begin_part('F — Audit integrity');

$legs_f = risk_li_audit_fetch_legs($fixture_internal);
$db_legs = ssot_fl_fetch_scoring_row($fixture_internal);

ssot_fl_assert(risk_li_audit_schema_ready(), 'risk_li_audit_log table exists');
ssot_fl_assert(
    $legs_f['classic_likelihood'] !== null && $legs_f['classic_impact'] !== null,
    'inherent L/I present (NOT NULL)'
);
ssot_fl_assert(
    $legs_f['current_likelihood'] !== null && $legs_f['current_impact'] !== null,
    'current L/I present after mutation'
);
ssot_fl_assert(
    (int) $legs_f['classic_likelihood'] === (int) ($db_legs['CLASSIC_likelihood'] ?? -1),
    'CLASSIC_likelihood → classic_likelihood mapping'
);
ssot_fl_assert(
    (int) $legs_f['classic_impact'] === (int) ($db_legs['CLASSIC_impact'] ?? -1),
    'CLASSIC_impact → classic_impact mapping'
);
ssot_fl_assert(
    (int) $legs_f['current_likelihood'] === $current_l_updated
    && (int) $legs_f['current_impact'] === $current_i_updated,
    'current L/I delta reflected in fetch_legs'
);

$audit_before_classic = ssot_fl_count_audit_rows($fixture_internal);
$new_classic_i = ssot_fl_frac_to_discrete(0.9);
update_classic_score($fixture_display, $classic_l, $new_classic_i);
$audit_after_classic = ssot_fl_count_audit_rows($fixture_internal);

ssot_fl_assert($audit_after_classic > $audit_before_classic, 'current L/I change logged to audit table');

$db = db_open();
$stmt = $db->prepare(
    'SELECT old_likelihood, new_likelihood, old_impact, new_impact
     FROM risk_li_audit_log WHERE risk_id = :id ORDER BY id DESC LIMIT 1'
);
$stmt->bindValue(':id', $fixture_internal, PDO::PARAM_INT);
$stmt->execute();
$last_audit = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
db_close($db);

ssot_fl_assert(
    isset($last_audit['old_impact'], $last_audit['new_impact'])
    && (int) $last_audit['old_impact'] !== (int) $last_audit['new_impact'],
    'audit row contains L/I delta'
);
ssot_fl_assert(
    (int) ($last_audit['new_impact'] ?? 0) === $new_classic_i,
    'audit captures new inherent impact'
);

ssot_fl_end_part();

// -------------------------------------------------------------------------
// G — Version Invalidation
// -------------------------------------------------------------------------
ssot_fl_begin_part('G — Version invalidation');

if (field_exists_in_table('risk_calculation_version', 'risks')) {
    $db = db_open();
    $stmt = $db->prepare(
        "UPDATE risks SET risk_calculation_version = 'v0_legacy', current_risk_cached = 999, target_risk_cached = 888 WHERE id = :id"
    );
    $stmt->bindValue(':id', $fixture_internal, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);

    risk_calculation_version_guard($fixture_display);
    $scores_g = get_risk_scores($fixture_display);

    ssot_fl_assert(is_array($scores_g), 'get_risk_scores after version bump');
    if (is_array($scores_g)) {
        ssot_fl_assert(
            abs((float) ($scores_g['current']['score'] ?? -1) - $expected_current_updated) < 0.01,
            'cache ignored — fresh SSOT calculation'
        );
        ssot_fl_assert(
            abs((float) ($scores_g['current']['score'] ?? 0) - 999.0) > 0.01,
            'poisoned current_risk_cached not used as source of truth'
        );
    }

    risk_calculation_refresh_after_li_update($fixture_display);
    $cache_g = ssot_fl_fetch_risks_cache($fixture_internal);
    ssot_fl_assert(
        ($cache_g['risk_calculation_version'] ?? '') === RISK_CALCULATION_VERSION,
        'persist required to realign version'
    );
    ssot_fl_assert(
        abs((float) ($cache_g['current_risk_cached'] ?? -1) - $expected_current_updated) < 0.01,
        'cache realigned with SSOT after refresh'
    );
} else {
    ssot_fl_assert(false, 'risk_calculation_version column missing');
}

ssot_fl_end_part();

// -------------------------------------------------------------------------
// H — Import Protection
// -------------------------------------------------------------------------
ssot_fl_begin_part('H — Import hardening');

$import_row = [
    'current_risk' => 999,
    'target_risk' => 999,
];
$rejected = risk_calculation_strip_import_score_injection($import_row);

ssot_fl_assert(!array_key_exists('current_risk', $import_row), 'current_risk removed');
ssot_fl_assert(!array_key_exists('target_risk', $import_row), 'target_risk removed');
ssot_fl_assert(in_array('current_risk', $rejected, true), 'current_risk injection flagged');
ssot_fl_assert(in_array('target_risk', $rejected, true), 'target_risk injection flagged');

$null_row = ['current_risk' => null, 'target_risk' => null, 'calculated_risk' => null];
risk_calculation_strip_import_score_injection($null_row);
ssot_fl_assert(!array_key_exists('current_risk', $null_row), 'null current_risk key removed');
ssot_fl_assert(!array_key_exists('target_risk', $null_row), 'null target_risk key removed');
ssot_fl_assert(!array_key_exists('calculated_risk', $null_row), 'null calculated_risk key removed');

ssot_fl_end_part();

// -------------------------------------------------------------------------
// I — display vs internal ID regression
// -------------------------------------------------------------------------
ssot_fl_begin_part('I — ID correctness');

ssot_fl_assert($fixture_internal > 1000, "fixture internal_id={$fixture_internal} > 1000");

$scores_i = get_risk_scores($fixture_display);
ssot_fl_assert(is_array($scores_i), 'SSOT scores for ID regression');

$db = db_open();
$stmt = $db->prepare('UPDATE risks SET current_risk_cached = 1 WHERE id = :id');
$stmt->bindValue(':id', $fixture_internal, PDO::PARAM_INT);
$stmt->execute();
db_close($db);

$persist_i = risk_calculation_persist_risks_score_cache($fixture_internal, $scores_i);
$cache_i = ssot_fl_fetch_risks_cache($fixture_internal);

ssot_fl_assert($persist_i, "persist({$fixture_internal}, scores) succeeded");
if (is_array($scores_i) && $cache_i !== []) {
    ssot_fl_assert(
        abs((float) ($cache_i['current_risk_cached'] ?? -1) - (float) ($scores_i['current']['score'] ?? -1)) < 0.01,
        'correct row updated — no display-id offset'
    );
}

// Regression: large internal ids must not be treated as display IDs (risk_parse_input_id()).
$regression_internal = 5380;
$db = db_open();
$stmt = $db->prepare('SELECT id FROM risks WHERE id = :id LIMIT 1');
$stmt->bindValue(':id', $regression_internal, PDO::PARAM_INT);
$stmt->execute();
$regression_exists = (bool) $stmt->fetchColumn();
if ($regression_exists) {
    $stmt = $db->prepare('UPDATE risks SET current_risk_cached = 555 WHERE id = :id');
    $stmt->bindValue(':id', $regression_internal, PDO::PARAM_INT);
    $stmt->execute();
    $regression_display = risk_get_display_id((int) $regression_internal);
    $regression_scores = get_risk_scores($regression_display);
    if (is_array($regression_scores)) {
        risk_calculation_persist_risks_score_cache($regression_internal, $regression_scores);
        $stmt = $db->prepare('SELECT current_risk_cached FROM risks WHERE id = :id LIMIT 1');
        $stmt->bindValue(':id', $regression_internal, PDO::PARAM_INT);
        $stmt->execute();
        $regression_cached = $stmt->fetchColumn();
        ssot_fl_assert(
            abs((float) $regression_cached - (float) ($regression_scores['current']['score'] ?? -1)) < 0.01,
            'regression id 5380: persist uses internal id directly'
        );
    }
}
db_close($db);

ssot_fl_end_part();

// -------------------------------------------------------------------------
// J — CLI Audit Consistency
// -------------------------------------------------------------------------
ssot_fl_begin_part('J — Audit consistency');

risk_calculation_refresh_after_li_update($fixture_display);

$stored_j = ssot_fl_fetch_scoring_row($fixture_internal);
$fixture_check = compare_scores_consistency($fixture_display, [
    'inherent' => $stored_j['calculated_risk'] ?? null,
    'current' => $stored_j['current_risk'] ?? null,
    'target' => $stored_j['residual_risk_new'] ?? null,
]);
ssot_fl_assert($fixture_check['ok'], 'fixture: SSOT matches persisted risk_scoring columns');

$cache_j = ssot_fl_fetch_risks_cache($fixture_internal);
$scores_j = get_risk_scores($fixture_display);
if ($cache_j !== [] && is_array($scores_j)) {
    ssot_fl_assert(
        abs((float) ($cache_j['current_risk_cached'] ?? -1) - (float) ($scores_j['current']['score'] ?? -1)) < 0.01,
        'no drift: SSOT vs current_risk_cached'
    );
    ssot_fl_assert(
        abs((float) ($cache_j['target_risk_cached'] ?? -1) - (float) ($scores_j['target']['score'] ?? -1)) < 0.01,
        'no drift: SSOT vs target_risk_cached'
    );
}

$audit_script = $root . '/scripts/risk_ssot_audit.php';
$audit_cmd = 'php ' . escapeshellarg($audit_script) . ' --limit=10 2>&1';
$audit_output = [];
$audit_exit = 0;
exec($audit_cmd, $audit_output, $audit_exit);
$audit_text = implode("\n", $audit_output);

ssot_fl_assert($audit_exit === 0, 'CLI audit exit 0');
ssot_fl_assert(
    preg_match('/mismatches=0\b/', $audit_text) === 1,
    'CLI audit: 0 mismatches (' . trim($audit_text) . ')'
);

ssot_fl_end_part();

// -------------------------------------------------------------------------
// K — Codebase Contract Scan
// -------------------------------------------------------------------------
ssot_fl_begin_part('K — Codebase contract');

ssot_fl_scan_codebase_contract($root);

ssot_fl_end_part();

// -------------------------------------------------------------------------
// Summary
// -------------------------------------------------------------------------
echo "\n";
$failed_parts = array_filter($part_results, static fn (bool $ok): bool => !$ok);
if ($failed_parts === []) {
    echo "FINAL RESULT: ALL TESTS PASSED\n";
    exit(0);
}

echo "ARCHITECTURE REGRESSION DETECTED\n";
echo "RELEASE BLOCKED\n";
foreach (array_keys($failed_parts) as $label) {
    echo "[FAIL] {$label}\n";
}
exit(1);
