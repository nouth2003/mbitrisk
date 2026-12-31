<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Debug-only org tree endpoint — disabled in production.
 */

require_once realpath(__DIR__ . '/../includes/functions.php');
require_once realpath(__DIR__ . '/../includes/api_rbac.php');
require_once realpath(__DIR__ . '/../includes/api_rbac_guards.php');

api_guard_system_admin();

http_response_code(403);
header('Content-Type: application/json; charset=UTF-8');
echo json_encode([
    'success' => false,
    'error' => 'Forbidden',
    'message' => 'Debug API is disabled. Use /api/get_organization_tree.php',
]);
exit;
