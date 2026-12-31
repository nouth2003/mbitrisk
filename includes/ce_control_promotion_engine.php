<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * P6.3 — Auto Promotion Engine (P7 → P6 → Current).
 *
 * Lifecycle state transitions only — never recomputes CE (no ce_compute_ce).
 * CE values are validated and carried forward from P7 / P6.2d / manual input.
 */

require_once __DIR__ . '/control_proposal_engine.php';
require_once __DIR__ . '/ce_risk_scoring.php';

const CE_PROMOTION_STATE_P7 = 'p7';
const CE_PROMOTION_STATE_P6 = 'p6';
const CE_PROMOTION_STATE_CURRENT = 'current';
const CE_PROMOTION_STATE_REJECTED = 'rejected';

const CE_PROMOTION_SOURCE_P7 = 'p7_suggestions';
const CE_PROMOTION_SOURCE_PORTFOLIO = 'p6_2d_portfolio';
const CE_PROMOTION_SOURCE_MANUAL = 'manual';

/**
 * Preserve ISO control identifiers (e.g. A.8.16) without numeric coercion.
 *
 * @param mixed $control_id
 * @return int|string
 */
function ce_promotion_preserve_control_id($control_id)
{
    if (is_string($control_id) && trim($control_id) !== '') {
        return trim($control_id);
    }

    return (int) $control_id;
}

/**
 * Deterministic sort key for control rows.
 *
 * @param array<string, mixed> $row
 */
function ce_promotion_control_sort_key(array $row): string
{
    return (string) ce_promotion_preserve_control_id($row['control_id'] ?? '');
}

/**
 * @return array{ok: true}|array{ok: false, error: string}
 */
function ce_promotion_validate_ce_values(float $ce_l, float $ce_i): array
{
    if (!is_finite($ce_l) || !is_finite($ce_i)) {
        return ['ok' => false, 'error' => 'invalid_ce'];
    }
    if ($ce_l < 0.0 || $ce_l > 1.0 || $ce_i < 0.0 || $ce_i > 1.0) {
        return ['ok' => false, 'error' => 'ce_out_of_range'];
    }

    return ['ok' => true];
}

/**
 * Normalize promotion source module id.
 */
function ce_promotion_normalize_source(string $source): string
{
    $source = strtolower(trim($source));
    if (in_array($source, ['p7', 'p7_suggestions', 'p7_suggestion'], true)) {
        return CE_PROMOTION_SOURCE_P7;
    }
    if (in_array($source, ['p6_2d', 'p6_2d_portfolio', 'portfolio'], true)) {
        return CE_PROMOTION_SOURCE_PORTFOLIO;
    }

    return CE_PROMOTION_SOURCE_MANUAL;
}

/**
 * Map promotion source to proposal source enum.
 */
function ce_promotion_proposal_source(string $source): string
{
    return match (ce_promotion_normalize_source($source)) {
        CE_PROMOTION_SOURCE_P7, CE_PROMOTION_SOURCE_PORTFOLIO => CE_PROPOSAL_SOURCE_RECOMMENDED,
        default => CE_PROPOSAL_SOURCE_MANUAL,
    };
}

/**
 * Resolve library control id from int or ISO reference string.
 *
 * @return array{library_id: int, control_ref: int|string, is_iso: bool}
 */
function ce_promotion_resolve_control(array $control_row): array
{
    $raw = $control_row['control_id'] ?? ($control_row['library_control_id'] ?? 0);
    $ref = ce_promotion_preserve_control_id($raw);

    if (is_int($ref) && $ref > 0) {
        if (function_exists('ce_validate_control_id') && ce_validate_control_id($ref)) {
            return ['library_id' => $ref, 'control_ref' => $ref, 'is_iso' => false];
        }
    }

    if (is_string($ref) && $ref !== '') {
        $library_id = ce_promotion_lookup_library_id_by_ref($ref);

        return ['library_id' => $library_id, 'control_ref' => $ref, 'is_iso' => true];
    }

    $numeric = (int) $ref;

    return ['library_id' => $numeric > 0 ? $numeric : 0, 'control_ref' => $ref, 'is_iso' => false];
}

function ce_promotion_lookup_library_id_by_ref(string $ref): int
{
    $ref = trim($ref);
    if ($ref === '') {
        return 0;
    }

    if (!function_exists('table_exists') || !table_exists('framework_controls')) {
        return 0;
    }

    $db = db_open();

    if (table_exists('framework_control_mappings')) {
        $stmt = $db->prepare(
            'SELECT fcm.control_id
             FROM framework_control_mappings fcm
             INNER JOIN framework_controls fc ON fc.id = fcm.control_id AND fc.deleted = 0
             WHERE fcm.reference_name = :ref
             LIMIT 1'
        );
        $stmt->bindValue(':ref', $ref);
        $stmt->execute();
        $cid = (int) $stmt->fetchColumn();
        if ($cid > 0) {
            db_close($db);

            return $cid;
        }
    }

    if (function_exists('field_exists_in_table') && field_exists_in_table('control_number', 'framework_controls')) {
        $stmt = $db->prepare(
            'SELECT id FROM framework_controls WHERE control_number = :ref AND deleted = 0 LIMIT 1'
        );
        $stmt->bindValue(':ref', $ref);
        $stmt->execute();
        $cid = (int) $stmt->fetchColumn();
        if ($cid > 0) {
            db_close($db);

            return $cid;
        }
    }

    db_close($db);

    return 0;
}

function ce_promotion_risk_has_current_control(int $internal_risk_id, int $library_id): bool
{
    if ($internal_risk_id <= 0 || $library_id <= 0 || !table_exists('risk_control_effectiveness')) {
        return false;
    }

    $db = db_open();
    $stmt = $db->prepare(
        "SELECT 1 FROM risk_control_effectiveness
         WHERE risk_id = :rid AND control_id = :cid AND status = 'current' LIMIT 1"
    );
    $stmt->bindValue(':rid', $internal_risk_id, PDO::PARAM_INT);
    $stmt->bindValue(':cid', $library_id, PDO::PARAM_INT);
    $stmt->execute();
    $ok = (bool) $stmt->fetchColumn();
    db_close($db);

    return $ok;
}

/**
 * @param array<int, int|string> $forbidden
 */
function ce_promotion_is_forbidden(int|string $control_ref, array $forbidden): bool
{
    foreach ($forbidden as $item) {
        if ((string) $item === (string) $control_ref) {
            return true;
        }
    }

    return false;
}

/**
 * @param array<string, mixed> $meta
 */
function ce_promotion_write_lifecycle_log(
    int $risk_display_id,
    int $proposal_id,
    int $library_id,
    int|string $control_ref,
    string $action,
    string $before_state,
    string $after_state,
    string $source_module,
    int $user_id,
    array $meta = []
): void {
    if (!function_exists('table_exists') || !table_exists('control_promotion_log')) {
        return;
    }

    $db = db_open();
    $cols = ['proposal_id', 'control_id', 'promoted_by', 'promoted_at'];
    $vals = [':pid', ':cid', ':uid', 'NOW()'];
    $params = [
        ':pid' => max(0, $proposal_id),
        ':cid' => max(0, $library_id),
        ':uid' => max(0, $user_id),
    ];

    if (function_exists('field_exists_in_table')) {
        if (field_exists_in_table('risk_id', 'control_promotion_log')) {
            $cols[] = 'risk_id';
            $vals[] = ':rid';
            $params[':rid'] = $risk_display_id;
        }
        if (field_exists_in_table('control_ref', 'control_promotion_log')) {
            $cols[] = 'control_ref';
            $vals[] = ':cref';
            $params[':cref'] = (string) $control_ref;
        }
        if (field_exists_in_table('before_state', 'control_promotion_log')) {
            $cols[] = 'before_state';
            $vals[] = ':before';
            $params[':before'] = $before_state;
        }
        if (field_exists_in_table('after_state', 'control_promotion_log')) {
            $cols[] = 'after_state';
            $vals[] = ':after';
            $params[':after'] = $after_state;
        }
        if (field_exists_in_table('source_module', 'control_promotion_log')) {
            $cols[] = 'source_module';
            $vals[] = ':src';
            $params[':src'] = $source_module;
        }
        if (field_exists_in_table('action', 'control_promotion_log')) {
            $cols[] = 'action';
            $vals[] = ':action';
            $params[':action'] = $action;
        }
        if (field_exists_in_table('reason', 'control_promotion_log') && isset($meta['reason'])) {
            $cols[] = 'reason';
            $vals[] = ':reason';
            $params[':reason'] = (string) $meta['reason'];
        }
        if (field_exists_in_table('meta_json', 'control_promotion_log') && $meta !== []) {
            $cols[] = 'meta_json';
            $vals[] = ':meta';
            $params[':meta'] = json_encode($meta, JSON_UNESCAPED_UNICODE);
        }
    }

    $sql = 'INSERT INTO control_promotion_log (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $vals) . ')';
    $stmt = $db->prepare($sql);
    foreach ($params as $key => $val) {
        $stmt->bindValue($key, $val);
    }
    $stmt->execute();
    db_close($db);

    if (function_exists('ce_proposal_write_audit') && $proposal_id > 0) {
        ce_proposal_write_audit('PROMOTION_' . strtoupper($action), $proposal_id, $user_id, $risk_display_id, array_merge($meta, [
            'before_state' => $before_state,
            'after_state' => $after_state,
            'source_module' => $source_module,
            'control_ref' => (string) $control_ref,
        ]));
    }
}

/**
 * Find an approved proposal linked to risk matching control ref or library id.
 */
function ce_promotion_find_proposal_for_control(int $risk_display_id, int|string $control_ref, int $library_id): int
{
    foreach (ce_proposal_list_for_risk($risk_display_id, true) as $proposal) {
        $status = (string) ($proposal['status'] ?? '');
        if (!in_array($status, [CE_PROPOSAL_STATUS_APPROVED, CE_PROPOSAL_STATUS_PROMOTED], true)) {
            continue;
        }
        $pid = (int) ($proposal['id'] ?? 0);
        if ($pid <= 0) {
            continue;
        }
        $promoted_cid = (int) ($proposal['promoted_control_id'] ?? 0);
        if ($library_id > 0 && $promoted_cid === $library_id) {
            return $pid;
        }
        $title = strtolower(trim((string) ($proposal['title'] ?? '')));
        if (is_string($control_ref) && $title !== '' && $title === strtolower((string) $control_ref)) {
            return $pid;
        }
    }

    return 0;
}

/**
 * @param array<string, mixed> $control_row
 * @return array<string, mixed>
 */
function ce_promotion_upsert_planned_row(
    int $internal_risk_id,
    int $library_id,
    float $ce_l,
    float $ce_i,
    string $source_module
): array {
    if ($library_id <= 0) {
        return ['ok' => false, 'error' => 'no_library_control'];
    }

    $seen = [];
    $ok = ce_upsert_control_effectiveness(
        $internal_risk_id,
        $library_id,
        $ce_l,
        $ce_i,
        'planned',
        $seen,
        null,
        null,
        'promotion_' . $source_module,
        null,
        null,
        null,
        null,
        null,
        null,
        null,
        null,
        null,
        null,
        true
    );

    return $ok ? ['ok' => true] : ['ok' => false, 'error' => 'planned_upsert_failed'];
}

/**
 * P7 / portfolio / manual → P6 planned (approved proposal + optional RCE planned row).
 *
 * @param array<string, mixed> $control_row
 * @return array<string, mixed>
 */
function ce_promotion_approve_control(
    int $risk_display_id,
    array $control_row,
    string $source_module,
    int $user_id,
    array $options = []
): array {
    if ($user_id <= 0) {
        return ['ok' => false, 'error' => 'invalid_user'];
    }
    if (!ce_proposal_can_create()) {
        return ['ok' => false, 'error' => 'permission'];
    }

    $ce_l = (float) ($control_row['ce_l'] ?? $control_row['ce_likelihood'] ?? $control_row['ce_l_suggested'] ?? 0);
    $ce_i = (float) ($control_row['ce_i'] ?? $control_row['ce_impact'] ?? $control_row['ce_i_suggested'] ?? 0);
    $ce_check = ce_promotion_validate_ce_values($ce_l, $ce_i);
    if (empty($ce_check['ok'])) {
        return ['ok' => false, 'error' => (string) ($ce_check['error'] ?? 'invalid_ce')];
    }

    $resolved = ce_promotion_resolve_control($control_row);
    $library_id = (int) $resolved['library_id'];
    $control_ref = $resolved['control_ref'];

    $forbidden = is_array($options['forbidden_controls'] ?? null) ? $options['forbidden_controls'] : [];
    if (ce_promotion_is_forbidden($control_ref, $forbidden) || ($library_id > 0 && ce_promotion_is_forbidden($library_id, $forbidden))) {
        return ['ok' => false, 'error' => 'forbidden_control'];
    }

    if (!function_exists('get_internal_risk_id')) {
        require_once __DIR__ . '/functions.php';
    }
    $internal = (int) get_internal_risk_id($risk_display_id);
    if ($internal <= 0) {
        return ['ok' => false, 'error' => 'invalid_risk'];
    }

    if ($library_id > 0 && ce_promotion_risk_has_current_control($internal, $library_id)) {
        return ['ok' => false, 'error' => 'duplicate_active_control'];
    }

    $existing_pid = (int) ($control_row['proposal_id'] ?? 0);
    if ($existing_pid <= 0) {
        $existing_pid = ce_promotion_find_proposal_for_control($risk_display_id, $control_ref, $library_id);
    }

    $title = trim((string) ($control_row['title'] ?? $control_row['name'] ?? ''));
    if ($title === '') {
        $title = is_string($control_ref) ? (string) $control_ref : ('Control #' . $library_id);
    }

    $proposal_id = $existing_pid;
    if ($proposal_id <= 0) {
        $created = ce_proposal_create([
            'title' => $title,
            'description' => (string) ($control_row['description'] ?? $control_row['reasoning'] ?? ''),
            'ce_likelihood' => $ce_l,
            'ce_impact' => $ce_i,
            'source' => ce_promotion_proposal_source($source_module),
        ], $user_id, $risk_display_id);

        if (empty($created['ok']) || empty($created['proposal_id'])) {
            return [
                'ok' => false,
                'error' => (string) ($created['error'] ?? 'proposal_create_failed'),
                'detail' => $created,
            ];
        }
        $proposal_id = (int) $created['proposal_id'];
    }

    if (!ce_proposal_can_approve()) {
        ce_proposal_submit($proposal_id, $user_id);

        return [
            'ok' => true,
            'partial' => true,
            'proposal_id' => $proposal_id,
            'control_id' => ce_promotion_preserve_control_id($control_ref),
            'from' => CE_PROMOTION_STATE_P7,
            'to' => 'proposed',
            'status' => 'proposed',
        ];
    }

    $row = ce_proposal_get($proposal_id);
    $status = (string) ($row['status'] ?? '');
    if ($status === CE_PROPOSAL_STATUS_DRAFT || $status === CE_PROPOSAL_STATUS_PROPOSED) {
        ce_proposal_submit($proposal_id, $user_id);
    }
    if (!ce_proposal_check_approval($proposal_id)) {
        ce_proposal_approve($proposal_id, $user_id);
    }

    if ($library_id > 0) {
        $planned = ce_promotion_upsert_planned_row($internal, $library_id, $ce_l, $ce_i, $source_module);
        if (empty($planned['ok'])) {
            return ['ok' => false, 'error' => (string) ($planned['error'] ?? 'planned_failed'), 'proposal_id' => $proposal_id];
        }
    }

    ce_promotion_write_lifecycle_log(
        $risk_display_id,
        $proposal_id,
        $library_id,
        $control_ref,
        'approve',
        CE_PROMOTION_STATE_P7,
        CE_PROMOTION_STATE_P6,
        $source_module,
        $user_id,
        ['ce_l' => $ce_l, 'ce_i' => $ce_i]
    );

    return [
        'ok' => true,
        'proposal_id' => $proposal_id,
        'control_id' => ce_promotion_preserve_control_id($control_ref),
        'library_control_id' => $library_id > 0 ? $library_id : null,
        'from' => CE_PROMOTION_STATE_P7,
        'to' => CE_PROMOTION_STATE_P6,
        'status' => 'planned',
    ];
}

/**
 * P6 planned → current (delegates to P6.1b activation — no CE recomputation in this layer).
 *
 * @param array<string, mixed> $control_row
 * @return array<string, mixed>
 */
function ce_promotion_activate_control(
    int $risk_display_id,
    array $control_row,
    string $source_module,
    int $user_id,
    array $options = []
): array {
    if ($user_id <= 0) {
        return ['ok' => false, 'error' => 'invalid_user'];
    }
    if (!ce_proposal_can_activate_on_risk()) {
        return ['ok' => false, 'error' => 'permission'];
    }

    $resolved = ce_promotion_resolve_control($control_row);
    $library_id = (int) $resolved['library_id'];
    $control_ref = $resolved['control_ref'];

    $proposal_id = (int) ($control_row['proposal_id'] ?? 0);
    if ($proposal_id <= 0) {
        $proposal_id = ce_promotion_find_proposal_for_control($risk_display_id, $control_ref, $library_id);
    }

    if ($proposal_id <= 0) {
        $from_p7 = ce_promotion_normalize_source($source_module) === CE_PROMOTION_SOURCE_P7;
        $allow_skip = !empty($options['allow_skip_p6']);
        if ($from_p7 && !$allow_skip) {
            return ['ok' => false, 'error' => 'missing_planned_proposal'];
        }

        $approved = ce_promotion_approve_control($risk_display_id, $control_row, $source_module, $user_id, $options);
        if (empty($approved['ok'])) {
            return $approved;
        }
        $proposal_id = (int) ($approved['proposal_id'] ?? 0);
    }

    $proposal = ce_proposal_get($proposal_id);
    if ($proposal === null) {
        return ['ok' => false, 'error' => 'proposal_not_found'];
    }
    if ((string) ($proposal['status'] ?? '') === CE_PROPOSAL_STATUS_REJECTED) {
        return ['ok' => false, 'error' => 'rejected_control'];
    }
    if (!ce_proposal_check_approval($proposal_id) && ce_proposal_can_approve()) {
        $status = (string) ($proposal['status'] ?? '');
        if (in_array($status, [CE_PROPOSAL_STATUS_DRAFT, CE_PROPOSAL_STATUS_PROPOSED], true)) {
            ce_proposal_submit($proposal_id, $user_id);
        }
        ce_proposal_approve($proposal_id, $user_id);
    }
    if (!ce_proposal_check_approval($proposal_id)) {
        return ['ok' => false, 'error' => 'not_approved'];
    }

    $activated = ce_proposal_activate_on_risk($proposal_id, $risk_display_id, $user_id);
    if (empty($activated['ok'])) {
        return $activated;
    }

    $activated_cid = (int) ($activated['control_id'] ?? $library_id);

    ce_promotion_write_lifecycle_log(
        $risk_display_id,
        $proposal_id,
        $activated_cid,
        $control_ref,
        'activate',
        CE_PROMOTION_STATE_P6,
        CE_PROMOTION_STATE_CURRENT,
        $source_module,
        $user_id
    );

    return [
        'ok' => true,
        'proposal_id' => $proposal_id,
        'control_id' => ce_promotion_preserve_control_id($control_ref),
        'library_control_id' => $activated_cid,
        'from' => CE_PROMOTION_STATE_P6,
        'to' => CE_PROMOTION_STATE_CURRENT,
        'status' => 'current',
        'activation' => $activated,
    ];
}

/**
 * @param array<string, mixed> $control_row
 * @return array<string, mixed>
 */
function ce_promotion_reject_control(
    int $risk_display_id,
    array $control_row,
    string $source_module,
    int $user_id,
    string $reason = ''
): array {
    if ($user_id <= 0) {
        return ['ok' => false, 'error' => 'invalid_user'];
    }

    $resolved = ce_promotion_resolve_control($control_row);
    $library_id = (int) $resolved['library_id'];
    $control_ref = $resolved['control_ref'];

    $proposal_id = (int) ($control_row['proposal_id'] ?? 0);
    if ($proposal_id <= 0) {
        $proposal_id = ce_promotion_find_proposal_for_control($risk_display_id, $control_ref, $library_id);
    }

    $from_state = $proposal_id > 0 ? CE_PROMOTION_STATE_P6 : CE_PROMOTION_STATE_P7;

    if ($proposal_id > 0 && ce_proposal_can_approve()) {
        ce_proposal_reject($proposal_id, $user_id, $reason);
    } elseif ($proposal_id > 0 && ce_proposal_lifecycle_ready()) {
        if (!function_exists('get_internal_risk_id')) {
            require_once __DIR__ . '/functions.php';
        }
        $internal = (int) get_internal_risk_id($risk_display_id);
        if ($internal > 0) {
            ce_proposal_sync_map_activation_status($proposal_id, $internal, CE_PROPOSAL_ACTIVATION_REJECTED);
        }
    }

    if ($library_id > 0 && function_exists('get_internal_risk_id')) {
        $internal = (int) get_internal_risk_id($risk_display_id);
        if ($internal > 0) {
            ce_proposal_remove_planned_row($internal, $library_id);
        }
    }

    ce_promotion_write_lifecycle_log(
        $risk_display_id,
        $proposal_id,
        $library_id,
        $control_ref,
        'reject',
        $from_state,
        CE_PROMOTION_STATE_REJECTED,
        $source_module,
        $user_id,
        ['reason' => $reason]
    );

    return [
        'ok' => true,
        'proposal_id' => $proposal_id,
        'control_id' => ce_promotion_preserve_control_id($control_ref),
        'from' => $from_state,
        'to' => CE_PROMOTION_STATE_REJECTED,
        'status' => 'rejected',
        'reason' => $reason,
    ];
}

/**
 * Sort controls deterministically (control_id ASC).
 *
 * @param array<int, array<string, mixed>> $controls
 * @return array<int, array<string, mixed>>
 */
function ce_promotion_sort_controls(array $controls): array
{
    usort($controls, static function (array $a, array $b): int {
        return strcmp(ce_promotion_control_sort_key($a), ce_promotion_control_sort_key($b));
    });

    return $controls;
}

/**
 * P6.3 — promote controls through governance lifecycle (state transitions only).
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function ce_promote_controls(array $input): array
{
    $action = strtolower((string) ($input['action'] ?? 'approve'));
    $source = ce_promotion_normalize_source((string) ($input['source'] ?? CE_PROMOTION_SOURCE_MANUAL));
    $user_id = (int) ($input['user_id'] ?? ($_SESSION['uid'] ?? 0));
    $timestamp = (string) ($input['timestamp'] ?? date('Y-m-d'));
    if ($timestamp === 'auto') {
        $timestamp = date('Y-m-d H:i:s');
    }

    $options = [
        'forbidden_controls' => is_array($input['constraints']['forbidden_controls'] ?? null)
            ? $input['constraints']['forbidden_controls']
            : [],
        'allow_skip_p6' => !empty($input['allow_skip_p6']),
    ];

    if ($action === 'batch_promote') {
        return ce_promotion_batch_promote($input, $source, $user_id, $timestamp, $options);
    }

    $risk_id = (int) ($input['risk_id'] ?? 0);
    if ($risk_id <= 0) {
        return [
            'ok' => false,
            'error' => 'invalid_risk',
            'meta' => ['deterministic' => true, 'ce_recomputed' => false],
        ];
    }

    $controls = is_array($input['controls'] ?? null) ? $input['controls'] : [];
    if ($controls === []) {
        return [
            'ok' => false,
            'error' => 'no_controls',
            'meta' => ['deterministic' => true, 'ce_recomputed' => false],
        ];
    }

    $controls = ce_promotion_sort_controls($controls);
    $target_state = strtolower((string) ($input['target_state'] ?? 'planned'));
    $reason = (string) ($input['reason'] ?? '');

    $promoted = [];
    $activated = [];
    $rejected = [];
    $errors = [];

    foreach ($controls as $control_row) {
        if (!is_array($control_row)) {
            $errors[] = ['error' => 'malformed_control'];
            continue;
        }

        $effective_action = $action;
        if ($action === 'approve' && $target_state === 'current') {
            $effective_action = 'activate';
        }

        $result = match ($effective_action) {
            'reject' => ce_promotion_reject_control($risk_id, $control_row, $source, $user_id, $reason),
            'activate' => ce_promotion_activate_control($risk_id, $control_row, $source, $user_id, $options),
            'batch_promote' => ce_promotion_activate_control($risk_id, $control_row, $source, $user_id, $options),
            default => ce_promotion_approve_control($risk_id, $control_row, $source, $user_id, $options),
        };

        if (empty($result['ok'])) {
            $errors[] = array_merge(['control_id' => ce_promotion_preserve_control_id($control_row['control_id'] ?? '')], $result);
            continue;
        }

        if (($result['status'] ?? '') === 'rejected') {
            $rejected[] = $result;
        } elseif (($result['status'] ?? '') === 'current') {
            $activated[] = $result;
        } else {
            $promoted[] = $result;
        }
    }

    return [
        'ok' => $errors === [],
        'risk_id' => $risk_id,
        'promoted_controls' => $promoted,
        'activated_controls' => $activated,
        'rejected_controls' => $rejected,
        'errors' => $errors,
        'audit' => [
            'user_id' => $user_id,
            'timestamp' => $timestamp,
            'source' => $source,
        ],
        'meta' => [
            'deterministic' => true,
            'ce_recomputed' => false,
        ],
    ];
}

/**
 * @param array<string, mixed> $input
 * @param array<string, mixed> $options
 * @return array<string, mixed>
 */
function ce_promotion_batch_promote(
    array $input,
    string $source,
    int $user_id,
    string $timestamp,
    array $options = []
): array {
    $items = is_array($input['items'] ?? null) ? $input['items'] : [];
    if ($items === [] && isset($input['risk_id'])) {
        $items = [[
            'risk_id' => (int) $input['risk_id'],
            'controls' => $input['controls'] ?? [],
            'target_state' => $input['target_state'] ?? 'planned',
        ]];
    }

    usort($items, static fn (array $a, array $b): int => ((int) ($a['risk_id'] ?? 0)) <=> ((int) ($b['risk_id'] ?? 0)));

    $all_promoted = [];
    $all_activated = [];
    $all_rejected = [];
    $all_errors = [];
    $risk_results = [];

    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }
        $risk_id = (int) ($item['risk_id'] ?? 0);
        if ($risk_id <= 0) {
            continue;
        }

        $target_state = strtolower((string) ($item['target_state'] ?? 'planned'));
        $action = $target_state === 'current' ? 'activate' : 'approve';

        $result = ce_promote_controls([
            'risk_id' => $risk_id,
            'source' => $source,
            'action' => $action,
            'controls' => $item['controls'] ?? [],
            'target_state' => $target_state,
            'user_id' => $user_id,
            'timestamp' => $timestamp,
            'constraints' => $input['constraints'] ?? [],
            'allow_skip_p6' => $options['allow_skip_p6'] ?? false,
            'reason' => $item['reason'] ?? ($input['reason'] ?? ''),
        ]);

        $risk_results[] = $result;
        $all_promoted = array_merge($all_promoted, (array) ($result['promoted_controls'] ?? []));
        $all_activated = array_merge($all_activated, (array) ($result['activated_controls'] ?? []));
        $all_rejected = array_merge($all_rejected, (array) ($result['rejected_controls'] ?? []));
        $all_errors = array_merge($all_errors, (array) ($result['errors'] ?? []));
    }

    return [
        'ok' => $all_errors === [],
        'batch' => true,
        'risk_results' => $risk_results,
        'promoted_controls' => $all_promoted,
        'activated_controls' => $all_activated,
        'rejected_controls' => $all_rejected,
        'errors' => $all_errors,
        'audit' => [
            'user_id' => $user_id,
            'timestamp' => $timestamp,
            'source' => $source,
        ],
        'meta' => [
            'deterministic' => true,
            'ce_recomputed' => false,
        ],
    ];
}

/**
 * Build promotion payload from P6.2d portfolio selected_controls row.
 *
 * @param array<string, mixed> $selected_row
 * @return array<string, mixed>
 */
function ce_promotion_payload_from_portfolio_row(array $selected_row): array
{
    $control_id = $selected_row['control_id'] ?? 0;
    $ce = isset($selected_row['ce']) ? (float) $selected_row['ce'] : null;

    return [
        'control_id' => ce_promotion_preserve_control_id($control_id),
        'ce_l' => (float) ($selected_row['ce_l'] ?? $ce ?? $selected_row['effectiveness_likelihood'] ?? 0),
        'ce_i' => (float) ($selected_row['ce_i'] ?? $ce ?? $selected_row['effectiveness_impact'] ?? 0),
        'cost' => (float) ($selected_row['cost'] ?? 0),
        'proposal_id' => (int) ($selected_row['proposal_id'] ?? 0),
    ];
}

/**
 * Build promotion payload from P7 suggestion row.
 *
 * @param array<string, mixed> $suggestion_row
 * @return array<string, mixed>
 */
function ce_promotion_payload_from_p7_row(array $suggestion_row): array
{
    $ce_l = (float) ($suggestion_row['ce_l_suggested'] ?? 0);
    $ce_i = (float) ($suggestion_row['ce_i_suggested'] ?? 0);
    if ($ce_l <= 0 && isset($suggestion_row['ce_l_pct'])) {
        $ce_l = ((float) $suggestion_row['ce_l_pct']) / 100.0;
    }
    if ($ce_i <= 0 && isset($suggestion_row['ce_i_pct'])) {
        $ce_i = ((float) $suggestion_row['ce_i_pct']) / 100.0;
    }

    $library_id = (int) ($suggestion_row['library_control_id'] ?? 0);
    if ($library_id > 0) {
        $control_id = $library_id;
    } else {
        $control_id = $suggestion_row['framework_ref'] ?? $suggestion_row['control_id'] ?? 0;
    }

    return [
        'control_id' => ce_promotion_preserve_control_id($control_id),
        'title' => (string) ($suggestion_row['name'] ?? ''),
        'description' => (string) ($suggestion_row['reasoning'] ?? ''),
        'ce_l' => $ce_l,
        'ce_i' => $ce_i,
        'cost' => (float) ($suggestion_row['cost'] ?? 0),
    ];
}
