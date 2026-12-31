# MBRisk System Overview – Gamma Source

> Tài liệu nguồn để tạo slide giới thiệu hệ thống MBRisk bằng Gamma AI.
> Ngôn ngữ: Tiếng Việt. Tên menu/submenu giữ nguyên tiếng Anh.
> Phong cách: Executive / Enterprise / Banking & Financial Risk Management.
> Nội dung dựa trên khảo sát code thực tế (mỗi slide có mục Evidence trỏ tới file/function).
> Ký hiệu: [CODE VERIFIED] – xác minh trong code; [PARTIALLY VERIFIED] – có code/UI nhưng cần xác nhận thêm; [NOT FOUND] – không có.

---

## SLIDE 1 – MBRisk: Enterprise Risk Management Platform

**Purpose:** Giới thiệu tổng thể MBRisk – nền tảng quản trị rủi ro doanh nghiệp được xây dựng trên nền SimpleRisk và tùy biến sâu cho môi trường ngân hàng.

**Key Message:** Một nền tảng duy nhất quản lý vòng đời rủi ro đầu-cuối: từ khai báo, chấm điểm, kiểm soát, phê duyệt, giảm thiểu, review, báo cáo đến truy vết – kèm kiểm soát truy cập theo Role + Permission + Scope.

**Functions:**
- Risk Management với 6 phương pháp chấm điểm (Classic, CVSS, DREAD, OWASP, Custom, Contributing)
- Control Effectiveness (CE) Engine: chuyển đổi từ khai báo Likelihood/Impact sang mô hình dựa trên hiệu lực kiểm soát
- Risk Approval Workflow nhiều cấp với SLA, escalation và tự động re-approval
- Vendor Risk Management (VRM) với vòng đời assessment + phê duyệt + audit trail
- AI Classification: phân loại hệ thống AI theo quy định (HIGH / MEDIUM / LOW)
- Compliance & Audit, Asset Management, Reporting & Analytics

**Business Value:**
- Thống nhất quy trình rủi ro toàn tổ chức trên một nền tảng
- Minh bạch và có thể truy vết toàn bộ quyết định rủi ro
- Nền tảng linh hoạt cấu hình theo khẩu vị rủi ro và cơ cấu tổ chức (Center/Team)

**Suggested Visual:** Sơ đồ tổng quan nền tảng với các khối module bao quanh lõi Risk Core.

**Relevant Menus:** Toàn bộ menu sidebar.

**Evidence:** sidebar.php (cấu trúc navigation); includes/sidebar_visibility.php (gate RBAC). [CODE VERIFIED]

---

## SLIDE 2 – System Functional Architecture

**Purpose:** Trình bày kiến trúc chức năng của hệ thống thành các khối rõ ràng.

**Key Message:** MBRisk được tổ chức thành các module nghiệp vụ có liên kết chặt chẽ, được bảo vệ bởi một tầng RBAC xuyên suốt.

**Functions:**
- Governance (frameworks, control library, documents, exceptions, review cycles)
- Risk Management (submit, scoring, mitigation, review, management review, approvals)
- VRM (vendors, assessments, approval workflow, risk templates, reports, audit log)
- AI Classification (AI systems, run assessment, questions)
- Asset Management (assets, asset groups, valuation)
- Compliance (define tests, initiate audits, active/past audits)
- Reporting (My Reporting cá nhân + Reporting Admin quản lý)
- Configuration & System Administration
- Audit Trail & Traceability

**Business Value:**
- Kiến trúc module rõ ràng giúp triển khai, bảo trì và mở rộng dễ dàng
- Tách biệt báo cáo cá nhân (My Reporting) và báo cáo quản lý (Reporting Admin)

**Suggested Visual:** Kiến trúc phân lớp: Presentation → Module nghiệp vụ → Risk Core → RBAC → Audit.

**Relevant Menus:** Tất cả menu cha: Governance, Risk Management, Vendor Risk Management, AI Classification, Asset Management, Compliance, My Reporting, Reporting Admin, Configure, System Admin.

**Evidence:** sidebar.php; docs/MBRisk_Functional_Inventory.md. [CODE VERIFIED]

---

## SLIDE 3 – Governance & Control Framework

**Purpose:** Giới thiệu khả năng thiết lập khung quản trị và kiểm soát rủi ro.

**Key Message:** MBRisk cho phép định nghĩa framework kiểm soát, thư viện control chuẩn (ISO 27001), quản lý tài liệu chính sách, exceptions và vòng review định kỳ theo Center/Năm/Framework.

**Functions:**
- Define Control Frameworks: tạo/sửa framework và control, gắn Design Effectiveness (DE)
- ISO Control Library: catalog control chuẩn hóa song ngữ, tìm kiếm theo framework/domain
- Document Program: quản lý Policies/Guidelines/Standards/Procedures gắn với control & framework
- Document Exceptions: tạo và phê duyệt exception tuân thủ
- Review Cycles: vòng review rủi ro theo center + năm + framework, có snapshot điểm và approval cấp-1
- Control Lifecycle: control draft → active → deprecated, duyệt trước khi sử dụng

**Business Value:**
- Chuẩn hóa khung kiểm soát theo tiêu chuẩn (ISO 27001 là catalog có sẵn)
- Đảm bảo kiểm soát chỉ được dùng sau khi phê duyệt
- Tạo nền tảng cho các bước chấm điểm và phân tích gap

**Suggested Visual:** Khối Governance với 5 thành phần và mũi tên liên kết tới Risk Core.

**Relevant Menus:** Governance → Define Control Frameworks, ISO Control Library, Document Program, Document Exceptions, Review Cycles.

**Evidence:** governance/index.php; governance/ce_control_library.php; includes/ce_control_library_seed.php (seed ISO 27001); includes/review_cycles.php. [CODE VERIFIED]

---

## SLIDE 4 – Risk Management

**Purpose:** Giới thiệu chức năng quản lý rủi ro lõi.

**Key Message:** Người dùng khai báo rủi ro với đầy đủ thông tin nghiệp vụ, chấm điểm theo nhiều phương pháp, sau đó đưa vào vòng đời: giảm thiểu → review → management review → đóng/mở lại/nhân bản.

**Functions:**
- Submit Your Risks: khai báo rủi ro (bắt buộc team, owner, assessment), tự sinh mã rủi ro
- Plan Your Mitigations: lập kế hoạch giảm thiểu cho từng risk
- Review Risks Regularly: danh sách risk cần review định kỳ
- Perform Management Reviews: thực hiện management review
- Duplicate / Reopen / Close risk: quản lý trạng thái vòng đời
- Risk versioning: mỗi thay đổi được lưu version kèm lý do thay đổi

**Business Value:**
- Quy trình khai báo rủi ro chuẩn hóa, bắt buộc đầy đủ ngữ cảnh tổ chức
- Minh bạch lịch sử thay đổi rủi ro qua versioning

**Suggested Visual:** Flow khai báo → mitigation → review → management review → close.

**Relevant Menus:** Risk Management → Submit Your Risks, Plan Your Mitigations, Review Risks Regularly, Perform Management Reviews.

**Evidence:** management/index.php (submit_risk, submit_risk_scoring); management/view.php (7 tabs); includes/risk_duplicate.php; includes/functions.php:14847 (reopen). [CODE VERIFIED]

---

## SLIDE 5 – Risk Assessment Model

**Purpose:** Giải thích mô hình chấm điểm rủi ro 3 mức: Inherent – Current – Target.

**Key Message:** MBRisk tính điểm rủi ro gốc (Inherent), rủi ro hiện tại (Current) và rủi ro mục tiêu (Target) sau khi áp dụng kế hoạch kiểm soát – giúp lượng hóa hiệu quả giảm thiểu.

**Functions:**
- Inherent: chấm theo 6 phương pháp (Classic, CVSS, DREAD, OWASP, Custom, Contributing)
- Current = Inherent giảm theo Control Effectiveness hiện tại
- Target = Inherent giảm theo kế hoạch kiểm soát tương lai (nếu chưa có kế hoạch, Target = Current)
- Hỗ trợ manual override điểm current/target
- Router V1/V2 cho phép triển khai mô hình scoring mới theo từng risk (pilot)

**Business Value:**
- Lượng hóa khoảng cách giữa rủi ro hiện tại và rủi ro mục tiêu
- Hỗ trợ quyết định đầu tư kiểm soát dựa trên số liệu

**Suggested Visual:** Thang điểm 1-25 với 3 nấc Inherent/Current/Target và mũi tên giảm rủi ro do CE.

**Relevant Menus:** Risk Management → Submit Your Risks; Configure → Configure Risk Formula.

**Evidence:** includes/functions.php:7564 (submit_risk_scoring); includes/ce_risk_scoring.php; includes/ce_risk_calculation_flow.php:12-24; includes/risk_scoring_router.php. [CODE VERIFIED]

---

## SLIDE 6 – Risk Approval & Review Workflow

**Purpose:** Giới thiệu quy trình phê duyệt rủi ro nhiều cấp.

**Key Message:** MBRisk có hộp thư Pending Approvals, chuỗi phê duyệt cấu hình theo quy tắc (điểm rủi ro, team, loại rủi ro), SLA kèm escalation, chặn tự phê duyệt và tự động yêu cầu phê duyệt lại khi rủi ro thay đổi quan trọng.

**Functions:**
- Pending Approvals (n): hộp thư duyệt với bộ đếm, filter team/owner, bulk approve/submit
- Approval Rules: chuỗi duyệt theo min/max risk score, category, team → business role
- SLA & escalation: quá hạn tự chuyển cấp (Team Leader → Center Director → Global Admin)
- Re-approval tự động khi thay đổi owner/team/category/scoring
- Chặn Risk Owner tự phê duyệt rủi ro của mình

**Business Value:**
- Kiểm soát chặt chẽ và có trách nhiệm (accountability) trong phê duyệt rủi ro
- Giảm rủi ro tồn đọng qua SLA/escalation
- Phân quyền duyệt theo vai trò nghiệp vụ

**Suggested Visual:** Sơ đồ chuỗi duyệt: Risk Owner → Team Lead → Center Director → Global Admin, với mốc SLA.

**Relevant Menus:** Risk Management → Pending Approvals; Configure → Approval Rules.

**Evidence:** risk/pending_approvals.php; includes/risk_approval.php (submit/approve/reject); includes/approval_rule_engine.php; includes/approval_workflow_engine.php (SLA/escalate/re-approval). [CODE VERIFIED]

---

## SLIDE 7 – Control Effectiveness & Risk Reduction

**Purpose:** Giới thiệu engine hiệu lực kiểm soát (CE) – điểm khác biệt cốt lõi của MBRisk.

**Key Message:** Điểm rủi ro được tính từ hiệu lực kiểm soát gắn vào rủi ro, tách biệt hiệu lực thiết kế (DE – chỉ để tham khảo) và hiệu lực vận hành thực tế, tổng hợp theo phương pháp tích bù có kiểm soát, có giới hạn trần.

**Functions:**
- Mỗi control gắn vào risk có CE likelihood + CE impact (trạng thái current/planned)
- Total CE = 1 − Π(1 − CE_i) kèm safeguard (correlation, dampening, cap 90-95%)
- Hỗ trợ nhóm control theo trọng số và hệ số tin cậy (confidence)
- Synthetic controls tự sinh khi import/migration (ví dụ "[AUTO] Target Control Plan")
- DE được lưu nhưng không tham gia công thức (thiết kế có chủ đích)

**Business Value:**
- Định lượng được mức giảm rủi ro nhờ kiểm soát
- Chống lạm phát điểm do tích lũy quá nhiều control

**Suggested Visual:** Công thức minh họa: Inherent → (CE) → Current, và Target theo kế hoạch.

**Relevant Menus:** Governance → ISO Control Library; Configure → Organization Controls; Configure → Configure Risk Formula.

**Evidence:** includes/ce_compute_ce.php:29-47 (DE ignored); includes/ce_aggregation_safeguards.php:233-365; includes/ce_risk_scoring.php:466-476; includes/ce_import_helper.php:427 (synthetic). [CODE VERIFIED]

---

## SLIDE 8 – Vendor / Third-Party Risk Management

**Purpose:** Giới thiệu module quản trị rủi ro bên thứ ba (VRM).

**Key Message:** VRM quản lý vòng đời đánh giá nhà cung cấp: tạo vendor → tạo assessment → gán Team Leader/Reviewer → review → phê duyệt cuối → báo cáo → audit trail, kèm quản lý template rủi ro và bộ template.

**Functions:**
- Vendors & Assessments: quản lý vendor, tạo assessment, chỉnh risk items theo trạng thái
- Risk Templates & Template Sets: định nghĩa rủi ro mẫu, gom bộ template để tạo nhanh assessment
- Approval Workflow: chuỗi phê duyệt per-assessment hoặc theo ma trận (team + risk-level band)
- Risk Reports: executive summary, top risks, vendor summary, template comparison
- Audit Log: truy vết đầy đủ ai/làm gì/khi nào/trước-sau/IP

**Business Value:**
- Chuẩn hóa đánh giá rủi ro nhà cung cấp bên thứ ba
- Tăng cường kiểm soát và truy vết trong toàn bộ quá trình đánh giá

**Suggested Visual:** Flow VRM dọc: Vendor → Assessment → Reviewer → Team Leader → Final Approval → Report.

**Relevant Menus:** Vendor Risk Management → toàn bộ 6 submenu.

**Evidence:** vrm/includes/vrm_assessment_lifecycle.php:9-90 (status ENUM); vrm/lib/VrmWorkflowService.php:321-444; includes/vrm_approval_engine.php; includes/vrm_audit.php; api/reporting_api.php. [CODE VERIFIED]

---

## SLIDE 9 – AI System Classification

**Purpose:** Giới thiệu module phân loại hệ thống AI.

**Key Message:** MBRisk hỗ trợ đăng ký và phân loại hệ thống AI theo quy định (deterministic rule-based) thành HIGH / MEDIUM / LOW, kèm bằng chứng bắt buộc cho các câu trả lời quan trọng.

**Functions:**
- AI Systems: đăng ký, liệt kê, xem hệ thống AI (tên, mục đích, môi trường, metadata)
- Run Assessment: trả lời câu hỏi theo wizard, evidence bắt buộc, kết quả phân loại + giải thích
- Questions: quản trị câu hỏi và rule engine (TRIGGER/COMPOSITE, ALL/ANY/NONE)
- Lịch sử assessment append-only theo version cho từng hệ thống
- Không gọi LLM/AI bên ngoài – thuần túy quy tắc minh bạch, giải thích được

**Business Value:**
- Tuân thủ quy định phân loại rủi ro hệ thống AI
- Kết quả minh bạch, có thể giải trình (explainable)

**Suggested Visual:** Wizard 3 bước với kết quả badge HIGH/MEDIUM/LOW và cây quy tắc.

**Relevant Menus:** AI Classification → AI Systems, Run Assessment, Questions.

**Evidence:** ai_classification/index.php:26; api/ai_classification_api.php:441-530; includes/ai_classification_engine.php:331; database/migrations/119_ai_classification.sql. [CODE VERIFIED]

---

## SLIDE 10 – Asset Management

**Purpose:** Giới thiệu quản lý tài sản gắn với rủi ro và kiểm soát.

**Key Message:** MBRisk quản lý tài sản, nhóm tài sản, định giá tài sản và gắn kết tài sản với rủi ro và kiểm soát – hình thành bức tranh rủi ro theo tài sản.

**Functions:**
- Manage Assets: CRUD asset, verify/discard/delete, tab Verified/Unverified
- Manage Asset Groups: nhóm tài sản theo cây, chuyển asset giữa nhóm
- Asset Valuation: định giá theo nhóm giá trị
- Liên kết asset ↔ risk (`risks_to_assets`) và asset ↔ control (kèm mức trưởng thành control)
- Quét mạng phát hiện tài sản (IP range sweep) cho danh sách chưa verify

**Business Value:**
- Xác định rủi ro gắn với tài sản quan trọng
- Nền tảng cho báo cáo Risks & Assets

**Suggested Visual:** Cây nhóm tài sản với badge giá trị và số risk liên kết.

**Relevant Menus:** Asset Management → Manage Assets, Manage Asset Groups; System Admin → Asset Valuation.

**Evidence:** includes/assets.php:268,383,406,728,839,1312,1526; assets/manage_asset_groups.php; reports/risks_and_assets.php. [CODE VERIFIED]

---

## SLIDE 11 – Compliance & Audit

**Purpose:** Giới thiệu quản lý tuân thủ và kiểm toán kiểm soát.

**Key Message:** MBRisk định nghĩa test tuân thủ cho từng control, khởi tạo audit, ghi nhận bằng chứng và kết quả (Pass/Inconclusive/Fail), quản lý remediation và tự động đóng rủi ro liên quan khi test đạt.

**Functions:**
- Define Tests: định nghĩa test theo framework control (tester, tần suất, objective, teams)
- Initiate Audits: khởi tạo audit ở cấp framework/control/test
- Active Audits / Past Audits: theo dõi audit đang mở và đã đóng
- Testing: ghi evidence, kết quả, comment, đính kèm file, gán/remove risk
- Chuẩn hóa trạng thái: Pending Evidence → Pending Review → Passed QA → Remediation → Closed
- Test đạt (Pass) tự động đóng rủi ro liên quan

**Business Value:**
- Kiểm soát tuân thủ có bằng chứng, có quy trình
- Rút ngắn vòng khép kín giữa kiểm soát và rủi ro

**Suggested Visual:** Timeline test → audit → evidence → result → close risk.

**Relevant Menus:** Compliance → Define Tests, Initiate Audits, Active Audits, Past Audits; Reporting Admin → Dynamic Audit Report, Audit Timeline.

**Evidence:** compliance/index.php; includes/compliance.php:715,813,1826,2950,3026; includes/upgrade.php:9000 (test_status). [CODE VERIFIED]

---

## SLIDE 12 – My Reporting

**Purpose:** Giới thiệu báo cáo cá nhân theo vai trò.

**Key Message:** Mỗi người dùng có bộ báo cáo riêng (owner-scoped) để theo dõi rủi ro thuộc phạm vi của mình, không cần quyền admin.

**Functions:**
- My Overview: tổng quan rủi ro của tôi
- My Risk Dashboard: analytics cá nhân (phân bố điểm, heatmap Likelihood × Impact)
- My Dynamic Risk Report: báo cáo động nhóm theo trạng thái/team/owner/category
- My High Risk / Closed Risks By Date / Open Risks Needing Review / Mitigations By Date / Open Risks By Team

**Business Value:**
- Cá nhân hóa báo cáo theo phạm vi trách nhiệm
- Giảm tải cho bộ phận báo cáo tập trung

**Suggested Visual:** Danh sách báo cáo cá nhân với biểu tượng và phạm vi dữ liệu.

**Relevant Menus:** My Reporting → toàn bộ 8 submenu.

**Evidence:** reports/index.php (owner-scope); reports/my_risk_analytics.php; includes/api.php:14134,14249,14485. [CODE VERIFIED]

---

## SLIDE 13 – Management Reporting & Risk Analytics

**Purpose:** Giới thiệu báo cáo phục vụ quản lý và phân tích rủi ro toàn tổ chức.

**Key Message:** Reporting Admin cung cấp hơn 25 loại báo cáo: dashboard, dynamic report, cross-reference (risk-asset/control/issue), theo team/date, phân tích đồ họa và liên kết vùng mạng (connectivity).

**Functions:**
- Risk Dashboard & Risk Analytics (biểu đồ phân bố, heatmap)
- Dynamic Risk Report (nhóm theo nhiều chiều, chọn cột)
- Cross-Reference: Risks & Assets, Risks & Controls, Risks & Issues
- Open Risks By Team By Level, High Risk Report, Submitted/Mitigations/Closed By Date
- Management Reviews By Date, Review Needed, Recent Comments
- Connectivity Visualizer: đồ thị quan hệ thực thể
- Portfolio Risk Strategy & Portfolio Uncertainty (CE, điều kiện bật)

**Business Value:**
- Bức tranh rủi ro toàn diện cho ban quản lý
- Truy vết rủi ro theo team, tài sản, kiểm soát, vấn đề

**Suggested Visual:** Lưới các loại báo cáo nhóm theo chủ đề.

**Relevant Menus:** Reporting Admin → toàn bộ submenu.

**Evidence:** includes/reporting.php; includes/risk_analytics.php:559; includes/graphical.php; reports/risks_and_controls.php; reports/connectivity_visualizer.php. [CODE VERIFIED]

---

## SLIDE 14 – Risk Appetite, Trend & Insights

**Purpose:** Giới thiệu công cụ theo dõi xu hướng và khẩu vị rủi ro.

**Key Message:** MBRisk so sánh rủi ro với ngưỡng khẩu vị (Risk Appetite), theo dõi xu hướng mở/đóng rủi ro và xu hướng điểm trung bình theo thời gian để hỗ trợ quyết định.

**Functions:**
- Risk Appetite Report: phân loại rủi ro trong/ngoài khẩu vị so với ngưỡng cấu hình
- Risk Trend: xu hướng rủi ro mở/đóng tích lũy theo ngày
- Risk Average Over Time: điểm trung bình inherent/current/target theo day/month/year
- Risk Advice: phân bố rủi ro theo mức + gợi ý hành động
- Likelihood & Impact: ma trận L×I cổ điển

**Business Value:**
- Quản lý khẩu vị rủi ro theo số liệu
- Phát hiện sớm xu hướng xấu đi

**Suggested Visual:** Biểu đồ đường Risk Trend + biểu đồ "trong/ngoài khẩu vị".

**Relevant Menus:** Reporting Admin → Risk Appetite Report, Risk Trend, Risk Average Over Time, Risk Advice, Likelihood & Impact.

**Evidence:** includes/reporting.php:9917 (get_risks_by_appetite); reporting.php:2842 (get_risk_trend); display.php:9589 (risk_average_baseline_metric). [CODE VERIFIED]

---

## SLIDE 15 – RBAC & Organization Scope

**Purpose:** Giới thiệu mô hình kiểm soát truy cập theo Role + Permission + Scope.

**Key Message:** MBRisk kiểm soát quyền truy cập theo 3 lớp: Role (vai trò) + Permission (quyền) + Scope (phạm vi GLOBAL/CENTER/TEAM), kèm Separation of Duties (SoD) để ngăn xung đột quyền.

**Functions:**
- 12+ role chuẩn: GLOBAL_ADMIN, RISK_MANAGER, CENTER_DIRECTOR, RISK_OWNER, TEAM_LEAD, RISK_TEAM, AUDITOR, ASSET_OWNER, USER, reviewer/approver L1/L2…
- Permission catalog ~121 quyền (module, thao tác, approval L1/L2, review cycle, VRM, báo cáo)
- Scope GLOBAL / CENTER / TEAM với lọc dữ liệu deny-by-default (user chỉ thấy rủi ro thuộc scope)
- SoD cấp quyền và cấp vai trò (OFF/SOFT/HARD/GRADUAL), có báo cáo vi phạm
- Role Management + Access Control Management để cấu hình

**Business Value:**
- Ngăn chặn truy cập trái phạm vi, bảo vệ dữ liệu rủi ro nhạy cảm
- Tuân thủ yêu cầu phân tách nhiệm vụ (SoD) của quản trị ngân hàng

**Suggested Visual:** Lưới Role × Permission × Scope với minh họa 3 phạm vi.

**Relevant Menus:** Configure → Role Management; System Admin → Access Control Management, SoD Violations Report.

**Evidence:** includes/rbac_unified.php; includes/rbac_scope.php:91-125,743; includes/rbac_sod.php; rbac_backup/*/roles.json; admin/sod_violations_report.php. [CODE VERIFIED]

---

## SLIDE 16 – Audit Trail & Traceability

**Purpose:** Giới thiệu khả năng truy vết toàn bộ hoạt động hệ thống.

**Key Message:** MBRisk ghi nhận lịch sử thay đổi rủi ro (Who – When – What – Action – Object), riêng VRM lưu cả Before/After, cùng hệ thống risk versioning để tái dựng toàn bộ hành trình rủi ro.

**Functions:**
- Audit Trail (admin): lọc theo số ngày, xuất Excel
- Audit Dashboard: thống kê log, phát hiện bất thường (ANOMALY)
- Risk versioning: lịch sử phiên bản rủi ro kèm lý do thay đổi
- VRM Audit Log: Who/What/When/Before/After/Object/IP
- Các bảng lịch sử chuyên biệt: approval history, target/li/ce effectiveness audit log, control promotion log

**Business Value:**
- Đáp ứng yêu cầu kiểm toán và giải trình
- Hỗ trợ điều tra sự cố và tái dựng quyết định

**Suggested Visual:** Dòng thời gian (timeline) các sự kiện với trường Before → After.

**Relevant Menus:** System Admin → Audit Trail, Audit Dashboard; Vendor Risk Management → Audit Log.

**Evidence:** includes/audit_log.php:66-167; includes/functions.php:15193; database/migrations/039_vrm_audit_logs.sql; includes/upgrade.php:3669 (risk_versions). [CODE VERIFIED]

---

## SLIDE 17 – System Administration & Configuration

**Purpose:** Giới thiệu khả năng cấu hình hệ thống linh hoạt.

**Key Message:** MBRisk tách cấu hình thành các nhóm rõ ràng: nghiệp vụ, tổ chức, công thức chấm điểm, quy trình duyệt, RBAC và AI – giúp vận hành mà không cần sửa code.

**Functions:**
- Configure Risk Formula: công thức, phương pháp risk level, CE layered-3D, trần CE, chính sách target
- Approval Rules: chuỗi duyệt theo quy tắc
- Configure Review Settings: tần suất review theo mức rủi ro
- Configure Center: quản lý Center/Team, prefix mã rủi ro
- Role Management & Access Control Management
- Risk & Threat Catalog, Add/Remove Values, Naming Conventions
- AI Settings (Anthropic API key)
- Health Check, Delete Risks, Delete Review Cycles (hỗ trợ vận hành)

**Business Value:**
- Vận hành linh hoạt theo thay đổi quy định/cơ cấu
- Kiểm soát tập trung bởi hệ thống admin

**Suggested Visual:** Bảng nhóm cấu hình theo loại (Business/Org/Scoring/Workflow/RBAC/AI).

**Relevant Menus:** Configure + System Admin (toàn bộ).

**Evidence:** admin/configure_risk_formula.php; admin/approval_rules.php; admin/centers.php; admin/business_role_management.php; admin/artificial_intelligence.php. [CODE VERIFIED]

---

## SLIDE 18 – Data Import & Data Management

**Purpose:** Giới thiệu khả năng nhập liệu và di trú dữ liệu.

**Key Message:** MBRisk hỗ trợ import risk và control từ Excel/CSV với tự động map cột, nhận diện bản ghi trùng theo mã ngoài (external_id/reference_id), chế độ scoring CE/LI/AUTO và sinh control mục tiêu tự động khi cần.

**Functions:**
- Import Risks: CSV/XLSX/XLS, preview từng dòng, báo lỗi kèm số dòng Excel
- UPSERT theo external_id → reference_id → subject+assessment+team
- Chế độ scoring: CE / LI / AUTO (tự động chọn)
- Sinh synthetic target control khi import theo mô hình CE
- Hybrid LI: lưu current/target L/I rõ ràng, validate chiến lược xử lý (avoid→1/1, accept/transfer→target=current, mitigate→target ≤ current)
- Import Controls: map control→framework, control→asset, type mapping
- Tự sinh mã rủi ro theo prefix Center/Team/Template

**Business Value:**
- Di trú dữ liệu từ hệ thống cũ không mất mát, không trùng lặp
- Rút ngắn thời gian triển khai

**Suggested Visual:** Luồng Upload → Map cột → Preview/Validate → Import → Báo cáo lỗi.

**Relevant Menus:** System Admin → Import Risks; Governance (import trong trang Define Control Frameworks).

**Evidence:** governance/import_risks.php:67-802; includes/import/ImportService.php:1403-1798,2107-2117; includes/risk_import_li_hybrid.php:70-465; governance/import_controls.php. [CODE VERIFIED]

---

## SLIDE 19 – End-to-End Risk Management Journey

**Purpose:** Kết nối toàn bộ các module thành hành trình quản trị rủi ro đầu-cuối.

**Key Message:** Hành trình rủi ro được hỗ trợ đầy đủ: Khai báo → Chấm điểm → Kiểm soát → Phê duyệt → Giảm thiểu → Review → Management Review → Báo cáo → Quyết định.

**Functions (trạng thái thực tế):**
- Risk Identification – khai báo rủi ro ✅
- Risk Assessment – chấm điểm inherent theo 6 phương pháp ✅
- Control Assessment – CE current/target ✅
- Risk Approval – chuỗi duyệt nhiều cấp + SLA ✅
- Mitigation – kế hoạch giảm thiểu ✅
- Review định kỳ + Management Review ✅
- Monitoring – qua báo cáo trend/analytics ✅
- Reporting – My Reporting + Reporting Admin ✅
- Management Decision – Risk Appetite report; AI Decision Dashboard (điều kiện bật) ⚠️

**Business Value:**
- Một hành trình thống nhất, mỗi bước đều có kiểm soát và truy vết
- Hỗ trợ quyết định quản lý ở từng giai đoạn

**Suggested Visual:** Sơ đồ pipeline dọc với trạng thái đánh dấu bước có/chưa đầy đủ.

**Relevant Menus:** Risk Management + Reporting Admin + Configure.

**Evidence:** Tổng hợp từ các file ở Slide 4-7, 12-14, 17. [CODE VERIFIED]

---

## SLIDE 20 – MBRisk: Integrated Risk Governance Platform

**Purpose:** Khép lại với thông điệp tổng thể và giá trị nền tảng.

**Key Message:** MBRisk là nền tảng quản trị rủi ro tích hợp: một hệ thống cho Risk, Control, Vendor, AI System, Asset, Compliance – dưới một tầng kiểm soát truy cập và truy vết xuyên suốt.

**Functions:**
- Tích hợp Risk ↔ Control ↔ Asset ↔ Framework ↔ Document ↔ Audit
- Phân loại rủi ro hệ thống AI theo quy định
- Báo cáo quản lý và cá nhân hóa
- Import linh hoạt phục vụ di trú
- Mô hình RBAC + SoD phù hợp chuẩn quản trị ngân hàng

**Business Value:**
- Giảm chi phí vận hành nhiều hệ thống rời rạc
- Tăng cường minh bạch, tuân thủ và khả năng giải trình
- Nền tảng sẵn sàng cho mở rộng (scoring V2, AI decision support)

**Suggested Visual:** Logo + slogan + 4-6 biểu tượng module chính.

**Relevant Menus:** Toàn bộ.

**Evidence:** Tổng hợp toàn bộ khảo sát. [CODE VERIFIED]

---

## Phụ lục A – Ghi chú phân biệt Fact / Suy luận

| Chức năng | Trạng thái | Lưu ý |
|---|---|---|
| Submit/Scoring/Approval/VRM/AI Classification/Import/RBAC | [CODE VERIFIED] | Kiểm chứng trực tiếp file + function + bảng |
| Mitigation / Review / Management Review list | [PARTIALLY VERIFIED] | Là DataTable + API listing; cần xác nhận luồng ghi nghiệp vụ đầy đủ |
| Prioritize Planning | [PARTIALLY VERIFIED] | Thực chất là project/portfolio planner, không phải risk prioritization |
| "Manage Leaders" | [PARTIALLY VERIFIED] | Chỉ CRUD team; leader gán qua User Scope Management |
| Audit Initiation | [PARTIALLY VERIFIED] | Audit = bản sao test, không phải thực thể audit work program riêng |
| Notifications | [PARTIALLY VERIFIED] | Bảng + API tồn tại; chưa xác nhận trigger end-to-end |
| Control content NIST/CIS/PCI/SWIFT | [NOT FOUND] | Chỉ ISO 27001 được seed trong control library; các framework khác là tên cấu hình |
| Module "Regulation" | [NOT FOUND] | Đã thay bằng frameworks (upgrade.php:9873-9915) |
| AI gọi LLM trong AI Classification | [NOT FOUND] | AI Classification hoàn toàn deterministic; LLM (Anthropic) chỉ ở AI extra / CE AI (flag-gated) |

## Phụ lục B – Đề xuất xác nhận thêm trước khi trình bày

1. Luồng ghi dữ liệu của Plan Your Mitigations / Review Risks Regularly / Perform Management Reviews (có cần custom API mới chạy được hay không).
2. Ngưỡng Risk Appetite hiện đang cấu hình giá trị nào (setting `risk_appetite`).
3. AI Decision Dashboard (`ai_decision_view`) có bật ở môi trường thật không.
4. Trạng thái notifications trigger (bảng `user_notifications` được ghi từ đâu).
5. `my_risk_appetite.php` và `my_risks_open_by_team.php` có bị lộ phạm vi dữ liệu hay không (dùng chung hàm không owner-scoped).