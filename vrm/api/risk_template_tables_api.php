<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Risk Template Sets API — VRM RBAC (admin template management).
 */

require_once(realpath(__DIR__ . '/../includes/vrm_api_bootstrap.php'));
require_once(realpath(__DIR__ . '/../includes/vrm_api_security.php'));
require_once(realpath(__DIR__ . '/../includes/vrm_ui_access.php'));
require_once(realpath(__DIR__ . '/../includes/risk_template_tables.php'));
require_once(realpath(__DIR__ . '/../includes/vrm_risk_score.php'));

$ctx = vrm_api_json_bootstrap('view');
$db = $ctx['db'];
$action = $ctx['action'];
$user_id = (int) $ctx['user_id'];

$rttAssessmentReadActions = ['list_active', 'preview', 'vendor_templates', 'vendor_templates_picker'];
$rttAdminActions = ['list', 'get', 'create', 'update', 'delete', 'add_item', 'remove_item'];
$isAdminVrm = rbac_can_admin_vrm($user_id);

if (in_array($action, $rttAssessmentReadActions, true)) {
    vrm_api_require_vrm_module_access($user_id);
} elseif (in_array($action, $rttAdminActions, true)) {
    if (!$isAdminVrm) {
        vrm_log_unauthorized_access('risk_template_tables_' . $action, null, ['entity_type' => 'risk_template_table']);
        vrm_rbac_deny_json('Access denied', 403);
    }
    if (in_array($action, ['create', 'update', 'delete', 'add_item', 'remove_item'], true)) {
        vrm_verify_csrf();
    }
} elseif ($action !== '') {
    vrm_log_unauthorized_access('risk_template_tables_' . $action, null, ['entity_type' => 'risk_template_table']);
    vrm_rbac_deny_json('Access denied', 403);
}

/**
 * @param mixed $raw
 * @return list<int>
 */
function rtt_normalize_template_ids($raw): array
{
    if (is_string($raw)) {
        $raw = array_filter(array_map('intval', explode(',', $raw)));
    }
    if (!is_array($raw)) {
        return [];
    }
    $out = [];
    foreach ($raw as $x) {
        $x = (int) $x;
        if ($x > 0) {
            $out[] = $x;
        }
    }

    return $out;
}

switch ($action) {
    case 'list':
        $rows = get_risk_template_tables($db, false, true);
        echo json_encode(['success' => true, 'data' => $rows]);
        break;

    case 'list_active':
        $rows = get_risk_template_tables($db, true);
        if (!$isAdminVrm) {
            foreach ($rows as &$r) {
                unset($r['description']);
            }
            unset($r);
        }
        echo json_encode(['success' => true, 'data' => $rows]);
        break;

    case 'get':
        $id = (int) ($_POST['id'] ?? 0);
        $row = get_risk_template_table_by_id($db, $id);
        if ($row) {
            $row['items'] = get_templates_by_table($db, $id);
            echo json_encode(['success' => true, 'table' => $row]);
        } else {
            vrm_rbac_deny_json('Not found', 404);
        }
        break;

    case 'vendor_templates':
        $templates = [];
        $q = 'SELECT id, title, category, default_impact, default_likelihood, is_active
              FROM vendor_risk_templates
              WHERE is_active = 1
              ORDER BY category, title';
        $res = mysqli_query($db, $q);
        if ($res) {
            while ($r = mysqli_fetch_assoc($res)) {
                $templates[] = $r;
            }
        }
        echo json_encode(['success' => true, 'data' => $templates]);
        break;

    case 'vendor_templates_picker':
        $rows = [];
        $hasResImpact = vrm_table_has_column($db, 'vendor_risk_templates', 'residual_impact');
        $hasResLikelihood = vrm_table_has_column($db, 'vendor_risk_templates', 'residual_likelihood');
        $resImpactSel = $hasResImpact ? 'residual_impact' : 'NULL';
        $resLikelihoodSel = $hasResLikelihood ? 'residual_likelihood' : 'NULL';
        $q = "SELECT id, title, description, category, default_impact, default_likelihood,
                     {$resImpactSel} AS residual_impact, {$resLikelihoodSel} AS residual_likelihood, is_active
              FROM vendor_risk_templates
              WHERE is_active = 1
              ORDER BY id ASC";
        $res = mysqli_query($db, $q);
        if ($res) {
            while ($r = mysqli_fetch_assoc($res)) {
                $ni = vrm_vendor_risk_enum_to_level($r['default_impact'] ?? null);
                $nl = vrm_vendor_risk_enum_to_level($r['default_likelihood'] ?? null);
                $raw = ($ni > 0 && $nl > 0) ? $ni * $nl : 0;
                $norm = normalize_risk_score($raw);

                $resImpact = $r['residual_impact'] ?? ($r['default_impact'] ?? null);
                $resLikelihood = $r['residual_likelihood'] ?? ($r['default_likelihood'] ?? null);
                if ($resImpact === '' || $resImpact === null) {
                    $resImpact = $r['default_impact'] ?? null;
                }
                if ($resLikelihood === '' || $resLikelihood === null) {
                    $resLikelihood = $r['default_likelihood'] ?? null;
                }
                $ri = vrm_vendor_risk_enum_to_level($resImpact);
                $rl = vrm_vendor_risk_enum_to_level($resLikelihood);
                $resRaw = ($ri > 0 && $rl > 0) ? $ri * $rl : 0;
                $resNorm = normalize_risk_score($resRaw);

                $rows[] = [
                    'id' => (int) $r['id'],
                    'title' => $r['title'],
                    'description' => $r['description'],
                    'category' => $r['category'],
                    'default_impact' => $r['default_impact'],
                    'default_likelihood' => $r['default_likelihood'],
                    'inherent_score' => $norm,
                    'residual_score' => $resNorm,
                    'is_active' => (int) $r['is_active'],
                ];
            }
        }
        echo json_encode(['success' => true, 'data' => $rows]);
        break;

    case 'create':
        $r = create_risk_template_table($db, $_POST);
        if (!$r['success']) {
            echo json_encode($r);
            break;
        }
        $tid = (int) $r['id'];
        $ids = rtt_normalize_template_ids($_POST['template_ids'] ?? []);
        if (count($ids) < 1) {
            delete_risk_template_table($db, $tid);
            echo json_encode(['success' => false, 'message' => 'Add at least one risk template to the set']);
            break;
        }
        $sr = set_table_templates($db, $tid, $ids);
        if (!$sr['success']) {
            delete_risk_template_table($db, $tid);
            echo json_encode($sr);
            break;
        }
        echo json_encode(['success' => true, 'message' => 'Template set created', 'id' => $tid]);
        break;

    case 'update':
        $id = (int) ($_POST['id'] ?? 0);
        $r = update_risk_template_table($db, $id, $_POST);
        if (!$r['success']) {
            echo json_encode($r);
            break;
        }
        if (array_key_exists('template_ids', $_POST)) {
            $ids = rtt_normalize_template_ids($_POST['template_ids']);
            $sr = set_table_templates($db, $id, $ids);
            if (!$sr['success']) {
                echo json_encode($sr);
                break;
            }
            bump_risk_template_table_version($db, $id);
        }
        echo json_encode(['success' => true, 'message' => 'Template set updated']);
        break;

    case 'delete':
        $id = (int) ($_POST['id'] ?? 0);
        echo json_encode(delete_risk_template_table($db, $id));
        break;

    case 'preview':
        $id = (int) ($_POST['table_id'] ?? 0);
        if (!$isAdminVrm) {
            $tblMeta = get_risk_template_table_by_id($db, $id);
            if (!$tblMeta || ($tblMeta['status'] ?? '') !== 'active') {
                vrm_rbac_deny_json('Access denied', 403);
            }
        }
        $items = get_templates_by_table($db, $id);
        echo json_encode(['success' => true, 'items' => $items]);
        break;

    case 'add_item':
        $tableId = (int) ($_POST['table_id'] ?? 0);
        $templateId = (int) ($_POST['risk_template_id'] ?? 0);
        if ($tableId <= 0 || $templateId <= 0) {
            echo json_encode(['success' => false, 'message' => 'table_id and risk_template_id required']);
            break;
        }
        if (get_risk_template_table_by_id($db, $tableId) === null) {
            vrm_rbac_deny_json('Template set not found', 404);
        }
        $chk = mysqli_prepare($db, 'SELECT id FROM vendor_risk_templates WHERE id = ? LIMIT 1');
        mysqli_stmt_bind_param($chk, 'i', $templateId);
        mysqli_stmt_execute($chk);
        $chkRes = mysqli_stmt_get_result($chk);
        if (!$chkRes || !mysqli_fetch_assoc($chkRes)) {
            vrm_rbac_deny_json('Risk template not found', 404);
        }
        $orderIn = isset($_POST['order_index']) ? (int) $_POST['order_index'] : -1;
        $mandatory = true;
        if (array_key_exists('is_mandatory', $_POST)) {
            $mandatory = filter_var($_POST['is_mandatory'], FILTER_VALIDATE_BOOLEAN);
        }
        if ($orderIn < 0) {
            $out = add_template_to_table_append($db, $tableId, $templateId, $mandatory);
        } else {
            $out = add_template_to_table($db, $tableId, $templateId, $orderIn, $mandatory);
        }
        if (!empty($out['success'])) {
            bump_risk_template_table_version($db, $tableId);
        }
        echo json_encode($out);
        break;

    case 'remove_item':
        $tableId = (int) ($_POST['table_id'] ?? 0);
        $templateId = (int) ($_POST['risk_template_id'] ?? 0);
        if ($tableId <= 0 || $templateId <= 0) {
            echo json_encode(['success' => false, 'message' => 'table_id and risk_template_id required']);
            break;
        }
        $out = remove_template_from_table($db, $tableId, $templateId);
        if (!empty($out['success'])) {
            bump_risk_template_table_version($db, $tableId);
        }
        echo json_encode($out);
        break;

    default:
        echo json_encode(['success' => false, 'message' => 'Invalid action']);
}

mysqli_close($db);
