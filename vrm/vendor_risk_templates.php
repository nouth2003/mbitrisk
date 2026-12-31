<?php
    /* This Source Code Form is subject to the terms of the Mozilla Public
    * License, v. 2.0. If a copy of the MPL was not distributed with this
    * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

    require_once(realpath(__DIR__ . '/../includes/renderutils.php'));
    require_once(realpath(__DIR__ . '/includes/vrm_ui_access.php'));
    require_once(realpath(__DIR__ . '/includes/vrm_api_security.php'));
    vrm_page_require_capability(VRM_CAP_THIRDPARTY_TEMPLATE_VIEW, 'vendors.php');
    render_header_and_sidebar(
        ['tabs:logic', 'easyui', 'datatables', 'datatables:rowgroup', 'datatables:rowreorder', 'CUSTOM:common.js', 'CUSTOM:vrm_helpers.js'],
        [],
        '',
        'VendorRiskManagement',
        'VRMTemplates'
    );
    $vrm_csrf_token = vrm_csrf_token();

    require_once(realpath(__DIR__ . '/includes/vrm_risk_templates_bootstrap.php'));

    $vrm_risk_templates_tab_active = true;
    $vrm_risk_templates_hide_delete = true;
    $vrm_risk_templates_hide_impact_likelihood = true;
    $vrm_risk_templates_hide_id = true;
    $vrm_risk_templates_hide_actions = true;
    $vrm_risk_templates_description_width = '52%';

?>
<div class="row vrm_templates">
    <div class="col-12">
        <div class="mt-2">
            <h3><?= vrm_lang_esc('VrmRiskTemplatesPageTitle', 'Third-Party Risk Management - Risk templates') ?></h3>
            <p class="text-muted"><?= vrm_lang_esc('VrmRiskTemplatesPageSubtitle', 'Manage predefined risk templates for third-party assessments') ?></p>
        </div>
        <div class="mt-2">
            <style>
            #categories .card-body {
                background-color: rgb(191, 191, 191) !important;
                color: rgb(0, 0, 0);
            }
            #categories .card-header {
                background-color: rgb(68, 128, 197) !important;
                color: #ffffff !important;
            }
            #categories .card-header h5 {
                color: #ffffff !important;
            }
            #categories .card-body .text-muted {
                color: rgb(0, 0, 0) !important;
            }
            </style>
            <nav class="nav nav-tabs">
                <a class="nav-link active" id="templates-tab" data-bs-toggle="tab" data-bs-target="#templates" type="button" role="tab" aria-controls="templates" aria-selected="true"><?= vrm_lang_esc('VrmRiskTemplatesTab', 'Risk templates') ?></a>
                <a class="nav-link" id="categories-tab" data-bs-toggle="tab" data-bs-target="#categories" type="button" role="tab" aria-controls="categories" aria-selected="false"><?= vrm_lang_esc('VrmCategoriesTab', 'Categories') ?></a>
            </nav>
        </div>
        <div class="tab-content cust-tab-content" id="content" >
            <?php require_once realpath(__DIR__ . '/includes/vrm_risk_templates_panel.php'); ?>
            <div class="tab-pane card-body my-2 border" id="categories" role="tabpanel" aria-labelledby="categories-tab">
                <p class="text-muted small mb-3">
                    <?= vrm_lang_esc('VrmCategoriesTabHint', 'Category labels can be added or renamed in Configure.') ?>
                    <a href="<?= $escaper->escapeHtml($vrm_template_category_admin_url) ?>" target="_blank" rel="noopener noreferrer"><?= vrm_lang_esc('VrmConfigureTemplateCategories', 'Configure categories') ?></a>
                </p>
                <div class="row">
<?php
    $vrt_card_style_i = 0;
    foreach (array_slice($vrt_categories, 0, 4) as $vrt_cat) {
        $slug = $vrt_cat['slug'];
        $cycleStyle = $vrt_category_card_style_cycle[$vrt_card_style_i % count($vrt_category_card_style_cycle)];
        $vrt_card_style_i++;
        $headerClass = $vrt_category_card_styles[$slug] ?? $cycleStyle;
        $badgeClass = $vrt_category_badge_styles[$slug] ?? $cycleStyle;
        $vrt_card_label = !empty($vrt_cat['label_key'])
            ? vrm_lang($vrt_cat['label_key'], $vrt_cat['value'])
            : $vrt_cat['value'];
?>
                    <div class="col-md-3">
                        <div class="card">
                            <div class="card-header <?= $headerClass ?> text-white">
                                <h5 class="mb-0"><?= $escaper->escapeHtml($vrt_card_label) ?></h5>
                            </div>
                            <div class="card-body">
                                <p class="text-muted"><?= vrm_lang_esc($vrt_cat['desc_key'], '') ?></p>
                                <span class="badge <?= $badgeClass ?>" id="<?= $escaper->escapeHtml($slug) ?>-count">0 <?= vrm_lang_esc('VrmTemplatesCountSuffix', 'templates') ?></span>
                            </div>
                        </div>
                    </div>
<?php } ?>
                </div>
                <div class="row mt-3">
<?php
    foreach (array_slice($vrt_categories, 4) as $vrt_cat) {
        $slug = $vrt_cat['slug'];
        $cycleStyle = $vrt_category_card_style_cycle[$vrt_card_style_i % count($vrt_category_card_style_cycle)];
        $vrt_card_style_i++;
        $headerClass = $vrt_category_card_styles[$slug] ?? $cycleStyle;
        $badgeClass = $vrt_category_badge_styles[$slug] ?? $cycleStyle;
        $vrt_card_label = !empty($vrt_cat['label_key'])
            ? vrm_lang($vrt_cat['label_key'], $vrt_cat['value'])
            : $vrt_cat['value'];
?>
                    <div class="col-md-3">
                        <div class="card">
                            <div class="card-header <?= $headerClass ?> text-white">
                                <h5 class="mb-0"><?= $escaper->escapeHtml($vrt_card_label) ?></h5>
                            </div>
                            <div class="card-body">
                                <p class="text-muted"><?= vrm_lang_esc($vrt_cat['desc_key'], '') ?></p>
                                <span class="badge <?= $badgeClass ?>" id="<?= $escaper->escapeHtml($slug) ?>-count">0 <?= vrm_lang_esc('VrmTemplatesCountSuffix', 'templates') ?></span>
                            </div>
                        </div>
                    </div>
<?php } ?>
                </div>
            </div>
        </div>
    </div>
</div>


<?php require_once realpath(__DIR__ . '/includes/vrm_risk_templates_modals.php'); ?>
<?php require_once realpath(__DIR__ . '/includes/vrm_risk_templates_scripts.inc.php'); ?>

<?php
    render_footer();
?>
