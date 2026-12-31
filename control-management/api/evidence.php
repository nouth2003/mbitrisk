<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once realpath(__DIR__ . '/../../includes/cm/CmEvidenceService.php');

use Cm\CmAuthorizationException;
use Cm\CmEvidenceService;
use Cm\CmScopeService;
use Cm\CmValidationException;
use CmUi as UI;

$uid = UI\initSession(true);
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$db = db_open();

try {
    if ($method === 'GET') {
        UI\requireApiAccess($uid, 'cm.evidence.view');
        $id = (int) ($_GET['id'] ?? 0);
        if ($id <= 0) {
            UI\jsonOut(['ok' => false, 'error' => 'Evidence id required'], 400);
        }
        if (!CmScopeService::canAccessEvidence($db, $uid, $id)) {
            UI\jsonOut(['ok' => false, 'error' => 'Access denied for requested evidence'], 403);
        }
        $ev = CmEvidenceService::getForDownload($db, $id);
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: ' . $ev['mime_type']);
        header('Content-Disposition: attachment; filename="' . str_replace('"', '', (string) $ev['file_name']) . '"');
        header('Content-Length: ' . (int) $ev['file_size_bytes']);
        header('X-Content-Type-Options: nosniff');
        header('X-Evidence-SHA256: ' . $ev['sha256_checksum']);
        readfile($ev['full_path']);
        exit;
    }

    if ($method === 'POST') {
        UI\requireApiCsrf();
        UI\requireApiAccess($uid, 'cm.assessment.submit');
        $entityType = trim((string) ($_POST['entity_type'] ?? 'MEASURE_ASSESSMENT'));
        $entityId = (int) ($_POST['entity_id'] ?? 0);
        if (!CmScopeService::canAccessEvidenceTarget($db, $uid, $entityType, $entityId)) {
            UI\jsonOut(['ok' => false, 'error' => 'Access denied for target evidence scope'], 403);
        }
        if (empty($_FILES['file']) || ($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            UI\jsonOut(['ok' => false, 'error' => 'Valid file upload required'], 422);
        }
        $raw = (string) file_get_contents((string) $_FILES['file']['tmp_name']);
        $res = CmEvidenceService::storeRawContent($db, $entityType, $entityId, (string) $_FILES['file']['name'], $raw, $uid);
        UI\jsonOut(['ok' => true, 'data' => $res], 201);
    }

    UI\jsonOut(['ok' => false, 'error' => 'Method not allowed'], 405);
} catch (CmAuthorizationException $e) {
    UI\jsonOut(['ok' => false, 'error' => $e->getMessage()], 403);
} catch (CmValidationException $e) {
    UI\jsonOut(['ok' => false, 'error' => $e->getMessage()], 422);
} catch (\Throwable $e) {
    UI\jsonOut(['ok' => false, 'error' => 'Internal error'], 500);
} finally {
    db_close($db);
}
