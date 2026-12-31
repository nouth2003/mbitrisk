<?php

declare(strict_types=1);

/**
 * P1 — Unified Compliance & Evidence panel (Status | SoA | Evidence).
 */

require_once realpath(__DIR__ . '/ce_ui_feature_flags.php');

/**
 * @return array<string, mixed>|false
 */
function ce_get_compliance_scores_cached(int $risk_id)
{
    static $cache = [];

    if ($risk_id <= 0) {
        return false;
    }

    if (array_key_exists($risk_id, $cache)) {
        return $cache[$risk_id];
    }

    if (!function_exists('get_risk_scores')) {
        $calc = realpath(__DIR__ . '/../risk_calculation.php');
        if ($calc !== false) {
            require_once $calc;
        }
    }

    if (!function_exists('get_risk_scores')) {
        $cache[$risk_id] = false;

        return false;
    }

    $scores = get_risk_scores($risk_id);
    $cache[$risk_id] = (is_array($scores) && $scores !== []) ? $scores : false;

    return $cache[$risk_id];
}

/**
 * @return array{summary: array<string, mixed>|false, soa: array<int, array<string, mixed>>, evidence: array<int, array<string, mixed>>}
 */
function ce_get_compliance_dataset(int $risk_id): array
{
    $scores = ce_get_compliance_scores_cached($risk_id);

    if ($scores === false) {
        return [
            'summary' => false,
            'soa' => [],
            'evidence' => [],
        ];
    }

    return [
        'summary' => [
            'risk_id' => $risk_id,
            'audit_readiness' => (array) ($scores['audit_readiness'] ?? []),
            'compliance_alerts' => (array) ($scores['compliance_alerts'] ?? []),
            'audit_advice' => (array) ($scores['audit_advice'] ?? []),
        ],
        'soa' => (array) ($scores['SoA'] ?? []),
        'evidence' => (array) ($scores['evidence'] ?? []),
    ];
}

/**
 * @return array<string, mixed>
 */
function ce_get_compliance_overview(int $risk_id): array
{
    $dataset = ce_get_compliance_dataset($risk_id);
    $summary = $dataset['summary'];
    $soa = $dataset['soa'];
    $evidence = $dataset['evidence'];

    $audit = is_array($summary) ? (array) ($summary['audit_readiness'] ?? []) : [];
    $score = isset($audit['score']) ? (int) $audit['score'] : null;
    $total_controls = count($soa);
    $evidence_count = count($evidence);

    return [
        'score' => $score,
        'total_controls' => $total_controls,
        'evidence_count' => $evidence_count,
        'coverage' => $total_controls > 0 ? $evidence_count / $total_controls : 0.0,
    ];
}

/**
 * @return array<string, mixed>|false
 */
function ce_get_compliance_summary(int $risk_id)
{
    $dataset = ce_get_compliance_dataset($risk_id);

    return $dataset['summary'] !== false ? $dataset['summary'] : false;
}

/**
 * @return array<int, array<string, mixed>>
 */
function ce_get_soa_controls(int $risk_id): array
{
    return ce_get_compliance_dataset($risk_id)['soa'];
}

/**
 * @return array<int, array<string, mixed>>
 */
function ce_get_evidence_items(int $risk_id): array
{
    return ce_get_compliance_dataset($risk_id)['evidence'];
}

function ce_compliance_unified_styles_once(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    echo "
        <style>
            .ce-compliance-panel .ce-compliance-tabs .nav-link { font-size: 0.85rem; padding: 0.35rem 0.75rem; }
            .ce-compliance-panel .ce-tab-content { padding-top: 0.5rem; }
            .ce-compliance-panel .ce-compliance-overview { background: #f8f9fa; border-radius: 0.375rem; padding: 0.5rem 0.65rem; margin-bottom: 0.65rem; }
            .risk-flow-editor-wrap.ce-compliance-panel { margin-top: 0.25rem; margin-bottom: 0; }
        </style>
    ";
}

/**
 * @param array<string, mixed> $overview
 */
function ce_render_compliance_overview_bar(array $overview): void
{
    global $escaper, $lang;

    $score = $overview['score'] ?? null;
    $total = (int) ($overview['total_controls'] ?? 0);
    $evidence_count = (int) ($overview['evidence_count'] ?? 0);
    $coverage = (float) ($overview['coverage'] ?? 0.0);
    $coverage_pct = (int) round($coverage * 100);

    echo "<div class='ce-compliance-overview small d-flex flex-wrap gap-3 align-items-center'>";
    if ($score !== null) {
        $score_cls = $score >= 80 ? 'text-success' : ($score >= 60 ? 'text-warning' : 'text-danger');
        echo "<span class='{$score_cls} fw-semibold'>"
            . $escaper->escapeHtml($lang['AuditReadiness'] ?? 'Audit readiness')
            . ': ' . (int) $score . '%</span>';
    }
    echo "<span>" . $escaper->escapeHtml($lang['SoAControls'] ?? 'SoA controls') . ": <strong>{$total}</strong></span>";
    echo "<span>" . $escaper->escapeHtml($lang['Evidence'] ?? 'Evidence') . ": <strong>{$evidence_count}</strong></span>";
    echo "<span>" . $escaper->escapeHtml($lang['EvidenceCoverage'] ?? 'Coverage') . ": <strong>{$coverage_pct}%</strong></span>";
    echo '</div>';
}

/**
 * @param array<int, array<string, mixed>> $soa
 */
function ce_render_compliance_soa_table(array $soa, string $empty_msg): void
{
    global $escaper, $lang;

    if ($soa === []) {
        echo "<p class='text-muted small mb-0'>" . $escaper->escapeHtml($empty_msg) . '</p>';

        return;
    }

    $max = ce_ui_max_list_items();
    $rows = array_slice($soa, 0, $max);

    if (count($soa) > $max) {
        echo "<p class='text-muted small mb-2'>"
            . $escaper->escapeHtml(sprintf($lang['ShowingFirstNItems'] ?? 'Showing first %d items.', $max))
            . '</p>';
    }

    echo "<div class='table-responsive'><table class='table table-sm mb-0'><thead><tr>"
        . '<th>' . $escaper->escapeHtml($lang['Control'] ?? 'Control') . '</th>'
        . '<th>' . $escaper->escapeHtml($lang['Implemented'] ?? 'Implemented') . '</th>'
        . '<th class="text-end">' . $escaper->escapeHtml($lang['Effectiveness'] ?? 'Eff.') . '</th>'
        . '</tr></thead><tbody>';

    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $impl = !empty($row['implemented']) ? '✓' : '—';
        $eff = round(((float) ($row['effectiveness'] ?? 0)) * 100);
        $name = trim((string) ($row['control_id'] ?? '') . ' ' . (string) ($row['name'] ?? ''));
        echo '<tr><td>' . $escaper->escapeHtml($name) . '</td><td>' . $escaper->escapeHtml($impl)
            . '</td><td class="text-end">' . (int) $eff . '%</td></tr>';
    }

    echo '</tbody></table></div>';
}

/**
 * @param array<int, array<string, mixed>> $evidence
 */
function ce_render_compliance_evidence_table(array $evidence, string $empty_msg): void
{
    global $escaper, $lang;

    if ($evidence === []) {
        echo "<p class='text-muted small mb-0'>" . $escaper->escapeHtml($empty_msg) . '</p>';

        return;
    }

    $max = ce_ui_max_list_items();
    $rows = array_slice($evidence, 0, $max);

    if (count($evidence) > $max) {
        echo "<p class='text-muted small mb-2'>"
            . $escaper->escapeHtml(sprintf($lang['ShowingFirstNItems'] ?? 'Showing first %d items.', $max))
            . '</p>';
    }

    echo "<div class='table-responsive'><table class='table table-sm mb-0'><thead><tr>"
        . '<th>' . $escaper->escapeHtml($lang['Control'] ?? 'Control') . '</th>'
        . '<th>' . $escaper->escapeHtml($lang['Type'] ?? 'Type') . '</th>'
        . '<th>' . $escaper->escapeHtml($lang['Status'] ?? 'Status') . '</th>'
        . '</tr></thead><tbody>';

    foreach ($rows as $e) {
        if (!is_array($e)) {
            continue;
        }
        $st = (string) ($e['status'] ?? 'missing');
        $st_cls = $st === 'valid' ? 'text-success' : ($st === 'expired' ? 'text-danger' : 'text-muted');
        echo '<tr><td>' . $escaper->escapeHtml((string) ($e['control_id'] ?? '')) . '</td><td>'
            . $escaper->escapeHtml((string) ($e['evidence_type'] ?? '')) . '</td><td class="' . $st_cls . '">'
            . $escaper->escapeHtml($st) . '</td></tr>';
    }

    echo '</tbody></table></div>';
}

/**
 * @param array<string, mixed>|false $summary
 */
function ce_render_compliance_status_tab($summary, string $empty_msg): void
{
    global $escaper, $lang;

    $audit = is_array($summary) ? (array) ($summary['audit_readiness'] ?? []) : [];
    if ($audit === []) {
        echo "<p class='text-muted small mb-0'>" . $escaper->escapeHtml($empty_msg) . '</p>';

        return;
    }

    $score = (int) ($audit['score'] ?? 0);
    $level = (string) ($audit['level'] ?? '');
    $gaps = (int) ($audit['gaps'] ?? 0);
    $alerts = is_array($summary) ? (array) ($summary['compliance_alerts'] ?? []) : [];
    $advice = is_array($summary) ? (array) ($summary['audit_advice'] ?? []) : [];
    $level_cls = $score >= 80 ? 'text-success' : ($score >= 60 ? 'text-warning' : 'text-danger');

    echo "<div class='mb-1'><span class='{$level_cls} fw-semibold'>"
        . $escaper->escapeHtml($lang['AuditReadiness'] ?? 'Audit readiness') . ": {$score}% ({$level})</span></div>";
    echo "<div class='small mb-1'>" . $escaper->escapeHtml($lang['ControlGaps'] ?? 'Control gaps') . ": <strong>{$gaps}</strong>"
        . ' · ' . $escaper->escapeHtml($lang['Alerts'] ?? 'Alerts') . ': <strong>' . count($alerts) . '</strong></div>';
    if (!empty($advice['summary'])) {
        echo "<p class='small text-muted mb-1'>" . $escaper->escapeHtml((string) $advice['summary']) . '</p>';
    }
    if ($alerts !== []) {
        echo "<ul class='small mb-0 ps-3'>";
        foreach (array_slice($alerts, 0, 5) as $alert) {
            if (!is_array($alert)) {
                continue;
            }
            $sev = ($alert['severity'] ?? '') === 'high' ? 'danger' : 'warning';
            echo '<li class="text-' . $sev . '">' . $escaper->escapeHtml((string) ($alert['message'] ?? $alert['type'] ?? '')) . '</li>';
        }
        echo '</ul>';
    }
}

function ce_render_compliance_unified_panel(int $risk_id): void
{
    global $lang, $escaper;

    if ($risk_id <= 0 || !ce_use_unified_compliance_panel()) {
        return;
    }

    if (!ce_ui_mark_compliance_panel_rendered($risk_id)) {
        return;
    }

    ce_compliance_unified_styles_once();

    if (!function_exists('ce_render_risk_flow_editor_panel')) {
        require_once realpath(__DIR__ . '/../ce_mitigation_controls_ui.php');
    }

    $panel_id = 'ce-compliance-panel-' . (int) $risk_id;
    $tabs_id = 'ce-compliance-tabs-' . (int) $risk_id;
    $title = $lang['ComplianceEvidencePanelTitle'] ?? 'Compliance & Evidence';
    $tab_status = $lang['ComplianceTabStatus'] ?? 'Status';
    $tab_soa = $lang['ComplianceTabSoa'] ?? 'SoA';
    $tab_evidence = $lang['ComplianceTabEvidence'] ?? 'Evidence';
    $empty_status = $lang['ComplianceDashboardEmpty'] ?? 'Compliance metrics will appear when controls and evidence are linked.';
    $empty_soa = $lang['StatementOfApplicabilityEmpty'] ?? 'No Statement of Applicability entries for this risk yet.';
    $empty_evidence = $lang['EvidenceTrackerEmpty'] ?? 'No evidence records linked to controls for this risk.';

    $dataset = ce_get_compliance_dataset($risk_id);
    $overview = ce_get_compliance_overview($risk_id);

    // Collapsed by default — same chrome as Control implementation plan.
    ce_render_risk_flow_editor_panel(
        'compliance-evidence',
        $risk_id,
        $title,
        static function () use (
            $escaper,
            $lang,
            $panel_id,
            $tabs_id,
            $tab_status,
            $tab_soa,
            $tab_evidence,
            $empty_status,
            $empty_soa,
            $empty_evidence,
            $dataset,
            $overview
        ): void {
            ce_render_compliance_overview_bar($overview);

            echo "
                <ul class='nav nav-tabs ce-compliance-tabs mb-2' id='" . $escaper->escapeHtml($tabs_id) . "' role='tablist'>
                    <li class='nav-item' role='presentation'>
                        <button class='nav-link active' type='button' data-bs-toggle='tab'
                            data-bs-target='#" . $escaper->escapeHtml($panel_id) . "-status' role='tab'>"
                . $escaper->escapeHtml($tab_status) . "</button>
                    </li>
                    <li class='nav-item' role='presentation'>
                        <button class='nav-link' type='button' data-bs-toggle='tab'
                            data-bs-target='#" . $escaper->escapeHtml($panel_id) . "-soa' role='tab'>"
                . $escaper->escapeHtml($tab_soa) . "</button>
                    </li>
                    <li class='nav-item' role='presentation'>
                        <button class='nav-link' type='button' data-bs-toggle='tab'
                            data-bs-target='#" . $escaper->escapeHtml($panel_id) . "-evidence' role='tab'>"
                . $escaper->escapeHtml($tab_evidence) . "</button>
                    </li>
                </ul>
                <div class='tab-content ce-tab-content'>
                    <div class='tab-pane fade show active' id='" . $escaper->escapeHtml($panel_id) . "-status' role='tabpanel'>
            ";

            ce_render_compliance_status_tab($dataset['summary'], $empty_status);

            echo "
                    </div>
                    <div class='tab-pane fade' id='" . $escaper->escapeHtml($panel_id) . "-soa' role='tabpanel'>
            ";

            if (!defined('CE_LAZY_LOAD')) {
                ce_render_compliance_soa_table($dataset['soa'], $empty_soa);
            } else {
                echo "<p class='text-muted small mb-0' data-ce-lazy='soa'>"
                    . $escaper->escapeHtml($lang['Loading'] ?? 'Loading…') . '</p>';
            }

            echo "
                    </div>
                    <div class='tab-pane fade' id='" . $escaper->escapeHtml($panel_id) . "-evidence' role='tabpanel'>
            ";

            if (!defined('CE_LAZY_LOAD')) {
                ce_render_compliance_evidence_table($dataset['evidence'], $empty_evidence);
            } else {
                echo "<p class='text-muted small mb-0' data-ce-lazy='evidence'>"
                    . $escaper->escapeHtml($lang['Loading'] ?? 'Loading…') . '</p>';
            }

            echo "
                    </div>
                </div>
            ";
        },
        '',
        false,
        'ce-compliance-panel',
        " id='" . $escaper->escapeHtml($panel_id) . "' data-risk-id='" . (int) $risk_id . "'"
    );
}
