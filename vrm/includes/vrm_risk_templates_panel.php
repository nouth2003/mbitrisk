<?php
    $vrm_risk_templates_tab_id = $vrm_risk_templates_tab_id ?? 'templates';
    $vrm_risk_templates_tab_labelledby = $vrm_risk_templates_tab_labelledby ?? 'templates-tab';
    $vrm_risk_templates_tab_active = !empty($vrm_risk_templates_tab_active);
    $vrm_risk_templates_hide_impact_likelihood = !empty($vrm_risk_templates_hide_impact_likelihood);
    $vrm_risk_templates_hide_id = !empty($vrm_risk_templates_hide_id);
    $vrm_risk_templates_hide_actions = !empty($vrm_risk_templates_hide_actions);
    $vrm_risk_templates_description_width = $vrm_risk_templates_description_width ?? '22%';
    $vrm_risk_templates_table_min_width = $vrm_risk_templates_hide_impact_likelihood
        ? ($vrm_risk_templates_hide_id ? '950px' : '1100px')
        : '1500px';
    $vrm_risk_templates_tab_pane_class = 'tab-pane settings_tab card-body my-2 border'
        . ($vrm_risk_templates_tab_active ? ' active' : '');
?>
            <div class="<?= $vrm_risk_templates_tab_pane_class ?>" id="<?= htmlspecialchars($vrm_risk_templates_tab_id, ENT_QUOTES, 'UTF-8') ?>" role="tabpanel" aria-labelledby="<?= htmlspecialchars($vrm_risk_templates_tab_labelledby, ENT_QUOTES, 'UTF-8') ?>">
                <style>
                #vendor_risk_templates,
                #vendor_risk_templates th,
                #vendor_risk_templates td {
                    font-size: 14px;
                }
                #vendor_risk_templates .btn,
                #vendor_risk_templates .badge,
                #vendor_risk_templates .form-select,
                #vendor_risk_templates .form-control {
                    font-size: 12px;
                }
                #vendor_risk_templates thead tr.vrt-filter-row th {
                    padding: .35rem .25rem;
                    vertical-align: middle;
                    background: #f8f9fa;
                }
                #vendor_risk_templates thead tr.vrt-filter-row input,
                #vendor_risk_templates thead tr.vrt-filter-row select {
                    width: 100%;
                }
                #vendor_risk_templates a.vrt-title-link {
                    color: #0d6efd;
                    text-decoration: underline;
                }
                #categories .card-body {
                    background-color:rgb(191, 191, 191) !important;
                    color:rgb(0, 0, 0);
                }
                #categories .card-header {
                    background-color:rgb(68, 128, 197) !important;
                    color: #ffffff !important;
                }
                #categories .card-header h5 {
                    color: #ffffff !important;
                }
                #categories .card-body .text-muted {
                    color:rgb(0, 0, 0) !important;
                }
                </style>
                <div class="d-flex justify-content-between align-items-center mb-2 flex-wrap gap-2">
                    <h6 class="mb-0"><?= vrm_lang_esc('VrmRiskTemplatesSectionTitle', 'Third-Party Risk Management — risk templates') ?></h6>
                    <button type="button" class="btn btn-primary btn-sm add_vendor_template"><?= vrm_lang_esc('VrmAddRiskTemplate', 'Add risk template') ?></button>
                </div>
                <div class="table-responsive" style="overflow-x:auto;">
                    <table class="table table-bordered table-striped table-condensed" width="100%" id="vendor_risk_templates" style="min-width:<?= htmlspecialchars($vrm_risk_templates_table_min_width, ENT_QUOTES, 'UTF-8') ?>;">
                        <thead>
                            <tr>
<?php if (!$vrm_risk_templates_hide_id): ?>
                                <th width="5%" data-name="id"><?= vrm_lang_esc('VrmIdRisk', 'Risk ID') ?></th>
<?php endif; ?>
                                <th width="16%" data-name="title"><?= vrm_lang_esc('VrmRiskTemplateName', 'Risk template name') ?></th>
                                <th width="<?= htmlspecialchars($vrm_risk_templates_description_width, ENT_QUOTES, 'UTF-8') ?>" data-name="description"><?= vrm_lang_esc('VrmRiskTemplateDescription', 'Risk template description') ?></th>
                                <th width="8%" data-name="category"><?= vrm_lang_esc('Category', 'Category') ?></th>
<?php if (!$vrm_risk_templates_hide_impact_likelihood): ?>
                                <th width="7%" data-name="inherent_impact"><?= vrm_lang_esc('InherentImpact', 'Inherent Impact') ?></th>
                                <th width="7%" data-name="inherent_likelihood"><?= vrm_lang_esc('InherentLikelihood', 'Inherent Likelihood') ?></th>
<?php endif; ?>
                                <th width="7%" data-name="inherent_risk" title="<?= vrm_lang_esc('VrmRiskScoreNorm10Title', 'Raw risk score (1-25 scale)') ?>"><?= vrm_lang_esc('VrmInherentRiskShort', 'Inherent risk') ?></th>
<?php if (!$vrm_risk_templates_hide_impact_likelihood): ?>
                                <th width="7%" data-name="residual_impact"><?= vrm_lang_esc('VrmResidualImpactShort', 'Residual Impact') ?></th>
                                <th width="7%" data-name="residual_likelihood"><?= vrm_lang_esc('VrmResidualLikelihoodShort', 'Residual Likelihood') ?></th>
<?php endif; ?>
                                <th width="7%" data-name="residual_risk" title="<?= vrm_lang_esc('VrmRiskScoreNorm10Title', 'Raw risk score (1-25 scale)') ?>"><?= vrm_lang_esc('VrmResidualRiskShort', 'Residual risk') ?></th>
<?php if (!$vrm_risk_templates_hide_actions): ?>
                                <th width="6%" class="text-center" data-name="actions"><?= vrm_lang_esc('VrmActions', 'Actions') ?></th>
<?php endif; ?>
                            </tr>
                        </thead>
                        <tbody>
                        </tbody>
                    </table>
                </div>
            </div>
