<?php

require_once(realpath(__DIR__ . '/../includes/vrm_api_bootstrap.php'));
require_once(realpath(__DIR__ . '/../includes/vrm_api_security.php'));
require_once(realpath(__DIR__ . '/../includes/vrm_audit.php'));

$ctx = vrm_api_json_bootstrap('view');
$action = $ctx['action'];
$user_id = (int)$ctx['user_id'];

if (!rbac_can_view_audit_logs($user_id)) {
    vrm_rbac_deny_json('Audit log access denied', 403);
}

header('Content-Type: application/json; charset=UTF-8');

switch ($action) {
    case 'list':
        $page = max(1, vrm_sanitize_int($_GET['page'] ?? $_POST['page'] ?? 1, 1));
        $per_page = max(10, min(100, vrm_sanitize_int($_GET['per_page'] ?? $_POST['per_page'] ?? 50, 10, 100)));
        $offset = ($page - 1) * $per_page;

        $filters = [
            'scope_user_id' => $user_id,
            'entity_type' => vrm_sanitize_string($_GET['entity_type'] ?? $_POST['entity_type'] ?? '', 64),
            'entity_id' => vrm_sanitize_int($_GET['entity_id'] ?? $_POST['entity_id'] ?? 0, 0),
            'user_id' => vrm_sanitize_int($_GET['user_id'] ?? $_POST['user_id'] ?? 0, 0),
            'action_type' => vrm_sanitize_string($_GET['action_type'] ?? $_POST['action_type'] ?? '', 64),
            'vendor_id' => vrm_sanitize_int($_GET['vendor_id'] ?? $_POST['vendor_id'] ?? 0, 0),
            'assessment_id' => vrm_sanitize_int($_GET['assessment_id'] ?? $_POST['assessment_id'] ?? 0, 0),
            'date_from' => vrm_sanitize_string($_GET['date_from'] ?? $_POST['date_from'] ?? '', 10),
            'date_to' => vrm_sanitize_string($_GET['date_to'] ?? $_POST['date_to'] ?? '', 10),
        ];
        $filters = array_filter($filters, static fn($v) => $v !== '' && $v !== 0);

        $total = vrm_count_audit_logs($filters);
        $rows = vrm_fetch_audit_logs($filters, $per_page, $offset);

        echo json_encode([
            'success' => true,
            'data' => $rows,
            'pagination' => [
                'page' => $page,
                'per_page' => $per_page,
                'total' => $total,
                'total_pages' => (int)ceil($total / $per_page),
            ],
        ]);
        break;

    case 'list_vendors':
        $db = $ctx['db'];
        $vendors = [];
        $sql = "SELECT id, name FROM vendors WHERE status = 'Active' ORDER BY name";
        $q = mysqli_query($db, $sql);
        if ($q) {
            while ($row = mysqli_fetch_assoc($q)) {
                $vendors[] = $row;
            }
        }
        echo json_encode(['success' => true, 'data' => $vendors]);
        break;

    default:
        echo json_encode(['success' => false, 'message' => 'Unknown action']);
}
