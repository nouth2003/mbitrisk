<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once(realpath(__DIR__ . '/../../includes/api_secure_full.php'));
require_once(realpath(__DIR__ . '/../../vrm/includes/vrm_signed_documents.php'));

header('Content-Type: application/json; charset=UTF-8');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

$user_id = api_secure_init(true);

/** @var array<string, mixed> $input */
$input = $_POST;
$raw_body = file_get_contents('php://input');
$content_type = (string) ($_SERVER['CONTENT_TYPE'] ?? '');
if ($raw_body !== '' && stripos($content_type, 'application/json') !== false) {
    $decoded = json_decode($raw_body, true);
    if (is_array($decoded)) {
        $input = $decoded;
    }
}

$assessment_id = (int) ($input['assessment_id'] ?? 0);
$document_id = trim((string) ($input['document_id'] ?? ''));
$signed_at = trim((string) ($input['signed_at'] ?? ''));
$verification_url = trim((string) ($input['verification_url'] ?? ''));

if ($assessment_id <= 0 || $document_id === '' || $signed_at === '' || $verification_url === '') {
    http_response_code(400);
    echo json_encode(['error' => 'Required fields are missing']);
    exit;
}

$db = @mysqli_connect(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int) DB_PORT);
if ($db === false) {
    http_response_code(500);
    echo json_encode(['error' => 'Database connection failed']);
    exit;
}

$assessment = vrm_assessment_load_context($db, $assessment_id);
mysqli_close($db);

if ($assessment === null) {
    http_response_code(404);
    echo json_encode(['error' => 'Assessment not found']);
    exit;
}

if (!rbac_can_save_signed_vrm_document($user_id, $assessment)) {
    if (function_exists('vrm_log_unauthorized_access')) {
        require_once(realpath(__DIR__ . '/../../vrm/includes/vrm_api_security.php'));
        vrm_log_unauthorized_access('save_signed_document', $assessment_id, ['entity_type' => 'vrm_assessment']);
    }
    http_response_code(403);
    echo json_encode(['error' => 'Access denied']);
    exit;
}

$result = vrm_save_signed_document($user_id, $assessment_id, $document_id, $signed_at, $verification_url);

if (empty($result['success'])) {
    http_response_code(400);
    echo json_encode(['error' => (string) ($result['error'] ?? 'Failed to save signed document')]);
    exit;
}

echo json_encode(['success' => true]);
