<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
* License, v. 2.0. If a copy of the MPL was not distributed with this
* file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Setup RBAC Menu Tables
 * Run this script to create the RBAC database tables
 */

// Load environment variables
$env_file = realpath(__DIR__ . '/../.env');
if ($env_file && file_exists($env_file)) {
    $lines = file($env_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        if (strpos(trim($line), '#') === 0) continue;
        list($name, $value) = explode('=', $line, 2);
        $_ENV[trim($name)] = trim($value);
    }
}

$host = $_ENV['MYSQL_HOST'] ?? 'mbrisk-db';
$port = $_ENV['MYSQL_PORT'] ?? '3306';
$dbname = $_ENV['MYSQL_DATABASE'] ?? 'mbriskdata';
$username = $_ENV['MYSQL_USER'] ?? 'mbriskuser';
$password = $_ENV['MYSQL_PASSWORD'] ?? '';

try {
    $pdo = new PDO("mysql:host=$host;port=$port;dbname=$dbname", $username, $password);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    
    echo "Connected to database successfully.\n";
    
    // Read SQL file
    $sql_file = realpath(__DIR__ . '/rbac_menu_tables.sql');
    if (!$sql_file || !file_exists($sql_file)) {
        die("SQL file not found: rbac_menu_tables.sql\n");
    }
    
    $sql = file_get_contents($sql_file);
    
    // Split SQL statements
    $statements = explode(';', $sql);
    
    foreach ($statements as $statement) {
        $statement = trim($statement);
        if (empty($statement)) continue;
        
        try {
            $pdo->exec($statement);
            echo "Executed: " . substr($statement, 0, 50) . "...\n";
        } catch (PDOException $e) {
            echo "Error executing statement: " . $e->getMessage() . "\n";
        }
    }
    
    echo "\nRBAC tables setup completed successfully.\n";
    
} catch (PDOException $e) {
    die("Connection failed: " . $e->getMessage() . "\n");
}
