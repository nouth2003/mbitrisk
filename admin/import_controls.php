<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once(realpath(__DIR__ . '/require_admin.php'));
require_once(realpath(__DIR__ . '/../includes/renderutils.php'));
require_once(realpath(__DIR__ . '/../includes/ce_control_library_import.php'));

ce_control_library_migrate_schema_if_needed();

if (isset($_GET['template']) && (string) $_GET['template'] === '1') {
    ce_control_library_import_send_template_xlsx();
}

$import_result = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['import_ce_controls'])) {
    $dry_run = !empty($_POST['dry_run']);

    if (!isset($_FILES['file']) || !is_array($_FILES['file'])) {
        set_alert(true, 'bad', $lang['ControlImportNoFile'] ?? 'No file uploaded.');
        refresh('import_controls.php');
    }

    $file = $_FILES['file'];
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        set_alert(true, 'bad', ($lang['ControlImportUploadError'] ?? 'Error uploading file.') . ' (' . (int) ($file['error'] ?? 0) . ')');
        refresh('import_controls.php');
    }

    $extension = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
    if (!in_array($extension, ['xlsx', 'xls', 'csv'], true)) {
        set_alert(true, 'bad', $lang['ControlImportInvalidFormat'] ?? 'Invalid file format. Please upload .xlsx or .csv.');
        refresh('import_controls.php');
    }

    try {
        $raw_rows = ce_control_library_import_load_file(
            (string) $file['tmp_name'],
            (string) ($file['name'] ?? '')
        );
        $rows = ce_control_library_import_rows_from_spreadsheet($raw_rows);
        if ($rows === []) {
            set_alert(true, 'bad', $lang['ControlImportNoDataRows'] ?? 'No data rows found in the uploaded file.');
            refresh('import_controls.php');
        }

        $import_result = ce_control_library_import_from_rows($rows, ['dry_run' => $dry_run]);
        if ($dry_run) {
            set_alert(true, 'good', $lang['ControlImportDryRunComplete'] ?? 'Dry-run validation completed. No records were saved.');
        } elseif (($import_result['created'] ?? 0) > 0 || ($import_result['updated'] ?? 0) > 0) {
            set_alert(true, 'good', $lang['ControlImportCompleted'] ?? 'Control import completed.');
        } else {
            set_alert(true, 'bad', $lang['ControlImportNoRecordsSaved'] ?? 'No controls were imported.');
        }
    } catch (Throwable $e) {
        error_log('CE control import error: ' . $e->getMessage());
        set_alert(true, 'bad', ($lang['ControlImportProcessingError'] ?? 'Error processing file:') . ' ' . $e->getMessage());
        refresh('import_controls.php');
    }
}

render_header_and_sidebar(['CUSTOM:common.js'], ['check_admin' => true]);

$domain_map = ce_control_library_governance_domain_class_map();
$framework_options = ce_control_library_framework_options();
$threat_options = ce_control_library_threat_catalog_options();
?>
<div class="row bg-white">
    <div class="col-12">
        <div class="card-body my-2 border">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h4 class="mb-0"><?php echo $escaper->escapeHtml($lang['ImportControls'] ?? 'Import Controls'); ?></h4>
                <div class="d-flex gap-2">
                    <a href="import_controls.php?template=1" class="btn btn-success btn-sm">
                        <?php echo $escaper->escapeHtml($lang['ControlImportDownloadTemplate'] ?? 'Download Template'); ?>
                    </a>
                    <a href="delete_iso_controls.php" class="btn btn-secondary btn-sm">
                        <?php echo $escaper->escapeHtml($lang['DeleteISOControls'] ?? 'Delete ISO Controls'); ?>
                    </a>
                </div>
            </div>

            <p class="text-muted">
                <?php echo $escaper->escapeHtml($lang['ControlImportDescription'] ?? 'Bulk import controls into the CE Control Library from Excel (.xlsx) or CSV. Rows are validated against governance domain/class mappings and the threat catalog, then upserted by Control ID.'); ?>
            </p>
            <p class="text-muted mb-0">
                <?php echo $escaper->escapeHtml($lang['ControlImportThreatsHint'] ?? 'In the Threats column, use threat names (comma or semicolon separated). See the Threat Catalog sheet in the downloaded template.'); ?>
            </p>

            <form method="post" enctype="multipart/form-data" class="row g-3 align-items-end">
                <input type="hidden" name="import_ce_controls" value="1" />
                <div class="col-md-6">
                    <label for="file" class="form-label"><?php echo $escaper->escapeHtml($lang['SelectFile'] ?? 'Select file'); ?></label>
                    <input type="file" class="form-control" name="file" id="file" accept=".xlsx,.csv,.xls" required />
                </div>
                <div class="col-md-3">
                    <div class="form-check mt-4">
                        <input class="form-check-input" type="checkbox" name="dry_run" id="dry_run" value="1" />
                        <label class="form-check-label" for="dry_run">
                            <?php echo $escaper->escapeHtml($lang['ControlImportDryRun'] ?? 'Dry-run (validate only)'); ?>
                        </label>
                    </div>
                </div>
                <div class="col-md-3">
                    <button type="submit" class="btn btn-primary w-100">
                        <?php echo $escaper->escapeHtml($lang['Upload'] ?? 'Upload'); ?>
                    </button>
                </div>
            </form>
        </div>

        <div class="card-body my-2 border">
            <h5><?php echo $escaper->escapeHtml($lang['ControlImportExpectedColumns'] ?? 'Expected columns'); ?></h5>
            <ul class="mb-0">
                <?php foreach (ce_control_library_import_template_headers() as $header) { ?>
                    <li><code><?php echo $escaper->escapeHtml($header); ?></code></li>
                <?php } ?>
            </ul>
        </div>

        <div class="card-body my-2 border">
            <h5><?php echo $escaper->escapeHtml($lang['ControlImportGovernanceReference'] ?? 'Valid domain / control class pairs'); ?></h5>
            <?php if ($domain_map === []) { ?>
                <p class="text-muted mb-0"><?php echo $escaper->escapeHtml($lang['ControlImportNoGovernanceValues'] ?? 'No governance domain values configured. Add Domain values in Configure first.'); ?></p>
            <?php } else { ?>
                <div class="table-responsive">
                    <table class="table table-sm table-striped mb-0">
                        <thead>
                            <tr>
                                <th><?php echo $escaper->escapeHtml($lang['Domain'] ?? 'Domain'); ?></th>
                                <th><?php echo $escaper->escapeHtml($lang['ControlClass'] ?? 'Control Class'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($domain_map as $domain => $classes) { ?>
                            <tr>
                                <td><?php echo $escaper->escapeHtml((string) $domain); ?></td>
                                <td><?php echo $escaper->escapeHtml(implode(', ', (array) $classes)); ?></td>
                            </tr>
                        <?php } ?>
                        </tbody>
                    </table>
                </div>
            <?php } ?>
        </div>

        <?php if (is_array($import_result)) { ?>
        <div class="card-body my-2 border">
            <h5><?php echo $escaper->escapeHtml($lang['ControlImportResults'] ?? 'Import results'); ?></h5>
            <ul>
                <li><?php echo $escaper->escapeHtml(($lang['ControlImportCreated'] ?? 'Created') . ': ' . (int) ($import_result['created'] ?? 0)); ?></li>
                <li><?php echo $escaper->escapeHtml(($lang['ControlImportUpdated'] ?? 'Updated') . ': ' . (int) ($import_result['updated'] ?? 0)); ?></li>
                <li><?php echo $escaper->escapeHtml(($lang['ControlImportFailed'] ?? 'Failed') . ': ' . (int) ($import_result['failed'] ?? 0)); ?></li>
            </ul>

            <?php if (!empty($import_result['duplicates'])) { ?>
                <div class="alert alert-warning">
                    <strong><?php echo $escaper->escapeHtml($lang['ControlImportDuplicateIds'] ?? 'Duplicate Control IDs in file'); ?>:</strong>
                    <?php echo $escaper->escapeHtml(implode(', ', (array) $import_result['duplicates'])); ?>
                </div>
            <?php } ?>

            <?php if (!empty($import_result['errors'])) { ?>
                <div class="table-responsive">
                    <table class="table table-sm table-striped mb-0">
                        <thead>
                            <tr>
                                <th><?php echo $escaper->escapeHtml($lang['Row'] ?? 'Row'); ?></th>
                                <th><?php echo $escaper->escapeHtml($lang['Control'] ?? 'Control'); ?></th>
                                <th><?php echo $escaper->escapeHtml($lang['Error'] ?? 'Error'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ((array) $import_result['errors'] as $error) { ?>
                            <tr>
                                <td><?php echo (int) ($error['row'] ?? 0); ?></td>
                                <td><?php echo $escaper->escapeHtml((string) ($error['control_id'] ?? '')); ?></td>
                                <td><?php echo $escaper->escapeHtml((string) ($error['message'] ?? '')); ?></td>
                            </tr>
                        <?php } ?>
                        </tbody>
                    </table>
                </div>
            <?php } ?>
        </div>
        <?php } ?>
    </div>
</div>
<?php
render_footer();
