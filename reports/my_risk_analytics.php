<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

// My Risk Analytics dashboard: shows only the risks owned by the current user.

require_once realpath(__DIR__ . '/../includes/renderutils.php');
require_once realpath(__DIR__ . '/../includes/reporting.php');
require_once realpath(__DIR__ . '/../includes/risk_analytics.php');

render_header_and_sidebar(
    ['chart.js'],
    [],
    active_sidebar_submenu: 'Reporting_RiskManagement',
    active_sidebar_menu: 'Reporting',
    breadcrumb_title_key: 'RiskAnalyticsDashboard'
);

$owner_id = isset($_SESSION['uid']) ? (int) $_SESSION['uid'] : 0;

?>
<div class="row bg-white">
    <div class="col-12">
        <div class="card-body border my-2">
            <?php display_risk_analytics_dashboard($owner_id); ?>
        </div>
    </div>
</div>
<?php
render_footer();