<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * Standalone entry for POST /api/controls/quick_create (also routed via api/index.php).
 */
require_once realpath(__DIR__ . '/../../includes/functions.php');
require_once realpath(__DIR__ . '/../../includes/authenticate.php');
require_once realpath(__DIR__ . '/../../includes/control_quick_create.php');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => 'method_not_allowed']);
    exit;
}

controlQuickCreateResponse();
