<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

    require_once(realpath(__DIR__ . '/require_reporting_admin.php'));

    // Render the header and sidebar
    require_once(realpath(__DIR__ . '/../includes/renderutils.php'));
    render_header_and_sidebar(['chart.js', 'UILayoutWidget', 'datatables'], active_sidebar_submenu: 'Reporting_RiskManagement', active_sidebar_menu: 'Reporting', breadcrumb_title_key: 'Overview');

    // Include other required files
    require_once(realpath(__DIR__ . '/../includes/reporting.php'));

    $active_lifecycle = reporting_risk_lifecycle_filter_from_request();
    $active_approval = reporting_approval_filter_from_request();
?>
<div class="card-body border my-2">
    <form method="get" class="row g-3 align-items-end" id="admin_overview_lifecycle_form">
    <?php render_reporting_approval_filter($active_approval); ?>    
    <?php render_reporting_lifecycle_filter($active_lifecycle); ?>
        
    </form>
    <?php render_reporting_approval_filter_banner(); ?>
    <?php render_reporting_lifecycle_filter_banner(); ?>
</div>

<?php
    // Render the 'overview' layout
    (new \includes\Widgets\UILayout('overview'))->render();
?>
<div class="card-body border my-2">
    <?php
        display_dashboard_risks_datatable();
        display_dashboard_risks_datatable_script();
    ?>
</div>
<?php
    // Render the footer of the page. Please don't put code after this part.
    render_footer();
?>
