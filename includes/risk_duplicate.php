<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Duplicate Risk ("Create from Existing Risk") service.
 *
 * Reuses the existing risk creation stack (submit_risk, submit_risk_scoring,
 * risk version finalize, asset/tag persistence, CE/LI score recompute) and the
 * existing RBAC model. It is NOT a database-record clone: the new risk gets a
 * brand new identity (id, risk_code, reference_id, external_id stays NULL) and
 * a fresh workflow state.
 *
 * The source risk is only ever READ, except for an optional audit entry.
 */

declare(strict_types=1);

if (!defined('IN_SIMPLERISK')) {
    exit;
}

require_once(realpath(__DIR__ . '/risk_id_helper.php'));
require_once(realpath(__DIR__ . '/risk_import_mode.php'));

const RISK_DUPLICATE_CTL_NONE = 'none';
const RISK_DUPLICATE_CTL_CURRENT = 'current';
const RISK_DUPLICATE_CTL_CURRENT_TARGET = 'current_target';

/**
 * Load all source-risk business data needed to prefill the Duplicate form.
 *
 * @return array<string, mixed>|null
 */
function risk_duplicate_load_source(int $internal_risk_id): ?array
{
    if ($internal_risk_id <= 0 || !function_exists('get_risk_by_id')) {
        return null;
    }

    $rows = get_risk_by_id($internal_risk_id);
    if (!is_array($rows) || count($rows) === 0) {
        return null;
    }
    $risk = $rows[0];
    if (!is_array($risk) || empty($risk['id'])) {
        return null;
    }

    // Decrypt business text fields (they are stored encrypted).
    $risk['subject'] = try_decrypt($risk['subject'] ?? '');
    $risk['assessment'] = try_decrypt($risk['assessment'] ?? '');
    $risk['notes'] = try_decrypt($risk['notes'] ?? '');

    // Risk scoring row (inherent + current/target legs).
    $scoring = risk_duplicate_fetch_scoring_row($internal_risk_id);

    // Control relationships (master control records are NOT duplicated).
    $controls = risk_duplicate_fetch_controls($internal_risk_id);

    // Assets + asset groups.
    $assets = [];
    if (function_exists('get_assets_and_asset_groups_of_type')) {
        $assets = get_assets_and_asset_groups_of_type($internal_risk_id, 'risk', true);
    }

    // Related teams (risk_team_relations).
    $related_teams = risk_duplicate_fetch_related_teams($internal_risk_id);

    // Tags (risk_tags is comma-joined by get_risk_by_id).
    $tags = [];
    if (!empty($risk['risk_tags']) && is_string($risk['risk_tags'])) {
        $tags = array_values(array_filter(array_map('trim', explode(',', $risk['risk_tags']))));
    }

    return [
        'risk' => $risk,
        'scoring' => $scoring,
        'controls' => $controls,
        'assets' => $assets,
        'related_teams' => $related_teams,
        'tags' => $tags,
    ];
}

/**
 * @return array<string, mixed>|null
 */
function risk_duplicate_fetch_scoring_row(int $internal_risk_id): ?array
{
    $db = db_open();
    $stmt = $db->prepare('SELECT * FROM risk_scoring WHERE id = :id LIMIT 1');
    $stmt->bindValue(':id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    return is_array($row) ? $row : null;
}

/**
 * Fetch control relationships of a risk.
 *
 * @return array<string, array<int, array<string, mixed>>>
 */
function risk_duplicate_fetch_controls(int $internal_risk_id): array
{
    $out = ['effectiveness' => [], 'risk_controls' => [], 'ce_risk_controls' => []];
    $db = db_open();

    if (table_exists('risk_control_effectiveness')) {
        $stmt = $db->prepare('SELECT * FROM risk_control_effectiveness WHERE risk_id = :rid ORDER BY id ASC');
        $stmt->bindValue(':rid', $internal_risk_id, PDO::PARAM_INT);
        $stmt->execute();
        $out['effectiveness'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    if (table_exists('risk_controls')) {
        $stmt = $db->prepare('SELECT * FROM risk_controls WHERE risk_id = :rid ORDER BY id ASC');
        $stmt->bindValue(':rid', $internal_risk_id, PDO::PARAM_INT);
        $stmt->execute();
        $out['risk_controls'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    if (table_exists('ce_risk_controls')) {
        $stmt = $db->prepare('SELECT * FROM ce_risk_controls WHERE risk_id = :rid ORDER BY id ASC');
        $stmt->bindValue(':rid', $internal_risk_id, PDO::PARAM_INT);
        $stmt->execute();
        $out['ce_risk_controls'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    db_close($db);

    return $out;
}

/**
 * @return list<int>
 */
function risk_duplicate_fetch_related_teams(int $internal_risk_id): array
{
    $ids = [];
    if (!table_exists('risk_team_relations')) {
        return $ids;
    }
    $db = db_open();
    $stmt = $db->prepare('SELECT team_id FROM risk_team_relations WHERE risk_id = :rid ORDER BY team_id ASC');
    $stmt->bindValue(':rid', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $tid) {
        $tid = (int) $tid;
        if ($tid > 0) {
            $ids[] = $tid;
        }
    }
    db_close($db);

    return $ids;
}

/**
 * Generate a fresh, unique reference_id (never copied from the source).
 *
 * reference_id is one of the identity fields the Excel import can use to
 * match risks, so it must never equal the source risk's reference_id.
 */
function risk_duplicate_generate_reference_id(): string
{
    $db = db_open();
    for ($i = 0; $i < 5; $i++) {
        $candidate = 'DUP' . date('ymdHis') . strtoupper(substr(bin2hex(random_bytes(2)), 0, 2));
        $stmt = $db->prepare('SELECT COUNT(*) FROM risks WHERE reference_id = :ref');
        $stmt->bindValue(':ref', $candidate, PDO::PARAM_STR);
        $stmt->execute();
        if ((int) $stmt->fetchColumn() === 0) {
            db_close($db);

            return $candidate;
        }
    }
    db_close($db);

    return 'DUP' . strtoupper(bin2hex(random_bytes(6)));
}

/**
 * Sanitize + validate the Duplicate Risk form payload.
 *
 * Mirrors the validation performed by management/index.php for a normal risk
 * submission (team/owner/description required, tag length, etc.) and adds the
 * current/target consistency rule used by risk_target_validate_li_change().
 *
 * @param array<string, mixed> $input
 * @param array<string, mixed> $source
 * @return list<string> error messages (empty when valid)
 */
function risk_duplicate_validate_input(array $input, array $source): array
{
    $errors = [];

    $subject = trim((string) ($input['subject'] ?? ''));
    if ($subject === '') {
        $errors[] = 'The subject of a risk cannot be empty.';
    }

    $team = (int) ($input['team'] ?? 0);
    if ($team <= 0) {
        $errors[] = 'Team is required for risk submission. Please select a primary team.';
    } elseif (!risk_duplicate_reference_row_exists('team', 'value', $team)) {
        $errors[] = 'The selected Team is not valid.';
    }

    $owner = (int) ($input['owner'] ?? 0);
    if ($owner <= 0) {
        $errors[] = 'Risk Owner is required for risk submission. Please select an owner.';
    } elseif (!risk_duplicate_reference_row_exists('user', 'value', $owner)) {
        $errors[] = 'The selected Risk Owner is not valid.';
    }

    $assessment = trim((string) ($input['assessment'] ?? ''));
    if ($assessment === '') {
        $errors[] = 'Description is required for risk submission. Please provide a description.';
    }

    $regulation = (int) ($input['regulation'] ?? 0);
    if ($regulation > 0 && !risk_duplicate_reference_row_exists('frameworks', 'value', $regulation)) {
        $errors[] = 'The selected Control Regulation is not valid.';
    }

    $source_val = (int) ($input['source'] ?? 0);
    if ($source_val > 0 && !risk_duplicate_reference_row_exists('source', 'value', $source_val)) {
        $errors[] = 'The selected Risk Source is not valid.';
    }

    $category = (int) ($input['category'] ?? 0);
    if ($category > 0 && !risk_duplicate_reference_row_exists('category', 'value', $category)) {
        $errors[] = 'The selected Category is not valid.';
    }

    if (!in_array($input['current_assessment'] ?? '', ['copy', 'reset'], true)) {
        $errors[] = 'Invalid Current Assessment option.';
    }
    if (!in_array($input['target_assessment'] ?? '', ['copy', 'reset'], true)) {
        $errors[] = 'Invalid Target Assessment option.';
    }
    if (!in_array($input['controls'] ?? '', [RISK_DUPLICATE_CTL_NONE, RISK_DUPLICATE_CTL_CURRENT, RISK_DUPLICATE_CTL_CURRENT_TARGET], true)) {
        $errors[] = 'Invalid Controls option.';
    }

    $tags = $input['tags'] ?? [];
    if (is_array($tags)) {
        foreach ($tags as $tag) {
            if (is_string($tag) && strlen($tag) > 255) {
                $errors[] = 'A tag exceeds the maximum length of 255 characters.';
                break;
            }
        }
    }

    // Current/Target consistency rule: Target must not exceed Current.
    $current_assessment = (string) ($input['current_assessment'] ?? '');
    $target_assessment = (string) ($input['target_assessment'] ?? '');
    if ($current_assessment === 'copy' && $target_assessment === 'copy') {
        $cur_l = (int) ($source['scoring']['current_likelihood'] ?? 0);
        $cur_i = (int) ($source['scoring']['current_impact'] ?? 0);
        $tgt_l = (int) ($source['scoring']['target_likelihood'] ?? 0);
        $tgt_i = (int) ($source['scoring']['target_impact'] ?? 0);
        if ($cur_l > 0 && $tgt_l > $cur_l) {
            $errors[] = 'Target likelihood cannot exceed current likelihood.';
        }
        if ($cur_i > 0 && $tgt_i > $cur_i) {
            $errors[] = 'Target impact cannot exceed current impact.';
        }
    }

    return $errors;
}

/**
 * @return bool
 */
function risk_duplicate_reference_row_exists(string $table, string $column, int $value): bool
{
    if ($value <= 0 || !table_exists($table)) {
        return false;
    }
    $db = db_open();
    try {
        $stmt = $db->prepare('SELECT COUNT(*) FROM `' . $table . '` WHERE `' . $column . '` = :v');
        $stmt->bindValue(':v', $value, PDO::PARAM_INT);
        $stmt->execute();

        return (int) $stmt->fetchColumn() > 0;
    } catch (Throwable $e) {
        return false;
    } finally {
        db_close($db);
    }
}

/**
 * Build the positional argument list for submit_risk_scoring() from a source
 * risk_scoring row (inherent assessment copy).
 *
 * @param array<string, mixed> $scoring
 * @return list<mixed>
 */
function risk_duplicate_build_scoring_args(array $scoring): array
{
    $contributing_impacts = [];
    if (!empty($scoring['Contributing_Risks_Impacts'])
        && function_exists('get_contributing_impacts_by_subjectimpact_values')) {
        $contributing_impacts = get_contributing_impacts_by_subjectimpact_values($scoring['Contributing_Risks_Impacts']);
    } elseif (!empty($scoring['ContributingImpacts']) && is_array($scoring['ContributingImpacts'])) {
        $contributing_impacts = $scoring['ContributingImpacts'];
    }

    return [
        (int) ($scoring['scoring_method'] ?? 1),
        (string) ($scoring['CLASSIC_likelihood'] ?? ''),
        (string) ($scoring['CLASSIC_impact'] ?? ''),
        (string) ($scoring['CVSS_AccessVector'] ?? 'N'),
        (string) ($scoring['CVSS_AccessComplexity'] ?? 'L'),
        (string) ($scoring['CVSS_Authentication'] ?? 'N'),
        (string) ($scoring['CVSS_ConfImpact'] ?? 'C'),
        (string) ($scoring['CVSS_IntegImpact'] ?? 'C'),
        (string) ($scoring['CVSS_AvailImpact'] ?? 'C'),
        (string) ($scoring['CVSS_Exploitability'] ?? 'ND'),
        (string) ($scoring['CVSS_RemediationLevel'] ?? 'ND'),
        (string) ($scoring['CVSS_ReportConfidence'] ?? 'ND'),
        (string) ($scoring['CVSS_CollateralDamagePotential'] ?? 'ND'),
        (string) ($scoring['CVSS_TargetDistribution'] ?? 'ND'),
        (string) ($scoring['CVSS_ConfidentialityRequirement'] ?? 'ND'),
        (string) ($scoring['CVSS_IntegrityRequirement'] ?? 'ND'),
        (string) ($scoring['CVSS_AvailabilityRequirement'] ?? 'ND'),
        (string) ($scoring['DREAD_DamagePotential'] ?? '10'),
        (string) ($scoring['DREAD_Reproducibility'] ?? '10'),
        (string) ($scoring['DREAD_Exploitability'] ?? '10'),
        (string) ($scoring['DREAD_AffectedUsers'] ?? '10'),
        (string) ($scoring['DREAD_Discoverability'] ?? '10'),
        (string) ($scoring['OWASP_SkillLevel'] ?? '10'),
        (string) ($scoring['OWASP_Motive'] ?? '10'),
        (string) ($scoring['OWASP_Opportunity'] ?? '10'),
        (string) ($scoring['OWASP_Size'] ?? '10'),
        (string) ($scoring['OWASP_EaseOfDiscovery'] ?? '10'),
        (string) ($scoring['OWASP_EaseOfExploit'] ?? '10'),
        (string) ($scoring['OWASP_Awareness'] ?? '10'),
        (string) ($scoring['OWASP_IntrusionDetection'] ?? '10'),
        (string) ($scoring['OWASP_LossOfConfidentiality'] ?? '10'),
        (string) ($scoring['OWASP_LossOfIntegrity'] ?? '10'),
        (string) ($scoring['OWASP_LossOfAvailability'] ?? '10'),
        (string) ($scoring['OWASP_LossOfAccountability'] ?? '10'),
        (string) ($scoring['OWASP_FinancialDamage'] ?? '10'),
        (string) ($scoring['OWASP_ReputationDamage'] ?? '10'),
        (string) ($scoring['OWASP_NonCompliance'] ?? '10'),
        (string) ($scoring['OWASP_PrivacyViolation'] ?? '10'),
        (string) ($scoring['Custom'] ?? '10'),
        (string) ($scoring['Contributing_Likelihood'] ?? ''),
        $contributing_impacts,
    ];
}

/**
 * Create the new (duplicated) risk inside a transaction.
 *
 * @param array<string, mixed> $input
 * @return array{success: bool, risk_id?: int, risk_code?: string, message?: string, errors?: list<string>}
 */
function risk_duplicate_create(array $input): array
{
    $uid = (int) ($_SESSION['uid'] ?? 0);
    if ($uid <= 0 || !function_exists('rbac_can') || !rbac_can($uid, 'submit_risks')) {
        return ['success' => false, 'message' => 'You do not have permission to create risks.'];
    }

    $source_id = risk_parse_input_id($input['source_risk_id'] ?? 0);
    if ($source_id <= 0) {
        return ['success' => false, 'message' => 'Source risk is required.'];
    }

    // The source risk must be visible to the current user (IDOR protection).
    if (!function_exists('rbac_require_risk_view')) {
        $guards = realpath(__DIR__ . '/rbac_page_guards.php');
        if ($guards !== false) {
            require_once($guards);
        }
    }
    if (!function_exists('rbac_require_risk_view') || !rbac_require_risk_view($source_id, true)) {
        return ['success' => false, 'message' => 'You do not have permission to access the source risk.'];
    }

    $source = risk_duplicate_load_source($source_id);
    if ($source === null) {
        return ['success' => false, 'message' => 'The source risk could not be found.'];
    }

    $errors = risk_duplicate_validate_input($input, $source);
    if ($errors !== []) {
        return ['success' => false, 'message' => implode(' ', $errors), 'errors' => $errors];
    }

    $db = db_open();

    // Retry transient deadlocks (SQLSTATE 40001) which can occur when two users
    // duplicate risks concurrently; a fresh attempt gets a distinct identity.
    $max_attempts = 3;
    for ($attempt = 1; $attempt <= $max_attempts; $attempt++) {
        $db = db_open();
        $owns_tx = !$db->inTransaction();
        if ($owns_tx) {
            $db->beginTransaction();
        }

        $created_internal = 0;
        try {
            $result = risk_duplicate_create_in_transaction($input, $source, $uid, $db);
            if (!empty($result['success']) && !empty($result['risk_id'])) {
                $created_internal = (int) $result['risk_id'];
            }

            if ($db->inTransaction()) {
                if ($owns_tx) {
                    $db->commit();
                }
            }
            // If a nested service already committed the transaction on the shared
            // connection, the writes are durable and the result stands.

            return $result;
        } catch (Throwable $e) {
            $is_deadlock = $attempt < $max_attempts
                && strpos((string) $e->getMessage(), '1213') !== false
                && strpos((string) $e->getMessage(), 'Deadlock') !== false;
            if ($owns_tx && $db->inTransaction()) {
                $db->rollBack();
            }

            // Compensation: remove any partially-created risk regardless of the
            // transaction state (some nested services manage their own commits on
            // the shared connection, so rollback alone is not sufficient).
            if ($created_internal > 0 && function_exists('delete_risk')) {
                try {
                    delete_risk($created_internal);
                } catch (Throwable $e2) {
                    error_log('[DUPLICATE_RISK] compensation delete failed for risk ' . $created_internal . ': ' . $e2->getMessage());
                }
            }

            if ($is_deadlock) {
                if (function_exists('error_log')) {
                    error_log('[DUPLICATE_RISK] source=' . $source_id . ' uid=' . $uid . ' deadlock, retrying attempt ' . $attempt);
                }
                usleep(100000 * $attempt);
                continue;
            }

            if (function_exists('error_log')) {
                error_log('[DUPLICATE_RISK] source=' . $source_id . ' uid=' . $uid . ' error=' . $e->getMessage());
            }

            return ['success' => false, 'message' => 'The risk could not be duplicated. No changes were saved.'];
        }
    }

    return ['success' => false, 'message' => 'The risk could not be duplicated. No changes were saved.'];
}

/**
 * @param array<string, mixed> $input
 * @param array<string, mixed> $source
 * @return array{success: bool, risk_id?: int, risk_code?: string, message?: string}
 */
function risk_duplicate_create_in_transaction(array $input, array $source, int $uid, $db): array
{
    $source_risk = $source['risk'];
    $source_scoring = $source['scoring'];

    $risk_mode = isset($source_risk['risk_mode']) && is_string($source_risk['risk_mode']) && $source_risk['risk_mode'] !== ''
        ? $source_risk['risk_mode']
        : null;
    $calculation_method = isset($source_risk['calculation_method']) && is_string($source_risk['calculation_method']) && $source_risk['calculation_method'] !== ''
        ? $source_risk['calculation_method']
        : null;

    // New identity: never copy risk_code / reference_id / external_id from source.
    $reference_id = trim((string) ($input['reference_id'] ?? ''));
    if ($reference_id === '' || $reference_id === ($source_risk['reference_id'] ?? '')) {
        $reference_id = risk_duplicate_generate_reference_id();
    }

    $subject = (string) ($input['subject'] ?? '');
    $assessment = (string) ($input['assessment'] ?? '');
    $notes = (string) ($input['notes'] ?? '');
    $regulation = (int) ($input['regulation'] ?? 0);
    $control_number = (string) ($input['control_number'] ?? ($source_risk['control_number'] ?? ''));
    $location = is_array($input['location'] ?? null) ? implode(',', array_map('intval', $input['location'])) : (string) ($input['location'] ?? '');
    $source_val = (int) ($input['source'] ?? 0);
    $category = (int) ($input['category'] ?? 0);
    $team = (int) ($input['team'] ?? 0);
    $related_teams = array_values(array_filter(array_map('intval', (array) ($input['related_teams'] ?? []))));
    $technology = array_values(array_filter(array_map('intval', (array) ($input['technology'] ?? []))));
    $owner = (int) ($input['owner'] ?? 0);
    $additional_stakeholders = array_values(array_filter(array_map('intval', (array) ($input['additional_stakeholders'] ?? []))));
    $risk_catalog_mapping = (array) ($input['risk_catalog_mapping'] ?? []);
    $threat_catalog_mapping = (array) ($input['threat_catalog_mapping'] ?? []);
    $template_group_id = (string) ($input['template_group_id'] ?? ($source_risk['template_group_id'] ?? ''));

    $confidentiality_impact = ($input['confidentiality_impact'] ?? '') !== ''
        ? max(1, min(5, (int) $input['confidentiality_impact']))
        : ($source_risk['confidentiality_impact'] ?? null);
    $integrity_impact = ($input['integrity_impact'] ?? '') !== ''
        ? max(1, min(5, (int) $input['integrity_impact']))
        : ($source_risk['integrity_impact'] ?? null);
    $availability_impact = ($input['availability_impact'] ?? '') !== ''
        ? max(1, min(5, (int) $input['availability_impact']))
        : ($source_risk['availability_impact'] ?? null);

    // Persist CIA impacts on the new risk (submit_risk reads them from POST).
    $_POST['confidentiality_impact'] = $confidentiality_impact;
    $_POST['integrity_impact'] = $integrity_impact;
    $_POST['availability_impact'] = $availability_impact;

    // 1) Create the risk via the existing service.
    $new_internal = submit_risk(
        'New',                  // status (submit_risk overrides to 'new' when approval is active)
        $subject,
        $reference_id,          // new unique reference_id (never copied)
        $regulation,
        $control_number,
        $location,
        $source_val,
        $category,
        $team,
        $technology,
        $owner,
        $assessment,
        $notes,
        0,                      // project_id
        $uid,                   // submitted_by
        false,                  // submission_date
        $additional_stakeholders,
        $risk_catalog_mapping,
        $threat_catalog_mapping,
        $template_group_id,
        true,                   // subject_order
        $related_teams,
        0,                      // prefix_id (auto-generated from center)
        $risk_mode,
        $calculation_method,
        (int) $source_risk['id'] // duplicated_from_risk_id
    );
    if (!$new_internal) {
        throw new RuntimeException('submit_risk() failed to create the duplicated risk.');
    }
    $new_internal = (int) $new_internal;
    $new_display = risk_get_display_id($new_internal);

    // 2) Inherent assessment: copy from source through the existing scoring service.
    $scoring_args = risk_duplicate_build_scoring_args(is_array($source_scoring) ? $source_scoring : []);
    submit_risk_scoring($new_internal, ...$scoring_args);

    // 3) Current/Target assessment handling.
    $copy_current = ($input['current_assessment'] ?? 'reset') === 'copy';
    $copy_target = ($input['target_assessment'] ?? 'reset') === 'copy';
    $controls_scope = (string) ($input['controls'] ?? RISK_DUPLICATE_CTL_CURRENT_TARGET);

    $li_sets = [];
    $li_params = [];
    if ($copy_current && is_array($source_scoring)) {
        $li_sets[] = 'current_likelihood = :current_likelihood';
        $li_params[':current_likelihood'] = (int) ($source_scoring['current_likelihood'] ?? 0) ?: null;
        $li_sets[] = 'current_impact = :current_impact';
        $li_params[':current_impact'] = (int) ($source_scoring['current_impact'] ?? 0) ?: null;
    }
    if ($copy_target && is_array($source_scoring)) {
        $li_sets[] = 'target_likelihood = :target_likelihood';
        $li_params[':target_likelihood'] = (int) ($source_scoring['target_likelihood'] ?? 0) ?: null;
        $li_sets[] = 'target_impact = :target_impact';
        $li_params[':target_impact'] = (int) ($source_scoring['target_impact'] ?? 0) ?: null;
    }
    if ($li_sets !== []) {
        $sql = 'UPDATE risk_scoring SET ' . implode(', ', $li_sets) . ' WHERE id = :id';
        $li_params[':id'] = $new_internal;
        $stmt = $db->prepare($sql);
        foreach ($li_params as $key => $value) {
            $stmt->bindValue($key, $value, $value === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        }
        $stmt->execute();
    }

    // 4) Control relationships (master control records are never duplicated).
    if ($controls_scope !== RISK_DUPLICATE_CTL_NONE) {
        risk_duplicate_copy_controls((int) $source_risk['id'], $new_internal, $controls_scope, $db);
    }

    // 5) Recompute scores consistently with the existing CE/LI engine.
    if ($copy_current || $copy_target) {
        $is_li = risk_calculation_method_is_li_based($new_internal);
        if ($is_li) {
            if (!function_exists('risk_calculation_refresh_after_li_update')) {
                require_once realpath(__DIR__ . '/risk_calculation.php');
            }
            risk_calculation_refresh_after_li_update($new_display);
        } elseif (function_exists('persist_risk_scores_from_ce')) {
            require_once realpath(__DIR__ . '/ce_risk_scoring.php');
            persist_risk_scores_from_ce($new_display);
        }
    }

    // 6) Risk version finalize (matches management/index.php create flow).
    if (function_exists('risk_version_submit_finalize_create')) {
        risk_version_submit_finalize_create($new_internal, $uid);
    }

    // 7) Assets + asset groups.
    $assets_asset_groups = $input['assets_asset_groups'] ?? [];
    if (!empty($assets_asset_groups) && is_array($assets_asset_groups) && function_exists('process_selected_assets_asset_groups_of_type')) {
        process_selected_assets_asset_groups_of_type($new_internal, $assets_asset_groups, 'risk');
    }

    // 8) Tags.
    $tags = $input['tags'] ?? [];
    if (is_array($tags) && function_exists('updateTagsOfType')) {
        updateTagsOfType($new_internal, 'risk', $tags);
    }

    // 9) Duplicate trace timestamp.
    if (field_exists_in_table('duplicated_at', 'risks')) {
        $stmt = $db->prepare('UPDATE risks SET duplicated_at = NOW() WHERE id = :id');
        $stmt->bindValue(':id', $new_internal, PDO::PARAM_INT);
        $stmt->execute();
    }

    // 10) Audit trail.
    $source_code = (string) ($source_risk['risk_code'] ?? $source_risk['id']);
    $new_code = (string) get_risk_code($new_internal);
    if ($new_code === '') {
        $new_code = (string) $new_display;
    }
    $username = isset($_SESSION['user']) ? (string) $_SESSION['user'] : (string) $uid;

    $message = sprintf(
        "Risk ID \"%s\" was duplicated from source risk \"%s\" by username \"%s\".\nSource Risk ID => %s\nSource Risk Code => %s\nNew Risk ID => %s\nNew Risk Code => %s",
        $new_code,
        $source_code,
        $username,
        (int) $source_risk['id'],
        $source_code,
        $new_display,
        $new_code
    );
    if (function_exists('write_log')) {
        write_log($new_display, $uid, $message, 'risk');
        // Read-only audit entry on the source risk (source data untouched).
        write_log((int) $source_risk['id'], $uid, 'Risk duplicated to "' . $new_code . '" by username "' . $username . '".', 'risk');
    }

    return [
        'success' => true,
        'risk_id' => $new_display,
        'risk_code' => $new_code,
        'message' => 'Risk duplicated successfully.',
    ];
}

/**
 * Copy risk→control relationships for a new risk.
 *
 * Only relationship rows are created; the framework_controls master records are
 * never duplicated. Each relationship gets a fresh auto-increment primary key.
 *
 * @param array<string, mixed> $controls
 */
function risk_duplicate_copy_controls(int $source_risk_id, int $new_risk_id, string $scope, $db): void
{
    $controls = risk_duplicate_fetch_controls($source_risk_id);
    $copy_current = in_array($scope, [RISK_DUPLICATE_CTL_CURRENT, RISK_DUPLICATE_CTL_CURRENT_TARGET], true);
    $copy_target = $scope === RISK_DUPLICATE_CTL_CURRENT_TARGET;

    // Primary CE relationship table used by the scoring engine.
    if ($controls['effectiveness'] !== [] && table_exists('risk_control_effectiveness')) {
        $skip = ['id'];
        $cols = risk_duplicate_common_columns('risk_control_effectiveness', $skip);
        if ($cols !== []) {
            $insert_cols = implode(', ', array_map(static fn ($c) => '`' . $c . '`', $cols));
            $placeholders = implode(', ', array_map(static fn ($c) => ':' . $c, $cols));
            $stmt = $db->prepare("INSERT INTO risk_control_effectiveness ({$insert_cols}) VALUES ({$placeholders})");
            foreach ($controls['effectiveness'] as $row) {
                $status = (string) ($row['status'] ?? 'current');
                if ($status === 'planned' && !$copy_target) {
                    continue;
                }
                if ($status !== 'planned' && !$copy_current) {
                    continue;
                }
                foreach ($cols as $col) {
                    if ($col === 'risk_id') {
                        $stmt->bindValue(':' . $col, $new_risk_id, PDO::PARAM_INT);
                    } elseif (in_array($col, ['source_proposal_id', 'cm_risk_control_assessment_id', 'sync_hash'], true)) {
                        $stmt->bindValue(':' . $col, null, PDO::PARAM_NULL);
                    } else {
                        $val = $row[$col] ?? null;
                        $stmt->bindValue(':' . $col, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
                    }
                }
                $stmt->execute();
            }
        }
    }

    // Legacy catalog relationship table.
    if ($controls['risk_controls'] !== [] && table_exists('risk_controls')) {
        $skip = ['id', 'created_at', 'updated_at'];
        $cols = risk_duplicate_common_columns('risk_controls', $skip);
        if ($cols !== []) {
            $insert_cols = implode(', ', array_map(static fn ($c) => '`' . $c . '`', $cols));
            $placeholders = implode(', ', array_map(static fn ($c) => ':' . $c, $cols));
            $stmt = $db->prepare("INSERT INTO risk_controls ({$insert_cols}) VALUES ({$placeholders})");
            foreach ($controls['risk_controls'] as $row) {
                $phase = (string) ($row['phase'] ?? 'current');
                if ($phase === 'target' && !$copy_target) {
                    continue;
                }
                if ($phase !== 'target' && !$copy_current) {
                    continue;
                }
                foreach ($cols as $col) {
                    if ($col === 'risk_id') {
                        $stmt->bindValue(':' . $col, $new_risk_id, PDO::PARAM_INT);
                    } else {
                        $val = $row[$col] ?? null;
                        $stmt->bindValue(':' . $col, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
                    }
                }
                $stmt->execute();
            }
        }
    }

    // P5 hybrid relationship table.
    if ($controls['ce_risk_controls'] !== [] && table_exists('ce_risk_controls')) {
        $skip = ['id', 'created_at'];
        $cols = risk_duplicate_common_columns('ce_risk_controls', $skip);
        if ($cols !== []) {
            $insert_cols = implode(', ', array_map(static fn ($c) => '`' . $c . '`', $cols));
            $placeholders = implode(', ', array_map(static fn ($c) => ':' . $c, $cols));
            $stmt = $db->prepare("INSERT INTO ce_risk_controls ({$insert_cols}) VALUES ({$placeholders})");
            foreach ($controls['ce_risk_controls'] as $row) {
                $phase = (string) ($row['phase'] ?? 'current');
                if ($phase === 'target' && !$copy_target) {
                    continue;
                }
                if ($phase !== 'target' && !$copy_current) {
                    continue;
                }
                foreach ($cols as $col) {
                    if ($col === 'risk_id') {
                        $stmt->bindValue(':' . $col, $new_risk_id, PDO::PARAM_INT);
                    } else {
                        $val = $row[$col] ?? null;
                        $stmt->bindValue(':' . $col, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
                    }
                }
                $stmt->execute();
            }
        }
    }
}

/**
 * Column list for a table that actually exist (schema-safe copies).
 *
 * @param list<string> $skip
 * @return list<string>
 */
function risk_duplicate_common_columns(string $table, array $skip = []): array
{
    $db = db_open();
    $stmt = $db->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = :schema AND TABLE_NAME = :table');
    $stmt->bindValue(':schema', DB_DATABASE, PDO::PARAM_STR);
    $stmt->bindValue(':table', $table, PDO::PARAM_STR);
    $stmt->execute();
    $cols = $stmt->fetchAll(PDO::FETCH_COLUMN);
    db_close($db);

    $skip = array_flip($skip);

    return array_values(array_filter($cols, static fn ($c) => !isset($skip[$c])));
}