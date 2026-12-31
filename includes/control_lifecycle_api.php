<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once realpath(__DIR__ . '/control_lifecycle.php');
require_once realpath(__DIR__ . '/risk_version_wrapper.php');

function controlLifecycleParseJsonBody(): array
{
    $raw = file_get_contents('php://input');
    $contentType = (string) ($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? '');
    $isJson = stripos($contentType, 'application/json') !== false;

    if ($isJson && $raw !== false && $raw !== '') {
        $body = json_decode($raw, true);
        if (is_array($body)) {
            return $body;
        }
    }

    // Prefer $_POST for form-urlencoded requests (csrf-magic compatible).
    if (!empty($_POST) && is_array($_POST)) {
        return $_POST;
    }

    $body = json_decode($raw !== false ? $raw : '', true);

    return is_array($body) ? $body : [];
}

function controlLifecycleAddControlResponse(): void
{
    header('Content-Type: application/json; charset=utf-8');

    if (!is_authenticated()) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'forbidden']);
        exit;
    }

    $body = controlLifecycleParseJsonBody();
    $risk_id = (int) ($body['risk_id'] ?? 0);
    $control_id = (int) ($body['control_id'] ?? 0);
    $status = (string) ($body['status'] ?? 'current');

    try {
        $result = with_risk_version_flush(static function () use ($risk_id, $control_id, $status) {
            return control_lifecycle_add_control_to_risk($risk_id, $control_id, $status);
        });
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'server_error', 'message' => $e->getMessage()]);
        exit;
    }

    http_response_code(($result['success'] ?? false) ? 200 : 400);
    echo json_encode($result);
    exit;
}

function controlLifecycleUpdateOceResponse(): void
{
    header('Content-Type: application/json; charset=utf-8');

    if (!is_authenticated()) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'forbidden']);
        exit;
    }

    $body = controlLifecycleParseJsonBody();
    $risk_id = (int) ($body['risk_id'] ?? 0);
    $control_id = (int) ($body['control_id'] ?? 0);
    $oce_l = (float) ($body['OCE_L'] ?? $body['oce_l'] ?? $body['effectiveness_likelihood'] ?? 0);
    $oce_i = (float) ($body['OCE_I'] ?? $body['oce_i'] ?? $body['effectiveness_impact'] ?? 0);
    $status = (string) ($body['status'] ?? 'current');

    try {
        $result = with_risk_version_flush(static function () use ($risk_id, $control_id, $oce_l, $oce_i, $status) {
            return control_lifecycle_update_oce($risk_id, $control_id, $oce_l, $oce_i, $status);
        });
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'server_error', 'message' => $e->getMessage()]);
        exit;
    }

    http_response_code(($result['success'] ?? false) ? 200 : 400);
    echo json_encode($result);
    exit;
}

function controlLifecycleUpdateDefinitionResponse(): void
{
    header('Content-Type: application/json; charset=utf-8');

    if (!is_authenticated()) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'forbidden']);
        exit;
    }

    $body = controlLifecycleParseJsonBody();
    $control_id = (int) ($body['control_id'] ?? $body['id'] ?? 0);
    unset($body['control_id'], $body['id']);

    try {
        $result = with_risk_version_flush(static function () use ($control_id, $body) {
            return control_lifecycle_update_governance($control_id, $body);
        });
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'server_error', 'message' => $e->getMessage()]);
        exit;
    }

    http_response_code(($result['success'] ?? false) ? 200 : 400);
    echo json_encode($result);
    exit;
}

function controlLifecycleSuggestOceResponse(): void
{
    header('Content-Type: application/json; charset=utf-8');

    if (!is_authenticated()) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'forbidden']);
        exit;
    }

    $body = controlLifecycleParseJsonBody();
    $control_id = (int) ($body['control_id'] ?? 0);
    $risk_id = (int) ($body['risk_id'] ?? 0);
    $status = (string) ($body['status'] ?? 'current');
    $internal = $risk_id > 0 ? get_internal_risk_id($risk_id) : 0;

    $suggestion = suggest_OCE($control_id, $internal, $status);
    echo json_encode(array_merge(['success' => true], $suggestion));
    exit;
}

function controlLifecycleApproveResponse(): void
{
    global $lang;

    header('Content-Type: application/json; charset=utf-8');

    if (!is_authenticated()) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'forbidden']);
        exit;
    }

    $body = controlLifecycleParseJsonBody();
    $control_id = (int) ($body['control_id'] ?? $body['id'] ?? 0);
    unset($body['control_id'], $body['id']);

    // Approve is status flip only unless caller sends real control fields.
    foreach (array_keys($body) as $key) {
        $k = (string) $key;
        if ($k === '' || $k[0] === '_' || stripos($k, 'csrf') !== false) {
            unset($body[$key]);
        }
    }

    try {
        $result = control_lifecycle_approve_control($control_id, $body);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'server_error', 'message' => $e->getMessage()]);
        exit;
    }

    if (!empty($result['success'])) {
        $result['pending_count'] = control_lifecycle_pending_approvals_count();
        $result['message'] = $result['message']
            ?? ($lang['ControlPendingApproved'] ?? 'Control approved successfully.');
    }

    http_response_code(($result['success'] ?? false) ? 200 : 400);
    echo json_encode($result);
    exit;
}
