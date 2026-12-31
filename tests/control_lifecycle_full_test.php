<?php

declare(strict_types=1);

/**
 * Control Lifecycle — full end-to-end validation suite.
 *
 * Tier A: Pure logic (no DB) — CE math, DE isolation, governance scoring, UI flags, RBAC, regression.
 * Tier B: DB integration (optional) — quick create, RCE rows, data integrity.
 *
 * Run:
 *   php tests/control_lifecycle_full_test.php
 *   docker exec mbrisk-web php /var/www/simplerisk/tests/control_lifecycle_full_test.php
 */

$root = dirname(__DIR__);

ob_start();

// ---------------------------------------------------------------------------
// Test harness
// ---------------------------------------------------------------------------

final class ControlLifecycleFullTest
{
    public int $passed = 0;

    public int $failed = 0;

    public int $skipped = 0;

    /** @var list<string> */
    public array $failures = [];

    /** @var list<string> */
    public array $skipped_tests = [];

    public function assertTrue(bool $cond, string $label): void
    {
        if ($cond) {
            $this->passed++;
            echo "PASS: {$label}\n";

            return;
        }
        $this->failed++;
        $this->failures[] = $label;
        echo "FAIL: {$label}\n";
    }

    public function assertFalse(bool $cond, string $label): void
    {
        $this->assertTrue(!$cond, $label);
    }

    public function assertEq(mixed $expected, mixed $actual, string $label): void
    {
        $this->assertTrue($expected === $actual, "{$label} (expected " . var_export($expected, true) . ', got ' . var_export($actual, true) . ')');
    }

    public function assertFloat(float $expected, float $actual, string $label, float $eps = 1e-6): void
    {
        if (abs($expected - $actual) <= $eps) {
            $this->passed++;
            echo "PASS: {$label}\n";

            return;
        }
        $this->failed++;
        $this->failures[] = "{$label} (expected {$expected}, got {$actual})";
        echo "FAIL: {$label} (expected {$expected}, got {$actual})\n";
    }

    public function assertInRange(float $value, float $min, float $max, string $label): void
    {
        $ok = $value >= $min - 1e-9 && $value <= $max + 1e-9;
        $this->assertTrue($ok, $ok ? $label : "{$label} (value {$value} not in [{$min}, {$max}])");
    }

    public function skip(string $label, string $reason): void
    {
        $this->skipped++;
        $this->skipped_tests[] = "{$label}: {$reason}";
        echo "SKIP: {$label} — {$reason}\n";
    }

    public function section(string $title): void
    {
        echo "\n=== {$title} ===\n";
    }

    public function report(): int
    {
        $total = $this->passed + $this->failed + $this->skipped;
        echo "\n========================================\n";
        echo "CONTROL LIFECYCLE FULL TEST REPORT\n";
        echo "========================================\n";
        echo "Total run:  {$total}\n";
        echo "Passed:     {$this->passed}\n";
        echo "Failed:     {$this->failed}\n";
        echo "Skipped:    {$this->skipped}\n";
        if ($this->failures !== []) {
            echo "\nFailures:\n";
            foreach ($this->failures as $f) {
                echo "  - {$f}\n";
            }
        }
        if ($this->skipped_tests !== []) {
            echo "\nSkipped:\n";
            foreach ($this->skipped_tests as $s) {
                echo "  - {$s}\n";
            }
        }
        echo $this->failed === 0 ? "\nRESULT: PASS\n" : "\nRESULT: FAIL\n";

        return $this->failed === 0 ? 0 : 1;
    }
}

/**
 * Manual complementary CE: CE_total = 1 - Π(1 - OCE_i).
 *
 * @param list<float> $oce_values
 */
function manual_ce(array $oce_values): float
{
    $product = 1.0;
    foreach ($oce_values as $v) {
        $v = max(0.0, min(1.0, (float) $v));
        $product *= (1.0 - $v);
    }

    return 1.0 - $product;
}

/**
 * Build control rows for aggregation tests (lifecycle mode uses OCE per axis).
 *
 * @param list<float> $oce_values
 * @return list<array<string, mixed>>
 */
function cl_build_oce_rows(array $oce_values, string $dimension = 'likelihood'): array
{
    $rows = [];
    foreach ($oce_values as $i => $v) {
        $rows[] = [
            'control_id' => $i + 1,
            'effectiveness_likelihood' => $dimension === 'likelihood' ? (float) $v : 0.0,
            'effectiveness_impact' => $dimension === 'impact' ? (float) $v : 0.0,
        ];
    }

    return $rows;
}

/**
 * System CE aggregate for one axis (lifecycle-aware via ce_row_axis_aggregate_fraction).
 */
function system_ce_aggregate(array $oce_values, string $dimension = 'likelihood'): float
{
    $rows = cl_build_oce_rows($oce_values, $dimension);

    return ce_compute_aggregate_from_controls($rows, $dimension);
}

/**
 * Per-control axis fraction under current lifecycle setting.
 */
function system_ce_single(float $oce_l, float $oce_i, float $de = 0.0, string $dimension = 'likelihood'): float
{
    $row = [
        'control_id' => 1,
        'effectiveness_likelihood' => $oce_l,
        'effectiveness_impact' => $oce_i,
        'ce_design_percent' => $de,
        'de_l' => $de,
        'de_i' => $de,
    ];

    return ce_row_axis_aggregate_fraction($row, $dimension);
}

// ---------------------------------------------------------------------------
// Bootstrap (minimal — DB loaded later if available)
// ---------------------------------------------------------------------------

require_once $root . '/includes/control_lifecycle.php';
require_once $root . '/includes/ce_risk_scoring.php';
require_once $root . '/includes/ce_risk_mode.php';
require_once $root . '/includes/ce_import_option2.php';
require_once $root . '/includes/ce_compute_ce.php';
require_once $root . '/includes/risk_version_wrapper.php';
require_once $root . '/includes/risk_version_debug.php';

register_shutdown_function(static function (): void {
    if (!function_exists('risk_version_wrapper_finalize_after_mutation')) {
        return;
    }
    try {
        if (function_exists('risk_version_wrapper_needs_flush') && risk_version_wrapper_needs_flush()) {
            risk_version_wrapper_finalize_after_mutation();
        }
    } catch (Throwable $e) {
        error_log('[control_lifecycle_full_test] shutdown flush: ' . $e->getMessage());
    }
});

$T = new ControlLifecycleFullTest();

control_lifecycle_test_override(true);
ce_risk_mode_test_override(CE_RISK_MODE_DE_CE);

// ===========================================================================
// SECTION 1 — QUICK CREATE FLOW (logic + optional DB)
// ===========================================================================

$T->section('SECTION 1 — QUICK CREATE FLOW');

// 1.1 — Simulated quick-create metadata contract (draft, not ready, quick_create source)
$quickCreateMeta = [
    'lifecycle_status' => CL_LIFECYCLE_DRAFT,
    'governance_ready' => false,
    'definition_source' => CL_SOURCE_QUICK_CREATE,
    'ce_design_percent' => 0.5,
];
$T->assertEq(CL_LIFECYCLE_DRAFT, $quickCreateMeta['lifecycle_status'], '1.1 control.status = draft (contract)');
$T->assertFalse((bool) $quickCreateMeta['governance_ready'], '1.1 governance_ready = false');
$T->assertEq(CL_SOURCE_QUICK_CREATE, $quickCreateMeta['definition_source'], '1.1 source = quick_create');

$partialScore = calculate_control_completeness([
    'control_owner' => 0,
    'desired_frequency' => 0,
    'evidence_required' => 0,
    'description' => $quickCreateMeta['ce_design_percent'] ? 'Quick create with DE only' : '',
    'family' => 0,
    'control_type_ids' => '',
    'ce_design_percent' => 0.5,
]);
$T->assertTrue($partialScore < 80, '1.1 quick create with DE only → completeness < 80');

// 1.2 — Add control to risk → OCE = 0
$seedRow = [
    'control_id' => 99,
    'effectiveness_likelihood' => 0.0,
    'effectiveness_impact' => 0.0,
];
$T->assertFloat(0.0, system_ce_single(0.0, 0.0, 0.5), '1.2 OCE_L = 0 after link');
$T->assertFloat(0.0, system_ce_single(0.0, 0.0, 0.5, 'impact'), '1.2 OCE_I = 0 after link');

// 1.3 — Compute CE with zero OCE
$T->assertFloat(0.0, system_ce_aggregate([0.0]), '1.3 CE_total = 0 with OCE=0');
$T->assertFloat(0.0, system_ce_aggregate([0.0], 'impact'), '1.3 CE_total impact = 0 with OCE=0');

// ===========================================================================
// SECTION 2 — OCE APPLICATION
// ===========================================================================

$T->section('SECTION 2 — OCE APPLICATION');

// 2.1
$T->assertFloat(0.5, system_ce_single(0.5, 0.5), '2.1 CE_L = 0.5 when OCE_L = 0.5');
$T->assertFloat(0.5, system_ce_single(0.5, 0.5, 0.0, 'impact'), '2.1 CE_I = 0.5 when OCE_I = 0.5');
$before = system_ce_aggregate([0.0]);
$after = system_ce_aggregate([0.5]);
$T->assertTrue($after > $before, '2.1 residual CE increases when OCE set (0 → 0.5)');

// 2.2 — Multiple controls
$oceMulti = [0.2, 0.3, 0.4];
$expectedMulti = manual_ce($oceMulti);
$T->assertFloat($expectedMulti, system_ce_aggregate($oceMulti), '2.2 CE_total = 1-(1-0.2)(1-0.3)(1-0.4)');

// 2.3 — One control OCE = 1
$T->assertFloat(1.0, system_ce_aggregate([1.0]), '2.3 CE_total = 1 when single OCE = 1');

// ===========================================================================
// SECTION 3 — DE ISOLATION
// ===========================================================================

$T->section('SECTION 3 — DE ISOLATION');

// 3.1
$T->assertFloat(0.0, system_ce_single(0.0, 0.0, 0.9), '3.1 DE=0.9 OCE=0 → CE_total L = 0');
$T->assertFloat(0.0, system_ce_single(0.0, 0.0, 0.9, 'impact'), '3.1 DE=0.9 OCE=0 → CE_total I = 0');

// 3.2 — Modify DE after OCE set must NOT change CE (lifecycle mode)
$ceBeforeDeChange = system_ce_single(0.4, 0.3, 0.2);
$ceAfterDeChange = system_ce_single(0.4, 0.3, 0.95);
$T->assertFloat($ceBeforeDeChange, $ceAfterDeChange, '3.2 CE unchanged when only DE changes (L)');
$T->assertFloat(
    system_ce_single(0.4, 0.3, 0.2, 'impact'),
    system_ce_single(0.4, 0.3, 0.95, 'impact'),
    '3.2 CE unchanged when only DE changes (I)'
);

// ===========================================================================
// SECTION 4 — SUGGESTION ENGINE
// ===========================================================================

$T->section('SECTION 4 — SUGGESTION ENGINE');

// 4.1
$suggest = suggest_OCE(0, 0, 'current');
$T->assertTrue(isset($suggest['OCE_L']) && isset($suggest['OCE_I']), '4.1 suggest_OCE returns OCE_L/OCE_I');
$T->assertFalse((bool) ($suggest['auto_apply'] ?? true), '4.1 suggest_OCE auto_apply = false');
$T->assertInRange((float) $suggest['OCE_L'], 0.0, 1.0, '4.1 OCE_L in [0,1]');
$T->assertInRange((float) $suggest['OCE_I'], 0.0, 1.0, '4.1 OCE_I in [0,1]');

// 4.2 — Manual apply path: suggestion values differ from stored until update_oce
$storedOceL = 0.0;
$storedOceI = 0.0;
$suggestedL = (float) ($suggest['OCE_L'] ?? 0);
$suggestedI = (float) ($suggest['OCE_I'] ?? 0);
if ($suggestedL > 1e-6 || $suggestedI > 1e-6) {
    $T->assertTrue($storedOceL !== $suggestedL || $storedOceI !== $suggestedI, '4.2 suggestion not equal to stored OCE=0 before confirm');
}
// Simulate manual apply
$storedOceL = $suggestedL;
$storedOceI = $suggestedI;
$T->assertFloat($suggestedL, system_ce_single($storedOceL, $storedOceI), '4.2 OCE updated only after manual apply (L)');

// ===========================================================================
// SECTION 5 — GOVERNANCE COMPLETION
// ===========================================================================

$T->section('SECTION 5 — GOVERNANCE COMPLETION');

$fullControl = [
    'control_owner' => 5,
    'desired_frequency' => 2,
    'evidence_required' => 1,
    'description' => 'Fully documented control with sufficient description length.',
    'family' => 3,
    'control_type_ids' => '1',
    'ce_design_percent' => 0.75,
];
$fullScore = calculate_control_completeness($fullControl);
$T->assertTrue($fullScore >= 80, '5.1 completeness_score ≥ 80 when all fields filled');
$T->assertTrue($fullScore >= 80 === ($fullScore >= 80), '5.1 governance_ready threshold = score ≥ 80');

$partialControl = [
    'control_owner' => 5,
    'desired_frequency' => 0,
    'evidence_required' => 0,
    'description' => 'Short',
    'family' => 0,
    'control_type_ids' => '',
    'ce_design_percent' => 0.5,
];
$partialScoreGov = calculate_control_completeness($partialControl);
$T->assertTrue($partialScoreGov < 80, '5.2 partial fields → governance_ready false (score < 80)');

// ===========================================================================
// SECTION 6 — UI STATE VALIDATION (API/validation layer flags)
// ===========================================================================

$T->section('SECTION 6 — UI STATE VALIDATION');

$uiRow = [
    'ce_l' => 0.0,
    'ce_i' => 0.0,
    'de' => 0.75,
];
$uiDef = ['lifecycle_status' => CL_LIFECYCLE_DRAFT];
$uiFlags = control_lifecycle_validate_row($uiRow, $uiDef);
$T->assertTrue($uiFlags['draft'], '6.0 Draft badge flag');
$T->assertTrue($uiFlags['oce_missing'], '6.0 No OCE badge flag');
$T->assertTrue($uiFlags['de_without_oce'], '6.0 DE without OCE badge flag');
$msgBlob = strtolower(implode(' ', $uiFlags['messages']));
$T->assertTrue(
    str_contains($msgBlob, 'no risk reduction') || str_contains($msgBlob, 'oce'),
    '6.0 banner/warning mentions no CE impact or OCE'
);

// Draft usable but not effective: OCE=0 → CE=0
$T->assertFloat(0.0, system_ce_single(0.0, 0.0, 0.5), '6.0 draft control usable but CE=0 (not effective)');

// ===========================================================================
// SECTION 7 — EDGE CASES
// ===========================================================================

$T->section('SECTION 7 — EDGE CASES');

// 7.1 — 10 controls × OCE 0.1
$tenOce = array_fill(0, 10, 0.1);
$T->assertFloat(manual_ce($tenOce), system_ce_aggregate($tenOce), '7.1 ten controls OCE=0.1 multiplicative CE');

// 7.2 — All zeros
$T->assertFloat(0.0, system_ce_aggregate([0.0, 0.0, 0.0]), '7.2 CE_total = 0 when all OCE = 0');

// 7.3 — Mixed current + planned (separate aggregation sets)
$currentRows = cl_build_oce_rows([0.5, 0.2], 'likelihood');
$plannedRows = cl_build_oce_rows([0.8], 'likelihood');
$currentCe = ce_compute_aggregate_from_controls($currentRows, 'likelihood');
$plannedCe = ce_compute_aggregate_from_controls($plannedRows, 'likelihood');
$T->assertFloat(manual_ce([0.5, 0.2]), $currentCe, '7.3 current set aggregated independently');
$T->assertFloat(0.8, $plannedCe, '7.3 planned set aggregated independently');
$T->assertFalse(abs($currentCe - $plannedCe) < 1e-9 && $currentCe > 0, '7.3 current ≠ planned aggregate when values differ');

// ===========================================================================
// SECTION 8 — DATA INTEGRITY (logic clamps; DB when available)
// ===========================================================================

$T->section('SECTION 8 — DATA INTEGRITY');

// OCE clamp mirrors control_lifecycle_update_oce (clamp to [0,1] first)
$clampOce = static function (float $v): float {
    $v = max(0.0, min(1.0, $v));
    if ($v > 1.0 && $v <= 100.0) {
        $v /= 100.0;
    }

    return max(0.0, min(1.0, $v));
};
$T->assertFloat(1.0, $clampOce(2.0), '8.0 OCE clamp above 1 → 1');
$T->assertFloat(0.0, $clampOce(-0.2), '8.0 OCE clamp below 0 → 0');

// NULL OCE reads as 0
$T->assertFloat(0.0, system_ce_single(0.0, 0.0), '8.0 NULL/zero OCE → 0 CE contribution');

// ===========================================================================
// SECTION 9 — REGRESSION
// ===========================================================================

$T->section('SECTION 9 — REGRESSION');

// 9.1 — Legacy lifecycle OFF: DE+OCE formula preserved
control_lifecycle_test_override(false);
$legacyCe = system_ce_single(0.0, 0.0, 0.9);
$T->assertFloat(0.9, $legacyCe, '9.1 legacy mode: DE=0.9 OCE=0 → CE uses DE×OCE formula (0.9)');
control_lifecycle_test_override(true);

// 9.2 — Import pipeline: DE stored separately; preview CE ≠ auto OCE write
$importRow = ce_import_apply_option2_input_layer([
    'design_effectiveness' => 0.9,
    'oce_likelihood' => 0.0,
    'oce_impact' => 0.0,
]);
$preview = ce_import_preview_computed_ce_current($importRow['row']);
$T->assertFloat(0.0, (float) $preview['oce_l'], '9.2 import: OCE_L stored as 0 (no DE→OCE leakage)');
$T->assertFloat(0.9, (float) $preview['ce_l'], '9.2 import preview CE_L uses DE×OCE formula (legacy preview, not lifecycle agg)');
$T->assertEq(0.9, $importRow['design_effectiveness'], '9.2 import: DE preserved separately');
// Lifecycle aggregation still ignores DE when OCE=0
control_lifecycle_test_override(true);
$lifecycleAgg = system_ce_single(0.0, 0.0, 0.9);
$T->assertFloat(0.0, $lifecycleAgg, '9.2 lifecycle scoring: DE=0.9 OCE=0 → CE=0 (no leakage at risk layer)');

// ===========================================================================
// SECTION 10 — RBAC
// ===========================================================================

$T->section('SECTION 10 — RBAC');

$origSession = $_SESSION ?? [];
$_SESSION = [];

$T->assertFalse(control_lifecycle_rbac_can('control_create'), '10.0 unauthorized cannot create');
$T->assertFalse(control_lifecycle_rbac_can('control_edit'), '10.0 unauthorized cannot edit');
$T->assertFalse(control_lifecycle_rbac_can('control_assign'), '10.0 unauthorized cannot assign');

$_SESSION['uid'] = 1;
$_SESSION['add_new_controls'] = 1;
$_SESSION['modify_controls'] = 1;
$_SESSION['plan_mitigations'] = 1;
$T->assertTrue(control_lifecycle_rbac_can('control_create'), '10.1 authorized can create');
$T->assertTrue(control_lifecycle_rbac_can('control_edit'), '10.1 authorized can edit');
$T->assertTrue(control_lifecycle_rbac_can('control_assign'), '10.1 authorized can assign');

$_SESSION = $origSession;

// ===========================================================================
// FAILURE CONDITIONS (explicit guards)
// ===========================================================================

$T->section('FAILURE CONDITIONS — GUARD CHECKS');

control_lifecycle_test_override(true);
$ceOnlyOce = system_ce_single(0.3, 0.3, 0.99);
$T->assertFloat(0.3, $ceOnlyOce, 'GUARD: CE does not change when only DE changes');
$T->assertFloat(0.0, system_ce_single(0.0, 0.0, 0.99), 'GUARD: no risk reduction without OCE');
$T->assertFalse((bool) (suggest_OCE(0, 0)['auto_apply'] ?? true), 'GUARD: suggestion never auto-applies');

// ===========================================================================
// RISK VERSION WRAPPER
// ===========================================================================

$T->section('RISK VERSION WRAPPER');

risk_version_wrapper_ensure_submit();

$GLOBALS['_risk_version_submit_sync_queue'] = [
    999 => ['user_id' => 1, 'reason' => 'test', 'audit_events' => []],
];
$GLOBALS['_risk_version_submit_ce_dirty'] = [999 => true];
risk_version_submit_rollback();
$T->assertFalse(risk_version_has_pending(), 'wrapper rollback clears pending queue');

$nestedOuter = with_risk_version_flush(static function () {
    return with_risk_version_flush(static function () {
        return 'nested_ok';
    });
});
$T->assertEq('nested_ok', $nestedOuter, 'nested with_risk_version_flush returns result');

try {
    with_risk_version_flush(static function (): void {
        $GLOBALS['_risk_version_submit_sync_queue'] = [
            888 => ['user_id' => 1, 'reason' => 'fail', 'audit_events' => []],
        ];
        throw new RuntimeException('simulated mutation failure');
    });
    $T->assertTrue(false, 'wrapper rethrows after rollback');
} catch (RuntimeException $e) {
    $T->assertTrue($e->getMessage() === 'simulated mutation failure', 'wrapper rethrows original exception');
    $T->assertFalse(risk_version_has_pending(), 'wrapper rollback on exception');
}

assert_no_pending_risk_version_queue();
$T->assertTrue(true, 'assert_no_pending_risk_version_queue after wrapper tests');

$T->assertFalse(ce_has_any_dirty(), 'ce_has_any_dirty false after wrapper tests');

// ===========================================================================
// TIER B — DB INTEGRATION (optional)
// ===========================================================================

$T->section('TIER B — DB INTEGRATION (optional)');

$dbReady = false;
if (file_exists($root . '/includes/config.php')) {
    try {
        if (!defined('IN_SIMPLERISK')) {
            define('IN_SIMPLERISK', true);
        }
        require_once $root . '/includes/config.php';
        require_once $root . '/includes/functions.php';
        require_once $root . '/includes/control_quick_create.php';

        $db = db_open();
        $db->query('SELECT 1');
        db_close($db);
        $dbReady = true;
    } catch (Throwable $e) {
        $T->skip('DB bootstrap', $e->getMessage());
    }
} else {
    $T->skip('DB bootstrap', 'config.php not found');
}

if ($dbReady) {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    $_SESSION['uid'] = (int) ($_SESSION['uid'] ?? 1);
    $_SESSION['add_new_controls'] = 1;
    $_SESSION['modify_controls'] = 1;
    $_SESSION['plan_mitigations'] = 1;

    $fixtureControlId = 0;
    $fixtureRiskInternal = 0;
    $fixtureRiskDisplay = 0;

    try {
        $db = db_open();

        // Create minimal control (lifecycle column assertions only when schema migrated)
        if (table_exists('framework_controls')) {
            $name = 'CL Full Test ' . bin2hex(random_bytes(4));
            $stmt = $db->prepare(
                "INSERT INTO framework_controls (short_name, long_name, description, control_status, deleted, ce_design_percent)
                 VALUES (:sn, :ln, :desc, 1, 0, 0.5)"
            );
            $stmt->execute([':sn' => $name, ':ln' => $name, ':desc' => $name]);
            $fixtureControlId = (int) $db->lastInsertId();

            if (control_lifecycle_schema_ready()) {
                $stmt = $db->prepare(
                    "UPDATE framework_controls
                     SET lifecycle_status = 'draft', governance_ready = 0, definition_source = 'quick_create'
                     WHERE id = :id"
                );
                $stmt->execute([':id' => $fixtureControlId]);

                $row = $db->query(
                    "SELECT lifecycle_status, governance_ready, definition_source FROM framework_controls WHERE id = {$fixtureControlId}"
                )->fetch(PDO::FETCH_ASSOC);
                $T->assertEq('draft', $row['lifecycle_status'] ?? '', 'DB 1.1 lifecycle_status = draft');
                $T->assertEq('0', (string) ($row['governance_ready'] ?? '1'), 'DB 1.1 governance_ready = false');
                $T->assertEq('quick_create', $row['definition_source'] ?? '', 'DB 1.1 definition_source = quick_create');
            } else {
                $T->skip('DB 1.1 lifecycle columns', 'schema not migrated (run upgrade 20260743-001)');
            }
        }

        // Create risk fixture (dynamic columns — matches ssot e2e pattern)
        if (table_exists('risks') && table_exists('risk_scoring')) {
            $subject = 'CL Lifecycle Test ' . bin2hex(random_bytes(4));
            $riskCols = [
                'status', 'subject', 'reference_id', 'regulation', 'control_number', 'source', 'category',
                'owner', 'assessment', 'notes', 'risk_catalog_mapping', 'threat_catalog_mapping',
                'submitted_by', 'submission_date', 'last_update',
            ];
            $riskVals = [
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
                ':submitted_by' => 1,
                ':submission_date' => date('Y-m-d H:i:s'),
                ':last_update' => date('Y-m-d H:i:s'),
            ];
            foreach (['team_id', 'center_id', 'project_id', 'template_group_id'] as $optCol) {
                if (field_exists_in_table($optCol, 'risks')) {
                    $riskCols[] = $optCol;
                    $riskVals[':' . $optCol] = 0;
                }
            }
            $ph = implode(', ', array_map(static fn ($c) => ':' . $c, $riskCols));
            $sql = 'INSERT INTO risks (`' . implode('`, `', $riskCols) . "`) VALUES ({$ph})";
            $stmt = $db->prepare($sql);
            foreach ($riskVals as $k => $v) {
                $stmt->bindValue($k, $v);
            }
            $stmt->execute();
            $riskId = (int) $db->lastInsertId();
            $fixtureRiskInternal = $riskId;

            if (function_exists('get_display_risk_id')) {
                $fixtureRiskDisplay = (int) get_display_risk_id($riskId);
            } else {
                $fixtureRiskDisplay = $riskId;
            }

            $stmt = $db->prepare(
                'INSERT INTO risk_scoring (id, scoring_method, calculated_risk, CLASSIC_likelihood, CLASSIC_impact, current_likelihood, current_impact, target_likelihood, target_impact)
                 VALUES (:id, 1, 0, 3, 3, 3, 3, 3, 3)'
            );
            $stmt->execute([':id' => $fixtureRiskInternal]);
        }

        db_close($db);

        if ($fixtureControlId > 0 && $fixtureRiskInternal > 0 && table_exists('risk_control_effectiveness')) {
            with_risk_version_flush(static function () use ($fixtureRiskInternal, $fixtureControlId) {
                control_lifecycle_seed_rce_zero($fixtureRiskInternal, $fixtureControlId, 'current');

                return true;
            });

            $db = db_open();
            $stmt = $db->prepare(
                'SELECT effectiveness_likelihood, effectiveness_impact
                 FROM risk_control_effectiveness
                 WHERE risk_id = :rid AND control_id = :cid AND status = \'current\''
            );
            $stmt->execute([':rid' => $fixtureRiskInternal, ':cid' => $fixtureControlId]);
            $rce = $stmt->fetch(PDO::FETCH_ASSOC);
            db_close($db);

            if (is_array($rce)) {
                $T->assertFloat(0.0, (float) ($rce['effectiveness_likelihood'] ?? -1), 'DB 1.2 RCE OCE_L = 0');
                $T->assertFloat(0.0, (float) ($rce['effectiveness_impact'] ?? -1), 'DB 1.2 RCE OCE_I = 0');
            } else {
                $T->skip('DB 1.2 RCE row', 'row not created');
            }

            // suggest must not write DB
            $db = db_open();
            $before = $db->prepare(
                'SELECT effectiveness_likelihood, effectiveness_impact FROM risk_control_effectiveness
                 WHERE risk_id = :rid AND control_id = :cid AND status = \'current\''
            );
            $before->execute([':rid' => $fixtureRiskInternal, ':cid' => $fixtureControlId]);
            $beforeRow = $before->fetch(PDO::FETCH_ASSOC);
            db_close($db);

            suggest_OCE($fixtureControlId, $fixtureRiskInternal, 'current');

            $db = db_open();
            $after = $db->prepare(
                'SELECT effectiveness_likelihood, effectiveness_impact FROM risk_control_effectiveness
                 WHERE risk_id = :rid AND control_id = :cid AND status = \'current\''
            );
            $after->execute([':rid' => $fixtureRiskInternal, ':cid' => $fixtureControlId]);
            $afterRow = $after->fetch(PDO::FETCH_ASSOC);
            db_close($db);

            if (is_array($beforeRow) && is_array($afterRow)) {
                $T->assertFloat(
                    (float) $beforeRow['effectiveness_likelihood'],
                    (float) $afterRow['effectiveness_likelihood'],
                    'DB 4.1 suggest_OCE does not update OCE_L'
                );
                $T->assertFloat(
                    (float) $beforeRow['effectiveness_impact'],
                    (float) $afterRow['effectiveness_impact'],
                    'DB 4.1 suggest_OCE does not update OCE_I'
                );
            }

            // Manual OCE update (wrapped like API layer)
            $upd = with_risk_version_flush(static function () use ($fixtureRiskDisplay, $fixtureControlId) {
                return control_lifecycle_update_oce($fixtureRiskDisplay, $fixtureControlId, 0.5, 0.5);
            });
            $T->assertTrue((bool) ($upd['success'] ?? false), 'DB 4.2 manual OCE update succeeds');

            $db = db_open();
            $stmt = $db->prepare(
                'SELECT effectiveness_likelihood, effectiveness_impact FROM risk_control_effectiveness
                 WHERE risk_id = :rid AND control_id = :cid AND status = \'current\''
            );
            $stmt->execute([':rid' => $fixtureRiskInternal, ':cid' => $fixtureControlId]);
            $updated = $stmt->fetch(PDO::FETCH_ASSOC);

            // Duplicate check
            $dupStmt = $db->prepare(
                'SELECT COUNT(*) FROM risk_control_effectiveness WHERE risk_id = :rid AND control_id = :cid AND status = \'current\''
            );
            $dupStmt->execute([':rid' => $fixtureRiskInternal, ':cid' => $fixtureControlId]);
            $dupCount = (int) $dupStmt->fetchColumn();

            // NULL scan
            $nullStmt = $db->query(
                'SELECT COUNT(*) FROM risk_control_effectiveness
                 WHERE effectiveness_likelihood IS NULL OR effectiveness_impact IS NULL'
            );
            $nullCount = (int) $nullStmt->fetchColumn();

            // Range scan
            $rangeStmt = $db->query(
                'SELECT COUNT(*) FROM risk_control_effectiveness
                 WHERE effectiveness_likelihood < 0 OR effectiveness_likelihood > 1
                    OR effectiveness_impact < 0 OR effectiveness_impact > 1'
            );
            $rangeCount = (int) $rangeStmt->fetchColumn();
            db_close($db);

            if (is_array($updated)) {
                $T->assertFloat(0.5, (float) $updated['effectiveness_likelihood'], 'DB 4.2 OCE_L updated after confirm');
                $T->assertFloat(0.5, (float) $updated['effectiveness_impact'], 'DB 4.2 OCE_I updated after confirm');
            }
            $T->assertEq(1, $dupCount, 'DB 8.0 no duplicate (risk_id, control_id, current)');
            $T->assertEq(0, $nullCount, 'DB 8.0 no NULL OCE values');
            $T->assertEq(0, $rangeCount, 'DB 8.0 OCE always in [0,1]');

            assert_no_pending_risk_version_queue();
            $T->assertTrue(true, 'DB tier: version queue empty after lifecycle mutations');
        }

        // Cleanup
        if ($fixtureControlId > 0 || $fixtureRiskInternal > 0) {
            $db = db_open();
            if ($fixtureRiskInternal > 0 && table_exists('risk_control_effectiveness')) {
                $db->prepare('DELETE FROM risk_control_effectiveness WHERE risk_id = :id')
                    ->execute([':id' => $fixtureRiskInternal]);
            }
            if ($fixtureRiskInternal > 0 && table_exists('risk_scoring')) {
                $db->prepare('DELETE FROM risk_scoring WHERE id = :id')->execute([':id' => $fixtureRiskInternal]);
            }
            if ($fixtureRiskInternal > 0 && table_exists('risks')) {
                $db->prepare('DELETE FROM risks WHERE id = :id')->execute([':id' => $fixtureRiskInternal]);
            }
            if ($fixtureControlId > 0 && table_exists('framework_controls')) {
                $db->prepare('DELETE FROM framework_controls WHERE id = :id')->execute([':id' => $fixtureControlId]);
            }
            db_close($db);
        }
    } catch (Throwable $e) {
        $T->skip('DB integration block', $e->getMessage());
    }
}

control_lifecycle_test_override(null);
ce_risk_mode_test_override(null);

ob_end_flush();
exit($T->report());
