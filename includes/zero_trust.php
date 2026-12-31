<?php
/**
 * Zero Trust Level 4 Access Control Architecture
 * 
 * Core Principle: "Never trust, always verify — every request must be continuously validated with context."
 * 
 * This file implements Zero Trust as an overlay layer to the existing RBAC/ABAC system.
 * It does not break existing functionality but adds continuous validation capabilities.
 */

/**
 * Get Request Security Context
 * 
 * Captures and returns the security context for the current request.
 * This context is immutable per request and includes all relevant security signals.
 *
 * @return array Security context object
 */
function get_request_security_context() {
    // Get current user ID
    $user_id = isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0;
    
    // Get IP address
    $ip_address = $_SERVER['REMOTE_ADDR'] ?? 'UNKNOWN';
    
    // Get user agent
    $user_agent = $_SERVER['HTTP_USER_AGENT'] ?? 'UNKNOWN';
    
    // Get session ID
    $session_id = session_id() ?: 'NO_SESSION';
    
    // Get request time
    $request_time = microtime(true);
    $request_time_iso = date('Y-m-d H:i:s', (int)$request_time);
    
    // Get geo/location (if available from headers or IP geolocation)
    $geo_location = get_request_geo_location($ip_address);
    
    // Generate device fingerprint (hash-based)
    $device_fingerprint = generate_device_fingerprint($ip_address, $user_agent);
    
    // Build immutable context object
    $context = [
        'user_id' => $user_id,
        'ip_address' => $ip_address,
        'user_agent' => $user_agent,
        'session_id' => $session_id,
        'request_time' => $request_time,
        'request_time_iso' => $request_time_iso,
        'geo_location' => $geo_location,
        'device_fingerprint' => $device_fingerprint,
        'context_id' => generate_context_id($user_id, $session_id, $request_time)
    ];
    
    return $context;
}

/**
 * Get Request Geo Location
 * 
 * Attempts to determine the geographic location of the request.
 * Uses IP geolocation if available, or headers.
 *
 * @param string $ip_address IP address
 * @return array Geo location data
 */
function get_request_geo_location($ip_address) {
    $geo = [
        'country' => null,
        'region' => null,
        'city' => null,
        'latitude' => null,
        'longitude' => null,
        'source' => 'NOT_AVAILABLE'
    ];
    
    // Check for geo headers (if behind proxy/CDN)
    if (isset($_SERVER['HTTP_CF_IPCOUNTRY'])) {
        $geo['country'] = $_SERVER['HTTP_CF_IPCOUNTRY'];
        $geo['source'] = 'CLOUDFLARE_HEADER';
    } elseif (isset($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        // Could implement IP geolocation here if needed
        $geo['source'] = 'PROXY_HEADER';
    }
    
    // For now, return minimal geo data
    // In production, integrate with IP geolocation service
    return $geo;
}

/**
 * Generate Device Fingerprint
 * 
 * Creates a hash-based device fingerprint from IP and user agent.
 * This helps identify device changes and potential session hijacking.
 *
 * @param string $ip_address IP address
 * @param string $user_agent User agent string
 * @return string Device fingerprint hash
 */
function generate_device_fingerprint($ip_address, $user_agent) {
    $fingerprint_data = $ip_address . '|' . $user_agent;
    return hash('sha256', $fingerprint_data);
}

/**
 * Generate Context ID
 * 
 * Creates a unique identifier for this specific request context.
 * Used for tracking and audit purposes.
 *
 * @param int $user_id User ID
 * @param string $session_id Session ID
 * @param int $request_time Request timestamp
 * @return string Unique context ID
 */
function generate_context_id($user_id, $session_id, $request_time) {
    $context_data = $user_id . '|' . $session_id . '|' . $request_time . '|' . microtime(true);
    return 'ctx_' . hash('sha256', $context_data);
}

/**
 * Security Context Class
 * 
 * Immutable object representing the security context of a request.
 * Provides type-safe access to context data.
 */
class SecurityContext {
    private $context;
    private $created_at;
    
    public function __construct(array $context) {
        $this->context = $context;
        $this->created_at = time();
    }
    
    /**
     * Get context value by key
     */
    public function get($key) {
        return $this->context[$key] ?? null;
    }
    
    /**
     * Get all context data
     */
    public function toArray() {
        return $this->context;
    }
    
    /**
     * Get context as JSON
     */
    public function toJson() {
        return json_encode($this->context, JSON_PRETTY_PRINT);
    }
    
    /**
     * Check if context is valid
     */
    public function isValid() {
        return !empty($this->context['user_id']) && 
               !empty($this->context['session_id']) &&
               !empty($this->context['device_fingerprint']);
    }
    
    /**
     * Get context ID
     */
    public function getContextId() {
        return $this->context['context_id'] ?? null;
    }
}

/**
 * Continuous Authentication Validation
 * 
 * Validates that the current authentication context is still trusted.
 * Replaces "login trust" with continuous validation.
 *
 * @param int $user_id User ID to validate
 * @param array $context Current security context
 * @return array Result with decision (TRUSTED/SUSPICIOUS/DENY) and reason
 */
function validate_continuous_auth($user_id, $context) {
    $result = [
        'decision' => 'TRUSTED',
        'reason' => 'Authentication validated',
        'checks' => []
    ];
    
    // Get stored session context (simulated with session for now)
    // In production, this would check against a trusted session store
    $stored_session_id = $_SESSION['zt_session_id'] ?? null;
    $stored_ip_address = $_SESSION['zt_ip_address'] ?? null;
    $stored_user_agent = $_SESSION['zt_user_agent'] ?? null;
    
    // Check 1: Session mismatch
    if ($stored_session_id !== null && $context['session_id'] !== $stored_session_id) {
        $result['decision'] = 'DENY';
        $result['reason'] = 'SESSION_MISMATCH: Session ID changed unexpectedly';
        $result['checks'][] = [
            'check' => 'SESSION_MISMATCH',
            'result' => 'DENY',
            'expected' => $stored_session_id,
            'actual' => $context['session_id']
        ];
        return $result;
    }
    
    $result['checks'][] = [
        'check' => 'SESSION_MISMATCH',
        'result' => 'PASS'
    ];
    
    // Check 2: IP change detection
    if ($stored_ip_address !== null && $context['ip_address'] !== $stored_ip_address) {
        $result['decision'] = 'SUSPICIOUS';
        $result['reason'] = 'IP_CHANGE: IP address changed from ' . $stored_ip_address . ' to ' . $context['ip_address'];
        $result['checks'][] = [
            'check' => 'IP_CHANGE',
            'result' => 'SUSPICIOUS',
            'expected' => $stored_ip_address,
            'actual' => $context['ip_address']
        ];
        return $result;
    }
    
    $result['checks'][] = [
        'check' => 'IP_CHANGE',
        'result' => 'PASS'
    ];
    
    // Check 3: User agent change detection
    if ($stored_user_agent !== null && $context['user_agent'] !== $stored_user_agent) {
        $result['decision'] = 'SUSPICIOUS';
        $result['reason'] = 'USER_AGENT_CHANGE: User agent changed unexpectedly';
        $result['checks'][] = [
            'check' => 'USER_AGENT_CHANGE',
            'result' => 'SUSPICIOUS',
            'expected' => $stored_user_agent,
            'actual' => $context['user_agent']
        ];
        return $result;
    }
    
    $result['checks'][] = [
        'check' => 'USER_AGENT_CHANGE',
        'result' => 'PASS'
    ];
    
    // Store current context for next validation (first time only)
    if ($stored_session_id === null) {
        $_SESSION['zt_session_id'] = $context['session_id'];
        $_SESSION['zt_ip_address'] = $context['ip_address'];
        $_SESSION['zt_user_agent'] = $context['user_agent'];
        $result['reason'] = 'FIRST_REQUEST: Context stored for continuous validation';
    }
    
    return $result;
}

/**
 * Store Trusted Session Context
 * 
 * Stores the initial trusted context for continuous validation.
 * Should be called after successful authentication.
 *
 * @param array $context Security context to store
 */
function store_trusted_session_context($context) {
    $_SESSION['zt_session_id'] = $context['session_id'];
    $_SESSION['zt_ip_address'] = $context['ip_address'];
    $_SESSION['zt_user_agent'] = $context['user_agent'];
    $_SESSION['zt_context_stored_at'] = time();
}

/**
 * Clear Trusted Session Context
 * 
 * Clears the stored trusted context (e.g., on logout).
 */
function clear_trusted_session_context() {
    unset($_SESSION['zt_session_id']);
    unset($_SESSION['zt_ip_address']);
    unset($_SESSION['zt_user_agent']);
    unset($_SESSION['zt_context_stored_at']);
}

/**
 * Calculate Risk Score
 * 
 * Calculates a risk score based on context, authentication result, and access result.
 * Returns a score (0-100) and risk level (LOW/MEDIUM/HIGH).
 *
 * @param array $context Security context
 * @param array $auth_result Authentication validation result
 * @param array $access_result JIT access result
 * @return array Risk score and level
 */
function calculate_risk_score($context, $auth_result, $access_result) {
    $risk_score = 0;
    $risk_factors = [];
    
    // Base risk factors from context
    $risk_factors['context'] = [];
    
    // Geo-location risk (if country is unusual)
    if (isset($context['geo_location']['country'])) {
        $high_risk_countries = ['CN', 'RU', 'KP', 'IR'];
        if (in_array($context['geo_location']['country'], $high_risk_countries)) {
            $risk_score += 20;
            $risk_factors['context'][] = 'HIGH_RISK_COUNTRY';
        }
    }
    
    // Time-based risk (unusual hours)
    $hour = (int)date('H', (int)$context['request_time']);
    if ($hour < 6 || $hour > 22) {
        $risk_score += 10;
        $risk_factors['context'][] = 'UNUSUAL_TIME';
    }
    
    // Authentication risk factors
    $risk_factors['auth'] = [];
    
    if ($auth_result['decision'] === 'SUSPICIOUS') {
        $risk_score += 30;
        $risk_factors['auth'][] = 'SUSPICIOUS_AUTH';
    }
    
    if (isset($auth_result['checks'])) {
        foreach ($auth_result['checks'] as $check) {
            if (isset($check['result']) && $check['result'] === 'SUSPICIOUS') {
                if ($check['check'] === 'IP_CHANGE') {
                    $risk_score += 15;
                    $risk_factors['auth'][] = 'IP_CHANGE_DETECTED';
                }
                if ($check['check'] === 'USER_AGENT_CHANGE') {
                    $risk_score += 10;
                    $risk_factors['auth'][] = 'USER_AGENT_CHANGE_DETECTED';
                }
            }
        }
    }
    
    // Access risk factors
    $risk_factors['access'] = [];
    
    if ($access_result['decision'] === 'DENY') {
        $risk_score += 25;
        $risk_factors['access'][] = 'ACCESS_DENIED';
    }
    
    if ($access_result['decision'] === 'SUSPICIOUS') {
        $risk_score += 15;
        $risk_factors['access'][] = 'ACCESS_SUSPICIOUS';
    }
    
    // Cap risk score at 100
    $risk_score = min($risk_score, 100);
    
    // Determine risk level
    $risk_level = 'LOW';
    if ($risk_score >= 50) {
        $risk_level = 'HIGH';
    } elseif ($risk_score >= 25) {
        $risk_level = 'MEDIUM';
    }
    
    return [
        'score' => $risk_score,
        'level' => $risk_level,
        'factors' => $risk_factors
    ];
}

/**
 * Get Adaptive Access Response
 * 
 * Returns the adaptive response based on risk level.
 *
 * @param string $risk_level Risk level (LOW/MEDIUM/HIGH)
 * @return array Adaptive response with action and requirements
 */
function get_adaptive_access_response($risk_level) {
    switch ($risk_level) {
        case 'LOW':
            return [
                'action' => 'ALLOW',
                'requirements' => [],
                'message' => 'Normal access granted'
            ];
        case 'MEDIUM':
            return [
                'action' => 'REQUIRE_MFA',
                'requirements' => ['MFA_VERIFICATION'],
                'message' => 'Medium risk detected - MFA verification required'
            ];
        case 'HIGH':
            return [
                'action' => 'DENY',
                'requirements' => [],
                'message' => 'High risk detected - access denied'
            ];
        default:
            return [
                'action' => 'DENY',
                'requirements' => [],
                'message' => 'Unknown risk level - access denied'
            ];
    }
}

/**
 * Evaluate Risk-Based Adaptive Access
 * 
 * Combines JIT access evaluation with risk-based adaptive responses.
 *
 * @param int $user_id User ID
 * @param array $risk Risk data
 * @param array $context Security context
 * @param string $action Action to perform
 * @return array Complete evaluation with risk score and adaptive response
 */
function evaluate_risk_adaptive_access($user_id, $risk, $context, $action = 'view') {
    // First, get JIT access result
    $jit_result = RiskPolicy::evaluateJITAccess($user_id, $risk, $context, $action);
    
    // Extract auth result from JIT checks
    $auth_result = ['decision' => 'TRUSTED', 'checks' => []];
    foreach ($jit_result['checks'] as $check) {
        if ($check['check'] === 'CONTINUOUS_AUTH') {
            $auth_result['decision'] = $check['result'];
            $auth_result['checks'] = [$check];
            break;
        }
    }
    
    // Calculate risk score
    $risk_score_result = calculate_risk_score($context, $auth_result, $jit_result);
    
    // Get adaptive response
    $adaptive_response = get_adaptive_access_response($risk_score_result['level']);
    
    // Combine results
    $result = [
        'jit_result' => $jit_result,
        'risk_score' => $risk_score_result['score'],
        'risk_level' => $risk_score_result['level'],
        'risk_factors' => $risk_score_result['factors'],
        'adaptive_response' => $adaptive_response,
        'final_decision' => $adaptive_response['action'],
        'allowed' => $adaptive_response['action'] === 'ALLOW' || $adaptive_response['action'] === 'REQUIRE_MFA'
    ];
    
    return $result;
}

/**
 * Zero Trust Enforcement Gate
 * 
 * Central enforcement point for all access decisions.
 * Calls all previous layers in order and enforces final decision.
 *
 * Layer Execution Order:
 * 1. Context Layer - Get request security context
 * 2. Auth Layer - Validate continuous authentication
 * 3. JIT Layer - Just-In-Time access validation
 * 4. Risk Layer - Risk-based adaptive access
 * 5. Enforcement - Apply final decision
 *
 * @param int $user_id User ID
 * @param array $risk Risk data
 * @param string $action Action to perform (view, edit, delete, etc.)
 * @return array Complete enforcement result with all layer outputs
 */
function zero_trust_enforcement_gate($user_id, $risk, $action = 'view') {
    $enforcement_result = [
        'allowed' => false,
        'decision' => 'DENY',
        'reason' => 'UNKNOWN',
        'layer_results' => [],
        'layer_order' => [],
        'enforced_at' => time()
    ];
    
    // ============================================
    // LAYER 1: Context Layer
    // ============================================
    $enforcement_result['layer_order'][] = 'CONTEXT';
    $context = get_request_security_context();
    $enforcement_result['layer_results']['context'] = [
        'status' => 'SUCCESS',
        'context_id' => $context['context_id'],
        'user_id' => $context['user_id'],
        'ip_address' => $context['ip_address'],
        'session_id' => $context['session_id']
    ];
    
    // ============================================
    // LAYER 2: Auth Layer (Continuous Authentication)
    // ============================================
    $enforcement_result['layer_order'][] = 'AUTH';
    $auth_result = validate_continuous_auth($user_id, $context);
    $enforcement_result['layer_results']['auth'] = [
        'status' => $auth_result['decision'],
        'reason' => $auth_result['reason'],
        'checks' => $auth_result['checks']
    ];
    
    // If auth denies, block immediately
    if ($auth_result['decision'] === 'DENY') {
        $enforcement_result['decision'] = 'DENY';
        $enforcement_result['reason'] = 'AUTH_LAYER_DENIED: ' . $auth_result['reason'];
        $enforcement_result['allowed'] = false;
        $enforcement_result['layer_results']['auth']['blocked'] = true;
        return $enforcement_result;
    }
    
    // ============================================
    // LAYER 3: JIT Layer (Just-In-Time Access)
    // ============================================
    $enforcement_result['layer_order'][] = 'JIT';
    $jit_result = RiskPolicy::evaluateJITAccess($user_id, $risk, $context, $action);
    $enforcement_result['layer_results']['jit'] = [
        'status' => $jit_result['decision'],
        'reason' => $jit_result['reason'],
        'allowed' => $jit_result['allowed'],
        'checks' => $jit_result['checks']
    ];
    
    // If JIT denies, block immediately
    if ($jit_result['decision'] === 'DENY') {
        $enforcement_result['decision'] = 'DENY';
        $enforcement_result['reason'] = 'JIT_LAYER_DENIED: ' . $jit_result['reason'];
        $enforcement_result['allowed'] = false;
        $enforcement_result['layer_results']['jit']['blocked'] = true;
        return $enforcement_result;
    }
    
    // ============================================
    // LAYER 4: Risk Layer (Risk-Based Adaptive Access)
    // ============================================
    $enforcement_result['layer_order'][] = 'RISK';
    $risk_result = evaluate_risk_adaptive_access($user_id, $risk, $context, $action);
    $enforcement_result['layer_results']['risk'] = [
        'status' => $risk_result['risk_level'],
        'risk_score' => $risk_result['risk_score'],
        'adaptive_action' => $risk_result['adaptive_response']['action'],
        'adaptive_message' => $risk_result['adaptive_response']['message'],
        'risk_factors' => $risk_result['risk_factors']
    ];
    
    // ============================================
    // LAYER 5: Enforcement
    // ============================================
    $enforcement_result['layer_order'][] = 'ENFORCEMENT';
    
    // Apply final decision based on adaptive response
    $adaptive_action = $risk_result['adaptive_response']['action'];
    
    if ($adaptive_action === 'DENY') {
        $enforcement_result['decision'] = 'DENY';
        $enforcement_result['reason'] = 'RISK_LAYER_DENIED: ' . $risk_result['adaptive_response']['message'];
        $enforcement_result['allowed'] = false;
    } elseif ($adaptive_action === 'REQUIRE_MFA') {
        $enforcement_result['decision'] = 'REQUIRE_MFA';
        $enforcement_result['reason'] = 'RISK_LAYER_REQUIRES_MFA: ' . $risk_result['adaptive_response']['message'];
        $enforcement_result['allowed'] = true; // Allow but require MFA
    } else {
        $enforcement_result['decision'] = 'ALLOW';
        $enforcement_result['reason'] = 'ALL_LAYERS_PASSED: Access granted';
        $enforcement_result['allowed'] = true;
    }
    
    $enforcement_result['layer_results']['enforcement'] = [
        'status' => $enforcement_result['decision'],
        'allowed' => $enforcement_result['allowed'],
        'reason' => $enforcement_result['reason']
    ];
    
    return $enforcement_result;
}
