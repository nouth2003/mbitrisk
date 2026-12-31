<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/ai_classification_rbac.php'));

/**
 * Log unauthorized or suspicious API access.
 *
 * @param array<string, mixed> $context
 */
function ai_classify_log_security_anomaly(string $event, array $context = []): void
{
    $payload = array_merge([
        'user_id' => (int) ($_SESSION['uid'] ?? 0),
        'ip' => $_SERVER['REMOTE_ADDR'] ?? null,
        'uri' => $_SERVER['REQUEST_URI'] ?? null,
    ], $context);

    error_log('[AI CLASSIFY SECURITY] ' . $event . ' ' . json_encode($payload));
}

/**
 * Standard log line for rejected RBAC access.
 *
 * @param mixed $entity_id
 * @param array<string, mixed> $extra
 */
function ai_classify_log_unauthorized_access(string $action, $entity_id = null, array $extra = []): void
{
    ai_classify_log_security_anomaly('Unauthorized access attempt', array_merge([
        'action' => $action,
        'entity_id' => $entity_id,
    ], $extra));
}

function ai_classify_sanitize_int($value, int $min = 0, int $max = PHP_INT_MAX): int
{
    $n = (int) $value;
    if ($n < $min) {
        return $min;
    }
    if ($n > $max) {
        return $max;
    }

    return $n;
}

function ai_classify_sanitize_string($value, int $max_len = 5000): string
{
    $s = trim((string) $value);
    if (mb_strlen($s) > $max_len) {
        $s = mb_substr($s, 0, $max_len);
    }

    return $s;
}

function ai_classify_csrf_token(): string
{
    ai_classify_ensure_session();

    if (empty($_SESSION['ai_classify_csrf_token'])) {
        $_SESSION['ai_classify_csrf_token'] = bin2hex(random_bytes(32));
    }

    $_SESSION['csrf_token'] = $_SESSION['ai_classify_csrf_token'];
    $_SESSION['csrf_token_time'] = time();

    return (string) $_SESSION['ai_classify_csrf_token'];
}

function ai_classify_csrf_token_field(): string
{
    $t = htmlspecialchars(ai_classify_csrf_token(), ENT_QUOTES, 'UTF-8');

    return '<input type="hidden" name="csrf_token" value="' . $t . '">';
}

/**
 * Verify CSRF on mutating requests (POST). Terminating on failure.
 */
function ai_classify_verify_csrf(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        return;
    }

    ai_classify_ensure_session();

    $sent = (string) ($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');

    if ($sent !== '') {
        $expected_ai = (string) ($_SESSION['ai_classify_csrf_token'] ?? '');
        if ($expected_ai !== '' && hash_equals($expected_ai, $sent)) {
            return;
        }

        $expected_app = (string) ($_SESSION['csrf_token'] ?? '');
        if ($expected_app !== '' && hash_equals($expected_app, $sent)) {
            return;
        }
    }

    // csrf-magic.js jQuery hook.
    $csrf_magic_name = $GLOBALS['csrf']['input-name'] ?? '__csrf_magic';
    if (!empty($_POST[$csrf_magic_name]) && function_exists('csrf_check')) {
        if (csrf_check(false)) {
            return;
        }
    }

    ai_classify_log_security_anomaly('csrf_validation_failed', [
        'action' => $_POST['action'] ?? '',
        'reason' => $sent === '' ? 'missing' : 'mismatch',
    ]);
    ai_classify_deny_json('Invalid or missing CSRF token', 403);
}

/**
 * Non-terminating CSRF validation for HTML form POST.
 */
function ai_classify_validate_post_csrf(?string $token = null): bool
{
    ai_classify_ensure_session();

    $sent = (string) ($token ?? $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if ($sent === '') {
        $magic = $GLOBALS['csrf']['input-name'] ?? '__csrf_magic';
        $sent = (string) ($_POST[$magic] ?? '');
    }

    if ($sent !== '') {
        $expected_ai = (string) ($_SESSION['ai_classify_csrf_token'] ?? '');
        if ($expected_ai !== '' && hash_equals($expected_ai, $sent)) {
            return true;
        }

        $expected_app = (string) ($_SESSION['csrf_token'] ?? '');
        if ($expected_app !== '' && hash_equals($expected_app, $sent)) {
            return true;
        }
    }

    return false;
}