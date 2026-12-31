<?php
// Check if access is authorized
if (!isset($_SESSION["access"]) || $_SESSION["access"] != "1")
{
  header("Location: ../../index.php");
  exit(0);
}

// Read access is gated by management/view.php (risk.view capability).
?>

<div class="score-overtime-container">
    <div class="well mb-0">
        <?php
            score_over_time();
        ?>
    </div>
</div>
<input type="hidden" id="_RiskScoringHistory" value="<?php echo $escaper->escapeHtml($lang['RiskScoringHistory']); ?>">
<input type="hidden" id="_RiskScore" value="<?php echo $escaper->escapeHtml($lang['InherentRisk']); ?>">
<input type="hidden" id="_ResidualRiskScore" value="<?php echo $escaper->escapeHtml($lang['ResidualRisk']); ?>">
<input type="hidden" id="_DateAndTime" value="<?php echo $escaper->escapeHtml($lang['DateAndTime']); ?>">
<button type="button" class="show-score-overtime d-none" aria-hidden="true" tabindex="-1"></button>
<button type="button" class="hide-score-overtime d-none" aria-hidden="true" tabindex="-1" style="display: none;"></button>
