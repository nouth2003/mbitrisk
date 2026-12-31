<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/_bootstrap.php'));

vrm_action_run(VrmWorkflowService::ACTION_APPROVE, static function (array $input): array {
    $comment = null;
    if (isset($input['comment']) && function_exists('vrm_sanitize_string')) {
        $comment = vrm_sanitize_string($input['comment'], 2000);
    } elseif (isset($input['notes']) && function_exists('vrm_sanitize_string')) {
        $comment = vrm_sanitize_string($input['notes'], 2000);
    } elseif (isset($input['comment'])) {
        $comment = (string) $input['comment'];
    } elseif (isset($input['notes'])) {
        $comment = (string) $input['notes'];
    }

    return array_merge([
        'comment' => $comment,
        'notes' => $comment,
    ], vrm_action_email_fields($input));
});
