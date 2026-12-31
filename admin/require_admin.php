<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Bootstrap session + enforce system admin before admin pages render.
 * Must run add_session_check() so $_SESSION['uid'] exists before RBAC gates.
 */

require_once(realpath(__DIR__ . '/../includes/functions.php'));
require_once(realpath(__DIR__ . '/../includes/authenticate.php'));
require_once(realpath(__DIR__ . '/../includes/alerts.php'));
require_once(realpath(__DIR__ . '/../includes/extras.php'));
require_once(realpath(__DIR__ . '/../vendor/autoload.php'));

add_security_headers();
add_session_check(['check_admin' => true]);
