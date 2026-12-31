<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

// Include required files
require_once(realpath(__DIR__ . '/../includes/functions.php'));
require_once(realpath(__DIR__ . '/../includes/authenticate.php'));
require_once(realpath(__DIR__ . '/../includes/permissions.php'));

// Check authentication
if (!isset($_SESSION['uid'])) {
    header('Location: ../index.php');
    exit;
}

// Check if user has permission
if (empty($_SESSION['add_new_controls'])) {
    header('HTTP/1.0 403 Forbidden');
    echo "Access denied. You don't have permission to download templates.";
    exit;
}

// Get requested file
$requested_file = isset($_GET['file']) ? $_GET['file'] : '';

// Whitelist of allowed templates
$allowed_templates = [
    'Control_Import_Template.xlsx' => '/root/Control_Import_Template.xlsx',
    'Control_Fields_Information.xlsx' => '/root/Control_Fields_Information.xlsx'
];

// Validate file
if (!isset($allowed_templates[$requested_file])) {
    header('HTTP/1.0 404 Not Found');
    echo "Template not found.";
    exit;
}

$file_path = $allowed_templates[$requested_file];

// Check if file exists
if (!file_exists($file_path)) {
    header('HTTP/1.0 404 Not Found');
    echo "Template file not found on server.";
    exit;
}

// Set headers for download
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="' . $requested_file . '"');
header('Content-Length: ' . filesize($file_path));
header('Cache-Control: must-revalidate');
header('Pragma: public');

// Output file
readfile($file_path);
exit;
?>


