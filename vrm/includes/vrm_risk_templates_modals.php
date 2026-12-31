<!-- Add/Edit Template Dialog -->
<div id="vendor-template-dialog" class="modal fade" tabindex="-1" role="dialog">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><?= vrm_lang_esc('VrmThirdPartyRiskTemplate', 'Third-Party Risk Template') ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= vrm_lang_esc('Close', 'Close') ?>"></button>
            </div>
            <div class="modal-body">
                <form id="vendor-template-form">
                    <?= vrm_csrf_token_field() ?>
                    <input type="hidden" id="template_id" name="template_id">
                    
                    <div class="row mb-3">
                        <div class="col-md-6">
                            <label for="template_title" class="form-label"><?= vrm_lang_esc('VrmRiskTemplateNameRequired', 'Risk template name') ?> <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="template_title" name="title" required>
                        </div>
                        <div class="col-md-6">
                            <label for="template_category" class="form-label d-flex justify-content-between align-items-center gap-2">
                                <span><?= vrm_lang_esc('VrmRiskTemplateCategoryRequired', 'Risk template category') ?> <span class="text-danger">*</span></span>
                                <a href="<?= $escaper->escapeHtml($vrm_template_category_admin_url) ?>" class="small text-nowrap" target="_blank" rel="noopener noreferrer" title="<?= vrm_lang_esc('VrmConfigureTemplateCategories', 'Add or edit categories in Configure') ?>">
                                    <i class="fas fa-external-link-alt"></i> <?= vrm_lang_esc('VrmConfigureTemplateCategories', 'Configure categories') ?>
                                </a>
                            </label>
                            <select class="form-select" id="template_category" name="category" required>
                                <option value=""><?= vrm_lang_esc('VrmSelectCategory', 'Select category') ?></option>
<?php foreach ($vrt_categories as $vrt_cat) {
    $vrt_cat_label = !empty($vrt_cat['label_key'])
        ? vrm_lang($vrt_cat['label_key'], $vrt_cat['value'])
        : $vrt_cat['value'];
?>
                                <option value="<?= $escaper->escapeHtml($vrt_cat['value']) ?>"><?= $escaper->escapeHtml($vrt_cat_label) ?></option>
<?php } ?>
                            </select>
                        </div>
                    </div>
                    
                    <div class="row mb-3">
                        <div class="col-md-12">
                            <label for="template_description" class="form-label"><?= vrm_lang_esc('VrmRiskTemplateDescription', 'Risk template description') ?></label>
                            <textarea class="form-control" id="template_description" name="description" rows="3"></textarea>
                        </div>
                    </div>
                    
                    <div class="row mb-3">
                        <div class="col-md-6">
                            <label for="template_impact" class="form-label"><?= vrm_lang_esc('VrmInherentImpactDefaultRequired', 'Inherent impact (default impact)') ?> <span class="text-danger">*</span></label>
                            <select class="form-select" id="template_impact" name="default_impact" required>
                                <?= vrm_normative_level_options_html(vrm_lang('VrmSelectImpact', 'Select impact'), true, null, true) ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label for="template_likelihood" class="form-label"><?= vrm_lang_esc('VrmInherentLikelihoodDefaultRequired', 'Inherent likelihood (default likelihood)') ?> <span class="text-danger">*</span></label>
                            <select class="form-select" id="template_likelihood" name="default_likelihood" required>
                                <?= vrm_normative_level_options_html(vrm_lang('VrmSelectLikelihood', 'Select likelihood'), true, null, true) ?>
                            </select>
                        </div>
                    </div>

                    <div class="row mb-3">
                        <div class="col-md-12">
                            <label for="template_current_control_measure" class="form-label"><?= vrm_lang_esc('VrmCurrentControlMeasures', 'Current control measures') ?></label>
                            <textarea class="form-control" id="template_current_control_measure" name="current_control_measure" rows="3"></textarea>
                        </div>
                    </div>

                    <div class="row mb-3">
                        <div class="col-md-12">
                            <label for="template_additional_control_measure" class="form-label"><?= vrm_lang_esc('VrmAdditionalMitigationMeasures', 'Additional mitigation measures') ?></label>
                            <textarea class="form-control" id="template_additional_control_measure" name="additional_control_measure" rows="3"></textarea>
                        </div>
                    </div>

                    <div class="row mb-3">
                        <div class="col-md-6">
                            <label for="template_residual_impact" class="form-label"><?= vrm_lang_esc('VrmResidualImpactShort', 'Residual impact') ?></label>
                            <select class="form-select" id="template_residual_impact" name="residual_impact">
                                <?= vrm_normative_level_options_html(vrm_lang('VrmUseInherentImpact', '(Use inherent impact)'), true) ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label for="template_residual_likelihood" class="form-label"><?= vrm_lang_esc('VrmResidualLikelihoodShort', 'Residual likelihood') ?></label>
                            <select class="form-select" id="template_residual_likelihood" name="residual_likelihood">
                                <?= vrm_normative_level_options_html(vrm_lang('VrmUseInherentLikelihood', '(Use inherent likelihood)'), true) ?>
                            </select>
                        </div>
                    </div>

                    <div class="row mb-3">
                        <div class="col-md-6">
                            <label for="template_implementation_time" class="form-label"><?= vrm_lang_esc('VrmImplementationTime', 'Implementation time') ?></label>
                            <input type="text" class="form-control" id="template_implementation_time" name="implementation_time" placeholder="<?= vrm_lang_esc('VrmImplementationTimePlaceholder', 'e.g. Q3/2026 or 30 days') ?>">
                        </div>
                        <div class="col-md-6 d-flex align-items-end">
                            <div class="form-check mb-2">
                                <input class="form-check-input" type="checkbox" id="template_active" name="is_active" checked>
                                <label class="form-check-label" for="template_active">
                                    <?= vrm_lang_esc('Active', 'Active') ?>
                                </label>
                            </div>
                        </div>
                    </div>
                </form>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= vrm_lang_esc('Cancel', 'Cancel') ?></button>
                <button type="button" class="btn btn-primary" id="save-template"><?= vrm_lang_esc('VrmSaveRiskTemplate', 'Save risk template') ?></button>
            </div>
        </div>
    </div>
</div>
