<?php
    /* This Source Code Form is subject to the terms of the Mozilla Public
     * License, v. 2.0. If a copy of the MPL was not distributed with this
     * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

    require_once(realpath(__DIR__ . '/../includes/renderutils.php'));
    require_once(realpath(__DIR__ . '/includes/ai_classification_rbac.php'));
    require_once(realpath(__DIR__ . '/includes/ai_classification_api_security.php'));
    require_once(realpath(__DIR__ . '/includes/ai_classification_lang.php'));

    ai_classify_page_require_module('../index.php');
    $ai_csrf_token = ai_classify_csrf_token();

    render_header_and_sidebar(
        ['datatables', 'select2', 'CUSTOM:common.js'],
        [],
        '',
        'AIClassification',
        'AIClassificationSystems'
    );
?>
<div class="row ai_classification_index">
    <div class="col-12">
        <div class="mt-2">
            <h3><?= ai_classify_lang_esc('AiClassificationTitle', 'AI System Classification') ?></h3>
            <p class="text-muted"><?= ai_classify_lang_esc('AiClassificationSubtitle', 'Deterministic rule-based classification of AI systems (HIGH / MEDIUM / LOW)') ?></p>
        </div>

        <div class="text-end mb-1">
            <button type="button" class="btn btn-dark" id="ai_system_add_button"><?= ai_classify_lang_esc('AiClassificationAddSystem', 'Register AI system') ?></button>
        </div>

        <div class="card">
            <div class="card-header">
                <h5 class="mb-0"><?= ai_classify_lang_esc('AiClassificationSystemsTable', 'AI Systems') ?></h5>
            </div>
            <div class="card-body">
                <table class="table table-bordered table-striped table-condensed w-100" id="ai_systems_table">
                    <thead>
                        <tr>
                            <th style="width:30%"><?= ai_classify_lang_esc('AiClassificationColumnName', 'Name') ?></th>
                            <th><?= ai_classify_lang_esc('AiClassificationColumnOwnerTeam', 'Owner team') ?></th>
                            <th><?= ai_classify_lang_esc('AiClassificationColumnClassification', 'Classification') ?></th>
                            <th><?= ai_classify_lang_esc('AiClassificationColumnAssessments', 'Assessments') ?></th>
                            <th><?= ai_classify_lang_esc('AiClassificationColumnAssessmentBy', 'Assessment by') ?></th>
                            <th><?= ai_classify_lang_esc('AiClassificationColumnAssessmentAt', 'Assessment at') ?></th>
                            <th><?= ai_classify_lang_esc('AiClassificationColumnActions', 'Actions') ?></th>
                        </tr>
                    </thead>
                    <tbody></tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- Register system dialog -->
<div class="modal fade" id="ai_system_dialog" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <form id="ai_system_form">
                <div class="modal-header">
                    <h5 class="modal-title"><?= ai_classify_lang_esc('AiClassificationRegisterSystem', 'Register AI system') ?></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($ai_csrf_token, ENT_QUOTES, 'UTF-8') ?>">
                    <div class="mb-3">
                        <label class="form-label"><?= ai_classify_lang_esc('AiClassificationSystemName', 'System name') ?> *</label>
                        <input type="text" class="form-control" name="name" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label"><?= ai_classify_lang_esc('AiClassificationOwnerTeam', 'Owner team') ?></label>
                        <select class="form-select" name="owner_team">
                            <option value="">--</option>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label"><?= ai_classify_lang_esc('AiClassificationEnvironment', 'Environment') ?></label>
                        <select class="form-select" name="environment">
                            <option value="">--</option>
                            <option value="production"><?= ai_classify_lang_esc('AiClassificationEnvProduction', 'Production') ?></option>
                            <option value="uat"><?= ai_classify_lang_esc('AiClassificationEnvUAT', 'UAT') ?></option>
                            <option value="staging"><?= ai_classify_lang_esc('AiClassificationEnvStaging', 'Staging') ?></option>
                            <option value="development"><?= ai_classify_lang_esc('AiClassificationEnvDevelopment', 'Development') ?></option>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label"><?= ai_classify_lang_esc('AiClassificationPurposes', 'Purpose areas') ?></label>
                        <div>
                            <div class="form-check form-check-inline">
                                <input class="form-check-input" type="checkbox" name="purposes[]" value="banking" id="ai_purpose_banking">
                                <label class="form-check-label" for="ai_purpose_banking"><?= ai_classify_lang_esc('AiClassificationPurposeBanking', 'Banking transactions') ?></label>
                            </div>
                            <div class="form-check form-check-inline">
                                <input class="form-check-input" type="checkbox" name="purposes[]" value="credit" id="ai_purpose_credit">
                                <label class="form-check-label" for="ai_purpose_credit"><?= ai_classify_lang_esc('AiClassificationPurposeCredit', 'Credit decisions') ?></label>
                            </div>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label"><?= ai_classify_lang_esc('AiClassificationDescription', 'Description') ?></label>
                        <textarea class="form-control" name="description" rows="3"></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= ai_classify_lang_esc('AiClassificationCancel', 'Cancel') ?></button>
                    <button type="button" class="btn btn-primary" id="ai_system_assess_button"><?= ai_classify_lang_esc('AiClassificationAssessButton', 'Assessment') ?></button>
                    <button type="submit" class="btn btn-dark"><?= ai_classify_lang_esc('AiClassificationSave', 'Save') ?></button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
(function () {
    var csrf = <?= json_encode($ai_csrf_token) ?>;

    function classBadge(level) {
        if (level === 'HIGH') return '<span class="badge bg-danger">HIGH</span>';
        if (level === 'MEDIUM') return '<span class="badge bg-warning text-dark">MEDIUM</span>';
        if (level === 'LOW') return '<span class="badge bg-success">LOW</span>';
        return '<span class="badge bg-secondary">-</span>';
    }

    function loadTeams() {
        $.ajax({
            url: 'api/ai_classification_api.php',
            method: 'GET',
            data: { action: 'list_teams', csrf_token: csrf },
            dataType: 'json'
        }).done(function (res) {
            var sel = $('select[name="owner_team"]');
            var current = sel.val();
            sel.empty();
            sel.append('<option value="">--</option>');
            (res.data || []).forEach(function (t) {
                var name = $('<span>').text(t.name || '').html();
                sel.append('<option value="' + name + '">' + name + '</option>');
            });
            sel.val(current);
        });
    }

    function loadSystems() {
        $.ajax({
            url: 'api/ai_classification_api.php',
            method: 'GET',
            data: { action: 'list_systems', csrf_token: csrf },
            dataType: 'json'
        }).done(function (res) {
            var rows = (res.data || []).map(function (s) {
                return {
                    name: '<a href="view.php?system_id=' + s.id + '">' + $('<span>').text(s.name).html() + '</a>',
                    owner_name: s.owner_name || '',
                    latest_classification: classBadge(s.latest_classification),
                    assessment_count: s.assessment_count || 0,
                    latest_assessed_by: s.latest_assessed_by || '-',
                    latest_assessed_at: s.latest_assessed_at || '-',
                    actions: '<a class="btn btn-sm btn-primary" href="assess.php?system_id=' + s.id + '"><?= ai_classify_lang_esc('AiClassificationAssess', 'Assess') ?></a>'
                };
            });
            if (window.dataTable_ai_systems) {
                window.dataTable_ai_systems.clear();
                window.dataTable_ai_systems.rows.add(rows).draw();
            } else {
                $('#ai_systems_table tbody').html('');
                $('#ai_systems_table').data('rows', rows);
            }
        }).fail(function (xhr) {
            alert((xhr.responseJSON && xhr.responseJSON.message) || 'Failed to load systems');
        });
    }

    $(function () {
        if (!window.dataTable_ai_systems && $.fn.DataTable) {
            window.dataTable_ai_systems = $('#ai_systems_table').DataTable({
                serverSide: false,
                processing: false,
                ajax: null,
                order: [[5, 'desc']],
                columnDefs: [
                    { targets: 0, width: '30%' }
                ],
                columns: [
                    { data: 'name' },
                    { data: 'owner_name' },
                    { data: 'latest_classification' },
                    { data: 'assessment_count' },
                    { data: 'latest_assessed_by' },
                    { data: 'latest_assessed_at' },
                    { data: 'actions' }
                ]
            });
        }
        loadSystems();
        loadTeams();

        $('#ai_system_add_button').on('click', function () {
            $('#ai_system_form')[0].reset();
            $('#ai_system_dialog').modal('show');
        });

        function submitSystem() {
            var formData = $('#ai_system_form').serializeArray();
            formData.push({ name: 'action', value: 'create_system' });
            return $.ajax({
                url: 'api/ai_classification_api.php',
                method: 'POST',
                data: formData,
                dataType: 'json'
            });
        }

        $('#ai_system_form').on('submit', function (e) {
            e.preventDefault();
            submitSystem().done(function (res) {
                if (res.success) {
                    $('#ai_system_dialog').modal('hide');
                    loadSystems();
                } else {
                    alert(res.message || 'Failed to save system');
                }
            }).fail(function (xhr) {
                alert((xhr.responseJSON && xhr.responseJSON.message) || 'Failed to save system');
            });
        });

        $('#ai_system_assess_button').on('click', function () {
            submitSystem().done(function (res) {
                if (res.success) {
                    $('#ai_system_dialog').modal('hide');
                    window.location.href = 'assess.php?system_id=' + encodeURIComponent(res.data.id);
                } else {
                    alert(res.message || 'Failed to save system');
                }
            }).fail(function (xhr) {
                alert((xhr.responseJSON && xhr.responseJSON.message) || 'Failed to save system');
            });
        });
    });
})();
</script>
<?php render_footer(); ?>
