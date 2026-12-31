<?php


/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * CE governance engine (level bands, deviation, role limits, audit)
 * + P6.6 Sprint E (change reason catalog, evidence, audit timeline).
 */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/risk_id_helper.php'));

require_once realpath(__DIR__ . '/ce_scale.php');

/** Governance severity from deviation vs standard scale percent. */
const CE_GOV_SEVERITY_OK = 'ok';
const CE_GOV_SEVERITY_WARNING = 'warning';
const CE_GOV_SEVERITY_APPROVAL = 'approval_required';

/** CE governance roles (capability tiers). */
const CE_GOV_ROLE_USER = 'user';
const CE_GOV_ROLE_RISK_OWNER = 'risk_owner';
const CE_GOV_ROLE_MANAGER = 'manager';
const CE_GOV_ROLE_DIRECTOR = 'director';

if (!defined('CE_CHANGE_REQUIRE_REASON_DEFAULT')) {
    define('CE_CHANGE_REQUIRE_REASON_DEFAULT', true);
}

/**
 * Default allowed percent band per qualitative level (fraction 0–1).
 *
 * @return array<int, array{min: float, max: float}>
 */
function ce_governance_default_level_ranges(): array
{
    return [
        5 => ['min' => 0.85, 'max' => 1.0],
        4 => ['min' => 0.55, 'max' => 0.85],
        3 => ['min' => 0.35, 'max' => 0.65],
        2 => ['min' => 0.15, 'max' => 0.45],
        1 => ['min' => 0.0, 'max' => 0.25],
    ];
}

/**
 * @return array<int, array{min: float, max: float}>
 */
function ce_governance_level_ranges(): array
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }

    $defaults = ce_governance_default_level_ranges();
    if (function_exists('get_setting')) {
        $raw = get_setting('ce_governance_ranges_json');
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $merged = [];
                foreach ($defaults as $level => $def) {
                    $row = $decoded[(string) $level] ?? $decoded[$level] ?? null;
                    if (is_array($row)) {
                        $merged[$level] = [
                            'min' => max(0.0, min(1.0, (float) ($row['min'] ?? $row['level_min_percent'] ?? $def['min']))),
                            'max' => max(0.0, min(1.0, (float) ($row['max'] ?? $row['level_max_percent'] ?? $def['max']))),
                        ];
                        if ($merged[$level]['min'] > $merged[$level]['max']) {
                            $merged[$level] = $def;
                        }
                    } else {
                        $merged[$level] = $def;
                    }
                }
                $cached = $merged;

                return $cached;
            }
        }
    }

    $cached = $defaults;

    return $cached;
}

/**
 * @return array{ok: float, warning: float}
 */
function ce_governance_deviation_thresholds(): array
{
    $ok = 0.05;
    $warning = 0.15;
    if (function_exists('get_setting')) {
        $t_ok = get_setting('ce_deviation_ok');
        $t_warn = get_setting('ce_deviation_warning');
        if ($t_ok !== null && $t_ok !== '' && is_numeric($t_ok)) {
            $ok = (float) $t_ok;
            if ($ok > 1.0) {
                $ok /= 100.0;
            }
        }
        if ($t_warn !== null && $t_warn !== '' && is_numeric($t_warn)) {
            $warning = (float) $t_warn;
            if ($warning > 1.0) {
                $warning /= 100.0;
            }
        }
    }

    return [
        'ok' => max(0.0, $ok),
        'warning' => max(0.0, $warning),
    ];
}

/**
 * @return array<string, float>
 */
function ce_governance_role_deviation_limits(): array
{
    $defaults = [
        CE_GOV_ROLE_USER => 0.05,
        CE_GOV_ROLE_RISK_OWNER => 0.10,
        CE_GOV_ROLE_MANAGER => 0.15,
        CE_GOV_ROLE_DIRECTOR => 1.0,
    ];

    if (function_exists('get_setting')) {
        $raw = get_setting('ce_role_deviation_limits_json');
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                foreach ($defaults as $role => $limit) {
                    if (isset($decoded[$role]) && is_numeric($decoded[$role])) {
                        $v = (float) $decoded[$role];
                        $defaults[$role] = $v > 1.0 ? min(1.0, $v / 100.0) : min(1.0, max(0.0, $v));
                    }
                }
            }
        }
    }

    return $defaults;
}

function ce_governance_is_enabled(): bool
{
    if (!function_exists('get_setting')) {
        return true;
    }
    $v = get_setting('ce_governance_enabled');

    return $v === null || $v === '' || $v === '1' || $v === 'true';
}

function ce_governance_deviation_severity(float $deviation): string
{
    $t = ce_governance_deviation_thresholds();
    if ($deviation <= $t['ok'] + CE_SCALE_DEVIATION_EPSILON) {
        return CE_GOV_SEVERITY_OK;
    }
    if ($deviation <= $t['warning'] + CE_SCALE_DEVIATION_EPSILON) {
        return CE_GOV_SEVERITY_WARNING;
    }

    return CE_GOV_SEVERITY_APPROVAL;
}

/**
 * Resolve highest governance role for the current user on a risk.
 */
function ce_governance_resolve_role(?int $user_id = null, int $internal_risk_id = 0): string
{
    $user_id = $user_id ?? (int) ($_SESSION['uid'] ?? 0);
    $roles = [];

    if (function_exists('has_permission')) {
        if (has_permission('admin')) {
            $roles[CE_GOV_ROLE_DIRECTOR] = 4;
        }
        if (has_permission('plan_mitigations')) {
            $roles[CE_GOV_ROLE_MANAGER] = max($roles[CE_GOV_ROLE_MANAGER] ?? 0, 3);
        }
        if (has_permission('modify_risks')) {
            $roles[CE_GOV_ROLE_MANAGER] = max($roles[CE_GOV_ROLE_MANAGER] ?? 0, 3);
        }
    }

    if ($internal_risk_id > 0 && $user_id > 0 && function_exists('get_risk_by_id')) {
        $risk = get_risk_by_id(risk_get_display_id((int) $internal_risk_id));
        if (is_array($risk) && isset($risk[0]['owner']) && (int) $risk[0]['owner'] === $user_id) {
            $roles[CE_GOV_ROLE_RISK_OWNER] = max($roles[CE_GOV_ROLE_RISK_OWNER] ?? 0, 2);
        }
    }

    if ($roles === []) {
        return CE_GOV_ROLE_USER;
    }

    $best = CE_GOV_ROLE_USER;
    $best_rank = 0;
    foreach ($roles as $role => $rank) {
        if ($rank > $best_rank) {
            $best_rank = $rank;
            $best = $role;
        }
    }

    return $best;
}

function ce_governance_role_max_deviation(string $role): float
{
    $limits = ce_governance_role_deviation_limits();

    return (float) ($limits[$role] ?? $limits[CE_GOV_ROLE_USER]);
}

/**
 * Assess raw dimension input (before canonical reconcile).
 *
 * @param array<string, mixed> $values
 * @return array<string, mixed>
 */
function ce_governance_assess_raw_input(array $values, string $dimension): array
{
    $is_l = ($dimension !== 'impact');
    $level_key = $is_l ? 'ce_level_l' : 'ce_level_i';
    $pct_key = $is_l ? 'effectiveness_likelihood' : 'effectiveness_impact';

    $level = 1;
    if (isset($values[$level_key]) && $values[$level_key] !== '') {
        $level = max(1, min(5, (int) $values[$level_key]));
    }

    $percent_input = 0.0;
    if (isset($values[$pct_key]) && $values[$pct_key] !== '') {
        $parsed = ce_scale_parse_input($values[$pct_key]);
        $percent_input = $parsed['percent'];
        if ($level <= 0 && $parsed['level'] !== null) {
            $level = (int) $parsed['level'];
        }
    } elseif ($level >= 1 && $level <= 5) {
        $percent_input = (float) (ce_scale_percent_from_level($level) ?? 0.0);
    }

    if ($level < 1 || $level > 5) {
        $level = ce_scale_level_from_percent($percent_input);
    }

    $standard = (float) (ce_scale_percent_from_level($level) ?? $percent_input);
    $deviation = abs($percent_input - $standard);
    $ranges = ce_governance_level_ranges();
    $band = $ranges[$level] ?? ['min' => 0.0, 'max' => 1.0];
    $in_range = $percent_input >= $band['min'] - CE_SCALE_DEVIATION_EPSILON
        && $percent_input <= $band['max'] + CE_SCALE_DEVIATION_EPSILON;

    return [
        'percent_input' => $percent_input,
        'level' => $level,
        'standard_percent' => $standard,
        'deviation' => $deviation,
        'severity' => ce_governance_deviation_severity($deviation),
        'in_range' => $in_range,
        'range_min' => (float) $band['min'],
        'range_max' => (float) $band['max'],
    ];
}

/**
 * Validate one dimension; returns errors (blocking) and flags.
 *
 * @param array<string, mixed> $values
 * @return array<string, mixed>
 */
function ce_governance_validate_dimension_input(
    array $values,
    string $dimension,
    int $internal_risk_id = 0,
    ?int $user_id = null
): array {
    if (!ce_governance_is_enabled()) {
        $assess = ce_governance_assess_raw_input($values, $dimension);

        return [
            'valid' => true,
            'errors' => [],
            'needs_justification' => false,
            'needs_approval' => false,
            'assess' => $assess,
        ];
    }

    $is_l = ($dimension !== 'impact');
    $just_key = $is_l ? 'ce_justification_l' : 'ce_justification_i';
    $approval_key = $is_l ? 'ce_approval_note_l' : 'ce_approval_note_i';
    $justification = trim((string) ($values[$just_key] ?? ''));
    $approval_note = trim((string) ($values[$approval_key] ?? $justification));

    $assess = ce_governance_assess_raw_input($values, $dimension);
    $role = ce_governance_resolve_role($user_id, $internal_risk_id);
    $max_dev = ce_governance_role_max_deviation($role);
    $errors = [];
    $needs_justification = false;
    $needs_approval = false;

    if (!$assess['in_range']) {
        if ($role === CE_GOV_ROLE_DIRECTOR) {
            $needs_justification = $justification === '';
        } else {
            $errors[] = 'out_of_range';
        }
    }

    if ($assess['deviation'] > $max_dev + CE_SCALE_DEVIATION_EPSILON) {
        if ($role === CE_GOV_ROLE_DIRECTOR) {
            if ($assess['severity'] === CE_GOV_SEVERITY_APPROVAL && $approval_note === '') {
                $needs_justification = true;
            }
        } elseif ($assess['severity'] === CE_GOV_SEVERITY_APPROVAL) {
            if ($approval_note === '') {
                $errors[] = 'approval_required';
            } else {
                $needs_approval = true;
            }
        } else {
            $errors[] = 'beyond_authority';
        }
    } elseif ($assess['severity'] === CE_GOV_SEVERITY_WARNING) {
        if ($justification === '') {
            $needs_justification = true;
        }
    }

    if (ce_scale_requires_justification($assess['percent_input']) && $justification === '') {
        $needs_justification = true;
    }

    if ($needs_justification && $justification === '' && $errors === []) {
        $errors[] = 'justification_required';
    }

    return [
        'valid' => $errors === [],
        'errors' => $errors,
        'needs_justification' => $needs_justification,
        'needs_approval' => $needs_approval,
        'assess' => $assess,
        'role' => $role,
    ];
}

/**
 * Human-readable validation messages.
 *
 * @param list<string> $error_codes
 * @return list<string>
 */
function ce_governance_format_errors(array $error_codes, string $dimension_label = ''): array
{
    global $lang;

    $dim = $dimension_label !== '' ? $dimension_label . ': ' : '';
    $map = [
        'out_of_range' => $lang['CEGovErrorOutOfRange'] ?? 'CE percent is outside the allowed range for the selected level.',
        'beyond_authority' => $lang['CEGovErrorBeyondAuthority'] ?? 'Deviation exceeds your role authority. Request manager or director approval.',
        'approval_required' => $lang['CEGovErrorApprovalRequired'] ?? 'Large deviation requires an approval note (justification).',
        'justification_required' => $lang['CEGovErrorJustificationRequired'] ?? 'Justification is required for this CE value.',
    ];
    $out = [];
    foreach ($error_codes as $code) {
        $out[] = $dim . ($map[$code] ?? $code);
    }

    return $out;
}

/**
 * Load existing CE row for audit (fractions 0–1).
 *
 * @return array<string, mixed>|null
 */
function ce_governance_fetch_existing_row(int $internal_risk_id, int $control_id, string $status): ?array
{
    if ($internal_risk_id <= 0 || $control_id <= 0 || !function_exists('table_exists') || !table_exists('risk_control_effectiveness')) {
        return null;
    }

    $db = db_open();
    $stmt = $db->prepare(
        'SELECT effectiveness_likelihood, effectiveness_impact, ce_level_l, ce_level_i
         FROM risk_control_effectiveness
         WHERE risk_id = :rid AND control_id = :cid AND status = :st LIMIT 1'
    );
    $stmt->bindValue(':rid', $internal_risk_id, PDO::PARAM_INT);
    $stmt->bindValue(':cid', $control_id, PDO::PARAM_INT);
    $stmt->bindValue(':st', $status === 'planned' ? 'planned' : 'current', PDO::PARAM_STR);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    return $row ?: null;
}

/**
 * Persist audit row + risk log line.
 *
 * @param array<string, mixed> $assess_l
 * @param array<string, mixed> $assess_i
 */
function ce_governance_audit_log(
    int $internal_risk_id,
    int $control_id,
    string $status,
    string $dimension,
    ?array $old_row,
    float $new_percent,
    int $new_level,
    array $assess_l,
    array $assess_i,
    string $justification = '',
    ?int $user_id = null
): void {
    $user_id = $user_id ?? (int) ($_SESSION['uid'] ?? 0);
    $display_risk_id = risk_get_display_id((int) $internal_risk_id);

    $old_percent = 0.0;
    $old_level = null;
    if ($old_row !== null) {
        if ($dimension === 'impact') {
            $old_percent = (float) ($old_row['effectiveness_impact'] ?? 0);
            $old_level = isset($old_row['ce_level_i']) ? (int) $old_row['ce_level_i'] : null;
        } else {
            $old_percent = (float) ($old_row['effectiveness_likelihood'] ?? 0);
            $old_level = isset($old_row['ce_level_l']) ? (int) $old_row['ce_level_l'] : null;
        }
    }

    $assess = $dimension === 'impact' ? $assess_i : $assess_l;
    $deviation = (float) ($assess['deviation'] ?? 0);
    $severity = (string) ($assess['severity'] ?? CE_GOV_SEVERITY_OK);

    if (function_exists('table_exists') && table_exists('ce_effectiveness_audit_log')) {
        $db = db_open();
        $stmt = $db->prepare(
            'INSERT INTO ce_effectiveness_audit_log
                (risk_id, control_id, status, dimension, old_percent, new_percent, old_level, new_level,
                 deviation, severity, user_id, justification, created_at)
             VALUES
                (:risk_id, :control_id, :status, :dimension, :old_p, :new_p, :old_l, :new_l,
                 :dev, :sev, :uid, :just, NOW())'
        );
        $stmt->bindValue(':risk_id', $internal_risk_id, PDO::PARAM_INT);
        $stmt->bindValue(':control_id', $control_id, PDO::PARAM_INT);
        $stmt->bindValue(':status', $status === 'planned' ? 'planned' : 'current', PDO::PARAM_STR);
        $stmt->bindValue(':dimension', $dimension, PDO::PARAM_STR);
        $stmt->bindValue(':old_p', $old_percent);
        $stmt->bindValue(':new_p', $new_percent);
        $stmt->bindValue(':new_l', $new_level, PDO::PARAM_INT);
        $stmt->bindValue(':old_l', $old_level, $old_level === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':dev', $deviation);
        $stmt->bindValue(':sev', $severity, PDO::PARAM_STR);
        $stmt->bindValue(':uid', $user_id, PDO::PARAM_INT);
        $stmt->bindValue(':just', $justification !== '' ? $justification : null, $justification !== '' ? PDO::PARAM_STR : PDO::PARAM_NULL);
        $stmt->execute();
        db_close($db);
    }

    if (function_exists('write_log')) {
        $pct = number_format($new_percent * 100.0, 1);
        $dev_pct = number_format($deviation * 100.0, 1);
        $msg = sprintf(
            'CE governance %s control #%d %s: %s%% (level %d, deviation %s%%, %s)',
            $status,
            $control_id,
            $dimension,
            $pct,
            $new_level,
            $dev_pct,
            $severity
        );
        if ($justification !== '') {
            $msg .= ' — ' . substr($justification, 0, 200);
        }
        write_log($display_risk_id, $user_id, $msg, 'risk');
    }
}

// --- P6.6 Sprint E: change reason catalog + audit timeline ---

/**
 * Whether CE changes must select a catalog reason (Sprint E).
 */
function ce_change_require_reason(): bool
{
    if (!function_exists('get_setting')) {
        return CE_CHANGE_REQUIRE_REASON_DEFAULT;
    }
    $value = get_setting('ce_change_require_reason');
    if ($value === null || $value === false || $value === '') {
        return CE_CHANGE_REQUIRE_REASON_DEFAULT;
    }

    return $value === '1' || $value === 1 || $value === true;
}

function ce_change_reasons_table_exists(): bool
{
    return function_exists('table_exists') && table_exists('ce_change_reasons');
}

function ce_audit_view_exists(): bool
{
    if (!function_exists('db_open')) {
        return false;
    }
    $db = db_open();
    $stmt = $db->query("SHOW FULL TABLES LIKE 'ce_audit_view'");
    $row = $stmt->fetch(PDO::FETCH_NUM);
    $found = is_array($row) && isset($row[1]) && strtoupper((string) $row[1]) === 'VIEW';
    db_close($db);

    return $found;
}

/**
 * @return array<int, array<string, mixed>>
 */
function ce_list_change_reasons(): array
{
    if (!ce_change_reasons_table_exists()) {
        return [];
    }

    $db = db_open();
    $has_basis = function_exists('field_exists_in_table') && field_exists_in_table('requires_basis', 'ce_change_reasons');
    $basis_col = $has_basis ? ', requires_basis' : '';
    $stmt = $db->query('SELECT id, code, label, requires_evidence' . $basis_col . ' FROM ce_change_reasons ORDER BY id ASC');
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    if (!is_array($rows)) {
        return [];
    }

    foreach ($rows as &$row) {
        $row['requires_evidence'] = !empty($row['requires_evidence']);
        $row['requires_basis'] = $has_basis ? !empty($row['requires_basis']) : true;
    }
    unset($row);

    return $rows;
}

/**
 * @return array<string, mixed>|null
 */
function ce_get_reason(int $reason_id): ?array
{
    if ($reason_id <= 0 || !ce_change_reasons_table_exists()) {
        return null;
    }

    $has_basis = function_exists('field_exists_in_table') && field_exists_in_table('requires_basis', 'ce_change_reasons');
    $basis_col = $has_basis ? ', requires_basis' : '';
    $db = db_open();
    $stmt = $db->prepare('SELECT id, code, label, requires_evidence' . $basis_col . ' FROM ce_change_reasons WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $reason_id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    if (!$row) {
        return null;
    }
    $row['requires_evidence'] = !empty($row['requires_evidence']);
    $row['requires_basis'] = $has_basis ? !empty($row['requires_basis']) : true;

    return $row;
}

/** @deprecated Alias for ce_get_reason (Sprint F.1 spec). */
function ce_get_reason_by_id(int $reason_id): ?array
{
    return ce_get_reason($reason_id);
}

/**
 * @return array<string, mixed>|null
 */
function ce_get_reason_by_code(string $code): ?array
{
    $code = trim($code);
    if ($code === '' || !ce_change_reasons_table_exists()) {
        return null;
    }

    $has_basis = function_exists('field_exists_in_table') && field_exists_in_table('requires_basis', 'ce_change_reasons');
    $basis_col = $has_basis ? ', requires_basis' : '';
    $db = db_open();
    $stmt = $db->prepare('SELECT id, code, label, requires_evidence' . $basis_col . ' FROM ce_change_reasons WHERE code = :code LIMIT 1');
    $stmt->execute([':code' => $code]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    if (!$row) {
        return null;
    }
    $row['requires_evidence'] = !empty($row['requires_evidence']);
    $row['requires_basis'] = $has_basis ? !empty($row['requires_basis']) : true;

    return $row;
}

/**
 * Normalize evidence from meta (URL or legacy evidence field).
 */
function ce_governance_meta_evidence(array $meta): string
{
    foreach (['evidence_url', 'evidence'] as $key) {
        $val = trim((string) ($meta[$key] ?? ''));
        if ($val !== '') {
            return $val;
        }
    }

    return '';
}

/**
 * Sprint E — reason + evidence enforcement (called from ce_change_control_enforce_justification).
 *
 * @param array<string, mixed> $meta
 * @return array{code: string, message: string}|null
 */
function ce_change_control_enforce_reason_evidence(array $meta): ?array
{
    if (!ce_change_require_reason()) {
        return null;
    }

    if (!empty($meta['bypass_enforcement'])) {
        return null;
    }

    $source = (string) ($meta['source'] ?? 'system');
    if (defined('CE_CHANGE_SOURCE_SYSTEM') && $source === CE_CHANGE_SOURCE_SYSTEM) {
        return null;
    }
    if (defined('CE_CHANGE_SOURCE_IMPORT') && $source === CE_CHANGE_SOURCE_IMPORT) {
        return null;
    }
    if ($source === 'system' || $source === 'import') {
        return null;
    }

    if (!ce_change_reasons_table_exists()) {
        return null;
    }

    $reason_id = (int) ($meta['reason_id'] ?? 0);
    if ($reason_id <= 0) {
        return [
            'code' => 'CE_REASON_REQUIRED',
            'message' => 'You must select a reason for CE change.',
        ];
    }

    $reason = ce_get_reason($reason_id);
    if ($reason === null) {
        return [
            'code' => 'CE_REASON_REQUIRED',
            'message' => 'You must select a valid reason for CE change.',
        ];
    }

    if (!empty($reason['requires_evidence']) && ce_governance_meta_evidence($meta) === '') {
        return [
            'code' => 'CE_EVIDENCE_REQUIRED',
            'message' => 'Evidence is required for this type of change.',
        ];
    }

    $requires_basis = array_key_exists('requires_basis', $reason)
        ? !empty($reason['requires_basis'])
        : true;
    if ($requires_basis) {
        $basis_l = trim((string) ($meta['basis_likelihood'] ?? ''));
        $basis_i = trim((string) ($meta['basis_impact'] ?? ''));
        if ($basis_l === '' || $basis_i === '') {
            return [
                'code' => 'CE_BASIS_REQUIRED',
                'message' => 'Assessment basis for likelihood and impact is required for this change.',
            ];
        }
    }

    return null;
}

/**
 * Display label for a framework control (matches mitigation CE table).
 *
 * @param array<string, mixed> $control
 */
function ce_governance_control_display_label(array $control, int $control_id = 0): string
{
    $cid = $control_id > 0 ? $control_id : (int) ($control['id'] ?? 0);
    $control_name = (string) ($control['short_name'] ?? ($control['control_number'] ?? ('#' . $cid)));
    $label = trim((string) ($control['control_number'] ?? '') . ' ' . $control_name);

    return $label !== '' ? $label : ('#' . $cid);
}

/**
 * @param array<int, int> $control_ids
 * @return array<int, string>
 */
function ce_audit_timeline_control_labels(array $control_ids): array
{
    $control_ids = array_values(array_unique(array_filter(array_map('intval', $control_ids), static fn ($id) => $id > 0)));
    if ($control_ids === []) {
        return [];
    }

    if (!function_exists('get_framework_controls')) {
        require_once realpath(__DIR__ . '/governance.php');
    }

    $labels = [];
    $csv = implode(',', $control_ids);
    foreach (get_framework_controls($csv) as $control) {
        $id = (int) ($control['id'] ?? 0);
        if ($id > 0) {
            $labels[$id] = ce_governance_control_display_label($control, $id);
        }
    }

    return $labels;
}

/**
 * @param array<int, int> $user_ids
 * @return array<int, string>
 */
function ce_audit_timeline_user_labels(array $user_ids): array
{
    $user_ids = array_values(array_unique(array_filter(array_map('intval', $user_ids), static fn ($id) => $id > 0)));
    if ($user_ids === [] || !function_exists('table_exists') || !table_exists('user')) {
        return [];
    }

    $db = db_open();
    $ph = implode(',', array_fill(0, count($user_ids), '?'));
    $stmt = $db->prepare("SELECT `value`, `name` FROM `user` WHERE `value` IN ({$ph})");
    $stmt->execute($user_ids);
    $labels = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $id = (int) ($row['value'] ?? 0);
        $name = trim((string) ($row['name'] ?? ''));
        if ($id > 0 && $name !== '') {
            $labels[$id] = $name;
        }
    }
    db_close($db);

    return $labels;
}

/**
 * @param array<string, mixed> $entry
 */
function ce_audit_timeline_entry_sort_ts(array $entry): int
{
    $raw = (string) ($entry['changed_at'] ?? '');
    if ($raw === '') {
        return 0;
    }

    $ts = strtotime($raw);

    return $ts !== false ? $ts : 0;
}

/**
 * Newest change first (changed_at DESC, then log id DESC).
 *
 * @param array<int, array<string, mixed>> $entries
 * @return array<int, array<string, mixed>>
 */
function ce_audit_timeline_sort_entries(array $entries): array
{
    if ($entries === []) {
        return [];
    }

    usort($entries, static function (array $a, array $b): int {
        $cmp = ce_audit_timeline_entry_sort_ts($b) <=> ce_audit_timeline_entry_sort_ts($a);
        if ($cmp !== 0) {
            return $cmp;
        }

        $id_a = (int) ($a['log_id'] ?? $a['id'] ?? 0);
        $id_b = (int) ($b['log_id'] ?? $b['id'] ?? 0);

        return $id_b <=> $id_a;
    });

    return $entries;
}

/**
 * @param array<int, array<string, mixed>> $entries
 * @return array<int, array<string, mixed>>
 */
function ce_audit_timeline_enrich_entries(array $entries): array
{
    if ($entries === []) {
        return [];
    }

    $control_ids = [];
    $user_ids = [];
    foreach ($entries as $entry) {
        $cid = (int) ($entry['control_id'] ?? 0);
        if ($cid > 0) {
            $control_ids[] = $cid;
        }
        $uid = (int) ($entry['changed_by'] ?? 0);
        if ($uid > 0) {
            $user_ids[] = $uid;
        }
    }

    $control_labels = ce_audit_timeline_control_labels($control_ids);
    $user_labels = ce_audit_timeline_user_labels($user_ids);
    foreach ($entries as &$entry) {
        $cid = (int) ($entry['control_id'] ?? 0);
        $entry['control_label'] = $control_labels[$cid] ?? ('#' . $cid);

        $uid = (int) ($entry['changed_by'] ?? 0);
        $entry['changed_by_name'] = $uid > 0 ? ($user_labels[$uid] ?? ('#' . $uid)) : '—';
    }
    unset($entry);

    return ce_audit_timeline_sort_entries($entries);
}

/**
 * Optional filter for audit timeline rows by ce_change_log.status_context.
 *
 * @return array{0: string, 1: array<string, mixed>}
 */
function ce_audit_timeline_status_context_filter(?string $status_context, string $alias = 'l'): array
{
    if ($status_context === null || $status_context === '') {
        return ['', []];
    }

    $col = $alias !== '' ? ($alias . '.status_context') : 'status_context';

    if ($status_context === 'target') {
        return [
            ' AND ' . $col . ' = :ce_audit_status_context',
            [':ce_audit_status_context' => 'target'],
        ];
    }

    return [
        ' AND (' . $col . ' = :ce_audit_status_context'
        . ' OR ' . $col . ' IS NULL OR ' . $col . " = '')",
        [':ce_audit_status_context' => 'current'],
    ];
}

/**
 * Risk-level CE audit timeline (ce_audit_view or fallback query).
 *
 * @return array<int, array<string, mixed>>
 */
function ce_audit_timeline_for_risk(int $internal_risk_id, int $limit = 100, ?string $status_context = null): array
{
    if ($internal_risk_id <= 0 || !function_exists('table_exists') || !table_exists('ce_change_log')) {
        return [];
    }

    $limit = max(1, min(500, $limit));
    [$context_sql, $context_params] = ce_audit_timeline_status_context_filter($status_context, '');
    $db = db_open();

    try {
        if (ce_audit_view_exists()) {
            $stmt = $db->prepare(
                'SELECT * FROM ce_audit_view WHERE risk_id = :risk_id'
                . $context_sql
                . ' ORDER BY changed_at DESC, log_id DESC LIMIT ' . (int) $limit
            );
            $stmt->execute(array_merge([':risk_id' => $internal_risk_id], $context_params));
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            db_close($db);

            return ce_audit_timeline_enrich_entries(is_array($rows) ? $rows : []);
        }

        [$context_sql, $context_params] = ce_audit_timeline_status_context_filter($status_context, 'l');

        $has_reason = function_exists('field_exists_in_table') && field_exists_in_table('reason_id', 'ce_change_log');
        $has_ev_url = function_exists('field_exists_in_table') && field_exists_in_table('evidence_url', 'ce_change_log');
        $has_basis_l = function_exists('field_exists_in_table') && field_exists_in_table('basis_likelihood', 'ce_change_log');
        $has_basis_i = function_exists('field_exists_in_table') && field_exists_in_table('basis_impact', 'ce_change_log');
        $has_requests = function_exists('table_exists') && table_exists('ce_change_requests');
        $has_snapshot = function_exists('table_exists') && table_exists('ce_snapshot');

        $reason_join = $has_reason && ce_change_reasons_table_exists()
            ? 'LEFT JOIN ce_change_reasons r ON r.id = l.reason_id'
            : '';
        $reason_sel = $has_reason && ce_change_reasons_table_exists() ? ', r.label AS reason' : ', NULL AS reason';
        $ev_sel = $has_ev_url
            ? ', COALESCE(l.evidence_url, l.evidence) AS evidence_url'
            : ', l.evidence AS evidence_url';
        $basis_sel = ($has_basis_l ? ', l.basis_likelihood' : ', NULL AS basis_likelihood')
            . ($has_basis_i ? ', l.basis_impact' : ', NULL AS basis_impact');
        $req_sel = $has_requests
            ? ', req.approved_by, req.approved_at'
            : ', NULL AS approved_by, NULL AS approved_at';
        $req_join = $has_requests
            ? "LEFT JOIN ce_change_requests req
                ON req.risk_id = l.risk_id AND req.control_id = l.control_id AND req.status = 'approved'"
            : '';
        $score_sel = $has_snapshot
            ? ", (
                SELECT snap.risk_score FROM ce_snapshot snap
                WHERE snap.risk_id = l.risk_id
                ORDER BY snap.snapshot_at DESC LIMIT 1
            ) AS risk_score"
            : ', NULL AS risk_score';

        $sql = "
            SELECT
                l.id AS log_id,
                l.risk_id,
                l.control_id,
                l.old_ce_likelihood,
                l.new_ce_likelihood,
                l.old_ce_impact,
                l.new_ce_impact,
                l.justification,
                l.changed_by,
                l.changed_at,
                l.status_context,
                l.change_source
                {$reason_sel}
                {$ev_sel}
                {$basis_sel}
                {$req_sel}
                {$score_sel}
            FROM ce_change_log l
            {$req_join}
            {$reason_join}
            WHERE l.risk_id = :risk_id
            {$context_sql}
            ORDER BY l.changed_at DESC, l.id DESC
            LIMIT " . (int) $limit;

        $stmt = $db->prepare($sql);
        $stmt->execute(array_merge([':risk_id' => $internal_risk_id], $context_params));
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        db_close($db);

        return ce_audit_timeline_enrich_entries(is_array($rows) ? $rows : []);
    } catch (Throwable $e) {
        db_close($db);
        error_log('ce_audit_timeline_for_risk: ' . $e->getMessage());

        return [];
    }
}

/**
 * @param array<string, mixed> $entry
 */
function ce_audit_format_timeline_line(array $entry): string
{
    $at = (string) ($entry['changed_at'] ?? '');
    $cid = (int) ($entry['control_id'] ?? 0);
    $oldL = $entry['old_ce_likelihood'] ?? null;
    $newL = $entry['new_ce_likelihood'] ?? null;
    $oldI = $entry['old_ce_impact'] ?? null;
    $newI = $entry['new_ce_impact'] ?? null;
    $reason = trim((string) ($entry['reason'] ?? ''));
    $just = trim((string) ($entry['justification'] ?? ''));
    $evidence = trim((string) ($entry['evidence_url'] ?? ''));
    $source = (string) ($entry['change_source'] ?? '');

    $parts = [];
    $parts[] = $at !== '' ? $at : '—';
    $control_label = trim((string) ($entry['control_label'] ?? ''));
    $parts[] = $control_label !== '' ? ('Control ' . $control_label) : ('Control #' . $cid);
    if ($oldL !== null || $newL !== null) {
        $parts[] = 'L: ' . ($oldL ?? '—') . '% → ' . ($newL ?? '—') . '%';
    }
    if ($oldI !== null || $newI !== null) {
        $parts[] = 'I: ' . ($oldI ?? '—') . '% → ' . ($newI ?? '—') . '%';
    }
    if ($reason !== '') {
        $parts[] = 'Reason: ' . $reason;
    }
    if ($just !== '') {
        $parts[] = 'Note: ' . $just;
    }
    if ($evidence !== '') {
        $parts[] = 'Evidence: ' . $evidence;
    }
    if ($source !== '') {
        $parts[] = '(' . $source . ')';
    }

    return implode(' · ', $parts);
}

/**
 * Render reason + evidence fields in CE expand panel.
 */
function ce_governance_render_change_fields(int $control_id, bool $can_edit): void
{
    global $lang, $escaper;

    if (!$can_edit || !ce_change_require_reason() || !ce_change_reasons_table_exists()) {
        return;
    }

    $reasons = ce_list_change_reasons();
    if ($reasons === []) {
        return;
    }

    echo "<div class='mt-2 ce-change-governance-fields' data-control-id='" . (int) $control_id . "'>";
    echo "<label class='form-label small mb-0'>" . $escaper->escapeHtml($lang['CEChangeReason'] ?? 'Reason for change') . " <span class='text-danger'>*</span></label>";
    echo "<select class='form-select form-select-sm mitigation-ce-change-reason' data-control-id='" . (int) $control_id . "'>";
    echo "<option value=''>" . $escaper->escapeHtml($lang['CESelectReason'] ?? '— Select reason —') . "</option>";
    foreach ($reasons as $reason) {
        $rid = (int) ($reason['id'] ?? 0);
        $req = !empty($reason['requires_evidence']) ? '1' : '0';
        $req_basis = !empty($reason['requires_basis']) ? '1' : '0';
        echo "<option value='" . $rid . "' data-requires-evidence='" . $req . "' data-requires-basis='" . $req_basis . "'>"
            . $escaper->escapeHtml((string) ($reason['label'] ?? $reason['code'] ?? '')) . '</option>';
    }
    echo '</select>';
    echo "<div class='ce-change-basis-fields mt-2'>";
    echo "<label class='form-label small mb-0'>" . $escaper->escapeHtml($lang['CEBasisLikelihood'] ?? 'Assessment basis — Likelihood (K)') . "</label>";
    echo "<textarea class='form-control form-control-sm mitigation-ce-basis-likelihood' rows='2' data-control-id='" . (int) $control_id
        . "' placeholder='" . $escaper->escapeHtml($lang['CEBasisLikelihoodPlaceholder'] ?? 'Explain how CE (L) was assessed…') . "'></textarea>";
    echo "<label class='form-label small mb-0 mt-2'>" . $escaper->escapeHtml($lang['CEBasisImpact'] ?? 'Assessment basis — Impact (T)') . "</label>";
    echo "<textarea class='form-control form-control-sm mitigation-ce-basis-impact' rows='2' data-control-id='" . (int) $control_id
        . "' placeholder='" . $escaper->escapeHtml($lang['CEBasisImpactPlaceholder'] ?? 'Explain how CE (I) was assessed…') . "'></textarea>";
    echo '</div>';
    echo "<label class='form-label small mb-0 mt-2 mitigation-ce-evidence-label'>"
        . $escaper->escapeHtml($lang['CEChangeEvidenceUrl'] ?? 'Evidence (URL)') . "</label>";
    echo "<input type='url' class='form-control form-control-sm mitigation-ce-change-evidence' data-control-id='" . (int) $control_id
        . "' placeholder='" . $escaper->escapeHtml($lang['CEChangeEvidencePlaceholder'] ?? 'https://… or ticket link') . "' />";
    echo "<p class='small text-muted mb-0 mt-1 mitigation-ce-evidence-hint d-none'>"
        . $escaper->escapeHtml($lang['CEChangeEvidenceRequiredHint'] ?? 'Evidence is required for the selected reason.') . '</p>';
    echo '</div>';
}

/**
 * Risk-level CE audit timeline panel (Sprint E).
 */
function ce_governance_render_risk_audit_panel(int $internal_risk_id, int $risk_display_id = 0, ?string $status_context = 'current'): void
{
    global $lang, $escaper;

    if ($internal_risk_id <= 0 || !table_exists('ce_change_log')) {
        return;
    }

    try {
        $entries = ce_audit_timeline_for_risk($internal_risk_id, 50, $status_context);
    } catch (Throwable $e) {
        error_log('ce_governance_render_risk_audit_panel: ' . $e->getMessage());
        $entries = [];
    }
    $entry_count = count($entries);
    $panel_slug = $status_context === 'target' ? 'audit-timeline-target' : 'audit-timeline';
    $display_id = (int) ($risk_display_id > 0 ? $risk_display_id : $internal_risk_id);
    $toggle_label = $status_context === 'target'
        ? ($lang['CEAuditTimelineTarget'] ?? 'Target CE change audit timeline')
        : ($lang['CEAuditTimeline'] ?? 'CE change audit timeline');
    $header_suffix = "<span class='badge bg-secondary ms-2'>" . (int) $entry_count . '</span>';
    $wrap_attrs = " id='ce-audit-timeline-" . $escaper->escapeHtml($status_context === 'target' ? 'target-' : '')
        . (int) $display_id . "'"
        . " data-risk-id='" . (int) ($risk_display_id > 0 ? $risk_display_id : 0) . "'"
        . " data-internal-id='" . (int) $internal_risk_id . "'";

    if (!function_exists('ce_render_intel_collapsible_panel')) {
        require_once realpath(__DIR__ . '/ce_mitigation_controls_ui.php');
    }

    ce_render_intel_collapsible_panel(
        $panel_slug,
        $display_id,
        $toggle_label,
        static function () use ($escaper, $lang, $entries): void {
            if ($entries === []) {
                echo "<p class='text-muted small mb-0'>" . $escaper->escapeHtml($lang['CEAuditTimelineEmpty'] ?? 'No CE changes recorded yet.') . '</p>';

                return;
            }
            echo "<div class='table-responsive ce-audit-timeline-scroll'><table class='table table-sm table-striped mb-0 ce-audit-timeline-table'>";
            echo '<thead><tr>';
            echo '<th class="ce-audit-col-control">' . $escaper->escapeHtml($lang['Control'] ?? 'Control') . '</th>';
            echo '<th class="ce-audit-col-ce">CE (L)</th><th class="ce-audit-col-ce">CE (I)</th>';
            echo '<th class="ce-audit-col-reason">' . $escaper->escapeHtml($lang['CEChangeReason'] ?? 'Reason') . '</th>';
            echo '<th class="ce-audit-col-basis">' . $escaper->escapeHtml($lang['CEBasisLikelihoodShort'] ?? 'Basis (K)') . '</th>';
            echo '<th class="ce-audit-col-basis">' . $escaper->escapeHtml($lang['CEBasisImpactShort'] ?? 'Basis (T)') . '</th>';
            echo '<th class="ce-audit-col-evidence">' . $escaper->escapeHtml($lang['MitigationCeEvidence'] ?? 'Evidence') . '</th>';
            echo '<th class="ce-audit-col-user">' . $escaper->escapeHtml($lang['User'] ?? 'User') . '</th>';
            echo '<th class="ce-audit-col-date">' . $escaper->escapeHtml($lang['Date'] ?? 'Date') . '</th>';
            echo '</tr></thead><tbody>';
            foreach ($entries as $entry) {
                $evidence = trim((string) ($entry['evidence_url'] ?? ''));
                $ev_cell = $evidence !== ''
                    ? "<a href='" . $escaper->escapeHtml($evidence) . "' target='_blank' rel='noopener' title='" . $escaper->escapeHtml($evidence) . "'>"
                        . $escaper->escapeHtml($evidence) . '</a>'
                    : '<span class="text-muted">—</span>';
                $control_label = trim((string) ($entry['control_label'] ?? ''));
                if ($control_label === '') {
                    $control_label = '#' . (int) ($entry['control_id'] ?? 0);
                }
                $user_label = trim((string) ($entry['changed_by_name'] ?? ''));
                if ($user_label === '') {
                    $uid = (int) ($entry['changed_by'] ?? 0);
                    $user_label = $uid > 0 ? ('#' . $uid) : '—';
                }
                $basis_l = trim((string) ($entry['basis_likelihood'] ?? ''));
                $basis_i = trim((string) ($entry['basis_impact'] ?? ''));
                echo '<tr>';
                echo '<td class="ce-audit-col-control">' . $escaper->escapeHtml($control_label) . '</td>';
                echo '<td class="text-nowrap ce-audit-col-ce">' . $escaper->escapeHtml((string) ($entry['old_ce_likelihood'] ?? '—'))
                    . ' → ' . $escaper->escapeHtml((string) ($entry['new_ce_likelihood'] ?? '—')) . '%</td>';
                echo '<td class="text-nowrap ce-audit-col-ce">' . $escaper->escapeHtml((string) ($entry['old_ce_impact'] ?? '—'))
                    . ' → ' . $escaper->escapeHtml((string) ($entry['new_ce_impact'] ?? '—')) . '%</td>';
                echo '<td class="ce-audit-col-reason">' . $escaper->escapeHtml((string) ($entry['reason'] ?? '—')) . '</td>';
                echo '<td class="text-muted ce-audit-col-basis">' . ($basis_l !== '' ? $escaper->escapeHtml($basis_l) : '—') . '</td>';
                echo '<td class="text-muted ce-audit-col-basis">' . ($basis_i !== '' ? $escaper->escapeHtml($basis_i) : '—') . '</td>';
                echo '<td class="ce-audit-col-evidence">' . $ev_cell . '</td>';
                echo '<td class="ce-audit-col-user">' . $escaper->escapeHtml($user_label) . '</td>';
                echo '<td class="text-nowrap ce-audit-col-date">' . $escaper->escapeHtml((string) ($entry['changed_at'] ?? '')) . '</td>';
                echo '</tr>';
            }
            echo '</tbody></table></div>';
        },
        $header_suffix,
        '',
        'ce-audit-timeline-panel',
        $wrap_attrs
    );
}

/**
 * Sprint F.1 — Bootstrap modal for governed CE changes (emitted once per page).
 */
function ce_governance_emit_change_modal_once(): void
{
    static $done = false;
    if ($done || !ce_change_require_reason() || !ce_change_reasons_table_exists()) {
        return;
    }
    $done = true;

    global $lang, $escaper;

    $reasons = ce_list_change_reasons();
    if ($reasons === []) {
        return;
    }

    if (!function_exists('ce_ui_level_select_options')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring_ui.php');
    }
    $ce_level_options = ce_ui_level_select_options(null);

    $reason_options = "<option value=''>" . $escaper->escapeHtml($lang['CESelectReason'] ?? '— Select reason —') . '</option>';
    foreach ($reasons as $reason) {
        $rid = (int) ($reason['id'] ?? 0);
        $req_ev = !empty($reason['requires_evidence']) ? '1' : '0';
        $req_basis = !empty($reason['requires_basis']) ? '1' : '0';
        $reason_options .= "<option value='" . $rid . "' data-requires-evidence='" . $req_ev . "' data-requires-basis='" . $req_basis . "'>"
            . $escaper->escapeHtml((string) ($reason['label'] ?? $reason['code'] ?? '')) . '</option>';
    }

    echo "
        <style>
            #ceChangeModal.modal { z-index: 2005 !important; }
            #ceChangeModal.modal.show { pointer-events: auto !important; }
            #ceChangeModal.modal.show .modal-dialog,
            #ceChangeModal.modal.show .modal-content,
            #ceChangeModal.modal.show input,
            #ceChangeModal.modal.show select,
            #ceChangeModal.modal.show textarea,
            #ceChangeModal.modal.show button {
                pointer-events: auto !important;
            }
            #ceChangeModal .ce-change-modal-input {
                max-width: 56px;
                text-align: center;
                padding-left: 0.2rem;
                padding-right: 0.2rem;
            }
            #ceChangeModal .ce-change-modal-level-select {
                font-size: 11px;
                padding: 0.1rem 0.25rem;
                max-width: 110px;
                flex: 1 1 auto;
                min-width: 100px;
            }
        </style>
    <div class='modal fade ce-change-modal' id='ceChangeModal' tabindex='-1'
        aria-labelledby='ceChangeModalLabel' aria-hidden='true' data-bs-backdrop='true' data-bs-keyboard='true'>
        <div class='modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable'>
            <div class='modal-content'>
                <div class='modal-header py-2'>
                    <h5 class='modal-title h6' id='ceChangeModalLabel'>"
        . $escaper->escapeHtml($lang['CEChangeModalTitle'] ?? 'Change control effectiveness')
        . "</h5>
                    <button type='button' class='btn-close' data-bs-dismiss='modal' aria-label='Close'></button>
                </div>
                <div class='modal-body'>
                    <p class='small text-muted mb-3 ce-change-modal-control-label'></p>
                    <div class='row g-2 mb-2'>
                        <div class='col-md-6'>
                            <label class='form-label small mb-0' for='ce-change-modal-l'>"
        . $escaper->escapeHtml($lang['CEOperatingCEL'] ?? 'CE (L)')
        . "</label>
                            <div class='d-flex flex-wrap align-items-center gap-1 mt-1'>
                                <input type='number' class='form-control form-control-sm ce-change-modal-input ce-change-modal-input-l'
                                    id='ce-change-modal-l' min='0' max='100' step='0.1' data-dimension='likelihood' />
                                <select class='form-select form-select-sm mitigation-ce-level-select ce-change-modal-level-select'
                                    id='ce-change-modal-level-l' data-dimension='likelihood'>"
        . $ce_level_options
        . "</select>
                            </div>
                            <input type='hidden' id='ce-change-modal-authority-l' value='percent' />
                        </div>
                        <div class='col-md-6'>
                            <label class='form-label small mb-0' for='ce-change-modal-i'>"
        . $escaper->escapeHtml($lang['CEOperatingCEI'] ?? 'CE (I)')
        . "</label>
                            <div class='d-flex flex-wrap align-items-center gap-1 mt-1'>
                                <input type='number' class='form-control form-control-sm ce-change-modal-input ce-change-modal-input-i'
                                    id='ce-change-modal-i' min='0' max='100' step='0.1' data-dimension='impact' />
                                <select class='form-select form-select-sm mitigation-ce-level-select ce-change-modal-level-select'
                                    id='ce-change-modal-level-i' data-dimension='impact'>"
        . $ce_level_options
        . "</select>
                            </div>
                            <input type='hidden' id='ce-change-modal-authority-i' value='percent' />
                        </div>
                    </div>
                    <div class='mb-2'>
                        <label class='form-label small mb-0' for='ce-change-modal-reason'>"
        . $escaper->escapeHtml($lang['CEChangeReason'] ?? 'Reason for change')
        . " <span class='text-danger'>*</span></label>
                        <select class='form-select form-select-sm' id='ce-change-modal-reason'>"
        . $reason_options
        . "</select>
                    </div>
                    <div class='ce-change-modal-basis-section mb-2'>
                        <label class='form-label small mb-0' for='ce-change-modal-basis-l'>"
        . $escaper->escapeHtml($lang['CEBasisLikelihood'] ?? 'Assessment basis — Likelihood (K)')
        . " <span class='text-danger ce-change-modal-basis-req'>*</span></label>
                        <textarea class='form-control form-control-sm' id='ce-change-modal-basis-l' rows='2' placeholder='"
        . $escaper->escapeHtml($lang['CEBasisLikelihoodPlaceholder'] ?? 'Explain how CE (L) was assessed…')
        . "'></textarea>
                        <label class='form-label small mb-0 mt-2' for='ce-change-modal-basis-i'>"
        . $escaper->escapeHtml($lang['CEBasisImpact'] ?? 'Assessment basis — Impact (T)')
        . " <span class='text-danger ce-change-modal-basis-req'>*</span></label>
                        <textarea class='form-control form-control-sm' id='ce-change-modal-basis-i' rows='2' placeholder='"
        . $escaper->escapeHtml($lang['CEBasisImpactPlaceholder'] ?? 'Explain how CE (I) was assessed…')
        . "'></textarea>
                    </div>
                    <div class='mb-0'>
                        <label class='form-label small mb-0' for='ce-change-modal-evidence'>"
        . $escaper->escapeHtml($lang['CEChangeEvidenceUrl'] ?? 'Evidence (URL)')
        . "</label>
                        <input type='url' class='form-control form-control-sm' id='ce-change-modal-evidence' placeholder='"
        . $escaper->escapeHtml($lang['CEChangeEvidencePlaceholder'] ?? 'https://… or ticket link')
        . "' />
                        <p class='small text-muted mb-0 mt-1 ce-change-modal-evidence-hint d-none'>"
        . $escaper->escapeHtml($lang['CEChangeEvidenceRequiredHint'] ?? 'Evidence is required for the selected reason.')
        . "</p>
                    </div>
                </div>
                <div class='modal-footer py-2'>
                    <button type='button' class='btn btn-sm btn-outline-secondary' data-bs-dismiss='modal'>"
        . $escaper->escapeHtml($lang['Cancel'] ?? 'Cancel')
        . "</button>
                    <button type='button' class='btn btn-sm btn-primary' id='ce-change-modal-save'>"
        . $escaper->escapeHtml($lang['Save'] ?? 'Save')
        . "</button>
                </div>
            </div>
        </div>
    </div>";
}
