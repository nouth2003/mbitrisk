<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once realpath(__DIR__ . '/../includes/functions.php');
require_once realpath(__DIR__ . '/../includes/authenticate.php');
require_once realpath(__DIR__ . '/../includes/alerts.php');
require_once realpath(__DIR__ . '/../includes/extras.php');
require_once realpath(__DIR__ . '/../vendor/autoload.php');
require_once realpath(__DIR__ . '/../includes/rbac_unified.php');
require_once realpath(__DIR__ . '/../includes/ce_ai/ce_risk_decision_panel_ui.php');

add_security_headers();
add_session_check(['check_reporting_admin' => true]);

$userId = (int) ($_SESSION['uid'] ?? 0);
rbac_authorize($userId, 'ai_decision_view', null, false);

if (!ce_ai_risk_treatment_dashboard_enabled() && !ce_ai_risk_treatment_calibration_enabled()) {
    set_alert(true, 'bad', 'Decision intelligence reporting is not enabled.');
    header('Location: dashboard.php');
    exit;
}

render_header_and_sidebar(
    ['chart.js', 'CUSTOM:pages/ai/common.js', 'CUSTOM:pages/ai/panel.js', 'CUSTOM:pages/ai/dashboard.js'],
    ['check_reporting_admin' => true],
    'AI Decision Dashboard',
    'Reporting',
    'Reporting_AIDashboard'
);

ce_render_ai_dashboard_page();

render_footer();
