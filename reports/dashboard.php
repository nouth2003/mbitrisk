<?php
    /* This Source Code Form is subject to the terms of the Mozilla Public
    * License, v. 2.0. If a copy of the MPL was not distributed with this
    * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

    require_once(realpath(__DIR__ . '/require_reporting_admin.php'));

    // Render the header and sidebar
    require_once(realpath(__DIR__ . '/../includes/renderutils.php'));

    render_header_and_sidebar(['multiselect', 'chart.js', 'UILayoutWidget', 'datatables'], active_sidebar_submenu: 'Reporting_RiskManagement', active_sidebar_menu: 'Reporting', breadcrumb_title_key: 'RiskDashboard');

    // Include required functions file
    require_once(realpath(__DIR__ . '/../includes/reporting.php'));
    require_once(realpath(__DIR__ . '/../includes/displayrisks.php'));

    $teamRows = get_teams_with_center_for_reporting_filter();

    $teams = [];
    // Get teams submitted by user
    if (isset($_GET['teams'])) {
        $teams = array_filter(explode(',', $_GET['teams']), 'ctype_digit');
    } else {
        foreach ($teamRows as $teamRow) {
            $teams[] = (int)$teamRow['value'];
        }
        $teams[] = 0;
    }

    $active_lifecycle = reporting_risk_lifecycle_filter_from_request();
    $active_approval = reporting_approval_filter_from_request();

    // Get the risk pie array
    $pie_array = get_pie_array(null, $teams);

    // Get the risk location pie array
    $pie_location_array = get_pie_array("location", $teams);

    // Get the risk team pie array
    $pie_team_array = get_pie_array("team", $teams);

    // Get the risk technology pie array
    $pie_technology_array = get_pie_array("technology", $teams);

?>
<div class="card-body border my-2">
    <div class="row">
        <div class="col-12">
            <h4><?= $escaper->escapeHtml($lang['OpenRisks']); ?> (<?= $escaper->escapeHtml(get_open_risks($teams)); ?>)</h4>
            <!-- <?php if (function_exists('get_submitted_risks_count')): ?>
            <p class="mb-0 text-muted"><?= $escaper->escapeHtml($lang['SubmittedRisks'] ?? 'Submitted Risks'); ?>: <strong><?= $escaper->escapeHtml((string)get_submitted_risks_count($teams)); ?></strong></p>
            <?php endif; ?> -->
        </div>
    </div>
    <form id="risks_dashboard_form" method="GET">
        <input type="hidden"
               value="<?= $escaper->escapeHtml(implode(',', $teams)); ?>"
               name="teams"
               id="team_options">
        <div class="row g-3 align-items-end">
            <div class="col-lg-3 col-md-4">
                <?php render_reporting_approval_filter($active_approval, true, false); ?>
            </div>
            <div class="col-lg-3 col-md-4">
                <?php render_reporting_lifecycle_filter($active_lifecycle, true, false); ?>
            </div>
            <div class="col-lg-4 col-md-5">
                <label class="form-label" for="teams"><strong><?= $escaper->escapeHtml($lang['Teams']); ?> :</strong></label>
                <?php
                    echo render_team_multiselect_grouped_html($teams, 'teams_ui', 'teams', $teamRows, true);
                ?>
            </div>
        </div>
    </form>
    <?php 
            get_report_dashboard_dropdown_script(); 
    ?>
    <?php render_reporting_approval_filter_banner(); ?>
    <?php render_reporting_lifecycle_filter_banner(); ?>
    <div class="mt-2">
    <?php 
        // Render the 'overview' layout
        (new \includes\Widgets\UILayout('dashboard_open'))->render();
    ?>
    </div>
</div>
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