<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once(realpath(__DIR__ . '/vrm_lang.php'));
require_once(realpath(__DIR__ . '/vrm_template_categories.php'));
vrm_ensure_template_category_table();

$vrt_categories = vrm_risk_template_categories();
$vrm_template_category_admin_url = '../admin/add_remove_values.php?table-sections=vrm_template_category';
$vrt_category_card_styles = [
    'financial' => 'bg-danger',
    'reputational' => 'bg-dark',
];
$vrt_category_badge_styles = [
    'financial' => 'bg-danger',
    'reputational' => 'bg-dark',
];
$vrt_category_card_style_cycle = ['bg-primary', 'bg-success', 'bg-warning', 'bg-info', 'bg-secondary', 'bg-danger', 'bg-dark'];

$vrm_template_i18n = [
    'selectTeam' => vrm_lang('VrmSelectTeam', '-- Select team --'),
    'noCenter' => vrm_lang('VrmNoCenter', 'No center'),
    'teamFallback' => vrm_lang('VrmTeamLabelFallback', 'Team #%s'),
    'filterEmpty' => vrm_lang('VrmFilterEmpty', '—'),
    'selectCategory' => vrm_lang('VrmSelectCategory', 'Select category'),
    'templatesCountSuffix' => vrm_lang('VrmTemplatesCountSuffix', 'templates'),
    'addTitle' => vrm_lang('VrmAddRiskTemplateForVendor', 'Add risk template for Third-party'),
    'editTitle' => vrm_lang('VrmEditVendorRiskTemplate', 'Edit vendor risk template'),
    'edit' => vrm_lang('Edit', 'Edit'),
    'delete' => vrm_lang('Delete', 'Delete'),
    'confirmDelete' => vrm_lang('VrmConfirmDeleteTemplate', 'Are you sure you want to delete this template?'),
    'templateDeleted' => vrm_lang('VrmTemplateDeleted', 'Template deleted successfully'),
    'deleteFailed' => vrm_lang('VrmDeleteFailed', 'Delete failed'),
    'requestFailed' => vrm_lang('VrmRequestFailed', 'Request failed'),
    'invalidServerResponse' => vrm_lang('VrmInvalidServerResponse', 'Invalid server response'),
    'templateSaved' => vrm_lang('VrmTemplateSaved', 'Template saved successfully'),
    'saveRequestFailed' => vrm_lang('VrmSaveTemplateRequestFailed', 'Request failed while saving template'),
    'levels' => [
        ['value' => 'Very Low', 'label' => vrm_lang('VeryLow', 'Very Low')],
        ['value' => 'Low', 'label' => vrm_lang('Low', 'Low')],
        ['value' => 'Medium', 'label' => vrm_lang('Medium', 'Medium')],
        ['value' => 'High', 'label' => vrm_lang('High', 'High')],
        ['value' => 'Very High', 'label' => vrm_lang('VeryHigh', 'Very High')],
    ],
    'categories' => [],
];
foreach ($vrt_categories as $vrt_cat) {
    $catLabel = !empty($vrt_cat['label_key'])
        ? vrm_lang($vrt_cat['label_key'], $vrt_cat['value'])
        : $vrt_cat['value'];
    $vrm_template_i18n['categories'][] = [
        'value' => $vrt_cat['value'],
        'label' => $catLabel,
    ];
}
