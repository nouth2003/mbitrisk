<?php
    /* This Source Code Form is subject to the terms of the Mozilla Public
     * License, v. 2.0. If a copy of the MPL was not distributed with this
     * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

    require_once(realpath(__DIR__ . '/../includes/renderutils.php'));
    require_once(realpath(__DIR__ . '/includes/ai_classification_rbac.php'));
    require_once(realpath(__DIR__ . '/includes/ai_classification_api_security.php'));
    require_once(realpath(__DIR__ . '/includes/ai_classification_lang.php'));

    ai_classify_page_require_module('../index.php');
    ai_classify_page_require_permission(AI_CLASSIFY_PERM_ADMIN, 'index.php');

    $ai_csrf_token = ai_classify_csrf_token();

    render_header_and_sidebar(
        ['CUSTOM:common.js'],
        [],
        '',
        'AIClassification',
        'AIClassificationQuestions'
    );
?>
<style>
.question-branch {
    margin-bottom: 20px;
}

.question-branch.sub-branch {
    margin-left: 30px;
}

.branch-header {
    display: flex;
    align-items: center;
    padding: 10px 15px;
    background: #f8f9fa;
    border-radius: 5px;
    cursor: pointer;
    transition: background 0.2s;
}

.branch-header:hover {
    background: #e9ecef;
}

.branch-header .toggle-icon {
    margin-right: 10px;
    transition: transform 0.2s;
}

.branch-header.expanded .toggle-icon {
    transform: rotate(90deg);
}

.question-node {
    margin-left: 30px;
    margin-top: 10px;
    padding: 8px 12px;
    background: #fff;
    border: 1px solid #dee2e6;
    border-radius: 4px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
}
</style>
<div class="row ai_classification_questions">
    <div class="col-12">
        <div class="mt-2">
            <h3><?= ai_classify_lang_esc('AiClassificationQuestionsTitle', 'Classification Questions') ?></h3>
            <p class="text-muted"><?= ai_classify_lang_esc('AiClassificationQuestionsSubtitle', 'Manage the questions shown in each assessment wizard step') ?></p>
        </div>

        <ul class="nav nav-tabs mb-3" id="ai_questions_tabs" role="tablist">
            <li class="nav-item" role="presentation">
                <a class="nav-link active" id="ai-tab-questions" data-bs-toggle="tab" href="#ai_pane_questions" role="tab"><?= ai_classify_lang_esc('AiClassificationTabQuestions', 'Questions') ?></a>
            </li>
            <li class="nav-item" role="presentation">
                <a class="nav-link" id="ai-tab-steps" data-bs-toggle="tab" href="#ai_pane_steps" role="tab"><?= ai_classify_lang_esc('AiClassificationTabSteps', 'Step Configuration') ?></a>
            </li>
            <li class="nav-item" role="presentation">
                <a class="nav-link" id="ai-tab-rules" data-bs-toggle="tab" href="#ai_pane_rules" role="tab"><?= ai_classify_lang_esc('AiClassificationTabRules', 'Rules') ?></a>
            </li>
        </ul>

        <div class="tab-content">
            <div class="tab-pane fade show active" id="ai_pane_questions" role="tabpanel">
                <div class="row mb-3">
                    <div class="col-md-8">
                        <select class="form-select w-auto" id="ai_step_filter">
                            <option value=""><?= ai_classify_lang_esc('AiClassificationAllSteps', 'All steps') ?></option>
                        </select>
                    </div>
                    <div class="col-md-4 text-end">
                        <button type="button" class="btn btn-dark" id="ai_question_add_button">
                            <i class="fa fa-plus"></i> <?= ai_classify_lang_esc('AiClassificationAddQuestion', 'Add Question') ?>
                        </button>
                    </div>
                </div>

                <div id="ai_questions_tree">
                    <div class="text-center py-5">
                        <div class="spinner-border text-primary" role="status">
                            <span class="visually-hidden">Loading...</span>
                        </div>
                        <p class="mt-2">Loading questions...</p>
                    </div>
                </div>
            </div>

            <div class="tab-pane fade" id="ai_pane_steps" role="tabpanel">
                <div class="alert alert-info">
                    <strong><i class="fa fa-info-circle"></i> <?= ai_classify_lang_esc('AiClassificationStepConfigHint', 'Step Configuration') ?>:</strong>
                    <?= ai_classify_lang_esc('AiClassificationStepConfigText', 'Assign each question to a wizard step using the dropdown below each question.') ?>
                </div>
                <div id="ai_steps_tree">
                    <div class="text-center py-5 text-muted">Loading steps...</div>
                </div>
            </div>

            <div class="tab-pane fade" id="ai_pane_rules" role="tabpanel">
                <div class="d-flex justify-content-end mb-2">
                    <button type="button" class="btn btn-dark" id="ai_rule_add_button">
                        <i class="fa fa-plus"></i> <?= ai_classify_lang_esc('AiClassificationAddRule', 'Add Rule') ?>
                    </button>
                </div>
                <div id="ai_rules_tree">
                    <div class="text-center py-5 text-muted">Loading rules...</div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Question dialog -->
<div class="modal fade" id="ai_question_dialog" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <form id="ai_question_form">
                <div class="modal-header">
                    <h5 class="modal-title" id="ai_question_dialog_title"><?= ai_classify_lang_esc('AiClassificationAddQuestion', 'Add question') ?></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($ai_csrf_token, ENT_QUOTES, 'UTF-8') ?>">
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label class="form-label"><?= ai_classify_lang_esc('AiClassificationQuestionCode', 'Question code') ?> *</label>
                            <input type="text" class="form-control" name="question_code" id="f_question_code" required>
                        </div>
                        <div class="col-md-3 mb-3">
                            <label class="form-label"><?= ai_classify_lang_esc('AiClassificationWizardStep', 'Wizard step') ?></label>
                            <input type="number" class="form-control" name="wizard_step" id="f_wizard_step" min="1" value="1">
                        </div>
                        <div class="col-md-3 mb-3">
                            <label class="form-label"><?= ai_classify_lang_esc('AiClassificationSortOrder', 'Sort order') ?></label>
                            <input type="number" class="form-control" name="sort_order" id="f_sort_order" min="0" value="0">
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label"><?= ai_classify_lang_esc('AiClassificationQuestionText', 'Question text') ?> *</label>
                        <textarea class="form-control" name="question_text" id="f_question_text" rows="2" required></textarea>
                    </div>
                    <div class="mb-3">
                        <label class="form-label"><?= ai_classify_lang_esc('AiClassificationDescription', 'Description') ?></label>
                        <textarea class="form-control" name="description" id="f_description" rows="2"></textarea>
                    </div>
                    <div class="row">
                        <div class="col-md-4 mb-3">
                            <label class="form-label"><?= ai_classify_lang_esc('AiClassificationCategory', 'Category') ?></label>
                            <input type="text" class="form-control" name="category" id="f_category">
                        </div>
                        <div class="col-md-4 mb-3">
                            <label class="form-label"><?= ai_classify_lang_esc('AiClassificationPromptKey', 'Prompt key') ?></label>
                            <input type="text" class="form-control" name="prompt_key" id="f_prompt_key">
                        </div>
                        <div class="col-md-4 mb-3">
                            <label class="form-label"><?= ai_classify_lang_esc('AiClassificationAnswerType', 'Answer type') ?></label>
                            <select class="form-select" name="answer_type" id="f_answer_type">
                                <option value="YES_NO"><?= ai_classify_lang_esc('AiClassificationAnswerYesNo', 'Yes / No') ?></option>
                                <option value="SINGLE_SELECT">SINGLE_SELECT</option>
                                <option value="MULTI_SELECT">MULTI_SELECT</option>
                                <option value="SELECT">SELECT</option>
                                <option value="TEXT">TEXT</option>
                                <option value="NUMBER">NUMBER</option>
                                <option value="DATE">DATE</option>
                                <option value="FILE">FILE</option>
                            </select>
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-4 mb-3">
                            <label class="form-label"><?= ai_classify_lang_esc('AiClassificationStatus', 'Status') ?></label>
                            <select class="form-select" name="status" id="f_status">
                                <option value="active"><?= ai_classify_lang_esc('AiClassificationActive', 'Active') ?></option>
                                <option value="inactive"><?= ai_classify_lang_esc('AiClassificationInactive', 'Inactive') ?></option>
                            </select>
                        </div>
                        <div class="col-md-8 mb-3">
                            <div class="form-check form-check-inline mt-4">
                                <input class="form-check-input" type="checkbox" name="evidence_required" id="f_evidence_required" value="1" checked>
                                <label class="form-check-label" for="f_evidence_required"><?= ai_classify_lang_esc('AiClassificationEvidenceRequired', 'Evidence required') ?></label>
                            </div>
                            <div class="form-check form-check-inline mt-4">
                                <input class="form-check-input" type="checkbox" name="allow_na" id="f_allow_na" value="1">
                                <label class="form-check-label" for="f_allow_na"><?= ai_classify_lang_esc('AiClassificationAllowNa', 'Allow N/A') ?></label>
                            </div>
                            <div class="form-check form-check-inline mt-4">
                                <input class="form-check-input" type="checkbox" name="allow_unknown" id="f_allow_unknown" value="1">
                                <label class="form-check-label" for="f_allow_unknown"><?= ai_classify_lang_esc('AiClassificationAllowUnknown', 'Allow unknown') ?></label>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= ai_classify_lang_esc('AiClassificationCancel', 'Cancel') ?></button>
                    <button type="submit" class="btn btn-dark"><?= ai_classify_lang_esc('AiClassificationSave', 'Save') ?></button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Rule dialog -->
<div class="modal fade" id="ai_rule_dialog" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <form id="ai_rule_form">
                <div class="modal-header">
                    <h5 class="modal-title" id="ai_rule_dialog_title"><?= ai_classify_lang_esc('AiClassificationAddRule', 'Add rule') ?></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($ai_csrf_token, ENT_QUOTES, 'UTF-8') ?>">
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label class="form-label"><?= ai_classify_lang_esc('AiClassificationRuleCode', 'Rule code') ?> *</label>
                            <input type="text" class="form-control" name="rule_code" id="f_rule_code" required>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label"><?= ai_classify_lang_esc('AiClassificationRuleName', 'Rule name') ?> *</label>
                            <input type="text" class="form-control" name="rule_name" id="f_rule_name" required>
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-3 mb-3">
                            <label class="form-label"><?= ai_classify_lang_esc('AiClassificationRiskLevel', 'Risk level') ?></label>
                            <select class="form-select" name="risk_level" id="f_risk_level">
                                <option value="HIGH">HIGH</option>
                                <option value="MEDIUM">MEDIUM</option>
                                <option value="LOW">LOW</option>
                            </select>
                        </div>
                        <div class="col-md-3 mb-3">
                            <label class="form-label"><?= ai_classify_lang_esc('AiClassificationRuleType', 'Rule type') ?></label>
                            <select class="form-select" name="rule_type" id="f_rule_type">
                                <option value="HIGH">HIGH</option>
                                <option value="MEDIUM_TRIGGER">MEDIUM_TRIGGER</option>
                                <option value="MEDIUM_EXCLUSION">MEDIUM_EXCLUSION</option>
                            </select>
                        </div>
                        <div class="col-md-3 mb-3">
                            <label class="form-label"><?= ai_classify_lang_esc('AiClassificationRuleKind', 'Rule kind') ?></label>
                            <select class="form-select" name="rule_kind" id="f_rule_kind">
                                <option value="TRIGGER">TRIGGER</option>
                                <option value="COMPOSITE">COMPOSITE</option>
                            </select>
                        </div>
                        <div class="col-md-3 mb-3">
                            <label class="form-label"><?= ai_classify_lang_esc('AiClassificationPriority', 'Priority') ?></label>
                            <input type="number" class="form-control" name="priority" id="f_priority" min="0" value="100">
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-3 mb-3">
                            <label class="form-label"><?= ai_classify_lang_esc('AiClassificationStatus', 'Status') ?></label>
                            <select class="form-select" name="status" id="f_rule_status">
                                <option value="active"><?= ai_classify_lang_esc('AiClassificationActive', 'Active') ?></option>
                                <option value="inactive"><?= ai_classify_lang_esc('AiClassificationInactive', 'Inactive') ?></option>
                            </select>
                        </div>
                        <div class="col-md-9 mb-3">
                            <label class="form-label"><?= ai_classify_lang_esc('AiClassificationDescription', 'Description') ?></label>
                            <textarea class="form-control" name="description" id="f_rule_description" rows="2"></textarea>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= ai_classify_lang_esc('AiClassificationCancel', 'Cancel') ?></button>
                    <button type="submit" class="btn btn-dark"><?= ai_classify_lang_esc('AiClassificationSave', 'Save') ?></button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Condition dialog -->
<div class="modal fade" id="ai_condition_dialog" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <form id="ai_condition_form">
                <div class="modal-header">
                    <h5 class="modal-title" id="ai_condition_dialog_title"><?= ai_classify_lang_esc('AiClassificationAddCondition', 'Add condition') ?></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($ai_csrf_token, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="rule_id" id="f_cond_rule_id">
                    <input type="hidden" name="condition_group_id" id="f_cond_group_id">
                    <div class="row">
                        <div class="col-md-3 mb-3">
                            <label class="form-label"><?= ai_classify_lang_esc('AiClassificationConditionType', 'Condition type') ?></label>
                            <select class="form-select" name="condition_type" id="f_condition_type">
                                <option value="ANSWER">ANSWER</option>
                                <option value="RULE">RULE</option>
                            </select>
                        </div>
                        <div class="col-md-3 mb-3">
                            <label class="form-label"><?= ai_classify_lang_esc('AiClassificationOperator', 'Operator') ?></label>
                            <select class="form-select" name="operator" id="f_operator">
                                <option value="EQ">EQ</option>
                                <option value="NEQ">NEQ</option>
                                <option value="IN">IN</option>
                                <option value="NOT_IN">NOT_IN</option>
                            </select>
                        </div>
                        <div class="col-md-3 mb-3">
                            <label class="form-label"><?= ai_classify_lang_esc('AiClassificationSortOrder', 'Sort order') ?></label>
                            <input type="number" class="form-control" name="sort_order" id="f_cond_sort_order" min="0" value="0">
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-6 mb-3" data-cond="ANSWER">
                            <label class="form-label"><?= ai_classify_lang_esc('AiClassificationAnswerCode', 'Answer code (question code)') ?></label>
                            <input type="text" class="form-control" name="answer_code" id="f_answer_code">
                        </div>
                        <div class="col-md-6 mb-3" data-cond="ANSWER">
                            <label class="form-label"><?= ai_classify_lang_esc('AiClassificationExpectedValue', 'Expected value') ?></label>
                            <input type="text" class="form-control" name="expected_value" id="f_expected_value" placeholder="YES / NO / NA / UNKNOWN">
                        </div>
                        <div class="col-md-6 mb-3" data-cond="RULE">
                            <label class="form-label"><?= ai_classify_lang_esc('AiClassificationSubRuleCode', 'Sub rule code') ?></label>
                            <input type="text" class="form-control" name="sub_rule_code" id="f_sub_rule_code">
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= ai_classify_lang_esc('AiClassificationCancel', 'Cancel') ?></button>
                    <button type="submit" class="btn btn-dark"><?= ai_classify_lang_esc('AiClassificationSave', 'Save') ?></button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
var aiQuestionsCsrf = <?= json_encode($ai_csrf_token) ?>;
var aiCurrentEditId = null;
var aiAllQuestions = [];
var aiAllSteps = [];
var aiAllRules = [];
var aiCurrentRuleId = null;
var aiCurrentConditionId = null;

function esc(v) {
    return $('<span>').text(v == null ? '' : v).html();
}

function statusBadge(s) {
    if (s === 'active') return '<span class="badge bg-success">active</span>';
    return '<span class="badge bg-secondary">inactive</span>';
}

function riskGroupOf(q) {
    var cat = (q.category || '').toUpperCase();
    if (cat.indexOf('HIGH') === 0) return 'HIGH';
    if (cat.indexOf('MEDIUM_EXCLUSION') === 0 || cat.indexOf('MEDIUM-EX') === 0) return 'LOW';
    if (cat.indexOf('MEDIUM') === 0) return 'MEDIUM';
    return 'OTHER';
}

function updateStepFilter(steps) {
    var sel = $('#ai_step_filter');
    var current = sel.val();
    sel.empty();
    sel.append('<option value=""><?= ai_classify_lang_esc('AiClassificationAllSteps', 'All steps') ?></option>');
    (steps || []).forEach(function (s) {
        sel.append('<option value="' + s + '">Step ' + s + '</option>');
    });
    sel.val(current);
}

function questionNodeHtml(q) {
    var html = '';
    html += '<div class="question-node" data-id="' + q.id + '">';
    html += '<div>';
    html += '<strong>' + esc(q.question_code) + '</strong>';
    html += '<span class="badge bg-secondary ms-2">Step ' + q.wizard_step + '</span>';
    html += '<br>';
    html += '<span>' + esc(q.question_text) + '</span>';
    html += '<br>';
    html += '<small class="text-muted">Category: ' + esc(q.category) + ' &middot; Sort: ' + q.sort_order + '</small> ';
    html += statusBadge(q.status);
    html += '</div>';
    html += '<div class="d-flex gap-1">';
    html += '<button type="button" class="btn btn-sm btn-outline-primary" onclick="aiEditQuestion(' + q.id + ')" title="<?= ai_classify_lang_esc('AiClassificationEdit', 'Edit') ?>"><i class="fa fa-pencil"></i></button>';
    html += '<button type="button" class="btn btn-sm btn-outline-danger" onclick="aiDeleteQuestion(' + q.id + ')" title="<?= ai_classify_lang_esc('AiClassificationDelete', 'Delete') ?>"><i class="fa fa-trash"></i></button>';
    html += '</div>';
    html += '</div>';
    return html;
}

function branchHeaderHtml(level, count, prefillCat) {
    var html = '';
    html += '<div class="branch-header" onclick="toggleBranch(this)">';
    html += '<i class="fa fa-chevron-right toggle-icon"></i>';
    html += '<strong>' + esc(level) + '</strong>';
    html += '<span class="badge bg-secondary ms-2 branch-count">' + count + '</span>';
    html += '<button type="button" class="btn btn-sm btn-outline-primary ms-auto" onclick="event.stopPropagation(); aiOpenAdd(\'' + esc(prefillCat) + '\');">';
    html += '<i class="fa fa-plus"></i> ' + '<?= ai_classify_lang_esc('AiClassificationAddQuestion', 'Add Question') ?>';
    html += '</button>';
    html += '</div>';
    return html;
}

function renderTree(stepFilter) {
    var list = aiAllQuestions || [];
    if (stepFilter) {
        list = list.filter(function (q) { return String(q.wizard_step) === String(stepFilter); });
    }
    var groups = { HIGH: [], MEDIUM: [], LOW: [], OTHER: [] };
    list.forEach(function (q) {
        groups[riskGroupOf(q)].push(q);
    });

    var html = '';

    if (groups.HIGH.length) {
        html += '<div class="question-branch" data-level="HIGH">';
        html += branchHeaderHtml('HIGH', groups.HIGH.length, 'HIGH');
        html += '<div class="branch-questions" style="display: none;">';
        groups.HIGH.forEach(function (q) { html += questionNodeHtml(q); });
        html += '</div>';
        html += '</div>';
    }

    if (groups.MEDIUM.length) {
        html += '<div class="question-branch" data-level="MEDIUM">';
        html += branchHeaderHtml('MEDIUM', groups.MEDIUM.length, 'MEDIUM');
        html += '<div class="branch-questions" style="display: none;">';
        groups.MEDIUM.forEach(function (q) { html += questionNodeHtml(q); });
        html += '</div>';
        html += '</div>';
    }

    if (groups.LOW.length) {
        html += '<div class="question-branch" data-level="LOW">';
        html += branchHeaderHtml('LOW', groups.LOW.length, 'MEDIUM_EXCLUSION');
        html += '<div class="branch-questions" style="display: none;">';
        groups.LOW.forEach(function (q) { html += questionNodeHtml(q); });
        html += '</div>';
        html += '</div>';
    }

    if (groups.OTHER.length) {
        html += '<div class="question-branch" data-level="OTHER">';
        html += branchHeaderHtml('OTHER', groups.OTHER.length, 'OTHER');
        html += '<div class="branch-questions" style="display: none;">';
        groups.OTHER.forEach(function (q) { html += questionNodeHtml(q); });
        html += '</div>';
        html += '</div>';
    }

    $('#ai_questions_tree').html(html || '<div class="text-center text-muted py-5">No questions found</div>');
}

function stepOptionsHtml(selected) {
    var steps = (aiAllSteps || []).map(Number).sort(function (a, b) { return a - b; });
    var maxStep = steps.length ? Math.max.apply(null, steps) : 0;
    var options = [];
    for (var i = 1; i <= maxStep + 1; i++) {
        options.push('<option value="' + i + '"' + (String(i) === String(selected) ? ' selected' : '') + '>Step ' + i + '</option>');
    }
    return options.join('');
}

function stepQuestionNodeHtml(q) {
    var html = '';
    html += '<div class="question-node" data-id="' + q.id + '">';
    html += '<div>';
    html += '<strong>' + esc(q.question_code) + '</strong>';
    html += '<br>';
    html += '<span>' + esc(q.question_text) + '</span>';
    html += '<br>';
    html += '<small class="text-muted">Category: ' + esc(q.category) + ' &middot; Sort: ' + q.sort_order + '</small> ';
    html += statusBadge(q.status);
    html += '</div>';
    html += '<div class="d-flex gap-1 align-items-center">';
    html += '<select class="form-select form-select-sm step-move" data-id="' + q.id + '" onchange="setQuestionStep(' + q.id + ', this.value)">';
    html += stepOptionsHtml(q.wizard_step);
    html += '</select>';
    html += '<button type="button" class="btn btn-sm btn-outline-primary" onclick="aiEditQuestion(' + q.id + ')" title="<?= ai_classify_lang_esc('AiClassificationEdit', 'Edit') ?>"><i class="fa fa-pencil"></i></button>';
    html += '<button type="button" class="btn btn-sm btn-outline-danger" onclick="aiDeleteQuestion(' + q.id + ')" title="<?= ai_classify_lang_esc('AiClassificationDelete', 'Delete') ?>"><i class="fa fa-trash"></i></button>';
    html += '</div>';
    html += '</div>';
    return html;
}

function renderStepTree() {
    var byStep = {};
    (aiAllQuestions || []).forEach(function (q) {
        var s = q.wizard_step || 1;
        if (!byStep[s]) byStep[s] = [];
        byStep[s].push(q);
    });
    var stepKeys = Object.keys(byStep).map(Number).sort(function (a, b) { return a - b; });

    var html = '';
    stepKeys.forEach(function (step) {
        var qs = byStep[step];
        html += '<div class="question-branch" data-level="' + step + '">';
        html += '<div class="branch-header" onclick="toggleBranch(this)">';
        html += '<i class="fa fa-chevron-right toggle-icon"></i>';
        html += '<strong>Step ' + step + '</strong>';
        html += '<span class="badge bg-secondary ms-2 branch-count">' + qs.length + '</span>';
        html += '<button type="button" class="btn btn-sm btn-outline-primary ms-auto" onclick="event.stopPropagation(); aiOpenAdd(null, ' + step + ');">';
        html += '<i class="fa fa-plus"></i> ' + '<?= ai_classify_lang_esc('AiClassificationAddQuestion', 'Add Question') ?>';
        html += '</button>';
        html += '</div>';
        html += '<div class="branch-questions" style="display: none;">';
        qs.forEach(function (q) { html += stepQuestionNodeHtml(q); });
        html += '</div>';
        html += '</div>';
    });

    $('#ai_steps_tree').html(html || '<div class="text-center text-muted py-5">No questions found</div>');
}

function setQuestionStep(id, step) {
    $.ajax({
        url: 'api/ai_classification_api.php',
        method: 'POST',
        data: { action: 'set_question_step', id: id, wizard_step: step, csrf_token: aiQuestionsCsrf },
        dataType: 'json'
    }).done(function (res) {
        if (res.success) {
            loadQuestions($('#ai_step_filter').val());
        } else {
            alert(res.message || 'Failed to update step');
        }
    }).fail(function (xhr) {
        alert((xhr.responseJSON && xhr.responseJSON.message) || 'Failed to update step');
    });
}

function toggleBranch(header) {
    $(header).toggleClass('expanded');
    $(header).siblings('.branch-questions').slideToggle();
}

function loadQuestions(step) {
    var data = { action: 'list_questions', csrf_token: aiQuestionsCsrf };
    $.ajax({
        url: 'api/ai_classification_api.php',
        method: 'GET',
        data: data,
        dataType: 'json',
        cache: false
    }).done(function (res) {
        aiAllQuestions = res.data.questions || [];
        aiAllSteps = (res.data.steps || []).map(Number);
        renderTree(step);
        renderStepTree();
        updateStepFilter(aiAllSteps);
    }).fail(function (xhr) {
        alert((xhr.responseJSON && xhr.responseJSON.message) || 'Failed to load questions');
    });
}

function aiOpenAdd(prefillCategory, prefillStep) {
    aiCurrentEditId = null;
    $('#ai_question_form')[0].reset();
    $('#f_evidence_required').prop('checked', true);
    if (prefillCategory) {
        $('#f_category').val(prefillCategory);
    }
    if (prefillStep) {
        $('#f_wizard_step').val(prefillStep);
    }
    $('#ai_question_dialog_title').text('<?= ai_classify_lang_esc('AiClassificationAddQuestion', 'Add question') ?>');
    $('#ai_question_dialog').modal('show');
}

function aiEditQuestion(id) {
    var q = aiAllQuestions.filter(function (x) { return String(x.id) === String(id); })[0];
    if (!q) return;
    aiCurrentEditId = id;
    $('#f_question_code').val(q.question_code || '');
    $('#f_question_text').val(q.question_text || '');
    $('#f_category').val(q.category || '');
    $('#f_prompt_key').val(q.prompt_key || '');
    $('#f_wizard_step').val(q.wizard_step || 1);
    $('#f_sort_order').val(q.sort_order || 0);
    $('#f_answer_type').val(q.answer_type || 'YES_NO');
    $('#f_status').val(q.status || 'active');
    $('#f_description').val(q.description || '');
    $('#f_evidence_required').prop('checked', (parseInt(q.evidence_required, 10) || 0) === 1);
    $('#f_allow_na').prop('checked', (parseInt(q.allow_na, 10) || 0) === 1);
    $('#f_allow_unknown').prop('checked', (parseInt(q.allow_unknown, 10) || 0) === 1);
    $('#ai_question_dialog_title').text('<?= ai_classify_lang_esc('AiClassificationEditQuestion', 'Edit question') ?>');
    $('#ai_question_dialog').modal('show');
}

function aiDeleteQuestion(id) {
    confirm('<?= ai_classify_lang_esc('AiClassificationDeleteConfirm', 'Delete this question?') ?>', function () {
        $.ajax({
            url: 'api/ai_classification_api.php',
            method: 'POST',
            data: { action: 'delete_question', id: id, csrf_token: aiQuestionsCsrf },
            dataType: 'json'
        }).done(function (res) {
            if (res.success) {
                loadQuestions($('#ai_step_filter').val());
            } else {
                alert(res.message || 'Failed to delete question');
            }
        }).fail(function (xhr) {
            alert((xhr.responseJSON && xhr.responseJSON.message) || 'Failed to delete question');
        });
    });
}

function levelBadgeClass(level) {
    if (level === 'HIGH') return 'bg-danger';
    if (level === 'MEDIUM') return 'bg-warning text-dark';
    return 'bg-success';
}

function ruleConditionText(c) {
    if (c.condition_type === 'RULE') {
        return (c.operator === 'NEQ' ? 'NOT ' : '') + (c.sub_rule_code || '');
    }
    return (c.answer_code || '') + ' ' + (c.operator || 'EQ') + ' ' + (c.expected_value || '');
}

function findRule(ruleId) {
    return aiAllRules.filter(function (r) { return String(r.id) === String(ruleId); })[0];
}

function findCondition(condId) {
    for (var i = 0; i < aiAllRules.length; i++) {
        var groups = aiAllRules[i].groups || [];
        for (var j = 0; j < groups.length; j++) {
            var conds = groups[j].conditions || [];
            for (var k = 0; k < conds.length; k++) {
                if (String(conds[k].id) === String(condId)) return conds[k];
            }
        }
    }
    return null;
}

function renderRuleTree() {
    var html = '';
    (aiAllRules || []).forEach(function (r) {
        html += '<div class="question-branch">';
        html += '<div class="branch-header" onclick="toggleBranch(this)">';
        html += '<i class="fa fa-chevron-right toggle-icon"></i>';
        html += '<strong>' + esc(r.rule_code) + '</strong>';
        html += '<span class="badge ' + levelBadgeClass(r.risk_level) + ' ms-2">' + esc(r.risk_level) + '</span>';
        html += '<small class="text-muted ms-2">' + esc(r.rule_name) + '</small>';
        html += '<span class="badge bg-light text-dark border ms-2">' + esc(r.rule_kind || '') + '</span>';
        html += '<span class="badge bg-secondary ms-2">' + r.priority + '</span>';
        html += '<button type="button" class="btn btn-sm btn-outline-primary ms-auto" onclick="event.stopPropagation(); aiOpenRuleEdit(' + r.id + ')" title="<?= ai_classify_lang_esc('AiClassificationEdit', 'Edit') ?>"><i class="fa fa-pencil"></i></button>';
        html += '<button type="button" class="btn btn-sm btn-outline-danger" onclick="event.stopPropagation(); aiDeleteRule(' + r.id + ')" title="<?= ai_classify_lang_esc('AiClassificationDelete', 'Delete') ?>"><i class="fa fa-trash"></i></button>';
        html += '<button type="button" class="btn btn-sm btn-outline-success" onclick="event.stopPropagation(); aiAddGroup(' + r.id + ')" title="Add group"><i class="fa fa-plus"></i></button>';
        html += '</div>';

        html += '<div class="branch-questions" style="display: none;">';
        var groups = r.groups || [];
        if (!groups.length) {
            html += '<div class="text-muted small ms-4 mb-2">No groups</div>';
        }
        groups.forEach(function (g) {
            html += '<div class="rule-group-box mb-2">';
            html += '<div class="d-flex align-items-center gap-2 flex-wrap">';
            html += '<strong>Group</strong>';
            html += '<select class="form-select form-select-sm w-auto" onchange="aiChangeGroupLogic(' + g.id + ', this.value)">';
            ['ALL', 'ANY', 'NONE'].forEach(function (lg) {
                html += '<option value="' + lg + '"' + (g.group_logic === lg ? ' selected' : '') + '>' + lg + '</option>';
            });
            html += '</select>';
            html += '<button type="button" class="btn btn-sm btn-outline-primary" onclick="aiOpenConditionAdd(' + r.id + ', ' + g.id + ')"><i class="fa fa-plus"></i> Condition</button>';
            html += '<button type="button" class="btn btn-sm btn-outline-danger" onclick="aiDeleteGroup(' + g.id + ')"><i class="fa fa-trash"></i></button>';
            html += '</div>';
            html += '<div class="ms-3 mt-1">';
            var conds = g.conditions || [];
            if (!conds.length) {
                html += '<div class="text-muted small">No conditions</div>';
            }
            conds.forEach(function (c) {
                html += '<div class="d-flex align-items-center gap-2 py-1">';
                html += '<span>' + esc(ruleConditionText(c)) + '</span>';
                html += '<button type="button" class="btn btn-sm btn-outline-primary ms-auto" onclick="aiOpenConditionEdit(' + r.id + ', ' + g.id + ', ' + c.id + ')"><i class="fa fa-pencil"></i></button>';
                html += '<button type="button" class="btn btn-sm btn-outline-danger" onclick="aiDeleteCondition(' + c.id + ')"><i class="fa fa-trash"></i></button>';
                html += '</div>';
            });
            html += '</div>';
            html += '</div>';
        });
        html += '</div>';
        html += '</div>';
    });

    $('#ai_rules_tree').html(html || '<div class="text-center text-muted py-5">No rules found</div>');
}

function loadRules() {
    $.ajax({
        url: 'api/ai_classification_api.php',
        method: 'GET',
        data: { action: 'list_rules', csrf_token: aiQuestionsCsrf },
        dataType: 'json',
        cache: false
    }).done(function (res) {
        aiAllRules = res.data.rules || [];
        renderRuleTree();
    }).fail(function (xhr) {
        alert((xhr.responseJSON && xhr.responseJSON.message) || 'Failed to load rules');
    });
}

function aiOpenRuleAdd() {
    aiCurrentRuleId = null;
    $('#ai_rule_form')[0].reset();
    $('#f_priority').val(100);
    $('#ai_rule_dialog_title').text('<?= ai_classify_lang_esc('AiClassificationAddRule', 'Add rule') ?>');
    $('#ai_rule_dialog').modal('show');
}

function aiOpenRuleEdit(id) {
    var r = findRule(id);
    if (!r) return;
    aiCurrentRuleId = id;
    $('#f_rule_code').val(r.rule_code || '');
    $('#f_rule_name').val(r.rule_name || '');
    $('#f_risk_level').val(r.risk_level || 'HIGH');
    $('#f_rule_type').val(r.rule_type || 'HIGH');
    $('#f_rule_kind').val(r.rule_kind || 'TRIGGER');
    $('#f_priority').val(r.priority || 100);
    $('#f_rule_status').val(r.status || 'active');
    $('#f_rule_description').val(r.description || '');
    $('#ai_rule_dialog_title').text('<?= ai_classify_lang_esc('AiClassificationEditRule', 'Edit rule') ?>');
    $('#ai_rule_dialog').modal('show');
}

function aiDeleteRule(id) {
    confirm('<?= ai_classify_lang_esc('AiClassificationDeleteRuleConfirm', 'Delete this rule and its groups/conditions?') ?>', function () {
        $.ajax({
            url: 'api/ai_classification_api.php',
            method: 'POST',
            data: { action: 'delete_rule', id: id, csrf_token: aiQuestionsCsrf },
            dataType: 'json'
        }).done(function (res) {
            if (res.success) { loadRules(); } else { alert(res.message || 'Failed to delete rule'); }
        }).fail(function (xhr) {
            alert((xhr.responseJSON && xhr.responseJSON.message) || 'Failed to delete rule');
        });
    });
}

function aiAddGroup(ruleId) {
    $.ajax({
        url: 'api/ai_classification_api.php',
        method: 'POST',
        data: { action: 'save_group', rule_id: ruleId, group_logic: 'ALL', sort_order: 0, csrf_token: aiQuestionsCsrf },
        dataType: 'json'
    }).done(function (res) {
        if (res.success) { loadRules(); } else { alert(res.message || 'Failed to add group'); }
    }).fail(function (xhr) {
        alert((xhr.responseJSON && xhr.responseJSON.message) || 'Failed to add group');
    });
}

function aiChangeGroupLogic(groupId, logic) {
    $.ajax({
        url: 'api/ai_classification_api.php',
        method: 'POST',
        data: { action: 'save_group', id: groupId, group_logic: logic, csrf_token: aiQuestionsCsrf },
        dataType: 'json'
    }).done(function (res) {
        if (!res.success) alert(res.message || 'Failed to update group');
    }).fail(function (xhr) {
        alert((xhr.responseJSON && xhr.responseJSON.message) || 'Failed to update group');
    });
}

function aiDeleteGroup(groupId) {
    confirm('<?= ai_classify_lang_esc('AiClassificationDeleteGroupConfirm', 'Delete this group and its conditions?') ?>', function () {
        $.ajax({
            url: 'api/ai_classification_api.php',
            method: 'POST',
            data: { action: 'delete_group', id: groupId, csrf_token: aiQuestionsCsrf },
            dataType: 'json'
        }).done(function (res) {
            if (res.success) { loadRules(); } else { alert(res.message || 'Failed to delete group'); }
        }).fail(function (xhr) {
            alert((xhr.responseJSON && xhr.responseJSON.message) || 'Failed to delete group');
        });
    });
}

function aiToggleConditionFields() {
    var t = $('#f_condition_type').val();
    $('[data-cond="ANSWER"]').toggle(t === 'ANSWER');
    $('[data-cond="RULE"]').toggle(t === 'RULE');
}

function aiOpenConditionAdd(ruleId, groupId) {
    aiCurrentConditionId = null;
    $('#ai_condition_form')[0].reset();
    $('#f_cond_rule_id').val(ruleId);
    $('#f_cond_group_id').val(groupId);
    $('#f_condition_type').val('ANSWER');
    aiToggleConditionFields();
    $('#ai_condition_dialog_title').text('<?= ai_classify_lang_esc('AiClassificationAddCondition', 'Add condition') ?>');
    $('#ai_condition_dialog').modal('show');
}

function aiOpenConditionEdit(ruleId, groupId, condId) {
    var c = findCondition(condId);
    if (!c) return;
    aiCurrentConditionId = condId;
    $('#f_cond_rule_id').val(ruleId);
    $('#f_cond_group_id').val(groupId);
    $('#f_condition_type').val(c.condition_type || 'ANSWER');
    $('#f_operator').val(c.operator || 'EQ');
    $('#f_cond_sort_order').val(c.sort_order || 0);
    $('#f_answer_code').val(c.answer_code || '');
    $('#f_expected_value').val(c.expected_value || '');
    $('#f_sub_rule_code').val(c.sub_rule_code || '');
    aiToggleConditionFields();
    $('#ai_condition_dialog_title').text('<?= ai_classify_lang_esc('AiClassificationEditCondition', 'Edit condition') ?>');
    $('#ai_condition_dialog').modal('show');
}

function aiDeleteCondition(condId) {
    confirm('<?= ai_classify_lang_esc('AiClassificationDeleteConditionConfirm', 'Delete this condition?') ?>', function () {
        $.ajax({
            url: 'api/ai_classification_api.php',
            method: 'POST',
            data: { action: 'delete_condition', id: condId, csrf_token: aiQuestionsCsrf },
            dataType: 'json'
        }).done(function (res) {
            if (res.success) { loadRules(); } else { alert(res.message || 'Failed to delete condition'); }
        }).fail(function (xhr) {
            alert((xhr.responseJSON && xhr.responseJSON.message) || 'Failed to delete condition');
        });
    });
}

loadQuestions();
loadRules();

$('#ai_question_add_button').on('click', function () {
    aiOpenAdd();
});

$('#ai_step_filter').on('change', function () {
    loadQuestions($(this).val());
});

$('#ai_rule_add_button').on('click', function () {
    aiOpenRuleAdd();
});

$('#f_condition_type').on('change', function () {
    aiToggleConditionFields();
});

$('#ai_rule_form').on('submit', function (e) {
    e.preventDefault();
    var formData = $(this).serializeArray();
    formData.push({ name: 'action', value: 'save_rule' });
    if (aiCurrentRuleId) formData.push({ name: 'id', value: aiCurrentRuleId });
    $.ajax({
        url: 'api/ai_classification_api.php',
        method: 'POST',
        data: formData,
        dataType: 'json'
    }).done(function (res) {
        if (res.success) {
            $('#ai_rule_dialog').modal('hide');
            loadRules();
        } else {
            alert(res.message || 'Failed to save rule');
        }
    }).fail(function (xhr) {
        alert((xhr.responseJSON && xhr.responseJSON.message) || 'Failed to save rule');
    });
});

$('#ai_condition_form').on('submit', function (e) {
    e.preventDefault();
    var formData = $(this).serializeArray();
    formData.push({ name: 'action', value: 'save_condition' });
    if (aiCurrentConditionId) formData.push({ name: 'id', value: aiCurrentConditionId });
    $.ajax({
        url: 'api/ai_classification_api.php',
        method: 'POST',
        data: formData,
        dataType: 'json'
    }).done(function (res) {
        if (res.success) {
            $('#ai_condition_dialog').modal('hide');
            loadRules();
        } else {
            alert(res.message || 'Failed to save condition');
        }
    }).fail(function (xhr) {
        alert((xhr.responseJSON && xhr.responseJSON.message) || 'Failed to save condition');
    });
});

$('#ai_question_form').on('submit', function (e) {
    e.preventDefault();
    var formData = $(this).serializeArray();
    if (aiCurrentEditId) {
        formData.push({ name: 'action', value: 'update_question' });
        formData.push({ name: 'id', value: aiCurrentEditId });
    } else {
        formData.push({ name: 'action', value: 'create_question' });
    }
    $.ajax({
        url: 'api/ai_classification_api.php',
        method: 'POST',
        data: formData,
        dataType: 'json'
    }).done(function (res) {
        if (res.success) {
            $('#ai_question_dialog').modal('hide');
            loadQuestions($('#ai_step_filter').val());
        } else {
            alert(res.message || 'Failed to save question');
        }
    }).fail(function (xhr) {
        alert((xhr.responseJSON && xhr.responseJSON.message) || 'Failed to save question');
    });
});
</script>
<?php render_footer(); ?>
