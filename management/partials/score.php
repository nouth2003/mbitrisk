<?php
    // Check if access is authorized
    if (!isset($_SESSION["access"]) || $_SESSION["access"] != "1") {
        header("Location: ../../index.php");
        exit(0);
    }

    // Read access is gated by management/view.php (risk.view capability).

    require_once(realpath(__DIR__ . '/../../includes/risk_approval_ui.php'));
    $approval_edit_locked = !empty($approval_edit_locked);
    if (!isset($risk_version_edit_creates_new)) {
        $risk_version_edit_creates_new = false;
    }
?>
<style>
    .cal-head{
        margin-top: 0.5rem;
        padding-top: 0.5rem;
        border-top: 1px solid #d1d3d4
    }
</style>
<div class="score-container">
    <div id="scoredetails" class="scoredetails">
<?php
    // Scoring method is Classic
    if ($scoring_method == "1") {
            classic_scoring_table($id, $calculated_risk, $CLASSIC_likelihood, $CLASSIC_impact, 0, $current_likelihood, $current_impact, $target_likelihood, $target_impact);
    }
    // Scoring method is CVSS
    else if ($scoring_method == "2") {
            cvss_scoring_table($id, $calculated_risk, $AccessVector, $AccessComplexity, $Authentication, $ConfImpact, $IntegImpact, $AvailImpact, $Exploitability, $RemediationLevel, $ReportConfidence, $CollateralDamagePotential, $TargetDistribution, $ConfidentialityRequirement, $IntegrityRequirement, $AvailabilityRequirement);
    }
    // Scoring method is DREAD
    else if ($scoring_method == "3") {
            dread_scoring_table($id, $calculated_risk, $DREADDamagePotential, $DREADReproducibility, $DREADExploitability, $DREADAffectedUsers, $DREADDiscoverability);
    }
    // Scoring method is OWASP
    else if ($scoring_method == "4") {
            owasp_scoring_table($id, $calculated_risk, $OWASPSkillLevel, $OWASPEaseOfDiscovery, $OWASPLossOfConfidentiality, $OWASPFinancialDamage, $OWASPMotive, $OWASPEaseOfExploit, $OWASPLossOfIntegrity, $OWASPReputationDamage, $OWASPOpportunity, $OWASPAwareness, $OWASPLossOfAvailability, $OWASPNonCompliance, $OWASPSize, $OWASPIntrusionDetection, $OWASPLossOfAccountability, $OWASPPrivacyViolation);
    }
    // Scoring method is Custom
    else if ($scoring_method == "5") {
            custom_scoring_table($id, $custom);
    }
    // Scoring method is Custom
    else if ($scoring_method == "6") {
            contributing_risk_scoring_table($id, $calculated_risk, $ContributingLikelihood, $ContributingImpacts);
    }
?>
    </div>
    <div id="updatescore" class="updatescore" style="display: none;">
<?php
    $risk_version_edit_creates_new = !empty($risk_version_edit_creates_new);
    if ($risk_version_edit_creates_new) {
        render_risk_version_edit_notice();
    } elseif ($approval_edit_locked) {
        render_approval_edit_lock_warning();
    } else {
    // Scoring method is Classic
    if ($scoring_method == "1") {
            edit_classic_score($CLASSIC_likelihood, $CLASSIC_impact, $current_likelihood, $current_impact, $target_likelihood, $target_impact);
    }
    // Scoring method is CVSS
    else if ($scoring_method == "2") {
            edit_cvss_score($AccessVector, $AccessComplexity, $Authentication, $ConfImpact, $IntegImpact, $AvailImpact, $Exploitability, $RemediationLevel, $ReportConfidence, $CollateralDamagePotential, $TargetDistribution, $ConfidentialityRequirement, $IntegrityRequirement, $AvailabilityRequirement);
    }
    // Scoring method is DREAD
    else if ($scoring_method == "3") {
            edit_dread_score($DREADDamagePotential, $DREADReproducibility, $DREADExploitability, $DREADAffectedUsers, $DREADDiscoverability);
    }
    // Scoring method is OWASP
    else if ($scoring_method == "4") {
            edit_owasp_score($OWASPSkillLevel, $OWASPMotive, $OWASPOpportunity, $OWASPSize, $OWASPEaseOfDiscovery, $OWASPEaseOfExploit, $OWASPAwareness, $OWASPIntrusionDetection, $OWASPLossOfConfidentiality, $OWASPLossOfIntegrity, $OWASPLossOfAvailability, $OWASPLossOfAccountability, $OWASPFinancialDamage, $OWASPReputationDamage, $OWASPNonCompliance, $OWASPPrivacyViolation);
    }
    // Scoring method is Custom
    else if ($scoring_method == "5") {
            edit_custom_score($custom);
    }
    // Scoring method is Contributing Risk
    else if ($scoring_method == "6") {
            edit_contributing_risk_score($ContributingLikelihood, $ContributingImpacts);
    }
    }
?>
    </div>
    <input type="hidden" id="_token_value" value="<?php echo csrf_get_tokens(); ?>">
    <input type="hidden" id="risk_approval_edit_locked" value="0">
    <input type="hidden" id="_lang_reopen_risk" value="<?php echo $escaper->escapeHtml($lang['ReopenRisk']); ?>">
    <input type="hidden" id="_lang_close_risk" value="<?php echo $escaper->escapeHtml($lang['CloseRisk']); ?>">
    <?php /* Keep legacy toggles hidden so AJAX restore paths that query .show-score / .hide-score still work. */ ?>
    <button type="button" class="show-score d-none" aria-hidden="true" tabindex="-1"></button>
    <button type="button" class="hide-score d-none" aria-hidden="true" tabindex="-1" style="display: none;"></button>
</div>
