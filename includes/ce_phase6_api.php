<?php

declare(strict_types=1);

/**
 * Phase 6 API — simulate CE, marginal impact, optimization, explain.
 */

require_once __DIR__ . '/ce_phase6_optimization.php';

function ce_phase6_api_parse_body(): array
{
    $raw = file_get_contents('php://input');
    $body = json_decode($raw !== false ? $raw : '', true);

    return is_array($body) ? $body : $_POST;
}

function ce_phase6_api_require_risk_id(array $source): int
{
    if (!function_exists('risk_api_require_risk_id')) {
        require_once __DIR__ . '/risk_id_helper.php';
    }
    if (!array_key_exists('risk_id', $source) && array_key_exists('id', $source)) {
        $source['risk_id'] = $source['id'];
    }

    return risk_api_require_risk_id($source['risk_id'] ?? 0, 'ce_phase6');
}

function ce_phase6_api_guard(int $risk_id): void
{
    if (function_exists('api_guard_risk_view')) {
        api_guard_risk_view($risk_id);
    } elseif (!check_risk_access_permission($risk_id)) {
        global $lang, $escaper;
        json_response(403, $escaper->escapeHtml($lang['NoPermission'] ?? 'Permission denied.'), null);
        exit;
    }
}

/**
 * POST /api/risk/simulate_ce
 */
function api_risk_simulate_ce(): void
{
    global $lang, $escaper;

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        json_response(405, 'Method not allowed.', null);
        return;
    }

    $body = ce_phase6_api_parse_body();
    $risk_id = ce_phase6_api_require_risk_id($body);
    if ($risk_id <= 0) {
        json_response(400, $escaper->escapeHtml($lang['InvalidParameters'] ?? 'Invalid parameters.'), null);
        return;
    }

    ce_phase6_api_guard($risk_id);

    $planned = array_values(array_map('intval', (array) ($body['planned_controls'] ?? $body['planned_control_ids'] ?? [])));
    $result = ce_phase6_simulate_ce($risk_id, $planned);
    if (empty($result['ok'])) {
        json_response(400, (string) ($result['error'] ?? 'simulation_failed'), $result);
        return;
    }

    json_response(200, '', $result);
}

/**
 * GET /api/risk/marginal-impact?risk_id=
 */
function api_risk_marginal_impact(): void
{
    global $lang, $escaper;

    $body = array_merge($_GET, ce_phase6_api_parse_body());
    $risk_id = ce_phase6_api_require_risk_id($body);
    if ($risk_id <= 0) {
        json_response(400, $escaper->escapeHtml($lang['InvalidParameters'] ?? 'Invalid parameters.'), null);
        return;
    }

    ce_phase6_api_guard($risk_id);
    $persist = !empty($body['persist']);
    $impacts = ce_phase6_compute_marginal_impacts($risk_id, $persist);

    json_response(200, '', [
        'ok' => true,
        'risk_id' => $risk_id,
        'impacts' => $impacts,
        'top_controls' => array_slice($impacts, 0, 3),
        'ce_pipeline_version' => CE_PIPELINE_VERSION,
    ]);
}

/**
 * POST /api/risk/optimize-controls
 */
function api_risk_optimize_controls(): void
{
    global $lang, $escaper;

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        json_response(405, 'Method not allowed.', null);
        return;
    }

    $body = ce_phase6_api_parse_body();
    $risk_id = ce_phase6_api_require_risk_id($body);
    if ($risk_id <= 0) {
        json_response(400, $escaper->escapeHtml($lang['InvalidParameters'] ?? 'Invalid parameters.'), null);
        return;
    }

    ce_phase6_api_guard($risk_id);
    $budget = isset($body['budget']) ? (float) $body['budget'] : 0.0;
    if ($budget <= 0) {
        json_response(400, $escaper->escapeHtml($lang['InvalidParameters'] ?? 'Budget required.'), null);
        return;
    }

    $result = ce_phase6_optimize_risk($risk_id, $budget);
    json_response(200, '', array_merge(['ok' => true], $result));
}

/**
 * GET /api/risk/ce-explain?risk_id=
 */
function api_risk_ce_explain(): void
{
    global $lang, $escaper;

    $body = array_merge($_GET, ce_phase6_api_parse_body());
    $risk_id = ce_phase6_api_require_risk_id($body);
    if ($risk_id <= 0) {
        json_response(400, $escaper->escapeHtml($lang['InvalidParameters'] ?? 'Invalid parameters.'), null);
        return;
    }

    ce_phase6_api_guard($risk_id);
    $explain = ce_phase6_build_explanation($risk_id);
    json_response(200, '', $explain);
}

/**
 * GET /api/risk/audit-explain?risk_id=
 *
 * Structured CE-native audit explain (virtual baseline, contribution table, breakdown %).
 */
function api_risk_audit_explain(): void
{
    global $lang, $escaper;

    $body = array_merge($_GET, ce_phase6_api_parse_body());
    $risk_id = ce_phase6_api_require_risk_id($body);
    if ($risk_id <= 0) {
        json_response(400, $escaper->escapeHtml($lang['InvalidParameters'] ?? 'Invalid parameters.'), null);
        return;
    }

    ce_phase6_api_guard($risk_id);
    if (!function_exists('ce_risk_audit_explain_build')) {
        require_once __DIR__ . '/ce_risk_audit_explain.php';
    }
    json_response(200, '', ce_risk_audit_explain_build($risk_id));
}

/**
 * GET /api/risk/phase6-intelligence?risk_id=
 */
function api_risk_phase6_intelligence(): void
{
    global $lang, $escaper;

    $body = array_merge($_GET, ce_phase6_api_parse_body());
    $risk_id = ce_phase6_api_require_risk_id($body);
    if ($risk_id <= 0) {
        json_response(400, $escaper->escapeHtml($lang['InvalidParameters'] ?? 'Invalid parameters.'), null);
        return;
    }

    ce_phase6_api_guard($risk_id);
    json_response(200, '', ce_phase6_risk_intelligence_package($risk_id));
}

/**
 * POST /api/risk/portfolio-optimize
 */
function api_risk_portfolio_optimize(): void
{
    global $lang, $escaper;

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        json_response(405, 'Method not allowed.', null);
        return;
    }

    $body = ce_phase6_api_parse_body();
    $risk_ids = array_values(array_unique(array_filter(array_map('intval', (array) ($body['risk_ids'] ?? [])))));
    if ($risk_ids === [] && isset($body['risk_id'])) {
        $rid = ce_phase6_api_require_risk_id($body);
        if ($rid > 0) {
            $risk_ids = [$rid];
        }
    }
    $budget = isset($body['budget']) ? (float) $body['budget'] : 0.0;
    if ($risk_ids === [] || $budget <= 0) {
        json_response(400, $escaper->escapeHtml($lang['InvalidParameters'] ?? 'Invalid parameters.'), null);
        return;
    }

    foreach ($risk_ids as $rid) {
        ce_phase6_api_guard($rid);
    }

    $result = ce_phase6_portfolio_optimize($risk_ids, $budget);
    json_response(empty($result['ok']) ? 500 : 200, '', $result);
}
