<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once(realpath(__DIR__ . '/require_admin.php'));
require_once(realpath(__DIR__ . '/../includes/renderutils.php'));
require_once(realpath(__DIR__ . '/../includes/governance.php'));
require_once(realpath(__DIR__ . '/../includes/ce_control_library_db.php'));

ce_control_library_migrate_schema_if_needed();

$filter_framework = isset($_GET['framework']) ? trim((string) $_GET['framework']) : '';
$filter_search = isset($_GET['q']) ? trim((string) $_GET['q']) : '';

// --- POST handler runs BEFORE any output ---
if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['delete_iso_controls'])
    && isset($_POST['controls'])
) {
    $ids = array_filter((array) $_POST['controls'], function ($id) {
        return ctype_digit((string) $id) && (int) $id > 0;
    });
    $ids = array_values(array_map('intval', $ids));

    error_log("DELETE IDS: " . json_encode($ids));

    if (empty($ids)) {
        set_alert(true, 'bad', $lang['NoValidControlIDsProvided'] ?? 'No valid control IDs provided.');
        $redirect = 'delete_iso_controls.php';
        $qs = [];
        if ($filter_framework !== '') {
            $qs['framework'] = $filter_framework;
        }
        if ($filter_search !== '') {
            $qs['q'] = $filter_search;
        }
        if ($qs !== []) {
            $redirect .= '?' . http_build_query($qs);
        }
        refresh($redirect);
    }

    // Check if any controls are in use
    $in_use = [];
    if (function_exists('table_exists') && table_exists('risk_controls')) {
        $db = db_open();
        foreach ($ids as $id) {
            $stmt = $db->prepare('SELECT COUNT(*) FROM risk_controls rc INNER JOIN risks r ON r.id = rc.risk_id WHERE rc.control_id = :id');
            $stmt->execute([':id' => $id]);
            if ((int) $stmt->fetchColumn() > 0) {
                $in_use[] = $id;
            }
        }
        db_close($db);
    }

    if (!empty($in_use)) {
        set_alert(true, 'bad', ($lang['ControlsInUseCannotDelete'] ?? 'Cannot delete controls that are in use.') . ' IDs: ' . implode(', ', $in_use));
        $redirect = 'delete_iso_controls.php';
        $qs = [];
        if ($filter_framework !== '') {
            $qs['framework'] = $filter_framework;
        }
        if ($filter_search !== '') {
            $qs['q'] = $filter_search;
        }
        if ($qs !== []) {
            $redirect .= '?' . http_build_query($qs);
        }
        refresh($redirect);
    }

    // Transactional bulk delete
    $db = db_open();
    try {
        $db->beginTransaction();
        foreach ($ids as $id) {
            $stmt = $db->prepare('DELETE FROM ce_control_library WHERE id = :id');
            $stmt->execute([':id' => $id]);
            if ($stmt->rowCount() === 0) {
                $db->rollBack();
                db_close($db);
                set_alert(true, 'bad', ($lang['FailedToDeleteControlID'] ?? 'Failed to delete control ID:') . ' ' . $id);
                $redirect = 'delete_iso_controls.php';
                $qs = [];
                if ($filter_framework !== '') {
                    $qs['framework'] = $filter_framework;
                }
                if ($filter_search !== '') {
                    $qs['q'] = $filter_search;
                }
                if ($qs !== []) {
                    $redirect .= '?' . http_build_query($qs);
                }
                refresh($redirect);
            }
        }
        $db->commit();
        db_close($db);
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        db_close($db);
        error_log("DELETE ERROR: " . $e->getMessage());
        set_alert(true, 'bad', $lang['ThereWasAProblemDeletingISOControls'] ?? 'There was a problem deleting the selected ISO controls.');
        $redirect = 'delete_iso_controls.php';
        $qs = [];
        if ($filter_framework !== '') {
            $qs['framework'] = $filter_framework;
        }
        if ($filter_search !== '') {
            $qs['q'] = $filter_search;
        }
        if ($qs !== []) {
            $redirect .= '?' . http_build_query($qs);
        }
        refresh($redirect);
    }

    $deleted_count = count($ids);
    set_alert(true, 'good', ($lang['ISOControlsDeletedSuccessfully'] ?? 'ISO controls deleted successfully') . " ({$deleted_count})");
    $redirect = 'delete_iso_controls.php';
    $qs = [];
    if ($filter_framework !== '') {
        $qs['framework'] = $filter_framework;
    }
    if ($filter_search !== '') {
        $qs['q'] = $filter_search;
    }
    if ($qs !== []) {
        $redirect .= '?' . http_build_query($qs);
    }
    refresh($redirect);
}

// --- Render page (only after POST handler) ---
render_header_and_sidebar(['datatables', 'CUSTOM:common.js'], ['check_admin' => true], required_localization_keys: ['GenericDeleteItemConfirmation']);

$framework_options = ce_control_library_framework_options();

$controls = get_control_library(
    $filter_framework !== '' ? $filter_framework : null,
    null,
    null,
    $filter_search !== '' ? $filter_search : null
);

$form_action = 'delete_iso_controls.php';
$query = [];
if ($filter_framework !== '') {
    $query['framework'] = $filter_framework;
}
if ($filter_search !== '') {
    $query['q'] = $filter_search;
}
if ($query !== []) {
    $form_action .= '?' . http_build_query($query);
}
?>
<div class="row bg-white">
    <div class="col-12">
        <div class="card-body my-2 border d-flex align-items-center alert alert-danger" role="alert">
            <?php echo $escaper->escapeHtml($lang['DeletedISOControlsCannotBeRecovered'] ?? 'Deleted ISO controls cannot be recovered.'); ?>
        </div>

        <form method="get" class="card-body my-2 border row g-2 align-items-center">
            <div class="col-auto">
                <input type="search" name="q" class="form-control form-control-sm" value="<?php echo $escaper->escapeHtml($filter_search); ?>" placeholder="<?php echo $escaper->escapeHtml($lang['SearchControlName'] ?? 'Search by control name...'); ?>" style="min-width: 220px;" />
            </div>
            <div class="col-auto">
                <select name="framework" class="form-select form-select-sm">
                    <option value=""><?php echo $escaper->escapeHtml($lang['AllFrameworks'] ?? 'All frameworks'); ?></option>
                    <?php foreach ($framework_options as $fw) { ?>
                        <option value="<?php echo $escaper->escapeHtml($fw); ?>" <?php echo $filter_framework === $fw ? 'selected' : ''; ?>><?php echo $escaper->escapeHtml($fw); ?></option>
                    <?php } ?>
                </select>
            </div>
            <div class="col-auto">
                <button type="submit" class="btn btn-sm btn-secondary"><?php echo $escaper->escapeHtml($lang['Filter'] ?? 'Filter'); ?></button>
            </div>
        </form>

        <form id="delete_iso_controls" method="post" action="<?php echo $escaper->escapeHtml($form_action); ?>" onsubmit="return window.confirm(<?php echo $escaper->escapeHtml(json_encode($lang['GenericDeleteItemConfirmation'] ?? 'Are you sure you want to delete the selected items? This cannot be undone.')); ?>);" class="card-body my-2 border">
            <input type="hidden" name="delete_iso_controls" value="1" />
            <div class="d-flex justify-content-between align-items-center mb-2">
                <h4 class="mb-0"><?php echo $escaper->escapeHtml($lang['DeleteISOControls'] ?? 'Delete ISO Controls'); ?></h4>
                <div class="d-flex gap-2">
                    <a href="import_controls.php" class="btn btn-primary">
                        <?php echo $escaper->escapeHtml($lang['ImportControls'] ?? 'Import Controls'); ?>
                    </a>
                    <button type="submit" class="btn btn-submit btn-delete" id="ce-delete-btn">
                        <?php echo $escaper->escapeHtml($lang['Delete'] ?? 'Delete'); ?>
                    </button>
                </div>
            </div>
            <div class="table-responsive">
                <table class="table table-striped table-sm mb-0" id="iso_controls_delete_table">
                    <thead>
                        <tr>
                            <th style="width: 2.5rem;"><input type="checkbox" id="ce-check-all-iso" onclick="checkAllIso(this);" /></th>
                            <th><?php echo $escaper->escapeHtml($lang['Control'] ?? 'Control'); ?></th>
                            <th><?php echo $escaper->escapeHtml($lang['Framework'] ?? 'Framework'); ?></th>
                            <th><?php echo $escaper->escapeHtml($lang['Domain'] ?? 'Domain'); ?></th>
                            <th><?php echo $escaper->escapeHtml($lang['ControlClass'] ?? 'Control Class'); ?></th>
                            <th><?php echo $escaper->escapeHtml($lang['Status'] ?? 'Status'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if ($controls === []) { ?>
                        <tr><td colspan="6" class="text-center text-muted py-3"><?php echo $escaper->escapeHtml($lang['NoResultsFound'] ?? 'No controls found.'); ?></td></tr>
                    <?php } ?>
                    <?php foreach ($controls as $c) { ?>
                        <?php if ((int) $c['id'] <= 0) { continue; } ?>
                        <tr>
                            <td>
                                <input type="checkbox" class="ce-iso-control-check" name="controls[]" value="<?php echo (int) $c['id']; ?>" />
                            </td>
                            <td>
                                <strong><?php echo $escaper->escapeHtml((string) $c['control_id']); ?></strong><br>
                                <span class="text-muted"><?php echo $escaper->escapeHtml((string) $c['title']); ?></span>
                            </td>
                            <td><?php echo $escaper->escapeHtml((string) $c['framework']); ?></td>
                            <td><?php echo $escaper->escapeHtml((string) $c['domain']); ?></td>
                            <td><?php echo $escaper->escapeHtml((string) ($c['control_class'] ?? '')); ?></td>
                            <td><?php echo $escaper->escapeHtml((string) ($c['status'] ?? '')); ?></td>
                        </tr>
                    <?php } ?>
                    </tbody>
                </table>
            </div>
        </form>
    </div>
</div>
<script type="text/javascript">
function checkAllIso(bx) {
    document.querySelectorAll('.ce-iso-control-check').forEach(function (el) {
        el.checked = !!bx.checked;
    });
}
</script>
<?php
render_footer();
