<?php

function ce_ai_use_new_provider_layer(): bool
{
    $setting = get_setting('ai_use_new_provider_layer', false, false);

    return $setting === true || $setting === 'true' || $setting === '1' || $setting === 1;
}

function ce_ai_fallback_to_legacy_enabled(): bool
{
    $setting = get_setting('ai_fallback_to_legacy', false, false);

    if ($setting === false) {
        return true;
    }

    return $setting === true || $setting === 'true' || $setting === '1' || $setting === 1;
}

function ce_ai_debug_context_enabled(): bool
{
    $setting = get_setting('ai_debug_context', false, false);

    return $setting === true || $setting === 'true' || $setting === '1' || $setting === 1;
}

function ce_ai_decision_logging_enabled(): bool
{
    $setting = get_setting('ai_decision_log_enabled', false, false);

    return $setting === true || $setting === 'true' || $setting === '1' || $setting === 1;
}

function ce_ai_control_history_enabled(): bool
{
    $setting = get_setting('ai_control_analysis_history_enabled', false, false);

    return $setting === true || $setting === 'true' || $setting === '1' || $setting === 1;
}

function ce_ai_raw_analysis_storage_enabled(): bool
{
    $setting = get_setting('ai_raw_analysis_storage_enabled', false, false);

    if ($setting === false || $setting === null || $setting === '') {
        return true;
    }

    return $setting === true || $setting === 'true' || $setting === '1' || $setting === 1;
}

function ce_ai_analysis_diff_enabled(): bool
{
    $setting = get_setting('ai_analysis_diff_enabled', false, false);

    if ($setting === false || $setting === null || $setting === '') {
        return true;
    }

    return $setting === true || $setting === 'true' || $setting === '1' || $setting === 1;
}

function ce_ai_history_retention_enabled(): bool
{
    $setting = get_setting('ai_history_retention_enabled', false, false);

    return $setting === true || $setting === 'true' || $setting === '1' || $setting === 1;
}

function ce_ai_pareto_optimization_enabled(): bool
{
    $setting = get_setting('ai_pareto_optimization_enabled', false, false);

    return $setting === true || $setting === 'true' || $setting === '1' || $setting === 1;
}

function ce_ai_portfolio_optimization_enabled(): bool
{
    $setting = get_setting('ai_portfolio_optimization_enabled', false, false);

    return $setting === true || $setting === 'true' || $setting === '1' || $setting === 1;
}

function ce_ai_cross_risk_optimization_enabled(): bool
{
    $setting = get_setting('ai_cross_risk_optimization_enabled', false, false);

    return $setting === true || $setting === 'true' || $setting === '1' || $setting === 1;
}

function ce_ai_risk_treatment_enabled(): bool
{
    $setting = get_setting('ai_risk_treatment_enabled', false, false);

    return $setting === true || $setting === 'true' || $setting === '1' || $setting === 1;
}

function ce_ai_risk_treatment_simulation_enabled(): bool
{
    $setting = get_setting('ai_risk_treatment_simulation_enabled', false, false);

    return $setting === true || $setting === 'true' || $setting === '1' || $setting === 1;
}

function ce_ai_risk_treatment_dashboard_enabled(): bool
{
    $setting = get_setting('ai_risk_treatment_dashboard_enabled', false, false);

    return $setting === true || $setting === 'true' || $setting === '1' || $setting === 1;
}

function ce_ai_risk_treatment_decision_feedback_enabled(): bool
{
    $setting = get_setting('ai_risk_treatment_decision_feedback_enabled', false, false);

    return $setting === true || $setting === 'true' || $setting === '1' || $setting === 1;
}

function ce_ai_risk_treatment_calibration_enabled(): bool
{
    $setting = get_setting('ai_risk_treatment_calibration_enabled', false, false);

    return $setting === true || $setting === 'true' || $setting === '1' || $setting === 1;
}

function ce_ai_coverage_confidence_for_source(string $source): float
{
    switch ($source) {
        case 'manual':
            return 1.0;
        case 'imported':
            return 0.9;
        case 'ai':
            return 0.5;
        case 'inferred':
            return 0.4;
        default:
            return 0.5;
    }
}

/**
 * Adapter: whether a user may access a control under RBAC entity scope.
 */
function rbac_can_access_control(int $userId, int $controlId): bool
{
    if ($userId <= 0 || $controlId <= 0) {
        return false;
    }

    require_once realpath(__DIR__ . '/rbac_unified.php');

    if (rbac_unified_is_system_admin($userId)) {
        return true;
    }

    foreach (rbac_unified_load_user_scopes($userId) as $scope) {
        if (($scope['scope_type'] ?? '') === 'GLOBAL') {
            return true;
        }
    }

    if (function_exists('rbac_can') && rbac_can($userId, 'view_all_risks')) {
        return true;
    }

    $db = db_open();
    $stmt = $db->prepare('
        SELECT control_owner
        FROM framework_controls
        WHERE id = :control_id AND deleted = 0
        LIMIT 1
    ');
    $stmt->bindValue(':control_id', $controlId, PDO::PARAM_INT);
    $stmt->execute();
    $controlRow = $stmt->fetch(PDO::FETCH_ASSOC);

    if (is_array($controlRow) && (int) ($controlRow['control_owner'] ?? 0) === $userId) {
        db_close($db);

        return true;
    }

    if (function_exists('get_user_teams') && is_array($controlRow)) {
        $ownerId = (int) ($controlRow['control_owner'] ?? 0);
        if ($ownerId > 0) {
            $userTeams = array_map('intval', (array) get_user_teams($userId));
            $ownerTeams = array_map('intval', (array) get_user_teams($ownerId));
            if ($userTeams !== [] && $ownerTeams !== [] && array_intersect($userTeams, $ownerTeams) !== []) {
                db_close($db);

                return true;
            }
        }
    }

    $riskIds = [];

    if (table_exists('control_risk_coverage')) {
        $stmt = $db->prepare('SELECT risk_id FROM control_risk_coverage WHERE control_id = :control_id');
        $stmt->bindValue(':control_id', $controlId, PDO::PARAM_INT);
        $stmt->execute();
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $riskIds[] = (int) ($row['risk_id'] ?? 0);
        }
    }

    if (table_exists('mitigation_to_controls') && table_exists('mitigations')) {
        $stmt = $db->prepare('
            SELECT DISTINCT m.risk_id
            FROM mitigation_to_controls mtc
            INNER JOIN mitigations m ON m.id = mtc.mitigation_id
            WHERE mtc.control_id = :control_id
        ');
        $stmt->bindValue(':control_id', $controlId, PDO::PARAM_INT);
        $stmt->execute();
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $riskIds[] = (int) ($row['risk_id'] ?? 0);
        }
    }

    db_close($db);

    $riskIds = array_values(array_unique(array_filter($riskIds)));

    if ($riskIds === []) {
        return false;
    }

    if (!function_exists('user_can_access_risk_in_scope')) {
        require_once realpath(__DIR__ . '/../permissions.php');
    }

    foreach ($riskIds as $riskId) {
        if (user_can_access_risk_in_scope($userId, $riskId)) {
            return true;
        }
    }

    return false;
}

function ce_ai_sanitize_log_error(string $error_message): string
{
    $error_message = str_replace(["\r", "\n"], ' ', $error_message);
    $error_message = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $error_message);

    return substr($error_message, 0, 500);
}

function log_ai_event(array $data): void
{
    $allowed = ['provider', 'model', 'latency_ms', 'status', 'error_message'];

    $payload = [
        'timestamp' => time(),
        'provider' => null,
        'model' => null,
        'latency_ms' => null,
        'status' => 'unknown',
        'error_message' => null,
    ];

    foreach ($allowed as $key) {
        if (array_key_exists($key, $data)) {
            $payload[$key] = $data[$key];
        }
    }

    if ($payload['error_message'] !== null && $payload['error_message'] !== '') {
        $payload['error_message'] = ce_ai_sanitize_log_error((string) $payload['error_message']);
    }

    write_debug_log('AI_EVENT: ' . json_encode($payload));

    if (function_exists('update_setting') && isset($payload['status'])) {
        update_setting('ai_last_provider_status', (string) $payload['status']);
    }
}

/**
 * @return array{status: string, provider?: string, model?: string, message?: string}
 */
function ce_ai_test_connection_result($api_key = null): array
{
    $config = AIConfigRepository::toArray();

    if ($api_key !== null) {
        $config['api_key'] = $api_key;
    }

    if (empty($config['api_key'])) {
        return [
            'status' => 'error',
            'message' => 'API key is not configured',
        ];
    }

    $start = microtime(true);

    try {
        $provider = AIProviderFactory::create($config['provider'] ?? null, $config);
        $messages = [
            [
                'role' => 'user',
                'content' => 'Return only OK',
            ],
        ];
        $completion = $provider->complete($messages, AICompletionOptions::withMaxTokens(5));
        $text = trim($completion->text);

        if ($text === '') {
            throw new AIProviderException('Connection test returned empty content');
        }

        log_ai_event([
            'provider' => $provider->getId(),
            'model' => $config['model'] ?? null,
            'latency_ms' => round((microtime(true) - $start) * 1000, 2),
            'status' => 'success',
        ]);

        return [
            'status' => 'ok',
            'provider' => $provider->getId(),
            'model' => (string) ($config['model'] ?? AIConfigRepository::getModel()),
        ];
    } catch (Throwable $e) {
        log_ai_event([
            'provider' => $config['provider'] ?? null,
            'model' => $config['model'] ?? null,
            'latency_ms' => round((microtime(true) - $start) * 1000, 2),
            'status' => 'error',
            'error_message' => $e->getMessage(),
        ]);

        return [
            'status' => 'error',
            'message' => ce_ai_sanitize_log_error($e->getMessage()),
        ];
    }
}

function ce_ai_test_connection($api_key = null): bool
{
    $result = ce_ai_test_connection_result($api_key);

    return ($result['status'] ?? '') === 'ok';
}

/**
 * Whether the user may view embedded AI decision intelligence (panel, dashboard reads).
 * Falls back to legacy ai_access when newer permissions are not yet migrated.
 */
function ce_ai_decision_user_can_view(int $userId): bool
{
    if ($userId <= 0) {
        return false;
    }

    require_once realpath(__DIR__ . '/../rbac_unified.php');

    if (function_exists('rbac_unified_is_system_admin') && rbac_unified_is_system_admin($userId)) {
        return true;
    }

    if (!function_exists('ce_ai_control_intelligence_user_can_manage')) {
        require_once realpath(__DIR__ . '/../../api/v2/includes/ai_control_analysis.php');
    }
    if (ce_ai_control_intelligence_user_can_manage($userId)) {
        return true;
    }

    if (!function_exists('ce_ai_control_intelligence_user_can_view')) {
        require_once realpath(__DIR__ . '/../../api/v2/includes/ai_cross_risk_optimization.php');
    }
    if (ce_ai_control_intelligence_user_can_view($userId)) {
        return true;
    }

    return rbac_can($userId, 'ai_decision_view')
        || rbac_can($userId, 'control_intelligence_view')
        || rbac_can($userId, 'ai_access');
}
