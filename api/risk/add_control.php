<?php

declare(strict_types=1);

require_once realpath(__DIR__ . '/../../includes/functions.php');
require_once realpath(__DIR__ . '/../../includes/authenticate.php');
require_once realpath(__DIR__ . '/../../includes/control_lifecycle_api.php');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => 'method_not_allowed']);
    exit;
}

controlLifecycleAddControlResponse();
