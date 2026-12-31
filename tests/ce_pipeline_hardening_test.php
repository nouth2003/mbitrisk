<?php

declare(strict_types=1);

/**
 * Phase 4 Hardening — golden snapshot + contract tests.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_pipeline_hardening_test.php
 *
 * Snapshot update (requires review):
 *   CE_PIPELINE_UPDATE_SNAPSHOT=1 docker exec mbrisk-web php /var/www/simplerisk/tests/ce_pipeline_hardening_test.php
 */

$root = dirname(__DIR__);
require_once $root . '/includes/ce_pipeline.php';
require_once $root . '/includes/ce_compute_ce.php';

$failures = 0;
$snapshot_path = __DIR__ . '/fixtures/ce_pipeline_golden_snapshot.json';

function h_assert(bool $ok, string $msg): void
{
    global $failures;
    if ($ok) {
        echo "PASS {$msg}\n";

        return;
    }
    $failures++;
    echo "FAIL {$msg}\n";
}

function h_fixture_controls(): array
{
    return [
        'current' => [
            ['control_id' => 10, 'effectiveness_likelihood' => 0.40, 'effectiveness_impact' => 0.30, 'short_name' => 'Access Review', 'de_l' => 0.99],
            ['control_id' => 11, 'effectiveness_likelihood' => 0.20, 'effectiveness_impact' => 0.10, 'short_name' => 'Logging', 'de_i' => 1.0],
        ],
        'planned' => [
            ['control_id' => 10, 'effectiveness_likelihood' => 0.55, 'effectiveness_impact' => 0.45, 'short_name' => 'Access Review'],
            ['control_id' => 20, 'effectiveness_likelihood' => 0.50, 'effectiveness_impact' => 0.40, 'short_name' => 'MFA', 'de_l' => 0.0],
        ],
    ];
}

function h_normalize_snapshot(array $stages): array
{
    $norm_expl = static function (array $rows): array {
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'control_id' => (int) ($r['control_id'] ?? 0),
                'effectiveness' => round((float) ($r['effectiveness'] ?? 0), 4),
                'contribution' => round((float) ($r['contribution'] ?? 0), 4),
                'delta_contribution' => round((float) ($r['delta_contribution'] ?? 0), 4),
                'stage' => (string) ($r['stage'] ?? ''),
                'reason_code' => (string) ($r['reason_code'] ?? ''),
                'rank' => (int) ($r['rank'] ?? 0),
            ];
        }

        return $out;
    };

    return [
        'ce_pipeline_version' => CE_PIPELINE_VERSION,
        'ce_pipeline_mode' => CE_PIPELINE_MODE,
        'aggregation_method' => CE_PIPELINE_AGGREGATION,
        'CE_L_current' => round((float) $stages['CE_L_current'], 4),
        'CE_I_current' => round((float) $stages['CE_I_current'], 4),
        'CE_L_target' => round((float) $stages['CE_L_target'], 4),
        'CE_I_target' => round((float) $stages['CE_I_target'], 4),
        'meta_uses_de' => !empty($stages['meta']['uses_de']),
        'explanation_current' => $norm_expl((array) ($stages['current']['explanation'] ?? [])),
        'explanation_target' => $norm_expl((array) ($stages['target']['explanation'] ?? [])),
        'ce_pipeline_hash_current' => (string) ($stages['meta']['ce_pipeline_hash_current'] ?? ''),
        'ce_pipeline_hash_target' => (string) ($stages['meta']['ce_pipeline_hash_target'] ?? ''),
    ];
}

function h_snapshot_json(array $data): string
{
    return (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
}

function h_snapshot_json_pretty(array $data): string
{
    return (string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION) . "\n";
}

$fx = h_fixture_controls();
$stages = compute_ce_pipeline_stages($fx['current'], $fx['planned']);
$actual = h_normalize_snapshot($stages);

// H1 — Governance: legacy flag cannot re-enable engines
$GLOBALS['ce_allow_legacy_ce_modes'] = true;
$flag_threw = false;
try {
    compute_ce_pipeline(['controls' => $fx['current'], 'stage' => 'current']);
} catch (LogicException $e) {
    $flag_threw = str_contains($e->getMessage(), 'Legacy flag') || str_contains($e->getMessage(), 'Phase 4');
}
unset($GLOBALS['ce_allow_legacy_ce_modes']);
h_assert($flag_threw, 'H1 legacy flag permanently rejected');

$union_threw = false;
try {
    ce_compute_ce($fx['current'], 'likelihood', ['mode' => CE_COMPUTE_MODE_UNION]);
} catch (LogicException $e) {
    $union_threw = true;
}
h_assert($union_threw, 'H1 union mode throws');

$incr_threw = false;
try {
    ce_compute_ce($fx['planned'], 'likelihood', ['mode' => CE_COMPUTE_MODE_INCREMENTAL, 'current_controls' => $fx['current']]);
} catch (LogicException $e) {
    $incr_threw = true;
}
h_assert($incr_threw, 'H1 incremental mode throws');

$layered_threw = false;
try {
    ce_compute_ce_layered_total($fx['current'], $fx['planned'], 'likelihood', 0.4, false);
} catch (LogicException $e) {
    $layered_threw = true;
}
h_assert($layered_threw, 'H1 layered_total throws');

h_assert(CE_PIPELINE_MODE === 'phase4_unified', 'H1 CE_PIPELINE_MODE immutable');
h_assert(CE_PIPELINE_VERSION === 'phase4_unified', 'H1 CE_PIPELINE_VERSION');

// H2 — Contract: no DE at risk-level CE fields; naming + explain fields
h_assert($actual['meta_uses_de'] === false, 'H2 uses_de=false');
h_assert(isset($actual['CE_L_current'], $actual['CE_L_target']), 'H2 CE_L_current/target present');
h_assert($actual['explanation_target'] !== [], 'H2 target explanation non-empty');
$first = $actual['explanation_target'][0];
h_assert(isset($first['delta_contribution'], $first['reason_code'], $first['stage'], $first['rank']), 'H2 AI explain fields');
h_assert($first['stage'] === 'target', 'H2 stage=target');
h_assert(in_array($first['reason_code'], [
    CE_PIPELINE_REASON_LOW_EFFECTIVENESS,
    CE_PIPELINE_REASON_HIGH_IMPACT,
    CE_PIPELINE_REASON_MISSING_CONTROL,
    CE_PIPELINE_REASON_IMPROVEMENT,
], true), 'H2 reason_code enum');
h_assert($actual['ce_pipeline_hash_current'] !== '', 'H2 pipeline hash current');
h_assert($actual['ce_pipeline_hash_target'] !== '', 'H2 pipeline hash target');

// DE change must not alter snapshot CE
$fx_de = $fx;
$fx_de['planned'][0]['de_l'] = 1.0;
$fx_de['planned'][1]['de_i'] = 1.0;
$stages_de = compute_ce_pipeline_stages($fx_de['current'], $fx_de['planned']);
h_assert(
    abs((float) $stages_de['CE_L_target'] - (float) $stages['CE_L_target']) < 1e-9
    && abs((float) $stages_de['CE_I_target'] - (float) $stages['CE_I_target']) < 1e-9,
    'H2 DE ignored for Target CE'
);

// Forbidden legacy keys in stages package
$json = json_encode($stages);
h_assert($json !== false && !preg_match('/"ce_percent"|"ce_target_percent"|"de_current"|"DE ×/', $json), 'H2 no legacy percent/DE risk keys in stages JSON');

// H3 — Golden snapshot
if (!is_dir(dirname($snapshot_path))) {
    mkdir(dirname($snapshot_path), 0775, true);
}
if (!empty(getenv('CE_PIPELINE_UPDATE_SNAPSHOT')) || !is_file($snapshot_path)) {
    file_put_contents($snapshot_path, h_snapshot_json_pretty($actual));
    echo "SNAPSHOT written to {$snapshot_path}\n";
}
$expected = json_decode((string) file_get_contents($snapshot_path), true);
h_assert(is_array($expected), 'H3 snapshot loaded');
h_assert(h_snapshot_json($expected) === h_snapshot_json($actual), 'H3 golden snapshot matches (ranks/contributions/CE)');

if (is_array($expected) && h_snapshot_json($expected) !== h_snapshot_json($actual)) {
    echo "EXPECTED:\n" . json_encode($expected, JSON_PRETTY_PRINT) . "\n";
    echo "ACTUAL:\n" . json_encode($actual, JSON_PRETTY_PRINT) . "\n";
}

// Guard helper
$guarded = ce_pipeline_guard_scores([
    'policy' => ['ce_pipeline_version' => CE_PIPELINE_VERSION],
]);
h_assert(($guarded['policy']['ce_pipeline_version'] ?? '') === CE_PIPELINE_VERSION, 'H3 guard accepts phase4');

$mismatch_threw = false;
try {
    ce_pipeline_guard_scores(['policy' => ['ce_pipeline_version' => 'phase3']]);
} catch (LogicException $e) {
    $mismatch_threw = true;
}
h_assert($mismatch_threw, 'H3 guard rejects version mismatch');

echo $failures === 0 ? "\nAll Phase 4 hardening tests passed.\n" : "\n{$failures} hardening test(s) failed.\n";
exit($failures === 0 ? 0 : 1);
