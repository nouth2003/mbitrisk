<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Pending approvals page — session + approver access gate.
 */

require_once(realpath(__DIR__ . '/../includes/functions.php'));
require_once(realpath(__DIR__ . '/../includes/authenticate.php'));
require_once(realpath(__DIR__ . '/../includes/alerts.php'));
require_once(realpath(__DIR__ . '/../includes/extras.php'));
require_once(realpath(__DIR__ . '/../includes/risk_approval.php'));
require_once(realpath(__DIR__ . '/../vendor/autoload.php'));

add_security_headers();
add_session_check(['check_access' => true]);

$user_id = isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0;

if (!risk_approval_user_can_access_dashboard($user_id)) {
  // @phan-suppress-next-line SecurityCheck-PathTraversal
    require_once(language_file());
    set_alert(true, 'bad', $lang['NoPermission'] ?? 'You do not have permission to access this page.');
    header('Location: ../index.php');
    exit(0);
}
