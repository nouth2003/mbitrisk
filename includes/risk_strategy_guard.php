<?php

require_once(realpath(__DIR__ . '/risk_id_helper.php'));
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Strategy guard — global enforcement layer for treatment writes.
 *
 * Strategy on mitigations is the ONLY execution authority for target L/I,
 * planned controls, and CE target persistence.
 */

require_once realpath(__DIR__ . '/risk_target_treatment.php');
require_once realpath(__DIR__ . '/risk_treatment_strategy.php');

const STRATEGY_GUARD_CONTEXT_STRATEGY = 'strategy';
const STRATEGY_GUARD_CONTEXT_TARGET = 'target';
const STRATEGY_GUARD_CONTEXT_CONTROLS = 'controls';
const STRATEGY_GUARD_CONTEXT_FULL = 'full';
const STRATEGY_GUARD_CONTEXT_SCORING = 'scoring';
const STRATEGY_GUARD_CONTEXT_IMPORT = 'import';

/**
 * Whether strategy guard enforcement is active (default on after migration).
 */
function strategy_guard_enabled(): bool
{
    static $enabled = null;
    if ($enabled !== null) {
        return $enabled;
    }
    if (!function_exists('get_setting')) {
        $enabled = true;

        return $enabled;
    }
    $flag = get_setting('treatment_strategy_guard_enabled', '1');

    return $enabled = ($flag === '1' || $flag === 1 || $flag === true);
}

/**
 * Role-based restrictions for treatment strategy changes.
 */
function strategy_guard_restricted_roles_enabled(): bool
{
    if (!function_exists('get_setting')) {
        return true;
    }

    return get_setting('treatment_strategy_restricted_roles', '1') === '1';
}

/**
 * Reject invalid writes instead of sanitizing (default on).
 */
function strategy_guard_strict_mode(): bool
{
    if (!function_exists('get_setting')) {
        return true;
    }

    return get_setting('treatment_guard_strict_mode', '1') === '1';
}

/** @var array<string, int> */
$GLOBALS['strategy_guard_runtime_metrics'] = $GLOBALS['strategy_guard_runtime_metrics'] ?? [];

function strategy_guard_metrics_increment(string $key, int $amount = 1): void
{
    if (!isset($GLOBALS['strategy_guard_runtime_metrics'][$key])) {
        $GLOBALS['strategy_guard_runtime_metrics'][$key] = 0;
    }
    $GLOBALS['strategy_guard_runtime_metrics'][$key] += $amount;
}

/**
 * @return array<string, int>
 */
function strategy_guard_metrics_snapshot(): array
{
    return (array) ($GLOBALS['strategy_guard_runtime_metrics'] ?? []);
}

/**
 * Validate role permission for strategy change.
 *
 * @return array{valid: bool, errors: string[]}
 */
function strategy_guard_validate_strategy_permission(int $internal_risk_id, array $payload): array
{
    if (!strategy_guard_restricted_roles_enabled()) {
        return ['valid' => true, 'errors' => []];
    }

    if (!array_key_exists('treatment_strategy', $payload)) {
        return ['valid' => true, 'errors' => []];
    }

    $new_strategy = risk_target_treatment_normalize((string) $payload['treatment_strategy']);
    $old_strategy = risk_treatment_get_strategy($internal_risk_id);
    if ($new_strategy === $old_strategy) {
        return ['valid' => true, 'errors' => []];
    }

    $is_admin = function_exists('api_rbac_is_system_admin') && api_rbac_is_system_admin();
    $can_plan = function_exists('has_permission') && has_permission('plan_mitigations');

    $allowed = false;
    switch ($new_strategy) {
        case RISK_TREATMENT_MITIGATE:
            $allowed = $can_plan;
            break;
        case RISK_TREATMENT_ACCEPT:
        case RISK_TREATMENT_AVOID:
            $allowed = $is_admin;
            break;
        case RISK_TREATMENT_TRANSFER:
            $allowed = $is_admin || $can_plan;
            break;
        default:
            $allowed = $can_plan;
            break;
    }

    if (!$allowed) {
        strategy_guard_metrics_increment('blocked_permission');

        return [
            'valid' => false,
            'errors' => ['Unauthorized strategy change'],
        ];
    }

    return ['valid' => true, 'errors' => []];
}

/**
 * Row lock mitigation row during strategy mutation (concurrency).
 *
 * @return array<string, mixed>|false
 */
function strategy_guard_lock_mitigation_for_update(int $internal_risk_id)
{
    if ($internal_risk_id <= 0 || !table_exists('mitigations')) {
        return false;
    }

    $db = db_open();
    $version_col = field_exists_in_table('treatment_version', 'mitigations') ? ', treatment_version' : '';
    $stmt = $db->prepare('SELECT treatment_strategy' . $version_col . ' FROM mitigations WHERE risk_id = :rid FOR UPDATE');
    $stmt->bindValue(':rid', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    return is_array($row) ? $row : false;
}

/**
 * Strict API mode: require X-Strategy-Driven: true on treatment API writes.
 */
function strategy_guard_api_strict_header_required(): bool
{
    if (!function_exists('get_setting')) {
        return false;
    }

    return get_setting('treatment_api_require_strategy_header', '0') === '1';
}

/**
 * Assert treatment API request carries strategy-driven header when strict mode on.
 *
 * @return string|null error message or null if ok
 */
function strategy_guard_validate_api_request_headers(): ?string
{
    if (!strategy_guard_api_strict_header_required()) {
        return null;
    }
    $header = $_SERVER['HTTP_X_STRATEGY_DRIVEN'] ?? '';

    return strtolower(trim((string) $header)) === 'true'
        ? null
        : 'Missing or invalid X-Strategy-Driven header.';
}

/**
 * @return array{strategy: string, behavior: array<string, mixed>}
 */
function strategy_guard_context(int $internal_risk_id): array
{
    $strategy = risk_treatment_get_strategy($internal_risk_id);
    $behavior = risk_treatment_get_behavior($strategy);

    return ['strategy' => $strategy, 'behavior' => $behavior];
}

/**
 * Validate write payload — reject invalid data (no silent fixes for API).
 *
 * @return array{valid: bool, errors: string[]}
 */
function strategy_guard_validate_write(int $internal_risk_id, array $payload, string $context = STRATEGY_GUARD_CONTEXT_FULL): array
{
    if (!strategy_guard_enabled() || $internal_risk_id <= 0) {
        return ['valid' => true, 'errors' => []];
    }

    $perm = strategy_guard_validate_strategy_permission($internal_risk_id, $payload);
    if (!$perm['valid']) {
        if (!function_exists('audit_log_treatment_event')) {
            require_once realpath(__DIR__ . '/risk_treatment_audit.php');
        }
        audit_log_treatment_event($internal_risk_id, TREATMENT_AUDIT_PERMISSION_DENIED, [
            'reason' => 'Unauthorized strategy change',
            'new' => ['strategy' => $payload['treatment_strategy'] ?? ''],
        ]);

        return $perm;
    }

    $display_id = risk_get_display_id((int) $internal_risk_id);
    $ctx = strategy_guard_context($internal_risk_id);
    $strategy = $payload['treatment_strategy'] ?? $ctx['strategy'];
    $strategy = risk_target_treatment_normalize((string) $strategy);

    $check = risk_treatment_validate_by_strategy(
        $strategy,
        $payload,
        $display_id,
        $internal_risk_id,
        (int) ($payload['mitigation_id'] ?? 0),
        $context === STRATEGY_GUARD_CONTEXT_FULL ? 'full' : $context
    );

    if (!$check['valid'] && !function_exists('audit_log_treatment_event')) {
        require_once realpath(__DIR__ . '/risk_treatment_audit.php');
    }
    if (!$check['valid']) {
        $event = ($context === STRATEGY_GUARD_CONTEXT_CONTROLS)
            ? TREATMENT_AUDIT_BLOCKED_CONTROLS
            : TREATMENT_AUDIT_BLOCKED_TARGET_LI;
        audit_log_treatment_event($internal_risk_id, $event, [
            'reason' => implode('; ', $check['errors']),
            'new' => $payload,
        ]);
        strategy_guard_metrics_increment('blocked_validation');
    }

    return $check;
}

/**
 * Sanitize payload before persistence (strip forbidden keys). Used by imports/batch only.
 *
 * @return array<string, mixed>
 */
function strategy_guard_sanitize_payload(int $internal_risk_id, array $payload, string $context = STRATEGY_GUARD_CONTEXT_FULL): array
{
    if (!strategy_guard_enabled() || $internal_risk_id <= 0) {
        return $payload;
    }

    $ctx = strategy_guard_context($internal_risk_id);
    $strategy = risk_target_treatment_normalize((string) ($payload['treatment_strategy'] ?? $ctx['strategy']));
    $behavior = risk_treatment_get_behavior($strategy);

    if (!$behavior['allow_controls']) {
        unset($payload['ce_planned'], $payload['mitigation_controls']);
    }

    if (!$behavior['allow_target_li']) {
        unset(
            $payload['target_likelihood'],
            $payload['target_impact'],
            $payload['target_risk_adjustment_reason'],
            $payload['target_risk_adjustment_evidence']
        );
    }

    if ($strategy === RISK_TREATMENT_AVOID) {
        $payload['target_likelihood'] = RISK_TARGET_AVOID_LI_LEVEL;
        $payload['target_impact'] = RISK_TARGET_AVOID_LI_LEVEL;
    }

    return $payload;
}

/**
 * Global write interceptor — validate then sanitize when valid.
 *
 * @return array{valid: bool, errors: string[], payload: array<string, mixed>}
 */
function strategy_guard_before_write(int $internal_risk_id, array $payload, string $context = STRATEGY_GUARD_CONTEXT_FULL): array
{
    $check = strategy_guard_validate_write($internal_risk_id, $payload, $context);
    if (!$check['valid']) {
        return ['valid' => false, 'errors' => $check['errors'], 'payload' => $payload];
    }

    // Strict mode: never silently strip forbidden keys (import/batch may opt into sanitize).
    if ($context === STRATEGY_GUARD_CONTEXT_IMPORT && !strategy_guard_strict_mode()) {
        return [
            'valid' => true,
            'errors' => [],
            'payload' => strategy_guard_sanitize_payload($internal_risk_id, $payload, $context),
        ];
    }

    return [
        'valid' => true,
        'errors' => [],
        'payload' => $payload,
    ];
}

/**
 * Guard target L/I persistence.
 *
 * @return array{allowed: bool, forced_l: ?int, forced_i: ?int, error: ?string}
 */
function strategy_guard_before_target_li_write(int $internal_risk_id, int $new_l, int $new_i): array
{
    if (!strategy_guard_enabled() || $internal_risk_id <= 0) {
        return ['allowed' => true, 'forced_l' => null, 'forced_i' => null, 'error' => null];
    }

    $ctx = strategy_guard_context($internal_risk_id);
    $behavior = $ctx['behavior'];

    if ($behavior['scoring_mode'] === RISK_TREATMENT_SCORING_FORCED_MIN) {
        return [
            'allowed' => true,
            'forced_l' => RISK_TARGET_AVOID_LI_LEVEL,
            'forced_i' => RISK_TARGET_AVOID_LI_LEVEL,
            'error' => null,
        ];
    }

    if (!$behavior['allow_target_li']) {
        if (!function_exists('audit_log_treatment_event')) {
            require_once realpath(__DIR__ . '/risk_treatment_audit.php');
        }
        audit_log_treatment_event($internal_risk_id, TREATMENT_AUDIT_BLOCKED_TARGET_LI, [
            'reason' => 'Target L/I write blocked by strategy',
            'new' => ['L' => $new_l, 'I' => $new_i],
        ]);
        strategy_guard_metrics_increment('blocked_target_li');

        return [
            'allowed' => false,
            'forced_l' => null,
            'forced_i' => null,
            'error' => 'Target likelihood/impact cannot be changed for the current treatment strategy.',
        ];
    }

    return ['allowed' => true, 'forced_l' => null, 'forced_i' => null, 'error' => null];
}

/**
 * @return string|null error message when blocked
 */
function strategy_guard_before_ce_planned_write(int $internal_risk_id): ?string
{
    if (!strategy_guard_enabled() || $internal_risk_id <= 0) {
        return null;
    }

    $behavior = strategy_guard_context($internal_risk_id)['behavior'];
    if (!$behavior['allow_controls']) {
        if (!function_exists('audit_log_treatment_event')) {
            require_once realpath(__DIR__ . '/risk_treatment_audit.php');
        }
        audit_log_treatment_event($internal_risk_id, TREATMENT_AUDIT_BLOCKED_CONTROLS, [
            'reason' => 'Planned CE write blocked by strategy',
        ]);
        strategy_guard_metrics_increment('blocked_controls');

        return 'Controls can only be edited when treatment strategy is Mitigate.';
    }

    return null;
}

/**
 * Runtime assertion: scores payload must include treatment routing metadata.
 *
 * @param array<string, mixed> $scores
 * @return array<string, mixed>
 */
function strategy_guard_assert_scores_routed(array $scores): array
{
    if (!strategy_guard_enabled()) {
        return $scores;
    }

    $internal = (int) ($scores['internal_id'] ?? 0);
    if ($internal <= 0) {
        return $scores;
    }

    if (empty($scores['treatment']['strategy'])) {
        if (!function_exists('ce_scores_apply_strategy_target_routing')) {
            require_once realpath(__DIR__ . '/ce_risk_scoring.php');
        }
        $scores = ce_scores_apply_strategy_target_routing($scores);
    }

    $expected = risk_treatment_get_strategy($internal);
    $actual = (string) ($scores['treatment']['strategy'] ?? '');
    if ($actual === '' || risk_target_treatment_normalize($actual) !== risk_target_treatment_normalize($expected)) {
        if (function_exists('ce_scores_apply_strategy_target_routing')) {
            $scores = ce_scores_apply_strategy_target_routing($scores);
        }
    }

    if (strategy_guard_strict_mode() && empty($scores['treatment']['strategy'])) {
        strategy_guard_metrics_increment('scoring_strategy_missing');
        throw new RuntimeException('Strategy metadata missing in scoring');
    }

    return $scores;
}

/**
 * Clear all planned CE rows for a risk (strategy migration / cleanup).
 */
function strategy_guard_clear_planned_controls(int $internal_risk_id, string $reason = ''): int
{
    if ($internal_risk_id <= 0 || !function_exists('table_exists') || !table_exists('risk_control_effectiveness')) {
        return 0;
    }

    $db = db_open();
    $stmt = $db->prepare("SELECT COUNT(*) FROM risk_control_effectiveness WHERE risk_id = :rid AND status = 'planned'");
    $stmt->bindValue(':rid', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $count = (int) $stmt->fetchColumn();

    if ($count > 0) {
        if (function_exists('ce_ui_prune_controls')) {
            require_once realpath(__DIR__ . '/ce_risk_scoring_ui.php');
            db_close($db);
            ce_ui_prune_controls($internal_risk_id, [], 'planned');
        } else {
            $cmGuard = (function_exists('field_exists_in_table') && field_exists_in_table('cm_risk_control_assessment_id', 'risk_control_effectiveness'))
                ? ' AND cm_risk_control_assessment_id IS NULL'
                : '';
            $del = $db->prepare("DELETE FROM risk_control_effectiveness WHERE risk_id = :rid AND status = 'planned'{$cmGuard}");
            $del->bindValue(':rid', $internal_risk_id, PDO::PARAM_INT);
            $del->execute();
            db_close($db);
        }

        risk_treatment_audit_log(
            $internal_risk_id,
            'planned_controls',
            (string) $count,
            '0',
            $reason !== '' ? $reason : 'Removed planned controls due to treatment strategy guard',
            ''
        );
        if (!function_exists('audit_log_treatment_event')) {
            require_once realpath(__DIR__ . '/risk_treatment_audit.php');
        }
        audit_log_treatment_event($internal_risk_id, TREATMENT_AUDIT_CONTROLS_REMOVED, [
            'old' => ['count' => $count],
            'new' => ['count' => 0],
            'reason' => $reason,
        ]);
    } else {
        db_close($db);
    }

    return $count;
}

/**
 * Audit helper (wraps target_risk_audit_log).
 */
function risk_treatment_audit_log(
    int $internal_risk_id,
    string $field,
    ?string $old_value,
    ?string $new_value,
    string $reason = '',
    string $evidence = ''
): void {
    if (!function_exists('risk_target_audit_log')) {
        require_once realpath(__DIR__ . '/risk_target_treatment.php');
    }
    risk_target_audit_log($internal_risk_id, $field, $old_value, $new_value, $reason, $evidence);
}

/**
 * One-time cleanup of inconsistent treatment states.
 *
 * @return array<string, int>
 */
function cleanup_invalid_treatment_states(bool $dry_run = false): array
{
    $stats = [
        'accept_controls_removed' => 0,
        'avoid_target_fixed' => 0,
        'transfer_controls_removed' => 0,
        'risks_scanned' => 0,
    ];

    if (!table_exists('mitigations')) {
        return $stats;
    }

    $db = db_open();
    $rows = $db->query('SELECT risk_id, treatment_strategy FROM mitigations')->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    foreach ($rows as $row) {
        $internal = (int) ($row['risk_id'] ?? 0);
        if ($internal <= 0) {
            continue;
        }
        ++$stats['risks_scanned'];

        $strategy = risk_target_treatment_normalize((string) ($row['treatment_strategy'] ?? RISK_TREATMENT_MITIGATE));

        if ($strategy === RISK_TREATMENT_ACCEPT || $strategy === RISK_TREATMENT_TRANSFER) {
            if (!$dry_run) {
                $removed = strategy_guard_clear_planned_controls(
                    $internal,
                    'Cleanup: removed planned controls for ' . $strategy . ' strategy'
                );
                if ($strategy === RISK_TREATMENT_ACCEPT) {
                    $stats['accept_controls_removed'] += $removed;
                } else {
                    $stats['transfer_controls_removed'] += $removed;
                }
            }
        }

        if ($strategy === RISK_TREATMENT_AVOID) {
            $snap = risk_target_fetch_li_snapshot($internal);
            if ($snap['target_l'] !== RISK_TARGET_AVOID_LI_LEVEL || $snap['target_i'] !== RISK_TARGET_AVOID_LI_LEVEL) {
                if (!$dry_run) {
                    strategy_guard_set_bypass(true);
                    risk_treatment_apply_avoid_effects($internal);
                    strategy_guard_set_bypass(false);
                }
                ++$stats['avoid_target_fixed'];
            }
        }
    }

    return $stats;
}

/**
 * Set MySQL session bypass for treatment DB triggers (cleanup/migration only).
 */
function strategy_guard_set_bypass(bool $on): void
{
    if (!function_exists('db_open')) {
        return;
    }
    $db = db_open();
    $db->exec('SET @treatment_guard_bypass = ' . ($on ? '1' : '0'));
    db_close($db);
}

/**
 * Install DB triggers for treatment enforcement.
 *
 * @param PDO|object $db
 */
function strategy_guard_install_db_triggers($db): void
{
    if (!table_exists('risk_scoring')) {
        return;
    }

    $db->exec('DROP TRIGGER IF EXISTS `risk_scoring_treatment_guard_update`');

    $target_col = function_exists('ce_target_risk_column') ? ce_target_risk_column() : 'target_risk';

    $db->exec("
        CREATE TRIGGER `risk_scoring_treatment_guard_update`
        BEFORE UPDATE ON `risk_scoring`
        FOR EACH ROW
        BEGIN
            DECLARE v_strategy VARCHAR(20) DEFAULT 'mitigate';

            IF @treatment_guard_bypass = 1 THEN
                SET @treatment_guard_bypass = @treatment_guard_bypass;
            ELSE
                SELECT treatment_strategy INTO v_strategy
                FROM mitigations
                WHERE risk_id = NEW.id
                LIMIT 1;

                IF v_strategy IS NULL OR v_strategy = '' THEN
                    SET v_strategy = 'mitigate';
                END IF;

                IF v_strategy IN ('accept', 'transfer') THEN
                    IF NEW.target_likelihood <> OLD.target_likelihood
                        OR NEW.target_impact <> OLD.target_impact THEN
                        SIGNAL SQLSTATE '45000'
                        SET MESSAGE_TEXT = 'Target L/I frozen for accept/transfer treatment strategy';
                    END IF;
                END IF;

                IF v_strategy = 'avoid' THEN
                    SET NEW.target_likelihood = 1;
                    SET NEW.target_impact = 1;
                END IF;
            END IF;
        END
    ");

    if (table_exists('risk_control_effectiveness')) {
        $db->exec('DROP TRIGGER IF EXISTS `rce_treatment_guard_planned_insert`');
        $db->exec('DROP TRIGGER IF EXISTS `rce_treatment_guard_planned_update`');

        $db->exec("
            CREATE TRIGGER `rce_treatment_guard_planned_insert`
            BEFORE INSERT ON `risk_control_effectiveness`
            FOR EACH ROW
            BEGIN
                DECLARE v_strategy VARCHAR(20) DEFAULT 'mitigate';

                IF @treatment_guard_bypass = 1 THEN
                    SET @treatment_guard_bypass = @treatment_guard_bypass;
                ELSEIF NEW.status = 'planned' THEN
                    SELECT treatment_strategy INTO v_strategy
                    FROM mitigations
                    WHERE risk_id = NEW.risk_id
                    LIMIT 1;

                    IF v_strategy IS NULL OR v_strategy = '' THEN
                        SET v_strategy = 'mitigate';
                    END IF;

                    IF v_strategy <> 'mitigate' THEN
                        SIGNAL SQLSTATE '45000'
                        SET MESSAGE_TEXT = 'Planned controls only allowed for mitigate strategy';
                    END IF;
                END IF;
            END
        ");

        $db->exec("
            CREATE TRIGGER `rce_treatment_guard_planned_update`
            BEFORE UPDATE ON `risk_control_effectiveness`
            FOR EACH ROW
            BEGIN
                DECLARE v_strategy VARCHAR(20) DEFAULT 'mitigate';

                IF @treatment_guard_bypass = 1 THEN
                    SET @treatment_guard_bypass = @treatment_guard_bypass;
                ELSEIF NEW.status = 'planned' OR OLD.status = 'planned' THEN
                    SELECT treatment_strategy INTO v_strategy
                    FROM mitigations
                    WHERE risk_id = NEW.risk_id
                    LIMIT 1;

                    IF v_strategy IS NULL OR v_strategy = '' THEN
                        SET v_strategy = 'mitigate';
                    END IF;

                    IF v_strategy <> 'mitigate' AND NEW.status = 'planned' THEN
                        SIGNAL SQLSTATE '45000'
                        SET MESSAGE_TEXT = 'Planned controls only allowed for mitigate strategy';
                    END IF;
                END IF;
            END
        ");
    }
}
