<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/_bootstrap.php'));

vrm_action_run(VrmWorkflowService::ACTION_ASSIGN_TEAM_LEADER, static function (array $input): array {
    return array_merge([
        'user_id' => function_exists('vrm_sanitize_int')
            ? vrm_sanitize_int($input['user_id'] ?? $input['assigned_user_id'] ?? 0, 0)
            : (int) ($input['user_id'] ?? $input['assigned_user_id'] ?? 0),
        'notes' => isset($input['notes']) && function_exists('vrm_sanitize_string')
            ? vrm_sanitize_string($input['notes'], 2000)
            : ($input['notes'] ?? null),
    ], vrm_action_email_fields($input));
});
