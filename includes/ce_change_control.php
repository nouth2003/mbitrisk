<?php

/**
 * P6.6 CE Change Control — Sprint B (log) + Sprint C (enforcement).
 */

if (!defined('CE_CHANGE_LOG_ENABLED_DEFAULT')) {
    define('CE_CHANGE_LOG_ENABLED_DEFAULT', true);
}
if (!defined('CE_CHANGE_REQUIRE_JUSTIFICATION_DEFAULT')) {
    define('CE_CHANGE_REQUIRE_JUSTIFICATION_DEFAULT', true);
}
if (!defined('CE_CHANGE_ENFORCE_MODE_DEFAULT')) {
    define('CE_CHANGE_ENFORCE_MODE_DEFAULT', 'soft');
}

if (!defined('CE_CHANGE_ENFORCE_MODE_SOFT')) {
    define('CE_CHANGE_ENFORCE_MODE_SOFT', 'soft');
}
if (!defined('CE_CHANGE_ENFORCE_MODE_PARTIAL')) {
    define('CE_CHANGE_ENFORCE_MODE_PARTIAL', 'partial');
}
if (!defined('CE_CHANGE_ENFORCE_MODE_STRICT')) {
    define('CE_CHANGE_ENFORCE_MODE_STRICT', 'strict');
}

if (!defined('CE_CHANGE_SOURCE_UI')) {
    define('CE_CHANGE_SOURCE_UI', 'ui');
}
if (!defined('CE_CHANGE_SOURCE_API')) {
    define('CE_CHANGE_SOURCE_API', 'api');
}
if (!defined('CE_CHANGE_SOURCE_IMPORT')) {
    define('CE_CHANGE_SOURCE_IMPORT', 'import');
}
if (!defined('CE_CHANGE_SOURCE_SYNC')) {
    define('CE_CHANGE_SOURCE_SYNC', 'sync');
}
if (!defined('CE_CHANGE_SOURCE_SYSTEM')) {
    define('CE_CHANGE_SOURCE_SYSTEM', 'system');
}

/**
 * Whether unified CE change logging is active.
 */
function ce_change_log_enabled(): bool
{
    if (!function_exists('get_setting')) {
        return CE_CHANGE_LOG_ENABLED_DEFAULT;
    }
    $value = get_setting('ce_change_log_enabled');
    if ($value === null || $value === false || $value === '') {
        return CE_CHANGE_LOG_ENABLED_DEFAULT;
    }

    return $value === '1' || $value === 1 || $value === true;
}

/**
 * Whether CE changes require justification (Sprint C).
 */
function ce_change_require_justification(): bool
{
    if (!function_exists('get_setting')) {
        return CE_CHANGE_REQUIRE_JUSTIFICATION_DEFAULT;
    }
    $value = get_setting('ce_change_require_justification');
    if ($value === null || $value === false || $value === '') {
        return CE_CHANGE_REQUIRE_JUSTIFICATION_DEFAULT;
    }

    return $value === '1' || $value === 1 || $value === true;
}

/**
 * Enforcement mode: soft | partial | strict.
 */
function ce_change_enforce_mode(): string
{
    if (!function_exists('get_setting')) {
        return CE_CHANGE_ENFORCE_MODE_DEFAULT;
    }
    $value = strtolower(trim((string) (get_setting('ce_change_enforce_mode') ?? '')));
    if ($value === CE_CHANGE_ENFORCE_MODE_PARTIAL || $value === CE_CHANGE_ENFORCE_MODE_STRICT) {
        return $value;
    }

    return CE_CHANGE_ENFORCE_MODE_SOFT;
}

/**
 * @return array{code: string, message: string}|null
 */
function ce_change_control_get_last_error(): ?array
{
    $err = $GLOBALS['ce_change_control_last_error'] ?? null;

    return is_array($err) ? $err : null;
}

/**
 * @param array{code: string, message: string}|null $error
 */
function ce_change_control_set_last_error(?array $error): void
{
    $GLOBALS['ce_change_control_last_error'] = $error;
}

function ce_change_control_clear_last_error(): void
{
    unset($GLOBALS['ce_change_control_last_error']);
}

/**
 * Map change-control error code to API `error` field.
 */
function ce_change_control_api_error_key(string $code): string
{
    $map = [
        'CE_JUSTIFICATION_REQUIRED' => 'justification_required',
        'CE_JUSTIFICATION_TOO_SHORT' => 'ce_justification_too_short',
        'CE_SUDDEN_INCREASE' => 'ce_sudden_increase',
        'CE_REASON_REQUIRED' => 'ce_reason_required',
        'CE_EVIDENCE_REQUIRED' => 'ce_evidence_required',
        'CE_BASIS_REQUIRED' => 'ce_basis_required',
    ];

    return $map[$code] ?? 'change_control_blocked';
}

/**
 * Map change-control error to ce_mitigation_save_control_ce response.
 *
 * @param array{code: string, message: string} $error
 * @return array<string, mixed>
 */
function ce_change_control_format_save_error(array $error): array
{
    return [
        'ok' => false,
        'error' => ce_change_control_api_error_key((string) $error['code']),
        'change_control_code' => (string) $error['code'],
        'message' => (string) $error['message'],
    ];
}

/**
 * Map RCE status to ce_change_log status_context.
 */
function ce_change_control_status_context(string $status): string
{
    return ($status === 'planned') ? 'target' : 'current';
}

/**
 * Normalize stored fraction (0–1) or percent to log percent 0–100.
 */
function ce_change_control_fraction_to_log_percent($value): ?float
{
    if ($value === null || $value === '') {
        return null;
    }
    $f = (float) $value;
    if ($f <= 1.0 + 1e-9) {
        $f *= 100.0;
    }

    return round($f, 2);
}

/**
 * @param array{likelihood?: float|null, impact?: float|null}|null $values
 */
function ce_change_control_axis_percent(?array $values, string $axis): float
{
    if ($values === null) {
        return 0.0;
    }
    $v = (float) ($values[$axis] ?? 0);

    return $v <= 1.0 + 1e-9 ? $v * 100.0 : $v;
}

/**
 * @return array{likelihood: float, impact: float}|null
 */
function ce_change_control_fetch_existing(int $internal_risk_id, int $control_id, string $status): ?array
{
    if ($internal_risk_id <= 0 || $control_id <= 0 || !function_exists('table_exists') || !table_exists('risk_control_effectiveness')) {
        return null;
    }

    $status = ($status === 'planned') ? 'planned' : 'current';
    $db = db_open();
    $select = 'effectiveness_likelihood, effectiveness_impact';
    if (function_exists('ce_li_has_split_columns') && ce_li_has_split_columns()) {
        $select = 'effectiveness_likelihood, effectiveness_impact, ce_likelihood, ce_impact';
    }
    $stmt = $db->prepare(
        "SELECT {$select} FROM risk_control_effectiveness
         WHERE risk_id = :risk_id AND control_id = :control_id AND status = :status LIMIT 1"
    );
    $stmt->execute([
        ':risk_id' => $internal_risk_id,
        ':control_id' => $control_id,
        ':status' => $status,
    ]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    if (!$row) {
        return null;
    }

    $el = isset($row['ce_likelihood']) && $row['ce_likelihood'] !== null
        ? (float) $row['ce_likelihood']
        : (float) ($row['effectiveness_likelihood'] ?? 0);
    $ei = isset($row['ce_impact']) && $row['ce_impact'] !== null
        ? (float) $row['ce_impact']
        : (float) ($row['effectiveness_impact'] ?? 0);

    return ['likelihood' => $el, 'impact' => $ei];
}

/**
 * @param array{likelihood?: float|null, impact?: float|null}|null $old
 * @param array{likelihood?: float|null, impact?: float|null} $new
 */
function ce_detect_change(?array $old, array $new): bool
{
    $newL = (float) ($new['likelihood'] ?? 0);
    $newI = (float) ($new['impact'] ?? 0);

    if ($old === null) {
        return $newL > 1e-6 || $newI > 1e-6;
    }

    $oldL = (float) ($old['likelihood'] ?? 0);
    $oldI = (float) ($old['impact'] ?? 0);

    return abs($oldL - $newL) > 1e-6 || abs($oldI - $newI) > 1e-6;
}

/**
 * @param array<string, mixed> $meta
 */
function ce_change_control_merge_justification(array $meta, ?string $justification_l, ?string $justification_i): ?string
{
    $justification = trim((string) ($meta['justification'] ?? ''));
    if ($justification !== '') {
        return $justification;
    }

    $justification = trim((string) $justification_l);
    $just_i = trim((string) $justification_i);
    if ($just_i !== '' && $justification !== $just_i) {
        $justification = $justification !== '' ? $justification . ' / ' . $just_i : $just_i;
    }

    return $justification !== '' ? $justification : null;
}

/**
 * Sprint C — validate justification and suspicious deltas.
 *
 * @param array{likelihood?: float|null, impact?: float|null}|null $old
 * @param array{likelihood?: float|null, impact?: float|null} $new
 * @param array<string, mixed> $meta
 * @return array{code: string, message: string}|null
 */
function ce_change_control_enforce_justification(?array $old, array $new, array $meta): ?array
{
    if (!ce_change_require_justification()) {
        return null;
    }

    if (!empty($meta['bypass_enforcement'])) {
        return null;
    }

    $source = (string) ($meta['source'] ?? CE_CHANGE_SOURCE_SYSTEM);
    if ($source === CE_CHANGE_SOURCE_SYSTEM) {
        return null;
    }
    if (defined('CE_CHANGE_SOURCE_IMPORT') && $source === CE_CHANGE_SOURCE_IMPORT) {
        return null;
    }

    if (!ce_detect_change($old, $new)) {
        return null;
    }

    $justification = trim((string) ($meta['justification'] ?? ''));

    if ($justification === '') {
        return [
            'code' => 'CE_JUSTIFICATION_REQUIRED',
            'message' => 'Justification is required when changing control effectiveness.',
        ];
    }

    if (strlen($justification) < 10) {
        return [
            'code' => 'CE_JUSTIFICATION_TOO_SHORT',
            'message' => 'Justification must be at least 10 characters.',
        ];
    }

    if ($old !== null) {
        $oldL = ce_change_control_axis_percent($old, 'likelihood');
        $oldI = ce_change_control_axis_percent($old, 'impact');
        $newL = ce_change_control_axis_percent($new, 'likelihood');
        $newI = ce_change_control_axis_percent($new, 'impact');

        if ($newL > $oldL + 30.0 || $newI > $oldI + 30.0) {
            return [
                'code' => 'CE_SUDDEN_INCREASE',
                'message' => 'Sudden increase in CE requires review.',
            ];
        }
    }

    if (!function_exists('ce_change_control_enforce_reason_evidence')) {
        require_once __DIR__ . '/ce_governance.php';
    }

    return ce_change_control_enforce_reason_evidence($meta);
}

/**
 * @param array{code: string, message: string} $error
 * @param array<string, mixed> $meta
 */
function ce_change_control_log_warning(array $error, array $meta): void
{
    $line = '[CE change control] ' . $error['code'] . ': ' . $error['message']
        . ' risk=' . (int) ($meta['risk_id'] ?? 0)
        . ' control=' . (int) ($meta['control_id'] ?? 0)
        . ' source=' . (string) ($meta['source'] ?? '');

    if (function_exists('write_log')) {
        write_log((int) ($meta['risk_id'] ?? 0), 0, $line, 'ce_change_control');
    } else {
        error_log($line);
    }
}

/**
 * Apply enforcement mode. Returns true when the upsert must be blocked.
 *
 * @param array{code: string, message: string}|null $error
 * @param array<string, mixed> $meta
 */
function ce_change_control_apply_enforcement(?array $error, array $meta): bool
{
    if ($error === null) {
        return false;
    }

    $source = (string) ($meta['source'] ?? CE_CHANGE_SOURCE_SYSTEM);
    if (!empty($meta['bypass_enforcement']) || $source === CE_CHANGE_SOURCE_SYSTEM) {
        return false;
    }

    $mode = ce_change_enforce_mode();

    if ($mode === CE_CHANGE_ENFORCE_MODE_SOFT) {
        ce_change_control_log_warning($error, $meta);

        return false;
    }

    if ($mode === CE_CHANGE_ENFORCE_MODE_PARTIAL) {
        if ($source === CE_CHANGE_SOURCE_UI) {
            return true;
        }
        ce_change_control_log_warning($error, $meta);

        return false;
    }

    return true;
}

/**
 * Central gate: enforce, then audit-log before DB upsert.
 *
 * @return bool false when upsert must abort
 */
function ce_change_control_gate_upsert(
    int $internal_risk_id,
    int $control_id,
    float $effectiveness_likelihood,
    float $effectiveness_impact,
    string $status,
    ?string $justification_l = null,
    ?string $justification_i = null
): bool {
    ce_change_control_clear_last_error();

    $old = ce_change_control_fetch_existing($internal_risk_id, $control_id, $status);
    $new = [
        'likelihood' => $effectiveness_likelihood,
        'impact' => $effectiveness_impact,
    ];

    $ctx = ce_change_control_active_context();
    $justification = ce_change_control_merge_justification($ctx, $justification_l, $justification_i);
    $meta = array_merge($ctx, [
        'risk_id' => $internal_risk_id,
        'control_id' => $control_id,
        'context' => ce_change_control_status_context($status),
        'justification' => $justification,
        'user_id' => (int) ($ctx['user_id'] ?? ($_SESSION['uid'] ?? 0)),
        'source' => (string) ($ctx['source'] ?? CE_CHANGE_SOURCE_SYSTEM),
    ]);

    if (!function_exists('ce_lifecycle_control_gate')) {
        require_once __DIR__ . '/ce_lifecycle_control.php';
    }
    $lifecycle_err = ce_lifecycle_control_gate(
        $internal_risk_id,
        $control_id,
        $old,
        $new,
        $meta,
        $status
    );
    if ($lifecycle_err !== null) {
        $block = true;
        if (($lifecycle_err['code'] ?? '') === 'CE_PENDING_APPROVAL') {
            $block = true;
        } elseif (function_exists('ce_change_enforce_mode') && ce_change_enforce_mode() === CE_CHANGE_ENFORCE_MODE_SOFT) {
            $block = false;
            if (function_exists('ce_change_control_log_warning')) {
                ce_change_control_log_warning($lifecycle_err, $meta);
            }
        }
        if ($block) {
            ce_change_control_set_last_error($lifecycle_err);

            return false;
        }
    }

    $error = ce_change_control_enforce_justification($old, $new, $meta);
    if ($error !== null && ce_change_control_apply_enforcement($error, $meta)) {
        ce_change_control_set_last_error($error);

        return false;
    }

    if (ce_change_log_enabled() && ce_detect_change($old, $new)) {
        ce_process_change($old, $new, $meta);
    }

    return true;
}

/**
 * Push request-scoped metadata for nested CE writes (source, justification, etc.).
 *
 * @param array<string, mixed> $meta
 */
function ce_change_control_with_context(array $meta, callable $callback)
{
    if (!isset($GLOBALS['ce_change_control_context_stack'])) {
        $GLOBALS['ce_change_control_context_stack'] = [];
    }
    $GLOBALS['ce_change_control_context_stack'][] = $meta;
    try {
        return $callback();
    } finally {
        array_pop($GLOBALS['ce_change_control_context_stack']);
    }
}

/**
 * @return array<string, mixed>
 */
function ce_change_control_active_context(): array
{
    $stack = $GLOBALS['ce_change_control_context_stack'] ?? [];

    return is_array($stack) && $stack !== [] ? (array) end($stack) : [];
}

/**
 * @return array<string, mixed>
 */
function ce_change_control_sync_meta(int $internal_risk_id, string $status): array
{
    return [
        'risk_id' => $internal_risk_id,
        'source' => CE_CHANGE_SOURCE_SYNC,
        'context' => ce_change_control_status_context($status),
        'user_id' => (int) ($_SESSION['uid'] ?? 0),
    ];
}

/**
 * @param array<string, mixed> $meta
 */
function ce_change_control_push_context(array $meta): void
{
    if (!isset($GLOBALS['ce_change_control_context_stack'])) {
        $GLOBALS['ce_change_control_context_stack'] = [];
    }
    $GLOBALS['ce_change_control_context_stack'][] = $meta;
}

function ce_change_control_pop_context(): void
{
    if (!empty($GLOBALS['ce_change_control_context_stack'])) {
        array_pop($GLOBALS['ce_change_control_context_stack']);
    }
}

/**
 * @param array<string, mixed> $params
 */
function ce_log_change(array $params): bool
{
    if (!ce_change_log_enabled() || !function_exists('table_exists') || !table_exists('ce_change_log')) {
        return false;
    }

    $allowed_sources = [
        CE_CHANGE_SOURCE_UI,
        CE_CHANGE_SOURCE_API,
        CE_CHANGE_SOURCE_IMPORT,
        CE_CHANGE_SOURCE_SYNC,
        CE_CHANGE_SOURCE_SYSTEM,
    ];
    $source = (string) ($params['source'] ?? CE_CHANGE_SOURCE_SYSTEM);
    if (!in_array($source, $allowed_sources, true)) {
        $source = CE_CHANGE_SOURCE_SYSTEM;
    }

    $context = (string) ($params['context'] ?? 'current');
    if ($context !== 'target') {
        $context = 'current';
    }

    $user_id = (int) ($params['user_id'] ?? ($_SESSION['uid'] ?? 0));
    if ($user_id <= 0) {
        $user_id = 0;
    }

    $evidence = $params['evidence_url'] ?? $params['evidence'] ?? null;
    $reason_id = isset($params['reason_id']) ? (int) $params['reason_id'] : null;
    if ($reason_id !== null && $reason_id <= 0) {
        $reason_id = null;
    }

    $has_reason_col = function_exists('field_exists_in_table') && field_exists_in_table('reason_id', 'ce_change_log');
    $has_ev_url_col = function_exists('field_exists_in_table') && field_exists_in_table('evidence_url', 'ce_change_log');
    $has_basis_l_col = function_exists('field_exists_in_table') && field_exists_in_table('basis_likelihood', 'ce_change_log');
    $has_basis_i_col = function_exists('field_exists_in_table') && field_exists_in_table('basis_impact', 'ce_change_log');

    $basis_l = trim((string) ($params['basis_likelihood'] ?? ''));
    $basis_i = trim((string) ($params['basis_impact'] ?? ''));
    if ($basis_l === '') {
        $basis_l = null;
    }
    if ($basis_i === '') {
        $basis_i = null;
    }

    $cols = [
        'risk_id', 'control_id',
        'old_ce_likelihood', 'new_ce_likelihood',
        'old_ce_impact', 'new_ce_impact',
        'status_context', 'changed_by', 'justification', 'evidence', 'change_source',
    ];
    $placeholders = [
        ':risk_id', ':control_id',
        ':old_l', ':new_l',
        ':old_i', ':new_i',
        ':status_context', ':changed_by', ':justification', ':evidence', ':change_source',
    ];
    if ($has_reason_col) {
        $cols[] = 'reason_id';
        $placeholders[] = ':reason_id';
    }
    if ($has_ev_url_col) {
        $cols[] = 'evidence_url';
        $placeholders[] = ':evidence_url';
    }
    if ($has_basis_l_col) {
        $cols[] = 'basis_likelihood';
        $placeholders[] = ':basis_likelihood';
    }
    if ($has_basis_i_col) {
        $cols[] = 'basis_impact';
        $placeholders[] = ':basis_impact';
    }

    $db = db_open();
    $stmt = $db->prepare(
        'INSERT INTO ce_change_log (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $placeholders) . ')'
    );
    $stmt->bindValue(':risk_id', (int) $params['risk_id'], PDO::PARAM_INT);
    $stmt->bindValue(':control_id', (int) $params['control_id'], PDO::PARAM_INT);
    $stmt->bindValue(':old_l', $params['old_l'] ?? null);
    $stmt->bindValue(':new_l', $params['new_l'] ?? null);
    $stmt->bindValue(':old_i', $params['old_i'] ?? null);
    $stmt->bindValue(':new_i', $params['new_i'] ?? null);
    $stmt->bindValue(':status_context', $context, PDO::PARAM_STR);
    $stmt->bindValue(':changed_by', $user_id, PDO::PARAM_INT);
    $stmt->bindValue(':justification', $params['justification'] ?? null);
    $stmt->bindValue(':evidence', $evidence);
    $stmt->bindValue(':change_source', $source, PDO::PARAM_STR);
    if ($has_reason_col) {
        $stmt->bindValue(':reason_id', $reason_id, $reason_id !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
    }
    if ($has_ev_url_col) {
        $stmt->bindValue(':evidence_url', $evidence);
    }
    if ($has_basis_l_col) {
        $stmt->bindValue(':basis_likelihood', $basis_l);
    }
    if ($has_basis_i_col) {
        $stmt->bindValue(':basis_impact', $basis_i);
    }
    $ok = $stmt->execute();
    db_close($db);

    return (bool) $ok;
}

/**
 * @param array{likelihood?: float|null, impact?: float|null}|null $old
 * @param array{likelihood?: float|null, impact?: float|null} $new
 * @param array<string, mixed> $meta
 */
function ce_process_change(?array $old, array $new, array $meta): void
{
    if (!ce_change_log_enabled()) {
        return;
    }

    if (!ce_detect_change($old, $new)) {
        return;
    }

    if (!function_exists('ce_governance_meta_evidence')) {
        require_once __DIR__ . '/ce_governance.php';
    }

    $ctx = ce_change_control_active_context();
    $merged = array_merge($ctx, $meta);

    $evidence = ce_governance_meta_evidence($merged);
    if ($evidence === '' && isset($merged['evidence'])) {
        $evidence = trim((string) $merged['evidence']);
    }

    ce_log_change([
        'risk_id' => (int) ($merged['risk_id'] ?? 0),
        'control_id' => (int) ($merged['control_id'] ?? 0),
        'old_l' => ce_change_control_fraction_to_log_percent($old['likelihood'] ?? null),
        'new_l' => ce_change_control_fraction_to_log_percent($new['likelihood'] ?? null),
        'old_i' => ce_change_control_fraction_to_log_percent($old['impact'] ?? null),
        'new_i' => ce_change_control_fraction_to_log_percent($new['impact'] ?? null),
        'context' => (string) ($merged['context'] ?? 'current'),
        'user_id' => (int) ($merged['user_id'] ?? ($_SESSION['uid'] ?? 0)),
        'justification' => $merged['justification'] ?? null,
        'reason_id' => (int) ($merged['reason_id'] ?? 0) ?: null,
        'evidence' => $evidence !== '' ? $evidence : null,
        'evidence_url' => $evidence !== '' ? $evidence : null,
        'basis_likelihood' => trim((string) ($merged['basis_likelihood'] ?? '')) ?: null,
        'basis_impact' => trim((string) ($merged['basis_impact'] ?? '')) ?: null,
        'source' => (string) ($merged['source'] ?? CE_CHANGE_SOURCE_SYSTEM),
    ]);
}

/**
 * Log control removals during sync/prune (new values null).
 *
 * @param array<int, array<string, mixed>> $rows
 * @param array<string, mixed> $meta
 */
function ce_change_control_log_removals(array $rows, array $meta): void
{
    if (!ce_change_log_enabled() || $rows === []) {
        return;
    }

    foreach ($rows as $row) {
        $control_id = (int) ($row['control_id'] ?? 0);
        if ($control_id <= 0) {
            continue;
        }
        $old = [
            'likelihood' => (float) ($row['effectiveness_likelihood'] ?? $row['ce_likelihood'] ?? 0),
            'impact' => (float) ($row['effectiveness_impact'] ?? $row['ce_impact'] ?? 0),
        ];
        ce_process_change($old, ['likelihood' => null, 'impact' => null], array_merge($meta, [
            'control_id' => $control_id,
        ]));
    }
}

/**
 * Rows that will be deleted by ce_ui_prune_controls.
 *
 * @param int[] $keep_control_ids
 * @return array<int, array<string, mixed>>
 */
function ce_change_control_fetch_prune_victims(int $internal_risk_id, array $keep_control_ids, string $status): array
{
    if ($internal_risk_id <= 0 || !table_exists('risk_control_effectiveness')) {
        return [];
    }

    $status = ($status === 'planned') ? 'planned' : 'current';
    $db = db_open();

    if ($keep_control_ids === []) {
        $stmt = $db->prepare(
            'SELECT control_id, effectiveness_likelihood, effectiveness_impact
             FROM risk_control_effectiveness
             WHERE risk_id = :risk_id AND status = :status AND control_id IS NOT NULL'
        );
        $stmt->execute([':risk_id' => $internal_risk_id, ':status' => $status]);
    } else {
        $placeholders = implode(',', array_fill(0, count($keep_control_ids), '?'));
        $sql = "SELECT control_id, effectiveness_likelihood, effectiveness_impact
                FROM risk_control_effectiveness
                WHERE risk_id = ? AND status = ? AND control_id IS NOT NULL
                AND control_id NOT IN ({$placeholders})";
        $stmt = $db->prepare($sql);
        $stmt->execute(array_merge([$internal_risk_id, $status], array_map('intval', $keep_control_ids)));
    }

    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    return is_array($rows) ? $rows : [];
}
