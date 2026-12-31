<?php
require_once(realpath(__DIR__ . '/_require_admin_api.php'));
api_require_admin_actor($_SERVER['REQUEST_METHOD'] === 'POST');

require_once(realpath(__DIR__ . '/../includes/functions.php'));
require_once(realpath(__DIR__ . '/../includes/org_scope.php'));
require_once(realpath(__DIR__ . '/../includes/team_integrity.php'));
require_once(realpath(__DIR__ . '/../includes/team_audit.php'));
require_once(realpath(__DIR__ . '/../includes/input_validation.php'));

// Only allow POST requests
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
    exit;
}

// Get parameters
$center_id = isset($_POST['center_id']) ? (int)$_POST['center_id'] : 0;
$center_name = isset($_POST['center_name']) ? trim($_POST['center_name']) : '';
$prefix = isset($_POST['prefix']) ? trim($_POST['prefix']) : '';
$team_ids = isset($_POST['team_ids']) && is_array($_POST['team_ids']) ? array_map('intval', $_POST['team_ids']) : [];

$db = db_open();
$existing_center = null;
if ($center_id > 0) {
    $stmt = $db->prepare('SELECT id, unit_type, parent_center_id FROM centers WHERE id = ?');
    $stmt->execute([$center_id]);
    $existing_center = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($existing_center === null) {
        db_close($db);
        echo json_encode(['success' => false, 'message' => 'Center not found']);
        exit;
    }
}

$unit_type = isset($_POST['unit_type'])
    ? strtoupper(trim((string)$_POST['unit_type']))
    : strtoupper((string)($existing_center['unit_type'] ?? 'CENTER'));
$parent_center_id = isset($_POST['parent_center_id'])
    ? (int)$_POST['parent_center_id']
    : (int)($existing_center['parent_center_id'] ?? 0);
if ($unit_type === 'BLOCK') {
    $parent_center_id = 0;
}

$parent_validation = org_scope_validate_center_parent($center_id, $parent_center_id, $unit_type);
if (!$parent_validation['valid']) {
    db_close($db);
    echo json_encode(['success' => false, 'message' => $parent_validation['error']]);
    exit;
}
db_close($db);

// Validate required fields
if (empty($center_name)) {
    echo json_encode(['success' => false, 'message' => 'Center name is required']);
    exit;
}

// Validate input lengths
if (!validate_length($center_name, 200, 1)) {
    echo json_encode(['success' => false, 'message' => 'Center name must be between 1 and 200 characters']);
    exit;
}

if (!empty($prefix) && !validate_length($prefix, 20, 2)) {
    echo json_encode(['success' => false, 'message' => 'Prefix must be between 2 and 20 characters']);
    exit;
}

// Sanitize inputs (basic sanitization)
$center_name = htmlspecialchars(strip_tags($center_name), ENT_QUOTES, 'UTF-8');
$prefix = htmlspecialchars(strip_tags($prefix), ENT_QUOTES, 'UTF-8');

if (empty($prefix)) {
    echo json_encode(['success' => false, 'message' => 'Prefix is required']);
    exit;
}

// Validate prefix format
if (!preg_match('/^[A-Z0-9]+$/', $prefix)) {
    echo json_encode(['success' => false, 'message' => 'Prefix must contain only uppercase letters and numbers']);
    exit;
}

if (strlen($prefix) > 10) {
    echo json_encode(['success' => false, 'message' => 'Prefix must be 10 characters or less']);
    exit;
}

$team_validation = team_integrity_validate_center_team_changes($center_id, $team_ids);
if (!$team_validation['valid']) {
    echo json_encode(['success' => false, 'message' => $team_validation['error']]);
    exit;
}

$db = db_open();

try {
    // Check if prefix is unique (excluding current center)
    $stmt = $db->prepare("SELECT id FROM centers WHERE prefix = :prefix AND id != :center_id");
    $stmt->execute([':prefix' => $prefix, ':center_id' => $center_id]);
    if ($stmt->fetch()) {
        db_close($db);
        echo json_encode(['success' => false, 'message' => 'Prefix already exists']);
        exit;
    }

    // Check if center name is unique (excluding current center)
    $stmt = $db->prepare("SELECT id FROM centers WHERE name = :name AND id != :center_id");
    $stmt->execute([':name' => $center_name, ':center_id' => $center_id]);
    if ($stmt->fetch()) {
        db_close($db);
        echo json_encode(['success' => false, 'message' => 'Center name already exists']);
        exit;
    }

    $db->beginTransaction();

    // Authoritative Team locking/revalidation inside the transaction.
    $team_validation = team_integrity_apply_center_team_changes($db, $center_id, $team_ids);
    if (!$team_validation['valid']) {
        $db->rollBack();
        echo json_encode(['success' => false, 'message' => $team_validation['error']]);
        exit;
    }

    $auditOperationId = team_audit_operation_id();
    $auditBefore = team_audit_snapshots($db, $team_validation['locked_team_ids'] ?? []);

    if ($center_id > 0) {
        $stmt = $db->prepare("
            UPDATE centers
            SET name = :name,
                prefix = :prefix,
                unit_type = :unit_type,
                parent_center_id = :parent_center_id
            WHERE id = :id
        ");
        $stmt->execute([
            ':name' => $center_name,
            ':prefix' => $prefix,
            ':unit_type' => $unit_type,
            ':parent_center_id' => $parent_center_id > 0 ? $parent_center_id : null,
            ':id' => $center_id,
        ]);
    } else {
        $stmt = $db->prepare("
            INSERT INTO centers (name, prefix, unit_type, parent_center_id)
            VALUES (:name, :prefix, :unit_type, :parent_center_id)
        ");
        $stmt->execute([
            ':name' => $center_name,
            ':prefix' => $prefix,
            ':unit_type' => $unit_type,
            ':parent_center_id' => $parent_center_id > 0 ? $parent_center_id : null,
        ]);
        $center_id = (int)$db->lastInsertId();
    }

    // Update team mappings
    if (!empty($team_ids)) {
        $placeholders = str_repeat('?,', count($team_ids) - 1) . '?';
        $stmt = $db->prepare("UPDATE team SET center_id = ? WHERE value IN ($placeholders)");
        $stmt->execute(array_merge([$center_id], $team_ids));

        $stmt = $db->prepare("
            UPDATE team
            SET center_id = NULL
            WHERE center_id = ?
              AND value NOT IN ($placeholders)
        ");
        $stmt->execute(array_merge([$center_id], $team_ids));
    } else {
        $stmt = $db->prepare("UPDATE team SET center_id = NULL WHERE center_id = ?");
        $stmt->execute([$center_id]);
    }

    team_audit_center_changes($db, $auditBefore, $auditOperationId, 'Team Center assignment changed via save_center');

    $db->commit();
    echo json_encode(['success' => true, 'message' => 'Center saved successfully', 'center_id' => $center_id]);
} catch (Exception $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    echo json_encode(['success' => false, 'message' => 'Error saving center: ' . $e->getMessage()]);
}

db_close($db);
