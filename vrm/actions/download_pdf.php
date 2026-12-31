<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once realpath(__DIR__ . '/_bootstrap.php');
require_once realpath(__DIR__ . '/../includes/vrm_assessment_export.php');

$userId = api_secure_init(true);
if (function_exists('simplerisk_reload_language')) {
    simplerisk_reload_language();
}
require_once realpath(__DIR__ . '/../includes/vrm_lang.php');

$assessmentId = function_exists('vrm_sanitize_int')
    ? vrm_sanitize_int($_GET['id'] ?? 0, 0)
    : (int) ($_GET['id'] ?? 0);
if ($assessmentId <= 0) {
    vrm_action_fail('A valid assessment ID is required.', 400, 'download_pdf');
}

$tcpdfAutoload = realpath(__DIR__ . '/../pdf/vendor/autoload.php');
if ($tcpdfAutoload === false || !is_file($tcpdfAutoload)) {
    vrm_action_fail('PDF library is not available', 500, 'download_pdf');
}
require_once $tcpdfAutoload;
require_once realpath(__DIR__ . '/../includes/pdf/VrmPdfReport.php');

/**
 * Escape dynamic text used in TCPDF HTML.
 */
function vrm_pdf_escape($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * @return never
 */
function vrm_pdf_fail(string $message, int $status): void
{
    http_response_code($status);
    header('Content-Type: text/plain; charset=UTF-8');
    echo $message;
    exit;
}

$db = vrm_action_db();
$timezoneOffset = date('P');
if (!mysqli_query($db, "SET time_zone = '{$timezoneOffset}'")) {
    error_log('[VRM PDF] Unable to set database session timezone: ' . mysqli_error($db));
}

// This performs the canonical assessment visibility/RBAC check.
$assessment = vrm_require_view_assessment($db, $userId, $assessmentId, 'download_pdf');

$detailSql = 'SELECT a.*, v.name AS vendor_name, owner_user.name AS owner_name,
                     tl_user.name AS team_leader_name, reviewer_user.name AS reviewer_name
                FROM vendor_risk_assessments a
                LEFT JOIN vendors v ON v.id = a.vendor_id
                LEFT JOIN `user` owner_user ON owner_user.value = a.requested_by
                LEFT JOIN `user` tl_user ON tl_user.value = a.team_lead_approved_by
                LEFT JOIN vrm_assessment_assignments reviewer_assignment
                       ON reviewer_assignment.id = (
                           SELECT MAX(reviewer_latest.id)
                             FROM vrm_assessment_assignments reviewer_latest
                            WHERE reviewer_latest.assessment_id = a.id
                              AND reviewer_latest.assigned_role = "REVIEWER"
                       )
                LEFT JOIN `user` reviewer_user ON reviewer_user.value = reviewer_assignment.assigned_user_id
               WHERE a.id = ?
               LIMIT 1';
$detailStmt = mysqli_prepare($db, $detailSql);
if ($detailStmt === false) {
    mysqli_close($db);
    vrm_pdf_fail('Unable to load assessment details.', 500);
}
mysqli_stmt_bind_param($detailStmt, 'i', $assessmentId);
mysqli_stmt_execute($detailStmt);
$detailResult = mysqli_stmt_get_result($detailStmt);
$details = $detailResult ? mysqli_fetch_assoc($detailResult) : null;
mysqli_stmt_close($detailStmt);
if (!is_array($details)) {
    mysqli_close($db);
    vrm_pdf_fail('Assessment not found.', 404);
}
$assessment = array_merge($assessment, $details);

$teamLeaderName = trim((string) ($assessment['team_leader_name'] ?? ''));
$approvalTime = trim((string) ($assessment['team_lead_approved_at'] ?? ''));

// Fall back to the canonical workflow log when legacy approval fields are empty.
if ($teamLeaderName === '' || $approvalTime === '') {
    $logSql = "SELECT l.user_id, l.created_at, u.name
                 FROM vrm_workflow_logs l
                 LEFT JOIN `user` u ON u.value = l.user_id
                WHERE l.assessment_id = ? AND l.action = 'approve'
                ORDER BY l.created_at DESC, l.id DESC
                LIMIT 1";
    $logStmt = mysqli_prepare($db, $logSql);
    if ($logStmt !== false) {
        mysqli_stmt_bind_param($logStmt, 'i', $assessmentId);
        mysqli_stmt_execute($logStmt);
        $logResult = mysqli_stmt_get_result($logStmt);
        $approvalLog = $logResult ? mysqli_fetch_assoc($logResult) : null;
        mysqli_stmt_close($logStmt);
        if (is_array($approvalLog)) {
            $teamLeaderName = $teamLeaderName !== ''
                ? $teamLeaderName
                : trim((string) ($approvalLog['name'] ?? ''));
            $approvalTime = $approvalTime !== ''
                ? $approvalTime
                : trim((string) ($approvalLog['created_at'] ?? ''));
        }
    }
}

$exportData = vrm_export_assessment_data($db, $assessmentId);
mysqli_close($db);

$assessmentDisplayId = vrm_assessment_display_id($assessment);

$ownerName = trim((string) ($assessment['owner_name'] ?? ''));
if ($ownerName === '') {
    $ownerName = '—';
}
$reviewerName = trim((string) ($assessment['reviewer_name'] ?? ''));
if ($reviewerName === '') {
    $reviewerName = '—';
}
$teamLeaderDisplay = $teamLeaderName !== ''
    ? $teamLeaderName
    : vrm_lang('NotApproved', 'Not approved');
$approvalTimeDisplay = $approvalTime !== ''
    ? $approvalTime
    : vrm_lang('VrmPendingApprovalsTab', 'Pending approval');

$pdfLabels = [
    'title' => vrm_lang('VrmPdfRiskAssessmentReport', 'Risk Assessment Report'),
    'name' => vrm_lang('VrmAssessmentName', 'Assessment name'),
    'id' => vrm_lang('ID', 'ID'),
    'owner' => vrm_lang('VrmAssessmentOwner', 'Assessment owner'),
    'reviewer' => vrm_lang('VrmReviewer', 'Reviewer'),
    'approval' => vrm_lang('VrmPdfApproval', 'Approval'),
    'approval_time' => vrm_lang('VrmPdfApprovalTime', 'Approval time'),
    'approved_by' => vrm_lang('VrmPdfApprovedBy', 'Approved by'),
    'assessment' => vrm_lang('VrmPdfAssessmentNumber', 'Assessment'),
    'page' => vrm_lang('VrmPdfPage', 'Page'),
    'generated' => vrm_lang('VrmPdfGenerated', 'Generated'),
    'footer_notice' => vrm_lang(
        'VrmPdfInternalDocumentNotice',
        'Internal document. Distribution and unauthorized use are strictly prohibited in any form.'
    ),
    'risks' => vrm_lang('Risks', 'Risks'),
    'no_risks' => vrm_lang('VrmExportNoRiskItems', 'No risk items for this assessment.'),
];

$configPath = realpath(__DIR__ . '/../../config/vrm_pdf.php');
$pdfConfig = $configPath !== false ? require $configPath : [];
$projectRoot = dirname(__DIR__, 2);
$configuredLogo = trim((string) ($pdfConfig['logo'] ?? ''));
$logoPath = '';
if ($configuredLogo !== '') {
    $projectLogo = $projectRoot . '/' . ltrim($configuredLogo, '/');
    if (is_file($projectLogo)) {
        $logoPath = $projectLogo;
    } elseif (is_file($configuredLogo)) {
        $logoPath = $configuredLogo;
    }
}

$pdf = new VrmPdfReport('L', PDF_UNIT, 'A4', true, 'UTF-8', false);
$pdf->SetCreator('SimpleRisk VRM');
$pdf->SetAuthor((string) ($pdfConfig['company_name'] ?? 'MB Risk System'));
$pdf->SetTitle($pdfLabels['title'] . ' #' . $assessmentDisplayId);
$pdf->SetSubject($pdfLabels['title'] . ' #' . $assessmentDisplayId);
$pdf->SetMargins(12, 30, 12);
$pdf->SetHeaderMargin(0);
$pdf->SetFooterMargin(10);
$pdf->SetAutoPageBreak(true, 15);
$pdf->setPrintHeader(true);
$pdf->setPrintFooter(true);
$pdf->companyName = (string) ($pdfConfig['company_name'] ?? 'MB Risk System');
$pdf->logoPath = $logoPath;
$generatedAt = date('Y-m-d H:i:s');
$pdf->generatedAt = $generatedAt;
$pdf->generatedLabel = $pdfLabels['generated'];
$pdf->reportTitle = $pdfLabels['title'];
$pdf->pageLabel = $pdfLabels['page'];
$pdf->footerNotice = $pdfLabels['footer_notice'];
$pdf->watermarkText = $pdfLabels['approved_by'] . ": {$teamLeaderDisplay} - {$approvalTimeDisplay}\n"
    . "{$assessmentDisplayId} - {$pdfLabels['generated']}: {$generatedAt}";
$pdf->AddPage('L', 'A4');
$pdf->SetFont('dejavusans', '', 9);

$infoRows = [
    [$pdfLabels['owner'], $ownerName, $pdfLabels['reviewer'], $reviewerName],
    [$pdfLabels['approval'], $teamLeaderDisplay, $pdfLabels['approval_time'], $approvalTimeDisplay],
];

$html = '<h1 style="text-align:center;color:#243447;">' . vrm_pdf_escape($pdfLabels['title']) . '</h1>';
$html .= '<table cellpadding="5" cellspacing="0" border="1" style="border-color:#c9d2dc;">';
$html .= '<tr><td width="15%" style="background-color:#eef2f6;font-weight:bold;">'
    . vrm_pdf_escape($pdfLabels['name'])
    . '</td><td width="60%">'
    . vrm_pdf_escape($assessment['assessment_name'] ?? '')
    . '</td><td width="10%" style="background-color:#eef2f6;font-weight:bold;">'
    . vrm_pdf_escape($pdfLabels['id'])
    . '</td><td width="15%">'
    . vrm_pdf_escape($assessmentDisplayId)
    . '</td></tr>';
foreach ($infoRows as [$leftLabel, $leftValue, $rightLabel, $rightValue]) {
    $html .= '<tr><td width="15%" style="background-color:#eef2f6;font-weight:bold;">'
        . vrm_pdf_escape($leftLabel)
        . '</td><td width="60%">'
        . vrm_pdf_escape($leftValue)
        . '</td><td width="10%" style="background-color:#eef2f6;font-weight:bold;">'
        . vrm_pdf_escape($rightLabel)
        . '</td><td width="15%">'
        . vrm_pdf_escape($rightValue)
        . '</td></tr>';
}
$html .= '</table><br><h2 style="color:#243447;">' . vrm_pdf_escape($pdfLabels['risks']) . '</h2>';
$html .= '<table cellpadding="3" cellspacing="0" border="1" style="border-color:#c9d2dc;font-size:7.5pt;">'
    . '<thead><tr style="background-color:#e8edf3;font-weight:bold;color:#243447;">';
foreach ($exportData['columns'] as $column) {
    $html .= '<th>' . vrm_pdf_escape($exportData['headers'][$column]) . '</th>';
}
$html .= '</tr></thead><tbody>';

if ($exportData['rows'] === []) {
    $emptyMessage = $exportData['load_error'] !== ''
        ? sprintf(
            vrm_lang('VrmExportCouldNotLoadRisks', 'Could not load risk rows: %s'),
            $exportData['load_error']
        )
        : $pdfLabels['no_risks'];
    $html .= '<tr><td colspan="' . count($exportData['columns']) . '" style="text-align:center;">'
        . vrm_pdf_escape($emptyMessage)
        . '</td></tr>';
} else {
    foreach ($exportData['rows'] as $index => $row) {
        $background = ($index % 2 === 0) ? '#ffffff' : '#f7f9fb';
        $html .= '<tr style="background-color:' . $background . ';">';
        foreach ($exportData['columns'] as $column) {
            $html .= '<td>' . vrm_pdf_escape($row[$column]) . '</td>';
        }
        $html .= '</tr>';
    }
}
$html .= '</tbody></table>';

$pdf->writeHTML($html, true, false, true, false, '');
$safeAssessmentId = preg_replace('/[^A-Za-z0-9_-]/', '_', $assessmentDisplayId);
$pdf->Output('risk_assessment_' . $safeAssessmentId . '.pdf', 'D');
exit;
