<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

$qs = $_GET;
if (!isset($qs['group'])) {
    $qs['group'] = 8;
}

$target = 'dynamic_risk_report.php';
$query = http_build_query($qs);
if ($query) {
    $target .= '?' . $query;
}

header('Location: ' . $target);
exit;
