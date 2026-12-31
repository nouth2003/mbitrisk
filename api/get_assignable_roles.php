<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
* License, v. 2.0. If a copy of the MPL was not distributed with this
* file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once(realpath(__DIR__ . '/_require_admin_api.php'));
require_once(realpath(__DIR__ . '/../includes/rbac_unified_store.php'));

api_require_admin_actor(false);

header('Content-Type: application/json; charset=UTF-8');

$roles = rbac_store_get_assignable_roles();
$payload = [
    'success' => true,
    'roles' => $roles,
];

error_log('[RBAC API] get_assignable_roles count=' . count($roles));

echo json_encode($payload);
