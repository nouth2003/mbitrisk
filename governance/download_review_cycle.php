<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once(realpath(__DIR__ . '/../includes/functions.php'));
require_once(realpath(__DIR__ . '/../includes/authenticate.php'));
require_once(realpath(__DIR__ . '/../includes/permissions.php'));
require_once(realpath(__DIR__ . '/../includes/review_cycles_display.php'));

add_security_headers();

$permissions = [
    'check_access' => true,
    'check_governance' => true,
];
add_session_check($permissions);

include_csrf_magic();

require_once(language_file());

$cycle_id = (int)get_param('GET', 'cycle_id', 0);

if ($cycle_id <= 0) {
    header('HTTP/1.0 400 Bad Request');
    echo 'Invalid cycle id.';
    exit;
}

$cycle = review_cycle_enforce_view_access($cycle_id);
download_review_cycle_xlsx($cycle);
