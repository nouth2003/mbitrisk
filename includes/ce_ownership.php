<?php


/**
 * Ownership lifecycle helpers — strict separation of risk / mitigation / control layers.
 */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/risk_id_helper.php'));

const CE_OWNERSHIP_LIFECYCLE_CURRENT = 'current';
const CE_OWNERSHIP_LIFECYCLE_TARGET = 'target';

const CE_OWNERSHIP_DEPRECATED_MITIGATION_OWNER = 'mitigation_owner';

/**
 * Whether lifecycle-separated ownership columns exist on mitigations.
 */
function ownership_lifecycle_columns_ready(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    $ready = function_exists('field_exists_in_table')
        && field_exists_in_table('current_mitigation_owner', 'mitigations')
        && field_exists_in_table('target_mitigation_owner', 'mitigations');

    return $ready;
}

/**
 * Whether mitigation_to_team has lifecycle_stage discriminator.
 */
function ownership_team_lifecycle_ready(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    $ready = function_exists('field_exists_in_table')
        && field_exists_in_table('lifecycle_stage', 'mitigation_to_team');

    return $ready;
}

/**
 * Whether audit_log has structured owner-change columns.
 */
function ownership_audit_columns_ready(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    $ready = function_exists('field_exists_in_table')
        && field_exists_in_table('field_name', 'audit_log');

    return $ready;
}

/**
 * Fail closed if deprecated mitigation_owner appears in POST (Phase 9).
 *
 * @param array<string, mixed> $post
 */
function ownership_reject_legacy_mitigation_owner_post(array $post): void
{
    if (!ownership_lifecycle_columns_ready()) {
        return;
    }
    if (array_key_exists(CE_OWNERSHIP_DEPRECATED_MITIGATION_OWNER, $post)) {
        throw new InvalidArgumentException(
            'Deprecated field mitigation_owner is not accepted. Use current_mitigation_owner or target_mitigation_owner.'
        );
    }
    if (array_key_exists('mitigation_team', $post) && !array_key_exists('current_mitigation_team', $post) && !array_key_exists('target_mitigation_team', $post)) {
        throw new InvalidArgumentException(
            'Deprecated field mitigation_team is not accepted. Use current_mitigation_team or target_mitigation_team.'
        );
    }
}

/**
 * Resolve owner user id from POST for a lifecycle stage.
 *
 * @param array<string, mixed> $post
 */
function ownership_resolve_post_owner(array $post, string $lifecycle): ?int
{
    $key = $lifecycle === CE_OWNERSHIP_LIFECYCLE_TARGET
        ? 'target_mitigation_owner'
        : 'current_mitigation_owner';

    if (!array_key_exists($key, $post)) {
        return null;
    }

    $value = (int) $post[$key];

    return $value > 0 ? $value : 0;
}

/**
 * Resolve team ids from POST for a lifecycle stage.
 *
 * @param array<string, mixed> $post
 * @return array<int, int>
 */
function ownership_resolve_post_teams(array $post, string $lifecycle): array
{
    $key = $lifecycle === CE_OWNERSHIP_LIFECYCLE_TARGET
        ? 'target_mitigation_team'
        : 'current_mitigation_team';

    if (!array_key_exists($key, $post)) {
        return [];
    }

    $raw = $post[$key];
    if (is_array($raw)) {
        return array_values(array_filter(array_map('intval', $raw)));
    }
    if ($raw === '' || $raw === null) {
        return [];
    }

    $id = (int) $raw;

    return $id > 0 ? [$id] : [];
}

/**
 * Copy lifecycle team keys from a request array into a save payload when present.
 *
 * @param array<string, mixed> $request
 * @param array<string, mixed> $payload
 * @param string|null $lifecycle CE_OWNERSHIP_LIFECYCLE_CURRENT|TARGET or null for both
 */
function ownership_apply_team_post_to_payload(array $request, array &$payload, ?string $lifecycle = null): void
{
    $keys = [];
    if ($lifecycle === null || $lifecycle === CE_OWNERSHIP_LIFECYCLE_CURRENT) {
        $keys[] = 'current_mitigation_team';
    }
    if ($lifecycle === null || $lifecycle === CE_OWNERSHIP_LIFECYCLE_TARGET) {
        $keys[] = 'target_mitigation_team';
    }
    foreach ($keys as $key) {
        if (array_key_exists($key, $request)) {
            $payload[$key] = $request[$key];
        }
    }
}

/**
 * Read owner id from mitigation row for lifecycle.
 *
 * @param array<string, mixed> $mitigation
 */
function ownership_get_mitigation_owner(array $mitigation, string $lifecycle): int
{
    if ($lifecycle === CE_OWNERSHIP_LIFECYCLE_TARGET) {
        return (int) ($mitigation['target_mitigation_owner'] ?? 0);
    }

    return (int) ($mitigation['current_mitigation_owner'] ?? 0);
}

/**
 * Default current mitigation owner for display when controls exist but owner is unset.
 *
 * @param bool $controls_exist When true, skip DB check (e.g. incoming POST already has controls).
 */
function ce_ownership_resolve_display_current_owner(int $display_risk_id, $mitigation_owner, bool $controls_exist = false): int
{
    $owner = (int) $mitigation_owner;
    if ($owner > 0) {
        return $owner;
    }
    if ($display_risk_id <= 0) {
        return 0;
    }
    if (!$controls_exist) {
        if (!function_exists('ce_ownership_has_current_controls')) {
            require_once realpath(__DIR__ . '/ce_ownership_validation.php');
        }
        if (!ce_ownership_has_current_controls($display_risk_id)) {
            return 0;
        }
    }
    if (!function_exists('get_risk_by_id')) {
        require_once realpath(__DIR__ . '/functions.php');
    }
    $risk = get_risk_by_id($display_risk_id);
    if (!$risk || !isset($risk[0])) {
        return 0;
    }

    return (int) ($risk[0]['owner'] ?? 0);
}

/**
 * Resolve current mitigation owner for validation (POST value, else stored mitigation owner).
 *
 * @param array<string, mixed> $post
 */
function ce_ownership_resolve_effective_current_owner(int $display_risk_id, array $post): int
{
    if (array_key_exists('current_mitigation_owner', $post)) {
        $from_post = (int) $post['current_mitigation_owner'];
        if ($from_post > 0) {
            return $from_post;
        }
    }

    if ($display_risk_id > 0 && function_exists('get_mitigation_by_id')) {
        $mit = get_mitigation_by_id($display_risk_id);
        if ($mit && isset($mit[0])) {
            $stored = ownership_get_mitigation_owner($mit[0], CE_OWNERSHIP_LIFECYCLE_CURRENT);
            if ($stored > 0) {
                return $stored;
            }
        }
    }

    $post_hint = array_key_exists('current_mitigation_owner', $post)
        ? $post['current_mitigation_owner']
        : null;
    if (!function_exists('ce_ownership_post_has_current_controls')) {
        require_once realpath(__DIR__ . '/ce_ownership_validation.php');
    }
    $hasControls = ce_ownership_has_current_controls($display_risk_id)
        || ce_ownership_post_has_current_controls($post);

    return ce_ownership_resolve_display_current_owner($display_risk_id, $post_hint, $hasControls);
}

/**
 * Resolve target mitigation owner for validation/save.
 * POST target → POST treatment_owner → stored target/treatment/current → risk owner.
 *
 * @param array<string, mixed> $post
 */
function ce_ownership_resolve_effective_target_owner(int $display_risk_id, array $post): int
{
    if (array_key_exists('target_mitigation_owner', $post)) {
        $from_post = (int) $post['target_mitigation_owner'];
        if ($from_post > 0) {
            return $from_post;
        }
    }
    if (array_key_exists('treatment_owner', $post)) {
        $from_treatment = (int) $post['treatment_owner'];
        if ($from_treatment > 0) {
            return $from_treatment;
        }
    }

    if ($display_risk_id > 0 && function_exists('get_mitigation_by_id')) {
        $mit = get_mitigation_by_id($display_risk_id);
        if ($mit && isset($mit[0])) {
            $row = $mit[0];
            $stored_target = ownership_get_mitigation_owner($row, CE_OWNERSHIP_LIFECYCLE_TARGET);
            if ($stored_target > 0) {
                return $stored_target;
            }
            $stored_treatment = (int) ($row['treatment_owner'] ?? 0);
            if ($stored_treatment > 0) {
                return $stored_treatment;
            }
            $stored_current = ownership_get_mitigation_owner($row, CE_OWNERSHIP_LIFECYCLE_CURRENT);
            if ($stored_current > 0) {
                return $stored_current;
            }
            $legacy = (int) ($row['mitigation_owner'] ?? 0);
            if ($legacy > 0) {
                return $legacy;
            }
        }
    }

    if ($display_risk_id > 0) {
        if (!function_exists('get_risk_by_id')) {
            require_once realpath(__DIR__ . '/functions.php');
        }
        $risk = get_risk_by_id($display_risk_id);
        if ($risk && isset($risk[0])) {
            return (int) ($risk[0]['owner'] ?? 0);
        }
    }

    return 0;
}

/**
 * Read team csv from mitigation row for lifecycle.
 *
 * @param array<string, mixed> $mitigation
 */
function ownership_get_mitigation_team_csv(array $mitigation, string $lifecycle): string
{
    if ($lifecycle === CE_OWNERSHIP_LIFECYCLE_TARGET) {
        return (string) ($mitigation['target_mitigation_team'] ?? '');
    }

    return (string) ($mitigation['current_mitigation_team'] ?? '');
}

/**
 * Persist mitigation team junction rows for one lifecycle stage.
 *
 * @param array<int, int> $team_ids
 */
function ownership_save_mitigation_teams(int $mitigation_id, array $team_ids, string $lifecycle): bool
{
    if ($mitigation_id <= 0) {
        return false;
    }

    if (!ownership_team_lifecycle_ready()) {
        if ($lifecycle !== CE_OWNERSHIP_LIFECYCLE_CURRENT) {
            return true;
        }
        if (!function_exists('save_junction_values')) {
            require_once realpath(__DIR__ . '/functions.php');
        }

        return (bool) save_junction_values('mitigation_to_team', 'mitigation_id', $mitigation_id, 'team_id', $team_ids);
    }

    $db = db_open();
    $stage = $lifecycle === CE_OWNERSHIP_LIFECYCLE_TARGET ? 'target' : 'current';
    $field_name = $lifecycle === CE_OWNERSHIP_LIFECYCLE_TARGET
        ? 'target_mitigation_team'
        : 'current_mitigation_team';

    $old_stmt = $db->prepare(
        'SELECT GROUP_CONCAT(DISTINCT team_id ORDER BY team_id) FROM mitigation_to_team
         WHERE mitigation_id = :mid AND lifecycle_stage = :stage'
    );
    $old_stmt->execute([':mid' => $mitigation_id, ':stage' => $stage]);
    $old_csv = (string) ($old_stmt->fetchColumn() ?: '');

    $del = $db->prepare(
        'DELETE FROM `mitigation_to_team` WHERE `mitigation_id` = :mid AND `lifecycle_stage` = :stage'
    );
    $del->execute([':mid' => $mitigation_id, ':stage' => $stage]);

    $team_ids = array_values(array_filter(array_map('intval', $team_ids)));
    if ($team_ids !== []) {
        $ins = $db->prepare(
            'INSERT IGNORE INTO `mitigation_to_team` (`mitigation_id`, `team_id`, `lifecycle_stage`) VALUES (:mid, :tid, :stage)'
        );
        foreach ($team_ids as $tid) {
            if ($tid > 0) {
                $ins->execute([':mid' => $mitigation_id, ':tid' => $tid, ':stage' => $stage]);
            }
        }
    }

    db_close($db);

    $display_risk_id = 0;
    if (function_exists('get_risk_id_by_mitigation_id')) {
        $internal_risk_id = (int) get_risk_id_by_mitigation_id($mitigation_id);
        if ($internal_risk_id > 0 && function_exists('get_display_risk_id')) {
            require_once realpath(__DIR__ . '/ce_risk_scoring.php');
            $display_risk_id = (int) get_display_risk_id($internal_risk_id);
            unset($GLOBALS['ce_mitigation_by_display_cache'][$display_risk_id]);
        }
    }

    if ($display_risk_id > 0) {
        $new_csv = $team_ids !== [] ? implode(',', $team_ids) : '';
        ownership_write_change_log($display_risk_id, $field_name, $old_csv, $new_csv, $stage);
    }

    return true;
}

/**
 * Populate current/target team csv + name fields on a mitigation row (graph cache / partial rows).
 *
 * @param array<string, mixed> $row
 */
function ownership_hydrate_mitigation_row_teams(array &$row, int $mitigation_id): void
{
    $row['current_mitigation_team'] = '';
    $row['current_mitigation_team_name'] = '';
    $row['target_mitigation_team'] = '';
    $row['target_mitigation_team_name'] = '';

    if ($mitigation_id <= 0 || !table_exists('mitigation_to_team')) {
        return;
    }

    $db = db_open();
    if (ownership_team_lifecycle_ready()) {
        $stmt = $db->prepare(
            'SELECT mtt.lifecycle_stage, GROUP_CONCAT(DISTINCT mtt.team_id) AS team_ids,
                    GROUP_CONCAT(DISTINCT t.name) AS team_names
             FROM mitigation_to_team mtt
             LEFT JOIN team t ON mtt.team_id = t.value
             WHERE mtt.mitigation_id = :mid
             GROUP BY mtt.lifecycle_stage'
        );
    } else {
        $stmt = $db->prepare(
            'SELECT \'current\' AS lifecycle_stage, GROUP_CONCAT(DISTINCT mtt.team_id) AS team_ids,
                    GROUP_CONCAT(DISTINCT t.name) AS team_names
             FROM mitigation_to_team mtt
             LEFT JOIN team t ON mtt.team_id = t.value
             WHERE mtt.mitigation_id = :mid'
        );
    }
    $stmt->execute([':mid' => $mitigation_id]);

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $team_row) {
        $stage = (string) ($team_row['lifecycle_stage'] ?? 'current');
        $ids = (string) ($team_row['team_ids'] ?? '');
        $names = (string) ($team_row['team_names'] ?? '');
        if ($stage === CE_OWNERSHIP_LIFECYCLE_TARGET) {
            $row['target_mitigation_team'] = $ids;
            $row['target_mitigation_team_name'] = $names;
        } else {
            $row['current_mitigation_team'] = $ids;
            $row['current_mitigation_team_name'] = $names;
        }
    }

    db_close($db);
}

/**
 * SQL fragment: join current/target owners and teams for get_mitigation_by_id.
 */
function ownership_mitigation_select_sql(): string
{
    if (!ownership_lifecycle_columns_ready()) {
        return "
            t5.name AS current_mitigation_owner_name,
            '' AS target_mitigation_owner_name,
            GROUP_CONCAT(DISTINCT t6.value) AS current_mitigation_team,
            GROUP_CONCAT(DISTINCT t6.name) AS current_mitigation_team_name,
            '' AS target_mitigation_team,
            '' AS target_mitigation_team_name,
            t1.mitigation_owner AS current_mitigation_owner,
            0 AS target_mitigation_owner
        ";
    }

    $teamJoinCurrent = ownership_team_lifecycle_ready()
        ? "LEFT JOIN mitigation_to_team mtt ON t1.id = mtt.mitigation_id AND mtt.lifecycle_stage = 'current'"
        : 'LEFT JOIN mitigation_to_team mtt ON t1.id = mtt.mitigation_id';
    $teamJoinTarget = ownership_team_lifecycle_ready()
        ? "LEFT JOIN mitigation_to_team mtt_tgt ON t1.id = mtt_tgt.mitigation_id AND mtt_tgt.lifecycle_stage = 'target'"
        : "LEFT JOIN mitigation_to_team mtt_tgt ON 1=0";

    return "
            t1.current_mitigation_owner,
            t1.target_mitigation_owner,
            t5.name AS current_mitigation_owner_name,
            t5t.name AS target_mitigation_owner_name,
            GROUP_CONCAT(DISTINCT t6.value) AS current_mitigation_team,
            GROUP_CONCAT(DISTINCT t6.name) AS current_mitigation_team_name,
            GROUP_CONCAT(DISTINCT t6t.value) AS target_mitigation_team,
            GROUP_CONCAT(DISTINCT t6t.name) AS target_mitigation_team_name
        ";
}

/**
 * SQL fragment: JOINs for ownership_mitigation_select_sql().
 */
function ownership_mitigation_join_sql(): string
{
    $teamJoinCurrent = ownership_team_lifecycle_ready()
        ? "LEFT JOIN mitigation_to_team mtt ON t1.id = mtt.mitigation_id AND mtt.lifecycle_stage = 'current'"
        : 'LEFT JOIN mitigation_to_team mtt ON t1.id = mtt.mitigation_id';
    $teamJoinTarget = ownership_team_lifecycle_ready()
        ? "LEFT JOIN mitigation_to_team mtt_tgt ON t1.id = mtt_tgt.mitigation_id AND mtt_tgt.lifecycle_stage = 'target'"
        : "LEFT JOIN mitigation_to_team mtt_tgt ON 1=0";

    if (!ownership_lifecycle_columns_ready()) {
        return "
            LEFT JOIN user t5 ON t1.mitigation_owner = t5.value
            {$teamJoinCurrent}
            LEFT JOIN team t6 ON mtt.team_id = t6.value
        ";
    }

    return "
            LEFT JOIN user t5 ON t1.current_mitigation_owner = t5.value
            LEFT JOIN user t5t ON t1.target_mitigation_owner = t5t.value
            {$teamJoinCurrent}
            LEFT JOIN team t6 ON mtt.team_id = t6.value
            {$teamJoinTarget}
            LEFT JOIN team t6t ON mtt_tgt.team_id = t6t.value
        ";
}

/**
 * Resolve display name for audit log values.
 *
 * @param mixed $value
 */
function ownership_audit_format_value(string $field_name, $value): string
{
    if ($value === null || $value === '') {
        return '';
    }
    if (preg_match('/_owner$/', $field_name) && is_numeric($value) && (int) $value > 0) {
        return function_exists('get_name_by_value')
            ? (string) get_name_by_value('user', (int) $value)
            : (string) $value;
    }
    if (preg_match('/_team/', $field_name) && function_exists('get_names_by_multi_values')) {
        return (string) get_names_by_multi_values('team', (string) $value);
    }

    return (string) $value;
}

/**
 * Structured audit log for ownership field changes.
 *
 * @param mixed $old_value
 * @param mixed $new_value
 */
function ownership_write_change_log(
    int $display_risk_id,
    string $field_name,
    $old_value,
    $new_value,
    string $lifecycle_stage
): void {
    if ($old_value == $new_value) {
        return;
    }

    if (!function_exists('write_log')) {
        require_once realpath(__DIR__ . '/functions.php');
    }

    $old_display = ownership_audit_format_value($field_name, $old_value);
    $new_display = ownership_audit_format_value($field_name, $new_value);
    $username = $_SESSION['user'] ?? 'system';
    $message = sprintf(
        'Ownership change [%s]: `%s` (`%s` => `%s`) by "%s".',
        $lifecycle_stage,
        $field_name,
        $old_display,
        $new_display,
        $username
    );

    if (ownership_audit_columns_ready()) {
        $internal_risk_id = risk_parse_input_id($display_risk_id);
        $user_id = isset($_SESSION['uid']) ? (int) $_SESSION['uid'] : 0;
        $db = db_open();
        $stmt = $db->prepare(
            'INSERT INTO audit_log (timestamp, risk_id, user_id, message, log_type, field_name, old_value, new_value, lifecycle_stage)
             VALUES (:ts, :rid, :uid, :msg, :ltype, :field, :oldv, :newv, :stage)'
        );
        $ts = date('Y-m-d H:i:s');
        $encrypted = function_exists('try_encrypt') ? try_encrypt($message) : $message;
        $stmt->execute([
            ':ts' => $ts,
            ':rid' => $internal_risk_id,
            ':uid' => $user_id,
            ':msg' => $encrypted,
            ':ltype' => 'ownership',
            ':field' => $field_name,
            ':oldv' => substr($old_display, 0, 255),
            ':newv' => substr($new_display, 0, 255),
            ':stage' => $lifecycle_stage,
        ]);
        db_close($db);

        return;
    }

    write_log($display_risk_id, $_SESSION['uid'] ?? 0, $message, 'ownership');
}

/**
 * Register owner field update for mitigation UPDATE builder.
 *
 * @param array<string, mixed> $mitigation
 * @param array<int, array{0: mixed, 1: int}> $bind
 * @param array<string, array{original: mixed, updated: mixed}> $updated_fields
 */
function ownership_apply_mitigation_owner_update(
    array $post,
    string $lifecycle,
    array $mitigation,
    int $display_risk_id,
    array &$set_parts,
    array &$bind,
    callable $register_updated_field
): void {
    if (!ownership_lifecycle_columns_ready()) {
        return;
    }

    $column = $lifecycle === CE_OWNERSHIP_LIFECYCLE_TARGET
        ? 'target_mitigation_owner'
        : 'current_mitigation_owner';
    $postKey = $column;

    if (!array_key_exists($postKey, $post)) {
        return;
    }

    $newValue = (int) $post[$postKey];
    $oldValue = (int) ($mitigation[$column] ?? 0);
    $param = ':' . $column;
    $set_parts[] = "{$column}={$param}";
    $bind[$param] = [$newValue, PDO::PARAM_INT];
    $register_updated_field($column, $newValue, $oldValue);

    $auditStage = $lifecycle === CE_OWNERSHIP_LIFECYCLE_TARGET ? 'target' : 'current';
    ownership_write_change_log(
        $display_risk_id,
        $column,
        $oldValue,
        $newValue,
        $auditStage
    );
}
