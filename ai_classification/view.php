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

    $top_level = null;
    $top_assessed_at = null;
    if ($system_id > 0) {
        $stmt = $db->prepare(
            'SELECT classification_result, assessed_at
             FROM ai_classification_assessments
             WHERE ai_system_id = :sid
             ORDER BY CASE classification_result
                 WHEN \'HIGH\' THEN 3
                 WHEN \'MEDIUM\' THEN 2
                 WHEN \'LOW\' THEN 1
                 ELSE 0
             END DESC, assessed_at DESC, id DESC
             LIMIT 1'
        );
        $stmt->execute([':sid' => $system_id]);
        $top = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($top !== false) {
            $top_level = $top['classification_result'];
            $top_assessed_at = $top['assessed_at'];
        }
    }

    $top_level_badge = '<span class="badge bg-secondary">-</span>';
    if ($top_level === 'HIGH') {
        $top_level_badge = '<span class="badge bg-danger">HIGH</span>';
    } elseif ($top_level === 'MEDIUM') {
        $top_level_badge = '<span class="badge bg-warning text-dark">MEDIUM</span>';
    } elseif ($top_level === 'LOW') {
        $top_level_badge = '<span class="badge bg-success">LOW</span>';
    }

    render_header_and_sidebar(
        ['datatables', 'CUSTOM:common.js'],
        [],
        '',
        'AIClassification',
        'AIClassificationView'
    );
?>
<div class="row ai_classification_view">
    <div class="col-12">
        <div class="mt-2">
            <h3><?= ai_classify_lang_esc('AiClassificationViewTitle', 'Assessment History') ?></h3>
            <p class="text-muted"><?= ai_classify_lang_esc('AiClassificationViewSubtitle', 'Append-only assessment history for this AI system') ?></p>
        </div>

        <div class="card mb-3">
            <div class="card-body">
                <div class="row">
                    <div class="col-md-4 mb-2 mb-md-0">
                        <div class="text-muted small"><?= ai_classify_lang_esc('AiClassificationViewSystemName', 'AI System name') ?></div>
                        <div class="fw-semibold"><?= htmlspecialchars((string) ($system['name'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></div>
                    </div>
                    <div class="col-md-4 mb-2 mb-md-0">
                        <div class="text-muted small"><?= ai_classify_lang_esc('AiClassificationViewLevel', 'Level') ?></div>
                        <div class="fw-semibold"><?= $top_level_badge ?></div>
                    </div>
                    <div class="col-md-4">
                        <div class="text-muted small"><?= ai_classify_lang_esc('AiClassificationViewAssessedAt', 'Assessment at') ?></div>
                        <div class="fw-semibold"><?= htmlspecialchars((string) ($top_assessed_at ?? '-'), ENT_QUOTES, 'UTF-8') ?></div>
                    </div>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-body">
                <table class="table table-bordered table-striped table-condensed w-100" id="ai_assessments_table">
                    <thead>
                        <tr>
                            <th><?= ai_classify_lang_esc('AiClassificationColumnVersion', 'Version') ?></th>
                            <th><?= ai_classify_lang_esc('AiClassificationColumnStatus', 'Status') ?></th>
                            <th><?= ai_classify_lang_esc('AiClassificationColumnResult', 'Result') ?></th>
                            <th><?= ai_classify_lang_esc('AiClassificationColumnMatchedRule', 'Matched rule') ?></th>
                            <th><?= ai_classify_lang_esc('AiClassificationColumnRuleVersion', 'Rule version') ?></th>
                            <th><?= ai_classify_lang_esc('AiClassificationColumnAssessmentBy', 'Assessment by') ?></th>
                            <th><?= ai_classify_lang_esc('AiClassificationColumnAssessedAt', 'Assessed at') ?></th>
                            <th><?= ai_classify_lang_esc('AiClassificationColumnActions', 'Actions') ?></th>
                        </tr>
                    </thead>
                    <tbody></tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
    var csrf = <?= json_encode($ai_csrf_token) ?>;
    var systemId = <?= json_encode($system_id) ?>;
    var viewAssessmentId = <?= json_encode($assessment_id) ?>;

    function badge(level) {
        if (level === 'HIGH') return '<span class="badge bg-danger">HIGH</span>';
        if (level === 'MEDIUM') return '<span class="badge bg-warning text-dark">MEDIUM</span>';
        if (level === 'LOW') return '<span class="badge bg-success">LOW</span>';
        return '<span class="badge bg-secondary">-</span>';
    }

    function loadAssessments() {
        var data = { action: 'list_assessments', csrf_token: csrf };
        if (systemId) data.system_id = systemId;
        $.ajax({
            url: 'api/ai_classification_api.php',
            method: 'GET',
            data: data,
            dataType: 'json'
        }).done(function (res) {
            var rows = (res.data || []).map(function (a) {
                return {
                    assessment_version: a.assessment_version || 1,
                    status: a.status || '',
                    classification_result: badge(a.classification_result),
                    matched_rule: a.matched_rule || '-',
                    rule_version_label: a.rule_version_label || '-',
                    assessed_by_name: a.assessed_by_name || '-',
                    assessed_at: a.assessed_at || '-',
                    actions: '<a class="btn btn-sm btn-outline-secondary" href="assessment_detail.php?assessment_id=' + a.id + '"><?= ai_classify_lang_esc('AiClassificationDetail', 'Detail') ?></a>'
                };
            });
            if (window.dataTable_ai_assessments) {
                window.dataTable_ai_assessments.clear();
                window.dataTable_ai_assessments.rows.add(rows).draw();
            } else {
                $('#ai_assessments_table').data('rows', rows);
            }
        }).fail(function (xhr) {
            alert((xhr.responseJSON && xhr.responseJSON.message) || 'Failed to load assessments');
        });
    }

    $(function () {
        if (!window.dataTable_ai_assessments && $.fn.DataTable) {
            window.dataTable_ai_assessments = $('#ai_assessments_table').DataTable({
                serverSide: false,
                processing: false,
                ajax: null,
                order: [[0, 'desc']],
                columns: [
                    { data: 'assessment_version' },
                    { data: 'status' },
                    { data: 'classification_result' },
                    { data: 'matched_rule' },
                    { data: 'rule_version_label' },
                    { data: 'assessed_by_name' },
                    { data: 'assessed_at' },
                    { data: 'actions' }
                ]
            });
        }
        loadAssessments();
    });
})();
</script>
<?php render_footer(); ?>
