<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once __DIR__ . '/ce_optimizer_core.php';
require_once __DIR__ . '/ce_optimizer_simulation.php';
require_once __DIR__ . '/ce_optimizer_solver.php';
require_once __DIR__ . '/ce_optimizer_interaction.php';
require_once __DIR__ . '/ce_optimizer_explain.php';
require_once __DIR__ . '/ce_optimizer_frontier.php';
require_once __DIR__ . '/ce_optimizer_decision_log.php';
require_once __DIR__ . '/ce_optimizer_global.php';

/**
 * Phase 3 — Control Optimization Engine API handlers.
 */

function ce_optimizer_api_parse_body(): array
{
    $raw = file_get_contents('php://input');
    $body = json_decode($raw !== false ? $raw : '', true);

    return is_array($body) ? $body : $_POST;
}

function ce_optimizer_api_require_risk_id(array $source): int
{
    if (!function_exists('risk_api_require_risk_id')) {
        require_once dirname(__DIR__, 2) . '/includes/risk_id_helper.php';
    }
    if (!array_key_exists('risk_id', $source) && array_key_exists('id', $source)) {
        $source['risk_id'] = $source['id'];
    }

    return risk_api_require_risk_id($source['risk_id'] ?? 0, 'ce_optimizer');
}

function ce_optimizer_api_guard(int $risk_id): void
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
 * GET /api/optimizer/impact?risk_id=123
 */
function api_ce_optimizer_impact()
{
    global $lang, $escaper;

    ce_optimizer_ensure_schema();

    $risk_id = ce_optimizer_api_require_risk_id($_GET);
    if ($risk_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['InvalidParameters'] ?? 'Invalid parameters.'), null);
    }

    ce_optimizer_api_guard($risk_id);

    $result = ce_optimizer_compute_impacts($risk_id, ['include_interactions' => true]);
    if ($result === false) {
        return json_response(404, $escaper->escapeHtml($lang['RiskIdDoesNotExist'] ?? 'Risk not found.'), null);
    }

    $result = ce_optimizer_explain_impact_payload($result);

    return json_response(200, '', $result);
}

/**
 * POST /api/optimizer/optimize
 */
function api_ce_optimizer_optimize()
{
    global $lang, $escaper;

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return json_response(405, 'Method not allowed.', null);
    }

    $body = ce_optimizer_api_parse_body();
    $risk_id = ce_optimizer_api_require_risk_id($body);
    if ($risk_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['InvalidParameters'] ?? 'Invalid parameters.'), null);
    }

    ce_optimizer_api_guard($risk_id);

    $budget = isset($body['budget']) ? (float) $body['budget'] : null;
    if ($budget === null || $budget < 0) {
        return json_response(400, $escaper->escapeHtml($lang['InvalidParameters'] ?? 'Budget required.'), null);
    }

    $options = [
        'budget' => $budget,
        'solver' => (string) ($body['solver'] ?? 'auto'),
        'constraints' => is_array($body['constraints'] ?? null) ? $body['constraints'] : [],
        'candidate_controls' => is_array($body['candidate_controls'] ?? null) ? $body['candidate_controls'] : [],
        'use_interactions' => !empty($body['use_interactions']),
        'precompute_interactions' => !empty($body['precompute_interactions']),
        'interaction_top_k' => isset($body['interaction_top_k']) ? (int) $body['interaction_top_k'] : CE_OPT_INTERACTION_TOP_K_DEFAULT,
    ];

    $result = ce_optimizer_optimize($risk_id, $options);
    if ($result === false) {
        return json_response(404, $escaper->escapeHtml($lang['RiskIdDoesNotExist'] ?? 'Risk not found.'), null);
    }
    if (isset($result['error'])) {
        return json_response(400, (string) $result['error'], $result);
    }

    $result = ce_optimizer_explain_optimize_payload($result);

    if (empty($body['skip_decision_log'])) {
        $log_id = ce_optimizer_decision_log_from_optimize($risk_id, $result, 'optimize');
        if ($log_id) {
            $result['decision_log_id'] = $log_id;
        }
    }

    return json_response(200, '', $result);
}

/**
 * POST /api/optimizer/simulate
 */
function api_ce_optimizer_simulate()
{
    global $lang, $escaper;

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return json_response(405, 'Method not allowed.', null);
    }

    $body = ce_optimizer_api_parse_body();
    $risk_id = ce_optimizer_api_require_risk_id($body);
    if ($risk_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['InvalidParameters'] ?? 'Invalid parameters.'), null);
    }

    ce_optimizer_api_guard($risk_id);

    $result = ce_optimizer_run_simulation($risk_id, $body);
    if ($result === false) {
        return json_response(404, $escaper->escapeHtml($lang['RiskIdDoesNotExist'] ?? 'Risk not found.'), null);
    }
    if (isset($result['error'])) {
        return json_response(400, (string) $result['error'], $result);
    }

    return json_response(200, '', $result);
}

/**
 * GET /api/optimizer/interactions?risk_id=123
 */
function api_ce_optimizer_interactions()
{
    global $lang, $escaper;

    ce_optimizer_ensure_schema();

    $risk_id = ce_optimizer_api_require_risk_id($_GET);
    if ($risk_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['InvalidParameters'] ?? 'Invalid parameters.'), null);
    }

    ce_optimizer_api_guard($risk_id);

    $ctx = ce_optimizer_load_context($risk_id);
    if ($ctx === false) {
        return json_response(404, $escaper->escapeHtml($lang['RiskIdDoesNotExist'] ?? 'Risk not found.'), null);
    }

    $top_k = isset($_GET['top_k']) ? (int) $_GET['top_k'] : CE_OPT_INTERACTION_TOP_K_DEFAULT;
    $candidates = [];
    foreach ((array) $ctx['controls'] as $c) {
        $cid = (int) ($c['control_id'] ?? 0);
        if ($cid > 0) {
            $candidates[$cid] = array_merge(['control_id' => $cid], (array) ($c['row'] ?? $c));
        }
    }

    $matrix = ce_opt_interaction_precompute_matrix($ctx, $candidates, $top_k, !empty($_GET['persist']));

    return json_response(200, '', $matrix);
}

/**
 * POST /api/optimizer/interactions/precompute
 */
function api_ce_optimizer_interactions_precompute()
{
    global $lang, $escaper;

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return json_response(405, 'Method not allowed.', null);
    }

    ce_optimizer_ensure_schema();

    $body = ce_optimizer_api_parse_body();
    $risk_id = ce_optimizer_api_require_risk_id($body);
    if ($risk_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['InvalidParameters'] ?? 'Invalid parameters.'), null);
    }

    ce_optimizer_api_guard($risk_id);

    $ctx = ce_optimizer_load_context($risk_id);
    if ($ctx === false) {
        return json_response(404, $escaper->escapeHtml($lang['RiskIdDoesNotExist'] ?? 'Risk not found.'), null);
    }

    $top_k = isset($body['top_k']) ? (int) $body['top_k'] : CE_OPT_INTERACTION_TOP_K_DEFAULT;
    $candidates = [];
    if (is_array($body['candidate_controls'] ?? null) && $body['candidate_controls'] !== []) {
        foreach ($body['candidate_controls'] as $c) {
            if (is_array($c)) {
                $cid = (int) ($c['control_id'] ?? 0);
                if ($cid > 0) {
                    $candidates[$cid] = $c;
                }
            }
        }
    } else {
        foreach ((array) $ctx['controls'] as $c) {
            $cid = (int) ($c['control_id'] ?? 0);
            if ($cid > 0) {
                $candidates[$cid] = array_merge(['control_id' => $cid], (array) ($c['row'] ?? $c));
            }
        }
    }

    $matrix = ce_opt_interaction_precompute_matrix($ctx, $candidates, $top_k, true);

    return json_response(200, '', $matrix);
}

/**
 * GET /api/optimizer/frontier?risk_id=123&budget=50000
 */
function api_ce_optimizer_frontier()
{
    global $lang, $escaper;

    ce_optimizer_ensure_schema();

    $risk_id = ce_optimizer_api_require_risk_id($_GET);
    if ($risk_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['InvalidParameters'] ?? 'Invalid parameters.'), null);
    }

    ce_optimizer_api_guard($risk_id);

    $constraints = [];
    if (!empty($_GET['constraints']) && is_string($_GET['constraints'])) {
        $decoded = json_decode($_GET['constraints'], true);
        if (is_array($decoded)) {
            $constraints = $decoded;
        }
    }

    $options = [
        'budget' => isset($_GET['budget']) ? (float) $_GET['budget'] : 0,
        'constraints' => $constraints,
    ];

    $result = ce_optimizer_build_frontier($risk_id, $options);
    if ($result === false) {
        return json_response(404, $escaper->escapeHtml($lang['RiskIdDoesNotExist'] ?? 'Risk not found.'), null);
    }
    if (isset($result['error']) && empty($result['frontier'])) {
        return json_response(400, (string) $result['error'], $result);
    }

    $result = ce_optimizer_explain_frontier_payload($result);

    return json_response(200, '', $result);
}

/**
 * POST /api/optimizer/decision-log
 */
function api_ce_optimizer_decision_log_write()
{
    global $lang, $escaper;

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return json_response(405, 'Method not allowed.', null);
    }

    ce_optimizer_ensure_schema();

    $body = ce_optimizer_api_parse_body();
    $risk_id = ce_optimizer_api_require_risk_id($body);
    if ($risk_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['InvalidParameters'] ?? 'Invalid parameters.'), null);
    }

    ce_optimizer_api_guard($risk_id);

    $body['risk_id'] = $risk_id;
    $id = ce_optimizer_decision_log_write($body);
    if ($id === null) {
        return json_response(500, 'Failed to write decision log.', null);
    }

    return json_response(200, '', ['id' => $id, 'risk_id' => $risk_id]);
}

/**
 * GET /api/optimizer/decision-log?risk_id=123
 */
function api_ce_optimizer_decision_log_list()
{
    global $lang, $escaper;

    ce_optimizer_ensure_schema();

    $risk_id = ce_optimizer_api_require_risk_id($_GET);
    if ($risk_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['InvalidParameters'] ?? 'Invalid parameters.'), null);
    }

    ce_optimizer_api_guard($risk_id);

    $limit = isset($_GET['limit']) ? (int) $_GET['limit'] : 10;
    $entries = ce_optimizer_decision_log_list($risk_id, $limit);

    return json_response(200, '', [
        'risk_id' => $risk_id,
        'entries' => $entries,
        'last_decision' => $entries[0] ?? null,
    ]);
}

/**
 * POST /api/optimizer/global
 */
function api_ce_optimizer_global()
{
    global $lang, $escaper;

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return json_response(405, 'Method not allowed.', null);
    }

    ce_optimizer_ensure_schema();

    $body = ce_optimizer_api_parse_body();
    $risk_ids = (array) ($body['risk_ids'] ?? []);
    if ($risk_ids === [] && isset($body['risk_id'])) {
        $risk_ids = [(int) $body['risk_id']];
    }

    foreach ($risk_ids as $rid) {
        $rid = (int) $rid;
        if ($rid > 0) {
            ce_optimizer_api_guard($rid);
        }
    }

    $budget = isset($body['budget']) ? (float) $body['budget'] : null;
    if ($budget === null || $budget < 0) {
        return json_response(400, $escaper->escapeHtml($lang['InvalidParameters'] ?? 'Budget required.'), null);
    }

    $options = [
        'budget' => $budget,
        'constraints' => is_array($body['constraints'] ?? null) ? $body['constraints'] : [],
        'solver' => (string) ($body['solver'] ?? 'auto'),
    ];

    $result = ce_optimizer_optimize_global($risk_ids, $options);
    if (isset($result['error'])) {
        return json_response(400, (string) $result['error'], $result);
    }

    $result = ce_optimizer_explain_global_payload($result);

    return json_response(200, '', $result);
}

/**
 * POST /api/optimizer/frontier/apply — log frontier selection + return simulate payload
 */
function api_ce_optimizer_frontier_apply()
{
    global $lang, $escaper;

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return json_response(405, 'Method not allowed.', null);
    }

    ce_optimizer_ensure_schema();

    $body = ce_optimizer_api_parse_body();
    $risk_id = ce_optimizer_api_require_risk_id($body);
    if ($risk_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['InvalidParameters'] ?? 'Invalid parameters.'), null);
    }

    ce_optimizer_api_guard($risk_id);

    $controls = (array) ($body['controls'] ?? $body['add_controls'] ?? []);
    $cost = (float) ($body['cost'] ?? 0);
    $delta_r = (float) ($body['delta_r'] ?? 0);

    $log_id = ce_optimizer_decision_log_write([
        'risk_id' => $risk_id,
        'event_type' => 'frontier_apply',
        'selected_controls' => $controls,
        'total_cost' => $cost,
        'total_delta_r' => $delta_r,
        'reasoning' => (array) ($body['reasoning'] ?? ['User selected a Pareto frontier option']),
        'context_json' => ['source' => 'frontier', 'controls' => $controls],
    ]);

    $sim = null;
    if ($controls !== []) {
        $sim = ce_optimizer_run_simulation($risk_id, ['add_controls' => $controls]);
    }

    return json_response(200, '', [
        'risk_id' => $risk_id,
        'decision_log_id' => $log_id,
        'simulation' => $sim,
    ]);
}

/**
 * Ensure optional optimization columns exist on framework_controls.
 */
function ce_optimizer_ensure_schema(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    if (function_exists('ce_optimizer_decision_log_ensure_schema')) {
        ce_optimizer_decision_log_ensure_schema();
    }

    if (!function_exists('field_exists_in_table')) {
        require_once dirname(__DIR__, 2) . '/includes/functions.php';
    }

    $db = db_open();
    $alters = [
        'cost_estimate' => 'DECIMAL(12,2) DEFAULT NULL',
        'implementation_time_days' => 'INT DEFAULT NULL',
        'control_category' => 'VARCHAR(64) DEFAULT NULL',
        'dependency_group' => 'VARCHAR(64) DEFAULT NULL',
        'requires_control_id' => 'INT DEFAULT NULL',
        'excludes_control_id' => 'INT DEFAULT NULL',
    ];
    foreach ($alters as $col => $def) {
        if (!field_exists_in_table($col, 'framework_controls')) {
            try {
                $db->exec("ALTER TABLE framework_controls ADD COLUMN {$col} {$def}");
            } catch (Throwable $e) {
                // Non-fatal — heuristics still apply.
            }
        }
    }

    if (!field_exists_in_table('risk_id', 'control_interactions')) {
        try {
            $db->exec(
                'CREATE TABLE IF NOT EXISTS control_interactions (
                    risk_id INT NOT NULL,
                    control_id_a INT NOT NULL,
                    control_id_b INT NOT NULL,
                    interaction_score FLOAT NOT NULL DEFAULT 0,
                    interaction_norm FLOAT DEFAULT NULL,
                    interaction_type VARCHAR(16) DEFAULT \'independent\',
                    computed_at DATETIME DEFAULT NULL,
                    PRIMARY KEY (risk_id, control_id_a, control_id_b),
                    KEY idx_ci_risk (risk_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
            );
        } catch (Throwable $e) {
            // Table may already exist with different shape.
        }
    }
    db_close($db);
}
