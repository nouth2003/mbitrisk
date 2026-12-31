<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once realpath(__DIR__ . '/ce_control_normalization.php');
require_once realpath(__DIR__ . '/risk_version_wrapper.php');

/**
 * Normalize control name for duplicate detection (lowercase, trim, strip special chars).
 */
function control_quick_create_normalize_name(string $name): string
{
    $name = ce_p3_normalize_control_name($name);
    if ($name === '') {
        return '';
    }
    $name = preg_replace('/[^a-z0-9\s]/u', '', $name) ?? '';

    return trim(preg_replace('/\s+/u', ' ', $name) ?? '');
}

/**
 * RBAC: allow catalog quick-create from mitigation flow.
 */
function control_quick_create_user_can(?int $user_id = null): bool
{
    $uid = $user_id ?? (int) ($_SESSION['uid'] ?? 0);
    if ($uid <= 0) {
        return false;
    }

    if (function_exists('api_rbac_can') && api_rbac_can('add_new_controls')) {
        return true;
    }
    if (!empty($_SESSION['add_new_controls'])) {
        return true;
    }
    if (function_exists('rbac_user_has_role_slug')) {
        foreach (['GLOBAL_ADMIN', 'ADMIN', 'RISK_COORDINATOR'] as $role) {
            if (rbac_user_has_role_slug($uid, $role)) {
                return true;
            }
        }
    }

    return false;
}

/**
 * Exact duplicate by normalized name.
 *
 * @return array{id:int,name:string,design_effectiveness:float|null}|null
 */
function control_quick_create_find_exact_duplicate(string $name): ?array
{
    $normalized = control_quick_create_normalize_name($name);
    if ($normalized === '' || !table_exists('framework_controls')) {
        return null;
    }

    $db = db_open();
    $has_de = function_exists('field_exists_in_table')
        && field_exists_in_table('ce_design_percent', 'framework_controls');
    $sql = $has_de
        ? 'SELECT id, short_name, long_name, ce_design_percent FROM framework_controls WHERE deleted = 0'
        : 'SELECT id, short_name, long_name FROM framework_controls WHERE deleted = 0';
    $stmt = $db->prepare($sql);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    foreach ($rows as $row) {
        $short = control_quick_create_normalize_name((string) ($row['short_name'] ?? ''));
        $long = control_quick_create_normalize_name((string) ($row['long_name'] ?? ''));
        if ($short === $normalized || ($long !== '' && $long === $normalized)) {
            $de = null;
            if ($has_de && isset($row['ce_design_percent']) && $row['ce_design_percent'] !== null && $row['ce_design_percent'] !== '') {
                $de = max(0.0, min(1.0, (float) $row['ce_design_percent']));
            }

            return [
                'id' => (int) $row['id'],
                'name' => (string) ($row['short_name'] ?: $row['long_name']),
                'design_effectiveness' => $de,
            ];
        }
    }

    return null;
}

/**
 * Similar controls for typeahead (normalized substring match).
 *
 * @return list<array{id:int,name:string,design_effectiveness:float|null}>
 */
function control_quick_create_search_similar(string $query, int $limit = 8): array
{
    $needle = control_quick_create_normalize_name($query);
    if (strlen($needle) < 2 || !table_exists('framework_controls')) {
        return [];
    }

    $db = db_open();
    $has_de = function_exists('field_exists_in_table')
        && field_exists_in_table('ce_design_percent', 'framework_controls');
    $sql = $has_de
        ? 'SELECT id, short_name, long_name, ce_design_percent FROM framework_controls WHERE deleted = 0 ORDER BY short_name ASC LIMIT 500'
        : 'SELECT id, short_name, long_name FROM framework_controls WHERE deleted = 0 ORDER BY short_name ASC LIMIT 500';
    $stmt = $db->prepare($sql);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    $out = [];
    foreach ($rows as $row) {
        $label = (string) ($row['short_name'] ?: $row['long_name']);
        $short = control_quick_create_normalize_name((string) ($row['short_name'] ?? ''));
        $long = control_quick_create_normalize_name((string) ($row['long_name'] ?? ''));
        if ($short === '' && $long === '') {
            continue;
        }
        if (strpos($short, $needle) === false && ($long === '' || strpos($long, $needle) === false)) {
            continue;
        }
        $de = null;
        if ($has_de && isset($row['ce_design_percent']) && $row['ce_design_percent'] !== null && $row['ce_design_percent'] !== '') {
            $de = max(0.0, min(1.0, (float) $row['ce_design_percent']));
        }
        $out[] = [
            'id' => (int) $row['id'],
            'name' => $label,
            'design_effectiveness' => $de,
        ];
        if (count($out) >= $limit) {
            break;
        }
    }

    return $out;
}

/**
 * Create catalog control only (no CE rows on risk).
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function control_quick_create_execute(array $input): array
{
    global $lang;

    if (!control_quick_create_user_can()) {
        return [
            'success' => false,
            'error' => 'forbidden',
            'message' => $lang['ControlQuickCreateForbidden'] ?? 'You do not have permission to create controls.',
        ];
    }

    if (!function_exists('control_lifecycle_enabled')) {
        require_once realpath(__DIR__ . '/control_lifecycle.php');
    }
    if (control_lifecycle_enabled()) {
        return control_lifecycle_quick_create($input);
    }

    $name = trim((string) ($input['name'] ?? ''));
    if ($name === '') {
        return [
            'success' => false,
            'error' => 'validation',
            'message' => $lang['TheControlNameCannotBeEmpty'] ?? 'Control name is required.',
        ];
    }

    $de_raw = $input['design_effectiveness'] ?? null;
    if ($de_raw === null || $de_raw === '' || !is_numeric($de_raw)) {
        return [
            'success' => false,
            'error' => 'validation',
            'message' => $lang['DesignEffectivenessRequired'] ?? 'Design Effectiveness (DE) is required.',
        ];
    }
    $de = (float) $de_raw;
    if ($de > 1.0 && $de <= 100.0) {
        $de = $de / 100.0;
    }
    if ($de < 0.0 || $de > 1.0) {
        return [
            'success' => false,
            'error' => 'validation',
            'message' => $lang['DesignEffectivenessInvalid'] ?? 'Design Effectiveness must be between 0 and 1.',
        ];
    }

    $owner = (int) ($input['control_owner'] ?? 0);
    $force = !empty($input['force_create']) || !empty($input['create_anyway']);

    if (!$force) {
        $dup = control_quick_create_find_exact_duplicate($name);
        if ($dup !== null) {
            $suggestions = control_quick_create_search_similar($name, 5);
            if ($suggestions === []) {
                $suggestions = [$dup];
            }

            return [
                'success' => false,
                'error' => 'duplicate',
                'message' => $lang['ControlQuickCreateDuplicate'] ?? 'A control with a similar name already exists.',
                'suggestions' => $suggestions,
            ];
        }
    }

    // Race-safe: re-check immediately before insert.
    $dup = control_quick_create_find_exact_duplicate($name);
    if ($dup !== null && !$force) {
        return [
            'success' => false,
            'error' => 'duplicate',
            'suggestions' => [$dup],
        ];
    }

    $uid = (int) ($_SESSION['uid'] ?? 0);
    $description = $name;
    $id = ce_p3_create_definition([
        'short_name' => $name,
        'name' => $name,
        'description' => $description,
        'design_effectiveness' => $de,
        'control_owner' => $owner > 0 ? $owner : 0,
    ]);

    if ($id <= 0) {
        return [
            'success' => false,
            'error' => 'create_failed',
            'message' => $lang['ControlQuickCreateFailed'] ?? 'Could not create control.',
        ];
    }

    if (function_exists('write_log')) {
        $user = (string) ($_SESSION['user'] ?? '');
        write_log($id + 1000, $uid, 'Quick-created control "' . $name . '" by "' . $user . '" (mitigation flow).', 'control');
    }

    return [
        'success' => true,
        'control' => [
            'id' => $id,
            'name' => $name,
            'design_effectiveness' => $de,
        ],
    ];
}

/**
 * Inline actions below mitigation control multiselect.
 */
function control_quick_create_render_inline_actions(string $link_context = 'current'): void
{
    global $lang, $escaper;

    static $modal_emitted = false;

    $can = control_quick_create_user_can();
    $ctx = $link_context === 'planned' ? 'planned' : 'current';
    $btn_label = $lang['ControlQuickCreateButtonCompact'] ?? '+';
    $disabled_attr = $can ? '' : ' disabled';
    $title = $can
        ? ($lang['ControlQuickCreateButtonTitle'] ?? 'Create a new control without leaving this page')
        : ($lang['ControlQuickCreateForbidden'] ?? 'You do not have permission to create controls.');

    echo "
        <div class='ce-quick-create-action'>
            <button type='button' class='btn btn-outline-primary btn-quick-create-control ce-quick-create-btn-compact'
            data-link-context='" . $escaper->escapeHtml($ctx) . "'{$disabled_attr}
            title='" . $escaper->escapeHtml($title) . "'
            aria-label='" . $escaper->escapeHtml($lang['ControlQuickCreateButton'] ?? '+ Create new control') . "'>
                " . $escaper->escapeHtml($btn_label) . "
            </button>
        </div>
    ";

    if (!$modal_emitted) {
        control_quick_create_render_modal_once();
        $modal_emitted = true;
    }
}

/**
 * Lean quick-create modal (once per page).
 */
function control_quick_create_render_modal_once(): void
{
    global $lang, $escaper;

    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    $de_label = $lang['DesignEffectiveness'] ?? 'Design Effectiveness (DE)';
    $de_optional = false;
    if (!function_exists('control_lifecycle_enabled')) {
        require_once realpath(__DIR__ . '/control_lifecycle.php');
    }
    if (control_lifecycle_enabled()) {
        $de_optional = true;
    }
    $de_req_mark = $de_optional ? '' : "<span class='required'>*</span>";
    $de_req_attr = $de_optional ? '' : ' required';
    $de_optional_note = $de_optional
        ? (" <span class='text-muted small'>" . $escaper->escapeHtml($lang['ControlLifecycleDeOptional'] ?? 'Optional — complete in Governance later') . '</span>')
        : '';
    $name_label = $lang['ControlShortName'] ?? 'Control Name';
    $owner_label = $lang['ControlOwner'] ?? 'Control Owner';
    $status_label = $lang['ControlStatus'] ?? 'Control Status';
    $current_label = $lang['ControlQuickCreateStatusCurrent'] ?? 'Current';
    $planned_label = $lang['ControlQuickCreateStatusPlanned'] ?? 'Planned';
    $create_label = $lang['Create'] ?? 'Create';
    $cancel_label = $lang['Cancel'] ?? 'Cancel';
    $dup_title = $lang['ControlQuickCreateSimilarFound'] ?? 'Similar controls found:';
    $use_existing = $lang['ControlQuickCreateUseExisting'] ?? 'Use Existing';
    $create_anyway = $lang['ControlQuickCreateAnyway'] ?? 'Create Anyway';

    $owner_dropdown = create_dropdown(
        'enabled_users',
        null,
        'quick_control_owner',
        true,
        false,
        true,
        "id='quick_control_owner' class='form-select'",
        $escaper->escapeHtml($lang['Unassigned'] ?? 'Unassigned')
    );

    echo "
    <div class='modal fade' id='ceQuickCreateControlModal' tabindex='-1' aria-hidden='true'>
        <div class='modal-dialog modal-dialog-centered'>
            <div class='modal-content'>
                <form id='ce-quick-create-control-form' autocomplete='off' novalidate>
                    <div class='modal-header'>
                        <h5 class='modal-title'>" . $escaper->escapeHtml($lang['ControlQuickCreateTitle'] ?? 'Quick Create Control') . "</h5>
                        <button type='button' class='btn-close' data-bs-dismiss='modal' aria-label='Close'></button>
                    </div>
                    <div class='modal-body'>
                        <div class='alert alert-danger d-none ce-quick-create-error' role='alert'></div>
                        <div class='form-group mb-3'>
                            <label for='quick_control_name'>" . $escaper->escapeHtml($name_label) . "<span class='required'>*</span></label>
                            <input type='text' class='form-control' id='quick_control_name' name='name' maxlength='100' required />
                        </div>
                        <div class='alert alert-warning d-none ce-quick-create-dup' id='ceQuickCreateDupSuggestions'>
                            <div class='fw-semibold mb-1'>" . $escaper->escapeHtml($dup_title) . "</div>
                            <ul class='mb-2 ps-3 ce-quick-create-dup-list'></ul>
                            <div class='d-flex flex-wrap gap-2'>
                                <button type='button' class='btn btn-sm btn-secondary ce-quick-create-use-existing'>" . $escaper->escapeHtml($use_existing) . "</button>
                                <button type='button' class='btn btn-sm btn-outline-warning ce-quick-create-anyway'>" . $escaper->escapeHtml($create_anyway) . "</button>
                            </div>
                        </div>
                        <div class='form-group mb-3 de-hybrid' id='quick_de_hybrid_group' data-de-context='quick' data-de-optional='" . ($de_optional ? '1' : '0') . "'>
                            <label for='quick_de_slider'>" . $escaper->escapeHtml($de_label) . $de_req_mark . $de_optional_note . "</label>
                            <input type='range' id='quick_de_slider' class='form-range de-slider-input' min='0' max='1' step='0.01' value='0.50' />
                            <div class='d-flex align-items-center gap-2 mt-2'>
                                <input type='number' id='quick_de_input' name='design_effectiveness' class='form-control de-numeric-input' min='0' max='1' step='0.01' value='0.50'{$de_req_attr} style='max-width:140px' />
                                <span class='text-muted' id='quick_de_percent'>50%</span>
                            </div>
                        </div>
                        <div class='form-group mb-3'>
                            <label for='quick_control_owner'>" . $escaper->escapeHtml($owner_label) . "</label>
                            {$owner_dropdown}
                        </div>
                        <div class='form-group mb-0'>
                            <label class='d-block mb-1'>" . $escaper->escapeHtml($status_label) . "</label>
                            <div class='form-check form-check-inline'>
                                <input class='form-check-input' type='radio' name='link_context' id='quick_link_current' value='current' checked />
                                <label class='form-check-label' for='quick_link_current'>" . $escaper->escapeHtml($current_label) . "</label>
                            </div>
                            <div class='form-check form-check-inline'>
                                <input class='form-check-input' type='radio' name='link_context' id='quick_link_planned' value='planned' />
                                <label class='form-check-label' for='quick_link_planned'>" . $escaper->escapeHtml($planned_label) . "</label>
                            </div>
                        </div>
                        <input type='hidden' name='force_create' id='quick_force_create' value='0' />
                    </div>
                    <div class='modal-footer'>
                        <button type='button' class='btn btn-secondary' data-bs-dismiss='modal'>" . $escaper->escapeHtml($cancel_label) . "</button>
                        <button type='button' class='btn btn-submit' id='ce-quick-create-submit'>" . $escaper->escapeHtml($create_label) . "</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    ";
}

/**
 * GET /api/controls/search?query=
 */
function controlQuickCreateSearchResponse(): void
{
    if (!control_quick_create_user_can()) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'forbidden']);
        exit;
    }

    $query = trim((string) ($_GET['query'] ?? ''));
    $suggestions = control_quick_create_search_similar($query, 8);
    echo json_encode(['success' => true, 'suggestions' => $suggestions]);
    exit;
}

/**
 * POST /api/controls/quick_create
 */
function controlQuickCreateResponse(): void
{
    header('Content-Type: application/json; charset=utf-8');

    if (!control_quick_create_user_can()) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'forbidden']);
        exit;
    }

    $raw = file_get_contents('php://input');
    $body = json_decode($raw !== false ? $raw : '', true);
    if (!is_array($body)) {
        $body = $_POST;
    }

    try {
        $result = with_risk_version_flush(static function () use ($body) {
            return control_quick_create_execute($body);
        });
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'server_error', 'message' => $e->getMessage()]);
        exit;
    }

    if (($result['success'] ?? false) === true) {
        http_response_code(200);
    } elseif (($result['error'] ?? '') === 'duplicate') {
        http_response_code(409);
    } elseif (($result['error'] ?? '') === 'validation') {
        http_response_code(400);
    } elseif (($result['error'] ?? '') === 'forbidden') {
        http_response_code(403);
    } else {
        http_response_code(500);
    }

    echo json_encode($result);
    exit;
}
