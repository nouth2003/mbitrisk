<?php

declare(strict_types=1);

/**
 * Synthetic target control helpers — Phase 5/6 CE model integrity.
 *
 * Materializes scalar CE_target (baseline / migrated CE) as exactly one planned
 * control per risk so compute_ce_pipeline can aggregate target CE from controls.
 */

require_once realpath(__DIR__ . '/ce_risk_scoring.php');
require_once realpath(__DIR__ . '/ce_target_li_migration.php');
require_once realpath(__DIR__ . '/ce_target_baseline.php');
require_once realpath(__DIR__ . '/ce_implicit_controls.php');
require_once realpath(__DIR__ . '/ce_pipeline.php');

const CE_SYNTHETIC_TARGET_CONTROL_NAME = '[AUTO] Target Control Plan';
const CE_SYNTHETIC_TARGET_CONTROL_ORIGIN = 'synthetic_target';
const CE_SYNTHETIC_TARGET_MIGRATION_SOURCE = 'phase5_ce_migration';
const CE_SYNTHETIC_TARGET_CONTROL_NUMBER_PREFIX = 'SYNTH-TGT-';
const CE_SYNTHETIC_TARGET_EPS = 1e-6;

/**
 * Ensure schema columns / map table for synthetic target controls.
 *
 * @param resource|PDO|null $db
 */
function ce_control_helper_schema_ensure($db = null): bool
{
    $owned = false;
    if ($db === null) {
        $db = db_open();
        $owned = true;
    }

    try {
        if (!function_exists('table_exists') || !table_exists('framework_controls')) {
            return false;
        }

        if (!field_exists_in_table('control_origin', 'framework_controls')) {
            try {
                $db->exec(
                    "ALTER TABLE `framework_controls`
                     ADD COLUMN `control_origin` VARCHAR(32) NULL DEFAULT NULL
                     COMMENT 'e.g. synthetic_target'"
                );
            } catch (Throwable $e) {
                if (!str_contains($e->getMessage(), 'Duplicate column')) {
                    throw $e;
                }
            }
        }

        if (!field_exists_in_table('migration_source', 'framework_controls')) {
            try {
                $db->exec(
                    "ALTER TABLE `framework_controls`
                     ADD COLUMN `migration_source` VARCHAR(64) NULL DEFAULT NULL"
                );
            } catch (Throwable $e) {
                if (!str_contains($e->getMessage(), 'Duplicate column')) {
                    throw $e;
                }
            }
        }

        if (table_exists('risk_control_effectiveness')
            && !field_exists_in_table('control_origin', 'risk_control_effectiveness')
        ) {
            try {
                $db->exec(
                    "ALTER TABLE `risk_control_effectiveness`
                     ADD COLUMN `control_origin` VARCHAR(32) NULL DEFAULT NULL"
                );
            } catch (Throwable $e) {
                if (!str_contains($e->getMessage(), 'Duplicate column')) {
                    throw $e;
                }
            }
        }

        if (!table_exists('risk_synthetic_target_map')) {
            $db->exec("
                CREATE TABLE IF NOT EXISTS `risk_synthetic_target_map` (
                  `id` INT NOT NULL AUTO_INCREMENT,
                  `risk_id` INT NOT NULL,
                  `control_id` INT NOT NULL,
                  `ce_target_l` DECIMAL(8,6) NULL DEFAULT NULL,
                  `ce_target_i` DECIMAL(8,6) NULL DEFAULT NULL,
                  `ce_applied_l` DECIMAL(8,6) NULL DEFAULT NULL,
                  `ce_applied_i` DECIMAL(8,6) NULL DEFAULT NULL,
                  `migration_source` VARCHAR(64) NOT NULL DEFAULT 'phase5_ce_migration',
                  `created_by` INT NOT NULL DEFAULT 0,
                  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                  PRIMARY KEY (`id`),
                  UNIQUE KEY `uq_risk_synthetic_target` (`risk_id`),
                  KEY `idx_synthetic_control_id` (`control_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");
        }

        ce_target_baseline_ensure_schema($db);

        return true;
    } finally {
        if ($owned) {
            db_close($db);
        }
    }
}

function ce_synthetic_target_schema_ready(): bool
{
    return function_exists('table_exists')
        && table_exists('framework_controls')
        && field_exists_in_table('control_origin', 'framework_controls')
        && table_exists('risk_synthetic_target_map');
}

/**
 * True when the risk already has a synthetic_target planned control.
 */
function has_synthetic_target_control(int $risk_id): bool
{
    if ($risk_id <= 0 || !ce_synthetic_target_schema_ready()) {
        return false;
    }

    $db = db_open();
    $stmt = $db->prepare('SELECT control_id FROM risk_synthetic_target_map WHERE risk_id = :rid LIMIT 1');
    $stmt->bindValue(':rid', $risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $mapped = (int) $stmt->fetchColumn();
    if ($mapped > 0) {
        $check = $db->prepare(
            'SELECT 1 FROM framework_controls WHERE id = :id AND deleted = 0 LIMIT 1'
        );
        $check->bindValue(':id', $mapped, PDO::PARAM_INT);
        $check->execute();
        if ($check->fetchColumn()) {
            db_close($db);

            return true;
        }
    }

    $sql = "
        SELECT 1
        FROM risk_control_effectiveness rce
        INNER JOIN framework_controls fc ON fc.id = rce.control_id AND fc.deleted = 0
        WHERE rce.risk_id = :rid
          AND rce.status = 'planned'
          AND (
              fc.control_origin = :origin
              OR rce.control_origin = :origin
              OR fc.control_number LIKE :num_prefix
          )
        LIMIT 1
    ";
    $stmt = $db->prepare($sql);
    $stmt->bindValue(':rid', $risk_id, PDO::PARAM_INT);
    $stmt->bindValue(':origin', CE_SYNTHETIC_TARGET_CONTROL_ORIGIN, PDO::PARAM_STR);
    $prefix = CE_SYNTHETIC_TARGET_CONTROL_NUMBER_PREFIX . '%';
    $stmt->bindValue(':num_prefix', $prefix, PDO::PARAM_STR);
    $stmt->execute();
    $ok = (bool) $stmt->fetchColumn();
    db_close($db);

    return $ok;
}

/**
 * @return array<string, mixed>|null
 */
function ce_synthetic_target_load_risk_row(int $internal_risk_id): ?array
{
    if ($internal_risk_id <= 0 || !table_exists('risk_scoring')) {
        return null;
    }

    $extra = '';
    if (field_exists_in_table('ce_l_target', 'risk_scoring')) {
        $extra .= ', rs.ce_l_target, rs.ce_i_target, rs.ce_source';
    }
    if (field_exists_in_table('target_ce_baseline_l', 'risk_scoring')) {
        $extra .= ', rs.target_ce_baseline_l, rs.target_ce_baseline_i';
    }
    if (field_exists_in_table('ce_migration_flags', 'risk_scoring')) {
        $extra .= ', rs.ce_migration_flags';
    }

    $db = db_open();
    $stmt = $db->prepare("
        SELECT rs.id, rs.CLASSIC_likelihood, rs.CLASSIC_impact,
               rs.target_likelihood, rs.target_impact, rs.target_risk,
               rs.current_likelihood, rs.current_impact
               {$extra}
        FROM risk_scoring rs
        WHERE rs.id = :id
        LIMIT 1
    ");
    $stmt->bindValue(':id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    db_close($db);

    return $row;
}

/**
 * Resolve stored CE_target L/I without mutating risk rows.
 *
 * @return array{CE_L: float, CE_I: float, source: string}
 */
function ce_synthetic_target_resolve_ce(int $internal_risk_id, ?array $row = null): array
{
    $row = $row ?? ce_synthetic_target_load_risk_row($internal_risk_id);
    if ($row === null) {
        return ['CE_L' => 0.0, 'CE_I' => 0.0, 'source' => 'missing'];
    }

    $baseline = function_exists('ce_target_baseline_from_row')
        ? ce_target_baseline_from_row($row)
        : null;
    if ($baseline !== null
        && ((float) ($baseline['CE_L'] ?? 0) > CE_SYNTHETIC_TARGET_EPS
            || (float) ($baseline['CE_I'] ?? 0) > CE_SYNTHETIC_TARGET_EPS)
    ) {
        return [
            'CE_L' => (float) $baseline['CE_L'],
            'CE_I' => (float) $baseline['CE_I'],
            'source' => CE_TARGET_BASELINE_SOURCE,
        ];
    }

    $ce_l = isset($row['ce_l_target']) ? (float) $row['ce_l_target'] : 0.0;
    $ce_i = isset($row['ce_i_target']) ? (float) $row['ce_i_target'] : 0.0;
    if ($ce_l > CE_SYNTHETIC_TARGET_EPS || $ce_i > CE_SYNTHETIC_TARGET_EPS) {
        return ['CE_L' => $ce_l, 'CE_I' => $ce_i, 'source' => 'ce_l_target'];
    }

    if (function_exists('get_risk_scores')) {
        $display = function_exists('get_display_risk_id')
            ? get_display_risk_id($internal_risk_id)
            : $internal_risk_id;
        $scores = get_risk_scores($display);
        if (is_array($scores)) {
            $audit = (array) ($scores['audit'] ?? []);
            $tgt = (array) ($scores['target'] ?? []);
            $ce_l = (float) ($audit['CE_target_L'] ?? $tgt['CE_total_L'] ?? $tgt['CE_L'] ?? 0);
            $ce_i = (float) ($audit['CE_target_I'] ?? $tgt['CE_total_I'] ?? $tgt['CE_I'] ?? 0);
            if ($ce_l > CE_SYNTHETIC_TARGET_EPS || $ce_i > CE_SYNTHETIC_TARGET_EPS) {
                return ['CE_L' => $ce_l, 'CE_I' => $ce_i, 'source' => 'scores_audit'];
            }
        }
    }

    return ['CE_L' => 0.0, 'CE_I' => 0.0, 'source' => 'none'];
}

/**
 * Planned OCE so current∪planned pipeline reproduces target total CE per axis.
 *
 * @param array<int, array<string, mixed>> $current_controls
 * @return array{el: float, ei: float}
 */
function ce_synthetic_target_planned_effectiveness(
    float $ce_target_l,
    float $ce_target_i,
    array $current_controls
): array {
    if ($current_controls === []) {
        return [
            'el' => max(0.0, min(1.0, round($ce_target_l, 6))),
            'ei' => max(0.0, min(1.0, round($ce_target_i, 6))),
        ];
    }

    return ce_synthetic_target_solve_planned_oce($ce_target_l, $ce_target_i, $current_controls);
}

/**
 * Binary-search planned OCE so compute_ce_pipeline_stages matches stored CE_target.
 *
 * @return array{el: float, ei: float}
 */
function ce_synthetic_target_solve_planned_oce(
    float $ce_target_l,
    float $ce_target_i,
    array $current_controls,
    float $tolerance = 0.001
): array {
    $solve_axis = static function (
        float $target_ce,
        float $other_eff,
        string $axis,
        array $current_controls
    ) use ($tolerance): float {
        if ($target_ce <= CE_SYNTHETIC_TARGET_EPS) {
            return 0.0;
        }
        if ($current_controls === []) {
            return max(0.0, min(1.0, round($target_ce, 6)));
        }

        $max_probe = [[
            'control_id' => 999999,
            'effectiveness_likelihood' => $axis === 'likelihood' ? 1.0 : $other_eff,
            'effectiveness_impact' => $axis === 'impact' ? 1.0 : $other_eff,
        ]];
        $max_stages = compute_ce_pipeline_stages($current_controls, $max_probe);
        $max_ce = $axis === 'impact'
            ? (float) ($max_stages['CE_I_target'] ?? 0)
            : (float) ($max_stages['CE_L_target'] ?? 0);
        if ($max_ce + $tolerance < $target_ce) {
            return 1.0;
        }

        $lo = 0.0;
        $hi = 1.0;
        for ($i = 0; $i < 56; $i++) {
            $mid = ($lo + $hi) / 2.0;
            $planned = [[
                'control_id' => 999999,
                'effectiveness_likelihood' => $axis === 'likelihood' ? $mid : $other_eff,
                'effectiveness_impact' => $axis === 'impact' ? $mid : $other_eff,
            ]];
            $stages = compute_ce_pipeline_stages($current_controls, $planned);
            $got = $axis === 'impact'
                ? (float) ($stages['CE_I_target'] ?? 0)
                : (float) ($stages['CE_L_target'] ?? 0);

            if (abs($got - $target_ce) <= $tolerance) {
                return max(0.0, min(1.0, round($mid, 6)));
            }
            if ($got < $target_ce) {
                $lo = $mid;
            } else {
                $hi = $mid;
            }
        }

        return max(0.0, min(1.0, round(($lo + $hi) / 2.0, 6)));
    };

    $ei = $solve_axis($ce_target_i, 0.0, 'impact', $current_controls);
    $el = $solve_axis($ce_target_l, $ei, 'likelihood', $current_controls);

    return ['el' => $el, 'ei' => $ei];
}

/**
 * Whether stored CE_target is achievable via current∪one planned control in the pipeline.
 */
function ce_synthetic_target_baseline_reachable(
    float $ce_target_l,
    float $ce_target_i,
    array $current_controls,
    float $tolerance = 0.001
): bool {
    if ($current_controls === []) {
        return true;
    }
    $max_probe = [[
        'control_id' => 999999,
        'effectiveness_likelihood' => 1.0,
        'effectiveness_impact' => 1.0,
    ]];
    $max_stages = compute_ce_pipeline_stages($current_controls, $max_probe);

    return (float) ($max_stages['CE_L_target'] ?? 0) + $tolerance >= $ce_target_l
        && (float) ($max_stages['CE_I_target'] ?? 0) + $tolerance >= $ce_target_i;
}

/**
 * @return array<int, array<string, mixed>>
 */
function ce_synthetic_target_non_synthetic_planned(int $internal_risk_id): array
{
    $controls = ce_load_control_effectiveness($internal_risk_id);
    $planned = [];
    foreach ($controls['planned'] ?? [] as $row) {
        if (!is_array($row)) {
            continue;
        }
        $cid = (int) ($row['control_id'] ?? 0);
        if ($cid <= 0) {
            continue;
        }
        if (ce_synthetic_target_is_control_row($row, $cid)) {
            continue;
        }
        $planned[] = $row;
    }

    return $planned;
}

/**
 * Planned control IDs tagged as synthetic target for one risk.
 *
 * @return int[]
 */
function ce_target_synthetic_control_ids(int $internal_risk_id): array
{
    if ($internal_risk_id <= 0 || !ce_synthetic_target_schema_ready()) {
        return [];
    }

    $db = db_open();
    $ids = ce_synthetic_target_control_ids_for_risk($internal_risk_id, $db);
    db_close($db);

    return array_values(array_unique(array_map('intval', $ids)));
}

function ce_synthetic_target_is_control_row(array $row, int $control_id = 0): bool
{
    $origin = (string) ($row['control_origin'] ?? '');
    if ($origin === CE_SYNTHETIC_TARGET_CONTROL_ORIGIN) {
        return true;
    }

    $cid = $control_id > 0 ? $control_id : (int) ($row['control_id'] ?? 0);
    if ($cid <= 0 || !table_exists('framework_controls')) {
        return false;
    }

    $db = db_open();
    $stmt = $db->prepare(
        'SELECT control_origin, control_number FROM framework_controls WHERE id = :id AND deleted = 0 LIMIT 1'
    );
    $stmt->bindValue(':id', $cid, PDO::PARAM_INT);
    $stmt->execute();
    $fc = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    db_close($db);

    if (($fc['control_origin'] ?? '') === CE_SYNTHETIC_TARGET_CONTROL_ORIGIN) {
        return true;
    }

    $num = (string) ($fc['control_number'] ?? '');

    return str_starts_with($num, CE_SYNTHETIC_TARGET_CONTROL_NUMBER_PREFIX);
}

/**
 * Persist CE_target edits from the synthetic target control UI section.
 *
 * @param array<int|string, array<string, mixed>> $postGroup ce_synthetic_target POST payload
 */
function ce_synthetic_target_save_from_post(int $internal_risk_id, array $postGroup): bool
{
    if ($internal_risk_id <= 0 || $postGroup === []) {
        return false;
    }

    if (!function_exists('ce_ui_parse_post_row_values')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring_ui.php');
    }

    $saved = false;
    foreach ($postGroup as $control_id_raw => $values) {
        if (!is_array($values)) {
            continue;
        }
        $control_id = (int) $control_id_raw;
        if ($control_id <= 0) {
            continue;
        }

        $parsed = ce_ui_parse_post_row_values($values, $internal_risk_id);
        if ($parsed === null) {
            continue;
        }

        $result = ce_synthetic_target_update_ce(
            $internal_risk_id,
            $control_id,
            (float) $parsed['el'],
            (float) $parsed['ei']
        );
        if (!empty($result['ok'])) {
            $saved = true;
        }
    }

    return $saved;
}

/**
 * Update map, risk_scoring CE_target, and planned RCE for one synthetic control.
 *
 * @return array{ok: bool, error?: string, applied_L?: float, applied_I?: float}
 */
function ce_synthetic_target_update_ce(
    int $internal_risk_id,
    int $control_id,
    float $ce_target_l,
    float $ce_target_i
): array {
    if ($internal_risk_id <= 0 || $control_id <= 0) {
        return ['ok' => false, 'error' => 'invalid_args'];
    }

    ce_control_helper_schema_ensure();

    $allowed = ce_target_synthetic_control_ids($internal_risk_id);
    if (!in_array($control_id, $allowed, true)) {
        return ['ok' => false, 'error' => 'not_synthetic'];
    }

    $ce_target_l = max(0.0, min(1.0, round($ce_target_l, 6)));
    $ce_target_i = max(0.0, min(1.0, round($ce_target_i, 6)));

    if (!function_exists('ce_load_control_effectiveness')) {
        require_once realpath(__DIR__ . '/ce_mitigation_controls_ui.php');
    }
    $applied = ce_synthetic_target_planned_effectiveness(
        $ce_target_l,
        $ce_target_i,
        ce_load_control_effectiveness($internal_risk_id)['current'] ?? []
    );

    $db = db_open();
    try {
        if (field_exists_in_table('ce_l_target', 'risk_scoring')) {
            $extra = '';
            $bind = [
                ':ce_l' => $ce_target_l,
                ':ce_i' => $ce_target_i,
                ':id' => $internal_risk_id,
            ];
            if (field_exists_in_table('ce_source', 'risk_scoring')) {
                $extra .= ', ce_source = :src';
                $bind[':src'] = 'synthetic_target_ui';
            }
            $upd = $db->prepare("
                UPDATE risk_scoring
                   SET ce_l_target = :ce_l,
                       ce_i_target = :ce_i
                       {$extra}
                 WHERE id = :id
            ");
            $upd->execute($bind);
        }

        ce_synthetic_target_fix_ensure_map(
            $internal_risk_id,
            $control_id,
            $ce_target_l,
            $ce_target_i,
            (float) $applied['el'],
            (float) $applied['ei'],
            $db,
            false
        );
    } finally {
        db_close($db);
    }

    $rce = ce_synthetic_target_fix_ensure_planned_rce(
        $internal_risk_id,
        $control_id,
        $ce_target_l,
        $ce_target_i,
        false
    );
    if (in_array('rce_upsert_failed', $rce, true)) {
        return ['ok' => false, 'error' => 'rce_upsert_failed'];
    }

    $display_id = function_exists('get_display_risk_id')
        ? (int) get_display_risk_id($internal_risk_id)
        : $internal_risk_id;
    if ($display_id > 0) {
        if (function_exists('ce_risk_bust_score_caches')) {
            require_once realpath(__DIR__ . '/ce_risk_calculator.php');
            ce_risk_bust_score_caches($display_id);
        }
        if (function_exists('persist_risk_scores_from_ce')) {
            persist_risk_scores_from_ce($display_id);
        } elseif (function_exists('persist_risk_scores_v2')) {
            require_once realpath(__DIR__ . '/ce_risk_scoring_v2.php');
            persist_risk_scores_v2($display_id);
        }
    }

    return [
        'ok' => true,
        'applied_L' => (float) $applied['el'],
        'applied_I' => (float) $applied['ei'],
    ];
}

/**
 * Validate pipeline target CE matches stored CE_target after synthetic insert.
 *
 * @param array<int, array<string, mixed>> $current_controls
 * @param array<int, array<string, mixed>> $planned_row
 */
function ce_synthetic_target_validate_pipeline(
    array $current_controls,
    array $planned_row,
    float $expected_l,
    float $expected_i,
    float $tolerance = 0.0001
): bool {
    $stages = compute_ce_pipeline_stages($current_controls, $planned_row);
    $got_l = (float) ($stages['CE_L_target'] ?? 0);
    $got_i = (float) ($stages['CE_I_target'] ?? 0);

    return abs($got_l - $expected_l) <= $tolerance && abs($got_i - $expected_i) <= $tolerance;
}

/**
 * Create synthetic target control using scalar CE_target (same value on L and I axes).
 *
 * @return array<string, mixed>
 */
function create_synthetic_target_control(int $risk_id, float $ce_target, array $options = []): array
{
    return create_synthetic_target_control_axes($risk_id, $ce_target, $ce_target, $options);
}

/**
 * Create framework control + mitigation link + planned RCE for one risk.
 *
 * @return array<string, mixed>
 */
function create_synthetic_target_control_axes(int $risk_id, float $ce_target_l, float $ce_target_i, array $options = []): array
{
    $internal = $risk_id;
    if (function_exists('risk_parse_input_id')) {
        $internal = risk_parse_input_id($risk_id);
    }

    if ($internal <= 0) {
        return ['ok' => false, 'risk_id' => $risk_id, 'error' => 'invalid_risk'];
    }

    if (!ce_control_helper_schema_ensure()) {
        return ['ok' => false, 'risk_id' => $internal, 'error' => 'schema_not_ready'];
    }

    if (empty($options['force_rebuild']) && has_synthetic_target_control($internal)) {
        return ['ok' => true, 'risk_id' => $internal, 'action' => 'SKIPPED', 'reason' => 'already_exists'];
    }

    $ce_target_l = max(0.0, min(1.0, $ce_target_l));
    $ce_target_i = max(0.0, min(1.0, $ce_target_i));
    if ($ce_target_l <= CE_SYNTHETIC_TARGET_EPS && $ce_target_i <= CE_SYNTHETIC_TARGET_EPS) {
        return ['ok' => true, 'risk_id' => $internal, 'action' => 'SKIPPED', 'reason' => 'ce_target_zero'];
    }

    $other_planned = ce_synthetic_target_non_synthetic_planned($internal);
    if ($other_planned !== [] && empty($options['ignore_other_planned'])) {
        return [
            'ok' => true,
            'risk_id' => $internal,
            'action' => 'SKIPPED',
            'reason' => 'has_real_planned_controls',
            'planned_count' => count($other_planned),
        ];
    }

    $dry_run = !empty($options['dry_run']);
    $user_id = (int) ($options['user_id'] ?? 0);
    $row = ce_synthetic_target_load_risk_row($internal);
    $controls = ce_load_control_effectiveness($internal);
    $current = $controls['current'] ?? [];
    $applied = ce_synthetic_target_planned_effectiveness($ce_target_l, $ce_target_i, $current);

    $planned_probe = [[
        'control_id' => 1,
        'effectiveness_likelihood' => $applied['el'],
        'effectiveness_impact' => $applied['ei'],
    ]];
    if (!ce_synthetic_target_validate_pipeline($current, $planned_probe, $ce_target_l, $ce_target_i)
        && empty($options['allow_pipeline_drift'])
    ) {
        return [
            'ok' => false,
            'risk_id' => $internal,
            'error' => 'pipeline_validation_failed',
            'CE_target_L' => $ce_target_l,
            'CE_target_I' => $ce_target_i,
            'applied_L' => $applied['el'],
            'applied_I' => $applied['ei'],
        ];
    }

    if ($dry_run) {
        return [
            'ok' => true,
            'risk_id' => $internal,
            'action' => 'CREATED',
            'dry_run' => true,
            'CE_target_L' => $ce_target_l,
            'CE_target_I' => $ce_target_i,
            'applied_L' => $applied['el'],
            'applied_I' => $applied['ei'],
        ];
    }

    $display_id = function_exists('get_display_risk_id') ? get_display_risk_id($internal) : $internal;
    $description = 'Synthetic target control generated during CE migration (Phase 5/6). '
        . 'Represents desired future control effectiveness.';
    $control_number = CE_SYNTHETIC_TARGET_CONTROL_NUMBER_PREFIX . $display_id;
    $short_name = CE_SYNTHETIC_TARGET_CONTROL_NAME;

    $db = db_open();
    try {
        $db->beginTransaction();

        $cols = [
            'short_name', 'long_name', 'description', 'control_number',
            'control_status', 'deleted', 'control_origin', 'migration_source',
        ];
        $vals = [
            ':short_name', ':long_name', ':description', ':control_number',
            '1', '0', ':control_origin', ':migration_source',
        ];

        if (field_exists_in_table('ce_design_percent', 'framework_controls')) {
            $cols[] = 'ce_design_percent';
            $vals[] = '1';
        }
        if (function_exists('ce_design_has_split_de_columns') && ce_design_has_split_de_columns()) {
            $cols[] = 'de_l';
            $cols[] = 'de_i';
            $vals[] = '100';
            $vals[] = '100';
        }
        if (field_exists_in_table('lifecycle_status', 'framework_controls')) {
            $cols[] = 'lifecycle_status';
            $vals[] = "'active'";
        }
        if (field_exists_in_table('definition_source', 'framework_controls')) {
            $cols[] = 'definition_source';
            $vals[] = "'imported'";
        }

        $sql = 'INSERT INTO framework_controls (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $vals) . ')';
        $stmt = $db->prepare($sql);
        $stmt->bindValue(':short_name', $short_name, PDO::PARAM_STR);
        $stmt->bindValue(':long_name', $short_name, PDO::PARAM_STR);
        $stmt->bindValue(':description', $description, PDO::PARAM_STR);
        $stmt->bindValue(':control_number', $control_number, PDO::PARAM_STR);
        $stmt->bindValue(':control_origin', CE_SYNTHETIC_TARGET_CONTROL_ORIGIN, PDO::PARAM_STR);
        $stmt->bindValue(':migration_source', CE_SYNTHETIC_TARGET_MIGRATION_SOURCE, PDO::PARAM_STR);
        $stmt->execute();
        $control_id = (int) $db->lastInsertId();
        if ($control_id <= 0) {
            throw new RuntimeException('framework_controls insert failed');
        }

        $mitigation_id = ce_import_ensure_mitigation($internal, $user_id);
        if ($mitigation_id > 0) {
            ce_implicit_link_to_mitigation($mitigation_id, $control_id);
        }

        $map = $db->prepare("
            INSERT INTO risk_synthetic_target_map
                (risk_id, control_id, ce_target_l, ce_target_i, ce_applied_l, ce_applied_i, migration_source, created_by)
            VALUES
                (:rid, :cid, :tl, :ti, :al, :ai, :src, :uid)
        ");
        $map->execute([
            ':rid' => $internal,
            ':cid' => $control_id,
            ':tl' => round($ce_target_l, 6),
            ':ti' => round($ce_target_i, 6),
            ':al' => round($applied['el'], 6),
            ':ai' => round($applied['ei'], 6),
            ':src' => CE_SYNTHETIC_TARGET_MIGRATION_SOURCE,
            ':uid' => $user_id,
        ]);

        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        db_close($db);

        return ['ok' => false, 'risk_id' => $internal, 'error' => $e->getMessage()];
    }
    db_close($db);

    $seen = [];
    $upserted = ce_upsert_control_effectiveness(
        $internal,
        $control_id,
        $applied['el'],
        $applied['ei'],
        'planned',
        $seen,
        null,
        null,
        'calculated',
        'calculated',
        'calculated',
        'Synthetic target control (Phase 5/6 CE migration)',
        'Synthetic target control (Phase 5/6 CE migration)',
        null,
        null,
        null,
        null,
        null,
        null,
        true
    );

    if (!$upserted) {
        return ['ok' => false, 'risk_id' => $internal, 'control_id' => $control_id, 'error' => 'rce_upsert_failed'];
    }

    if (field_exists_in_table('control_origin', 'risk_control_effectiveness')) {
        $cmGuard = field_exists_in_table('cm_risk_control_assessment_id', 'risk_control_effectiveness')
            ? ' AND cm_risk_control_assessment_id IS NULL'
            : '';
        $db = db_open();
        $upd = $db->prepare("
            UPDATE risk_control_effectiveness
               SET control_origin = :origin
             WHERE risk_id = :rid AND control_id = :cid AND status = 'planned'{$cmGuard}
        ");
        $upd->execute([
            ':origin' => CE_SYNTHETIC_TARGET_CONTROL_ORIGIN,
            ':rid' => $internal,
            ':cid' => $control_id,
        ]);
        db_close($db);
    }

    if (function_exists('ce_synthetic_target_fix_ensure_risk_controls')) {
        $db = db_open();
        ce_synthetic_target_fix_ensure_risk_controls($internal, $control_id, $db, false);
        db_close($db);
    }

    // Baseline columns superseded by the synthetic planned control — clear without touching ce_l/i_target.
    if ($row !== null
        && function_exists('ce_target_baseline_from_row')
        && ce_target_baseline_from_row($row) !== null
        && field_exists_in_table('target_ce_baseline_l', 'risk_scoring')
    ) {
        $db = db_open();
        $clr = $db->prepare('
            UPDATE risk_scoring
               SET target_ce_baseline_l = NULL,
                   target_ce_baseline_i = NULL
             WHERE id = :id
        ');
        $clr->execute([':id' => $internal]);
        db_close($db);
    }

    if (function_exists('persist_risk_scores_from_ce')) {
        persist_risk_scores_from_ce($display_id);
    } elseif (function_exists('persist_risk_scores_v2')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring_v2.php');
        persist_risk_scores_v2($display_id);
    }

    return [
        'ok' => true,
        'risk_id' => $internal,
        'display_id' => $display_id,
        'control_id' => $control_id,
        'action' => 'CREATED',
        'CE_target_L' => $ce_target_l,
        'CE_target_I' => $ce_target_i,
        'applied_L' => $applied['el'],
        'applied_I' => $applied['ei'],
    ];
}

/**
 * Scan + migrate all eligible risks.
 *
 * @param array<string, mixed> $options
 * @return array<string, mixed>
 */
function ce_synthetic_target_migration_run(array $options = []): array
{
    ce_control_helper_schema_ensure();

    $limit = max(0, (int) ($options['limit'] ?? 0));
    $dry_run = !empty($options['dry_run']);
    $user_id = (int) ($options['user_id'] ?? 0);

    $db = db_open();
    $sql = 'SELECT id FROM risks ORDER BY id ASC';
    if ($limit > 0) {
        $sql .= ' LIMIT ' . $limit;
    }
    $risk_ids = array_map('intval', $db->query($sql)->fetchAll(PDO::FETCH_COLUMN) ?: []);
    db_close($db);

    $stats = ['scanned' => 0, 'created' => 0, 'skipped' => 0, 'failed' => 0];
    $rows = [];

    foreach ($risk_ids as $internal) {
        $stats['scanned']++;
        $resolved = ce_synthetic_target_resolve_ce($internal);
        $ce_l = (float) ($resolved['CE_L'] ?? 0);
        $ce_i = (float) ($resolved['CE_I'] ?? 0);
        $ce_scalar = max($ce_l, $ce_i);

        if ($ce_scalar <= CE_SYNTHETIC_TARGET_EPS) {
            $stats['skipped']++;
            $rows[] = [
                'risk_id' => $internal,
                'CE_target' => round($ce_scalar, 4),
                'action' => 'SKIPPED',
                'reason' => 'ce_target_zero',
            ];
            continue;
        }

        if (has_synthetic_target_control($internal)) {
            $stats['skipped']++;
            $rows[] = [
                'risk_id' => $internal,
                'CE_target' => round($ce_scalar, 4),
                'action' => 'SKIPPED',
                'reason' => 'already_exists',
            ];
            continue;
        }

        $result = create_synthetic_target_control_axes($internal, $ce_l, $ce_i, [
            'dry_run' => $dry_run,
            'user_id' => $user_id,
        ]);

        $action = (string) ($result['action'] ?? '');
        if (!empty($result['ok']) && $action === 'CREATED') {
            $stats['created']++;
        } elseif (!empty($result['ok'])) {
            $stats['skipped']++;
            $action = 'SKIPPED';
        } else {
            $stats['failed']++;
            $action = 'FAILED';
        }

        $rows[] = [
            'risk_id' => $internal,
            'CE_target' => round($ce_scalar, 4),
            'CE_target_L' => round($ce_l, 4),
            'CE_target_I' => round($ce_i, 4),
            'action' => $action,
            'reason' => $result['reason'] ?? $result['error'] ?? null,
            'control_id' => $result['control_id'] ?? null,
        ];
    }

    return [
        'ok' => $stats['failed'] === 0,
        'dry_run' => $dry_run,
        'stats' => $stats,
        'rows' => $rows,
    ];
}

/**
 * Detect risk↔control link tables present in this deployment.
 *
 * @return array<string, bool>
 */
function ce_synthetic_target_audit_link_sources(): array
{
    return [
        'risk_control_effectiveness' => function_exists('table_exists') && table_exists('risk_control_effectiveness'),
        'mitigation_to_controls' => function_exists('table_exists') && table_exists('mitigation_to_controls'),
        'risk_controls' => function_exists('table_exists') && table_exists('risk_controls'),
        'ce_risk_controls' => function_exists('table_exists') && table_exists('ce_risk_controls'),
        'risk_mitigation_controls' => function_exists('table_exists') && table_exists('risk_mitigation_controls'),
    ];
}

/**
 * Planned RCE status column name (mbrisk uses `status`, not `effectiveness_status`).
 */
function ce_synthetic_target_audit_rce_planned_column(): string
{
    if (function_exists('field_exists_in_table')
        && table_exists('risk_control_effectiveness')
        && field_exists_in_table('effectiveness_status', 'risk_control_effectiveness')
    ) {
        return 'effectiveness_status';
    }

    return 'status';
}

/**
 * Load synthetic_target controls indexed by risk_id (from map + RCE + origin heuristics).
 *
 * @return array{
 *   maps: array<int, array<string, mixed>>,
 *   controls_by_risk: array<int, list<int>>,
 *   controls: array<int, array<string, mixed>>,
 *   orphans: list<int>
 * }
 */
function ce_synthetic_target_audit_load_catalog($db = null): array
{
    $owned = false;
    if ($db === null) {
        $db = db_open();
        $owned = true;
    }

    $maps = [];
    if (table_exists('risk_synthetic_target_map')) {
        $rows = $db->query('SELECT * FROM risk_synthetic_target_map ORDER BY risk_id ASC')->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as $row) {
            $rid = (int) ($row['risk_id'] ?? 0);
            if ($rid > 0) {
                $maps[$rid] = $row;
            }
        }
    }

    $controls = [];
    $controls_by_risk = [];

    if (table_exists('framework_controls')) {
        $origin_clause = field_exists_in_table('control_origin', 'framework_controls')
            ? "fc.control_origin = '" . CE_SYNTHETIC_TARGET_CONTROL_ORIGIN . "'"
            : "fc.control_number LIKE '" . CE_SYNTHETIC_TARGET_CONTROL_NUMBER_PREFIX . "%'";

        $sql = "
            SELECT fc.id, fc.short_name, fc.control_number, fc.deleted,
                   fc.control_origin, fc.migration_source
            FROM framework_controls fc
            WHERE fc.deleted = 0
              AND ({$origin_clause})
        ";
        foreach ($db->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [] as $fc) {
            $cid = (int) ($fc['id'] ?? 0);
            if ($cid <= 0) {
                continue;
            }
            $controls[$cid] = $fc;
        }
    }

    if (table_exists('risk_control_effectiveness')) {
        $sql = '
            SELECT rce.risk_id, rce.control_id
            FROM risk_control_effectiveness rce
            WHERE rce.control_id IS NOT NULL AND rce.control_id > 0
        ';
        foreach ($db->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [] as $rce) {
            $rid = (int) ($rce['risk_id'] ?? 0);
            $cid = (int) ($rce['control_id'] ?? 0);
            if ($rid <= 0 || $cid <= 0 || !isset($controls[$cid])) {
                continue;
            }
            $controls_by_risk[$rid][] = $cid;
        }
    }

    foreach ($maps as $rid => $map) {
        $cid = (int) ($map['control_id'] ?? 0);
        if ($cid > 0) {
            $controls_by_risk[$rid][] = $cid;
            if (!isset($controls[$cid]) && table_exists('framework_controls')) {
                $check = $db->prepare(
                    'SELECT id, short_name, control_number, deleted, control_origin, migration_source
                     FROM framework_controls WHERE id = :id LIMIT 1'
                );
                $check->execute([':id' => $cid]);
                $fc = $check->fetch(PDO::FETCH_ASSOC);
                if ($fc && (int) ($fc['deleted'] ?? 0) === 0) {
                    $controls[$cid] = $fc;
                }
            }
        }
    }

    foreach ($controls_by_risk as $rid => $ids) {
        $controls_by_risk[$rid] = array_values(array_unique(array_map('intval', $ids)));
    }

    $orphans = ce_synthetic_target_audit_find_orphans($db, array_keys($controls), ce_synthetic_target_audit_link_sources());

    if ($owned) {
        db_close($db);
    }

    return [
        'maps' => $maps,
        'controls_by_risk' => $controls_by_risk,
        'controls' => $controls,
        'orphans' => $orphans,
    ];
}

/**
 * Distinct control_id values linked in an optional join table (audit helper).
 *
 * @param list<int> $control_ids
 * @return list<int>
 */
function ce_synthetic_target_audit_distinct_linked_ids($db, string $table, array $control_ids): array
{
    $allowed = [
        'risk_controls',
        'ce_risk_controls',
        'mitigation_to_controls',
        'risk_mitigation_controls',
        'risk_control_effectiveness',
        'risk_synthetic_target_map',
    ];
    if (!in_array($table, $allowed, true) || $control_ids === []) {
        return [];
    }

    $id_list = implode(',', array_map('intval', $control_ids));
    if ($id_list === '') {
        return [];
    }

    try {
        $rows = $db->query(
            "SELECT DISTINCT control_id FROM {$table} WHERE control_id IN ({$id_list})"
        )->fetchAll(PDO::FETCH_COLUMN) ?: [];
    } catch (Throwable $e) {
        // table_exists() is optimistic during ce_render_safe light render.
        return [];
    }

    return array_values(array_unique(array_map('intval', $rows)));
}

/**
 * Synthetic controls with no structural link to any risk.
 *
 * @param list<int> $control_ids
 * @param array<string, bool> $link_sources
 * @return list<int>
 */
function ce_synthetic_target_audit_find_orphans($db, array $control_ids, array $link_sources): array
{
    if ($control_ids === []) {
        return [];
    }

    $linked = [];
    $link_tables = [
        'risk_controls' => 'risk_controls',
        'ce_risk_controls' => 'ce_risk_controls',
        'mitigation_to_controls' => 'mitigation_to_controls',
        'risk_mitigation_controls' => 'risk_mitigation_controls',
        'risk_control_effectiveness' => 'risk_control_effectiveness',
    ];

    foreach ($link_tables as $source_key => $table) {
        if (empty($link_sources[$source_key])) {
            continue;
        }
        foreach (ce_synthetic_target_audit_distinct_linked_ids($db, $table, $control_ids) as $cid) {
            $linked[$cid] = true;
        }
    }

    if (table_exists('risk_synthetic_target_map')) {
        foreach (ce_synthetic_target_audit_distinct_linked_ids($db, 'risk_synthetic_target_map', $control_ids) as $cid) {
            $linked[$cid] = true;
        }
    }

    $orphans = [];
    foreach ($control_ids as $cid) {
        if (empty($linked[(int) $cid])) {
            $orphans[] = (int) $cid;
        }
    }

    return $orphans;
}

/**
 * @return list<string>
 */
function ce_synthetic_target_audit_link_flags(int $risk_id, int $control_id, $db, array $link_sources): array
{
    $found = false;

    if (!empty($link_sources['risk_controls'])) {
        $stmt = $db->prepare('SELECT 1 FROM risk_controls WHERE risk_id = :rid AND control_id = :cid LIMIT 1');
        $stmt->execute([':rid' => $risk_id, ':cid' => $control_id]);
        if ($stmt->fetchColumn()) {
            $found = true;
        }
    }

    if (!empty($link_sources['ce_risk_controls'])) {
        $stmt = $db->prepare('SELECT 1 FROM ce_risk_controls WHERE risk_id = :rid AND control_id = :cid LIMIT 1');
        $stmt->execute([':rid' => $risk_id, ':cid' => $control_id]);
        if ($stmt->fetchColumn()) {
            $found = true;
        }
    }

    if (!empty($link_sources['mitigation_to_controls']) && table_exists('mitigations')) {
        $stmt = $db->prepare('
            SELECT 1
            FROM mitigations m
            INNER JOIN mitigation_to_controls mtc ON mtc.mitigation_id = m.id
            WHERE m.risk_id = :rid AND mtc.control_id = :cid
            LIMIT 1
        ');
        $stmt->execute([':rid' => $risk_id, ':cid' => $control_id]);
        if ($stmt->fetchColumn()) {
            $found = true;
        }
    }

    if (!empty($link_sources['risk_mitigation_controls'])) {
        $stmt = $db->prepare('
            SELECT 1 FROM risk_mitigation_controls
            WHERE control_id = :cid
            LIMIT 1
        ');
        $stmt->execute([':cid' => $control_id]);
        if ($stmt->fetchColumn()) {
            $found = true;
        }
    }

    if (!$found) {
        return ['NOT_LINKED_TO_RISK'];
    }

    return [];
}

/**
 * @return list<string>
 */
function ce_synthetic_target_audit_rce_flags(int $risk_id, int $control_id, $db): array
{
    if (!table_exists('risk_control_effectiveness')) {
        return ['MISSING_PLANNED_RCE'];
    }

    $col = ce_synthetic_target_audit_rce_planned_column();
    $stmt = $db->prepare("
        SELECT effectiveness_likelihood, effectiveness_impact
        FROM risk_control_effectiveness
        WHERE risk_id = :rid AND control_id = :cid AND {$col} = 'planned'
        LIMIT 1
    ");
    $stmt->execute([':rid' => $risk_id, ':cid' => $control_id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return ['MISSING_PLANNED_RCE'];
    }

    $el = (float) ($row['effectiveness_likelihood'] ?? 0);
    $ei = (float) ($row['effectiveness_impact'] ?? 0);
    if ($el <= CE_SYNTHETIC_TARGET_EPS && $ei <= CE_SYNTHETIC_TARGET_EPS) {
        return ['MISSING_PLANNED_RCE', 'RCE_ZERO_EFFECTIVENESS'];
    }

    return [];
}

/**
 * Suggest remediation actions for detected issue codes (no DB writes).
 *
 * @param list<string> $issues
 * @return list<string>
 */
function ce_synthetic_target_audit_fix_suggestions(array $issues): array
{
    $suggestions = [];
    foreach ($issues as $issue) {
        switch ($issue) {
            case 'MISSING_TARGET_CONTROL':
            case 'CE_TARGET_REQUIRES_SYNTHETIC':
                $suggestions[] = 'Run: php scripts/migrations/add_synthetic_target_controls.php';
                break;
            case 'MISSING_MAP_ENTRY':
            case 'CONTROL_WITHOUT_MAP':
                $suggestions[] = 'Re-run migration or insert risk_synthetic_target_map row for risk/control pair';
                break;
            case 'MAP_WITHOUT_CONTROL':
                $suggestions[] = 'Remove stale map row or recreate framework_controls record';
                break;
            case 'NOT_LINKED_TO_RISK':
            case 'CONTROL_NOT_IN_MITIGATION':
                $suggestions[] = 'Link via mitigation_to_controls (ce_implicit_link_to_mitigation) or risk_controls';
                break;
            case 'MISSING_PLANNED_RCE':
            case 'RCE_ZERO_EFFECTIVENESS':
            case 'MISSING_RCE_RISK_ROW':
            case 'PIPELINE_BROKEN_NO_PLANNED_ROW':
                $suggestions[] = 'Upsert planned RCE via ce_upsert_control_effectiveness(..., status=planned)';
                break;
            case 'CONTROL_NOT_IN_RISK_CONTROLS':
                $suggestions[] = 'Insert risk_controls row so control appears in UI catalogs';
                break;
            case 'DUPLICATE_TARGET_CONTROLS':
                $suggestions[] = 'Keep one synthetic_target control; delete extras and fix map';
                break;
            case 'PIPELINE_DRIFT':
                $suggestions[] = 'Recalculate planned OCE via ce_synthetic_target_planned_effectiveness and persist RCE';
                break;
            case 'ORPHAN_CONTROL':
                $suggestions[] = 'Delete orphan framework_controls or link to correct risk';
                break;
            case 'UNEXPECTED_SYNTHETIC':
                $suggestions[] = 'Review risk CE_target=0; remove synthetic if not needed';
                break;
        }
    }

    return array_values(array_unique($suggestions));
}

/**
 * Full DB audit of synthetic target controls + CE pipeline integrity.
 *
 * @param array<string, mixed> $options limit, validate_pipeline, include_zero_ce
 * @return array<string, mixed>
 */
function ce_synthetic_target_audit_run(array $options = []): array
{
    $limit = max(0, (int) ($options['limit'] ?? 0));
    $validate_pipeline = !array_key_exists('validate_pipeline', $options) || !empty($options['validate_pipeline']);
    $include_zero_ce = !empty($options['include_zero_ce']);
    $suggest_fixes = !empty($options['suggest_fixes']);

    $link_sources = ce_synthetic_target_audit_link_sources();
    $db = db_open();
    $catalog = ce_synthetic_target_audit_load_catalog($db);

    $sql = 'SELECT id FROM risks ORDER BY id ASC';
    if ($limit > 0) {
        $sql .= ' LIMIT ' . $limit;
    }
    $risk_ids = array_map('intval', $db->query($sql)->fetchAll(PDO::FETCH_COLUMN) ?: []);

    $rows = [];
    $issue_counts = [];
    $ok = 0;
    $error = 0;
    $requires_synthetic = 0;

    foreach ($risk_ids as $internal) {
        $resolved = ce_synthetic_target_resolve_ce($internal);
        $ce_l = (float) ($resolved['CE_L'] ?? 0);
        $ce_i = (float) ($resolved['CE_I'] ?? 0);
        $ce_scalar = max($ce_l, $ce_i);
        $needs_synthetic = $ce_scalar > CE_SYNTHETIC_TARGET_EPS;

        if (!$needs_synthetic && !$include_zero_ce) {
            $synthetic_ids = $catalog['controls_by_risk'][$internal] ?? [];
            if ($synthetic_ids === []) {
                continue;
            }
        }

        if ($needs_synthetic) {
            $requires_synthetic++;
        }

        $issues = [];
        $control_ids = $catalog['controls_by_risk'][$internal] ?? [];
        $map = $catalog['maps'][$internal] ?? null;
        $mapped_cid = $map !== null ? (int) ($map['control_id'] ?? 0) : 0;

        if ($needs_synthetic && $control_ids === []) {
            $issues[] = 'MISSING_TARGET_CONTROL';
            $issues[] = 'CE_TARGET_REQUIRES_SYNTHETIC';
        }

        if ($needs_synthetic && $map === null) {
            $issues[] = 'MISSING_MAP_ENTRY';
        }

        if ($map !== null && $mapped_cid > 0 && !isset($catalog['controls'][$mapped_cid])) {
            $issues[] = 'MAP_WITHOUT_CONTROL';
        }

        if ($control_ids !== [] && $map === null) {
            $issues[] = 'CONTROL_WITHOUT_MAP';
        }

        if (count($control_ids) > 1) {
            $issues[] = 'DUPLICATE_TARGET_CONTROLS';
        }

        if (!$needs_synthetic && $control_ids !== []) {
            $issues[] = 'UNEXPECTED_SYNTHETIC';
        }

        $primary_cid = $mapped_cid > 0 ? $mapped_cid : ($control_ids[0] ?? 0);

        if ($primary_cid > 0) {
            $issues = array_merge($issues, ce_synthetic_target_audit_link_flags($internal, $primary_cid, $db, $link_sources));
            $issues = array_merge($issues, ce_synthetic_target_audit_rce_flags($internal, $primary_cid, $db));

            if (!empty($link_sources['risk_control_effectiveness'])) {
                $stmt = $db->prepare('
                    SELECT 1 FROM risk_control_effectiveness
                    WHERE risk_id = :rid AND control_id = :cid LIMIT 1
                ');
                $stmt->execute([':rid' => $internal, ':cid' => $primary_cid]);
                if (!$stmt->fetchColumn()) {
                    $issues[] = 'MISSING_RCE_RISK_ROW';
                }
            }

            if (!empty($link_sources['risk_controls'])) {
                $stmt = $db->prepare('SELECT 1 FROM risk_controls WHERE risk_id = :rid AND control_id = :cid LIMIT 1');
                $stmt->execute([':rid' => $internal, ':cid' => $primary_cid]);
                if (!$stmt->fetchColumn()) {
                    $issues[] = 'CONTROL_NOT_IN_RISK_CONTROLS';
                }
            }

            if (!empty($link_sources['mitigation_to_controls']) && table_exists('mitigations')) {
                $stmt = $db->prepare('
                    SELECT 1 FROM mitigations m
                    INNER JOIN mitigation_to_controls mtc ON mtc.mitigation_id = m.id
                    WHERE m.risk_id = :rid AND mtc.control_id = :cid LIMIT 1
                ');
                $stmt->execute([':rid' => $internal, ':cid' => $primary_cid]);
                if (!$stmt->fetchColumn()) {
                    $issues[] = 'CONTROL_NOT_IN_MITIGATION';
                }
            }

            if ($validate_pipeline && $needs_synthetic && function_exists('ce_load_control_effectiveness')) {
                $controls = ce_load_control_effectiveness($internal);
                $current = $controls['current'] ?? [];
                $planned = [];
                foreach ($controls['planned'] ?? [] as $row) {
                    if (is_array($row) && (int) ($row['control_id'] ?? 0) === $primary_cid) {
                        $planned[] = $row;
                    }
                }
                if ($planned === []) {
                    $issues[] = 'PIPELINE_BROKEN_NO_PLANNED_ROW';
                } elseif (!ce_synthetic_target_validate_pipeline($current, $planned, $ce_l, $ce_i, 0.001)) {
                    if (ce_synthetic_target_baseline_reachable($ce_l, $ce_i, $current)) {
                        $issues[] = 'PIPELINE_DRIFT';
                    } else {
                        $issues[] = 'BASELINE_UNREACHABLE_IN_PIPELINE';
                    }
                }
            }
        } elseif ($needs_synthetic) {
            $issues[] = 'MISSING_PLANNED_RCE';
        }

        $issues = array_values(array_unique($issues));
        foreach ($issues as $flag) {
            $issue_counts[$flag] = ($issue_counts[$flag] ?? 0) + 1;
        }

        $critical_issues = array_values(array_filter(
            $issues,
            static fn (string $i): bool => $i !== 'BASELINE_UNREACHABLE_IN_PIPELINE'
        ));

        $entry = [
            'risk_id' => $internal,
            'CE_target' => round($ce_scalar, 4),
            'CE_target_L' => round($ce_l, 4),
            'CE_target_I' => round($ce_i, 4),
            'requires_synthetic' => $needs_synthetic,
            'control_id' => $primary_cid > 0 ? $primary_cid : null,
            'control_ids' => $control_ids,
            'status' => $critical_issues === [] ? 'OK' : 'ERROR',
        ];
        if ($issues !== []) {
            $entry['issues'] = $issues;
            if ($critical_issues !== []) {
                $error++;
            } else {
                $ok++;
            }
            if ($suggest_fixes) {
                $entry['fix_suggestions'] = ce_synthetic_target_audit_fix_suggestions($issues);
            }
        } else {
            $ok++;
        }

        $rows[] = $entry;
    }

    $global_issues = [];
    foreach ($catalog['orphans'] as $orphan_cid) {
        $global_issues[] = [
            'control_id' => $orphan_cid,
            'status' => 'ERROR',
            'issues' => ['ORPHAN_CONTROL'],
            'fix_suggestions' => $suggest_fixes
                ? ce_synthetic_target_audit_fix_suggestions(['ORPHAN_CONTROL'])
                : [],
        ];
        $issue_counts['ORPHAN_CONTROL'] = ($issue_counts['ORPHAN_CONTROL'] ?? 0) + 1;
    }

    db_close($db);

    ksort($issue_counts);

    return [
        'generated_at' => date('c'),
        'link_sources' => $link_sources,
        'rce_planned_column' => ce_synthetic_target_audit_rce_planned_column(),
        'summary' => [
            'total_risks_scanned' => count($risk_ids),
            'requires_synthetic' => $requires_synthetic,
            'ok' => $ok,
            'error' => $error,
            'orphan_controls' => count($catalog['orphans']),
        ],
        'issue_breakdown' => $issue_counts,
        'risks' => $rows,
        'orphan_controls' => $global_issues,
        'ok' => $error === 0 && $global_issues === [],
    ];
}

/**
 * Parse .env file (non-Laravel) and map MYSQL_* → DB_* for config.php.
 *
 * @return array<string, string>
 */
function ce_synthetic_target_parse_env_file(string $path): array
{
    $vars = [];
    if (!is_readable($path)) {
        return $vars;
    }

    foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        if (!str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = explode('=', $line, 2);
        $key = trim($key);
        $value = trim($value);
        if ($value !== '' && (($value[0] === '"' && str_ends_with($value, '"'))
            || ($value[0] === "'" && str_ends_with($value, "'")))
        ) {
            $value = substr($value, 1, -1);
        }
        $vars[$key] = $value;
    }

    $map = [
        'DB_HOST' => ['DB_HOST', 'DB_HOSTNAME', 'MYSQL_HOST'],
        'DB_PORT' => ['DB_PORT', 'MYSQL_PORT'],
        'DB_DATABASE' => ['DB_DATABASE', 'MYSQL_DATABASE'],
        'DB_USERNAME' => ['DB_USERNAME', 'MYSQL_USER'],
        'DB_PASSWORD' => ['DB_PASSWORD', 'MYSQL_PASSWORD'],
    ];

    $out = [];
    foreach ($map as $canonical => $keys) {
        foreach ($keys as $key) {
            if (isset($vars[$key]) && $vars[$key] !== '') {
                $out[$canonical] = $vars[$key];
                break;
            }
        }
    }

    if (!isset($out['DB_HOST'])) {
        $out['DB_HOST'] = '127.0.0.1';
    }

    return $out;
}

/**
 * Apply parsed env vars to runtime (putenv + $_ENV).
 *
 * @param array<string, string> $vars
 */
function ce_synthetic_target_apply_env(array $vars): void
{
    foreach ($vars as $key => $value) {
        putenv("{$key}={$value}");
        $_ENV[$key] = $value;
    }
    if (isset($vars['DB_HOST'])) {
        putenv('DB_HOSTNAME=' . $vars['DB_HOST']);
        $_ENV['DB_HOSTNAME'] = $vars['DB_HOST'];
    }
}

/**
 * Synthetic target control IDs for one risk (lightweight — safe for UI render).
 *
 * @return list<int>
 */
function ce_synthetic_target_control_ids_for_risk(int $risk_id, $db): array
{
    if ($risk_id <= 0) {
        return [];
    }

    $ids = [];

    if (function_exists('table_exists') && table_exists('risk_synthetic_target_map')) {
        try {
            $stmt = $db->prepare('SELECT control_id FROM risk_synthetic_target_map WHERE risk_id = :rid');
            $stmt->execute([':rid' => $risk_id]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $cid) {
                $cid = (int) $cid;
                if ($cid > 0) {
                    $ids[] = $cid;
                }
            }
        } catch (Throwable $e) {
            error_log('[CE_SYNTHETIC] map lookup failed risk_id=' . $risk_id . ' ' . $e->getMessage());
        }
    }

    if (table_exists('risk_control_effectiveness') && table_exists('framework_controls')) {
        try {
            $planned_col = ce_synthetic_target_audit_rce_planned_column();
            $origin_clause = field_exists_in_table('control_origin', 'framework_controls')
                ? "fc.control_origin = '" . CE_SYNTHETIC_TARGET_CONTROL_ORIGIN . "'"
                : "fc.control_number LIKE '" . CE_SYNTHETIC_TARGET_CONTROL_NUMBER_PREFIX . "%'";

            $sql = "
                SELECT rce.control_id
                FROM risk_control_effectiveness rce
                INNER JOIN framework_controls fc ON fc.id = rce.control_id AND fc.deleted = 0
                WHERE rce.risk_id = :rid
                  AND rce.control_id IS NOT NULL AND rce.control_id > 0
                  AND rce.{$planned_col} = 'planned'
                  AND ({$origin_clause})
            ";
            $stmt = $db->prepare($sql);
            $stmt->execute([':rid' => $risk_id]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $cid) {
                $cid = (int) $cid;
                if ($cid > 0) {
                    $ids[] = $cid;
                }
            }
        } catch (Throwable $e) {
            error_log('[CE_SYNTHETIC] planned synthetic lookup failed risk_id=' . $risk_id . ' ' . $e->getMessage());
        }
    }

    return array_values(array_unique(array_map('intval', $ids)));
}

/**
 * Soft-remove synthetic target artifacts for one risk (does not touch CE_target scalars).
 *
 * @return list<string>
 */
function ce_synthetic_target_fix_purge_risk(int $risk_id, $db, bool $dry_run = false): array
{
    $actions = [];
    $control_ids = ce_synthetic_target_control_ids_for_risk($risk_id, $db);

    if ($control_ids === [] && table_exists('risk_synthetic_target_map')) {
        $stmt = $db->prepare('SELECT control_id FROM risk_synthetic_target_map WHERE risk_id = :rid');
        $stmt->execute([':rid' => $risk_id]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $cid) {
            $control_ids[] = (int) $cid;
        }
        $control_ids = array_values(array_unique($control_ids));
    }

    if ($control_ids === [] && !table_exists('risk_synthetic_target_map')) {
        return $actions;
    }

    if ($dry_run) {
        if ($control_ids !== []) {
            $actions[] = 'purge_controls:' . implode(',', $control_ids);
        }
        $actions[] = 'purge_map_and_planned_rce';

        return $actions;
    }

    if (!$db->inTransaction()) {
        $db->beginTransaction();
        $owned_tx = true;
    } else {
        $owned_tx = false;
    }

    try {
        if (table_exists('risk_synthetic_target_map')) {
            $del = $db->prepare('DELETE FROM risk_synthetic_target_map WHERE risk_id = :rid');
            $del->execute([':rid' => $risk_id]);
            $actions[] = 'deleted_map_rows';
        }

        if (table_exists('risk_control_effectiveness') && $control_ids !== []) {
            $col = ce_synthetic_target_audit_rce_planned_column();
            $in = implode(',', array_map('intval', $control_ids));
            $cmGuard = field_exists_in_table('cm_risk_control_assessment_id', 'risk_control_effectiveness')
                ? ' AND cm_risk_control_assessment_id IS NULL'
                : '';
            $db->exec("
                DELETE FROM risk_control_effectiveness
                WHERE risk_id = {$risk_id}
                  AND control_id IN ({$in})
                  AND {$col} = 'planned'{$cmGuard}
            ");
            $actions[] = 'deleted_planned_rce';
        }

        foreach ($control_ids as $cid) {
            if (table_exists('framework_controls')) {
                $upd = $db->prepare('UPDATE framework_controls SET deleted = 1 WHERE id = :id');
                $upd->execute([':id' => $cid]);
            }
            if (table_exists('mitigation_to_controls')) {
                $del = $db->prepare('DELETE FROM mitigation_to_controls WHERE control_id = :cid');
                $del->execute([':cid' => $cid]);
            }
            if (table_exists('risk_controls')) {
                $del = $db->prepare('DELETE FROM risk_controls WHERE risk_id = :rid AND control_id = :cid');
                $del->execute([':rid' => $risk_id, ':cid' => $cid]);
            }
            $actions[] = 'soft_deleted_control:' . $cid;
        }

        if ($owned_tx) {
            $db->commit();
        }
    } catch (Throwable $e) {
        if ($owned_tx && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }

    return $actions;
}

/**
 * Ensure risk_synthetic_target_map row exists.
 *
 * @return list<string>
 */
function ce_synthetic_target_fix_ensure_map(
    int $risk_id,
    int $control_id,
    float $ce_l,
    float $ce_i,
    float $applied_l,
    float $applied_i,
    $db,
    bool $dry_run = false
): array {
    if (!table_exists('risk_synthetic_target_map')) {
        return ['map_table_missing'];
    }

    $stmt = $db->prepare('SELECT id FROM risk_synthetic_target_map WHERE risk_id = :rid LIMIT 1');
    $stmt->execute([':rid' => $risk_id]);
    if ($stmt->fetchColumn()) {
        if ($dry_run) {
            return ['map_exists'];
        }
        $upd = $db->prepare('
            UPDATE risk_synthetic_target_map
               SET control_id = :cid,
                   ce_target_l = :tl,
                   ce_target_i = :ti,
                   ce_applied_l = :al,
                   ce_applied_i = :ai,
                   migration_source = :src
             WHERE risk_id = :rid
        ');
        $upd->execute([
            ':rid' => $risk_id,
            ':cid' => $control_id,
            ':tl' => round($ce_l, 6),
            ':ti' => round($ce_i, 6),
            ':al' => round($applied_l, 6),
            ':ai' => round($applied_i, 6),
            ':src' => CE_SYNTHETIC_TARGET_MIGRATION_SOURCE,
        ]);

        return ['updated_map'];
    }

    if ($dry_run) {
        return ['insert_map'];
    }

    $ins = $db->prepare('
        INSERT INTO risk_synthetic_target_map
            (risk_id, control_id, ce_target_l, ce_target_i, ce_applied_l, ce_applied_i, migration_source, created_by)
        VALUES
            (:rid, :cid, :tl, :ti, :al, :ai, :src, 0)
    ');
    $ins->execute([
        ':rid' => $risk_id,
        ':cid' => $control_id,
        ':tl' => round($ce_l, 6),
        ':ti' => round($ce_i, 6),
        ':al' => round($applied_l, 6),
        ':ai' => round($applied_i, 6),
        ':src' => CE_SYNTHETIC_TARGET_MIGRATION_SOURCE,
    ]);

    return ['inserted_map'];
}

/**
 * @return list<string>
 */
function ce_synthetic_target_fix_ensure_mitigation_link(int $risk_id, int $control_id, $db, bool $dry_run = false): array
{
    $actions = [];
    if ($control_id <= 0) {
        return ['invalid_control_id'];
    }

    if ($dry_run) {
        return ['link_mitigation'];
    }

    $mitigation_id = ce_import_ensure_mitigation($risk_id, 0);
    if ($mitigation_id > 0) {
        ce_implicit_link_to_mitigation($mitigation_id, $control_id);
        $actions[] = 'linked_mitigation:' . $mitigation_id;
    } else {
        $actions[] = 'mitigation_missing';
    }

    return $actions;
}

/**
 * @return list<string>
 */
function ce_synthetic_target_fix_ensure_risk_controls(int $risk_id, int $control_id, $db, bool $dry_run = false): array
{
    if (!table_exists('risk_controls') || $control_id <= 0) {
        return [];
    }

    $stmt = $db->prepare('SELECT 1 FROM risk_controls WHERE risk_id = :rid AND control_id = :cid LIMIT 1');
    $stmt->execute([':rid' => $risk_id, ':cid' => (string) $control_id]);
    if ($stmt->fetchColumn()) {
        return ['risk_controls_exists'];
    }

    if ($dry_run) {
        return ['insert_risk_controls'];
    }

    $cols = ['risk_id', 'control_id'];
    $vals = [':rid', ':cid'];
    if (field_exists_in_table('phase', 'risk_controls')) {
        $cols[] = 'phase';
        $vals[] = "'target'";
    }
    if (field_exists_in_table('is_active', 'risk_controls')) {
        $cols[] = 'is_active';
        $vals[] = '1';
    }
    if (field_exists_in_table('status', 'risk_controls')) {
        $cols[] = 'status';
        $vals[] = "'active'";
    }

    try {
        $sql = 'INSERT INTO risk_controls (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $vals) . ')';
        $ins = $db->prepare($sql);
        $ins->bindValue(':rid', $risk_id, PDO::PARAM_INT);
        $ins->bindValue(':cid', (string) $control_id, PDO::PARAM_STR);
        $ins->execute();
    } catch (Throwable $e) {
        return ['risk_controls_insert_failed:' . $e->getMessage()];
    }

    return ['inserted_risk_controls'];
}

/**
 * @return array{applied_l: float, applied_i: float}
 */
function ce_synthetic_target_fix_resolve_applied(int $risk_id, float $ce_l, float $ce_i): array
{
    $controls = ce_load_control_effectiveness($risk_id);
    $current = $controls['current'] ?? [];
    $applied = ce_synthetic_target_planned_effectiveness($ce_l, $ce_i, $current);

    return ['applied_l' => (float) $applied['el'], 'applied_i' => (float) $applied['ei']];
}

/**
 * @return list<string>
 */
function ce_synthetic_target_fix_ensure_planned_rce(
    int $risk_id,
    int $control_id,
    float $ce_l,
    float $ce_i,
    bool $dry_run = false
): array {
    if ($control_id <= 0) {
        return ['invalid_control_id'];
    }

    $applied = ce_synthetic_target_fix_resolve_applied($risk_id, $ce_l, $ce_i);
    if ($dry_run) {
        return ['upsert_planned_rce'];
    }

    $seen = [];
    $ok = ce_upsert_control_effectiveness(
        $risk_id,
        $control_id,
        $applied['applied_l'],
        $applied['applied_i'],
        'planned',
        $seen,
        null,
        null,
        'calculated',
        'calculated',
        'calculated',
        'Synthetic target control (Phase 5/6 CE migration — auto-fix)',
        'Synthetic target control (Phase 5/6 CE migration — auto-fix)',
        null,
        null,
        null,
        null,
        null,
        null,
        true
    );

    if (!$ok) {
        return ['rce_upsert_failed'];
    }

    if (field_exists_in_table('control_origin', 'risk_control_effectiveness')) {
        $cmGuard = field_exists_in_table('cm_risk_control_assessment_id', 'risk_control_effectiveness')
            ? ' AND cm_risk_control_assessment_id IS NULL'
            : '';
        $db = db_open();
        $upd = $db->prepare("
            UPDATE risk_control_effectiveness
               SET control_origin = :origin
             WHERE risk_id = :rid AND control_id = :cid AND status = 'planned'{$cmGuard}
        ");
        $upd->execute([
            ':origin' => CE_SYNTHETIC_TARGET_CONTROL_ORIGIN,
            ':rid' => $risk_id,
            ':cid' => $control_id,
        ]);
        db_close($db);
    }

    return ['upserted_planned_rce'];
}

/**
 * Resolve risk internal id from orphan synthetic control_number SYNTH-TGT-{display}.
 */
function ce_synthetic_target_fix_risk_from_orphan_control(int $control_id, $db): int
{
    if (!table_exists('framework_controls')) {
        return 0;
    }
    $stmt = $db->prepare('SELECT control_number FROM framework_controls WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $control_id]);
    $num = (string) ($stmt->fetchColumn() ?: '');
    if (!str_starts_with($num, CE_SYNTHETIC_TARGET_CONTROL_NUMBER_PREFIX)) {
        return 0;
    }
    $display = (int) substr($num, strlen(CE_SYNTHETIC_TARGET_CONTROL_NUMBER_PREFIX));
    if ($display <= 0) {
        return 0;
    }

    return function_exists('get_internal_risk_id') ? get_internal_risk_id($display) : $display;
}

/**
 * Retag an existing sole planned control as the synthetic target for this risk.
 *
 * @return array<string, mixed>
 */
function ce_synthetic_target_fix_adopt_control(
    int $risk_id,
    int $control_id,
    float $ce_l,
    float $ce_i,
    bool $dry_run = false
): array {
    if ($risk_id <= 0 || $control_id <= 0) {
        return ['ok' => false, 'error' => 'invalid_ids'];
    }

    $applied = ce_synthetic_target_fix_resolve_applied($risk_id, $ce_l, $ce_i);
    $actions = [];

    if ($dry_run) {
        return [
            'ok' => true,
            'risk_id' => $risk_id,
            'control_id' => $control_id,
            'action' => 'CREATED',
            'actions' => ['adopt_planned_control'],
        ];
    }

    $db = db_open();
    try {
        $db->beginTransaction();

        if (table_exists('framework_controls')) {
            $sets = ['control_origin = :origin', 'migration_source = :src'];
            if (field_exists_in_table('lifecycle_status', 'framework_controls')) {
                $sets[] = "lifecycle_status = 'active'";
            }
            $sql = 'UPDATE framework_controls SET ' . implode(', ', $sets)
                . ' WHERE id = :id AND deleted = 0';
            $upd = $db->prepare($sql);
            $upd->execute([
                ':origin' => CE_SYNTHETIC_TARGET_CONTROL_ORIGIN,
                ':src' => CE_SYNTHETIC_TARGET_MIGRATION_SOURCE,
                ':id' => $control_id,
            ]);
            $actions[] = 'adopted_framework_control';
        }

        $actions = array_merge(
            $actions,
            ce_synthetic_target_fix_ensure_map(
                $risk_id,
                $control_id,
                $ce_l,
                $ce_i,
                $applied['applied_l'],
                $applied['applied_i'],
                $db,
                false
            )
        );

        $actions = array_merge(
            $actions,
            ce_synthetic_target_fix_ensure_mitigation_link($risk_id, $control_id, $db, false)
        );

        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        db_close($db);

        return ['ok' => false, 'error' => $e->getMessage()];
    }
    db_close($db);

    $actions = array_merge(
        $actions,
        ce_synthetic_target_fix_ensure_planned_rce($risk_id, $control_id, $ce_l, $ce_i, false)
    );

    return [
        'ok' => true,
        'risk_id' => $risk_id,
        'control_id' => $control_id,
        'action' => 'CREATED',
        'actions' => $actions,
    ];
}

/**
 * Fix one risk based on audit row. One transaction per risk when writing.
 *
 * @param array<string, mixed> $audit_row
 * @param array<string, mixed> $options
 * @return array<string, mixed>
 */
function ce_synthetic_target_fix_risk(array $audit_row, array $options = []): array
{
    $risk_id = (int) ($audit_row['risk_id'] ?? 0);
    $issues = array_values(array_unique((array) ($audit_row['issues'] ?? [])));
    $dry_run = !empty($options['dry_run']);
    $force_rebuild = !empty($options['force_rebuild']);
    $verbose = !empty($options['verbose']);

    if ($risk_id <= 0) {
        return ['ok' => false, 'risk_id' => 0, 'action' => 'FAILED', 'error' => 'invalid_risk'];
    }

    if ($issues === [] && !$force_rebuild) {
        return ['ok' => true, 'risk_id' => $risk_id, 'action' => 'SKIPPED', 'reason' => 'no_issues'];
    }

    $resolved = ce_synthetic_target_resolve_ce($risk_id);
    $ce_l = (float) ($resolved['CE_L'] ?? 0);
    $ce_i = (float) ($resolved['CE_I'] ?? 0);
    $needs_synthetic = max($ce_l, $ce_i) > CE_SYNTHETIC_TARGET_EPS;

    $actions = [];
    $db = db_open();

    try {
        if (!$dry_run) {
            $db->beginTransaction();
        }

        if ($force_rebuild && $needs_synthetic) {
            $actions = array_merge($actions, ce_synthetic_target_fix_purge_risk($risk_id, $db, $dry_run));
        }

        if (in_array('UNEXPECTED_SYNTHETIC', $issues, true) && !$needs_synthetic) {
            $actions = array_merge($actions, ce_synthetic_target_fix_purge_risk($risk_id, $db, $dry_run));
            if (!$dry_run) {
                $db->commit();
            }
            db_close($db);

            return [
                'ok' => true,
                'risk_id' => $risk_id,
                'action' => 'FIXED',
                'issues' => $issues,
                'actions' => $actions,
            ];
        }

        if (in_array('DUPLICATE_TARGET_CONTROLS', $issues, true)) {
            $ids = (array) ($audit_row['control_ids'] ?? []);
            $keep = (int) ($audit_row['control_id'] ?? 0);
            if ($keep <= 0 && $ids !== []) {
                $keep = (int) $ids[0];
            }
            foreach ($ids as $cid) {
                $cid = (int) $cid;
                if ($cid <= 0 || $cid === $keep) {
                    continue;
                }
                if ($dry_run) {
                    $actions[] = 'remove_duplicate:' . $cid;
                    continue;
                }
                if (table_exists('framework_controls')) {
                    $db->prepare('UPDATE framework_controls SET deleted = 1 WHERE id = :id')->execute([':id' => $cid]);
                }
                if (table_exists('risk_synthetic_target_map')) {
                    $db->prepare('DELETE FROM risk_synthetic_target_map WHERE risk_id = :rid AND control_id = :cid')
                        ->execute([':rid' => $risk_id, ':cid' => $cid]);
                }
                if (table_exists('risk_control_effectiveness')) {
                    $col = ce_synthetic_target_audit_rce_planned_column();
                    $cmGuard = field_exists_in_table('cm_risk_control_assessment_id', 'risk_control_effectiveness')
                        ? ' AND cm_risk_control_assessment_id IS NULL'
                        : '';
                    $db->prepare("DELETE FROM risk_control_effectiveness WHERE risk_id = :rid AND control_id = :cid AND {$col} = 'planned'{$cmGuard}")
                        ->execute([':rid' => $risk_id, ':cid' => $cid]);
                }
                $actions[] = 'removed_duplicate:' . $cid;
            }
        }

        $control_id = (int) ($audit_row['control_id'] ?? 0);
        $missing_control = in_array('MISSING_TARGET_CONTROL', $issues, true)
            || in_array('CE_TARGET_REQUIRES_SYNTHETIC', $issues, true)
            || in_array('MAP_WITHOUT_CONTROL', $issues, true)
            || ($force_rebuild && $needs_synthetic);

        if ($missing_control && $needs_synthetic) {
            if (!$dry_run && $db->inTransaction()) {
                $db->commit();
            }
            db_close($db);

            $create = create_synthetic_target_control_axes($risk_id, $ce_l, $ce_i, [
                'dry_run' => $dry_run,
                'user_id' => 0,
                'force_rebuild' => true,
                'ignore_other_planned' => true,
                'allow_pipeline_drift' => true,
            ]);

            if (empty($create['ok'])) {
                $other_planned = ce_synthetic_target_non_synthetic_planned($risk_id);
                if (($create['reason'] ?? $create['error'] ?? '') === 'has_real_planned_controls'
                    && count($other_planned) === 1
                ) {
                    $adopt_id = (int) ($other_planned[0]['control_id'] ?? 0);
                    if ($adopt_id > 0) {
                        $create = ce_synthetic_target_fix_adopt_control(
                            $risk_id,
                            $adopt_id,
                            $ce_l,
                            $ce_i,
                            $dry_run
                        );
                    }
                }
            }

            if (empty($create['ok'])) {
                return [
                    'ok' => false,
                    'risk_id' => $risk_id,
                    'action' => 'FAILED',
                    'issues' => $issues,
                    'actions' => $actions,
                    'error' => $create['error'] ?? $create['reason'] ?? 'create_failed',
                ];
            }

            $create_action = (string) ($create['action'] ?? 'CREATED');
            if ($create_action === 'SKIPPED') {
                return [
                    'ok' => true,
                    'risk_id' => $risk_id,
                    'action' => 'SKIPPED',
                    'issues' => $issues,
                    'actions' => $actions,
                    'reason' => $create['reason'] ?? 'create_skipped',
                ];
            }

            $actions[] = 'created_synthetic:' . ($create['control_id'] ?? 'ok');
            $control_id = (int) ($create['control_id'] ?? $control_id);

            $db = db_open();
            if (!$dry_run) {
                $db->beginTransaction();
            }
        }

        if ($control_id <= 0) {
            $fresh = ce_synthetic_target_control_ids_for_risk($risk_id, $db);
            $control_id = $fresh[0] ?? 0;
        }

        if ($control_id > 0 && $needs_synthetic) {
            $applied = ce_synthetic_target_fix_resolve_applied($risk_id, $ce_l, $ce_i);

            if (in_array('MISSING_MAP_ENTRY', $issues, true)
                || in_array('CONTROL_WITHOUT_MAP', $issues, true)
                || in_array('MAP_WITHOUT_CONTROL', $issues, true)
            ) {
                $actions = array_merge(
                    $actions,
                    ce_synthetic_target_fix_ensure_map(
                        $risk_id,
                        $control_id,
                        $ce_l,
                        $ce_i,
                        $applied['applied_l'],
                        $applied['applied_i'],
                        $db,
                        $dry_run
                    )
                );
            }

            if (in_array('NOT_LINKED_TO_RISK', $issues, true)
                || in_array('CONTROL_NOT_IN_MITIGATION', $issues, true)
            ) {
                $actions = array_merge(
                    $actions,
                    ce_synthetic_target_fix_ensure_mitigation_link($risk_id, $control_id, $db, $dry_run)
                );
            }

            if (in_array('CONTROL_NOT_IN_RISK_CONTROLS', $issues, true)) {
                $actions = array_merge(
                    $actions,
                    ce_synthetic_target_fix_ensure_risk_controls($risk_id, $control_id, $db, $dry_run)
                );
            }

            if (in_array('MISSING_PLANNED_RCE', $issues, true)
                || in_array('RCE_ZERO_EFFECTIVENESS', $issues, true)
                || in_array('MISSING_RCE_RISK_ROW', $issues, true)
                || in_array('PIPELINE_DRIFT', $issues, true)
                || in_array('PIPELINE_BROKEN_NO_PLANNED_ROW', $issues, true)
            ) {
                if (!$dry_run && $db->inTransaction()) {
                    $db->commit();
                }
                db_close($db);
                $actions = array_merge(
                    $actions,
                    ce_synthetic_target_fix_ensure_planned_rce($risk_id, $control_id, $ce_l, $ce_i, $dry_run)
                );
                $db = db_open();
                if (!$dry_run) {
                    $db->beginTransaction();
                }
            }
        }

        if (!$dry_run && $db->inTransaction()) {
            $db->commit();
        }
        db_close($db);

        if ($verbose && function_exists('persist_risk_scores_from_ce') && !$dry_run && $needs_synthetic) {
            $display = function_exists('get_display_risk_id') ? get_display_risk_id($risk_id) : $risk_id;
            persist_risk_scores_from_ce($display);
            $actions[] = 'persisted_scores';
            if (function_exists('risk_version_submit_flush_or_fail')) {
                risk_version_submit_flush_or_fail();
            }
        }

        return [
            'ok' => true,
            'risk_id' => $risk_id,
            'action' => $dry_run ? 'DRY_RUN' : 'FIXED',
            'issues' => $issues,
            'actions' => $actions,
            'control_id' => $control_id > 0 ? $control_id : null,
        ];
    } catch (Throwable $e) {
        if (!$dry_run && $db->inTransaction()) {
            $db->rollBack();
        }
        db_close($db);

        return [
            'ok' => false,
            'risk_id' => $risk_id,
            'action' => 'FAILED',
            'issues' => $issues,
            'actions' => $actions,
            'error' => $e->getMessage(),
        ];
    }
}

/**
 * Fix orphan synthetic controls (link to inferred risk or soft-delete).
 *
 * @param array<string, mixed> $options
 * @return array<string, mixed>
 */
function ce_synthetic_target_fix_orphans(array $options = []): array
{
    $dry_run = !empty($options['dry_run']);
    $db = db_open();
    $catalog = ce_synthetic_target_audit_load_catalog($db);
    $rows = [];

    foreach ($catalog['orphans'] as $control_id) {
        $control_id = (int) $control_id;
        $risk_id = ce_synthetic_target_fix_risk_from_orphan_control($control_id, $db);
        $actions = [];

        if ($risk_id > 0) {
            $resolved = ce_synthetic_target_resolve_ce($risk_id);
            $ce_l = (float) ($resolved['CE_L'] ?? 0);
            $ce_i = (float) ($resolved['CE_I'] ?? 0);
            if ($dry_run) {
                $actions[] = 'link_orphan_to_risk:' . $risk_id;
            } else {
                $actions = array_merge(
                    $actions,
                    ce_synthetic_target_fix_ensure_map(
                        $risk_id,
                        $control_id,
                        $ce_l,
                        $ce_i,
                        $ce_l,
                        $ce_i,
                        $db,
                        false
                    )
                );
                $actions = array_merge(
                    $actions,
                    ce_synthetic_target_fix_ensure_mitigation_link($risk_id, $control_id, $db, false)
                );
                $actions = array_merge(
                    $actions,
                    ce_synthetic_target_fix_ensure_planned_rce($risk_id, $control_id, $ce_l, $ce_i, false)
                );
            }
            $rows[] = [
                'control_id' => $control_id,
                'risk_id' => $risk_id,
                'action' => $dry_run ? 'DRY_RUN' : 'FIXED',
                'actions' => $actions,
            ];
            continue;
        }

        if ($dry_run) {
            $actions[] = 'soft_delete_orphan';
        } elseif (table_exists('framework_controls')) {
            $db->prepare('UPDATE framework_controls SET deleted = 1 WHERE id = :id')->execute([':id' => $control_id]);
            $actions[] = 'soft_deleted_orphan';
        }

        $rows[] = [
            'control_id' => $control_id,
            'risk_id' => null,
            'action' => $dry_run ? 'DRY_RUN' : 'FIXED',
            'actions' => $actions,
        ];
    }

    db_close($db);

    return ['rows' => $rows, 'count' => count($rows)];
}

/**
 * Run audit-driven auto-fix for all eligible risks.
 *
 * @param array<string, mixed> $options
 * @return array<string, mixed>
 */
function ce_synthetic_target_fix_run(array $options = []): array
{
    ce_control_helper_schema_ensure();

    $audit_opts = [
        'limit' => (int) ($options['limit'] ?? 0),
        'validate_pipeline' => true,
        'include_zero_ce' => true,
    ];
    if (!empty($options['risk_id'])) {
        $audit_opts['limit'] = 0;
    }

    $before = ce_synthetic_target_audit_run($audit_opts);
    $issue_before = (array) ($before['issue_breakdown'] ?? []);

    $stats = ['scanned' => 0, 'fixed' => 0, 'skipped' => 0, 'failed' => 0];
    $rows = [];
    $fixed_by_issue = [];

    $targets = [];
    foreach ($before['risks'] ?? [] as $row) {
        if (!empty($options['risk_id']) && (int) $options['risk_id'] !== (int) ($row['risk_id'] ?? 0)) {
            continue;
        }
        if (($row['status'] ?? '') === 'ERROR') {
            $targets[] = $row;
        }
    }

    foreach ($targets as $audit_row) {
        $stats['scanned']++;
        $result = ce_synthetic_target_fix_risk($audit_row, $options);
        $action = (string) ($result['action'] ?? 'FAILED');

        if (!empty($result['ok']) && ($action === 'FIXED' || $action === 'DRY_RUN')) {
            $stats['fixed']++;
            foreach ((array) ($audit_row['issues'] ?? []) as $issue) {
                $fixed_by_issue[$issue] = ($fixed_by_issue[$issue] ?? 0) + 1;
            }
        } elseif (!empty($result['ok']) && $action === 'SKIPPED') {
            $stats['skipped']++;
        } else {
            $stats['failed']++;
        }

        $rows[] = $result;
    }

    if (!empty($options['fix_orphans'])) {
        $orphan_result = ce_synthetic_target_fix_orphans($options);
        foreach ($orphan_result['rows'] ?? [] as $orow) {
            if (($orow['action'] ?? '') === 'FIXED' || ($orow['action'] ?? '') === 'DRY_RUN') {
                $fixed_by_issue['ORPHAN_CONTROL'] = ($fixed_by_issue['ORPHAN_CONTROL'] ?? 0) + 1;
            }
        }
    }

    $after = null;
    if (empty($options['dry_run'])) {
        $after = ce_synthetic_target_audit_run($audit_opts);
    }

    return [
        'ok' => $stats['failed'] === 0,
        'dry_run' => !empty($options['dry_run']),
        'before' => $before,
        'after' => $after,
        'stats' => $stats,
        'rows' => $rows,
        'fixed_by_issue' => $fixed_by_issue,
        'issue_before' => $issue_before,
        'issue_after' => $after !== null ? (array) ($after['issue_breakdown'] ?? []) : [],
    ];
}

/**
 * Automated test harness: audit → fix → audit → validate migration.
 *
 * @param array<string, mixed> $options
 * @return array<string, mixed>
 */
function ce_synthetic_target_fix_test_run(array $options = []): array
{
    $fix_opts = array_merge($options, ['fix_orphans' => true]);
    $before = ce_synthetic_target_audit_run([
        'validate_pipeline' => true,
        'include_zero_ce' => true,
        'limit' => (int) ($options['limit'] ?? 0),
    ]);

    $errors_before = (int) ($before['summary']['error'] ?? 0)
        + (int) ($before['summary']['orphan_controls'] ?? 0);

    $fix = ce_synthetic_target_fix_run($fix_opts);

    $after = $fix['after'] ?? ce_synthetic_target_audit_run([
        'validate_pipeline' => true,
        'include_zero_ce' => true,
        'limit' => (int) ($options['limit'] ?? 0),
    ]);

    $errors_after = (int) ($after['summary']['error'] ?? 0)
        + (int) ($after['summary']['orphan_controls'] ?? 0);

    $validate_ok = true;
    $validate_failures = 0;
    if (empty($options['dry_run'])) {
        $db = db_open();
        $ids = $db->query('SELECT id FROM risks ORDER BY id ASC')->fetchAll(PDO::FETCH_COLUMN) ?: [];
        db_close($db);
        foreach ($ids as $rid) {
            $internal = (int) $rid;
            $resolved = ce_synthetic_target_resolve_ce($internal);
            $ce_l = (float) ($resolved['CE_L'] ?? 0);
            $ce_i = (float) ($resolved['CE_I'] ?? 0);
            if ($ce_l <= CE_SYNTHETIC_TARGET_EPS && $ce_i <= CE_SYNTHETIC_TARGET_EPS) {
                continue;
            }
            if (!has_synthetic_target_control($internal)) {
                $validate_failures++;
                continue;
            }
            $controls = ce_load_control_effectiveness($internal);
            $planned = [];
            foreach ($controls['planned'] ?? [] as $row) {
                if (is_array($row) && ce_synthetic_target_is_control_row($row)) {
                    $planned[] = $row;
                }
            }
            if (!ce_synthetic_target_validate_pipeline($controls['current'] ?? [], $planned, $ce_l, $ce_i, 0.001)) {
                if (ce_synthetic_target_baseline_reachable($ce_l, $ce_i, $controls['current'] ?? [])) {
                    $validate_failures++;
                }
            }
        }
        $validate_ok = $validate_failures === 0;
    }

    return [
        'ok' => $errors_after === 0 && $validate_ok,
        'dry_run' => !empty($options['dry_run']),
        'errors_before' => $errors_before,
        'errors_after' => $errors_after,
        'fixed_count' => (int) ($fix['stats']['fixed'] ?? 0),
        'issue_before' => (array) ($before['issue_breakdown'] ?? []),
        'issue_after' => (array) ($after['issue_breakdown'] ?? []),
        'fixed_by_issue' => (array) ($fix['fixed_by_issue'] ?? []),
        'sample_fixed' => array_slice(array_values(array_filter($fix['rows'] ?? [], static function (array $r): bool {
            return ($r['action'] ?? '') === 'FIXED';
        })), 0, 5),
        'validate_ok' => $validate_ok,
        'validate_failures' => $validate_failures,
        'fix' => $fix,
    ];
}
