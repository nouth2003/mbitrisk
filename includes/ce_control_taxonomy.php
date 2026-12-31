<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * Control taxonomy for AI-assisted pseudo control decomposition (Phase 2B).
 *
 * Each risk category maps to a ranked list of control templates.  Templates are
 * written in Vietnamese (matching the system locale) and carry:
 *
 *   - name          Short control name (inserted as framework_controls.short_name)
 *   - description   Brief description
 *   - class_id      framework_controls.control_class (1=Tech, 2=Org, 3=Physical, 4=Human)
 *   - phase_id      framework_controls.control_phase (1=Phys, 2=Process, 3=Tech, 4=Legal)
 *   - de_profile    ['center'=>float, 'lo'=>float, 'hi'=>float]  — design-effectiveness range
 *   - weight        Relative importance weight (for proportional CE distribution)
 *   - control_type  'preventive'|'detective'|'corrective'
 *
 * DE profiles by control archetype:
 *   Policy / design-heavy  → DE center ~0.40 (0.30–0.55)
 *   Technical enforcement  → DE center ~0.35 (0.25–0.50)
 *   Monitoring / detective → DE center ~0.15 (0.05–0.25)
 *   Training / awareness   → DE center ~0.20 (0.10–0.30)
 *   Process / approval     → DE center ~0.30 (0.20–0.40)
 */

// Category value → slug (matches category.value in DB)
const CE_TAXONOMY_CAT_ACCESS       = 1;   // Quản lý truy cập
const CE_TAXONOMY_CAT_RESILIENCE   = 2;   // Khả năng phục hồi hệ thống
const CE_TAXONOMY_CAT_MONITORING   = 3;   // Monitoring
const CE_TAXONOMY_CAT_PHYSICAL     = 4;   // An ninh vật lý
const CE_TAXONOMY_CAT_POLICY       = 5;   // Chính sách và thủ tục
const CE_TAXONOMY_CAT_DATA         = 6;   // Quản lý dữ liệu nhạy cảm
const CE_TAXONOMY_CAT_VULN         = 7;   // Quản lý điểm yếu kỹ thuật
const CE_TAXONOMY_CAT_VENDOR       = 8;   // Quản lý bên thứ 3

/**
 * Return the ordered control template list for a given risk category.
 * Templates are ranked by effectiveness priority (most impactful first).
 *
 * @return list<array{name:string,description:string,class_id:int,phase_id:int,de_profile:array,weight:float,control_type:string}>
 */
function ce_taxonomy_get_templates(int $category_value): array
{
    $map = ce_taxonomy_all();
    if (isset($map[$category_value])) {
        return $map[$category_value];
    }

    // Default controls for uncategorised / unknown risks
    return ce_taxonomy_default();
}

/**
 * Keyword-based category inference from a risk subject/description string.
 * Returns a category value (1-8) or 0 if no match.
 */
function ce_taxonomy_infer_category(string $text): int
{
    $text = mb_strtolower($text, 'UTF-8');

    $patterns = [
        CE_TAXONOMY_CAT_ACCESS    => ['truy cập', 'tài khoản', 'xác thực', 'phân quyền', 'đặc quyền', 'mfa', 'iam', 'access'],
        CE_TAXONOMY_CAT_RESILIENCE=> ['phục hồi', 'sao lưu', 'backup', 'dr ', 'gián đoạn', 'sẵn sàng', 'continuity', 'availability', 'rto', 'rpo'],
        CE_TAXONOMY_CAT_MONITORING=> ['giám sát', 'monitoring', 'nhật ký', 'log', 'cảnh báo', 'alert', 'siem', 'phát hiện'],
        CE_TAXONOMY_CAT_PHYSICAL  => ['vật lý', 'physical', 'tòa nhà', 'camera', 'cctv', 'thẻ từ', 'cửa', 'thiết bị'],
        CE_TAXONOMY_CAT_POLICY    => ['chính sách', 'policy', 'quy định', 'đào tạo', 'nhận thức', 'thủ tục', 'procedure', 'awareness'],
        CE_TAXONOMY_CAT_DATA      => ['dữ liệu', 'data', 'nhạy cảm', 'sensitive', 'mã hóa', 'encrypt', 'dlp', 'phân loại', 'classification'],
        CE_TAXONOMY_CAT_VULN      => ['điểm yếu', 'lỗ hổng', 'vulnerability', 'patch', 'vá lỗi', 'pentest', 'xâm nhập', 'scanning'],
        CE_TAXONOMY_CAT_VENDOR    => ['bên thứ 3', 'nhà cung cấp', 'vendor', 'third party', 'hợp đồng', 'contract', 'sla', 'outsource'],
    ];

    $best_cat   = 0;
    $best_score = 0;
    foreach ($patterns as $cat => $keywords) {
        $score = 0;
        foreach ($keywords as $kw) {
            if (mb_strpos($text, $kw) !== false) {
                $score++;
            }
        }
        if ($score > $best_score) {
            $best_score = $score;
            $best_cat   = $cat;
        }
    }

    return $best_cat;
}

/**
 * Return N control templates for a risk, selecting by category and filling to N
 * from the default pool if the category has fewer than N.
 *
 * @return list<array<string, mixed>>
 */
function ce_taxonomy_select(int $category_value, string $risk_subject, int $n): array
{
    $templates = ce_taxonomy_get_templates($category_value);

    if ($category_value === 0) {
        $inferred = ce_taxonomy_infer_category($risk_subject);
        if ($inferred > 0) {
            $templates = ce_taxonomy_get_templates($inferred);
        }
    }

    if (count($templates) < $n) {
        $default = ce_taxonomy_default();
        foreach ($default as $tmpl) {
            $exists = false;
            foreach ($templates as $t) {
                if ($t['name'] === $tmpl['name']) {
                    $exists = true;
                    break;
                }
            }
            if (!$exists) {
                $templates[] = $tmpl;
            }
            if (count($templates) >= $n) {
                break;
            }
        }
    }

    return array_slice($templates, 0, $n);
}

/**
 * Determine how many controls to decompose into based on OCE magnitude.
 * Risks with no real reduction (OCE ≈ 0) get 0 controls.
 */
function ce_taxonomy_control_count(float $oce_l, float $oce_i): int
{
    $oce_max = max($oce_l, $oce_i);

    if ($oce_max < 0.01) {
        return 0; // No reduction → no controls (keep pseudo as marker)
    }
    if ($oce_max < 0.35) {
        return 2; // Weak reduction → 2 controls
    }
    if ($oce_max < 0.60) {
        return 3; // Moderate reduction → 3 controls
    }
    if ($oce_max < 0.80) {
        return 4; // Strong reduction → 4 controls
    }

    return 5; // Very strong reduction → 5 controls
}

// ---------------------------------------------------------------------------
// Internal taxonomy data
// ---------------------------------------------------------------------------

/** @return array<int, list<array<string, mixed>>> */
function ce_taxonomy_all(): array
{
    return [

        // ── 1. Quản lý truy cập ─────────────────────────────────────────────
        CE_TAXONOMY_CAT_ACCESS => [
            [
                'name'         => 'Chính sách kiểm soát truy cập',
                'description'  => 'Ban hành và duy trì chính sách kiểm soát truy cập dựa trên nguyên tắc đặc quyền tối thiểu (least-privilege), phân loại người dùng và mức độ nhạy cảm của hệ thống.',
                'class_id'     => 2,  // Tổ chức/vận hành
                'phase_id'     => 2,  // Chính sách
                'control_type' => 'preventive',
                'de_profile'   => ['center' => 0.40, 'lo' => 0.30, 'hi' => 0.50],
                'weight'       => 1.5,
            ],
            [
                'name'         => 'Xác thực đa yếu tố (MFA)',
                'description'  => 'Triển khai xác thực đa yếu tố bắt buộc cho tất cả tài khoản có đặc quyền và các hệ thống quan trọng, giảm thiểu rủi ro đánh cắp thông tin xác thực.',
                'class_id'     => 1,  // Công nghệ
                'phase_id'     => 3,  // Kỹ thuật
                'control_type' => 'preventive',
                'de_profile'   => ['center' => 0.35, 'lo' => 0.25, 'hi' => 0.50],
                'weight'       => 1.3,
            ],
            [
                'name'         => 'Rà soát định kỳ quyền truy cập',
                'description'  => 'Thực hiện rà soát và xác nhận quyền truy cập định kỳ (tối thiểu mỗi quý) cho tất cả tài khoản người dùng, đặc biệt tài khoản đặc quyền và tài khoản dịch vụ.',
                'class_id'     => 2,  // Tổ chức
                'phase_id'     => 2,  // Quy trình
                'control_type' => 'detective',
                'de_profile'   => ['center' => 0.20, 'lo' => 0.10, 'hi' => 0.30],
                'weight'       => 1.0,
            ],
            [
                'name'         => 'Ghi nhật ký và giám sát truy cập',
                'description'  => 'Ghi lại toàn bộ hoạt động truy cập vào hệ thống quan trọng, cảnh báo tức thời khi phát hiện truy cập bất thường hoặc vi phạm ngưỡng.',
                'class_id'     => 1,  // Công nghệ
                'phase_id'     => 3,  // Kỹ thuật
                'control_type' => 'detective',
                'de_profile'   => ['center' => 0.12, 'lo' => 0.05, 'hi' => 0.20],
                'weight'       => 0.8,
            ],
            [
                'name'         => 'Quy trình cấp thu hồi tài khoản',
                'description'  => 'Chuẩn hóa quy trình cấp phát, thay đổi và thu hồi tài khoản truy cập khi nhân sự gia nhập, luân chuyển và nghỉ việc, tích hợp với hệ thống HR.',
                'class_id'     => 2,  // Tổ chức
                'phase_id'     => 2,  // Quy trình
                'control_type' => 'preventive',
                'de_profile'   => ['center' => 0.30, 'lo' => 0.20, 'hi' => 0.40],
                'weight'       => 1.2,
            ],
        ],

        // ── 2. Khả năng phục hồi hệ thống ─────────────────────────────────
        CE_TAXONOMY_CAT_RESILIENCE => [
            [
                'name'         => 'Quy trình sao lưu và phục hồi dữ liệu',
                'description'  => 'Thiết lập và duy trì quy trình sao lưu tự động với kiểm thử phục hồi định kỳ, đảm bảo RPO và RTO theo yêu cầu kinh doanh.',
                'class_id'     => 2,
                'phase_id'     => 2,
                'control_type' => 'preventive',
                'de_profile'   => ['center' => 0.40, 'lo' => 0.30, 'hi' => 0.55],
                'weight'       => 1.5,
            ],
            [
                'name'         => 'Kiểm tra phục hồi thảm họa (DR Test)',
                'description'  => 'Thực hiện kiểm tra phục hồi thảm họa định kỳ (ít nhất mỗi năm một lần) để xác nhận khả năng phục hồi hệ thống đáp ứng RTO/RPO đã cam kết.',
                'class_id'     => 2,
                'phase_id'     => 2,
                'control_type' => 'detective',
                'de_profile'   => ['center' => 0.18, 'lo' => 0.10, 'hi' => 0.28],
                'weight'       => 1.0,
            ],
            [
                'name'         => 'Giám sát tính sẵn sàng và hiệu suất hệ thống',
                'description'  => 'Triển khai hệ thống giám sát liên tục dung lượng, tải và tính sẵn sàng của cơ sở hạ tầng; cảnh báo sớm khi tiệm cận ngưỡng giới hạn.',
                'class_id'     => 1,
                'phase_id'     => 3,
                'control_type' => 'detective',
                'de_profile'   => ['center' => 0.12, 'lo' => 0.05, 'hi' => 0.20],
                'weight'       => 0.9,
            ],
            [
                'name'         => 'Cấu hình dự phòng và phân cụm (HA/Cluster)',
                'description'  => 'Triển khai kiến trúc dự phòng nóng (hot standby) hoặc phân cụm cho các hệ thống quan trọng, đảm bảo không có điểm lỗi đơn (SPOF).',
                'class_id'     => 1,
                'phase_id'     => 3,
                'control_type' => 'preventive',
                'de_profile'   => ['center' => 0.45, 'lo' => 0.35, 'hi' => 0.60],
                'weight'       => 1.4,
            ],
            [
                'name'         => 'Kế hoạch liên tục hoạt động (BCP)',
                'description'  => 'Xây dựng, duy trì và diễn tập kế hoạch liên tục hoạt động kinh doanh, bao gồm các kịch bản sự cố nghiêm trọng và quy trình leo thang.',
                'class_id'     => 2,
                'phase_id'     => 2,
                'control_type' => 'corrective',
                'de_profile'   => ['center' => 0.30, 'lo' => 0.20, 'hi' => 0.40],
                'weight'       => 1.1,
            ],
        ],

        // ── 3. Monitoring ───────────────────────────────────────────────────
        CE_TAXONOMY_CAT_MONITORING => [
            [
                'name'         => 'Giám sát bảo mật liên tục (SIEM)',
                'description'  => 'Triển khai nền tảng SIEM tập trung hoá log và phân tích sự kiện bảo mật theo thời gian thực, tương quan đa nguồn để phát hiện mối đe dọa.',
                'class_id'     => 1,
                'phase_id'     => 3,
                'control_type' => 'detective',
                'de_profile'   => ['center' => 0.30, 'lo' => 0.20, 'hi' => 0.40],
                'weight'       => 1.5,
            ],
            [
                'name'         => 'Cảnh báo và phản hồi sự cố bảo mật (SOC)',
                'description'  => 'Vận hành trung tâm điều hành bảo mật (SOC) với quy trình phân loại, cảnh báo và phản hồi sự cố theo cấp độ nghiêm trọng và SLA đã định nghĩa.',
                'class_id'     => 2,
                'phase_id'     => 2,
                'control_type' => 'detective',
                'de_profile'   => ['center' => 0.20, 'lo' => 0.10, 'hi' => 0.30],
                'weight'       => 1.3,
            ],
            [
                'name'         => 'Đánh giá định kỳ nhật ký hệ thống',
                'description'  => 'Thực hiện rà soát định kỳ nhật ký truy cập, thay đổi cấu hình và sự kiện hệ thống để phát hiện hoạt động bất thường hoặc vi phạm chính sách.',
                'class_id'     => 2,
                'phase_id'     => 2,
                'control_type' => 'detective',
                'de_profile'   => ['center' => 0.15, 'lo' => 0.08, 'hi' => 0.25],
                'weight'       => 1.0,
            ],
            [
                'name'         => 'Chỉ số hiệu suất bảo mật (KPI/KRI)',
                'description'  => 'Xây dựng và theo dõi bộ chỉ số KPI và KRI bảo mật, báo cáo định kỳ lên ban lãnh đạo và cảnh báo khi vượt ngưỡng rủi ro chấp nhận được.',
                'class_id'     => 2,
                'phase_id'     => 2,
                'control_type' => 'detective',
                'de_profile'   => ['center' => 0.25, 'lo' => 0.15, 'hi' => 0.35],
                'weight'       => 0.8,
            ],
        ],

        // ── 4. An ninh vật lý ───────────────────────────────────────────────
        CE_TAXONOMY_CAT_PHYSICAL => [
            [
                'name'         => 'Kiểm soát ra vào vật lý (thẻ từ, biometrics)',
                'description'  => 'Triển khai hệ thống kiểm soát ra vào vật lý bằng thẻ từ hoặc sinh trắc học tại các khu vực quan trọng, phân vùng bảo mật theo mức độ nhạy cảm.',
                'class_id'     => 3,  // Vật lý
                'phase_id'     => 1,  // Vật lý
                'control_type' => 'preventive',
                'de_profile'   => ['center' => 0.50, 'lo' => 0.40, 'hi' => 0.65],
                'weight'       => 1.6,
            ],
            [
                'name'         => 'Hệ thống camera giám sát (CCTV)',
                'description'  => 'Lắp đặt và vận hành hệ thống camera giám sát 24/7 tại các khu vực quan trọng, lưu trữ hình ảnh theo quy định, tích hợp cảnh báo khi phát hiện chuyển động bất thường.',
                'class_id'     => 3,
                'phase_id'     => 1,
                'control_type' => 'detective',
                'de_profile'   => ['center' => 0.20, 'lo' => 0.12, 'hi' => 0.30],
                'weight'       => 1.1,
            ],
            [
                'name'         => 'Quy trình quản lý khách và nhà thầu',
                'description'  => 'Chuẩn hoá quy trình tiếp nhận, đăng ký và giám sát khách và nhà thầu vào khu vực bảo mật, bao gồm NDA và đăng ký thiết bị mang vào.',
                'class_id'     => 2,
                'phase_id'     => 2,
                'control_type' => 'preventive',
                'de_profile'   => ['center' => 0.30, 'lo' => 0.20, 'hi' => 0.40],
                'weight'       => 1.0,
            ],
            [
                'name'         => 'Bảo vệ thiết bị và phương tiện vật lý',
                'description'  => 'Quy định bảo quản và xử lý thiết bị lưu trữ, laptop, máy chủ; bao gồm mã hoá ổ đĩa, khoá vật lý và quy trình hủy thiết bị an toàn.',
                'class_id'     => 3,
                'phase_id'     => 1,
                'control_type' => 'preventive',
                'de_profile'   => ['center' => 0.35, 'lo' => 0.25, 'hi' => 0.48],
                'weight'       => 1.0,
            ],
        ],

        // ── 5. Chính sách và thủ tục ────────────────────────────────────────
        CE_TAXONOMY_CAT_POLICY => [
            [
                'name'         => 'Hệ thống văn bản chính sách ATTT',
                'description'  => 'Ban hành, cập nhật và phổ biến hệ thống chính sách, quy định, quy trình ATTT đầy đủ; rà soát ít nhất mỗi năm và sau mỗi sự cố nghiêm trọng.',
                'class_id'     => 2,
                'phase_id'     => 2,
                'control_type' => 'preventive',
                'de_profile'   => ['center' => 0.45, 'lo' => 0.35, 'hi' => 0.58],
                'weight'       => 1.5,
            ],
            [
                'name'         => 'Chương trình đào tạo nhận thức ATTT',
                'description'  => 'Triển khai chương trình đào tạo nhận thức ATTT bắt buộc hàng năm cho toàn bộ nhân sự, bao gồm kiểm tra đánh giá và đào tạo chuyên sâu cho nhóm rủi ro cao.',
                'class_id'     => 4,  // Con người
                'phase_id'     => 2,
                'control_type' => 'preventive',
                'de_profile'   => ['center' => 0.20, 'lo' => 0.10, 'hi' => 0.30],
                'weight'       => 1.3,
            ],
            [
                'name'         => 'Kiểm tra tuân thủ và đánh giá nội bộ',
                'description'  => 'Thực hiện kiểm tra tuân thủ chính sách ATTT định kỳ thông qua đánh giá nội bộ, bao gồm theo dõi cải thiện và cập nhật trạng thái phát hiện.',
                'class_id'     => 2,
                'phase_id'     => 2,
                'control_type' => 'detective',
                'de_profile'   => ['center' => 0.18, 'lo' => 0.10, 'hi' => 0.28],
                'weight'       => 1.0,
            ],
            [
                'name'         => 'Quy trình quản lý ngoại lệ và vi phạm',
                'description'  => 'Định nghĩa và triển khai quy trình ghi nhận, phê duyệt và theo dõi các ngoại lệ chính sách ATTT, đảm bảo kiểm soát rủi ro còn lại.',
                'class_id'     => 2,
                'phase_id'     => 2,
                'control_type' => 'detective',
                'de_profile'   => ['center' => 0.25, 'lo' => 0.15, 'hi' => 0.35],
                'weight'       => 0.9,
            ],
            [
                'name'         => 'Chương trình mô phỏng tấn công lừa đảo (Phishing Simulation)',
                'description'  => 'Thực hiện các bài kiểm tra mô phỏng tấn công lừa đảo định kỳ cho nhân sự, kết hợp đào tạo tức thời cho người thất bại và theo dõi xu hướng cải thiện.',
                'class_id'     => 4,
                'phase_id'     => 2,
                'control_type' => 'detective',
                'de_profile'   => ['center' => 0.10, 'lo' => 0.05, 'hi' => 0.18],
                'weight'       => 0.8,
            ],
        ],

        // ── 6. Quản lý dữ liệu nhạy cảm ────────────────────────────────────
        CE_TAXONOMY_CAT_DATA => [
            [
                'name'         => 'Phân loại và gán nhãn dữ liệu',
                'description'  => 'Triển khai khung phân loại dữ liệu theo mức độ nhạy cảm (Công khai / Nội bộ / Bảo mật / Tối mật) và gán nhãn tự động/thủ công cho dữ liệu có cấu trúc và phi cấu trúc.',
                'class_id'     => 2,
                'phase_id'     => 2,
                'control_type' => 'preventive',
                'de_profile'   => ['center' => 0.42, 'lo' => 0.32, 'hi' => 0.55],
                'weight'       => 1.5,
            ],
            [
                'name'         => 'Mã hoá dữ liệu nhạy cảm (at-rest & in-transit)',
                'description'  => 'Bắt buộc mã hoá dữ liệu nhạy cảm khi lưu trữ và truyền tải, sử dụng thuật toán đạt chuẩn (AES-256, TLS 1.2+), quản lý khoá an toàn.',
                'class_id'     => 1,
                'phase_id'     => 3,
                'control_type' => 'preventive',
                'de_profile'   => ['center' => 0.40, 'lo' => 0.30, 'hi' => 0.55],
                'weight'       => 1.4,
            ],
            [
                'name'         => 'Giám sát và ngăn chặn thất thoát dữ liệu (DLP)',
                'description'  => 'Triển khai giải pháp DLP giám sát luồng dữ liệu qua email, thiết bị ngoại vi và web; tự động chặn hoặc cảnh báo khi phát hiện dữ liệu nhạy cảm.',
                'class_id'     => 1,
                'phase_id'     => 3,
                'control_type' => 'detective',
                'de_profile'   => ['center' => 0.22, 'lo' => 0.12, 'hi' => 0.32],
                'weight'       => 1.2,
            ],
            [
                'name'         => 'Kiểm soát quyền truy cập dữ liệu theo vai trò (RBAC)',
                'description'  => 'Áp dụng kiểm soát truy cập dữ liệu dựa trên vai trò (RBAC), đảm bảo người dùng chỉ truy cập dữ liệu cần thiết cho nhiệm vụ, rà soát định kỳ.',
                'class_id'     => 1,
                'phase_id'     => 3,
                'control_type' => 'preventive',
                'de_profile'   => ['center' => 0.35, 'lo' => 0.25, 'hi' => 0.48],
                'weight'       => 1.3,
            ],
            [
                'name'         => 'Quy trình xử lý và tiêu huỷ dữ liệu an toàn',
                'description'  => 'Ban hành quy trình xử lý và tiêu huỷ an toàn dữ liệu và thiết bị lưu trữ khi hết vòng đời sử dụng, đảm bảo không thể khôi phục.',
                'class_id'     => 2,
                'phase_id'     => 2,
                'control_type' => 'preventive',
                'de_profile'   => ['center' => 0.35, 'lo' => 0.25, 'hi' => 0.45],
                'weight'       => 0.9,
            ],
        ],

        // ── 7. Quản lý điểm yếu kỹ thuật ───────────────────────────────────
        CE_TAXONOMY_CAT_VULN => [
            [
                'name'         => 'Quy trình quản lý vá lỗi (Patch Management)',
                'description'  => 'Triển khai quy trình quản lý vá lỗi có định nghĩa SLA theo mức độ nghiêm trọng (Critical: 48h, High: 7 ngày), tự động hoá kiểm kê và triển khai patch.',
                'class_id'     => 1,
                'phase_id'     => 3,
                'control_type' => 'preventive',
                'de_profile'   => ['center' => 0.40, 'lo' => 0.30, 'hi' => 0.55],
                'weight'       => 1.6,
            ],
            [
                'name'         => 'Quét lỗ hổng bảo mật định kỳ (Vulnerability Scanning)',
                'description'  => 'Thực hiện quét lỗ hổng tự động định kỳ (ít nhất hàng tuần) trên toàn bộ hạ tầng, phân loại và phân công xử lý theo mức độ ưu tiên.',
                'class_id'     => 1,
                'phase_id'     => 3,
                'control_type' => 'detective',
                'de_profile'   => ['center' => 0.18, 'lo' => 0.10, 'hi' => 0.28],
                'weight'       => 1.2,
            ],
            [
                'name'         => 'Kiểm thử xâm nhập định kỳ (Penetration Testing)',
                'description'  => 'Thực hiện kiểm thử xâm nhập (pentest) ít nhất hàng năm do bên độc lập thực hiện, bao gồm black-box và white-box, theo dõi kết quả và cải thiện.',
                'class_id'     => 1,
                'phase_id'     => 3,
                'control_type' => 'detective',
                'de_profile'   => ['center' => 0.12, 'lo' => 0.06, 'hi' => 0.20],
                'weight'       => 1.0,
            ],
            [
                'name'         => 'Quản lý cấu hình và hardening hệ thống',
                'description'  => 'Áp dụng baseline bảo mật (CIS Benchmarks) cho tất cả hệ thống, tự động hoá kiểm tra cấu hình và phát hiện cấu hình không tuân thủ.',
                'class_id'     => 1,
                'phase_id'     => 3,
                'control_type' => 'preventive',
                'de_profile'   => ['center' => 0.38, 'lo' => 0.28, 'hi' => 0.50],
                'weight'       => 1.3,
            ],
            [
                'name'         => 'Quản lý rủi ro phần mềm mã nguồn mở (SCA)',
                'description'  => 'Tích hợp phân tích thành phần phần mềm (SCA) trong pipeline CI/CD, phát hiện và cảnh báo thư viện mã nguồn mở có lỗ hổng đã biết.',
                'class_id'     => 1,
                'phase_id'     => 3,
                'control_type' => 'detective',
                'de_profile'   => ['center' => 0.15, 'lo' => 0.08, 'hi' => 0.25],
                'weight'       => 0.9,
            ],
        ],

        // ── 8. Quản lý bên thứ 3 ───────────────────────────────────────────
        CE_TAXONOMY_CAT_VENDOR => [
            [
                'name'         => 'Thẩm định bảo mật nhà cung cấp (Vendor Due Diligence)',
                'description'  => 'Thực hiện đánh giá bảo mật bắt buộc (bảng hỏi, chứng nhận, kiểm tra hiện trường) trước khi lựa chọn nhà cung cấp mới có tiếp cận dữ liệu nhạy cảm.',
                'class_id'     => 2,
                'phase_id'     => 2,
                'control_type' => 'preventive',
                'de_profile'   => ['center' => 0.45, 'lo' => 0.35, 'hi' => 0.58],
                'weight'       => 1.6,
            ],
            [
                'name'         => 'Điều khoản bảo mật và mật mã trong hợp đồng',
                'description'  => 'Tích hợp điều khoản bảo mật bắt buộc vào hợp đồng với nhà cung cấp, bao gồm quyền kiểm toán, thông báo vi phạm, bảo mật dữ liệu và tiêu chuẩn kỹ thuật.',
                'class_id'     => 2,
                'phase_id'     => 4,  // Pháp lý/hợp đồng
                'control_type' => 'preventive',
                'de_profile'   => ['center' => 0.42, 'lo' => 0.32, 'hi' => 0.55],
                'weight'       => 1.3,
            ],
            [
                'name'         => 'Đánh giá định kỳ rủi ro nhà cung cấp',
                'description'  => 'Thực hiện đánh giá rủi ro nhà cung cấp định kỳ (ít nhất mỗi năm), phân hạng rủi ro nhà cung cấp và lập kế hoạch khắc phục phát hiện.',
                'class_id'     => 2,
                'phase_id'     => 2,
                'control_type' => 'detective',
                'de_profile'   => ['center' => 0.20, 'lo' => 0.12, 'hi' => 0.30],
                'weight'       => 1.1,
            ],
            [
                'name'         => 'Giám sát tuân thủ SLA và KPI nhà cung cấp',
                'description'  => 'Theo dõi và báo cáo định kỳ mức độ tuân thủ SLA của nhà cung cấp; leo thang và áp dụng chế tài khi vi phạm ảnh hưởng đến rủi ro ATTT.',
                'class_id'     => 2,
                'phase_id'     => 2,
                'control_type' => 'detective',
                'de_profile'   => ['center' => 0.15, 'lo' => 0.08, 'hi' => 0.25],
                'weight'       => 0.9,
            ],
            [
                'name'         => 'Kiểm soát truy cập từ xa của nhà cung cấp',
                'description'  => 'Quản lý và giám sát chặt chẽ truy cập từ xa của nhà cung cấp bằng tài khoản chuyên biệt, MFA, session recording và phê duyệt từng phiên làm việc.',
                'class_id'     => 1,
                'phase_id'     => 3,
                'control_type' => 'preventive',
                'de_profile'   => ['center' => 0.35, 'lo' => 0.25, 'hi' => 0.48],
                'weight'       => 1.2,
            ],
        ],
    ];
}

/**
 * Default controls for risks with unknown/unmatched categories.
 *
 * @return list<array<string, mixed>>
 */
function ce_taxonomy_default(): array
{
    return [
        [
            'name'         => 'Đánh giá và xử lý rủi ro định kỳ',
            'description'  => 'Thực hiện quy trình đánh giá, theo dõi và xử lý rủi ro định kỳ thông qua hội đồng quản lý rủi ro, đảm bảo biện pháp giảm thiểu được cập nhật và hiệu quả.',
            'class_id'     => 2,
            'phase_id'     => 2,
            'control_type' => 'detective',
            'de_profile'   => ['center' => 0.25, 'lo' => 0.15, 'hi' => 0.35],
            'weight'       => 1.2,
        ],
        [
            'name'         => 'Kiểm soát quy trình vận hành tiêu chuẩn (SOP)',
            'description'  => 'Ban hành và duy trì tài liệu quy trình vận hành tiêu chuẩn (SOP) cho các hoạt động quan trọng, kiểm tra tuân thủ định kỳ.',
            'class_id'     => 2,
            'phase_id'     => 2,
            'control_type' => 'preventive',
            'de_profile'   => ['center' => 0.35, 'lo' => 0.25, 'hi' => 0.48],
            'weight'       => 1.0,
        ],
        [
            'name'         => 'Phân tách nhiệm vụ và kiểm soát song hành',
            'description'  => 'Áp dụng nguyên tắc phân tách nhiệm vụ (SoD) trong các quy trình quan trọng; yêu cầu phê duyệt từ hai cá nhân độc lập trước khi thực hiện thay đổi có rủi ro cao.',
            'class_id'     => 2,
            'phase_id'     => 2,
            'control_type' => 'preventive',
            'de_profile'   => ['center' => 0.38, 'lo' => 0.28, 'hi' => 0.50],
            'weight'       => 1.1,
        ],
        [
            'name'         => 'Quy trình quản lý sự cố và leo thang',
            'description'  => 'Định nghĩa và triển khai quy trình phát hiện, báo cáo, xử lý và leo thang sự cố với SLA rõ ràng theo mức độ nghiêm trọng, bao gồm phân tích nguyên nhân gốc rễ.',
            'class_id'     => 2,
            'phase_id'     => 2,
            'control_type' => 'corrective',
            'de_profile'   => ['center' => 0.22, 'lo' => 0.12, 'hi' => 0.32],
            'weight'       => 0.9,
        ],
        [
            'name'         => 'Ghi nhật ký, kiểm toán và giám sát hoạt động',
            'description'  => 'Bật ghi nhật ký đầy đủ cho các hệ thống và quy trình quan trọng; thực hiện rà soát kiểm toán định kỳ để phát hiện bất thường và vi phạm.',
            'class_id'     => 1,
            'phase_id'     => 3,
            'control_type' => 'detective',
            'de_profile'   => ['center' => 0.15, 'lo' => 0.08, 'hi' => 0.25],
            'weight'       => 0.8,
        ],
    ];
}
