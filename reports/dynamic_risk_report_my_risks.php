<?php
    /* This Source Code Form is subject to the terms of the Mozilla Public
    * License, v. 2.0. If a copy of the MPL was not distributed with this
    * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

    // Wrapper: render the standard dynamic risk report but force filtering to "me"
    // without a redirect (keeps JS/context and avoids base_url issues).
    if (!isset($_GET['forced_owner'])) {
        $_GET['forced_owner'] = 'me';
    }

    if (!isset($_GET['return_page'])) {
        $_GET['return_page'] = 'dynamic_risk_report_my_risks.php';
    }

    require_once(realpath(__DIR__ . '/dynamic_my_risk_report.php'));
    exit;
