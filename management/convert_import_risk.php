<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once(realpath(__DIR__ . '/../includes/functions.php'));
require_once(realpath(__DIR__ . '/../includes/authenticate.php'));
require_once(realpath(__DIR__ . '/../includes/permissions.php'));
require_once(realpath(__DIR__ . '/../includes/alerts.php'));
require_once(realpath(__DIR__ . '/../includes/risk_import_mode.php'));
require_once(realpath(__DIR__ . '/../vendor/autoload.php'));

add_security_headers();

$permissions = [
    'check_access' => true,
    'check_riskmanagement' => true,
];
add_session_check($permissions);

include_csrf_magic();

// @phan-suppress-next-line SecurityCheck-PathTraversal
require_once(language_file());

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || empty($_POST['convert_to_control_based'])) {
    header('Location: ../index.php');
    exit;
}

$user_id = isset($_SESSION['uid']) ? (int) $_SESSION['uid'] : 0;
$post_risk_id = (int) ($_POST['risk_id'] ?? 0);
if ($post_risk_id > 0 && !risk_is_display_id($post_risk_id)) {
    $post_risk_id = risk_normalize_to_display_id($post_risk_id);
}
$internal = risk_parse_input_id($post_risk_id);

if ($internal <= 0 || $user_id <= 0) {
    set_alert(true, 'bad', $lang['ThereWasAProblem'] ?? 'There was a problem with your request.');
    header('Location: ../index.php');
    exit;
}

if (!has_permission('plan_mitigations') || is_risk_mgmt_viewer_role()) {
    set_alert(true, 'bad', $lang['NoPermission'] ?? 'You do not have permission to perform this action.');
    $redirect_code = get_risk_code_by_display_id($post_risk_id);
    header('Location: ' . ($redirect_code
        ? '/management/view.php?code=' . urlencode((string) $redirect_code) . '#mitigation'
        : '../index.php'));
    exit;
}

if (!risk_import_mode_is_imported($internal)) {
    $redirect_code = get_risk_code_by_display_id($post_risk_id);
    header('Location: ' . ($redirect_code
        ? '/management/view.php?code=' . urlencode((string) $redirect_code) . '#mitigation'
        : '../index.php'));
    exit;
}

$converted = risk_import_mode_convert_to_control_based($internal, $user_id);
if ($converted) {
    set_alert(true, 'good', $lang['ImportHybridConvertSuccess'] ?? 'Risk converted to CE-based scoring.');
} else {
    set_alert(true, 'bad', $lang['ThereWasAProblem'] ?? 'There was a problem with your request.');
}

$redirect_code = get_risk_code_by_display_id($post_risk_id);
header('Location: ' . ($redirect_code
    ? '/management/view.php?code=' . urlencode((string) $redirect_code) . '#mitigation'
    : '../index.php'));
exit;
