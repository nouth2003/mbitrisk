<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once(realpath(__DIR__ . '/../includes/renderutils.php'));
render_header_and_sidebar(['blockUI', 'select2', 'CUSTOM:common.js'], ['check_governance' => true]);

require_once(realpath(__DIR__ . '/../includes/permissions.php'));
require_once(realpath(__DIR__ . '/../includes/functions.php'));
require_once(realpath(__DIR__ . '/../includes/governance.php'));
require_once(realpath(__DIR__ . '/../includes/ce_control_library_db.php'));
require_once(realpath(__DIR__ . '/../includes/ce_p5_ui.php'));
require_once(realpath(__DIR__ . '/../includes/rbac_unified.php'));
require_once(realpath(__DIR__ . '/../includes/cm/CmAuditService.php'));

// GOV-CM-06: Enforce Unified RBAC cm.catalog.view instead of legacy $_SESSION['governance']
$ce_lib_uid = (int) ($_SESSION['uid'] ?? 0);
if ($ce_lib_uid <= 0 || !rbac_can($ce_lib_uid, 'cm.catalog.view')) {
    set_alert(true, 'bad', $lang['NoPermission'] ?? 'Permission denied (cm.catalog.view)');
    refresh('index.php');
}

ce_control_library_migrate_schema_if_needed();

$ui_lang = ce_control_library_resolve_lang(isset($_GET['lang']) ? (string) $_GET['lang'] : null);

$framework_options = ce_control_library_framework_options();
$domain_class_map = ce_control_library_governance_domain_class_map();
$domain_options = array_keys($domain_class_map);
$threat_catalog_options = ce_control_library_threat_catalog_options();
$execution_class_options = ce_control_library_execution_class_options();
$technical_type_options = ce_control_library_category_type_options();
$csf_function_options = ce_control_library_csf_function_options();
$operational_capability_options = ce_control_library_operational_capability_options();
$security_domain_options = ce_control_library_security_domain_options();
$protection_level_options = ce_control_library_protection_level_options();
$default_domain = (string) ($domain_options[0] ?? '');
$default_control_class = $default_domain !== ''
    ? (string) (($domain_class_map[$default_domain][0] ?? ''))
    : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_control'])) {
    // GOV-CM-06: Enforce Unified RBAC cm.catalog.manage on all writes to ce_control_library
    if (!rbac_can($ce_lib_uid, 'cm.catalog.manage')) {
        set_alert(true, 'bad', $lang['NoPermission'] ?? 'Permission denied (cm.catalog.manage)');
        refresh('ce_control_library.php');
    }
    $protection_level = strtolower(trim((string) ($_POST['protection_level'] ?? '')));
    if (!in_array($protection_level, $protection_level_options, true)) {
        $protection_level = 'medium';
    }

    // UI "Control Class" = preventive/detective/corrective → DB control_type
    $control_type = strtolower(trim((string) ($_POST['control_type'] ?? '')));

    $data = [
        'control_id' => trim((string) ($_POST['control_id'] ?? '')),
        'title' => trim((string) ($_POST['title_en'] ?? $_POST['title'] ?? '')),
        'description' => trim((string) ($_POST['description_en'] ?? $_POST['description'] ?? '')),
        'framework' => trim((string) ($_POST['framework'] ?? '')),
        'domain' => trim((string) ($_POST['domain'] ?? '')),
        'control_class' => trim((string) ($_POST['control_class'] ?? '')),
        'control_type' => $control_type,
        'csf_function' => trim((string) ($_POST['csf_function'] ?? '')),
        'operational_capability' => trim((string) ($_POST['operational_capability'] ?? '')),
        'security_domain' => trim((string) ($_POST['security_domain'] ?? '')),
        // UI "Control Type" Technical/Operational/Management → DB category
        'category' => trim((string) ($_POST['category'] ?? '')),
        'confidentiality_impact' => !empty($_POST['affects_c']) ? $protection_level : 'low',
        'integrity_impact' => !empty($_POST['affects_i']) ? $protection_level : 'low',
        'availability_impact' => !empty($_POST['affects_a']) ? $protection_level : 'low',
        'tags' => (string) ($_POST['tags'] ?? ''),
        'threat_ids' => (array) ($_POST['threat_ids'] ?? []),
        'use_cases' => trim((string) ($_POST['use_cases_en'] ?? $_POST['use_cases'] ?? '')),
        'implementation_guidance' => trim((string) ($_POST['implementation_guidance_en'] ?? $_POST['implementation_guidance'] ?? '')),
        'ai_summary' => trim((string) ($_POST['ai_summary_en'] ?? $_POST['ai_summary'] ?? '')),
        'ai_context' => trim((string) ($_POST['ai_context'] ?? '')),
        'ai_keywords' => (string) ($_POST['ai_keywords'] ?? ''),
        'status' => !empty($_POST['is_active']) ? 'active' : 'inactive',
        'is_custom' => !empty($_POST['is_custom']),
    ];

    if ($data['control_class'] === '' && $data['domain'] !== '') {
        $admin_classes = ce_control_library_admin_control_class_names();
        if (in_array($data['domain'], $admin_classes, true)) {
            $data['control_class'] = $data['domain'];
        } else {
            $first_class = (string) (($domain_class_map[$data['domain']][0] ?? ''));
            if ($first_class !== '') {
                $data['control_class'] = $first_class;
            }
        }
    }

    $translations_by_lang = ce_control_library_translations_from_post($_POST);

    $edit_id = (int) ($_POST['edit_id'] ?? 0);
    $sanitized = ce_control_library_sanitize_input($data);
    $validation = ce_control_library_validate_input($sanitized, $edit_id);

    if (!$validation['ok']) {
        set_alert(true, 'bad', $lang['ValidationError'] ?? 'Please fix validation errors: ' . implode(', ', $validation['errors']));
    } else {
        if ($edit_id > 0) {
            $saved = update_control($edit_id, $sanitized);
            if (!$saved) {
                set_alert(true, 'bad', $lang['ThereWasAProblemUpdatingControl'] ?? 'There was a problem updating the control.');
                refresh('ce_control_library.php');
            }
            ce_control_library_persist_translations((string) $sanitized['control_id'], $sanitized, $translations_by_lang);
            // GOV-CM-06: Mark draft for Maker-Checker SoD & record immutable cm_audit_log
            $cmDb = db_open();
            $cmDb->prepare('UPDATE ce_control_library SET approval_status = "draft", created_by = :uid, approved_by = NULL, approved_at = NULL, row_version = row_version + 1 WHERE id = :id')
                ->execute([':uid' => $ce_lib_uid, ':id' => $edit_id]);
            \Cm\CmAuditService::record($cmDb, 'CONTROL_CATALOG', $edit_id, 'UPDATE_DRAFT', $ce_lib_uid, null, [
                'control_id' => $sanitized['control_id'],
                'title' => $sanitized['title'],
                'approval_status' => 'draft',
                'source' => 'ce_control_library.php',
            ]);
            db_close($cmDb);
            $msg = ($lang['Updated'] ?? 'Control updated') . ' (draft — pending Maker-Checker approval)';
        } else {
            $created = create_control($sanitized);
            if ($created <= 0) {
                set_alert(true, 'bad', $lang['ThereWasAProblemCreatingControl'] ?? 'There was a problem creating the control.');
                refresh('ce_control_library.php');
            }
            ce_control_library_persist_translations((string) $sanitized['control_id'], $sanitized, $translations_by_lang);
            // GOV-CM-06: Mark draft for Maker-Checker SoD & record immutable cm_audit_log
            $cmDb = db_open();
            $cmDb->prepare('UPDATE ce_control_library SET approval_status = "draft", created_by = :uid, approved_by = NULL, approved_at = NULL, version = 1, row_version = 1 WHERE id = :id')
                ->execute([':uid' => $ce_lib_uid, ':id' => $created]);
            \Cm\CmAuditService::record($cmDb, 'CONTROL_CATALOG', (int) $created, 'CREATE', $ce_lib_uid, null, [
                'control_id' => $sanitized['control_id'],
                'title' => $sanitized['title'],
                'approval_status' => 'draft',
                'source' => 'ce_control_library.php',
            ]);
            db_close($cmDb);
            $msg = ($lang['Created'] ?? 'Control created') . ' (draft — pending Maker-Checker approval)';
        }
        if (!empty($validation['warnings'])) {
            $msg .= ' (warnings: ' . implode(', ', (array) $validation['warnings']) . ')';
        }
        set_alert(true, 'good', $msg);
    }
    refresh('ce_control_library.php');
}

$filter_framework = isset($_GET['framework']) ? (string) $_GET['framework'] : null;
$filter_domain = isset($_GET['domain']) ? (string) $_GET['domain'] : null;
$filter_search = isset($_GET['q']) ? trim((string) $_GET['q']) : '';
$controls = get_control_library(
    ($filter_framework !== null && $filter_framework !== '') ? $filter_framework : null,
    ($filter_domain !== null && $filter_domain !== '') ? $filter_domain : null,
    null,
    $filter_search !== '' ? $filter_search : null,
    $ui_lang
);

$domains = $domain_options;
sort($domains);

$controls_view_payload = [];
foreach ($controls as $c) {
    $cid = (int) ($c['id'] ?? 0);
    if ($cid <= 0) {
        continue;
    }
    $control_ref = (string) ($c['control_id'] ?? '');
    $all_translations = $control_ref !== '' ? ce_control_library_get_translations_for_control($control_ref) : [];
    $controls_view_payload[$cid] = [
        'id' => $cid,
        'control_id' => $control_ref,
        'title' => (string) ($c['title'] ?? ''),
        'description' => (string) ($c['description'] ?? ''),
        'framework' => (string) ($c['framework'] ?? ''),
        'domain' => (string) ($c['domain'] ?? ''),
        'control_class' => (string) ($c['control_class'] ?? ''),
        'control_type' => (string) ($c['control_type'] ?? ''),
        'category' => (string) ($c['category'] ?? ''),
        'csf_function' => (string) ($c['csf_function'] ?? ''),
        'operational_capability' => (string) ($c['operational_capability'] ?? ''),
        'security_domain' => (string) ($c['security_domain'] ?? ''),
        'cia' => $c['cia'] ?? ['C' => 'low', 'I' => 'low', 'A' => 'low'],
        'tags' => (array) ($c['tags'] ?? []),
        'threat_ids' => array_values(array_map('intval', (array) ($c['threat_ids'] ?? []))),
        'use_cases' => (string) ($c['use_cases'] ?? ''),
        'implementation_guidance' => (string) ($c['implementation_guidance'] ?? ''),
        'ai_summary' => (string) ($c['ai_summary'] ?? ''),
        'ai_context' => (string) ($c['ai_context'] ?? ''),
        'ai_keywords' => (array) ($c['ai_keywords'] ?? []),
        'status' => (string) ($c['status'] ?? ''),
        'is_custom' => !empty($c['is_custom']),
        'translations' => $all_translations,
        'title_en' => (string) ($all_translations['en']['title'] ?? $c['title_en'] ?? $c['title'] ?? ''),
        'title_vi' => (string) ($all_translations['vi']['title'] ?? ''),
        'description_en' => (string) ($all_translations['en']['description'] ?? $c['description_en'] ?? $c['description'] ?? ''),
        'description_vi' => (string) ($all_translations['vi']['description'] ?? ''),
        'use_cases_en' => (string) ($all_translations['en']['use_cases'] ?? $c['use_cases_en'] ?? $c['use_cases'] ?? ''),
        'use_cases_vi' => (string) ($all_translations['vi']['use_cases'] ?? ''),
        'implementation_guidance_en' => (string) ($all_translations['en']['implementation_guidance'] ?? $c['implementation_guidance_en'] ?? $c['implementation_guidance'] ?? ''),
        'implementation_guidance_vi' => (string) ($all_translations['vi']['implementation_guidance'] ?? ''),
        'ai_summary_en' => (string) ($all_translations['en']['ai_summary'] ?? $c['ai_summary_en'] ?? $c['ai_summary'] ?? ''),
        'ai_summary_vi' => (string) ($all_translations['vi']['ai_summary'] ?? ''),
    ];
}

?>
<div class="container-fluid">
    <h2><?php echo $escaper->escapeHtml($lang['ControlLibrary'] ?? 'Control Library'); ?></h2>
    <p class="text-muted"><?php echo $escaper->escapeHtml($lang['ControlLibraryHelp'] ?? 'Standardized ISO/NIST/CIS control metadata for recommendations and AI suggestions.'); ?></p>

    <div class="btn-group btn-group-sm mb-2" role="group" aria-label="Language">
        <?php foreach (CE_CONTROL_LIBRARY_SUPPORTED_LANGS as $supported_lang) { ?>
            <a href="?<?php echo $escaper->escapeHtml(http_build_query(array_merge($_GET, ['lang' => $supported_lang]))); ?>"
               class="btn btn-<?php echo $ui_lang === $supported_lang ? 'primary' : 'outline-secondary'; ?>">
                <?php echo $escaper->escapeHtml(strtoupper($supported_lang)); ?>
            </a>
        <?php } ?>
    </div>

    <form method="get" class="row g-2 mb-3 align-items-center">
        <input type="hidden" name="lang" value="<?php echo $escaper->escapeHtml($ui_lang); ?>" />
        <div class="col-auto">
            <input type="search" name="q" value="<?php echo $escaper->escapeHtml($filter_search); ?>" class="form-control form-control-sm" placeholder="<?php echo $escaper->escapeHtml($lang['SearchControlName'] ?? 'Search by control name...'); ?>" style="min-width: 220px;" />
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
            <select id="ce-filter-domain" name="domain" class="form-select form-select-sm">
                <option value=""><?php echo $escaper->escapeHtml($lang['AllDomains'] ?? 'All domains'); ?></option>
                <?php foreach ($domains as $d) { ?>
                    <option value="<?php echo $escaper->escapeHtml($d); ?>" <?php echo $filter_domain === $d ? 'selected' : ''; ?>><?php echo $escaper->escapeHtml($d); ?></option>
                <?php } ?>
            </select>
        </div>
        <div class="col-auto"><button type="submit" class="btn btn-sm btn-secondary"><?php echo $escaper->escapeHtml($lang['Filter'] ?? 'Filter'); ?></button></div>
        <div class="col-auto ms-auto">
            <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#ce-control-add-modal">
                <?php echo $escaper->escapeHtml($lang['AddControl'] ?? 'Add control'); ?>
            </button>
        </div>
    </form>

    <div class="row">
        <div class="col-lg-12">
            <div class="card">
                <div class="table-responsive">
                    <table class="table table-striped table-sm mb-0">
                        <thead>
                            <tr>
                                <th><?php echo $escaper->escapeHtml($lang['Control'] ?? 'Control'); ?></th>
                                <th><?php echo $escaper->escapeHtml($lang['Framework'] ?? 'Framework'); ?></th>
                                <th><?php echo $escaper->escapeHtml($lang['Domain'] ?? 'Domain'); ?></th>
                                <th><?php echo $escaper->escapeHtml($lang['ControlClass'] ?? 'Control Class'); ?></th>
                                <th><?php echo $escaper->escapeHtml($lang['CSFFunction'] ?? 'CSF Function'); ?></th>
                                <th>CIA</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php if ($controls === []) { ?>
                            <tr><td colspan="6" class="text-muted text-center py-3"><?php echo $escaper->escapeHtml($lang['NoResultsFound'] ?? 'No controls found.'); ?></td></tr>
                        <?php } ?>
                        <?php foreach ($controls as $c) { ?>
                            <tr>
                                <td>
                                    <a href="#" class="ce-control-view-link text-decoration-none" data-control-id="<?php echo (int) $c['id']; ?>" title="<?php echo $escaper->escapeHtml($lang['Edit'] ?? 'Edit'); ?>">
                                        <strong><?php echo $escaper->escapeHtml((string) $c['control_id']); ?></strong><br>
                                        <span class="text-muted"><?php echo $escaper->escapeHtml((string) $c['title']); ?></span>
                                    </a>
                                </td>
                                <td><?php echo $escaper->escapeHtml((string) $c['framework']); ?></td>
                                <td><?php echo $escaper->escapeHtml((string) $c['domain']); ?></td>
                                <td><?php echo $escaper->escapeHtml(ce_control_library_format_option_label((string) ($c['control_type'] ?? ''))); ?></td>
                                <td><?php echo $escaper->escapeHtml((string) ($c['csf_function'] ?? '')); ?></td>
                                <td class="small">
                                    C:<?php echo $escaper->escapeHtml((string) ($c['cia']['C'] ?? '')); ?><br>
                                    I:<?php echo $escaper->escapeHtml((string) ($c['cia']['I'] ?? '')); ?><br>
                                    A:<?php echo $escaper->escapeHtml((string) ($c['cia']['A'] ?? '')); ?>
                                </td>
                            </tr>
                        <?php } ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<style>
#ce-control-add-modal .nav-tabs .nav-link { font-size: 0.875rem; }
#ce-control-add-modal .ce-tab-pane { display: none; }
#ce-control-add-modal .ce-tab-pane.active { display: block; }
#ce-control-add-modal .ce-section-title {
    font-size: 0.75rem; font-weight: 600; letter-spacing: 0.04em; text-transform: uppercase;
    color: #6c757d; border-bottom: 1px solid #dee2e6; padding-bottom: 0.35rem; margin: 0.25rem 0 0.85rem;
}
#ce-control-add-modal .ce-field-row { display: grid; grid-template-columns: 9.5rem 1fr; gap: 0.5rem 0.75rem; align-items: start; margin-bottom: 0.75rem; }
#ce-control-add-modal .ce-field-row > label { margin: 0; padding-top: 0.35rem; font-size: 0.875rem; color: #495057; }
#ce-control-add-modal .ce-field-row > label .ce-req { color: #dc3545; margin-left: 0.15rem; }
#ce-control-add-modal .ce-field-hint { display: block; margin-top: 0.25rem; font-size: 0.75rem; color: #6c757d; line-height: 1.35; }
#ce-control-add-modal .ce-affects-group { display: flex; gap: 1.25rem; align-items: center; padding-top: 0.3rem; flex-wrap: wrap; }
#ce-control-add-modal .ce-check-inline { display: inline-flex; align-items: center; gap: 0.35rem; margin: 0; font-size: 0.875rem; }
#ce-control-add-modal .ce-advanced-flags { display: flex; gap: 1.5rem; align-items: center; padding-top: 0.3rem; flex-wrap: wrap; }
#ce-control-add-modal .select2-container { width: 100% !important; }
#ce-control-add-modal .select2-container--default .select2-selection--multiple {
    min-height: 31px; border-color: #ced4da; font-size: 0.875rem;
}
#ce-control-add-modal .select2-dropdown { z-index: 1060; }
#ce-control-add-modal .ce-content-lang-pane { display: none; }
#ce-control-add-modal .ce-content-lang-pane.active { display: block; }
</style>
<div class="modal fade" id="ce-control-add-modal" tabindex="-1" aria-labelledby="ce-control-form-modal-label" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="ce-control-form-modal-label"><?php echo $escaper->escapeHtml($lang['AddControl'] ?? 'Add control'); ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="post" id="ce-control-add-form" autocomplete="off">
                <div class="modal-body">
                    <input type="hidden" name="save_control" value="1" />
                    <input type="hidden" name="edit_id" id="ce-form-edit-id" value="0" />
                    <input type="hidden" name="control_class" id="ce-add-control-class" value="" />

                    <ul class="nav nav-tabs mb-3" id="ce-add-control-tabs" role="tablist">
                        <li class="nav-item" role="presentation">
                            <button type="button" class="nav-link active" data-ce-tab="basic">Basic</button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button type="button" class="nav-link" data-ce-tab="classification">Classification</button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button type="button" class="nav-link" data-ce-tab="risk">Risk Mapping</button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button type="button" class="nav-link" data-ce-tab="ai">AI</button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button type="button" class="nav-link" data-ce-tab="advanced">Advanced</button>
                        </li>
                    </ul>

                    <div class="ce-tab-pane active" data-ce-pane="basic">
                        <div class="ce-section-title">Basic Info</div>
                        <div class="ce-field-row">
                            <label for="ce-add-control-id"><?php echo $escaper->escapeHtml($lang['ControlId'] ?? 'Control ID'); ?><span class="ce-req">*</span></label>
                            <div>
                                <input id="ce-add-control-id" class="form-control form-control-sm" name="control_id" required value="" placeholder="" />
                                <span class="ce-field-hint">Mã định danh duy nhất của control (ví dụ: AC-01, A.9.2.1).</span>
                            </div>
                        </div>
                        <div class="ce-field-row">
                            <label><?php echo $escaper->escapeHtml($lang['Language'] ?? 'Language'); ?></label>
                            <div>
                                <ul class="nav nav-pills nav-fill mb-2" id="ce-content-lang-tabs" role="tablist">
                                    <li class="nav-item" role="presentation">
                                        <button type="button" class="nav-link active" data-ce-content-lang="en">English</button>
                                    </li>
                                    <li class="nav-item" role="presentation">
                                        <button type="button" class="nav-link" data-ce-content-lang="vi">Vietnamese</button>
                                    </li>
                                </ul>
                            </div>
                        </div>
                        <div class="ce-content-lang-pane active" data-ce-content-lang-pane="en">
                            <div class="ce-field-row">
                                <label for="ce-add-title-en"><?php echo $escaper->escapeHtml($lang['Title'] ?? 'Title'); ?> (EN)<span class="ce-req">*</span></label>
                                <div>
                                    <input id="ce-add-title-en" class="form-control form-control-sm" name="title_en" required value="" placeholder="" />
                                </div>
                            </div>
                            <div class="ce-field-row">
                                <label for="ce-add-description-en"><?php echo $escaper->escapeHtml($lang['Description'] ?? 'Description'); ?> (EN)<span class="ce-req">*</span></label>
                                <div>
                                    <textarea id="ce-add-description-en" class="form-control form-control-sm" name="description_en" rows="3" required></textarea>
                                </div>
                            </div>
                        </div>
                        <div class="ce-content-lang-pane" data-ce-content-lang-pane="vi">
                            <div class="ce-field-row">
                                <label for="ce-add-title-vi"><?php echo $escaper->escapeHtml($lang['Title'] ?? 'Title'); ?> (VI)</label>
                                <div>
                                    <input id="ce-add-title-vi" class="form-control form-control-sm" name="title_vi" value="" placeholder="" />
                                </div>
                            </div>
                            <div class="ce-field-row">
                                <label for="ce-add-description-vi"><?php echo $escaper->escapeHtml($lang['Description'] ?? 'Description'); ?> (VI)</label>
                                <div>
                                    <textarea id="ce-add-description-vi" class="form-control form-control-sm" name="description_vi" rows="3"></textarea>
                                </div>
                            </div>
                        </div>
                        <div class="ce-field-row d-none">
                            <label for="ce-add-title"><?php echo $escaper->escapeHtml($lang['Title'] ?? 'Title'); ?></label>
                            <div>
                                <input id="ce-add-title" class="form-control form-control-sm" name="title" value="" />
                            </div>
                        </div>
                        <div class="ce-field-row d-none">
                            <label for="ce-add-description"><?php echo $escaper->escapeHtml($lang['Description'] ?? 'Description'); ?></label>
                            <div>
                                <textarea id="ce-add-description" class="form-control form-control-sm" name="description" rows="3"></textarea>
                            </div>
                        </div>
                        <div class="ce-field-row">
                            <label for="ce-add-framework"><?php echo $escaper->escapeHtml($lang['Framework'] ?? 'Framework'); ?><span class="ce-req">*</span></label>
                            <div>
                                <select id="ce-add-framework" class="form-select form-select-sm" name="framework" required>
                                    <option value="" selected><?php echo $escaper->escapeHtml($lang['SelectFramework'] ?? '— Select framework —'); ?></option>
                                    <?php foreach ($framework_options as $fw) { ?>
                                        <option value="<?php echo $escaper->escapeHtml($fw); ?>"><?php echo $escaper->escapeHtml($fw); ?></option>
                                    <?php } ?>
                                </select>
                                <span class="ce-field-hint">Khung chuẩn nguồn (ISO 27001, NIST, CIS…).</span>
                            </div>
                        </div>
                        <div class="ce-field-row">
                            <label for="ce-add-domain"><?php echo $escaper->escapeHtml($lang['Domain'] ?? 'Domain'); ?><span class="ce-req">*</span></label>
                            <div>
                                <select id="ce-add-domain" class="form-select form-select-sm ce-domain-select" name="domain" required>
                                    <option value="" selected><?php echo $escaper->escapeHtml($lang['SelectDomain'] ?? '— Select domain —'); ?></option>
                                    <?php foreach ($domain_options as $domain_opt) { ?>
                                        <option value="<?php echo $escaper->escapeHtml($domain_opt); ?>"><?php echo $escaper->escapeHtml($domain_opt); ?></option>
                                    <?php } ?>
                                </select>
                                <span class="ce-field-hint"><?php echo $escaper->escapeHtml($lang['CeControlLibraryDomainHint'] ?? 'Lĩnh vực kiểm soát — lấy từ Configure → Control Class (add/remove values).'); ?></span>
                            </div>
                        </div>
                        <div class="ce-field-row">
                            <label for="ce-add-tags"><?php echo $escaper->escapeHtml($lang['Tags'] ?? 'Tags'); ?></label>
                            <div>
                                <input id="ce-add-tags" class="form-control form-control-sm" name="tags" value="" placeholder="" />
                                <span class="ce-field-hint">Nhãn phân loại phụ, cách nhau bởi dấu phẩy (ví dụ: IAM, Policy).</span>
                            </div>
                        </div>
                    </div>

                    <div class="ce-tab-pane" data-ce-pane="classification">
                        <div class="ce-section-title">Classification</div>
                        <div class="ce-field-row">
                            <label for="ce-add-control-type">Control Class</label>
                            <div>
                                <select id="ce-add-control-type" class="form-select form-select-sm" name="control_type">
                                    <option value="" selected>— Select —</option>
                                    <?php foreach ($execution_class_options as $opt) {
                                        $opt_val = strtolower(trim((string) $opt)); ?>
                                        <option value="<?php echo $escaper->escapeHtml($opt_val); ?>"><?php echo $escaper->escapeHtml(ce_control_library_format_option_label($opt_val)); ?></option>
                                    <?php } ?>
                                </select>
                                <span class="ce-field-hint">Cách control tác động: Preventive / Detective / Corrective.</span>
                            </div>
                        </div>
                        <div class="ce-field-row">
                            <label for="ce-add-category">Control Type</label>
                            <div>
                                <select id="ce-add-category" class="form-select form-select-sm" name="category">
                                    <option value="" selected>— Select —</option>
                                    <?php foreach ($technical_type_options as $opt) { ?>
                                        <option value="<?php echo $escaper->escapeHtml($opt); ?>"><?php echo $escaper->escapeHtml($opt); ?></option>
                                    <?php } ?>
                                </select>
                                <span class="ce-field-hint">Bản chất triển khai: Technical / Operational / Management.</span>
                            </div>
                        </div>
                        <div class="ce-field-row">
                            <label>Preventive</label>
                            <div>
                            <label class="ce-check-inline">
                                <input type="checkbox" id="ce-add-is-preventive" value="1" />
                            </label>
                                <span class="ce-field-hint">Đánh dấu nếu control nhằm ngăn chặn sự cố trước khi xảy ra.</span>
                            </div>
                        </div>
                        <div class="ce-field-row">
                            <label for="ce-add-csf"><?php echo $escaper->escapeHtml($lang['CSFFunction'] ?? 'Cybersecurity Function'); ?></label>
                            <div>
                                <select id="ce-add-csf" class="form-select form-select-sm" name="csf_function">
                                    <option value="" selected>— Select —</option>
                                    <?php foreach ($csf_function_options as $opt) {
                                        $opt_val = strtolower(trim((string) $opt)); ?>
                                        <option value="<?php echo $escaper->escapeHtml($opt_val); ?>"><?php echo $escaper->escapeHtml(ce_control_library_format_option_label($opt_val)); ?></option>
                                    <?php } ?>
                                </select>
                                <span class="ce-field-hint">Hàm NIST CSF: Identify / Protect / Detect / Respond / Recover.</span>
                            </div>
                        </div>
                        <div class="ce-field-row">
                            <label for="ce-add-opcap"><?php echo $escaper->escapeHtml($lang['OperationalCapability'] ?? 'Operational Capability'); ?></label>
                            <div>
                                <select id="ce-add-opcap" class="form-select form-select-sm" name="operational_capability">
                                    <option value="" selected>— Select —</option>
                                    <?php foreach ($operational_capability_options as $opt) {
                                        $opt_val = strtolower(trim((string) $opt)); ?>
                                        <option value="<?php echo $escaper->escapeHtml($opt_val); ?>"><?php echo $escaper->escapeHtml(ce_control_library_format_option_label($opt_val)); ?></option>
                                    <?php } ?>
                                </select>
                                <span class="ce-field-hint">Năng lực vận hành liên quan (governance, protection, defense…).</span>
                            </div>
                        </div>
                        <div class="ce-field-row">
                            <label for="ce-add-secdom"><?php echo $escaper->escapeHtml($lang['SecurityDomain'] ?? 'Security Domain'); ?></label>
                            <div>
                                <select id="ce-add-secdom" class="form-select form-select-sm" name="security_domain">
                                    <option value="" selected>— Select —</option>
                                    <?php foreach ($security_domain_options as $opt) {
                                        $opt_val = strtolower(trim((string) $opt)); ?>
                                        <option value="<?php echo $escaper->escapeHtml($opt_val); ?>"><?php echo $escaper->escapeHtml(ce_control_library_format_option_label($opt_val)); ?></option>
                                    <?php } ?>
                                </select>
                                <span class="ce-field-hint">Miền bảo mật chiến lược mà control đóng góp.</span>
                            </div>
                        </div>
                    </div>

                    <div class="ce-tab-pane" data-ce-pane="risk">
                        <div class="ce-section-title">Risk Mapping</div>
                        <div class="ce-field-row">
                            <label>Affects</label>
                            <div>
                                <div class="ce-affects-group">
                                    <label class="ce-check-inline"><input type="checkbox" name="affects_c" value="1" /> C</label>
                                    <label class="ce-check-inline"><input type="checkbox" name="affects_i" value="1" /> I</label>
                                    <label class="ce-check-inline"><input type="checkbox" name="affects_a" value="1" /> A</label>
                                </div>
                                <span class="ce-field-hint">Trục CIA (Confidentiality / Integrity / Availability) mà control bảo vệ.</span>
                            </div>
                        </div>
                        <div class="ce-field-row">
                            <label for="ce-add-protection">Protection Level</label>
                            <div>
                                <select id="ce-add-protection" class="form-select form-select-sm" name="protection_level">
                                    <option value="" selected>— Select —</option>
                                    <?php foreach ($protection_level_options as $opt) {
                                        $opt_val = strtolower(trim((string) $opt)); ?>
                                        <option value="<?php echo $escaper->escapeHtml($opt_val); ?>"><?php echo $escaper->escapeHtml(ce_control_library_format_option_label($opt_val)); ?></option>
                                    <?php } ?>
                                </select>
                                <span class="ce-field-hint">Mức bảo vệ áp dụng cho các trục CIA đã chọn (Low / Medium / High).</span>
                            </div>
                        </div>
                        <div class="ce-field-row">
                            <label for="ce-add-threats"><?php echo $escaper->escapeHtml($lang['Threats'] ?? 'Threats'); ?></label>
                            <div>
                                <select id="ce-add-threats" class="form-select form-select-sm ce-threats-select" name="threat_ids[]" multiple data-placeholder="<?php echo $escaper->escapeHtml($lang['SelectThreats'] ?? 'Select threats...'); ?>">
                                    <?php foreach ($threat_catalog_options as $threat_opt) { ?>
                                        <?php $tid = (int) ($threat_opt['id'] ?? 0); ?>
                                        <option value="<?php echo $tid; ?>">
                                            <?php echo $escaper->escapeHtml((string) ($threat_opt['name'] ?? ('#' . $tid)) . ((string) ($threat_opt['category'] ?? '') !== '' ? ' (' . (string) $threat_opt['category'] . ')' : '')); ?>
                                        </option>
                                    <?php } ?>
                                </select>
                                <span class="ce-field-hint">Các mối đe dọa trong catalog mà control giúp giảm thiểu.</span>
                            </div>
                        </div>
                        <div class="ce-content-lang-pane active" data-ce-content-lang-pane="en">
                            <div class="ce-field-row">
                                <label for="ce-add-use-cases-en"><?php echo $escaper->escapeHtml($lang['UseCases'] ?? 'Use Cases'); ?> (EN)</label>
                                <div>
                                    <textarea id="ce-add-use-cases-en" class="form-control form-control-sm" name="use_cases_en" rows="3"></textarea>
                                </div>
                            </div>
                        </div>
                        <div class="ce-content-lang-pane" data-ce-content-lang-pane="vi">
                            <div class="ce-field-row">
                                <label for="ce-add-use-cases-vi"><?php echo $escaper->escapeHtml($lang['UseCases'] ?? 'Use Cases'); ?> (VI)</label>
                                <div>
                                    <textarea id="ce-add-use-cases-vi" class="form-control form-control-sm" name="use_cases_vi" rows="3"></textarea>
                                </div>
                            </div>
                        </div>
                        <div class="ce-field-row d-none">
                            <label for="ce-add-use-cases"><?php echo $escaper->escapeHtml($lang['UseCases'] ?? 'Use Cases'); ?></label>
                            <div>
                                <textarea id="ce-add-use-cases" class="form-control form-control-sm" name="use_cases" rows="3"></textarea>
                            </div>
                        </div>
                    </div>

                    <div class="ce-tab-pane" data-ce-pane="ai">
                        <div class="ce-section-title">AI Intelligence</div>
                        <div class="ce-content-lang-pane active" data-ce-content-lang-pane="en">
                            <div class="ce-field-row">
                                <label for="ce-add-ai-summary-en">AI Summary (EN)</label>
                                <div>
                                    <textarea id="ce-add-ai-summary-en" class="form-control form-control-sm" name="ai_summary_en" rows="3"></textarea>
                                </div>
                            </div>
                        </div>
                        <div class="ce-content-lang-pane" data-ce-content-lang-pane="vi">
                            <div class="ce-field-row">
                                <label for="ce-add-ai-summary-vi">AI Summary (VI)</label>
                                <div>
                                    <textarea id="ce-add-ai-summary-vi" class="form-control form-control-sm" name="ai_summary_vi" rows="3"></textarea>
                                </div>
                            </div>
                        </div>
                        <div class="ce-field-row d-none">
                            <label for="ce-add-ai-summary">AI Summary</label>
                            <div>
                                <textarea id="ce-add-ai-summary" class="form-control form-control-sm" name="ai_summary" rows="3"></textarea>
                            </div>
                        </div>
                        <div class="ce-field-row">
                            <label for="ce-add-ai-context">AI Context</label>
                            <div>
                                <textarea id="ce-add-ai-context" class="form-control form-control-sm" name="ai_context" rows="3"></textarea>
                                <span class="ce-field-hint">Ngữ cảnh khi nào AI nên đề xuất control này.</span>
                            </div>
                        </div>
                        <div class="ce-field-row">
                            <label for="ce-add-ai-keywords">AI Keywords</label>
                            <div>
                                <input id="ce-add-ai-keywords" class="form-control form-control-sm" name="ai_keywords" value="" />
                                <span class="ce-field-hint">Từ khóa matching, cách nhau bởi dấu phẩy (access, iam, auth…).</span>
                            </div>
                        </div>
                    </div>

                    <div class="ce-tab-pane" data-ce-pane="advanced">
                        <div class="ce-section-title">Advanced</div>
                        <div class="ce-field-row">
                            <label>Options</label>
                            <div>
                                <div class="ce-advanced-flags">
                                    <label class="ce-check-inline">
                                        <input type="checkbox" name="is_active" value="1" />
                                        Active
                                    </label>
                                    <label class="ce-check-inline">
                                        <input type="checkbox" name="is_custom" value="1" />
                                        <?php echo $escaper->escapeHtml($lang['CustomControl'] ?? 'Custom Control'); ?>
                                    </label>
                                </div>
                                <span class="ce-field-hint">Active: control khả dụng cho gợi ý. Custom: control tự tạo (không thuộc seed chuẩn).</span>
                            </div>
                        </div>
                        <div class="ce-content-lang-pane active" data-ce-content-lang-pane="en">
                            <div class="ce-field-row">
                                <label for="ce-add-impl-en"><?php echo $escaper->escapeHtml($lang['ImplementationGuidance'] ?? 'Implementation guidance'); ?> (EN)</label>
                                <div>
                                    <textarea id="ce-add-impl-en" class="form-control form-control-sm" name="implementation_guidance_en" rows="3"></textarea>
                                </div>
                            </div>
                        </div>
                        <div class="ce-content-lang-pane" data-ce-content-lang-pane="vi">
                            <div class="ce-field-row">
                                <label for="ce-add-impl-vi"><?php echo $escaper->escapeHtml($lang['ImplementationGuidance'] ?? 'Implementation guidance'); ?> (VI)</label>
                                <div>
                                    <textarea id="ce-add-impl-vi" class="form-control form-control-sm" name="implementation_guidance_vi" rows="3"></textarea>
                                </div>
                            </div>
                        </div>
                        <div class="ce-field-row d-none">
                            <label for="ce-add-impl"><?php echo $escaper->escapeHtml($lang['ImplementationGuidance'] ?? 'Implementation guidance'); ?></label>
                            <div>
                                <textarea id="ce-add-impl" class="form-control form-control-sm" name="implementation_guidance" rows="3"></textarea>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?php echo $escaper->escapeHtml($lang['Cancel'] ?? 'Cancel'); ?></button>
                    <button type="submit" class="btn btn-primary" id="ce-control-form-submit"><?php echo $escaper->escapeHtml($lang['Add'] ?? 'Add'); ?></button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php
$ce_form_labels = [
    'addTitle' => (string) ($lang['AddControl'] ?? 'Add control'),
    'editTitle' => (string) ($lang['EditControl'] ?? 'Edit control'),
    'addSubmit' => (string) ($lang['Add'] ?? 'Add'),
    'editSubmit' => (string) ($lang['Save'] ?? 'Save'),
];
echo "<script>
(function () {
    var domainClassMap = " . json_encode($domain_class_map, JSON_UNESCAPED_UNICODE) . ";
    var controlsViewMap = " . json_encode($controls_view_payload, JSON_UNESCAPED_UNICODE) . ";
    var ceFormLabels = " . json_encode($ce_form_labels, JSON_UNESCAPED_UNICODE) . ";
    var ceFormMode = 'add';
    var pendingThreatIds = null;
    var ceFormSubmitting = false;
    var form = document.getElementById('ce-control-add-form');
    var domainEl = document.getElementById('ce-add-domain');
    var classHidden = document.getElementById('ce-add-control-class');
    var editIdEl = document.getElementById('ce-form-edit-id');
    var controlTypeEl = document.getElementById('ce-add-control-type');
    var preventiveEl = document.getElementById('ce-add-is-preventive');
    var modalTitleEl = document.getElementById('ce-control-form-modal-label');
    var submitBtnEl = document.getElementById('ce-control-form-submit');

    function syncGovernanceClass(force) {
        if (!domainEl || !classHidden) return;
        if (!force && classHidden.value) return;
        var domain = domainEl.value || '';
        var options = Array.isArray(domainClassMap[domain]) ? domainClassMap[domain] : [];
        if (options.length === 1) {
            classHidden.value = options[0];
        } else if (options.indexOf(classHidden.value) === -1) {
            classHidden.value = options.length ? options[0] : '';
        }
    }

    function syncPreventiveFromClass() {
        if (!controlTypeEl || !preventiveEl) return;
        preventiveEl.checked = controlTypeEl.value === 'preventive';
    }

    function syncClassFromPreventive() {
        if (!controlTypeEl || !preventiveEl) return;
        if (preventiveEl.checked) {
            controlTypeEl.value = 'preventive';
        } else if (controlTypeEl.value === 'preventive') {
            controlTypeEl.value = '';
        }
    }

    function showContentLang(lang) {
        document.querySelectorAll('#ce-content-lang-tabs .nav-link').forEach(function (el) {
            el.classList.toggle('active', el.getAttribute('data-ce-content-lang') === lang);
        });
        document.querySelectorAll('#ce-control-add-modal .ce-content-lang-pane').forEach(function (pane) {
            pane.classList.toggle('active', pane.getAttribute('data-ce-content-lang-pane') === lang);
        });
    }

    function syncLegacyEnglishFields() {
        setFieldValue('title', form ? (form.querySelector('[name=\"title_en\"]') || {}).value || '' : '');
        setFieldValue('description', form ? (form.querySelector('[name=\"description_en\"]') || {}).value || '' : '');
        setFieldValue('use_cases', form ? (form.querySelector('[name=\"use_cases_en\"]') || {}).value || '' : '');
        setFieldValue('ai_summary', form ? (form.querySelector('[name=\"ai_summary_en\"]') || {}).value || '' : '');
        setFieldValue('implementation_guidance', form ? (form.querySelector('[name=\"implementation_guidance_en\"]') || {}).value || '' : '');
    }

    function showFormTab(tab) {
        document.querySelectorAll('#ce-add-control-tabs .nav-link').forEach(function (el) {
            el.classList.toggle('active', el.getAttribute('data-ce-tab') === tab);
        });
        document.querySelectorAll('#ce-control-add-modal .ce-tab-pane').forEach(function (pane) {
            pane.classList.toggle('active', pane.getAttribute('data-ce-pane') === tab);
        });
    }

    function setSelectValue(selectEl, value) {
        if (!selectEl) return;
        var val = value == null ? '' : String(value);
        var found = false;
        for (var i = 0; i < selectEl.options.length; i++) {
            if (selectEl.options[i].value === val) {
                found = true;
                break;
            }
        }
        if (!found && val !== '') {
            var opt = document.createElement('option');
            opt.value = val;
            opt.textContent = val;
            selectEl.appendChild(opt);
        }
        selectEl.value = val;
    }

    function setCheckbox(name, checked) {
        var el = form ? form.querySelector('[name=\"' + name + '\"]') : null;
        if (el) el.checked = !!checked;
    }

    function setFieldValue(name, value) {
        if (!form) return;
        var el = form.querySelector('[name=\"' + name + '\"]');
        if (!el) return;
        if (el.tagName === 'SELECT') {
            setSelectValue(el, value);
        } else if (el.type === 'checkbox') {
            el.checked = !!value;
        } else {
            el.value = value == null ? '' : String(value);
        }
    }

    function deriveProtectionLevel(cia) {
        var order = { low: 0, medium: 1, high: 2 };
        var max = 'low';
        ['C', 'I', 'A'].forEach(function (k) {
            var v = String((cia && cia[k]) || 'low').toLowerCase();
            if ((order[v] || 0) > (order[max] || 0)) max = v;
        });
        return max === 'low' ? '' : max;
    }

    function setFormMode(mode) {
        ceFormMode = mode === 'edit' ? 'edit' : 'add';
        if (modalTitleEl) {
            modalTitleEl.textContent = ceFormMode === 'edit' ? ceFormLabels.editTitle : ceFormLabels.addTitle;
        }
        if (submitBtnEl) {
            submitBtnEl.textContent = ceFormMode === 'edit' ? ceFormLabels.editSubmit : ceFormLabels.addSubmit;
        }
    }

    function resolveFrameworkOption(stored) {
        if (!stored) return '';
        var sel = document.getElementById('ce-add-framework');
        if (!sel) return stored;
        for (var i = 0; i < sel.options.length; i++) {
            if (sel.options[i].value === stored) return stored;
        }
        if (/iso|27001/i.test(stored)) {
            for (var j = 0; j < sel.options.length; j++) {
                if (/iso|27001/i.test(sel.options[j].value)) return sel.options[j].value;
            }
        }
        return stored;
    }

    function pinFormDefaults() {
        if (!form) return;
        Array.prototype.forEach.call(form.elements, function (el) {
            if (el.name && el.type !== 'button' && el.type !== 'submit') {
                if (el.type === 'checkbox' || el.type === 'radio') {
                    el.defaultChecked = el.checked;
                } else {
                    el.defaultValue = el.value;
                }
            }
        });
    }

    function resetAddForm() {
        if (!form) return;
        form.reset();
        if (editIdEl) editIdEl.value = '0';
        if (classHidden) classHidden.value = '';
        if (preventiveEl) preventiveEl.checked = false;
        setFormMode('add');
        showFormTab('basic');
        showContentLang('en');
        pendingThreatIds = null;
        if (window.jQuery && jQuery.fn.select2) {
            var \$sel = jQuery('#ce-add-threats');
            if (\$sel.hasClass('select2-hidden-accessible')) {
                \$sel.val(null).trigger('change');
            }
        }
    }

    function populateFormFromControl(data) {
        if (!data || !form) return;
        setFormMode('edit');
        showFormTab('basic');
        if (editIdEl) editIdEl.value = String(data.id || '0');
        setFieldValue('control_id', data.control_id || '');
        setFieldValue('title_en', data.title_en || data.title || '');
        setFieldValue('title_vi', data.title_vi || '');
        setFieldValue('description_en', data.description_en || data.description || '');
        setFieldValue('description_vi', data.description_vi || '');
        setFieldValue('framework', resolveFrameworkOption(data.framework || ''));
        setFieldValue('domain', data.domain || '');
        if (classHidden) classHidden.value = data.control_class || '';
        syncGovernanceClass(false);
        setFieldValue('tags', Array.isArray(data.tags) ? data.tags.join(', ') : (data.tags || ''));
        setFieldValue('control_type', data.control_type || '');
        setFieldValue('category', data.category || '');
        syncPreventiveFromClass();
        setFieldValue('csf_function', data.csf_function || '');
        setFieldValue('operational_capability', data.operational_capability || '');
        setFieldValue('security_domain', data.security_domain || '');
        var cia = data.cia || {};
        setCheckbox('affects_c', String(cia.C || 'low').toLowerCase() !== 'low');
        setCheckbox('affects_i', String(cia.I || 'low').toLowerCase() !== 'low');
        setCheckbox('affects_a', String(cia.A || 'low').toLowerCase() !== 'low');
        setFieldValue('protection_level', deriveProtectionLevel(cia));
        setFieldValue('use_cases_en', data.use_cases_en || data.use_cases || '');
        setFieldValue('use_cases_vi', data.use_cases_vi || '');
        setFieldValue('ai_summary_en', data.ai_summary_en || data.ai_summary || '');
        setFieldValue('ai_summary_vi', data.ai_summary_vi || '');
        setFieldValue('ai_context', data.ai_context || '');
        setFieldValue('ai_keywords', Array.isArray(data.ai_keywords) ? data.ai_keywords.join(', ') : (data.ai_keywords || ''));
        setCheckbox('is_active', (data.status || '') === 'active');
        setCheckbox('is_custom', !!data.is_custom);
        setFieldValue('implementation_guidance_en', data.implementation_guidance_en || data.implementation_guidance || '');
        setFieldValue('implementation_guidance_vi', data.implementation_guidance_vi || '');
        syncLegacyEnglishFields();
        pendingThreatIds = Array.isArray(data.threat_ids) ? data.threat_ids.map(String) : [];
        pinFormDefaults();
    }

    function openControlModal(mode, controlId) {
        if (mode === 'edit') {
            var data = controlsViewMap[controlId] || controlsViewMap[String(controlId)] || null;
            if (!data) return;
            populateFormFromControl(data);
        } else {
            resetAddForm();
        }
        if (window.jQuery && jQuery.fn.modal) {
            jQuery('#ce-control-add-modal').modal('show');
        } else if (window.bootstrap && bootstrap.Modal) {
            bootstrap.Modal.getOrCreateInstance(document.getElementById('ce-control-add-modal')).show();
        }
    }

    document.querySelectorAll('#ce-content-lang-tabs [data-ce-content-lang]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            showContentLang(btn.getAttribute('data-ce-content-lang'));
        });
    });

    if (form) {
        form.addEventListener('submit', function () {
            syncLegacyEnglishFields();
        });
    }

    document.querySelectorAll('#ce-add-control-tabs [data-ce-tab]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var tab = btn.getAttribute('data-ce-tab');
            showFormTab(tab);
            if (tab === 'risk' && window.jQuery && jQuery.fn.select2) {
                var \$threats = jQuery('#ce-add-threats');
                if (\$threats.hasClass('select2-hidden-accessible')) {
                    \$threats.select2('close');
                    \$threats.trigger('change.select2');
                } else {
                    initThreatsSelect2();
                }
            }
        });
    });

    function initThreatsSelect2() {
        if (!window.jQuery || !jQuery.fn.select2) return;
        var \$sel = jQuery('#ce-add-threats');
        if (!\$sel.length) return;
        if (\$sel.hasClass('select2-hidden-accessible')) {
            \$sel.select2('destroy');
        }
        \$sel.select2({
            dropdownParent: jQuery('#ce-control-add-modal'),
            width: '100%',
            placeholder: \$sel.data('placeholder') || 'Select threats...',
            allowClear: true,
            closeOnSelect: false
        });
    }

    if (window.jQuery) {
        jQuery(function () {
            jQuery('[data-bs-target=\"#ce-control-add-modal\"]').on('click', function () {
                ceFormMode = 'add';
                resetAddForm();
            });
            jQuery('#ce-control-add-modal').on('shown.bs.modal', function () {
                initThreatsSelect2();
                if (pendingThreatIds && window.jQuery) {
                    jQuery('#ce-add-threats').val(pendingThreatIds).trigger('change');
                    pendingThreatIds = null;
                }
            });
            jQuery('#ce-control-add-modal').on('hidden.bs.modal', function () {
                if (ceFormSubmitting) {
                    ceFormSubmitting = false;
                    return;
                }
                resetAddForm();
            });
        });
    }

    if (domainEl) {
        domainEl.addEventListener('change', function () { syncGovernanceClass(true); });
    }
    if (controlTypeEl) {
        controlTypeEl.addEventListener('change', syncPreventiveFromClass);
    }
    if (preventiveEl) {
        preventiveEl.addEventListener('change', syncClassFromPreventive);
    }

    if (form) {
        form.addEventListener('submit', function () {
            ceFormSubmitting = true;
            if (editIdEl && ceFormMode === 'edit' && (!editIdEl.value || editIdEl.value === '0')) {
                ceFormSubmitting = false;
                alert('Missing control id for edit. Please close and reopen the control.');
                return false;
            }
        });
        form.addEventListener('invalid', function (e) {
            var field = e.target;
            var pane = field.closest ? field.closest('.ce-tab-pane') : null;
            if (!pane) return;
            var tabKey = pane.getAttribute('data-ce-pane');
            var tabBtn = document.querySelector('#ce-add-control-tabs [data-ce-tab=\"' + tabKey + '\"]');
            if (tabBtn) tabBtn.click();
        }, true);
    }

    document.querySelectorAll('.ce-control-view-link').forEach(function (link) {
        link.addEventListener('click', function (e) {
            e.preventDefault();
            openControlModal('edit', link.getAttribute('data-control-id'));
        });
    });
})();
</script>";
render_footer();
