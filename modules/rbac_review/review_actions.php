<?php

declare(strict_types=1);

/**
 * RBAC Access Review API actions (admin-only).
 */

require_once realpath(__DIR__ . '/../../admin/require_admin.php');
require_once realpath(__DIR__ . '/RbacReviewModule.php');

header('Content-Type: application/json; charset=UTF-8');

$uid = (int) ($_SESSION['uid'] ?? 0);
if ($uid <= 0) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'unauthorized']);
    exit;
}

$db = db_open();
$module = new RbacReviewModule($db);
$action = $_POST['action'] ?? $_GET['action'] ?? '';

try {
    switch ($action) {
        case 'create_cycle':
            $cycle = trim((string) ($_POST['review_cycle'] ?? ''));
            $title = trim((string) ($_POST['title'] ?? 'Quarterly Access Review'));
            $reviewerId = (int) ($_POST['reviewer_id'] ?? $uid);
            $due = trim((string) ($_POST['due_date'] ?? '')) ?: null;
            if ($cycle === '') {
                $cycle = 'Q' . date('Y') . '-' . ceil((int) date('n') / 3);
            }
            $id = $module->createReviewCycle($cycle, $title, $reviewerId, $uid, $due);
            $populated = $module->populateCycleUsers($id, $cycle);
            echo json_encode(['success' => true, 'cycle_id' => $id, 'users' => $populated]);
            break;

        case 'decide':
            $reviewId = (int) ($_POST['review_id'] ?? 0);
            $decision = strtoupper(trim((string) ($_POST['decision'] ?? '')));
            $comments = trim((string) ($_POST['comments'] ?? ''));
            $ok = $module->recordDecision($reviewId, $uid, $decision, $comments);
            echo json_encode(['success' => $ok]);
            break;

        case 'pending':
            echo json_encode(['success' => true, 'reviews' => $module->listPendingReviews()]);
            break;

        case 'stats':
            echo json_encode(['success' => true, 'stats' => $module->cycleStats()]);
            break;

        default:
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'unknown_action']);
    }
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}

db_close($db);
