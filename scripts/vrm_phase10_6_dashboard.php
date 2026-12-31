<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Phase 10.6 — VRM dashboard RBAC-scoped metrics tests.
 *
 * docker exec mbrisk-web php /var/www/simplerisk/scripts/vrm_phase10_6_dashboard.php
 */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/../includes/config.php'));
require_once(realpath(__DIR__ . '/../includes/functions.php'));
require_once(realpath(__DIR__ . '/../includes/version.php'));
require_once(realpath(__DIR__ . '/../vrm/includes/vrm_dashboard.php'));
require_once(realpath(__DIR__ . '/../vrm/includes/vrm_ui_access.php'));

$ADMIN_ID = 9;
$OUTSIDE = 117; // non-TPRM demo user

$pass = 0;
$fail = 0;

function t(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "[PASS] {$name}" . ($detail !== '' ? " — {$detail}" : '') . PHP_EOL;
    } else {
        $fail++;
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . PHP_EOL;
    }
}

echo "=== Phase 10.6 VRM Dashboard ===\n";
echo 'APP_VERSION=' . APP_VERSION . PHP_EOL;

$mysqli = mysqli_connect(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int) DB_PORT);

try {
    t('APP_VERSION >= 20260771-001', version_compare(APP_VERSION, '20260771-001', '>='), APP_VERSION);
    t('dashboard.php exists', is_readable(realpath(__DIR__ . '/../vrm/dashboard.php') ?: ''));

    $adminDash = vrm_dashboard_build($mysqli, $ADMIN_ID);
    t('admin payload has status', isset($adminDash['status']['draft'], $adminDash['status']['signed']));
    t('admin payload has reviewer_workload', isset($adminDash['reviewer_workload']) && is_array($adminDash['reviewer_workload']));
    t('admin payload has sla overdue', isset($adminDash['sla']['overdue_count']));
    t('admin payload has cycle_time', isset($adminDash['cycle_time']['created_to_assigned']));

    $adminScope = vrm_dashboard_assessment_scope_sql($mysqli, $ADMIN_ID, 'a');
    t('admin scope unrestricted (1=1)', $adminScope === '1=1', $adminScope);

    $userScope = vrm_dashboard_assessment_scope_sql($mysqli, $OUTSIDE, 'a');
    t('non-admin scope is restricted', $userScope !== '1=1' && $userScope !== '', substr($userScope, 0, 80));

    $userDash = vrm_dashboard_build($mysqli, $OUTSIDE);
    t('scoped user marked scoped=true', !empty($userDash['scoped']));
    t(
        'scoped total <= admin total',
        (int) ($userDash['status']['total'] ?? 0) <= (int) ($adminDash['status']['total'] ?? 0),
        'user=' . (int) ($userDash['status']['total'] ?? 0) . ' admin=' . (int) ($adminDash['status']['total'] ?? 0)
    );

    // Ensure status buckets keys present
    foreach (['draft', 'assigned', 'review', 'approval', 'approved', 'signed'] as $k) {
        t("status bucket {$k}", array_key_exists($k, $adminDash['status']));
    }

    t('module access for admin', vrm_user_can_access_vrm_module($ADMIN_ID));
    require_once(realpath(__DIR__ . '/../includes/sidebar_visibility.php'));
    t('can_show vrm_dashboard', can_show_sidebar_menu('vrm_dashboard', $ADMIN_ID));
} catch (Throwable $e) {
    t('exception-free run', false, $e->getMessage());
} finally {
    mysqli_close($mysqli);
}

echo "=== RESULT: {$pass} PASS / {$fail} FAIL ===\n";
exit($fail > 0 ? 1 : 0);
