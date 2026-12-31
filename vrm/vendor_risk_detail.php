<?php
    /* This Source Code Form is subject to the terms of the Mozilla Public
     * License, v. 2.0. If a copy of the MPL was not distributed with this
     * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

    if (!function_exists('vrd_detail_tile_fg')) {
        function vrd_detail_tile_fg(string $bg): string
        {
            return in_array($bg, ['#d9534f', '#5cb85c', '#e48845', '#FF4500'], true) ? '#ffffff' : '#000000';
        }

        /** Localized band label for 1–25 score tiles. LOW 1–5, MEDIUM 6–10, HIGH ≥12 */
        function vrd_detail_raw25_band_label(?float $n): string
        {
            if ($n === null || $n <= 0 || is_nan($n)) {
                return function_exists('vrm_lang') ? vrm_lang('VrmScoreBandNone', 'none') : 'none';
            }
            if ($n <= 5) {
                return function_exists('vrm_lang') ? vrm_lang('VrmScoreBandLow', 'Low') : 'Low';
            }
            if ($n <= 10) {
                return function_exists('vrm_lang') ? vrm_lang('VrmScoreBandMedium', 'Medium') : 'Medium';
            }

            return function_exists('vrm_lang') ? vrm_lang('VrmScoreBandHigh', 'High') : 'High';
        }

        function vrd_detail_raw25_tile_bg(?float $n): string
        {
            if ($n === null || $n <= 0 || is_nan($n)) {
                return '#D3D3D3';
            }
            if (!function_exists('get_risk_color_by_score_value')) {
                require_once realpath(__DIR__ . '/../includes/risk_color_helper.php');
            }

            return get_risk_color_by_score_value($n);
        }
    }

    $riskItemId = isset($_GET['id']) ? (int) $_GET['id'] : 0;
    if ($riskItemId <= 0) {
        header('Location: vendor_risk_report.php');
        exit;
    }

    require_once(realpath(__DIR__ . '/../includes/renderutils.php'));
    require_once(realpath(__DIR__ . '/includes/vrm_api_security.php'));
    require_once(realpath(__DIR__ . '/includes/vrm_ui_access.php'));

    vrm_page_require_module_access('vendor_risk_report.php');

    require_once(realpath(__DIR__ . '/includes/vrm_lang.php'));
    require_once(realpath(__DIR__ . '/includes/vrm_reporting_sql.php'));
    require_once(realpath(__DIR__ . '/includes/vrm_vendor_risk_item_display.php'));
    require_once(realpath(__DIR__ . '/includes/vrm_risk_code.php'));
    require_once(realpath(__DIR__ . '/includes/vrm_assessment_editable.php'));

    $vrm_detail_uid = (int) ($_SESSION['uid'] ?? 0);
    $db = @mysqli_connect(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int) DB_PORT);
    if ($db === false) {
        header('Location: vendor_risk_report.php');
        exit;
    }

    $aidForCode = vrm_risk_item_assessment_id($db, $riskItemId);
    if ($aidForCode !== null && $aidForCode > 0) {
        vrm_ensure_assessment_risk_codes($db, $aidForCode);
    }

    $inherentScoreSql = vrm_sql_raw25_score_zero_if_null('ri.inherent_impact', 'ri.inherent_likelihood');
    $riskScoreSql = vrm_sql_raw25_score_zero_if_null('ri.residual_impact', 'ri.residual_likelihood');
    [$fragSelect, $fragJoin] = vrm_risk_items_template_display_sql_fragments($db);
    $sql = "SELECT ri.*,
                   v.name AS vendor_name,
                   a.assessment_name,
                   a.status AS assessment_status,
                   a.assessment_year,
                   COALESCE(rt.category, 'Custom') AS category,
                   rt.description AS template_description,
                   rt.category AS template_category_only,
                   {$inherentScoreSql} AS inherent_risk_score,
                   {$riskScoreSql} AS risk_score
                   {$fragSelect}
            FROM vendor_risk_items ri
            INNER JOIN vendor_risk_assessments a ON ri.assessment_id = a.id
            INNER JOIN vendors v ON a.vendor_id = v.id
            LEFT JOIN vendor_risk_templates rt ON ri.template_risk_id = rt.id
            {$fragJoin}
            WHERE ri.id = ?
            LIMIT 1";
    $stmt = mysqli_prepare($db, $sql);
    $risk = null;
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, 'i', $riskItemId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $risk = $res ? mysqli_fetch_assoc($res) : null;
        mysqli_stmt_close($stmt);
    }

    if (!$risk) {
        mysqli_close($db);
        set_alert(true, 'bad', 'Risk item not found.');
        header('Location: vendor_risk_report.php');
        exit;
    }

    vrm_require_risk_item_access($db, $vrm_detail_uid, $riskItemId, 'view');

    render_header_and_sidebar(['tabs:logic', 'easyui', 'CUSTOM:common.js'], []);

    if (is_array($risk)) {
        vrm_augment_risk_item_display_fields($risk);
        vrm_resolve_coordinator_responsibility($db, $risk);
    }
    mysqli_close($db);

    $assessmentId = (int) ($risk['assessment_id'] ?? 0);
    $title = htmlspecialchars((string) ($risk['title'] ?? ''), ENT_QUOTES, 'UTF-8');
    $vendorName = htmlspecialchars((string) ($risk['vendor_name'] ?? ''), ENT_QUOTES, 'UTF-8');
    $assessmentName = htmlspecialchars((string) ($risk['assessment_name'] ?? ''), ENT_QUOTES, 'UTF-8');
    $year = htmlspecialchars((string) ($risk['assessment_year'] ?? ''), ENT_QUOTES, 'UTF-8');
    $astatus = htmlspecialchars((string) ($risk['assessment_status'] ?? ''), ENT_QUOTES, 'UTF-8');
    $rstatus = htmlspecialchars((string) ($risk['status'] ?? ''), ENT_QUOTES, 'UTF-8');

    $statusColors = [
        'Open' => 'warning',
        'In Progress' => 'info',
        'Mitigated' => 'success',
        'Accepted' => 'secondary',
    ];
    $rstatusBadge = $statusColors[$risk['status'] ?? ''] ?? 'secondary';

    $additionalMeasureDisp = trim((string) ($risk['additional_measure_display'] ?? ''));
    $additionalMeasureHtml = $additionalMeasureDisp !== ''
        ? nl2br(htmlspecialchars($additionalMeasureDisp, ENT_QUOTES, 'UTF-8'))
        : '';

    $implTimeDisp = trim((string) ($risk['implementation_time_display'] ?? ''));
    if ($implTimeDisp === '') {
        $dueRaw = $risk['due_date'] ?? null;
        if ($dueRaw !== null && (string) $dueRaw !== '') {
            $ts = strtotime((string) $dueRaw);
            $implTimeDisp = $ts ? date('d/m/Y', $ts) : trim((string) $dueRaw);
        }
    }
    $implTimeHtml = htmlspecialchars($implTimeDisp, ENT_QUOTES, 'UTF-8');

    $implTeamDisp = trim((string) ($risk['implementation_responsibility'] ?? ''));
    $implTeamHtml = $implTeamDisp !== '' ? htmlspecialchars($implTeamDisp, ENT_QUOTES, 'UTF-8') : '';

    $coordDisp = trim((string) ($risk['coordinator_responsibility'] ?? ''));
    $coordHtml = $coordDisp !== '' ? htmlspecialchars($coordDisp, ENT_QUOTES, 'UTF-8') : '';

    $templateDescDisp = trim((string) ($risk['template_description'] ?? ''));
    $templateDescHtml = $templateDescDisp !== ''
        ? nl2br(htmlspecialchars($templateDescDisp, ENT_QUOTES, 'UTF-8'))
        : '';

    $tmplCatRaw = $risk['template_category_only'] ?? null;
    $tmplCatTrim = is_string($tmplCatRaw) ? trim($tmplCatRaw) : '';
    $templateCategoryHtml = $tmplCatTrim !== '' ? htmlspecialchars($tmplCatTrim, ENT_QUOTES, 'UTF-8') : '';

    $currentMeasureDisp = trim((string) ($risk['current_measure_display'] ?? ''));
    $currentMeasureHtml = $currentMeasureDisp !== ''
        ? nl2br(htmlspecialchars($currentMeasureDisp, ENT_QUOTES, 'UTF-8'))
        : '';

    $inhLikText = vrm_normative_level_display($risk['inherent_likelihood'] ?? null);
    $inhImpText = vrm_normative_level_display($risk['inherent_impact'] ?? null);
    $inhLikHtml = ($inhLikText !== null && $inhLikText !== '') ? htmlspecialchars($inhLikText, ENT_QUOTES, 'UTF-8') : '';
    $inhImpHtml = ($inhImpText !== null && $inhImpText !== '') ? htmlspecialchars($inhImpText, ENT_QUOTES, 'UTF-8') : '';

    $resLikText = vrm_normative_level_display($risk['residual_likelihood'] ?? null);
    $resImpText = vrm_normative_level_display($risk['residual_impact'] ?? null);
    $resLikHtml = ($resLikText !== null && $resLikText !== '') ? htmlspecialchars($resLikText, ENT_QUOTES, 'UTF-8') : '';
    $resImpHtml = ($resImpText !== null && $resImpText !== '') ? htmlspecialchars($resImpText, ENT_QUOTES, 'UTF-8') : '';

    $noneLabel = vrm_lang('VrmScoreBandNone', 'none');
    $inhRaw = $risk['inherent_risk_score'] ?? null;
    $inherentRiskN = ($inhRaw !== null && $inhRaw !== '') ? (float) $inhRaw : null;
    if ($inherentRiskN !== null && ($inherentRiskN <= 0 || is_nan($inherentRiskN))) {
        $inherentRiskN = null;
    }
    $rsRaw = $risk['risk_score'] ?? null;
    $riskScoreN = ($rsRaw !== null && $rsRaw !== '') ? (float) $rsRaw : null;
    if ($riskScoreN !== null && ($riskScoreN <= 0 || is_nan($riskScoreN))) {
        $riskScoreN = null;
    }

    $tileInherentBg = vrd_detail_raw25_tile_bg($inherentRiskN);
    $tileScoreBg = vrd_detail_raw25_tile_bg($riskScoreN);
    $tileInherentFg = vrd_detail_tile_fg($tileInherentBg);
    $tileScoreFg = vrd_detail_tile_fg($tileScoreBg);

    $inherentH1 = $inherentRiskN !== null ? htmlspecialchars(number_format($inherentRiskN, 1, '.', ''), ENT_QUOTES, 'UTF-8') : htmlspecialchars($noneLabel, ENT_QUOTES, 'UTF-8');
    $inherentSub = htmlspecialchars(vrd_detail_raw25_band_label($inherentRiskN), ENT_QUOTES, 'UTF-8');
    $scoreH1 = $riskScoreN !== null ? htmlspecialchars(number_format($riskScoreN, 1, '.', ''), ENT_QUOTES, 'UTF-8') : htmlspecialchars($noneLabel, ENT_QUOTES, 'UTF-8');
    $scoreSub = htmlspecialchars(vrd_detail_raw25_band_label($riskScoreN), ENT_QUOTES, 'UTF-8');

    $vrdTileMinH = (int) round(158);
    $vrdTilePad = (int) round(10);
    $vrdTileH5 = round(1.05, 2) . 'rem';
    $vrdTileH1 = round(2.5, 2) . 'rem';

    global $lang;
    $vrdDetailsHeading = (isset($lang['Details']) && is_string($lang['Details'])) ? $lang['Details'] : 'Details';
    $vrdMitigationHeading = (isset($lang['Mitigation']) && is_string($lang['Mitigation'])) ? $lang['Mitigation'] : 'Mitigation';
    $vrmEmptySpan = '<span class="text-muted">' . vrm_lang_esc('VrmNotSet', 'Not set') . '</span>';
    $vrdBreadcrumbVendorRisk = htmlspecialchars(sprintf(vrm_lang('VrmVendorRiskBreadcrumb', 'Vendor risk #%d'), (int) $riskItemId), ENT_QUOTES, 'UTF-8');
?>
<div class="row bg-white">
    <div class="col-12">
        <div class="tab-data vrd-vendor-risk-detail">
            <style>
                .vrd-vendor-risk-detail .vrd-score-details-row {
                    --bs-gutter-x: calc(1.5rem * 0.3);
                }
                .vrd-vendor-risk-detail .score--wrapper {
                    float: none !important;
                    width: auto !important;
                }
                .vrd-vendor-risk-detail .details--wrapper {
                    float: none !important;
                    padding-right: 0 !important;
                    margin-right: 0 !important;
                    width: auto;
                }
                @media (min-width: 992px) {
                    .vrd-vendor-risk-detail .vrd-mitigation-column {
                        border-left: 1px solid rgba(0, 0, 0, 0.125);
                    }
                }
            </style>
            <nav aria-label="breadcrumb" class="pt-2 pb-1">
                <ol class="breadcrumb mb-0">
                    <li class="breadcrumb-item"><a href="vendor_risk_report.php"><?= vrm_lang_esc('VrmRiskReport', 'Risk Report') ?></a></li>
                    <li class="breadcrumb-item active" aria-current="page"><?= $vrdBreadcrumbVendorRisk ?></li>
                </ol>
            </nav>

            <div class="score-overview-container">
                <div class="overview-container">
                    <div class="risk-session overview clearfix">
                        <div class="card-body my-2 border">
                            <div class="row mb-2">
                                <div class="col-12 d-flex justify-content-end flex-wrap gap-2">
                                    <a href="risk_assessment.php?id=<?= $assessmentId ?>" class="btn btn-primary btn-sm"><?= vrm_lang_esc('VrmOpenAssessment', 'Open assessment') ?></a>
                                    <a href="vendor_risk_report.php" class="btn btn-outline-secondary btn-sm"><?= vrm_lang_esc('VrmBackToReport', 'Back to report') ?></a>
                                </div>
                            </div>
                            <div class="row pt-2 vrd-score-details-row">
                                <div class="col-md-12 col-lg-4 score--wrapper">
                                    <div class="row">
                                        <div class="col-5">
                                            <div class="text-center" style="background-color: <?= htmlspecialchars($tileInherentBg, ENT_QUOTES, 'UTF-8') ?>; color: <?= htmlspecialchars($tileInherentFg, ENT_QUOTES, 'UTF-8') ?>; min-height: <?= (int) $vrdTileMinH ?>px; display: flex; flex-direction: column; justify-content: center; padding: <?= (int) $vrdTilePad ?>px; box-sizing: border-box;">
                                                <h5 style="font-size: <?= htmlspecialchars($vrdTileH5, ENT_QUOTES, 'UTF-8') ?>;"><?= vrm_lang_esc('VrmInherentRisk', 'Inherent Risk') ?></h5>
                                                <h1 class="my-0" style="font-size: <?= htmlspecialchars($vrdTileH1, ENT_QUOTES, 'UTF-8') ?>; line-height: 1.1;"><?= $inherentH1 ?></h1>
                                                <h5 style="font-size: <?= htmlspecialchars($vrdTileH5, ENT_QUOTES, 'UTF-8') ?>;"><?= $inherentSub ?></h5>
                                            </div>
                                        </div>
                                        <div class="col-5">
                                            <div class="text-center" style="background-color: <?= htmlspecialchars($tileScoreBg, ENT_QUOTES, 'UTF-8') ?>; color: <?= htmlspecialchars($tileScoreFg, ENT_QUOTES, 'UTF-8') ?>; min-height: <?= (int) $vrdTileMinH ?>px; display: flex; flex-direction: column; justify-content: center; padding: <?= (int) $vrdTilePad ?>px; box-sizing: border-box;">
                                                <h5 style="font-size: <?= htmlspecialchars($vrdTileH5, ENT_QUOTES, 'UTF-8') ?>;"><?= vrm_lang_esc('VrmRiskScoreZeroToTen', 'Raw risk score (1–25)') ?></h5>
                                                <h1 class="my-0" style="font-size: <?= htmlspecialchars($vrdTileH1, ENT_QUOTES, 'UTF-8') ?>; line-height: 1.1;"><?= $scoreH1 ?></h1>
                                                <h5 style="font-size: <?= htmlspecialchars($vrdTileH5, ENT_QUOTES, 'UTF-8') ?>;"><?= $scoreSub ?></h5>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div class="col-md-12 col-lg-8 details--wrapper">
                                    <div class="row mb-2 align-items-end">
                                        <div class="col-sm-6 col-lg-4">
                                            <label class="text-muted small mb-0"><?= vrm_lang_esc('RiskID', 'Risk ID') ?>:</label> <strong class="fs-4 fw-semibold"><?= htmlspecialchars(vrm_risk_item_display_id($risk), ENT_QUOTES, 'UTF-8') ?></strong>
                                        </div>
                                        <div class="col-sm-6 col-lg-8">
                                            <label class="text-muted small mb-0"><?= vrm_lang_esc('VrmRiskStatusLabel', 'Risk status:') ?></label>
                                            <span class="badge bg-<?= htmlspecialchars($rstatusBadge, ENT_QUOTES, 'UTF-8') ?> fs-6"><?= $rstatus ?></span>
                                        </div>
                                    </div>
                                    <h2 class="h4 mb-2"><?= $title ?></h2>
                                    <p class="text-muted mb-0"><strong><?= vrm_lang_esc('VrmAssessmentLabel', 'Assessment:') ?></strong> <?= $assessmentName ?> (<?= $year ?>) — <span class="badge bg-secondary"><?= $astatus ?></span></p>
                                    <p class="text-muted mb-1"><strong><?= vrm_lang_esc('VrmVendorLabel', 'Vendor:') ?></strong> <?= $vendorName ?></p>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="content-container">
                <div class="risk-details mt-2">
                    <div class="card-body my-2 border clearfix">
                        <div class="row">
                            <div class="col-12 col-lg-6 pe-lg-4">
                                <h4 class="m-b-25"><?= htmlspecialchars($vrdDetailsHeading, ENT_QUOTES, 'UTF-8') ?></h4>
                                
                                <div class="row">
                                    <div class="col-12 left-panel">
                                    <div class="row mb-2">
                                        <div class="col-4 d-flex align-items-center justify-content-end">
                                                <label class="mb-0"><?= vrm_lang_esc('VrmRiskTemplateCategory', 'Risk template category') ?>:</label>
                                            </div>
                                            <div class="col-8"><?= $templateCategoryHtml !== '' ? $templateCategoryHtml : $vrmEmptySpan ?></div>
                                        </div>
                                        <div class="row mb-2">
                                            <div class="col-4 d-flex align-items-center justify-content-end">
                                                <label class="mb-0"><?= vrm_lang_esc('VrmRiskTemplateDescription', 'Risk template description') ?>:</label>
                                            </div>
                                            <div class="col-8 rich-text-container risk-details-assessment"><?= $templateDescHtml !== '' ? $templateDescHtml : $vrmEmptySpan ?></div>
                                        </div>
                                        <div class="row mb-2">
                                            <div class="col-4 d-flex align-items-center justify-content-end">
                                                <label class="mb-0"><?= vrm_lang_esc('InherentLikelihood', 'Inherent Likelihood') ?>:</label>
                                            </div>
                                            <div class="col-8"><?= $inhLikHtml !== '' ? $inhLikHtml : $vrmEmptySpan ?></div>
                                        </div>
                                        <div class="row mb-2">
                                            <div class="col-4 d-flex align-items-center justify-content-end">
                                                <label class="mb-0"><?= vrm_lang_esc('InherentImpact', 'Inherent Impact') ?>:</label>
                                            </div>
                                            <div class="col-8"><?= $inhImpHtml !== '' ? $inhImpHtml : $vrmEmptySpan ?></div>
                                        </div>
                                        
                                        <div class="row mb-2">
                                            <div class="col-4 d-flex align-items-center justify-content-end">
                                                <label class="mb-0"><?= vrm_lang_esc('VrmCurrentControlMeasures', 'Current control measures') ?>:</label>
                                            </div>
                                            <div class="col-8 rich-text-container risk-details-additional-notes"><?= $currentMeasureHtml !== '' ? $currentMeasureHtml : $vrmEmptySpan ?></div>
                                        </div>
                                    </div>
                                </div>
                               
                            </div>
                            <div class="col-12 col-lg-6 ps-lg-4 mt-4 mt-lg-0 pt-4 pt-lg-0 vrd-mitigation-column">
                                <h4 class="m-b-25"><?= htmlspecialchars($vrdMitigationHeading, ENT_QUOTES, 'UTF-8') ?></h4>
                                <div class="row">
                                    <div class="col-12 top-panel">
                                        <div class="row mb-2">
                                            <div class="col-4 d-flex align-items-center justify-content-end">
                                                <label class="mb-0"><?= vrm_lang_esc('VrmAdditionalMitigationMeasures', 'Additional mitigation measures') ?>:</label>
                                            </div>
                                            <div class="col-8 rich-text-container risk-details-additional-notes"><?= $additionalMeasureHtml !== '' ? $additionalMeasureHtml : $vrmEmptySpan ?></div>
                                        </div>
                                    </div>
                                </div>
                                <div class="row">
                                    <div class="col-12 left-panel">
                                        <div class="row mb-2">
                                            <div class="col-4 d-flex align-items-center justify-content-end">
                                                <label class="mb-0"><?= vrm_lang_esc('VrmResidualLikelihood', 'Residual likelihood') ?>:</label>
                                            </div>
                                            <div class="col-8"><?= $resLikHtml !== '' ? $resLikHtml : $vrmEmptySpan ?></div>
                                        </div>
                                        <div class="row mb-2">
                                            <div class="col-4 d-flex align-items-center justify-content-end">
                                                <label class="mb-0"><?= vrm_lang_esc('VrmResidualImpact', 'Residual impact') ?>:</label>
                                            </div>
                                            <div class="col-8"><?= $resImpHtml !== '' ? $resImpHtml : $vrmEmptySpan ?></div>
                                        </div>
                                        <div class="row mb-2">
                                            <div class="col-4 d-flex align-items-center justify-content-end">
                                                <label class="mb-0"><?= vrm_lang_esc('VrmImplementationTeam', 'Implementation responsibility (team)') ?>:</label>
                                            </div>
                                            <div class="col-8"><?= $implTeamHtml !== '' ? $implTeamHtml : $vrmEmptySpan ?></div>
                                        </div>
                                        <div class="row mb-2">
                                            <div class="col-4 d-flex align-items-center justify-content-end">
                                                <label class="mb-0">Trách nhiệm phối hợp:</label>
                                            </div>
                                            <div class="col-8"><?= $coordHtml !== '' ? $coordHtml : $vrmEmptySpan ?></div>
                                        </div>
                                        <div class="row mb-2">
                                            <div class="col-4 d-flex align-items-center justify-content-end">
                                                <label class="mb-0"><?= vrm_lang_esc('VrmImplementationTime', 'Implementation time') ?>:</label>
                                            </div>
                                            <div class="col-8"><?= $implTimeHtml !== '' ? $implTimeHtml : $vrmEmptySpan ?></div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
<script>
$(function() {
    try { $('.tab-data').not('.hide').show(); } catch (e) {}
});
</script>
<?php
    render_footer();
