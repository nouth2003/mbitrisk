<?php

/**
 * Strict ownership validation — lifecycle-separated rules.
 */

declare(strict_types=1);

require_once realpath(__DIR__ . '/ce_ownership.php');

/**
 * @return array{valid: bool, errors: array<int, string>}
 */
function ce_ownership_validate_risk(int $display_risk_id): array
{
    $errors = [];
    if ($display_risk_id <= 0) {
        return ['valid' => false, 'errors' => ['Invalid risk id.']];
    }

    if (!function_exists('get_risk_by_id')) {
        require_once realpath(__DIR__ . '/functions.php');
    }

    $risk = get_risk_by_id($display_risk_id);
    if (!$risk || !isset($risk[0])) {
        return ['valid' => false, 'errors' => ['Risk not found.']];
    }

    $owner = (int) ($risk[0]['owner'] ?? 0);
    if ($owner <= 0) {
        $errors[] = 'Risk must have a risk owner.';
    }

    $team = (int) ($risk[0]['team_id'] ?? 0);
    if ($team <= 0) {
        $errors[] = 'Risk must have a risk team.';
    }

    return ['valid' => $errors === [], 'errors' => $errors];
}

/**
 * Whether risk has CE current controls linked.
 */
function ce_ownership_has_current_controls(int $display_risk_id): bool
{
    if (!function_exists('ce_mitigation_lookup_id')) {
        require_once realpath(__DIR__ . '/ce_mitigation_controls_ui.php');
    }
    $internal = risk_parse_input_id($display_risk_id);
    if ($internal <= 0) {
        return false;
    }

    $db = db_open();
    $mid = ce_mitigation_lookup_id($internal);
    if ($mid <= 0) {
        db_close($db);

        return false;
    }

    $hasLinked = false;
    $stmt = $db->prepare('SELECT COUNT(*) FROM mitigation_to_controls WHERE mitigation_id = :mid');
    $stmt->execute([':mid' => $mid]);
    if ((int) $stmt->fetchColumn() > 0) {
        $hasLinked = true;
    }

    if (!$hasLinked && table_exists('risk_control_effectiveness')) {
        $stmt = $db->prepare(
            "SELECT COUNT(*) FROM risk_control_effectiveness WHERE risk_id = :rid AND status = 'current'"
        );
        $stmt->execute([':rid' => $internal]);
        $hasLinked = (int) $stmt->fetchColumn() > 0;
    }

    db_close($db);

    return $hasLinked;
}

/**
 * Whether risk has planned/target CE controls.
 *
 * @param array<string, mixed>|null $ce_planned POST ce_planned payload
 */
function ce_ownership_has_planned_controls(int $display_risk_id, ?array $ce_planned = null): bool
{
    if (is_array($ce_planned) && $ce_planned !== []) {
        return true;
    }

    $internal = risk_parse_input_id($display_risk_id);
    if ($internal <= 0 || !table_exists('risk_control_effectiveness')) {
        return false;
    }

    $db = db_open();
    $stmt = $db->prepare(
        "SELECT COUNT(*) FROM risk_control_effectiveness WHERE risk_id = :rid AND status = 'planned'"
    );
    $stmt->execute([':rid' => $internal]);
    $count = (int) $stmt->fetchColumn();
    db_close($db);

    return $count > 0;
}

/**
 * Whether POST payload includes actual current control selections (not merely the multiselect widget).
 *
 * @param array<string, mixed> $post
 */
function ce_ownership_post_has_current_controls(array $post): bool
{
    if (!empty($post['mitigation_controls'])) {
        $controls = is_array($post['mitigation_controls'])
            ? $post['mitigation_controls']
            : [$post['mitigation_controls']];
        foreach ($controls as $control_id) {
            if ((int) $control_id > 0) {
                return true;
            }
        }
    }

    if (!empty($post['ce_current']) && is_array($post['ce_current'])) {
        foreach ($post['ce_current'] as $control_id => $fields) {
            if (is_array($fields) && $fields !== [] && (int) $control_id > 0) {
                return true;
            }
        }
    }

    return false;
}

/**
 * Validate current mitigation save payload.
 *
 * @param array<string, mixed> $post
 * @return array{valid: bool, errors: array<int, string>}
 */
function ce_ownership_validate_current_mitigation_save(int $display_risk_id, array $post): array
{
    $errors = [];

    try {
        ownership_reject_legacy_mitigation_owner_post($post);
    } catch (InvalidArgumentException $e) {
        return ['valid' => false, 'errors' => [$e->getMessage()]];
    }

    $owner = ce_ownership_resolve_effective_current_owner($display_risk_id, $post);
    $hasControls = ce_ownership_has_current_controls($display_risk_id)
        || ce_ownership_post_has_current_controls($post);

    if ($hasControls && $owner <= 0) {
        global $lang;
        $errors[] = $lang['CurrentMitigationOwnerRequired']
            ?? 'Current mitigation owner is required when current controls exist.';
    }

    return ['valid' => $errors === [], 'errors' => $errors];
}

/**
 * Validate target risk save payload.
 *
 * @param array<string, mixed> $post
 * @return array{valid: bool, errors: array<int, string>, warnings: array<int, string>}
 */
function ce_ownership_validate_target_mitigation_save(int $display_risk_id, array $post): array
{
    $errors = [];
    $warnings = [];

    try {
        ownership_reject_legacy_mitigation_owner_post($post);
    } catch (InvalidArgumentException $e) {
        return ['valid' => false, 'errors' => [$e->getMessage()], 'warnings' => []];
    }

    $cePlanned = isset($post['ce_planned']) && is_array($post['ce_planned']) ? $post['ce_planned'] : null;
    $hasPlanned = ce_ownership_has_planned_controls($display_risk_id, $cePlanned);

    // Same SSOT as current: do not fail when POST omits owner but DB / risk still has one.
    $targetOwner = ce_ownership_resolve_effective_target_owner($display_risk_id, $post);

    if ($hasPlanned && $targetOwner <= 0) {
        global $lang;
        $errors[] = $lang['TargetMitigationOwnerRequired']
            ?? 'Target mitigation owner is required when planned controls exist.';
    }

    $currentOwner = 0;
    if (function_exists('get_mitigation_by_id')) {
        $mit = get_mitigation_by_id($display_risk_id);
        if ($mit && isset($mit[0])) {
            $currentOwner = ownership_get_mitigation_owner($mit[0], CE_OWNERSHIP_LIFECYCLE_CURRENT);
        }
    }

    if ($targetOwner > 0 && $currentOwner > 0 && $targetOwner === $currentOwner) {
        $warnings[] = 'Target mitigation owner matches current mitigation owner.';
    }

    return ['valid' => $errors === [], 'errors' => $errors, 'warnings' => $warnings];
}

/**
 * Validate framework control has catalog owner.
 *
 * @param array<string, mixed> $control
 * @return array{valid: bool, errors: array<int, string>}
 */
function ce_ownership_validate_control_catalog(array $control): array
{
    $owner = (int) ($control['control_owner'] ?? 0);
    if ($owner <= 0) {
        return ['valid' => false, 'errors' => ['Control must have a control owner.']];
    }

    return ['valid' => true, 'errors' => []];
}
