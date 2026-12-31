<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once realpath(__DIR__ . '/require_reporting_admin.php');
require_once realpath(__DIR__ . '/../includes/renderutils.php');
require_once realpath(__DIR__ . '/../includes/risk_dashboard_v2.php');

$active_layer = risk_dashboard_v2_layer_from_request();

render_header_and_sidebar(
    ['chart.js'],
    [],
    active_sidebar_submenu: 'Reporting_RiskManagement',
    active_sidebar_menu: 'Reporting',
    breadcrumb_title_key: 'RiskDashboardV2Title'
);

risk_dashboard_v2_render_page($active_layer);

render_footer();
