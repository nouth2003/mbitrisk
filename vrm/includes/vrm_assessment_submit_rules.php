<?php
    /* This Source Code Form is subject to the terms of the Mozilla Public
     * License, v. 2.0. If a copy of the MPL was not distributed with this
     * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

    require_once(realpath(__DIR__ . '/vrm_risk_score.php'));
    require_once(realpath(__DIR__ . '/vrm_vendor_risk_item_display.php'));

    /**
     * Every risk row must match columns shown on risk_assessment.php before Draft → Submitted.
     *
     * @return array{ok:bool, message?:string}
     */
    function vrm_assessment_all_risk_items_complete_for_submit(mysqli $db, int $assessmentId): array
    {
        if ($assessmentId <= 0) {
            return ['ok' => false, 'message' => 'Invalid assessment id'];
        }

        [$fragSelect, $fragJoin] = vrm_risk_items_template_display_sql_fragments($db);
        $sql = 'SELECT ri.*, rt.category AS template_category' . $fragSelect . '
             FROM vendor_risk_items ri
             LEFT JOIN vendor_risk_templates rt ON ri.template_risk_id = rt.id
             ' . $fragJoin . '
             WHERE ri.assessment_id = ?
             ORDER BY ri.id';
        $stmt = mysqli_prepare($db, $sql);
        if ($stmt === false) {
            return ['ok' => false, 'message' => 'Could not load risk items: ' . mysqli_error($db)];
        }
        mysqli_stmt_bind_param($stmt, 'i', $assessmentId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $rows = [];
        if ($res) {
            while ($r = mysqli_fetch_assoc($res)) {
                $rows[] = $r;
            }
        }
        mysqli_stmt_close($stmt);

        if (count($rows) < 1) {
            return ['ok' => false, 'message' => 'Không thể gửi duyệt: Báo cáo rủi ro hiện tại chưa có rủi ro nào.'];
        }

        $vn = [
            'title' => 'Risk Title',
            'description' => 'Description',
            'current_measure' => 'Biện pháp xử lý đang áp dụng',
            'additional_measure' => 'Biện pháp xử lý bổ sung',
            'inherent_impact' => 'Inherent Impact',
            'inherent_likelihood' => 'Inherent Likelihood',
            'residual_impact' => 'Residual Impact',
            'residual_likelihood' => 'Residual Likelihood',
            'implementation_time' => 'Thời gian thực hiện',
            'implementation_team' => 'Trách nhiệm thực hiện (Team)',
            'owner' => 'Owner',
            'status' => 'Status',
        ];

        foreach ($rows as $idx => $row) {
            vrm_augment_vendor_risk_item_row_scores($row);
            vrm_augment_risk_item_display_fields($row);
            vrm_resolve_coordinator_responsibility($db, $row);

            $missing = [];
            if (trim((string) ($row['title'] ?? '')) === '') {
                $missing[] = $vn['title'];
            }
            if (trim((string) ($row['description'] ?? '')) === '') {
                $missing[] = $vn['description'];
            }
            if (trim((string) ($row['current_measure_display'] ?? '')) === '') {
                $missing[] = $vn['current_measure'];
            }
            if (trim((string) ($row['additional_measure_display'] ?? '')) === '') {
                $missing[] = $vn['additional_measure'];
            }
            if (trim((string) ($row['inherent_impact'] ?? '')) === '') {
                $missing[] = $vn['inherent_impact'];
            }
            if (trim((string) ($row['inherent_likelihood'] ?? '')) === '') {
                $missing[] = $vn['inherent_likelihood'];
            }
            if (trim((string) ($row['residual_impact'] ?? '')) === '') {
                $missing[] = $vn['residual_impact'];
            }
            if (trim((string) ($row['residual_likelihood'] ?? '')) === '') {
                $missing[] = $vn['residual_likelihood'];
            }
            if (trim((string) ($row['implementation_time_display'] ?? '')) === '') {
                $missing[] = $vn['implementation_time'];
            }
            if (trim((string) ($row['implementation_responsibility'] ?? '')) === '') {
                $missing[] = $vn['implementation_team'];
            }
            if (trim((string) ($row['owner'] ?? '')) === '') {
                $missing[] = $vn['owner'];
            }
            if (trim((string) ($row['status'] ?? '')) === '') {
                $missing[] = $vn['status'];
            }

            if ($missing !== []) {
                $no = $idx + 1;
                $ttl = trim((string) ($row['title'] ?? ''));
                $ttlDisp = $ttl !== '' ? $ttl : ('#' . (int) ($row['id'] ?? 0));

                return [
                    'ok' => false,
                    'message' => 'Không thể gửi duyệt: Rủi ro thứ ' . $no . ' («' . $ttlDisp . '») chưa có các thông tin bắt buộc về: ' . implode(', ', $missing) . '.',
                ];
            }
        }

        return ['ok' => true];
    }
