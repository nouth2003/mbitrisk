# 07 — Implementation Entry Criteria (Gates A – E)

Mọi hoạt động chuyển sang giai đoạn Implementation (viết code, tạo/chạy migration, thay đổi RBAC, đồng bộ CE) **BẮT BUỘC** phải vượt qua đầy đủ **5 Gate độc lập** dưới đây. Không có bất kỳ Gate nào được phép bỏ qua.

---

## Gate A — Business Approval Gate
- [ ] Toàn bộ **6 quyết định CRITICAL** (`BLK-01`, `BLK-02`, `BLK-03A`, `BLK-03B`, `BLK-03C`, và các điều kiện cốt lõi của `BLK-03D`) đã có biên bản `APPROVED` trong `08_APPROVAL_WORKSHEET.md`.
- [ ] Chính sách **Critical Measure Gate** (ngưỡng trần chính thức từng trạng thái/chiều) được phê duyệt rõ ràng — không còn giá trị `PROPOSED`.
- [ ] Chính sách **Approved Exception** (thời hạn, người duyệt, bằng chứng, cơ chế hết hạn) được chốt.
- [ ] Công thức **Coverage** và quy tắc quản trị **Weight_L / Weight_I** (versioning, effective date) được chốt.
- [ ] Các quyết định `BLK-04A..C` và `CC-01..05` đã được phê duyệt hoặc có quyết định `DEFERRED` kèm phạm vi loại trừ rõ ràng.

## Gate B — Data Governance Gate
- [ ] Baseline dữ liệu `mbriskdata` được xác nhận và đóng băng tham chiếu (`risks=598`, `risk_scoring=598`, `ce_control_library=37`, `rce=1.328 [12 live / 1.316 orphan]`, `risk_controls=200`, `translations=148`, `project_risks=2`).
- [ ] Phân loại rõ ràng dữ liệu **live** vs **legacy/orphan**; có cơ chế lọc cứng đảm bảo không trộn lẫn `1.316` dòng orphan khi đồng bộ.
- [ ] Chính sách bảo toàn lịch sử (không xóa `audit_log`, `ce_change_log`, `risk_scoring_history`, `cm_*_assessments`) được ký duyệt.
- [ ] Kế hoạch **Backup & Restore** (`mariadb-dump` + diễn tập restore trên DB cô lập) được xác minh.
- [ ] Kế hoạch đối soát (Reconciliation Plan) cho Migration 0–5 được phê duyệt.

## Gate C — Architecture & Design Gate
- [ ] `04_TARGET_ARCHITECTURE.md`, `05_DATABASE_DESIGN.md`, `06_OLD_TO_NEW_MAPPING.md`, và `07_ERD.md` được rà soát kỹ thuật và thống nhất (bao gồm chiến lược bridge `CC-01` và scope taxonomy `CC-04`).
- [ ] Quyền sở hữu Control/Measure Catalog và vòng đời phiên bản (`CC-03`) được chốt.
- [ ] Cơ chế kế thừa/override Team Option C (`INHERITED`/`OVERRIDDEN`) và immutable assessment history được chốt.

## Gate D — CE Pipeline Compatibility, Security, RBAC, Audit & Quality Gate
- [ ] **CE Pipeline Compatibility:** Giữ nguyên `CE_PIPELINE_MODE = 'phase4_unified'`; `0` CE Engine thứ hai; Current/Target isolation được bảo đảm; ngữ nghĩa Target `current ∪ planned` + non-degradation (`BLK-02`) được xác nhận; DB triggers (`rce_treatment_guard_planned_*`, `risk_scoring_treatment_guard_update`) được giữ nguyên.
- [ ] **Shadow Calculation:** Bắt buộc thiết kế chế độ Shadow Calculation đối chiếu toàn bộ `598` Risk trước khi bật live sync (Migration 5).
- [ ] **RBAC & Security:** Ma trận quyền `cm.*` (`CC-05`) tuân thủ Unified RBAC (`role_scopes`), cấm self-approval (Maker–Checker SoD), chống IDOR/CSRF/SQLi, optimistic locking chống TOCTOU.
- [ ] **Audit:** `cm_audit_log` bất biến (trigger chặn `UPDATE`/`DELETE`) + tiếp tục ghi `ce_change_log` / `ce_effectiveness_audit_log`.
- [ ] **Migration & Rollback:** Mọi giai đoạn Migration 0–6 đều có SQL kiểm chứng, tiêu chí nghiệm thu và kịch bản Rollback không phá hủy dữ liệu gốc.
- [ ] **Automated Testing & UAT:** Toàn bộ 20 nhóm test case trong `10_TEST_PLAN.md` (`OCE-01..04`, `GATE-01..05`, `REUSE-01..03`, `RCM-01..03`, `CT-01..03`, `REG-01`, `CONC-01`) sẵn sàng chạy tự động trên `mbrisk_test123` + kịch bản UAT được nghiệp vụ duyệt.

## Gate E — Independent Implementation Authorization Gate
> **QUAN TRỌNG:** Đây là cổng phê duyệt **ĐỘC LẬP**. Ngay cả khi toàn bộ Gate A–D và các quyết định `BLK-01`..`CC-05` đã được `APPROVED`, đội ngũ kỹ thuật **KHÔNG ĐƯỢC TỰ ĐỘNG** sửa source code, tạo/chạy migration SQL, thay đổi RBAC hay triển khai production khi chưa có chữ ký cấp phép triển khai riêng tại Gate E.

- **Implementation Scope Authorized:** `[ ] Dev/Test Only (mbrisk_test123)   [ ] Staging/UAT   [ ] Production (PROHIBITED without separate Go-Live Gate)`
- **Authorizing Executive / Role:** `____________________________`
- **Authorization Date & Ticket/Minutes Ref:** `____________________________`
