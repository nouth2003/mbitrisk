<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once __DIR__ . '/ce_control_library_db.php';
require_once __DIR__ . '/ce_risk_controls_engine.php';
require_once __DIR__ . '/ce_p5_learning.php';

/**
 * GET/POST /api/control-library
 */
function api_v2_control_library()
{
    global $lang, $escaper;

    api_rbac_require('governance', $escaper->escapeHtml($lang['NoPermissionForGovernance'] ?? 'Governance permission required'));

    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

    if ($method === 'GET') {
        $framework = get_param('GET', 'framework', null);
        $domain = get_param('GET', 'domain', null);
        $status = get_param('GET', 'status', 'active');
        $data = get_control_library(
            $framework === '' ? null : $framework,
            $domain === '' ? null : $domain,
            $status === '' ? null : $status
        );

        return json_response(200, get_alert(true), ['controls' => $data]);
    }

    if ($method === 'POST') {
        $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
        $id = create_control($body);
        if ($id <= 0) {
            return json_response(400, 'Unable to create control.', []);
        }
        ce_p5_audit_log('control_library_create', ['id' => $id, 'control_id' => $body['control_id'] ?? '']);

        return json_response(201, get_alert(true), ['id' => $id]);
    }

    if ($method === 'PUT' || $method === 'PATCH') {
        $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
        $id = (int) ($body['id'] ?? get_param('GET', 'id', 0));
        if ($id <= 0 || !update_control($id, $body)) {
            return json_response(400, 'Unable to update control.', []);
        }
        ce_p5_audit_log('control_library_update', ['id' => $id]);

        return json_response(200, get_alert(true), ['id' => $id]);
    }

    if ($method === 'DELETE') {
        $id = (int) get_param('GET', 'id', 0);
        if ($id <= 0 || !delete_control($id)) {
            return json_response(400, 'Unable to delete control.', []);
        }
        ce_p5_audit_log('control_library_delete', ['id' => $id]);

        return json_response(200, get_alert(true), []);
    }

    return json_response(405, 'Method not allowed.', []);
}

/**
 * GET/POST /api/risk-controls
 */
function api_v2_risk_controls()
{
    global $lang, $escaper;

    $display_id = (int) get_param('GET', 'risk_id', 0);
    if ($display_id <= 0) {
        $display_id = (int) get_param('POST', 'risk_id', 0);
    }
    if ($display_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter'] ?? 'risk_id required'), []);
    }

    api_guard_risk_mitigation_tab($display_id);
    $internal = get_internal_risk_id($display_id);
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

    if ($method === 'GET') {
        $phase = (string) get_param('GET', 'phase', 'current');
        $current = get_risk_controls($internal, 'current', true);
        $target_only = get_risk_controls($internal, 'target', true);
        if (!function_exists('compute_ce_pipeline_stages')) {
            require_once __DIR__ . '/ce_pipeline.php';
        }
        $stages = compute_ce_pipeline_stages($current, $target_only);

        return json_response(200, get_alert(true), [
            'risk_id' => $display_id,
            'current' => $current,
            'target' => $target_only,
            'ce_current' => [
                'L' => (float) $stages['CE_L_current'],
                'I' => (float) $stages['CE_I_current'],
            ],
            'ce_target' => [
                'L' => (float) $stages['CE_L_target'],
                'I' => (float) $stages['CE_I_target'],
            ],
            'CE_L_current' => (float) $stages['CE_L_current'],
            'CE_I_current' => (float) $stages['CE_I_current'],
            'CE_L_target' => (float) $stages['CE_L_target'],
            'CE_I_target' => (float) $stages['CE_I_target'],
            'ce_pipeline_version' => CE_PIPELINE_VERSION,
        ]);
    }

    if ($method === 'POST') {
        $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
        $body['phase'] = (string) ($body['phase'] ?? 'current');
        $row_id = ce_p5_upsert_risk_control($internal, $body);
        if ($row_id <= 0) {
            return json_response(400, 'Unable to save risk control mapping.', []);
        }
        if (function_exists('persist_risk_scores_from_ce')) {
            persist_risk_scores_from_ce($display_id);
        }
        if (function_exists('risk_version_submit_flush_queued_syncs')) {
            require_once realpath(__DIR__ . '/risk_version_submit.php');
            risk_version_submit_flush_queued_syncs();
        }
        ce_p5_audit_log('risk_control_upsert', ['risk_id' => $display_id, 'control_id' => $body['control_id'] ?? '']);

        return json_response(200, get_alert(true), ['id' => $row_id]);
    }

    if ($method === 'DELETE') {
        $ref = (string) get_param('GET', 'control_id', '');
        $phase = (string) get_param('GET', 'phase', 'current');
        if ($ref === '' || !ce_p5_delete_risk_control($internal, $ref, $phase)) {
            return json_response(400, 'Unable to delete mapping.', []);
        }
        if (function_exists('persist_risk_scores_from_ce')) {
            persist_risk_scores_from_ce($display_id);
        }
        if (function_exists('risk_version_submit_flush_queued_syncs')) {
            require_once realpath(__DIR__ . '/risk_version_submit.php');
            risk_version_submit_flush_queued_syncs();
        }

        return json_response(200, get_alert(true), []);
    }

    return json_response(405, 'Method not allowed.', []);
}

/**
 * GET /api/control-learning
 */
function api_v2_control_learning()
{
    global $lang, $escaper;

    api_rbac_require('governance', $escaper->escapeHtml($lang['NoPermissionForGovernance'] ?? 'Governance permission required'));

    $ref = (string) get_param('GET', 'control_id', '');
    if ($ref !== '') {
        $learned = ce_p5_learned_effectiveness($ref);
        $samples = [];
        if (table_exists('ce_control_learning')) {
            $db = db_open();
            $stmt = $db->prepare('SELECT * FROM ce_control_learning WHERE control_id = :cid ORDER BY recorded_at DESC LIMIT 50');
            $stmt->execute([':cid' => $ref]);
            $samples = $stmt->fetchAll(PDO::FETCH_ASSOC);
            db_close($db);
        }

        return json_response(200, get_alert(true), ['control_id' => $ref, 'learned' => $learned, 'samples' => $samples]);
    }

    return json_response(200, get_alert(true), [
        'top_controls' => ce_p5_learning_dashboard_top(15),
    ]);
}

/**
 * POST /api/what-if-simulate
 */
function api_v2_what_if_simulate()
{
    global $lang, $escaper;

    $display_id = (int) get_param('POST', 'risk_id', 0);
    if ($display_id <= 0) {
        $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
        $display_id = (int) ($body['risk_id'] ?? 0);
    }
    if ($display_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter'] ?? 'risk_id required'), []);
    }

    api_guard_risk_mitigation_tab($display_id);
    $internal = get_internal_risk_id($display_id);
    $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
    $mutation = (array) ($body['mutation'] ?? $body);

    $scores = get_risk_scores($display_id);
    if ($scores === false) {
        return json_response(400, 'Invalid risk.', []);
    }

    $classicL = (int) ($scores['inherent']['L'] ?? 0);
    $classicI = (int) ($scores['inherent']['I'] ?? 0);
    $current = get_risk_controls($internal, 'current', true);
    $target = get_risk_controls($internal, 'target', true);

    $result = ce_p5_what_if_simulate($classicL, $classicI, $current, $target, $mutation);
    ce_p5_audit_log('what_if_simulate', ['risk_id' => $display_id, 'mutation' => $mutation]);

    return json_response(200, get_alert(true), $result);
}

/**
 * P3 — GET/POST /api/control-definitions
 * Semantic facade over framework_controls (global DE).
 */
function api_v2_control_definitions()
{
    global $lang, $escaper;

    if (!function_exists('ce_p3_list_definitions')) {
        require_once __DIR__ . '/ce_control_normalization.php';
    }

    api_rbac_require('governance', $escaper->escapeHtml($lang['NoPermissionForGovernance'] ?? 'Governance permission required'));

    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

    if ($method === 'GET') {
        $status = get_param('GET', 'status', 'active');
        $limit = (int) get_param('GET', 'limit', 500);
        $data = ce_p3_list_definitions($status === '' ? null : (string) $status, $limit);

        return json_response(200, get_alert(true), ['definitions' => $data]);
    }

    if ($method === 'POST') {
        $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
        $name = trim((string) ($body['name'] ?? $body['short_name'] ?? ''));
        if ($name === '') {
            return json_response(400, 'name required', []);
        }
        $resolved = ce_p3_resolve_definition_by_name($name, $body);
        if ((int) ($resolved['id'] ?? 0) <= 0) {
            return json_response(400, 'Unable to create control definition.', []);
        }
        if (!empty($resolved['reused'])) {
            $de = null;
            if (isset($body['design_effectiveness']) && is_numeric($body['design_effectiveness'])) {
                $de = (float) $body['design_effectiveness'];
            } elseif (isset($body['de']) && is_numeric($body['de'])) {
                $de = (float) $body['de'];
            }
            if ($de !== null) {
                $apply = ce_p3_apply_definition_de((int) $resolved['id'], $de, null, null, false);
                $resolved['de_conflict'] = $apply['conflict'];
                $resolved['de_warning'] = $apply['warning'];
            }
        }

        return json_response(
            !empty($resolved['created']) ? 201 : 200,
            get_alert(true),
            $resolved
        );
    }

    return json_response(405, 'Method not allowed.', []);
}

/**
 * P3.2 — GET /api/control-definitions/{id}/reuse-count
 *
 * Read-only governance helper: number of risks using this control definition.
 * SSOT: risk_control_effectiveness(control_id, risk_id).
 */
function api_v2_control_definition_reuse_count()
{
    global $lang, $escaper;

    api_rbac_require('governance', $escaper->escapeHtml($lang['NoPermissionForGovernance'] ?? 'Governance permission required'));

    $id = (int) get_param('GET', 'id', 0);
    // Leaf path param /control-definitions/{id}/reuse-count
    if ($id <= 0 && class_exists(\Leaf\Router::class)) {
        try {
            $route = \Leaf\Router::getRoute();
            $params = $route['params'] ?? [];
            if (is_array($params) && $params !== []) {
                if (isset($params['id'])) {
                    $id = (int) $params['id'];
                } else {
                    $first = reset($params);
                    if (is_numeric($first)) {
                        $id = (int) $first;
                    }
                }
            }
        } catch (Throwable $e) {
            // ignore
        }
    }
    if ($id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter'] ?? 'id required'), []);
    }

    if (!function_exists('table_exists') || !table_exists('risk_control_effectiveness')) {
        return json_response(200, get_alert(true), [
            'control_definition_id' => $id,
            'reuse_count' => 0,
        ]);
    }

    $db = db_open();
    $stmt = $db->prepare('SELECT COUNT(DISTINCT rce.risk_id) AS reuse_count FROM risk_control_effectiveness rce INNER JOIN risks r ON r.id = rce.risk_id WHERE rce.control_id = :id');
    $stmt->bindValue(':id', $id, PDO::PARAM_INT);
    $stmt->execute();
    $reuse = (int) ($stmt->fetchColumn() ?: 0);
    db_close($db);

    return json_response(200, get_alert(true), [
        'control_definition_id' => $id,
        'reuse_count' => $reuse,
    ]);
}

/**
 * P3 — GET /api/risk/{id}/controls (instances with definition + computed CE)
 */
function api_v2_risk_control_instances()
{
    global $lang, $escaper;

    if (!function_exists('ce_p3_list_instances_for_risk')) {
        require_once __DIR__ . '/ce_control_normalization.php';
    }

    $display_id = (int) get_param('GET', 'risk_id', 0);
    if ($display_id <= 0) {
        $display_id = (int) get_param('GET', 'id', 0);
    }
    // Leaf path param /risk/{id}/controls
    if ($display_id <= 0 && class_exists(\Leaf\Router::class)) {
        try {
            $route = \Leaf\Router::getRoute();
            $params = $route['params'] ?? [];
            if (is_array($params) && $params !== []) {
                // Named {id} may arrive as ['id' => '123'] or positional [0 => '123']
                if (isset($params['id'])) {
                    $display_id = (int) $params['id'];
                } else {
                    $first = reset($params);
                    if (is_numeric($first)) {
                        $display_id = (int) $first;
                    }
                }
            }
        } catch (Throwable $e) {
            // ignore
        }
    }
    if ($display_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter'] ?? 'risk_id required'), []);
    }

    api_guard_risk_mitigation_tab($display_id);

    if (!function_exists('get_internal_risk_id')) {
        require_once __DIR__ . '/ce_risk_scoring.php';
    }
    $internal = get_internal_risk_id($display_id);
    $status = get_param('GET', 'status', null);
    $status = ($status === 'current' || $status === 'planned') ? $status : null;
    $instances = ce_p3_list_instances_for_risk($internal, $status);

    return json_response(200, get_alert(true), [
        'risk_id' => $display_id,
        'instances' => $instances,
    ]);
}

/**
 * P3 — GET /api/control-definitions/reuse-analytics
 */
function api_v2_control_reuse_analytics()
{
    global $lang, $escaper;

    if (!function_exists('ce_p3_analytics_control_reuse')) {
        require_once __DIR__ . '/ce_control_normalization.php';
    }

    api_rbac_require('governance', $escaper->escapeHtml($lang['NoPermissionForGovernance'] ?? 'Governance permission required'));

    $limit = (int) get_param('GET', 'limit', 100);
    $data = ce_p3_analytics_control_reuse($limit);

    return json_response(200, get_alert(true), ['controls' => $data]);
}
