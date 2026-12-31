<?php

// Check if access is authorized
if (!isset($_SESSION["access"]) || $_SESSION["access"] != "1")
{
  header("Location: ../../index.php");
  exit(0);
}
// Read access is gated by management/view.php (risk.view capability).

?>
<div class="score-overview-container">
    <div class="overview-container">
    <?php
        include(realpath(__DIR__ . '/overview.php'));
    ?>
    </div>
</div>
<div class="content-container" data-risk-display-id="<?php echo $escaper->escapeHtml($id); ?>">
    <?php
        if($display_risk == true) {
            include(realpath(__DIR__ . '/details.php'));
        }
    ?>
</div>
<input type="hidden" id="risk-view-display-id" value="<?php echo $escaper->escapeHtml($id); ?>">
<input type="hidden" id="_token_value" value="<?php echo csrf_get_tokens(); ?>">
<input type="hidden" id="_lang_reopen_risk" value="<?php echo htmlspecialchars($lang['ReopenRisk'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
<input type="hidden" id="_lang_close_risk" value="<?php echo htmlspecialchars($lang['CloseRisk'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
<?php if (risk_view_only_mode((int) $id)): ?>
<input type="hidden" id="risk-view-only" value="1">
<?php endif; ?>
<?php
// CE scripts must load on the page shell — inline scripts in AJAX/hydration HTML do not run.
if ($display_risk == true) {
    if (!function_exists('ce_hydration_emit_script_once')) {
        require_once realpath(__DIR__ . '/../../includes/ce_hydration.php');
    }
    if (!function_exists('ce_mitigation_unified_ui_enabled')) {
        require_once realpath(__DIR__ . '/../../includes/ce_mitigation_controls_ui.php');
    }
    if (function_exists('ce_mitigation_unified_ui_enabled') && ce_mitigation_unified_ui_enabled()
        && function_exists('display_mitigation_ce_unified_script')) {
        display_mitigation_ce_unified_script();
    } else {
        ce_hydration_emit_script_once();
    }
}
?>
