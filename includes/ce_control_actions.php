<?php


/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/risk_id_helper.php'));

require_once realpath(__DIR__ . '/functions_control_maturity.php');

function ce_control_actions_table_exists(): bool
{
    return function_exists('table_exists') && table_exists('control_actions');
}

function ce_control_actions_open_statuses(): array
{
    return ['planned', 'in_progress'];
}

/**
 * Map CE fraction to catalog maturity level (0–5).
 */
function ce_fraction_to_maturity_level(float $fraction): int
{
    $fraction = max(0.0, min(1.0, $fraction));

    for ($level = 5; $level >= 0; $level--) {
        if (normalize_control_maturity($level) <= $fraction + 0.0001) {
            return $level;
        }
    }

    return 0;
}

/**
 * Resolve implementation action spec (aligned with simulate_control_impact / recommendations).
 *
 * @return array{
 *   action_type:string,
 *   current_maturity:int,
 *   target_maturity:int,
 *   simulation_mode:string
 * }|null
 */
function ce_control_action_resolve_plan(int $internal_risk_id, int $control_id): ?array
{
    if ($control_id <= 0) {
        return null;
    }

    if (!function_exists('simulate_control_impact')) {
        require_once realpath(__DIR__ . '/ce_control_recommendations.php');
    }

    $impact = simulate_control_impact(get_display_risk_id($internal_risk_id), $control_id);
    if ($impact === false || empty($impact['applicable'])) {
        return null;
    }

    $catalog = get_framework_control_by_id($control_id);
    if ($catalog === []) {
        return null;
    }

    $current_maturity = (int) ($catalog['control_maturity'] ?? 0);
    $mode = (string) ($impact['simulation_mode'] ?? '');

    if ($mode === 'maturity') {
        $target_maturity = (int) ($impact['target_maturity'] ?? 0);
        if ($target_maturity <= $current_maturity) {
            return null;
        }

        return [
            'action_type' => 'upgrade',
            'current_maturity' => $current_maturity,
            'target_maturity' => $target_maturity,
            'simulation_mode' => 'maturity',
        ];
    }

    if ($mode === 'planned_ce') {
        return [
            'action_type' => 'apply_planned_ce',
            'current_maturity' => $current_maturity,
            'target_maturity' => $current_maturity,
            'simulation_mode' => 'planned_ce',
        ];
    }

    return null;
}

/**
 * Resolve target maturity for an implementation action (catalog desired or planned CE inference).
 *
 * @deprecated Use ce_control_action_resolve_plan()
 */
function ce_control_action_resolve_target_maturity(int $internal_risk_id, int $control_id): ?int
{
    $plan = ce_control_action_resolve_plan($internal_risk_id, $control_id);
    if ($plan === null) {
        return null;
    }

    if (($plan['action_type'] ?? '') === 'apply_planned_ce') {
        return (int) ($plan['current_maturity'] ?? 0);
    }

    return (int) ($plan['target_maturity'] ?? 0);
}

function ce_control_action_find_open(int $internal_risk_id, int $control_id): ?array
{
    if (!ce_control_actions_table_exists() || $internal_risk_id <= 0) {
        return null;
    }

    $statuses = ce_control_actions_open_statuses();
    $placeholders = implode(',', array_fill(0, count($statuses), '?'));

    $db = db_open();
    $stmt = $db->prepare("
        SELECT *
        FROM control_actions
        WHERE risk_id = ?
          AND control_id = ?
          AND status IN ({$placeholders})
        ORDER BY id DESC
        LIMIT 1
    ");
    $bind = array_merge([$internal_risk_id, $control_id], $statuses);
    $stmt->execute($bind);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    return $row ?: null;
}

/**
 * Why an implementation action cannot be created for this control (null = can create).
 */
function ce_control_plan_skip_reason(int $internal_risk_id, int $control_id): ?string
{
    if ($control_id <= 0 || $internal_risk_id <= 0) {
        return 'invalid_control';
    }

    if (ce_control_action_find_open($internal_risk_id, $control_id) !== null) {
        return 'open_action_exists';
    }

    if (ce_control_action_resolve_plan($internal_risk_id, $control_id) !== null) {
        return null;
    }

    if (!function_exists('simulate_control_impact')) {
        require_once realpath(__DIR__ . '/ce_control_recommendations.php');
    }

    $impact = simulate_control_impact(get_display_risk_id($internal_risk_id), $control_id);
    if ($impact === false) {
        return 'no_impact';
    }

    $reason = (string) ($impact['skip_reason'] ?? '');
    if ($reason === '') {
        return 'no_impact';
    }

    return $reason;
}

function ce_control_can_create_plan(int $internal_risk_id, int $control_id): bool
{
    return ce_control_plan_skip_reason($internal_risk_id, $control_id) === null;
}

/**
 * @return int[]
 */
function ce_implementation_plan_creatable_control_ids(int $internal_risk_id): array
{
    if ($internal_risk_id <= 0) {
        return [];
    }

    if (!function_exists('ce_autofill_get_control_ids_for_risk')) {
        require_once realpath(__DIR__ . '/ce_autofill.php');
    }

    $linked = ce_autofill_get_control_ids_for_risk($internal_risk_id);

    return array_values(array_filter($linked, static function (int $control_id) use ($internal_risk_id): bool {
        return ce_control_can_create_plan($internal_risk_id, $control_id);
    }));
}

/**
 * @param array<int|string, string> $skip_reasons
 */
function ce_implementation_plan_primary_skip_reason(array $skip_reasons): string
{
    if ($skip_reasons === []) {
        return 'nothing_to_apply';
    }

    $counts = array_count_values($skip_reasons);
    arsort($counts);

    return (string) array_key_first($counts);
}

/**
 * @return array<string, mixed>|false
 */
function ce_control_action_insert(
    int $internal_risk_id,
    ?int $control_id,
    string $action_type,
    int $current_maturity,
    int $target_maturity,
    ?int $owner_user_id = null,
    ?string $due_date = null
) {
    $action_type = ($action_type === 'new_control') ? 'new_control' : (($action_type === 'apply_planned_ce') ? 'apply_planned_ce' : 'upgrade');
    $owner_user_id = ($owner_user_id !== null && $owner_user_id > 0) ? $owner_user_id : null;
    $due_date = ($due_date !== null && trim($due_date) !== '') ? trim($due_date) : null;

    if ($action_type === 'apply_planned_ce') {
        if ($target_maturity !== $current_maturity) {
            $target_maturity = $current_maturity;
        }
    } elseif ($target_maturity <= $current_maturity) {
        return false;
    }

    if (!ce_control_actions_table_exists() || $internal_risk_id <= 0) {
        return false;
    }

    $db = db_open();
    $stmt = $db->prepare("
        INSERT INTO control_actions
            (control_id, risk_id, action_type, current_maturity, target_maturity, status, owner_user_id, due_date)
        VALUES
            (:control_id, :risk_id, :action_type, :current_maturity, :target_maturity, 'planned', :owner_user_id, :due_date)
    ");
    $stmt->bindValue(':control_id', $control_id, $control_id > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
    $stmt->bindValue(':risk_id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->bindValue(':action_type', $action_type, PDO::PARAM_STR);
    $stmt->bindValue(':current_maturity', $current_maturity, PDO::PARAM_INT);
    $stmt->bindValue(':target_maturity', $target_maturity, PDO::PARAM_INT);
    if ($owner_user_id !== null) {
        $stmt->bindValue(':owner_user_id', $owner_user_id, PDO::PARAM_INT);
    } else {
        $stmt->bindValue(':owner_user_id', null, PDO::PARAM_NULL);
    }
    if ($due_date !== null) {
        $stmt->bindValue(':due_date', $due_date, PDO::PARAM_STR);
    } else {
        $stmt->bindValue(':due_date', null, PDO::PARAM_NULL);
    }
    $stmt->execute();
    $id = (int) $db->lastInsertId();
    db_close($db);

    if ($id <= 0) {
        return false;
    }

    return [
        'id' => $id,
        'control_id' => $control_id,
        'risk_id' => $internal_risk_id,
        'action_type' => $action_type,
        'current_maturity' => $current_maturity,
        'target_maturity' => $target_maturity,
        'status' => 'planned',
        'owner_user_id' => $owner_user_id,
        'due_date' => $due_date,
    ];
}

function ce_control_action_audit_log(int $display_risk_id, string $message): void
{
    if (!function_exists('write_log')) {
        return;
    }

    $uid = isset($_SESSION['uid']) ? (int) $_SESSION['uid'] : 0;
    write_log($display_risk_id, $uid, $message, 'risk');
}

/**
 * Create implementation plan records (no maturity / CE / risk changes).
 *
 * @return array{
 *   created:int,
 *   skipped:int,
 *   action_ids:int[],
 *   control_ids:int[],
 *   actions:array<int, array<string, mixed>>,
 *   status:string,
 *   applied:int,
 *   promoted:int
 * }
 */
function ce_create_implementation_plan(
    int $internal_risk_id,
    ?int $control_id = null,
    ?array $control_ids = null,
    ?int $owner_user_id = null,
    ?string $due_date = null
): array {
    $result = [
        'created' => 0,
        'skipped' => 0,
        'action_ids' => [],
        'control_ids' => [],
        'actions' => [],
        'status' => 'ok',
        'applied' => 0,
        'promoted' => 0,
        'ce_updated' => 0,
        'ce_skipped_manual' => 0,
        'skip_reasons' => [],
        'primary_skip_reason' => '',
    ];

    if (!ce_control_actions_table_exists()) {
        $result['status'] = 'table_missing';

        return $result;
    }

    if ($internal_risk_id <= 0) {
        $result['status'] = 'invalid_risk';

        return $result;
    }

    if (!function_exists('ce_autofill_get_control_ids_for_risk')) {
        require_once realpath(__DIR__ . '/ce_autofill.php');
    }

    $linked_ids = ce_autofill_get_control_ids_for_risk($internal_risk_id);
    if ($linked_ids === []) {
        $result['status'] = 'no_controls';

        return $result;
    }

    if ($control_ids !== null && $control_ids !== []) {
        $target_ids = array_values(array_unique(array_filter(array_map('intval', $control_ids), static function (int $id): bool {
            return $id > 0;
        })));
        foreach ($target_ids as $cid) {
            if (!in_array($cid, $linked_ids, true)) {
                $result['status'] = 'control_not_linked';

                return $result;
            }
        }
    } elseif ($control_id !== null && $control_id > 0) {
        if (!in_array($control_id, $linked_ids, true)) {
            $result['status'] = 'control_not_linked';

            return $result;
        }
        $target_ids = [$control_id];
    } else {
        $target_ids = $linked_ids;
    }

    if ($target_ids === []) {
        $result['status'] = 'nothing_to_apply';

        return $result;
    }

    $display_risk_id = get_display_risk_id($internal_risk_id);

    foreach ($target_ids as $cid) {
        $cid = (int) $cid;
        if ($cid <= 0) {
            $result['skipped']++;
            $result['skip_reasons'][$cid] = 'invalid_control';
            continue;
        }

        if (ce_control_action_find_open($internal_risk_id, $cid) !== null) {
            $result['skipped']++;
            $result['skip_reasons'][$cid] = 'open_action_exists';
            continue;
        }

        $plan = ce_control_action_resolve_plan($internal_risk_id, $cid);
        if ($plan === null) {
            $result['skipped']++;
            $result['skip_reasons'][$cid] = ce_control_plan_skip_reason($internal_risk_id, $cid) ?? 'no_impact';
            continue;
        }

        $catalog = get_framework_control_by_id($cid);
        $current_maturity = (int) ($plan['current_maturity'] ?? 0);
        $target_maturity = (int) ($plan['target_maturity'] ?? 0);
        $action_type = (string) ($plan['action_type'] ?? 'upgrade');

        $row = ce_control_action_insert(
            $internal_risk_id,
            $cid > 0 ? $cid : null,
            $action_type,
            $current_maturity,
            $target_maturity,
            $owner_user_id,
            $due_date
        );

        if ($row === false) {
            $result['skipped']++;
            continue;
        }

        $label = trim((string) ($catalog['control_number'] ?? '') . ' ' . (string) ($catalog['short_name'] ?? ''));
        if ($label === '') {
            $label = '#' . $cid;
        }

        if ($action_type === 'apply_planned_ce') {
            ce_control_action_audit_log(
                $display_risk_id,
                sprintf(
                    'Implementation plan created for control "%s" (ID %d): apply planned CE to current on risk %d.',
                    $label,
                    $cid,
                    $display_risk_id
                )
            );
        } else {
            ce_control_action_audit_log(
                $display_risk_id,
                sprintf(
                    'Implementation plan created for control "%s" (ID %d): maturity %d → %d on risk %d.',
                    $label,
                    $cid,
                    $current_maturity,
                    $target_maturity,
                    $display_risk_id
                )
            );
        }

        $result['created']++;
        $result['action_ids'][] = (int) $row['id'];
        $result['control_ids'][] = $cid;
        $result['actions'][] = $row;
    }

    $result['applied'] = $result['created'];
    $result['promoted'] = $result['created'];

    if ($result['created'] === 0 && ($result['status'] ?? '') === 'ok') {
        $result['status'] = 'nothing_to_apply';
        $result['primary_skip_reason'] = ce_implementation_plan_primary_skip_reason($result['skip_reasons']);
    }

    return $result;
}

/**
 * @return array<int, array<string, mixed>>
 */
function ce_control_actions_list_for_risk(int $internal_risk_id): array
{
    if (!ce_control_actions_table_exists() || $internal_risk_id <= 0) {
        return [];
    }

    $db = db_open();
    $stmt = $db->prepare("
        SELECT ca.*, fc.short_name, fc.control_number
        FROM control_actions ca
        LEFT JOIN framework_controls fc ON fc.id = ca.control_id
        WHERE ca.risk_id = :risk_id
        ORDER BY FIELD(ca.status, 'planned', 'in_progress', 'implemented', 'verified'), ca.due_date ASC, ca.id DESC
    ");
    $stmt->bindValue(':risk_id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    return is_array($rows) ? $rows : [];
}

/**
 * @return array<string, mixed>|false
 */
function ce_control_action_get(int $action_id): array|false
{
    if (!ce_control_actions_table_exists() || $action_id <= 0) {
        return false;
    }

    $db = db_open();
    $stmt = $db->prepare('SELECT * FROM control_actions WHERE id = :id LIMIT 1');
    $stmt->bindValue(':id', $action_id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    return $row ?: false;
}

function ce_set_control_maturity(int $control_id, int $target_maturity): bool
{
    if ($control_id <= 0 || $target_maturity < 0 || $target_maturity > 5) {
        return false;
    }

    $db = db_open();
    $stmt = $db->prepare('
        UPDATE framework_controls
        SET control_maturity = :target
        WHERE id = :id AND deleted = 0
    ');
    $stmt->bindValue(':target', $target_maturity, PDO::PARAM_INT);
    $stmt->bindValue(':id', $control_id, PDO::PARAM_INT);
    $stmt->execute();
    $ok = $stmt->rowCount() > 0;
    db_close($db);

    return $ok;
}

/**
 * Complete an implementation action: apply maturity, recompute CE + risk.
 *
 * @return array{ok:bool, reason?:string, action?:array<string, mixed>}
 */
function ce_complete_control_action(int $action_id): array
{
    if (!ce_control_actions_table_exists() || $action_id <= 0) {
        return ['ok' => false, 'reason' => 'invalid'];
    }

    $action = ce_control_action_get($action_id);
    if ($action === false) {
        return ['ok' => false, 'reason' => 'not_found'];
    }

    $status = (string) ($action['status'] ?? '');
    if (!in_array($status, ce_control_actions_open_statuses(), true)) {
        return ['ok' => false, 'reason' => 'not_open'];
    }

    $control_id = (int) ($action['control_id'] ?? 0);
    if ($control_id <= 0) {
        return ['ok' => false, 'reason' => 'missing_control'];
    }

    $action_type = (string) ($action['action_type'] ?? 'upgrade');
    $target_maturity = (int) ($action['target_maturity'] ?? 0);
    $previous = (int) ($action['current_maturity'] ?? 0);
    $internal_risk_id = (int) ($action['risk_id'] ?? 0);

    if ($action_type === 'apply_planned_ce') {
        if (!function_exists('ce_apply_planned_ce_on_risk')) {
            require_once realpath(__DIR__ . '/ce_control_recommendations.php');
        }

        $apply = ce_apply_planned_ce_on_risk($internal_risk_id, $control_id);
        if (empty($apply['ok'])) {
            return ['ok' => false, 'reason' => (string) ($apply['reason'] ?? 'planned_ce_failed')];
        }

        $db = db_open();
        $stmt = $db->prepare("
            UPDATE control_actions
            SET status = 'implemented'
            WHERE id = :id
        ");
        $stmt->bindValue(':id', $action_id, PDO::PARAM_INT);
        $stmt->execute();
        db_close($db);

        if (function_exists('persist_risk_scores_from_ce')) {
            persist_risk_scores_from_ce(get_display_risk_id($internal_risk_id));
        }

        $catalog = get_framework_control_by_id($control_id);
        $label = trim((string) ($catalog['control_number'] ?? '') . ' ' . (string) ($catalog['short_name'] ?? ''));
        if ($label === '') {
            $label = '#' . $control_id;
        }

        $display_risk_id = get_display_risk_id($internal_risk_id);
        ce_control_action_audit_log(
            $display_risk_id,
            sprintf(
                'Implementation completed for control "%s" (ID %d): planned CE applied to current (action #%d).',
                $label,
                $control_id,
                $action_id
            )
        );

        return [
            'ok' => true,
            'action' => array_merge($action, ['status' => 'implemented']),
            'ce_updated' => 1,
            'ce_skipped_manual' => 0,
        ];
    }

    if (!ce_set_control_maturity($control_id, $target_maturity)) {
        return ['ok' => false, 'reason' => 'maturity_update_failed'];
    }

    $db = db_open();
    $stmt = $db->prepare("
        UPDATE control_actions
        SET status = 'implemented'
        WHERE id = :id
    ");
    $stmt->bindValue(':id', $action_id, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);

    if (!function_exists('ce_recompute_current_ce_for_control')) {
        require_once realpath(__DIR__ . '/ce_drift.php');
    }

    $ce_result = ce_recompute_current_ce_for_control($control_id);

    $catalog = get_framework_control_by_id($control_id);
    $label = trim((string) ($catalog['control_number'] ?? '') . ' ' . (string) ($catalog['short_name'] ?? ''));
    if ($label === '') {
        $label = '#' . $control_id;
    }

    $display_risk_id = get_display_risk_id($internal_risk_id);
    ce_control_action_audit_log(
        $display_risk_id,
        sprintf(
            'Implementation completed for control "%s" (ID %d): maturity %d → %d (action #%d).',
            $label,
            $control_id,
            $previous,
            $target_maturity,
            $action_id
        )
    );

    if (function_exists('write_log')) {
        $uid = isset($_SESSION['uid']) ? (int) $_SESSION['uid'] : 0;
        write_log(
            risk_get_display_id((int) $control_id),
            $uid,
            sprintf(
                'Control "%s" maturity implemented %d → %d via action #%d.',
                $label,
                $previous,
                $target_maturity,
                $action_id
            ),
            'control'
        );
    }

    return [
        'ok' => true,
        'action' => array_merge($action, ['status' => 'implemented']),
        'ce_updated' => (int) ($ce_result['ce_updated'] ?? 0),
        'ce_skipped_manual' => (int) ($ce_result['ce_skipped_manual'] ?? 0),
    ];
}

function ce_control_action_update_status(int $action_id, string $status): bool
{
    if (!ce_control_actions_table_exists() || $action_id <= 0) {
        return false;
    }

    $allowed = ['planned', 'in_progress', 'implemented', 'verified'];
    if (!in_array($status, $allowed, true)) {
        return false;
    }

    $db = db_open();
    $stmt = $db->prepare('UPDATE control_actions SET status = :status WHERE id = :id');
    $stmt->bindValue(':status', $status, PDO::PARAM_STR);
    $stmt->bindValue(':id', $action_id, PDO::PARAM_INT);
    $stmt->execute();
    $ok = $stmt->rowCount() > 0;
    db_close($db);

    return $ok;
}
