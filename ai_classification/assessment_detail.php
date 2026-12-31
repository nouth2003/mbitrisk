<?php
    /* This Source Code Form is subject to the terms of the Mozilla Public
     * License, v. 2.0. If a copy of the MPL was not distributed with this
     * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

    require_once(realpath(__DIR__ . '/../includes/renderutils.php'));
    require_once(realpath(__DIR__ . '/includes/ai_classification_rbac.php'));
    require_once(realpath(__DIR__ . '/includes/ai_classification_api_security.php'));
    require_once(realpath(__DIR__ . '/includes/ai_classification_lang.php'));

    ai_classify_page_require_module('../index.php');
    ai_classify_page_require_permission(AI_CLASSIFY_PERM_VIEW, 'index.php');

    $ai_csrf_token = ai_classify_csrf_token();
    $assessment_id = (int) ($_GET['assessment_id'] ?? 0);

    render_header_and_sidebar(
        ['CUSTOM:common.js'],
        [],
        '',
        'AIClassification',
        'AIClassificationView'
    );
?>
<div class="row ai_classification_assessment_detail">
    <div class="col-12">
        <div class="mt-2">
            <h3><?= ai_classify_lang_esc('AiClassificationAssessmentDetailTitle', 'Assessment Detail') ?></h3>
            <p class="text-muted"><?= ai_classify_lang_esc('AiClassificationAssessmentDetailSubtitle', 'Answers, evidence and rule evaluation for this assessment snapshot') ?></p>
        </div>

        <div class="card" id="ai_detail_card" data-assessment-id="<?= (int) $assessment_id ?>">
            <div class="card-body" id="ai_detail_body">
                <p class="text-muted"><?= ai_classify_lang_esc('AiClassificationLoading', 'Loading...') ?></p>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
    var assessmentId = $('#ai_detail_card').data('assessment-id');

    function badge(level) {
        if (level === 'HIGH') return '<span class="badge bg-danger">HIGH</span>';
        if (level === 'MEDIUM') return '<span class="badge bg-warning text-dark">MEDIUM</span>';
        if (level === 'LOW') return '<span class="badge bg-success">LOW</span>';
        return '<span class="badge bg-secondary">-</span>';
    }

    function render(a) {
        var html = '';
        html += '<dl class="row">' +
            '<dt class="col-sm-3"><?= ai_classify_lang_esc('AiClassificationSystemName', 'AI System') ?></dt><dd class="col-sm-9">' + $('<span>').text(a.system_name || '').html() + '</dd>' +
            '<dt class="col-sm-3"><?= ai_classify_lang_esc('AiClassificationColumnStatus', 'Status') ?></dt><dd class="col-sm-9">' + $('<span>').text(a.status || '').html() + '</dd>' +
            '<dt class="col-sm-3"><?= ai_classify_lang_esc('AiClassificationColumnResult', 'Result') ?></dt><dd class="col-sm-9">' + badge(a.classification_result) + '</dd>' +
            '<dt class="col-sm-3"><?= ai_classify_lang_esc('AiClassificationColumnMatchedRule', 'Matched rule') ?></dt><dd class="col-sm-9">' + $('<span>').text(a.matched_rule || '-').html() + '</dd>' +
            '<dt class="col-sm-3"><?= ai_classify_lang_esc('AiClassificationColumnRuleVersion', 'Rule version') ?></dt><dd class="col-sm-9">' + $('<span>').text(a.rule_version_label || '-').html() + '</dd>' +
            '<dt class="col-sm-3"><?= ai_classify_lang_esc('AiClassificationColumnAssessedAt', 'Assessed at') ?></dt><dd class="col-sm-9">' + $('<span>').text(a.assessed_at || '-').html() + '</dd>' +
        '</dl>';

        html += '<h5 class="mt-3"><?= ai_classify_lang_esc('AiClassificationAnswers', 'Answers') ?></h5>';
        if (a.answers && a.answers.length) {
            html += '<table class="table table-sm"><thead><tr><th><?= ai_classify_lang_esc('AiClassificationColumnQuestion', 'Question') ?></th><th><?= ai_classify_lang_esc('AiClassificationColumnAnswer', 'Answer') ?></th></tr></thead><tbody>';
            a.answers.forEach(function (ans) {
                html += '<tr><td>' + $('<span>').text(ans.question_text || ans.question_code).html() + ' <small class="text-muted">(' + $('<span>').text(ans.question_code).html() + ')</small></td><td>' + $('<span>').text(ans.answer).html() + '</td></tr>';
            });
            html += '</tbody></table>';
        } else {
            html += '<p class="text-muted"><?= ai_classify_lang_esc('AiClassificationNoAnswers', 'No answers recorded.') ?></p>';
        }

        html += '<h5 class="mt-3"><?= ai_classify_lang_esc('AiClassificationEvidence', 'Evidence') ?></h5>';
        if (a.evidence && a.evidence.length) {
            html += '<table class="table table-sm"><thead><tr><th><?= ai_classify_lang_esc('AiClassificationColumnQuestion', 'Question') ?></th><th><?= ai_classify_lang_esc('AiClassificationColumnType', 'Type') ?></th><th><?= ai_classify_lang_esc('AiClassificationColumnDetail', 'Detail') ?></th></tr></thead><tbody>';
            a.evidence.forEach(function (e) {
                var detail = e.evidence_type === 'comment' ? e.comment_text
                    : e.evidence_type === 'url' ? e.url
                    : e.evidence_type === 'document' ? e.document_ref
                    : (e.file_name || e.file_type || '');
                html += '<tr><td>' + $('<span>').text(e.question_code || '').html() + '</td><td>' + $('<span>').text(e.evidence_type).html() + '</td><td>' + $('<span>').text(detail || '').html() + '</td></tr>';
            });
            html += '</tbody></table>';
        } else {
            html += '<p class="text-muted"><?= ai_classify_lang_esc('AiClassificationNoEvidence', 'No evidence recorded.') ?></p>';
        }

        $('#ai_detail_body').html(html);
    }

    $.getJSON('api/ai_classification_api.php', { action: 'get_assessment', assessment_id: assessmentId }, function (res) {
        render(res.data);
    }).fail(function (xhr) {
        $('#ai_detail_body').html('<div class="alert alert-danger">' + ((xhr.responseJSON && xhr.responseJSON.message) || 'Failed to load assessment') + '</div>');
    });
})();
</script>
<?php render_footer(); ?>
