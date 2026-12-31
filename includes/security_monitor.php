<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Security Monitoring Library
 * 
 * Provides real-time security monitoring and attack detection
 * Detects brute force, IDOR scanning, and suspicious API usage
 */

if (!defined('IN_SIMPLERISK')) {
    exit;
}

// Load secure logger if available
if (file_exists(__DIR__ . '/secure_logger.php')) {
    require_once(__DIR__ . '/secure_logger.php');
}

/**
 * Track failed login attempts per IP and username with progressive delay
 *
 * @param string $ip IP address
 * @param string $username Username attempted
 * @return array Result with 'should_block' bool and 'delay_seconds' int
 */
function detect_bruteforce($ip, $username = '') {
    $cache_file = __DIR__ . '/../cache/security_monitor.json';
    $cache_dir = dirname($cache_file);

    // Create cache directory if it doesn't exist
    if (!is_dir($cache_dir)) {
        @mkdir($cache_dir, 0700, true);
    }

    // Load existing tracking data
    $tracking = [];
    if (file_exists($cache_file)) {
        $data = @file_get_contents($cache_file);
        if ($data) {
            $tracking = json_decode($data, true) ?: [];
        }
    }

    $now = time();
    $window = 300; // 5 minutes
    $threshold = 5; // 5 attempts

    // Initialize combined IP + username tracking
    $key = $username ? "{$ip}_{$username}" : $ip;
    if (!isset($tracking['failed_logins'][$key])) {
        $tracking['failed_logins'][$key] = [];
    }

    // Clean old entries outside time window
    $tracking['failed_logins'][$key] = array_filter($tracking['failed_logins'][$key], function($entry) use ($now, $window) {
        return ($now - $entry['time']) < $window;
    });

    // Add current failed attempt
    $tracking['failed_logins'][$key][] = [
        'time' => $now,
        'username' => $username,
        'ip' => $ip,
        'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? 'unknown'
    ];

    // Check threshold and calculate progressive delay
    $attempt_count = count($tracking['failed_logins'][$key]);
    $should_block = $attempt_count >= $threshold;

    // Progressive delay: 2^attempts seconds (exponential backoff)
    $delay_seconds = 0;
    if ($attempt_count > 0) {
        $delay_seconds = min(pow(2, $attempt_count - 1), 60); // Max 60 seconds delay
    }

    // Log alert if threshold exceeded
    if ($should_block && function_exists('secure_log')) {
        secure_log("SECURITY ALERT: Brute force detected from IP {$ip} username {$username} - {$attempt_count} attempts in 5 minutes", 'ALERT', [
            'ip' => $ip,
            'username' => $username,
            'attempts' => $attempt_count,
            'delay_seconds' => $delay_seconds
        ]);

        // Send external alert
        send_security_alert('brute_force', [
            'ip' => $ip,
            'username' => $username,
            'attempts' => $attempt_count,
            'delay_seconds' => $delay_seconds
        ]);
    }

    // Save tracking data
    @file_put_contents($cache_file, json_encode($tracking), LOCK_EX);

    return [
        'should_block' => $should_block,
        'delay_seconds' => $delay_seconds,
        'attempt_count' => $attempt_count
    ];
}

/**
 * Track resource access patterns for IDOR detection
 * 
 * @param int $user_id User ID
 * @param string $resource_type Type of resource (risk, asset, document, etc.)
 * @param int $resource_id Resource ID accessed
 * @return bool True if suspicious pattern detected
 */
function detect_idor_pattern($user_id, $resource_type, $resource_id) {
    $cache_file = __DIR__ . '/../cache/security_monitor.json';
    
    // Load existing tracking data
    $tracking = [];
    if (file_exists($cache_file)) {
        $data = @file_get_contents($cache_file);
        if ($data) {
            $tracking = json_decode($data, true) ?: [];
        }
    }
    
    $now = time();
    $window = 60; // 1 minute
    $threshold = 10; // 10 different resources
    
    // Initialize user tracking if not exists
    $key = "{$user_id}_{$resource_type}";
    if (!isset($tracking['resource_access'][$key])) {
        $tracking['resource_access'][$key] = [];
    }
    
    // Clean old entries outside time window
    $tracking['resource_access'][$key] = array_filter($tracking['resource_access'][$key], function($entry) use ($now, $window) {
        return ($now - $entry['time']) < $window;
    });
    
    // Add current access
    $tracking['resource_access'][$key][] = [
        'time' => $now,
        'resource_id' => $resource_id,
        'ip' => $_SERVER['REMOTE_ADDR'] ?? 'unknown'
    ];
    
    // Check for suspicious pattern (many different resources in short time)
    $unique_resources = count(array_unique(array_column($tracking['resource_access'][$key], 'resource_id')));
    $is_suspicious = $unique_resources >= $threshold;
    
    // Log alert if suspicious pattern detected
    if ($is_suspicious && function_exists('secure_log')) {
        secure_log("SECURITY ALERT: Possible IDOR scanning by user {$user_id} - accessed {$unique_resources} different {$resource_type} resources in 1 minute", 'ALERT', [
            'user_id' => $user_id,
            'resource_type' => $resource_type,
            'unique_resources' => $unique_resources,
            'resource_ids' => array_unique(array_column($tracking['resource_access'][$key], 'resource_id'))
        ]);

        // Send external alert
        send_security_alert('idor_scan', [
            'user_id' => $user_id,
            'resource_type' => $resource_type,
            'unique_resources' => $unique_resources,
            'resource_ids' => array_unique(array_column($tracking['resource_access'][$key], 'resource_id'))
        ]);
    }
    
    // Save tracking data
    @file_put_contents($cache_file, json_encode($tracking), LOCK_EX);
    
    return $is_suspicious;
}

/**
 * Track API call frequency for abuse detection
 * 
 * @param string $endpoint API endpoint
 * @param int $user_id User ID (optional)
 * @return bool True if rate limit exceeded
 */
function detect_api_abuse($endpoint, $user_id = null) {
    $cache_file = __DIR__ . '/../cache/security_monitor.json';
    
    // Load existing tracking data
    $tracking = [];
    if (file_exists($cache_file)) {
        $data = @file_get_contents($cache_file);
        if ($data) {
            $tracking = json_decode($data, true) ?: [];
        }
    }
    
    $now = time();
    $window = 60; // 1 minute
    $threshold = 100; // 100 requests per minute
    
    // Initialize endpoint tracking
    $key = $user_id ? "{$endpoint}_user_{$user_id}" : $endpoint;
    if (!isset($tracking['api_calls'][$key])) {
        $tracking['api_calls'][$key] = [];
    }
    
    // Clean old entries outside time window
    $tracking['api_calls'][$key] = array_filter($tracking['api_calls'][$key], function($entry) use ($now, $window) {
        return ($now - $entry['time']) < $window;
    });
    
    // Add current API call
    $tracking['api_calls'][$key][] = [
        'time' => $now,
        'ip' => $_SERVER['REMOTE_ADDR'] ?? 'unknown',
        'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? 'unknown'
    ];
    
    // Check threshold
    $call_count = count($tracking['api_calls'][$key]);
    $is_abusive = $call_count >= $threshold;
    
    // Log alert if abusive pattern detected
    if ($is_abusive && function_exists('secure_log')) {
        secure_log("SECURITY ALERT: API abuse detected on endpoint {$endpoint} - {$call_count} requests in 1 minute", 'ALERT', [
            'endpoint' => $endpoint,
            'user_id' => $user_id,
            'request_count' => $call_count
        ]);

        // Send external alert
        send_security_alert('api_abuse', [
            'endpoint' => $endpoint,
            'user_id' => $user_id,
            'request_count' => $call_count
        ]);
    }
    
    // Save tracking data
    @file_put_contents($cache_file, json_encode($tracking), LOCK_EX);
    
    return $is_abusive;
}

/**
 * Check if IP is blocked due to security violations
 * 
 * @param string $ip IP address
 * @return bool True if IP is blocked
 */
function is_ip_blocked($ip) {
    $cache_file = __DIR__ . '/../cache/security_monitor.json';
    
    if (!file_exists($cache_file)) {
        return false;
    }
    
    $tracking = json_decode(@file_get_contents($cache_file), true) ?: [];
    
    // Check if IP is in blocked list
    if (isset($tracking['blocked_ips'][$ip])) {
        $block_time = $tracking['blocked_ips'][$ip]['time'];
        $block_duration = 3600; // 1 hour block
        
        // Remove block if expired
        if ((time() - $block_time) > $block_duration) {
            unset($tracking['blocked_ips'][$ip]);
            @file_put_contents($cache_file, json_encode($tracking), LOCK_EX);
            return false;
        }
        
        return true;
    }
    
    return false;
}

/**
 * Block an IP address
 * 
 * @param string $ip IP address to block
 * @param string $reason Reason for blocking
 */
function block_ip($ip, $reason = 'Security violation') {
    $cache_file = __DIR__ . '/../cache/security_monitor.json';
    
    // Load existing tracking data
    $tracking = [];
    if (file_exists($cache_file)) {
        $data = @file_get_contents($cache_file);
        if ($data) {
            $tracking = json_decode($data, true) ?: [];
        }
    }
    
    // Add to blocked list
    $tracking['blocked_ips'][$ip] = [
        'time' => time(),
        'reason' => $reason
    ];
    
    // Log the block
    if (function_exists('secure_log')) {
        secure_log("SECURITY ACTION: IP {$ip} blocked - Reason: {$reason}", 'ALERT', [
            'ip' => $ip,
            'reason' => $reason
        ]);
    }
    
    // Save tracking data
    @file_put_contents($cache_file, json_encode($tracking), LOCK_EX);
}

/**
 * Send security alert via email or webhook
 *
 * @param string $event_type Type of security event (brute_force, idor_scan, api_abuse)
 * @param array $details Event details
 * @return bool True if alert sent successfully
 */
function send_security_alert($event_type, $details = []) {
    $alert_config = [
        'enabled' => true,
        'email' => get_setting('security_alert_email', ''),
        'webhook_url' => get_setting('security_webhook_url', ''),
        'webhook_format' => 'slack' // or 'discord', 'generic'
    ];

    if (!$alert_config['enabled']) {
        return false;
    }

    $timestamp = date('c');
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $user_agent = $_SERVER['HTTP_USER_AGENT'] ?? 'unknown';

    $alert_data = [
        'timestamp' => $timestamp,
        'event_type' => $event_type,
        'ip' => $ip,
        'user_agent' => $user_agent,
        'details' => $details
    ];

    // Send email alert
    if (!empty($alert_config['email']) && function_exists('mail')) {
        $subject = "[SECURITY ALERT] {$event_type} detected";
        $message = "Security Event: {$event_type}\n";
        $message .= "Timestamp: {$timestamp}\n";
        $message .= "IP: {$ip}\n";
        $message .= "User Agent: {$user_agent}\n";
        $message .= "Details: " . json_encode($details, JSON_PRETTY_PRINT);

        $headers = "From: security-alerts@simplerisk\r\n";
        $headers .= "Content-Type: text/plain; charset=UTF-8\r\n";

        @mail($alert_config['email'], $subject, $message, $headers);
    }

    // Send webhook alert
    if (!empty($alert_config['webhook_url'])) {
        $payload = match($alert_config['webhook_format']) {
            'slack' => [
                'text' => ":warning: Security Alert: {$event_type}",
                'attachments' => [[
                    'color' => 'danger',
                    'fields' => [
                        ['title' => 'Event Type', 'value' => $event_type, 'short' => true],
                        ['title' => 'IP Address', 'value' => $ip, 'short' => true],
                        ['title' => 'Timestamp', 'value' => $timestamp, 'short' => true],
                        ['title' => 'Details', 'value' => json_encode($details), 'short' => false]
                    ]
                ]]
            ],
            'discord' => [
                'embeds' => [[
                    'title' => "Security Alert: {$event_type}",
                    'color' => 16711680,
                    'fields' => [
                        ['name' => 'IP Address', 'value' => $ip],
                        ['name' => 'Timestamp', 'value' => $timestamp],
                        ['name' => 'Details', 'value' => json_encode($details)]
                    ]
                ]]
            ],
            default => $alert_data
        };

        $ch = curl_init($alert_config['webhook_url']);
        curl_setopt($ch, CURLOPT_POST, 1);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 5);
        @curl_exec($ch);
        curl_close($ch);
    }

    return true;
}

/**
 * Get security monitoring statistics
 *
 * @return array Statistics
 */
function get_security_stats() {
    $cache_file = __DIR__ . '/../cache/security_monitor.json';
    
    if (!file_exists($cache_file)) {
        return [
            'failed_logins' => 0,
            'blocked_ips' => 0,
            'api_abuse' => 0,
            'idor_scans' => 0
        ];
    }
    
    $tracking = json_decode(@file_get_contents($cache_file), true) ?: [];
    
    $stats = [
        'failed_logins' => 0,
        'blocked_ips' => isset($tracking['blocked_ips']) ? count($tracking['blocked_ips']) : 0,
        'api_abuse' => 0,
        'idor_scans' => 0
    ];
    
    // Count failed logins
    if (isset($tracking['failed_logins'])) {
        foreach ($tracking['failed_logins'] as $attempts) {
            $stats['failed_logins'] += count($attempts);
        }
    }
    
    // Count API abuse incidents
    if (isset($tracking['api_calls'])) {
        foreach ($tracking['api_calls'] as $calls) {
            if (count($calls) >= 100) {
                $stats['api_abuse']++;
            }
        }
    }
    
    // Count IDOR scans
    if (isset($tracking['resource_access'])) {
        foreach ($tracking['resource_access'] as $accesses) {
            if (count(array_unique(array_column($accesses, 'resource_id'))) >= 10) {
                $stats['idor_scans']++;
            }
        }
    }
    
    return $stats;
}
