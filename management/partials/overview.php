<?php
// Check if access is authorized
if (!isset($_SESSION["access"]) || $_SESSION["access"] != "1")
{
  header("Location: ../../index.php");
  exit(0);
}

// Read access is gated by management/view.php (risk.view capability).
?>
    <?php
    if ($display_risk && function_exists('render_approval_panel')) {
        require_once realpath(__DIR__ . '/../../includes/risk_approval_ui.php');
        $approval_user_id = isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0;
        render_approval_panel($risk_row ?? [], $approval_user_id, (int)$id);
    }
    ?>
    <div class="card-body my-2 border">
        <div class="row">
            <div class="col-12">
                <?php view_top_table($id, $calculated_risk, $subject, $status, true, $mitigation_percent, $display_risk, $current_risk, $residual_risk_new); ?>
            </div>
        </div>
    </div>
