<?php
    /* This Source Code Form is subject to the terms of the Mozilla Public
    * License, v. 2.0. If a copy of the MPL was not distributed with this
    * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

    // Render the header and sidebar
    require_once(realpath(__DIR__ . '/../includes/renderutils.php'));

    render_header_and_sidebar(['multiselect', 'chart.js', 'UILayoutWidget'], active_sidebar_submenu: 'Reporting_RiskManagement', active_sidebar_menu: 'Reporting', breadcrumb_title_key: 'RiskDashboard');

    // Include required functions file
    require_once(realpath(__DIR__ . '/../includes/reporting.php'));

    $teamOptions = get_teams_by_login_user();
    array_unshift($teamOptions, array(
        'value' => "0",
        'name' => $lang['Unassigned'],
    ));

    $teams = [];
    // Get teams submitted by user
    if (isset($_GET['teams'])) {
        $teams = array_filter(explode(',', $_GET['teams']), 'ctype_digit');
    } elseif (is_array($teamOptions)) {
        foreach ($teamOptions as $teamOption) {
            $teams[] = (int)$teamOption['value'];
        }
    }

    // Get the risk pie array
    $pie_array = get_my_pie_array(null, $teams);

    // Get the risk location pie array
    $pie_location_array = get_my_pie_array("location", $teams);

    // Get the risk team pie array
    $pie_team_array = get_my_pie_array("team", $teams);

    // Get the risk technology pie array
    $pie_technology_array = get_my_pie_array("technology", $teams);

?>
<div class="card-body border my-2">
    <div class="row">
        <div class="col-12">
            <?php $open_risks_count = !empty($teams) ? get_open_risks($teams, isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0) : 0; ?>
    <h4><?= $escaper->escapeHtml($lang['OpenRisks']); ?> (<?= $escaper->escapeHtml($open_risks_count); ?>)</h4>
            <?php if (function_exists('get_submitted_risks_count')): ?>
            <p class="mb-0 text-muted"><?= $escaper->escapeHtml($lang['SubmittedRisks'] ?? 'Submitted Risks'); ?>: <strong><?= $escaper->escapeHtml((string)get_submitted_risks_count($teams, isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0)); ?></strong></p>
            <?php endif; ?>
        </div>
    </div>
    <div class="row">
        <div class="col-4">
            <label><strong><?= $escaper->escapeHtml($lang['Teams']); ?> :</strong></lable>
    <?php 
            create_multiple_dropdown("teams", $teams, NULL, $teamOptions); 
    ?>
            <form id="risks_dashboard_form" method="GET">
                <input type="hidden" value="<?= $escaper->escapeHtml(implode(',', $teams)); ?>" name="teams" id="team_options">
            </form>
    <?php 
            get_report_dashboard_dropdown_script(); 
    ?>
        </div>
    </div>
    <div class="mt-2">
    <?php 
        // Render the 'overview' layout
        (new \includes\Widgets\UILayout('my_dashboard_open'))->render();
    ?>
    </div>
</div>

<div class='row bg-white my-2'><div class='col-12'><div class='card-body border'>
    <h4 class='mb-3'>My Risks</h4>

<?php
$status = 2;
$sort = 0;
$group = 0;
$my_risk_columns = [
    'id' => true,
    'subject' => true,
    'calculated_risk' => true,
    'current_risk' => true,
    'residual_risk_new' => true,
    'owner' => true,
    'mitigation_planned' => true,
    'management_review' => true,
    'submission_date' => true,
];

get_owner_risks_by_table($status, $sort, $group, $my_risk_columns);
?>
</div></div></div>


<?php
    // Render the footer of the page. Please don't put code after this part.
    render_footer();
?>