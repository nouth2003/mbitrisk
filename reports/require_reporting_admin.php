<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Reporting Admin pages require reporting_admin_access (RBAC).
 */

require_once(realpath(__DIR__ . '/../includes/functions.php'));
require_once(realpath(__DIR__ . '/../includes/authenticate.php'));
require_once(realpath(__DIR__ . '/../includes/alerts.php'));
require_once(realpath(__DIR__ . '/../includes/extras.php'));
require_once(realpath(__DIR__ . '/../vendor/autoload.php'));

add_security_headers();
add_session_check(['check_reporting_admin' => true]);
