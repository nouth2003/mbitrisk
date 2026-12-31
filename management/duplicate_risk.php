<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

// Required by includes/csrf.php and includes/risk_duplicate.php before they load.
define('IN_SIMPLERISK', true);

// Render the header and sidebar
require_once(realpath(__DIR__ . '/../includes/renderutils.php'));

// RBAC Middleware for permission enforcement
require_once(realpath(__DIR__ . '/../includes/middleware.php'));

require_once(realpath(__DIR__ . '/../includes/functions.php'));
require_once(realpath(__DIR__ . '/../includes/csrf.php'));
require_once(realpath(__DIR__ . '/../includes/risk_duplicate.php'));
require_once(realpath(__DIR__ . '/../includes/risk_id_helper.php'));

$breadcrumb_title_key = 'RiskDetails';
$active_sidebar_menu = 'RiskManagement';
$active_sidebar_submenu = 'ReviewRisksRegularly';

// ─── Resolve the source risk (support ?code= and legacy ?id=) ───────────────
$source_id = 0;
$source_code = '';
if (isset($_GET['code'])) {
    $requested_code = strtoupper(trim((string) $_GET['code']));
    if (function_exists('validate_risk_code_format') && validate_risk_code_format($requested_code)) {
        $lookup = get_risk_by_code($requested_code);
        if (is_array($lookup) && !empty($lookup['id'])) {
            $source_id = risk_parse_input_id($lookup['id']);
            $source_code = (string) ($lookup['risk_code'] ?? $requested_code);
        }
    }
} elseif (isset($_GET['id'])) {
    $source_id = risk_parse_input_id($_GET['id']);
}

// Session must exist before capability gates
add_session_check([]);

// ─── Authorization (server-side, cannot be bypassed by hiding UI) ──────────
// 1) The user must be able to view the source risk.
if ($source_id > 0) {
    require_once(realpath(__DIR__ . '/../includes/rbac_page_guards.php'));
    rbac_require_risk_view($source_id, false, '../reports/index.php');
}
// 2) The user must have permission to create new risks (same gate as Create Risk).
if (!function_exists('rbac_authorize')) {
    require_once(realpath(__DIR__ . '/../includes/rbac_unified.php'));
}
rbac_authorize((int) ($_SESSION['uid'] ?? 0), 'submit_risks', null, false);

// ─── POST handling ─────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // CSRF protection
    $csrf_ok = function_exists('validate_csrf_token')
        ? validate_csrf_token(isset($_POST['csrf_token']) ? (string) $_POST['csrf_token'] : null)
        : true;
    if (!$csrf_ok) {
        set_alert(true, 'bad', 'Your session has expired or the security token is invalid. Please try again.');
        header('Location: duplicate_risk.php?code=' . urlencode($source_code));
        exit;
    }

    $posted_source_id = risk_parse_input_id($_POST['source_risk_id'] ?? 0);
    // Never trust a tampered source id: re-resolve and re-gate it.
    if ($posted_source_id <= 0 || $posted_source_id !== $source_id) {
        set_alert(true, 'bad', 'Invalid source risk.');
        header('Location: ../reports/index.php');
        exit;
    }

    $input = [
        'source_risk_id' => $source_id,
        'subject' => (string) ($_POST['subject'] ?? ''),
        'reference_id' => (string) ($_POST['reference_id'] ?? ''),
        'assessment' => (string) ($_POST['assessment'] ?? ''),
        'notes' => (string) ($_POST['notes'] ?? ''),
        'regulation' => (int) ($_POST['regulation'] ?? 0),
        'control_number' => (string) ($_POST['control_number'] ?? ''),
        'location' => (array) ($_POST['location'] ?? []),
        'source' => (int) ($_POST['source'] ?? 0),
        'category' => (int) ($_POST['category'] ?? 0),
        'team' => (int) ($_POST['team'] ?? 0),
        'related_teams' => (array) ($_POST['related_teams'] ?? []),
        'technology' => (array) ($_POST['technology'] ?? []),
        'owner' => (int) ($_POST['owner'] ?? 0),
        'additional_stakeholders' => (array) ($_POST['additional_stakeholders'] ?? []),
        'risk_catalog_mapping' => (array) ($_POST['risk_catalog_mapping'] ?? []),
        'threat_catalog_mapping' => (array) ($_POST['threat_catalog_mapping'] ?? []),
        'template_group_id' => (string) ($_POST['template_group_id'] ?? ''),
        'confidentiality_impact' => (string) ($_POST['confidentiality_impact'] ?? ''),
        'integrity_impact' => (string) ($_POST['integrity_impact'] ?? ''),
        'availability_impact' => (string) ($_POST['availability_impact'] ?? ''),
        'current_assessment' => (string) ($_POST['current_assessment'] ?? 'reset'),
        'target_assessment' => (string) ($_POST['target_assessment'] ?? 'reset'),
        'controls' => (string) ($_POST['controls'] ?? RISK_DUPLICATE_CTL_CURRENT_TARGET),
        'assets_asset_groups' => (array) ($_POST['assets_asset_groups'] ?? []),
        'tags' => (array) ($_POST['tags'] ?? []),
    ];

    $result = risk_duplicate_create($input);
    if (!empty($result['success'])) {
        $new_code = (string) ($result['risk_code'] ?? '');
        $new_id = (int) ($result['risk_id'] ?? 0);
        set_alert(true, 'good', 'Risk duplicated successfully.' . ($new_code !== '' ? ' New Risk Code: ' . $new_code : ''));
        // Redirect to the NEW risk so the user is clearly informed where the duplicate is.
        if ($new_code !== '' && function_exists('validate_risk_code_format') && validate_risk_code_format($new_code)) {
            header('Location: view.php?code=' . urlencode($new_code));
        } elseif ($new_id > 0) {
            header('Location: view.php?id=' . $new_id);
        } else {
            header('Location: ../reports/index.php');
        }
        exit;
    }

    set_alert(true, 'bad', (string) ($result['message'] ?? 'The risk could not be duplicated.'));
}

// ─── Load source risk for the form ─────────────────────────────────────────
$source = null;
if ($source_id > 0) {
    $source = risk_duplicate_load_source($source_id);
}

if ($source === null) {
    // Header/sidebar must render before HTML output.
    render_header_and_sidebar(['blockUI', 'tabs:logic', 'selectize', 'datatables', 'chart.js', 'WYSIWYG', 'multiselect', 'CUSTOM:common.js', 'CUSTOM:pages/risk.js', 'datetimerangepicker', 'JSLocalization'], ['check_riskmanagement' => true], $breadcrumb_title_key, $active_sidebar_menu, $active_sidebar_submenu);
    echo "<div class='row bg-white'><div class='col-12'><div class='card-body my-2 border'><strong>" . $escaper->escapeHtml($lang['RiskIdDoesNotExist'] ?? 'Risk does not exist.') . "</strong></div></div></div>";
    render_footer();
    exit;
}

$s = $source['risk'];
$sc = $source['scoring'];

// On a failed POST, prefer the values the user entered so they are not lost.
$reuse_post = ($_SERVER['REQUEST_METHOD'] === 'POST');
$pval = static function (string $key, $fallback) use ($reuse_post) {
    return $reuse_post && isset($_POST[$key]) ? $_POST[$key] : $fallback;
};

// Decrypted values
$subject = (string) $pval('subject', $s['subject'] ?? '');
$assessment = (string) $pval('assessment', $s['assessment'] ?? '');
$notes = (string) $pval('notes', $s['notes'] ?? '');
$regulation = (int) $pval('regulation', $s['regulation'] ?? 0);
$control_number = (string) $pval('control_number', $s['control_number'] ?? '');
$location = is_array($pval('location', $s['location'] ?? '')) ? implode(',', array_map('intval', (array) $pval('location', []))) : (string) $pval('location', $s['location'] ?? '');
$source_val = (int) $pval('source', $s['source'] ?? 0);
$category = (int) $pval('category', $s['category'] ?? 0);
$team = (int) $pval('team', $s['team'] ?? 0);
$owner = (int) $pval('owner', $s['owner'] ?? 0);
$additional_stakeholders = (string) $s['additional_stakeholders'] ?? '';
$risk_catalog_mapping = (string) ($s['risk_catalog_mapping'] ?? '');
$threat_catalog_mapping = (string) ($s['threat_catalog_mapping'] ?? '');
$confidentiality_impact = $s['confidentiality_impact'] ?? null;
$integrity_impact = $s['integrity_impact'] ?? null;
$availability_impact = $s['availability_impact'] ?? null;
$scoring_method = (int) ($sc['scoring_method'] ?? 1);
$CLASSIC_likelihood = (string) ($sc['CLASSIC_likelihood'] ?? '');
$CLASSIC_impact = (string) ($sc['CLASSIC_impact'] ?? '');
$tags = (string) ($s['risk_tags'] ?? '');

$current_likelihood = isset($sc['current_likelihood']) ? (int) $sc['current_likelihood'] : null;
$current_impact = isset($sc['current_impact']) ? (int) $sc['current_impact'] : null;
$target_likelihood = isset($sc['target_likelihood']) ? (int) $sc['target_likelihood'] : null;
$target_impact = isset($sc['target_impact']) ? (int) $sc['target_impact'] : null;

$has_current_assessment = $current_likelihood !== null && $current_likelihood > 0 && $current_impact !== null && $current_impact > 0;
$has_target_assessment = $target_likelihood !== null && $target_likelihood > 0 && $target_impact !== null && $target_impact > 0;

$view_scripts = ['blockUI', 'tabs:logic', 'selectize', 'datatables', 'chart.js', 'WYSIWYG', 'multiselect', 'CUSTOM:common.js', 'CUSTOM:pages/risk.js', 'datetimerangepicker', 'JSLocalization'];
render_header_and_sidebar($view_scripts, ['check_riskmanagement' => true], $breadcrumb_title_key, $active_sidebar_menu, $active_sidebar_submenu, required_localization_keys: ['MitigationPlanned']);

$source_code_display = $s['risk_code'] !== '' ? (string) $s['risk_code'] : (string) $source_id;
?>
<div class="row bg-white">
    <div class="col-12">
        <div class="card-body my-2 border">
            <div class="row mb-3">
                <div class="col-12">
                    <h4><?php echo $escaper->escapeHtml($lang['DuplicateRisk'] ?? 'Duplicate Risk'); ?></h4>
                    <div class="alert alert-secondary mt-2 mb-3">
                        <strong><?php echo $escaper->escapeHtml($lang['SourceRisk'] ?? 'Source Risk'); ?>:</strong>
                        <?php echo $escaper->escapeHtml($lang['RiskCode'] ?? 'Risk Code'); ?>:
                        <span class="risk-code-display"><?php echo $escaper->escapeHtml($source_code_display); ?></span>
                        &nbsp;&mdash;&nbsp; <?php echo $escaper->escapeHtml($subject); ?>
                        <div class="text-muted small mt-1">
                            <?php echo $escaper->escapeHtml($lang['DuplicateRiskHelp'] ?? 'A new, fully independent risk will be created from the information below. You can review and modify it before saving.'); ?>
                        </div>
                    </div>
                </div>
            </div>

            <form name="duplicate_risk" method="post" action="" enctype="multipart/form-data" id="duplicate-risk-form">
                <input type="hidden" name="source_risk_id" value="<?php echo (int) $source_id; ?>">
                <?php echo csrf_token_field(); ?>

                <div class="row mb-2">
                    <div class="col-2 d-flex align-items-center justify-content-end">
                        <label><?php echo $escaper->escapeHtml($lang['Subject']); ?> <span style="color:red;">*</span>:</label>
                    </div>
                    <div class="col-10">
                        <input maxlength="<?php echo (int) (function_exists('get_max_subject_length') ? get_max_subject_length() : 300); ?>" required name="subject" id="subject" class="form-control" type="text" value="<?php echo $escaper->escapeHtml($subject); ?>">
                    </div>
                </div>

                <div class="row">
                    <div class="col-12 top-panel">
                        <?php
                        display_risk_assessment_title_edit($assessment, 'top');
                        display_risk_mapping_edit($risk_catalog_mapping !== '' ? explode(',', $risk_catalog_mapping) : [], 'top');
                        display_threat_mapping_edit($threat_catalog_mapping !== '' ? explode(',', $threat_catalog_mapping) : [], 'top');
                        ?>
                    </div>
                </div>

                <div class="row">
                    <div class="col-6 left-panel">
                        <?php
                        display_risk_source_edit($source_val);
                        display_category_edit($category);
                        display_affected_assets_edit($source_id);
                        risk_score_method_html(
                            '',
                            $scoring_method,
                            $CLASSIC_likelihood,
                            $CLASSIC_impact,
                            (string) ($sc['CVSS_AccessVector'] ?? 'N'),
                            (string) ($sc['CVSS_AccessComplexity'] ?? 'L'),
                            (string) ($sc['CVSS_Authentication'] ?? 'N'),
                            (string) ($sc['CVSS_ConfImpact'] ?? 'C'),
                            (string) ($sc['CVSS_IntegImpact'] ?? 'C'),
                            (string) ($sc['CVSS_AvailImpact'] ?? 'C'),
                            (string) ($sc['CVSS_Exploitability'] ?? 'ND'),
                            (string) ($sc['CVSS_RemediationLevel'] ?? 'ND'),
                            (string) ($sc['CVSS_ReportConfidence'] ?? 'ND'),
                            (string) ($sc['CVSS_CollateralDamagePotential'] ?? 'ND'),
                            (string) ($sc['CVSS_TargetDistribution'] ?? 'ND'),
                            (string) ($sc['CVSS_ConfidentialityRequirement'] ?? 'ND'),
                            (string) ($sc['CVSS_IntegrityRequirement'] ?? 'ND'),
                            (string) ($sc['CVSS_AvailabilityRequirement'] ?? 'ND'),
                            (string) ($sc['DREAD_DamagePotential'] ?? '10'),
                            (string) ($sc['DREAD_Reproducibility'] ?? '10'),
                            (string) ($sc['DREAD_Exploitability'] ?? '10'),
                            (string) ($sc['DREAD_AffectedUsers'] ?? '10'),
                            (string) ($sc['DREAD_Discoverability'] ?? '10'),
                            (string) ($sc['OWASP_SkillLevel'] ?? '10'),
                            (string) ($sc['OWASP_Motive'] ?? '10'),
                            (string) ($sc['OWASP_Opportunity'] ?? '10'),
                            (string) ($sc['OWASP_Size'] ?? '10'),
                            (string) ($sc['OWASP_EaseOfDiscovery'] ?? '10'),
                            (string) ($sc['OWASP_EaseOfExploit'] ?? '10'),
                            (string) ($sc['OWASP_Awareness'] ?? '10'),
                            (string) ($sc['OWASP_IntrusionDetection'] ?? '10'),
                            (string) ($sc['OWASP_LossOfConfidentiality'] ?? '10'),
                            (string) ($sc['OWASP_LossOfIntegrity'] ?? '10'),
                            (string) ($sc['OWASP_LossOfAvailability'] ?? '10'),
                            (string) ($sc['OWASP_LossOfAccountability'] ?? '10'),
                            (string) ($sc['OWASP_FinancialDamage'] ?? '10'),
                            (string) ($sc['OWASP_ReputationDamage'] ?? '10'),
                            (string) ($sc['OWASP_NonCompliance'] ?? '10'),
                            (string) ($sc['OWASP_PrivacyViolation'] ?? '10'),
                            (isset($sc['Custom']) && $sc['Custom'] !== '' ? $sc['Custom'] : false),
                            (string) ($sc['Contributing_Likelihood'] ?? ''),
                            []
                        );
                        ?>
                    </div>

                    <div class="col-6 right-panel">
                        <?php
                        display_control_regulation_edit($regulation);
                        display_location_edit($location);
                        display_team_edit($team);
                        display_owner_edit($owner);
                        display_additional_stakeholders_edit($additional_stakeholders);
                        ?>
                    </div>
                </div>

                <div class="row">
                    <div class="col-12 bottom-panel">
                        <?php
                        display_cia_impact_edit($confidentiality_impact, $integrity_impact, $availability_impact, 'top');
                        display_additional_notes_edit($notes, 'top');
                        display_risk_tags_edit($tags);
                        ?>
                    </div>
                </div>

                <div class="row mt-4">
                    <div class="col-12">
                        <div class="card border">
                            <div class="card-header"><strong><?php echo $escaper->escapeHtml($lang['DuplicateAssessment'] ?? 'Assessment'); ?></strong></div>
                            <div class="card-body">
                                <div class="row mb-2">
                                    <div class="col-4">
                                        <label><?php echo $escaper->escapeHtml($lang['InherentRisk'] ?? 'Inherent Risk'); ?></label>
                                    </div>
                                    <div class="col-8">
                                        <label class="form-check-label">
                                            <input type="checkbox" name="inherent_assessment" value="copy" checked disabled>
                                            <?php echo $escaper->escapeHtml($lang['CopyFromSource'] ?? 'Copy from source'); ?>
                                        </label>
                                        <input type="hidden" name="inherent_assessment" value="copy">
                                    </div>
                                </div>
                                <div class="row mb-2">
                                    <div class="col-4">
                                        <label><?php echo $escaper->escapeHtml($lang['CurrentRisk'] ?? 'Current Risk'); ?></label>
                                        <span class="text-muted small d-block">
                                            <?php echo $escaper->escapeHtml($has_current_assessment ? ('L=' . $current_likelihood . ' I=' . $current_impact) : ($lang['NotAssessed'] ?? 'Not assessed')); ?>
                                        </span>
                                    </div>
                                    <div class="col-8">
                                        <label class="form-check-inline">
                                            <input type="radio" name="current_assessment" value="reset" <?php echo ($reuse_post && isset($_POST['current_assessment'])) ? ($_POST['current_assessment'] === 'reset' ? 'checked' : '') : 'checked'; ?>>
                                            <?php echo $escaper->escapeHtml($lang['ResetAssessment'] ?? 'Reset'); ?>
                                        </label>
                                        <label class="form-check-inline">
                                            <input type="radio" name="current_assessment" value="copy" <?php echo $has_current_assessment ? '' : 'disabled'; ?> <?php echo ($reuse_post && isset($_POST['current_assessment']) && $_POST['current_assessment'] === 'copy') ? 'checked' : ''; ?>>
                                            <?php echo $escaper->escapeHtml($lang['CopyFromSource'] ?? 'Copy from source'); ?>
                                        </label>
                                    </div>
                                </div>
                                <div class="row mb-2">
                                    <div class="col-4">
                                        <label><?php echo $escaper->escapeHtml($lang['TargetRisk'] ?? 'Target Risk'); ?></label>
                                        <span class="text-muted small d-block">
                                            <?php echo $escaper->escapeHtml($has_target_assessment ? ('L=' . $target_likelihood . ' I=' . $target_impact) : ($lang['NotAssessed'] ?? 'Not assessed')); ?>
                                        </span>
                                    </div>
                                    <div class="col-8">
                                        <label class="form-check-inline">
                                            <input type="radio" name="target_assessment" value="reset" <?php echo ($reuse_post && isset($_POST['target_assessment'])) ? ($_POST['target_assessment'] === 'reset' ? 'checked' : '') : 'checked'; ?>>
                                            <?php echo $escaper->escapeHtml($lang['ResetAssessment'] ?? 'Reset'); ?>
                                        </label>
                                        <label class="form-check-inline">
                                            <input type="radio" name="target_assessment" value="copy" <?php echo $has_target_assessment ? '' : 'disabled'; ?> <?php echo ($reuse_post && isset($_POST['target_assessment']) && $_POST['target_assessment'] === 'copy') ? 'checked' : ''; ?>>
                                            <?php echo $escaper->escapeHtml($lang['CopyFromSource'] ?? 'Copy from source'); ?>
                                        </label>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="row mt-3">
                    <div class="col-12">
                        <div class="card border">
                            <div class="card-header"><strong><?php echo $escaper->escapeHtml($lang['DuplicateControls'] ?? 'Controls'); ?></strong></div>
                            <div class="card-body">
                                <label class="form-check-inline">
                                    <input type="radio" name="controls" value="<?php echo RISK_DUPLICATE_CTL_NONE; ?>" <?php echo ($reuse_post && isset($_POST['controls']) && $_POST['controls'] === RISK_DUPLICATE_CTL_NONE) ? 'checked' : ''; ?>>
                                    <?php echo $escaper->escapeHtml($lang['DoNotCopyControls'] ?? 'Do not copy controls'); ?>
                                </label>
                                <label class="form-check-inline">
                                    <input type="radio" name="controls" value="<?php echo RISK_DUPLICATE_CTL_CURRENT; ?>" <?php echo ($reuse_post && isset($_POST['controls']) && $_POST['controls'] === RISK_DUPLICATE_CTL_CURRENT) ? 'checked' : ''; ?>>
                                    <?php echo $escaper->escapeHtml($lang['CopyCurrentControls'] ?? 'Copy current controls'); ?>
                                </label>
                                <label class="form-check-inline">
                                    <input type="radio" name="controls" value="<?php echo RISK_DUPLICATE_CTL_CURRENT_TARGET; ?>" <?php echo ($reuse_post && isset($_POST['controls'])) ? ($_POST['controls'] === RISK_DUPLICATE_CTL_CURRENT_TARGET ? 'checked' : '') : 'checked'; ?>>
                                    <?php echo $escaper->escapeHtml($lang['CopyCurrentTargetControls'] ?? 'Copy current + target controls'); ?>
                                </label>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="row mt-4">
                    <div class="col-12">
                        <div class="d-flex justify-content-between align-items-center">
                            <span class="m-r-20 text-muted"><?php echo $escaper->escapeHtml($lang['DuplicateRiskInstruction'] ?? 'A new Risk ID, Risk Code and Reference ID will be generated automatically.'); ?></span>
                            <div>
                                <button type="submit" name="duplicate_risk_submit" class="btn btn-submit"><?php echo $escaper->escapeHtml($lang['DuplicateRiskCreate'] ?? 'Create Duplicated Risk'); ?></button>
                                <a class="btn btn-secondary" href="view.php?code=<?php echo $escaper->escapeHtml(urlencode($source_code_display)); ?>"><?php echo $escaper->escapeHtml($lang['Cancel']); ?></a>
                            </div>
                        </div>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
    $(function () {
        if (typeof setupAssetsAssetGroupsWidget === 'function') {
            setupAssetsAssetGroupsWidget($('select.assets-asset-groups-select'), <?php echo (int) $source_id; ?>);
        }
        if (typeof handleSelection === 'function') {
            handleSelection($('[name=scoring_method]').val(), $('form[name=duplicate_risk]'));
        }
        if (typeof init_minimun_editor === 'function') {
            if ($('#assessment').length) init_minimun_editor('#assessment');
            if ($('#notes').length) init_minimun_editor('#notes');
        }
        $('select.multiselect[multiple]').not('.mitigation_controls, .target_controls').multiselect({
            enableFiltering: true,
            buttonWidth: '100%',
            enableCaseInsensitiveFiltering: true
        });
    });
</script>
<?php
render_footer();
?>