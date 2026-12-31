<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/_assignment_common.php'));

if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'POST'], true)) {
    vrm_assignment_api_fail('Method not allowed', 405, 'get_user_contact');
}

$actor_id = api_secure_init(false);
$input = vrm_assignment_api_input();
$assessment_id = vrm_sanitize_int($input['assessment_id'] ?? 0, 0);
$target_user_id = vrm_sanitize_int($input['user_id'] ?? $input['id'] ?? 0, 0);

if ($target_user_id <= 0) {
    vrm_assignment_api_fail('user_id is required', 400, 'get_user_contact');
}

$db = vrm_assignment_api_db();
$assessment = vrm_assignment_api_require_assessment($db, $assessment_id, 'get_user_contact', $actor_id);

if (!rbac_can_view_vrm_assessment($actor_id, $assessment)) {
    mysqli_close($db);
    vrm_assignment_api_fail('Assessment not found', 404, 'get_user_contact', $assessment_id);
}

if (!function_exists('get_user_by_id')) {
    require_once(realpath(__DIR__ . '/../../includes/functions.php'));
}

$user = get_user_by_id($target_user_id);
mysqli_close($db);

if (!is_array($user) || empty($user['value'])) {
    vrm_assignment_api_json([
        'success' => false,
        'message' => 'User not found',
    ], 404);
}

$name = trim((string) ($user['name'] ?? ''));
$email = trim((string) ($user['email'] ?? ''));
if (function_exists('try_decrypt')) {
    $decrypted = trim((string) try_decrypt($email));
    if ($decrypted !== '') {
        $email = $decrypted;
    }
}

vrm_assignment_api_json([
    'success' => true,
    'user' => [
        'id' => (int) $user['value'],
        'name' => $name !== '' ? $name : ('User #' . $target_user_id),
        'email' => $email,
    ],
]);
