<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once realpath(__DIR__ . '/../includes/api_secure_full.php');
require_once realpath(__DIR__ . '/../includes/rbac_sod.php');

header('Content-Type: application/json; charset=UTF-8');

$actor_id = api_secure_init(false);
require_once realpath(__DIR__ . '/../includes/rbac_api_security.php');
rbac_api_require_manage_assignments($actor_id);

try {
    $violations = rbac_detect_sod_violations(null);
    rbac_sod_remediation_sync_detected($violations);
    $stats = rbac_sod_remediation_dashboard_stats($violations);
    $escalations = rbac_sod_remediation_get_escalations();

    echo json_encode([
        'success' => true,
        'stats' => $stats,
        'escalations' => $escalations,
        'escalated_items_by_level' => $stats['escalated_items_by_level'] ?? ['1' => 0, '2' => 0, '3' => 0],
        'reassigned_count' => $stats['reassigned_count'] ?? 0,
        'sod_mode' => rbac_sod_get_mode(),
        'sla_days_high' => defined('RBAC_SOD_SLA_DAYS_HIGH') ? RBAC_SOD_SLA_DAYS_HIGH : 7,
        'sla_days_low' => defined('RBAC_SOD_SLA_DAYS_LOW') ? RBAC_SOD_SLA_DAYS_LOW : 30,
        'escalation_role_map' => RBAC_SOD_ESCALATION_ROLE_BY_LEVEL,
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
