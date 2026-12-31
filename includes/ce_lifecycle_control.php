<?php

/**
 * P6.6 Sprint D — CE lifecycle states, approval requests, audit snapshots.
 */

declare(strict_types=1);

if (!defined('CE_LIFECYCLE_DRAFT')) {
    define('CE_LIFECYCLE_DRAFT', 'draft');
}
if (!defined('CE_LIFECYCLE_UNDER_REVIEW')) {
    define('CE_LIFECYCLE_UNDER_REVIEW', 'under_review');
}
if (!defined('CE_LIFECYCLE_APPROVED')) {
    define('CE_LIFECYCLE_APPROVED', 'approved');
}
if (!defined('CE_LIFECYCLE_FINALIZED')) {
    define('CE_LIFECYCLE_FINALIZED', 'finalized');
}

/**
 * Whether per-control lifecycle enforcement is active.
 */
function ce_lifecycle_control_enabled(): bool
{
    if (!function_exists('get_setting')) {
        return true;
    }
    $value = get_setting('ce_lifecycle_control_enabled');
    if ($value === null || $value === false || $value === '') {
        return true;
    }

    return $value === '1' || $value === 1 || $value === true;
}

/**
 * Risk is in an active (non-approved) review cycle.
 */
function ce_lifecycle_risk_in_review_cycle(int $internal_risk_id): bool
{
    if ($internal_risk_id <= 0 || !function_exists('db_open')) {
        return false;
    }

    $db = db_open();
    $stmt = $db->prepare("
        SELECT rc.id
        FROM review_cycle_risks rcr
        INNER JOIN risk_review_cycles rc ON rcr.review_cycle_id = rc.id
        WHERE rcr.risk_id = :risk_id
          AND rc.status IN ('Submitted', 'In Review', 'Waiting Level2', 'Waiting Level1')
        LIMIT 1
    ");
    $stmt->bindValue(':risk_id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $found = (bool) $stmt->fetchColumn();
    db_close($db);

    return $found;
}

/**
 * Aggregate risk-level lifecycle (review cycles).
 */
function ce_lifecycle_risk_aggregate_state(int $internal_risk_id): string
{
    if ($internal_risk_id <= 0) {
        return CE_LIFECYCLE_DRAFT;
    }

    if (!function_exists('is_risk_locked_by_cycle')) {
        if (file_exists(realpath(__DIR__ . '/review_cycles.php'))) {
            require_once realpath(__DIR__ . '/review_cycles.php');
        }
    }
    if (function_exists('is_risk_locked_by_cycle') && is_risk_locked_by_cycle($internal_risk_id)) {
        return CE_LIFECYCLE_APPROVED;
    }

    if (ce_lifecycle_risk_in_review_cycle($internal_risk_id)) {
        return CE_LIFECYCLE_UNDER_REVIEW;
    }

    return CE_LIFECYCLE_DRAFT;
}

/**
 * Effective lifecycle state for a control row.
 */
function ce_get_lifecycle_status(int $internal_risk_id, int $control_id, string $rce_status = 'current'): string
{
    $row_status = CE_LIFECYCLE_DRAFT;
    if ($internal_risk_id > 0 && $control_id > 0
        && function_exists('field_exists_in_table')
        && field_exists_in_table('lifecycle_status', 'risk_control_effectiveness')
        && function_exists('table_exists')
        && table_exists('risk_control_effectiveness')
    ) {
        $status = ($rce_status === 'planned') ? 'planned' : 'current';
        $db = db_open();
        $stmt = $db->prepare(
            'SELECT lifecycle_status FROM risk_control_effectiveness
             WHERE risk_id = :risk_id AND control_id = :control_id AND status = :status LIMIT 1'
        );
        $stmt->execute([
            ':risk_id' => $internal_risk_id,
            ':control_id' => $control_id,
            ':status' => $status,
        ]);
        $val = $stmt->fetchColumn();
        db_close($db);
        if (is_string($val) && $val !== '') {
            $row_status = $val;
        }
    }

    if ($row_status === CE_LIFECYCLE_FINALIZED) {
        return CE_LIFECYCLE_FINALIZED;
    }

    $risk_state = ce_lifecycle_risk_aggregate_state($internal_risk_id);
    if ($risk_state === CE_LIFECYCLE_APPROVED || $risk_state === CE_LIFECYCLE_UNDER_REVIEW) {
        return $risk_state;
    }

    return $row_status;
}

/**
 * @return array{allow: bool, code?: string, message?: string}
 */
function ce_lifecycle_can_edit_ce(string $lifecycle_status, string $context): array
{
    $context = ($context === 'target') ? 'target' : 'current';

    if ($lifecycle_status === CE_LIFECYCLE_FINALIZED) {
        return [
            'allow' => false,
            'code' => 'CE_FINALIZED_LOCK',
            'message' => 'CE is finalized and cannot be modified.',
        ];
    }

    if ($lifecycle_status === CE_LIFECYCLE_UNDER_REVIEW && $context === 'current') {
        return [
            'allow' => false,
            'code' => 'CE_LOCKED_UNDER_REVIEW',
            'message' => 'Current CE cannot be edited during review. Submit a change request for approval.',
        ];
    }

    if ($lifecycle_status === CE_LIFECYCLE_APPROVED && $context === 'current') {
        return [
            'allow' => false,
            'code' => 'CE_LOCKED_APPROVED',
            'message' => 'Current CE is locked after approval.',
        ];
    }

    return ['allow' => true];
}

/**
 * @param array{likelihood?: float|null, impact?: float|null}|null $old
 * @param array{likelihood?: float|null, impact?: float|null} $new
 * @param array<string, mixed> $meta
 * @return array{code: string, message: string, request_id?: int}|null
 */
function ce_lifecycle_control_gate(
    int $internal_risk_id,
    int $control_id,
    ?array $old,
    array $new,
    array $meta,
    string $rce_status
): ?array {
    if (!ce_lifecycle_control_enabled()) {
        return null;
    }

    if (!empty($meta['apply_approved_request']) || !empty($meta['bypass_lifecycle'])) {
        return null;
    }

    $source = (string) ($meta['source'] ?? CE_CHANGE_SOURCE_SYSTEM);
    if ($source === CE_CHANGE_SOURCE_SYSTEM) {
        return null;
    }

    if (!function_exists('ce_detect_change')) {
        require_once __DIR__ . '/ce_change_control.php';
    }
    if (!ce_detect_change($old, $new)) {
        return null;
    }

    $context = (string) ($meta['context'] ?? 'current');
    $lifecycle = ce_get_lifecycle_status($internal_risk_id, $control_id, $rce_status);
    $check = ce_lifecycle_can_edit_ce($lifecycle, $context);

    if ($check['allow']) {
        return null;
    }

    if ($lifecycle === CE_LIFECYCLE_UNDER_REVIEW
        && $context === 'current'
        && ($check['code'] ?? '') === 'CE_LOCKED_UNDER_REVIEW'
    ) {
        if (!function_exists('ce_change_control_enforce_justification')) {
            require_once __DIR__ . '/ce_change_control.php';
        }
        $gov_err = ce_change_control_enforce_justification($old, $new, $meta);
        if ($gov_err !== null && ce_change_control_apply_enforcement($gov_err, $meta)) {
            return [
                'code' => (string) ($gov_err['code'] ?? 'CE_LIFECYCLE_LOCKED'),
                'message' => (string) ($gov_err['message'] ?? 'CE change validation failed.'),
            ];
        }

        $request_id = ce_change_request_create($internal_risk_id, $control_id, $old, $new, $meta, $rce_status);
        if ($request_id > 0) {
            return [
                'code' => 'CE_PENDING_APPROVAL',
                'message' => 'CE change submitted for approval.',
                'request_id' => $request_id,
            ];
        }
    }

    return [
        'code' => (string) ($check['code'] ?? 'CE_LIFECYCLE_LOCKED'),
        'message' => (string) ($check['message'] ?? 'CE cannot be modified in this lifecycle state.'),
    ];
}

/**
 * @param array{likelihood?: float|null, impact?: float|null}|null $old
 * @param array{likelihood?: float|null, impact?: float|null} $new
 * @param array<string, mixed> $meta
 */
function ce_change_request_create(
    int $internal_risk_id,
    int $control_id,
    ?array $old,
    array $new,
    array $meta,
    string $rce_status = 'current'
): int {
    if ($internal_risk_id <= 0 || $control_id <= 0 || !function_exists('table_exists') || !table_exists('ce_change_requests')) {
        return 0;
    }

    if (!function_exists('ce_change_control_fraction_to_log_percent')) {
        require_once __DIR__ . '/ce_change_control.php';
    }

    $user_id = (int) ($meta['user_id'] ?? ($_SESSION['uid'] ?? 0));
    $justification = trim((string) ($meta['justification'] ?? ''));
    $reason_id = (int) ($meta['reason_id'] ?? 0);
    if (!function_exists('ce_governance_meta_evidence')) {
        require_once __DIR__ . '/ce_governance.php';
    }
    $evidence_url = ce_governance_meta_evidence($meta);

    $has_reason = function_exists('field_exists_in_table') && field_exists_in_table('reason_id', 'ce_change_requests');
    $has_evidence = function_exists('field_exists_in_table') && field_exists_in_table('evidence_url', 'ce_change_requests');

    $cols = [
        'risk_id', 'control_id', 'rce_status',
        'old_l', 'new_l', 'old_i', 'new_i',
        'justification', 'status', 'requested_by', 'requested_at',
    ];
    $vals = [
        ':risk_id', ':control_id', ':rce_status',
        ':old_l', ':new_l', ':old_i', ':new_i',
        ':justification', '\'pending\'', ':requested_by', 'NOW()',
    ];
    if ($has_reason) {
        $cols[] = 'reason_id';
        $vals[] = ':reason_id';
    }
    if ($has_evidence) {
        $cols[] = 'evidence_url';
        $vals[] = ':evidence_url';
    }

    $db = db_open();
    $stmt = $db->prepare(
        'INSERT INTO ce_change_requests (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $vals) . ')'
    );
    $params = [
        ':risk_id' => $internal_risk_id,
        ':control_id' => $control_id,
        ':rce_status' => ($rce_status === 'planned') ? 'planned' : 'current',
        ':old_l' => ce_change_control_fraction_to_log_percent($old['likelihood'] ?? null),
        ':new_l' => ce_change_control_fraction_to_log_percent($new['likelihood'] ?? null),
        ':old_i' => ce_change_control_fraction_to_log_percent($old['impact'] ?? null),
        ':new_i' => ce_change_control_fraction_to_log_percent($new['impact'] ?? null),
        ':justification' => $justification !== '' ? $justification : null,
        ':requested_by' => $user_id,
    ];
    if ($has_reason) {
        $params[':reason_id'] = $reason_id > 0 ? $reason_id : null;
    }
    if ($has_evidence) {
        $params[':evidence_url'] = $evidence_url !== '' ? $evidence_url : null;
    }
    $stmt->execute($params);
    $id = (int) $db->lastInsertId();
    db_close($db);

    return $id;
}

/**
 * @return array<int, array<string, mixed>>
 */
function ce_change_request_pending_for_risk(int $internal_risk_id): array
{
    if ($internal_risk_id <= 0 || !table_exists('ce_change_requests')) {
        return [];
    }

    $db = db_open();
    $stmt = $db->prepare(
        "SELECT * FROM ce_change_requests WHERE risk_id = :risk_id AND status = 'pending' ORDER BY requested_at DESC"
    );
    $stmt->execute([':risk_id' => $internal_risk_id]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    return is_array($rows) ? $rows : [];
}

function ce_change_request_pending_for_control(int $internal_risk_id, int $control_id): bool
{
    foreach (ce_change_request_pending_for_risk($internal_risk_id) as $row) {
        if ((int) ($row['control_id'] ?? 0) === $control_id) {
            return true;
        }
    }

    return false;
}

/**
 * @return array<string, mixed>
 */
function ce_change_request_apply(int $request_id, int $approver_user_id): array
{
    global $lang;

    if ($request_id <= 0 || !table_exists('ce_change_requests')) {
        return ['ok' => false, 'error' => 'invalid_request'];
    }

    $db = db_open();
    $stmt = $db->prepare('SELECT * FROM ce_change_requests WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $request_id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row || ($row['status'] ?? '') !== 'pending') {
        db_close($db);

        return ['ok' => false, 'error' => 'not_pending'];
    }

    $internal_id = (int) $row['risk_id'];
    $control_id = (int) $row['control_id'];
    $rce_status = (string) ($row['rce_status'] ?? 'current');
    $new_l = (float) ($row['new_l'] ?? 0) / 100.0;
    $new_i = (float) ($row['new_i'] ?? 0) / 100.0;
    db_close($db);

    if (!function_exists('ce_upsert_control_effectiveness')) {
        require_once __DIR__ . '/ce_risk_scoring.php';
    }
    if (!function_exists('ce_change_control_with_context')) {
        require_once __DIR__ . '/ce_change_control.php';
    }

    $justification = (string) ($row['justification'] ?? '');
    $reason_id = (int) ($row['reason_id'] ?? 0);
    $evidence_url = trim((string) ($row['evidence_url'] ?? ''));
    $ok = ce_change_control_with_context([
        'risk_id' => $internal_id,
        'control_id' => $control_id,
        'source' => CE_CHANGE_SOURCE_API,
        'context' => ($rce_status === 'planned') ? 'target' : 'current',
        'apply_approved_request' => true,
        'bypass_lifecycle' => true,
        'justification' => $justification,
        'reason_id' => $reason_id > 0 ? $reason_id : null,
        'evidence_url' => $evidence_url !== '' ? $evidence_url : null,
        'user_id' => (int) ($row['requested_by'] ?? 0),
    ], static function () use ($internal_id, $control_id, $new_l, $new_i, $rce_status, $justification): bool {
        $seen = [];

        return ce_upsert_control_effectiveness(
            $internal_id,
            $control_id,
            $new_l,
            $new_i,
            $rce_status,
            $seen,
            null,
            null,
            null,
            null,
            null,
            $justification,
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

    if (!$ok) {
        return ['ok' => false, 'error' => 'upsert_failed', 'message' => $lang['SaveFailed'] ?? 'Save failed.'];
    }

    $db = db_open();
    $upd = $db->prepare(
        "UPDATE ce_change_requests SET status = 'approved', approved_by = :by, approved_at = NOW() WHERE id = :id"
    );
    $upd->execute([':by' => $approver_user_id, ':id' => $request_id]);
    db_close($db);

    if (function_exists('ce_recalculate_risk_from_controls')) {
        require_once __DIR__ . '/ce_risk_calculator.php';
        ce_recalculate_risk_from_controls($internal_id, true);
    }

    return ['ok' => true, 'request_id' => $request_id];
}

/**
 * @return array<string, mixed>
 */
function ce_change_request_reject(int $request_id, int $reviewer_user_id, string $reason = ''): array
{
    if ($request_id <= 0 || !table_exists('ce_change_requests')) {
        return ['ok' => false, 'error' => 'invalid_request'];
    }

    $db = db_open();
    $stmt = $db->prepare(
        "UPDATE ce_change_requests SET status = 'rejected', approved_by = :by, approved_at = NOW(),
         rejection_reason = :reason WHERE id = :id AND status = 'pending'"
    );
    $stmt->execute([
        ':by' => $reviewer_user_id,
        ':reason' => $reason !== '' ? $reason : null,
        ':id' => $request_id,
    ]);
    $ok = $stmt->rowCount() > 0;
    db_close($db);

    return $ok ? ['ok' => true] : ['ok' => false, 'error' => 'not_pending'];
}

/**
 * Point-in-time CE + risk score snapshot (Sprint D ce_snapshot table).
 */
function ce_snapshot_create(int $internal_risk_id): int
{
    if ($internal_risk_id <= 0 || !function_exists('table_exists') || !table_exists('ce_snapshot')) {
        return 0;
    }

    if (!function_exists('ce_snapshot_gather_current_controls')) {
        require_once __DIR__ . '/ce_risk_control_snapshot.php';
    }
    if (!function_exists('get_risk_scores_by_internal_id')) {
        require_once __DIR__ . '/ce_risk_scoring.php';
    }
    if (!function_exists('ce_change_control_fraction_to_log_percent')) {
        require_once __DIR__ . '/ce_change_control.php';
    }

    $controls = ce_snapshot_gather_current_controls($internal_risk_id);
    $scores = get_risk_scores_by_internal_id($internal_risk_id);
    $risk_score = 0;
    if (is_array($scores)) {
        $risk_score = (int) round((float) ($scores['current']['score_display'] ?? $scores['current']['score'] ?? 0));
    }

    $db = db_open();
    $stmt = $db->prepare('
        INSERT INTO ce_snapshot (risk_id, control_id, ce_l, ce_i, risk_score, lifecycle_status, snapshot_at)
        VALUES (:risk_id, :control_id, :ce_l, :ce_i, :risk_score, :lifecycle_status, NOW())
    ');

    $count = 0;
    foreach ($controls as $row) {
        $cid = (int) ($row['control_id'] ?? 0);
        if ($cid <= 0) {
            continue;
        }
        $lifecycle = ce_get_lifecycle_status($internal_risk_id, $cid, 'current');
        $stmt->execute([
            ':risk_id' => $internal_risk_id,
            ':control_id' => $cid,
            ':ce_l' => ce_change_control_fraction_to_log_percent($row['effectiveness_l'] ?? 0),
            ':ce_i' => ce_change_control_fraction_to_log_percent($row['effectiveness_i'] ?? 0),
            ':risk_score' => $risk_score,
            ':lifecycle_status' => $lifecycle,
        ]);
        $count++;
    }
    db_close($db);

    return $count;
}

/**
 * Set lifecycle_status on all RCE rows for a risk; snapshot on approved/finalized.
 */
function ce_lifecycle_set_risk_state(int $internal_risk_id, string $new_state): void
{
    if ($internal_risk_id <= 0 || !field_exists_in_table('lifecycle_status', 'risk_control_effectiveness')) {
        return;
    }

    $allowed = [CE_LIFECYCLE_DRAFT, CE_LIFECYCLE_UNDER_REVIEW, CE_LIFECYCLE_APPROVED, CE_LIFECYCLE_FINALIZED];
    if (!in_array($new_state, $allowed, true)) {
        return;
    }

    $db = db_open();
    $cm_guard = field_exists_in_table('cm_risk_control_assessment_id', 'risk_control_effectiveness')
        ? ' AND cm_risk_control_assessment_id IS NULL'
        : '';
    $stmt = $db->prepare(
        'UPDATE risk_control_effectiveness SET lifecycle_status = :st WHERE risk_id = :risk_id' . $cm_guard
    );
    $stmt->execute([':st' => $new_state, ':risk_id' => $internal_risk_id]);
    db_close($db);

    if ($new_state === CE_LIFECYCLE_APPROVED || $new_state === CE_LIFECYCLE_FINALIZED) {
        ce_snapshot_create($internal_risk_id);
    }
}

/**
 * UI badge HTML for lifecycle state.
 */
function ce_lifecycle_badge_html(string $lifecycle_status, bool $pending_approval = false): string
{
    global $escaper;

    $h = static function (string $value) use ($escaper): string {
        if (isset($escaper) && is_object($escaper) && method_exists($escaper, 'escapeHtml')) {
            return $escaper->escapeHtml($value);
        }

        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    };

    if ($pending_approval) {
        return "<span class='badge bg-warning text-dark ce-lifecycle-badge' title='Pending CE approval'>"
            . $h('Pending approval') . '</span>';
    }

    $map = [
        CE_LIFECYCLE_DRAFT => ['bg-secondary', 'Draft'],
        CE_LIFECYCLE_UNDER_REVIEW => ['bg-info text-dark', 'Under review'],
        CE_LIFECYCLE_APPROVED => ['bg-success', 'Approved'],
        CE_LIFECYCLE_FINALIZED => ['bg-dark', 'Finalized'],
    ];
    $m = $map[$lifecycle_status] ?? $map[CE_LIFECYCLE_DRAFT];

    return "<span class='badge " . $h($m[0]) . " ce-lifecycle-badge' title='"
        . $h($m[1]) . "'>" . $h($m[1]) . '</span>';
}

/**
 * Map lifecycle error to API save error format.
 *
 * @param array{code: string, message: string, request_id?: int} $error
 * @return array<string, mixed>
 */
function ce_lifecycle_format_gate_error(array $error): array
{
    $code = (string) $error['code'];
    $api_map = [
        'CE_PENDING_APPROVAL' => 'ce_pending_approval',
        'CE_LOCKED_UNDER_REVIEW' => 'ce_locked_under_review',
        'CE_FINALIZED_LOCK' => 'ce_finalized_lock',
        'CE_LOCKED_APPROVED' => 'ce_locked_approved',
    ];

    $payload = [
        'ok' => false,
        'error' => $api_map[$code] ?? 'lifecycle_locked',
        'change_control_code' => $code,
        'message' => (string) $error['message'],
    ];
    if (!empty($error['request_id'])) {
        $payload['request_id'] = (int) $error['request_id'];
        $payload['pending_approval'] = true;
    }

    return $payload;
}
