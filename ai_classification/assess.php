<?php
    /* This Source Code Form is subject to the terms of the Mozilla Public
     * License, v. 2.0. If a copy of the MPL was not distributed with this
     * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

    require_once(realpath(__DIR__ . '/../includes/renderutils.php'));
    require_once(realpath(__DIR__ . '/includes/ai_classification_rbac.php'));
    require_once(realpath(__DIR__ . '/includes/ai_classification_api_security.php'));
    require_once(realpath(__DIR__ . '/includes/ai_classification_lang.php'));

    ai_classify_page_require_module('../index.php');
    ai_classify_page_require_permission(AI_CLASSIFY_PERM_ASSESS, 'index.php');

    $ai_csrf_token = ai_classify_csrf_token();
    $system_id = (int) ($_GET['system_id'] ?? 0);
    $assessment_id = (int) ($_GET['assessment_id'] ?? 0);

    $db = ai_classify_db();
    $system = null;
    if ($system_id > 0) {
        $stmt = $db->prepare('SELECT * FROM ai_systems WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $system_id]);
        $system = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($system === false) {
            $system = null;
        }
    }
    $assessment = null;
    if ($assessment_id > 0) {
        $stmt = $db->prepare('SELECT * FROM ai_classification_assessments WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $assessment_id]);
        $assessment = $stmt->fetch(PDO::FETCH_ASSOC);
    }

    render_header_and_sidebar(
        ['select2', 'CUSTOM:common.js'],
        [],
        '',
        'AIClassification',
        'AIClassificationAssess'
    );
?>
<style>
.question-card {
    border: 1px solid #e3e6ea;
    border-radius: 8px;
    box-shadow: 0 1px 3px rgba(0, 0, 0, 0.04);
}

.question-card .card-body {
    padding: 16px 20px;
}

.question-card .ai-answer-select {
    min-width: 160px;
}

#ai_wizard_step_body fieldset {
    padding: 0.6rem 0.75rem;
    margin-bottom: 0.75rem;
}

#ai_wizard_step_body .group-description {
    margin-top: 0.4rem;
    margin-bottom: 0.5rem;
    line-height: 1.35;
}

#ai_wizard_step_body .group-description p {
    margin-bottom: 0.2rem;
}

#ai_wizard_step_body .group-description p:last-child {
    margin-bottom: 0;
}

#ai_wizard_step_body .question-card {
    margin-bottom: 0.5rem;
}

#ai_wizard_step_body .question-card .card-body {
    padding: 8px 12px;
}
</style>
<div class="row ai_classification_assess">
    <div class="col-12">
        <div class="mt-2">
            <h3><?= ai_classify_lang_esc('AiClassificationAssessTitle', 'AI System Classification Assessment') ?></h3>
            <p class="text-muted"><?= ai_classify_lang_esc('AiClassificationAssessSubtitle', 'Answer the questions; the system applies the active rule set deterministically') ?></p>
        </div>

        <div class="card">
            <div class="card-body">
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label"><?= ai_classify_lang_esc('AiClassificationSystemName', 'AI System') ?> *</label>
                        <select class="form-select" id="ai_assessment_system">
                            <option value="">-- <?= ai_classify_lang_esc('AiClassificationSelectSystem', 'Select system') ?> --</option>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">&nbsp;</label><br>
                        <button type="button" class="btn btn-dark" id="ai_assessment_create"><?= ai_classify_lang_esc('AiClassificationStartAssessment', 'Start assessment') ?></button>
                    </div>
                </div>
            </div>
        </div>

        <div id="ai_wizard_container" class="d-none">
            <div class="card">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h5 class="mb-0" id="ai_wizard_step_title"></h5>
                    <span id="ai_wizard_progress" class="badge bg-secondary"></span>
                </div>
                <div class="card-body" id="ai_wizard_step_body"></div>
                <div class="card-footer d-flex justify-content-between">
                    <button type="button" class="btn btn-outline-secondary" id="ai_wizard_prev"><?= ai_classify_lang_esc('AiClassificationPrev', 'Previous') ?></button>
                    <div>
                        <button type="button" class="btn btn-primary" id="ai_wizard_next"><?= ai_classify_lang_esc('AiClassificationNext', 'Next') ?></button>
                        <button type="button" class="btn btn-success d-none" id="ai_wizard_submit"><?= ai_classify_lang_esc('AiClassificationSubmitAssessment', 'Submit assessment') ?></button>
                    </div>
                </div>
            </div>
            <div class="card mt-3">
                <div class="card-header">
                    <h5 class="mb-0"><?= ai_classify_lang_esc('AiClassificationResult', 'Classification result') ?></h5>
                </div>
                <div class="card-body" id="ai_result_box">
                    <p class="text-muted"><?= ai_classify_lang_esc('AiClassificationNoResultYet', 'No assessment submitted yet.') ?></p>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
    var csrf = <?= json_encode($ai_csrf_token) ?>;
    var preSelectedSystem = <?= json_encode($system_id) ?>;
    var preSelectedAssessment = <?= json_encode($assessment_id) ?>;
    var currentAssessmentId = preSelectedAssessment || null;
    var currentSystemId = preSelectedSystem || null;

    var questionsByStep = {};
    var steps = [];
    var currentStepIndex = 0;
    var answers = {};
    var answerIds = {};
    var evidenceNotes = {};
    var evidenceSaved = {};

    var aiGroupDescriptions = {
        'HIGH_BANKING': '<p>Hệ thống trí tuệ nhân tạo tự động thực hiện giao dịch điện tử trong hoạt động ngân hàng.</p><p>Chỉ áp dụng đối với hệ thống trí tuệ nhân tạo tự động thực hiện giao dịch điện tử trong hoạt động ngân hàng khi đáp ứng các điều kiện sau:</p>',
        'HIGH_CREDIT': '<p>Hệ thống trí tuệ nhân tạo tự động quyết định cấp tín dụng.</p><p>Chỉ áp dụng đối với hệ thống trí tuệ nhân tạo thực hiện chấm điểm tín dụng, đánh giá khả năng trả nợ và tự động đưa ra quyết định cấp tín dụng hoặc giải ngân khi đáp ứng các điều kiện sau:</p>'
    };

    function questionRow(q) {
        var code = q.question_code;
        var val = answers[code] || '';
        var evText = evidenceNotes[code] || '';
        var showEv = val === 'YES';
        var opts = [
            '<option value="">-- <?= ai_classify_lang_esc('AiClassificationSelectAnswer', 'Select') ?> --</option>',
            '<option value="YES"' + (val === 'YES' ? ' selected' : '') + '><?= ai_classify_lang_esc('AiClassificationYes', 'Yes') ?></option>',
            '<option value="NO"' + (val === 'NO' ? ' selected' : '') + '><?= ai_classify_lang_esc('AiClassificationNo', 'No') ?></option>'
        ].join('');
        var evBlock = showEv
            ? '<div class="mt-2">' +
                '<label class="form-label small mb-1"><?= ai_classify_lang_esc('AiClassificationEvidencePrompt', 'Evidence for this YES answer (mandatory)') ?> *</label>' +
                '<textarea class="form-control ai-evidence-input" data-code="' + code + '" rows="2" placeholder="<?= ai_classify_lang_esc('AiClassificationEvidencePlaceholder', 'Reference document / explanation as evidence') ?>">' + $('<span>').text(evText).html() + '</textarea>' +
              '</div>'
            : '';
        return '<div class="card question-card mb-3">' +
            '<div class="card-body">' +
                '<div class="row align-items-center g-3">' +
                    '<div class="col-md-8">' +
                        '<div class="fw-semibold">' + $('<span>').text(q.question_text || q.question_code).html() + '</div>' +
                    '</div>' +
                    '<div class="col-md-4">' +
                        '<select class="form-select ai-answer-select" data-code="' + code + '">' + opts + '</select>' +
                    '</div>' +
                '</div>' +
                '<div class="ai-evidence-area mt-2" data-code="' + code + '">' + evBlock + '</div>' +
            '</div>' +
        '</div>';
    }

    function renderStep() {
        var step = steps[currentStepIndex];
        $('#ai_wizard_step_title').text('Step ' + step + ' / ' + steps.length);
        $('#ai_wizard_progress').text(currentStepIndex + 1 + ' / ' + steps.length);
        var qs = questionsByStep[step] || [];
        var html = '';

        var groups = [];
        var groupMap = {};
        qs.forEach(function (q) {
            var cat = (q.category || '').trim() || 'General';
            if (groupMap[cat] === undefined) {
                groupMap[cat] = groups.length;
                groups.push({ name: cat, questions: [] });
            }
            groups[groupMap[cat]].questions.push(q);
        });

        groups.forEach(function (g) {
            var title = $('<span>').text(g.name.replace(/_/g, '-')).html();
            html += '<fieldset class="border rounded p-3 mb-3">';
            html += '<legend class="float-none w-auto px-2 fs-6 fw-semibold mb-0">' + title + '</legend>';
            if (aiGroupDescriptions[g.name]) {
                html += '<div class="group-description small text-muted mb-3 mt-2">' + aiGroupDescriptions[g.name] + '</div>';
            }
            g.questions.forEach(function (q) {
                html += questionRow(q);
            });
            html += '</fieldset>';
        });

        $('#ai_wizard_step_body').html(html);

        $('#ai_wizard_prev').prop('disabled', currentStepIndex === 0);
        $('#ai_wizard_next').toggleClass('d-none', currentStepIndex === steps.length - 1);
        $('#ai_wizard_submit').toggleClass('d-none', currentStepIndex !== steps.length - 1);

        $('#ai_wizard_step_body .ai-answer-select').on('change', function () {
            var code = $(this).data('code');
            answers[code] = $(this).val();
            toggleEvidenceFor(code);
            updateStepNav();
        });

        $('#ai_wizard_step_body .ai-evidence-input').on('input', function () {
            evidenceNotes[$(this).data('code')] = $(this).val();
            updateStepNav();
        });

        updateStepNav();
    }

    function updateStepNav() {
        var step = steps[currentStepIndex];
        var qs = questionsByStep[step] || [];
        var complete = qs.every(function (q) {
            var code = q.question_code;
            if (!answers[code]) return false;
            if (answers[code] === 'YES' && !(evidenceNotes[code] || '').trim()) return false;
            return true;
        });
        $('#ai_wizard_next').prop('disabled', !complete);
        $('#ai_wizard_submit').prop('disabled', !complete);
    }

    function toggleEvidenceFor(code) {
        var area = $('#ai_wizard_step_body .ai-evidence-area[data-code="' + code + '"]');
        if (!area.length) return;
        var show = answers[code] === 'YES';
        if (show && !area.find('.ai-evidence-input').length) {
            area.html(
                '<div class="mt-2">' +
                    '<label class="form-label small mb-1"><?= ai_classify_lang_esc('AiClassificationEvidencePrompt', 'Evidence for this YES answer (mandatory)') ?> *</label>' +
                    '<textarea class="form-control ai-evidence-input" data-code="' + code + '" rows="2" placeholder="<?= ai_classify_lang_esc('AiClassificationEvidencePlaceholder', 'Reference document / explanation as evidence') ?>"></textarea>' +
                '</div>'
            );
            area.find('.ai-evidence-input').val(evidenceNotes[code] || '').on('input', function () {
                evidenceNotes[$(this).data('code')] = $(this).val();
                updateStepNav();
            }).focus();
        } else if (!show) {
            area.empty();
        }
    }

    function loadWizardMeta(systemId, cb) {
        var purposes = [];
        $.getJSON('api/ai_classification_api.php', { action: 'wizard_meta', purposes: purposes, csrf_token: csrf }, function (res) {
            steps = res.data.steps || [];
            questionsByStep = {};
            (res.data.questions || []).forEach(function (q) {
                if (!questionsByStep[q.wizard_step]) questionsByStep[q.wizard_step] = [];
                questionsByStep[q.wizard_step].push(q);
            });
            if (typeof cb === 'function') cb();
        });
    }

    function openWizard(systemId) {
        currentAssessmentId = null;
        answers = {};
        loadWizardMeta(systemId, function () {
            currentStepIndex = 0;
            $('#ai_wizard_container').removeClass('d-none');
            renderStep();
        });
    }

    function collectAnswers() {
        var out = {};
        Object.keys(answers).forEach(function (k) {
            if (answers[k] !== '') out[k] = answers[k];
        });
        return out;
    }

    function saveAnswers() {
        if (!currentAssessmentId) return $.Deferred().resolve().promise();
        return $.ajax({
            url: 'api/ai_classification_api.php',
            method: 'POST',
            data: { action: 'save_answers', assessment_id: currentAssessmentId, answers: collectAnswers(), csrf_token: csrf },
            dataType: 'json'
        }).done(function (res) {
            (res.data.answers || []).forEach(function (a) {
                answerIds[a.question_code] = a.id;
            });
        });
    }

    function collectEvidenceNotes() {
        var out = {};
        Object.keys(answers).forEach(function (k) {
            if (answers[k] === 'YES') {
                var t = (evidenceNotes[k] || '').trim();
                if (t !== '') out[k] = t;
            }
        });
        return out;
    }

    function saveEvidence() {
        var notes = collectEvidenceNotes();
        var calls = [];
        Object.keys(notes).forEach(function (code) {
            if (evidenceSaved[code]) return;
            if (!answerIds[code]) return;
            calls.push($.ajax({
                url: 'api/ai_classification_api.php',
                method: 'POST',
                data: {
                    action: 'add_evidence',
                    assessment_id: currentAssessmentId,
                    answer_id: answerIds[code],
                    question_code: code,
                    evidence_type: 'comment',
                    comment_text: notes[code],
                    csrf_token: csrf
                },
                dataType: 'json'
            }).done(function () {
                evidenceSaved[code] = true;
            }));
        });
        if (!calls.length) return $.Deferred().resolve().promise();
        return $.when.apply($, calls);
    }

    function submitAssessment() {
        return saveAnswers().then(function () {
            return saveEvidence();
        }).then(function () {
            return $.ajax({
                url: 'api/ai_classification_api.php',
                method: 'POST',
                data: { action: 'submit', assessment_id: currentAssessmentId, csrf_token: csrf },
                dataType: 'json'
            });
        });
    }

    function startAssessment(sid) {
        currentSystemId = sid;
        $.ajax({
            url: 'api/ai_classification_api.php',
            method: 'POST',
            data: { action: 'create_assessment', system_id: sid, csrf_token: csrf },
            dataType: 'json'
        }).done(function (res) {
            openWizard(sid);
            currentAssessmentId = res.data.id;
        }).fail(function (xhr) {
            alert((xhr.responseJSON && xhr.responseJSON.message) || 'Failed to create assessment');
        });
    }

    $(function () {
        $.getJSON('api/ai_classification_api.php', { action: 'list_systems', csrf_token: csrf }, function (res) {
            (res.data || []).forEach(function (s) {
                $('#ai_assessment_system').append('<option value="' + s.id + '">' + $('<span>').text(s.name).html() + '</option>');
            });
            if (preSelectedSystem) {
                $('#ai_assessment_system').val(String(preSelectedSystem));
                startAssessment(String(preSelectedSystem));
            }
        });

        $('#ai_assessment_create').on('click', function () {
            var sid = $('#ai_assessment_system').val();
            if (!sid) { alert('<?= ai_classify_lang_esc('AiClassificationSelectSystemFirst', 'Please select a system') ?>'); return; }
            startAssessment(sid);
        });

        $('#ai_wizard_prev').on('click', function () {
            saveAnswers();
            if (currentStepIndex > 0) currentStepIndex--;
            renderStep();
        });

        $('#ai_wizard_next').on('click', function () {
            saveAnswers();
            if (currentStepIndex < steps.length - 1) currentStepIndex++;
            renderStep();
        });

        $('#ai_wizard_submit').on('click', function () {
            var missing = [];
            steps.forEach(function (step) {
                (questionsByStep[step] || []).forEach(function (q) {
                    if (!answers[q.question_code]) missing.push(q.question_code);
                });
            });
            if (missing.length) {
                alert('<?= ai_classify_lang_esc('AiClassificationAnswerAllQuestions', 'Please answer all questions') ?>: ' + missing.join(', '));
                return;
            }
            var missingEv = [];
            Object.keys(answers).forEach(function (k) {
                if (answers[k] === 'YES' && !(evidenceNotes[k] || '').trim()) {
                    missingEv.push(k);
                }
            });
            if (missingEv.length) {
                alert('<?= ai_classify_lang_esc('AiClassificationEvidenceRequired', 'Evidence required for YES answers') ?>: ' + missingEv.join(', '));
                return;
            }
            submitAssessment().done(function (res) {
                if (res.success) {
                    window.location.href = 'view.php?system_id=' + encodeURIComponent(currentSystemId);
                }
            }).fail(function (xhr) {
                var j = xhr.responseJSON;
                if (j && j.missing_evidence && j.missing_evidence.length) {
                    alert('<?= ai_classify_lang_esc('AiClassificationEvidenceRequired', 'Evidence required for YES answers') ?>: ' + j.missing_evidence.join(', '));
                } else {
                    alert((j && j.message) || 'Submission failed');
                }
            });
        });
    });
})();
</script>
<?php render_footer(); ?>
