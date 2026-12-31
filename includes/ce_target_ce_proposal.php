<?php

declare(strict_types=1);

/**
 * P6.8 — Target CE change proposals (per control, per dimension).
 * Target/planned CE must not be written directly; changes go through ce_proposals workflow.
 */

if (!defined('CE_TARGET_CE_PROPOSAL_LIFECYCLE')) {
    define('CE_TARGET_CE_PROPOSAL_LIFECYCLE', 'target');
}

if (!defined('CE_TARGET_CE_PROPOSAL_STATUS_DRAFT')) {
    define('CE_TARGET_CE_PROPOSAL_STATUS_DRAFT', 'draft');
}
if (!defined('CE_TARGET_CE_PROPOSAL_STATUS_SUBMITTED')) {
    define('CE_TARGET_CE_PROPOSAL_STATUS_SUBMITTED', 'submitted');
}
if (!defined('CE_TARGET_CE_PROPOSAL_STATUS_APPROVED')) {
    define('CE_TARGET_CE_PROPOSAL_STATUS_APPROVED', 'approved');
}
if (!defined('CE_TARGET_CE_PROPOSAL_STATUS_REJECTED')) {
    define('CE_TARGET_CE_PROPOSAL_STATUS_REJECTED', 'rejected');
}

function ce_target_ce_proposal_tables_ready(): bool
{
    return function_exists('table_exists') && table_exists('ce_proposals');
}

function ce_target_ce_proposal_enabled(): bool
{
    if (!ce_target_ce_proposal_tables_ready()) {
        return false;
    }
    if (!function_exists('get_setting')) {
        return true;
    }
    $flag = get_setting('ce_target_ce_proposal_workflow_enabled');
    if ($flag === null || $flag === false || $flag === '') {
        return true;
    }

    return $flag === '1' || $flag === 1 || $flag === true;
}

function ce_target_ce_proposal_block_direct_writes(): bool
{
    return ce_target_ce_proposal_enabled();
}

/**
 * Whether POST ce_planned contains values that differ from stored planned CE.
 * Form saves include ce_planned[] inputs even when only meta fields changed.
 *
 * @param array<string, mixed> $post
 */
function ce_target_ce_proposal_post_has_dirty_planned_ce(int $display_risk_id, array $post): bool
{
    if (empty($post['ce_planned']) || !is_array($post['ce_planned'])) {
        return false;
    }

    if (!function_exists('get_internal_risk_id')) {
        require_once realpath(__DIR__ . '/functions.php');
    }
    $internal = get_internal_risk_id($display_risk_id);
    if ($internal <= 0) {
        return false;
    }

    if (!function_exists('ce_load_control_effectiveness')) {
        require_once realpath(__DIR__ . '/ce_mitigation_controls_ui.php');
    }
    if (!function_exists('ce_ui_index_by_control_id')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring_ui.php');
    }

    $loaded = ce_load_control_effectiveness($internal);
    $planned_by_id = ce_ui_index_by_control_id($loaded['planned'] ?? []);

    foreach ($post['ce_planned'] as $control_id_raw => $values) {
        if (!is_array($values)) {
            continue;
        }
        $control_id = (int) $control_id_raw;
        if ($control_id <= 0) {
            continue;
        }

        $post_l = array_key_exists('effectiveness_likelihood', $values)
            && $values['effectiveness_likelihood'] !== '' && $values['effectiveness_likelihood'] !== null
            ? (float) $values['effectiveness_likelihood'] : null;
        $post_i = array_key_exists('effectiveness_impact', $values)
            && $values['effectiveness_impact'] !== '' && $values['effectiveness_impact'] !== null
            ? (float) $values['effectiveness_impact'] : null;

        if ($post_l === null && $post_i === null) {
            continue;
        }

        $stored = $planned_by_id[$control_id] ?? null;
        $stored_l = (float) ce_target_ce_proposal_percent_from_row($stored, 'ce_likelihood');
        $stored_i = (float) ce_target_ce_proposal_percent_from_row($stored, 'ce_impact');

        if ($post_l !== null && abs($post_l - $stored_l) > 0.05) {
            return true;
        }
        if ($post_i !== null && abs($post_i - $stored_i) > 0.05) {
            return true;
        }
    }

    return false;
}

function ce_target_ce_proposal_can_create(): bool
{
    return function_exists('has_permission')
        && has_permission('plan_mitigations')
        && (!function_exists('is_risk_mgmt_viewer_role') || !is_risk_mgmt_viewer_role());
}

function ce_target_ce_proposal_can_approve(): bool
{
    if (function_exists('ce_proposal_can_approve')) {
        require_once __DIR__ . '/control_proposal_engine.php';

        return ce_proposal_can_approve();
    }

    return function_exists('has_permission')
        && (has_permission('admin') || has_permission('risk_governance') || has_permission('accept_mitigation'));
}

/**
 * @return array<string, mixed>|null
 */
function ce_target_ce_proposal_get(int $proposal_id): ?array
{
    if ($proposal_id <= 0 || !ce_target_ce_proposal_tables_ready()) {
        return null;
    }

    $db = db_open();
    $stmt = $db->prepare('SELECT * FROM ce_proposals WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $proposal_id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    return is_array($row) ? $row : null;
}

/**
 * @return array<int, array<string, mixed>>
 */
function ce_target_ce_proposal_list_for_risk(int $internal_risk_id, ?string $status = null): array
{
    if ($internal_risk_id <= 0 || !ce_target_ce_proposal_tables_ready()) {
        return [];
    }

    $sql = 'SELECT * FROM ce_proposals WHERE risk_id = :risk_id';
    $params = [':risk_id' => $internal_risk_id];
    if ($status !== null && $status !== '') {
        $sql .= ' AND status = :status';
        $params[':status'] = $status;
    }
    $sql .= ' ORDER BY created_at DESC, id DESC';

    $db = db_open();
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    return is_array($rows) ? $rows : [];
}

function ce_target_ce_proposal_normalize_field(string $field_name): ?string
{
    $field_name = trim($field_name);
    if ($field_name === 'ce_likelihood' || $field_name === 'effectiveness_likelihood') {
        return 'ce_likelihood';
    }
    if ($field_name === 'ce_impact' || $field_name === 'effectiveness_impact') {
        return 'ce_impact';
    }

    return null;
}

function ce_target_ce_proposal_percent_from_row(?array $row, string $field_name): int
{
    if (!is_array($row)) {
        return 0;
    }
    if ($field_name === 'ce_likelihood') {
        $v = (float) ($row['effectiveness_likelihood'] ?? $row['ce_likelihood'] ?? 0);

        return (int) round($v > 1.0 ? $v : $v * 100.0);
    }
    $v = (float) ($row['effectiveness_impact'] ?? $row['ce_impact'] ?? 0);

    return (int) round($v > 1.0 ? $v : $v * 100.0);
}

/**
 * @param array<string, mixed> $data
 * @return array{ok: bool, proposal_id?: int, errors?: string[]}
 */
function ce_target_ce_proposal_create(array $data, int $user_id): array
{
    global $lang;

    if (!ce_target_ce_proposal_tables_ready()) {
        return ['ok' => false, 'errors' => ['CE proposal storage is not available.']];
    }
    if ($user_id <= 0) {
        return ['ok' => false, 'errors' => [$lang['NoPermission'] ?? 'Permission denied.']];
    }
    if (!ce_target_ce_proposal_can_create()) {
        return ['ok' => false, 'errors' => [$lang['NoPermission'] ?? 'Permission denied.']];
    }

    $internal_risk_id = (int) ($data['risk_id'] ?? 0);
    $control_id = (int) ($data['control_id'] ?? 0);
    $field_name = ce_target_ce_proposal_normalize_field((string) ($data['field_name'] ?? ''));
    $new_value = (int) ($data['new_value'] ?? -1);
    $reason = trim((string) ($data['reason'] ?? ''));
    $evidence = trim((string) ($data['evidence'] ?? ''));

    $errors = [];
    if ($internal_risk_id <= 0) {
        $errors[] = $lang['YouNeedToSpecifyAnIdParameter'] ?? 'Invalid risk id.';
    }
    if ($control_id <= 0) {
        $errors[] = 'Invalid control id.';
    }
    if ($field_name === null) {
        $errors[] = 'Invalid field name.';
    }
    if ($new_value < 0 || $new_value > 100) {
        $errors[] = 'New CE value must be between 0 and 100.';
    }
    if ($reason === '') {
        $errors[] = $lang['CEChangeReasonRequired'] ?? 'Reason is required.';
    }
    if ($errors !== []) {
        return ['ok' => false, 'errors' => $errors];
    }

    if (!function_exists('ce_governance_fetch_existing_row')) {
        require_once __DIR__ . '/ce_governance.php';
    }
    $old_row = ce_governance_fetch_existing_row($internal_risk_id, $control_id, 'planned');
    $old_value = ce_target_ce_proposal_percent_from_row($old_row, (string) $field_name);
    if ($old_value === $new_value) {
        return ['ok' => false, 'errors' => ['New value matches the current target CE.']];
    }

    $db = db_open();
    $stmt = $db->prepare(
        'INSERT INTO ce_proposals
            (risk_id, control_id, field_name, old_value, new_value, lifecycle_stage, reason, evidence,
             created_by, status, created_at)
         VALUES
            (:risk_id, :control_id, :field_name, :old_value, :new_value, :lifecycle_stage, :reason, :evidence,
             :created_by, :status, NOW())'
    );
    $stmt->execute([
        ':risk_id' => $internal_risk_id,
        ':control_id' => $control_id,
        ':field_name' => $field_name,
        ':old_value' => $old_value,
        ':new_value' => $new_value,
        ':lifecycle_stage' => CE_TARGET_CE_PROPOSAL_LIFECYCLE,
        ':reason' => $reason,
        ':evidence' => $evidence !== '' ? $evidence : null,
        ':created_by' => $user_id,
        ':status' => CE_TARGET_CE_PROPOSAL_STATUS_DRAFT,
    ]);
    $proposal_id = (int) $db->lastInsertId();
    db_close($db);

    return ['ok' => true, 'proposal_id' => $proposal_id];
}

/**
 * @return array{ok: bool, errors?: string[]}
 */
function ce_target_ce_proposal_submit(int $proposal_id, int $user_id): array
{
    global $lang;

    $row = ce_target_ce_proposal_get($proposal_id);
    if (!$row) {
        return ['ok' => false, 'errors' => ['Proposal not found.']];
    }
    if (($row['status'] ?? '') !== CE_TARGET_CE_PROPOSAL_STATUS_DRAFT) {
        return ['ok' => false, 'errors' => ['Only draft proposals can be submitted.']];
    }
    if ((int) ($row['created_by'] ?? 0) !== $user_id) {
        return ['ok' => false, 'errors' => [$lang['NoPermission'] ?? 'Only the author can submit this proposal.']];
    }
    if (trim((string) ($row['reason'] ?? '')) === '') {
        return ['ok' => false, 'errors' => [$lang['CEChangeReasonRequired'] ?? 'Reason is required.']];
    }

    $db = db_open();
    $stmt = $db->prepare(
        "UPDATE ce_proposals SET status = :status WHERE id = :id AND status = 'draft'"
    );
    $stmt->execute([
        ':status' => CE_TARGET_CE_PROPOSAL_STATUS_SUBMITTED,
        ':id' => $proposal_id,
    ]);
    $updated = $stmt->rowCount() > 0;
    db_close($db);

    return $updated
        ? ['ok' => true]
        : ['ok' => false, 'errors' => ['Submit failed.']];
}

/**
 * Apply approved proposal to planned RCE row (single dimension).
 *
 * @param array<string, mixed> $row
 */
function ce_target_ce_proposal_apply_row(array $row, int $approver_user_id): bool
{
    $internal_risk_id = (int) ($row['risk_id'] ?? 0);
    $control_id = (int) ($row['control_id'] ?? 0);
    $field_name = (string) ($row['field_name'] ?? '');
    $new_value = max(0, min(100, (int) ($row['new_value'] ?? 0)));
    $new_fraction = $new_value / 100.0;
    $reason = trim((string) ($row['reason'] ?? ''));
    $evidence = trim((string) ($row['evidence'] ?? ''));

    if ($internal_risk_id <= 0 || $control_id <= 0 || $field_name === '') {
        return false;
    }

    if (!function_exists('ce_governance_fetch_existing_row')) {
        require_once __DIR__ . '/ce_governance.php';
    }
    if (!function_exists('ce_upsert_control_effectiveness')) {
        require_once __DIR__ . '/ce_risk_scoring.php';
    }
    if (!function_exists('ce_change_control_with_context')) {
        require_once __DIR__ . '/ce_change_control.php';
    }

    $existing = ce_governance_fetch_existing_row($internal_risk_id, $control_id, 'planned');
    $el = $existing
        ? (float) ($existing['effectiveness_likelihood'] ?? 0)
        : 0.0;
    $ei = $existing
        ? (float) ($existing['effectiveness_impact'] ?? 0)
        : 0.0;
    if ($el > 1.0) {
        $el /= 100.0;
    }
    if ($ei > 1.0) {
        $ei /= 100.0;
    }

    if ($field_name === 'ce_likelihood') {
        $el = $new_fraction;
    } else {
        $ei = $new_fraction;
    }

    $seen = [];

    return (bool) ce_change_control_with_context([
        'risk_id' => $internal_risk_id,
        'control_id' => $control_id,
        'source' => defined('CE_CHANGE_SOURCE_API') ? CE_CHANGE_SOURCE_API : 'api',
        'context' => 'target',
        'apply_approved_ce_proposal' => true,
        'apply_approved_request' => true,
        'bypass_lifecycle' => true,
        'justification' => $reason !== '' ? $reason : null,
        'evidence_url' => $evidence !== '' ? $evidence : null,
        'user_id' => (int) ($row['created_by'] ?? $approver_user_id),
    ], static function () use (
        $internal_risk_id,
        $control_id,
        $el,
        $ei,
        $reason,
        $seen
    ): bool {
        return ce_upsert_control_effectiveness(
            $internal_risk_id,
            $control_id,
            $el,
            $ei,
            'planned',
            $seen,
            null,
            null,
            null,
            null,
            null,
            $reason !== '' ? $reason : null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            true
        );
    });
}

/**
 * @return array{ok: bool, errors?: string[]}
 */
function ce_target_ce_proposal_approve(int $proposal_id, int $user_id): array
{
    global $lang;

    if (!ce_target_ce_proposal_can_approve()) {
        return ['ok' => false, 'errors' => [$lang['NoPermission'] ?? 'Permission denied.']];
    }

    $row = ce_target_ce_proposal_get($proposal_id);
    if (!$row) {
        return ['ok' => false, 'errors' => ['Proposal not found.']];
    }
    if (($row['status'] ?? '') !== CE_TARGET_CE_PROPOSAL_STATUS_SUBMITTED) {
        return ['ok' => false, 'errors' => ['Only submitted proposals can be approved.']];
    }

    if (!ce_target_ce_proposal_apply_row($row, $user_id)) {
        return ['ok' => false, 'errors' => [$lang['SaveFailed'] ?? 'Failed to apply CE change.']];
    }

    $db = db_open();
    $stmt = $db->prepare(
        "UPDATE ce_proposals SET status = :status, approved_by = :by, approved_at = NOW()
         WHERE id = :id AND status = 'submitted'"
    );
    $stmt->execute([
        ':status' => CE_TARGET_CE_PROPOSAL_STATUS_APPROVED,
        ':by' => $user_id,
        ':id' => $proposal_id,
    ]);
    $updated = $stmt->rowCount() > 0;
    db_close($db);

    if (!$updated) {
        return ['ok' => false, 'errors' => ['Approve failed.']];
    }

    ce_target_ce_proposal_write_audit($row, $user_id);

    $internal_risk_id = (int) ($row['risk_id'] ?? 0);
    if ($internal_risk_id > 0) {
        if (!function_exists('ce_clear_manual_target_override_if_disabled')) {
            require_once __DIR__ . '/ce_risk_scoring_ui.php';
        }
        ce_clear_manual_target_override_if_disabled($internal_risk_id);
        if (function_exists('ce_recalculate_risk_from_controls')) {
            require_once __DIR__ . '/ce_risk_calculator.php';
            ce_recalculate_risk_from_controls($internal_risk_id, true);
        } elseif (function_exists('persist_risk_scores_from_ce')) {
            persist_risk_scores_from_ce(get_display_risk_id($internal_risk_id));
        }
    }

    return ['ok' => true];
}

/**
 * @return array{ok: bool, errors?: string[]}
 */
function ce_target_ce_proposal_reject(int $proposal_id, int $user_id): array
{
    global $lang;

    if (!ce_target_ce_proposal_can_approve()) {
        return ['ok' => false, 'errors' => [$lang['NoPermission'] ?? 'Permission denied.']];
    }

    $row = ce_target_ce_proposal_get($proposal_id);
    if (!$row) {
        return ['ok' => false, 'errors' => ['Proposal not found.']];
    }
    if (($row['status'] ?? '') !== CE_TARGET_CE_PROPOSAL_STATUS_SUBMITTED) {
        return ['ok' => false, 'errors' => ['Only submitted proposals can be rejected.']];
    }

    $db = db_open();
    $stmt = $db->prepare(
        "UPDATE ce_proposals SET status = :status, approved_by = :by, approved_at = NOW()
         WHERE id = :id AND status = 'submitted'"
    );
    $stmt->execute([
        ':status' => CE_TARGET_CE_PROPOSAL_STATUS_REJECTED,
        ':by' => $user_id,
        ':id' => $proposal_id,
    ]);
    $updated = $stmt->rowCount() > 0;
    db_close($db);

    return $updated
        ? ['ok' => true]
        : ['ok' => false, 'errors' => ['Reject failed.']];
}

/**
 * Audit log on approval (structured audit_log when available).
 *
 * @param array<string, mixed> $row
 */
function ce_target_ce_proposal_write_audit(array $row, int $approved_by): void
{
    $display_risk_id = get_display_risk_id((int) ($row['risk_id'] ?? 0));
    $field_name = (string) ($row['field_name'] ?? '');
    $old_value = (int) ($row['old_value'] ?? 0);
    $new_value = (int) ($row['new_value'] ?? 0);

    if (function_exists('ownership_write_change_log') && function_exists('ownership_audit_columns_ready')) {
        require_once __DIR__ . '/ce_ownership.php';
        if (ownership_audit_columns_ready()) {
            ownership_write_change_log(
                $display_risk_id,
                $field_name,
                $old_value,
                $new_value,
                CE_TARGET_CE_PROPOSAL_LIFECYCLE
            );

            return;
        }
    }

    if (!function_exists('write_log')) {
        require_once __DIR__ . '/functions.php';
    }
    $username = $_SESSION['user'] ?? 'system';
    $message = sprintf(
        'Target CE proposal #%d approved: `%s` (%d => %d) by "%s" (approver id %d).',
        (int) ($row['id'] ?? 0),
        $field_name,
        $old_value,
        $new_value,
        $username,
        $approved_by
    );
    write_log($display_risk_id, $approved_by, $message, 'risk');
}

/**
 * Pending target CE proposals (draft/submitted) keyed by control_id.
 * Latest proposal per dimension wins.
 *
 * @return array<int, array{ce_l?: float, ce_i?: float, status: string, proposal_ids: int[]}>
 */
function ce_target_ce_proposal_pending_overlay_by_control(int $internal_risk_id): array
{
    if ($internal_risk_id <= 0 || !ce_target_ce_proposal_tables_ready()) {
        return [];
    }

    $rows = ce_target_ce_proposal_list_for_risk($internal_risk_id);
    $overlay = [];
    foreach ($rows as $row) {
        $status = (string) ($row['status'] ?? '');
        if ($status !== CE_TARGET_CE_PROPOSAL_STATUS_DRAFT
            && $status !== CE_TARGET_CE_PROPOSAL_STATUS_SUBMITTED) {
            continue;
        }

        $control_id = (int) ($row['control_id'] ?? 0);
        if ($control_id <= 0) {
            continue;
        }

        $field_name = (string) ($row['field_name'] ?? '');
        $new_value = max(0, min(100, (int) ($row['new_value'] ?? 0))) / 100.0;
        if (!isset($overlay[$control_id])) {
            $overlay[$control_id] = [
                'status' => $status,
                'proposal_ids' => [],
            ];
        }
        if ($field_name === 'ce_likelihood' && !isset($overlay[$control_id]['ce_l'])) {
            $overlay[$control_id]['ce_l'] = $new_value;
        } elseif ($field_name === 'ce_impact' && !isset($overlay[$control_id]['ce_i'])) {
            $overlay[$control_id]['ce_i'] = $new_value;
        }
        $overlay[$control_id]['proposal_ids'][] = (int) ($row['id'] ?? 0);
        if ($status === CE_TARGET_CE_PROPOSAL_STATUS_SUBMITTED) {
            $overlay[$control_id]['status'] = CE_TARGET_CE_PROPOSAL_STATUS_SUBMITTED;
        }
    }

    return $overlay;
}

/**
 * Overlay pending proposal CE values onto planned mitigation rows for display.
 *
 * @param array<int, array<string, mixed>> $rows
 */
function ce_target_ce_proposal_apply_display_overlay(array &$rows, int $internal_risk_id): void
{
    if ($internal_risk_id <= 0 || !ce_target_ce_proposal_enabled()) {
        return;
    }

    $overlay = ce_target_ce_proposal_pending_overlay_by_control($internal_risk_id);
    if ($overlay === []) {
        return;
    }

    foreach ($rows as &$row) {
        $control_id = (int) ($row['control_id'] ?? 0);
        if ($control_id <= 0 || !isset($overlay[$control_id])) {
            continue;
        }
        $pending = $overlay[$control_id];
        $row['stored_ce_l'] = (float) ($row['ce_l'] ?? 0);
        $row['stored_ce_i'] = (float) ($row['ce_i'] ?? 0);
        if (isset($pending['ce_l'])) {
            $row['proposal_ce_l'] = (float) $pending['ce_l'];
        }
        if (isset($pending['ce_i'])) {
            $row['proposal_ce_i'] = (float) $pending['ce_i'];
        }
        $row['target_ce_proposal_pending'] = true;
        $row['target_ce_proposal_status'] = (string) ($pending['status'] ?? CE_TARGET_CE_PROPOSAL_STATUS_DRAFT);
        $row['target_ce_proposal_ids'] = array_values(array_filter(
            array_map('intval', (array) ($pending['proposal_ids'] ?? [])),
            static fn (int $id): bool => $id > 0
        ));
    }
    unset($row);
}

function ce_target_ce_proposal_status_badge_class(string $status): string
{
    switch ($status) {
        case CE_TARGET_CE_PROPOSAL_STATUS_SUBMITTED:
            return 'bg-info text-dark';
        case CE_TARGET_CE_PROPOSAL_STATUS_APPROVED:
            return 'bg-success';
        case CE_TARGET_CE_PROPOSAL_STATUS_REJECTED:
            return 'bg-danger';
        default:
            return 'bg-secondary';
    }
}

function ce_target_ce_proposal_status_label(string $status): string
{
    global $lang;

    $map = [
        CE_TARGET_CE_PROPOSAL_STATUS_DRAFT => $lang['Draft'] ?? 'Draft',
        CE_TARGET_CE_PROPOSAL_STATUS_SUBMITTED => $lang['Submitted'] ?? 'Submitted',
        CE_TARGET_CE_PROPOSAL_STATUS_APPROVED => $lang['Approved'] ?? 'Approved',
        CE_TARGET_CE_PROPOSAL_STATUS_REJECTED => $lang['Rejected'] ?? 'Rejected',
    ];

    return $map[$status] ?? ucfirst($status);
}

/**
 * Enrich proposal rows for API/UI (control name, user names).
 *
 * @param array<int, array<string, mixed>> $rows
 * @return array<int, array<string, mixed>>
 */
function ce_target_ce_proposal_enrich_rows(array $rows): array
{
    foreach ($rows as $i => $row) {
        $cid = (int) ($row['control_id'] ?? 0);
        $control_name = '#' . $cid;
        if ($cid > 0 && function_exists('get_framework_controls')) {
            if (!function_exists('get_framework_controls')) {
                require_once __DIR__ . '/functions.php';
            }
            $controls = get_framework_controls((string) $cid);
            if (!empty($controls[0])) {
                $c0 = $controls[0];
                $control_name = trim((string) ($c0['control_number'] ?? '') . ' '
                    . (string) ($c0['short_name'] ?? $c0['name'] ?? ''));
                if ($control_name === '') {
                    $control_name = '#' . $cid;
                }
            }
        }
        $row['control_name'] = $control_name;
        $row['created_by_name'] = function_exists('get_name_by_value')
            ? get_name_by_value('user', (int) ($row['created_by'] ?? 0))
            : '';
        $row['approved_by_name'] = function_exists('get_name_by_value')
            ? get_name_by_value('user', (int) ($row['approved_by'] ?? 0))
            : '';
        $row['status_label'] = ce_target_ce_proposal_status_label((string) ($row['status'] ?? ''));
        $row['status_badge'] = ce_target_ce_proposal_status_badge_class((string) ($row['status'] ?? ''));
        $field = (string) ($row['field_name'] ?? '');
        $row['field_label'] = $field === 'ce_impact'
            ? ($GLOBALS['lang']['ControlEffectivenessImpact'] ?? 'CE Impact')
            : ($GLOBALS['lang']['ControlEffectivenessLikelihood'] ?? 'CE Likelihood');
        $rows[$i] = $row;
    }

    return $rows;
}
