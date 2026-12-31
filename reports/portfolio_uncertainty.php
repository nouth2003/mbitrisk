<?php

declare(strict_types=1);

/**
 * CRO Portfolio Uncertainty Dashboard — Monte Carlo reporting entry point.
 *
 * URL: /reports/portfolio_uncertainty.php
 * JSON: /reports/portfolio_uncertainty.php?format=json
 */

require_once realpath(__DIR__ . '/require_reporting_admin.php');
require_once realpath(__DIR__ . '/../includes/renderutils.php');
require_once realpath(__DIR__ . '/../modules/dashboard/ce_uncertainty_dashboard.php');
require_once realpath(__DIR__ . '/../modules/risk/components/ce_uncertainty_ui_helpers.php');

$filters = [
    'top_n' => max(1, min(50, (int) ($_GET['top_n'] ?? 15))),
    'limit' => max(0, (int) ($_GET['limit'] ?? 0)),
];

if (isset($_GET['format']) && (string) $_GET['format'] === 'json') {
    ce_uncertainty_rbac_require_portfolio(true);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(
        ce_uncertainty_dashboard_json_payload($filters),
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
    );
    exit;
}

ce_uncertainty_rbac_require_portfolio(false);

render_header_and_sidebar(
    [],
    [],
    active_sidebar_submenu: 'Reporting_PortfolioUncertainty',
    active_sidebar_menu: 'Reporting',
    breadcrumb_title_key: 'CEPortfolioUncertaintyTitle'
);

?>
<div class="row bg-white">
    <div class="col-12">
        <div class="card-body border my-2">
            <?php render_ce_uncertainty_dashboard($filters); ?>
        </div>
    </div>
</div>
<?php
render_footer();
