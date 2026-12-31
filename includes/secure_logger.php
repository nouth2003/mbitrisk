<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Secure Logger Library
 * 
 * Provides tamper-proof audit logging with SHA256 hash chain
 * Any modification to logs will break the hash chain and be detectable
 */

if (!defined('IN_SIMPLERISK')) {
    exit;
}

/**
 * Secure log entry with hash chain
 *
 * @param string $message Log message
 * @param string $level Log level (INFO, WARNING, ERROR, ALERT)
 * @param array $context Additional context data
 * @return bool True if logged successfully
 */
function secure_log($message, $level = 'INFO', $context = []) {
    $log_file = '/var/log/simplerisk_secure.log';

    // Fallback to application directory if /var/log is not writable
    if (!is_writable(dirname($log_file))) {
        $log_file = __DIR__ . '/../logs/secure.log';

        // Create logs directory if it doesn't exist
        if (!is_dir(dirname($log_file))) {
            @mkdir(dirname($log_file), 0700, true);
        }
    }

    $prev_hash = '';

    // Get previous hash from last line
    $entry_count = 0;
    if (file_exists($log_file)) {
        $lines = @file($log_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines && !empty($lines)) {
            $entry_count = count($lines);
            $last_entry = end($lines);
            $parts = explode('|', $last_entry);
            $prev_hash = end($parts);
        }
    }

    // Build log entry
    $timestamp = date('c');
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $user_id = isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0;
    $username = isset($_SESSION['user']) ? $_SESSION['user'] : 'anonymous';

    // Add context to message
    if (!empty($context)) {
        $message .= ' | Context: ' . json_encode($context);
    }

    $data = $timestamp . '|' . $level . '|' . $ip . '|' . $user_id . '|' . $username . '|' . $message . '|' . $prev_hash;
    $hash = hash('sha256', $data);

    $log_entry = $data . '|' . $hash . PHP_EOL;

    // Write to log file
    $result = @file_put_contents($log_file, $log_entry, FILE_APPEND | LOCK_EX);

    // Log anchoring: Every 100 entries, send hash to syslog/database
    if ($result !== false && ($entry_count + 1) % 100 === 0) {
        anchor_log_hash($hash, $entry_count + 1);
    }

    // Also send to syslog if available
    if (function_exists('syslog')) {
        $syslog_priority = match($level) {
            'ALERT' => LOG_ALERT,
            'ERROR' => LOG_ERR,
            'WARNING' => LOG_WARNING,
            default => LOG_INFO
        };
        @openlog('simplerisk', LOG_PID, LOG_AUTH);
        @syslog($syslog_priority, "[{$level}] {$message}");
        @closelog();
    }
    
    return $result !== false;
}

/**
 * Anchor log hash to external storage (syslog/database)
 * This ensures logs cannot be fully erased without detection
 *
 * @param string $hash Current log hash
 * @param int $entry_count Current entry number
 */
function anchor_log_hash($hash, $entry_count) {
    // Send to syslog with special marker
    if (function_exists('syslog')) {
        @openlog('simplerisk-anchor', LOG_PID, LOG_AUTH);
        @syslog(LOG_NOTICE, "LOG_ANCHOR: entry={$entry_count} hash={$hash}");
        @closelog();
    }

    // Optionally store in database if available
    try {
        if (function_exists('db_open') && function_exists('db_close')) {
            $db = db_open();

            // Create log_anchors table if it doesn't exist
            $db->exec("CREATE TABLE IF NOT EXISTS log_anchors (
                id INT AUTO_INCREMENT PRIMARY KEY,
                entry_count INT NOT NULL,
                hash VARCHAR(64) NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX (entry_count)
            )");

            // Insert anchor
            $stmt = $db->prepare("INSERT INTO log_anchors (entry_count, hash) VALUES (:entry_count, :hash)");
            $stmt->execute([
                ':entry_count' => $entry_count,
                ':hash' => $hash
            ]);

            // Clean old anchors (keep last 1000)
            $db->exec("DELETE FROM log_anchors WHERE id < (SELECT MAX(id) FROM log_anchors) - 1000");

            db_close($db);
        }
    } catch (Exception $e) {
        // Silently fail if database not available
    }
}

/**
 * Verify log integrity
 * 
 * @param string $log_file Path to log file
 * @return array Result with 'valid' boolean and 'broken_at' line number if invalid
 */
function verify_log_integrity($log_file = null) {
    if ($log_file === null) {
        $log_file = '/var/log/simplerisk_secure.log';
        if (!file_exists($log_file)) {
            $log_file = __DIR__ . '/../logs/secure.log';
        }
    }
    
    if (!file_exists($log_file)) {
        return ['valid' => true, 'message' => 'Log file does not exist yet'];
    }
    
    $lines = file($log_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (empty($lines)) {
        return ['valid' => true, 'message' => 'Log file is empty'];
    }
    
    $prev_hash = '';
    
    foreach ($lines as $line_num => $line) {
        $parts = explode('|', $line);
        
        if (count($parts) < 8) {
            return ['valid' => false, 'broken_at' => $line_num + 1, 'reason' => 'Invalid log format'];
        }
        
        $stored_hash = array_pop($parts);
        $data = implode('|', $parts) . '|' . $prev_hash;
        $calculated_hash = hash('sha256', $data);
        
        if ($stored_hash !== $calculated_hash) {
            return ['valid' => false, 'broken_at' => $line_num + 1, 'reason' => 'Hash mismatch'];
        }
        
        $prev_hash = $stored_hash;
    }
    
    return ['valid' => true, 'message' => 'Log integrity verified'];
}

/**
 * Get recent log entries
 * 
 * @param int $limit Number of entries to return
 * @return array Log entries
 */
function get_recent_logs($limit = 50) {
    $log_file = '/var/log/simplerisk_secure.log';
    if (!file_exists($log_file)) {
        $log_file = __DIR__ . '/../logs/secure.log';
    }
    
    if (!file_exists($log_file)) {
        return [];
    }
    
    $lines = array_slice(file($log_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES), -$limit);
    
    $entries = [];
    foreach ($lines as $line) {
        $parts = explode('|', $line, 8);
        if (count($parts) >= 7) {
            $entries[] = [
                'timestamp' => $parts[0],
                'level' => $parts[1],
                'ip' => $parts[2],
                'user_id' => $parts[3],
                'username' => $parts[4],
                'message' => $parts[5]
            ];
        }
    }
    
    return array_reverse($entries);
}
