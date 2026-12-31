<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

    /**
     * Reports overview (/reports/index.php)
     *
     * PERFORMANCE (20260789):
     * - Table loads via DataTable AJAX (precomputed risk_score_* columns).
     * - Overview widgets load via GridStack / UILayout (my_overview).
     * - ?debug_recompute=1 forces live SSOT recompute on the datatable API.
     */

    if (isset($_GET['debug']) && $_GET['debug'] == '1')
    {
        ini_set('display_errors', '1');
        ini_set('display_startup_errors', '1');
        error_reporting(E_ALL);

        $debug_error_log = realpath(__DIR__ . '/..') . '/simplerisk_my_index1_error.log';
        ini_set('log_errors', '1');
        ini_set('error_log', $debug_error_log);
        register_shutdown_function(function () use ($debug_error_log) {
            $error = error_get_last();
            if ($error) {
                if (!headers_sent()) {
                    header('Content-Type: text/plain; charset=UTF-8');
                }
                echo "\n\nFatal/Shutdown error:\n" . json_encode($error, JSON_UNESCAPED_SLASHES) . "\n";
                @file_put_contents(
                    $debug_error_log,
                    "\n" . date('c') . " " . json_encode($error) . "\n",
                    FILE_APPEND
                );
            }
        });
    }

    // ADDED: propagate debug_recompute to datatable AJAX + optional on-demand recalc
    $debug_recompute = isset($_GET['debug_recompute']) && (string) $_GET['debug_recompute'] === '1';
    if ($debug_recompute) {
        $GLOBALS['risk_score_debug_recompute'] = true;
    }

    // Render the header and sidebar
    require_once(realpath(__DIR__ . '/../includes/renderutils.php'));
    render_header_and_sidebar(['blockUI', 'selectize', 'datatables', 'multiselect', 'chart.js', 'UILayoutWidget'], active_sidebar_submenu: 'Reporting_RiskManagement', active_sidebar_menu: 'Reporting', breadcrumb_title_key: 'Overview');

    // Include other required files
    require_once(realpath(__DIR__ . '/../includes/reporting.php'));
    require_once(realpath(__DIR__ . '/../includes/services/RiskScoreService.php'));

    global $escaper, $lang;

    // ADDED: flag for DataTable ajax (see get_my_open_table)
    echo '<script>window.REPORTS_DEBUG_RECOMPUTE = ' . ($debug_recompute ? 'true' : 'false') . ';</script>';

    // ADDED: optional single-risk on-demand recompute for consistency validation
    if ($debug_recompute && isset($_GET['risk_id']) && ctype_digit((string) $_GET['risk_id'])) {
        $cmp = risk_score_service_debug_compare((int) $_GET['risk_id']);
        // Recompute+store when mismatch or forced
        computeAndStoreRiskScore((int) $_GET['risk_id'], true);
        $cmp_after = risk_score_service_debug_compare((int) $_GET['risk_id']);
        echo "<div class='alert alert-info'><strong>debug_recompute</strong><pre style='white-space:pre-wrap;margin:0'>"
            . $escaper->escapeHtml(json_encode(['before' => $cmp, 'after' => $cmp_after], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES))
            . "</pre></div>";
    }

    // Prevent GridStack overview pie widgets from growing endlessly via Chart.js resize
    echo "<style>
        section.gridstack .grid-stack-item-content.chart {
            overflow: hidden !important;
        }
        section.gridstack .grid-stack-item-content.chart canvas {
            max-height: 220px !important;
            width: 100% !important;
        }
        section.gridstack .grid-stack-item-content.chart > div {
            max-height: 220px;
            overflow: hidden;
        }
    </style>";

    // Overview widgets (GridStack / UILayout)
    (new \includes\Widgets\UILayout('my_overview'))->render();

    echo "<div class='row bg-white my-2'><div class='col-12'><div class='card-body border'>";
    echo "<h4 class='mb-3'>" . $escaper->escapeHtml($lang['MyRisks'] ?? 'My Risks') . "</h4>";

    // KEPT: table shell — data via /api/reports/my_open_risk (now uses precomputed scores)
    get_my_open_table();

    echo "</div></div></div>";

    // Render the footer of the page. Please don't put code after this part.
    render_footer();
?>
