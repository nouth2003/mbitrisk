<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once realpath(__DIR__ . '/helpers.php');

$ceUiFlags = realpath(__DIR__ . '/../ce_ui/ce_ui_feature_flags.php');
if ($ceUiFlags !== false) {
    require_once $ceUiFlags;
}

if (!function_exists('ce_ai_risk_treatment_user_can_view')) {
    require_once realpath(__DIR__ . '/../../api/v2/includes/ai_risk_treatment.php');
}

function ce_ai_risk_decision_panel_any_feature_enabled(): bool
{
    return ce_ai_risk_treatment_enabled()
        || ce_ai_risk_treatment_simulation_enabled()
        || ce_ai_risk_treatment_decision_feedback_enabled()
        || ce_ai_risk_treatment_calibration_enabled();
}

function ce_ai_risk_decision_panel_user_can_view(): bool
{
    if (!isset($_SESSION['uid']) || (int) $_SESSION['uid'] <= 0) {
        return false;
    }

    if (!ce_ai_risk_decision_panel_any_feature_enabled()) {
        return false;
    }

    if (!function_exists('ce_ai_decision_user_can_view')) {
        require_once realpath(__DIR__ . '/helpers.php');
    }

    return ce_ai_decision_user_can_view((int) $_SESSION['uid']);
}

/**
 * Render embedded panel once per request / instance (safe to call from multiple hooks).
 *
 * @param array<string, mixed>|false $scores
 * @param string $instance Unique key when Mitigation + Treatment both host a panel (e.g. mitigation|treatment).
 */
function ce_maybe_render_embedded_ai_decision_panel(int $riskDisplayId, $scores = false, string $instance = 'default'): bool
{
    static $renderedFor = [];

    $instance = preg_replace('/[^a-z0-9_-]/i', '', $instance) ?: 'default';
    $key = $riskDisplayId . ':' . $instance;

    if ($riskDisplayId <= 0 || isset($renderedFor[$key])) {
        return false;
    }

    if (!ce_ai_risk_decision_panel_user_can_view()) {
        return false;
    }

    $renderedFor[$key] = true;
    ce_render_ai_decision_panel($riskDisplayId, $scores, $instance);

    return true;
}

function ce_ai_risk_decision_panel_should_load_scripts(): bool
{
    return ce_ai_risk_decision_panel_user_can_view();
}

function ce_ai_dashboard_page_enabled(): bool
{
    if (!ce_ai_risk_treatment_dashboard_enabled() && !ce_ai_risk_treatment_calibration_enabled()) {
        return false;
    }

    if (!isset($_SESSION['uid']) || (int) $_SESSION['uid'] <= 0) {
        return false;
    }

    require_once realpath(__DIR__ . '/../rbac_unified.php');

    return rbac_can((int) $_SESSION['uid'], 'ai_decision_view')
        || rbac_can((int) $_SESSION['uid'], 'control_intelligence_view')
        || rbac_can((int) $_SESSION['uid'], 'ai_access');
}

function ce_ai_reporting_dashboard_sidebar_visible(int $userId): bool
{
    if ($userId <= 0) {
        return false;
    }

    if (!ce_ai_risk_treatment_dashboard_enabled() && !ce_ai_risk_treatment_calibration_enabled()) {
        return false;
    }

    if (!function_exists('ce_ai_decision_user_can_view')) {
        require_once realpath(__DIR__ . '/helpers.php');
    }

    return ce_ai_decision_user_can_view($userId);
}

function ce_ai_decision_panel_csrf_token(): string
{
    if (!function_exists('get_csrf_token')) {
        if (!defined('IN_SIMPLERISK')) {
            define('IN_SIMPLERISK', true);
        }
        require_once realpath(__DIR__ . '/../csrf.php');
    }

    return get_csrf_token();
}

function ce_render_ai_decision_panel_styles_once(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    echo "
        <style>
            .ce-ai-decision-panel .nav-tabs .nav-link { font-size: 0.85rem; padding: 0.35rem 0.75rem; }
            .ce-ai-decision-panel .ce-ai-confidence-badge { font-size: 0.75rem; }
            .ce-ai-scenario-card { border: 1px solid #dee2e6; border-radius: 0.375rem; padding: 0.65rem 0.75rem; margin-bottom: 0.5rem; }
            .ce-ai-scenario-card.ce-ai-scenario-best { border-color: #0d6efd; background: #f8fbff; }
            .ce-ai-scenario-card .ce-ai-scenario-label { font-weight: 600; font-size: 0.85rem; }
            .ce-ai-why-list { margin: 0; padding-left: 1.1rem; font-size: 0.8rem; }
            .ce-ai-panel-loading { opacity: 0.55; pointer-events: none; }
            .ce-ai-align-yes { color: #198754; }
            .ce-ai-align-no { color: #dc3545; }
            .ce-ai-skeleton { background: linear-gradient(90deg, #f0f0f0 25%, #e8e8e8 50%, #f0f0f0 75%); background-size: 200% 100%; animation: ce-ai-shimmer 1.2s infinite; border-radius: 4px; height: 0.85rem; margin-bottom: 0.4rem; }
            .ce-ai-skeleton.w-75 { width: 75%; }
            .ce-ai-skeleton.w-50 { width: 50%; }
            @keyframes ce-ai-shimmer { 0% { background-position: 200% 0; } 100% { background-position: -200% 0; } }
        </style>
    ";
}

/**
 * Merged P7 + AI assistant suggestions for unified Decision Intelligence tab (P0.3).
 *
 * @param array<string, mixed>|false $scores
 */
function ce_render_ai_unified_suggestions_content(int $riskDisplayId, $scores = false): void
{
    global $escaper, $lang;

    if ($riskDisplayId <= 0) {
        echo "<p class='text-muted small mb-0'>No risk context for suggestions.</p>";

        return;
    }

    if (!function_exists('ce_normalize_ai_item')) {
        $panel = realpath(__DIR__ . '/../ce_ui/ce_control_recommendations_panel.php');
        if ($panel !== false) {
            require_once $panel;
        }
    }
    if (function_exists('ce_control_recommendations_scripts_once')) {
        ce_control_recommendations_scripts_once();
    }

    if ($scores === false && function_exists('get_risk_scores')) {
        if (!function_exists('get_risk_scores')) {
            $calc = realpath(__DIR__ . '/../risk_calculation.php');
            if ($calc !== false) {
                require_once $calc;
            }
        }
        if (function_exists('get_risk_scores')) {
            $scores = get_risk_scores($riskDisplayId);
        }
    }

    $merged = [];
    if (function_exists('ce_collect_ai_suggestion_items')) {
        $merged = ce_collect_ai_suggestion_items($riskDisplayId, $scores);
    }

    if ($merged === []) {
        echo "<p class='text-muted small mb-0'>No AI suggestions available for this risk yet.</p>";

        return;
    }

    $max = function_exists('ce_ui_max_list_items') ? ce_ui_max_list_items() : 100;
    if (count($merged) > $max) {
        echo "<p class='text-muted small mb-2'>"
            . $escaper->escapeHtml(sprintf($lang['ShowingFirstNItems'] ?? 'Showing first %d items.', $max))
            . '</p>';
        $merged = array_slice($merged, 0, $max);
    }

    $promote_label = $lang['AddToRanked'] ?? 'Add to Ranked';
    $added_label = $lang['AddedToRanked'] ?? 'Queued';

    foreach ($merged as $item) {
        if (!is_array($item)) {
            continue;
        }

        if (function_exists('ce_normalize_ai_item')) {
            $norm = ce_normalize_ai_item($item);
            echo "<div class='ce-ai-item ai-suggestion small border rounded p-2 mb-2'"
                . " data-source='" . $escaper->escapeHtml((string) $norm['source']) . "'>";
            echo "<div class='fw-semibold'>" . $escaper->escapeHtml((string) $norm['name']) . '</div>';
            if ((string) $norm['description'] !== '') {
                echo "<div class='text-muted'>" . $escaper->escapeHtml((string) $norm['description']) . '</div>';
            }
            echo "<button type='button' class='btn btn-sm btn-outline-primary mt-1 ce-promote-control'"
                . " data-id='" . $escaper->escapeHtml((string) $norm['id']) . "'"
                . " data-added-label='" . $escaper->escapeHtml($added_label) . "'>"
                . $escaper->escapeHtml($promote_label) . '</button>';
            echo '</div>';
            continue;
        }

        if (function_exists('ce_render_ai_suggestion_card')) {
            ce_render_ai_suggestion_card($item);
            continue;
        }

        $label = (string) ($item['name'] ?? $item['title'] ?? $item['summary'] ?? '');
        if ($label === '' && isset($item['text'])) {
            $label = is_array($item['text']) ? json_encode($item['text']) : (string) $item['text'];
        }
        if ($label === '') {
            $label = json_encode($item, JSON_UNESCAPED_UNICODE);
        }
        echo "<div class='ai-suggestion small border rounded p-2 mb-2'>"
            . $escaper->escapeHtml($label)
            . '</div>';
    }
}

/**
 * @param array<string, mixed>|false $scores
 * @param string $instance Suffix for DOM ids when multiple panels exist on one page.
 */
function ce_render_ai_decision_panel(int $riskDisplayId, $scores = false, string $instance = 'default'): void
{
    if (!ce_ai_risk_decision_panel_user_can_view() || $riskDisplayId <= 0) {
        return;
    }

    global $escaper;

    ce_render_ai_decision_panel_styles_once();

    $instance = preg_replace('/[^a-z0-9_-]/i', '', $instance) ?: 'default';
    $suffix = ($instance !== '' && $instance !== 'default') ? '-' . $instance : '';

    $csrf = ce_ai_decision_panel_csrf_token();
    $currentScore = null;
    if (is_array($scores)) {
        $currentScore = (float) ($scores['current']['score_display'] ?? $scores['current']['score'] ?? 0);
    }

    $flags = [
        'advisor' => ce_ai_risk_treatment_enabled() ? '1' : '0',
        'simulation' => ce_ai_risk_treatment_simulation_enabled() ? '1' : '0',
        'feedback' => (ce_ai_risk_treatment_decision_feedback_enabled() || ce_ai_risk_treatment_calibration_enabled()) ? '1' : '0',
        'calibration' => ce_ai_risk_treatment_calibration_enabled() ? '1' : '0',
    ];

    $advisorConfigured = '0';
    if (!class_exists('AIConfigRepository')) {
        $aiRepo = realpath(__DIR__ . '/../artificial_intelligence.php');
        if ($aiRepo !== false) {
            require_once $aiRepo;
        }
    }
    if (class_exists('AIConfigRepository') && AIConfigRepository::hasApiKey()) {
        $advisorConfigured = '1';
    }

    $title = 'Decision Intelligence';
    $advisorTab = 'Advisor';
    $simTab = 'Simulation';
    $feedbackTab = 'Feedback';
    $suggestionsTab = 'AI Suggestions';
    $unifiedAi = function_exists('ce_ui_unification_enabled')
        && ce_ui_unification_enabled()
        && function_exists('ce_use_unified_ai_panel')
        && ce_use_unified_ai_panel();

    $panelStatus = 'Ready';
    $panelStatusClass = 'bg-secondary';
    if ($flags['advisor'] === '1' && $advisorConfigured !== '1') {
        $panelStatus = 'Not configured';
        $panelStatusClass = 'bg-warning';
    }

    $advisorInitialHtml = '<p class="text-muted small mb-0">AI advisor is not enabled.</p>';
    if ($flags['advisor'] === '1') {
        if ($advisorConfigured !== '1') {
            $advisorInitialHtml = "<div class='alert alert-warning py-2 mb-0 small'>"
                . "AI provider is not configured. Set an API key in Admin → Artificial Intelligence."
                . '</div>';
        } else {
            $advisorInitialHtml = "<p class='text-muted small mb-0'>"
                . "<i class='fa fa-spinner fa-spin me-1' aria-hidden='true'></i> Loading advisor…"
                . '</p>';
        }
    }

    $apiBase = defined('BASE_URL') ? rtrim((string) BASE_URL, '/') : '';
    $apiUrl = $apiBase . '/api/ce_ai_treatment.php';

    $panelId = 'ce-ai-decision-panel' . $suffix;
    $csrfId = 'ce_ai_treatment_csrf_token' . $suffix;
    $tabAdvisor = 'ce-ai-tab-advisor' . $suffix;
    $tabSim = 'ce-ai-tab-simulation' . $suffix;
    $tabFeedback = 'ce-ai-tab-feedback' . $suffix;
    $tabSuggestions = 'ce-ai-tab-suggestions' . $suffix;
    $paneAdvisor = 'ce-ai-pane-advisor' . $suffix;
    $paneSim = 'ce-ai-pane-simulation' . $suffix;
    $paneFeedback = 'ce-ai-pane-feedback' . $suffix;
    $paneSuggestions = 'ce-ai-pane-suggestions' . $suffix;

    // Treatment tab: outer chrome matches intel collapsible (degradation policy); skip nested card header.
    $intel_chrome = ($instance === 'treatment');
    $panel_class = $intel_chrome
        ? 'ce-ai-decision-panel ce-ai-decision-panel--intel border-0 shadow-none mb-0'
        : 'ce-ai-decision-panel card border-secondary mt-2 mb-2';

    echo "
        <div id='" . $escaper->escapeHtml($panelId) . "' class='" . $escaper->escapeHtml($panel_class) . "'
            data-panel-instance='" . $escaper->escapeHtml($instance) . "'
            data-risk-id='" . $escaper->escapeHtml((string) $riskDisplayId) . "'
            data-api-url='" . $escaper->escapeHtml($apiUrl) . "'
            data-advisor-enabled='" . $escaper->escapeHtml($flags['advisor']) . "'
            data-advisor-configured='" . $escaper->escapeHtml($advisorConfigured) . "'
            data-simulation-enabled='" . $escaper->escapeHtml($flags['simulation']) . "'
            data-feedback-enabled='" . $escaper->escapeHtml($flags['feedback']) . "'
            data-calibration-enabled='" . $escaper->escapeHtml($flags['calibration']) . "'
            data-current-score='" . $escaper->escapeHtml($currentScore !== null ? (string) $currentScore : '') . "'>
            <input type='hidden' id='" . $escaper->escapeHtml($csrfId) . "' class='ce_ai_treatment_csrf_token' value='" . $escaper->escapeHtml($csrf) . "'>
    ";

    if (!$intel_chrome) {
        echo "
            <div class='card-header py-2 d-flex align-items-center justify-content-between bg-light'>
                <span class='fw-semibold'><i class='fa fa-chart-line text-secondary me-1'></i>" . $escaper->escapeHtml($title) . "</span>
                <span class='badge " . $escaper->escapeHtml($panelStatusClass) . " ce-ai-panel-status small'>" . $escaper->escapeHtml($panelStatus) . "</span>
            </div>
        ";
    } else {
        echo "
            <div class='d-flex justify-content-end mb-2'>
                <span class='badge " . $escaper->escapeHtml($panelStatusClass) . " ce-ai-panel-status small'>" . $escaper->escapeHtml($panelStatus) . "</span>
            </div>
        ";
    }

    echo "
            <div class='" . ($intel_chrome ? 'p-0' : 'card-body p-2') . "'>
                <ul class='nav nav-tabs mb-2 ce-ai-decision-tabs' role='tablist'>
                    <li class='nav-item' role='presentation'>
                        <button class='nav-link active' id='" . $escaper->escapeHtml($tabAdvisor) . "' data-bs-toggle='tab'
                            data-bs-target='#" . $escaper->escapeHtml($paneAdvisor) . "' type='button' role='tab'>"
        . $escaper->escapeHtml($advisorTab) . "</button>
                    </li>
                    <li class='nav-item' role='presentation'>
                        <button class='nav-link' id='" . $escaper->escapeHtml($tabSim) . "' data-bs-toggle='tab'
                            data-bs-target='#" . $escaper->escapeHtml($paneSim) . "' type='button' role='tab'>"
        . $escaper->escapeHtml($simTab) . "</button>
                    </li>
                    <li class='nav-item' role='presentation'>
                        <button class='nav-link' id='" . $escaper->escapeHtml($tabFeedback) . "' data-bs-toggle='tab'
                            data-bs-target='#" . $escaper->escapeHtml($paneFeedback) . "' type='button' role='tab'>"
        . $escaper->escapeHtml($feedbackTab) . "</button>
                    </li>
    ";
    if ($unifiedAi) {
        echo "
                    <li class='nav-item' role='presentation'>
                        <button class='nav-link' id='" . $escaper->escapeHtml($tabSuggestions) . "' data-bs-toggle='tab'
                            data-bs-target='#" . $escaper->escapeHtml($paneSuggestions) . "' type='button' role='tab'>"
            . $escaper->escapeHtml($suggestionsTab) . "</button>
                    </li>
        ";
    }
    echo "
                </ul>
                <div class='tab-content'>
                    <div class='tab-pane fade show active' id='" . $escaper->escapeHtml($paneAdvisor) . "' role='tabpanel'>
                        <div class='ce-ai-advisor-content'>" . $advisorInitialHtml . "</div>
                    </div>
                    <div class='tab-pane fade' id='" . $escaper->escapeHtml($paneSim) . "' role='tabpanel'>
                        <div class='ce-ai-simulation-content text-muted small'>Open this tab to compare scenarios.</div>
                    </div>
                    <div class='tab-pane fade' id='" . $escaper->escapeHtml($paneFeedback) . "' role='tabpanel'>
                        <div class='ce-ai-feedback-content text-muted small'>Open this tab to view decision feedback.</div>
                    </div>
    ";
    if ($unifiedAi) {
        echo "
                    <div class='tab-pane fade' id='" . $escaper->escapeHtml($paneSuggestions) . "' role='tabpanel'>
                        <div class='ce-ai-suggestions-content'>";
        ce_render_ai_unified_suggestions_content($riskDisplayId, $scores);
        echo "</div>
                    </div>
        ";
    }
    echo "
                </div>
            </div>
        </div>
    ";
}

function ce_render_ai_dashboard_page(): void
{
    global $escaper;

    ce_render_ai_decision_panel_styles_once();

    $csrf = ce_ai_decision_panel_csrf_token();

    $apiBase = defined('BASE_URL') ? rtrim((string) BASE_URL, '/') : '';
    $apiUrl = $apiBase . '/api/ce_ai_treatment.php';

    echo "
        <div class='container-fluid' id='ce-ai-dashboard-page'
            data-api-url='" . $escaper->escapeHtml($apiUrl) . "'>
            <input type='hidden' id='ce_ai_treatment_csrf_token' value='" . $escaper->escapeHtml($csrf) . "'>
            <div class='row mb-3'>
                <div class='col-12'>
                    <h4 class='mb-1'>AI Decision Dashboard</h4>
                    <p class='text-muted small mb-0'>Alignment, decision quality, and calibration signals from treatment decisions.</p>
                </div>
            </div>
            <div class='row g-3 mb-3 ce-ai-kpi-row'>
                <div class='col-md-3'><div class='card'><div class='card-body py-3'><div class='text-muted small'>Alignment</div><div class='fs-4 fw-semibold ce-ai-kpi-alignment'>—</div></div></div></div>
                <div class='col-md-3'><div class='card'><div class='card-body py-3'><div class='text-muted small'>Quality</div><div class='fs-4 fw-semibold ce-ai-kpi-quality'>—</div></div></div></div>
                <div class='col-md-3'><div class='card'><div class='card-body py-3'><div class='text-muted small'>Confidence</div><div class='fs-4 fw-semibold ce-ai-kpi-confidence'>—</div></div></div></div>
                <div class='col-md-3'><div class='card'><div class='card-body py-3'><div class='text-muted small'>Decisions</div><div class='fs-4 fw-semibold ce-ai-kpi-decisions'>—</div></div></div></div>
            </div>
            <div class='row g-3 mb-3'>
                <div class='col-lg-6'>
                    <div class='card h-100'>
                        <div class='card-header py-2 fw-semibold'>Decision Quality Over Time</div>
                        <div class='card-body'><canvas id='ce-ai-chart-quality' height='180'></canvas></div>
                    </div>
                </div>
                <div class='col-lg-6'>
                    <div class='card h-100'>
                        <div class='card-header py-2 fw-semibold'>AI vs Human Alignment</div>
                        <div class='card-body'><canvas id='ce-ai-chart-alignment' height='180'></canvas></div>
                    </div>
                </div>
            </div>
            <div class='row g-3'>
                <div class='col-lg-6'>
                    <div class='card h-100'>
                        <div class='card-header py-2 fw-semibold'>Top Deviations</div>
                        <div class='card-body p-0'>
                            <div class='table-responsive'>
                                <table class='table table-sm table-striped mb-0 ce-ai-deviations-table'>
                                    <thead><tr><th>Risk ID</th><th>Delta</th><th>Quality</th><th>Samples</th></tr></thead>
                                    <tbody></tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
                <div class='col-lg-6'>
                    <div class='card h-100'>
                        <div class='card-header py-2 fw-semibold'>Pattern Signals</div>
                        <ul class='list-group list-group-flush ce-ai-patterns-list'></ul>
                    </div>
                </div>
            </div>
        </div>
    ";
}
