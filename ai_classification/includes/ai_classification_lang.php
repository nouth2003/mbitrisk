<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/ai_classification_rbac.php'));

/**
 * Translation helper for AI classification strings.
 */
function ai_classify_lang(string $key, string $default = ''): string
{
    global $lang;
    if (isset($lang[$key]) && is_string($lang[$key]) && $lang[$key] !== '') {
        return $lang[$key];
    }

    return $default !== '' ? $default : $key;
}

function ai_classify_lang_esc(string $key, string $default = ''): string
{
    static $escaper = null;
    if ($escaper === null && function_exists('get_htmlspecialchars')) {
        $escaper = true;
    }

    $value = ai_classify_lang($key, $default);

    if (function_exists('htmlspecialchars')) {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }

    return $value;
}