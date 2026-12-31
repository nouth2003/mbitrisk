<?php
    /* This Source Code Form is subject to the terms of the Mozilla Public
    * License, v. 2.0. If a copy of the MPL was not distributed with this
    * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

    // Render the header and sidebar
    require_once(realpath(__DIR__ . '/../includes/renderutils.php'));
    render_header_and_sidebar(['blockUI', 'selectize', 'datatables', 'multiselect', 'chart.js', 'UILayoutWidget'], active_sidebar_submenu: 'Reporting_RiskManagement', active_sidebar_menu: 'Reporting', breadcrumb_title_key: 'AllOpenRisks');

    require_once(realpath(__DIR__ . '/../includes/sidebar_visibility.php'));
    $view_all_uid = (int) ($_SESSION['uid'] ?? 0);
    if (!can_show_sidebar_menu('my_reporting_view_all_risks', $view_all_uid)) {
        set_alert(true, 'bad', $lang['NoPermissionForRiskManagement']);
        header('Location: index.php');
        exit;
    }

    require_once(realpath(__DIR__ . '/../includes/reporting.php'));
    require_once(realpath(__DIR__ . '/../includes/reporting_view_all_risks.php'));
    require_once(realpath(__DIR__ . '/../includes/reporting_viewer.php'));

?>


<div class="row bg-white">
    <div class="col-12">
        <div class="card-body border my-2">
            <strong><?= $escaper->escapeHtml($lang['RiskManagement']) ?> - <?= $escaper->escapeHtml($lang['ViewAllRisks']) ?> - <?= $escaper->escapeHtml($lang['ForRiskManagementViewers']) ?>.</strong>
            <br><br>
            <?php
                // Render pie chart layout for all-risks view using current filters
                (new \includes\Widgets\UILayout('dashboard_view_all_risks'))->render();
            ?>
            <br>
            <?php 
                // Display the viewer table with filtering
                echo get_all_risks_viewer_table(); 
            ?>
        </div>
    </div>
</div>
<?php
    // Render the footer of the page. Please don't put code after this part.
    render_footer();
?>
