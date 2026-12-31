<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/../includes/api_secure_full.php'));
require_once(realpath(__DIR__ . '/../includes/rbac_api_security.php'));

header('Content-Type: application/json; charset=UTF-8');

/**
 * @return int Authenticated actor user id
 */
function api_require_admin_actor(bool $validate_csrf = false): int
{
    $actor_id = api_secure_init($validate_csrf);
    rbac_api_require_system_admin($actor_id);

    return $actor_id;
}
