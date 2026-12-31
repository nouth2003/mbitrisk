<?php

require_once(realpath(__DIR__ . '/../../includes/risk_id_helper.php'));
// Check if access is authorized
if (!isset($_SESSION["access"]) || $_SESSION["access"] != "1") {
    header("Location: ../../index.php");
    exit(0);
}

// Read access is gated by management/view.php (risk.view capability).

// Include required functions file
require_once(realpath(__DIR__ . '/../../includes/artificial_intelligence.php'));
require_once(realpath(__DIR__ . '/../../includes/risk_approval_ui.php'));
require_once(realpath(__DIR__ . '/../../includes/risk_versions.php'));

$approval_edit_locked = !empty($approval_edit_locked);
$risk_version_edit_creates_new = function_exists('risk_version_edit_will_create_new')
    ? risk_version_edit_will_create_new(risk_parse_input_id($id))
    : false;

$risk_view_initial_tab = 'details';
if (function_exists('ce_active_tab_get')) {
    $candidate_tab = (string) ce_active_tab_get();
    if (in_array($candidate_tab, [
        'details',
        'mitigation',
        'target_risk',
        'review',
        'score_overtime',
        'comments',
        'audit_trail',
    ], true)) {
        $risk_view_initial_tab = $candidate_tab;
    }
}

$risk_view_tab_nav_class = static function (string $tab) use ($risk_view_initial_tab): string {
    return 'nav-link' . ($tab === $risk_view_initial_tab ? ' active' : '');
};

$risk_view_tab_pane_class = static function (string $tab, bool $clearfix = false) use ($risk_view_initial_tab): string {
    $classes = 'tab-pane position-relative';
    if ($clearfix) {
        $classes .= ' clearfix';
    }
    if ($tab === $risk_view_initial_tab) {
        $classes .= ' active show';
    }

    return $classes;
};

$score_overtime_label = $lang['RiskScoreOverTime'] ?? 'Score Over Time';
$comments_label = $lang['Comments'] ?? 'Comments';
$audit_label = $lang['AuditTrail'] ?? 'Audit Trail';

$risk_view_single_pane = isset($GLOBALS['risk_view_single_pane']) ? (string) $GLOBALS['risk_view_single_pane'] : '';
$risk_view_render_pane = static function (string $pane) use ($risk_view_single_pane): bool {
    return $risk_view_single_pane === '' || $risk_view_single_pane === $pane;
};
$risk_view_defer_inactive_pane = static function (string $pane) use ($risk_view_initial_tab, $risk_view_single_pane): bool {
    if ($risk_view_single_pane !== '') {
        return false;
    }
    if ($pane === 'details') {
        return $risk_view_initial_tab !== 'details';
    }

    // CE-heavy tabs are always lazy on first paint (including when ?tab= targets them).
    return in_array($pane, ['mitigation', 'target_risk', 'review'], true);
};
/** Always lazy-load audit trail and score-overtime (heavy; not needed for first paint). */
$risk_view_skip_heavy_secondary_tabs = true;

// When the Audit Trail tab is deep-linked (?tab=audit_trail), render it server-side
// so content always appears — the lazy-load path can miss its trigger when the tab is
// activated by ce_hydration.js before risk.js registers its shown.bs.tab handler.
$risk_view_audit_trail_deep_linked = (($_GET['tab'] ?? '') === 'audit_trail')
    || ((string) ce_active_tab_get() === 'audit_trail');

?>
<?php if ($risk_view_single_pane === ''): ?>
<div class="risk-details mt-2">
    <input type="hidden" id="risk-view-display-id" value="<?php echo $escaper->escapeHtml($id); ?>">
    <?php
    // Display the AI Extra icon
    display_artificial_intelligence_icon("risk_tabs", $id);
    ?>
    <nav class="nav nav-tabs">
        <a id="tab_details" data-bs-target="#details" class="<?php echo $escaper->escapeHtml($risk_view_tab_nav_class('details')); ?>" data-bs-toggle="tab"><?php echo $escaper->escapeHtml($lang['Details']); ?></a>
        <a id="tab_mitigation" data-bs-target="#mitigation" class="<?php echo $escaper->escapeHtml($risk_view_tab_nav_class('mitigation')); ?>" data-bs-toggle="tab"><?php echo $escaper->escapeHtml($lang['MitigationRisk'] ?? 'Mitigation Risk'); ?></a>
        <a id="tab_target_risk" data-bs-target="#target_risk" class="<?php echo $escaper->escapeHtml($risk_view_tab_nav_class('target_risk')); ?>" data-bs-toggle="tab"><?php echo $escaper->escapeHtml(isset($lang['Treatment']) ? $lang['Treatment'] : (isset($lang['TargetRisk']) ? $lang['TargetRisk'] : 'Treatment')); ?></a>
        <a id="tab_review" data-bs-target="#review" class="<?php echo $escaper->escapeHtml($risk_view_tab_nav_class('review')); ?>" data-bs-toggle="tab"><?php echo $escaper->escapeHtml($lang['Review']); ?></a>
        <a id="tab_score_overtime" data-bs-target="#score_overtime" class="<?php echo $escaper->escapeHtml($risk_view_tab_nav_class('score_overtime')); ?>" data-bs-toggle="tab"><?php echo $escaper->escapeHtml($score_overtime_label); ?></a>
        <a id="tab_comments" data-bs-target="#comments" class="<?php echo $escaper->escapeHtml($risk_view_tab_nav_class('comments')); ?>" data-bs-toggle="tab"><?php echo $escaper->escapeHtml($comments_label); ?></a>
        <a id="tab_audit_trail" data-bs-target="#audit_trail" class="<?php echo $escaper->escapeHtml($risk_view_tab_nav_class('audit_trail')); ?>" data-bs-toggle="tab"><?php echo $escaper->escapeHtml($audit_label); ?></a>
    </nav>
    <div class="tab-content card-body my-2 border">
<?php endif; ?>

        <?php if ($risk_view_render_pane('details')): ?>
        <div id="details" class="<?php echo $escaper->escapeHtml($risk_view_tab_pane_class('details', true)); ?>">
    <?php
        if (function_exists('ce_render_context_push')) {
            ce_render_context_push('details');
        }
    ?>
            <form name="details" method="post" action="" enctype="multipart/form-data">
                <input type="hidden" class="risk_id" value="<?php echo $escaper->escapeHtml($id); ?>">

    <?php
        // CIA impacts are optional risk-level metadata. This partial can be rendered
        // from contexts that do not define these variables (e.g. AJAX includes).
        // Default them to NULL to avoid PHP notices/fatal errors.
        if (!isset($confidentiality_impact)) { $confidentiality_impact = null; }
        if (!isset($integrity_impact)) { $integrity_impact = null; }
        if (!isset($availability_impact)) { $availability_impact = null; }

        $wants_edit_details = (isset($_POST['edit_details']) || (isset($action) && $action == 'editdetail'))
            && can_edit_risk((int) ($_SESSION['uid'] ?? 0), $risk[0] ?? [])
            && !risk_view_only_mode((int) $id);
        if ($wants_edit_details && $approval_edit_locked) {
            render_approval_edit_lock_warning();
            $wants_edit_details = false;
        } elseif ($wants_edit_details && !empty($risk_version_edit_creates_new)) {
            render_risk_version_edit_notice();
        }

        // If the user has selected to edit the risk and has permission to edit the risk
        if ($wants_edit_details) {
                edit_risk_details($id, $submission_date,$submitted_by, $subject, $reference_id, $risk_code, $regulation, $control_number, $location, $source, $category, $team, $additional_stakeholders, $technology, $owner, $assessment, $notes, $confidentiality_impact, $integrity_impact, $availability_impact, $scoring_method, $CLASSIC_likelihood, $CLASSIC_impact, $AccessVector, $AccessComplexity, $Authentication, $ConfImpact, $IntegImpact, $AvailImpact, $Exploitability, $RemediationLevel, $ReportConfidence, $CollateralDamagePotential, $TargetDistribution, $ConfidentialityRequirement, $IntegrityRequirement, $AvailabilityRequirement, $DREADDamagePotential, $DREADReproducibility, $DREADExploitability, $DREADAffectedUsers, $DREADDiscoverability, $OWASPSkillLevel, $OWASPMotive, $OWASPOpportunity, $OWASPSize, $OWASPEaseOfDiscovery, $OWASPEaseOfExploit, $OWASPAwareness, $OWASPIntrusionDetection, $OWASPLossOfConfidentiality, $OWASPLossOfIntegrity, $OWASPLossOfAvailability, $OWASPLossOfAccountability, $OWASPFinancialDamage, $OWASPReputationDamage, $OWASPNonCompliance, $OWASPPrivacyViolation, $custom, $ContributingLikelihood, $ContributingImpacts, $risk_tags, $jira_issue_key, $risk_catalog_mapping, $threat_catalog_mapping, $template_group_id);
        // Otherwise we are just viewing the risk
        } else {
                view_risk_details($id, $submission_date, $submitted_by, $subject, $reference_id, $risk_code, $regulation, $control_number, $location, $source, $category, $team, $additional_stakeholders, $technology, $owner, $assessment, $notes, $confidentiality_impact, $integrity_impact, $availability_impact, $scoring_method, $CLASSIC_likelihood, $CLASSIC_impact, $risk_tags, $jira_issue_key, $risk_catalog_mapping, $threat_catalog_mapping, $template_group_id);
        }
    ?>
            </form>
    <?php
        // Version history after Tags / details fields (end of Details tab).
        if (function_exists('render_risk_version_timeline')) {
            render_risk_version_timeline((int) $id);
        }
        if (function_exists('ce_render_context_pop')) {
            ce_render_context_pop();
        }
    ?>
        </div>
        <?php endif; ?>

        <?php if ($risk_view_render_pane('mitigation')): ?>
        <div id="mitigation" class="<?php echo $escaper->escapeHtml($risk_view_tab_pane_class('mitigation')); ?>">
    <?php if ($risk_view_defer_inactive_pane('mitigation')): ?>
            <div class="risk-pane-lazy-load" data-pane="mitigation" data-loaded="0" data-risk-id="<?php echo (int) $id; ?>">
                <div class="text-muted small p-3">
                    <i class="fa fa-spinner fa-spin" aria-hidden="true"></i>
                    <?php echo $escaper->escapeHtml($lang['Loading'] ?? 'Loading...'); ?>
                </div>
            </div>
    <?php else: ?>
    <?php
        if (function_exists('ce_render_context_push')) {
            ce_render_context_push('mitigation');
        }
        if (!function_exists('risk_import_mode_render_convert_form')) {
            require_once(realpath(__DIR__ . '/../../includes/risk_import_mode.php'));
        }
        risk_import_mode_render_convert_form((int) $id);
    ?>
            <form name="mitigation" method="post" action="" enctype="multipart/form-data">
                <input type="hidden" class="risk_id" value="<?php echo $escaper->escapeHtml($id); ?>">

    <?php
        // If the user has selected to edit the mitigation and they have permission to edit the mitigation
        if ((isset($_POST['edit_mitigation']) || (isset($action) && $action == 'editmitigation')) && has_permission("plan_mitigations") && !risk_view_only_mode((int) $id)) {
            edit_mitigation_details($id, $mitigation_id, $mitigation_date, $planning_strategy, $mitigation_effort, $mitigation_cost, $mitigation_owner, $mitigation_team, $current_solution, $security_requirements, $security_recommendations, $planning_date, $mitigation_percent, $planned_mitigation_percent, $mitigation_controls, $template_group_id, $current_likelihood, $current_impact, $target_likelihood, $target_impact);

            // If it's not being included through an AJAX call we have to run the below logic to initialize the controls on the page
            // Conveniently the '$isAjax' variable isset in the API call before including this page
            // so we can track if it's loaded through the API or it's a regular page load
            if (!isset($isAjax) || !$isAjax) {
                ?>
                <script>
					// To be able to only run this for the active tab we have to get a reference of THIS script tag
					// which is why we're using this structure below
                    (function(scriptTag){

                    	// do whatever you want after the DOM is loaded here...
                    	$(function(){
                        	// Get the containing parent of this script tag
                            var tabContainer = $(scriptTag).parents('.tab-data');
                            // Run the logic that's initializing the elements of the included part
                            callbackAfterRefreshTab(tabContainer, 1);
                        });
                     })(document.currentScript);
                </script>
<?php
            }

            // Otherwise we are just viewing the mitigation
        } else {
            view_mitigation_details($id, $mitigation_id, $mitigation_date, $planning_strategy, $mitigation_effort, $mitigation_cost, $mitigation_owner, $mitigation_team, $current_solution, $security_requirements, $security_recommendations, $planning_date, $mitigation_percent, $planned_mitigation_percent, $mitigation_controls, $template_group_id, $current_likelihood, $current_impact, $target_likelihood, $target_impact);
        }
    ?>

            </form>
    <?php
        if (function_exists('ce_render_context_pop')) {
            ce_render_context_pop();
        }
    ?>
    <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php if ($risk_view_render_pane('target_risk')): ?>
        <div id="target_risk" class="<?php echo $escaper->escapeHtml($risk_view_tab_pane_class('target_risk')); ?>">
    <?php if ($risk_view_defer_inactive_pane('target_risk')): ?>
            <div class="risk-pane-lazy-load" data-pane="target_risk" data-loaded="0" data-risk-id="<?php echo (int) $id; ?>">
                <div class="text-muted small p-3">
                    <i class="fa fa-spinner fa-spin" aria-hidden="true"></i>
                    <?php echo $escaper->escapeHtml($lang['Loading'] ?? 'Loading...'); ?>
                </div>
            </div>
    <?php else: ?>
    <?php
        if (function_exists('ce_render_context_push')) {
            ce_render_context_push('target_risk');
        }
    ?>
    <?php
        $target_risk_form_is_edit = (isset($_POST['edit_target_risk']) || (isset($action) && $action == 'edittargetrisk'))
            && has_permission('plan_mitigations')
            && !risk_view_only_mode((int) $id);
        $target_risk_form_class = 'target-risk-form' . ($target_risk_form_is_edit ? ' target-risk-edit-mode' : ' target-risk-view-mode');
    ?>
            <form name="target_risk" class="<?php echo $escaper->escapeHtml($target_risk_form_class); ?>" method="post" action="" enctype="multipart/form-data">
                <input type="hidden" class="risk_id" value="<?php echo $escaper->escapeHtml($id); ?>">

    <?php
        if ($target_risk_form_is_edit) {
            edit_mitigation_target_details(
                $id,
                $mitigation_id,
                $mitigation_date,
                $planning_strategy,
                $mitigation_effort,
                $mitigation_cost,
                $target_mitigation_owner,
                $target_mitigation_team,
                $current_solution,
                $security_requirements,
                $security_recommendations,
                $planning_date,
                $mitigation_percent,
                $planned_mitigation_percent,
                $mitigation_controls,
                $template_group_id,
                $target_likelihood,
                $target_impact,
                'cancel-edit-target-risk',
                'update_target_risk',
                (isset($lang['SaveTargetRisk']) ? $lang['SaveTargetRisk'] : 'Save Target Risk')
            );

            if (!isset($isAjax) || !$isAjax) {
                ?>
                <script>
                    (function(scriptTag){
                        $(function(){
                            var tabContainer = $(scriptTag).parents('.tab-data');
                            callbackAfterRefreshTab(tabContainer, 3);
                        });
                     })(document.currentScript);
                </script>
<?php
            }
        } else {
            view_mitigation_target_details(
                $id,
                $mitigation_id,
                $mitigation_date,
                $planning_strategy,
                $mitigation_effort,
                $mitigation_cost,
                $target_mitigation_owner,
                $target_mitigation_team,
                $current_solution,
                $security_requirements,
                $security_recommendations,
                $planning_date,
                $mitigation_percent,
                $planned_mitigation_percent,
                $mitigation_controls,
                $template_group_id,
                $target_likelihood,
                $target_impact
            );
        }
    ?>

            </form>
    <?php
        if (function_exists('ce_render_context_pop')) {
            ce_render_context_pop();
        }
    ?>
    <?php endif; ?>
        </div>
        <?php endif; ?>
        
        <?php if ($risk_view_render_pane('review')): ?>
        <div id="review" class="<?php echo $escaper->escapeHtml($risk_view_tab_pane_class('review')); ?>">
    <?php if ($risk_view_defer_inactive_pane('review')): ?>
            <div class="risk-pane-lazy-load" data-pane="review" data-loaded="0" data-risk-id="<?php echo (int) $id; ?>">
                <div class="text-muted small p-3">
                    <i class="fa fa-spinner fa-spin" aria-hidden="true"></i>
                    <?php echo $escaper->escapeHtml($lang['Loading'] ?? 'Loading...'); ?>
                </div>
            </div>
    <?php else: ?>
    <?php
        if (function_exists('ce_render_context_push')) {
            ce_render_context_push('review');
        }
    ?>
<!--        <form name="review" method="post" action="">-->
    <?php
        // Check the review permissions for this risk id
        $edit = check_review_permission_by_risk_id($id);

        // If the user is trying to perform a review and the user has the right permission
        if (isset($action) && $action == 'editreview' && $edit && !risk_view_only_mode((int) $id)) {
            $default_next_review = get_next_review_defaultrisk_parse_input_id($id);
            edit_review_submission($id, $review_id, $review, $next_step, $next_review, $comments, $default_next_review, $template_group_id);

            // If it's not being included through an AJAX call we have to run the below logic to initialize the controls on the page
            // Conveniently the '$isAjax' variable isset in the API call before including this page
            // so we can track if it's loaded through the API or it's a regular page load 
            if (!isset($isAjax) || !$isAjax) {
?>
                <script>
					// To be able to only run this for the active tab we have to get a reference of THIS script tag
					// which is why we're using this structure below
                    (function(scriptTag){

                    	// do whatever you want after the DOM is loaded here...
                    	$(function(){
                        	// Get the containing parent of this script tag
                            var tabContainer = $(scriptTag).parents('.tab-data');
                            // Run the logic that's initializing the elements of the included part
                            callbackAfterRefreshTab(tabContainer, 2);
                        });
                     })(document.currentScript);
                </script>
<?php
            }
        } else {
            view_review_details($id, $review_id, $review_date, $reviewer, $review, $next_step, $next_review, $comments, $template_group_id);
        }
    ?>
<!--        </form>-->
    <?php
        if (function_exists('ce_render_context_pop')) {
            ce_render_context_pop();
        }
    ?>
    <?php endif; ?>
        </div>
        <?php endif; ?>

<?php if ($risk_view_single_pane === ''): ?>
        <div id="score_overtime" class="<?php echo $escaper->escapeHtml($risk_view_tab_pane_class('score_overtime')); ?>">
            <?php
            if ($risk_view_skip_heavy_secondary_tabs) {
                echo '<div class="score-overtime-lazy-load" data-loaded="0"></div>';
            } else {
                include(realpath(__DIR__ . '/score-overtime.php'));
            }
            ?>
        </div>

        <div id="comments" class="<?php echo $escaper->escapeHtml($risk_view_tab_pane_class('comments')); ?> comments--wrapper">
            <?php if (!risk_view_only_mode((int) $id)): ?>
            <div class="row mt-1">
                <div class="col-12">
                    <form id="comment" class="comment-form" name="add_comment" method="post" action="/management/comment.php?id=<?php echo $id; ?>">
                        <textarea style="width: 100%; -webkit-box-sizing: border-box; -moz-box-sizing: border-box; box-sizing: border-box;" name="comment" cols="50" rows="3" id="comment-text" class="comment-text form-control"></textarea>
                        <div class="form-actions float-end mt-2" id="comment-div">
                            <input class="btn btn-dark" id="rest-btn" value="<?php echo $escaper->escapeHtml($lang['Reset']); ?>" type="reset" />
                            <button id="comment-submit" type="submit" name="submit" class="comment-submit btn btn-submit" ><?php echo $escaper->escapeHtml($lang['Submit']); ?></button>
                        </div>
                    </form>
                </div>
            </div>
            <?php endif; ?>
            <div class="row">
                <div class="col-12">
                    <div class="comments--list clearfix">
                    <?php
                        if (isset($_GET['load_comments']) && $_GET['load_comments'] == '1') {
                            include(realpath(__DIR__ . '/comments-list.php'));
                        }
                    ?>
                    </div>
                </div>
            </div>
        </div>

        <div id="audit_trail" class="<?php echo $escaper->escapeHtml($risk_view_tab_pane_class('audit_trail')); ?>">
            <div class="row">
                <div class="col-12 audit-trail">
                    <?php
                        if (!empty($id) && risk_is_valid_display_risk_id((int) $id)) {
                            if ($risk_view_skip_heavy_secondary_tabs && !$risk_view_audit_trail_deep_linked) {
                                echo '<div class="audit-trail-lazy-load" data-loaded="0" data-risk-id="' . (int) $id . '">'
                                    . '<div class="text-muted small p-3">'
                                    . $escaper->escapeHtml($lang['Loading'] ?? 'Loading...')
                                    . '</div></div>';
                            } else {
                                get_audit_trail_html((int) $id, 36500, ['risk', 'jira']);
                            }
                        }
                    ?>
                </div>
            </div>
        </div>
    </div>
</div>
<input type="hidden" id="_token_value" value="<?php echo csrf_get_tokens(); ?>">
<input type="hidden" id="_lang_reopen_risk" value="<?php echo htmlspecialchars($lang['ReopenRisk'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
<input type="hidden" id="_lang_close_risk" value="<?php echo htmlspecialchars($lang['CloseRisk'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
<input type="hidden" id="_lang_accepting" value="<?php echo htmlspecialchars($lang['Accepting'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
<input type="hidden" id="_lang_accept_mitigation" value="<?php echo htmlspecialchars($lang['AcceptMitigation'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
<input type="hidden" id="_lang_rejecting" value="<?php echo htmlspecialchars($lang['Rejecting'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
<input type="hidden" id="_lang_reject_mitigation" value="<?php echo htmlspecialchars($lang['RejectMitigation'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
<?php endif; ?>