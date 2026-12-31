<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * Load mail.php only after the app bootstrap (language_file, session, etc.).
 */
function mail_config_bootstrap_mail(): void
{
    static $loaded = false;
    if ($loaded) {
        return;
    }

    require_once realpath(__DIR__ . '/mail.php');
    $loaded = true;
}

/**
 * @return array<string, string>
 */
function mail_config_get_settings(): array
{
    mail_config_bootstrap_mail();

    return get_mail_settings();
}

/**
 * System admin (legacy admin flag or unified RBAC) may edit SMTP settings.
 */
function mail_config_user_can_edit(?int $user_id = null): bool
{
    $uid = $user_id ?? (int) ($_SESSION['uid'] ?? 0);
    if ($uid <= 0) {
        return false;
    }

    if (function_exists('rbac_unified_is_system_admin') && rbac_unified_is_system_admin($uid)) {
        return true;
    }

    if (!function_exists('get_user_by_id')) {
        require_once(realpath(__DIR__ . '/functions.php'));
    }

    $user = get_user_by_id($uid);

    return is_array($user) && !empty($user['admin']);
}

/**
 * Encrypt SMTP password when hosted management extra IV is configured.
 */
function mail_config_encrypt_password(string $plain_password): string
{
    if ($plain_password === '') {
        return '';
    }

    $management_extra_iv = get_setting('management_extra_iv');
    if ($management_extra_iv === false) {
        return $plain_password;
    }

    $mgmt = realpath(__DIR__ . '/../extras/management/index.php');
    if ($mgmt && is_readable($mgmt)) {
        require_once $mgmt;
    }

    if (!defined('MANAGEMENT_EXTRA_ENCRYPTION_KEY')) {
        return $plain_password;
    }

    $iv = base64_decode((string) $management_extra_iv, true);
    if ($iv === false || strlen($iv) < 16) {
        return $plain_password;
    }

    $encrypted = openssl_encrypt(
        $plain_password,
        'aes-256-cbc',
        MANAGEMENT_EXTRA_ENCRYPTION_KEY,
        0,
        $iv
    );

    return $encrypted !== false ? $encrypted : $plain_password;
}

/**
 * @return array{valid: bool, errors: array<string, string>, values: array<string, string>}
 */
function mail_config_validate_input(array $input): array
{
    global $lang;

    $errors = [];

    $transport = trim((string) ($input['transport'] ?? ''));
    if (!in_array($transport, ['smtp', 'sendmail'], true)) {
        $errors['transport'] = $lang['InvalidTransportAgent'] ?? 'Invalid mail transport.';
    }

    $from_email = trim((string) ($input['from_email'] ?? ''));
    if ($from_email === '' || !preg_match('/^[a-zA-Z0-9_.+-]+@[a-zA-Z0-9-]+\.[a-zA-Z0-9-.]+$/', $from_email)) {
        $errors['from_email'] = $lang['InvalidEmailAddress'] ?? 'Invalid From email address.';
    }

    $replyto_email = trim((string) ($input['replyto_email'] ?? ''));
    if ($replyto_email !== ''
        && !preg_match('/^[a-zA-Z0-9_.+-]+@[a-zA-Z0-9-]+\.[a-zA-Z0-9-.]+$/', $replyto_email)
    ) {
        $errors['replyto_email'] = $lang['InvalidEmailAddress'] ?? 'Invalid Reply-To email address.';
    }

    $encryption = trim((string) ($input['encryption'] ?? 'none'));
    if (!in_array($encryption, ['none', 'tls', 'ssl'], true)) {
        $errors['encryption'] = $lang['InvalidEncryption'] ?? 'Invalid encryption value.';
    }

    $port = trim((string) ($input['port'] ?? ''));
    if ($port === '' || !is_numeric($port) || (int) $port < 1 || (int) $port > 65535) {
        $errors['port'] = $lang['InvalidPort'] ?? 'SMTP port must be a number between 1 and 65535.';
    }

    $values = [
        'transport' => $transport,
        'from_email' => $from_email,
        'from_name' => trim((string) ($input['from_name'] ?? '')),
        'replyto_email' => $replyto_email,
        'replyto_name' => trim((string) ($input['replyto_name'] ?? '')),
        'host' => trim((string) ($input['host'] ?? '')),
        'smtpautotls' => !empty($input['smtpautotls']) ? 'true' : 'false',
        'smtpauth' => !empty($input['smtpauth']) ? 'true' : 'false',
        'username' => trim((string) ($input['username'] ?? '')),
        'password' => (string) ($input['password'] ?? ''),
        'encryption' => $encryption,
        'port' => (string) (int) $port,
        'prepend' => trim((string) ($input['prepend'] ?? '')),
    ];

    if ($transport === 'smtp' && $values['host'] === '') {
        $errors['host'] = $lang['HostRequired'] ?? 'SMTP host is required when using SMTP transport.';
    }

    return [
        'valid' => $errors === [],
        'errors' => $errors,
        'values' => $values,
    ];
}

/**
 * @return array{success: bool, message: string, errors?: array<string, string>}
 */
function mail_config_save_from_post(array $input): array
{
    global $lang;

    if (!mail_config_user_can_edit()) {
        return [
            'success' => false,
            'message' => $lang['AdminRequired'] ?? 'Administrator access is required.',
        ];
    }

    $validated = mail_config_validate_input($input);
    if (!$validated['valid']) {
        return [
            'success' => false,
            'message' => $lang['MailSettingsValidationFailed'] ?? 'Please correct the highlighted mail settings.',
            'errors' => $validated['errors'],
        ];
    }

    $v = $validated['values'];
    $password = $v['password'] !== '' ? mail_config_encrypt_password($v['password']) : '';

    mail_config_bootstrap_mail();
    update_mail_settings(
        $v['transport'],
        $v['from_email'],
        $v['from_name'],
        $v['replyto_email'],
        $v['replyto_name'],
        $v['host'],
        $v['smtpautotls'],
        $v['smtpauth'],
        $v['username'],
        $password,
        $v['encryption'],
        $v['port'],
        $v['prepend']
    );

    return [
        'success' => true,
        'message' => $lang['MailSettingsUpdated'] ?? 'Mail settings were updated successfully.',
    ];
}

/**
 * Resolve recipient email for test mail (logged-in user).
 */
function mail_config_test_recipient_email(int $user_id): string
{
    if (!function_exists('get_user_by_id')) {
        require_once(realpath(__DIR__ . '/functions.php'));
    }

    $user = get_user_by_id($user_id);
    if (!is_array($user)) {
        return '';
    }

    $email = trim((string) ($user['email'] ?? ''));
    if ($email !== '' && function_exists('try_decrypt')) {
        $decrypted = trim((string) try_decrypt($email));
        if ($decrypted !== '') {
            $email = $decrypted;
        }
    }

    return $email;
}

/**
 * @return array{success: bool, message: string}
 */
function mail_config_send_test_email(int $user_id): array
{
    global $lang;

    if (!mail_config_user_can_edit($user_id)) {
        return [
            'success' => false,
            'message' => $lang['AdminRequired'] ?? 'Administrator access is required.',
        ];
    }

    $email = mail_config_test_recipient_email($user_id);
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return [
            'success' => false,
            'message' => $lang['PleaseEnterAnEmailAddressBeforeSendingATestEmail']
                ?? 'Your profile does not have a valid email address.',
        ];
    }

    $now = time();
    if (isset($_SESSION['profile_test_mail_sent']) && ($now - (int) $_SESSION['profile_test_mail_sent']) < 300) {
        return [
            'success' => false,
            'message' => $lang['LimitedTestmailMessage'] ?? 'Please wait before sending another test email.',
        ];
    }

    $user = get_user_by_id($user_id);
    $name = trim((string) ($user['name'] ?? 'SimpleRisk Test'));
    $subject = 'SimpleRisk Test Email';
    $body = '<html><body><p>This is a test email from SimpleRisk using the current SMTP settings.</p>'
        . '<p>Sent at: ' . htmlspecialchars(date('Y-m-d H:i:s'), ENT_QUOTES, 'UTF-8') . '</p></body></html>';

    mail_config_bootstrap_mail();
    $sent = send_email($name, $email, $subject, $body);
    if (!$sent) {
        return [
            'success' => false,
            'message' => $lang['TestMailFailed'] ?? 'Test email could not be sent. Check SMTP settings and server logs.',
        ];
    }

    $_SESSION['profile_test_mail_sent'] = $now;

    return [
        'success' => true,
        'message' => $lang['TestMailSent'] ?? 'A test email has been sent to your profile email address.',
    ];
}
