# 06 — BUSINESS DECISION DOSSIER RECONCILIATION (14 DECISIONS)

**Ngày đối chiếu:** 2026-12-17  
**Hồ sơ đối chiếu:** `01_DECISION_REGISTER.md`, `02_BLK_01`–`06_CROSS_CUTTING_BUSINESS_DECISIONS.md`, `08_APPROVAL_WORKSHEET.md`, `09_TRACEABILITY_MATRIX.md`, `10_FINAL_REVIEW_REPORT.md`, `next-steps/11_REMAINING_BUSINESS_DECISIONS.md`.  
**Trạng thái xác nhận:** **`14 / 14 PENDING APPROVAL` (`0 / 14 APPROVED`)**. Không tự điền bất kỳ giá trị nào vào `08_APPROVAL_WORKSHEET.md`.

---

## 1. Phân nhóm phê duyệt: Quyết định Độc lập vs Quyết định Phải duyệt Đồng thời

### Nhóm A — Các quyết định phải duyệt ĐỒNG THỜI (Bundled / Strongly Coupled)
1. **Gói Công thức OCE (`BLK-03A` + `BLK-03B` + `BLK-03D`):**
   - `BLK-03A` (Option 4 Hard Gate + Exception) phụ thuộc trực tiếp vào `BLK-03B` (chính sách TTL, Approver, Cap thứ cấp & Auto-expiry).
   - `BLK-03D` (`Weight_L`/`Weight_I` versioned + Maker–Checker) gắn liền với cấu trúc `cm_control_measure_map` và `CC-03`/`CC-05`.
2. **Gói Tích hợp CE Pipeline & Coverage (`BLK-02` + `BLK-03C` + `CC-01` + `CC-02`):**
   - `BLK-03C` (Coverage) tương tác trực tiếp với ceiling buckets `{0.1, 0.3, 0.5, 0.7, 0.9}` và Target semantics `current ∪ planned` (`BLK-02`).
   - `CC-01` (`framework_controls` 1:1 bridge) và `CC-02` (grandfathering 12 dòng live `rce` `draft`) quyết định cách Adapter hoạt động trong Shadow Mode (`BLK-02` Option C).
3. **Gói Quản trị Dữ liệu Orphan (`BLK-01` + `BLK-04A`):**
   - Dùng chung nguyên tắc bảo toàn (`Preserve nguyên trạng` M0–M5, chỉ archive sau UAT ở M6) và cùng cần xử lý các truy vấn thiếu `INNER JOIN risks` phát hiện tại `DISC-08`.
4. **Gói Governance, RBAC & Audit (`CC-03` + `CC-05`):**
   - Quy trình duyệt Catalog (`CC-03`) phụ thuộc trực tiếp vào 2 quyền `cm.catalog.manage` / `cm.catalog.approve`, hard SoD và `cm_audit_log` bất biến trong `CC-05`.

### Nhóm B — Các quyết định có thể trình duyệt ĐỘC LẬP
- **`BLK-04B`** (`37` cặp `en` translation orphan — `74` dòng): Thẩm quyền **Control Catalog Owner**; không chặn các quyết định CE/OCE (chỉ quyết định hoãn FK ở M1).
- **`BLK-04C`** (`2` dòng `project_risks` dangling của Project `937`): Thẩm quyền **Project Owner (`bacpn5`) + System Admin**; hoàn toàn độc lập với Enterprise CM (CM chỉ đọc qua `INNER JOIN risks`).
- **`CC-04`** (Scope Taxonomy 5 cấp + Option C Team Inheritance): Thẩm quyền **Enterprise Architect + Risk Manager**; không phụ thuộc `BLK-01..03`.

---

## 2. Rà soát đặc biệt 4 nhóm tham số bắt buộc điền khi phê duyệt (`08_APPROVAL_WORKSHEET.md`)

| Decision ID | Nhóm tham số cần Business chốt | Khuyến nghị kỹ thuật (CHƯA PHẢI DUYỆT) | Tác động nếu chưa chốt | Thẩm quyền ký |
| :--- | :--- | :--- | :--- | :--- |
| **`BLK-03A`** | **Critical Gate Caps** theo trạng thái & trục (`L`/`I`):<br>• `NOT_IMPLEMENTED` (L / I)<br>• `FAILED` (L / I)<br>• `NOT_ASSESSED` (L / I) | Option 4 (Hard Gate động + Exception); đề xuất khởi tạo: `0.10` (`NOT_IMPLEMENTED`/`FAILED`), `0.30` (`NOT_ASSESSED`) lưu trong `cm_gate_policy_rules`. | **BLOCKED:** Không thể seed `cm_gate_policy_rules`, không thể chạy `GATE-01..05`. | **Risk Committee / CISO** |
| **`BLK-03B`** | **Exception TTL & Exception Cap:**<br>• Thời hạn tối đa (`90` hay `180` ngày)<br>• Cấp phê duyệt (`RISK_MANAGER` / `CENTER_DIRECTOR` / `CISO`)<br>• Cap ngoại lệ (`0.30` hay `0.50`) | Option A (Có thời hạn + Compensating Control + SoD + Auto-revert khi quá hạn). | **BLOCKED:** Không thể chốt rule auto-expiry & kiểm thử `GATE-04`. | **Risk Manager / Center Director / CISO** |
| **`BLK-03C`** | **Coverage Model:**<br>• Option A: `Final_OCE × Coverage`<br>• Option B: KPI độc lập<br>• Option C: Bậc chuẩn (`1.0`/`0.7`/`0.4`) | Option A (hoặc Option C chuẩn hóa bậc) + cấm `coverage=0`, bắt buộc giải trình & SoD; lưu ý ceiling bucket `0.35 → 0.50` trong `ce_scale.php`. | **BLOCKED:** Không thể cài công thức `applied_oce_l/i` trên `cm_risk_control_assessments`. | **Risk Committee / Risk Manager** |
| **`CC-05`** | **Audit Retention Policy** cho `cm_audit_log` & lịch sử Assessment (cùng xác nhận 10 quyền `cm.*` & Role #12 sau `DISC-06`) | Option A (10 quyền `cm.*` trên Unified RBAC, hard SoD, `AUDITOR` chỉ đọc, `cm_audit_log` bất biến); đề xuất retention tối thiểu `5` năm theo chuẩn ngân hàng. | **BLOCKED:** Không thể chốt chính sách lưu trữ & kiểm toán cho Gate D. | **CISO / Security / Internal Audit** |

---

## 3. Tóm tắt đối chiếu 14/14 Quyết định (Recommendation ≠ Approval)

- **Số quyết định đã đối chiếu khớp 100% giữa `01_DECISION_REGISTER.md`, `08_APPROVAL_WORKSHEET.md`, `09_TRACEABILITY_MATRIX.md` và `next-steps/11_REMAINING_BUSINESS_DECISIONS.md`:** `14 / 14`.
- **Số quyết định ở trạng thái `PENDING APPROVAL`:** `14 / 14` (`BLK-01`, `BLK-02`, `BLK-03A`, `BLK-03B`, `BLK-03C`, `BLK-03D`, `BLK-04A`, `BLK-04B`, `BLK-04C`, `CC-01`, `CC-02`, `CC-03`, `CC-04`, `CC-05`).
- **Số quyết định ở trạng thái `APPROVED`:** **`0 / 14`**.
- **Lưu ý bổ sung từ `DISC-08` cho `BLK-01` & `BLK-04A`:** Hồ sơ `02_BLK_01` và `05_BLK_04` nên đính kèm phát hiện mới từ `02_DISC08_DEPENDENCY_SCAN_EVIDENCE.md` (5 hàm production đọc `rce` không `JOIN risks` và 2 deletion guards đọc `risk_controls` không `JOIN risks`) để Business & Tech thống nhất vá `INNER JOIN risks` ở M5 hoặc archive ở M6.
