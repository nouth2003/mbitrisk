<?php
require_once(realpath(__DIR__ . '/_require_admin_api.php'));
api_require_admin_actor(false);

require_once(realpath(__DIR__ . '/../includes/functions.php'));
require_once(realpath(__DIR__ . '/../includes/team_integrity.php'));

$raw_prefix = isset($_GET['prefix']) ? trim((string)$_GET['prefix']) : '';
$team_id = isset($_GET['team_id']) ? (int)$_GET['team_id'] : 0;
$prefix = team_integrity_normalize_prefix($raw_prefix);

$db = db_open();

try {
    if ($team_id > 0 && team_integrity_prefix_column_exists($db)) {
        $stmt = $db->prepare('SELECT prefix FROM team WHERE value = :id LIMIT 1');
        $stmt->execute([':id' => $team_id]);
        $existing_raw = $stmt->fetchColumn();
        $existing = is_string($existing_raw) ? team_integrity_normalize_prefix($existing_raw) : '';

        if ($existing !== '') {
            $isLocked = team_integrity_prefix_is_locked($db, $team_id, $existing);
            if ($isLocked) {
                if ($prefix !== $existing) {
                    echo json_encode([
                        'valid' => false,
                        'message' => 'Team Prefix is locked because Security Controls have already been issued under this Prefix.',
                    ]);
                    exit;
                }
                echo json_encode(['valid' => true, 'message' => 'Team Prefix is locked (Security Controls issued).']);
                exit;
            }
            if ($prefix === '') {
                echo json_encode(['valid' => false, 'message' => 'Team Prefix cannot be cleared once assigned.']);
                exit;
            }
            if ($prefix === $existing) {
                echo json_encode(['valid' => true, 'message' => 'Team Prefix is valid.']);
                exit;
            }
        }
    }

    if ($prefix === '') {
        if ($team_id > 0) {
            echo json_encode(['valid' => true, 'message' => 'Existing Team may remain without Prefix until Owner confirmation.']);
            exit;
        }
        echo json_encode(['valid' => false, 'message' => 'Team Prefix is required.']);
        exit;
    }

    $check = team_integrity_check_prefix_available($db, $prefix, $team_id);
    if (!$check['valid']) {
        echo json_encode(['valid' => false, 'message' => $check['error']]);
        exit;
    }

    echo json_encode(['valid' => true, 'message' => 'Team Prefix is valid.']);
} catch (Throwable $e) {
    echo json_encode(['valid' => false, 'message' => 'Validation error: ' . $e->getMessage()]);
} finally {
    db_close($db);
}
