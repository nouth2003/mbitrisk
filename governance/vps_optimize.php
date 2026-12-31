<?php
/* VPS Optimization Script for manage_leaders.php */
error_reporting(E_ALL);
ini_set('display_errors', 1);

echo "<h2>VPS Optimization Check</h2>";

// Set optimized PHP settings for VPS
ini_set('memory_limit', '512M');
ini_set('max_execution_time', 300);
ini_set('max_input_time', 300);
ini_set('post_max_size', '32M');
ini_set('upload_max_filesize', '32M');

echo "<h3>PHP Configuration Optimizations Applied</h3>";
echo "<p>Memory limit: " . ini_get('memory_limit') . "</p>";
echo "<p>Max execution time: " . ini_get('max_execution_time') . " seconds</p>";
echo "<p>Max input time: " . ini_get('max_input_time') . " seconds</p>";
echo "<p>Post max size: " . ini_get('post_max_size') . "</p>";
echo "<p>Upload max file size: " . ini_get('upload_max_filesize') . "</p>";

// Test database connection with timeout
echo "<h3>Database Connection Test with Timeout</h3>";
$start_time = microtime(true);

try {
    require_once(realpath(__DIR__ . '/../includes/functions.php'));
    
    // Set database timeout
    $db = db_open();
    
    // Set a timeout for the database connection
    $db->setAttribute(PDO::ATTR_TIMEOUT, 10);
    
    $end_time = microtime(true);
    $connection_time = round(($end_time - $start_time) * 1000, 2);
    
    echo "<p>✓ Database connection established in {$connection_time}ms</p>";
    
    // Test query performance
    $query_start = microtime(true);
    $stmt = $db->prepare("SELECT COUNT(*) as count FROM user WHERE enabled = 1");
    $stmt->execute();
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    $query_end = microtime(true);
    $query_time = round(($query_end - $query_start) * 1000, 2);
    
    echo "<p>✓ User query executed in {$query_time}ms - Found {$result['count']} enabled users</p>";
    
    // Test the specific queries used in manage_leaders.php
    $query_start = microtime(true);
    $stmt = $db->prepare("SELECT t.value, t.name, t.team_leader_user_id, u.name as leader_name FROM teams t LEFT JOIN user u ON t.team_leader_user_id = u.value ORDER BY t.name ASC");
    $stmt->execute();
    $teams = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $query_end = microtime(true);
    $query_time = round(($query_end - $query_start) * 1000, 2);
    
    echo "<p>✓ Teams query executed in {$query_time}ms - Found " . count($teams) . " teams</p>";
    
    db_close($db);
    
} catch (Exception $e) {
    echo "<p style='color: red;'>✗ Database error: " . $e->getMessage() . "</p>";
}

// Check file permissions
echo "<h3>File Permissions Check</h3>";
$files_to_check = [
    __DIR__ . '/../includes/functions.php',
    __DIR__ . '/../includes/renderutils.php',
    __DIR__ . '/../includes/review_cycles.php',
    __DIR__ . '/../includes/authenticate.php',
    __DIR__ . '/../config.php'
];

foreach ($files_to_check as $file) {
    if (file_exists($file)) {
        $perms = substr(sprintf('%o', fileperms($file)), -4);
        $readable = is_readable($file) ? "✓" : "✗";
        echo "<p>{$readable} {$file}: {$perms}</p>";
    } else {
        echo "<p style='color: red;'>✗ Missing: {$file}</p>";
    }
}

// Memory usage check
echo "<h3>Memory Usage</h3>";
$memory_usage = memory_get_usage(true);
$memory_peak = memory_get_peak_usage(true);
echo "<p>Current memory usage: " . round($memory_usage / 1024 / 1024, 2) . " MB</p>";
echo "<p>Peak memory usage: " . round($memory_peak / 1024 / 1024, 2) . " MB</p>";

echo "<h3>Recommendations</h3>";
echo "<ul>";
echo "<li>Ensure database server is on the same network as VPS for low latency</li>";
echo "<li>Check MySQL server max_connections and wait_timeout settings</li>";
echo "<li>Verify PHP session.save_path is writable and has sufficient space</li>";
echo "<li>Consider using Redis/Memcached for session storage on VPS</li>";
echo "<li>Monitor VPS resources (CPU, RAM, disk I/O) during page load</li>";
echo "</ul>";

?>
