<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once(realpath(__DIR__ . '/../includes/functions.php'));
require_once(realpath(__DIR__ . '/../includes/authenticate.php'));
require_once(realpath(__DIR__ . '/../includes/risk_approval.php'));

add_security_headers();
add_session_check(['check_access' => true]);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_once(realpath(__DIR__ . '/../risk/approval_action.php'));
    exit;
}

header('Location: ../risk/pending_approvals.php', true, 301);
exit(0);
