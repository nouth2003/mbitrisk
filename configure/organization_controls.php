<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Organization Controls — manage framework_controls (same DB table as
 * governance/import_controls.php and governance/index.php).
 */

require_once(realpath(__DIR__ . '/../includes/functions.php'));
require_once(realpath(__DIR__ . '/../includes/authenticate.php'));
require_once(realpath(__DIR__ . '/../includes/alerts.php'));
require_once(realpath(__DIR__ . '/../includes/extras.php'));
require_once(realpath(__DIR__ . '/../vendor/autoload.php'));
require_once(realpath(__DIR__ . '/../includes/governance.php'));
require_once(realpath(__DIR__ . '/../includes/rbac_scope.php'));
require_once(realpath(__DIR__ . '/../includes/ce_control_library_db.php'));

add_security_headers();
add_session_check([]);

require_once(language_file());
global $lang;

if (!user_can_manage_organization_controls()) {
    set_alert(true, 'bad', $lang['NoPermissionForThisAction'] ?? 'You do not have permission to perform this action.');
    header('Location: ../index.php');
    exit;
}

$filter_search = isset($_GET['q']) ? trim((string) $_GET['q']) : '';
$filter_status = isset($_GET['status']) ? trim((string) $_GET['status']) : 'all';
if (!in_array($filter_status, ['1', '0', 'all'], true)) {
    $filter_status = 'all';
}

$page = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;
$per_page_raw = isset($_GET['per_page']) ? trim((string) $_GET['per_page']) : '25';
$show_all = ($per_page_raw === 'all');
$per_page = $show_all ? 0 : (int) $per_page_raw;
if (!$show_all && !in_array($per_page, [10, 25, 50, 100], true)) {
    $per_page = 25;
    $per_page_raw = '25';
}

/**
 * Build query string preserving current filters + pagination options.
 *
 * @param array<string, mixed> $overrides
 */
function organization_controls_query(array $overrides = []): string
{
    global $filter_search, $filter_status, $page, $per_page, $show_all, $per_page_raw;

    $qs = [
        'page' => $page,
        'per_page' => $show_all ? 'all' : $per_page,
    ];
    if ($filter_search !== '') {
        $qs['q'] = $filter_search;
    }
    if ($filter_status !== 'all') {
        $qs['status'] = $filter_status;
    }
    $qs = array_merge($qs, $overrides);
    if (isset($qs['page']) && (int) $qs['page'] <= 1) {
        unset($qs['page']);
    }
    $pp = $qs['per_page'] ?? 25;
    if ($pp === 25 || $pp === '25') {
        unset($qs['per_page']);
    }

    return $qs === [] ? '' : ('?' . http_build_query($qs));
}

/**
 * Preserve filters across redirects.
 */
function organization_controls_redirect_url(): string
{
    return 'organization_controls.php' . organization_controls_query(['page' => 1]);
}

// --- POST: bulk soft-delete (framework_controls.deleted = 1) ---
$action = isset($_GET['action']) ? trim((string) $_GET['action']) : '';
if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && $action === 'bulk_delete'
) {
    if (!defined('IN_SIMPLERISK')) {
        define('IN_SIMPLERISK', true);
    }
    require_once(realpath(__DIR__ . '/../includes/csrf.php'));

    if (!function_exists('validate_csrf_token') || !validate_csrf_token()) {
        set_alert(true, 'bad', $lang['InvalidCSRFToken'] ?? 'Invalid CSRF token. Please try again.');
        refresh(organization_controls_redirect_url());
    }

    if (!user_can_manage_organization_controls()) {
        set_alert(true, 'bad', $lang['NoPermissionForThisAction'] ?? 'You do not have permission to perform this action.');
        refresh(organization_controls_redirect_url());
    }

    $ids = organization_controls_sanitize_ids($_POST['control_ids'] ?? []);

    if ($ids === []) {
        set_alert(true, 'bad', $lang['SelectControlsToDelete'] ?? 'Please select at least one control to delete.');
        refresh(organization_controls_redirect_url());
    }

    try {
        $result = organization_controls_bulk_delete($ids);
    } catch (Throwable $e) {
        error_log('organization_controls bulk_delete: ' . $e->getMessage());
        set_alert(true, 'bad', $lang['ThereWasAProblemDeletingOrganizationControls'] ?? 'There was a problem deleting the selected controls.');
        refresh(organization_controls_redirect_url());
    }

    $messages = [];
    if ($result['deleted'] > 0) {
        $messages[] = ($lang['OrganizationControlsDeletedSuccessfully'] ?? 'Organization controls deleted successfully')
            . ' (' . $result['deleted'] . ')';
    }
    if ($result['in_use'] !== []) {
        $messages[] = ($lang['ControlsInUseCannotDelete'] ?? 'Cannot delete controls that are linked to mitigations.')
            . ' IDs: ' . implode(', ', $result['in_use']);
    }

    if ($result['deleted'] > 0) {
        set_alert(true, 'good', implode(' ', $messages));
    } else {
        set_alert(true, 'bad', $messages !== [] ? implode(' ', $messages) : ($lang['ThereWasAProblemDeletingOrganizationControls'] ?? 'There was a problem deleting the selected controls.'));
    }

    refresh(organization_controls_redirect_url());
}

require_once(realpath(__DIR__ . '/../includes/renderutils.php'));
render_header_and_sidebar(
    ['CUSTOM:common.js'],
    [],
    'OrganizationControls',
    'Configure',
    'OrganizationControls',
    required_localization_keys: ['GenericDeleteItemConfirmation', 'SelectControlsToDelete']
);

// Same dataset as governance/import_controls.php → framework_controls
$status_arg = $filter_status === 'all' ? 'all' : [(int) $filter_status];
$all_controls = get_all_organization_controls($filter_search, $status_arg);
$total_count = count($all_controls);

if ($show_all) {
    $per_page = max(1, $total_count); // avoid division by zero when empty
    $page = 1;
    $total_pages = 1;
    $offset = 0;
    $controls = $all_controls;
    $showing_from = $total_count === 0 ? 0 : 1;
    $showing_to = $total_count;
} else {
    $total_pages = max(1, (int) ceil($total_count / $per_page));
    if ($page > $total_pages) {
        $page = $total_pages;
    }
    $offset = ($page - 1) * $per_page;
    $controls = array_slice($all_controls, $offset, $per_page);
    $showing_from = $total_count === 0 ? 0 : ($offset + 1);
    $showing_to = min($offset + $per_page, $total_count);
}

$form_action = 'organization_controls.php?action=bulk_delete';
$qs = organization_controls_query();
if ($qs !== '') {
    $form_action .= '&' . substr($qs, 1);
}

/**
 * Render Bootstrap pagination for organization controls.
 */
function organization_controls_render_pagination(): void
{
    global $escaper, $lang, $page, $per_page, $show_all, $total_count, $total_pages, $showing_from, $showing_to;

    echo '<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mt-3 mb-2">';
    echo '<small class="text-muted">';
    echo $escaper->escapeHtml(sprintf(
        $lang['ShowingXtoXofX'] ?? 'Showing %s – %s of %s',
        (string) $showing_from,
        (string) $showing_to,
        (string) $total_count
    ));
    echo '</small>';

    echo '<div class="d-flex flex-wrap align-items-center gap-3">';

    if (!$show_all && $total_pages > 1) {
        echo '<nav aria-label="Controls pagination"><ul class="pagination pagination-sm mb-0">';

        if ($page > 1) {
            $prev = 'organization_controls.php' . organization_controls_query(['page' => $page - 1]);
            echo '<li class="page-item"><a class="page-link" href="' . $escaper->escapeHtml($prev) . '">'
                . $escaper->escapeHtml($lang['Previous'] ?? 'Previous') . '</a></li>';
        } else {
            echo '<li class="page-item disabled"><span class="page-link">'
                . $escaper->escapeHtml($lang['Previous'] ?? 'Previous') . '</span></li>';
        }

        $start_page = max(1, $page - 2);
        $end_page = min($total_pages, $page + 2);

        if ($start_page > 1) {
            $url = 'organization_controls.php' . organization_controls_query(['page' => 1]);
            echo '<li class="page-item"><a class="page-link" href="' . $escaper->escapeHtml($url) . '">1</a></li>';
            if ($start_page > 2) {
                echo '<li class="page-item disabled"><span class="page-link">…</span></li>';
            }
        }

        for ($i = $start_page; $i <= $end_page; $i++) {
            if ($i === $page) {
                echo '<li class="page-item active"><span class="page-link">' . $i . '</span></li>';
            } else {
                $url = 'organization_controls.php' . organization_controls_query(['page' => $i]);
                echo '<li class="page-item"><a class="page-link" href="' . $escaper->escapeHtml($url) . '">' . $i . '</a></li>';
            }
        }

        if ($end_page < $total_pages) {
            if ($end_page < $total_pages - 1) {
                echo '<li class="page-item disabled"><span class="page-link">…</span></li>';
            }
            $url = 'organization_controls.php' . organization_controls_query(['page' => $total_pages]);
            echo '<li class="page-item"><a class="page-link" href="' . $escaper->escapeHtml($url) . '">' . $total_pages . '</a></li>';
        }

        if ($page < $total_pages) {
            $next = 'organization_controls.php' . organization_controls_query(['page' => $page + 1]);
            echo '<li class="page-item"><a class="page-link" href="' . $escaper->escapeHtml($next) . '">'
                . $escaper->escapeHtml($lang['Next'] ?? 'Next') . '</a></li>';
        } else {
            echo '<li class="page-item disabled"><span class="page-link">'
                . $escaper->escapeHtml($lang['Next'] ?? 'Next') . '</span></li>';
        }

        echo '</ul></nav>';
    }

    echo '<small class="text-muted">' . $escaper->escapeHtml($lang['ShowPerPage'] ?? 'Per page') . ': ';
    foreach ([10, 25, 50, 100] as $pp) {
        if (!$show_all && $pp === $per_page) {
            echo '<strong class="me-1">' . $pp . '</strong>';
        } else {
            $url = 'organization_controls.php' . organization_controls_query(['per_page' => $pp, 'page' => 1]);
            echo '<a class="me-1" href="' . $escaper->escapeHtml($url) . '">' . $pp . '</a>';
        }
    }
    if ($show_all) {
        echo '<strong class="me-1">' . $escaper->escapeHtml($lang['All'] ?? 'All') . '</strong>';
    } else {
        $url = 'organization_controls.php' . organization_controls_query(['per_page' => 'all', 'page' => 1]);
        echo '<a class="me-1" href="' . $escaper->escapeHtml($url) . '">'
            . $escaper->escapeHtml($lang['All'] ?? 'All') . '</a>';
    }
    echo '</small>';

    echo '</div></div>';
}
?>
<div class="row bg-white">
    <div class="col-12">
        <div class="card-body my-2 border d-flex align-items-center alert alert-warning" role="alert">
            <?php echo $escaper->escapeHtml($lang['OrganizationControlsSoftDeleteNotice'] ?? 'Selected controls will be soft-deleted (hidden from governance). Controls linked to mitigations cannot be deleted.'); ?>
        </div>

        <form method="get" class="card-body my-2 border row g-2 align-items-center">
            <input type="hidden" name="per_page" value="<?php echo $escaper->escapeHtml($show_all ? 'all' : (string) $per_page); ?>" />
            <div class="col-auto">
                <input type="search" name="q" class="form-control form-control-sm"
                       value="<?php echo $escaper->escapeHtml($filter_search); ?>"
                       placeholder="<?php echo $escaper->escapeHtml($lang['SearchControlName'] ?? 'Search by control name...'); ?>"
                       style="min-width: 220px;" />
            </div>
            <div class="col-auto">
                <select name="status" class="form-select form-select-sm">
                    <option value="all" <?php echo $filter_status === 'all' ? 'selected' : ''; ?>>
                        <?php echo $escaper->escapeHtml($lang['All'] ?? 'All'); ?>
                    </option>
                    <option value="1" <?php echo $filter_status === '1' ? 'selected' : ''; ?>>
                        <?php echo $escaper->escapeHtml($lang['Active'] ?? 'Active'); ?>
                    </option>
                    <option value="0" <?php echo $filter_status === '0' ? 'selected' : ''; ?>>
                        <?php echo $escaper->escapeHtml($lang['Inactive'] ?? 'Inactive'); ?>
                    </option>
                </select>
            </div>
            <div class="col-auto">
                <button type="submit" class="btn btn-sm btn-secondary">
                    <?php echo $escaper->escapeHtml($lang['Filter'] ?? 'Filter'); ?>
                </button>
            </div>
        </form>

        <form id="organization_controls_form" method="post"
              action="<?php echo $escaper->escapeHtml($form_action); ?>"
              class="card-body my-2 border">
            <?php echo csrf_token_field(); ?>
            <div class="d-flex justify-content-between align-items-center mb-2">
                <h4 class="mb-0">
                    <?php echo $escaper->escapeHtml($lang['OrganizationControls'] ?? 'Organization Controls'); ?>
                    <small class="text-muted">(<?php echo (int) $total_count; ?>)</small>
                </h4>
                <div class="d-flex gap-2">
                    <a href="../governance/import_controls.php" class="btn btn-primary">
                        <?php echo $escaper->escapeHtml($lang['ImportControls'] ?? 'Import Controls'); ?>
                    </a>
                    <a href="../governance/index.php" class="btn btn-secondary">
                        <?php echo $escaper->escapeHtml($lang['DefineControlFrameworks'] ?? 'Governance'); ?>
                    </a>
                    <button type="button" class="btn btn-submit btn-delete" id="org-controls-delete-btn" disabled
                            data-bs-toggle="modal" data-bs-target="#orgControlsDeleteModal">
                        <?php echo $escaper->escapeHtml($lang['DeleteSelectedControls'] ?? 'Delete Selected'); ?>
                    </button>
                </div>
            </div>

            <?php organization_controls_render_pagination(); ?>

            <div class="table-responsive">
                <table class="table table-striped table-sm mb-0" id="organization_controls_table">
                    <thead>
                        <tr>
                            <th style="width: 2.5rem;">
                                <input type="checkbox" id="org-controls-check-all" title="<?php echo $escaper->escapeHtml($lang['SelectAll'] ?? 'Select All'); ?>" />
                            </th>
                            <th><?php echo $escaper->escapeHtml($lang['ControlID'] ?? 'Control ID'); ?></th>
                            <th><?php echo $escaper->escapeHtml($lang['ControlName'] ?? 'Control Name'); ?></th>
                            <th><?php echo $escaper->escapeHtml($lang['Domain'] ?? 'Domain'); ?></th>
                            <th><?php echo $escaper->escapeHtml($lang['ControlClass'] ?? 'Control Class'); ?></th>
                            <th><?php echo $escaper->escapeHtml($lang['Status'] ?? 'Status'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if ($controls === []) { ?>
                        <tr>
                            <td colspan="6" class="text-center text-muted py-3">
                                <?php echo $escaper->escapeHtml($lang['NoResultsFound'] ?? 'No controls found.'); ?>
                            </td>
                        </tr>
                    <?php } ?>
                    <?php foreach ($controls as $c) { ?>
                        <?php
                        $cid = (int) ($c['id'] ?? 0);
                        if ($cid <= 0) {
                            continue;
                        }
                        $control_id_label = trim((string) ($c['control_number'] ?? ''));
                        if ($control_id_label === '') {
                            $control_id_label = (string) $cid;
                        }
                        $control_name = trim((string) ($c['short_name'] ?? ''));
                        if ($control_name === '') {
                            $control_name = (string) ($c['long_name'] ?? '');
                        }
                        $domain = (string) ($c['family_short_name'] ?? '');
                        $control_class = (string) ($c['control_class_name'] ?? '');
                        $status_val = (int) ($c['control_status'] ?? 1);
                        $status_label = $status_val === 1
                            ? ($lang['Active'] ?? 'Active')
                            : ($lang['Inactive'] ?? 'Inactive');
                        ?>
                        <tr>
                            <td>
                                <input type="checkbox" class="org-control-check" name="control_ids[]"
                                       value="<?php echo $cid; ?>" />
                            </td>
                            <td><strong><?php echo $escaper->escapeHtml($control_id_label); ?></strong></td>
                            <td><?php echo $escaper->escapeHtml($control_name); ?></td>
                            <td><?php echo $escaper->escapeHtml($domain); ?></td>
                            <td><?php echo $escaper->escapeHtml($control_class); ?></td>
                            <td><?php echo $escaper->escapeHtml($status_label); ?></td>
                        </tr>
                    <?php } ?>
                    </tbody>
                </table>
            </div>

            <?php organization_controls_render_pagination(); ?>
        </form>
    </div>
</div>

<div class="modal fade" id="orgControlsDeleteModal" tabindex="-1" aria-labelledby="orgControlsDeleteModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="orgControlsDeleteModalLabel">
                    <?php echo $escaper->escapeHtml($lang['DeleteSelectedControls'] ?? 'Delete Selected'); ?>
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <?php echo $escaper->escapeHtml($lang['GenericDeleteItemConfirmation'] ?? 'Are you sure you want to delete the selected items?'); ?>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
                    <?php echo $escaper->escapeHtml($lang['Cancel'] ?? 'Cancel'); ?>
                </button>
                <button type="button" class="btn btn-danger" id="org-controls-confirm-delete">
                    <?php echo $escaper->escapeHtml($lang['Delete'] ?? 'Delete'); ?>
                </button>
            </div>
        </div>
    </div>
</div>

<script type="text/javascript">
(function () {
    var checkAll = document.getElementById('org-controls-check-all');
    var deleteBtn = document.getElementById('org-controls-delete-btn');
    var form = document.getElementById('organization_controls_form');
    var confirmBtn = document.getElementById('org-controls-confirm-delete');

    function rowChecks() {
        return document.querySelectorAll('.org-control-check');
    }

    function updateDeleteButton() {
        var any = false;
        rowChecks().forEach(function (el) {
            if (el.checked) {
                any = true;
            }
        });
        if (deleteBtn) {
            deleteBtn.disabled = !any;
        }
    }

    if (checkAll) {
        checkAll.addEventListener('change', function () {
            var checked = !!checkAll.checked;
            rowChecks().forEach(function (el) {
                el.checked = checked;
            });
            updateDeleteButton();
        });
    }

    rowChecks().forEach(function (el) {
        el.addEventListener('change', updateDeleteButton);
    });

    if (confirmBtn && form) {
        confirmBtn.addEventListener('click', function () {
            if (!Array.prototype.some.call(rowChecks(), function (el) { return el.checked; })) {
                window.alert(<?php echo json_encode($lang['SelectControlsToDelete'] ?? 'Please select at least one control to delete.'); ?>);
                return;
            }
            form.submit();
        });
    }

    updateDeleteButton();
})();
</script>
<?php
render_footer();
